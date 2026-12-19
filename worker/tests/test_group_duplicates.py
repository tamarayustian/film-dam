"""Tests for Task 6: event-level duplicate/repetitive-shot candidate grouping.

Pure helpers are tested without any database or network. Persistence tests use
an in-memory fake DB that mirrors the ResourceSpace/plugin schema closely
enough to verify transactions, replacement semantics and that core tables and
hmcc_item.review_state are never written. Video sampling tests use a local
loopback HTTP server as the CLIP service (no external network).
"""
from __future__ import annotations

import json
import tempfile
import threading
from datetime import datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import numpy as np
import pytest

from conftest import FakeConnection, LocalLayout, make_jpeg, make_mp4


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------
def vec_blob(*values: float) -> bytes:
    return np.asarray(values, dtype="<f4").tobytes()


def photo_item(item_id: int, captured_at: str, **extra) -> dict:
    row = {
        "id": item_id,
        "item_id": item_id,
        "resource_id": 1000 + item_id,
        "event_id": 7,
        "batch_id": 3,
        "original_filename": f"photo-{item_id}.jpg",
        "mime": "image/jpeg",
        "captured_at": captured_at,
        "review_state": "pending",
        "flags_json": None,
        "card_label": f"Card {item_id}",
        "resource_extension": "jpg",
    }
    row.update(extra)
    return row


def video_item(item_id: int, captured_at: str, duration: float | None = None, **extra) -> dict:
    flags_json = None
    if duration is not None:
        flags_json = json.dumps({"video": {"duration": duration}})
    row = photo_item(
        item_id,
        captured_at,
        original_filename=f"clip-{item_id}.mp4",
        mime="video/mp4",
        resource_extension="mp4",
        flags_json=flags_json,
        **extra,
    )
    return row


def make_config(tmp_path, **overrides):
    from hmcc_worker.config import Config

    values = dict(
        filestore_path=tmp_path / "filestore",
        filestore_scramble_key="test-scramble-key",
        filestore_evenspread=True,
    )
    values.update(overrides)
    return Config(**values)


class FakeCursor:
    def __init__(self, db: "FakeDuplicateConnection"):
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


class FakeDuplicateConnection:
    """In-memory fake for hmcc item/vector reads and duplicate table writes."""

    def __init__(self, *, items: list[dict], clip_vectors: dict[int, list[dict]] | None = None):
        self.items = [dict(i) for i in items]
        self.clip_vectors = clip_vectors or {}
        self.queries: list[tuple[str, object]] = []
        self.runs: list[dict] = []
        self.groups: list[dict] = []
        self.members: list[dict] = []
        self.job_upserts: list[dict] = []
        self.commits = 0
        self.rollbacks = 0
        self.transactions = 0
        self.last_insert_id: int | None = None
        self._next_run_id = 1
        self._next_group_id = 1
        self._in_tx = False
        self._snapshot = None

    # -- transaction lifecycle -------------------------------------------
    def cursor(self, dictionary: bool = False):
        return FakeCursor(self)

    def start_transaction(self):
        self.transactions += 1
        if not self._in_tx:
            self._in_tx = True
            self._snapshot = (
                [dict(r) for r in self.runs],
                [dict(g) for g in self.groups],
                [dict(m) for m in self.members],
            )

    def commit(self):
        self.commits += 1
        self._in_tx = False
        self._snapshot = None

    def rollback(self):
        self.rollbacks += 1
        if self._snapshot is not None:
            self.runs, self.groups, self.members = self._snapshot
        self._in_tx = False
        self._snapshot = None

    def close(self):
        pass

    # -- SQL dispatch -----------------------------------------------------
    def handle(self, sql: str, params):
        norm = " ".join(sql.split())
        low = norm.lower()
        self.last_insert_id = None

        if low.startswith("select") and "from hmcc_item" in low:
            event_id = int(params[0])
            rows = [
                dict(i, item_id=i["id"])
                for i in self.items
                if int(i["event_id"]) == event_id
                and str(i.get("review_state", "pending")) != "reject"
            ]
            rows.sort(key=lambda r: int(r["id"]))
            return rows

        if low.startswith("select") and "from resource_clip_vector" in low:
            resource_id = int(params[0])
            rows = [dict(r) for r in self.clip_vectors.get(resource_id, [])]
            rows = [r for r in rows if int(r.get("is_text") or 0) == 0]
            rows.sort(key=lambda r: int(r.get("ref") or 0))
            return rows

        if low.startswith("delete from hmcc_duplicate_member"):
            event_id = int(params[0])
            group_ids = {int(g["id"]) for g in self.groups if int(g["event_id"]) == event_id}
            self.members = [m for m in self.members if int(m["group_id"]) not in group_ids]
            return []

        if low.startswith("delete from hmcc_duplicate_group"):
            event_id = int(params[0])
            self.groups = [g for g in self.groups if int(g["event_id"]) != event_id]
            return []

        if low.startswith("insert into hmcc_duplicate_run"):
            event_id = int(params[0])
            run_key = params[1] if len(params) > 1 else None
            run_id = self._next_run_id
            self._next_run_id += 1
            self.runs.append(
                {
                    "id": run_id,
                    "event_id": event_id,
                    "run_key": run_key,
                    "created_at": "now",
                }
            )
            self.last_insert_id = run_id
            return []

        if low.startswith("insert into hmcc_duplicate_group"):
            event_id = int(params[0])
            run_id = int(params[1])
            group_id = self._next_group_id
            self._next_group_id += 1
            self.groups.append(
                {
                    "id": group_id,
                    "event_id": event_id,
                    "run_id": run_id,
                    "created_at": "now",
                }
            )
            self.last_insert_id = group_id
            return []

        if low.startswith("insert into hmcc_duplicate_member"):
            self.members.append(
                {
                    "group_id": int(params[0]),
                    "item_id": int(params[1]),
                    "similarity_score": params[2],
                }
            )
            return []

        if low.startswith("insert into hmcc_job"):
            self.job_upserts.append({"sql": norm, "params": params})
            return []

        if low.startswith("update hmcc_item") or low.startswith("delete from hmcc_item"):
            # Workers must never do this. Record it so tests can assert absence.
            return []

        if "last_insert_id" in low:
            return [{"id": self.last_insert_id}]

        return []

    # -- convenience ------------------------------------------------------
    def groups_for_current_event(self, event_id: int) -> dict[tuple[int, ...], dict[int, float]]:
        out: dict[tuple[int, ...], dict[int, float]] = {}
        for group in self.groups:
            if int(group["event_id"]) != int(event_id):
                continue
            members = [m for m in self.members if int(m["group_id"]) == int(group["id"])]
            items = tuple(sorted(int(m["item_id"]) for m in members))
            out[items] = {
                int(m["item_id"]): float(m["similarity_score"]) for m in members
            }
        return out


def make_context(conn, tmp_path, **config_overrides):
    from hmcc_worker.context import WorkerContext
    from hmcc_worker.storage import LocalFilestoreStorage

    cfg = make_config(tmp_path, **config_overrides)
    storage = LocalFilestoreStorage(
        root=cfg.filestore_path,
        scramble_key=cfg.filestore_scramble_key,
        evenspread=cfg.filestore_evenspread,
        metadata_provider=lambda rid: {"file_extension": "mp4"},
    )
    return WorkerContext(config=cfg, storage=storage, conn=conn, worker_id="test-worker")


def run_job(ctx, event_id: int = 7):
    from hmcc_worker.jobs import group_duplicates

    job = {
        "id": 1,
        "type": "group_duplicates",
        "payload_json": json.dumps({"event_id": event_id}),
    }
    return group_duplicates.process(job, ctx)


def clip_row(resource_id: int, frame_number=None, vector=(1.0, 0.0, 0.0), ref=None) -> dict:
    return {
        "ref": ref if ref is not None else resource_id * 10 + (frame_number or 0),
        "resource": resource_id,
        "frame_number": frame_number,
        "is_text": 0,
        "vector_blob": vec_blob(*vector),
    }


# ---------------------------------------------------------------------------
# Pure helpers
# ---------------------------------------------------------------------------
def test_item_similarity_single_vectors_and_guards():
    from hmcc_worker.jobs.group_duplicates import item_similarity

    assert item_similarity([1.0, 0.0], [2.0, 0.0]) == pytest.approx(1.0)
    assert item_similarity([1.0, 0.0], [-1.0, 0.0]) == pytest.approx(-1.0)
    assert item_similarity([1.0, 0.0], [0.0, 1.0]) == pytest.approx(0.0)
    # Zero/empty/mismatched vectors never produce NaN or crash.
    assert item_similarity([0.0, 0.0], [1.0, 0.0]) == 0.0
    assert item_similarity([], [1.0, 0.0]) == 0.0
    assert item_similarity([1.0, 0.0], []) == 0.0
    assert item_similarity([1.0, 0.0], [1.0, 0.0, 0.0]) == 0.0
    # Values are clamped to [-1, 1] even with float noise.
    val = item_similarity([1.0000001, 0.0], [1.0, 0.0])
    assert -1.0 <= val <= 1.0


def test_item_similarity_video_frame_vectors_max_and_mean():
    from hmcc_worker.jobs.group_duplicates import item_similarity

    video_frames = [[1.0, 0.0], [0.0, 1.0]]
    photo = [1.0, 0.0]
    assert item_similarity(video_frames, photo) == pytest.approx(1.0)
    assert item_similarity(video_frames, photo, aggregate="mean") == pytest.approx(0.5)

    other_frames = [[0.0, 1.0], [-1.0, 0.0]]
    # pairwise cosines: (1,0)-(0,1)=0, (1,0)-(-1,0)=-1, (0,1)-(0,1)=1, (0,1)-(-1,0)=0
    assert item_similarity(video_frames, other_frames) == pytest.approx(1.0)
    assert item_similarity(video_frames, other_frames, aggregate="mean") == pytest.approx(0.0)

    # Item dicts carrying vectors are also accepted.
    assert item_similarity(
        {"id": 1, "vectors": video_frames},
        {"id": 2, "vector": photo},
    ) == pytest.approx(1.0)


def test_build_edges_requires_visual_and_time_proximity():
    from hmcc_worker.jobs.group_duplicates import build_edges

    items = [
        photo_item(1, "2026-04-05 16:20:00"),
        photo_item(2, "2026-04-05 16:20:05"),  # +5s: within window
        photo_item(3, "2026-04-05 16:30:05"),  # +605s from item 1, +600s from item 2
    ]
    vectors = {
        1: [1.0, 0.0],
        2: [1.0, 0.0],
        3: [1.0, 0.0],
    }
    edges = build_edges(items, vectors, cosine_threshold=0.85, time_window_s=15)
    assert edges == [(1, 2, pytest.approx(1.0))]

    # Threshold is inclusive; below threshold is excluded.
    edges_exact = build_edges(
        items[:2],
        {1: [1.0, 0.0], 2: [1.0, 0.0]},
        cosine_threshold=1.0,
        time_window_s=15,
    )
    assert len(edges_exact) == 1
    edges_low = build_edges(
        [photo_item(1, "2026-04-05 16:20:00"), photo_item(2, "2026-04-05 16:20:05")],
        {1: [1.0, 0.0], 2: [0.0, 1.0]},
        cosine_threshold=0.85,
        time_window_s=15,
    )
    assert edges_low == []


def test_build_edges_missing_time_and_cross_event_never_groups():
    from hmcc_worker.jobs.group_duplicates import build_edges

    items = [
        photo_item(1, "2026-04-05 16:20:00", event_id=7),
        photo_item(2, None, event_id=7),
        photo_item(3, "2026-04-05 16:20:01", event_id=8),
    ]
    edges = build_edges(
        items,
        {1: [1.0, 0.0], 2: [1.0, 0.0], 3: [1.0, 0.0]},
        cosine_threshold=0.85,
        time_window_s=15,
    )
    assert edges == []


def test_build_edges_video_span_overlap_and_flags_duration():
    from hmcc_worker.jobs.group_duplicates import build_edges

    # Video starts 20s before the photo but lasts 25s, so the time spans overlap.
    video = video_item(1, "2026-04-05 16:20:00", duration=25)
    photo_overlap = photo_item(2, "2026-04-05 16:20:20")
    photo_late = photo_item(3, "2026-04-05 16:20:45")  # gap 20s after video end
    edges = build_edges(
        [video, photo_overlap, photo_late],
        {1: [1.0, 0.0], 2: [1.0, 0.0], 3: [1.0, 0.0]},
        cosine_threshold=0.85,
        time_window_s=15,
    )
    assert [e[:2] for e in edges] == [(1, 2)]

    # flags_json duration is read when duration_s is absent.
    video2 = video_item(1, "2026-04-05 16:20:00", duration=25)
    edges2 = build_edges(
        [video2, photo_overlap],
        {1: [1.0, 0.0], 2: [1.0, 0.0]},
        cosine_threshold=0.85,
        time_window_s=15,
    )
    assert [e[:2] for e in edges2] == [(1, 2)]


def test_build_edges_optional_hash_corroboration():
    from hmcc_worker.jobs.group_duplicates import build_edges

    items = [
        photo_item(1, "2026-04-05 16:20:00"),
        photo_item(2, "2026-04-05 16:20:02"),
    ]
    vectors = {1: [1.0, 0.0], 2: [1.0, 0.0]}
    # Disabled (no threshold): CLIP+time is enough.
    assert len(build_edges(items, vectors, cosine_threshold=0.85, time_window_s=15)) == 1
    # Enabled and matching hashes: edge kept.
    assert len(
        build_edges(
            items,
            vectors,
            cosine_threshold=0.85,
            time_window_s=15,
            hashes={1: 0b1010, 2: 0b1011},
            hash_max_distance=1,
        )
    ) == 1
    # Enabled and mismatched or missing hash: conservatively skipped.
    assert (
        build_edges(
            items,
            vectors,
            cosine_threshold=0.85,
            time_window_s=15,
            hashes={1: 0b0000, 2: 0b1111},
            hash_max_distance=1,
        )
        == []
    )
    assert (
        build_edges(
            items,
            vectors,
            cosine_threshold=0.85,
            time_window_s=15,
            hashes={1: 0b0000},
            hash_max_distance=1,
        )
        == []
    )


def test_connected_components_deterministic_with_isolated():
    from hmcc_worker.jobs.group_duplicates import connected_components

    edges = [(1, 2, 0.9), (2, 3, 0.9), (5, 4, 0.9)]
    components = connected_components([5, 4, 3, 2, 1, 6], edges)
    assert components == [[1, 2, 3], [4, 5], [6]]
    assert connected_components([1, 2], []) == [[1], [2]]


def test_limit_large_components_splits_conservatively_and_deterministically():
    from hmcc_worker.jobs.group_duplicates import limit_large_components

    # Complete graph of 20 nodes capped at 5 -> deterministic cliques.
    ids = list(range(1, 21))
    edges = [(a, b, 0.9) for i, a in enumerate(ids) for b in ids[i + 1 :]]
    groups = limit_large_components([ids], edges, 5)
    flattened = [item for g in groups for item in g]
    assert sorted(flattened) == ids
    assert all(2 <= len(g) <= 5 for g in groups)
    assert groups == limit_large_components([ids], edges, 5)
    assert all(g == sorted(g) for g in groups)

    # A long chain must not become one huge group; pairs are conservatively kept.
    chain_ids = list(range(1, 11))
    chain_edges = [(i, i + 1, 0.9) for i in chain_ids[:-1]]
    chain_groups = limit_large_components([chain_ids], chain_edges, 4)
    assert all(2 <= len(g) <= 4 for g in chain_groups)
    assert chain_groups == limit_large_components([chain_ids], chain_edges, 4)
    # Every returned group is a clique in the edge graph.
    edge_set = {frozenset((a, b)) for a, b, _ in chain_edges}
    for g in chain_groups:
        for i, a in enumerate(g):
            for b in g[i + 1 :]:
                assert frozenset((a, b)) in edge_set


def test_dhash_optional_helpers():
    from hmcc_worker.jobs.group_duplicates import dhash_from_image, hamming_distance

    rng = np.random.default_rng(1)
    img = rng.integers(0, 255, size=(64, 64, 3), dtype=np.uint8)
    a = dhash_from_image(img)
    b = dhash_from_image(img.copy())
    assert a == b
    assert hamming_distance(a, b) == 0
    assert hamming_distance(0b0000, 0b1111) == 4


def test_config_duplicate_defaults_and_env(monkeypatch):
    from hmcc_worker.config import Config

    default_cfg = Config.from_env({})
    assert default_cfg.clip_url == "http://clip:8000"
    assert default_cfg.dup_cosine_threshold == 0.85
    assert default_cfg.dup_time_window_s == 15
    assert default_cfg.dup_video_frames == 8
    assert default_cfg.dup_frame_aggregate == "max"
    assert default_cfg.dup_max_group_size == 8
    assert default_cfg.dup_hash_corroborate is False

    cfg = Config.from_env(
        {
            "HMCC_CLIP_URL": "http://clip.local:9000",
            "HMCC_CLIP_ALLOWED_HOSTS": "clip.local, GPU.example ",
            "HMCC_DUP_COSINE_THRESHOLD": "0.9",
            "HMCC_DUP_TIME_WINDOW_S": "20",
            "HMCC_DUP_VIDEO_FRAMES": "4",
            "HMCC_DUP_FRAME_AGGREGATE": "mean",
            "HMCC_DUP_MAX_GROUP_SIZE": "6",
            "HMCC_DUP_HASH_CORROBORATE": "true",
        }
    )
    assert cfg.clip_url == "http://clip.local:9000"
    assert cfg.clip_allowed_hosts == ("clip.local", "gpu.example")
    assert cfg.dup_cosine_threshold == 0.9
    assert cfg.dup_time_window_s == 20
    assert cfg.dup_video_frames == 4
    assert cfg.dup_frame_aggregate == "mean"
    assert cfg.dup_max_group_size == 6
    assert cfg.dup_hash_corroborate is True


# ---------------------------------------------------------------------------
# process() persistence tests
# ---------------------------------------------------------------------------
def test_two_near_identical_photos_5s_apart_form_one_group(tmp_path):
    # (a) near-identical photos 5s apart -> one group
    items = [
        photo_item(1, "2026-04-05 16:20:00", review_state="pending"),
        photo_item(2, "2026-04-05 16:20:05", review_state="keep"),
    ]
    vectors = {
        1001: [clip_row(1001, None, (1.0, 0.0, 0.0))],
        1002: [clip_row(1002, None, (0.99, 0.01, 0.0))],
    }
    conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    ctx = make_context(conn, tmp_path)
    result = run_job(ctx, 7)

    assert result["event_id"] == 7
    assert result["run_id"] == 1
    assert result["groups"] == 1
    assert result["members"] == 2
    assert result["skipped_missing_vectors"] == 0
    assert result["skipped_missing_time"] == 0
    assert conn.transactions == 1
    assert conn.commits == 1
    assert conn.rollbacks == 0
    groups = conn.groups_for_current_event(7)
    assert list(groups) == [(1, 2)]
    scores = groups[(1, 2)]
    assert scores[1] >= 0.85 and scores[2] >= 0.85
    assert all(0.85 <= v <= 1.0 for v in scores.values())
    # Run row recorded with deterministic non-empty key.
    assert len(conn.runs) == 1
    assert conn.runs[0]["event_id"] == 7
    assert conn.runs[0]["run_key"]
    # Identical rerun stores the identical deterministic run_key.
    result_again = run_job(ctx, 7)
    assert result_again["run_key"] == result["run_key"]
    assert len(result_again["run_key"]) <= 64
    assert len(conn.runs) == 2
    assert conn.runs[1]["run_key"] == conn.runs[0]["run_key"]
    assert list(conn.groups_for_current_event(7)) == [(1, 2)]


def test_same_scene_600s_apart_not_grouped(tmp_path):
    # (b) same scene 600s apart -> not grouped
    items = [
        photo_item(1, "2026-04-05 16:20:00"),
        photo_item(2, "2026-04-05 16:30:00"),
    ]
    vectors = {
        1001: [clip_row(1001, None, (1.0, 0.0, 0.0))],
        1002: [clip_row(1002, None, (1.0, 0.0, 0.0))],
    }
    conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    result = run_job(make_context(conn, tmp_path), 7)
    assert result["groups"] == 0
    assert result["members"] == 0
    assert result["edges"] == 0
    assert conn.groups == []
    assert conn.members == []
    # A run is still recorded for the recomputation.
    assert len(conn.runs) == 1


def test_photo_and_video_with_matching_frame_and_overlap_group(tmp_path):
    # (c) photo/video frame similarity >= threshold and overlapping window -> grouped
    items = [
        photo_item(1, "2026-04-05 16:20:20"),
        video_item(2, "2026-04-05 16:20:00", duration=30),  # span overlaps photo
    ]
    vectors = {
        1001: [clip_row(1001, None, (1.0, 0.0, 0.0))],
        1002: [
            clip_row(1002, 1, (0.0, 1.0, 0.0)),
            clip_row(1002, 2, (0.99, 0.01, 0.0)),
            clip_row(1002, 3, (0.0, 0.0, 1.0)),
        ],
    }
    conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    result = run_job(make_context(conn, tmp_path), 7)
    assert result["groups"] == 1
    groups = conn.groups_for_current_event(7)
    assert list(groups) == [(1, 2)]
    assert groups[(1, 2)][1] >= 0.85
    assert groups[(1, 2)][2] >= 0.85


def test_video_low_frame_similarity_not_grouped(tmp_path):
    # (d) video with low frame similarity -> not grouped even at same moment
    items = [
        photo_item(1, "2026-04-05 16:20:00"),
        video_item(2, "2026-04-05 16:20:01", duration=10),
        video_item(3, "2026-04-05 16:20:02", duration=10),
    ]
    vectors = {
        1001: [clip_row(1001, None, (1.0, 0.0, 0.0))],
        1002: [
            clip_row(1002, 1, (0.0, 1.0, 0.0)),
            clip_row(1002, 2, (0.0, 0.0, 1.0)),
        ],
        1003: [
            clip_row(1003, 1, (-1.0, 0.0, 0.0)),
            clip_row(1003, 2, (0.0, -1.0, 0.0)),
        ],
    }
    conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    result = run_job(make_context(conn, tmp_path), 7)
    assert result["groups"] == 0
    assert conn.groups == []


def test_rerun_replaces_groups_and_preserves_human_review_decisions(tmp_path):
    # (e) rerun replaces candidate groups but preserves existing item decisions
    items = [
        photo_item(1, "2026-04-05 16:20:00", review_state="keep"),
        photo_item(2, "2026-04-05 16:20:05", review_state="pending"),
        photo_item(3, "2026-04-05 16:20:06", review_state="reject"),
    ]
    vectors = {
        1001: [clip_row(1001, None, (1.0, 0.0, 0.0))],
        1002: [clip_row(1002, None, (1.0, 0.0, 0.0))],
        1003: [clip_row(1003, None, (1.0, 0.0, 0.0))],
    }
    conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    ctx = make_context(conn, tmp_path)
    result1 = run_job(ctx, 7)
    assert result1["groups"] == 1
    assert list(conn.groups_for_current_event(7)) == [(1, 2)]
    # Human decision preserved and rejected item never entered a group.
    assert items[0]["review_state"] == "keep"
    assert items[2]["review_state"] == "reject"

    # Change item 2 so it no longer matches item 1; rerun creates a new run and
    # removes old groups/members, leaving runs as audit history.
    conn.clip_vectors[1002] = [clip_row(1002, None, (0.0, 1.0, 0.0))]
    # Add item 4 near-identical to item 1, and remove item 2 timestamp match.
    conn.items.append(photo_item(4, "2026-04-05 16:20:02", review_state="pending"))
    conn.clip_vectors[1004] = [clip_row(1004, None, (1.0, 0.0, 0.0))]
    result2 = run_job(ctx, 7)

    assert result2["groups"] == 1
    assert list(conn.groups_for_current_event(7)) == [(1, 4)]
    assert [m["item_id"] for m in conn.members] == [1, 4]
    assert len(conn.runs) == 2
    assert conn.runs[-1]["id"] == 2
    assert conn.runs[-1]["run_key"]
    assert len(conn.runs[-1]["run_key"]) <= 64
    # No SQL statement ever wrote hmcc_item or core tables.
    writes = [
        " ".join(sql.split()).lower()
        for sql, _ in conn.queries
        if " ".join(sql.split()).lower().startswith(("insert", "update", "delete"))
    ]
    assert writes, "expected duplicate table writes"
    for sql in writes:
        assert sql.startswith(
            (
                "insert into hmcc_duplicate_run",
                "insert into hmcc_duplicate_group",
                "insert into hmcc_duplicate_member",
                "delete from hmcc_duplicate_member",
                "delete from hmcc_duplicate_group",
            )
        )
    # Decisions are still untouched in the item store.
    state_by_id = {i["id"]: i["review_state"] for i in conn.items}
    assert state_by_id[1] == "keep"
    assert state_by_id[2] == "pending"
    assert state_by_id[3] == "reject"


def test_large_chained_graph_handled_deterministically(tmp_path):
    # (f) large/chained graph handled without crash, deterministic output
    items = [
        photo_item(i, f"2026-04-05 16:20:{i:02d}")
        for i in range(1, 31)
    ]
    vectors = {
        1000 + i: [clip_row(1000 + i, None, (1.0, 0.0, 0.0))]
        for i in range(1, 31)
    }
    conn1 = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    result1 = run_job(make_context(conn1, tmp_path, dup_max_group_size=8), 7)
    groups1 = conn1.groups_for_current_event(7)

    conn2 = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    result2 = run_job(make_context(conn2, tmp_path, dup_max_group_size=8), 7)
    groups2 = conn2.groups_for_current_event(7)

    assert result1["groups"] == result2["groups"]
    assert result1["members"] == result2["members"]
    assert groups1 == groups2
    assert all(2 <= len(key) <= 8 for key in groups1)
    assert sum(len(key) for key in groups1) == 30
    assert sorted(i for key in groups1 for i in key) == list(range(1, 31))
    # Deterministic grouping output and deterministic run_key across identical reruns.
    assert result1["run_key"] == result2["run_key"]
    assert conn1.runs[0]["run_key"] == conn2.runs[0]["run_key"]
    assert len(result1["run_key"]) <= 64


def test_missing_photo_vectors_and_time_are_skipped_with_diagnostics(tmp_path):
    items = [
        photo_item(1, "2026-04-05 16:20:00"),
        photo_item(2, "2026-04-05 16:20:01"),  # no vector row
        photo_item(3, None),  # missing captured_at
    ]
    vectors = {1001: [clip_row(1001, None, (1.0, 0.0, 0.0))]}
    conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    result = run_job(make_context(conn, tmp_path), 7)
    assert result["groups"] == 0
    assert result["skipped_missing_vectors"] == 1
    assert result["skipped_missing_time"] == 1
    assert result["skipped"] == 2
    assert conn.commits == 1


def test_process_rolls_back_on_persistence_failure(tmp_path):
    items = [
        photo_item(1, "2026-04-05 16:20:00"),
        photo_item(2, "2026-04-05 16:20:05"),
    ]
    vectors = {
        1001: [clip_row(1001, None, (1.0, 0.0, 0.0))],
        1002: [clip_row(1002, None, (1.0, 0.0, 0.0))],
    }

    class FailingConn(FakeDuplicateConnection):
        def handle(self, sql, params):
            if " ".join(sql.split()).lower().startswith("insert into hmcc_duplicate_member"):
                raise RuntimeError("simulated write failure")
            return super().handle(sql, params)

    conn = FailingConn(items=items, clip_vectors=vectors)
    ctx = make_context(conn, tmp_path)
    with pytest.raises(RuntimeError, match="simulated write failure"):
        run_job(ctx, 7)
    assert conn.rollbacks == 1
    assert conn.commits == 0
    assert conn.runs == []
    assert conn.groups == []
    assert conn.members == []


def test_recompute_if_needed_enqueues_deduped_requeue_job(tmp_path):
    from hmcc_worker.jobs import group_duplicates

    conn = FakeDuplicateConnection(items=[])
    key = group_duplicates.recompute_if_needed(
        77, conn=conn, reason="clock_offset_changed"
    )
    assert key == "group_duplicates:77"
    assert len(conn.job_upserts) == 1
    upsert = conn.job_upserts[0]
    assert "insert into hmcc_job" in upsert["sql"].lower()
    assert "on duplicate key update" in upsert["sql"].lower()
    assert "status in ('succeeded','failed','cancelled')" in upsert["sql"].lower()
    params = upsert["params"]
    assert params[0] == "group_duplicates"
    assert json.loads(params[1]) == {
        "event_id": 77,
        "reason": "clock_offset_changed",
    }
    assert params[2] == "group_duplicates:77"
    # Caller-owned connection is not committed by the helper.
    assert conn.commits == 0


def test_recompute_if_needed_event_id_only_opens_connection_from_env(monkeypatch):
    from hmcc_worker.jobs import group_duplicates

    class CountingConn(FakeDuplicateConnection):
        def __init__(self):
            super().__init__(items=[])
            self.closed = False

        def close(self):
            self.closed = True

    fake_conn = CountingConn()
    captured_configs = []
    calls = []

    def fake_connect(cfg):
        captured_configs.append(cfg)
        calls.append(cfg)
        return fake_conn

    monkeypatch.setattr("hmcc_worker.db.connect", fake_connect)
    monkeypatch.setenv("HMCC_DB_HOST", "env-db-host")
    monkeypatch.setenv("HMCC_DB_USER", "env-user")
    monkeypatch.setenv("HMCC_DB_PASSWORD", "env-pass")
    monkeypatch.setenv("HMCC_DB_NAME", "env-db")

    key = group_duplicates.recompute_if_needed(88)
    assert key == "group_duplicates:88"
    assert len(calls) == 1
    assert captured_configs[0].db_host == "env-db-host"
    assert captured_configs[0].db_user == "env-user"
    assert captured_configs[0].db_name == "env-db"
    assert len(fake_conn.job_upserts) == 1
    assert json.loads(fake_conn.job_upserts[0]["params"][1]) == {"event_id": 88}
    assert fake_conn.job_upserts[0]["params"][2] == "group_duplicates:88"
    assert fake_conn.commits == 1
    assert fake_conn.closed is True


def test_analyze_item_ready_wires_recompute_if_needed(tmp_path, monkeypatch):
    from hmcc_worker.context import WorkerContext
    from hmcc_worker.jobs import analyze_item, group_duplicates
    from hmcc_worker.storage import LocalFilestoreStorage

    layout = LocalLayout(tmp_path / "filestore")
    ref = 42
    src = make_jpeg(tmp_path / "photo.jpg", exif_datetime="2026:04:05 16:20:25")
    layout.original_path(ref, "jpg").write_bytes(src.read_bytes())
    preview = make_jpeg(tmp_path / "preview.jpg", exif_datetime=None)
    layout.preview_path(ref, "scr", "jpg").write_bytes(preview.read_bytes())

    row = {
        "item_id": 10,
        "id": 10,
        "resource_id": ref,
        "event_id": 77,
        "batch_id": 3,
        "original_filename": "Camera A 001.jpg",
        "mime": "image/jpeg",
        "captured_at": None,
        "captured_at_raw": None,
        "time_source": None,
        "analysis_state": "pending",
        "review_state": "pending",
        "clock_offset_seconds": 0,
        "event_timezone": "Asia/Hong_Kong",
        "resource_extension": "jpg",
    }
    cfg = make_config(tmp_path)
    conn = FakeConnection(item=row)
    storage = LocalFilestoreStorage(
        root=cfg.filestore_path,
        scramble_key=cfg.filestore_scramble_key,
        evenspread=cfg.filestore_evenspread,
        metadata_provider=lambda rid: {"file_extension": "jpg"},
    )
    ctx = WorkerContext(config=cfg, storage=storage, conn=conn, worker_id="test-worker")

    calls = []
    original = group_duplicates.recompute_if_needed

    def spy(event_id, conn=None, **kwargs):
        calls.append({"event_id": event_id, "conn": conn, "kwargs": kwargs})
        return original(event_id, conn=conn, **kwargs)

    monkeypatch.setattr(group_duplicates, "recompute_if_needed", spy)
    job = {
        "id": 1,
        "type": "analyze_item",
        "payload_json": json.dumps({"item_id": 10}),
    }
    result = analyze_item.process(job, ctx)
    assert result["analysis_state"] == "ready"
    assert len(calls) == 1
    assert calls[0]["event_id"] == 77
    assert calls[0]["conn"] is conn
    assert calls[0]["kwargs"] == {"priority": 50, "max_attempts": 3}
    assert len(conn.job_upserts) == 1
    params = conn.job_upserts[0]["params"]
    assert params[0] == "group_duplicates"
    assert json.loads(params[1]) == {"event_id": 77}
    assert params[2] == "group_duplicates:77"
    assert result["group_duplicates_dedupe_key"] == "group_duplicates:77"
    assert result["group_duplicates_enqueued"] is True


def test_unreadable_video_skipped_while_valid_duplicates_still_grouped(tmp_path):
    layout = LocalLayout(tmp_path / "filestore")
    video_ref = 3003
    layout.original_path(video_ref, "mp4").write_bytes(b"not a real video file")
    items = [
        photo_item(1, "2026-04-05 16:20:00"),
        photo_item(2, "2026-04-05 16:20:05"),
        video_item(3, "2026-04-05 16:20:02", duration=10, resource_id=video_ref),
    ]
    vectors = {
        1001: [clip_row(1001, None, (1.0, 0.0, 0.0))],
        1002: [clip_row(1002, None, (1.0, 0.0, 0.0))],
        # No stored vectors for video -> worker materializes/probes, sees garbage.
    }
    conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
    ctx = make_context(conn, tmp_path, dup_video_frames=2)
    result = run_job(ctx, 7)
    assert result["groups"] == 1
    assert list(conn.groups_for_current_event(7)) == [(1, 2)]
    assert result["skipped_unreadable_video"] == 1
    assert result["skipped_missing_vectors"] == 0
    assert result["skipped"] == 1
    assert conn.commits == 1
    assert conn.rollbacks == 0


# ---------------------------------------------------------------------------
# CLIP HTTP sampling test (local loopback server, no external network)
# ---------------------------------------------------------------------------
class _ClipServer:
    def __init__(self, vectors: list[list[float]], status: int = 200):
        self.vectors = list(vectors)
        self.status = status
        self.requests: list[dict] = []
        outer = self

        class Handler(BaseHTTPRequestHandler):
            def do_POST(self):
                length = int(self.headers.get("Content-Length", "0"))
                body = self.rfile.read(length)
                outer.requests.append(
                    {
                        "path": self.path,
                        "content_type": self.headers.get("Content-Type", ""),
                        "body": body,
                    }
                )
                if outer.status != 200:
                    self.send_response(outer.status)
                    self.end_headers()
                    self.wfile.write(b"error")
                    return
                idx = min(len(outer.requests) - 1, len(outer.vectors) - 1)
                payload = json.dumps(outer.vectors[idx]).encode()
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(payload)))
                self.end_headers()
                self.wfile.write(payload)

            def log_message(self, *args):  # keep test output quiet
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


def test_video_without_stored_frames_samples_ffmpeg_and_calls_clip_http(tmp_path):
    layout = LocalLayout(tmp_path / "filestore")
    video_ref = 2002
    src = make_mp4(tmp_path / "clip.mp4")
    layout.original_path(video_ref, "mp4").write_bytes(src.read_bytes())

    clip_vec = [1.0, 0.0, 0.0]
    server = _ClipServer([clip_vec, clip_vec])
    try:
        items = [
            photo_item(1, "2026-04-05 16:20:00", resource_id=2001),
            video_item(2, "2026-04-05 16:20:01", resource_id=video_ref, duration=None),
        ]
        vectors = {
            2001: [clip_row(2001, None, (1.0, 0.0, 0.0))],
            # No stored clip vectors for video -> worker samples frames + HTTP.
        }
        conn = FakeDuplicateConnection(items=items, clip_vectors=vectors)
        ctx = make_context(
            conn,
            tmp_path,
            clip_url=server.url,
            dup_video_frames=2,
        )
        before_tmp = set(Path(tempfile.gettempdir()).glob("hmcc-original-*"))
        result = run_job(ctx, 7)
        after_tmp = set(Path(tempfile.gettempdir()).glob("hmcc-original-*"))

        assert result["groups"] == 1
        assert list(conn.groups_for_current_event(7)) == [(1, 2)]
        assert len(server.requests) == 2
        for req in server.requests:
            assert req["path"] == "/vector"
            assert req["content_type"].startswith("multipart/form-data; boundary=")
            assert b'name="image"' in req["body"]
            assert b'filename="frame.jpg"' in req["body"]
        # Materialized temp original cleaned up in finally.
        assert after_tmp == before_tmp
    finally:
        server.close()


def test_video_clip_failure_propagates_and_rolls_back(tmp_path):
    layout = LocalLayout(tmp_path / "filestore")
    video_ref = 2002
    src = make_mp4(tmp_path / "clip.mp4")
    layout.original_path(video_ref, "mp4").write_bytes(src.read_bytes())

    server = _ClipServer([[1.0, 0.0, 0.0]], status=500)
    try:
        items = [video_item(2, "2026-04-05 16:20:01", resource_id=video_ref)]
        conn = FakeDuplicateConnection(items=items, clip_vectors={})
        # Pre-existing candidate rows must be restored by rollback on retryable failure.
        conn.runs.append({"id": 9, "event_id": 7, "run_key": "old-run", "created_at": "old"})
        conn.groups.append({"id": 9, "event_id": 7, "run_id": 9, "created_at": "old"})
        conn.members.append({"group_id": 9, "item_id": 99, "similarity_score": 0.9})
        before = (
            [dict(r) for r in conn.runs],
            [dict(g) for g in conn.groups],
            [dict(m) for m in conn.members],
        )
        ctx = make_context(conn, tmp_path, clip_url=server.url, dup_video_frames=1)
        with pytest.raises(RuntimeError, match="CLIP"):
            run_job(ctx, 7)
        assert conn.rollbacks == 1
        assert conn.commits == 0
        assert conn.runs == before[0]
        assert conn.groups == before[1]
        assert conn.members == before[2]
    finally:
        server.close()


def test_group_duplicates_registered_in_worker_registry():
    from hmcc_worker.jobs import JOB_HANDLERS, PYTHON_JOB_TYPES, group_duplicates

    assert JOB_HANDLERS["group_duplicates"] is group_duplicates.process
    assert "analyze_item" in JOB_HANDLERS
    assert "group_duplicates" in PYTHON_JOB_TYPES


def test_video_original_size_limit_skips_item_permanently(tmp_path):
    layout = LocalLayout(tmp_path / "filestore")
    video_ref = 2003
    src = make_mp4(tmp_path / "clip.mp4")
    layout.original_path(video_ref, "mp4").write_bytes(src.read_bytes())
    items = [video_item(3, "2026-04-05 16:20:01", resource_id=video_ref)]
    conn = FakeDuplicateConnection(items=items, clip_vectors={})
    ctx = make_context(conn, tmp_path, max_original_bytes=8)
    result = run_job(ctx, 7)
    assert result["items"] == 1
    assert result["items_with_vectors"] == 0
    assert result["skipped_unreadable_video"] == 1
    assert result["groups"] == 0
