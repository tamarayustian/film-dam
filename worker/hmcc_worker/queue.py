"""Transactional job claim/finish queue helpers (spec §5.7 / §8).

Policy:
* ``claim_job`` locks the next eligible queued job with
  ``FOR UPDATE SKIP LOCKED``, marks it ``running`` and increments ``attempts``
  in the claim transaction.
* ``finish_job(..., status='succeeded')`` clears locks, stores result_json and
  marks the job succeeded.
* ``finish_job(..., status='failed')`` applies the retry policy: while
  ``attempts < max_attempts`` the job returns to ``queued`` with
  ``available_at = NOW() + backoff`` (defaults 1m, 5m, 30m); once attempts are
  exhausted the job becomes ``failed`` and stays visible in the job status
  page for an explicit admin retry.
"""
from __future__ import annotations

import json
from typing import Any, Iterable

RETRY_BACKOFF_SECONDS: tuple[int, ...] = (60, 300, 1800)


def parse_payload(job: dict[str, Any]) -> dict[str, Any]:
    payload = job.get("payload")
    if isinstance(payload, dict):
        return payload
    raw = job.get("payload_json")
    if isinstance(raw, (bytes, bytearray)):
        raw = raw.decode("utf-8")
    if isinstance(raw, str) and raw.strip():
        try:
            decoded = json.loads(raw)
            if isinstance(decoded, dict):
                return decoded
        except (TypeError, ValueError):
            return {}
    return {}


def retry_policy(
    attempts: int,
    max_attempts: int,
    backoff_seconds: Iterable[int] = RETRY_BACKOFF_SECONDS,
) -> dict[str, Any]:
    """Pure retry decision after a failed attempt (attempts already incremented)."""
    schedule = tuple(int(v) for v in backoff_seconds) or RETRY_BACKOFF_SECONDS
    attempts = int(attempts or 0)
    max_attempts = int(max_attempts or 1)
    if attempts >= max_attempts:
        return {"status": "failed", "delay_seconds": None}
    index = max(0, attempts - 1)
    if index >= len(schedule):
        index = len(schedule) - 1
    return {"status": "queued", "delay_seconds": schedule[index]}


def claim_job(
    conn: Any,
    worker_id: str,
    types: list[str] | tuple[str, ...],
) -> dict[str, Any] | None:
    """Claim one queued job of the given types, or return None."""
    if not types:
        return None
    placeholders = ",".join(["%s"] * len(types))
    select_sql = (
        "SELECT id, type, payload_json, dedupe_key, status, priority, attempts, "
        "max_attempts, available_at, locked_at, locked_by, last_error, result_json, "
        "created_at, updated_at, finished_at "
        "FROM hmcc_job "
        f"WHERE status = 'queued' AND type IN ({placeholders}) "
        "AND (available_at IS NULL OR available_at <= NOW()) "
        "ORDER BY priority ASC, id ASC "
        "LIMIT 1 FOR UPDATE SKIP LOCKED"
    )
    update_sql = (
        "UPDATE hmcc_job SET status = 'running', locked_at = NOW(), "
        "locked_by = %s, attempts = attempts + 1, updated_at = NOW() "
        "WHERE id = %s"
    )
    cursor = conn.cursor(dictionary=True)
    try:
        conn.start_transaction()
        cursor.execute(select_sql, tuple(types))
        row = cursor.fetchone()
        if not row:
            conn.rollback()
            return None
        job = dict(row)
        cursor.execute(update_sql, (worker_id, job["id"]))
        conn.commit()
        job["status"] = "running"
        job["locked_by"] = worker_id
        job["attempts"] = int(job.get("attempts") or 0) + 1
        return job
    except Exception:
        try:
            conn.rollback()
        except Exception:
            pass
        raise
    finally:
        try:
            cursor.close()
        except Exception:
            pass


def finish_job(
    conn: Any,
    job_id: int,
    status: str,
    result: dict[str, Any] | None,
    error: str | None,
    *,
    backoff_seconds: Iterable[int] = RETRY_BACKOFF_SECONDS,
) -> None:
    """Finish a claimed job, applying retry/backoff when failed."""
    cursor = conn.cursor(dictionary=True)
    try:
        conn.start_transaction()
        cursor.execute(
            "SELECT attempts, max_attempts FROM hmcc_job WHERE id = %s FOR UPDATE",
            (int(job_id),),
        )
        row = cursor.fetchone()
        if not row:
            conn.rollback()
            raise RuntimeError(f"hmcc_job {job_id} not found")
        attempts = int(row.get("attempts") or 0)
        max_attempts = int(row.get("max_attempts") or 1)

        if status == "succeeded":
            cursor.execute(
                "UPDATE hmcc_job SET status = 'succeeded', result_json = %s, "
                "last_error = NULL, locked_at = NULL, locked_by = NULL, "
                "finished_at = NOW(), updated_at = NOW() WHERE id = %s",
                (
                    json.dumps(result, ensure_ascii=False, separators=(",", ":"))
                    if result is not None
                    else None,
                    int(job_id),
                ),
            )
        elif status == "cancelled":
            cursor.execute(
                "UPDATE hmcc_job SET status = 'cancelled', last_error = %s, "
                "locked_at = NULL, locked_by = NULL, finished_at = NOW(), "
                "updated_at = NOW() WHERE id = %s",
                (error, int(job_id)),
            )
        else:
            decision = retry_policy(attempts, max_attempts, backoff_seconds)
            if decision["status"] == "queued":
                cursor.execute(
                    "UPDATE hmcc_job SET status = 'queued', last_error = %s, "
                    "available_at = DATE_ADD(NOW(), INTERVAL %s SECOND), "
                    "locked_at = NULL, locked_by = NULL, finished_at = NULL, "
                    "result_json = NULL, updated_at = NOW() WHERE id = %s",
                    (error, int(decision["delay_seconds"]), int(job_id)),
                )
            else:
                cursor.execute(
                    "UPDATE hmcc_job SET status = 'failed', last_error = %s, "
                    "locked_at = NULL, locked_by = NULL, finished_at = NOW(), "
                    "updated_at = NOW() WHERE id = %s",
                    (error, int(job_id)),
                )
        conn.commit()
    except Exception:
        try:
            conn.rollback()
        except Exception:
            pass
        raise
    finally:
        try:
            cursor.close()
        except Exception:
            pass


UPSERT_JOB_SQL = (
    "INSERT INTO hmcc_job "
    "(type, payload_json, dedupe_key, status, priority, attempts, max_attempts, "
    "available_at, created_at, updated_at) "
    "VALUES (%s, %s, %s, 'queued', %s, 0, %s, NOW(), NOW(), NOW()) "
    "ON DUPLICATE KEY UPDATE "
    "payload_json = VALUES(payload_json), "
    "priority = VALUES(priority), "
    "available_at = IF(status IN ('succeeded','failed','cancelled'), NOW(), available_at), "
    "locked_at = IF(status IN ('succeeded','failed','cancelled'), NULL, locked_at), "
    "locked_by = IF(status IN ('succeeded','failed','cancelled'), NULL, locked_by), "
    "last_error = IF(status IN ('succeeded','failed','cancelled'), NULL, last_error), "
    "finished_at = IF(status IN ('succeeded','failed','cancelled'), NULL, finished_at), "
    "attempts = IF(status IN ('succeeded','failed','cancelled'), 0, attempts), "
    "status = IF(status IN ('succeeded','failed','cancelled'), 'queued', status), "
    "updated_at = NOW()"
)


def enqueue_job(
    conn: Any,
    job_type: str,
    payload: dict[str, Any],
    dedupe_key: str,
    *,
    priority: int = 50,
    max_attempts: int = 3,
    cursor: Any | None = None,
) -> None:
    """Insert a queued job or requeue a terminal job with the same dedupe key."""
    params = (
        job_type,
        json.dumps(payload, ensure_ascii=False, separators=(",", ":")),
        dedupe_key,
        int(priority),
        int(max_attempts),
    )
    own_cursor = cursor is None
    cur = cursor or conn.cursor(dictionary=True)
    try:
        cur.execute(UPSERT_JOB_SQL, params)
    finally:
        if own_cursor:
            try:
                cur.close()
            except Exception:
                pass
