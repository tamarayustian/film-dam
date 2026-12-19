"""Worker poll loop and SIGTERM handling."""
from __future__ import annotations

import logging
import signal
import threading
import time
from typing import Any, Iterable

from . import db, queue
from .config import Config
from .context import WorkerContext
from .jobs import JOB_HANDLERS
from .storage import LocalFilestoreStorage, S3Storage

log = logging.getLogger("hmcc_worker")


class JobTimeoutError(TimeoutError):
    """Raised inside a job handler when HMCC_JOB_TIMEOUT_S expires."""


def _run_job_with_timeout(handler, job, ctx, timeout_s: float):
    """Execute ``handler(job, ctx)`` with a per-job wall-clock timeout.

    Uses ``signal.setitimer``/``SIGALRM`` on the main thread only; when the
    timeout is disabled (<=0), unavailable, or called off the main thread the
    handler runs directly. The previous handler and timer are always restored.
    """
    try:
        timeout_value = float(timeout_s)
    except (TypeError, ValueError):
        timeout_value = 0.0
    if (
        timeout_value <= 0
        or not hasattr(signal, "SIGALRM")
        or not hasattr(signal, "setitimer")
        or threading.current_thread() is not threading.main_thread()
    ):
        return handler(job, ctx)

    def _on_timeout(_signum, _frame):
        raise JobTimeoutError(f"job timed out after {timeout_value:g}s")

    old_handler = signal.getsignal(signal.SIGALRM)
    signal.signal(signal.SIGALRM, _on_timeout)
    try:
        # Repeating interval so a broad except in a handler cannot swallow the
        # timeout permanently while the job continues running.
        signal.setitimer(signal.ITIMER_REAL, timeout_value, 0.25)
        return handler(job, ctx)
    finally:
        try:
            signal.setitimer(signal.ITIMER_REAL, 0)
        finally:
            signal.signal(signal.SIGALRM, old_handler)


def build_context(config: Config | None = None) -> WorkerContext:
    config = config or Config.from_env()
    conn = db.connect(config)
    metadata_provider = lambda resource_id: db.get_resource_metadata(conn, resource_id)
    if config.s3_bucket:
        storage = S3Storage(
            filestore_root=config.filestore_path,
            scramble_key=config.filestore_scramble_key,
            evenspread=config.filestore_evenspread,
            metadata_provider=metadata_provider,
            bucket=config.s3_bucket,
            prefix=config.s3_prefix,
            region_name=config.s3_region,
            addressing_style=config.s3_addressing_style,
            endpoint_url=config.s3_endpoint,
            access_key=config.s3_access_key,
            secret_key=config.s3_secret_key,
        )
    else:
        storage = LocalFilestoreStorage(
            root=config.filestore_path,
            scramble_key=config.filestore_scramble_key,
            evenspread=config.filestore_evenspread,
            metadata_provider=metadata_provider,
        )
    return WorkerContext(
        config=config,
        storage=storage,
        conn=conn,
        worker_id=config.worker_id,
    )


def run_forever(
    ctx: WorkerContext,
    *,
    stop_event: threading.Event | None = None,
    job_types: Iterable[str] | None = None,
    sleep_fn=time.sleep,
) -> None:
    """Claim and dispatch Python-owned jobs until stopped."""
    stop_event = stop_event or threading.Event()
    # Only claim types with registered handlers (analyze_item,
    # group_duplicates, detect_faces_item, cluster_faces); PYTHON_JOB_TYPES
    # documents the full set owned by this worker across tasks.
    types = list(job_types) if job_types is not None else list(JOB_HANDLERS.keys())
    poll_seconds = max(0.05, float(ctx.config.poll_seconds))
    timeout_s = float(getattr(ctx.config, "job_timeout_s", 900.0) or 0.0)
    backoff_seconds = tuple(
        getattr(ctx.config, "retry_backoff_seconds", queue.RETRY_BACKOFF_SECONDS)
        or queue.RETRY_BACKOFF_SECONDS
    )

    while not stop_event.is_set():
        try:
            job = queue.claim_job(
                ctx.conn,
                ctx.worker_id,
                types,
                stale_seconds=int(
                    getattr(ctx.config, "job_stale_seconds", queue.DEFAULT_STALE_SECONDS)
                    or queue.DEFAULT_STALE_SECONDS
                ),
            )
        except Exception as exc:  # connection/transient DB error
            log.exception("claim_job failed: %s", exc)
            stop_event.wait(poll_seconds)
            continue

        if job is None:
            if stop_event.is_set():
                break
            if hasattr(stop_event, "wait"):
                stop_event.wait(poll_seconds)
            else:
                sleep_fn(poll_seconds)
            continue

        job_id = int(job["id"])
        job_type = str(job.get("type") or "")
        handler = JOB_HANDLERS.get(job_type)
        if handler is None:
            log.error("job %s has unhandled type %r", job_id, job_type)
            try:
                queue.finish_job(
                    ctx.conn,
                    job_id,
                    "failed",
                    None,
                    f"no handler registered for job type {job_type}",
                    backoff_seconds=backoff_seconds,
                )
            except Exception:
                log.exception("finish_job failed for unhandled job %s", job_id)
            continue

        try:
            result: dict[str, Any] = _run_job_with_timeout(
                handler, job, ctx, timeout_s
            )
            queue.finish_job(
                ctx.conn,
                job_id,
                "succeeded",
                result,
                None,
                backoff_seconds=backoff_seconds,
            )
            log.info("job %s (%s) succeeded", job_id, job_type)
        except Exception as exc:
            log.exception("job %s (%s) failed: %s", job_id, job_type, exc)
            try:
                queue.finish_job(
                    ctx.conn,
                    job_id,
                    "failed",
                    None,
                    str(exc),
                    backoff_seconds=backoff_seconds,
                )
            except Exception:
                log.exception("finish_job failed for job %s", job_id)


def main() -> int:
    logging.basicConfig(
        level=logging.INFO,
        format="%(asctime)s %(levelname)s %(name)s: %(message)s",
    )
    config = Config.from_env()
    stop_event = threading.Event()

    def _handle_signal(signum, _frame):
        log.info("received signal %s, stopping worker", signum)
        stop_event.set()

    signal.signal(signal.SIGTERM, _handle_signal)
    signal.signal(signal.SIGINT, _handle_signal)

    ctx = build_context(config)
    try:
        log.info("hmcc worker %s started (types=%s)", ctx.worker_id, list(JOB_HANDLERS))
        run_forever(ctx, stop_event=stop_event)
    finally:
        try:
            ctx.conn.close()
        except Exception:
            pass
        log.info("hmcc worker stopped")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
