"""Tests for Task 5: timestamp/QC analysis, queue retry policy, enqueue shape."""
from __future__ import annotations

import io
import json
from datetime import datetime
from pathlib import Path

import pytest

from conftest import FakeConnection, FakeCursor, LocalLayout, make_jpeg, make_mp4


def make_config(layout: LocalLayout, **overrides):
    from hmcc_worker.config import Config

    values = dict(
        filestore_path=layout.root,
        filestore_scramble_key=layout.key,
        filestore_evenspread=layout.evenspread,
        min_preview_px=1000,
        blur_percentile=15,
        blur_abs_threshold=15.0,
        video_sample_frames=2,
        video_min_duration_s=0.5,
        video_max_duration_s=120.0,
    )
    values.update(overrides)
    return Config(**values)


def make_storage(layout: LocalLayout, ext: str):
    from hmcc_worker.storage import LocalFilestoreStorage

    return LocalFilestoreStorage(
        root=layout.root,
        scramble_key=layout.key,
        evenspread=layout.evenspread,
        metadata_provider=lambda rid: {"file_extension": ext},
    )


def item_row(
    *,
    item_id: int = 10,
    resource_id: int = 42,
    event_id: int = 7,
    batch_id: int = 3,
    original_filename: str = "Camera A 001.jpg",
    mime: str = "image/jpeg",
    clock_offset_seconds: int = 0,
    event_timezone: str = "Asia/Hong_Kong",
    resource_extension: str = "jpg",
    **extra,
):
    row = {
        "item_id": item_id,
        "id": item_id,
        "resource_id": resource_id,
        "event_id": event_id,
        "batch_id": batch_id,
        "original_filename": original_filename,
        "mime": mime,
        "captured_at": None,
        "captured_at_raw": None,
        "time_source": None,
        "analysis_state": "pending",
        "review_state": "pending",
        "clock_offset_seconds": clock_offset_seconds,
        "event_timezone": event_timezone,
        "resource_extension": resource_extension,
    }
    row.update(extra)
    return row


def run_process(layout, *, ext="jpg", row=None, **config_overrides):
    from hmcc_worker.context import WorkerContext
    from hmcc_worker.jobs import analyze_item

    row = row or item_row(resource_extension=ext)
    cfg = make_config(layout, **config_overrides)
    conn = FakeConnection(item=row)
    ctx = WorkerContext(
        config=cfg,
        storage=make_storage(layout, ext),
        conn=conn,
        worker_id="test-worker",
    )
    job = {
        "id": 1,
        "type": "analyze_item",
        "payload_json": json.dumps(
            {
                "item_id": row["id"],
                "resource_id": row["resource_id"],
                "event_id": row["event_id"],
                "batch_id": row["batch_id"],
            }
        ),
    }
    result = analyze_item.process(job, ctx)
    update = conn.item_updates[-1]
    flags_json = json.loads(update["flags_json"])
    return result, update, flags_json, conn


# ---------------------------------------------------------------------------
# Timestamp extraction
# ---------------------------------------------------------------------------
def test_parse_capture_time_helpers():
    from hmcc_worker.jobs.analyze_item import parse_capture_time

    exif = parse_capture_time(
        "2026:04:05 16:20:25",
        kind="exif",
        timezone_name="Asia/Hong_Kong",
        offset_seconds=0,
    )
    assert exif["captured_at"] == "2026-04-05 16:20:25"
    assert exif["raw"] == "2026:04:05 16:20:25"
    assert exif["time_source"] == "exif"

    exif_offset = parse_capture_time(
        "2026:04:05 16:20:25",
        kind="exif",
        timezone_name="Asia/Hong_Kong",
        offset_seconds=60,
    )
    assert exif_offset["captured_at"] == "2026-04-05 16:21:25"

    video = parse_capture_time(
        "2026-03-15T03:33:08Z",
        kind="video_utc",
        timezone_name="Asia/Hong_Kong",
        offset_seconds=0,
    )
    assert video["captured_at"] == "2026-03-15 11:33:08"
    assert video["raw"] == "2026-03-15T03:33:08Z"
    assert video["time_source"] == "video_utc"

    video_offset = parse_capture_time(
        "2026-03-15T03:33:08Z",
        kind="video_utc",
        timezone_name="Asia/Hong_Kong",
        offset_seconds=60,
    )
    assert video_offset["captured_at"] == "2026-03-15 11:34:08"

    invalid = parse_capture_time(
        "not-a-date",
        kind="exif",
        timezone_name="Asia/Hong_Kong",
        offset_seconds=0,
    )
    assert invalid["captured_at"] is None


def test_jpeg_timestamp_local_and_batch_offset(local_layout, temp_media):
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 42
    original = local_layout.original_path(ref, "jpg")
    original.write_bytes(src.read_bytes())
    preview = local_layout.preview_path(ref, "scr", "jpg")
    preview.write_bytes(make_jpeg(temp_media / "preview.jpg", exif_datetime=None).read_bytes())

    row = item_row(resource_id=ref, clock_offset_seconds=0)
    result, update, flags_json, conn = run_process(local_layout, ext="jpg", row=row)
    assert update["captured_at"] == "2026-04-05 16:20:25"
    assert update["captured_at_raw"] == "2026:04:05 16:20:25"
    assert update["time_source"] == "exif"
    assert update["analysis_state"] == "ready"
    assert update["analysis_error"] is None
    assert "blur_review" not in flags_json["flags"]
    assert result["analysis_state"] == "ready"
    assert result["captured_at"] == "2026-04-05 16:20:25"

    row2 = item_row(resource_id=ref, clock_offset_seconds=60)
    result2, update2, _, _ = run_process(local_layout, ext="jpg", row=row2)
    assert update2["captured_at"] == "2026-04-05 16:21:25"
    assert update2["time_source"] == "exif"


def test_mp4_timestamp_utc_to_hkt_and_batch_offset(local_layout, temp_media):
    src = make_mp4(temp_media / "clip.mp4", creation_time="2026-03-15T03:33:08Z")
    ref = 43
    original = local_layout.original_path(ref, "mp4")
    original.write_bytes(src.read_bytes())

    row = item_row(
        resource_id=ref,
        original_filename="Camera Video 001.mp4",
        mime="video/mp4",
        resource_extension="mp4",
        clock_offset_seconds=0,
    )
    result, update, flags_json, conn = run_process(local_layout, ext="mp4", row=row)
    assert update["captured_at"] == "2026-03-15 11:33:08"
    assert update["captured_at_raw"] == "2026-03-15T03:33:08Z"
    assert update["time_source"] == "video_utc"
    assert update["analysis_state"] == "ready"
    assert "missing_time" not in flags_json["flags"]
    assert "video" in flags_json or "metrics" in flags_json

    row2 = item_row(
        resource_id=ref,
        original_filename="Camera Video 001.mp4",
        mime="video/mp4",
        resource_extension="mp4",
        clock_offset_seconds=60,
    )
    _, update2, _, _ = run_process(local_layout, ext="mp4", row=row2)
    assert update2["captured_at"] == "2026-03-15 11:34:08"


def test_missing_timestamp_sets_null_and_flag(local_layout, temp_media):
    src = make_jpeg(temp_media / "no_exif.jpg", exif_datetime=None)
    ref = 44
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(
        make_jpeg(temp_media / "preview_no_exif.jpg", exif_datetime=None).read_bytes()
    )

    row = item_row(resource_id=ref)
    result, update, flags_json, conn = run_process(local_layout, ext="jpg", row=row)
    assert update["captured_at"] is None
    assert update["time_source"] is None
    assert update["analysis_state"] == "failed"
    assert update["analysis_error"] == "missing_time"
    assert "missing_time" in flags_json["flags"]
    assert flags_json["missing_time"] is True
    assert conn.job_upserts == []  # failed item must not enqueue duplicate grouping


def test_missing_video_creation_time_flags_missing_time(local_layout, temp_media):
    src = make_mp4(temp_media / "no_time.mp4", creation_time=None)
    ref = 45
    local_layout.original_path(ref, "mp4").write_bytes(src.read_bytes())
    row = item_row(
        resource_id=ref,
        original_filename="no_time.mp4",
        mime="video/mp4",
        resource_extension="mp4",
    )
    _, update, flags_json, conn = run_process(local_layout, ext="mp4", row=row)
    assert update["captured_at"] is None
    assert update["analysis_state"] == "failed"
    assert "missing_time" in flags_json["flags"]
    assert update["time_source"] is None


# ---------------------------------------------------------------------------
# Technical quality hints
# ---------------------------------------------------------------------------
def test_blurred_preview_flags_blur_without_rejecting(local_layout, temp_media):
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 46
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    blurred = make_jpeg(
        temp_media / "preview_blur.jpg",
        width=1200,
        height=800,
        exif_datetime=None,
        blurred=True,
    )
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(blurred.read_bytes())

    row = item_row(resource_id=ref)
    result, update, flags_json, conn = run_process(local_layout, ext="jpg", row=row)
    assert "blur_review" in flags_json["flags"]
    assert flags_json["blur_review"] is True
    assert update["analysis_state"] == "ready"
    assert update["analysis_error"] is None
    assert update["captured_at"] == "2026-04-05 16:20:25"
    # Advisory only: worker never touches review_state.
    assert row["review_state"] == "pending"
    assert result["flags"] == flags_json["flags"]
    assert "blur_review" in result["flags"]
    # Metrics should be present for UI/debug.
    metrics = flags_json.get("metrics", {})
    assert "sharpness_top" in metrics
    assert "brightness_mean" in metrics or "mean_brightness" in metrics


def test_low_res_preview_sets_flags_and_failed(local_layout, temp_media):
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 47
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    small = make_jpeg(
        temp_media / "preview_small.jpg",
        width=320,
        height=240,
        exif_datetime=None,
    )
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(small.read_bytes())

    row = item_row(resource_id=ref)
    _, update, flags_json, conn = run_process(local_layout, ext="jpg", row=row)
    assert "preview_low_res" in flags_json["flags"]
    assert update["analysis_state"] == "failed"
    assert update["analysis_error"]
    assert update["captured_at"] == "2026-04-05 16:20:25"
    assert conn.job_upserts == []


def test_preview_unavailable_fails_gracefully(local_layout, temp_media):
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 48
    # HEIC/RAW require ResourceSpace's extracted embedded preview; never decode
    # the original sensor/HEIC container directly for QC.
    local_layout.original_path(ref, "heic").write_bytes(src.read_bytes())
    # No scr preview written.
    row = item_row(
        resource_id=ref,
        original_filename="photo.heic",
        mime="image/heic",
        resource_extension="heic",
    )
    result, update, flags_json, conn = run_process(local_layout, ext="heic", row=row)
    assert "preview_unavailable" in flags_json["flags"]
    assert update["analysis_state"] == "failed"
    assert update["analysis_error"] == "preview_unavailable"
    assert update["captured_at"] == "2026-04-05 16:20:25"
    assert row["review_state"] == "pending"
    assert conn.job_upserts == []


def test_jpeg_without_scr_preview_uses_original_screen_preview(local_layout, temp_media):
    # ResourceSpace does not create a 'scr' derivative for JPEG originals (the
    # JPEG itself is the screen-size image). The worker must still QC it,
    # downscaling to at most 1600px.
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 50
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    row = item_row(resource_id=ref)
    result, update, flags_json, conn = run_process(local_layout, ext="jpg", row=row)
    assert update["analysis_state"] == "ready"
    assert update["captured_at"] == "2026-04-05 16:20:25"
    assert "preview_unavailable" not in flags_json["flags"]
    assert "blur_review" not in flags_json["flags"]
    assert len(conn.job_upserts) == 1


def test_compute_quality_flags_sharp_vs_blurred(temp_media):
    import cv2

    from hmcc_worker.jobs.analyze_item import compute_quality_flags

    cfg = make_config(LocalLayout(temp_media / "fs"))
    sharp_path = make_jpeg(temp_media / "sharp.jpg", exif_datetime=None)
    blur_path = make_jpeg(temp_media / "blur.jpg", exif_datetime=None, blurred=True)
    sharp = cv2.imread(str(sharp_path))
    blur = cv2.imread(str(blur_path))
    sharp_q = compute_quality_flags(sharp, cfg)
    blur_q = compute_quality_flags(blur, cfg)
    assert "blur_review" in blur_q["flags"]
    assert "blur_review" not in sharp_q["flags"]
    assert sharp_q["metrics"]["sharpness_top"] > blur_q["metrics"]["sharpness_top"]


# ---------------------------------------------------------------------------
# Enqueueing group_duplicates
# ---------------------------------------------------------------------------
def test_ready_item_enqueues_group_duplicates_with_requeue(local_layout, temp_media):
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 49
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(
        make_jpeg(temp_media / "preview.jpg", exif_datetime=None).read_bytes()
    )
    row = item_row(resource_id=ref, event_id=77)
    result, update, _, conn = run_process(local_layout, ext="jpg", row=row)
    assert update["analysis_state"] == "ready"
    assert len(conn.job_upserts) == 1
    upsert = conn.job_upserts[0]
    sql = upsert["sql"]
    params = upsert["params"]
    assert "insert into hmcc_job" in sql.lower()
    assert "on duplicate key update" in sql.lower()
    assert "status in ('succeeded','failed','cancelled')" in sql.lower()
    # params: type, payload_json, dedupe_key, priority, max_attempts
    assert params[0] == "group_duplicates"
    assert json.loads(params[1]) == {"event_id": 77}
    assert params[2] == "group_duplicates:77"
    assert result["group_duplicates_dedupe_key"] == "group_duplicates:77"
    assert conn.commits >= 1


# ---------------------------------------------------------------------------
# Queue claim / finish retry policy
# ---------------------------------------------------------------------------
def _job_row(**overrides):
    row = {
        "id": 100,
        "type": "analyze_item",
        "payload_json": json.dumps(
            {"item_id": 1, "resource_id": 42, "event_id": 7, "batch_id": 3}
        ),
        "dedupe_key": "analyze_item:42",
        "status": "queued",
        "priority": 50,
        "attempts": 0,
        "max_attempts": 3,
        "available_at": "now",
        "locked_at": None,
        "locked_by": None,
        "last_error": None,
        "result_json": None,
        "created_at": "now",
        "updated_at": "now",
        "finished_at": None,
    }
    row.update(overrides)
    return row


def test_queue_retry_increments_attempts_and_sets_backoff_available_at():
    from hmcc_worker import queue

    fake = FakeConnection(job=_job_row(attempts=0, max_attempts=3))

    claimed = queue.claim_job(fake, "worker-1", ["analyze_item", "group_duplicates"])
    assert claimed is not None
    assert claimed["status"] == "running"
    assert claimed["attempts"] == 1
    assert claimed["locked_by"] == "worker-1"
    claim_sql = next(
        sql.lower()
        for sql, _params in fake.queries
        if "from hmcc_job" in sql.lower() and "for update skip locked" in sql.lower()
    )
    assert "for update skip locked" in claim_sql
    assert "status = 'queued'" in claim_sql
    assert "attempts = attempts + 1" in " ".join(q[0].lower() for q in fake.queries)

    # Attempt 1 failure -> queued with 60s backoff.
    queue.finish_job(fake, 100, "failed", None, "boom")
    assert fake.job["status"] == "queued"
    assert fake.job["attempts"] == 1
    assert fake.job["retry_delay_seconds"] == 60
    assert fake.job["available_at"] == "now+60s"
    assert fake.job["last_error"] == "boom"
    assert fake.job["locked_at"] is None

    # Attempt 2 failure -> queued with 300s backoff.
    claimed2 = queue.claim_job(fake, "worker-1", ["analyze_item"])
    assert claimed2["attempts"] == 2
    queue.finish_job(fake, 100, "failed", None, "boom2")
    assert fake.job["status"] == "queued"
    assert fake.job["attempts"] == 2
    assert fake.job["retry_delay_seconds"] == 300
    assert fake.job["available_at"] == "now+300s"

    # Attempt 3 failure (attempts == max_attempts) -> permanently failed.
    claimed3 = queue.claim_job(fake, "worker-1", ["analyze_item"])
    assert claimed3["attempts"] == 3
    queue.finish_job(fake, 100, "failed", None, "boom3")
    assert fake.job["status"] == "failed"
    assert fake.job["attempts"] == 3
    assert fake.job["finished_at"] == "now"
    assert fake.job["last_error"] == "boom3"

    assert queue.retry_policy(1, 3) == {"status": "queued", "delay_seconds": 60}
    assert queue.retry_policy(2, 3) == {"status": "queued", "delay_seconds": 300}
    assert queue.retry_policy(3, 3) == {"status": "failed", "delay_seconds": None}
    assert queue.retry_policy(4, 10) == {"status": "queued", "delay_seconds": 1800}
    assert fake.commits >= 6


def test_queue_finish_success_and_claim_none():
    from hmcc_worker import queue

    # No queued job available -> None, transaction not left open.
    empty = FakeConnection(job=None)
    assert queue.claim_job(empty, "worker-1", ["analyze_item"]) is None
    assert empty.rollbacks + empty.commits >= 1

    fake = FakeConnection(job=_job_row(attempts=0, max_attempts=3))
    queue.claim_job(fake, "worker-1", ["analyze_item"])
    queue.finish_job(fake, 100, "succeeded", {"ok": True, "flags": []}, None)
    assert fake.job["status"] == "succeeded"
    assert json.loads(fake.job["result_json"]) == {"ok": True, "flags": []}
    assert fake.job["locked_at"] is None
    assert fake.job["locked_by"] is None
    assert fake.job["finished_at"] == "now"


# ---------------------------------------------------------------------------
# Storage
# ---------------------------------------------------------------------------
def test_storage_local_paths_and_s3_original(temp_media):
    from hmcc_worker.storage import LocalFilestoreStorage, S3Storage

    layout = LocalLayout(temp_media / "filestore")
    ref = 123
    preview = layout.preview_path(ref, "scr", "jpg")
    preview.write_bytes(b"preview-bytes")
    original = layout.original_path(ref, "jpg")
    original.write_bytes(b"original-bytes")

    store = LocalFilestoreStorage(
        root=layout.root,
        scramble_key=layout.key,
        evenspread=True,
        metadata_provider=lambda rid: {"file_extension": "jpg"},
    )
    assert store.preview_path(ref, "scr") == preview
    assert store.preview_path(ref).read_bytes() == b"preview-bytes"
    with store.open_original(ref) as fh:
        assert fh.read() == b"original-bytes"

    # S3 implementation behind the same interface; fake boto3 client.
    class FakeS3:
        def __init__(self):
            self.keys = []

        def get_object(self, Bucket, Key):
            self.keys.append((Bucket, Key))
            return {"Body": io.BytesIO(b"s3-original")}

    fake_s3 = FakeS3()
    s3_store = S3Storage(
        filestore_root=layout.root,
        scramble_key=layout.key,
        evenspread=True,
        bucket="hmcc-dev",
        prefix="original/",
        metadata_provider=lambda rid: {"file_extension": "jpg"},
        client=fake_s3,
    )
    assert s3_store.preview_path(ref, "scr") == preview
    assert s3_store.open_original(ref).read() == b"s3-original"
    assert len(fake_s3.keys) == 1
    assert fake_s3.keys[0][0] == "hmcc-dev"


def test_config_from_env_parses_thresholds(monkeypatch, tmp_path):
    from hmcc_worker.config import Config

    env = {
        "HMCC_DB_HOST": "db",
        "HMCC_DB_USER": "u",
        "HMCC_DB_PASSWORD": "p",
        "HMCC_DB_NAME": "resourcespace",
        "HMCC_FILESTORE_PATH": str(tmp_path / "fs"),
        "HMCC_FILESTORE_SCRAMBLE_KEY": "abc",
        "HMCC_MIN_PREVIEW_PX": "900",
        "HMCC_BLUR_PERCENTILE": "20",
        "HMCC_BLUR_ABS_THRESHOLD": "12.5",
        "HMCC_DUP_TIME_WINDOW_S": "15",
        "HMCC_DUP_COSINE_THRESHOLD": "0.85",
        "HMCC_DUP_VIDEO_FRAMES": "8",
        "HMCC_WORKER_POLL_SECONDS": "0.5",
        "HMCC_OLLAMA_URL": "http://ollama:11434",
        "HMCC_ACTION_MODEL": "qwen-vl",
        "HMCC_S3_ENDPOINT": "http://minio:9000",
        "HMCC_S3_BUCKET": "hmcc",
        "HMCC_S3_ACCESS_KEY": "ak",
        "HMCC_S3_SECRET_KEY": "sk",
    }
    cfg = Config.from_env(env)
    assert cfg.db_host == "db"
    assert cfg.db_user == "u"
    assert cfg.db_name == "resourcespace"
    assert cfg.filestore_path == tmp_path / "fs"
    assert cfg.min_preview_px == 900
    assert cfg.blur_percentile == 20.0
    assert cfg.blur_abs_threshold == 12.5
    assert cfg.dup_time_window_s == 15
    assert cfg.dup_cosine_threshold == 0.85
    assert cfg.dup_video_frames == 8
    assert cfg.poll_seconds == 0.5
    assert cfg.ollama_url == "http://ollama:11434"
    assert cfg.action_model == "qwen-vl"
    assert cfg.s3_bucket == "hmcc"
    # Defaults
    default_cfg = Config.from_env({})
    assert default_cfg.min_preview_px == 1000
    assert default_cfg.blur_percentile == 15.0
    assert default_cfg.dup_time_window_s == 15
    assert default_cfg.dup_cosine_threshold == 0.85
    assert default_cfg.dup_video_frames == 8
    assert default_cfg.poll_seconds == 2.0


def test_main_module_imports_and_registry():
    from hmcc_worker import main
    from hmcc_worker.jobs import JOB_HANDLERS, PYTHON_JOB_TYPES

    assert callable(main.main)
    assert callable(main.run_forever)
    assert "analyze_item" in JOB_HANDLERS
    assert set(PYTHON_JOB_TYPES) >= {
        "analyze_item",
        "group_duplicates",
        "detect_faces_item",
        "cluster_faces",
        "suggest_actions",
    }


# ---------------------------------------------------------------------------
# Batch lifecycle coordination (closed batch -> ready when last item ready)
# ---------------------------------------------------------------------------
def test_analyze_item_promotes_closed_batch_when_no_pending_items(
    local_layout, temp_media
):
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 60
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(src.read_bytes())

    row = item_row(resource_id=ref, event_id=88, batch_id=19)
    result, update, flags_json, conn = run_process(local_layout, ext="jpg", row=row)
    assert update["analysis_state"] == "ready"
    assert len(conn.batch_updates) == 1
    sql, params = conn.batch_updates[0]
    low = " ".join(sql.lower().split())
    assert params == (19,)
    assert low.startswith("update hmcc_batch b set b.status = 'ready'")
    assert "b.analyzed_at = coalesce(b.analyzed_at, now())" in low
    assert "b.upload_closed_at is not null" in low
    assert "b.status in ('analyzing','uploading')" in low
    assert "pending_item.analysis_state = 'pending'" in low
    assert "not exists" in low
    # Batch row lock (FOR UPDATE) precedes item update and aggregate update,
    # all within one transaction (batch -> item lock order matching PHP).
    sql_events = [
        (index, " ".join(str(sql).lower().split()))
        for index, (kind, sql) in enumerate(conn.events)
        if kind == "sql"
    ]
    lock_index = next(
        index
        for index, sql in sql_events
        if "select id from hmcc_batch" in sql and "for update" in sql
    )
    item_index = next(
        index
        for index, sql in sql_events
        if "update hmcc_item set captured_at" in sql
    )
    batch_index = next(
        index
        for index, sql in sql_events
        if sql.startswith("update hmcc_batch b set b.status = 'ready'")
    )
    assert lock_index < item_index < batch_index
    assert conn.events[lock_index][1].lower().find("for update") >= 0
    kind_between = [
        kind
        for kind, _value in conn.events[lock_index + 1 : batch_index]
        if kind in ("begin", "commit", "rollback")
    ]
    assert kind_between == []
    assert conn.rollbacks == 0
    assert conn.commits == 1
    assert [params for _sql, params in conn.batch_updates] == [(19,)]
    assert result["batch_id"] == 19


def test_analyze_item_failed_item_still_runs_batch_promotion_check(
    local_layout, temp_media
):
    src = make_jpeg(temp_media / "photo.jpg", exif_datetime=None)
    ref = 61
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(src.read_bytes())

    row = item_row(resource_id=ref, event_id=89, batch_id=20)
    result, update, _, conn = run_process(local_layout, ext="jpg", row=row)
    assert update["analysis_state"] == "failed"
    assert len(conn.batch_updates) == 1
    assert conn.batch_updates[0][1] == (20,)


# ---------------------------------------------------------------------------
# Unbuffered cursor regression: every SELECT result must be consumed before
# the next execute on the same cursor (mysql-connector default cursor).
# ---------------------------------------------------------------------------
class _UnreadCheckingCursor:
    def __init__(self, db):
        self.db = db
        self.inner = FakeCursor(db)
        self.unread = False

    def execute(self, sql, params=None):
        if self.unread:
            raise RuntimeError("Unread result found")
        self.inner.execute(sql, params)
        norm = " ".join(sql.split()).lower()
        if norm.startswith("select"):
            self.unread = True
            self.db.open_select = norm
        return None

    def fetchone(self):
        if self.unread:
            self.db.consumed_selects.append(self.db.open_select)
        self.unread = False
        return self.inner.fetchone()

    def fetchall(self):
        if self.unread:
            self.db.consumed_selects.append(self.db.open_select)
        self.unread = False
        return self.inner.fetchall()

    def close(self):
        self.unread = False
        return self.inner.close()


class _UnreadCheckingConnection(FakeConnection):
    def __init__(self, **kwargs):
        super().__init__(**kwargs)
        self.open_select = None
        self.consumed_selects: list[str] = []

    def cursor(self, dictionary: bool = False):
        return _UnreadCheckingCursor(self)


def test_analyze_item_consumes_batch_lock_select_before_next_execute(
    local_layout, temp_media
):
    from hmcc_worker.context import WorkerContext
    from hmcc_worker.jobs import analyze_item

    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 62
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(src.read_bytes())

    row = item_row(resource_id=ref, event_id=90, batch_id=21)
    conn = _UnreadCheckingConnection(item=row)
    ctx = WorkerContext(
        config=make_config(local_layout),
        storage=make_storage(local_layout, "jpg"),
        conn=conn,
        worker_id="test-worker",
    )
    job = {
        "id": 1,
        "type": "analyze_item",
        "payload_json": json.dumps(
            {
                "item_id": row["id"],
                "resource_id": ref,
                "event_id": 90,
                "batch_id": 21,
            }
        ),
    }
    result = analyze_item.process(job, ctx)
    assert result["analysis_state"] == "ready"
    assert conn.rollbacks == 0
    lock_select = (
        "select id from hmcc_batch where id = %s for update"
    )
    assert lock_select in conn.consumed_selects
    assert "update hmcc_item set captured_at" in " ".join(
        sql.lower()
        for sql, _params in conn.queries
        if not str(sql).lower().lstrip().startswith("select")
    )
