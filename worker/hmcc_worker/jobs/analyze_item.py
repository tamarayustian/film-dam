"""Required pre-review item analysis (spec §6.3).

Reads the original capture and ResourceSpace previews read-only, extracts the
capture timestamp and advisory technical QC hints, and writes ONLY the
``hmcc_item`` analysis columns plus an event-level ``group_duplicates``
``hmcc_job`` upsert. ResourceSpace core tables/fields/files are never mutated,
and ``review_state`` is never touched.
"""
from __future__ import annotations

import errno
import json
import os
import re
import shutil
import subprocess
import tempfile
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

import cv2
import numpy as np

from .. import queue
from . import group_duplicates

DEFAULT_TIMEZONE = "Asia/Hong_Kong"
VIDEO_EXTENSIONS = {"mp4", "mov"}
RAW_EXTENSIONS = {
    "arw", "cr2", "cr3", "nef", "dng", "raf", "rw2", "orf", "pef", "srw", "raw",
}
IMAGE_EXTENSIONS = {"jpg", "jpeg", "heic", "heif", "png", "tif", "tiff"} | RAW_EXTENSIONS
COPY_CHUNK_SIZE = 1024 * 1024


class OriginalMaterializationError(RuntimeError):
    """Permanent local copy/materialization failure (size/disk limit)."""

    def __init__(self, reason: str, message: str):
        super().__init__(message)
        self.reason = reason

# Documented fallback tags for photo capture time. mtime/upload time is never used.
EXIF_PRIMARY_TAG = "DateTimeOriginal"
EXIF_FALLBACK_TAGS = ("CreateDate", "MediaCreateDate")

_FATAL_FLAGS = {
    "missing_time",
    "preview_unavailable",
    "original_unavailable",
    "video_unreadable",
}

_EXIF_RE = re.compile(
    r"^\s*(?P<y>\d{4})[:\-](?P<m>\d{2})[:\-](?P<d>\d{2})"
    r"[ T](?P<H>\d{2}):(?P<M>\d{2}):(?P<S>\d{2})"
    r"(?:\.\d+)?(?P<tz>Z|[+-]\d{2}:?\d{2})?\s*$"
)


def _zoneinfo(timezone_name: str | None) -> ZoneInfo:
    try:
        return ZoneInfo(timezone_name or DEFAULT_TIMEZONE)
    except (ZoneInfoNotFoundError, ValueError):
        return ZoneInfo(DEFAULT_TIMEZONE)


def _parse_tz_suffix(tz: str | None) -> timezone | None:
    if not tz:
        return None
    if tz == "Z":
        return timezone.utc
    sign = 1 if tz[0] == "+" else -1
    digits = tz[1:].replace(":", "")
    hours = int(digits[:2])
    minutes = int(digits[2:4]) if len(digits) >= 4 else 0
    return timezone(sign * timedelta(hours=hours, minutes=minutes))


def parse_capture_time(
    raw: Any,
    *,
    kind: str,
    timezone_name: str = DEFAULT_TIMEZONE,
    offset_seconds: int = 0,
) -> dict[str, Any]:
    """Pure timestamp parser for EXIF wall time and video UTC container time.

    * ``kind='exif'``: EXIF wall time interpreted in the event timezone.
    * ``kind='video_utc'``: container creation_time interpreted as UTC, then
      converted to the event timezone.
    Batch ``offset_seconds`` is applied uniformly after interpretation.
    Returns ``captured_at`` formatted ``YYYY-MM-DD HH:MM:SS`` wall time (after
    offset) or ``None`` when missing/invalid.
    """
    result: dict[str, Any] = {
        "captured_at": None,
        "raw": None if raw is None else str(raw).strip(),
        "time_source": None,
        "valid": False,
        "error": None,
    }
    if raw is None or str(raw).strip() == "":
        result["error"] = "missing_time"
        return result

    raw_text = str(raw).strip()
    result["raw"] = raw_text
    tz = _zoneinfo(timezone_name)
    offset = int(offset_seconds or 0)

    try:
        if kind == "video_utc":
            normalized = raw_text
            if normalized.endswith(("Z", "z")):
                normalized = normalized[:-1] + "+00:00"
            dt = datetime.fromisoformat(normalized)
            if dt.tzinfo is None:
                dt = dt.replace(tzinfo=timezone.utc)
            local = dt.astimezone(tz) + timedelta(seconds=offset)
            result["captured_at"] = local.strftime("%Y-%m-%d %H:%M:%S")
            result["time_source"] = "video_utc"
            result["valid"] = True
            return result

        match = _EXIF_RE.match(raw_text)
        if not match:
            result["error"] = "missing_time"
            return result
        tz_suffix = _parse_tz_suffix(match.group("tz"))
        dt = datetime(
            int(match.group("y")),
            int(match.group("m")),
            int(match.group("d")),
            int(match.group("H")),
            int(match.group("M")),
            int(match.group("S")),
        )
        if tz_suffix is not None:
            dt = dt.replace(tzinfo=tz_suffix)
            local = dt.astimezone(tz)
        else:
            # EXIF is wall time in the event timezone.
            local = dt.replace(tzinfo=tz)
        local = local + timedelta(seconds=offset)
        result["captured_at"] = local.strftime("%Y-%m-%d %H:%M:%S")
        result["time_source"] = "exif"
        result["valid"] = True
        return result
    except (ValueError, OverflowError):
        result["captured_at"] = None
        result["time_source"] = None
        result["valid"] = False
        result["error"] = "missing_time"
        return result


def compute_quality_flags(image: np.ndarray, config: Any) -> dict[str, Any]:
    """Pure technical-quality metrics/flags on a decoded preview/frame.

    Returns advisory flags (``blur_review`` and exposure hints) plus metrics:
    tiled Laplacian-variance sharpness (top-tile, median, ``blur_percentile``
    relative score), contrast-normalized sharpness, and clipping/brightness.
    """
    if image is None or getattr(image, "size", 0) == 0:
        return {"flags": [], "metrics": {}}
    if image.ndim == 3:
        gray = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY)
    else:
        gray = image
    h, w = gray.shape[:2]
    rows = 4 if h >= 64 else 1
    cols = 4 if w >= 64 else 1
    tile_scores: list[float] = []
    for r in range(rows):
        y0 = int(r * h / rows)
        y1 = int((r + 1) * h / rows)
        for c in range(cols):
            x0 = int(c * w / cols)
            x1 = int((c + 1) * w / cols)
            tile = gray[y0:y1, x0:x1]
            if tile.size == 0:
                continue
            lap = cv2.Laplacian(tile, cv2.CV_64F)
            tile_scores.append(float(lap.var()))
    if not tile_scores:
        tile_scores = [0.0]

    blur_percentile = float(getattr(config, "blur_percentile", 15.0))
    blur_percentile = min(max(blur_percentile, 0.0), 100.0)
    abs_threshold = float(getattr(config, "blur_abs_threshold", 15.0))

    sharpness_top = float(max(tile_scores))
    sharpness_median = float(np.median(tile_scores))
    sharpness_relative = float(np.percentile(tile_scores, blur_percentile))
    contrast = float(gray.std())
    sharpness_contrast_normalized = float(sharpness_top / (contrast + 1.0))

    gray_f = gray.astype(np.float64)
    brightness_mean = float(gray_f.mean())
    highlight_fraction = float((gray >= 250).mean())
    shadow_fraction = float((gray <= 5).mean())

    flags: list[str] = []
    blur_review = sharpness_top < abs_threshold or (
        sharpness_relative < abs_threshold * 0.5
        and sharpness_median < abs_threshold
    )
    if blur_review:
        flags.append("blur_review")

    clip_fraction = float(getattr(config, "exposure_clip_fraction", 0.15))
    if highlight_fraction >= clip_fraction:
        flags.append("exposure_clipped_highlights")
    if shadow_fraction >= clip_fraction:
        flags.append("exposure_clipped_shadows")
    if brightness_mean >= float(getattr(config, "exposure_bright_mean", 225.0)):
        flags.append("exposure_bright")
    if brightness_mean <= float(getattr(config, "exposure_dark_mean", 25.0)):
        flags.append("exposure_dark")

    metrics = {
        "sharpness_top": round(sharpness_top, 3),
        "sharpness_median": round(sharpness_median, 3),
        "sharpness_relative": round(sharpness_relative, 3),
        "sharpness_contrast_normalized": round(sharpness_contrast_normalized, 3),
        "contrast": round(contrast, 3),
        "brightness_mean": round(brightness_mean, 3),
        "highlight_fraction": round(highlight_fraction, 4),
        "shadow_fraction": round(shadow_fraction, 4),
        "tile_count": len(tile_scores),
    }
    return {"flags": flags, "metrics": metrics}


# ---------------------------------------------------------------------------
# Subprocess helpers (ExifTool / ffprobe / ffmpeg)
# ---------------------------------------------------------------------------
def _run_command(cmd: list[str], timeout: int = 60) -> subprocess.CompletedProcess:
    return subprocess.run(
        cmd,
        capture_output=True,
        text=True,
        timeout=timeout,
        check=False,
    )


def read_exif_tags(original_path: Path) -> dict[str, str]:
    """Return raw EXIF timestamp tags via ExifTool (never file mtime)."""
    cmd = [
        "exiftool",
        "-j",
        "-DateTimeOriginal",
        "-CreateDate",
        "-MediaCreateDate",
        "-QuickTime:CreateDate",
        str(original_path),
    ]
    try:
        proc = _run_command(cmd, timeout=30)
    except (OSError, subprocess.SubprocessError):
        return {}
    if proc.returncode != 0 or not proc.stdout.strip():
        return {}
    try:
        data = json.loads(proc.stdout)
    except ValueError:
        return {}
    if not isinstance(data, list) or not data or not isinstance(data[0], dict):
        return {}
    return {str(k): v for k, v in data[0].items() if isinstance(v, (str, int, float))}


def _ffprobe(media_path: Path) -> dict[str, Any] | None:
    cmd = [
        "ffprobe",
        "-v",
        "error",
        "-print_format",
        "json",
        "-show_format",
        "-show_streams",
        str(media_path),
    ]
    try:
        proc = _run_command(cmd, timeout=60)
    except (OSError, subprocess.SubprocessError):
        return None
    if proc.returncode != 0 or not proc.stdout.strip():
        return None
    try:
        data = json.loads(proc.stdout)
    except ValueError:
        return None
    return data if isinstance(data, dict) else None


def _normalize_video_raw(raw: str) -> str:
    # ffprobe renders whole-second container timestamps as "...08.000000Z";
    # keep the container tag but drop zero fractional padding for stable audit.
    return re.sub(
        r"(T\d{2}:\d{2}:\d{2})\.0+(?=(?:Z|z|[+-]\d{2}:?\d{2})?$)", r"\1", raw
    )


def _video_creation_time(probe: dict[str, Any]) -> str | None:
    fmt_tags = (probe.get("format") or {}).get("tags") or {}
    for key, value in fmt_tags.items():
        if str(key).lower() == "creation_time" and isinstance(value, str) and value.strip():
            return _normalize_video_raw(value.strip())
    for stream in probe.get("streams") or []:
        if not isinstance(stream, dict):
            continue
        tags = stream.get("tags") or {}
        for key, value in tags.items():
            if str(key).lower() == "creation_time" and isinstance(value, str) and value.strip():
                return _normalize_video_raw(value.strip())
    return None


def _parse_fraction(value: Any) -> float | None:
    if not value:
        return None
    text = str(value)
    try:
        if "/" in text:
            num, den = text.split("/", 1)
            d = float(den)
            return float(num) / d if d else None
        return float(text)
    except (TypeError, ValueError, ZeroDivisionError):
        return None


def _sample_video_frames(media_path: Path, duration: float, count: int) -> list[np.ndarray]:
    if duration <= 0 or count <= 0:
        return []
    frames: list[np.ndarray] = []
    for i in range(count):
        # Evenly spaced samples avoiding exact start/end boundaries.
        t = duration * (i + 0.5) / count
        cmd = [
            "ffmpeg",
            "-v",
            "error",
            "-ss",
            f"{t:.3f}",
            "-i",
            str(media_path),
            "-frames:v",
            "1",
            "-f",
            "image2pipe",
            "-vcodec",
            "png",
            "-",
        ]
        try:
            proc = subprocess.run(cmd, capture_output=True, timeout=30, check=False)
        except (OSError, subprocess.SubprocessError):
            continue
        if proc.returncode != 0 or not proc.stdout:
            continue
        arr = np.frombuffer(proc.stdout, dtype=np.uint8)
        frame = cv2.imdecode(arr, cv2.IMREAD_COLOR)
        if frame is not None and frame.size > 0:
            frames.append(frame)
    return frames


def analyze_video(
    media_path: Path,
    probe: dict[str, Any],
    config: Any,
) -> dict[str, Any]:
    """Derive video specs and sampled-frame QC hints from ffprobe data."""
    streams = [s for s in (probe.get("streams") or []) if isinstance(s, dict)]
    video_stream = next(
        (s for s in streams if s.get("codec_type") == "video"), {}
    )
    fmt = probe.get("format") or {}

    width = int(video_stream.get("width") or 0)
    height = int(video_stream.get("height") or 0)
    rotation = 0
    for side in video_stream.get("side_data_list") or []:
        if isinstance(side, dict) and "rotation" in side:
            try:
                rotation = int(round(float(side["rotation"])))
                break
            except (TypeError, ValueError):
                pass
    if rotation == 0:
        tags = video_stream.get("tags") or {}
        raw_rotate = tags.get("rotate") if isinstance(tags, dict) else None
        try:
            rotation = int(float(raw_rotate)) if raw_rotate is not None else 0
        except (TypeError, ValueError):
            rotation = 0
    if abs(rotation) % 180 == 90:
        width, height = height, width

    fps = _parse_fraction(video_stream.get("avg_frame_rate")) or _parse_fraction(
        video_stream.get("r_frame_rate")
    )
    duration = None
    for candidate in (fmt.get("duration"), video_stream.get("duration")):
        try:
            if candidate is not None and candidate != "N/A":
                duration = float(candidate)
                break
        except (TypeError, ValueError):
            continue

    flags: list[str] = []
    vertical = bool(width and height and height > width)
    if vertical:
        flags.append("video_vertical")
    if duration is not None:
        if duration < float(getattr(config, "video_min_duration_s", 2.0)):
            flags.append("video_under_length")
        if duration > float(getattr(config, "video_max_duration_s", 120.0)):
            flags.append("video_over_length")

    sample_count = max(1, int(getattr(config, "video_sample_frames", 6)))
    if duration is not None:
        sample_count = min(sample_count, max(2, int(duration) or 1))
    frames = _sample_video_frames(media_path, duration or 0, sample_count)

    frame_metrics: list[dict[str, Any]] = []
    blur_threshold = float(getattr(config, "blur_abs_threshold", 15.0))
    motion_threshold = float(getattr(config, "video_motion_threshold", 25.0))
    for frame in frames:
        flags_frame = compute_quality_flags(frame, config)
        frame_metrics.append(flags_frame["metrics"])

    sharpness_values = [
        float(m.get("sharpness_top", 0.0)) for m in frame_metrics if m
    ]
    mean_sharpness = (
        float(np.mean(sharpness_values)) if sharpness_values else None
    )
    if mean_sharpness is not None and mean_sharpness < blur_threshold:
        flags.append("video_low_sharpness")

    motion_values: list[float] = []
    prev_gray = None
    for frame in frames:
        gray = cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY)
        small = cv2.resize(gray, (160, 90), interpolation=cv2.INTER_AREA).astype(
            np.float32
        )
        if prev_gray is not None:
            motion_values.append(float(np.mean(np.abs(small - prev_gray))))
        prev_gray = small
    mean_motion = float(np.mean(motion_values)) if motion_values else None
    if mean_motion is not None and mean_motion > motion_threshold:
        flags.append("video_high_motion")

    video_info = {
        "width": width,
        "height": height,
        "rotation": rotation,
        "vertical": vertical,
        "fps": round(fps, 3) if fps is not None else None,
        "duration": round(duration, 3) if duration is not None else None,
        "sampled_frames": len(frames),
        "sharpness_mean": round(mean_sharpness, 3) if mean_sharpness is not None else None,
        "motion_mean": round(mean_motion, 3) if mean_motion is not None else None,
    }
    return {
        "flags": flags,
        "video": video_info,
        "metrics": {
            "frame_sharpness_top": [
                round(float(m.get("sharpness_top", 0.0)), 3) for m in frame_metrics
            ]
        },
    }


# ---------------------------------------------------------------------------
# Item processing
# ---------------------------------------------------------------------------
LOAD_ITEM_SQL = (
    "SELECT i.id AS item_id, i.resource_id, i.event_id, i.batch_id, "
    "i.original_filename, i.mime, i.captured_at, i.captured_at_raw, "
    "i.time_source, i.analysis_state, i.review_state, "
    "b.clock_offset_seconds, e.timezone AS event_timezone, "
    "r.file_extension AS resource_extension "
    "FROM hmcc_item i "
    "JOIN hmcc_batch b ON b.id = i.batch_id "
    "JOIN hmcc_event e ON e.id = i.event_id "
    "JOIN resource r ON r.ref = i.resource_id "
    "WHERE i.id = %s"
)

# Match PHP batch -> item lock order (Uploader::closeBatch / ReviewService):
# lock the batch row FOR UPDATE before updating/locking hmcc_item, then run
# the guarded batch aggregate update in the same transaction. This avoids the
# worker item->batch vs PHP batch->item InnoDB deadlock window.
LOCK_BATCH_FOR_UPDATE_SQL = (
    "SELECT id FROM hmcc_batch WHERE id = %s FOR UPDATE"
)
UPDATE_ITEM_SQL = (
    "UPDATE hmcc_item SET captured_at = %s, captured_at_raw = %s, "
    "time_source = %s, flags_json = %s, analysis_state = %s, "
    "analysis_error = %s, updated_at = NOW() WHERE id = %s"
)
COMPLETE_BATCH_IF_ANALYZED_SQL = (
    "UPDATE hmcc_batch b SET b.status = 'ready', "
    "b.analyzed_at = COALESCE(b.analyzed_at, NOW()), b.updated_at = NOW() "
    "WHERE b.id = %s AND b.upload_closed_at IS NOT NULL "
    "AND b.status IN ('analyzing','uploading') "
    "AND NOT EXISTS ("
    "SELECT 1 FROM hmcc_item pending_item "
    "WHERE pending_item.batch_id = b.id "
    "AND pending_item.analysis_state = 'pending'"
    ")"
)


def _extension_for(row: dict[str, Any]) -> str:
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
    if ext in VIDEO_EXTENSIONS:
        return "video"
    if ext in IMAGE_EXTENSIONS:
        return "image"
    return "image"


def _materialize_original(ctx, resource_id: int, ext: str) -> tuple[Path, bool]:
    """Stream-copy a read-only original into a private temp file in chunks.

    Never loads the whole object into memory (safe for large originals from
    S3). Enforces optional ``HMCC_MAX_ORIGINAL_BYTES`` and turns disk/size
    failures into ``OriginalMaterializationError`` while always cleaning up
    the partial temp file.
    """
    max_bytes = int(getattr(ctx.config, "max_original_bytes", 0) or 0)
    fd, tmp_name = tempfile.mkstemp(prefix="hmcc-original-", suffix=f".{ext or 'bin'}")
    os.close(fd)
    tmp_path = Path(tmp_name)
    total = 0
    try:
        with ctx.storage.open_original(resource_id) as source:
            with open(tmp_path, "wb") as dest:
                while True:
                    chunk = source.read(COPY_CHUNK_SIZE)
                    if not chunk:
                        break
                    total += len(chunk)
                    if max_bytes > 0 and total > max_bytes:
                        raise OriginalMaterializationError(
                            "original_too_large",
                            f"original exceeds HMCC_MAX_ORIGINAL_BYTES ({max_bytes})",
                        )
                    try:
                        dest.write(chunk)
                    except OSError as exc:
                        if exc.errno in (errno.ENOSPC, errno.EDQUOT, errno.EFBIG):
                            raise OriginalMaterializationError(
                                "original_write_failed",
                                f"could not write original to scratch: {exc}",
                            ) from exc
                        raise
    except OriginalMaterializationError:
        tmp_path.unlink(missing_ok=True)
        raise
    except OSError as exc:
        tmp_path.unlink(missing_ok=True)
        if exc.errno in (errno.ENOSPC, errno.EDQUOT, errno.EFBIG):
            raise OriginalMaterializationError(
                "original_write_failed",
                f"could not write original to scratch: {exc}",
            ) from exc
        raise
    except Exception:
        tmp_path.unlink(missing_ok=True)
        raise
    return tmp_path, True


def _decode_preview_bytes(data: bytes) -> np.ndarray | None:
    if not data:
        return None
    arr = np.frombuffer(data, dtype=np.uint8)
    image = cv2.imdecode(arr, cv2.IMREAD_COLOR)
    if image is None or image.size == 0:
        return None
    return image


def _decode_image_path(path: Path) -> np.ndarray | None:
    try:
        image = cv2.imread(str(path), cv2.IMREAD_COLOR)
    except Exception:
        return None
    if image is None or image.size == 0:
        return None
    return image


def _format_captured_at(value: Any) -> str | None:
    if value is None:
        return None
    if isinstance(value, datetime):
        return value.strftime("%Y-%m-%d %H:%M:%S")
    text = str(value).strip()
    return text or None


def process(job: dict[str, Any], ctx: Any) -> dict[str, Any]:
    """Run required timestamp + QC analysis for one hmcc_item."""
    payload = queue.parse_payload(job)
    item_id = int(payload.get("item_id") or 0)
    if item_id <= 0:
        raise ValueError("analyze_item payload missing item_id")

    config = ctx.config
    cursor = ctx.conn.cursor(dictionary=True)
    try:
        ctx.conn.start_transaction()
        cursor.execute(LOAD_ITEM_SQL, (item_id,))
        row = cursor.fetchone()
        if not row:
            raise RuntimeError(f"hmcc_item {item_id} not found")

        row = dict(row)
        item_pk = int(row.get("id") or row.get("item_id") or item_id)
        resource_id = int(row["resource_id"])
        event_id = int(row["event_id"])
        batch_id = int(row["batch_id"])
        clock_offset_seconds = int(row.get("clock_offset_seconds") or 0)
        timezone_name = str(row.get("event_timezone") or DEFAULT_TIMEZONE)
        ext = _extension_for(row)
        kind = _media_kind(ext)

        flags: list[str] = []
        errors: list[str] = []
        metrics: dict[str, Any] = {}
        video_info: dict[str, Any] | None = None

        captured_at: str | None = None
        captured_at_raw: str | None = None
        time_source: str | None = None
        temp_path: Path | None = None

        # Preserve a manual capture time entered by a reviewer/lead.
        manual_preserve = (
            str(row.get("time_source") or "") == "manual"
            and row.get("captured_at") is not None
        )
        if manual_preserve:
            captured_at = _format_captured_at(row.get("captured_at"))
            captured_at_raw = (
                str(row["captured_at_raw"]) if row.get("captured_at_raw") is not None else None
            )
            time_source = "manual"
            manual_valid = captured_at is not None
        else:
            manual_valid = True

        try:
            # ------------------------------------------------------------
            # 1. Capture timestamp + media QC
            # ------------------------------------------------------------
            if kind == "video":
                try:
                    temp_path, _ = _materialize_original(ctx, resource_id, ext)
                except OriginalMaterializationError as exc:
                    flags.extend(["original_unavailable", exc.reason])
                    errors.append("original_unavailable")
                    temp_path = None
                except Exception:
                    flags.append("original_unavailable")
                    errors.append("original_unavailable")
                    temp_path = None

                probe: dict[str, Any] | None = None
                if temp_path is not None:
                    probe = _ffprobe(temp_path)
                    if probe is None:
                        flags.append("video_unreadable")
                        errors.append("video_unreadable")

                if not manual_preserve:
                    raw_time = _video_creation_time(probe) if probe else None
                    parsed = parse_capture_time(
                        raw_time,
                        kind="video_utc",
                        timezone_name=timezone_name,
                        offset_seconds=clock_offset_seconds,
                    )
                    captured_at = parsed["captured_at"]
                    captured_at_raw = parsed["raw"]
                    time_source = parsed["time_source"]
                    if captured_at is None:
                        flags.append("missing_time")
                        errors.append("missing_time")
                elif not manual_valid:
                    flags.append("missing_time")
                    errors.append("missing_time")

                if probe is not None and temp_path is not None:
                    video_result = analyze_video(temp_path, probe, config)
                    flags.extend(video_result["flags"])
                    metrics = video_result["metrics"]
                    video_info = video_result["video"]
            else:
                # Image / HEIC / RAW: timestamp from original metadata via
                # ExifTool; QC from ResourceSpace preview only (never decode
                # raw sensor data).
                try:
                    temp_path, _ = _materialize_original(ctx, resource_id, ext)
                except OriginalMaterializationError as exc:
                    flags.extend(["original_unavailable", exc.reason])
                    errors.append("original_unavailable")
                    temp_path = None
                except Exception:
                    flags.append("original_unavailable")
                    errors.append("original_unavailable")
                    temp_path = None

                if not manual_preserve:
                    tags = read_exif_tags(temp_path) if temp_path is not None else {}
                    raw_time = tags.get(EXIF_PRIMARY_TAG)
                    if raw_time in (None, ""):
                        for fallback in EXIF_FALLBACK_TAGS:
                            candidate = tags.get(fallback)
                            if candidate not in (None, ""):
                                raw_time = candidate
                                flags.append("time_fallback_create_date")
                                break
                    parsed = parse_capture_time(
                        raw_time,
                        kind="exif",
                        timezone_name=timezone_name,
                        offset_seconds=clock_offset_seconds,
                    )
                    captured_at = parsed["captured_at"]
                    captured_at_raw = parsed["raw"]
                    time_source = parsed["time_source"]
                    if captured_at is None:
                        flags.append("missing_time")
                        errors.append("missing_time")
                elif not manual_valid:
                    flags.append("missing_time")
                    errors.append("missing_time")

                image: np.ndarray | None = None
                try:
                    preview_path = ctx.storage.preview_path(resource_id, "scr")
                    if preview_path is not None and preview_path.is_file():
                        image = _decode_preview_bytes(preview_path.read_bytes())
                except Exception:
                    image = None
                # ResourceSpace treats JPEG originals themselves as the
                # full-screen preview (no 'scr' derivative is generated for
                # JPEG uploads). Downscale to <= preview_max_px for QC. HEIC
                # and RAW never fall back to the original sensor/container.
                if (
                    image is None
                    and ext in ("jpg", "jpeg")
                    and temp_path is not None
                    and temp_path.is_file()
                ):
                    try:
                        image = _decode_image_path(temp_path)
                    except Exception:
                        image = None
                if image is None:
                    flags.append("preview_unavailable")
                    errors.append("preview_unavailable")
                else:
                    max_side = max(1, int(getattr(config, "preview_max_px", 1600)))
                    height, width = image.shape[:2]
                    longest = max(height, width)
                    if longest > max_side:
                        scale = max_side / float(longest)
                        image = cv2.resize(
                            image,
                            (max(1, int(round(width * scale))), max(1, int(round(height * scale)))),
                            interpolation=cv2.INTER_AREA,
                        )
                    long_side = max(int(image.shape[0]), int(image.shape[1]))
                    if long_side < int(getattr(config, "min_preview_px", 1000)):
                        flags.append("preview_low_res")
                        flags.append("preview_unavailable")
                        errors.append("preview_unavailable")
                    quality = compute_quality_flags(image, config)
                    flags.extend(quality["flags"])
                    metrics = quality["metrics"]
        finally:
            if temp_path is not None:
                try:
                    temp_path.unlink(missing_ok=True)
                except OSError:
                    pass

        # ------------------------------------------------------------
        # 2. Persist analysis columns (hmcc_item only; never review_state)
        # ------------------------------------------------------------
        fatal_errors: list[str] = []
        for err in errors:
            if err not in fatal_errors:
                fatal_errors.append(err)
        analysis_state = "ready" if not fatal_errors else "failed"
        analysis_error = ",".join(fatal_errors) if fatal_errors else None

        unique_flags = sorted(set(flags))
        flags_doc: dict[str, Any] = {
            "flags": unique_flags,
            "metrics": metrics,
            "time": {
                "source": time_source,
                "raw": captured_at_raw,
                "captured_at": captured_at,
            },
        }
        for flag in unique_flags:
            flags_doc[flag] = True
        if video_info is not None:
            flags_doc["video"] = video_info

        # Acquire the batch row lock before updating hmcc_item so worker lock
        # order matches PHP event -> batch -> item transactions (avoiding a
        # batch<->item deadlock with Uploader::closeBatch / ReviewService).
        # Consume the SELECT result (mysql-connector unbuffered cursors raise
        # "Unread result found" on the next execute otherwise).
        cursor.execute(LOCK_BATCH_FOR_UPDATE_SQL, (batch_id,))
        locked_batch = cursor.fetchall()
        if not locked_batch:
            raise RuntimeError(f"hmcc_batch {batch_id} not found while locking")
        cursor.execute(
            UPDATE_ITEM_SQL,
            (
                captured_at,
                captured_at_raw,
                time_source,
                json.dumps(flags_doc, ensure_ascii=False, sort_keys=True, separators=(",", ":")),
                analysis_state,
                analysis_error,
                item_pk,
            ),
        )
        # Coordinate with Uploader::closeBatch: if the batch upload is already
        # closed (status analyzing/uploading) and this update removed the last
        # pending item, promote the batch to ready/analyzed in the same
        # transaction. Never override ready/in_review/reviewed/void.
        cursor.execute(COMPLETE_BATCH_IF_ANALYZED_SQL, (batch_id,))

        group_dedupe_key = None
        if analysis_state == "ready":
            group_dedupe_key = group_duplicates.recompute_if_needed(
                event_id,
                conn=ctx.conn,
                priority=50,
                max_attempts=3,
            )

        ctx.conn.commit()

        result: dict[str, Any] = {
            "item_id": item_pk,
            "resource_id": resource_id,
            "event_id": event_id,
            "batch_id": batch_id,
            "captured_at": captured_at,
            "captured_at_raw": captured_at_raw,
            "time_source": time_source,
            "analysis_state": analysis_state,
            "analysis_error": analysis_error,
            "flags": unique_flags,
            "metrics": metrics,
            "video": video_info,
        }
        if group_dedupe_key is not None:
            result["group_duplicates_dedupe_key"] = group_dedupe_key
            result["group_duplicates_enqueued"] = True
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
