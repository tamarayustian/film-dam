# Local MinIO S3 staging-prep stack (HMCC FILM DAM)

This directory is a **disposable local staging harness** for dry-running
[`../STORAGE_GATE.md`](../STORAGE_GATE.md) Steps A/B/C/D/E-like/F against
S3-compatible MinIO on one host, while the real Wasabi Singapore originals,
DigitalOcean Block Storage preview droplet, Backblaze B2 backup and Cloudflare
upload path are arranged.

> **Not real staging evidence.** Everything here uses local MinIO on loopback
> ports and a synthetic JPEG. It does **not** exercise real Wasabi, DO Block
> Storage, B2, Cloudflare, TLS, large/multipart HEIC/RAW/MP4 files, media
> analysis sidecars/Ollama or the separate-worker-droplet topology. Every real
> staging row in `../STORAGE_GATE.md` remains **PENDING** and must not be
> marked passed from this harness.

## Quickstart

Prerequisites: Docker Engine + Compose v2, host `curl`, `git`, `python3`,
`patch`, `tar`; network access on first run to clone the pinned community
plugin and pull/use pinned images (`davidloe/resourcespace:11.0`,
`pgsty/minio:RELEASE.2026-08-04T00-00-00Z`; `mariadb:10.11` and the worker
build layers may be cached locally).

From `hmcc-workspace/`:

```bash
./deploy/staging/bootstrap.sh            # idempotent: generate .env/generated, start stack, run setup/activation
./deploy/staging/bootstrap.sh --smoke    # bootstrap then run smoke.sh
./deploy/staging/smoke.sh                # run local storage smoke checks against the running stack
./deploy/staging/bootstrap.sh --reset    # DESTRUCTIVE only for hmcc-staging containers/volumes/generated, then bootstrap
```

`bootstrap.sh` uses Compose project `hmcc-staging`, its own containers,
volumes, database and loopback ports; it never starts, stops or modifies the
running `resourcespace11*` demo stack on port 8082 or outer `/data` / `/docs`.

### Endpoints and credentials (local staging only)

The first bootstrap generates `deploy/staging/.env` (mode 600, gitignored) with
random local-only DB, admin, scramble key and MinIO app/worker credentials.

| Item | Local value |
| --- | --- |
| ResourceSpace | <http://localhost:8083> — admin user `admin`, password in `deploy/staging/.env` (`STAGING_RS_ADMIN_PASSWORD`) |
| MinIO API | `http://127.0.0.1:19000` (bucket `hmcc-staging-originals`, region `us-east-1`, path-style) |
| MinIO Console | <http://127.0.0.1:19001> — root user `hmcc-staging-root`, password in `.env` |
| ResourceSpace plugin key | app user id/secret in `.env` (`STAGING_S3_APP_ACCESS_KEY` / `..._SECRET_KEY`), read/write/delete on the staging bucket |
| Worker key | read-only user id/secret in `.env` (`STAGING_S3_WORKER_ACCESS_KEY` / `..._SECRET_KEY`), ListBucket + GetObject only |
| Evidence | `deploy/staging/generated/evidence/` (gitignored; JSON/ summaries/ synthetic download fixture) |

Overrides in `.env`: `STAGING_APP_PORT`, `STAGING_MINIO_API_PORT`,
`STAGING_MINIO_CONSOLE_PORT`, `STAGING_RS_IMAGE`, `STAGING_MINIO_IMAGE`,
`STAGING_WORKER_IMAGE`, `STAGING_S3_REGION`, `STAGING_S3_ADDRESSING_STYLE`,
`STAGING_S3_BUCKET`.

## Stack layout

| Service | Image | Purpose |
| --- | --- | --- |
| `db` | `mariadb:10.11` | Dedicated `hmcc_staging` database in volume `hmcc_staging_db_data` |
| `minio` | `pgsty/minio:RELEASE.2026-08-04T00-00-00Z` | Local S3-compatible originals store in volume `hmcc_staging_minio_data`; API/console published on loopback only |
| `minio-init` | same pinned MinIO image (bundled `mc`) | One-shot idempotent private bucket + app read-write user + worker read-only user/policies (`minio/init.sh`, `minio/policies/*.json.tpl`) |
| `resourcespace` | `davidloe/resourcespace:11.0` | ResourceSpace 11.0 PHP 8.5 with `hmcc_workspace` mounted read-only from repo and generated adapted `s3_storage`; local filestore/preview volume `hmcc_staging_rs_filestore`; config `generated/resourcespace-config.php` |
| `hmcc-worker` | built from `../../worker` (`hmcc-worker:staging`) | Read-only rootfs, no published ports, scratch volume, fileStore volume mounted read-only at `/var/www/resourcespace/filestore` (**W1-like co-located prototype only**) |

Preview/original split mirrors the production design: originals (and
alternatives) go to MinIO at the filestore-relative ResourceSpace path; the
local filestore retains previews/thumbnails and a zero-byte original
placeholder. The local preview volume is a local stand-in for the DO block
preview volume, not a real droplet/volume test.

**Worker placement note:** `hmcc-worker` reads the same host filestore volume
read-only in this single-host harness. That is a **W1-like co-located
prototype** and does **not** satisfy `STORAGE_GATE.md` Step E; the real
two-droplet topology, W1–W4 decision, contention benchmark and separate Ollama
droplet remain PENDING. CLIP/faces/Ollama sidecars are intentionally not
started by this storage smoke.

## Adapted community `s3_storage` plugin

- Upstream: `https://github.com/sdbowman/ResourceSpace-S3-Storage-Plugin.git`,
  pinned commit `f78b797627fe46deccd61b7862afc196f50c3852` (RS 9.6-era plugin,
  plugin version 1.0, bundled AWS PHP SDK 3.173.22).
- `bootstrap.sh` clones the pinned commit into gitignored
  `generated/src/rs-s3-storage-plugin`, extracts only `s3_storage/` into
  gitignored `generated/plugins/s3_storage`, applies
  [`patches/s3_storage-rs11.patch`](patches/s3_storage-rs11.patch), and appends
  generated local config reading MinIO endpoint/keys from container env.
  The 25 MB plugin/SDK directory is **never committed** (`.gitignore` ignores
  `generated/` and `.env`).
- Local override for offline/pre-cloned source:
  `HMCC_S3_STORAGE_LOCAL_CLONE=/path/to/clone ./deploy/staging/bootstrap.sh`
  (still checks out/extracts the pinned commit before applying the patch).

RS 11 compatibility issues fixed by the committed plugin-only patch (no core or
official plugin files are modified):

1. Removed legacy `sql_query()` calls (`upload_original_extra`,
   `s3_check_resource_type`, `find_deleted_files`) -> parameterised
   `ps_query()`/`ps_value()`.
2. RS 11 hook/page naming: upload hooks moved to `HookS3_storageAllUpload_original_extra`
   / `AllUpload_alternative_extra` (core `pages/upload_batch.php` calls
   `hook('upload_original_extra')`, the old `upload_plupload` hook file is not
   loaded); fixed relative include paths in hook files.
3. RS 11 `afterpreviewcreation($ref, $alternative, $generateall)` signature:
   preview regeneration only downloads a placeholder original and restores the
   placeholder afterwards; normal uploads keep the local original until the
   upload hook moves it to S3. Fixed `filestore_unlimited` typo.
4. Download hook: previews are served from local filestore (not S3); only
   zero-byte original placeholders are fetched from S3 into a temp file, and
   `Modifydownloadpath2` returns a path only when S3 download succeeded.
   `download.php` admin HTTP download is byte-identical to the uploaded fixture
   in the smoke test.
5. Delete hook/list prefix uses a trailing slash scoped to the resource folder;
   core `delete_resource()` permanently deletes the S3 object after the
   configured deletion-state archive step (smoke calls core delete twice like
   quarantine purge).
6. Path-style endpoint boolean handling (`filter_var` instead of translated
   `boolean_convert` string), `STANDARD` storage class for MinIO.
7. **Bundled AWS SDK conflict:** RS 11 loads Guzzle 7 / Promises 2.5 from
   `vendor/autoload.php`; the plugin's bundled AWS SDK 3.173 Guzzle classes
   collide (redeclared `GuzzleHttp\describe_type`, incompatible
   `PromisorInterface::promise()` signature). The patch adds a small plugin-local
   pure-PHP SigV4 S3 client (`include/S3StorageClient.php`, curl/openssl/hash)
   implementing the plugin's head/get/put/delete/copy/list/bucket calls; the
   bundled SDK autoloader is no longer loaded. This local staging client has no
   multipart upload/CloudWatch support; production Wasabi large-file/multipart
   validation remains PENDING in `STORAGE_GATE.md`.
8. Worker alignment: `hmcc-worker` S3 key mapping now includes the
   filestore-relative scrambled folder path and defaults `HMCC_S3_PREFIX` to
   empty (matching the plugin's `<scrambled folder>/<ref>_<hash>.<ext>` key).
   `HMCC_S3_REGION` (default `us-east-1`) and `HMCC_S3_ADDRESSING_STYLE`
   (`path` default, `virtual`/`auto` accepted, validated) are passed to boto3
   SigV4 config.

## Local smoke coverage (latest verified run)

Run `./deploy/staging/smoke.sh` (or `./bootstrap.sh --smoke`) from
`hmcc-workspace/`. It asserts and records (no secrets printed/stored):

1. **Validator offline + app/worker modes** — `validate_object_storage.php`
   `--self-test` in ResourceSpace PHP 8.5, write mode (Put/Head/Get SHA-256/
   Range/List/Delete/post-delete 404) with the app key and read-only mode
   (List/Head/Get + PUT/DELETE 403 denial probes) with the worker key against
   MinIO bucket `hmcc-staging-originals`. Actual MinIO probes run in a PHP
   container sharing MinIO's network namespace so the endpoint stays literal
   loopback `http://127.0.0.1:9000` (the validator's loopback-only plain-HTTP
   policy is not weakened).
2. **Upload/preview split** — synthetic JPEG uploaded through ResourceSpace core
   `create_resource()`/`upload_file()` + `upload_original_extra` hook; object
   appears in MinIO with matching size, local filestore contains `scr`/`pre`/
   `thm`/`col` previews and a 0-byte original placeholder, and no previews are
   uploaded to MinIO.
3. **Download** — plugin download hook and normal authenticated HTTP
   `pages/download.php` admin download return bytes/SHA-256 identical to the
   uploaded fixture.
4. **Worker** — inside `hmcc-worker` container, `S3Storage.open_original()`
   computes the same key, streams byte-identical bytes from MinIO, resolves the
   local `scr` preview, and worker read-only credentials are denied Put/Delete.
5. **Delete** — core `delete_resource()` (archive-state then permanent delete)
   removes the DB row, local previews/directory and the MinIO object (404 via
   `mc stat` with root/app and worker read-only keys).
6. **Evidence** — JSON/text files under `generated/evidence/` plus summary
   `local-smoke-summary-<UTC>.txt` (gitignored; contains no credentials).

Captured local run (2026-12-19 UTC, MinIO only — NOT cloud gate evidence):

```text
validator self-test: RESULT: PASS (offline self-test, no network)
validator app-key write mode PASS: ops=8 checks=9 endpoint=http://127.0.0.1:9000
fixture bytes=43685 sha256=333ef1f78ec9e264c859328281037962742bb7e81e07001f10d8b7da68c45925
upload PASS: ref=1 key=1_deabeb8a045e000/1_6787c5ceb229079.jpg remote_bytes=43685 local_placeholder=0
minio object listing PASS: 1 object(s), only originals (no previews)
validator worker read-only PASS: List/Head/Get + PUT/DELETE 403 denial probes
plugin download hook PASS: bytes=43685 sha256 matches fixture
ResourceSpace HTTP download PASS: HTTP 200 bytes=43685 sha256=333ef...45925 (identical to fixture)
worker S3Storage PASS: key=1_deabeb8a045e000/1_6787c5ceb229079.jpg region=us-east-1 style=path sha256 matches; preview local; PUT/DELETE denied
core delete PASS: DB row, local previews and S3 plugin object removed
MinIO stat after delete: 404/not-found confirmed
```

Worker test suite (after adding S3 region/addressing/key-mapping tests):
`docker build -q -t hmcc-worker:dev worker && docker run --rm hmcc-worker:dev pytest -q`
-> `185 passed`.

### Still PENDING (real cloud staging)

All real-staging rows in `../STORAGE_GATE.md` remain PENDING, including: real
Wasabi Singapore bucket/endpoint/TLS/private bucket/versioning/least-privilege
keys and validator runs; real prototype droplet + DO Block Storage preview
volume; real HEIC/RAW/MP4 fixtures and large/multipart uploads; Step E
two-droplet worker placement/preview-access decision W1–W4 and contention
benchmark; local CLIP/faces/Ollama media analysis; core/Official plugin
integrity checksums on real staging; B2 backup/restore into fresh storage; 11 TB
sizing/latency/cost; Cloudflare >100 MB upload path; security/PDPO/licensing
sign-off and rollback/failure injection.

## Reset / cleanup

- `./deploy/staging/bootstrap.sh --reset` stops/removes **only** the
  `hmcc-staging` Compose project (`docker compose -p hmcc-staging ... down -v`),
  removes explicitly named `hmcc_staging_*` volumes and generated/
  directory, then bootstraps cleanly. It leaves `deploy/staging/.env` in place;
  delete `.env` yourself to rotate local credentials.
- Full manual cleanup:

  ```bash
  cd hmcc-workspace/deploy/staging
  docker compose -p hmcc-staging --env-file .env -f docker-compose.yml down -v --remove-orphans
  rm -rf generated .env
  ```

- Never run `down -v` against the demo project (`resourcespace11-demo`) or
  delete its containers/volumes.

## Troubleshooting

- **Port conflict (`8083`, `19000`, `19001`)**: check `lsof -nP -iTCP:<port>
  -sTCP:LISTEN`; if not a running `hmcc-staging-*` container, change
  `STAGING_*_PORT` in `.env` and rerun bootstrap.
- **Plugin clone/patch failure**: confirm network access to GitHub or set
  `HMCC_S3_STORAGE_LOCAL_CLONE` to a clone of the upstream repo; bootstrap
  validates commit `f78b797...` exists, extracts fresh, and applies
  `patches/s3_storage-rs11.patch`.
- **Setup wizard failure**: bootstrap prints only error/warning text from
  `pages/setup.php`. To rerun fresh setup use `--reset` (removes generated
  config and staging DB); setup requires baseurl `http://localhost` inside the
  container for its `license.txt` reachability check, then bootstrap patches
  generated config to `http://localhost:8083` in place (preserving bind-mount
  inode).
- **Admin login**: bootstrap rewrites the admin password hash in `activate.php`
  after patching the scramble key so the `.env` admin password works; if the
  database volume was reset without regenerating config/DB consistently, run
  `--reset`.
- **Validator against MinIO**: `validate_object_storage.php` deliberately
  rejects plain HTTP for non-loopback hostnames, so smoke runs the validator in
  a PHP container sharing MinIO's network namespace with endpoint
  `http://127.0.0.1:9000`; do not weaken validator TLS/loopback rules for cloud.
- **Worker test/image mismatch**: staging uses image tag `hmcc-worker:staging`;
  dev/check_all uses `hmcc-worker:dev`. Rebuild with
  `docker compose -p hmcc-staging --env-file .env -f docker-compose.yml build hmcc-worker`.
