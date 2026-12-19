"""Transactional job claim/finish queue helpers (spec §5.7 / §8).

Policy:
* ``claim_job`` locks the next eligible queued job with
  ``FOR UPDATE SKIP LOCKED``, marks it ``running`` and increments ``attempts``
  in the claim transaction. Running jobs whose lock is older than the stale
  threshold (``stale_seconds``, worker env ``HMCC_JOB_STALE_SECONDS``) are
  reclaimed the same way so a crashed/restarted worker cannot strand them;
  stale jobs that already exhausted ``max_attempts`` are terminalized with
  ``last_error='stale_timeout'`` (or requeued fresh when a rerun was requested
  while running).
* ``finish_job(..., status='succeeded')`` clears locks, stores result_json and
  marks the job succeeded. If ``rerun_requested`` was set while the job was
  running, the job is instead requeued fresh (``attempts=0``, available now,
  flag cleared) so the coalesced rerun executes.
* ``finish_job(..., status='failed')`` applies the retry policy: while
  ``attempts < max_attempts`` the job returns to ``queued`` with
  ``available_at = NOW() + backoff`` (defaults 1m, 5m, 30m) and clears any
  ``rerun_requested`` flag (the retry itself reprocesses the latest payload);
  once attempts are exhausted the job becomes ``failed`` and stays visible in
  the job status page for an explicit admin retry — unless a rerun was
  requested, in which case it is requeued fresh instead of being stranded.
"""
from __future__ import annotations

import json
from typing import Any, Iterable

RETRY_BACKOFF_SECONDS: tuple[int, ...] = (60, 300, 1800)
DEFAULT_STALE_SECONDS = 1800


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
    *,
    stale_seconds: int | None = DEFAULT_STALE_SECONDS,
) -> dict[str, Any] | None:
    """Claim one queued (or stale running) job of the given types, or None."""
    if not types:
        return None
    placeholders = ",".join(["%s"] * len(types))
    stale = 0 if stale_seconds is None else int(stale_seconds or 0)

    stale_failed_sql = (
        "UPDATE hmcc_job SET status = 'failed', last_error = 'stale_timeout', "
        "rerun_requested = 0, locked_at = NULL, locked_by = NULL, "
        "finished_at = NOW(), updated_at = NOW() "
        "WHERE status = 'running' AND type IN (" + placeholders + ") "
        "AND locked_at IS NOT NULL "
        "AND locked_at <= DATE_SUB(NOW(), INTERVAL %s SECOND) "
        "AND attempts >= max_attempts AND rerun_requested = 0"
    )
    stale_requeue_sql = (
        "UPDATE hmcc_job SET status = 'queued', attempts = 0, "
        "rerun_requested = 0, available_at = NOW(), last_error = NULL, "
        "result_json = NULL, locked_at = NULL, locked_by = NULL, "
        "finished_at = NULL, updated_at = NOW() "
        "WHERE status = 'running' AND type IN (" + placeholders + ") "
        "AND locked_at IS NOT NULL "
        "AND locked_at <= DATE_SUB(NOW(), INTERVAL %s SECOND) "
        "AND attempts >= max_attempts AND rerun_requested = 1"
    )

    select_sql = (
        "SELECT id, type, payload_json, dedupe_key, status, priority, attempts, "
        "max_attempts, rerun_requested, available_at, locked_at, locked_by, "
        "last_error, result_json, created_at, updated_at, finished_at "
        "FROM hmcc_job "
        f"WHERE type IN ({placeholders}) AND ("
        "(status = 'queued' AND (available_at IS NULL OR available_at <= NOW()))"
    )
    select_params: list[Any] = list(types)
    if stale > 0:
        select_sql += (
            " OR (status = 'running' AND locked_at IS NOT NULL "
            "AND locked_at <= DATE_SUB(NOW(), INTERVAL %s SECOND) "
            "AND attempts < max_attempts)"
        )
        select_params.append(stale)
    select_sql += (
        ") ORDER BY priority ASC, id ASC "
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
        if stale > 0:
            stale_params = tuple(types) + (stale,)
            # Terminalize exhausted stale locks first so they cannot loop
            # forever, honoring a coalesced rerun by requeueing fresh.
            cursor.execute(stale_failed_sql, stale_params)
            cursor.execute(stale_requeue_sql, stale_params)
        cursor.execute(select_sql, tuple(select_params))
        row = cursor.fetchone()
        if not row:
            # Persist stale cleanup (terminalized/requeued exhausted locks)
            # even when the queue is otherwise idle; rolling back here would
            # discard it and leave exhausted stale running jobs cycling forever.
            conn.commit()
            return None
        job = dict(row)
        cursor.execute(update_sql, (worker_id, job["id"]))
        conn.commit()
        job["status"] = "running"
        job["locked_by"] = worker_id
        job["attempts"] = int(job.get("attempts") or 0) + 1
        job["rerun_requested"] = int(job.get("rerun_requested") or 0)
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
    """Finish a claimed job, applying retry/backoff/rerun policy when needed."""
    cursor = conn.cursor(dictionary=True)
    try:
        conn.start_transaction()
        cursor.execute(
            "SELECT attempts, max_attempts, rerun_requested "
            "FROM hmcc_job WHERE id = %s FOR UPDATE",
            (int(job_id),),
        )
        row = cursor.fetchone()
        if not row:
            conn.rollback()
            raise RuntimeError(f"hmcc_job {job_id} not found")
        attempts = int(row.get("attempts") or 0)
        max_attempts = int(row.get("max_attempts") or 1)
        rerun_requested = bool(int(row.get("rerun_requested") or 0))

        def requeue_fresh() -> None:
            cursor.execute(
                "UPDATE hmcc_job SET status = 'queued', attempts = 0, "
                "rerun_requested = 0, available_at = NOW(), locked_at = NULL, "
                "locked_by = NULL, last_error = NULL, result_json = NULL, "
                "finished_at = NULL, updated_at = NOW() WHERE id = %s",
                (int(job_id),),
            )

        if status == "succeeded":
            if rerun_requested:
                requeue_fresh()
            else:
                cursor.execute(
                    "UPDATE hmcc_job SET status = 'succeeded', result_json = %s, "
                    "last_error = NULL, rerun_requested = 0, locked_at = NULL, "
                    "locked_by = NULL, finished_at = NOW(), updated_at = NOW() "
                    "WHERE id = %s",
                    (
                        json.dumps(result, ensure_ascii=False, separators=(",", ":"))
                        if result is not None
                        else None,
                        int(job_id),
                    ),
                )
        elif status == "cancelled":
            if rerun_requested:
                requeue_fresh()
            else:
                cursor.execute(
                    "UPDATE hmcc_job SET status = 'cancelled', last_error = %s, "
                    "rerun_requested = 0, locked_at = NULL, locked_by = NULL, "
                    "finished_at = NOW(), updated_at = NOW() WHERE id = %s",
                    (error, int(job_id)),
                )
        else:
            decision = retry_policy(attempts, max_attempts, backoff_seconds)
            if decision["status"] == "queued":
                cursor.execute(
                    "UPDATE hmcc_job SET status = 'queued', last_error = %s, "
                    "available_at = DATE_ADD(NOW(), INTERVAL %s SECOND), "
                    "rerun_requested = 0, locked_at = NULL, locked_by = NULL, "
                    "finished_at = NULL, result_json = NULL, updated_at = NOW() "
                    "WHERE id = %s",
                    (error, int(decision["delay_seconds"]), int(job_id)),
                )
            elif rerun_requested:
                requeue_fresh()
            else:
                cursor.execute(
                    "UPDATE hmcc_job SET status = 'failed', last_error = %s, "
                    "rerun_requested = 0, locked_at = NULL, locked_by = NULL, "
                    "finished_at = NOW(), updated_at = NOW() WHERE id = %s",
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
    "rerun_requested, available_at, created_at, updated_at) "
    "VALUES (%s, %s, %s, 'queued', %s, 0, %s, 0, NOW(), NOW(), NOW()) "
    "ON DUPLICATE KEY UPDATE "
    "payload_json = VALUES(payload_json), "
    "priority = VALUES(priority), "
    "rerun_requested = IF(status = 'running', 1, "
    "IF(status IN ('succeeded','failed','cancelled'), 0, rerun_requested)), "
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
    """Insert a queued job or requeue/coalesce with the same dedupe key.

    Terminal jobs are requeued clean with ``rerun_requested=0``. A trigger
    arriving while the same dedupe job is ``running`` updates payload/priority
    and sets ``rerun_requested=1`` while preserving the running lock/attempts;
    ``finish_job`` requeues the job once the in-flight attempt completes.
    """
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
