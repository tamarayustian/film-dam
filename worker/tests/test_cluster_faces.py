"""Tests for Task 10: pure face math + conservative deterministic clustering.

Pure math/clustering tests use synthetic vectors with no database/network.
Persistence tests use an in-memory fake DB modelling hmcc_face_observation,
hmcc_face_cluster and hmcc_face_cluster_member only, verifying confirmed/ignored
protection, candidate replacement, deterministic reruns and rollback.
"""
from __future__ import annotations

import copy
import json
import math

import numpy as np
import pytest


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------
def unit(vector) -> list[float]:
    arr = np.asarray(vector, dtype=np.float64)
    norm = float(np.linalg.norm(arr))
    return (arr / norm).tolist()


def vec512(index: int, **extras) -> np.ndarray:
    arr = np.zeros(512, dtype=np.float64)
    arr[index] = 1.0
    for other, weight in extras.items():
        arr[int(other)] = float(weight)
    return arr


def pure_obs(obs_id: int, vector, *, det_score=0.9, bbox=(10, 10, 110, 110), **extra):
    row = {
        "id": obs_id,
        "resource_id": extra.pop("resource_id", 1000 + obs_id),
        "embedding": list(vector),
        "det_score": det_score,
        "bbox": list(bbox),
    }
    row.update(extra)
    return row


def db_observation(
    obs_id: int,
    vector,
    *,
    resource_id: int | None = None,
    det_score: float = 0.9,
    bbox=(10, 10, 110, 110),
    source: str = "resource_face",
    source_ref: int | None = None,
    frame_time_seconds=None,
    embedding_blob: bytes | None = None,
):
    from hmcc_worker.face_math import embedding_blob as encode_blob

    return {
        "id": obs_id,
        "resource_id": resource_id if resource_id is not None else 1000 + obs_id,
        "source": source,
        "source_ref": source_ref if source_ref is not None else obs_id,
        "frame_time_seconds": frame_time_seconds,
        "bbox_json": json.dumps([float(x) for x in bbox]) if bbox is not None else None,
        "det_score": det_score,
        "embedding_blob": embedding_blob if embedding_blob is not None else encode_blob(vector),
    }


class FakeClusterCursor:
    def __init__(self, db: "FakeClusterConnection"):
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


class FakeClusterConnection:
    def __init__(
        self,
        *,
        observations: list[dict] | None = None,
        resources: dict[int, int] | None = None,
        items: dict[int, dict] | None = None,
        clusters: list[dict] | None = None,
        members: list[dict] | None = None,
    ):
        self.observations = [dict(o) for o in (observations or [])]
        if resources is None:
            resources = {
                int(o["resource_id"]): 0 for o in self.observations if "resource_id" in o
            }
        self.resources = {int(k): int(v) for k, v in resources.items()}
        self.items = {int(k): dict(v) for k, v in (items or {}).items()}
        self.clusters = [dict(c) for c in (clusters or [])]
        self.members = [dict(m) for m in (members or [])]
        self._next_cluster_id = (
            max([int(c["id"]) for c in self.clusters] or [0]) + 1
        )
        self.queries: list[tuple[str, object]] = []
        self.commits = 0
        self.rollbacks = 0
        self.transactions = 0
        self.last_insert_id = None
        self.fail_on = None
        self._in_tx = False
        self._snapshot = None
        self.event_workspaces: dict[int, int] = {}

    # -- transactions ----------------------------------------------------
    def cursor(self, dictionary: bool = False):
        return FakeClusterCursor(self)

    def start_transaction(self):
        self.transactions += 1
        if not self._in_tx:
            self._in_tx = True
            self._snapshot = (
                copy.deepcopy(self.clusters),
                copy.deepcopy(self.members),
                self._next_cluster_id,
            )

    def commit(self):
        self.commits += 1
        self._in_tx = False
        self._snapshot = None

    def rollback(self):
        self.rollbacks += 1
        if self._snapshot is not None:
            self.clusters, self.members, self._next_cluster_id = self._snapshot
        self._in_tx = False
        self._snapshot = None

    def close(self):
        pass

    # -- SQL dispatch ----------------------------------------------------
    def handle(self, sql: str, params):
        norm = " ".join(sql.split())
        low = norm.lower()
        self.last_insert_id = None
        params = tuple(params or ())

        if self.fail_on is not None:
            matcher = self.fail_on
            failed = matcher(low) if callable(matcher) else (matcher in low)
            if failed:
                raise RuntimeError("injected database failure")

        if low.startswith("select") and "from hmcc_face_observation" in low:
            event_id = None
            workspace_id = None
            if "library_workspace_id = %s" in low:
                workspace_id = int(params[-1])
            elif "i.event_id = %s" in low:
                event_id = int(params[-1])
            out: list[dict] = []
            for obs in sorted(self.observations, key=lambda o: int(o["id"])):
                rid = int(obs["resource_id"])
                if rid not in self.resources:
                    continue
                if int(self.resources[rid]) != 0:
                    continue
                item = self.items.get(rid)
                if item is not None:
                    if str(item.get("review_state", "pending")) == "reject":
                        continue
                    if item.get("quarantined_at") is not None:
                        continue
                    if event_id is not None and int(item.get("event_id") or 0) != event_id:
                        continue
                    if workspace_id is not None:
                        ev = int(item.get("event_id") or 0)
                        if self.event_workspaces.get(ev) != workspace_id:
                            continue
                elif event_id is not None or workspace_id is not None:
                    continue
                out.append(dict(obs))
            return out

        if low.startswith("select") and "hmcc_face_cluster_member" in low:
            protected = {
                int(c["id"])
                for c in self.clusters
                if c.get("status") in ("confirmed", "ignored")
            }
            rows = [
                dict(m)
                for m in self.members
                if int(m["cluster_id"]) in protected
            ]
            rows.sort(key=lambda m: (int(m["cluster_id"]), int(m["observation_id"])))
            return rows

        if (
            low.startswith("select")
            and "from hmcc_face_cluster " in low
        ):
            rows = [
                {
                    "id": int(c["id"]),
                    "status": c.get("status", "candidate"),
                    "person_id": c.get("person_id"),
                    "suggested_person_id": c.get("suggested_person_id"),
                    "run_id": c.get("run_id"),
                }
                for c in self.clusters
                if c.get("status") in ("confirmed", "ignored")
            ]
            rows.sort(key=lambda r: r["id"])
            return rows

        if low.startswith("delete from hmcc_face_cluster_member") and "status = 'candidate'" in low:
            candidate_ids = {
                int(c["id"])
                for c in self.clusters
                if c.get("status", "candidate") == "candidate"
            }
            self.members = [
                m for m in self.members if int(m["cluster_id"]) not in candidate_ids
            ]
            return []

        if low.startswith("delete from hmcc_face_cluster where status = 'candidate'"):
            self.clusters = [
                c for c in self.clusters if c.get("status", "candidate") != "candidate"
            ]
            return []

        if low.startswith("insert into hmcc_face_cluster "):
            run_id, suggested = params[0], params[1]
            cluster_id = self._next_cluster_id
            self._next_cluster_id += 1
            self.clusters.append(
                {
                    "id": cluster_id,
                    "run_id": run_id,
                    "status": "candidate",
                    "suggested_person_id": suggested,
                    "person_id": None,
                    "created_by": None,
                    "confirmed_by": None,
                    "confirmed_at": None,
                    "created_at": "now",
                    "updated_at": "now",
                }
            )
            self.last_insert_id = cluster_id
            return []

        if low.startswith("insert into hmcc_face_cluster_member"):
            cluster_id, observation_id, resource_id, similarity_score, is_reference = params
            self.members.append(
                {
                    "cluster_id": int(cluster_id),
                    "observation_id": int(observation_id),
                    "resource_id": int(resource_id),
                    "similarity_score": similarity_score,
                    "is_reference": int(is_reference),
                }
            )
            return []

        if low.startswith("select last_insert_id"):
            return [{"id": self.last_insert_id}]

        return []

    # -- test assertions helpers ----------------------------------------
    def write_queries(self):
        out = []
        for sql, params in self.queries:
            low = " ".join(sql.split()).lower()
            if low.startswith(("insert ", "update ", "delete ", "replace ", "alter ")):
                out.append((" ".join(sql.split()), params))
        return out

    def candidate_clusters(self):
        return sorted(
            [
                c
                for c in self.clusters
                if c.get("status", "candidate") == "candidate"
            ],
            key=lambda c: int(c["id"]),
        )

    def members_for(self, cluster_id: int):
        return sorted(
            [m for m in self.members if int(m["cluster_id"]) == int(cluster_id)],
            key=lambda m: int(m["observation_id"]),
        )


def make_ctx(conn, **config_overrides):
    from hmcc_worker.config import Config
    from hmcc_worker.context import WorkerContext

    values = dict()
    values.update(config_overrides)
    cfg = Config(**values)
    return WorkerContext(config=cfg, storage=None, conn=conn, worker_id="test-worker")


def run_cluster(ctx, payload=None):
    from hmcc_worker.jobs import cluster_faces

    job = {
        "id": 1,
        "type": "cluster_faces",
        "payload_json": json.dumps(payload or {}),
    }
    return cluster_faces.process(job, ctx)


def assert_only_face_table_writes(conn: FakeClusterConnection):
    writes = conn.write_queries()
    assert writes, "expected hmcc face cluster writes"
    for sql, _params in writes:
        low = sql.lower()
        assert low.startswith(("insert ", "update ", "delete "))
        assert any(
            low.startswith(f"insert into {t}") or low.startswith(f"delete from {t}") or low.startswith(f"update {t}")
            for t in (
                "hmcc_face_cluster",
                "hmcc_face_cluster_member",
                "hmcc_face_observation",
            )
        ), f"unexpected write: {sql}"
        for core in ("resource ", "resource_face", "resource_node", "hmcc_item", "hmcc_person"):
            assert f" {core}" not in low, f"core/other write detected: {sql}"


# ---------------------------------------------------------------------------
# Pure embedding / similarity helpers
# ---------------------------------------------------------------------------
def test_normalize_encode_decode_embedding_roundtrip():
    from hmcc_worker.face_math import (
        EMBEDDING_BYTES,
        EMBEDDING_DIM,
        cosine_similarity,
        decode_embedding,
        embedding_blob,
        normalize_embedding,
    )

    assert EMBEDDING_DIM == 512
    assert EMBEDDING_BYTES == 2048
    raw = np.zeros(512, dtype=np.float64)
    raw[0] = 3.0
    raw[1] = 4.0
    normalized = normalize_embedding(raw)
    assert np.linalg.norm(normalized) == pytest.approx(1.0, abs=1e-6)
    assert normalized[0] == pytest.approx(0.6, abs=1e-6)
    assert normalized[1] == pytest.approx(0.8, abs=1e-6)

    blob = embedding_blob(raw)
    assert isinstance(blob, bytes)
    assert len(blob) == 2048
    decoded = decode_embedding(blob)
    assert decoded.dtype == np.float32
    assert decoded.shape == (512,)
    assert np.linalg.norm(decoded) == pytest.approx(1.0, abs=1e-6)
    assert cosine_similarity(decoded, normalized) == pytest.approx(1.0, abs=1e-5)
    assert cosine_similarity([1, 0], [-1, 0]) == pytest.approx(-1.0)
    assert cosine_similarity([1, 0], [0, 1]) == pytest.approx(0.0)

    for bad in ([], [0.0] * 512, [1.0, float("nan")] + [0.0] * 510):
        with pytest.raises(ValueError):
            normalize_embedding(bad)
    with pytest.raises(ValueError):
        embedding_blob([1.0, 2.0])  # wrong dimension (expects 512)
    with pytest.raises(ValueError):
        decode_embedding(b"short")
    with pytest.raises(ValueError):
        decode_embedding(np.zeros(512, dtype="<f4").tobytes())  # zero vector


def test_bbox_dimensions_and_quality_helpers():
    from hmcc_worker.face_math import bbox_dimensions, passes_quality

    assert bbox_dimensions([10, 20, 110, 140]) == (100.0, 120.0)
    assert bbox_dimensions("[0,0,48,48]") == (48.0, 48.0)
    assert bbox_dimensions([10, 10, 5, 20]) is None
    assert bbox_dimensions([1, 2, 3]) is None
    assert bbox_dimensions(None) is None

    good = pure_obs(1, [1, 0], det_score=0.65, bbox=[0, 0, 48, 48])
    assert passes_quality(good, min_det_score=0.65, min_bbox_px=48)
    low_score = pure_obs(2, [1, 0], det_score=0.64, bbox=[0, 0, 100, 100])
    assert not passes_quality(low_score, min_det_score=0.65, min_bbox_px=48)
    small_width = pure_obs(3, [1, 0], det_score=0.9, bbox=[0, 0, 47, 100])
    assert not passes_quality(small_width, min_det_score=0.65, min_bbox_px=48)
    small_height = pure_obs(4, [1, 0], det_score=0.9, bbox=[0, 0, 100, 47])
    assert not passes_quality(small_height, min_det_score=0.65, min_bbox_px=48)
    missing_score = pure_obs(5, [1, 0], det_score=None, bbox=[0, 0, 100, 100])
    assert not passes_quality(missing_score, min_det_score=0.65, min_bbox_px=48)


# ---------------------------------------------------------------------------
# Pure clustering behaviour
# ---------------------------------------------------------------------------
def test_quality_gate_excludes_low_score_and_small_bbox():
    from hmcc_worker.face_math import cluster_embeddings

    observations = [
        pure_obs(1, [1, 0, 0], det_score=0.9, bbox=[0, 0, 100, 100]),
        pure_obs(2, [0, 1, 0], det_score=0.2, bbox=[0, 0, 100, 100]),  # low score
        pure_obs(3, [0, 0, 1], det_score=0.9, bbox=[0, 0, 30, 100]),  # too narrow
        pure_obs(4, [1, 0, 0], det_score=0.9, bbox=[0, 0, 100, 30]),  # too short
        pure_obs(5, [1, 0, 0], det_score=None, bbox=[0, 0, 100, 100]),
    ]
    result = cluster_embeddings(
        observations, threshold=0.62, min_det_score=0.65, min_bbox_px=48
    )
    assert result["clusters"] == []
    assert result["skipped_quality"] == 4
    assert result["eligible"] == 1
    assert result["candidates"] == 0


def test_two_similar_faces_form_candidate_cluster_and_distant_singletons_hidden():
    from hmcc_worker.face_math import cluster_embeddings

    observations = [
        pure_obs(1, [1.0, 0.0, 0.0, 0.0]),
        pure_obs(2, [0.99, 0.05, 0.0, 0.0]),
        pure_obs(3, [0.0, 1.0, 0.0, 0.0]),
        pure_obs(4, [0.0, 0.0, 1.0, 0.0]),
    ]
    result = cluster_embeddings(
        observations, threshold=0.62, min_det_score=0.65, min_bbox_px=48
    )
    assert result["eligible"] == 4
    assert result["candidates"] == 1
    assert result["skipped_quality"] == 0
    cluster = result["clusters"][0]
    assert cluster["observation_ids"] == [1, 2]
    assert [m["observation_id"] for m in cluster["members"]] == [1, 2]
    assert all(m["similarity_score"] >= 0.62 for m in cluster["members"])
    assert sum(1 for m in cluster["members"] if m["is_reference"]) == 1
    assert cluster["suggested_person_id"] is None
    assert cluster["key"].startswith("face-")


def test_suggested_person_id_from_confirmed_centroid_without_confirming():
    from hmcc_worker.face_math import cluster_embeddings

    observations = [
        pure_obs(1, [1.0, 0.0, 0.0], det_score=0.9),
        pure_obs(2, [0.99, 0.03, 0.0], det_score=0.9),
        pure_obs(10, [1.0, 0.0, 0.0], det_score=0.9),  # confirmed member
    ]
    existing = [
        {
            "id": 50,
            "status": "confirmed",
            "person_id": 5,
            "members": [{"observation_id": 10}],
        }
    ]
    result = cluster_embeddings(
        observations,
        threshold=0.62,
        min_det_score=0.65,
        min_bbox_px=48,
        existing_clusters=existing,
    )
    assert result["candidates"] == 1
    assert result["skipped_confirmed"] == 1
    cluster = result["clusters"][0]
    assert cluster["observation_ids"] == [1, 2]
    assert cluster["suggested_person_id"] == 5
    # Pure function never confirms or mutates the existing cluster description.
    assert existing[0]["status"] == "confirmed"
    assert existing[0]["person_id"] == 5


def test_ignored_cluster_members_are_protected_and_not_reclustered():
    from hmcc_worker.face_math import cluster_embeddings

    observations = [
        pure_obs(1, [1.0, 0.0]),
        pure_obs(2, [1.0, 0.0]),
        pure_obs(3, [1.0, 0.0]),
    ]
    existing = [
        {
            "id": 60,
            "status": "ignored",
            "person_id": None,
            "members": [{"observation_id": 3}],
        }
    ]
    result = cluster_embeddings(
        observations,
        threshold=0.62,
        min_det_score=0.65,
        min_bbox_px=48,
        existing_clusters=existing,
    )
    assert result["skipped_ignored"] == 1
    assert result["clusters"][0]["observation_ids"] == [1, 2]


def test_clustering_is_deterministic_independent_of_input_order():
    from hmcc_worker.face_math import cluster_embeddings

    observations = [
        pure_obs(4, [0.0, 1.0, 0.0]),
        pure_obs(2, [0.99, 0.05, 0.0]),
        pure_obs(1, [1.0, 0.0, 0.0]),
        pure_obs(3, [0.0, 0.0, 1.0]),
        pure_obs(5, [0.98, 0.07, 0.0]),
    ]
    existing = [
        {
            "id": 50,
            "status": "confirmed",
            "person_id": 5,
            "members": [{"observation_id": 10}],
        }
    ]
    forward = cluster_embeddings(
        observations + [pure_obs(10, [1.0, 0.0, 0.0])],
        threshold=0.62,
        min_det_score=0.65,
        min_bbox_px=48,
        existing_clusters=existing,
    )
    backward = cluster_embeddings(
        list(reversed(observations)) + [pure_obs(10, [1.0, 0.0, 0.0])],
        threshold=0.62,
        min_det_score=0.65,
        min_bbox_px=48,
        existing_clusters=existing,
    )
    assert forward == backward
    ids = [c["observation_ids"] for c in forward["clusters"]]
    assert all(members == sorted(members) for members in ids)
    assert ids == sorted(ids)
    assert forward["clusters"][0]["key"] == backward["clusters"][0]["key"]


def test_conservative_complete_linkage_does_not_chain_distinct_identities():
    from hmcc_worker.face_math import cluster_embeddings, cosine_similarity

    # Three vectors at angles 0, 40 and 80 degrees: A-B and B-C are ~0.766
    # (above threshold 0.62), while A-C is ~0.174 (well below).
    a = [1.0, 0.0]
    b = [math.cos(math.radians(40)), math.sin(math.radians(40))]
    c = [math.cos(math.radians(80)), math.sin(math.radians(80))]
    assert cosine_similarity(a, b) == pytest.approx(0.766, abs=0.01)
    assert cosine_similarity(b, c) == pytest.approx(0.766, abs=0.01)
    assert cosine_similarity(a, c) == pytest.approx(0.174, abs=0.01)

    observations = [pure_obs(1, a), pure_obs(2, b), pure_obs(3, c)]
    result = cluster_embeddings(
        observations, threshold=0.62, min_det_score=0.65, min_bbox_px=48
    )
    clusters = result["clusters"]
    # No single cluster may contain A, B and C (no single-linkage chaining);
    # only one pair merges and every merged pair meets the threshold itself.
    assert not any(cluster["observation_ids"] == [1, 2, 3] for cluster in clusters)
    assert len(clusters) == 1
    assert len(clusters[0]["observation_ids"]) == 2
    assert clusters[0]["observation_ids"] in ([1, 2], [2, 3])
    # Reversing input order yields identical deterministic conservative output.
    reversed_result = cluster_embeddings(
        list(reversed(observations)),
        threshold=0.62,
        min_det_score=0.65,
        min_bbox_px=48,
    )
    assert reversed_result == result


def test_empty_or_invalid_input_produces_no_clusters():
    from hmcc_worker.face_math import cluster_embeddings

    empty = cluster_embeddings(
        [], threshold=0.62, min_det_score=0.65, min_bbox_px=48, existing_clusters=[]
    )
    assert empty["clusters"] == []
    assert empty["candidates"] == 0
    assert empty["eligible"] == 0
    assert empty["skipped_quality"] == 0

    invalid = cluster_embeddings(
        [
            {"id": 1, "det_score": 0.9, "bbox": [0, 0, 100, 100]},
            pure_obs(2, [0.0, 0.0], det_score=0.9),
            pure_obs(3, [1.0, 0.0], det_score=0.9),
            pure_obs(4, [1.0, 0.0], det_score=0.9),
        ],
        threshold=0.62,
        min_det_score=0.65,
        min_bbox_px=48,
    )
    # Invalid/missing embeddings count as skipped quality; valid pair clusters.
    assert invalid["skipped_quality"] >= 1
    assert invalid["clusters"][0]["observation_ids"] == [3, 4]


# ---------------------------------------------------------------------------
# Persistence tests for cluster_faces.process
# ---------------------------------------------------------------------------
def test_cluster_persists_quality_gated_candidates_and_only_hmcc_writes():
    from hmcc_worker.jobs import cluster_faces

    near = vec512(0)
    observations = [
        db_observation(1, near, resource_id=101),
        db_observation(2, vec512(0, **{"3": 0.05}), resource_id=102),
        db_observation(3, vec512(1), resource_id=103),
        db_observation(4, near, resource_id=104, det_score=0.40),
        db_observation(5, near, resource_id=105, bbox=[0, 0, 30, 100]),
        db_observation(6, near, resource_id=106, bbox=[0, 0, 100, 30]),
    ]
    conn = FakeClusterConnection(
        observations=observations,
        resources={rid: 0 for rid in (101, 102, 103, 104, 105, 106)},
    )
    ctx = make_ctx(
        conn,
        face_cluster_threshold=0.62,
        min_face_det_score=0.65,
        min_face_bbox_px=48,
    )
    result = run_cluster(ctx)
    assert result["observations"] == 6
    assert result["eligible"] == 3
    assert result["skipped_quality"] == 3
    assert result["candidates"] == 1
    assert result["members"] == 2
    assert result["suggested"] == 0
    assert isinstance(result["run_id"], int) and result["run_id"] > 0
    assert conn.commits == 1 and conn.rollbacks == 0
    clusters = conn.candidate_clusters()
    assert len(clusters) == 1
    cluster = clusters[0]
    assert cluster["run_id"] == result["run_id"]
    assert cluster["status"] == "candidate"
    assert cluster["suggested_person_id"] is None
    assert cluster["person_id"] is None
    members = conn.members_for(cluster["id"])
    assert [m["observation_id"] for m in members] == [1, 2]
    assert {m["resource_id"] for m in members} == {101, 102}
    assert all(m["similarity_score"] >= 0.62 for m in members)
    assert sum(int(m["is_reference"]) for m in members) == 1
    assert result["cluster_ids"] == [cluster["id"]]
    assert_only_face_table_writes(conn)

    # Rerun replaces candidates idempotently with the same deterministic run_id.
    result2 = run_cluster(ctx)
    assert result2["run_id"] == result["run_id"]
    assert result2["candidates"] == 1
    assert len(conn.candidate_clusters()) == 1
    assert len(conn.members) == 2
    assert conn.members_for(conn.candidate_clusters()[0]["id"])[0]["observation_id"] == 1
    assert_only_face_table_writes(conn)


def test_confirmed_and_ignored_clusters_untouched_with_suggestion():
    from hmcc_worker.jobs import cluster_faces

    confirmed_cluster = {
        "id": 50,
        "run_id": 1,
        "status": "confirmed",
        "suggested_person_id": None,
        "person_id": 5,
        "created_by": 9,
        "confirmed_by": 9,
        "confirmed_at": "2026-04-01 10:00:00",
        "created_at": "2026-04-01 09:00:00",
        "updated_at": "2026-04-01 10:00:00",
    }
    confirmed_member = {
        "cluster_id": 50,
        "observation_id": 10,
        "resource_id": 500,
        "similarity_score": 1.0,
        "is_reference": 1,
    }
    ignored_cluster = {
        "id": 60,
        "run_id": 1,
        "status": "ignored",
        "suggested_person_id": None,
        "person_id": None,
        "created_by": 9,
        "created_at": "2026-04-01 09:00:00",
        "updated_at": "2026-04-01 09:00:00",
    }
    ignored_member = {
        "cluster_id": 60,
        "observation_id": 11,
        "resource_id": 501,
        "similarity_score": 0.9,
        "is_reference": 0,
    }
    person_vec = vec512(5)
    observations = [
        db_observation(1, person_vec, resource_id=101),
        db_observation(2, vec512(5, **{"7": 0.02}), resource_id=102),
        db_observation(10, person_vec, resource_id=500),
        db_observation(11, person_vec, resource_id=501),
    ]
    conn = FakeClusterConnection(
        observations=observations,
        resources={101: 0, 102: 0, 500: 0, 501: 0},
        clusters=[confirmed_cluster, ignored_cluster],
        members=[confirmed_member, ignored_member],
    )
    before_clusters = copy.deepcopy(conn.clusters)
    before_members = copy.deepcopy(conn.members)
    ctx = make_ctx(
        conn,
        face_cluster_threshold=0.62,
        min_face_det_score=0.65,
        min_face_bbox_px=48,
    )
    result = run_cluster(ctx)
    assert result["candidates"] == 1
    assert result["suggested"] == 1
    assert result["skipped_confirmed"] == 1
    assert result["skipped_ignored"] == 1
    assert result["confirmed_untouched"] == 1
    assert result["ignored_untouched"] == 1
    candidate = conn.candidate_clusters()[0]
    assert candidate["status"] == "candidate"
    assert candidate["suggested_person_id"] == 5
    assert candidate["person_id"] is None
    assert [m["observation_id"] for m in conn.members_for(candidate["id"])] == [1, 2]
    # Confirmed and ignored rows/members are byte-for-byte unchanged.
    assert [c for c in conn.clusters if c["id"] in (50, 60)] == before_clusters
    assert [m for m in conn.members if m["cluster_id"] in (50, 60)] == before_members
    assert_only_face_table_writes(conn)

    # Rerun: confirmed/ignored still untouched and candidates replaced not doubled.
    first_candidate_id = candidate["id"]
    result2 = run_cluster(ctx)
    assert result2["run_id"] == result["run_id"]
    assert result2["candidates"] == 1
    assert len(conn.candidate_clusters()) == 1
    assert conn.candidate_clusters()[0]["id"] != first_candidate_id
    assert [c for c in conn.clusters if c["id"] in (50, 60)] == before_clusters
    assert [m for m in conn.members if m["cluster_id"] in (50, 60)] == before_members
    assert result2["confirmed_untouched"] == 1
    assert result2["ignored_untouched"] == 1


def test_empty_input_is_clean_noop_and_clears_stale_candidates_only():
    from hmcc_worker.jobs import cluster_faces

    confirmed_cluster = {
        "id": 50,
        "run_id": 1,
        "status": "confirmed",
        "person_id": 5,
    }
    confirmed_member = {
        "cluster_id": 50,
        "observation_id": 10,
        "resource_id": 500,
        "similarity_score": 1.0,
        "is_reference": 1,
    }
    stale_candidate = {
        "id": 70,
        "run_id": 2,
        "status": "candidate",
        "person_id": None,
        "suggested_person_id": None,
    }
    stale_member = {
        "cluster_id": 70,
        "observation_id": 99,
        "resource_id": 999,
        "similarity_score": 0.9,
        "is_reference": 1,
    }
    conn = FakeClusterConnection(
        observations=[],
        resources={},
        clusters=[confirmed_cluster, stale_candidate],
        members=[confirmed_member, stale_member],
    )
    ctx = make_ctx(conn)
    result = run_cluster(ctx)
    assert result["observations"] == 0
    assert result["candidates"] == 0
    assert result["members"] == 0
    assert result["skipped_quality"] == 0
    assert conn.candidate_clusters() == []
    assert conn.clusters == [confirmed_cluster]
    assert conn.members == [confirmed_member]
    inserts = [sql for sql, _ in conn.write_queries() if "insert" in sql.lower()]
    assert inserts == []
    assert conn.commits == 1 and conn.rollbacks == 0


def test_empty_library_zero_state_runs_cleanly():
    from hmcc_worker.jobs import cluster_faces

    conn = FakeClusterConnection(observations=[], resources={})
    result = run_cluster(make_ctx(conn))
    assert result["observations"] == 0
    assert result["candidates"] == 0
    assert result["members"] == 0
    assert conn.clusters == []
    assert conn.members == []
    assert conn.commits == 1 and conn.rollbacks == 0
    assert_only_face_table_writes(conn)


def test_rollback_on_failure_restores_previous_candidates_and_protected_rows():
    from hmcc_worker.jobs import cluster_faces

    confirmed_cluster = {
        "id": 50,
        "run_id": 1,
        "status": "confirmed",
        "person_id": 5,
    }
    confirmed_member = {
        "cluster_id": 50,
        "observation_id": 10,
        "resource_id": 500,
        "similarity_score": 1.0,
        "is_reference": 1,
    }
    prior_candidate = {
        "id": 70,
        "run_id": 2,
        "status": "candidate",
        "person_id": None,
        "suggested_person_id": None,
    }
    prior_member = {
        "cluster_id": 70,
        "observation_id": 88,
        "resource_id": 888,
        "similarity_score": 0.8,
        "is_reference": 1,
    }
    observations = [
        db_observation(1, vec512(0), resource_id=101),
        db_observation(2, vec512(0), resource_id=102),
        db_observation(10, vec512(5), resource_id=500),
    ]
    conn = FakeClusterConnection(
        observations=observations,
        resources={101: 0, 102: 0, 500: 0},
        clusters=[confirmed_cluster, prior_candidate],
        members=[confirmed_member, prior_member],
    )
    before_clusters = copy.deepcopy(conn.clusters)
    before_members = copy.deepcopy(conn.members)
    conn.fail_on = "insert into hmcc_face_cluster_member"
    ctx = make_ctx(
        conn,
        face_cluster_threshold=0.62,
        min_face_det_score=0.65,
        min_face_bbox_px=48,
    )
    with pytest.raises(RuntimeError):
        run_cluster(ctx)
    assert conn.rollbacks == 1
    assert conn.commits == 0
    assert conn.clusters == before_clusters
    assert conn.members == before_members
    assert conn.candidate_clusters()[0]["id"] == 70


def test_event_scope_and_rejected_items_excluded():
    from hmcc_worker.jobs import cluster_faces

    observations = [
        db_observation(1, vec512(0), resource_id=101),
        db_observation(2, vec512(0, **{"4": 0.02}), resource_id=102),
        db_observation(3, vec512(0), resource_id=103),
        db_observation(4, vec512(0), resource_id=104),
    ]
    resources = {101: 0, 102: 0, 103: 0, 104: 0}
    items = {
        101: {"id": 1, "event_id": 7, "review_state": "keep", "quarantined_at": None},
        102: {"id": 2, "event_id": 7, "review_state": "pending", "quarantined_at": None},
        103: {"id": 3, "event_id": 8, "review_state": "keep", "quarantined_at": None},
        104: {"id": 4, "event_id": 7, "review_state": "reject", "quarantined_at": "2026-04-01"},
    }
    conn = FakeClusterConnection(
        observations=observations,
        resources=resources,
        items=items,
    )
    ctx = make_ctx(
        conn,
        face_cluster_threshold=0.62,
        min_face_det_score=0.65,
        min_face_bbox_px=48,
    )
    result = run_cluster(ctx, {"event_id": 7})
    assert result["observations"] == 2
    assert result["candidates"] == 1
    assert result["scope"]["event_id"] == 7
    cluster = conn.candidate_clusters()[0]
    assert [m["observation_id"] for m in conn.members_for(cluster["id"])] == [1, 2]

    # Global run also excludes the rejected item but includes event 8.
    result_all = run_cluster(ctx)
    assert result_all["observations"] == 3
    assert result_all["candidates"] == 1
    cluster_all = conn.candidate_clusters()[0]
    member_ids = [m["observation_id"] for m in conn.members_for(cluster_all["id"])]
    assert 4 not in member_ids and 1 in member_ids


def test_cluster_faces_handles_malformed_blob_and_bbox_as_skipped_quality():
    from hmcc_worker.jobs import cluster_faces

    observations = [
        db_observation(1, vec512(0), resource_id=101),
        db_observation(2, vec512(0, **{"3": 0.01}), resource_id=102),
        db_observation(3, vec512(0), resource_id=103, embedding_blob=b"bad-bytes"),
        db_observation(4, vec512(0), resource_id=104, bbox=None),
    ]
    observations[3]["bbox_json"] = "not-json"
    conn = FakeClusterConnection(
        observations=observations,
        resources={101: 0, 102: 0, 103: 0, 104: 0},
    )
    result = run_cluster(
        make_ctx(
            conn,
            face_cluster_threshold=0.62,
            min_face_det_score=0.65,
            min_face_bbox_px=48,
        )
    )
    assert result["candidates"] == 1
    assert result["eligible"] == 2
    assert result["skipped_quality"] == 2
    assert [m["observation_id"] for m in conn.members_for(conn.candidate_clusters()[0]["id"])] == [1, 2]


# ---------------------------------------------------------------------------
# Registry / env config
# ---------------------------------------------------------------------------
def test_job_handlers_registered_with_suggest_actions():
    from hmcc_worker import main
    from hmcc_worker.jobs import (
        JOB_HANDLERS,
        PYTHON_JOB_TYPES,
        cluster_faces,
        detect_faces_item,
        suggest_actions,
    )

    assert JOB_HANDLERS["detect_faces_item"] is detect_faces_item.process
    assert JOB_HANDLERS["cluster_faces"] is cluster_faces.process
    assert JOB_HANDLERS["suggest_actions"] is suggest_actions.process
    for job_type in (
        "analyze_item",
        "group_duplicates",
        "detect_faces_item",
        "cluster_faces",
        "suggest_actions",
    ):
        assert job_type in PYTHON_JOB_TYPES
    assert callable(main.run_forever)
