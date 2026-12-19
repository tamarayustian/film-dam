"""Conservative deterministic face clustering worker job.

Loads active library ``hmcc_face_observation`` rows (excluding observations on
rejected/quarantined items or non-active resources; optionally scoped to an
event or workspace by payload), protects existing confirmed/ignored clusters
and members, calls the pure ``face_math.cluster_embeddings`` function, and
transactionally replaces ONLY ``status='candidate'`` clusters and their members.

Confirmed and ignored clusters/members are never updated or deleted. Candidate
clusters are advisory only (``person_id`` NULL, ``suggested_person_id`` set
when close to a confirmed person centroid, never auto-confirmed/auto-named).
Writes touch only ``hmcc_face_cluster`` and ``hmcc_face_cluster_member`` (all
reads of ``hmcc_face_observation`` / core resource tables are read-only).

Empty active input removes stale candidate clusters (if any) and inserts no new
clusters, returning zero counts without an empty run concept. ``run_id`` is a
deterministic content hash of the run scope/config/membership so identical
reruns are idempotent; cluster rows get auto-increment ids in deterministic
sorted order. Any persistence error rolls back all candidate changes.

Known limitation (ledger-deferred): candidate deletion is global
(``DELETE ... WHERE status = 'candidate'``) even when payload scopes the run to
one event/workspace, so a scoped rerun can clear other scopes' candidate rows
until they rerun. Confirmed/ignored clusters and members are never deleted.
"""
from __future__ import annotations

import hashlib
import json
from typing import Any

from .. import queue
from ..face_math import cluster_embeddings

LOAD_OBSERVATIONS_BASE_SQL = (
    "SELECT o.id, o.resource_id, o.source, o.source_ref, o.frame_time_seconds, "
    "o.bbox_json, o.det_score, o.embedding_blob "
    "FROM hmcc_face_observation o "
    "JOIN resource r ON r.ref = o.resource_id "
    "LEFT JOIN hmcc_item i ON i.resource_id = o.resource_id "
    "WHERE COALESCE(r.archive, 0) = 0 "
    "AND (i.id IS NULL OR (i.review_state <> 'reject' AND i.quarantined_at IS NULL))"
)
LOAD_EXISTING_CLUSTERS_SQL = (
    "SELECT id, status, person_id, suggested_person_id, run_id "
    "FROM hmcc_face_cluster WHERE status IN ('confirmed','ignored') "
    "ORDER BY id ASC"
)
LOAD_EXISTING_MEMBERS_SQL = (
    "SELECT m.cluster_id, m.observation_id, m.resource_id, m.similarity_score, "
    "m.is_reference FROM hmcc_face_cluster_member m "
    "JOIN hmcc_face_cluster c ON c.id = m.cluster_id "
    "WHERE c.status IN ('confirmed','ignored') "
    "ORDER BY m.cluster_id ASC, m.observation_id ASC"
)
DELETE_CANDIDATE_MEMBERS_SQL = (
    "DELETE FROM hmcc_face_cluster_member WHERE cluster_id IN "
    "(SELECT id FROM hmcc_face_cluster WHERE status = 'candidate')"
)
DELETE_CANDIDATE_CLUSTERS_SQL = (
    "DELETE FROM hmcc_face_cluster WHERE status = 'candidate'"
)
INSERT_CLUSTER_SQL = (
    "INSERT INTO hmcc_face_cluster "
    "(run_id, status, suggested_person_id, person_id, created_at, updated_at) "
    "VALUES (%s, 'candidate', %s, NULL, NOW(), NOW())"
)
INSERT_MEMBER_SQL = (
    "INSERT INTO hmcc_face_cluster_member "
    "(cluster_id, observation_id, resource_id, similarity_score, is_reference) "
    "VALUES (%s, %s, %s, %s, %s)"
)


def _optional_positive_int(payload: dict[str, Any], key: str) -> int | None:
    raw = payload.get(key)
    if raw is None or (isinstance(raw, str) and raw.strip() == ""):
        return None
    value = int(raw)
    if value <= 0:
        raise ValueError(f"{key} must be a positive integer")
    return value


def _run_id(
    clusters: list[dict[str, Any]],
    *,
    threshold: float,
    min_det_score: float,
    min_bbox_px: int,
    event_id: int | None,
    workspace_id: int | None,
) -> int:
    canonical = {
        "threshold": float(threshold),
        "min_det_score": float(min_det_score),
        "min_bbox_px": int(min_bbox_px),
        "event_id": event_id,
        "workspace_id": workspace_id,
        "clusters": [
            {
                "observation_ids": list(cluster["observation_ids"]),
                "suggested_person_id": cluster.get("suggested_person_id"),
                "members": [
                    {
                        "observation_id": int(m["observation_id"]),
                        "resource_id": m.get("resource_id"),
                        "similarity_score": float(m["similarity_score"]),
                        "is_reference": bool(m.get("is_reference")),
                    }
                    for m in cluster["members"]
                ],
            }
            for cluster in clusters
        ],
    }
    digest = hashlib.sha256(
        json.dumps(
            canonical, ensure_ascii=True, sort_keys=True, separators=(",", ":")
        ).encode("utf-8")
    ).digest()
    value = int.from_bytes(digest[:4], "big") & 0xFFFFFFFF
    return value or 1


def process(job: dict[str, Any], ctx: Any) -> dict[str, Any]:
    """Regenerate advisory candidate face clusters for the active library."""
    payload = queue.parse_payload(job)
    event_id = _optional_positive_int(payload, "event_id")
    workspace_id = _optional_positive_int(payload, "workspace_id")
    config = ctx.config
    threshold = float(getattr(config, "face_cluster_threshold", 0.62))
    min_det_score = float(getattr(config, "min_face_det_score", 0.65))
    min_bbox_px = int(getattr(config, "min_face_bbox_px", 48))

    sql = LOAD_OBSERVATIONS_BASE_SQL
    params: list[Any] = []
    if event_id is not None:
        sql += " AND i.event_id = %s"
        params.append(event_id)
    if workspace_id is not None:
        sql += (
            " AND i.event_id IN ("
            "SELECT id FROM hmcc_event WHERE library_workspace_id = %s)"
        )
        params.append(workspace_id)
    sql += " ORDER BY o.id ASC"

    cursor = ctx.conn.cursor(dictionary=True)
    try:
        ctx.conn.start_transaction()
        cursor.execute(sql, tuple(params))
        observations = [dict(row) for row in cursor.fetchall()]

        cursor.execute(LOAD_EXISTING_CLUSTERS_SQL)
        cluster_rows = [dict(row) for row in cursor.fetchall()]
        cursor.execute(LOAD_EXISTING_MEMBERS_SQL)
        member_rows = [dict(row) for row in cursor.fetchall()]

        existing_by_id: dict[int, dict[str, Any]] = {}
        for row in cluster_rows:
            existing_by_id[int(row["id"])] = {
                "id": int(row["id"]),
                "status": str(row.get("status") or ""),
                "person_id": row.get("person_id"),
                "suggested_person_id": row.get("suggested_person_id"),
                "members": [],
            }
        for member in member_rows:
            cluster = existing_by_id.get(int(member["cluster_id"]))
            if cluster is None:
                continue
            cluster["members"].append(
                {
                    "observation_id": int(member["observation_id"]),
                    "resource_id": member.get("resource_id"),
                }
            )
        existing_clusters = [existing_by_id[k] for k in sorted(existing_by_id)]
        confirmed_count = sum(
            1 for cluster in existing_clusters if cluster["status"] == "confirmed"
        )
        ignored_count = sum(
            1 for cluster in existing_clusters if cluster["status"] == "ignored"
        )

        pure_result = cluster_embeddings(
            observations,
            threshold=threshold,
            min_det_score=min_det_score,
            min_bbox_px=min_bbox_px,
            existing_clusters=existing_clusters,
        )
        clusters = pure_result["clusters"]
        run_id = _run_id(
            clusters,
            threshold=threshold,
            min_det_score=min_det_score,
            min_bbox_px=min_bbox_px,
            event_id=event_id,
            workspace_id=workspace_id,
        )

        # Replace candidate clusters/members only; confirmed/ignored untouched.
        cursor.execute(DELETE_CANDIDATE_MEMBERS_SQL)
        cursor.execute(DELETE_CANDIDATE_CLUSTERS_SQL)
        inserted_ids: list[int] = []
        total_members = 0
        for cluster in clusters:
            cursor.execute(
                INSERT_CLUSTER_SQL,
                (run_id, cluster.get("suggested_person_id")),
            )
            cluster_id = getattr(cursor, "lastrowid", None)
            if not cluster_id:
                cursor.execute("SELECT LAST_INSERT_ID() AS id")
                last_row = cursor.fetchone()
                cluster_id = int(last_row["id"]) if last_row else 0
            if not cluster_id:
                raise RuntimeError("failed to insert hmcc_face_cluster")
            cluster_id = int(cluster_id)
            for member in cluster["members"]:
                cursor.execute(
                    INSERT_MEMBER_SQL,
                    (
                        cluster_id,
                        int(member["observation_id"]),
                        int(member["resource_id"]),
                        round(float(member["similarity_score"]), 4),
                        1 if member.get("is_reference") else 0,
                    ),
                )
                total_members += 1
            inserted_ids.append(cluster_id)
        ctx.conn.commit()

        return {
            "run_id": run_id,
            "scope": {"event_id": event_id, "workspace_id": workspace_id},
            "observations": len(observations),
            "eligible": pure_result["eligible"],
            "candidates": len(inserted_ids),
            "members": total_members,
            "suggested": sum(
                1 for cluster in clusters if cluster.get("suggested_person_id") is not None
            ),
            "skipped_quality": pure_result["skipped_quality"],
            "skipped_confirmed": pure_result["skipped_confirmed"],
            "skipped_ignored": pure_result["skipped_ignored"],
            "confirmed_untouched": confirmed_count,
            "ignored_untouched": ignored_count,
            "cluster_ids": inserted_ids,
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
