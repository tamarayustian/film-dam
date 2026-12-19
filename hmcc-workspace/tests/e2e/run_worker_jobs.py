#!/usr/bin/env python3
"""Run HMCC worker job handlers against the running demo database/filestore.

This harness is invoked by scripts/e2e_smoke.sh inside the hmcc-worker image.
It uses the real worker Config/queue/claim/finish/handler code paths. It only
processes jobs whose dedupe keys are owned by the current e2e run; if any
pre-existing queued job of a target type exists, it refuses to claim anything
(R17) and exits non-zero.
"""
from __future__ import annotations

import json
import os
import sys

from hmcc_worker import queue
from hmcc_worker.config import Config
from hmcc_worker.jobs import JOB_HANDLERS
from hmcc_worker.jobs import group_duplicates
from hmcc_worker.main import build_context


def log(message: str) -> None:
    print(f"WORKER: {message}", flush=True)


def fetch_rows(conn, sql: str, params: tuple = ()) -> list[dict]:
    cur = conn.cursor(dictionary=True)
    try:
        cur.execute(sql, params)
        rows = [dict(row) for row in cur.fetchall()]
        # Close the implicit read transaction opened by SELECT when autocommit
        # is disabled so queue.claim_job()'s start_transaction() is clean.
        conn.commit()
        return rows
    finally:
        cur.close()


def assert_no_foreign_queued(conn, job_types: list[str], expected_keys: set[str]) -> None:
    placeholders = ",".join(["%s"] * len(job_types))
    rows = fetch_rows(
        conn,
        f"SELECT id, type, dedupe_key FROM hmcc_job "
        f"WHERE status = 'queued' AND type IN ({placeholders})",
        tuple(job_types),
    )
    foreign = [row for row in rows if row.get("dedupe_key") not in expected_keys]
    if foreign:
        raise RuntimeError(
            "refusing to claim pre-existing/unrelated queued jobs: "
            + ", ".join(f"{r['type']}#{r['id']}:{r['dedupe_key']}" for r in foreign)
        )
    log(
        f"queued {','.join(job_types)} jobs within e2e scope: "
        f"{len(rows)} ({sorted(str(r.get('dedupe_key')) for r in rows)})"
    )


def verify_jobs_succeeded(conn, expected_keys: set[str]) -> None:
    if not expected_keys:
        raise RuntimeError("no expected job keys")
    placeholders = ",".join(["%s"] * len(expected_keys))
    rows = fetch_rows(
        conn,
        f"SELECT id, type, dedupe_key, status, attempts, last_error, result_json "
        f"FROM hmcc_job WHERE dedupe_key IN ({placeholders})",
        tuple(sorted(expected_keys)),
    )
    by_key = {str(row["dedupe_key"]): row for row in rows}
    problems = []
    for key in sorted(expected_keys):
        row = by_key.get(key)
        if row is None:
            problems.append(f"{key}: missing")
        elif row.get("status") != "succeeded":
            problems.append(
                f"{key}: status={row.get('status')} attempts={row.get('attempts')} "
                f"last_error={row.get('last_error')}"
            )
    if problems:
        raise RuntimeError("worker jobs did not succeed: " + "; ".join(problems))


def run_stage(conn, worker_id: str, ctx, job_types: list[str], expected_keys: set[str]) -> None:
    assert_no_foreign_queued(conn, job_types, expected_keys)
    processed = 0
    while True:
        job = queue.claim_job(conn, worker_id, job_types)
        if job is None:
            break
        job_type = str(job.get("type") or "")
        handler = JOB_HANDLERS.get(job_type)
        if handler is None:
            queue.finish_job(conn, int(job["id"]), "failed", None, f"no handler for {job_type}")
            raise RuntimeError(f"no handler registered for {job_type}")
        try:
            result = handler(job, ctx)
            queue.finish_job(conn, int(job["id"]), "succeeded", result, None)
            processed += 1
            log(f"job {job['id']} ({job_type}, {job.get('dedupe_key')}) succeeded")
        except Exception as exc:  # let finish_job record failure/backoff, then fail test
            try:
                queue.finish_job(conn, int(job["id"]), "failed", None, str(exc))
            except Exception:
                pass
            verify_jobs_succeeded(conn, expected_keys)
            raise RuntimeError(f"job {job['id']} ({job_type}) failed: {exc}") from exc
        if processed > 200:
            raise RuntimeError("worker stage exceeded safe job count")
    verify_jobs_succeeded(conn, expected_keys)
    log(f"stage types={job_types} succeeded_jobs={processed}")


def main() -> int:
    state_path = os.environ.get("HMCC_E2E_STATE", "")
    stage = os.environ.get("HMCC_E2E_STAGE", "all")
    if not state_path or not os.path.isfile(state_path):
        print("WORKER: missing HMCC_E2E_STATE file", file=sys.stderr)
        return 1
    with open(state_path, "r", encoding="utf-8") as handle:
        state = json.load(handle)

    config = Config.from_env()
    ctx = build_context(config)
    conn = ctx.conn
    worker_id = config.worker_id
    event_id = int(state["event_id"])
    items = state["items"]
    analyze_keys = {f"analyze_item:{int(info['resource_id'])}" for info in items.values()}
    group_key = f"group_duplicates:{event_id}"

    try:
        if stage == "all":
            run_stage(conn, worker_id, ctx, ["analyze_item"], analyze_keys)
            run_stage(conn, worker_id, ctx, ["group_duplicates"], {group_key})
            rows = fetch_rows(
                conn,
                "SELECT result_json FROM hmcc_job WHERE dedupe_key = %s LIMIT 1",
                (group_key,),
            )
            result = json.loads(rows[0]["result_json"]) if rows and rows[0].get("result_json") else {}
            log(
                "group_duplicates result: "
                f"groups={result.get('groups')} members={result.get('members')} "
                f"items={result.get('items')} skipped={result.get('skipped')}"
            )
        elif stage == "rerun":
            rerun_key = state.get("rerun_item") or "IMG0002"
            rerun_info = items[rerun_key]
            payload = {
                "item_id": int(rerun_info["item_id"]),
                "resource_id": int(rerun_info["resource_id"]),
                "event_id": event_id,
                "batch_id": int(rerun_info["batch_id"]),
            }
            queue.enqueue_job(
                conn,
                "analyze_item",
                payload,
                f"analyze_item:{int(rerun_info['resource_id'])}",
            )
            group_duplicates.recompute_if_needed(event_id, conn=conn)
            conn.commit()
            run_stage(
                conn,
                worker_id,
                ctx,
                ["analyze_item"],
                {f"analyze_item:{int(rerun_info['resource_id'])}"},
            )
            run_stage(conn, worker_id, ctx, ["group_duplicates"], {group_key})
            log(f"rerun stage completed for item {rerun_key} and event {event_id}")
        else:
            raise RuntimeError(f"unknown HMCC_E2E_STAGE {stage!r}")
    except Exception as exc:
        print(f"WORKER: ERROR {exc}", file=sys.stderr, flush=True)
        return 1
    finally:
        try:
            conn.close()
        except Exception:
            pass
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
