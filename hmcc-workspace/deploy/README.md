# HMCC Workspace deployment notes

This directory contains the production deployment assets for the HMCC FILM
ResourceSpace 11 one-stop DAM:

- `docker-compose.worker.yml` — production `hmcc-worker` overlay plus an
  optional local Ollama service profile.
- `.env.example` — complete environment template (no real secrets).
- `config.snippet.php` — config-only top-nav entry linking to the modern
  workspace (`/plugins/hmcc_workspace/pages/index.php`, title
  `FILM Workspace`).
- `staging/` — local MinIO + ResourceSpace 11 + hmcc-worker staging-prep
  harness for dry-running Steps A/B/C/D/E-like/F of `STORAGE_GATE.md` on
  loopback ports (project `hmcc-staging`, app port 8083), with the adapted
  community `s3_storage` plugin patch. **Local MinIO only: it is not real
  Wasabi/DO/B2/Cloudflare evidence and does not satisfy the production gate
  (all real staging rows remain PENDING).** See
  [`staging/README.md`](staging/README.md).

The comprehensive operational procedures (installation, upgrade, backups,
restore drills, monitoring, secrets rotation, incident recovery, rollback and
troubleshooting) live in [`../docs/operations-runbook.md`](../docs/operations-runbook.md).

## Locked production architecture (2026-12-19)

- **App/DB/sidecars:** DigitalOcean Droplet, Singapore, 8 vCPU / 32 GB, Docker
  Compose running ResourceSpace 11.x, MariaDB, `clip`, `faces`, and
  `hmcc_workspace`. **Worker placement/preview access is an open Step E gate
  decision:** `hmcc-worker` is not assumed on the main droplet or separate
  droplet until resolved (see below and `STORAGE_GATE.md` Step E).
- **Preview/cache disk:** DigitalOcean Block Storage 1.5 TB attached to the
  app droplet (single-attach; previews/renditions/temp; regenerable, not
  offsite-backed up; cannot be mounted by a separate worker droplet).
- **Originals:** Wasabi Hot Cloud Storage, Singapore, S3-compatible, ~12 TB,
  private bucket.
- **Offsite backup:** Backblaze B2, ~12 TB originals copy + encrypted nightly
  MariaDB dumps.
- **Action AI:** separate DigitalOcean local Ollama CPU worker (4 vCPU /
  32 GB), private network only. **No external AI provider and no media sent
  outside church-controlled infrastructure.** This separate droplet cannot
  mount the app droplet's single-attach preview block volume; resolve the
  `hmcc-worker` placement/preview-access path via `STORAGE_GATE.md` Step E
  before sign-off (PENDING).
- **Edge:** Cloudflare Free for DNS/proxy/WAF/TLS (plan a direct or chunked
  upload path for large RAW/video files because the free proxy request limit
  is ~100 MB).

All HMCC plugin data is stored in `hmcc_*` tables inside the normal
ResourceSpace MariaDB database; ResourceSpace core files and official plugins
are never modified by the plugin.

## Installation and upgrade

1. **Host prerequisites:** Linux host with Docker Engine + Compose v2,
   `rclone`, `age`/`age-keygen`, `mysqldump` or the MariaDB container client,
   and a ResourceSpace 11.x deployment (Apache/PHP) with persistent filestore
   (preview block volume) and Wasabi originals storage configured.
2. **Plugin files:** copy `plugin/hmcc_workspace` to
   `/var/www/resourcespace/plugins/hmcc_workspace` and ensure ownership matches
   the web user (`www-data:www-data`). Built SPA assets in
   `plugin/hmcc_workspace/gfx/frontend/` are committed; rebuild on the host
   only when frontend source changes (`cd frontend && npm run build`).
3. **Activate and install schema:** use the ResourceSpace plugin admin page or
   `activate_plugin('hmcc_workspace')` as admin, then run
   `CheckDBStruct('/var/www/resourcespace/plugins/hmcc_workspace/dbstruct', true)`
   and `hmcc_apply_schema_constraints()` (included by
   `scripts/dev_sync.sh` for the demo; production can run the equivalent PHP
   snippet as admin). Verify all 14 `hmcc_*` tables and ten action labels.
4. **Top-nav link:** append `deploy/config.snippet.php` to the running
   instance's `include/config.php` (config only; never edit ResourceSpace core
   files). It adds `$custom_top_nav[0]` titled `FILM Workspace` linking to
   `/plugins/hmcc_workspace/pages/index.php`.
5. **Setup admin page:** open the plugin setup page (or `review.setup.run` as
   lead) to create/link the `Library`, `_Review`, and `_Quarantine`
   collections under the configured workspace and validate field IDs:
   - `hmcc_person_field` (default 29; verify in production)
   - `hmcc_action_field` (new Dynamic Keywords List actions field; seeded
     taxonomy rows get node refs on first approval)
   - `hmcc_view_title_field` (default 8), `hmcc_filename_field` (default 51)
   - `hmcc_quarantine_retention_days` (default 30)
6. **Groups and permissions:** configure ResourceSpace groups (recommended
   names in spec §4.1) and the plugin capabilities exposed on the group
   permissions page (`admin_group_permissions` hook):
   - FILM Leads / Admins: `hmcc_manage_events`, `hmcc_review`,
     `hmcc_people_manage`, `hmcc_action_review`, `hmcc_job_admin`.
   - FILM Reviewers: `hmcc_review` (batch assignment limits scope to their
     own batches).
   - Library Viewers and ministry roles: normal ResourceSpace collection/ACL
     rights only, no plugin capabilities.
   ResourceSpace admin (`a`) implicitly holds every plugin capability.
7. **Upgrade:** back up DB/originals first, sync the new plugin directory,
   re-run `CheckDBStruct()` + `hmcc_apply_schema_constraints()` (idempotent),
   rebuild the worker image, then restart `hmcc-worker`. ResourceSpace minor
   upgrades leave plugin tables intact; never delete plugin files/tables.
8. **Rollback:** disable the plugin and stop the worker; existing library
   resources and collections remain native ResourceSpace data. Restore a DB
   dump only if a schema/data defect requires it; see the runbook.

## Worker deployment (`hmcc-worker`)

The worker is an internal Python container that polls `hmcc_job` for
`analyze_item`, `group_duplicates`, `detect_faces_item`, `cluster_faces`, and
`suggest_actions`. It writes only `hmcc_*` tables; it never writes
ResourceSpace fields, nodes, collections, or files. Previews are read from
the local filestore read-only; originals are read from Wasabi with read-only
S3 credentials.

**Worker placement / preview-access gate — PENDING — staging validation
required (not executed locally):** the locked main app droplet holds previews
on its single-attach DO block volume, while the separate 4 vCPU / 32 GB
Ollama worker droplet cannot mount that volume. Current worker code expects
previews at local `HMCC_FILESTORE_PATH` (and has no remote preview fetch); a
worker on the separate droplet therefore cannot read previews locally. Before
production, choose/approve/implement/validate the path per
[`STORAGE_GATE.md`](STORAGE_GATE.md) Step E (for example: co-locate
`hmcc-worker` on the main app droplet while Ollama remains on the separate
private droplet with contention benchmark; split analysis/action worker
roles with an adapted preview path; add authenticated private HTTP preview
fetch; or an approved object-preview cache). W2/W3/W4 remote preview paths
require code adaptation outside Task 15 and remain gate blockers/PENDING
until implemented/reviewed/validated. Staging must mirror the locked
two-droplet topology (separate worker droplet with no app block-volume
mount); a co-located staging shortcut does not pass Step E.

```bash
# On the production host, from the repository root (e.g. /srv/hmcc):
cd /srv/hmcc
cp deploy/.env.example deploy/.env
chmod 600 deploy/.env
# edit deploy/.env with real DB, filestore, read-only Wasabi, Ollama values
# deploy/.env is a secret file: owner-readable only (mode 600), never committed
docker compose -f deploy/docker-compose.worker.yml config   # validates config
docker compose -f deploy/docker-compose.worker.yml build hmcc-worker
docker compose -f deploy/docker-compose.worker.yml up -d hmcc-worker
docker compose -f deploy/docker-compose.worker.yml logs -f hmcc-worker
```

Key compose properties:

- **No published ports.** `hmcc-worker` exposes no HTTP endpoint and is only
  attached to the private `rs-internal` (existing ResourceSpace DB/sidecar
  network) and `ollama-internal` networks.
- **Read-only inputs + scratch volume.** Filestore is a read-only bind mount
  (`:ro`) where the approved Step E placement gives the worker local preview
  access; worker root filesystem is read-only with a small `/tmp` tmpfs. A
  writable named volume `worker_scratch` is mounted at `/scratch` with
  `TMPDIR=/scratch` for streamed originals and temporary video frames — size it
  for the largest original/video plus working frames (for example 50–100 GB on
  the app host, monitored; do not use a tiny tmpfs). Optional
  `HMCC_MAX_ORIGINAL_BYTES` caps original download/copy size (0 = unlimited).
  S3 credentials must be read-only Wasabi keys for the originals bucket. The
  compose file's local filestore bind mount does not make the app droplet's
  single-attach block volume available on a separate worker droplet; see the
  placement gate above. The local MinIO harness co-locates the worker with the app
  filestore read-only as a W1-like prototype only and does not satisfy Step E.
- **Worker env only.** The Python worker reads `HMCC_*` environment variables
  defined in this compose overlay (DB/filestore/S3 including `HMCC_S3_REGION`
  default `us-east-1` and `HMCC_S3_ADDRESSING_STYLE` default `path` —
  `path`/`virtual`/`auto`; `HMCC_S3_PREFIX` defaults empty to match the
  `s3_storage` plugin filestore-relative scrambled key layout, set only if the
  bucket actually uses a prefix, CLI `HMCC_CLIP_*`,
  `HMCC_FACES_*`, `HMCC_OLLAMA_*`, `HMCC_ACTION_*`, `HMCC_DUP_*`/QC/face
  thresholds, `HMCC_WORKER_POLL_SECONDS`, `HMCC_RETRY_BACKOFF_SECONDS`,
  `HMCC_JOB_STALE_SECONDS` default 1800, `HMCC_JOB_TIMEOUT_S` default 900,
  `HMCC_MAX_ORIGINAL_BYTES`), not plugin DB config; recreate the worker after
  changing `deploy/.env`. Stale running jobs are reclaimed/failed after
  `HMCC_JOB_STALE_SECONDS`, jobs exceeding the per-job timeout fail and retry,
  and reruns requested while a dedupe job is running are coalesced into a fresh
  requeue when it finishes.
- **Limits/logging.** CPU/memory limits, `cap_drop: ALL`, and JSON log
  rotation are configured in the compose file; tune via `.env`.
- **Optional local Ollama:** the `ollama` service is behind the
  `local-ollama` profile; it has no published ports. Start it only for
  single-host dev/pilot with
  `docker compose -f deploy/docker-compose.worker.yml --profile local-ollama up -d`.
  In the locked production architecture Ollama runs on the separate internal
  4 vCPU / 32 GB CPU droplet; point `HMCC_OLLAMA_URL` at its private address
  and list that host in `HMCC_OLLAMA_ALLOWED_HOSTS`. Only local/private
  endpoints are accepted by the worker's privacy gate for Ollama, CLIP and
  faces (ambiguous numeric hosts rejected, all resolved IPs must be
  local/private/allowlisted, env proxies disabled, redirects rejected, TLS
  verified). Residual DNS rebinding/TOCTOU (validation resolution vs connect
  resolution) is documented in `docs/operations-runbook.md` Section 16 and
  `STORAGE_GATE.md`; keep service names on private networks and do not use
  untrusted DNS. The optional Ollama image defaults to `latest`; pin a tested
  tag/digest for a production pilot.

## Local Ollama model configuration

- Pull/load the chosen vision model only on the local Ollama host
  (`docker exec hmcc-ollama ollama pull <model>` for the optional single-host
  profile, or on the separate worker host). Set `HMCC_ACTION_MODEL` to that
  model name in `deploy/.env`.
- `HMCC_ACTION_PROMPT_VERSION` only supports `v1`; any other value fails
  `suggest_actions` jobs closed with a configuration error. Prompt JSON
  template/schema lives in the worker (`hmcc_worker/actions.py` /
  `action_labels.py`); the model must return strict JSON matching the ten fixed
  labels (`smiling`, `praying`, `laughing`, `communion`, `running`,
  `preaching`, `baptism`, `worship`, `talking`, `chatting`). Invalid output is
  discarded; suggestions remain `pending` until a human approves or rejects
  them. Changing prompt version requires a code release; changing model is an
  env change (`HMCC_ACTION_MODEL`) and worker recreate.
- Never configure an external AI URL or API key; `HMCC_OLLAMA_ALLOWED_HOSTS`
  must contain only local/private hostnames.

## S3 / Wasabi originals setup and validation gate (Task 15)

Gate status: **PENDING — staging validation required (not executed locally).**
The full production checklist, staging commands, evidence templates, sign-off
criteria, fallback decision tree and local-only verification log are in
[`STORAGE_GATE.md`](STORAGE_GATE.md); the pure-PHP SigV4 validator is
[`scripts/validate_object_storage.php`](scripts/validate_object_storage.php).

Before pointing production at the final 12 TB originals bucket:

1. Create a private Wasabi Singapore bucket for originals and separate
   least-privilege keys: an app key for ResourceSpace (originals bucket/prefix)
   and a **read-only** worker key (List/Get only, no write/delete). Store all
   secrets in mode-600 files outside git; evidence records key IDs only.
2. Validate/adapt the ResourceSpace 11 S3 originals path on production-like
   staging (community `s3_storage` plugin adapted for RS 11 or equivalent
   `s3fs` route, without modifying core or official plugins) and keep
   previews/renditions on the local DO block volume. A Committed plugin patch
   and local MinIO staging-prep harness live in [`staging/`](staging/README.md)
   (RS 11 hooks/`ps_query`, path-style MinIO config, plugin-local pure-PHP
   SigV4 client; source commit recorded); real Wasabi staging validation rows
   remain PENDING.
3. Run the full [`STORAGE_GATE.md`](STORAGE_GATE.md) gate: validator app-key
   write mode and worker read-only mode (`--read-only`, incl. PUT/DELETE 403
   probes), upload JPG/HEIC/RAW/MP4 with Wasabi originals + local previews,
   byte-identical download SHA-256, worker `S3Storage.open_original` +
   media analysis, disposable quarantine delete cleanup, Wasabi→B2 backup and
   B2→fresh MinIO/separate bucket restore, 11 TB sizing/latency, Cloudflare
   large-upload path, and security/privacy/licensing/PDPO sign-off.
4. Record bucket, region/endpoint, prefixes, key IDs (not secrets), plugin
   patch/version, measured results and witnesses in the gate evidence template.
   **Do not migrate the full 11 TB library before the gate passes.** If it
   fails, STOP and record an approved fallback decision (dedicated-server
   benchmark or revised storage per `docs/production-architecture-cost.md`) —
   never silently switch architecture.

## Scheduled jobs (cron)

`scripts/hmcc_cron.php` runs inside the ResourceSpace container with the
plugin installed at `/var/www/resourcespace/plugins/hmcc_workspace`. It uses
the ResourceSpace admin context (`HMCC_CRON_USER`, default first admin-group
user by ref, else user ref `1`) and runs
`Hmcc\Review\Quarantine::purgeExpired()`. The script is CLI-only
(`PHP_SAPI === 'cli'` guard).

Recommended host crontab (daily quarantine purge; safe to run more often):

```cron
# Daily 03:15 HKT: HMCC quarantine purge (idempotent, audited)
15 3 * * * cd /srv/hmcc && docker cp scripts/hmcc_cron.php resourcespace11:/opt/hmcc/hmcc_cron.php && docker exec -w /var/www/resourcespace resourcespace11 php /opt/hmcc/hmcc_cron.php >> /var/log/hmcc_cron.log 2>&1
```

Place a copy of `scripts/hmcc_cron.php` in a path visible inside the container
(for example bind-mount it to `/opt/hmcc/hmcc_cron.php`), or use the tested
`docker cp` command in the crontab. Avoid overlapping runs.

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
30 2 * * 0 cd /srv/hmcc && docker cp scripts/sync_face_observations.php resourcespace11:/opt/hmcc/sync_face_observations.php && docker exec -w /var/www/resourcespace resourcespace11 php /opt/hmcc/sync_face_observations.php >> /var/log/hmcc_people_sync.log 2>&1
```

## Backups and restore

Use `scripts/backup.sh` nightly on the host and `scripts/restore_smoke.sh`
quarterly (and after any backup configuration change). See the runbook for
full schedule and secrets handling. The storage gate checklist and evidence
template for Wasabi→B2 backup and restore into fresh MinIO/separate test
bucket are in [`STORAGE_GATE.md`](STORAGE_GATE.md) Step G (status PENDING —
staging validation required).

```bash
# The backup env file must exist, be readable by the cron/root user and be
# mode 600 (for example install -m 600 /dev/null /etc/hmcc/backup.env).
# Nightly (environment loaded from a root-only env file):
set -a; . /etc/hmcc/backup.env; set +a
/srv/hmcc/scripts/backup.sh

# Quarterly restore smoke into a temporary database (auto-drops on exit):
set -a; . /etc/hmcc/backup.env; set +a
EXPECTED_RESOURCE_COUNT=334 /srv/hmcc/scripts/restore_smoke.sh /var/backups/hmcc/db/hmcc-db-<timestamp>.sql.gz.age
```

- Database dumps use `mysqldump --single-transaction --routines --events --triggers`,
  are gzipped and encrypted with `age` using `AGE_RECIPIENT` (or
  `AGE_KEY_FILE`), stored locally and uploaded to B2 with `rclone copy`.
- Originals are copied from the Wasabi remote to B2 with
  `rclone copy --checksum` (append/update only, **no deletes**). Deletions in
  B2 must be a deliberate lifecycle/retention action, not part of the nightly
  job.
- Restore drills always restore into a fresh temporary database named
  `hmcc_restore_smoke_*` and never touch the production database. The script
  preflight-rejects multi-database/privilege/file-write statements, creates a
  random temporary MySQL user granted privileges only on that temp database,
  imports with `mysql --one-database`, verifies as that restricted user, and
  always drops the temporary user and database in a trap. Because dumps
  include routines/events/triggers/views, the script normalizes `DEFINER=...`
  clauses after preflight with a quote/comment-aware `awk` stream filter so
  the restricted temp user creates those objects under its own definer
  without SUPER/global privileges; string data is not modified. Keep
  `scripts/strip_definers.awk` beside `scripts/restore_smoke.sh`. See the
  runbook for the binary-log server-setting boundary.

## Monitoring, logs and secrets rotation

- **Logs:** `docker compose -f deploy/docker-compose.worker.yml logs -f hmcc-worker`
  (JSON log rotation is configured); cron logs at `/var/log/hmcc_cron.log` and
  `/var/log/hmcc_people_sync.log`; ResourceSpace Apache/PHP error logs for API
  failures.
- **Jobs/status UI:** leads with `hmcc_job_admin` open the module's `Jobs`
  page (`#jobs`) to see queued/running/succeeded/failed/cancelled counts,
  attempts, last errors, results and explicit retry for failed/cancelled
  jobs. Failed jobs are never auto-deleted; automatic backoff is
  `1m, 5m, 30m` by default.
- **Health checks:** ping the public ResourceSpace URL, check `GET
  /plugins/hmcc_workspace/pages/index.php` login redirect, watch worker
  container restart count, check queue age/counts and B2/Wasabi backup sizes.
- **Secrets:** store in root-only `/etc/hmcc/*.env` and `deploy/.env`
  (`chmod 600`), never in git or compose files. Rotate Wasabi read-only worker
  keys by issuing a new key, updating `.env`, recreating `hmcc-worker`, then
  revoking the old key. Rotate DB password in MariaDB + ResourceSpace config +
  `.env` during maintenance. Rotate B2/Wasabi rclone remotes and age
  recipients per runbook; keep the old age identity until backups encrypted
  with it have expired.

## Quarantine, purge and licensing responsibilities

- Rejected items remain in hidden `_Quarantine` until the event's quarantine
  deadline/retention (`hmcc_quarantine_retention_days`, default 30 days).
  Reopen is lead-only and allowed only before that deadline; purge runs only
  from cron after the deadline, deletes only human-rejected resources, and
  audits each purge. Reopened/cancelled events are never purged.
- InsightFace `buffalo_l` licensing gate: face features must not be
  enabled in production until Montala support/hosting coverage or a
  commercial InsightFace license is confirmed.
- Action tagging uses local Ollama only; no external AI provider or API keys.

## End-to-end verification in the repo

`./scripts/check_all.sh` runs the PHP suite, worker pytest, frontend
tests/typecheck/build, and the end-to-end acceptance smoke against the running
demo stack (with disposable fixtures and full cleanup). `scripts/e2e_smoke.sh`
can be run alone; it never deletes pre-existing/orphan rows and restores the
demo baseline after success or failure.
