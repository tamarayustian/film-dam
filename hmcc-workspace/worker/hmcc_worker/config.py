"""Worker configuration loaded from environment variables (spec §5.8 / §11).

Duplicate grouping / local CLIP environment variables (defaults in parens):
* ``HMCC_DUP_COSINE_THRESHOLD`` (0.85) — minimum visual cosine similarity.
* ``HMCC_DUP_TIME_WINDOW_S`` (15) — capture-time proximity window in seconds.
* ``HMCC_DUP_VIDEO_FRAMES`` (8) — max sampled/stored video frame vectors used.
* ``HMCC_DUP_FRAME_AGGREGATE`` (max) — ``max`` or ``mean`` frame-pair cosine.
* ``HMCC_DUP_MAX_GROUP_SIZE`` (8) — conservative cap/split for large groups.
* ``HMCC_DUP_HASH_CORROBORATE`` (false) — optional dHash confirmation.
* ``HMCC_DUP_HASH_MAX_DISTANCE`` (10) — dHash Hamming distance when enabled.
* ``HMCC_S3_REGION`` (us-east-1) — S3 signing region (e.g. ap-southeast-1 Wasabi).
* ``HMCC_S3_ADDRESSING_STYLE`` (path) — ``path``, ``virtual`` or ``auto``.
* ``HMCC_S3_PREFIX`` (empty) — bucket key prefix prepended to the filestore-relative
  ResourceSpace original path (the community ``s3_storage`` plugin uses no prefix).
* ``HMCC_CLIP_URL`` (http://clip:8000) — local CLIP service ``/vector`` URL.
* ``HMCC_CLIP_TIMEOUT_S`` (30) — local CLIP request timeout.
* ``HMCC_CLIP_ALLOWED_HOSTS`` (empty) — optional comma-separated private hostnames.
* ``HMCC_FACES_URL`` (http://faces:8001) — local faces service ``/extract_faces`` URL.
* ``HMCC_FACES_TIMEOUT_S`` (30) — local faces request timeout.
* ``HMCC_FACES_ALLOWED_HOSTS`` (empty) — optional comma-separated private hostnames.
* ``HMCC_FACE_VIDEO_SAMPLES`` (6) — max evenly spaced frames sampled per video.
* ``HMCC_MIN_FACE_DET_SCORE`` (0.65) — minimum face detection score.
* ``HMCC_MIN_FACE_BBOX_PX`` (48) — minimum face bbox width/height in pixels.
* ``HMCC_FACE_CLUSTER_THRESHOLD`` (0.62) — minimum cosine similarity for clustering.
* ``HMCC_OLLAMA_URL`` (http://ollama:11434) — local/private Ollama endpoint only.
* ``HMCC_ACTION_MODEL`` (empty) — local Ollama vision model (required for jobs).
* ``HMCC_ACTION_PROMPT_VERSION`` (v1) — fixed action prompt version.
* ``HMCC_ACTION_MAX_FRAMES`` (12) — max evenly sampled video frames per asset.
* ``HMCC_ACTION_TIMEOUT_S`` (120) — local Ollama request timeout.
* ``HMCC_OLLAMA_ALLOWED_HOSTS`` (empty) — optional comma-separated private hostnames.
* ``HMCC_WORKER_POLL_SECONDS`` (2) — idle queue poll interval.
* ``HMCC_RETRY_BACKOFF_SECONDS`` (60,300,1800) — retry delays for failed jobs.
* ``HMCC_JOB_STALE_SECONDS`` (1800) — reclaim running jobs whose lock is older.
* ``HMCC_JOB_TIMEOUT_S`` (900) — per-job handler timeout in seconds (<=0 disables).
* ``HMCC_MAX_ORIGINAL_BYTES`` (0 = unlimited) — reject larger originals before copy.
"""
from __future__ import annotations

import os
import socket
from dataclasses import dataclass, field
from pathlib import Path
from typing import Mapping


def _bool(value: str | None, default: bool) -> bool:
    if value is None or value == "":
        return default
    return value.strip().lower() in ("1", "true", "yes", "on")


S3_ADDRESSING_STYLES = ("path", "virtual", "auto")


def _addressing_style(value: str | None, default: str = "path") -> str:
    style = (value or "").strip().lower() or default
    if style not in S3_ADDRESSING_STYLES:
        raise ValueError(
            "HMCC_S3_ADDRESSING_STYLE must be one of "
            + ", ".join(S3_ADDRESSING_STYLES)
            + f" (got {value!r})"
        )
    return style


def _int_tuple(value: str | None, default: tuple[int, ...]) -> tuple[int, ...]:
    if not value:
        return default
    try:
        parsed = tuple(int(part.strip()) for part in value.split(",") if part.strip())
    except ValueError:
        return default
    return parsed or default


@dataclass(frozen=True)
class Config:
    # Database
    db_host: str = "localhost"
    db_port: int = 3306
    db_user: str = "resourcespace"
    db_password: str = ""
    db_name: str = "resourcespace"

    # ResourceSpace filestore (read-only previews, and local originals in dev)
    filestore_path: Path = Path("/var/www/resourcespace/filestore")
    filestore_scramble_key: str = ""
    filestore_evenspread: bool = True

    # Optional S3-compatible store for originals (read-only)
    s3_endpoint: str | None = None
    s3_bucket: str = ""
    s3_access_key: str = ""
    s3_secret_key: str = ""
    s3_prefix: str = ""
    s3_region: str = "us-east-1"
    s3_addressing_style: str = "path"

    # Local Ollama action suggestion client (local/private endpoints only)
    ollama_url: str = "http://ollama:11434"
    action_model: str = ""
    action_prompt_version: str = "v1"
    action_max_frames: int = 12
    action_timeout_s: float = 120.0
    action_allowed_hosts: tuple[str, ...] = ()

    # Worker loop
    worker_id: str = field(
        default_factory=lambda: f"{socket.gethostname()}:{os.getpid()}"
    )
    poll_seconds: float = 2.0
    retry_backoff_seconds: tuple[int, ...] = (60, 300, 1800)
    job_stale_seconds: int = 1800
    job_timeout_s: float = 900.0
    max_original_bytes: int = 0

    # Technical QC thresholds (advisory defaults, spec §5.8 / §11)
    min_preview_px: int = 1000
    preview_max_px: int = 1600
    blur_percentile: float = 15.0
    blur_abs_threshold: float = 15.0
    exposure_clip_fraction: float = 0.15
    exposure_bright_mean: float = 225.0
    exposure_dark_mean: float = 25.0

    # Video QC defaults
    video_sample_frames: int = 6
    video_min_duration_s: float = 2.0
    video_max_duration_s: float = 120.0
    video_motion_threshold: float = 25.0

    # Duplicate detection defaults (spec §6.4 / §11)
    dup_time_window_s: int = 15
    dup_cosine_threshold: float = 0.85
    dup_video_frames: int = 8
    dup_frame_aggregate: str = "max"  # "max" or "mean" frame-pair cosine
    dup_max_group_size: int = 8  # conservative cap for large/chained components
    dup_hash_corroborate: bool = False  # optional dHash corroboration
    dup_hash_max_distance: int = 10

    # Local (on-premises) CLIP service used to embed sampled video frames
    clip_url: str = "http://clip:8000"
    clip_timeout_s: float = 30.0
    clip_allowed_hosts: tuple[str, ...] = ()

    # Local (on-premises) faces service and face quality/clustering defaults
    faces_url: str = "http://faces:8001"
    faces_timeout_s: float = 30.0
    faces_allowed_hosts: tuple[str, ...] = ()
    face_video_samples: int = 6
    min_face_det_score: float = 0.65
    min_face_bbox_px: int = 48
    face_cluster_threshold: float = 0.62

    @classmethod
    def from_env(cls, env: Mapping[str, str] | None = None) -> "Config":
        env = os.environ if env is None else env

        def get(name: str, default: str | None = None) -> str | None:
            value = env.get(name)
            return default if value is None or value == "" else value

        def get_float(name: str, default: float) -> float:
            raw = get(name)
            if raw is None:
                return default
            try:
                return float(raw)
            except ValueError:
                return default

        def get_int(name: str, default: int) -> int:
            raw = get(name)
            if raw is None:
                return default
            try:
                return int(raw)
            except ValueError:
                return default

        filestore_raw = get("HMCC_FILESTORE_PATH", "/var/www/resourcespace/filestore")
        worker_id = get("HMCC_WORKER_ID") or f"{socket.gethostname()}:{os.getpid()}"
        return cls(
            db_host=get("HMCC_DB_HOST", "localhost"),
            db_port=get_int("HMCC_DB_PORT", 3306),
            db_user=get("HMCC_DB_USER", "resourcespace"),
            db_password=get("HMCC_DB_PASSWORD", ""),
            db_name=get("HMCC_DB_NAME", "resourcespace"),
            filestore_path=Path(filestore_raw),
            filestore_scramble_key=get("HMCC_FILESTORE_SCRAMBLE_KEY", ""),
            filestore_evenspread=_bool(get("HMCC_FILESTORE_EVENSPREAD"), True),
            s3_endpoint=get("HMCC_S3_ENDPOINT"),
            s3_bucket=get("HMCC_S3_BUCKET", ""),
            s3_access_key=get("HMCC_S3_ACCESS_KEY", ""),
            s3_secret_key=get("HMCC_S3_SECRET_KEY", ""),
            s3_prefix=get("HMCC_S3_PREFIX", ""),
            s3_region=str(get("HMCC_S3_REGION", "us-east-1")).strip() or "us-east-1",
            s3_addressing_style=_addressing_style(
                get("HMCC_S3_ADDRESSING_STYLE"), "path"
            ),
            ollama_url=get("HMCC_OLLAMA_URL", "http://ollama:11434"),
            action_model=get("HMCC_ACTION_MODEL", ""),
            action_prompt_version=get("HMCC_ACTION_PROMPT_VERSION", "v1"),
            action_max_frames=get_int("HMCC_ACTION_MAX_FRAMES", 12),
            action_timeout_s=get_float("HMCC_ACTION_TIMEOUT_S", 120.0),
            action_allowed_hosts=tuple(
                part.strip().lower()
                for part in str(get("HMCC_OLLAMA_ALLOWED_HOSTS", "") or "").split(",")
                if part.strip()
            ),
            worker_id=worker_id,
            poll_seconds=get_float("HMCC_WORKER_POLL_SECONDS", 2.0),
            retry_backoff_seconds=_int_tuple(
                get("HMCC_RETRY_BACKOFF_SECONDS"), (60, 300, 1800)
            ),
            job_stale_seconds=max(1, get_int("HMCC_JOB_STALE_SECONDS", 1800)),
            job_timeout_s=get_float("HMCC_JOB_TIMEOUT_S", 900.0),
            max_original_bytes=max(0, get_int("HMCC_MAX_ORIGINAL_BYTES", 0)),
            min_preview_px=get_int("HMCC_MIN_PREVIEW_PX", 1000),
            preview_max_px=get_int("HMCC_PREVIEW_MAX_PX", 1600),
            blur_percentile=get_float("HMCC_BLUR_PERCENTILE", 15.0),
            blur_abs_threshold=get_float("HMCC_BLUR_ABS_THRESHOLD", 15.0),
            exposure_clip_fraction=get_float("HMCC_EXPOSURE_CLIP_FRACTION", 0.15),
            exposure_bright_mean=get_float("HMCC_EXPOSURE_BRIGHT_MEAN", 225.0),
            exposure_dark_mean=get_float("HMCC_EXPOSURE_DARK_MEAN", 25.0),
            video_sample_frames=get_int("HMCC_VIDEO_SAMPLE_FRAMES", 6),
            video_min_duration_s=get_float("HMCC_VIDEO_MIN_DURATION_S", 2.0),
            video_max_duration_s=get_float("HMCC_VIDEO_MAX_DURATION_S", 120.0),
            video_motion_threshold=get_float("HMCC_VIDEO_MOTION_THRESHOLD", 25.0),
            dup_time_window_s=get_int("HMCC_DUP_TIME_WINDOW_S", 15),
            dup_cosine_threshold=get_float("HMCC_DUP_COSINE_THRESHOLD", 0.85),
            dup_video_frames=get_int("HMCC_DUP_VIDEO_FRAMES", 8),
            dup_frame_aggregate=(
                str(get("HMCC_DUP_FRAME_AGGREGATE", "max")).strip().lower() or "max"
            ),
            dup_max_group_size=get_int("HMCC_DUP_MAX_GROUP_SIZE", 8),
            dup_hash_corroborate=_bool(get("HMCC_DUP_HASH_CORROBORATE"), False),
            dup_hash_max_distance=get_int("HMCC_DUP_HASH_MAX_DISTANCE", 10),
            clip_url=str(get("HMCC_CLIP_URL", "http://clip:8000")).rstrip("/"),
            clip_timeout_s=get_float("HMCC_CLIP_TIMEOUT_S", 30.0),
            clip_allowed_hosts=tuple(
                part.strip().lower()
                for part in str(get("HMCC_CLIP_ALLOWED_HOSTS", "") or "").split(",")
                if part.strip()
            ),
            faces_url=str(get("HMCC_FACES_URL", "http://faces:8001")).rstrip("/"),
            faces_timeout_s=get_float("HMCC_FACES_TIMEOUT_S", 30.0),
            faces_allowed_hosts=tuple(
                part.strip().lower()
                for part in str(get("HMCC_FACES_ALLOWED_HOSTS", "") or "").split(",")
                if part.strip()
            ),
            face_video_samples=get_int("HMCC_FACE_VIDEO_SAMPLES", 6),
            min_face_det_score=get_float("HMCC_MIN_FACE_DET_SCORE", 0.65),
            min_face_bbox_px=get_int("HMCC_MIN_FACE_BBOX_PX", 48),
            face_cluster_threshold=get_float("HMCC_FACE_CLUSTER_THRESHOLD", 0.62),
        )
