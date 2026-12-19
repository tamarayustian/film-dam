"""Local-Ollama-only action suggestions for accepted/finalized assets (Task 12).

R10 boundary: this worker reads ResourceSpace core tables/previews/originals
read-only and writes ONLY ``hmcc_action_suggestion`` (pending suggestions; it
never approves/rejects, never writes core fields/nodes/names/collections, and
never enqueues jobs itself). PHP ``Finalizer`` and ``Actions\\ActionRun`` own
job enqueueing.

Eligibility
-----------
* Resource must exist and not be archived (``resource.archive = 0``).
* If an ``hmcc_item`` row exists: ``review_state='keep'``, ``quarantined_at
  IS NULL``, batch not ``void`` and event not ``cancelled`` are required
  (parity with PHP backfill acceptance); rejected/quarantined/pending/void/
  cancelled items are skipped with a diagnostic and no writes.
* If no ``hmcc_item`` row exists (existing library asset backfill): allowed
  when the resource is active and not linked to a hidden collection; an
  explicit ``item_id`` in the payload with no matching row is treated as a
  stale/missing item and skipped.
* Hidden collections are always skipped: canonical ``_Review``/``_Quarantine``
  collections plus configured hidden IDs from the ``hmcc_workspace`` plugin
  config (``hmcc_staging_collection_id``, ``hmcc_quarantine_collection_id``,
  ``hmcc_review_collection_id``).

Media + privacy
---------------
* Photos use the ResourceSpace 2048px-class preview (``scr``/``pre``) or, for
  JPEG only, the read-only original as fallback; images are downscaled to
  <=2048px and encoded as JPEG. HEIC/RAW originals are never decoded raw.
* Videos sample up to ``action_max_frames`` evenly spaced frames from the
  read-only original with ffmpeg, normalize to <=2048px JPEG and remove all
  temporary files in ``finally``.
* Each image is sent to the configured local/private Ollama endpoint via
  ``OllamaClient`` (only model + fixed prompt + base64 image). No metadata,
  filenames, faces or person names are included; no external provider/API key
  is supported. Provider is fixed to ``ollama``; payloads requesting another
  provider raise ``ActionConfigError``.
* Missing ``HMCC_ACTION_MODEL``/invalid endpoint or prompt version raises
  ``ActionConfigError`` before any media/HTTP/database writes.

Aggregation + persistence
-------------------------
* Photo: one model call; labels become pending suggestions with
  ``frame_time_seconds=NULL``.
* Video: one model call per sampled frame; per label keep max confidence and
  the evidence/frame time of the best frame (first frame wins ties).
* Network/model calls happen before the write transaction. All suggestion
  writes are transactional (failure rolls back all rows).
* Existing rows for the same unique key
  ``(resource_id, label, provider, model, prompt_version)``:
  - pending is updated in place (confidence/evidence/frame_time/analysis_run;
    status stays pending, created_at untouched, rerun creates no duplicates);
  - rejected is preserved untouched (a new model/prompt version is a new key
    and may create a new pending suggestion);
  - approved is preserved untouched.
* If any approved suggestion exists for the resource+label across any
  model/prompt version, no new pending row is created for that label.
* Pending labels are never auto-approved, existing rows are never deleted,
  and missing previews/videos skip cleanly with a diagnostic (optional
  enrichment failures do not block finalization).
"""
from __future__ import annotations

import json
import math
import shutil
import subprocess
import tempfile
import uuid
from pathlib import Path
from typing import Any, Mapping

import cv2
import numpy as np

from .. import queue
from ..actions import ActionParseError, build_action_prompt, parse_action_response
from ..ollama_client import ActionConfigError, OllamaClient
from . import analyze_item

PROVIDER = "ollama"
PREVIEW_MAX_PX = 2048
JPEG_QUALITY = 90
IMAGE_EXTENSIONS = {
    "jpg", "jpeg", "heic", "heif", "png", "tif", "tiff",
    "arw", "cr2", "cr3", "nef", "dng", "raf", "rw2", "orf", "pef", "srw", "raw",
}
VIDEO_EXTENSIONS = {"mp4", "mov"}
JPEG_EXTENSIONS = {"jpg", "jpeg"}

LOAD_RESOURCE_SQL = (
    "SELECT r.ref AS resource_ref, r.file_extension AS resource_extension, "
    "r.archive AS resource_archive "
    "FROM resource r WHERE r.ref = %s"
)
LOAD_ITEM_SQL = (
    "SELECT i.id AS item_id, i.resource_id, i.event_id, i.review_state, "
    "i.quarantined_at, i.original_filename, i.mime, "
    "b.status AS batch_status, e.status AS event_status "
    "FROM hmcc_item i "
    "LEFT JOIN hmcc_batch b ON b.id = i.batch_id "
    "LEFT JOIN hmcc_event e ON e.id = i.event_id "
    "WHERE i.resource_id = %s"
)
LOAD_PLUGIN_CONFIG_SQL = (
    "SELECT config_json FROM plugins WHERE name = 'hmcc_workspace' LIMIT 1"
)
HIDDEN_CONFIG_KEYS = (
    "hmcc_staging_collection_id",
    "hmcc_quarantine_collection_id",
    "hmcc_review_collection_id",
)
LOAD_HIDDEN_SQL = (
    "SELECT cr.resource FROM collection_resource cr "
    "JOIN collection c ON c.ref = cr.collection "
    "WHERE cr.resource = %s AND (c.name IN ('_Review','_Quarantine')"
)
LOAD_SUGGESTIONS_SQL = (
    "SELECT id, label, status, provider, model, prompt_version, confidence, "
    "frame_time_seconds, evidence_note, analysis_run "
    "FROM hmcc_action_suggestion WHERE resource_id = %s ORDER BY id ASC FOR UPDATE"
)
INSERT_SUGGESTION_SQL = (
    "INSERT INTO hmcc_action_suggestion "
    "(resource_id, label, confidence, provider, model, prompt_version, "
    "frame_time_seconds, evidence_note, status, created_at, analysis_run) "
    "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, 'pending', NOW(), %s)"
)
UPDATE_PENDING_SUGGESTION_SQL = (
    "UPDATE hmcc_action_suggestion SET confidence = %s, frame_time_seconds = %s, "
    "evidence_note = %s, analysis_run = %s WHERE id = %s AND status = 'pending'"
)

__all__ = [
    "ActionConfigError",
    "ActionParseError",
    "PROVIDER",
    "process",
]


# ---------------------------------------------------------------------------
# Media helpers
# ---------------------------------------------------------------------------
def _extension(resource: Mapping[str, Any], item: Mapping[str, Any] | None) -> str:
    ext = str(resource.get("resource_extension") or "").strip().lower().lstrip(".")
    if ext:
        return ext
    if item:
        filename = str(item.get("original_filename") or "")
        if "." in filename:
            return filename.rsplit(".", 1)[-1].strip().lower()
        mime = str(item.get("mime") or "").lower()
        if mime == "video/mp4":
            return "mp4"
        if mime == "video/quicktime":
            return "mov"
        if mime == "image/jpeg":
            return "jpg"
    return ""


def _media_kind(ext: str) -> str | None:
    if ext in VIDEO_EXTENSIONS:
        return "video"
    if ext in IMAGE_EXTENSIONS:
        return "photo"
    return None


def _downscale(image: np.ndarray, max_side: int = PREVIEW_MAX_PX) -> np.ndarray:
    height, width = image.shape[:2]
    longest = max(height, width)
    if longest <= max_side:
        return image
    scale = max_side / float(longest)
    return cv2.resize(
        image,
        (max(1, int(round(width * scale))), max(1, int(round(height * scale)))),
        interpolation=cv2.INTER_AREA,
    )


def _encode_jpeg(image: np.ndarray) -> bytes | None:
    ok, buffer = cv2.imencode(".jpg", image, [cv2.IMWRITE_JPEG_QUALITY, JPEG_QUALITY])
    if not ok:
        return None
    return bytes(buffer.tobytes())


def _decode_jpeg_bytes(data: bytes) -> np.ndarray | None:
    if not data:
        return None
    image = cv2.imdecode(np.frombuffer(data, dtype=np.uint8), cv2.IMREAD_COLOR)
    if image is None or getattr(image, "size", 0) == 0:
        return None
    return image


def _normalize_image_bytes(data: bytes) -> bytes | None:
    image = _decode_jpeg_bytes(data)
    if image is None:
        return None
    return _encode_jpeg(_downscale(image))


def _photo_image_bytes(ctx: Any, resource_id: int, ext: str) -> bytes | None:
    """Load ResourceSpace 2048px preview or JPEG original fallback as JPEG."""
    image: np.ndarray | None = None
    for size in ("scr", "pre"):
        try:
            preview = Path(ctx.storage.preview_path(resource_id, size))
            if preview.is_file():
                image = _decode_jpeg_bytes(preview.read_bytes())
        except Exception:
            image = None
        if image is not None:
            break
    if image is None and ext in JPEG_EXTENSIONS:
        temp_path: Path | None = None
        try:
            temp_path, _ = analyze_item._materialize_original(
                ctx, resource_id, ext
            )
            decoded = cv2.imread(str(temp_path), cv2.IMREAD_COLOR)
            if decoded is not None and getattr(decoded, "size", 0) > 0:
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
    return _encode_jpeg(_downscale(image))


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
            proc = subprocess.run(cmd, capture_output=True, timeout=30, check=False)
        except (OSError, subprocess.SubprocessError):
            continue
        if proc.returncode == 0 and out_path.is_file() and out_path.stat().st_size > 0:
            results.append((float(timestamp), out_path))
    return results


def _frame_times(duration: float, max_frames: int) -> list[float]:
    count = max(1, min(max_frames, max(1, int(math.ceil(duration)))))
    return [
        round(duration * (index + 0.5) / count, 3) for index in range(count)
    ]


def _configured_hidden_collection_ids(cursor: Any) -> list[int]:
    """Read configured hidden collection IDs from hmcc_workspace plugin config.

    Database/query errors propagate (fail-closed) instead of silently treating
    the configured hidden collections as absent; malformed/partial config
    values are ignored safely because the canonical ``_Review``/``_Quarantine``
    hidden collections are always checked separately.
    """
    cursor.execute(LOAD_PLUGIN_CONFIG_SQL)
    row = cursor.fetchone()
    if not row:
        return []
    raw = row.get("config_json") if isinstance(row, dict) else None
    if isinstance(raw, (bytes, bytearray)):
        try:
            raw = raw.decode("utf-8")
        except UnicodeDecodeError:
            return []
    if not isinstance(raw, str) or not raw.strip():
        return []
    try:
        decoded = json.loads(raw)
    except (TypeError, ValueError):
        return []
    if not isinstance(decoded, dict):
        return []
    ids: list[int] = []
    for key in HIDDEN_CONFIG_KEYS:
        value = decoded.get(key)
        if isinstance(value, bool):
            continue
        try:
            collection_id = int(value)
        except (TypeError, ValueError):
            continue
        if collection_id > 0 and collection_id not in ids:
            ids.append(collection_id)
    return ids


# ---------------------------------------------------------------------------
# Job entry point
# ---------------------------------------------------------------------------
def process(job: dict[str, Any], ctx: Any) -> dict[str, Any]:
    """Generate pending action suggestions for one accepted/finalized resource."""
    payload = queue.parse_payload(job)
    try:
        resource_id = int(payload.get("resource_id") or 0)
    except (TypeError, ValueError):
        resource_id = 0
    if resource_id <= 0:
        raise ValueError("suggest_actions payload missing resource_id")

    payload_provider = payload.get("provider")
    if payload_provider not in (None, "", PROVIDER):
        raise ActionConfigError(
            f"unsupported action provider {payload_provider!r}; only 'ollama' is allowed"
        )
    try:
        payload_item_id = int(payload.get("item_id") or 0)
    except (TypeError, ValueError):
        payload_item_id = 0
    try:
        payload_event_id = int(payload.get("event_id") or 0)
    except (TypeError, ValueError):
        payload_event_id = 0

    config = ctx.config
    model = str(getattr(config, "action_model", "") or "").strip()
    if not model:
        raise ActionConfigError(
            "HMCC_ACTION_MODEL is not configured; cannot run suggest_actions"
        )
    endpoint = str(getattr(config, "ollama_url", "") or "").strip()
    prompt_version = (
        str(getattr(config, "action_prompt_version", "v1") or "v1").strip() or "v1"
    )
    try:
        prompt = build_action_prompt(prompt_version)
    except ValueError as exc:
        raise ActionConfigError(str(exc)) from exc
    try:
        max_frames = int(getattr(config, "action_max_frames", 12) or 12)
    except (TypeError, ValueError) as exc:
        raise ActionConfigError("HMCC_ACTION_MAX_FRAMES must be an integer") from exc
    if max_frames <= 0:
        raise ActionConfigError("HMCC_ACTION_MAX_FRAMES must be positive")
    timeout_s = float(getattr(config, "action_timeout_s", 120.0) or 120.0)
    allowed_hosts = tuple(getattr(config, "action_allowed_hosts", ()) or ())
    client = OllamaClient(
        endpoint, model, timeout_s=timeout_s, allowed_hosts=allowed_hosts
    )

    analysis_run = str(uuid.uuid4())
    result: dict[str, Any] = {
        "resource_id": resource_id,
        "item_id": payload_item_id or None,
        "event_id": payload_event_id or None,
        "media_kind": None,
        "provider": PROVIDER,
        "model": model,
        "prompt_version": prompt_version,
        "analysis_run": analysis_run,
        "skipped": False,
        "skip_reason": None,
        "images_processed": 0,
        "frames_processed": 0,
        "labels_detected": 0,
        "labels_pending": 0,
        "created_pending": 0,
        "updated_pending": 0,
        "preserved_approved": 0,
        "preserved_rejected": 0,
        "skipped_labels": [],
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
        # ------------------------------------------------------------------
        # 1. Read-only metadata + eligibility checks (no network/writes)
        # ------------------------------------------------------------------
        cursor.execute(LOAD_RESOURCE_SQL, (resource_id,))
        resource_row = cursor.fetchone()
        if not resource_row:
            return skip("resource_not_found")
        resource_row = dict(resource_row)
        if int(resource_row.get("resource_archive") or 0) != 0:
            return skip("resource_not_active")

        cursor.execute(LOAD_ITEM_SQL, (resource_id,))
        item_row = cursor.fetchone()
        item_row = dict(item_row) if item_row else None
        if item_row is None:
            if payload_item_id > 0:
                return skip("item_not_found")
        else:
            item_pk = int(item_row.get("item_id") or item_row.get("id") or 0)
            result["item_id"] = item_pk
            result["event_id"] = int(item_row.get("event_id") or payload_event_id or 0) or None
            if payload_item_id > 0 and item_pk != payload_item_id:
                return skip("item_not_found")
            event_status = str(item_row.get("event_status") or "")
            batch_status = str(item_row.get("batch_status") or "")
            if event_status == "cancelled":
                return skip("event_cancelled")
            if batch_status == "void":
                return skip("batch_void")
            review_state = str(item_row.get("review_state") or "")
            if review_state == "reject" or item_row.get("quarantined_at") is not None:
                return skip("rejected_or_quarantined")
            if review_state != "keep":
                return skip("not_accepted")

        hidden_ids = _configured_hidden_collection_ids(cursor)
        hidden_sql = LOAD_HIDDEN_SQL
        hidden_params: list[Any] = [resource_id]
        if hidden_ids:
            hidden_sql += " OR cr.collection IN (" + ",".join(["%s"] * len(hidden_ids)) + ")"
            hidden_params.extend(hidden_ids)
        hidden_sql += ") LIMIT 1"
        cursor.execute(hidden_sql, tuple(hidden_params))
        if cursor.fetchone():
            return skip("hidden_collection")

        ext = _extension(resource_row, item_row)
        media_kind = _media_kind(ext)
        if media_kind is None:
            return skip("unsupported_media_type")
        result["media_kind"] = media_kind

        # End the read transaction before slow media/network work.
        try:
            ctx.conn.rollback()
        except Exception:
            pass

        # ------------------------------------------------------------------
        # 2. Media sampling + local Ollama calls (before write transaction)
        # ------------------------------------------------------------------
        entries: list[dict[str, Any]] = []
        if media_kind == "photo":
            image_bytes = _photo_image_bytes(ctx, resource_id, ext)
            if image_bytes is None:
                return skip("photo_preview_unavailable")
            result["images_processed"] = 1
            content = client.chat(prompt, image_bytes)
            parsed = parse_action_response(content)
            entries = [
                {
                    "label": item["label"],
                    "confidence": float(item["confidence"]),
                    "evidence_note": item.get("evidence"),
                    "frame_time_seconds": None,
                }
                for item in parsed
            ]
        else:
            try:
                temp_original, _ = analyze_item._materialize_original(
                    ctx, resource_id, ext
                )
            except Exception:
                return skip("video_original_unavailable")
            probe = analyze_item._ffprobe(temp_original)
            if not probe:
                return skip("video_unreadable")
            duration = _probe_duration_s(probe)
            if duration <= 0:
                return skip("video_no_duration")
            times = _frame_times(duration, max_frames)
            frame_dir = Path(tempfile.mkdtemp(prefix="hmcc-action-frames-"))
            extracted = _sample_video_frames_to_dir(temp_original, times, frame_dir)
            if not extracted:
                return skip("video_no_frames")
            frames: list[tuple[float, bytes]] = []
            for timestamp, frame_path in extracted:
                try:
                    normalized = _normalize_image_bytes(frame_path.read_bytes())
                except OSError:
                    normalized = None
                if normalized is not None:
                    frames.append((round(float(timestamp), 3), normalized))
            if not frames:
                return skip("video_no_frames")

            aggregate: dict[str, dict[str, Any]] = {}
            for frame_time, frame_bytes in frames:
                content = client.chat(prompt, frame_bytes)
                parsed = parse_action_response(content)
                result["frames_processed"] += 1
                for item in parsed:
                    label = item["label"]
                    confidence = float(item["confidence"])
                    current = aggregate.get(label)
                    if current is None or confidence > current["confidence"]:
                        aggregate[label] = {
                            "label": label,
                            "confidence": confidence,
                            "evidence_note": item.get("evidence"),
                            "frame_time_seconds": frame_time,
                        }
            entries = list(aggregate.values())

        result["labels_detected"] = len(entries)

        # ------------------------------------------------------------------
        # 3. Transactional pending persistence (preserve decisions)
        # ------------------------------------------------------------------
        if entries:
            ctx.conn.start_transaction()
            cursor.execute(LOAD_SUGGESTIONS_SQL, (resource_id,))
            existing = [dict(row) for row in cursor.fetchall()]
            approved_labels = {
                str(row.get("label"))
                for row in existing
                if str(row.get("status") or "") == "approved"
            }
            existing_by_key: dict[tuple[str, str, str, str], dict[str, Any]] = {}
            for row in existing:
                key = (
                    str(row.get("label") or ""),
                    str(row.get("provider") or ""),
                    str(row.get("model") or ""),
                    str(row.get("prompt_version") or ""),
                )
                existing_by_key.setdefault(key, row)

            for entry in entries:
                label = entry["label"]
                if label in approved_labels:
                    result["preserved_approved"] += 1
                    result["skipped_labels"].append(label)
                    continue
                key = (label, PROVIDER, model, prompt_version)
                existing_row = existing_by_key.get(key)
                confidence_value = round(float(entry["confidence"]), 4)
                if existing_row is not None:
                    status = str(existing_row.get("status") or "")
                    if status == "rejected":
                        result["preserved_rejected"] += 1
                        result["skipped_labels"].append(label)
                        continue
                    if status == "approved":
                        result["preserved_approved"] += 1
                        result["skipped_labels"].append(label)
                        continue
                    cursor.execute(
                        UPDATE_PENDING_SUGGESTION_SQL,
                        (
                            confidence_value,
                            entry["frame_time_seconds"],
                            entry["evidence_note"],
                            analysis_run,
                            int(existing_row["id"]),
                        ),
                    )
                    result["updated_pending"] += 1
                    result["labels_pending"] += 1
                else:
                    cursor.execute(
                        INSERT_SUGGESTION_SQL,
                        (
                            resource_id,
                            label,
                            confidence_value,
                            PROVIDER,
                            model,
                            prompt_version,
                            entry["frame_time_seconds"],
                            entry["evidence_note"],
                            analysis_run,
                        ),
                    )
                    result["created_pending"] += 1
                    result["labels_pending"] += 1
            ctx.conn.commit()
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
