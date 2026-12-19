"""Tests for Task 12: local-Ollama-only action suggestions worker.

All tests are self-contained/offline: a loopback HTTP server stands in for the
local Ollama endpoint, synthetic JPEG/MP4 files are generated on disk, and a
fake DB tracks only hmcc_action_suggestion writes so core ResourceSpace tables
stay untouched.
"""
from __future__ import annotations

import base64
import copy
import json
import threading
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import cv2
import numpy as np
import pytest

from conftest import LocalLayout, make_jpeg, make_mp4

EXPECTED_LABELS = [
    "smiling",
    "praying",
    "laughing",
    "communion",
    "running",
    "preaching",
    "baptism",
    "worship",
    "talking",
    "chatting",
]


# ---------------------------------------------------------------------------
# Ollama loopback server
# ---------------------------------------------------------------------------
class FakeOllama:
    def __init__(self):
        self.requests: list[dict] = []
        self.status = 200
        self.content: str = json.dumps({"labels": []})
        self.raw_payload: bytes | None = None
        self.location: str | None = None
        self.handler = None
        self._lock = threading.Lock()
        service = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, fmt, *args):
                return

            def do_POST(self):
                length = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(length) if length else b""
                try:
                    decoded = json.loads(body.decode("utf-8"))
                except Exception:
                    decoded = None
                record = {
                    "path": self.path,
                    "headers": {k: v for k, v in self.headers.items()},
                    "body": body,
                    "json": decoded,
                }
                with service._lock:
                    call_index = len(service.requests)
                    service.requests.append(record)
                    status = service.status
                    content = service.content
                    raw = service.raw_payload
                    if service.handler is not None:
                        status, content = service.handler(record, call_index)
                if raw is not None:
                    data = raw
                else:
                    data = json.dumps(
                        {
                            "model": "test-model",
                            "message": {"role": "assistant", "content": content},
                            "done": True,
                        }
                    ).encode("utf-8")
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                if service.location is not None:
                    self.send_header("Location", service.location)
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

    def set_content(self, content: str, status: int = 200):
        self.status = status
        self.content = content
        self.raw_payload = None
        self.location = None

    def set_labels(self, labels: list[dict]):
        self.set_content(json.dumps({"labels": labels}))

    def set_raw(self, raw: bytes, status: int = 200):
        self.status = status
        self.raw_payload = raw
        self.location = None

    def set_redirect(self, location: str, status: int = 302):
        self.status = status
        self.content = ""
        self.raw_payload = b""
        self.location = location

    def close(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=5)


@pytest.fixture
def ollama():
    fake = FakeOllama()
    try:
        yield fake
    finally:
        fake.close()


# ---------------------------------------------------------------------------
# Fake DB (hmcc reads/writes only)
# ---------------------------------------------------------------------------
class FakeActionConnection:
    def __init__(
        self,
        *,
        resources: dict[int, dict] | None = None,
        items: dict[int, dict] | None = None,
        hidden: set[int] | None = None,
        suggestions: list[dict] | None = None,
        plugin_config: dict | None = None,
        resource_collections: dict[int, set[int]] | None = None,
    ):
        self.resources = {int(k): dict(v) for k, v in (resources or {}).items()}
        self.items = {int(k): dict(v) for k, v in (items or {}).items()}
        self.hidden = {int(v) for v in (hidden or set())}
        self.plugin_config = dict(plugin_config) if plugin_config is not None else None
        self.resource_collections = {
            int(k): {int(c) for c in v}
            for k, v in (resource_collections or {}).items()
        }
        self.suggestions = [dict(s) for s in (suggestions or [])]
        self._next_id = max([int(s.get("id") or 0) for s in self.suggestions] or [0]) + 1
        self.queries: list[tuple[str, object]] = []
        self.commits = 0
        self.rollbacks = 0
        self.transactions = 0
        self._in_tx = False
        self._snapshot = None

    def cursor(self, dictionary: bool = False):
        return FakeActionCursor(self)

    def start_transaction(self):
        self.transactions += 1
        if not self._in_tx:
            self._in_tx = True
            self._snapshot = (copy.deepcopy(self.suggestions), self._next_id)

    def commit(self):
        self.commits += 1
        self._in_tx = False
        self._snapshot = None

    def rollback(self):
        self.rollbacks += 1
        if self._snapshot is not None:
            suggestions, next_id = self._snapshot
            self.suggestions = suggestions
            self._next_id = next_id
        self._in_tx = False
        self._snapshot = None

    def close(self):
        pass

    def handle(self, sql: str, params):
        norm = " ".join(sql.split())
        low = norm.lower()
        if low.startswith("select") and "from resource r" in low:
            rid = int(params[0])
            resource = self.resources.get(rid)
            if resource is None:
                return []
            return [
                {
                    "resource_ref": rid,
                    "resource_extension": resource.get("file_extension"),
                    "resource_archive": resource.get("archive", 0),
                }
            ]
        if low.startswith("select") and "from hmcc_item i" in low:
            rid = int(params[0])
            item = self.items.get(rid)
            return [dict(item)] if item else []
        if low.startswith("select") and "from plugins" in low:
            if self.plugin_config is None:
                return []
            return [{"config_json": json.dumps(self.plugin_config)}]
        if low.startswith("select") and "from collection_resource cr" in low:
            rid = int(params[0])
            configured = {int(v) for v in params[1:]}
            if rid in self.hidden:
                return [{"resource": rid}]
            if self.resource_collections.get(rid, set()) & configured:
                return [{"resource": rid}]
            return []
        if low.startswith("select") and "from hmcc_action_suggestion" in low:
            rid = int(params[0])
            rows = [dict(s) for s in self.suggestions if int(s["resource_id"]) == rid]
            rows.sort(key=lambda s: int(s["id"]))
            return rows
        if low.startswith("insert into hmcc_action_suggestion"):
            (
                resource_id,
                label,
                confidence,
                provider,
                model,
                prompt_version,
                frame_time_seconds,
                evidence_note,
                analysis_run,
            ) = params
            row = {
                "id": self._next_id,
                "resource_id": int(resource_id),
                "label": label,
                "confidence": confidence,
                "provider": provider,
                "model": model,
                "prompt_version": prompt_version,
                "frame_time_seconds": frame_time_seconds,
                "evidence_note": evidence_note,
                "status": "pending",
                "reviewed_by": None,
                "reviewed_at": None,
                "created_at": "now",
                "analysis_run": analysis_run,
            }
            self._next_id += 1
            self.suggestions.append(row)
            return []
        if low.startswith("update hmcc_action_suggestion"):
            confidence, frame_time_seconds, evidence_note, analysis_run, suggestion_id = params
            for row in self.suggestions:
                if int(row["id"]) == int(suggestion_id) and row.get("status") == "pending":
                    row["confidence"] = confidence
                    row["frame_time_seconds"] = frame_time_seconds
                    row["evidence_note"] = evidence_note
                    row["analysis_run"] = analysis_run
                    break
            return []
        return []

    def write_queries(self):
        out = []
        for sql, params in self.queries:
            low = " ".join(sql.split()).lower()
            if low.startswith(("insert ", "update ", "delete ", "replace ", "alter ")):
                out.append((" ".join(sql.split()), params))
        return out


class FakeActionCursor:
    def __init__(self, db: FakeActionConnection):
        self.db = db
        self.rows: list[dict] = []
        self.rowcount = 0
        self.lastrowid = None

    def execute(self, sql: str, params=None):
        self.db.queries.append((sql, params))
        self.rows = self.db.handle(sql, params)
        return None

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return list(self.rows)

    def close(self):
        pass


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------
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
        action_model="test-vision-model",
        ollama_url="http://127.0.0.1:1",
        action_prompt_version="v1",
        action_max_frames=4,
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


def run_suggest(ctx, *, resource_id: int, item_id: int | None = None, event_id: int | None = None, provider: str | None = None):
    from hmcc_worker.jobs import suggest_actions

    payload: dict = {"resource_id": resource_id}
    if item_id is not None:
        payload["item_id"] = item_id
    if event_id is not None:
        payload["event_id"] = event_id
    if provider is not None:
        payload["provider"] = provider
    job = {"id": 1, "type": "suggest_actions", "payload_json": json.dumps(payload)}
    return suggest_actions.process(job, ctx)


def item_row(
    resource_id: int,
    *,
    item_id: int = 1,
    event_id: int = 7,
    review_state: str = "keep",
    quarantined_at=None,
    original_filename: str = "photo.jpg",
    mime: str = "image/jpeg",
    batch_status: str = "reviewed",
    event_status: str = "finalized",
):
    return {
        "item_id": item_id,
        "id": item_id,
        "resource_id": resource_id,
        "event_id": event_id,
        "review_state": review_state,
        "quarantined_at": quarantined_at,
        "original_filename": original_filename,
        "mime": mime,
        "batch_status": batch_status,
        "event_status": event_status,
    }


def item_resource_ids(labels: list[str], confidence: float = 0.9):
    return [
        {"label": label, "confidence": confidence, "evidence": f"evidence for {label}"}
        for label in labels
    ]


@pytest.fixture
def layout(tmp_path: Path) -> LocalLayout:
    return LocalLayout(tmp_path / "filestore", key="test-scramble-key")


# ---------------------------------------------------------------------------
# Taxonomy, prompt and parser
# ---------------------------------------------------------------------------
def test_action_labels_exact_taxonomy_and_canonicalization():
    from hmcc_worker import action_labels

    assert list(action_labels.ACTION_LABELS) == EXPECTED_LABELS
    assert action_labels.ACTION_LABEL_SET == set(EXPECTED_LABELS)
    assert action_labels.canonical_action_label("  SmIlInG ") == "smiling"
    assert action_labels.is_action_label("PRAYING") is True
    with pytest.raises(ValueError):
        action_labels.canonical_action_label("dancing")
    assert action_labels.canonical_action_label("dancing", strict=False) is None


def test_build_action_prompt_v1_contains_labels_and_strict_json_schema():
    from hmcc_worker.actions import build_action_prompt

    prompt = build_action_prompt("v1")
    for label in EXPECTED_LABELS:
        assert label in prompt
    assert '{"labels":[{"label"' in prompt
    assert "STRICT JSON" in prompt
    assert "never invent free-form tags" in prompt
    with pytest.raises(ValueError):
        build_action_prompt("v999")
    with pytest.raises(ValueError):
        build_action_prompt("")


def test_parse_action_response_accepts_labels_clamps_confidence_and_deduplicates():
    from hmcc_worker.actions import parse_action_response

    parsed = parse_action_response(
        json.dumps(
            {
                "labels": [
                    {"label": "SMILING", "confidence": 0.81234, "evidence": "  corner of mouth up "},
                    {"label": "praying", "confidence": 1.7, "evidence": "hands folded"},
                    {"label": "running", "confidence": -0.3, "evidence": None},
                    {"label": "smiling", "confidence": 0.95, "evidence": "wider smile"},
                ]
            }
        )
    )
    assert parsed == [
        {"label": "smiling", "confidence": 0.95, "evidence": "wider smile"},
        {"label": "praying", "confidence": 1.0, "evidence": "hands folded"},
        {"label": "running", "confidence": 0.0, "evidence": None},
    ]
    assert parse_action_response(json.dumps({"labels": []})) == []
    missing_evidence = parse_action_response(
        json.dumps({"labels": [{"label": "talking", "confidence": 0.5}]})
    )
    assert missing_evidence == [{"label": "talking", "confidence": 0.5, "evidence": None}]


@pytest.mark.parametrize(
    "raw",
    [
        "",
        "not json",
        "[]",
        "null",
        json.dumps({"labels": "smiling"}),
        json.dumps({"labels": {}}),
        json.dumps({"labels": [], "extra": 1}),
        json.dumps({"labels": ["smiling"]}),
        json.dumps({"labels": [{"confidence": 0.5}]}),
        json.dumps({"labels": [{"label": "smiling"}]}),
        json.dumps({"labels": [{"label": "smiling", "confidence": "0.5"}]}),
        json.dumps({"labels": [{"label": "smiling", "confidence": True}]}),
        json.dumps({"labels": [{"label": "smiling", "confidence": 0.5, "evidence": 7}]}),
        json.dumps({"labels": [{"label": "dancing", "confidence": 0.5, "evidence": "x"}]}),
        json.dumps({"labels": [{"label": "smiling", "confidence": 0.5, "evidence": "x", "extra": 1}]}),
        json.dumps({"labels": [{"label": "smiling", "confidence": float("nan")}]}),
    ],
)
def test_parse_action_response_rejects_malformed_or_unknown(raw):
    from hmcc_worker.actions import ActionParseError, parse_action_response

    with pytest.raises(ActionParseError):
        parse_action_response(raw)


# ---------------------------------------------------------------------------
# Ollama client + privacy gate
# ---------------------------------------------------------------------------
def _resolver(mapping: dict[str, list[str]], default: list[str] | None = None):
    def resolve(host: str) -> list[str]:
        if host in mapping:
            return list(mapping[host])
        if default is not None:
            return list(default)
        raise OSError(f"unresolved test host {host}")

    return resolve


def test_ollama_client_allows_local_and_private_endpoints():
    from hmcc_worker.ollama_client import OllamaClient

    resolver = _resolver(
        {
            "localhost": ["127.0.0.1", "::1"],
            "ollama": ["10.1.2.3"],
            "ollama.internal": ["10.1.2.4"],
            "gpu.local": ["192.168.1.20"],
            "host.docker.internal": ["192.168.65.2"],
            "ollama.church.example": ["10.1.2.5"],
        }
    )
    ok = [
        "http://localhost:11434",
        "http://127.0.0.1:11434",
        "http://[::1]:11434",
        "http://ollama:11434",
        "http://ollama.internal:11434",
        "http://gpu.local:11434",
        "http://host.docker.internal:11434",
        "http://10.1.2.3:11434",
        "http://172.16.0.5:11434",
        "http://172.31.255.1:11434",
        "http://192.168.1.20:11434",
        "http://[fd00::1]:11434",
    ]
    for endpoint in ok:
        client = OllamaClient(endpoint, "vision-model", timeout_s=5, resolver=resolver)
        assert client.endpoint == endpoint.rstrip("/")

    allowlisted = OllamaClient(
        "https://ollama.church.example:11434",
        "vision-model",
        timeout_s=5,
        resolver=resolver,
    )
    assert allowlisted.endpoint == "https://ollama.church.example:11434"


@pytest.mark.parametrize(
    "endpoint",
    [
        "",
        "ftp://localhost:11434",
        "http://example.com:11434",
        "https://api.openai.com/v1",
        "http://8.8.8.8:11434",
        "http://172.32.0.1:11434",
        "http://172.15.255.255:11434",
        "http://[2001:4860:4860::8888]:11434",
        "http://0.0.0.0:11434",
        "http://user:pass@localhost:11434",
        "http://localhost:11434?x=1",
        "http://localhost:11434#frag",
    ],
)
def test_ollama_client_rejects_public_or_invalid_endpoints(endpoint):
    from hmcc_worker.ollama_client import ActionConfigError, OllamaClient

    resolver = _resolver({}, default=["93.184.216.34"])
    with pytest.raises(ActionConfigError):
        OllamaClient(endpoint, "vision-model", timeout_s=5, resolver=resolver)


@pytest.mark.parametrize(
    "endpoint",
    [
        "http://2130706433:11434",
        "http://0x08080808:11434",
        "http://0177.0.0.1:11434",
        "http://017700000001:11434",
        "http://127.1:11434",
        "http://0x7f.0.0.1:11434",
        "http://[::ffff:127.0.0.1]:11434",
    ],
)
def test_ollama_client_rejects_ambiguous_numeric_hosts_without_dns(endpoint):
    from hmcc_worker.ollama_client import ActionConfigError, OllamaClient

    calls = []

    def resolver(host: str):
        calls.append(host)
        return ["127.0.0.1"]

    with pytest.raises(ActionConfigError):
        OllamaClient(endpoint, "vision-model", timeout_s=5, resolver=resolver)
    assert calls == []


def test_ollama_client_requires_all_resolved_addresses_local_private():
    from hmcc_worker.ollama_client import ActionConfigError, OllamaClient

    # Mixed private + public resolved addresses are rejected fail-closed.
    with pytest.raises(ActionConfigError):
        OllamaClient(
            "http://ollama:11434",
            "vision-model",
            timeout_s=5,
            resolver=_resolver({"ollama": ["10.0.0.5", "8.8.8.8"]}),
        )
    # A single-label host resolving to a public address is rejected.
    with pytest.raises(ActionConfigError):
        OllamaClient(
            "http://ollama:11434",
            "vision-model",
            timeout_s=5,
            resolver=_resolver({"ollama": ["203.0.113.10"]}),
        )
    # Resolution failure is fail-closed.
    with pytest.raises(ActionConfigError):
        OllamaClient(
            "http://ollama:11434",
            "vision-model",
            timeout_s=5,
            resolver=_resolver({}),
        )
    # Explicit allowlist host can resolve to a public address by operator choice.
    allowlisted = OllamaClient(
        "https://ollama.church.example:11434",
        "vision-model",
        timeout_s=5,
        allowed_hosts=("ollama.church.example",),
        resolver=_resolver({"ollama.church.example": ["203.0.113.10"]}),
    )
    assert allowlisted.endpoint == "https://ollama.church.example:11434"


def test_ollama_client_requires_model_and_image_and_never_calls_on_config_error():
    from hmcc_worker.ollama_client import ActionConfigError, OllamaClient

    calls = []

    def opener(*args, **kwargs):
        calls.append((args, kwargs))
        raise AssertionError("opener must not be called")

    local_resolver = _resolver({"localhost": ["127.0.0.1"]})
    with pytest.raises(ActionConfigError):
        OllamaClient("http://localhost:11434", "", timeout_s=5, resolver=local_resolver)
    with pytest.raises(ActionConfigError):
        OllamaClient("http://localhost:11434", "   ", timeout_s=5, resolver=local_resolver)
    with pytest.raises(ActionConfigError):
        OllamaClient(
            "http://example.com:11434",
            "vision-model",
            timeout_s=5,
            opener=opener,
            resolver=_resolver({"example.com": ["93.184.216.34"]}),
        )
    assert calls == []
    client = OllamaClient(
        "http://localhost:11434",
        "vision-model",
        timeout_s=5,
        opener=opener,
        resolver=local_resolver,
    )
    with pytest.raises(ActionConfigError):
        client.chat("prompt", b"")
    assert calls == []


def test_ollama_client_blocks_redirects_without_following(ollama):
    from hmcc_worker.ollama_client import OllamaClient, OllamaError

    trap = FakeOllama()
    try:
        ollama.set_redirect(trap.url + "/api/chat")
        client = OllamaClient(ollama.url, "test-model", timeout_s=5)
        with pytest.raises(OllamaError):
            client.chat("PROMPT-TEXT", b"\xff\xd8fake-jpeg")
        assert len(ollama.requests) == 1
        assert trap.requests == [], "redirect target must not be contacted"
    finally:
        trap.close()


def test_ollama_client_ignores_environment_proxies(ollama, monkeypatch):
    from hmcc_worker.ollama_client import OllamaClient

    trap = FakeOllama()
    try:
        labels = [{"label": "smiling", "confidence": 0.9, "evidence": "smile"}]
        ollama.set_labels(labels)
        proxy_env = trap.url
        for name in (
            "HTTP_PROXY",
            "HTTPS_PROXY",
            "ALL_PROXY",
            "http_proxy",
            "https_proxy",
            "all_proxy",
        ):
            monkeypatch.setenv(name, proxy_env)
        for name in ("NO_PROXY", "no_proxy"):
            monkeypatch.delenv(name, raising=False)
        client = OllamaClient(ollama.url, "test-model", timeout_s=5)
        content = client.chat("PROMPT-TEXT", b"\xff\xd8fake-jpeg")
        assert json.loads(content) == {"labels": labels}
        assert len(ollama.requests) == 1
        assert trap.requests == [], "environment proxy must not receive requests"
    finally:
        trap.close()


def test_ollama_client_posts_chat_json_and_validates_response(ollama):
    from hmcc_worker.ollama_client import OllamaClient, OllamaError

    labels = [{"label": "smiling", "confidence": 0.91, "evidence": "smile"}]
    ollama.set_labels(labels)
    image_bytes = b"\xff\xd8\xff\xe0fake-jpeg-bytes"
    client = OllamaClient(ollama.url, "test-model", timeout_s=5)
    content = client.chat("PROMPT-TEXT", image_bytes)
    assert json.loads(content) == {"labels": labels}
    assert len(ollama.requests) == 1
    request = ollama.requests[0]
    assert request["path"] == "/api/chat"
    assert request["headers"].get("Content-Type") == "application/json"
    assert "Authorization" not in request["headers"]
    body = request["json"]
    assert set(body.keys()) == {"model", "stream", "messages"}
    assert body["model"] == "test-model"
    assert body["stream"] is False
    assert len(body["messages"]) == 1
    message = body["messages"][0]
    assert set(message.keys()) == {"role", "content", "images"}
    assert message["role"] == "user"
    assert message["content"] == "PROMPT-TEXT"
    assert base64.b64decode(message["images"][0]) == image_bytes

    ollama.set_raw(b"not-json")
    with pytest.raises(OllamaError):
        client.chat("PROMPT-TEXT", image_bytes)
    ollama.set_raw(json.dumps({"message": {"content": 5}}).encode())
    with pytest.raises(OllamaError):
        client.chat("PROMPT-TEXT", image_bytes)
    ollama.set_raw(json.dumps({"done": True}).encode())
    with pytest.raises(OllamaError):
        client.chat("PROMPT-TEXT", image_bytes)
    ollama.set_raw(json.dumps({"message": {"content": "x"}}).encode(), status=500)
    with pytest.raises(OllamaError):
        client.chat("PROMPT-TEXT", image_bytes)


# ---------------------------------------------------------------------------
# Photo suggestions
# ---------------------------------------------------------------------------
def test_photo_calls_ollama_once_with_preview_jpeg_and_stores_pending(
    tmp_path, layout, ollama
):
    from hmcc_worker.jobs import suggest_actions

    preview = layout.preview_path(101, "scr")
    make_jpeg(preview, width=1600, height=1200)
    ollama.set_labels(
        [
            {"label": "smiling", "confidence": 0.87, "evidence": "people smiling"},
            {"label": "praying", "confidence": 0.64, "evidence": "hands folded"},
        ]
    )
    conn = FakeActionConnection(
        resources={101: {"file_extension": "jpg", "archive": 0}},
        items={101: item_row(101, item_id=11)},
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    result = run_suggest(ctx, resource_id=101, item_id=11, event_id=7)

    assert result["skipped"] is False
    assert result["resource_id"] == 101
    assert result["item_id"] == 11
    assert result["event_id"] == 7
    assert result["media_kind"] == "photo"
    assert result["images_processed"] == 1
    assert result["labels_pending"] == 2
    assert result["created_pending"] == 2
    assert result["updated_pending"] == 0
    assert result["model"] == "test-vision-model"
    assert result["prompt_version"] == "v1"
    assert result["provider"] == "ollama"
    uuid.UUID(result["analysis_run"])
    assert uuid.UUID(result["analysis_run"]).version == 4

    assert len(ollama.requests) == 1
    body = ollama.requests[0]["json"]
    assert set(body.keys()) == {"model", "stream", "messages"}
    message = body["messages"][0]
    assert set(message.keys()) == {"role", "content", "images"}
    assert "smiling" in message["content"] and "chatting" in message["content"]
    image = cv2.imdecode(
        np.frombuffer(base64.b64decode(message["images"][0]), dtype=np.uint8),
        cv2.IMREAD_COLOR,
    )
    assert image is not None
    assert max(image.shape[0], image.shape[1]) <= 2048
    raw_body = ollama.requests[0]["body"].decode("utf-8")
    assert "resource_id" not in message["content"]
    assert "hmcc" not in message["content"].lower()
    assert "Authorization" not in ollama.requests[0]["headers"]
    assert raw_body.count("images") == 1

    assert len(conn.suggestions) == 2
    by_label = {s["label"]: s for s in conn.suggestions}
    assert set(by_label) == {"smiling", "praying"}
    for label, row in by_label.items():
        assert row["resource_id"] == 101
        assert row["provider"] == "ollama"
        assert row["model"] == "test-vision-model"
        assert row["prompt_version"] == "v1"
        assert row["status"] == "pending"
        assert row["frame_time_seconds"] is None
        assert row["analysis_run"] == result["analysis_run"]
    assert by_label["smiling"]["confidence"] == pytest.approx(0.87)
    assert by_label["smiling"]["evidence_note"] == "people smiling"
    assert by_label["praying"]["confidence"] == pytest.approx(0.64)
    assert by_label["praying"]["evidence_note"] == "hands folded"

    writes = conn.write_queries()
    assert writes
    for sql, _params in writes:
        low = sql.lower()
        assert low.startswith("insert into hmcc_action_suggestion")
    assert conn.commits == 1
    assert conn.rollbacks >= 0
    from hmcc_worker.jobs import suggest_actions as mod

    assert hasattr(mod, "process")


def test_photo_preview_downscaled_to_2048_and_jpeg_original_fallback(
    tmp_path, layout, ollama
):
    from hmcc_worker.jobs import suggest_actions

    preview = layout.preview_path(102, "scr")
    make_jpeg(preview, width=3000, height=1500)
    ollama.set_labels([{"label": "talking", "confidence": 0.7, "evidence": "speaking"}])
    conn = FakeActionConnection(
        resources={102: {"file_extension": "jpg", "archive": 0}},
        items={102: item_row(102, item_id=12)},
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    run_suggest(ctx, resource_id=102, item_id=12)
    image = cv2.imdecode(
        np.frombuffer(
            base64.b64decode(ollama.requests[0]["json"]["messages"][0]["images"][0]),
            dtype=np.uint8,
        ),
        cv2.IMREAD_COLOR,
    )
    assert max(image.shape[0], image.shape[1]) <= 2048
    assert image.shape[0] != image.shape[1]

    # JPEG original fallback when scr preview is missing.
    original = layout.original_path(103, "jpg")
    make_jpeg(original, width=2400, height=1600)
    assert not layout.preview_path(103, "scr").exists()
    conn2 = FakeActionConnection(
        resources={103: {"file_extension": "jpg", "archive": 0}},
        items={103: item_row(103, item_id=13)},
    )
    ctx2 = make_ctx(conn2, layout, ext="jpg", ollama_url=ollama.url)
    ollama.requests.clear()
    result = run_suggest(ctx2, resource_id=103, item_id=13)
    assert result["images_processed"] == 1
    assert len(ollama.requests) == 1
    image2 = cv2.imdecode(
        np.frombuffer(
            base64.b64decode(ollama.requests[0]["json"]["messages"][0]["images"][0]),
            dtype=np.uint8,
        ),
        cv2.IMREAD_COLOR,
    )
    assert max(image2.shape[0], image2.shape[1]) <= 2048


def test_heic_raw_missing_preview_skips_without_decoding_original_or_calling(
    tmp_path, layout, ollama
):
    from hmcc_worker.jobs import suggest_actions

    # HEIC/RAW originals exist but are never decoded raw; no preview -> skip.
    for rid, ext in ((104, "heic"), (105, "cr2")):
        original = layout.original_path(rid, ext)
        original.parent.mkdir(parents=True, exist_ok=True)
        original.write_bytes(b"not-a-preview-raw-or-heic")
        conn = FakeActionConnection(
            resources={rid: {"file_extension": ext, "archive": 0}},
            items={rid: item_row(rid, item_id=rid)},
        )
        ctx = make_ctx(conn, layout, ext=ext, ollama_url=ollama.url)
        result = run_suggest(ctx, resource_id=rid, item_id=rid)
        assert result["skipped"] is True
        assert result["skip_reason"] == "photo_preview_unavailable"
        assert conn.suggestions == []
        assert conn.write_queries() == []
    assert ollama.requests == []


# ---------------------------------------------------------------------------
# Video sampling + aggregation
# ---------------------------------------------------------------------------
def test_video_samples_frames_aggregates_max_and_cleans_temp(
    tmp_path, layout, ollama, monkeypatch
):
    from hmcc_worker.jobs import suggest_actions

    original = layout.original_path(201, "mp4")
    make_mp4(original, duration=2.5, width=320, height=180)
    per_call = [
        {
            "labels": [
                {"label": "smiling", "confidence": 0.61, "evidence": "slight smile"},
                {"label": "worship", "confidence": 0.55, "evidence": "hands raised"},
            ]
        },
        {
            "labels": [
                {"label": "smiling", "confidence": 0.92, "evidence": "wide smile"},
                {"label": "singing", "confidence": 0.9, "evidence": "ignored invalid"},
            ]
        },
        {
            "labels": [
                {"label": "smiling", "confidence": 0.92, "evidence": "wide smile again"},
                {"label": "worship", "confidence": 0.77, "evidence": "singing together"},
            ]
        },
    ]

    def handler(record, idx):
        return 200, json.dumps(per_call[idx % len(per_call)])

    created_dirs_first: list[Path] = []
    real_mkdtemp = suggest_actions.tempfile.mkdtemp

    def tracking_mkdtemp(*args, **kwargs):
        path = real_mkdtemp(*args, **kwargs)
        created_dirs_first.append(Path(path))
        return path

    monkeypatch.setattr(suggest_actions.tempfile, "mkdtemp", tracking_mkdtemp)
    # Middle call has an unknown label -> parser rejects (retry semantics).
    ollama.handler = handler
    conn = FakeActionConnection(
        resources={201: {"file_extension": "mp4", "archive": 0}},
        items={201: item_row(201, item_id=21, original_filename="clip.mp4", mime="video/mp4")},
    )
    ctx = make_ctx(conn, layout, ext="mp4", ollama_url=ollama.url, action_max_frames=3)
    with pytest.raises(suggest_actions.ActionParseError):
        run_suggest(ctx, resource_id=201, item_id=21)
    assert conn.suggestions == []
    assert conn.rollbacks >= 1 and conn.commits == 0
    assert created_dirs_first and all(not p.exists() for p in created_dirs_first)

    # Fix the invalid label and rerun; per-label max + deterministic best evidence.
    per_call[1]["labels"][1] = {"label": "worship", "confidence": 0.88, "evidence": "singing"}
    ollama.requests.clear()
    created_dirs: list[Path] = []
    real_mkdtemp2 = suggest_actions.tempfile.mkdtemp

    def tracking_mkdtemp2(*args, **kwargs):
        path = real_mkdtemp2(*args, **kwargs)
        created_dirs.append(Path(path))
        return path

    monkeypatch.setattr(suggest_actions.tempfile, "mkdtemp", tracking_mkdtemp2)
    result = run_suggest(ctx, resource_id=201, item_id=21, event_id=7)
    assert result["skipped"] is False
    assert result["media_kind"] == "video"
    assert result["frames_processed"] == 3
    assert len(ollama.requests) == 3
    assert created_dirs and all(not p.exists() for p in created_dirs)
    assert len(conn.suggestions) == 2
    by_label = {s["label"]: s for s in conn.suggestions}
    assert by_label["smiling"]["confidence"] == pytest.approx(0.92)
    assert by_label["smiling"]["evidence_note"] == "wide smile"
    assert by_label["worship"]["confidence"] == pytest.approx(0.88)
    assert by_label["worship"]["evidence_note"] == "singing"
    for row in by_label.values():
        assert row["status"] == "pending"
        assert 0 < float(row["frame_time_seconds"]) < 2.5
        assert abs(float(row["frame_time_seconds"]) - round(float(row["frame_time_seconds"]), 3)) < 1e-9
    # Each frame JPEG is base64 and <=2048.
    for req in ollama.requests:
        image = cv2.imdecode(
            np.frombuffer(
                base64.b64decode(req["json"]["messages"][0]["images"][0]),
                dtype=np.uint8,
            ),
            cv2.IMREAD_COLOR,
        )
        assert image is not None and max(image.shape[:2]) <= 2048


# ---------------------------------------------------------------------------
# Preservation / idempotent rerun rules
# ---------------------------------------------------------------------------
def test_rerun_updates_pending_and_preserves_approved_and_rejected(tmp_path, layout, ollama):
    from hmcc_worker.jobs import suggest_actions

    preview = layout.preview_path(301, "scr")
    make_jpeg(preview, width=1000, height=800)
    existing = [
        {
            "id": 1,
            "resource_id": 301,
            "label": "smiling",
            "confidence": 0.4,
            "provider": "ollama",
            "model": "test-vision-model",
            "prompt_version": "v1",
            "frame_time_seconds": None,
            "evidence_note": "old evidence",
            "status": "pending",
            "analysis_run": "old-run",
        },
        {
            "id": 2,
            "resource_id": 301,
            "label": "praying",
            "confidence": 0.8,
            "provider": "ollama",
            "model": "older-model",
            "prompt_version": "v1",
            "frame_time_seconds": None,
            "evidence_note": "already approved",
            "status": "approved",
            "reviewed_by": 4,
            "reviewed_at": "2026-01-01 00:00:00",
            "analysis_run": "old-run",
        },
        {
            "id": 3,
            "resource_id": 301,
            "label": "running",
            "confidence": 0.7,
            "provider": "ollama",
            "model": "test-vision-model",
            "prompt_version": "v1",
            "frame_time_seconds": None,
            "evidence_note": "already rejected",
            "status": "rejected",
            "reviewed_by": 4,
            "reviewed_at": "2026-01-02 00:00:00",
            "analysis_run": "old-run",
        },
        {
            "id": 4,
            "resource_id": 301,
            "label": "laughing",
            "confidence": 0.5,
            "provider": "ollama",
            "model": "old-model-2",
            "prompt_version": "v1",
            "frame_time_seconds": None,
            "evidence_note": "rejected old version",
            "status": "rejected",
            "reviewed_by": 4,
            "reviewed_at": "2026-01-03 00:00:00",
            "analysis_run": "old-run",
        },
    ]
    ollama.set_labels(
        [
            {"label": "smiling", "confidence": 0.95, "evidence": "new smile"},
            {"label": "praying", "confidence": 0.99, "evidence": "new praying"},
            {"label": "running", "confidence": 0.99, "evidence": "new running"},
            {"label": "laughing", "confidence": 0.86, "evidence": "new laugh"},
            {"label": "baptism", "confidence": 0.72, "evidence": "water"},
        ]
    )
    conn = FakeActionConnection(
        resources={301: {"file_extension": "jpg", "archive": 0}},
        items={301: item_row(301, item_id=31)},
        suggestions=existing,
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    result = run_suggest(ctx, resource_id=301, item_id=31)

    assert result["skipped"] is False
    assert result["created_pending"] == 2  # laughing (old rejected version differs) + baptism
    assert result["updated_pending"] == 1  # smiling pending same key
    assert result["preserved_approved"] == 1
    assert result["preserved_rejected"] == 1
    assert result["labels_pending"] == 3
    rows = {int(s["id"]): s for s in conn.suggestions}
    assert len(conn.suggestions) == 6
    assert rows[1]["status"] == "pending"
    assert rows[1]["confidence"] == pytest.approx(0.95)
    assert rows[1]["evidence_note"] == "new smile"
    assert rows[1]["analysis_run"] == result["analysis_run"]
    assert rows[2] == existing[1]  # approved preserved untouched
    assert rows[3] == existing[2]  # rejected same key preserved untouched
    assert rows[4] == existing[3]  # old rejected version preserved
    assert rows[5]["label"] == "laughing" and rows[5]["status"] == "pending"
    assert rows[6]["label"] == "baptism" and rows[6]["status"] == "pending"
    # No row for approved label praying on the new key.
    assert not any(
        s["label"] == "praying" and s["model"] == "test-vision-model" for s in conn.suggestions
    )
    # No row for rejected same-key running on new model.
    assert sum(1 for s in conn.suggestions if s["label"] == "running") == 1

    # Rerun is idempotent: pending rows updated in place, no duplicates.
    result2 = run_suggest(ctx, resource_id=301, item_id=31)
    assert len(conn.suggestions) == 6
    assert result2["created_pending"] == 0
    assert result2["updated_pending"] == 3
    assert result2["preserved_approved"] == 1
    assert result2["preserved_rejected"] == 1
    assert conn.suggestions[3] == existing[3]
    assert conn.suggestions[4]["status"] == "pending"


# ---------------------------------------------------------------------------
# Configuration, privacy and transient failures
# ---------------------------------------------------------------------------
def test_missing_model_or_bad_provider_fails_cleanly_without_http(tmp_path, layout, ollama):
    from hmcc_worker.jobs import suggest_actions
    from hmcc_worker.ollama_client import ActionConfigError

    make_jpeg(layout.preview_path(401, "scr"), width=800, height=600)
    conn = FakeActionConnection(
        resources={401: {"file_extension": "jpg", "archive": 0}},
        items={401: item_row(401, item_id=41)},
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url, action_model="")
    with pytest.raises(ActionConfigError):
        run_suggest(ctx, resource_id=401, item_id=41)
    assert ollama.requests == []
    assert conn.write_queries() == []
    assert conn.suggestions == []

    ctx2 = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    with pytest.raises(ActionConfigError):
        run_suggest(ctx2, resource_id=401, item_id=41, provider="openai")
    assert ollama.requests == []

    conn3 = FakeActionConnection(
        resources={401: {"file_extension": "jpg", "archive": 0}},
        items={401: item_row(401, item_id=41)},
    )
    ctx3 = make_ctx(
        conn3, layout, ext="jpg", ollama_url="http://example.com:11434"
    )
    with pytest.raises(ActionConfigError):
        run_suggest(ctx3, resource_id=401, item_id=41)
    assert ollama.requests == []
    assert conn3.write_queries() == []


def test_transient_http_error_rolls_back_and_malformed_content_raises_parse_error(
    tmp_path, layout, ollama
):
    from hmcc_worker.jobs import suggest_actions
    from hmcc_worker.ollama_client import OllamaError

    make_jpeg(layout.preview_path(402, "scr"), width=800, height=600)
    conn = FakeActionConnection(
        resources={402: {"file_extension": "jpg", "archive": 0}},
        items={402: item_row(402, item_id=42)},
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    ollama.set_content("oops", status=500)
    with pytest.raises(OllamaError):
        run_suggest(ctx, resource_id=402, item_id=42)
    assert conn.suggestions == []
    assert conn.write_queries() == []
    assert conn.rollbacks >= 1 and conn.commits == 0

    ollama.set_content("not-json-content", status=200)
    with pytest.raises(suggest_actions.ActionParseError):
        run_suggest(ctx, resource_id=402, item_id=42)
    assert conn.suggestions == []
    assert conn.write_queries() == []
    assert conn.commits == 0


# ---------------------------------------------------------------------------
# Eligibility skips / backfill assets
# ---------------------------------------------------------------------------
@pytest.mark.parametrize(
    "item_kwargs,resource_kwargs,expected_reason",
    [
        ({"review_state": "reject"}, {"archive": 0}, "rejected_or_quarantined"),
        ({"quarantined_at": "2026-04-05 12:00:00"}, {"archive": 0}, "rejected_or_quarantined"),
        ({"review_state": "pending"}, {"archive": 0}, "not_accepted"),
        ({"batch_status": "void"}, {"archive": 0}, "batch_void"),
        ({"event_status": "cancelled"}, {"archive": 0}, "event_cancelled"),
        ({}, {"archive": 1}, "resource_not_active"),
    ],
)
def test_ineligible_assets_skipped_without_calls_or_writes(
    tmp_path, layout, ollama, item_kwargs, resource_kwargs, expected_reason
):
    from hmcc_worker.jobs import suggest_actions

    make_jpeg(layout.preview_path(501, "scr"), width=800, height=600)
    conn = FakeActionConnection(
        resources={501: {"file_extension": "jpg", **resource_kwargs}},
        items={501: item_row(501, item_id=51, **item_kwargs)},
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    result = run_suggest(ctx, resource_id=501, item_id=51)
    assert result["skipped"] is True
    assert result["skip_reason"] == expected_reason
    assert conn.suggestions == []
    assert conn.write_queries() == []
    assert ollama.requests == []


def test_missing_resource_or_stale_item_id_or_hidden_collection_skipped(
    tmp_path, layout, ollama
):
    from hmcc_worker.jobs import suggest_actions

    make_jpeg(layout.preview_path(502, "scr"), width=800, height=600)
    conn = FakeActionConnection(resources={}, items={})
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    result = run_suggest(ctx, resource_id=502, item_id=52)
    assert result["skipped"] is True and result["skip_reason"] == "resource_not_found"

    # Explicit item_id but no hmcc_item row -> stale item reference skipped.
    conn2 = FakeActionConnection(resources={502: {"file_extension": "jpg", "archive": 0}}, items={})
    ctx2 = make_ctx(conn2, layout, ext="jpg", ollama_url=ollama.url)
    result2 = run_suggest(ctx2, resource_id=502, item_id=52)
    assert result2["skipped"] is True and result2["skip_reason"] == "item_not_found"

    # Existing library asset without hmcc_item and no item_id is allowed.
    ollama.set_labels([{"label": "chatting", "confidence": 0.8, "evidence": "talking together"}])
    result3 = run_suggest(ctx2, resource_id=502)
    assert result3["skipped"] is False
    assert result3["media_kind"] == "photo"
    assert result3["images_processed"] == 1
    assert result3["item_id"] is None
    assert len(conn2.suggestions) == 1
    assert conn2.suggestions[0]["label"] == "chatting"

    # Library asset sitting in _Review/_Quarantine hidden collection is skipped.
    conn3 = FakeActionConnection(
        resources={503: {"file_extension": "jpg", "archive": 0}},
        items={},
        hidden={503},
    )
    ctx3 = make_ctx(conn3, layout, ext="jpg", ollama_url=ollama.url)
    ollama.requests.clear()
    result4 = run_suggest(ctx3, resource_id=503)
    assert result4["skipped"] is True
    assert result4["skip_reason"] == "hidden_collection"
    assert conn3.suggestions == []
    assert ollama.requests == []


def test_configured_hidden_collections_from_plugin_config_are_skipped(
    tmp_path, layout, ollama
):
    from hmcc_worker.jobs import suggest_actions

    make_jpeg(layout.preview_path(504, "scr"), width=800, height=600)
    make_jpeg(layout.preview_path(505, "scr"), width=800, height=600)
    plugin_config = {
        "hmcc_staging_collection_id": 55,
        "hmcc_quarantine_collection_id": "56",
        "hmcc_review_collection_id": None,
        "hmcc_library_collection_id": 99,
    }
    conn = FakeActionConnection(
        resources={
            504: {"file_extension": "jpg", "archive": 0},
            505: {"file_extension": "jpg", "archive": 0},
        },
        items={504: item_row(504, item_id=54), 505: item_row(505, item_id=55)},
        plugin_config=plugin_config,
        resource_collections={504: {55}, 505: {99}},
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    ollama.set_labels([{"label": "praying", "confidence": 0.8, "evidence": "hands folded"}])
    skipped = run_suggest(ctx, resource_id=504, item_id=54)
    assert skipped["skipped"] is True
    assert skipped["skip_reason"] == "hidden_collection"
    assert conn.suggestions == []
    assert conn.write_queries() == []
    assert ollama.requests == []

    # A resource only in the non-hidden library collection still processes.
    processed = run_suggest(ctx, resource_id=505, item_id=55)
    assert processed["skipped"] is False
    assert processed["media_kind"] == "photo"
    assert len(ollama.requests) == 1
    assert len(conn.suggestions) == 1
    assert conn.suggestions[0]["label"] == "praying"
    # Plugin config is read with a best-effort query; hidden check includes ids.
    plugin_queries = [
        sql for sql, _params in conn.queries if "from plugins" in sql.lower()
    ]
    assert len(plugin_queries) == 2


def test_hidden_collection_config_query_error_fails_closed(
    tmp_path, layout, ollama
):
    from hmcc_worker.jobs import suggest_actions

    make_jpeg(layout.preview_path(506, "scr"), width=800, height=600)

    class BrokenPluginConfigConnection(FakeActionConnection):
        def handle(self, sql, params):
            if "from plugins" in " ".join(sql.split()).lower():
                raise RuntimeError("plugin config lookup failed")
            return super().handle(sql, params)

    conn = BrokenPluginConfigConnection(
        resources={506: {"file_extension": "jpg", "archive": 0}},
        items={506: item_row(506, item_id=56)},
    )
    ctx = make_ctx(conn, layout, ext="jpg", ollama_url=ollama.url)
    with pytest.raises(RuntimeError, match="plugin config lookup failed"):
        run_suggest(ctx, resource_id=506, item_id=56)
    assert ollama.requests == []
    assert conn.suggestions == []


def test_malformed_payload_missing_resource_id_raises(tmp_path, layout):
    from hmcc_worker.jobs import suggest_actions

    conn = FakeActionConnection()
    ctx = make_ctx(conn, layout, ext="jpg")
    job = {"id": 1, "type": "suggest_actions", "payload_json": "{}"}
    with pytest.raises(ValueError):
        suggest_actions.process(job, ctx)


def test_config_action_defaults_and_env_parsing():
    from hmcc_worker.config import Config

    defaults = Config.from_env({})
    assert defaults.ollama_url == "http://ollama:11434"
    assert defaults.action_model == ""
    assert defaults.action_prompt_version == "v1"
    assert defaults.action_max_frames == 12
    assert defaults.action_timeout_s == 120.0
    assert defaults.action_allowed_hosts == ()

    cfg = Config.from_env(
        {
            "HMCC_OLLAMA_URL": "http://127.0.0.1:11435",
            "HMCC_ACTION_MODEL": "llava:13b",
            "HMCC_ACTION_PROMPT_VERSION": "v2",
            "HMCC_ACTION_MAX_FRAMES": "8",
            "HMCC_ACTION_TIMEOUT_S": "45",
            "HMCC_OLLAMA_ALLOWED_HOSTS": "ollama.church.example, GPU.example ",
        }
    )
    assert cfg.ollama_url == "http://127.0.0.1:11435"
    assert cfg.action_model == "llava:13b"
    assert cfg.action_prompt_version == "v2"
    assert cfg.action_max_frames == 8
    assert cfg.action_timeout_s == 45.0
    assert cfg.action_allowed_hosts == ("ollama.church.example", "gpu.example")


def test_suggest_actions_registered_in_job_handlers():
    from hmcc_worker import main
    from hmcc_worker.jobs import JOB_HANDLERS, PYTHON_JOB_TYPES, suggest_actions

    assert JOB_HANDLERS["suggest_actions"] is suggest_actions.process
    assert "suggest_actions" in PYTHON_JOB_TYPES
    assert callable(main.run_forever)
