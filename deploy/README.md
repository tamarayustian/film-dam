# HMCC Workspace deployment notes

Task 9 adds the scheduled quarantine-purge entry point. Task 14 expands these
notes into the full production deployment runbook.

## Scheduled jobs (cron)

`scripts/hmcc_cron.php` runs inside the ResourceSpace container with the plugin
installed at `/var/www/resourcespace/plugins/hmcc_workspace`. It uses the
ResourceSpace admin context (`HMCC_CRON_USER`, default user ref `1`) and runs
`Hmcc\Review\Quarantine::purgeExpired()`.

Recommended host crontab (daily quarantine purge; safe to run more often):

```cron
# Daily 03:15 HKT: HMCC quarantine purge (idempotent, audited)
15 3 * * * docker exec -w /var/www/resourcespace resourcespace11 php /opt/hmcc/hmcc_cron.php >> /var/log/hmcc_cron.log 2>&1
```

Place a copy of `scripts/hmcc_cron.php` in a path visible inside the container
(for example bind-mount it to `/opt/hmcc/hmcc_cron.php`).

Tested command for the local demo (after `./scripts/dev_sync.sh`):

```bash
docker cp scripts/hmcc_cron.php resourcespace11:/tmp/hmcc_cron.php
docker exec -w /var/www/resourcespace resourcespace11 php /tmp/hmcc_cron.php
```

Expected output: `hmcc_cron: ... quarantine_purged=<n>` (0 for a clean demo
baseline; if review setup has not been run yet it prints
`quarantine_purged=0 (The _Quarantine collection is not configured; run setup first)`
and exits `0`) and exit code `0`. Re-running is idempotent.

Event finalization and reopen are synchronous lead actions via
`review.events.finalize` / `review.events.reopen`; enrichment jobs are queued
for the worker. No additional per-minute plugin job is required for Task 9.

## Existing face backfill (Task 11)

`scripts/sync_face_observations.php` mirrors existing official `resource_face`
rows for active library resources into `hmcc_face_observation`
(`source='resource_face'`, `source_ref=resource_face.ref`, normalised 2048-byte
embedding). It is idempotent on `(source, source_ref)`, never deletes or
overwrites observations, skips inactive/rejected/quarantined resources, and
enqueues one deduped `cluster_faces` job when new observations are inserted.
It reads ResourceSpace core tables and writes only `hmcc_face_observation` and
`hmcc_job`.

Tested command for the local demo (after `./scripts/dev_sync.sh`):

```bash
# Dry run: counts only, no writes and no job enqueue
docker cp scripts/sync_face_observations.php resourcespace11:/tmp/sync_face_observations.php
docker exec -w /var/www/resourcespace resourcespace11 php /tmp/sync_face_observations.php --dry-run

# Actual idempotent backfill
docker exec -w /var/www/resourcespace resourcespace11 php /tmp/sync_face_observations.php
```

Output is a single line:
`sync_face_observations: <time> core_rows=... scanned=... existing=... to_insert=... inserted=... skipped_invalid=... skipped_inactive_or_rejected=... limited_out=... enqueued_cluster=0|1 dry_run=0|1`.
Options: `--dry-run`, `--no-enqueue`, `--limit=N` (caps `to_insert`/`inserted` to N rows per run and reports remaining valid rows as `limited_out`; idempotent on already-mirrored `source_ref`). Environment overrides:
`HMCC_RS_ROOT` (docroot) and `HMCC_SYNC_USER` (admin user ref; defaults to the
first admin-group user). On production, run after deployment (and after the
official faces plugin has detected existing faces); an optional weekly cron
entry is safe because the script is idempotent:

```cron
# Optional weekly Sunday 02:30 HKT: mirror any new official face rows
30 2 * * 0 docker exec -w /var/www/resourcespace resourcespace11 php /opt/hmcc/sync_face_observations.php >> /var/log/hmcc_people_sync.log 2>&1
```
