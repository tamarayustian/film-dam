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
