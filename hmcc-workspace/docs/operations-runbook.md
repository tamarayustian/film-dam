# HMCC FILM ResourceSpace one-stop DAM — Operations Runbook

Status: production operations guide for the HMCC FILM ResourceSpace 11
one-stop DAM. English-only. It covers deployment, scheduled jobs, backups and
restore drills, monitoring, secrets rotation, local Ollama model
configuration, quarantine/purge policy, incident recovery, upgrades/rollback
and troubleshooting.

## 1. Architecture (locked 2026-12-19)

| Component | Production choice | Responsibility |
| --- | --- | --- |
| Main droplet | DigitalOcean Droplet, Singapore, 8 vCPU / 32 GB | ResourceSpace 11.x (Apache/PHP), MariaDB, `clip`, `faces`, reverse proxy; holds previews on the single-attach block volume. `hmcc-worker` placement/preview access is a required PENDING Step E gate decision (see `deploy/STORAGE_GATE.md`) |
| Preview/cache disk | DigitalOcean Block Storage, 1.5 TB attached to main droplet (single-attach) | ResourceSpace previews/renditions, temporary files (regenerable, **not** offsite-backed up); cannot be mounted by the separate worker droplet |
| Originals | Wasabi Hot Cloud Storage, Singapore, ~12 TB, private bucket, S3-compatible | All library original captures; accessed read-only by worker via separate read-only key |
| Offsite backup | Backblaze B2, ~12 TB | Nightly encrypted MariaDB dumps + append-only checksum copy of originals |
| Local action AI | Separate DigitalOcean CPU worker, 4 vCPU / 32 GB, local Ollama only | Action-tag suggestions (pending human approval) and possibly worker action processing; **cannot mount the app droplet's single-attach block preview volume** — worker placement/preview-access path is a required PENDING Step E gate decision (see `deploy/STORAGE_GATE.md`) |
| Edge / DNS / WAF | Cloudflare Free | DNS, proxy/WAF/CDN, TLS via origin/Let's Encrypt; direct or chunked upload path for large RAW/video because proxy request limit is ~100 MB |

Privacy and AI boundary: **no external AI provider, no previews/frames sent
outside church-controlled infrastructure.** CLIP, face detection/clustering,
blur/QC analysis and action tagging run locally. External user accounts,
ResourceSpace groups and native ACLs remain the only identity system.

Data stays in ResourceSpace MariaDB (`hmcc_*` tables) and normal ResourceSpace
tables/collections; the plugin stores no media files itself. The worker
(`hmcc-worker`) polls `hmcc_job` and writes only `hmcc_*` tables; it never
writes ResourceSpace fields, nodes, collections, or files.

## 2. Production gates (do not launch before sign-off)

1. **S3/Wasabi originals gate (Task 15) — status PENDING — staging validation
   required (not executed locally):** ResourceSpace has no native S3
   driver. Validate the chosen S3-backed originals path on production-like
   staging with a private Wasabi Singapore bucket, previews on the local
   block volume, read-only worker credentials, upload/download/read-back and
   disposable delete tests before migrating the 11 TB library. This includes the
   **worker placement/preview-access decision** (main app droplet previews are
   on a single-attach block volume the separate 4 vCPU / 32 GB Ollama worker
   droplet cannot mount; current `hmcc-worker` assumes local preview filestore
   and has no remote preview fetch). Staging must mirror the two-droplet
   topology; resolve/approve/implement/validate the Step E path before
   sign-off. Use the full checklist, commands, evidence template and fallback
   decision tree in [`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md) and
   the validator `deploy/scripts/validate_object_storage.php`; record evidence
   in the committed `deploy/STORAGE_GATE.md` evidence template (§15) with
   attached artifacts (not only ignored local reports). If the gate fails,
   STOP and record an approved fallback decision (dedicated-server benchmark
   or revised storage) — never silently switch architecture.
2. **Face model licensing gate:** InsightFace `buffalo_l` used by the existing
   `faces` plugin is non-commercial unless covered by a Montala
   support/hosting contract or a commercial InsightFace license. Face
   features must remain disabled in production until this is confirmed.
3. **Cloudflare upload path:** validate large RAW/video uploads through a
   direct (`DNS only`) upload hostname or chunked/resumable path; keep the
   main app behind Cloudflare.
4. **PDPO/cross-border review:** Wasabi Singapore originals and Backblaze B2
   (US/EU) backup must be confirmed against church data-residency policy;
   personal data (faces/actions) remains access-controlled by ResourceSpace
   permissions and excluded from public shares unless explicitly chosen.
5. **Pilot calibration:** validate thresholds and local Ollama model choice
   on the 334-file baseline and one real event before broad rollout.
6. **Worker placement/preview-access gate (PENDING — staging validation
   required, not executed locally):** the locked separate 4 vCPU / 32 GB
   Ollama worker droplet cannot mount the main droplet's single-attach block
   preview volume, while current `hmcc-worker` reads previews from local
   `HMCC_FILESTORE_PATH` and has no remote preview fetch. Staging must
   mirror the two-droplet topology and resolve/approve/implement/validate a
   path in `deploy/STORAGE_GATE.md` Step E (W1 co-located worker on main
   app droplet with remote Ollama; W2 split roles; W3 authenticated private
   HTTP preview fetch; or W4 approved object preview cache) before sign-off.
   W2/W3/W4 code adaptations outside Task 15 remain gate blockers/PENDING;
   never silently change the locked architecture.

## 3. Initial deployment

### 3.1 Base ResourceSpace stack

1. Provision the main droplet and attach the 1.5 TB block volume mounted at
   `/srv/resourcespace` (preview/filestore paths owned by the web user).
2. Deploy ResourceSpace 11.x, MariaDB 10.11 (or supported equivalent), official
   `clip` and `faces` plugins, and harden the host (firewall only 80/443 and
   SSH from maintainers, unattended security updates, log rotation).
3. Configure a private Compose network named `rs-internal` (override with
   `HMCC_RS_NETWORK`). DB, app, `clip`, `faces`, and the worker join it; only
   the reverse proxy publishes ports.
4. Configure SMTP, TLS, backups, monitoring and ResourceSpace site settings.
5. If the official `faces` plugin is enabled, verify its service endpoint is
   local (`http://faces:8001`); never configure an external AI endpoint.

### 3.2 Plugin installation and upgrade

1. Copy `plugin/hmcc_workspace` to
   `/var/www/resourcespace/plugins/hmcc_workspace` with ownership matching
   Apache/PHP. Built SPA assets are committed under `gfx/frontend/`.
2. Activate the plugin as ResourceSpace admin (plugin admin page or
   `activate_plugin('hmcc_workspace')`).
3. Install schema idempotently:
   `CheckDBStruct('/var/www/resourcespace/plugins/hmcc_workspace/dbstruct', true)`
   followed by `hmcc_apply_schema_constraints()` from
   `include/Schema.php`. Verify the 14 `hmcc_*` tables, constraints and ten
   action-label seed rows.
4. Add the top-nav snippet `deploy/config.snippet.php` to the running
   instance's `include/config.php` (config only; never modify ResourceSpace
   core files). It adds `$custom_top_nav[0]` title `FILM Workspace` linking to
   `/plugins/hmcc_workspace/pages/index.php`.
5. In the plugin setup admin page (`review.setup.run` as a lead/admin), create
   or link the `Library`, `_Review`, and `_Quarantine` collections under the
   configured workspace and validate field IDs:
   - `hmcc_person_field` = 29 (verify production field; personal data)
   - `hmcc_action_field` = new Actions Dynamic Keywords List field
   - `hmcc_library_workspace_id`, `hmcc_staging_collection_id`,
     `hmcc_quarantine_collection_id`, `hmcc_library_collection_id`
   - `hmcc_view_title_field` = 8, `hmcc_filename_field` = 51
   - `hmcc_quarantine_retention_days` = 30 (review with FILM team)
6. Configure groups and plugin capabilities (group permissions page):
   - FILM Leads / Admins: `hmcc_manage_events`, `hmcc_review`,
     `hmcc_people_manage`, `hmcc_action_review`, `hmcc_job_admin`. ResourceSpace
     admin (`a`) implicitly holds all capabilities.
   - FILM Reviewers: `hmcc_review` plus collection/resource edit rights for
     staging uploads; batch assignment limits decisions to their batches.
   - Library Viewers / ministry roles: normal collection/workspace ACLs only;
     no plugin capabilities.
7. Verify login through the ResourceSpace URL, `FILM Workspace` nav link,
   modern shell `#library`, `#review`, `#people`, `#actions`, and `#jobs`
   (only shown with `hmcc_job_admin`).

### 3.3 Worker deployment

**Worker placement / preview-access gate — PENDING — staging validation required:**
Current `hmcc-worker` reads previews from local `HMCC_FILESTORE_PATH` and has no
remote preview fetch. The locked main app droplet holds previews on its
single-attach DO block volume; the separate 4 vCPU / 32 GB Ollama worker
droplet cannot mount it. Before production, choose/approve/implement/validate
the path per `deploy/STORAGE_GATE.md` Step E (W1 co-located worker on main app
droplet with remote private Ollama; W2 split roles; W3 authenticated private
HTTP preview fetch; or W4 approved object preview cache). W2/W3/W4 require
worker/plugin code adaptation outside Task 15 and remain gate blockers/PENDING
until implemented/reviewed/validated. Staging must include the separate worker
droplet with no app block-volume mount; a co-located staging shortcut does not
pass Step E. The compose commands below only give the worker local filestore
access on a host that actually has that mount (e.g. an approved W1 co-located
worker on the app droplet).

```bash
cd /srv/hmcc
cp deploy/.env.example deploy/.env
chmod 600 deploy/.env
# fill DB/filestore/read-only Wasabi read-only creds/Ollama values
docker compose -f deploy/docker-compose.worker.yml config
docker compose -f deploy/docker-compose.worker.yml build hmcc-worker
docker compose -f deploy/docker-compose.worker.yml up -d hmcc-worker
```

`deploy/docker-compose.worker.yml` properties:

- no published ports; worker joins the existing private ResourceSpace network
  (`HMCC_RS_NETWORK`) and the private Ollama network
  (`HMCC_OLLAMA_NETWORK`);
- filestore bind-mounted read-only where local preview access exists (see
  placement gate above); worker container root filesystem is read-only;
- writable named scratch volume `worker_scratch` mounted at `/scratch` with
  `TMPDIR=/scratch` (not a small tmpfs) for streaming/copying originals and
  temporary video frames. Size the Docker volume for at least the largest
  original/video plus extracted frames and concurrent working files (for
  example 50–100 GB on the app host, monitored for free space), and set
  optional `HMCC_MAX_ORIGINAL_BYTES` as an additional size guard. A small
  64 MB `/tmp` tmpfs remains for minor tool temp usage;
- CPU/memory limits, `cap_drop: ALL`, `no-new-privileges`, JSON log rotation;
- S3 originals credentials must be Wasabi **read-only** (get/list only);
- optional single-host `ollama` service is enabled only with `--profile
  local-ollama` and also publishes no ports. Locked production keeps Ollama
  on the separate internal CPU worker droplet; point `HMCC_OLLAMA_URL` and
  `HMCC_OLLAMA_ALLOWED_HOSTS` at that private endpoint.

Worker log check: `docker compose -f deploy/docker-compose.worker.yml logs -f hmcc-worker`.
On startup it logs `hmcc worker <id> started (types=[...])`; idle polling
defaults to 2 seconds.

## 4. Configuration reference

Two separate configuration surfaces exist; changing one does not configure the
other:

### 4.1 Worker environment (`deploy/.env` -> `hmcc-worker` container)

The Python worker reads **only environment variables**, never plugin DB
config. Recreate the worker container after changing any of them. The complete
list with defaults and comments is in `deploy/.env.example`:

- Database/filestore/S3: `HMCC_DB_*`, `HMCC_FILESTORE_PATH`,
  `HMCC_FILESTORE_SCRAMBLE_KEY`, `HMCC_FILESTORE_EVENSPREAD`, `HMCC_S3_ENDPOINT`,
  `HMCC_S3_REGION` (default `us-east-1`), `HMCC_S3_ADDRESSING_STYLE` (`path`
  default; `path`/`virtual`/`auto`), `HMCC_S3_BUCKET`,
  `HMCC_S3_ACCESS_KEY`, `HMCC_S3_SECRET_KEY`, `HMCC_S3_PREFIX` (default empty;
  matches the community `s3_storage` plugin's filestore-relative scrambled
  folder + original filename key; set only if the bucket layout uses a prefix),
  `HMCC_MAX_ORIGINAL_BYTES` (0 = unlimited). The worker's `S3Storage` includes
  the scrambled folder path in `_original_key()` and passes region/addressing
  style to the boto3 SigV4 client; local MinIO dry-run coverage is in
  `deploy/staging/README.md` (real Wasabi staging remains PENDING).
- Worker loop/queue: `HMCC_WORKER_ID`, `HMCC_WORKER_POLL_SECONDS` (2),
  `HMCC_RETRY_BACKOFF_SECONDS` (`60,300,1800`), `HMCC_JOB_STALE_SECONDS`
  (1800; running jobs older than this are reclaimed/failed), `HMCC_JOB_TIMEOUT_S`
  (900; per-job wall-clock timeout, <=0 disables), `HMCC_WORKER_SCRATCH_VOLUME`,
  and `TMPDIR=/scratch` in compose.
- Local sidecars/services: `HMCC_CLIP_URL` (`http://clip:8000`),
  `HMCC_CLIP_TIMEOUT_S` (30), `HMCC_CLIP_ALLOWED_HOSTS`,
  `HMCC_FACES_URL` (`http://faces:8001`), `HMCC_FACES_TIMEOUT_S` (30),
  `HMCC_FACES_ALLOWED_HOSTS`, `HMCC_OLLAMA_URL` (`http://ollama:11434`),
  `HMCC_OLLAMA_ALLOWED_HOSTS`, `HMCC_ACTION_MODEL`, `HMCC_ACTION_PROMPT_VERSION`
  (`v1` only), `HMCC_ACTION_MAX_FRAMES` (12), `HMCC_ACTION_TIMEOUT_S` (120).
  All three service URLs pass the same fail-closed local/private endpoint gate.
- Worker-only advisory thresholds: `HMCC_MIN_PREVIEW_PX`, `HMCC_PREVIEW_MAX_PX`,
  `HMCC_BLUR_PERCENTILE`, `HMCC_BLUR_ABS_THRESHOLD`,
  `HMCC_EXPOSURE_CLIP_FRACTION`, `HMCC_EXPOSURE_BRIGHT_MEAN`,
  `HMCC_EXPOSURE_DARK_MEAN`, `HMCC_DUP_*`, `HMCC_FACE_*`,
  `HMCC_MIN_FACE_*`, `HMCC_VIDEO_*` (see `deploy/.env.example`).

### 4.2 Plugin config (DB-stored plugin config / setup page)

Consumed only by PHP/plugin code: field and collection IDs
(`hmcc_person_field`, `hmcc_action_field`, workspace/collection IDs,
`hmcc_view_title_field`, `hmcc_filename_field`), `hmcc_quarantine_retention_days`
(30), `hmcc_action_backfill_limit` (50 max), and `hmcc_job_stale_seconds`
(1800) used by the admin Jobs page to decide when a running job is stale for
explicit retry. Legacy defaults in `config/config.php` such as
`hmcc_dup_*`, `hmcc_min_preview_px`, `hmcc_face_*`, `hmcc_action_model`,
`hmcc_action_endpoint` or `hmcc_action_prompt_version` are **not read by the
Python worker** and do not configure duplicate/QC/face thresholds, Ollama URL,
model or prompt version; set the corresponding `HMCC_*` environment variables
in `deploy/.env` instead. The worker fixes provider to local `ollama` and only
implements prompt version `v1`.

- Thresholds are pilot-calibrated defaults, not accuracy guarantees. Change
  them with a recorded reason and re-run duplicate/face/action checks.

## 5. Scheduled jobs and cron

Two host-level cron scripts run inside the ResourceSpace container with an
admin context; the worker itself runs continuously via Docker Compose.

### 5.1 Quarantine purge — `scripts/hmcc_cron.php`

Daily purge of expired human-rejected quarantine items. It is idempotent and
audited. Recommended crontab (03:15 HKT daily; avoid overlapping runs):

```cron
15 3 * * * cd /srv/hmcc && docker cp scripts/hmcc_cron.php resourcespace11:/opt/hmcc/hmcc_cron.php && docker exec -w /var/www/resourcespace resourcespace11 php /opt/hmcc/hmcc_cron.php >> /var/log/hmcc_cron.log 2>&1
```

Use `HMCC_CRON_USER` (default first admin-group user or 1) if the container
env does not already set it. Expected log:
`hmcc_cron: <time> quarantine_purged=<n>`. A missing `_Quarantine`
configuration prints a message and exits 0; unexpected errors exit non-zero.
Finalization/reopen remain synchronous lead actions and enqueue enrichment
jobs for the worker.

### 5.2 Face observation backfill — `scripts/sync_face_observations.php`

Matches official `resource_face` rows to `hmcc_face_observation` and enqueues
one deduped `cluster_faces` job. Idempotent; skips inactive/rejected/
quarantined resources; never overwrites or deletes observations. Run once
after deployment/face detection, then optional weekly (Sunday 02:30 HKT):

```cron
30 2 * * 0 cd /srv/hmcc && docker cp scripts/sync_face_observations.php resourcespace11:/opt/hmcc/sync_face_observations.php && docker exec -w /var/www/resourcespace resourcespace11 php /opt/hmcc/sync_face_observations.php >> /var/log/hmcc_people_sync.log 2>&1
```

Options: `--dry-run`, `--no-enqueue`, `--limit=N`. `HMCC_SYNC_USER` selects
the admin actor.

### 5.3 Worker loop and job retry behavior

- Worker claims queued jobs transactionally (`FOR UPDATE SKIP LOCKED`) in
  priority/id order, increments attempts, applies retry backoff from
  `HMCC_RETRY_BACKOFF_SECONDS` (`60, 300, 1800` seconds by default) until
  `max_attempts` (default 3), then marks `failed` with `last_error`.
- Each job handler runs under a per-job timeout (`HMCC_JOB_TIMEOUT_S`, default
  900 s) via `SIGALRM`; on timeout the active transaction is rolled back by the
  handler error path, the job is marked failed with the timeout error, and
  normal retry/backoff rules apply. A job that runs longer than the timeout
  cannot hold its `running` lock indefinitely.
- Crashed/restarted worker jobs are reclaimed: a `running` job whose `locked_at`
  is older than `HMCC_JOB_STALE_SECONDS` (default 1800 s) is eligible for the
  next claim (incrementing attempts), and a stale job that already exhausted
  `max_attempts` is marked `failed` with `last_error='stale_timeout'` (or
  requeued fresh if a rerun was requested while running) instead of looping.
  Keep `HMCC_JOB_STALE_SECONDS` greater than `HMCC_JOB_TIMEOUT_S`.
- Rerun coalescing: a duplicate trigger while a job with the same dedupe key is
  already `running` updates payload/priority and sets `rerun_requested=1`
  while preserving the running lock/attempts. When the in-flight attempt
  finishes (success/failure/cancel or exhausted retries), the job is requeued
  fresh (`attempts=0`, available immediately, flag cleared) so the new trigger
  is not lost. Terminal jobs requeue clean with `rerun_requested=0`.
- Failed jobs are not deleted. Leads with `hmcc_job_admin` review failures in
  `#jobs` and explicitly retry failed/cancelled jobs **and stale running jobs**
  (a running job is stale when `locked_at` is older than plugin config
  `hmcc_job_stale_seconds`; retry resets attempts/queue state/locks/result/error
  and `rerun_requested`, writes `job.retry` audit with before/after). Fresh
  queued/running/succeeded jobs are not retryable (`409 invalid_state`).
- Enrichment failures (duplicate, face, action) never block review or
  finalization; required item analysis (`analysis_state=ready`) does block
  finalization for kept items until ready or manually resolved per spec.

## 6. Backups and restore

### 6.1 What is backed up

- **Every night:** consistent MariaDB dump of the ResourceSpace database
  including all `hmcc_*` tables, routines, events and triggers, gzipped and
  encrypted with `age`, copied to local backup dir and uploaded to Backblaze
  B2.
- **Every run:** originals copied from Wasabi Singapore to B2 using
  `rclone copy --checksum` (append/update only, **no deletes**).
- **Not backed up offsite:** previews/renditions (regenerable on the 1.5 TB
  block volume), transient worker temp files. Plugin code/config lives in Git
  plus `include/config.php` / `deploy/.env` documented and stored in the
  maintainers' secure config store.

### 6.2 Host setup

1. Install `rclone`, `age` / `age-keygen`, `gzip`, and `mysqldump` (or run
   restore checks through the DB container client). Create root-only
   `/etc/hmcc/backup.env` (`chmod 600`) from `deploy/.env.example` values:
   `DB_*`, `AGE_RECIPIENT` (or `AGE_KEY_FILE`/`AGE_RECIPIENTS_FILE`),
   `B2_REMOTE`/`B2_BUCKET`, `WASABI_REMOTE`/`WASABI_BUCKET`,
   `RCLONE_CONFIG`, `BACKUP_DIR=/var/backups/hmcc`.
2. Configure rclone remotes (root-only config, e.g. `/etc/hmcc/rclone.conf`):
   Wasabi read credentials for originals and a B2 application key with write
   access limited to the backup bucket.
3. Store the age identity (`AGE_KEY_FILE`) offline/secure and separately from
   the encrypted backups; keep the public recipient in `AGE_RECIPIENT` for the
   nightly job.
4. Test: `/srv/hmcc/scripts/backup.sh --dry-run` (prints planned commands,
   requires tools/env, no network/secrets printed), then run a real backup
   during setup and verify B2 object listing/size.
5. Add crontab (example 03:30 HKT nightly, after DB purge time; adjust to
   avoid peak hours and monitor duration). Ensure `/etc/hmcc/backup.env`
   exists and is mode 600 owned by root/the deploy user before installing the
   entry:

```cron
30 3 * * * set -a; . /etc/hmcc/backup.env; set +a; /srv/hmcc/scripts/backup.sh >> /var/log/hmcc_backup.log 2>&1
```

(`set -a` exports every variable sourced from the bash-compatible env file;
comments in the file are ignored and no `cut`/`export` command substitution is
used. If the env file is unreadable, the shell exits non-zero; check the log
and cron mail/alerting.)

6. Ensure DB user has privileges for `mysqldump --single-transaction
   --routines --events --triggers` (SELECT, SHOW VIEW, TRIGGER, EVENT; use a
   dedicated backup user if preferred).
7. Log sizes and exit codes. A non-zero exit triggers backup alerting.

### 6.3 Restore procedure and quarterly drill

`scripts/restore_smoke.sh` restores into a **temporary database**
(`hmcc_restore_smoke_*`) using a random **temporary restricted MySQL user**
whose privileges are limited to that temp database, imports with
`mysql --one-database`, and always drops the temporary user and database on
exit; it never touches the production database. Before provisioning it
preflight-rejects multi-database/privilege/file-write statements (`USE`,
`CREATE/DROP/ALTER DATABASE|SCHEMA`, `GRANT`, `REVOKE`, user/plugin/`LOAD
DATA`/`OUTFILE` statements); fully-qualified writes to other databases are
blocked by the restricted user's privileges (and rejected by the server). The
admin account is used only for collision checks and creating/dropping the
temp database and user. It verifies `upgrade_system_level` from `sysvars`,
resource count, and each of the 14 `hmcc_*` tables with row counts; temp
credentials are random and never logged.

```bash
# Quarterly drill (host mysql client or Docker DB container):
set -a; . /etc/hmcc/backup.env; set +a
EXPECTED_RESOURCE_COUNT=<verified production count> \
  /srv/hmcc/scripts/restore_smoke.sh \
  /var/backups/hmcc/db/hmcc-db-<timestamp>.sql.gz.age

# Local demo check using plaintext gzip dump via docker exec:
DB_ADMIN_PASSWORD=<db-admin-password> \
  EXPECTED_RESOURCE_COUNT=335 \
  ./scripts/restore_smoke.sh /path/to/demo.sql.gz
```

The admin account needs `CREATE/DROP DATABASE` and `CREATE/DROP USER`
privileges (plus `SELECT` on `mysql.user`/`information_schema`); the temp
user receives ``ALL PRIVILEGES ON `hmcc_restore_smoke_*`.*`` only. A malicious
dump containing `USE mysql;` or a fully-qualified write to production fails
before/at import, and cleanup verifies the temp user and database are gone.
Because the nightly dump includes `--routines --events --triggers` and views,
DEFINER clauses that would require global SUPER/SET_UID are normalized after
preflight by a quote/comment-aware stream filter: `DEFINER=<account>` tokens
outside string literals (including in mysqldump `/*!NNNNN DEFINER=... */`
comments) are removed so MariaDB creates objects as the restricted temp user.
Data/string literals are preserved byte-for-byte and no global privileges are
granted. This depends on the host having `awk` (standard on Linux/macOS), keeping
`scripts/strip_definers.awk` alongside `scripts/restore_smoke.sh`, and on the
DB server allowing the temp user to create routines/triggers/events under its
own definer; if a server enforces binary-log restrictions
(`log_bin_trust_function_creators=0`), record that boundary and create the
objects with an approved compatible server setting rather than granting SUPER.

Connection modes: `RESTORE_DB_MODE=auto` uses host `mysql` if present,
otherwise `docker exec` into `DB_CONTAINER` (default `resourcespace11-db`).
Set `DB_ADMIN_USER`/`DB_ADMIN_PASSWORD` for admin credentials (passed via
`MYSQL_PWD` only). Plain `.sql`, `.sql.gz` and `.age` (with `AGE_KEY_FILE`)
are supported. The script prints `CHECK PASS/FAIL` lines and a final
`RESTORE_SMOKE: PASS|FAIL`; non-zero exit on any failure or failed temp DB
drop. See `scripts/backup.sh` header for the full backup env list.

Full disaster recovery (fresh host): provision droplets/volumes/network,
restore the latest DB dump into a new MariaDB instance, restore/sync
originals to a new Wasabi bucket or remount existing S3 originals, deploy
ResourceSpace + plugin + worker, verify search/previews/analysis, then switch
DNS during a maintenance window. Preview files are regenerated by
ResourceSpace on demand; expect a warm-up period for large libraries. Test
B2-to-Wasabi restore of sample originals and record RPO/RTO before launch
(target RPO: nightly DB + continuous/append originals copy; RTO: one working
day for a small team). The detailed storage gate restore procedure and
evidence rows (fresh MinIO or separate Wasabi test bucket, checksum/count
verification) are in [`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md)
Step G; status there is PENDING until staging execution.

### 6.4 Deletion and retention notes

- `rclone copy` never deletes B2 objects. If originals are purged in Wasabi
  (after human reject + quarantine retention), B2 keeps the historical copy
  until a deliberate lifecycle or `rclone delete` operation is approved and
  documented. Wasabi has a 90-day minimum storage duration per object; early
  deletes are billed for the remaining days.
- Never let the backup script delete production data; never run `rclone
  sync` in the Wasabi-to-B2 direction without explicit approval and a dry-run.
- Local `BACKUP_DIR` copies are convenience only; B2 is the offsite copy.
  Prune local copies only after confirming B2 upload (keep at least 7 days
  locally if disk allows).

## 7. Monitoring and alerting

- **Edge/uptime:** Cloudflare/uptime check on the public ResourceSpace login
  and workspace URL; alert on non-2xx/5xx or certificate expiry.
- **Worker health:** `docker compose -f deploy/docker-compose.worker.yml ps`
  and logs; alert if container not running/restarting, or if queued jobs
  older than 30 minutes remain (especially required `analyze_item`), or if
  failed job count grows. Leads can use `#jobs` for counts/errors/retry.
- **Queue/backlog:** query `hmcc_job` group by status; watch failed
  `suggest_actions`/`detect_faces_item` during Ollama/faces outages. Failed
  enrichment does not block review.
- **Host resources:** CPU/RAM/disk on main droplet (DB disk, 1.5 TB preview
  volume), Docker disk usage, MariaDB connections/slow queries, Ollama worker
  CPU/RAM/swap and response latency.
- **Backups:** alert on `backup.sh` non-zero exit, missing fresh B2 DB archive,
  or originals copy failure. Verify archive size growth and run quarterly
  restore smoke; record results.
- **Logs:** container JSON logs (rotated, max 10 MB × 5), `/var/log/hmcc_cron.log`,
  `/var/log/hmcc_people_sync.log`, `/var/log/hmcc_backup.log`. Avoid logging
  secrets, embeddings or personal data; audit rows live in `hmcc_audit`.

## 8. Secrets management and rotation

- Secrets live only in root/maintainer-readable host files (`deploy/.env`
  mode 600, `/etc/hmcc/backup.env` mode 600, `/etc/hmcc/rclone.conf` mode 600,
  age identity file offline/secure). Never commit `.env`, keys, or passwords;
  `deploy/.env.example` has placeholders only. No external AI API keys exist.
- **Wasabi read-only worker key:** create new limited key, update
  `HMCC_S3_ACCESS_KEY`/`HMCC_S3_SECRET_KEY` in `deploy/.env`, recreate
  `hmcc-worker`, verify a job can read an original and preview via the
  approved Step E preview-access path, revoke old key. Never give the worker
  write/delete permissions.
- **DB password:** create/alter MariaDB user password, update ResourceSpace
  config and `deploy/.env`, restart app/worker in a maintenance window,
  verify login and a test job.
- **rclone remotes (B2/Wasabi backup):** create new application key, update
  rclone config, run a backup dry-run then real backup, revoke old key.
- **age encryption keys:** generate a new identity/recipient in a secure
  location, add the new recipient to `AGE_RECIPIENT` (or finalize re-encrypt
  with old key), keep old identity readable until all old backups expire or
  are retired. Test restore with both keys during the transition; never
  store the identity next to backups.
- **Ollama:** local only; no API keys. Restrict network access to the worker
  and allowed hosts (`HMCC_OLLAMA_ALLOWED_HOSTS`), never expose Ollama port to
  the internet.
- **Cloudflare/ResourceSpace admin:** enforce SSO/2FA where available, limit
  admin group membership, rotate any API tokens outside the plugin scope.

## 9. Local Ollama model configuration

1. Keep Ollama on the separate internal 4 vCPU / 32 GB CPU worker droplet
   (or enable the optional single-host `--profile local-ollama` only for
   pilot/dev). Do not publish its port.
2. Pull/load the selected vision model locally (for example on the Ollama
   host: `ollama pull <model>`), then set `HMCC_ACTION_MODEL=<model>` and
   `HMCC_OLLAMA_URL=http://<private-ollama-host>:11434` plus
   `HMCC_OLLAMA_ALLOWED_HOSTS=<private-ollama-host>` in `deploy/.env`.
3. The worker validates the endpoint is local/private (privacy gate); any
   external URL is rejected. No previews/frames leave the private network.
4. `HMCC_ACTION_PROMPT_VERSION` only supports `v1` (the prompt JSON contract
   in `worker/hmcc_worker/actions.py` / `action_labels.py`); setting any other
   value makes `suggest_actions` fail closed with a configuration error. The
   model must return strict JSON using only the ten fixed labels: `smiling`,
   `praying`, `laughing`, `communion`, `running`, `preaching`, `baptism`,
   `worship`, `talking`, `chatting`. Invalid output is discarded; existing
   suggestions are not auto-approved or silently removed.
5. Suggestions are stored `pending`; approval writes field nodes only via
   explicit human review (`#actions`). Manual tags are never removed by
   suggestion decisions. Approving/rejecting changes searchability as
   designed and is audited.
6. To change models, update `HMCC_ACTION_MODEL` in `deploy/.env` and recreate
   the worker; model name is part of the suggestion uniqueness key so new
   pending suggestions remain distinguishable. Changing the prompt contract
   requires a code release adding a new supported prompt version (not a
   runtime config edit); keep `v1` until then. Benchmark CPU throughput/backlog
   (12 frames max per video by default) and schedule backfill off-peak; all
   processing stays local. Plugin config fields `hmcc_action_model`,
   `hmcc_action_endpoint`, `hmcc_action_prompt_version` do not configure the
   worker.

## 10. Quarantine and purge policy

- Human-rejected items are never deleted at decision or finalization time.
  On finalization they move to hidden `_Quarantine` and get
  `quarantined_at` + `purge_after = NOW() + hmcc_quarantine_retention_days`
  (default 30 days). The event records the earliest real quarantine deadline.
- Reopen is lead-only (`hmcc_manage_events`) on finalized events and only
  before the earliest purge deadline; reopened/cancelled events pause purge.
  While reopened, only leads may change decisions; final re-finalization
  recomputes chronological deterministic filenames.
- `scripts/hmcc_cron.php` runs daily and purges only items that are human
  rejected, in reviewed batches, in finalized events, and past `purge_after`;
  it uses core `delete_resource()` with admin context and audits each purge
  (`quarantine.purge`) with before/after and file metadata. Re-running is
  idempotent. Items in reopened/cancelled events or void batches are never
  purged.
- Responsibilities: FILM leads own reject/reopen decisions and quarantine
  oversight; operations owns cron monitoring and backup verification;
  maintainers do not purge manually outside the audited cron path. Retention
  changes require FILM approval and updating `hmcc_quarantine_retention_days`.

## 11. People/faces and compliance notes

- Official `faces` detections feed `hmcc_face_observation` (sync script for
  existing `resource_face` rows; worker for video frames). Candidate clusters
  are suggestions only and never write names or field 29.
- A person name is written to ResourceSpace field 29 and `resource_face.node`
  only on explicit human confirmation/assignment in `#people`; merges/splits/
  renames are audited and preserve manual data.
- Field 29 is personal data; keep its `resource_type_field.personal_data` flag
  set and avoid exposing people metadata in public shares. Candidate clusters
  are not searchable. InsightFace `buffalo_l` licensing gate (Section 2) must
  be cleared before production face use.

## 12. Incident recovery

- **Worker down / crash loop:** uploads and review still work; queued jobs
  wait. Check `docker compose ... logs`, scratch volume free space, DB
  connectivity and Ollama. Restart `hmcc-worker`; work that was `running` is
  reclaimed after `HMCC_JOB_STALE_SECONDS` (or fails with `stale_timeout` once
  attempts are exhausted) and queued/failed jobs retry with backoff. After
  recovery, review failed jobs in `#jobs` and retry failed/cancelled/stale
  running jobs explicitly.
- **Ollama down or unreachable:** action enrichment fails/retries without
  blocking review/finalization. Verify local endpoint/`HMCC_OLLAMA_ALLOWED_HOSTS`;
  backfill can be re-run from `#actions` once local inference is healthy.
- **CLIP/faces sidecar down:** duplicate/face analysis jobs retry/fail
  visibly; required `analyze_item` failure blocks finalization for kept items
  until retried or handled per spec (replace/reject/manual time). No core data
  is lost.
- **MariaDB failure:** stop app/worker writes, restore latest dump into a new
  DB on a fresh volume, start app/worker, verify resources/login/search, then
  reconcile any originals added after the last dump from Wasabi/B2 and smoke
  test. Record data loss window and audit.
- **Main droplet loss:** provision replacement droplet + block volume,
  recreate Compose stack/private network, restore DB, reconnect/restore
  originals (Wasabi primary; B2 fallback copy to Wasabi if Wasabi lost),
  redeploy plugin/worker, run restore smoke and end-to-end checks on staging,
  then update DNS. Previews regenerate over time.
- **Wasabi outage:** review existing cached previews still works; originals
  reads/worker S3 reads may fail until Wasabi recovers. Do not switch production
  originals path to B2 without approval; B2 is a backup copy.
- **B2 outage:** nightly dump upload/originals copy fails non-zero and alerts;
  local dump remains on host. Retry next run; ensure B2 retention/monitoring.
- **Corrupt/unsupported upload or missing metadata:** item analysis records
  `analysis_error`/flags (e.g. `preview_unavailable`, `missing_time`); reviewer
  replaces/rejects or lead corrects with audit. Never auto-reject or auto-delete.
- **Legacy edit/delete of a staging resource outside the plugin:** the plugin
  does not continuously reconcile external core-table edits/deletes of staging
  resources. An externally deleted resource can cause finalization or worker
  jobs to fail with missing-resource errors; restore/replace the asset or
  follow the incident procedure. Only plugin actions are audited.
- **Suspected credential leak:** rotate affected Wasabi/B2/DB keys immediately,
  review audit/access logs, restrict network, verify no external AI endpoints
  configured.

## 13. Upgrade and rollback

1. Take a verified backup (`backup.sh`) and snapshot the droplet/volume.
2. Upgrade ResourceSpace minor patch/full version on staging first; plugin
   data lives in `hmcc_*` tables and survives core upgrades. Core files are
   never patched by the plugin.
3. Deploy new plugin files, re-run schema install (idempotent), rebuild SPA if
   frontend changed, rebuild worker image, restart `hmcc-worker`.
4. Verify login, Library, Review, People, Actions, Jobs page, permissions,
   cron scripts dry-run, and `scripts/check_all.sh` on the demo/staging stack.
5. Rollback: stop/disable the plugin and worker; restore previous plugin
   files/image. If schema/data migration requires rollback, restore the DB
   dump taken in step 1 and restart services. Document any data changes since
   the backup.

## 14. Troubleshooting quick reference

| Symptom | Checks / action |
| --- | --- |
| `docker compose config` fails | Ensure `.env` syntax is valid; compose file uses defaults so sample env works. Validate profile/service names. |
| Worker container exits immediately | `logs` for DB auth/connection, filestore path, invalid env; verify `HMCC_DB_*`, network `rs-internal`, and read-only key/bucket. If SQLite/FileNotFound on filestore, confirm worker placement/preview-access decision (`deploy/STORAGE_GATE.md` Step E) — a separate worker droplet does not have the main app's single-attach block preview volume. |
| Jobs stuck queued | Confirm worker running and `HMCC_OLLAMA_URL`/sidecars reachable for their types; check `hmcc_job.available_at` backoff; check `#jobs` counts. |
| Jobs stuck running / worker restarted | Confirm logs and restart `hmcc-worker`; stale locks older than `HMCC_JOB_STALE_SECONDS` are reclaimed automatically or failed with `stale_timeout`; a lead with `hmcc_job_admin` can retry stale running jobs via `#jobs`/`jobs.retry`. Check scratch volume space and job timeout (`HMCC_JOB_TIMEOUT_S`). |
| `DEFINER` error during restore smoke | Ensure dump includes routines/views/triggers/events and host has `awk`; the script strips DEFINER clauses for the restricted temp user after preflight. Never grant SUPER to the temp user; if server binary-log restrictions block object creation, record the boundary and use an approved compatible server setting. |
| Required analysis failed | Item shows `analysis_error`/flags; worker retry from `#jobs` if failed; reviewer replaces/rejects or lead corrects per spec; kept items must be `analysis_state=ready` to finalize. |
| Cannot finalize | Read API error: unresolved items, unreviewed batches, `analysis_not_ready`, `missing_captured_at`, missing resource/collection/field, or collection collision. Resolve precondition; never bypass. |
| Upload rejected | Accepted formats JPEG/JPG, HEIC/HEIF, RAW list, MP4/MOV; `.exe`/`.txt`/spoofed MIME rejected. Check size limit and actual content type. |
| Upload retry duplicates | Same batch/filename/size returns existing item idempotently; different content same checksum is flagged duplicate; never silently overwritten. |
| Actions not searchable | Only approved suggestions (or manual tags) write action nodes; rejected suggestions are never searchable; verify action field configured and approved. |
| People name not written | Candidate clusters stay unnamed until human confirm; verify `hmcc_people_manage`, configured person field 29 mode, and `resource_face.node`. |
| Quarantine purge missing items | Verify event finalized (not reopened/cancelled), batch reviewed, item rejected, `purge_after <= NOW()`, and `_Quarantine` configured; run `hmcc_cron.php` manually and check log/audit. |
| Restore smoke fails | Check dump age identity/key, admin DB credentials/mode (`host`/`docker`), resource count expectation; temp DB auto-drops. Never restore over production DB. |
| Backup fails | Check env loader, `mysqldump` privileges/tools, age recipient/key, rclone remotes/bucket; rerun `--dry-run` then full; check temp cleanup. |

## 15. Operational calendar and responsibilities

- **Daily:** monitor backup log/alert, cron purge log, worker health/job
  failures, disk/DB growth.
- **Weekly:** optional face sync cron, review failed jobs, check B2 backup
  sizes and storage class/retention.
- **Monthly:** patch host/container images in a maintenance window, review
  secrets access, check Wasabi/B2 costs and lifecycle policy, test login/roles.
- **Quarterly:** restore smoke drill from an encrypted B2 dump, review
  retention/licensing gates, review backup RPO/RTO.
- **Roles:** FILM leads own workflow decisions, finalization/reopen, people
  and action approvals, quarantine oversight and retention policy; operations
  maintainers own host, network, worker, Ollama, cron, backups, monitoring,
  secrets rotation and incident recovery; ResourceSpace admins own users,
  groups, fields and plugin configuration.

## 16. Known limitations / pre-pilot follow-ups

These are honest known gaps or gates before broad production use; they are not
silently implemented by this runbook:

- **Worker placement / preview-access topology gate (PENDING):** the locked
  separate 4 vCPU / 32 GB Ollama worker droplet cannot mount the main app
  droplet's single-attach block preview volume, while `hmcc-worker` reads
  previews from local `HMCC_FILESTORE_PATH` and has no HTTP/object preview
  fetch. Choose/approve/implement/validate a path in `deploy/STORAGE_GATE.md`
  Step E before sign-off as described in Section 2.
- **S3 originals region/key mapping staging gate (PENDING):** validate the
  ResourceSpace 11 S3 originals integration, `S3Storage._original_key` mapping
  vs the chosen storage layout (DB metadata currently has no `s3_key`), and
  boto3 region configuration against Wasabi Singapore (`ap-southeast-1`) on
  production-like staging (`deploy/STORAGE_GATE.md`).
- **Existing-library backfill scope reductions:** there is no generic
  existing-library face/video backfill for assets without `hmcc_item` rows.
  Existing official `resource_face` rows can be mirrored with
  `scripts/sync_face_observations.php`, and `suggest_actions` supports
  existing-library action backfill, but video frame face detection,
  `analyze_item`, duplicate grouping, and video action processing require
  `hmcc_item` workflow rows created through the workspace upload path. Plan a
  pilot migration/backfill decision rather than assuming automatic coverage of
  every legacy asset.
- **Manual recovery/UI scope parked:** manual capture-time entry, QC waiver,
  batch clock-offset editing, reassign, and void recovery UI/API workflows are
  parked as scope reductions for this phase; handle stuck/failed analysis
  items through the documented review paths/DB-assisted incident procedure with
  audit, and do not expect dedicated UI screens for these operations yet.
- **Privacy-gate DNS rebinding residual (TOCTOU):** CLIP, faces and Ollama
  endpoints are fail-closed validated (ambiguous numeric hosts rejected,
  every resolved address must be loopback/private or explicitly allowlisted,
  proxies disabled, redirects rejected, TLS verified). Validation resolves DNS
  before urllib resolves/connects again; a malicious/compromised DNS server
  could return a private address during validation and a public address at
  connect time. Keep service names in private Docker/private networks and do
  not use untrusted DNS for allowlisted hostnames. IP pinning is a possible
  future hardening follow-up.
- **Face clustering scope deletion is global for candidate clusters:**
  `cluster_faces` deletes all `status='candidate'` clusters/members before
  inserting a new scoped run (ledger-deferred); confirmed/ignored clusters and
  members are protected and never deleted, but a scoped event/workspace rerun
  can clear candidates from another scope until that scope reruns. Run global
  clustering after scoped runs or plan a scoped candidate ownership change.
- **Action prompt version fixed:** only `v1` is implemented; updating prompt
  wording/contract requires a code release and a new supported version, not a
  runtime config change.
- **Restore smoke DEFINER normalization boundary:** `restore_smoke.sh` strips
  DEFINER clauses for the restricted temp user using quote/comment-aware awk
  stream normalization and requires `awk`; server settings that disallow
  routine/trigger/event creation under the current definer (for example
  binary-log `log_bin_trust_function_creators=0`) remain an environment
  boundary to validate/record during the restore drill without granting
  SUPER.
- **Ollama image tag:** the optional local profile defaults to
  `ollama/ollama:latest`; pin a tested digest/tag for production pilot hosts
  before relying on reproducibility.

## 17. Verification commands in this repository

```bash
./scripts/check_all.sh          # PHP suite, worker pytest, frontend tests/tsc/build, e2e smoke
./scripts/e2e_smoke.sh          # end-to-end acceptance smoke only (disposable fixtures + cleanup)
docker compose -f deploy/docker-compose.worker.yml config
bash -n scripts/backup.sh scripts/restore_smoke.sh scripts/e2e_smoke.sh scripts/check_all.sh
docker cp deploy/scripts/validate_object_storage.php resourcespace11:/tmp/validate_object_storage.php
docker exec resourcespace11 php -l /tmp/validate_object_storage.php
docker exec resourcespace11 php /tmp/validate_object_storage.php --self-test   # offline; no S3/Wasabi network calls
```

Staging Wasabi/ResourceSpace and backup/restore gate commands live in
[`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md) (status:
**PENDING — staging validation required (not executed locally)**).
