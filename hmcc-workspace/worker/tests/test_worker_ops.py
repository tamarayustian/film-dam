"""Worker ops hardening tests: local HTTP privacy gate (CLIP/faces), streaming
storage/materialization, stale/timeout queue handling, rerun coalescing and
batch lifecycle coordination. All HTTP tests use loopback servers only."""
from __future__ import annotations

import copy
import errno
import json
import re
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from types import SimpleNamespace

import pytest

from conftest import LocalLayout, make_jpeg


# ---------------------------------------------------------------------------
# Loopback HTTP helpers
# ---------------------------------------------------------------------------
class LoopbackServer:
    def __init__(self, responder):
        self.responder = responder
        self.requests: list[dict] = []
        outer = self

        class Handler(BaseHTTPRequestHandler):
            def _handle(self):
                length = int(self.headers.get("Content-Length", "0") or 0)
                body = self.rfile.read(length) if length else b""
                record = {
                    "method": self.command,
                    "path": self.path,
                    "headers": {k.lower(): v for k, v in self.headers.items()},
                    "body": body,
                }
                outer.requests.append(record)
                status, headers, payload = outer.responder(record, outer)
                self.send_response(status)
                for key, value in (headers or {}).items():
                    self.send_header(key, value)
                if not any(k.lower() == "content-length" for k in (headers or {})):
                    self.send_header("Content-Length", str(len(payload)))
                self.end_headers()
                try:
                    self.wfile.write(payload)
                except BrokenPipeError:
                    pass

            do_GET = _handle
            do_POST = _handle

            def log_message(self, *args):
                pass

        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self.server.server_address[1]}"

    def close(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=5)


def _resolver(mapping: dict[str, list[str]], default: list[str] | None = None):
    def resolve(host: str) -> list[str]:
        if host in mapping:
            return list(mapping[host])
        if default is not None:
            return list(default)
        raise OSError(f"unresolved test host {host}")

    return resolve


def _face_payload():
    embedding = [0.0] * 512
    embedding[0] = 1.0
    return [
        {
            "bbox": [10.0, 10.0, 50.0, 50.0],
            "det_score": 0.9,
            "embedding": embedding,
        }
    ]


@pytest.mark.parametrize(
    "endpoint",
    [
        "http://example.com:8000",
        "https://api.openai.com/v1",
        "http://8.8.8.8:8000",
        "http://203.0.113.10:8000",
        "http://172.32.0.1:8000",
        "http://[2001:4860:4860::8888]:8000",
        "http://user:pass@127.0.0.1:8000",
        "http://127.0.0.1:8000?x=1",
        "http://127.0.0.1:8000#frag",
        "http://[::ffff:127.0.0.1]:8000",
        "ftp://127.0.0.1:8000",
    ],
)
def test_clip_and_faces_reject_public_or_invalid_endpoints(endpoint):
    from hmcc_worker.jobs.detect_faces_item import request_extract_faces
    from hmcc_worker.jobs.group_duplicates import request_clip_vector
    from hmcc_worker.local_http import LocalEndpointError

    resolver = _resolver({}, default=["93.184.216.34"])
    with pytest.raises(LocalEndpointError):
        request_clip_vector(
            b"img", clip_url=endpoint, resolver=resolver, timeout=1
        )
    with pytest.raises(LocalEndpointError):
        request_extract_faces(
            b"img", faces_url=endpoint, resolver=resolver, timeout=1
        )


@pytest.mark.parametrize(
    "endpoint",
    [
        "http://2130706433:8000",
        "http://0x08080808:8000",
        "http://0177.0.0.1:8000",
        "http://017700000001:8000",
        "http://127.1:8000",
        "http://0x7f.0.0.1:8000",
    ],
)
def test_clip_and_faces_reject_ambiguous_hosts_without_dns(endpoint):
    from hmcc_worker.jobs.detect_faces_item import request_extract_faces
    from hmcc_worker.jobs.group_duplicates import request_clip_vector
    from hmcc_worker.local_http import LocalEndpointError

    calls: list[str] = []

    def resolver(host: str):
        calls.append(host)
        return ["127.0.0.1"]

    with pytest.raises(LocalEndpointError):
        request_clip_vector(b"img", clip_url=endpoint, resolver=resolver)
    with pytest.raises(LocalEndpointError):
        request_extract_faces(b"img", faces_url=endpoint, resolver=resolver)
    assert calls == []


def test_clip_and_faces_reject_mixed_or_public_resolution_and_allow_loopback():
    from hmcc_worker.jobs import detect_faces_item, group_duplicates
    from hmcc_worker.local_http import LocalEndpointError

    mixed = _resolver(
        {"clip": ["10.0.0.5", "8.8.8.8"], "faces": ["203.0.113.10"]}
    )
    with pytest.raises(LocalEndpointError):
        group_duplicates.request_clip_vector(
            b"img", clip_url="http://clip:8000", resolver=mixed
        )
    with pytest.raises(LocalEndpointError):
        detect_faces_item.request_extract_faces(
            b"img", faces_url="http://faces:8001", resolver=mixed
        )
    # Resolution failure is fail-closed; allowlisted host is operator choice.
    with pytest.raises(LocalEndpointError):
        group_duplicates.request_clip_vector(
            b"img", clip_url="http://clip:8000", resolver=_resolver({})
        )
    public_allow = _resolver({"clip.church.example": ["203.0.113.10"]})
    with pytest.raises(RuntimeError):
        # Passes endpoint validation (allowlisted), then fails transport/HTTP
        # validation only if it actually connects - use an opener trap instead.
        group_duplicates.request_clip_vector(
            b"img",
            clip_url="http://clip.church.example:8000",
            resolver=public_allow,
            allowed_hosts=("clip.church.example",),
            opener=lambda *a, **k: (_ for _ in ()).throw(RuntimeError("reached")),
        )


def test_clip_and_faces_loopback_success_and_proxy_ignored(monkeypatch):
    from hmcc_worker.jobs import detect_faces_item, group_duplicates

    clip = LoopbackServer(
        lambda req, srv: (200, {"Content-Type": "application/json"}, json.dumps([1.0, 0.0, 0.0]).encode())
    )
    faces = LoopbackServer(
        lambda req, srv: (200, {"Content-Type": "application/json"}, json.dumps(_face_payload()).encode())
    )
    trap = LoopbackServer(lambda req, srv: (500, {}, b"proxy-trap"))
    try:
        for name in (
            "HTTP_PROXY",
            "HTTPS_PROXY",
            "ALL_PROXY",
            "http_proxy",
            "https_proxy",
            "all_proxy",
        ):
            monkeypatch.setenv(name, trap.url)
        for name in ("NO_PROXY", "no_proxy"):
            monkeypatch.delenv(name, raising=False)
        assert group_duplicates.request_clip_vector(
            b"image-bytes", clip_url=clip.url, timeout=5
        ) == [1.0, 0.0, 0.0]
        result = detect_faces_item.request_extract_faces(
            b"image-bytes", faces_url=faces.url, timeout=5
        )
        assert len(result) == 1
        assert result[0]["det_score"] == pytest.approx(0.9)
        assert clip.requests and faces.requests
        assert trap.requests == []
    finally:
        clip.close()
        faces.close()
        trap.close()


def test_clip_and_faces_reject_redirects_without_following():
    from hmcc_worker.jobs import detect_faces_item, group_duplicates

    trap = LoopbackServer(lambda req, srv: (200, {}, b"trap"))
    target: dict[str, str] = {}

    def redirect_responder(req, srv):
        return 302, {"Location": target["url"] + req["path"]}, b""

    redirect = LoopbackServer(redirect_responder)
    try:
        target["url"] = trap.url
        with pytest.raises(RuntimeError, match="redirect"):
            group_duplicates.request_clip_vector(
                b"img", clip_url=redirect.url, timeout=5
            )
        with pytest.raises(detect_faces_item.FaceServiceError, match="redirect"):
            detect_faces_item.request_extract_faces(
                b"img", faces_url=redirect.url, timeout=5
            )
        assert len(redirect.requests) == 2
        assert trap.requests == []
    finally:
        redirect.close()
        trap.close()


# ---------------------------------------------------------------------------
# Streaming storage / materialization
# ---------------------------------------------------------------------------
class FakeS3Body:
    def __init__(self, data: bytes, *, fail_read: Exception | None = None):
        self.data = data
        self.pos = 0
        self.read_sizes: list[int] = []
        self.closed = False
        self.fail_read = fail_read

    def read(self, size=-1):
        self.read_sizes.append(size)
        if self.fail_read is not None:
            raise self.fail_read
        if size is None or int(size) < 0:
            size = len(self.data) - self.pos
        end = min(len(self.data), self.pos + int(size))
        chunk = self.data[self.pos : end]
        self.pos = end
        return chunk

    def close(self):
        self.closed = True


class FakeS3Client:
    def __init__(self, body):
        self.body = body
        self.keys: list[tuple[str, str]] = []

    def get_object(self, Bucket, Key):
        self.keys.append((Bucket, Key))
        return {"Body": self.body}


def test_s3_open_original_streams_without_buffering_and_closes(tmp_path):
    from hmcc_worker.storage import S3Storage

    layout = LocalLayout(tmp_path / "filestore")
    data = b"streamed-original-payload"
    body = FakeS3Body(data)
    client = FakeS3Client(body)
    store = S3Storage(
        filestore_root=layout.root,
        scramble_key=layout.key,
        bucket="bucket",
        prefix="original/",
        metadata_provider=lambda rid: {"file_extension": "jpg"},
        client=client,
    )
    assert body.read_sizes == []
    with store.open_original(7) as stream:
        assert not body.closed
        assert body.read_sizes == []
        assert stream.read(5) == data[:5]
        assert body.read_sizes == [5]
        assert stream.read(1024) == data[5:]
    assert body.closed is True
    # Bare read without context still works for compatibility.
    body2 = FakeS3Body(b"abc")
    store2 = S3Storage(
        filestore_root=layout.root,
        scramble_key=layout.key,
        bucket="bucket",
        metadata_provider=lambda rid: {"file_extension": "jpg"},
        client=FakeS3Client(body2),
    )
    assert store2.open_original(8).read() == b"abc"


class TrackedStream:
    def __init__(self, data: bytes, *, fail_read: Exception | None = None):
        self.data = data
        self.pos = 0
        self.read_sizes: list[int] = []
        self.closed = False
        self.fail_read = fail_read

    def __enter__(self):
        return self

    def __exit__(self, *args):
        self.closed = True
        return False

    def read(self, size=-1):
        self.read_sizes.append(size)
        if self.fail_read is not None:
            raise self.fail_read
        if size is None or int(size) < 0:
            raise AssertionError("materialize must read in bounded chunks")
        end = min(len(self.data), self.pos + int(size))
        chunk = self.data[self.pos : end]
        self.pos = end
        return chunk

    def close(self):
        self.closed = True


class FakeStorage:
    def __init__(self, stream):
        self.stream = stream

    def open_original(self, resource_id):
        return self.stream


def _materialize_ctx(storage, **config):
    from hmcc_worker.config import Config

    return SimpleNamespace(config=Config(**config), storage=storage)


def test_materialize_original_copies_in_chunks_and_cleans_up(monkeypatch):
    from hmcc_worker.jobs import analyze_item

    data = (b"0123456789abcdef" * (128 * 1024)) + b"tail"
    stream = TrackedStream(data)
    tmp_paths: list[Path] = []
    real_mkstemp = analyze_item.tempfile.mkstemp

    def tracking_mkstemp(*args, **kwargs):
        fd, name = real_mkstemp(*args, **kwargs)
        tmp_paths.append(Path(name))
        return fd, name

    monkeypatch.setattr(analyze_item.tempfile, "mkstemp", tracking_mkstemp)
    path, written = analyze_item._materialize_original(
        _materialize_ctx(FakeStorage(stream)), 1, "bin"
    )
    try:
        assert written is True
        assert path == tmp_paths[-1]
        assert path.read_bytes() == data
        assert stream.closed is True
        assert stream.read_sizes
        assert set(stream.read_sizes) == {analyze_item.COPY_CHUNK_SIZE}
    finally:
        path.unlink(missing_ok=True)


def test_materialize_original_size_and_disk_failure_cleanup(monkeypatch):
    from hmcc_worker.jobs import analyze_item

    tmp_paths: list[Path] = []
    real_mkstemp = analyze_item.tempfile.mkstemp

    def tracking_mkstemp(*args, **kwargs):
        fd, name = real_mkstemp(*args, **kwargs)
        tmp_paths.append(Path(name))
        return fd, name

    monkeypatch.setattr(analyze_item.tempfile, "mkstemp", tracking_mkstemp)

    stream = TrackedStream(b"x" * 100)
    with pytest.raises(analyze_item.OriginalMaterializationError) as exc_info:
        analyze_item._materialize_original(
            _materialize_ctx(FakeStorage(stream), max_original_bytes=50), 2, "bin"
        )
    assert exc_info.value.reason == "original_too_large"
    assert stream.closed is True
    assert tmp_paths[-1].exists() is False

    failing = TrackedStream(
        b"data", fail_read=OSError(errno.ENOSPC, "No space left on device")
    )
    with pytest.raises(analyze_item.OriginalMaterializationError) as exc_info2:
        analyze_item._materialize_original(
            _materialize_ctx(FakeStorage(failing)), 3, "bin"
        )
    assert exc_info2.value.reason == "original_write_failed"
    assert failing.closed is True
    assert tmp_paths[-1].exists() is False


def test_analyze_item_max_original_bytes_fails_clearly_with_cleanup(
    local_layout, temp_media, monkeypatch
):
    from hmcc_worker.jobs import analyze_item

    src = make_jpeg(temp_media / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    ref = 71
    local_layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    local_layout.preview_path(ref, "scr", "jpg").write_bytes(src.read_bytes())
    tmp_paths: list[Path] = []
    real_mkstemp = analyze_item.tempfile.mkstemp

    def tracking_mkstemp(*args, **kwargs):
        fd, name = real_mkstemp(*args, **kwargs)
        tmp_paths.append(Path(name))
        return fd, name

    monkeypatch.setattr(analyze_item.tempfile, "mkstemp", tracking_mkstemp)

    from test_analyze_item import item_row, run_process

    result, update, flags_json, conn = run_process(
        local_layout,
        ext="jpg",
        row=item_row(resource_id=ref),
        max_original_bytes=32,
    )
    assert update["analysis_state"] == "failed"
    assert "original_unavailable" in update["analysis_error"].split(",")
    assert "original_unavailable" in flags_json["flags"]
    assert "original_too_large" in flags_json["flags"]
    assert result["analysis_state"] == "failed"
    assert conn.job_upserts == []
    assert tmp_paths and all(not p.exists() for p in tmp_paths)


# ---------------------------------------------------------------------------
# Queue stale reclaim / timeout / rerun coalescing
# ---------------------------------------------------------------------------
def _job_row(**overrides):
    row = {
        "id": 100,
        "type": "analyze_item",
        "payload_json": json.dumps({"item_id": 1}),
        "dedupe_key": "analyze_item:42",
        "status": "queued",
        "priority": 50,
        "attempts": 0,
        "max_attempts": 3,
        "rerun_requested": 0,
        "available_at": "now",
        "available_now": True,
        "locked_age_seconds": None,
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


class FakeJobCursor:
    def __init__(self, db: "FakeJobConnection"):
        self.db = db
        self.rows: list[dict] = []
        self.lastrowid = None

    def execute(self, sql, params=None):
        self.db.queries.append((sql, params))
        self.rows = self.db.handle(sql, params or ())
        return None

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return list(self.rows)

    def close(self):
        pass


class FakeJobConnection:
    def __init__(self, jobs: list[dict] | None = None):
        self.jobs = {int(j["id"]): dict(j) for j in (jobs or [])}
        self.queries: list[tuple[str, object]] = []
        self.commits = 0
        self.rollbacks = 0
        self.transactions = 0
        self._in_tx = False
        self._snapshot = None

    def cursor(self, dictionary=False):
        return FakeJobCursor(self)

    def start_transaction(self):
        self.transactions += 1
        if not self._in_tx:
            self._in_tx = True
            self._snapshot = copy.deepcopy(self.jobs)

    def commit(self):
        self.commits += 1
        self._in_tx = False
        self._snapshot = None

    def rollback(self):
        self.rollbacks += 1
        if self._snapshot is not None:
            self.jobs = self._snapshot
        self._in_tx = False
        self._snapshot = None

    def close(self):
        pass

    def handle(self, sql, params):
        norm = " ".join(sql.split())
        low = norm.lower()
        params = tuple(params or ())

        if low.startswith("select") and "from hmcc_job where id = %s" in low:
            job = self.jobs.get(int(params[0]))
            return [dict(job)] if job else []

        if low.startswith("select") and "from hmcc_job where type in" in low:
            match = re.search(r"type in \(([^)]*)\)", low)
            count = match.group(1).count("%s") if match else 0
            types = list(params[:count])
            stale = int(params[count]) if len(params) > count else 0
            for job_id in sorted(self.jobs, key=lambda i: (self.jobs[i]["priority"], i)):
                job = self.jobs[job_id]
                if job["type"] not in types:
                    continue
                if job["status"] == "queued" and job.get("available_now", True):
                    return [dict(job)]
                if (
                    job["status"] == "running"
                    and stale > 0
                    and job.get("locked_age_seconds") is not None
                    and int(job["locked_age_seconds"]) >= stale
                    and int(job["attempts"]) < int(job["max_attempts"])
                ):
                    return [dict(job)]
            return []

        if low.startswith("update hmcc_job set status = 'failed', last_error = 'stale_timeout'"):
            stale = int(params[-1])
            for job in self.jobs.values():
                if (
                    job["status"] == "running"
                    and job["type"] in params[:-1]
                    and job.get("locked_age_seconds") is not None
                    and int(job["locked_age_seconds"]) >= stale
                    and int(job["attempts"]) >= int(job["max_attempts"])
                    and int(job.get("rerun_requested") or 0) == 0
                ):
                    job.update(
                        status="failed",
                        last_error="stale_timeout",
                        rerun_requested=0,
                        locked_at=None,
                        locked_by=None,
                        locked_age_seconds=None,
                        finished_at="now",
                    )
            return []

        if low.startswith(
            "update hmcc_job set status = 'queued', attempts = 0, rerun_requested = 0, available_at = now()"
        ):
            if "where status = 'running'" in low:
                stale = int(params[-1])
                for job in self.jobs.values():
                    if (
                        job["status"] == "running"
                        and job["type"] in params[:-1]
                        and job.get("locked_age_seconds") is not None
                        and int(job["locked_age_seconds"]) >= stale
                        and int(job["attempts"]) >= int(job["max_attempts"])
                        and int(job.get("rerun_requested") or 0) == 1
                    ):
                        job.update(
                            status="queued",
                            attempts=0,
                            rerun_requested=0,
                            available_now=True,
                            last_error=None,
                            result_json=None,
                            locked_at=None,
                            locked_by=None,
                            locked_age_seconds=None,
                            finished_at=None,
                        )
            else:
                job = self.jobs.get(int(params[0]))
                if job:
                    job.update(
                        status="queued",
                        attempts=0,
                        rerun_requested=0,
                        available_now=True,
                        last_error=None,
                        result_json=None,
                        locked_at=None,
                        locked_by=None,
                        locked_age_seconds=None,
                        finished_at=None,
                    )
            return []

        if low.startswith("update hmcc_job set status = 'running'"):
            job = self.jobs[int(params[1])]
            job.update(
                status="running",
                locked_by=params[0],
                locked_at="now",
                locked_age_seconds=0,
                attempts=int(job["attempts"]) + 1,
                available_now=False,
            )
            return []

        if low.startswith("update hmcc_job set status = 'succeeded'"):
            job = self.jobs[int(params[1])]
            job.update(
                status="succeeded",
                result_json=params[0],
                last_error=None,
                rerun_requested=0,
                locked_at=None,
                locked_by=None,
                locked_age_seconds=None,
                finished_at="now",
            )
            return []

        if low.startswith("update hmcc_job set status = 'cancelled'"):
            job = self.jobs[int(params[1])]
            job.update(
                status="cancelled",
                last_error=params[0],
                rerun_requested=0,
                locked_at=None,
                locked_by=None,
                locked_age_seconds=None,
                finished_at="now",
            )
            return []

        if low.startswith("update hmcc_job set status = 'queued', last_error = %s"):
            job = self.jobs[int(params[2])]
            job.update(
                status="queued",
                last_error=params[0],
                retry_delay_seconds=params[1],
                available_now=False,
                rerun_requested=0,
                locked_at=None,
                locked_by=None,
                locked_age_seconds=None,
                finished_at=None,
                result_json=None,
            )
            return []

        if low.startswith("update hmcc_job set status = 'failed', last_error = %s"):
            job = self.jobs[int(params[1])]
            job.update(
                status="failed",
                last_error=params[0],
                rerun_requested=0,
                locked_at=None,
                locked_by=None,
                locked_age_seconds=None,
                finished_at="now",
            )
            return []

        if low.startswith("insert into hmcc_job"):
            job_type, payload, dedupe, priority, max_attempts = params
            existing = next(
                (j for j in self.jobs.values() if j["dedupe_key"] == dedupe), None
            )
            if existing is None:
                new_id = max(self.jobs) + 1 if self.jobs else 1
                self.jobs[new_id] = _job_row(
                    id=new_id,
                    type=job_type,
                    payload_json=payload,
                    dedupe_key=dedupe,
                    priority=int(priority),
                    max_attempts=int(max_attempts),
                    rerun_requested=0,
                )
            else:
                existing["payload_json"] = payload
                existing["priority"] = int(priority)
                if existing["status"] == "running":
                    existing["rerun_requested"] = 1
                elif existing["status"] in ("succeeded", "failed", "cancelled"):
                    existing.update(
                        status="queued",
                        attempts=0,
                        rerun_requested=0,
                        available_now=True,
                        locked_at=None,
                        locked_by=None,
                        locked_age_seconds=None,
                        last_error=None,
                        finished_at=None,
                    )
            return []
        return []


def test_claim_job_reclaims_stale_running_and_handles_exhausted():
    from hmcc_worker import queue

    # Stale running under max attempts -> reclaimed by new worker, attempts+1.
    conn = FakeJobConnection(
        jobs=[
            _job_row(
                id=1,
                status="running",
                attempts=1,
                max_attempts=3,
                locked_age_seconds=2000,
                locked_by="dead-worker",
                available_now=False,
            )
        ]
    )
    claimed = queue.claim_job(conn, "worker-2", ["analyze_item"], stale_seconds=1800)
    assert claimed is not None
    assert claimed["id"] == 1
    assert claimed["attempts"] == 2
    assert claimed["locked_by"] == "worker-2"
    assert claimed["status"] == "running"
    assert conn.jobs[1]["attempts"] == 2

    # Fresh running lock is not stolen.
    fresh = FakeJobConnection(
        jobs=[
            _job_row(
                id=2,
                status="running",
                attempts=1,
                locked_age_seconds=10,
                locked_by="other-worker",
                available_now=False,
            )
        ]
    )
    assert queue.claim_job(fresh, "worker-2", ["analyze_item"], stale_seconds=1800) is None
    assert fresh.jobs[2]["status"] == "running"

    # Exhausted stale lock with no rerun -> terminal stale_timeout, not looped.
    exhausted = FakeJobConnection(
        jobs=[
            _job_row(
                id=3,
                status="running",
                attempts=3,
                max_attempts=3,
                rerun_requested=0,
                locked_age_seconds=2000,
                locked_by="dead-worker",
                available_now=False,
            )
        ]
    )
    assert queue.claim_job(exhausted, "worker-2", ["analyze_item"], stale_seconds=1800) is None
    assert exhausted.jobs[3]["status"] == "failed"
    assert exhausted.jobs[3]["last_error"] == "stale_timeout"
    assert exhausted.jobs[3]["locked_by"] is None

    # Exhausted stale lock with rerun_requested=1 -> requeued fresh and claimed.
    rerun = FakeJobConnection(
        jobs=[
            _job_row(
                id=4,
                status="running",
                attempts=3,
                max_attempts=3,
                rerun_requested=1,
                locked_age_seconds=2000,
                locked_by="dead-worker",
                available_now=False,
            )
        ]
    )
    reclaimed = queue.claim_job(rerun, "worker-2", ["analyze_item"], stale_seconds=1800)
    assert reclaimed is not None
    assert reclaimed["status"] == "running"
    assert reclaimed["attempts"] == 1
    assert rerun.jobs[4]["rerun_requested"] == 0


def test_claim_job_idle_queue_persists_stale_terminalization():
    from hmcc_worker import queue

    # No queued/claimable work: stale cleanup must still commit, not rollback.
    conn = FakeJobConnection(
        jobs=[
            _job_row(
                id=6,
                status="running",
                attempts=3,
                max_attempts=3,
                rerun_requested=0,
                locked_age_seconds=2000,
                locked_by="dead-worker",
                available_now=False,
            )
        ]
    )
    assert queue.claim_job(conn, "worker-2", ["analyze_item"], stale_seconds=1800) is None
    assert conn.rollbacks == 0
    assert conn.commits == 1
    job = conn.jobs[6]
    assert job["status"] == "failed"
    assert job["last_error"] == "stale_timeout"
    assert job["locked_by"] is None
    assert job["locked_at"] is None
    assert job["finished_at"] == "now"

    # Stale terminalization and claiming a different queued job commit together.
    conn2 = FakeJobConnection(
        jobs=[
            _job_row(
                id=7,
                status="running",
                attempts=3,
                max_attempts=3,
                rerun_requested=0,
                locked_age_seconds=2000,
                locked_by="dead-worker",
                available_now=False,
            ),
            _job_row(id=8, status="queued", attempts=0, priority=10, available_now=True),
        ]
    )
    claimed = queue.claim_job(conn2, "worker-2", ["analyze_item"], stale_seconds=1800)
    assert claimed is not None and claimed["id"] == 8
    assert conn2.rollbacks == 0
    assert conn2.commits == 1
    assert conn2.jobs[7]["status"] == "failed"
    assert conn2.jobs[7]["last_error"] == "stale_timeout"
    assert conn2.jobs[8]["status"] == "running"
    assert conn2.jobs[8]["attempts"] == 1


def test_claim_job_rolls_back_stale_cleanup_on_error():
    from hmcc_worker import queue

    class FailingClaimConnection(FakeJobConnection):
        def handle(self, sql, params):
            if "for update skip locked" in " ".join(sql.split()).lower():
                raise RuntimeError("simulated claim failure")
            return super().handle(sql, params)

    conn = FailingClaimConnection(
        jobs=[
            _job_row(
                id=9,
                status="running",
                attempts=3,
                max_attempts=3,
                rerun_requested=0,
                locked_age_seconds=2000,
                locked_by="dead-worker",
                available_now=False,
            )
        ]
    )
    with pytest.raises(RuntimeError, match="simulated claim failure"):
        queue.claim_job(conn, "worker-2", ["analyze_item"], stale_seconds=1800)
    assert conn.rollbacks == 1
    assert conn.commits == 0
    # Rollback restored the pre-transaction stale running state.
    assert conn.jobs[9]["status"] == "running"
    assert conn.jobs[9]["locked_by"] == "dead-worker"


def test_fake_job_connection_rollback_restores_snapshot():
    conn = FakeJobConnection(jobs=[_job_row(id=10, status="queued")])
    conn.start_transaction()
    conn.jobs[10]["status"] = "failed"
    conn.jobs[10]["last_error"] = "changed"
    conn.rollback()
    assert conn.jobs[10]["status"] == "queued"
    assert conn.jobs[10]["last_error"] is None


def test_enqueue_job_coalesces_running_and_requeues_terminal():
    from hmcc_worker import queue

    conn = FakeJobConnection(
        jobs=[
            _job_row(
                id=10,
                dedupe_key="group_duplicates:7",
                type="group_duplicates",
                status="running",
                attempts=2,
                locked_by="worker-1",
                locked_age_seconds=5,
                available_now=False,
            ),
            _job_row(
                id=11,
                dedupe_key="group_duplicates:8",
                type="group_duplicates",
                status="succeeded",
                attempts=2,
                result_json='{"old":true}',
                locked_by="old",
                locked_at="now",
                finished_at="now",
                available_now=False,
            ),
        ]
    )
    queue.enqueue_job(
        conn,
        "group_duplicates",
        {"event_id": 7, "reason": "new"},
        "group_duplicates:7",
        priority=10,
    )
    running = conn.jobs[10]
    assert running["status"] == "running"
    assert running["attempts"] == 2
    assert running["locked_by"] == "worker-1"
    assert running["rerun_requested"] == 1
    assert running["priority"] == 10
    assert json.loads(running["payload_json"]) == {"event_id": 7, "reason": "new"}

    queue.enqueue_job(
        conn,
        "group_duplicates",
        {"event_id": 8, "reason": "new"},
        "group_duplicates:8",
    )
    terminal = conn.jobs[11]
    assert terminal["status"] == "queued"
    assert terminal["attempts"] == 0
    assert terminal["rerun_requested"] == 0
    assert terminal["locked_at"] is None
    assert terminal["finished_at"] is None
    assert terminal["last_error"] is None
    assert terminal["available_now"] is True

    queue.enqueue_job(
        conn,
        "analyze_item",
        {"item_id": 9},
        "analyze_item:9",
    )
    fresh = next(j for j in conn.jobs.values() if j["dedupe_key"] == "analyze_item:9")
    assert fresh["status"] == "queued"
    assert fresh["attempts"] == 0
    assert fresh["rerun_requested"] == 0

    sql = queue.UPSERT_JOB_SQL.lower()
    assert "rerun_requested" in sql
    assert "if(status = 'running', 1," in sql
    assert "if(status in ('succeeded','failed','cancelled'), 0, rerun_requested)" in sql
    insert_sql = conn.queries[-1][0]
    assert "VALUES (%s, %s, %s, 'queued', %s, 0, %s, 0, NOW(), NOW(), NOW())" in insert_sql


def test_finish_job_rerun_requested_requeues_fresh_and_retry_clears_flag():
    from hmcc_worker import queue

    def running(**overrides):
        row = _job_row(
            status="running",
            attempts=1,
            max_attempts=3,
            rerun_requested=1,
            locked_by="worker-1",
            locked_at="now",
            available_now=False,
        )
        row.update(overrides)
        return FakeJobConnection(jobs=[row])

    # Success with rerun -> fresh queued.
    conn = running()
    queue.finish_job(conn, 100, "succeeded", {"ok": True}, None)
    job = conn.jobs[100]
    assert job["status"] == "queued"
    assert job["attempts"] == 0
    assert job["rerun_requested"] == 0
    assert job["available_now"] is True
    assert job["result_json"] is None
    assert job["locked_at"] is None
    assert job["finished_at"] is None

    # Normal success without rerun.
    conn = running(rerun_requested=0)
    queue.finish_job(conn, 100, "succeeded", {"ok": True}, None)
    assert conn.jobs[100]["status"] == "succeeded"
    assert conn.jobs[100]["result_json"] == '{"ok":true}'
    assert conn.jobs[100]["finished_at"] == "now"

    # Failure with retry available clears rerun flag (retry uses latest payload)
    # and applies configured backoff.
    conn = running()
    queue.finish_job(
        conn, 100, "failed", None, "boom", backoff_seconds=(7, 14, 28)
    )
    job = conn.jobs[100]
    assert job["status"] == "queued"
    assert job["attempts"] == 1
    assert job["rerun_requested"] == 0
    assert job["retry_delay_seconds"] == 7
    assert job["last_error"] == "boom"

    # Exhausted failure with rerun -> fresh queue instead of terminal failure.
    conn = running(attempts=3, max_attempts=3)
    queue.finish_job(conn, 100, "failed", None, "boom")
    job = conn.jobs[100]
    assert job["status"] == "queued"
    assert job["attempts"] == 0
    assert job["rerun_requested"] == 0
    assert job["last_error"] is None

    # Exhausted failure without rerun -> terminal failed.
    conn = running(attempts=3, max_attempts=3, rerun_requested=0)
    queue.finish_job(conn, 100, "failed", None, "boom")
    job = conn.jobs[100]
    assert job["status"] == "failed"
    assert job["last_error"] == "boom"
    assert job["rerun_requested"] == 0

    # Cancelled with rerun -> fresh queued.
    conn = running()
    queue.finish_job(conn, 100, "cancelled", None, "cancelled")
    assert conn.jobs[100]["status"] == "queued"
    assert conn.jobs[100]["attempts"] == 0
    assert conn.jobs[100]["rerun_requested"] == 0


def test_main_job_timeout_helper_restores_handler_and_timer():
    import signal

    from hmcc_worker import main

    old_handler = signal.getsignal(signal.SIGALRM)

    def slow(job, ctx):
        time.sleep(0.4)
        return {"never": True}

    with pytest.raises(main.JobTimeoutError):
        main._run_job_with_timeout(slow, {}, None, 0.03)
    assert signal.getsignal(signal.SIGALRM) == old_handler
    assert signal.getitimer(signal.ITIMER_REAL)[0] == 0.0

    assert main._run_job_with_timeout(lambda j, c: {"ok": True}, {}, None, 1.0) == {
        "ok": True
    }
    assert main._run_job_with_timeout(lambda j, c: {"ok": True}, {}, None, 0) == {
        "ok": True
    }
    assert signal.getsignal(signal.SIGALRM) == old_handler


def test_run_forever_enforces_timeout_and_passes_configured_backoff(monkeypatch):
    from hmcc_worker import main

    job = {"id": 55, "type": "analyze_item", "payload_json": "{}", "attempts": 1}
    stop_event = threading.Event()
    claims: list[dict] = []
    finishes: list[tuple] = []

    def fake_claim(conn, worker_id, types, *, stale_seconds=None):
        claims.append({"worker_id": worker_id, "stale_seconds": stale_seconds})
        return dict(job) if len(claims) == 1 else None

    def fake_finish(conn, job_id, status, result, error, *, backoff_seconds=None):
        finishes.append((job_id, status, result, error, backoff_seconds))
        stop_event.set()

    def slow_handler(job_arg, ctx):
        time.sleep(0.4)
        return {"never": True}

    monkeypatch.setattr(main.queue, "claim_job", fake_claim)
    monkeypatch.setattr(main.queue, "finish_job", fake_finish)
    monkeypatch.setitem(main.JOB_HANDLERS, "analyze_item", slow_handler)
    ctx = SimpleNamespace(
        config=SimpleNamespace(
            poll_seconds=0.01,
            job_timeout_s=0.03,
            job_stale_seconds=1234,
            retry_backoff_seconds=(7, 14, 28),
        ),
        conn=object(),
        worker_id="worker-test",
    )
    main.run_forever(ctx, stop_event=stop_event, job_types=["analyze_item"])
    assert claims[0]["stale_seconds"] == 1234
    assert len(finishes) == 1
    job_id, status, result, error, backoff = finishes[0]
    assert job_id == 55
    assert status == "failed"
    assert result is None
    assert "timed out" in error.lower()
    assert backoff == (7, 14, 28)


# ---------------------------------------------------------------------------
# Config env parsing
# ---------------------------------------------------------------------------
def test_config_ops_defaults_and_env_parsing():
    from hmcc_worker.config import Config

    defaults = Config.from_env({})
    assert defaults.job_stale_seconds == 1800
    assert defaults.job_timeout_s == 900.0
    assert defaults.max_original_bytes == 0
    assert defaults.clip_allowed_hosts == ()
    assert defaults.faces_allowed_hosts == ()

    cfg = Config.from_env(
        {
            "HMCC_JOB_STALE_SECONDS": "1200",
            "HMCC_JOB_TIMEOUT_S": "45.5",
            "HMCC_MAX_ORIGINAL_BYTES": "1048576",
            "HMCC_CLIP_ALLOWED_HOSTS": "clip.local, GPU.example ",
            "HMCC_FACES_ALLOWED_HOSTS": "faces.local",
        }
    )
    assert cfg.job_stale_seconds == 1200
    assert cfg.job_timeout_s == 45.5
    assert cfg.max_original_bytes == 1048576
    assert cfg.clip_allowed_hosts == ("clip.local", "gpu.example")
    assert cfg.faces_allowed_hosts == ("faces.local",)
