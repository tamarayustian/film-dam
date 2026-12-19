"""Face observation detection for finalized/accepted photos and videos.

R10 boundary: this worker writes ONLY ``hmcc_face_observation`` and enqueues
``hmcc_job``. ResourceSpace core tables (``resource``, ``resource_face``,
``resource_node``, fields) and ``hmcc_item`` decisions are read-only and never
modified.

Photo observations
------------------
* If official ``resource_face`` rows exist for an accepted photo, they are
  mirrored into ``hmcc_face_observation`` (``source='resource_face'``,
  ``source_ref=resource_face.ref``, det_score, bbox_json, normalised 2048-byte
  embedding blob, model ``official:insightface``). Mirroring is idempotent on
  ``(source, source_ref)`` and adopts a prior ``source_ref IS NULL`` row with
  the same bbox if official rows appear later (Task 11 backfill) instead of
  duplicating the face.
* If official rows are missing, the local faces service ``/extract_faces`` is
  called on the ResourceSpace ``scr`` preview (or JPEG original fallback,
  downscaled to ``preview_max_px``) and observations are stored with
  ``source='resource_face'``, ``source_ref=NULL``. Because MySQL UNIQUE permits
  repeated NULLs, application idempotency dedupes on
  ``(resource_id, source, source_ref IS NULL, canonical bbox_json)``.
* Core ``faces_processed`` / ``resource_face`` are NOT written and the official
  PHP ``faces_detect()`` helper is NOT invoked.

Video observations
------------------
* Up to ``face_video_samples`` evenly spaced frames are extracted from the
  read-only original with ffmpeg into a private temp directory (always removed
  in ``finally``) and sent to the local ``/extract_faces`` endpoint.
* Faces are stored with ``source='video_frame'``, ``source_ref=NULL``,
  ``frame_time_seconds`` (3 decimals), bbox_json, det_score, normalised blob
  and model ``local:insightface``. Reruns dedupe on
  ``(resource_id, source, frame_time_seconds, canonical bbox_json)``.

Transient local faces service HTTP/network errors raise ``FaceServiceError`` so
the queue retries and the DB transaction rolls back. Permanent media problems
(missing preview/original, unreadable video, no frames) or rejected/quarantined
items return a skipped diagnostic without writes.

On success a deduped global ``cluster_faces`` job is enqueued with dedupe key
``cluster_faces`` (payload ``{"trigger":"detect_faces_item","resource_id":...}``)
using the queue upsert so terminal cluster jobs are requeued for new faces.
"""
from __future__ import annotations

import json
import math
import shutil
import subprocess
import tempfile
import uuid
from pathlib import Path
from typing import Any, Callable, Iterable, Mapping
from urllib.error import HTTPError, URLError
from urllib.request import Request

import cv2
import numpy as np

from .. import queue
from ..face_math import EMBEDDING_DIM, decode_embedding, embedding_blob, normalize_embedding
from ..local_http import build_safe_opener, validate_local_endpoint

OFFICIAL_MODEL = "official:insightface"
LOCAL_MODEL = "local:insightface"


class FaceServiceError(RuntimeError):
    """Local faces service request/response failure (transient -> job retry)."""


def _analyze_module():
    from . import analyze_item

    return analyze_item


def _probe_duration_s(probe: Mapping[str, Any]) -> float:
    candidates: list[Any] = []
    fmt = probe.get("format")
    if isinstance(fmt, Mapping):
        candidates.append(fmt.get("duration"))
    for stream in probe.get("streams") or []:
        if isinstance(stream, Mapping):
            candidates.append(stream.get("duration"))
    for raw in candidates:
        try:
            value = float(raw)
        except (TypeError, ValueError):
            continue
        if math.isfinite(value) and value > 0:
            return value
    return 0.0


# ---------------------------------------------------------------------------
# Faces service client + strict validation
# ---------------------------------------------------------------------------
def validate_faces_payload(payload: Any) -> list[dict[str, Any]]:
    """Strictly validate the ``/extract_faces`` JSON list."""
    if not isinstance(payload, list):
        raise FaceServiceError("faces service response must be a JSON list")
    faces: list[dict[str, Any]] = []
    for index, item in enumerate(payload):
        if not isinstance(item, dict):
            raise FaceServiceError(f"faces service face #{index} is not an object")
        bbox = item.get("bbox")
        if not isinstance(bbox, (list, tuple)) or len(bbox) != 4:
            raise FaceServiceError(f"faces service face #{index} has invalid bbox")
        coords: list[float] = []
        for raw in bbox:
            if isinstance(raw, bool) or not isinstance(raw, (int, float)):
                raise FaceServiceError(f"faces service face #{index} bbox is not numeric")
            value = float(raw)
            if not math.isfinite(value):
                raise FaceServiceError(f"faces service face #{index} bbox is not finite")
            coords.append(value)
        if coords[2] <= coords[0] or coords[3] <= coords[1]:
            raise FaceServiceError(f"faces service face #{index} bbox has no area")
        score = item.get("det_score")
        if isinstance(score, bool) or not isinstance(score, (int, float)):
            raise FaceServiceError(f"faces service face #{index} has invalid det_score")
        score_f = float(score)
        if not math.isfinite(score_f) or score_f < 0.0 or score_f > 1.0:
            raise FaceServiceError(
                f"faces service face #{index} det_score out of range"
            )
        embedding = item.get("embedding")
        if not isinstance(embedding, (list, tuple)) or len(embedding) != EMBEDDING_DIM:
            raise FaceServiceError(
                f"faces service face #{index} embedding must have {EMBEDDING_DIM} values"
            )
        try:
            vector = normalize_embedding(embedding)
        except ValueError as exc:
            raise FaceServiceError(
                f"faces service face #{index} embedding is invalid: {exc}"
            ) from exc
        faces.append(
            {
                "bbox": coords,
                "det_score": score_f,
                "embedding": vector,
            }
        )
    return faces


def request_extract_faces(
    image_bytes: bytes,
    *,
    faces_url: str,
    timeout: float = 30.0,
    filename: str = "image.jpg",
    allowed_hosts: Iterable[str] = (),
    resolver: Callable[[str], Iterable[str]] | None = None,
    opener: Callable[..., Any] | None = None,
) -> list[dict[str, Any]]:
    """POST an image to the configured local faces service ``/extract_faces``.

    The endpoint is fail-closed validated (local/private host only; see
    ``local_http``) before any network call. Privacy/config errors raise
    ``LocalEndpointError`` (non-transient); network/HTTP/response errors raise
    ``FaceServiceError`` so the queue retries.
    """
    if not faces_url:
        raise FaceServiceError("faces service URL is not configured")
    endpoint = validate_local_endpoint(
        faces_url, service="faces", allowed_hosts=allowed_hosts, resolver=resolver
    )
    url = endpoint + "/extract_faces"
    boundary = "----hmcc" + uuid.uuid4().hex
    body = b"".join(
        [
            f"--{boundary}\r\n".encode("ascii"),
            (
                f'Content-Disposition: form-data; name="file"; '
                f'filename="{filename}"\r\n'
            ).encode("ascii"),
            b"Content-Type: image/jpeg\r\n\r\n",
            image_bytes,
            f"\r\n--{boundary}--\r\n".encode("ascii"),
        ]
    )
    req = Request(
        url,
        data=body,
        method="POST",
        headers={
            "Content-Type": f"multipart/form-data; boundary={boundary}",
            "Content-Length": str(len(body)),
        },
    )
    open_fn = opener or build_safe_opener(
        service="faces", redirect_error=FaceServiceError
    )
    try:
        with open_fn(req, timeout=float(timeout or 30.0)) as response:
            status = int(getattr(response, "status", 200))
            raw = response.read()
    except HTTPError as exc:
        raise FaceServiceError(f"faces service request failed: HTTP {exc.code}") from exc
    except (URLError, OSError, ValueError) as exc:
        raise FaceServiceError(f"faces service request failed: {exc}") from exc
    if status != 200 or not raw:
        raise FaceServiceError(f"faces service request failed: HTTP {status}")
    try:
        decoded = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, ValueError) as exc:
        raise FaceServiceError("faces service response is not valid JSON") from exc
    return validate_faces_payload(decoded)


# ---------------------------------------------------------------------------
# SQL (hmcc_face_observation / hmcc_job writes only)
# ---------------------------------------------------------------------------
LOAD_ITEM_SQL = (
    "SELECT i.id AS item_id, i.id, i.resource_id, i.event_id, i.review_state, "
    "i.quarantined_at, i.original_filename, i.mime, "
    "b.status AS batch_status, e.status AS event_status, "
    "r.ref AS resource_ref, r.file_extension AS resource_extension, "
    "r.archive AS resource_archive "
    "FROM hmcc_item i LEFT JOIN resource r ON r.ref = i.resource_id "
    "LEFT JOIN hmcc_batch b ON b.id = i.batch_id "
    "LEFT JOIN hmcc_event e ON e.id = i.event_id "
    "WHERE i.resource_id = %s"
)
LOAD_OFFICIAL_FACES_SQL = (
    "SELECT ref, resource, bbox, det_score, vector_blob FROM resource_face "
    "WHERE resource = %s ORDER BY ref ASC"
)
LOAD_EXISTING_OBSERVATIONS_SQL = (
    "SELECT id, source, source_ref, frame_time_seconds, bbox_json "
    "FROM hmcc_face_observation WHERE resource_id = %s ORDER BY id ASC"
)
INSERT_OBSERVATION_SQL = (
    "INSERT INTO hmcc_face_observation "
    "(resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, "
    "embedding_blob, model, created_at) "
    "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, NOW())"
)
ADOPT_OBSERVATION_SQL = (
    "UPDATE hmcc_face_observation SET source_ref = %s, det_score = %s, "
    "embedding_blob = %s, model = %s, bbox_json = %s WHERE id = %s"
)


# ---------------------------------------------------------------------------
# Media / bbox helpers
# ---------------------------------------------------------------------------
def _extension(row: Mapping[str, Any]) -> str:
    ext = str(row.get("resource_extension") or "").strip().lower().lstrip(".")
    if ext:
        return ext
    filename = str(row.get("original_filename") or "")
    if "." in filename:
        return filename.rsplit(".", 1)[-1].strip().lower()
    mime = str(row.get("mime") or "").lower()
    if mime == "video/mp4":
        return "mp4"
    if mime == "video/quicktime":
        return "mov"
    if mime == "image/jpeg":
        return "jpg"
    return ""


def _media_kind(ext: str) -> str:
    analyze_module = _analyze_module()
    return "video" if ext in analyze_module.VIDEO_EXTENSIONS else "photo"


def _parse_score(value: Any) -> float | None:
    if value is None:
        return None
    if isinstance(value, bool):
        raise ValueError("invalid det_score")
    score = float(value)
    if not math.isfinite(score):
        raise ValueError("non-finite det_score")
    return score


def _canonical_bbox(value: Any) -> tuple[str, tuple[float, ...]] | None:
    if isinstance(value, str):
        try:
            value = json.loads(value)
        except (TypeError, ValueError):
            return None
    if isinstance(value, np.ndarray):
        value = value.tolist()
    if not isinstance(value, (list, tuple)) or len(value) != 4:
        return None
    coords: list[float] = []
    for raw in value:
        if isinstance(raw, bool):
            return None
        try:
            coord = float(raw)
        except (TypeError, ValueError):
            return None
        if not math.isfinite(coord):
            return None
        coords.append(coord)
    return json.dumps(coords, separators=(",", ":"), allow_nan=False), tuple(coords)


def _photo_image_bytes(ctx: Any, resource_id: int, ext: str) -> bytes | None:
    """Read scr preview (or JPEG original fallback) and downscale to preview_max_px."""
    image: np.ndarray | None = None
    try:
        preview = Path(ctx.storage.preview_path(resource_id, "scr"))
        if preview.is_file():
            data = preview.read_bytes()
            if data:
                image = cv2.imdecode(
                    np.frombuffer(data, dtype=np.uint8), cv2.IMREAD_COLOR
                )
    except Exception:
        image = None
    if image is None and ext in ("jpg", "jpeg"):
        temp_path: Path | None = None
        try:
            analyze_module = _analyze_module()
            temp_path, _ = analyze_module._materialize_original(
                ctx, resource_id, ext
            )
            decoded = cv2.imread(str(temp_path), cv2.IMREAD_COLOR)
            if decoded is not None and decoded.size > 0:
                image = decoded
        except Exception:
            image = None
        finally:
            if temp_path is not None:
                try:
                    temp_path.unlink(missing_ok=True)
                except OSError:
                    pass
    if image is None or getattr(image, "size", 0) == 0:
        return None
    max_side = max(1, int(getattr(ctx.config, "preview_max_px", 1600)))
    height, width = image.shape[:2]
    longest = max(height, width)
    if longest > max_side:
        scale = max_side / float(longest)
        image = cv2.resize(
            image,
            (
                max(1, int(round(width * scale))),
                max(1, int(round(height * scale))),
            ),
            interpolation=cv2.INTER_AREA,
        )
    ok, buffer = cv2.imencode(".jpg", image, [cv2.IMWRITE_JPEG_QUALITY, 90])
    if not ok:
        return None
    return bytes(buffer.tobytes())


def _sample_video_frames_to_dir(
    media_path: Path, times: list[float], frame_dir: Path
) -> list[tuple[float, Path]]:
    results: list[tuple[float, Path]] = []
    for index, timestamp in enumerate(times):
        out_path = frame_dir / f"frame_{index:03d}.jpg"
        cmd = [
            "ffmpeg",
            "-v",
            "error",
            "-ss",
            f"{timestamp:.3f}",
            "-i",
            str(media_path),
            "-frames:v",
            "1",
            "-q:v",
            "2",
            "-y",
            str(out_path),
        ]
        try:
            proc = subprocess.run(
                cmd, capture_output=True, timeout=30, check=False
            )
        except (OSError, subprocess.SubprocessError):
            continue
        if proc.returncode == 0 and out_path.is_file() and out_path.stat().st_size > 0:
            results.append((float(timestamp), out_path))
    return results


# ---------------------------------------------------------------------------
# Job entry point
# ---------------------------------------------------------------------------
def process(job: dict[str, Any], ctx: Any) -> dict[str, Any]:
    """Detect/mirror face observations for one finalized item."""
    payload = queue.parse_payload(job)
    try:
        resource_id = int(payload.get("resource_id") or 0)
    except (TypeError, ValueError):
        resource_id = 0
    if resource_id <= 0:
        raise ValueError("detect_faces_item payload missing resource_id")
    try:
        item_id = int(payload.get("item_id") or 0)
    except (TypeError, ValueError):
        item_id = 0
    try:
        event_id = int(payload.get("event_id") or 0)
    except (TypeError, ValueError):
        event_id = 0

    config = ctx.config
    result: dict[str, Any] = {
        "resource_id": resource_id,
        "item_id": item_id or None,
        "event_id": event_id or None,
        "media_kind": None,
        "skipped": False,
        "skip_reason": None,
        "official_rows": 0,
        "observations_mirrored": 0,
        "observations_adopted": 0,
        "observations_inserted": 0,
        "observations_deduped": 0,
        "observations_skipped": 0,
        "service_faces": 0,
        "frames_processed": 0,
        "frames_with_faces": 0,
        "cluster_faces_dedupe_key": None,
        "cluster_faces_enqueued": False,
    }

    def skip(reason: str) -> dict[str, Any]:
        result["skipped"] = True
        result["skip_reason"] = reason
        try:
            ctx.conn.rollback()
        except Exception:
            pass
        return result

    cursor = ctx.conn.cursor(dictionary=True)
    temp_original: Path | None = None
    frame_dir: Path | None = None
    try:
        ctx.conn.start_transaction()
        if item_id > 0:
            cursor.execute(LOAD_ITEM_SQL + " AND i.id = %s", (resource_id, item_id))
        else:
            cursor.execute(LOAD_ITEM_SQL, (resource_id,))
        row = cursor.fetchone()
        if not row:
            return skip("item_not_found")
        row = dict(row)
        result["item_id"] = int(row.get("item_id") or row.get("id") or item_id or 0)
        result["event_id"] = int(row.get("event_id") or event_id or 0)
        if row.get("resource_ref") is None:
            return skip("resource_not_found")
        if int(row.get("resource_archive") or 0) != 0:
            return skip("resource_not_active")
        if str(row.get("review_state") or "") == "reject" or row.get(
            "quarantined_at"
        ) is not None:
            return skip("rejected_or_quarantined")
        if str(row.get("event_status") or "") == "cancelled":
            return skip("event_cancelled")
        if str(row.get("batch_status") or "") == "void":
            return skip("batch_void")
        if str(row.get("review_state") or "") != "keep":
            return skip("not_accepted")

        ext = _extension(row)
        media_kind = _media_kind(ext)
        result["media_kind"] = media_kind

        # Load existing observations for this resource once for app-level dedupe.
        cursor.execute(LOAD_EXISTING_OBSERVATIONS_SQL, (resource_id,))
        existing_rows = [dict(o) for o in cursor.fetchall()]
        resource_face_refs: set[int] = set()
        resource_face_null: list[dict[str, Any]] = []
        video_keys: set[tuple[float, tuple[float, ...]]] = set()
        for obs in existing_rows:
            source = str(obs.get("source") or "")
            if source == "resource_face":
                if obs.get("source_ref") is not None:
                    try:
                        resource_face_refs.add(int(obs["source_ref"]))
                    except (TypeError, ValueError):
                        pass
                else:
                    parsed = _canonical_bbox(obs.get("bbox_json"))
                    resource_face_null.append(
                        {"id": int(obs["id"]), "key": parsed[1] if parsed else None}
                    )
            elif source == "video_frame":
                parsed = _canonical_bbox(obs.get("bbox_json"))
                raw_time = obs.get("frame_time_seconds")
                try:
                    frame_time = (
                        round(float(raw_time), 3) if raw_time is not None else None
                    )
                except (TypeError, ValueError):
                    frame_time = None
                if frame_time is not None and parsed is not None:
                    video_keys.add((frame_time, parsed[1]))

        if media_kind == "photo":
            cursor.execute(LOAD_OFFICIAL_FACES_SQL, (resource_id,))
            official_rows = [dict(r) for r in cursor.fetchall()]
            result["official_rows"] = len(official_rows)
            if official_rows:
                for official in official_rows:
                    ref = int(official["ref"])
                    if ref in resource_face_refs:
                        result["observations_deduped"] += 1
                        continue
                    try:
                        vector = decode_embedding(official.get("vector_blob"))
                        blob = embedding_blob(vector)
                        score = _parse_score(official.get("det_score"))
                    except Exception:
                        result["observations_skipped"] += 1
                        continue
                    parsed_bbox = _canonical_bbox(official.get("bbox"))
                    if parsed_bbox is None:
                        result["observations_skipped"] += 1
                        continue
                    bbox_json, bbox_key = parsed_bbox
                    adopt_index = None
                    for idx, candidate in enumerate(resource_face_null):
                        if candidate["key"] == bbox_key:
                            adopt_index = idx
                            break
                    if adopt_index is not None:
                        adopt = resource_face_null.pop(adopt_index)
                        cursor.execute(
                            ADOPT_OBSERVATION_SQL,
                            (
                                ref,
                                score,
                                blob,
                                OFFICIAL_MODEL,
                                bbox_json,
                                adopt["id"],
                            ),
                        )
                        resource_face_refs.add(ref)
                        result["observations_adopted"] += 1
                        result["observations_mirrored"] += 1
                        continue
                    cursor.execute(
                        INSERT_OBSERVATION_SQL,
                        (
                            resource_id,
                            "resource_face",
                            ref,
                            None,
                            bbox_json,
                            score,
                            blob,
                            OFFICIAL_MODEL,
                        ),
                    )
                    resource_face_refs.add(ref)
                    result["observations_inserted"] += 1
                    result["observations_mirrored"] += 1
            else:
                image_bytes = _photo_image_bytes(ctx, resource_id, ext)
                if image_bytes is None:
                    return skip("photo_preview_unavailable")
                faces = request_extract_faces(
                    image_bytes,
                    faces_url=str(getattr(config, "faces_url", "")),
                    timeout=float(getattr(config, "faces_timeout_s", 30.0) or 30.0),
                    filename=f"resource_{resource_id}.jpg",
                    allowed_hosts=tuple(
                        getattr(config, "faces_allowed_hosts", ()) or ()
                    ),
                )
                result["service_faces"] = len(faces)
                null_keys = {
                    entry["key"] for entry in resource_face_null if entry["key"]
                }
                for face in faces:
                    parsed_bbox = _canonical_bbox(face.get("bbox"))
                    if parsed_bbox is None:
                        result["observations_skipped"] += 1
                        continue
                    bbox_json, bbox_key = parsed_bbox
                    if bbox_key in null_keys:
                        result["observations_deduped"] += 1
                        continue
                    blob = embedding_blob(face["embedding"])
                    cursor.execute(
                        INSERT_OBSERVATION_SQL,
                        (
                            resource_id,
                            "resource_face",
                            None,
                            None,
                            bbox_json,
                            float(face["det_score"]),
                            blob,
                            LOCAL_MODEL,
                        ),
                    )
                    null_keys.add(bbox_key)
                    result["observations_inserted"] += 1
        else:
            analyze_module = _analyze_module()
            try:
                temp_original, _ = analyze_module._materialize_original(
                    ctx, resource_id, ext
                )
            except Exception:
                return skip("video_original_unavailable")
            probe = analyze_module._ffprobe(temp_original)
            if not probe:
                return skip("video_unreadable")
            duration = _probe_duration_s(probe)
            if duration <= 0:
                return skip("video_no_duration")
            sample_count = max(1, int(getattr(config, "face_video_samples", 6) or 6))
            sample_count = min(sample_count, max(2, int(duration) or 1))
            times = [
                round(duration * (index + 0.5) / sample_count, 3)
                for index in range(sample_count)
            ]
            frame_dir = Path(tempfile.mkdtemp(prefix="hmcc-face-frames-"))
            extracted = _sample_video_frames_to_dir(temp_original, times, frame_dir)
            if not extracted:
                return skip("video_no_frames")
            for frame_index, (timestamp, frame_path) in enumerate(extracted):
                image_bytes = frame_path.read_bytes()
                result["frames_processed"] += 1
                faces = request_extract_faces(
                    image_bytes,
                    faces_url=str(getattr(config, "faces_url", "")),
                    timeout=float(getattr(config, "faces_timeout_s", 30.0) or 30.0),
                    filename=f"frame_{frame_index:03d}.jpg",
                    allowed_hosts=tuple(
                        getattr(config, "faces_allowed_hosts", ()) or ()
                    ),
                )
                result["service_faces"] += len(faces)
                if faces:
                    result["frames_with_faces"] += 1
                frame_time = round(float(timestamp), 3)
                for face in faces:
                    parsed_bbox = _canonical_bbox(face.get("bbox"))
                    if parsed_bbox is None:
                        result["observations_skipped"] += 1
                        continue
                    bbox_json, bbox_key = parsed_bbox
                    key = (frame_time, bbox_key)
                    if key in video_keys:
                        result["observations_deduped"] += 1
                        continue
                    blob = embedding_blob(face["embedding"])
                    cursor.execute(
                        INSERT_OBSERVATION_SQL,
                        (
                            resource_id,
                            "video_frame",
                            None,
                            frame_time,
                            bbox_json,
                            float(face["det_score"]),
                            blob,
                            LOCAL_MODEL,
                        ),
                    )
                    video_keys.add(key)
                    result["observations_inserted"] += 1

        queue.enqueue_job(
            ctx.conn,
            "cluster_faces",
            {"trigger": "detect_faces_item", "resource_id": resource_id},
            "cluster_faces",
            priority=50,
            max_attempts=3,
            cursor=cursor,
        )
        ctx.conn.commit()
        result["cluster_faces_dedupe_key"] = "cluster_faces"
        result["cluster_faces_enqueued"] = True
        return result
    except Exception:
        try:
            ctx.conn.rollback()
        except Exception:
            pass
        raise
    finally:
        try:
            cursor.close()
        except Exception:
            pass
        if temp_original is not None:
            try:
                Path(temp_original).unlink(missing_ok=True)
            except OSError:
                pass
        if frame_dir is not None:
            shutil.rmtree(frame_dir, ignore_errors=True)
