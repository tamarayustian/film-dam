# Production object-storage validation gate — Wasabi Singapore originals + ResourceSpace 11

**Gate status: PENDING — staging validation required (not executed locally).**

This document is the Task 15 production gate for storing HMCC FILM ResourceSpace 11
originals in Wasabi Hot Cloud Storage (Singapore) while keeping previews/renditions
on a DigitalOcean Block Storage volume. Real staging credentials and a DigitalOcean +
Wasabi staging environment were **not available** while this gate was written. No
real Wasabi/S3, staging, or production data was touched. Every real staging evidence
row in this document is **PENDING — staging validation required (not executed locally)**
and must not be marked passed without attached command output, measured numbers and a
witness. Local static/offline checks were run separately and are recorded in
[§14](#14-local-static-and-offline-verification-results-not-staging-evidence);
they do **not** satisfy the production gate.

- Date: 2026-12-19
- Owner: Task 15 (production storage gate)
- Locked architecture: [`docs/production-architecture-cost.md`](../docs/production-architecture-cost.md) (workspace copy; locked 2026-12-19)
- Validator: [`deploy/scripts/validate_object_storage.php`](scripts/validate_object_storage.php)
- Related: [`deploy/README.md`](README.md), [`docs/operations-runbook.md`](../docs/operations-runbook.md), [`scripts/backup.sh`](../scripts/backup.sh), [`scripts/restore_smoke.sh`](../scripts/restore_smoke.sh), [`scripts/hmcc_cron.php`](../scripts/hmcc_cron.php)

> **Local MinIO staging-prep harness (2026-12-20):** [`deploy/staging/`](staging/README.md)
> (Compose project `hmcc-staging`, MinIO on loopback, ResourceSpace 11,
> `hmcc-worker`, adapted community `s3_storage` plugin patch) dry-runs Steps
> A/B/C/D/E-like/F locally and records its own local smoke evidence only. It
> uses synthetic local fixtures and local MinIO, not real Wasabi, DigitalOcean
> Block Storage, Backblaze B2 or Cloudflare, and does not prove the
> two-droplet Step E topology. **It is not staging gate evidence: every real
> staging evidence row below remains PENDING.**

> **Hard rule:** Do not migrate the ~11 TB library, and do not call the storage gate
> passed, until every required row below has real staging evidence and sign-off.
> If the ResourceSpace 11 + S3 originals integration cannot be made reliable on
> staging, STOP and record an approved fallback decision (§11) before changing
> architecture. Never silently switch providers, storage layout or AI providers.

---

## 1. Locked production architecture (2026-12-19)

| Component | Locked choice | Responsibility / boundary |
| --- | --- | --- |
| App/DB/sidecars | DigitalOcean Droplet, Singapore, 8 vCPU / 32 GB | ResourceSpace 11.x (Apache/PHP), MariaDB, `clip`, `faces`, reverse proxy; `hmcc-worker` placement/preview access is an open Step E gate decision (see note below) |
| Local preview/cache disk | DigitalOcean Block Storage, 1.5 TB attached to app droplet (single-attach) | ResourceSpace previews/renditions, temp files, cache; regenerable; **excluded from offsite backup**; cannot be mounted by the separate worker droplet |
| Originals | Wasabi Hot Cloud Storage, Singapore (`ap-southeast-1`), ~12 TB budget (11 TB current), private bucket | All original captures; S3-compatible; worker accesses read-only via a separate limited key |
| Offsite backup | Backblaze B2, ~12 TB budget | Nightly encrypted MariaDB dumps + append-only checksum copy of Wasabi originals; previews excluded |
| Action AI | Separate DigitalOcean CPU worker, 4 vCPU / 32 GB, local Ollama only | Local Ollama and likely action/worker processing; **no external AI provider**; worker placement/preview access is an open Step E gate decision |
| Edge / DNS / WAF | Cloudflare Free | DNS, proxy/WAF/TLS; separate direct/DNS-only or chunked upload path for large RAW/video because proxy body limit is ~100 MB |

**Worker placement / preview-access topology gate (PENDING — staging validation required
(not executed locally)):** The main app droplet mounts the single-attach DO block
volume holding previews. The separate 4 vCPU / 32 GB Ollama CPU worker droplet cannot
mount that block volume. The current single `hmcc-worker` container handles all job
types (`analyze_item`, `group_duplicates`, `detect_faces_item`, `cluster_faces`,
`suggest_actions`) and reads previews from local `HMCC_FILESTORE_PATH`; it has no
built-in remote HTTP preview fetch or object-storage preview cache. Therefore the
production worker placement and preview-access path is a **required Step E gate
decision** (co-locate worker on main app droplet with remote private Ollama, split
worker roles, add authenticated private HTTP preview fetch, or approved object-storage
preview cache). A co-located staging host cannot prove the production topology;
staging must include the separate worker droplet with no block-volume mount. Do not
silently change the locked architecture; resolve, approve and validate the path in
Step E before sign-off (status PENDING).

Constraints: privacy-first, local Ollama only; no previews/frames sent outside
church-controlled infrastructure; ~10 regular users, 2–3 maintainers; prices public
list prices checked 2026-12-18/19 (Wasabi Hot Cloud Storage Singapore ~$7.99/TB-mo,
12 TB ≈ $96/mo, 90-day minimum storage duration, 1 TB minimum, no egress/API fees
within fair use; Backblaze B2 ~$6.95/TB-mo, 12 TB ≈ $83/mo; total locked estimate
~$750–$770/mo ≈ HK$5,860–$6,000/mo). See the architecture document for full cost
table, sizing assumptions and fallback benchmarks.

No architecture switch (provider, originals location, local vs network storage,
external AI) is allowed without a documented decision approved by the maintainers,
with the old/new cost and risk tradeoff recorded in the architecture document.

---

## 2. Critical gate — ResourceSpace 11 originals in S3 (Wasabi)

**Facts that make this a gate:**

- ResourceSpace 11.x has **no native S3 originals driver**.
- The local demo has **no AWS SDK and no community `s3_storage` plugin installed**.
- The **official Knowledge Base route is `s3fs`** (FUSE mount of an S3-compatible
  bucket into the filestore); it is not a native ResourceSpace S3 driver.
- The **community `s3_storage` plugin** (designed for ResourceSpace 9.6, last updated
  2022) keeps originals in S3 and previews locally, but it must be **validated and
  adapted for ResourceSpace 11** on staging. ResourceSpace 11 uses `include/boot.php`
  and `ps_query()` / `ps_value()`; legacy `sql_query()` / `include/general.php` are
  gone, so a 9.6-era plugin may need changes to its PHP/SDK usage.
- ResourceSpace **core files and official plugins must not be modified**. Any
  integration must be a plugin installed under `plugins/` plus configuration
  (`include/config.php` / environment), or a documented equivalent. Any plugin patch
  must be kept as a reviewable patch/commit and recorded in the evidence bundle.

### 2.1 Integration options to evaluate on staging

| Option | What it does | Main risks / validation points | Candidate status |
| --- | --- | --- | --- |
| **A. Community `s3_storage` plugin adapted for RS 11** | Originals stored in Wasabi (S3), previews/renditions kept in local filestore (DO block volume) | Built for RS 9.6 (last updated 2022); may call removed `sql_query()`/`include/general.php`, old PHP/8.5 incompatibilities, bundled/required AWS SDK version (demo has no AWS SDK), hook compatibility with RS 11 upload/download/delete, path/key layout and delete cleanup, license/maintenance. Patch only inside the plugin; record patch revision. | Preferred candidate, **unproven — PENDING staging validation** |
| **B. Official `s3fs` FUSE mount route** | Mount Wasabi bucket with `s3fs` into ResourceSpace's filestore path; originals live in S3 over FUSE | S3/FUSE latency and failure mode for every read/write; preview-local requirement is hard because ResourceSpace stores previews beside originals in the scrambled filestore tree (splitting paths or custom config is needed); single mount/host dependency; POSIX/rename/delete/multipart behaviour; `use_cache` is not a durable preview-tier design. Must still prove originals in Wasabi and previews on DO block volume. | Official KB route, **unproven — PENDING staging validation** |
| **C. Equivalent minimal plugin/adapter** | Plugin hooks upload/download/delete to move only originals to Wasabi while preserving local previews/metadata | New code to maintain/security-review; must not modify core/official plugins; must pass every gate row below; not to be introduced silently. | Only if A/B fail, **requires explicit approval and same gate** |

**Gate failure rule:** if none of the options passes the required staging checks
(especially originals in Wasabi, previews local on DO block volume, byte-identical
download, worker placement/preview access on the separate-worker production topology,
delete removes the Wasabi object, no core modifications), the gate **FAILS**.
**Stop migration**, do not silently change architecture, and record a fallback
decision (§11) — dedicated-server benchmark or revised storage (DO block storage
fallback / other documented option) — with approval.

---

## 3. Staging prerequisites and secret handling

Use a **separate staging stack**, not production, and a disposable staging bucket (or
an approved `hmcc-storage-gate/<random>` prefix if a staging bucket cannot be created;
never delete production originals during tests):

- DigitalOcean staging main Droplet in Singapore, same ResourceSpace 11.x image/version
  and PHP version as planned production, plus attached DO Block Storage volume mounted
  at `/srv/resourcespace` for local filestore/previews/temp (single-attach volume).
- MariaDB + ResourceSpace 11.x + official `clip`/`faces` sidecars + `hmcc_workspace`
  plugin as in [`docs/operations-runbook.md`](../docs/operations-runbook.md).
- **Separate DigitalOcean staging worker droplet (4 vCPU / 32 GB, same private
  network/region) running local Ollama** to mirror the locked production topology.
  The separate droplet must **not** mount or share the app droplet's single-attach DO
  block preview volume (that is not possible in production; do not emulate it with a
  co-located worker on the app droplet). Run current `hmcc-worker` code / the chosen
  adaptation on the appropriate host(s) per the Step E worker placement/preview-access
  decision. A co-located staging host where the worker can read previews locally does
  **not** satisfy Step E. No external AI endpoints.
- Staging must record the two-droplet topology (app droplet + block volume, separate
  worker droplet with no block mount) and private network addresses. If the chosen
  Step E path requires code changes outside Task 15 (e.g. split worker roles or
  authenticated private HTTP preview fetch), that adaptation is a required gate
  blocker/follow-up recorded as PENDING until implemented, reviewed and validated.
- Wasabi Singapore staging bucket (`hmcc-film-originals-staging` or separate approved
  test bucket) and staging Backblaze B2 bucket (`hmcc-film-backup-staging`).
- Host tools: Docker Engine + Compose v2, PHP 8.5 CLI inside the ResourceSpace
  container (verify `php -m` shows `curl`, `openssl`, `hash`, `json`, `SimpleXML`),
  `rclone`, `age`/`age-keygen`, `mysqldump`/`mysql`, `curl`, `sha256sum` (or
  `shasum -a 256`), `find`, `stat`, `ffmpeg`/ImageMagick tools as needed, and a
  fresh MinIO container (loopback only) **or** a second disposable Wasabi test bucket
  for restore tests.
- Fixtures: small and representative JPG, HEIC, RAW (for example CR2/NEF/ARW — record
  exact extension/camera), and MP4/MOV files; keep original fixture files and their
  SHA-256 hashes in a staging evidence directory outside git. Use a disposable test
  event/resource for delete tests.
- Secrets: put staging credentials only in a mode-600 environment file outside git
  (for example `/etc/hmcc/storage-gate.env` on the staging host, owned by the
  maintainer running the gate) or `deploy/.env` (mode 600). Never paste secret keys,
  authorization headers, database passwords or age identities into this document,
  shell history, CI logs or evidence files. The validator reads `S3_ACCESS_KEY` /
  `S3_SECRET_KEY` **only from the environment** and rejects credential CLI flags.
  Example shell pattern (do not use `set -x`; never commit the file):

```bash
# On the staging host. Replace placeholders in the root-only env file (chmod 600).
set -a
. /etc/hmcc/storage-gate.env
set +a
```

Record only **key IDs** (not secret values), bucket, region/endpoint, prefixes,
plugin/adaptation version/patch and bucket settings in the evidence record.

Useful staging checks before starting:

```bash
docker exec resourcespace11 php -v
docker exec resourcespace11 php -m | grep -Ei 'curl|openssl|hash|json|SimpleXML'
docker exec resourcespace11 php -l /tmp/validate_object_storage.php   # after docker cp
rclone version
age --version
```

---

## 4. Step A — Wasabi Singapore bucket setup and least-privilege keys

### 4.1 Checklist

- [ ] **Region/endpoint:** create/use a bucket in Wasabi **Singapore** (`ap-southeast-1`),
      endpoint `https://s3.ap-southeast-1.wasabisys.com`. Confirm the bucket's region in
      the Wasabi console and record it.
- [ ] **Private bucket:** block all public access, no public bucket policy, no static
      website, no anonymous list/get. All access through authenticated S3 API / console
      IAM. TLS only.
- [ ] **CORS:** not required for this design. Browser uploads/downloads go through
      ResourceSpace (same origin) and server-side S3 calls; do not add wildcard CORS.
      If a future direct-to-Wasabi upload is considered, that is a separate change and
      security review (do not introduce it during this gate).
- [ ] **Versioning / object lock / lifecycle / 90-day minimum:** record the chosen
      staging and planned production settings. Wasabi bills a **90-day minimum storage
      duration per object** (early deletes are billed for the remainder) and a 1 TB
      monthly minimum; object lock/versioning, if enabled, retains noncurrent versions
      and changes delete/orphan expectations and cost. Decide and record:
      - versioning: `<enabled/disabled + reason>`;
      - object lock / retention: `<enabled/disabled + reason>`;
      - lifecycle rules (if any) for incomplete multipart uploads / expiry: `<record>`;
      - 90-day minimum billing acknowledgement for quarantine deletes and retention:
        `<record>`.
      For the deletion gate (§8), test with a disposable object and record whether
      versioning/delete markers remain; "no orphan object" means no active object at
      the expected key, with versioning implications explicitly documented.
- [ ] **Server-side encryption:** record Wasabi default at-rest encryption settings (and
      any customer-managed key choice); no secrets in bucket metadata.
- [ ] **Separate app key (read/write) for ResourceSpace:** dedicated Wasabi user/access
      key limited to the staging/originals bucket (and approved prefix), with
      `s3:ListBucket`, `s3:GetObject`, `s3:PutObject`, `s3:DeleteObject` on the
      originals bucket/prefix only. Do not use account root keys. This key is used by
      the ResourceSpace server/plugin and by the staging validator write-mode probe.
- [ ] **Separate worker key (read-only) for `hmcc-worker`:** dedicated key with only
      `s3:ListBucket` on the originals bucket and `s3:GetObject` on the originals
      prefix/objects. No `PutObject`, `DeleteObject`, bucket-policy changes or other
      buckets. Used by `HMCC_S3_ACCESS_KEY`/`HMCC_S3_SECRET_KEY`.
- [ ] **Backup key for rclone (Wasabi source):** read-only access for the backup
      uploader to the originals bucket (Get/List); separate from app/worker keys.
      B2 backup application key limited to the backup bucket.
- [ ] **Least-privilege policy:** apply user/bucket policy (Wasabi console IAM/user
      policy; ARN-style examples below are starting points — adapt to the console's
      supported policy syntax and record the applied policy text with secrets removed):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": ["s3:ListBucket", "s3:GetBucketLocation"],
      "Resource": ["arn:aws:s3:::hmcc-film-originals-staging"]
    },
    {
      "Effect": "Allow",
      "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"],
      "Resource": ["arn:aws:s3:::hmcc-film-originals-staging/original/*"]
    }
  ]
}
```

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": ["s3:ListBucket"],
      "Resource": ["arn:aws:s3:::hmcc-film-originals-staging"]
    },
    {
      "Effect": "Allow",
      "Action": ["s3:GetObject"],
      "Resource": ["arn:aws:s3:::hmcc-film-originals-staging/original/*"]
    }
  ]
}
```

      Note: the validator write probe uses its own random `hmcc-storage-gate/...`
      prefix by default; grant that prefix for the gate run or pass `--prefix` inside
      the allowed prefix (e.g. `--prefix hmcc-storage-gate` under a bucket policy that
      permits it), and keep production policy scoped to the originals prefix.
- [ ] **TLS / certificates:** validator and all clients verify TLS (no `--insecure`
      option exists; do not disable verification). Record TLS/certificate chain check
      result.
- [ ] **Backup/versioning:** verify B2 offsite backup plan is configured separately
      (§9); Wasabi versioning is not a substitute for offsite backup.
- [ ] **No secrets in repo/logs:** confirm `git grep` and evidence directory contain no
      real keys, passwords, signed URLs or authorization headers; `chmod 600` on env /
      rclone config files; do not run with `set -x`.

### 4.2 Validator commands for Step A

Copy the validator into the ResourceSpace container (PHP 8.5 with curl/openssl), then
run configuration check + write-mode + read-only-mode probes. Keep app and worker
credentials in separate mode-600 env files; never pass secrets as arguments.

```bash
cd /srv/hmcc   # repo checkout on staging host
docker cp deploy/scripts/validate_object_storage.php resourcespace11:/tmp/validate_object_storage.php
docker exec resourcespace11 php -l /tmp/validate_object_storage.php
docker exec resourcespace11 php /tmp/validate_object_storage.php --self-test

# Config check only (redacted, no network). Load app-key env first.
docker exec -e S3_ENDPOINT -e S3_REGION -e S3_BUCKET -e S3_ACCESS_KEY -e S3_SECRET_KEY \
  resourcespace11 php /tmp/validate_object_storage.php --dry-run --prefix hmcc-storage-gate

# App key: Put/Head/Get/SHA-256/Range/List/Delete/post-delete-404.
docker exec -e S3_ENDPOINT -e S3_REGION -e S3_BUCKET -e S3_ACCESS_KEY -e S3_SECRET_KEY \
  resourcespace11 php /tmp/validate_object_storage.php \
    --prefix hmcc-storage-gate --json > /var/backups/hmcc/storage-gate-app-$(date -u +%Y%m%dT%H%M%SZ).json
echo "app_gate_exit=$?"

# Worker key: List + Head + Get an existing object, and verify PUT/DELETE are denied.
# Use the worker env file (read-only keys) and an existing staging original key/prefix.
docker exec -e S3_ENDPOINT -e S3_REGION -e S3_BUCKET -e S3_ACCESS_KEY -e S3_SECRET_KEY \
  resourcespace11 php /tmp/validate_object_storage.php --read-only \
    --prefix original/ --key <existing-staging-original-key> --json \
    > /var/backups/hmcc/storage-gate-worker-ro-$(date -u +%Y%m%dT%H%M%SZ).json
echo "worker_gate_exit=$?"
```

Notes: `S3_ENDPOINT=https://s3.ap-southeast-1.wasabisys.com`,
`S3_REGION=ap-southeast-1`, `S3_ADDRESSING_STYLE=path` (default) or `virtual` for DNS
hostnames; `--timeout` default 30s. `--keep`/`--no-delete` retains the probe object and
prints its key for manual cleanup. `--read-only` never deletes an existing object; its
denial probes PUT/DELETE a random **non-existent** `hmcc-storage-gate/ro-probe-*` key
and require HTTP 403 (if PUT unexpectedly succeeds it fails loudly, does not delete
the probe in read-only mode, and requires manual cleanup + key rotation). Use
`--no-verify-read-only-denied` only if a probe is temporarily blocked; that is not a
full gate.

**Pass criteria A:** bucket private in Singapore/endpoint recorded; separate
least-privilege app and read-only worker keys created; validator write-mode exits 0
with all operations/checks PASS and no secrets in JSON; validator read-only exits 0
with List/Head/Get PASS and PUT/DELETE denial probes HTTP 403; TLS verified.

---

## 5. Step B — ResourceSpace 11 production-like staging stack

### 5.1 Build the staging stack

1. Provision the staging DO Droplet in Singapore with the production ResourceSpace
   11.x image/version and PHP 8.5; attach the DO Block Storage volume and mount it at
   `/srv/resourcespace` (filestore, previews, temp; owned by the web user).
   Provision the separate 4 vCPU / 32 GB staging worker droplet (same private
   network/region) for local Ollama with **no** app block-volume mount, per the
   topology requirements in §3 and Step E/B3.
2. Deploy ResourceSpace 11.x + MariaDB + official `clip`/`faces` sidecars + local
   Ollama test worker using the same Compose/runbook steps as production
   ([`docs/operations-runbook.md`](../docs/operations-runbook.md)). Do not configure
   external AI endpoints.
3. Configure the S3 originals integration on staging using one of the options in §2.1:
   - **Option A (preferred test):** obtain the community `s3_storage` plugin (RS 9.6,
     last updated 2022) and install it under `plugins/s3_storage` only — never edit
     core files or official plugins. Adapt necessary plugin code for RS 11
     (`include/boot.php`, `ps_query()`/`ps_value()`, PHP 8.5, bundled/AWS SDK
     availability; demo has no AWS SDK — record if the plugin needs the PHP AWS SDK or
     an alternative client). Record the upstream source/commit, every plugin change as
     a patch file, exact plugin config keys, and a diff showing **no changes** outside
     `plugins/s3_storage` and `include/config.php`/env.
   - **Option B (official KB route):** evaluate `s3fs` FUSE mounting of the Wasabi
     bucket with credentials file mode 600; configure ResourceSpace so originals go to
     Wasabi and previews/renditions stay on the DO block volume. Record `s3fs` version,
     mount options/cache, failure/retry behaviour and proof that previews are local. If
     previews cannot be kept local, Option B fails the gate as-is.
   - **Option C (equivalent adapter):** only with explicit approval; minimal plugin,
     same proof and patch discipline.
4. Configure these staging settings (exact plugin config key names depend on the
   installed option — **record the actual names/values in evidence**, never secrets):
   - Bucket = staging originals bucket; region/endpoint = Singapore Wasabi endpoint
     (`https://s3.ap-southeast-1.wasabisys.com`), path-style if required by the plugin;
     address style `path`/`virtual` recorded; prefix/key layout (e.g. `original/` or
     plugin default) recorded.
   - App credentials = ResourceSpace app key (read/write/delete, least privilege).
   - Local filestore/preview path = DO block volume mount (e.g.
     `/srv/resourcespace/filestore`); previews, thumbnails, temp/cache stay there.
   - ResourceSpace `include/config.php` changes are config-only; record the
     non-secret settings and keep the file out of git.
5. Verify core/official plugins untouched: run `git status`/checksums of the
   ResourceSpace tree on staging and record that only `plugins/<integration>` and
   config/env changed. Record ResourceSpace version, PHP version, integration option,
   plugin/adaptation commit/patch path and config key names.

### 5.2 Verify preview/original split and config

- Confirm originals are **not** persisted in the local filestore tree (temporary
  upload staging during the request is acceptable only if removed/confirmed gone
  afterwards); confirm previews/renditions/thumbnails **are** on the DO block volume.
- Confirm ResourceSpace still writes its DB metadata/previews normally and the plugin
  doesn't change core search/collection behaviour.
- Run the validator against the staging bucket with the app key (Step A.2) and record
  the JSON evidence path. Capture the plugin's object key mapping (e.g. resource ref
  → Wasabi key) and compare with the worker's expected mapping (Step E).

**Pass criteria B:** staging stack matches production ResourceSpace 11/PHP; S3
originals integration installed without modifying core or official plugins; plugin
patch/config recorded; originals stored in Wasabi staging bucket; previews/renditions
on DO block volume; validator app-key gate PASS; object key mapping documented.

### 5.3 Staging config keys/env and exact verification commands

The validator and worker use these explicit environment variables (secrets only from
mode-600 env files; never pass secrets as CLI flags):

| Purpose | Variables / keys (fill on staging; record actual non-secret config keys) |
| --- | --- |
| Validator (`validate_object_storage.php`) | `S3_ENDPOINT=https://s3.ap-southeast-1.wasabisys.com`, `S3_REGION=ap-southeast-1`, `S3_BUCKET=<staging-bucket>`, `S3_ACCESS_KEY` / `S3_SECRET_KEY` (env only), optional `S3_ADDRESSING_STYLE=path|virtual`, `--prefix`, `--key` (read-only) |
| ResourceSpace app/plugin | plugin's actual config keys discovered/recorded for bucket, region/endpoint, addressing/path-style, originals prefix/key layout, app key/secret (mode-600 file outside git), local filestore/preview path on the block volume; config changes in `include/config.php`/plugin config only |
| Worker (`hmcc-worker`) | `HMCC_S3_ENDPOINT`, `HMCC_S3_BUCKET`, `HMCC_S3_ACCESS_KEY` / `HMCC_S3_SECRET_KEY` (read-only key), `HMCC_S3_PREFIX=original/`, `HMCC_FILESTORE_PATH` (read-only DO block preview mount **only where the approved Step E placement/path provides it**, e.g. approved W1 co-location on the app droplet; not available on the separate worker droplet), `HMCC_FILESTORE_SCRAMBLE_KEY`, `HMCC_FILESTORE_EVENSPREAD=true`; local `HMCC_DB_*`, `HMCC_CLIP_URL`, `HMCC_FACES_URL`, `HMCC_OLLAMA_URL`/`HMCC_OLLAMA_ALLOWED_HOSTS` (private only) |

```bash
# 1) Validate the app key against staging Wasabi (write-mode gate, no secrets printed):
docker exec -e S3_ENDPOINT -e S3_REGION -e S3_BUCKET -e S3_ACCESS_KEY -e S3_SECRET_KEY \
  resourcespace11 php /tmp/validate_object_storage.php --prefix hmcc-storage-gate --json \
  > /var/backups/hmcc/storage-gate-app.json
echo "app_gate_exit=$?"

# 2) After uploading a staging fixture through ResourceSpace UI/API, verify the split:
#    - original object is in Wasabi (listed/readable with worker read-only key);
#    - preview files exist on the DO block volume under the filestore path;
#    - no persisted original extension exists in the local filestore.
rclone lsf wasabi:$WASABI_BUCKET --files-only --recursive | grep -E '<resource-or-prefix-pattern>'
find /srv/resourcespace/filestore -type f -path "*<resource-ref-folder>*" -printf '%p %s\n' 2>/dev/null \
  || find /srv/resourcespace/filestore -type f | grep -E '<resource-ref-folder>'
docker exec -e S3_ENDPOINT -e S3_REGION -e S3_BUCKET -e S3_ACCESS_KEY -e S3_SECRET_KEY \
  resourcespace11 php /tmp/validate_object_storage.php --read-only \
    --key <discovered-wasabi-object-key> --json > /var/backups/hmcc/staging-object-<ref>.json

# 3) Verify the worker path (approved Step E preview-access path; local filestore
#    read-only only if W1 co-located worker on app droplet; original Wasabi
#    read-only via the S3Storage.open_original snippet in Step E).
```

Record the discovered ResourceSpace→Wasabi key layout in the evidence log and compare
with `hmcc_worker/storage.py` `S3Storage._original_key` (Step E). If the plugin's key
layout differs from the worker's computed key (`HMCC_S3_PREFIX` + scrambled original
filename, or an `s3_key` metadata field), record it as a gate finding and fix/adapt
before sign-off.

---

## 6. Step C — Upload JPG/HEIC/RAW/MP4 through ResourceSpace 11

For each fixture (JPG, HEIC, RAW, MP4/MOV) with a known SHA-256 and size:

1. Upload through ResourceSpace 11 as a staging lead/reviewer into a disposable test
   event/collection. Record resource ref, original filename, extension, size, MIME and
   upload duration/response.
2. Verify the original object exists in Wasabi (list/read via read-only key or rclone,
   or validator read-only against the discovered key) and **not** in the local
   filestore as a persisted original. Use e.g.:

```bash
sha256sum /path/to/fixtures/<fixture>            # record fixture hash/size
rclone lsf wasabi:$WASABI_BUCKET --files-only --recursive | grep -E '<pattern>' # read-only listing
find /srv/resourcespace/filestore -type f | sort  # confirm previews only for this resource
# Validate a discovered original key with the worker key (no secret in output):
docker exec -e S3_ENDPOINT -e S3_REGION -e S3_BUCKET -e S3_ACCESS_KEY -e S3_SECRET_KEY \
  resourcespace11 php /tmp/validate_object_storage.php --read-only \
    --key <wasabi-object-key> --json > /var/backups/hmcc/staging-upload-<ref>-<ext>.json
```

3. Verify the Wasabi object bytes SHA-256 equals the fixture SHA-256 (validator JSON
   `sha256` or `rclone hashsum`/`check`); compare ResourceSpace metadata
   (`resource` row fields such as extension/size/checksum/file path/title, and the
   plugin mapping) and record the exact key mapping rule.
4. Verify previews/thumbnails are generated on the DO block volume (find actual
   preview files, record sizes/paths) and **no preview objects** exist in Wasabi.
   Confirm the resource is viewable/searchable in ResourceSpace.
5. **HEIC/RAW preview extraction limitations:** test real HEIC and RAW files and record
   whether ResourceSpace/ImageMagick/ffmpeg produces previews on this image (depends on
   libheif/RAW delegates). If previews cannot be generated, record the exact error,
   confirm the original is still safely stored in Wasabi and downloadable, and record
   the visible flag/state (e.g. `preview_unavailable` / analysis flag) and FILM
   decision (accept limitation with documented workflow vs install codec outside
   core). Do not delete or reject originals because preview extraction failed.
6. For MP4, record preview/video frame generation and worker sampling; test a large
   video separately in Step I/H (Cloudflare limit/large upload path).

**Pass criteria C:** for every fixture, original bytes are in Wasabi at the documented
key with matching SHA-256 and metadata, previews are local on the DO block volume (or
an explicit FILM-accepted, documented limitation for HEIC/RAW with original intact and
downloadable), upload does not leave a persisted original in the local filestore.

---

## 7. Step D — Download through ResourceSpace returns exact original bytes

1. As a staging user who can view the resource, download the **original** through
   ResourceSpace's normal UI/download action for each fixture (JPG, HEIC, RAW, MP4).
   Use a cookie/session in curl or browser download; do not use an unauthenticated
   direct bucket URL, and do not use production credentials. Capture HTTP status,
   content type/disposition, size and download duration.
2. Compute SHA-256 of the downloaded file and compare to the fixture hash and Wasabi
   object hash (record all three; must be identical). Confirm the response is the
   original, not a preview/rendition.
3. Test an unauthorized user cannot download the staging original; test a preview
   download is separate/expected; record audit/access log entry if available.

```bash
sha256sum /path/to/downloaded/<fixture>
# Compare with fixture hash and validator read-only JSON sha256; record all three.
```

**Pass criteria D:** downloaded original for every format is byte-identical (SHA-256)
to the uploaded fixture/Wasabi object; unauthorized access denied; download path does
not expose bucket credentials or public bucket URLs.

---

## 8. Step E — Worker read-only access, worker placement/preview access, and media analysis

### 8.1 Required gate finding/decision — worker placement and preview access (PENDING — staging validation required (not executed locally))

**Finding:** The current `hmcc-worker` is one internal Python container that claims all
job types (`analyze_item`, `group_duplicates`, `detect_faces_item`, `cluster_faces`,
`suggest_actions`; see `worker/hmcc_worker/main.py`). `build_context()` creates one
`S3Storage` (a subclass of `LocalFilestoreStorage`) with
`filestore_root=config.filestore_path`; media jobs resolve previews with
`ctx.storage.preview_path(resource_id, ...)` from local filestore (falling back to
original frames in places) and read originals with `ctx.storage.open_original(...)`
from Wasabi read-only. Current code has **no remote HTTP preview fetch and no
object-storage preview cache**.

**Locked production topology:**

- The main DigitalOcean app droplet (8 vCPU / 32 GB) runs ResourceSpace, MariaDB,
  `clip`, `faces`, reverse proxy and holds previews on its **single-attach** 1.5 TB DO
  Block Storage volume (for example `/srv/resourcespace/filestore`).
- The separate DigitalOcean CPU worker droplet (4 vCPU / 32 GB) runs local Ollama and
  may host action/worker processing. It **cannot mount** the app droplet's
  single-attach block volume.
- Therefore a `hmcc-worker` placed on the separate worker droplet cannot read previews
  from local `HMCC_FILESTORE_PATH`. A staging host that co-locates the worker with the
  app droplet so local previews happen to exist masks this production failure and
  **must not pass Step E**.

**Required decision/validation before sign-off:** choose, approve, implement/adapt if
needed, and validate one production-topology preview-access path. Status until then:
**PENDING — staging validation required (not executed locally)**. Do not silently
change the locked architecture; record the chosen option, tradeoffs, approval, any
code/config changes and staging evidence in row E0.

| Option | Production preview access | Changes / risks / staging validation |
| --- | --- | --- |
| **W1. Co-locate single `hmcc-worker` on main app droplet** (Ollama stays on separate worker droplet) | Worker reads local DO block previews read-only + Wasabi originals read-only; calls local Ollama on the separate internal worker droplet over the private network (`HMCC_OLLAMA_URL`/`HMCC_OLLAMA_ALLOWED_HOSTS`). | No remote preview code path required, but this is an explicit worker-placement decision to document/approve (does not move Ollama). Risk: CPU/RAM/disk contention with ResourceSpace/MariaDB/CLIP/faces on the 8 vCPU/32 GB droplet during analysis/backfill; staging must run the worker on the app droplet with the separate Ollama droplet and benchmark contention/throughput. Keep read-only mount/keys and local-only Ollama. |
| **W2. Split worker responsibilities** (analysis/face/duplicate worker on main app droplet with local previews; action worker on separate Ollama droplet) | Main worker uses local block previews; the separate action/worker still needs previews (current `suggest_actions` calls `preview_path` + `open_original`), so it also needs W3/W4 or another approved preview path. | Requires code/config support to select job types/roles per worker (current single container claims all `JOB_HANDLERS`); this is a code adaptation outside Task 15 and a required gate blocker/PENDING until implemented, reviewed and validated. Test each role and queue ownership. |
| **W3. Keep worker on separate worker droplet and add private authenticated HTTP preview fetch from app droplet** | Worker fetches previews from the app droplet over the private network/TLS (e.g. short-lived signed/token-gated preview endpoint streaming to tmpfs) and reads originals read-only from Wasabi. | Requires worker + ResourceSpace/plugin endpoint code, authentication/authorization/security review, private routing, TLS, size/timeout/retry limits and failure handling; code adaptation outside Task 15 is a required gate blocker/PENDING. Must prove no public exposure, no external transfer, previews still live on DO block volume, and that the worker never writes ResourceSpace files. |
| **W4. Store/serve preview cache in object storage for worker access** | Worker reads previews from an object-storage preview cache (e.g. Wasabi/other S3) read-only; originals remain Wasabi. | Changes the locked "previews local on DO block volume" architecture, backup/cost and privacy model; requires explicit architecture decision/approval and updated storage gate. Not assumed; must not be switched silently. Validate cache consistency, regeneration, egress/cost, deletion and backup implications. |

Other paths (for example a private NFS share from the app droplet) require the same
explicit decision, security review and staging validation; do not add infrastructure
silently.

**Staging topology required for Step E:** provision the staging main app droplet +
single-attach block volume **and** the separate 4 vCPU / 32 GB worker droplet with
local Ollama and **no app block-volume mount** (no NFS/shared preview emulation unless
it is the chosen, approved W-option being tested). Do not validate Step E on a
single-host/co-located setup that hides the separate-droplet constraint. If W1 is
chosen, record that placement decision and benchmark contention with the separate
Ollama droplet; if W2/W3/W4 is chosen, implement/review the required code adaptation
(outside Task 15) and validate from the separate worker droplet. Until a path is
chosen and implemented/validated, Step E **cannot pass** and the gate is blocked
(PENDING).

### 8.2 Read-only originals, config and other staging risks

Worker configuration (see `deploy/.env.example`): originals come from Wasabi via
`S3Storage` with **read-only** credentials (`HMCC_S3_ENDPOINT`, `HMCC_S3_BUCKET`,
`HMCC_S3_ACCESS_KEY`, `HMCC_S3_SECRET_KEY`, `HMCC_S3_PREFIX`); previews currently come
from `HMCC_FILESTORE_PATH` (read-only mount of DO block volume) / `HMCC_FILESTORE_SCRAMBLE_KEY`
only where the chosen W-option provides that local preview access; W2/W3/W4 require
the corresponding adaptation. The worker uses boto3 (`boto3==1.35.76` in the worker
image; no external AI). `hmcc_worker/storage.py` `S3Storage.open_original(resource_id)`
returns a streaming read-only body (callers copy it in chunks to the writable
scratch volume at `TMPDIR`, e.g. `/scratch`; optional `HMCC_MAX_ORIGINAL_BYTES`
caps size); `preview_path()` resolves previews from local filestore.

**Important staging checks/risks to settle in this step:**

- **Worker placement/preview access (E0):** resolve the required decision above on
  production-like staging (separate worker droplet without block-volume mount);
  record option, approval, code patch path/version and test output. This is a gate
  blocker/PENDING until resolved.
- **Key mapping:** `S3Storage._original_key()` uses `meta.get("s3_key")` if present,
  otherwise `HMCC_S3_PREFIX` + ResourceSpace scrambled original filename
  (`<ref>_<md5(ref+key)[:15]>.<ext>` or unscrambled `<ref>.<ext>`). Current
  `db.get_resource_metadata()` selects `file_extension`/`file_path`/`file_checksum`
  (not `s3_key`). Confirm the ResourceSpace plugin stores originals at exactly the key
  the worker computes, or record the required plugin/worker adaptation as a gate
  finding before signing off.
- **boto3 region:** `S3Storage` currently creates the boto3 client with
  `region_name="us-east-1"` hardcoded. Verify the staging boto3 call to Wasabi
  Singapore succeeds with the staged endpoint/credentials; if a region mismatch
  occurs, record it as a failing/pending issue that needs a worker config/code fix and
  retest. Do not bypass with credentials that are not read-only.
- **Read-only enforcement:** run the validator `--read-only` with the worker key and
  record List/Head/Get PASS and PUT/DELETE 403 probes PASS. Read-only GetObject is
  streamed/hashed by the validator (not buffered in memory); pass a higher `--timeout`
  (for example `--timeout 300`) when checking large originals. Review the Wasabi
  policy. Optionally, verify boto3 `put_object`/`delete_object` against a random
  `hmcc-storage-gate/` probe key raise AccessDenied — never delete an existing object.
- **Worker streaming/scratch capacity:** `S3Storage.open_original()` returns a
  streaming body and callers stream-copy originals in 1 MiB chunks into
  `TMPDIR` (compose mounts writable named volume `/scratch`; rootfs stays
  read-only). During staging verify large-original analysis does not buffer the
  whole original in RAM, `HMCC_MAX_ORIGINAL_BYTES` size failures surface as a
  clear permanent item failure/skip with temp cleanup, `/scratch` has adequate
  space for largest original/video + frames, and disk-full/timeouts are
  recovered by job timeout/stale reclaim.
- **Local endpoint privacy gate + DNS rebinding residual:** CLIP/faces/Ollama
  URLs are validated fail-closed: ambiguous numeric/hex/octal hosts rejected
  before DNS, every resolved address must be loopback/private or explicitly
  allowlisted, credentials/query/fragment rejected, environment proxies
  disabled, HTTP redirects rejected and TLS certificate verification enabled.
  **Residual TOCTOU/DNS-rebinding risk:** validation resolves the hostname and
  urllib resolves it again at connect time; a compromised/malicious DNS server
  could switch from a private to a public address between those steps. This is
  not fully pinned in this release: keep sidecar/Ollama names inside private
  Docker/private networks, avoid untrusted DNS for allowlisted hostnames and
  record the outbound-connection check in Step J (J1). IP pinning while
  preserving Host/TLS semantics is a future hardening follow-up.

### 8.3 Worker smoke test and media analysis

First prove original read-only access from the **separate worker droplet** (which has
no app preview block mount), and record that local previews are unavailable there
under current code (this is the E0 finding, not a pass):

```bash
# Precheck the worker's read-only key from the ResourceSpace container:
docker exec -e S3_ENDPOINT -e S3_REGION -e S3_BUCKET -e S3_ACCESS_KEY -e S3_SECRET_KEY \
  resourcespace11 php /tmp/validate_object_storage.php --read-only \
    --prefix original/ --key <wasabi-original-key> --timeout 300 --json \
    > /var/backups/hmcc/storage-gate-worker-ro.json

# Read original via S3Storage.open_original on the separate worker droplet (no app block mount):
docker compose -f deploy/docker-compose.worker.yml run --rm --no-deps hmcc-worker \
  python - <<'PY'
import hashlib, os, socket
from hmcc_worker.config import Config
from hmcc_worker import db
from hmcc_worker.storage import S3Storage

cfg = Config.from_env()
assert cfg.s3_bucket and cfg.s3_access_key and cfg.s3_secret_key, "S3 env missing"
conn = db.connect(cfg)
storage = S3Storage(
    filestore_root=cfg.filestore_path,
    scramble_key=cfg.filestore_scramble_key,
    evenspread=cfg.filestore_evenspread,
    metadata_provider=lambda rid: db.get_resource_metadata(conn, rid),
    bucket=cfg.s3_bucket,
    prefix=cfg.s3_prefix,
    endpoint_url=cfg.s3_endpoint,
    access_key=cfg.s3_access_key,
    secret_key=cfg.s3_secret_key,
)
rid = int(os.environ["HMCC_GATE_RESOURCE_REF"])
digest = hashlib.sha256()
total = 0
with storage.open_original(rid) as handle:
    while True:
        chunk = handle.read(1024 * 1024)
        if not chunk:
            break
        digest.update(chunk)
        total += len(chunk)
preview = storage.preview_path(rid, "scr")
print("worker_host", socket.gethostname())
print("original_bytes", total, "original_sha256", digest.hexdigest())
print("expected_key", storage._original_key(rid))
print("preview_path", preview, "preview_exists_locally", preview.is_file())
print("filestore_dir_exists", cfg.filestore_path.is_dir())
# Compare printed SHA-256 to the fixture/Wasabi object recorded in Step C/D.
# On the separate worker droplet without the app block mount, preview_exists_locally
# MUST be false under current code: record as E0 finding; current local-preview jobs
# fail until an approved W1/W2/W3/W4 path is implemented and validated.
PY
```

(If `HMCC_GATE_RESOURCE_REF` is required, export it for the test command; never print
credentials. For W1 co-located worker on the app droplet, run the same snippet there
with the read-only block mount and record the separate Ollama droplet endpoint; for
W3/W2/W4, run the adapted worker test from the separate worker droplet and verify the
preview fetched via the approved path.)

After the approved E0 path is in place, run media analysis against a disposable
staging item using the real worker job pipeline on the production-like topology (for
example enqueue/run `analyze_item`, `detect_faces_item`, `group_duplicates`,
`suggest_actions` or use the staging review flow; inspect `hmcc_job`
results/`analysis_state` and worker logs). Confirm:

- worker reads originals from Wasabi using only the read-only key (no write/delete to
  Wasabi occurs) and reads previews via the approved E0 path — local block mount only
  for approved W1 co-location, or authenticated private fetch/cache for W2/W3/W4;
  previews remain on DO block volume, not silently moved to object storage;
- `clip`/`faces` sidecars and Ollama calls stay on local/private endpoints (no
  external AI requests); `HMCC_OLLAMA_ALLOWED_HOSTS` contains only private hostnames;
- analysis completes (or records expected HEIC/RAW/video limitations) and job/audit
  state is as designed; logs contain no secrets;
- test worker behaviour if Wasabi is unreachable/read-only key invalid on staging
  (job fails/retries with visible error, never writes/deletes originals, never leaks
  credentials) and, for W3/W4, preview-fetch failure/timeout behaviour.

**Pass criteria E:** E0 worker placement/preview-access decision is documented,
approved and validated on production-like staging (separate worker droplet with no
app block-volume mount; W1 co-location only if explicitly chosen/approved with
separate Ollama droplet and contention benchmark; W2/W3/W4 code adaptations
implemented/reviewed/validated; no co-located staging shortcut); read-only key passes
validator read-only incl. denial probes; `S3Storage.open_original` returns
byte-identical original (SHA-256 matches fixture) from production-topology worker;
preview access works via the approved E0 path and previews remain local on the DO block
volume; key mapping and boto3 region verified and recorded; media analysis succeeds
on local/private sidecars/Ollama with no external AI; failure handling recorded.

---

## 9. Step F — Delete rejected/quarantined resource removes Wasabi object

Use a disposable staging resource only (never a production original):

1. Upload/create a disposable test item in a staging event, reject it, and run the
   normal staging quarantine purge path (`scripts/hmcc_cron.php` or the equivalent
   approved test trigger) or an admin/core `delete_resource()` test on the disposable
   resource — follow the production purge semantics (`hmcc_cron.php` uses core
   `delete_resource()` after quarantine retention; record which path was used).
2. Before delete: record the Wasabi object key(s)/prefix and local preview/cache paths,
   verify existing object in Wasabi with HEAD/list and local preview on DO block volume.
3. After delete: verify ResourceSpace DB row/related rows removed by core, the Wasabi
   object at the original key is gone (HTTP 404 via validator read-only or list shows
   no active object), no orphan active object under the resource's key/prefix, and
   local previews/thumbnails/temp/cache files removed. If the plugin creates additional
   derived objects in Wasabi (e.g. originals/versions), verify all are handled; if
   versioning/object lock keeps noncurrent versions, document the expected version
   state and retention/billing (a delete marker is not an active orphan).
4. Record `hmcc_audit`/resource audit entry for the purge and confirm B2 backup
   behaviour separately (B2 retains its historical copy by design; that is not a
   Wasabi orphan and deletion from B2 requires deliberate policy).
5. Re-run delete/cleanup (idempotency) and verify no errors; check staging logs for
   secret leakage.

```bash
# Evidence examples:
# Before delete: list/head object (read-only key / rclone), record local preview paths.
# After confirming the staging quarantine contains only the disposable test item:
# hmcc_cron.php has no --dry-run flag; it purges only eligible expired rejected items.
docker cp scripts/hmcc_cron.php resourcespace11:/tmp/hmcc_cron.php
docker exec -w /var/www/resourcespace resourcespace11 php /tmp/hmcc_cron.php
# After delete: expect no active object / 404 and no local preview files:
rclone lsf wasabi:$WASABI_BUCKET --files-only --recursive | grep -F '<deleted-key>' || true
find /srv/resourcespace/filestore -path '*<resource-ref>*' -type f
# SQL check (staging only): confirm resource row is gone and audit entry exists.
```

**Pass criteria F:** deleting the rejected/quarantined disposable resource removes its
active Wasabi object (no orphan active object; versioning implications recorded) and
cleans local previews/cache; audit recorded; no production data used.

---

## 10. Step G — Backup Wasabi → B2 and restore verification

Use staging Wasabi and staging B2 buckets and a dedicated staging backup env file.
See [`scripts/backup.sh`](../scripts/backup.sh) (nightly DB dump + `rclone copy
--checksum` originals; never deletes B2) and [`scripts/restore_smoke.sh`](../scripts/restore_smoke.sh).

### 10.1 Backup sync

1. Configure root-only `/etc/hmcc/rclone.conf` (mode 600) with a Wasabi **read-only**
   remote (`WASABI_REMOTE=wasabi`, `WASABI_BUCKET=<staging-bucket>`) and a B2 application
   key limited to the backup bucket (`B2_REMOTE=b2`, `B2_BUCKET=<staging-backup>`).
   Store the age recipient/identity securely (identity not next to backups); fill
   `/etc/hmcc/backup.env` (mode 600) per `deploy/.env.example`.
2. Run backup dry-run and then a real backup on staging (with staging DB/originals):

```bash
set -a; . /etc/hmcc/backup.env; set +a
/srv/hmcc/scripts/backup.sh --dry-run
/srv/hmcc/scripts/backup.sh
```

3. Verify: encrypted DB archive exists in B2 under `hmcc-backups/db/`, starts with age
   format, decrypts with the age identity and is non-empty. Verify decrypt + gzip
   integrity by streaming to `gzip -t` without writing a plaintext file; never print
   secrets. Verify originals copied to B2 under
   `$ORIGINALS_PREFIX` (default `hmcc-originals`) with matching counts and checksums;
   record duration, bytes, RPO, files count. Example:

```bash
rclone size wasabi:$WASABI_BUCKET
rclone size b2:$B2_BUCKET/$ORIGINALS_PREFIX
rclone check wasabi:$WASABI_BUCKET b2:$B2_BUCKET/$ORIGINALS_PREFIX --checksum --one-way
rclone lsf b2:$B2_BUCKET/hmcc-backups/db --files-only | tail
# Verify decryption and gzip integrity by streaming; no plaintext temp file is written:
age -d -i /etc/hmcc/age-identity.txt /tmp/staging-db.age | gzip -t
# If inspecting a prefix is needed, stream only the first bytes (no temp file):
age -d -i /etc/hmcc/age-identity.txt /tmp/staging-db.age | head -c 64; echo
# If any temporary plaintext is ever unavoidable, use `umask 077`, a private temp dir
# and a trap to remove it on every exit; prefer the streaming checks above.
```

4. Confirm no `rclone sync`/delete ran against B2 and re-running backup is append-only/
   checksum-based.

### 10.2 Restore from B2

Restore into a **fresh MinIO** on staging loopback (`http://127.0.0.1:9000`, test
bucket) **or** a separate disposable Wasabi test bucket (never directly overwrite the
production bucket). Then run:

- Restore object copy from B2 to fresh target with checksum verification; verify
  sample/all object counts and SHA-256 against fixtures/Wasabi source; validate target
  with validator read-only (or write/read on disposable test key). Record time and
  any checksum mismatch (must be zero).
- Restore ResourceSpace DB:
  - encrypted dump smoke drill via `scripts/restore_smoke.sh` (temporary database,
    auto-dropped; document expected resource count from staging):
    ```bash
    set -a; . /etc/hmcc/backup.env; set +a
    EXPECTED_RESOURCE_COUNT=<staging-count> \
      /srv/hmcc/scripts/restore_smoke.sh /var/backups/hmcc/db/hmcc-db-<timestamp>.sql.gz.age
    ```
  - full-style restore rehearsal on a fresh staging MariaDB/ResourceSpace instance:
    import the dump, point staging ResourceSpace at restored DB + restored object
    storage bucket, deploy plugin/worker, and verify search, preview generation
    (on local block volume), original download SHA-256, worker read-only original
    read and analysis via the approved Step E worker placement/preview-access path.
    Record RPO/RTO and any manual steps.
- Document the **quarterly restore drill** requirement in the runbook/ops calendar:
  restore latest encrypted DB dump (temp DB) + sample/all B2→fresh storage restore,
  verify search/previews/downloads, record RPO/RTO, owner and evidence path; repeat
  after backup config changes. Target RPO: nightly DB dump + append-only Wasabi→B2
  copy; target RTO: one working day for a small team (verify in drill).

**Pass criteria G:** `scripts/backup.sh` succeeds on staging; B2 counts/checksums match
Wasabi originals; DB archive encrypted/restorable; B2 restore into fresh MinIO/separate
Wasabi test bucket is checksum-clean; DB + storage restore verifies search, previews
and byte-identical downloads; quarterly drill documented.

---

## 11. Step H — 11 TB sizing, bandwidth and latency smoke

Measure on the staging droplet (Singapore → Wasabi Singapore) and record actual
numbers in the evidence table. No external network/S3 calls were made locally for
this document; all rows remain PENDING.

1. **Small-object latency:** run the validator app-key write-mode probe repeatedly
   (e.g. 20 runs) and record each operation's `latency_ms` distribution (p50/p95/max)
   for Put/Head/Get/List/Delete; record request IDs and staging date.
2. **Throughput/object sizes:** upload/download a range of representative object sizes
   (e.g. 5 MB, 50 MB, 100 MB, 500 MB, 1 GB, larger video/RAW as available) from the
   staging droplet using the ResourceSpace upload path/rclone/plugin; record MB/s or
   MiB/s, wall time, retries/failures, and whether multipart/streaming works. Verify
   S3 single-PUT vs multipart thresholds and Wasabi/plugin limits: test at least one
   object above the plugin's multipart threshold and (if feasible) near the maximum
   expected single RAW/video size. Record any `EntityTooLarge`, timeout, PHP/Apache
   upload limits (`upload_max_filesize`, `post_max_size`, timeout) or memory limits
   encountered.
3. **11 TB calculation/time budget:** record measured sustained throughput and compute
   time budgets for initial full migration and monthly growth. Example formula
   (placeholders, replace with measured numbers):
   - 11 TB decimal = 11,000,000 MB ≈ 10.0 TiB; budget 12 TB with growth (~12–13 TB
     decimal depending on TB/TiB display).
   - Time ≈ `11 TB × 8 bits/byte ÷ measured throughput` (e.g. a hypothetical 100 Mbps
     gives ~10.2 days; 500 Mbps ~2.0 days; 1 Gbps ~1.0 day) — **do not use these as
     measured results**; record actual throughput and projected hours/days, off-peak
     batching, resumability/retry and bandwidth limits (DO transfer pool/overage,
     Wasabi fair-use egress ≤ stored volume, B2 free egress up to 3× stored).
4. **Disk/DB/vector sizing:** after a representative staging import/event, measure
   local preview/cache bytes vs originals, MariaDB size + indexes, face embeddings
   (~5–7M rows at ~1M resources), CLIP vectors, audit/job growth; confirm 1.5 TB DO
   block preview volume headroom and boot/DB disk plan (DB may exceed included boot
   SSD at upper file counts; monitor/resize before backfill). Record disk use and
   growth projections for 11 TB/12 TB.
5. **Cost implications:** record actual Wasabi/B2 usage and projected monthly cost
   (Wasabi ~$7.99/TB-mo; 11 TB ≈ $88, 12 TB ≈ $96; 90-day minimum/early-delete
   billing; B2 ~$6.95/TB-mo; 11 TB ≈ $76, 12 TB ≈ $83; no external AI cost; optional
   monitoring/GPU batch). Compare with architecture estimate ~$750–$770/mo and record
   any variance (preview volume expansion, request/egress fair use, DB disk upgrade).

**Measured numbers placeholder table** (to be filled on staging; all PENDING):

| Metric | Target / expected | Command / method | Measured (PENDING) | Date | Witness | Evidence path |
| --- | --- | --- | --- | --- | --- | --- |
| Validator small-op latency p50/p95 | Record baseline; acceptable interactive latency | validator write-mode ×20 JSON | PENDING — staging validation required (not executed locally) | PENDING | PENDING | PENDING |
| Upload throughput (staging DO SG → Wasabi SG) | Measure MB/s; capacity/time budget acceptable | RS upload / rclone timed | PENDING — staging validation required (not executed locally) | PENDING | PENDING | PENDING |
| Download throughput (Wasabi SG → staging DO) | Measure MB/s | RS download/validator timed | PENDING — staging validation required (not executed locally) | PENDING | PENDING | PENDING |
| Multipart / max object size test | Large video/RAW upload succeeds | RS plugin/rclone >100 MB / >1 GB test | PENDING — staging validation required (not executed locally) | PENDING | PENDING | PENDING |
| 11 TB initial migration time budget | Projected days at measured throughput, resumable | formula + measured throughput | PENDING — staging validation required (not executed locally) | PENDING | PENDING | PENDING |
| Monthly growth / cost | ~1–2 GB+/month growth; budget ~$750–$770/mo | staging usage + calculator | PENDING — staging validation required (not executed locally) | PENDING | PENDING | PENDING |
| Preview volume / DB+vector disk | 1.5 TB block headroom; DB/vector disk monitored | `du`/`df`/DB table sizes after sample event | PENDING — staging validation required (not executed locally) | PENDING | PENDING | PENDING |

**Pass criteria H:** representative latency/throughput/large-object/multipart tests
pass or documented limits have an approved workflow; 11 TB migration time/cost and
disk/DB capacity are measured and accepted; cost variance documented.

---

## 12. Step I — Cloudflare Free upload path (~100 MB proxy limit)

Cloudflare Free/Pro proxied requests have a request-body limit of **~100 MB**; large
RAW/video uploads through the proxied hostname can fail (413 or connection/error) or
hit origin PHP/Apache limits. Validate and document the production path (keep the main
app behind Cloudflare proxy/WAF; do not simply expose the main host unproxied):

1. Configure staging DNS: main host proxied (orange cloud, TLS Full (strict)); a
   separate upload hostname either **DNS-only** (grey cloud, dedicated vhost/limited
   purpose with TLS via origin/Let's Encrypt and firewall allow-list) or implement a
   **resumable/chunked upload** path through the proxied host if the integration/plugin
   supports it. If chunked upload is not supported by ResourceSpace/integration, record
   that and use the DNS-only upload hostname path with firewall restrictions.
2. Set and verify origin upload limits to match the largest expected file
   (`upload_max_filesize`, `post_max_size`, `max_execution_time`, proxy
   `client_max_body_size`/Apache limits, memory/timeouts); restart services.
3. Test uploads near/below and above 100 MB (e.g. ~50 MB, ~90 MB, ~100 MB, ~150 MB,
   representative large RAW/MP4) through:
   - proxied hostname (record success/failure/status/time/size);
   - direct DNS-only upload hostname (record success/status/time/TLS cert);
   - chunked/resumable path if implemented (record chunk size/retry/resume).
4. Verify WAF/TLS/firewall: WAF managed rules do not block legitimate uploads;
   TLS mode Full (strict)/origin cert valid; origin firewall allows 80/443 only from
   Cloudflare (for proxied host) or restricted maintainer/client addresses for the
   DNS-only upload host (do not open admin/DB/SSH ports); test direct access to origin
   IP is blocked; no public Wasabi bucket/CORS bypass; record Cloudflare settings and
   test results.

**Pass criteria I:** uploads larger than ~100 MB succeed reliably via an approved
path (DNS-only restricted upload hostname and/or chunked/resumable upload) with
TLS/WAF/origin firewall verified; limits and operational steps documented; if no
large-upload path works, gate FAILS / STOP until resolved.

---

## 13. Step J — Security, privacy, compliance, errors and rollback gates

- [ ] **No external AI + endpoint privacy gate:** verify worker env
      `HMCC_OLLAMA_ALLOWED_HOSTS`/`HMCC_CLIP_ALLOWED_HOSTS`/`HMCC_FACES_ALLOWED_HOSTS`
      and URLs point only to local/private hosts (fail-closed validation rejects
      public/ambiguous endpoints, proxies and redirects; TLS verified); inspect
      staging outbound connections/logs during analysis (no OpenAI/Workers
      AI/external LLM calls); record the documented DNS-rebinding/TOCTOU residual
      and that service names use private networks/untrusted DNS is not used; no
      API keys for external AI in configs; previews/frames stay within staging
      infrastructure; record evidence.
- [ ] **Worker read-only:** validator `--read-only` PASS including PUT/DELETE 403
      probes; Wasabi key policy limited to ListBucket/GetObject; app key separate;
      backup key separate/read-only; record key IDs (never secrets).
- [ ] **Secrets hygiene and rotation:** env/rclone/age files mode 600 outside git;
      no secrets in repo, logs, JSON evidence, command lines or shell history; test
      rotation runbook on staging (create new key → update env → restart service →
      verify → revoke old key → verify old key fails) for worker and app keys; record
      rotation result; verify validator redacts secrets and strips authorization
      headers from output.
- [ ] **Audit/logging:** confirm ResourceSpace access/audit logs, plugin `hmcc_audit`
      purge/action records, worker job logs, backup logs and Cloudflare/Wasabi access
      visibility; confirm logs avoid secrets, embeddings and unnecessary personal data;
      record retention/access controls.
- [ ] **InsightFace licensing gate:** InsightFace `buffalo_l` is non-commercial unless
      covered by a Montala support/hosting contract or commercial InsightFace license;
      face features remain disabled in production until this is confirmed in writing.
      Record license status/evidence and keep gate open until cleared.
- [ ] **PDPO / cross-border data handling:** Wasabi Singapore originals and Backblaze
      B2 (US/EU) backup must be reviewed against church data-residency/PDPO policy;
      document approval/conditions (including personal data in images/faces/tags,
      B2 at-rest encryption/access controls, access/retention/deletion request process
      and cross-border transfer basis). No approval = gate not signed.
- [ ] **Error handling / failure injection / rollback:** on staging, test upload failure
      when Wasabi is unreachable/invalid key (user sees clear error; no false-success
      resource; no orphan local original; retry works without duplicate objects) and
      worker read failure (job fails/retries visibly; no external AI; no writes).
      Document rollback: disable/remove integration plugin/config, stop worker, keep
      originals intact in Wasabi/local backups, restore prior config/image; if gate
      fails before migration, stop and record fallback decision (§11); never silently
      switch architecture or AI providers. Re-test after any fix.
- [ ] **Least privilege / firewall / TLS:** no public bucket/CORS, TLS strict, Cloudflare
      WAF/origin firewall as Step I, SSH restricted, no production secrets on staging,
      staging credentials revoked/deleted after gate with evidence.

**Pass criteria J:** all security/privacy/compliance/rollback items have attached
evidence and named approvals; no critical open issue; licensing and PDPO sign-offs
recorded before production migration.

---

## 14. Local static and offline verification results (not staging evidence)

These local checks were actually run on 2026-12-19 while writing this gate and
re-verified after the review hardening changes. They verify the validator script and
docs only; **they do not execute any staging, Wasabi, S3, DO or B2 validation and do
not satisfy the gate.** All real staging rows above remain PENDING. The demo
database/config and ResourceSpace core were not modified.

Environment: host has no `php` binary; Docker container `resourcespace11` runs
**PHP 8.5.12 (cli)** with `curl`, `openssl`, `hash`, `json`, `SimpleXML` loaded.
The validator was copied to `/tmp` inside the container for local testing (removed
after tests); a loopback-only synthetic mock HTTP server was used briefly on
`127.0.0.1` inside the container to exercise HTTP plumbing and then stopped/removed.
No external network/S3/Wasabi calls were made.

| Local check | Command (inside `resourcespace11` unless noted) | Result |
| --- | --- | --- |
| PHP syntax lint | `php -l /tmp/validate_object_storage.php` | PASS — no syntax errors |
| Help output | `php /tmp/validate_object_storage.php --help` | PASS — exit 0, help documents PHP >= 8.1, env-only secrets, streaming read-only GET/timeout, loopback policy, ambient proxy disabled, options, examples |
| Offline self-test (no network) | `php /tmp/validate_object_storage.php --self-test` | PASS — exit 0, 21/21 checks PASS: AWS SigV4 GET Object and ListObjects public vectors, URI/query encoding, PHP >= 8.1/curl/hash checks, config env/CLI parsing, secret/UTF-8 redaction, external HTTP and loopback look-alike (`127.example.com`) rejection, missing-config failure, read-only key/prefix rules, virtual loopback rejection, credential CLI flag rejection |
| Missing-config fail | `php /tmp/validate_object_storage.php --dry-run` (no S3 env) | PASS — exit 2, lists missing `S3_ENDPOINT/S3_REGION/S3_BUCKET/S3_ACCESS_KEY/S3_SECRET_KEY` |
| External HTTP rejection | `php /tmp/validate_object_storage.php --dry-run` with `S3_ENDPOINT=http://s3.ap-southeast-1.wasabisys.com` and with `http://127.example.com:9000` | PASS — exit 2, plain HTTP rejected for non-loopback and look-alike hostname |
| Dry-run redaction/config | `php /tmp/validate_object_storage.php --dry-run --prefix test-gate/ --json` with dummy env | PASS — exit 0, JSON config has only `present (redacted)` for credentials, key/prefix planned, no network |
| Read-only requires key/prefix | `php /tmp/validate_object_storage.php --read-only --dry-run` with dummy env | PASS — exit 2, requires `--key` or `--prefix` |
| Synthetic loopback mock only (not S3/staging) | `php /tmp/validate_object_storage.php --prefix synthetic-local-test --json` against `http://127.0.0.1:18080` mock, with `HTTP_PROXY`/`HTTPS_PROXY`/`ALL_PROXY` set to a closed loopback port | PASS — exit 0, 8 ops/9 checks (Put/Head/Get SHA-256/Range/List/Delete/post-delete 404); ambient proxies ignored; clearly synthetic local only |
| Synthetic loopback mock `--keep` | same mock with `--prefix original --keep` | PASS — exit 0, 5 ops/7 checks, retained key/note reported, no delete |
| Synthetic loopback mock read-only (prefix discovery) | same mock `--read-only --prefix original/` with mock read-only key | PASS — exit 0, 5 ops/6 checks (`list_xml_parsed`, `discovered_key`, `head_content_length_present`, `get_length_matches_head`, `read_only_put_denied`, `read_only_delete_denied`); GetObject streamed/hashed (`streamed_hash=sha256`, bytes match) incl. PUT/DELETE 403 probes |
| Synthetic loopback mock read-only (`--key` given) | same mock `--read-only --prefix original/ --key <discovered-key>` | PASS — exit 0, 5 ops/5 checks (no `discovered_key`) incl. PUT/DELETE 403 probes |
| Synthetic loopback mock writable-key negative | same mock `--read-only --prefix original/` with mock writable key | PASS — exit 1, ops include `ReadOnlyPutDeniedProbe` HTTP 200 FAIL, `read_only_put_denied` FAIL with CRITICAL probe-object message and key-rotation guidance; script does not delete in read-only mode |
| Synthetic loopback mock ambiguous PUT cleanup | mock mode returns HTTP 504 after storing probe payload | PASS — exit 1, `put_ambiguous=true`, `cleanup_attempted=true`, `cleanup_ok=true`, `cleanup_reason=ambiguous_put`, ops `PutObject` 504 + `CleanupDeleteObject` 204; mock store empty afterward |
| Synthetic loopback mock `--keep` early failure | mock mode returns HTTP 500 on PUT with `--keep` | PASS — exit 1, ops `PutObject` 500 only; `retained_key` and keep note reported early; no cleanup attempted |

Pending staging list (all **PENDING — staging validation required (not executed
locally)**): every item in Steps A–J and every evidence row in §15, including real
Wasabi bucket/key setup, ResourceSpace 11 + `s3_storage`/`s3fs` integration validation
and plugin patch, upload/preview/download, **worker placement/preview-access decision
and production-topology validation**, delete checks, B2 backup/restore, 11 TB
sizing/latency, Cloudflare large-upload path, and security/privacy/licensing/PDPO
sign-off.

---

## 15. Evidence record templates (all rows PENDING)

### 15.1 Environment and staging record

Fill on staging; do not write secret values. Status: **PENDING — staging validation
required (not executed locally)**.

| Field | Value (PENDING) |
| --- | --- |
| Gate status | **PENDING — staging validation required (not executed locally)** |
| Date / UTC time | PENDING |
| Environment / staging hostname | PENDING |
| Droplet region/size | PENDING (DO Singapore; production-like 8 vCPU/32 GB) |
| OS / Docker / Compose versions | PENDING |
| ResourceSpace version / PHP version | PENDING (local container known PHP 8.5.12; staging PENDING) |
| Integration option (A s3_storage / B s3fs / C equivalent) | PENDING |
| Plugin/adaptation source, commit/patch path | PENDING |
| Proof no core/official plugin modified | PENDING (diff/checksum path) |
| Staging topology (main app droplet + block volume + separate 4 vCPU/32 GB Ollama worker droplet with no block mount) | PENDING |
| Worker placement/preview-access decision (Step E: W1/W2/W3/W4 or approved alternative) | PENDING |
| Worker/plugin adaptation patch/version (if W2/W3/W4 or other code change) | PENDING |
| Wasabi bucket / region / endpoint | PENDING (`ap-southeast-1`, `https://s3.ap-southeast-1.wasabisys.com`) |
| Addressing style (path/virtual) | PENDING |
| Originals prefix / key mapping rule | PENDING |
| Bucket privacy / versioning / object lock / lifecycle / 90-day min | PENDING |
| App key ID (not secret) / worker key ID (not secret) | PENDING |
| B2 backup bucket / rclone remote names | PENDING |
| DO block volume mount / size / previews path | PENDING |
| Cloudflare zone / proxied host / upload host path | PENDING |
| Age recipient/key storage location (not private key) | PENDING |
| Witnesses (names/roles) | PENDING |

### 15.2 Staging evidence log

Every row is initially **PENDING — staging validation required (not executed
locally)**. Add rows for additional tests as needed; attach command output, JSON
evidence files, screenshots/log excerpts (secrets redacted) under the evidence path.

| ID | Gate check | Date | Environment | Bucket | Version / integration | Command / evidence artifact | Result | Latency / measured | Witness | Evidence path |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| A1 | Wasabi SG bucket private; region/endpoint; versioning/object lock/lifecycle/90-day min recorded; CORS not needed; TLS | PENDING | PENDING | PENDING | PENDING | PENDING | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| A2 | Separate app key least-privilege; validator write-mode PASS | PENDING | PENDING | PENDING | PENDING | `validate_object_storage.php` (app key) JSON | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| A3 | Separate worker read-only key; validator `--read-only` PASS incl. PUT/DELETE 403 | PENDING | PENDING | PENDING | PENDING | `validate_object_storage.php --read-only` JSON | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| B1 | RS11 production-like staging stack on DO droplet + block volume + chosen Wasabi integration + separate 4 vCPU/32 GB Ollama worker droplet (no app block mount) | PENDING | PENDING | PENDING | PENDING | staging deploy/topology notes; patch path | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| B2 | Originals in Wasabi, previews/renditions local on DO block; no core/official plugin modifications | PENDING | PENDING | PENDING | PENDING | find/list/diff output | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| B3 | Staging topology mirrors locked production: separate worker droplet without app block-volume mount (co-located host does not qualify) | PENDING | PENDING | PENDING | PENDING | host/mount/network evidence | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| C1 | JPG upload: original Wasabi key/checksum/metadata; preview local | PENDING | PENDING | PENDING | PENDING | RS upload + validator read-only JSON + SQL/files | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| C2 | HEIC upload: original Wasabi; preview limitation recorded | PENDING | PENDING | PENDING | PENDING | RS upload + preview check/log | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| C3 | RAW upload: original Wasabi; preview limitation recorded | PENDING | PENDING | PENDING | PENDING | RS upload + preview check/log | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| C4 | MP4 upload: original Wasabi; preview/frames generated locally | PENDING | PENDING | PENDING | PENDING | RS upload + preview/worker logs | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| C5 | Object key mapping, metadata, size/SHA-256 match; no persisted local original | PENDING | PENDING | PENDING | PENDING | SQL + validator JSON + find | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| D1 | Download JPG via RS returns byte-identical original (SHA-256) | PENDING | PENDING | PENDING | PENDING | download + `sha256sum` output | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| D2 | Download HEIC/RAW/MP4 via RS returns byte-identical originals (SHA-256) | PENDING | PENDING | PENDING | PENDING | download + `sha256sum` output | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| E0 | Worker placement/preview-access decision (W1 co-located worker + remote Ollama / W2 split roles / W3 private authenticated HTTP preview fetch / W4 approved object preview cache) approved, implemented/adapted if needed, and validated on production-like topology; current local-preview path fails on separate worker droplet without block mount | PENDING | PENDING | PENDING | PENDING | decision record + topology + code adaptation (if any) + tests | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| E1 | Worker read-only original access from Wasabi (`S3Storage.open_original`, streamed SHA-256 matches fixture) from production-topology worker; preview access works via approved E0 path (not local block mount on separate worker) | PENDING | PENDING | PENDING | PENDING | worker snippet output + paths/patch | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| E2 | Worker key cannot upload/delete (403); key policy verified | PENDING | PENDING | PENDING | PENDING | validator `--read-only` JSON | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| E3 | Media analysis (CLIP/faces/duplicate/action) on production-like topology uses approved E0 preview path + Wasabi original read-only; no external AI | PENDING | PENDING | PENDING | PENDING | `hmcc_job`/logs/network check | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| F1 | Delete rejected/quarantined disposable resource via core delete removes Wasabi object + local previews/cache; no orphan; audit | PENDING | PENDING | PENDING | PENDING | before/after listing/HEAD + find + audit/SQL | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| G1 | `scripts/backup.sh` Wasabi→B2 checksum/count/duration; DB archive encrypted uploaded | PENDING | PENDING | PENDING | PENDING | backup.sh log + rclone size/check | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| G2 | `scripts/restore_smoke.sh` restores encrypted DB dump temp DB | PENDING | PENDING | PENDING | PENDING | restore_smoke output | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| G3 | B2 restore to fresh MinIO/separate Wasabi test bucket checksum-clean; DB+object restore verifies search/previews/downloads | PENDING | PENDING | PENDING | PENDING | restore logs + validator/download hashes | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| G4 | Quarterly restore drill scheduled/owner recorded | PENDING | PENDING | PENDING | PENDING | runbook/cron/ops record | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| H1 | Small-object latency smoke (p50/p95) recorded | PENDING | PENDING | PENDING | PENDING | validator JSON ×20 | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| H2 | Upload/download throughput, multipart/object-size limits measured | PENDING | PENDING | PENDING | PENDING | timed large-file tests | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| H3 | 11 TB migration time budget, DB/vector/preview disk, cost implications recorded | PENDING | PENDING | PENDING | PENDING | sizing worksheet + bills/calculator | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| I1 | Proxied hostname upload below/above ~100 MB behavior recorded | PENDING | PENDING | PENDING | PENDING | upload test status/time | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| I2 | Direct DNS-only upload hostname or resumable/chunked large upload verified | PENDING | PENDING | PENDING | PENDING | upload test + TLS status | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| I3 | Cloudflare WAF/TLS Full (strict), origin firewall, PHP/Apache upload limits verified | PENDING | PENDING | PENDING | PENDING | config/screenshot/blocked-IP test | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| J1 | No external AI; worker only local/private Ollama/sidecars | PENDING | PENDING | PENDING | PENDING | env review + outbound/log check | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| J2 | Secrets hygiene/rotation/least privilege/audit verified; no secrets in logs/evidence | PENDING | PENDING | PENDING | PENDING | rotation test + grep/redaction check | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| J3 | InsightFace `buffalo_l` licensing gate signed/cleared | PENDING | PENDING | PENDING | PENDING | license/contract evidence | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| J4 | PDPO/cross-border (Wasabi SG + B2 US/EU) approval recorded | PENDING | PENDING | PENDING | PENDING | signed privacy review | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| J5 | Error handling/failure injection/rollback tested | PENDING | PENDING | PENDING | PENDING | failure test logs + rollback record | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |
| K1 | Final gate decision and witness sign-off (PASS/FAIL/fallback) | PENDING | PENDING | PENDING | PENDING | sign-off record | **PENDING — staging validation required (not executed locally)** | PENDING | PENDING | PENDING |

### 15.3 Measured numbers placeholder

See §11 measured numbers table; every measured cell is PENDING until staging runs.
Attach raw JSON/logs under the evidence path and keep secrets excluded.

---

## 16. Sign-off criteria and decision tree

### 16.1 Sign-off criteria (all required)

1. Every required row in §15.2 is marked PASS (or an explicitly accepted, documented
   non-critical limitation with FILM/owner approval) with command output/evidence path,
   measured latency/throughput where applicable, and a named witness.
2. ResourceSpace 11 staging option (A `s3_storage` adaptation, B `s3fs`, or approved C)
   is reproducible: exact plugin/patch/config recorded; **core and official plugins
   unmodified**; originals in Wasabi; previews on DO block volume.
3. **Worker placement/preview-access gate (E0/B3) resolved:** staging mirrors locked
   production topology (main app droplet + single-attach DO block previews + separate
   4 vCPU/32 GB worker droplet without block mount); chosen W1/W2/W3/W4 or alternative
   path documented, approved, implemented/adapted if needed (W2/W3/W4 code changes
   reviewed/tested) and validated from the production-like worker placement. A
   co-located staging shortcut cannot satisfy this item.
4. Validator app-key write-mode PASS and worker read-only mode PASS including PUT/
   DELETE 403; download originals byte-identical (SHA-256); delete leaves no active
   Wasabi orphan and cleans local previews/cache.
5. Backup/restore (`scripts/backup.sh`, `scripts/restore_smoke.sh`, B2 restore to fresh
   MinIO/separate bucket, full verification of search/previews/downloads) passes;
   quarterly drill documented.
6. 11 TB sizing/latency/throughput/multipart/cost and DB/vector/preview disk measured
   and accepted; Cloudflare large-upload path validated; WAF/TLS/origin firewall and
   PHP/Apache limits validated.
7. Security/privacy gates: no external AI, worker read-only, least-privilege keys and
   rotation, audit, InsightFace licensing cleared, PDPO/cross-border approval recorded,
   error/rollback tested.
8. Sign-off block completed by operations maintainer + FILM lead + privacy/PDPO owner
   (+ ResourceSpace admin as applicable), with witnesses and decision date.

### 16.2 Decision tree

```
Start: gate not passed; 11 TB migration blocked.
  |
  +-- Are local static/offline checks done? (yes, documented §14; not staging proof)
  |
  +-- Run Step A (Wasabi SG private bucket + separate keys + validator probes)
  |     +-- Fail -> fix bucket/policy/keys/TLS and retest (no migration)
  |
  +-- Run Step B: validate integration option on RS 11 staging
  |     +-- Option A (adapted community s3_storage) passes? -> continue C-J
  |     +-- else Option B (s3fs route, previews local) passes? -> continue C-J
  |     +-- else approved Option C equivalent passes? -> continue C-J
  |     +-- none pass -> GATE FAIL: STOP migration; record fallback decision
  |         (dedicated-server benchmark §17 or revised storage §17.1) and obtain
  |         explicit approval before any architecture change; never silently switch.
  |
  +-- Run C (upload formats/previews), D (download SHA-256), E (worker placement/
  |     preview-access decision E0 + read-only/analysis), F (delete/disposable),
  |     G (backup/restore), H (11 TB smoke), I (Cloudflare large upload),
  |     J (security/privacy/licensing/PDPO/rollback)
  |     +-- For E/B3: staging must include separate 4 vCPU/32 GB Ollama worker
  |         droplet with no app block-volume mount. Current worker local-preview path
  |         fails there -> choose/approve/implement/validate W1/W2/W3/W4 (or alternative)
  |         before E can pass. W2/W3/W4 remote preview code changes outside Task 15 are
  |         required gate blockers/PENDING until implemented, reviewed and tested.
  |     +-- Any critical fail -> fix/integrate and retest on staging; STOP migration
  |         until all pass; if unfixable -> GATE FAIL + fallback decision §17.
  |
  +-- All rows PASS + witnesses + sign-off block complete
        -> Gate PASS; update architecture/runbook with measured results & decisions;
           only then schedule 11 TB migration with verified backups and rollback plan.
```

**Gate decision block (PENDING — staging validation required, not executed locally):**

| Field | Value |
| --- | --- |
| Decision | PENDING (PASS / FAIL / FAIL→fallback) |
| Date | PENDING |
| Staging environment / bucket / integration version | PENDING |
| Evidence bundle path (restricted, no secrets) | PENDING |
| Operations maintainer sign-off/date | PENDING |
| FILM lead sign-off/date | PENDING |
| Privacy/PDPO owner sign-off/date | PENDING |
| ResourceSpace admin sign-off/date (if applicable) | PENDING |
| Unresolved risks / conditions / fallback link | PENDING |

---

## 17. Fallback benchmarks reference (do not switch silently)

Full cost/risk analysis and assumptions live in
[`docs/production-architecture-cost.md`](../docs/production-architecture-cost.md).
If the Wasabi/ResourceSpace integration gate fails on staging, STOP migration and
record an approved decision before any change:

- **DO block-storage fallback (architecture §4.1):** originals on attached DO block
  storage instead of S3 — ~$1,126/mo just for 11 TiB originals ($0.10/GiB-mo), total
  roughly **$1,700–$1,900/mo** with main droplet/Ollama/B2/previews. Technically
  simple/native but expensive; not recommended unless S3 integration is unworkable
  and dedicated server is rejected. Requires explicit approval and architecture doc
  update.
- **Dedicated bare-metal server benchmark (architecture §4.2):** Hetzner SX65-1
  (Ryzen 7 3700X, 64 GB ECC, 2×1 TB NVMe + 4×22 TB SATA, 1 Gbit/s unmetered) +
  Storage Box BX41 20 TB ≈ **€315/mo ≈ US$372/mo (~HK$2,900/mo)**; SX65-3 128 GB
  ≈ **€335/mo ≈ US$396/mo (~HK$3,090/mo)**, optional B2 third copy ~$76/mo.
  Removes the S3-adapter gate and 11 TB object-storage dependency, but requires a
  new Hetzner account/identity verification, EU data residency/PDPO check, and
  owning OS/RAID/backup/repair risk on a physical single point of failure; higher
  latency to Hong Kong (~200–350 ms). Not chosen for v1; benchmark only.
- **Revised-storage / other provider benchmarks:** OVHcloud Object Storage Singapore
  (~€85–100/mo for ~12 TB) and other providers listed in the architecture doc remain
  benchmarks; switching primary storage requires a documented decision and re-running
  this gate for that provider. Do not silently switch to another provider, B2 as
  primary, local-only storage, or external AI.

**Recommended decision path if Option A/B/C fails:** stop migration, keep existing
library/source intact, collect staging evidence and plugin failure details, evaluate
the two fallbacks above with current quotes/ops capacity, record the chosen path in
`docs/production-architecture-cost.md` and a signed decision record, then update
deployment/runbook and re-plan migration. No production architecture change without
that documented decision.
