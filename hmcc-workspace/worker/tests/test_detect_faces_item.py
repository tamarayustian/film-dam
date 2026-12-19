"""Tests for Task 10: photo/video face observation detection worker.

All detector tests are self-contained: a loopback HTTP server stands in for the
local faces service, synthetic JPEG/MP4 files are generated on disk, and a fake
DB tracks only hmcc_* writes so core ResourceSpace tables stay untouched.
"""
from __future__ import annotations

import json
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import cv2
import numpy as np
import pytest

from conftest import LocalLayout, make_jpeg, make_mp4


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------
def face_vector(index: int = 0, scale: float = 1.0) -> list[float]:
    vector = np.zeros(512, dtype=np.float32)
    vector[index % 512] = float(scale)
    return vector.tolist()


def face_payload(*, boxes=((10, 10, 120, 120),), scores=(0.92,), vector_indices=(0,)):
    faces = []
    for i, box in enumerate(boxes):
        faces.append(
            {
                "bbox": list(box),
                "det_score": float(scores[i % len(scores)]),
                "embedding": face_vector(vector_indices[i % len(vector_indices)], scale=3.0),
            }
        )
    return faces


def item_row(
    *,
    item_id: int = 1,
    resource_id: int = 101,
    event_id: int = 7,
    review_state: str = "keep",
    quarantined_at=None,
    original_filename: str = "photo.jpg",
    mime: str = "image/jpeg",
):
    return {
        "id": item_id,
        "item_id": item_id,
        "resource_id": resource_id,
        "event_id": event_id,
        "review_state": review_state,
        "quarantined_at": quarantined_at,
        "original_filename": original_filename,
        "mime": mime,
    }


class FakeDetectConnection:
    """In-memory fake for hmcc_item/resource/resource_face reads + hmcc writes."""

    def __init__(
        self,
        *,
        items: list[dict] | None = None,
        resources: dict[int, dict] | None = None,
        official_faces: dict[int, list[dict]] | None = None,
        observations: list[dict] | None = None,
    ):
        self.items = {int(i["resource_id"]): dict(i) for i in (items or [])}
        self.resources = {int(k): dict(v) for k, v in (resources or {}).items()}
        self.official_faces = {
            int(k): [dict(r) for r in v] for k, v in (official_faces or {}).items()
        }
        self.observations = [dict(o) for o in (observations or [])]
        self._next_obs_id = max([int(o["id"]) for o in self.observations] or [0]) + 1
        self.last_insert_id = None
        self.queries: list[tuple[str, object]] = []
        self.job_upserts: list[dict] = []
        self.commits = 0
        self.rollbacks = 0
        self.transactions = 0
        self._in_tx = False
        self._snapshot = None

    # -- transactions ----------------------------------------------------
    def cursor(self, dictionary: bool = False):
        return FakeDetectCursor(self)

    def start_transaction(self):
        self.transactions += 1
        if not self._in_tx:
            self._in_tx = True
            self._snapshot = (
                [dict(o) for o in self.observations],
                list(self.job_upserts),
                self._next_obs_id,
            )

    def commit(self):
        self.commits += 1
        self._in_tx = False
        self._snapshot = None

    def rollback(self):
        self.rollbacks += 1
        if self._snapshot is not None:
            observations, jobs, next_id = self._snapshot
            self.observations = observations
            self.job_upserts = jobs
            self._next_obs_id = next_id
        self._in_tx = False
        self._snapshot = None

    def close(self):
        pass

    # -- SQL dispatch ----------------------------------------------------
    def handle(self, sql: str, params):
        norm = " ".join(sql.split())
        low = norm.lower()
        self.last_insert_id = None

        if low.startswith("select") and "from hmcc_item i" in low:
            rid = int(params[0])
            item_id = int(params[1]) if len(params) > 1 else None
            row = self.items.get(rid)
            if row is None:
                return []
            if item_id is not None and int(row["id"]) != item_id:
                return []
            resource = self.resources.get(rid)
            out = dict(row)
            out.update(
                {
                    "item_id": int(row["id"]),
                    "resource_ref": rid if resource is not None else None,
                    "resource_extension": (
                        resource.get("file_extension") if resource is not None else None
                    ),
                    "resource_archive": (
                        resource.get("archive", 0) if resource is not None else None
                    ),
                }
            )
            return [out]

        if low.startswith("select") and "from resource_face" in low:
            rid = int(params[0])
            rows = [dict(r) for r in self.official_faces.get(rid, [])]
            rows.sort(key=lambda r: int(r.get("ref") or 0))
            return rows

        if low.startswith("select") and "from hmcc_face_observation" in low:
            rid = int(params[0])
            rows = [dict(o) for o in self.observations if int(o["resource_id"]) == rid]
            rows.sort(key=lambda o: int(o["id"]))
            return rows

        if low.startswith("insert into hmcc_face_observation"):
            (
                resource_id,
                source,
                source_ref,
                frame_time_seconds,
                bbox_json,
                det_score,
                embedding_blob,
                model,
            ) = params
            obs_id = self._next_obs_id
            self._next_obs_id += 1
            self.observations.append(
                {
                    "id": obs_id,
                    "resource_id": int(resource_id),
                    "source": source,
                    "source_ref": source_ref,
                    "frame_time_seconds": frame_time_seconds,
                    "bbox_json": bbox_json,
                    "det_score": det_score,
                    "embedding_blob": embedding_blob,
                    "model": model,
                }
            )
            self.last_insert_id = obs_id
            return []

        if low.startswith("update hmcc_face_observation"):
            source_ref, det_score, embedding_blob, model, bbox_json, obs_id = params
            for obs in self.observations:
                if int(obs["id"]) == int(obs_id):
                    obs["source_ref"] = source_ref
                    obs["det_score"] = det_score
                    obs["embedding_blob"] = embedding_blob
                    obs["model"] = model
                    obs["bbox_json"] = bbox_json
                    break
            return []

        if low.startswith("insert into hmcc_job"):
            self.job_upserts.append({"sql": norm, "params": params})
            return []

        if low.startswith("select last_insert_id"):
            return [{"id": self.last_insert_id}]

        return []

    def write_queries(self):
        out = []
        for sql, params in self.queries:
            low = " ".join(sql.split()).lower()
            if low.startswith(("insert ", "update ", "delete ", "replace ", "alter ")):
                out.append((" ".join(sql.split()), params))
        return out


class FakeDetectCursor:
    def __init__(self, db: FakeDetectConnection):
        self.db = db
        self.rows: list[dict] = []
        self.rowcount = 0
        self.lastrowid = None

    def execute(self, sql: str, params=None):
        self.db.queries.append((sql, params))
        self.rows = self.db.handle(sql, params)
        self.lastrowid = self.db.last_insert_id
        return None

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return list(self.rows)

    def close(self):
        pass


class FakeFaceService:
    """Loopback /extract_faces server with an inspectable request log."""

    def __init__(self):
        self.requests: list[dict] = []
        self.status = 200
        self.json_payload: object = []
        self.raw_payload: bytes | None = None
        self.handler = None
        self._lock = threading.Lock()
        service = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, fmt, *args):
                return

            def do_POST(self):
                length = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(length) if length else b""
                image_bytes = b""
                marker = b"\r\n\r\n"
                start = body.find(marker)
                head_end = body.rfind(b"\r\n--")
                if start != -1 and head_end > start:
                    image_bytes = body[start + len(marker) : head_end]
                image = None
                if image_bytes:
                    image = cv2.imdecode(
                        np.frombuffer(image_bytes, dtype=np.uint8), cv2.IMREAD_COLOR
                    )
                record = {
                    "path": self.path,
                    "content_type": self.headers.get("Content-Type", ""),
                    "body": body,
                    "image_shape": None if image is None else image.shape,
                }
                with service._lock:
                    call_index = len(service.requests)
                    service.requests.append(record)
                    status = service.status
                    payload = service.json_payload
                    if service.handler is not None:
                        status, payload = service.handler(record, call_index)
                    raw = service.raw_payload
                if raw is not None:
                    data = raw
                else:
                    data = json.dumps(payload).encode("utf-8")
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(data)))
                self.end_headers()
                try:
                    self.wfile.write(data)
                except BrokenPipeError:
                    pass

        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()

    @property
    def url(self) -> str:
        host, port = self.server.server_address[:2]
        return f"http://{host}:{port}"

    def set_response(self, payload, status: int = 200):
        self.status = status
        self.json_payload = payload
        self.raw_payload = None

    def set_raw(self, raw: bytes, status: int = 200):
        self.status = status
        self.raw_payload = raw

    def close(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=5)


@pytest.fixture
def face_service():
    service = FakeFaceService()
    try:
        yield service
    finally:
        service.close()


def make_ctx(conn, layout: LocalLayout | Path, *, ext: str = "jpg", **overrides):
    from hmcc_worker.config import Config
    from hmcc_worker.context import WorkerContext
    from hmcc_worker.storage import LocalFilestoreStorage

    root = layout.root if isinstance(layout, LocalLayout) else Path(layout)
    key = layout.key if isinstance(layout, LocalLayout) else ""
    evenspread = layout.evenspread if isinstance(layout, LocalLayout) else True
    values = dict(
        filestore_path=root,
        filestore_scramble_key=key,
        filestore_evenspread=evenspread,
    )
    values.update(overrides)
    cfg = Config(**values)
    storage = LocalFilestoreStorage(
        root=cfg.filestore_path,
        scramble_key=cfg.filestore_scramble_key,
        evenspread=cfg.filestore_evenspread,
        metadata_provider=lambda rid: {"file_extension": ext},
    )
    return WorkerContext(config=cfg, storage=storage, conn=conn, worker_id="test-worker")


def run_detect(ctx, *, resource_id: int, item_id: int | None = 1, event_id: int | None = 7):
    from hmcc_worker.jobs import detect_faces_item

    payload = {"resource_id": resource_id, "event_id": event_id}
    if item_id is not None:
        payload["item_id"] = item_id
    job = {"id": 1, "type": "detect_faces_item", "payload_json": json.dumps(payload)}
    return detect_faces_item.process(job, ctx)


def assert_hmcc_only_writes(conn: FakeDetectConnection):
    allowed = {
        "hmcc_face_observation",
        "hmcc_job",
        "hmcc_face_cluster",
        "hmcc_face_cluster_member",
    }
    writes = conn.write_queries()
    assert writes, "expected at least one hmcc write"
    for sql, _params in writes:
        low = sql.lower()
        assert low.startswith(("insert ", "update ", "delete "))  # never DDL
        for core in ("resource ", "resource_face", "resource_node", "field", "hmcc_item"):
            assert f" {core}" not in low.replace("resource_id", "").replace(
                "resource_ref", ""
            ), f"core write detected: {sql}"
        assert any(
            low.startswith(f"insert into {t}") or low.startswith(f"update {t}") or low.startswith(f"delete from {t}")
            for t in allowed
        ), f"non-hmcc write detected: {sql}"


@pytest.fixture
def layout(tmp_path: Path) -> LocalLayout:
    return LocalLayout(tmp_path / "filestore", key="test-scramble-key")


# ---------------------------------------------------------------------------
# Photo mirroring official resource_face rows
# ---------------------------------------------------------------------------
def test_photo_mirrors_official_faces_idempotently(tmp_path, layout, face_service):
    from hmcc_worker.face_math import decode_embedding
    from hmcc_worker.jobs import detect_faces_item

    row = item_row(resource_id=101, item_id=11)
    raw_a = np.zeros(512, dtype=np.float32)
    raw_a[0] = 5.0  # deliberately non-unit; mirror must normalize
    raw_b = np.zeros(512, dtype=np.float32)
    raw_b[1] = 2.0
    official = {
        101: [
            {
                "ref": 501,
                "resource": 101,
                "bbox": "[10.0, 20.0, 120.0, 140.0]",
                "det_score": 0.91,
                "vector_blob": raw_a.tobytes(),
            },
            {
                "ref": 502,
                "resource": 101,
                "bbox": "[200.0, 30.0, 300.0, 180.0]",
                "det_score": 0.84,
                "vector_blob": raw_b.tobytes(),
            },
        ]
    }
    conn = FakeDetectConnection(
        items=[row],
        resources={101: {"file_extension": "jpg", "archive": 0}},
        official_faces=official,
    )
    ctx = make_ctx(
        conn,
        layout,
        ext="jpg",
        faces_url=face_service.url,
        faces_timeout_s=5.0,
    )
    result = run_detect(ctx, resource_id=101, item_id=11)

    assert result["skipped"] is False
    assert result["resource_id"] == 101
    assert result["observations_mirrored"] == 2
    assert result["observations_inserted"] == 2
    assert result["observations_deduped"] == 0
    assert face_service.requests == []
    assert len(conn.observations) == 2
    assert {o["source"] for o in conn.observations} == {"resource_face"}
    assert {o["source_ref"] for o in conn.observations} == {501, 502}
    for obs in conn.observations:
        assert obs["frame_time_seconds"] is None
        assert obs["model"] == "official:insightface"
        assert len(obs["embedding_blob"]) == 2048
        vec = decode_embedding(obs["embedding_blob"])
        assert np.linalg.norm(vec) == pytest.approx(1.0, abs=1e-5)
        json.loads(obs["bbox_json"])
    assert result["cluster_faces_dedupe_key"] == "cluster_faces"
    assert result["cluster_faces_enqueued"] is True
    assert len(conn.job_upserts) == 1
    upsert = conn.job_upserts[0]
    assert upsert["params"][0] == "cluster_faces"
    assert upsert["params"][2] == "cluster_faces"
    assert "ON DUPLICATE KEY UPDATE" in upsert["sql"]
    assert "status IN ('succeeded','failed','cancelled')" in upsert["sql"]
    assert conn.commits == 1 and conn.rollbacks == 0
    assert_hmcc_only_writes(conn)

    # Rerun is idempotent: no duplicate observations, still enqueues/reclusters.
    result2 = run_detect(ctx, resource_id=101, item_id=11)
    assert result2["observations_inserted"] == 0
    assert result2["observations_mirrored"] == 0
    assert result2["observations_deduped"] == 2
    assert len(conn.observations) == 2
    assert len(conn.job_upserts) == 2
    assert_hmcc_only_writes(conn)


def test_photo_missing_official_rows_calls_local_faces_service(
    tmp_path, layout, face_service
):
    from hmcc_worker.face_math import decode_embedding
    from hmcc_worker.jobs import detect_faces_item

    row = item_row(resource_id=102, item_id=12)
    preview = layout.preview_path(102, "scr")
    make_jpeg(preview, width=1200, height=800)
    face_service.set_response(
        face_payload(
            boxes=((50, 60, 180, 200), (400, 80, 520, 230)),
            scores=(0.93, 0.88),
            vector_indices=(3, 7),
        )
    )
    conn = FakeDetectConnection(
        items=[row],
        resources={102: {"file_extension": "jpg", "archive": 0}},
    )
    ctx = make_ctx(conn, layout, ext="jpg", faces_url=face_service.url)

    result = run_detect(ctx, resource_id=102, item_id=12)
    assert result["skipped"] is False
    assert result["service_faces"] == 2
    assert result["observations_inserted"] == 2
    assert result["observations_mirrored"] == 0
    assert len(face_service.requests) == 1
    request = face_service.requests[0]
    assert request["path"] == "/extract_faces"
    assert request["content_type"].startswith("multipart/form-data;")
    assert b'name="file"' in request["body"]
    assert request["image_shape"] is not None
    assert len(conn.observations) == 2
    for obs in conn.observations:
        assert obs["source"] == "resource_face"
        assert obs["source_ref"] is None
        assert obs["frame_time_seconds"] is None
        assert obs["model"] == "local:insightface"
        assert len(obs["embedding_blob"]) == 2048
        vec = decode_embedding(obs["embedding_blob"])
        assert np.linalg.norm(vec) == pytest.approx(1.0, abs=1e-5)
        bbox = json.loads(obs["bbox_json"])
        assert len(bbox) == 4
    assert len(conn.job_upserts) == 1
    assert conn.job_upserts[0]["params"][0] == "cluster_faces"
    assert_hmcc_only_writes(conn)

    # Rerun is idempotent by resource + source + source_ref NULL + bbox key.
    result2 = run_detect(ctx, resource_id=102, item_id=12)
    assert result2["service_faces"] == 2
    assert result2["observations_inserted"] == 0
    assert result2["observations_deduped"] == 2
    assert len(conn.observations) == 2
    assert len(face_service.requests) == 2
    assert_hmcc_only_writes(conn)


def test_photo_jpeg_original_fallback_downscaled_to_preview_max(
    tmp_path, layout, face_service
):
    from hmcc_worker.jobs import detect_faces_item

    row = item_row(resource_id=103, item_id=13)
    original = layout.original_path(103, "jpg")
    make_jpeg(original, width=2000, height=1200)
    assert not layout.preview_path(103, "scr").exists()
    face_service.set_response([])
    conn = FakeDetectConnection(
        items=[row],
        resources={103: {"file_extension": "jpg", "archive": 0}},
    )
    ctx = make_ctx(
        conn,
        layout,
        ext="jpg",
        faces_url=face_service.url,
        preview_max_px=1600,
    )
    result = run_detect(ctx, resource_id=103, item_id=13)
    assert result["skipped"] is False
    assert result["service_faces"] == 0
    assert len(face_service.requests) == 1
    shape = face_service.requests[0]["image_shape"]
    assert shape is not None
    assert max(shape[0], shape[1]) <= 1600
    assert len(conn.job_upserts) == 1


def test_photo_backfill_adopts_prior_null_source_ref_observation(
    tmp_path, layout, face_service
):
    from hmcc_worker.jobs import detect_faces_item

    row = item_row(resource_id=104, item_id=14)
    make_jpeg(layout.preview_path(104, "scr"), width=1200, height=800)
    face_service.set_response(
        face_payload(boxes=((20, 30, 160, 180),), scores=(0.9,), vector_indices=(4,))
    )
    conn = FakeDetectConnection(
        items=[row],
        resources={104: {"file_extension": "jpg", "archive": 0}},
    )
    ctx = make_ctx(conn, layout, ext="jpg", faces_url=face_service.url)
    first = run_detect(ctx, resource_id=104, item_id=14)
    assert first["observations_inserted"] == 1
    assert conn.observations[0]["source_ref"] is None
    original_id = conn.observations[0]["id"]

    # Task 11 backfills official resource_face row with same bbox; rerun adopts
    # the existing observation instead of duplicating the face.
    raw = np.zeros(512, dtype=np.float32)
    raw[4] = 1.0
    conn.official_faces[104] = [
        {
            "ref": 777,
            "resource": 104,
            "bbox": "[20.0, 30.0, 160.0, 180.0]",
            "det_score": 0.9,
            "vector_blob": raw.tobytes(),
        }
    ]
    second = run_detect(ctx, resource_id=104, item_id=14)
    assert second["observations_adopted"] == 1
    assert second["observations_mirrored"] == 1
    assert second["observations_inserted"] == 0
    assert len(conn.observations) == 1
    assert conn.observations[0]["id"] == original_id
    assert conn.observations[0]["source_ref"] == 777
    assert conn.observations[0]["model"] == "official:insightface"
    assert len(face_service.requests) == 1
    assert_hmcc_only_writes(conn)


# ---------------------------------------------------------------------------
# Video frame sampling
# ---------------------------------------------------------------------------
def test_video_samples_frames_and_inserts_observations_idempotently(
    tmp_path, layout, face_service, monkeypatch
):
    from hmcc_worker.face_math import decode_embedding
    from hmcc_worker.jobs import detect_faces_item

    original = layout.original_path(201, "mp4")
    make_mp4(original, duration=2.5, width=320, height=180)
    row = item_row(
        resource_id=201,
        item_id=21,
        original_filename="clip.mp4",
        mime="video/mp4",
    )
    face_service.handler = lambda record, idx: (
        200,
        face_payload(
            boxes=((40, 20, 140, 120),),
            scores=(0.9,),
            vector_indices=(idx + 1,),
        ),
    )
    created_dirs: list[Path] = []
    real_mkdtemp = detect_faces_item.tempfile.mkdtemp

    def tracking_mkdtemp(*args, **kwargs):
        path = real_mkdtemp(*args, **kwargs)
        created_dirs.append(Path(path))
        return path

    monkeypatch.setattr(detect_faces_item.tempfile, "mkdtemp", tracking_mkdtemp)
    conn = FakeDetectConnection(
        items=[row],
        resources={201: {"file_extension": "mp4", "archive": 0}},
    )
    ctx = make_ctx(
        conn,
        layout,
        ext="mp4",
        faces_url=face_service.url,
        face_video_samples=2,
    )
    result = run_detect(ctx, resource_id=201, item_id=21)
    assert result["skipped"] is False
    assert result["media_kind"] == "video"
    assert result["frames_processed"] == 2
    assert result["frames_with_faces"] == 2
    assert result["service_faces"] == 2
    assert result["observations_inserted"] == 2
    assert len(face_service.requests) == 2
    assert created_dirs, "expected temp frame directory"
    assert all(not p.exists() for p in created_dirs)
    assert len(conn.observations) == 2
    for obs in conn.observations:
        assert obs["source"] == "video_frame"
        assert obs["source_ref"] is None
        assert obs["model"] == "local:insightface"
        assert len(obs["embedding_blob"]) == 2048
        assert obs["frame_time_seconds"] is not None
        assert 0 < float(obs["frame_time_seconds"]) < 2.5
        assert float(obs["frame_time_seconds"]) == pytest.approx(
            float(obs["frame_time_seconds"]), abs=1e-3
        )
        vec = decode_embedding(obs["embedding_blob"])
        assert np.linalg.norm(vec) == pytest.approx(1.0, abs=1e-5)
        bbox = json.loads(obs["bbox_json"])
        assert bbox == [40.0, 20.0, 140.0, 120.0]
    timestamps = sorted(float(o["frame_time_seconds"]) for o in conn.observations)
    assert timestamps[0] < timestamps[1]
    assert len(conn.job_upserts) == 1
    assert conn.job_upserts[0]["params"][0] == "cluster_faces"
    assert_hmcc_only_writes(conn)

    # Rerun idempotent: frames are re-sampled but observations dedupe.
    result2 = run_detect(ctx, resource_id=201, item_id=21)
    assert result2["frames_processed"] == 2
    assert result2["observations_inserted"] == 0
    assert result2["observations_deduped"] == 2
    assert len(conn.observations) == 2
    assert len(face_service.requests) == 4
    assert all(not p.exists() for p in created_dirs)
    assert_hmcc_only_writes(conn)


def test_video_temp_frames_cleaned_on_service_failure(
    tmp_path, layout, face_service, monkeypatch
):
    from hmcc_worker.jobs import detect_faces_item

    original = layout.original_path(202, "mp4")
    make_mp4(original, duration=2.5, width=320, height=180)
    row = item_row(
        resource_id=202,
        item_id=22,
        original_filename="clip.mp4",
        mime="video/mp4",
    )
    face_service.set_response({"not": "a list"})
    created_dirs: list[Path] = []
    real_mkdtemp = detect_faces_item.tempfile.mkdtemp

    def tracking_mkdtemp(*args, **kwargs):
        path = real_mkdtemp(*args, **kwargs)
        created_dirs.append(Path(path))
        return path

    monkeypatch.setattr(detect_faces_item.tempfile, "mkdtemp", tracking_mkdtemp)
    conn = FakeDetectConnection(
        items=[row],
        resources={202: {"file_extension": "mp4", "archive": 0}},
    )
    ctx = make_ctx(
        conn, layout, ext="mp4", faces_url=face_service.url, face_video_samples=2
    )
    with pytest.raises(detect_faces_item.FaceServiceError):
        run_detect(ctx, resource_id=202, item_id=22)
    assert created_dirs and all(not p.exists() for p in created_dirs)
    assert conn.observations == []
    assert conn.job_upserts == []
    assert conn.rollbacks >= 1 and conn.commits == 0


# ---------------------------------------------------------------------------
# Skips, transients, malformed service responses, core-table safety
# ---------------------------------------------------------------------------
@pytest.mark.parametrize(
    "review_state,quarantined_at",
    [("reject", None), ("keep", "2026-04-05 12:00:00")],
)
def test_rejected_or_quarantined_item_skipped_without_writes(
    tmp_path, layout, face_service, review_state, quarantined_at
):
    from hmcc_worker.jobs import detect_faces_item

    make_jpeg(layout.preview_path(301, "scr"), width=1200, height=800)
    row = item_row(
        resource_id=301,
        item_id=31,
        review_state=review_state,
        quarantined_at=quarantined_at,
    )
    face_service.set_response(face_payload())
    conn = FakeDetectConnection(
        items=[row],
        resources={301: {"file_extension": "jpg", "archive": 0}},
    )
    ctx = make_ctx(conn, layout, ext="jpg", faces_url=face_service.url)
    result = run_detect(ctx, resource_id=301, item_id=31)
    assert result["skipped"] is True
    assert "reject" in result["skip_reason"] or "quarant" in result["skip_reason"]
    assert result["observations_inserted"] == 0
    assert result["cluster_faces_enqueued"] is False
    assert face_service.requests == []
    assert conn.observations == []
    assert conn.job_upserts == []
    assert conn.write_queries() == []
    assert conn.rollbacks == 1 and conn.commits == 0


def test_missing_item_or_resource_skipped_with_diagnostic(
    tmp_path, layout, face_service
):
    from hmcc_worker.jobs import detect_faces_item

    conn = FakeDetectConnection(items=[], resources={401: {"file_extension": "jpg"}})
    ctx = make_ctx(conn, layout, ext="jpg", faces_url=face_service.url)
    result = run_detect(ctx, resource_id=401, item_id=41)
    assert result["skipped"] is True
    assert result["skip_reason"] == "item_not_found"
    assert result["observations_inserted"] == 0
    assert conn.observations == []
    assert conn.job_upserts == []
    assert face_service.requests == []
    assert conn.write_queries() == []

    # Item exists but its ResourceSpace resource row is gone -> skip safely.
    conn2 = FakeDetectConnection(
        items=[item_row(resource_id=402, item_id=42)], resources={}
    )
    ctx2 = make_ctx(conn2, layout, ext="jpg", faces_url=face_service.url)
    result2 = run_detect(ctx2, resource_id=402, item_id=42)
    assert result2["skipped"] is True
    assert result2["skip_reason"] == "resource_not_found"
    assert conn2.write_queries() == []


def test_photo_missing_preview_skips_cleanly(
    tmp_path, layout, face_service
):
    from hmcc_worker.jobs import detect_faces_item

    row = item_row(resource_id=403, item_id=43)
    conn = FakeDetectConnection(
        items=[row],
        resources={403: {"file_extension": "heic", "archive": 0}},
    )
    ctx = make_ctx(conn, layout, ext="heic", faces_url=face_service.url)
    result = run_detect(ctx, resource_id=403, item_id=43)
    assert result["skipped"] is True
    assert result["skip_reason"] == "photo_preview_unavailable"
    assert face_service.requests == []
    assert conn.observations == []
    assert conn.job_upserts == []
    assert conn.write_queries() == []


def test_transient_face_service_failure_propagates_and_rolls_back(
    tmp_path, layout, face_service
):
    from hmcc_worker.jobs import detect_faces_item

    make_jpeg(layout.preview_path(404, "scr"), width=1200, height=800)
    row = item_row(resource_id=404, item_id=44)
    face_service.set_response({"error": "busy"}, status=503)
    conn = FakeDetectConnection(
        items=[row],
        resources={404: {"file_extension": "jpg", "archive": 0}},
    )
    ctx = make_ctx(conn, layout, ext="jpg", faces_url=face_service.url)
    with pytest.raises(detect_faces_item.FaceServiceError):
        run_detect(ctx, resource_id=404, item_id=44)
    assert conn.observations == []
    assert conn.job_upserts == []
    assert conn.rollbacks >= 1
    assert conn.commits == 0
    assert conn.write_queries() == []


@pytest.mark.parametrize(
    "raw",
    [
        b"not-json",
        json.dumps({"faces": []}).encode(),
        json.dumps([{"bbox": [10, 10, 100, 100], "det_score": 0.9}]).encode(),
        json.dumps(
            [
                {
                    "bbox": [10, 10, 100, 100],
                    "det_score": 0.9,
                    "embedding": [1.0] * 511,
                }
            ]
        ).encode(),
        json.dumps(
            [
                {
                    "bbox": [100, 10, 10, 100],
                    "det_score": 0.9,
                    "embedding": face_vector(),
                }
            ]
        ).encode(),
        json.dumps(
            [
                {
                    "bbox": [10, 10, 100, 100],
                    "det_score": 1.5,
                    "embedding": face_vector(),
                }
            ]
        ).encode(),
    ],
)
def test_malformed_face_service_response_raises_and_writes_nothing(
    tmp_path, layout, face_service, raw
):
    from hmcc_worker.jobs import detect_faces_item

    make_jpeg(layout.preview_path(405, "scr"), width=1200, height=800)
    row = item_row(resource_id=405, item_id=45)
    face_service.set_raw(raw)
    conn = FakeDetectConnection(
        items=[row],
        resources={405: {"file_extension": "jpg", "archive": 0}},
    )
    ctx = make_ctx(conn, layout, ext="jpg", faces_url=face_service.url)
    with pytest.raises(detect_faces_item.FaceServiceError):
        run_detect(ctx, resource_id=405, item_id=45)
    assert conn.observations == []
    assert conn.job_upserts == []
    assert conn.rollbacks >= 1 and conn.commits == 0
    assert conn.write_queries() == []


@pytest.mark.parametrize(
    "overrides,reason",
    [
        ({"event_status": "cancelled"}, "event_cancelled"),
        ({"batch_status": "void"}, "batch_void"),
        ({"review_state": "pending"}, "not_accepted"),
    ],
)
def test_item_status_guards_skip_without_writes(
    tmp_path, layout, face_service, overrides, reason
):
    from hmcc_worker.jobs import detect_faces_item

    make_jpeg(layout.preview_path(110, "scr"), width=1200, height=800)
    row = item_row(resource_id=110, item_id=10)
    row.update(overrides)
    conn = FakeDetectConnection(
        items=[row],
        resources={110: {"file_extension": "jpg", "archive": 0}},
    )
    ctx = make_ctx(conn, layout, ext="jpg", faces_url=face_service.url)
    result = run_detect(ctx, resource_id=110, item_id=10)
    assert result["skipped"] is True
    assert result["skip_reason"] == reason
    assert conn.observations == []
    assert conn.job_upserts == []
    assert conn.write_queries() == []
    assert face_service.requests == []


def test_config_face_defaults_and_env_parsing():
    from hmcc_worker.config import Config

    defaults = Config.from_env({})
    assert defaults.faces_url == "http://faces:8001"
    assert defaults.faces_timeout_s == 30.0
    assert defaults.face_video_samples == 6
    assert defaults.min_face_det_score == 0.65
    assert defaults.min_face_bbox_px == 48
    assert defaults.face_cluster_threshold == 0.62

    cfg = Config.from_env(
        {
            "HMCC_FACES_URL": "http://127.0.0.1:9999",
            "HMCC_FACES_TIMEOUT_S": "12.5",
            "HMCC_FACE_VIDEO_SAMPLES": "4",
            "HMCC_MIN_FACE_DET_SCORE": "0.7",
            "HMCC_MIN_FACE_BBOX_PX": "64",
            "HMCC_FACE_CLUSTER_THRESHOLD": "0.68",
            "HMCC_FACES_ALLOWED_HOSTS": "faces.local, GPU.example",
        }
    )
    assert cfg.faces_url == "http://127.0.0.1:9999"
    assert cfg.faces_timeout_s == 12.5
    assert cfg.face_video_samples == 4
    assert cfg.min_face_det_score == 0.7
    assert cfg.min_face_bbox_px == 64
    assert cfg.face_cluster_threshold == 0.68
    assert cfg.faces_allowed_hosts == ("faces.local", "gpu.example")
