"""Event-level duplicate/repetitive-shot candidate grouping (spec §5.4 / §6.4).

Covers photos and videos in one event. Candidate groups are advisory only:
they are regenerated on each run, kept in ``hmcc_duplicate_run``,
``hmcc_duplicate_group`` and ``hmcc_duplicate_member``, and never touch
``hmcc_item.review_state`` or any human decision. Core ResourceSpace tables and
files are read-only.

Representations
---------------
* An item is a mapping with ``id`` (hmcc_item.id), ``captured_at`` (naive DB
  datetime or ISO string, already adjusted by the batch clock offset),
  optional ``duration_s`` (or ``flags_json['video']['duration']`` for videos)
  and optional ``event_id``.
* A vector representation is either a single vector (photo) or a sequence of
  frame vectors (video). Photo items therefore carry ``[vector]``; videos carry
  ``[frame_vector_1, frame_vector_2, ...]``.
* ``item_similarity`` compares all frame pairs with cosine similarity and
  aggregates with ``max`` by default (or ``mean`` when configured). Photo/photo
  is the plain cosine; photo/video is the best matching sampled frame; and
  video/video is the max (or mean) pairwise frame similarity.
* Zero/empty/mismatched vectors safely return 0.0 and all results are clamped
  to [-1, 1].

Time rule
---------
An edge requires BOTH visual similarity >= ``dup_cosine_threshold`` AND
capture-time proximity within ``dup_time_window_s``. Photos have zero duration.
Videos have their span ``[captured_at, captured_at + duration]``; two items are
eligible when either start is within the window of the other start, or when
the video span overlaps or falls within the window of the other item's span.
Items without ``captured_at`` are never time-grouped (no arbitrary fallback).
Groups never cross event boundaries.

Large/chained components
------------------------
Small connected components become candidate groups as-is. Components larger
than ``dup_max_group_size`` are split deterministically into cliques of at most
that size; items that cannot join a clique are left ungrouped. This trades a
few missed duplicates for avoiding huge false-positive chains.
"""
from __future__ import annotations

import hashlib
import json
import math
import uuid
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Callable, Iterable, Mapping, Sequence
from urllib.error import HTTPError, URLError
from urllib.request import Request

import cv2
import numpy as np

from .. import queue
from ..local_http import build_safe_opener, validate_local_endpoint


def _analyze_module():
    """Lazy import avoids jobs/__init__ <-> analyze_item <-> group_duplicates cycle."""
    from . import analyze_item

    return analyze_item

# ---------------------------------------------------------------------------
# SQL (hmcc_* writes only; resource_clip_vector is read-only)
# ---------------------------------------------------------------------------
LOAD_ITEMS_SQL = (
    "SELECT i.id AS item_id, i.id, i.resource_id, i.event_id, i.batch_id, "
    "i.original_filename, i.mime, i.captured_at, i.review_state, i.flags_json, "
    "b.card_label AS card_label, r.file_extension AS resource_extension "
    "FROM hmcc_item i "
    "LEFT JOIN hmcc_batch b ON b.id = i.batch_id "
    "LEFT JOIN resource r ON r.ref = i.resource_id "
    "WHERE i.event_id = %s AND i.review_state IN ('pending','keep') "
    "ORDER BY i.id ASC"
)

LOAD_CLIP_VECTORS_SQL = (
    "SELECT ref, resource, frame_number, is_text, vector_blob "
    "FROM resource_clip_vector "
    "WHERE resource = %s AND is_text = 0 "
    "ORDER BY ref ASC"
)

DELETE_MEMBERS_SQL = (
    "DELETE FROM hmcc_duplicate_member "
    "WHERE group_id IN ("
    "SELECT id FROM hmcc_duplicate_group WHERE event_id = %s"
    ")"
)
DELETE_GROUPS_SQL = "DELETE FROM hmcc_duplicate_group WHERE event_id = %s"
INSERT_RUN_SQL = (
    "INSERT INTO hmcc_duplicate_run (event_id, run_key, created_at) "
    "VALUES (%s, %s, NOW())"
)
INSERT_GROUP_SQL = (
    "INSERT INTO hmcc_duplicate_group (event_id, run_id, created_at) "
    "VALUES (%s, %s, NOW())"
)
INSERT_MEMBER_SQL = (
    "INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) "
    "VALUES (%s, %s, %s)"
)


# ---------------------------------------------------------------------------
# Pure helpers
# ---------------------------------------------------------------------------
def _is_number(value: Any) -> bool:
    return isinstance(value, (int, float, np.integer, np.floating)) and not isinstance(
        value, bool
    )


def _as_float_vector(value: Any) -> np.ndarray:
    try:
        arr = np.asarray(value, dtype=np.float64).ravel()
    except (TypeError, ValueError):
        return np.empty(0, dtype=np.float64)
    if arr.size == 0:
        return np.empty(0, dtype=np.float64)
    if not np.all(np.isfinite(arr)):
        return np.empty(0, dtype=np.float64)
    return arr


def _coerce_vector_list(value: Any) -> list[np.ndarray]:
    """Normalize a photo vector or video frame-vector list to np arrays."""
    if value is None:
        return []
    if isinstance(value, Mapping):
        for key in ("vectors", "frame_vectors", "vector"):
            if key in value and value.get(key) is not None:
                return _coerce_vector_list(value.get(key))
        return []
    if isinstance(value, np.ndarray):
        if value.ndim == 1:
            vec = _as_float_vector(value)
            return [vec] if vec.size else []
        if value.ndim == 2:
            rows: list[np.ndarray] = []
            for row in value:
                vec = _as_float_vector(row)
                if vec.size:
                    rows.append(vec)
            return rows
        return []
    if isinstance(value, (list, tuple)):
        if len(value) == 0:
            return []
        if all(_is_number(v) for v in value):
            vec = _as_float_vector(value)
            return [vec] if vec.size else []
        rows = []
        for entry in value:
            if entry is None:
                continue
            nested = _coerce_vector_list(entry)
            rows.extend(nested)
        return rows
    # Generic sequence other than str/bytes.
    if isinstance(value, Sequence) and not isinstance(value, (str, bytes, bytearray)):
        return _coerce_vector_list(list(value))
    return []


def cosine_similarity(a: Any, b: Any) -> float:
    """Cosine similarity clamped to [-1, 1]; zero/empty/mismatch -> 0.0."""
    va = _as_float_vector(a)
    vb = _as_float_vector(b)
    if va.size == 0 or vb.size == 0 or va.size != vb.size:
        return 0.0
    na = float(np.linalg.norm(va))
    nb = float(np.linalg.norm(vb))
    if na == 0.0 or nb == 0.0 or not math.isfinite(na) or not math.isfinite(nb):
        return 0.0
    value = float(np.dot(va, vb) / (na * nb))
    if not math.isfinite(value):
        return 0.0
    return float(max(-1.0, min(1.0, value)))


def item_similarity(a: Any, b: Any, *, aggregate: str = "max") -> float:
    """Visual similarity between a photo vector or video frame-vector item.

    Both arguments may be raw vector representations or item dicts carrying
    ``vectors`` / ``vector`` / ``frame_vectors``. Frame pairs are aggregated
    with ``"max"`` (default) or ``"mean"``. Missing/zero vectors yield 0.0.
    """
    mode = str(aggregate or "max").strip().lower()
    if mode not in ("max", "mean"):
        raise ValueError(f"unsupported frame aggregate: {aggregate!r}")
    va = _coerce_vector_list(a)
    vb = _coerce_vector_list(b)
    if not va or not vb:
        return 0.0
    values = [cosine_similarity(x, y) for x in va for y in vb]
    if not values:
        return 0.0
    result = max(values) if mode == "max" else float(sum(values) / len(values))
    if not math.isfinite(result):
        return 0.0
    return float(max(-1.0, min(1.0, result)))


def _parse_capture_ts(value: Any) -> float | None:
    if value is None:
        return None
    if isinstance(value, datetime):
        dt = value
    else:
        text = str(value).strip()
        if not text:
            return None
        try:
            dt = datetime.fromisoformat(text.replace("Z", "+00:00"))
        except ValueError:
            return None
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=timezone.utc)
    return dt.timestamp()


def _parse_flags_json(value: Any) -> dict[str, Any]:
    if isinstance(value, Mapping):
        return dict(value)
    if isinstance(value, (bytes, bytearray)):
        value = value.decode("utf-8", errors="replace")
    if isinstance(value, str) and value.strip():
        try:
            decoded = json.loads(value)
        except (TypeError, ValueError):
            return {}
        return decoded if isinstance(decoded, dict) else {}
    return {}


def item_duration_s(item: Mapping[str, Any]) -> float:
    """Video duration in seconds from item metadata/flags (0 when absent)."""
    raw: Any = item.get("duration_s")
    if raw is None:
        raw = item.get("duration")
    if raw is None:
        flags = _parse_flags_json(item.get("flags_json"))
        video = flags.get("video")
        if isinstance(video, Mapping):
            raw = video.get("duration")
    try:
        value = float(raw)
    except (TypeError, ValueError):
        return 0.0
    if not math.isfinite(value) or value < 0:
        return 0.0
    return value


def _item_id(item: Mapping[str, Any]) -> int | None:
    raw = item.get("id")
    if raw is None:
        raw = item.get("item_id")
    if raw is None:
        return None
    try:
        return int(raw)
    except (TypeError, ValueError):
        return None


def _item_event_id(item: Mapping[str, Any]) -> int | None:
    raw = item.get("event_id")
    if raw is None:
        return None
    try:
        return int(raw)
    except (TypeError, ValueError):
        return None


def time_eligible(a: Mapping[str, Any], b: Mapping[str, Any], time_window_s: float) -> bool:
    """True when capture starts/spans fall within the configured time window."""
    start_a = _parse_capture_ts(a.get("captured_at"))
    start_b = _parse_capture_ts(b.get("captured_at"))
    if start_a is None or start_b is None:
        return False
    window = max(0.0, float(time_window_s or 0))
    dur_a = max(0.0, item_duration_s(a))
    dur_b = max(0.0, item_duration_s(b))
    # Intervals expanded by the window overlap iff both bounds hold.
    return (
        start_a <= start_b + dur_b + window + 1e-9
        and start_b <= start_a + dur_a + window + 1e-9
    )


def hamming_distance(a: int, b: int) -> int:
    return int(a ^ b).bit_count()


def dhash_from_image(image: Any, hash_size: int = 8) -> int:
    """64-bit difference hash of a BGR/grayscale image (optional corroboration)."""
    arr = np.asarray(image)
    if arr.ndim == 3:
        gray = cv2.cvtColor(arr, cv2.COLOR_BGR2GRAY)
    elif arr.ndim == 2:
        gray = arr.astype(np.uint8)
    else:
        raise ValueError("image must be 2D or 3D")
    resized = cv2.resize(
        gray, (hash_size + 1, hash_size), interpolation=cv2.INTER_AREA
    )
    diff = resized[:, 1:] > resized[:, :-1]
    value = 0
    for bit in diff.flatten():
        value = (value << 1) | int(bool(bit))
    return value


def _item_vectors(item: Mapping[str, Any]) -> Any:
    for key in ("vectors", "frame_vectors", "vector"):
        if key in item and item.get(key) is not None:
            return item.get(key)
    return None


def build_edges(
    items: Iterable[Mapping[str, Any]],
    vectors: Mapping[int, Any] | None,
    *,
    cosine_threshold: float,
    time_window_s: float,
    frame_aggregate: str = "max",
    hashes: Mapping[int, int] | None = None,
    hash_max_distance: int | None = None,
) -> list[tuple[int, int, float]]:
    """Build deterministic candidate edges ``(item_a, item_b, similarity)``.

    ``item_a < item_b`` and output is sorted by ids. An edge requires visual
    cosine >= ``cosine_threshold``, time eligibility within ``time_window_s``,
    same event (when event ids are present), and — only when
    ``hash_max_distance`` is not None — available dHash values within that
    Hamming distance.
    """
    by_id: dict[int, Mapping[str, Any]] = {}
    for item in items:
        item_id = _item_id(item)
        if item_id is None:
            continue
        by_id.setdefault(item_id, item)
    ids = sorted(by_id)
    vector_map = vectors or {}
    threshold = float(cosine_threshold)
    window = float(time_window_s)
    edges: list[tuple[int, int, float]] = []

    for i, id_a in enumerate(ids):
        item_a = by_id[id_a]
        for id_b in ids[i + 1 :]:
            item_b = by_id[id_b]
            event_a = _item_event_id(item_a)
            event_b = _item_event_id(item_b)
            if event_a is not None and event_b is not None and event_a != event_b:
                continue
            if not time_eligible(item_a, item_b, window):
                continue

            vec_a = (
                vector_map[id_a]
                if id_a in vector_map
                else _item_vectors(item_a)
            )
            vec_b = (
                vector_map[id_b]
                if id_b in vector_map
                else _item_vectors(item_b)
            )
            if not _coerce_vector_list(vec_a) or not _coerce_vector_list(vec_b):
                continue

            if hash_max_distance is not None:
                hash_map = hashes or {}
                hash_a = hash_map.get(id_a)
                hash_b = hash_map.get(id_b)
                if hash_a is None or hash_b is None:
                    continue
                if hamming_distance(int(hash_a), int(hash_b)) > int(hash_max_distance):
                    continue

            similarity = item_similarity(vec_a, vec_b, aggregate=frame_aggregate)
            if math.isfinite(similarity) and similarity >= threshold:
                edges.append((id_a, id_b, similarity))

    edges.sort(key=lambda edge: (edge[0], edge[1]))
    return edges


def connected_components(
    item_ids: Iterable[int],
    edges: Iterable[Sequence[Any]],
) -> list[list[int]]:
    """Deterministic connected components of the candidate graph."""
    ids = sorted({int(item_id) for item_id in item_ids})
    parent = {item_id: item_id for item_id in ids}

    def find(node: int) -> int:
        while parent[node] != node:
            parent[node] = parent[parent[node]]
            node = parent[node]
        return node

    def union(a: int, b: int) -> None:
        ra, rb = find(a), find(b)
        if ra != rb:
            if ra < rb:
                parent[rb] = ra
            else:
                parent[ra] = rb

    for edge in edges:
        if len(edge) < 2:
            continue
        a, b = int(edge[0]), int(edge[1])
        if a in parent and b in parent:
            union(a, b)

    groups: dict[int, list[int]] = {}
    for item_id in ids:
        groups.setdefault(find(item_id), []).append(item_id)
    return sorted((sorted(members) for members in groups.values()), key=lambda g: g[0])


def limit_large_components(
    components: Iterable[Iterable[int]],
    edges: Iterable[Sequence[Any]],
    max_group_size: int,
) -> list[list[int]]:
    """Return deterministic candidate groups (size >= 2, <= max_group_size).

    Small components are kept intact. Oversized components are conservatively
    partitioned into cliques (every pair must be an edge), greedily anchored on
    the lowest item id, so false chains cannot blow up a group. Leftover
    singletons are dropped.
    """
    limit = int(max_group_size or 0)
    if limit < 2:
        return []
    adjacency: set[frozenset[int]] = set()
    for edge in edges:
        if len(edge) < 2:
            continue
        a, b = int(edge[0]), int(edge[1])
        adjacency.add(frozenset((a, b)))

    groups: list[list[int]] = []
    for component in components:
        members = sorted({int(x) for x in component})
        if len(members) < 2:
            continue
        if len(members) <= limit:
            groups.append(members)
            continue
        remaining = members[:]
        while remaining:
            anchor = remaining[0]
            clique = [anchor]
            for candidate in remaining[1:]:
                if len(clique) >= limit:
                    break
                if all(
                    frozenset((candidate, other)) in adjacency for other in clique
                ):
                    clique.append(candidate)
            if len(clique) >= 2:
                groups.append(sorted(clique))
            chosen = set(clique)
            remaining = [item_id for item_id in remaining if item_id not in chosen]
    groups.sort(key=lambda group: tuple(group))
    return groups


def member_similarity_scores(
    group: Sequence[int],
    vectors: Mapping[int, Any],
    *,
    frame_aggregate: str = "max",
) -> dict[int, float]:
    """Per-member similarity = max cosine to any other member in the group."""
    ids = sorted(int(x) for x in group)
    scores: dict[int, float] = {}
    for item_id in ids:
        best = 0.0
        for other in ids:
            if other == item_id:
                continue
            sim = item_similarity(
                vectors.get(item_id), vectors.get(other), aggregate=frame_aggregate
            )
            if sim > best:
                best = sim
        scores[item_id] = round(float(max(-1.0, min(1.0, best))), 4)
    return scores


# ---------------------------------------------------------------------------
# CLIP service + video frame helpers (impure I/O kept out of pure helpers)
# ---------------------------------------------------------------------------
def request_clip_vector(
    image_bytes: bytes,
    *,
    clip_url: str,
    timeout: float = 30.0,
    filename: str = "frame.jpg",
    allowed_hosts: Iterable[str] = (),
    resolver: Callable[[str], Iterable[str]] | None = None,
    opener: Callable[..., Any] | None = None,
) -> list[float]:
    """POST an image to the local CLIP service ``/vector`` endpoint.

    The endpoint is fail-closed validated (local/private host only; see
    ``local_http``) before any network call. Privacy/config errors raise
    ``LocalEndpointError`` (non-transient); network/HTTP/response errors raise
    ``RuntimeError`` so the queue retries.
    """
    if not clip_url:
        raise RuntimeError("CLIP service URL is not configured")
    endpoint = validate_local_endpoint(
        clip_url, service="CLIP", allowed_hosts=allowed_hosts, resolver=resolver
    )
    url = endpoint + "/vector"
    boundary = "----hmcc" + uuid.uuid4().hex
    body = b"".join(
        [
            f"--{boundary}\r\n".encode("ascii"),
            (
                f'Content-Disposition: form-data; name="image"; '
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
        service="CLIP", redirect_error=RuntimeError
    )
    try:
        with open_fn(req, timeout=float(timeout or 30.0)) as response:
            status = int(getattr(response, "status", 200))
            raw = response.read()
    except HTTPError as exc:
        raise RuntimeError(f"CLIP vector request failed: HTTP {exc.code}") from exc
    except (URLError, OSError, ValueError) as exc:
        raise RuntimeError(f"CLIP vector request failed: {exc}") from exc
    if status != 200 or not raw:
        raise RuntimeError(f"CLIP vector request failed: HTTP {status}")
    try:
        decoded = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, ValueError) as exc:
        raise RuntimeError("CLIP vector response is not valid JSON") from exc
    if not isinstance(decoded, list) or not decoded:
        raise RuntimeError("CLIP vector response is not a non-empty list")
    try:
        vector = [float(v) for v in decoded]
    except (TypeError, ValueError) as exc:
        raise RuntimeError("CLIP vector response contains non-numeric values") from exc
    if not all(math.isfinite(v) for v in vector):
        raise RuntimeError("CLIP vector response contains non-finite values")
    return vector


class _VideoSkip(Exception):
    """Permanent per-item video/media failure: skip item, do not retry event."""

    def __init__(self, reason: str):
        super().__init__(reason)
        self.reason = reason


def _encode_jpeg_frame(frame: np.ndarray) -> bytes:
    ok, buffer = cv2.imencode(".jpg", frame, [cv2.IMWRITE_JPEG_QUALITY, 90])
    if not ok:
        raise _VideoSkip("video_frame_encode_failed")
    return bytes(buffer.tobytes())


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


def _evenly_spaced(values: Sequence[Any], count: int) -> list[Any]:
    values = list(values)
    if not values or count <= 0:
        return []
    if len(values) <= count:
        return values
    if count == 1:
        return [values[len(values) // 2]]
    indices = sorted(
        {
            int(round(i * (len(values) - 1) / (count - 1)))
            for i in range(count)
        }
    )
    return [values[index] for index in indices]


def _decode_blob(blob: Any) -> np.ndarray | None:
    if blob is None:
        return None
    if isinstance(blob, memoryview):
        blob = blob.tobytes()
    if isinstance(blob, bytearray):
        blob = bytes(blob)
    if not isinstance(blob, (bytes, str)):
        return None
    if isinstance(blob, str):
        blob = blob.encode("latin1")
    if not blob or len(blob) % 4 != 0:
        return None
    try:
        vector = np.frombuffer(blob, dtype="<f4").astype(np.float64)
    except (TypeError, ValueError):
        return None
    if vector.size == 0 or not np.all(np.isfinite(vector)):
        return None
    return vector


def _extension_for_item(row: Mapping[str, Any]) -> str:
    ext = str(row.get("resource_extension") or "").strip().lower().lstrip(".")
    if ext:
        return ext
    filename = str(row.get("original_filename") or "")
    if "." in filename:
        return filename.rsplit(".", 1)[-1].strip().lower()
    mime = str(row.get("mime") or "").lower()
    if mime in ("video/mp4",):
        return "mp4"
    if mime in ("video/quicktime",):
        return "mov"
    if mime in ("image/jpeg",):
        return "jpg"
    return ""


def _media_kind(ext: str) -> str:
    analyze_module = _analyze_module()
    if ext in analyze_module.VIDEO_EXTENSIONS:
        return "video"
    if ext in analyze_module.IMAGE_EXTENSIONS:
        return "image"
    return "image"


def _load_clip_rows(cursor: Any, resource_id: int) -> list[dict[str, Any]]:
    cursor.execute(LOAD_CLIP_VECTORS_SQL, (int(resource_id),))
    return [dict(row) for row in cursor.fetchall()]


def _video_frame_vectors(rows: list[dict[str, Any]], max_frames: int) -> list[np.ndarray]:
    frame_rows = [row for row in rows if row.get("frame_number") is not None]
    frame_rows.sort(
        key=lambda row: (
            int(row.get("frame_number") or 0),
            int(row.get("ref") or 0),
        )
    )
    vectors: list[np.ndarray] = []
    for row in frame_rows:
        vector = _decode_blob(row.get("vector_blob"))
        if vector is not None:
            vectors.append(vector)
    return _evenly_spaced(vectors, max_frames)


def _photo_vector(rows: list[dict[str, Any]]) -> np.ndarray | None:
    for row in sorted(rows, key=lambda r: int(r.get("ref") or 0)):
        if row.get("frame_number") is not None:
            continue
        vector = _decode_blob(row.get("vector_blob"))
        if vector is not None:
            return vector
    return None


def _prepare_video_vectors(
    ctx: Any,
    item: Mapping[str, Any],
    ext: str,
    cursor: Any,
    temp_paths: list[Path],
) -> tuple[list[np.ndarray], float]:
    """Load stored frame vectors or sample frames and call local CLIP.

    Permanent per-item media problems (missing original, ffprobe/ffmpeg
    failure, no duration, no frames) raise ``_VideoSkip`` so the event skips
    that item with a diagnostic. Local CLIP/network/HTTP failures propagate as
    ``RuntimeError`` so the queue retries and the transaction rolls back.
    """
    analyze_module = _analyze_module()
    config = ctx.config
    resource_id = int(item["resource_id"])
    max_frames = max(1, int(getattr(config, "dup_video_frames", 8) or 8))
    rows = _load_clip_rows(cursor, resource_id)
    stored = _video_frame_vectors(rows, max_frames)
    duration = item_duration_s(item)

    if stored:
        if duration <= 0:
            # Duration from probe when metadata/flags lacked it; keep start-only
            # proximity if probing is unavailable rather than failing grouping.
            try:
                temp_path, _ = analyze_module._materialize_original(
                    ctx, resource_id, ext
                )
                temp_paths.append(temp_path)
                probe = analyze_module._ffprobe(temp_path)
                if probe:
                    duration = _probe_duration_s(probe)
            except Exception:
                duration = 0.0
        return stored, duration

    # No stored frame vectors: materialize read-only original, ffmpeg sample
    # evenly spaced frames and request embeddings from the local CLIP service.
    try:
        temp_path, _ = analyze_module._materialize_original(ctx, resource_id, ext)
    except Exception as exc:
        raise _VideoSkip("video_original_unavailable") from exc
    temp_paths.append(temp_path)
    probe = analyze_module._ffprobe(temp_path)
    if not probe:
        raise _VideoSkip("video_unreadable")
    probed_duration = _probe_duration_s(probe)
    if probed_duration > 0:
        duration = probed_duration
    if duration <= 0:
        raise _VideoSkip("video_no_duration")
    try:
        frames = analyze_module._sample_video_frames(temp_path, duration, max_frames)
    except Exception as exc:
        raise _VideoSkip("video_frame_sampling_failed") from exc
    if not frames:
        raise _VideoSkip("video_no_frames")
    frames = frames[:max_frames]
    vectors: list[np.ndarray] = []
    for frame in frames:
        image_bytes = _encode_jpeg_frame(frame)
        # Transient CLIP/network/HTTP errors intentionally propagate.
        vector = request_clip_vector(
            image_bytes,
            clip_url=str(getattr(config, "clip_url", "")),
            timeout=float(getattr(config, "clip_timeout_s", 30.0) or 30.0),
            filename="frame.jpg",
            allowed_hosts=tuple(getattr(config, "clip_allowed_hosts", ()) or ()),
        )
        vectors.append(np.asarray(vector, dtype=np.float64))
    if not vectors:
        raise _VideoSkip("video_no_frames")
    return vectors, duration


def _decode_image_file(path: Path) -> np.ndarray | None:
    try:
        image = cv2.imread(str(path), cv2.IMREAD_COLOR)
    except Exception:
        return None
    return image if image is not None and image.size > 0 else None


def _compute_item_hashes(ctx: Any, items: list[dict[str, Any]]) -> dict[int, int]:
    """Optional dHash of a local preview (read-only), with JPEG fallback."""
    hashes: dict[int, int] = {}
    for item in items:
        item_id = _item_id(item)
        if item_id is None:
            continue
        try:
            image = None
            for size in ("scr", "pre"):
                preview = ctx.storage.preview_path(int(item["resource_id"]), size)
                if preview is not None and Path(preview).is_file():
                    image = _decode_image_file(Path(preview))
                    if image is not None:
                        break
            if image is None:
                ext = _extension_for_item(item)
                if ext in ("jpg", "jpeg"):
                    temp_path: Path | None = None
                    try:
                        temp_path, _ = _analyze_module()._materialize_original(
                            ctx, int(item["resource_id"]), ext
                        )
                        decoded = _decode_image_file(temp_path)
                        if decoded is not None and decoded.size > 0:
                            image = decoded
                    finally:
                        if temp_path is not None:
                            temp_path.unlink(missing_ok=True)
            if image is not None:
                hashes[item_id] = dhash_from_image(image)
        except Exception:
            continue
    return hashes


def _persist_run(
    cursor: Any,
    *,
    event_id: int,
    groups: list[list[int]],
    vectors: Mapping[int, Any],
    frame_aggregate: str,
    run_key: str,
) -> tuple[int, list[dict[str, Any]]]:
    """Replace event candidate groups and record a new run."""
    cursor.execute(DELETE_MEMBERS_SQL, (event_id,))
    cursor.execute(DELETE_GROUPS_SQL, (event_id,))
    cursor.execute(INSERT_RUN_SQL, (event_id, run_key))
    run_id = getattr(cursor, "lastrowid", None)
    if not run_id:
        cursor.execute("SELECT LAST_INSERT_ID() AS id")
        row = cursor.fetchone()
        run_id = int(row["id"]) if row else 0
    if not run_id:
        raise RuntimeError("failed to insert hmcc_duplicate_run")
    run_id = int(run_id)

    persisted_groups: list[dict[str, Any]] = []
    for group in sorted(groups, key=lambda g: tuple(sorted(int(x) for x in g))):
        member_ids = sorted(int(x) for x in group)
        scores = member_similarity_scores(
            member_ids, vectors, frame_aggregate=frame_aggregate
        )
        cursor.execute(INSERT_GROUP_SQL, (event_id, run_id))
        group_id = getattr(cursor, "lastrowid", None)
        if not group_id:
            cursor.execute("SELECT LAST_INSERT_ID() AS id")
            row = cursor.fetchone()
            group_id = int(row["id"]) if row else 0
        if not group_id:
            raise RuntimeError("failed to insert hmcc_duplicate_group")
        group_id = int(group_id)
        for item_id in member_ids:
            cursor.execute(
                INSERT_MEMBER_SQL,
                (group_id, item_id, float(scores[item_id])),
            )
        persisted_groups.append(
            {"group_id": group_id, "item_ids": member_ids, "scores": scores}
        )
    return run_id, persisted_groups


def _run_key(
    event_id: int,
    groups: list[list[int]],
    vectors: Mapping[int, Any],
    *,
    cosine_threshold: float,
    time_window_s: float,
    frame_aggregate: str,
    max_group_size: int,
) -> str:
    canonical_groups = []
    for group in sorted(groups, key=lambda g: tuple(sorted(int(x) for x in g))):
        member_ids = sorted(int(x) for x in group)
        scores = member_similarity_scores(
            member_ids, vectors, frame_aggregate=frame_aggregate
        )
        canonical_groups.append(
            {
                "items": member_ids,
                "scores": {str(k): scores[k] for k in member_ids},
            }
        )
    canonical = json.dumps(
        {
            "event_id": int(event_id),
            "cosine_threshold": float(cosine_threshold),
            "time_window_s": float(time_window_s),
            "frame_aggregate": frame_aggregate,
            "max_group_size": int(max_group_size),
            "groups": canonical_groups,
        },
        ensure_ascii=True,
        sort_keys=True,
        separators=(",", ":"),
    )
    # Deterministic content hash over event id + thresholds + sorted groups and
    # member scores. Identical reruns store the identical run_key; run_id is the
    # unique per-run identifier.
    return hashlib.sha256(canonical.encode("utf-8")).hexdigest()[:64]


# ---------------------------------------------------------------------------
# Job entry point
# ---------------------------------------------------------------------------
def process(job: dict[str, Any], ctx: Any) -> dict[str, Any]:
    """Recompute advisory duplicate candidate groups for one event."""
    payload = queue.parse_payload(job)
    try:
        event_id = int(payload.get("event_id") or 0)
    except (TypeError, ValueError):
        event_id = 0
    if event_id <= 0:
        raise ValueError("group_duplicates payload missing event_id")

    config = ctx.config
    cosine_threshold = float(getattr(config, "dup_cosine_threshold", 0.85))
    time_window_s = float(getattr(config, "dup_time_window_s", 15))
    frame_aggregate = (
        str(getattr(config, "dup_frame_aggregate", "max") or "max").strip().lower()
    )
    if frame_aggregate not in ("max", "mean"):
        raise ValueError(f"unsupported dup_frame_aggregate: {frame_aggregate!r}")
    max_group_size = int(getattr(config, "dup_max_group_size", 8) or 8)
    hash_enabled = bool(getattr(config, "dup_hash_corroborate", False))

    temp_paths: list[Path] = []
    cursor = ctx.conn.cursor(dictionary=True)
    try:
        ctx.conn.start_transaction()
        cursor.execute(LOAD_ITEMS_SQL, (event_id,))
        rows = [dict(row) for row in cursor.fetchall()]
        rows.sort(key=lambda row: int(row.get("id") or row.get("item_id") or 0))

        items: list[dict[str, Any]] = []
        vectors: dict[int, Any] = {}
        skipped_missing_time = 0
        skipped_missing_vectors = 0
        skipped_unreadable_video = 0

        for row in rows:
            item_id = int(row.get("id") or row.get("item_id"))
            row = dict(row)
            row["id"] = item_id
            if row.get("event_id") is None:
                row["event_id"] = event_id
            ext = _extension_for_item(row)
            kind = _media_kind(ext)

            # Missing capture time is never time-grouped arbitrarily; skip
            # before vectors (so video sampling is not wasted).
            if _parse_capture_ts(row.get("captured_at")) is None:
                skipped_missing_time += 1
                continue

            if kind == "video":
                try:
                    frame_vectors, probed_duration = _prepare_video_vectors(
                        ctx, row, ext, cursor, temp_paths
                    )
                except _VideoSkip:
                    skipped_unreadable_video += 1
                    continue
                if item_duration_s(row) <= 0 and probed_duration > 0:
                    row["duration_s"] = probed_duration
                vectors[item_id] = frame_vectors
            else:
                clip_rows = _load_clip_rows(cursor, int(row["resource_id"]))
                vector = _photo_vector(clip_rows)
                if vector is None:
                    skipped_missing_vectors += 1
                    continue
                vectors[item_id] = [vector]

            items.append(row)

        hashes: dict[int, int] | None = None
        hash_max_distance: int | None = None
        if hash_enabled:
            hashes = _compute_item_hashes(ctx, items)
            hash_max_distance = int(getattr(config, "dup_hash_max_distance", 10))

        edges = build_edges(
            items,
            vectors,
            cosine_threshold=cosine_threshold,
            time_window_s=time_window_s,
            frame_aggregate=frame_aggregate,
            hashes=hashes,
            hash_max_distance=hash_max_distance,
        )
        components = connected_components([_item_id(i) for i in items], edges)
        candidate_components = [c for c in components if len(c) >= 2]
        split_components = sum(1 for c in candidate_components if len(c) > max(2, max_group_size))
        groups = limit_large_components(
            candidate_components, edges, max(2, max_group_size)
        )
        groups = sorted(groups, key=lambda g: tuple(sorted(int(x) for x in g)))

        run_key = _run_key(
            event_id,
            groups,
            vectors,
            cosine_threshold=cosine_threshold,
            time_window_s=time_window_s,
            frame_aggregate=frame_aggregate,
            max_group_size=max(2, max_group_size),
        )
        run_id, persisted_groups = _persist_run(
            cursor,
            event_id=event_id,
            groups=groups,
            vectors=vectors,
            frame_aggregate=frame_aggregate,
            run_key=run_key,
        )
        ctx.conn.commit()

        members = sum(len(group["item_ids"]) for group in persisted_groups)
        skipped = (
            skipped_missing_time
            + skipped_missing_vectors
            + skipped_unreadable_video
        )
        return {
            "event_id": event_id,
            "run_id": run_id,
            "run_key": run_key,
            "groups": len(persisted_groups),
            "members": members,
            "items": len(rows),
            "items_with_vectors": len(vectors),
            "edges": len(edges),
            "skipped": skipped,
            "skipped_missing_vectors": skipped_missing_vectors,
            "skipped_missing_time": skipped_missing_time,
            "skipped_unreadable_video": skipped_unreadable_video,
            "split_components": split_components,
            "group_ids": [group["group_id"] for group in persisted_groups],
        }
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
        for temp_path in temp_paths:
            try:
                Path(temp_path).unlink(missing_ok=True)
            except OSError:
                pass


# ---------------------------------------------------------------------------
# Recompute trigger used by analysis / clock-offset changes
# ---------------------------------------------------------------------------
def recompute_if_needed(
    event_id: int,
    conn: Any | None = None,
    *,
    reason: str | None = None,
    priority: int = 50,
    max_attempts: int = 3,
    config: Any | None = None,
) -> str:
    """Enqueue a deduped ``group_duplicates`` job (requeues terminal jobs).

    ``recompute_if_needed(event_id)`` opens and closes its own worker DB
    connection from the environment when ``conn`` is omitted. When a caller
    passes an existing ``conn`` (e.g. ``analyze_item`` inside its item
    transaction, or an offset update), the upsert participates in that
    transaction and the caller commits/rolls back.
    """
    try:
        event_pk = int(event_id)
    except (TypeError, ValueError) as exc:
        raise ValueError("event_id must be a positive integer") from exc
    if event_pk <= 0:
        raise ValueError("event_id must be a positive integer")
    payload: dict[str, Any] = {"event_id": event_pk}
    if reason:
        payload["reason"] = str(reason)
    dedupe_key = f"group_duplicates:{event_pk}"

    if conn is not None:
        queue.enqueue_job(
            conn,
            "group_duplicates",
            payload,
            dedupe_key,
            priority=priority,
            max_attempts=max_attempts,
        )
        return dedupe_key

    from .. import db
    from ..config import Config

    own_conn = db.connect(config or Config.from_env())
    try:
        queue.enqueue_job(
            own_conn,
            "group_duplicates",
            payload,
            dedupe_key,
            priority=priority,
            max_attempts=max_attempts,
        )
        own_conn.commit()
    except Exception:
        try:
            own_conn.rollback()
        except Exception:
            pass
        raise
    finally:
        try:
            own_conn.close()
        except Exception:
            pass
    return dedupe_key
