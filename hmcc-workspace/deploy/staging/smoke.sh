#!/usr/bin/env bash
#
# Local MinIO staging smoke for deploy/STORAGE_GATE.md dry-run:
#   1. validate_object_storage.php --self-test + write mode (app key) and
#      read-only mode (worker key, incl. PUT/DELETE 403 denial probes).
#   2. Upload synthetic JPEG through ResourceSpace core create_resource/upload_file
#      + upload_original_extra hook -> object in MinIO, local preview, placeholder.
#   3. ResourceSpace download (normal HTTP download.php as admin + plugin hook)
#      returns byte-identical original SHA-256.
#   4. Delete disposable resource via core delete_resource() removes MinIO object
#      (404) and local previews.
#   5. Worker S3Storage opens the original read-only from MinIO using the fixed
#      filestore-relative scrambled key mapping; local preview path exists;
#      read-only credentials cannot Put/Delete.
#
# This is LOCAL MinIO staging prep, NOT real Wasabi/DO Block Storage/B2/
# Cloudflare evidence. All real gate rows in deploy/STORAGE_GATE.md remain PENDING.
set -euo pipefail

STAGING_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WORKSPACE_DIR="$(cd "$STAGING_DIR/../.." && pwd)"
COMPOSE_FILE="$STAGING_DIR/docker-compose.yml"
ENV_FILE="$STAGING_DIR/.env"
GENERATED_DIR="$STAGING_DIR/generated"
EVIDENCE_DIR="$GENERATED_DIR/evidence"
PROJECT="hmcc-staging"

die() { printf '[staging-smoke] ERROR: %s\n' "$*" >&2; exit 1; }
log() { printf '[staging-smoke] %s\n' "$*"; }

[[ -f "$ENV_FILE" ]] || die "missing $ENV_FILE; run ./deploy/staging/bootstrap.sh first"
set -a
# shellcheck disable=SC1090
. "$ENV_FILE"
set +a
chmod 600 "$ENV_FILE" 2>/dev/null || true

for tool in docker curl python3 shasum; do
    command -v "$tool" >/dev/null 2>&1 || die "required host tool '$tool' not found"
done

compose() {
    docker compose \
        --project-directory "$STAGING_DIR" \
        -p "$PROJECT" \
        --env-file "$ENV_FILE" \
        -f "$COMPOSE_FILE" \
        "$@"
}

for c in hmcc-staging-db hmcc-staging-minio hmcc-staging-resourcespace hmcc-staging-hmcc-worker; do
    state="$(docker inspect --format '{{.State.Status}}' "$c" 2>/dev/null || true)"
    [[ "$state" == "running" ]] || die "container $c is not running (state=${state:-missing}); run bootstrap.sh"
done

APP_PORT="${STAGING_APP_PORT:-8083}"
BUCKET="${STAGING_S3_BUCKET}"
REGION="${STAGING_S3_REGION:-us-east-1}"
RS_IMAGE="${STAGING_RS_IMAGE:-davidloe/resourcespace:11.0}"
FIXTURE_PATH="/var/www/resourcespace/filestore/tmp/hmcc-staging-smoke/fixture.jpg"
FIXTURE_DIR="/var/www/resourcespace/filestore/tmp/hmcc-staging-smoke"
RUN_ID="$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$EVIDENCE_DIR"
WORK_TMP="$(mktemp -d "${TMPDIR:-/tmp}/hmcc-staging-smoke.XXXXXX")"
CLEANUP_REF=""

cleanup() {
    local rc=$?
    if [[ -n "$CLEANUP_REF" ]]; then
        compose exec -T resourcespace php /opt/hmcc-staging/delete_fixture.php "$CLEANUP_REF" >/dev/null 2>&1 || true
    fi
    compose exec -T resourcespace rm -rf "$FIXTURE_DIR" >/dev/null 2>&1 || true
    compose exec -T resourcespace rm -rf /var/www/resourcespace/filestore/tmp/s3_temp >/dev/null 2>&1 || true
    rm -rf "$WORK_TMP"
    exit "$rc"
}
trap cleanup EXIT INT TERM

php_staging() {
    compose exec -T resourcespace php "/opt/hmcc-staging/$1" "${@:2}"
}

# Run mc against loopback MinIO with a given access key/secret (no host CLI needed).
mc_with() {
    local alias_name="$1" access="$2" secret="$3"
    shift 3
    docker exec \
        -e "MC_HOST_${alias_name}=http://${access}:${secret}@127.0.0.1:9000" \
        hmcc-staging-minio /usr/bin/mc --config-dir /tmp/.mc-smoke "$@"
}

# Validator runs in a PHP container sharing MinIO's network namespace so the
# endpoint is the literal loopback http://127.0.0.1:9000 required by the
# validator's loopback-only plain-HTTP policy (no policy weakening).
run_validator() {
    local minio_cid
    minio_cid="$(compose ps -q minio)"
    docker run --rm --network "container:${minio_cid}" \
        -e "S3_ENDPOINT=http://127.0.0.1:9000" \
        -e "S3_REGION=${REGION}" \
        -e "S3_BUCKET=${BUCKET}" \
        -e "S3_ACCESS_KEY=$1" \
        -e "S3_SECRET_KEY=$2" \
        -v "$WORKSPACE_DIR/deploy/scripts/validate_object_storage.php:/tmp/validate_object_storage.php:ro" \
        --entrypoint php "$RS_IMAGE" /tmp/validate_object_storage.php "${@:3}"
}

echo "== HMCC local staging smoke ($RUN_ID) =="
echo "Local MinIO staging only; not real Wasabi/DO/B2/Cloudflare gate evidence."

# ---------------------------------------------------------------------------
# 1. Validator self-test + app-key write mode against MinIO
# ---------------------------------------------------------------------------
log "1/6 validator self-test inside ResourceSpace container"
SELFTEST_OUT="$EVIDENCE_DIR/validator-selftest-${RUN_ID}.txt"
compose exec -T resourcespace php /opt/hmcc-deploy-scripts/validate_object_storage.php --self-test > "$SELFTEST_OUT"
grep -q 'PASS' "$SELFTEST_OUT" || die "validator self-test did not pass"
tail -n 2 "$SELFTEST_OUT"

log "1/6 validator write mode (app read-write key) vs MinIO"
APP_EVIDENCE="$EVIDENCE_DIR/validator-app-${RUN_ID}.json"
if ! run_validator "$STAGING_S3_APP_ACCESS_KEY" "$STAGING_S3_APP_SECRET_KEY" \
        --prefix "hmcc-storage-gate/staging-smoke-${RUN_ID}" --json > "$APP_EVIDENCE"; then
    cat "$APP_EVIDENCE" >&2
    die "validator app-key write mode failed"
fi
python3 - "$APP_EVIDENCE" <<'PY'
import json, sys
data = json.load(open(sys.argv[1]))
assert data.get("pass") is True, data
assert data["mode"] == "write"
summary = data["summary"]
assert summary["failed_operations"] == 0 and summary["failed_checks"] == 0, summary
assert data["config"]["credentials"]["access_key"] == "present (redacted)"
print(f"validator app-key write mode PASS: ops={summary['operations']} checks={summary['checks']} endpoint={data['config']['endpoint']}")
PY

# ---------------------------------------------------------------------------
# 2. Upload synthetic JPEG via ResourceSpace core + plugin hook
# ---------------------------------------------------------------------------
log "2/6 generating deterministic JPEG fixture in staging filestore tmp"
FIXTURE_JSON="$EVIDENCE_DIR/fixture-${RUN_ID}.json"
php_staging staging_fixture.php "$FIXTURE_PATH" > "$FIXTURE_JSON"
read -r FIXTURE_BYTES FIXTURE_SHA < <(python3 - "$FIXTURE_JSON" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
print(d["bytes"], d["sha256"])
PY
)
log "fixture bytes=$FIXTURE_BYTES sha256=$FIXTURE_SHA"

log "2/6 uploading fixture via ResourceSpace create_resource/upload_file + s3_storage hook"
UPLOAD_JSON="$EVIDENCE_DIR/upload-${RUN_ID}.json"
php_staging upload_fixture.php "$FIXTURE_PATH" "HMCC staging smoke ${RUN_ID}" > "$UPLOAD_JSON"
read -r REF S3_KEY < <(python3 - "$UPLOAD_JSON" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
print(d["ref"], d["s3_key"])
PY
)
CLEANUP_REF="$REF"
python3 - "$UPLOAD_JSON" "$FIXTURE_BYTES" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
expected_bytes = int(sys.argv[2])
assert d["s3_exists"] is True, d
assert d["s3_remote_size"] == expected_bytes, d
assert d["local_original_size_before_upload_hook"] == expected_bytes, d
assert d["local_original_size_after_upload_hook"] <= 1, d
assert d["preview_scr_exists"] is True, d
assert d["preview_thm_exists"] is True, d
local_files = d["local_files"]
assert local_files, local_files
# No persisted full-size local original remains (placeholder is 0/1 byte).
assert not any(size == expected_bytes for size in local_files.values()), local_files
print(f"upload PASS: ref={d['ref']} key={d['s3_key']} remote_bytes={d['s3_remote_size']} local_placeholder={d['local_original_size_after_upload_hook']} local_files={local_files}")
PY

log "2/6 verifying object in MinIO with app key (mc) and no preview objects uploaded"
MC_APP_ACCESS="$STAGING_S3_APP_ACCESS_KEY"
MC_APP_SECRET="$STAGING_S3_APP_SECRET_KEY"
mc_with local "$STAGING_MINIO_ROOT_USER" "$STAGING_MINIO_ROOT_PASSWORD" \
    stat "local/${BUCKET}/${S3_KEY}" > "$EVIDENCE_DIR/minio-stat-${RUN_ID}.txt"
mc_with local "$STAGING_MINIO_ROOT_USER" "$STAGING_MINIO_ROOT_PASSWORD" \
    ls --recursive "local/${BUCKET}" > "$EVIDENCE_DIR/minio-ls-${RUN_ID}.txt"
python3 - "$EVIDENCE_DIR/minio-ls-${RUN_ID}.txt" "$S3_KEY" <<'PY'
import sys
lines = [line.strip() for line in open(sys.argv[1]) if line.strip()]
assert any(line.endswith(sys.argv[2]) for line in lines), lines
for line in lines:
    key = line.split()[-1]
    assert "/thm" not in key and "/scr" not in key and "_scr_" not in key and "_thm_" not in key, key
print(f"minio object listing PASS: {len(lines)} object(s), only originals (no previews)")
PY
MC_RO_ACCESS="$STAGING_S3_WORKER_ACCESS_KEY"
MC_RO_SECRET="$STAGING_S3_WORKER_SECRET_KEY"
mc_with ro "$MC_RO_ACCESS" "$MC_RO_SECRET" stat "ro/${BUCKET}/${S3_KEY}" >/dev/null

# ---------------------------------------------------------------------------
# 3. Validator read-only (worker key) + ResourceSpace download byte identity
# ---------------------------------------------------------------------------
log "3/6 validator read-only mode (worker key; PUT/DELETE denial probes) vs MinIO"
RO_EVIDENCE="$EVIDENCE_DIR/validator-worker-ro-${RUN_ID}.json"
if ! run_validator "$STAGING_S3_WORKER_ACCESS_KEY" "$STAGING_S3_WORKER_SECRET_KEY" \
        --read-only --key "$S3_KEY" --json > "$RO_EVIDENCE"; then
    cat "$RO_EVIDENCE" >&2
    die "validator worker read-only mode failed"
fi
python3 - "$RO_EVIDENCE" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
assert d.get("pass") is True, d
assert d["mode"] == "read-only"
assert d["target_key"], d
ops = {op["name"]: op for op in d["operations"]}
assert ops["ReadOnlyPutDeniedProbe"]["http_status"] == 403, ops
assert ops["ReadOnlyDeleteDeniedProbe"]["http_status"] == 403, ops
assert d["summary"]["failed_operations"] == 0 and d["summary"]["failed_checks"] == 0, d
print(f"validator worker read-only PASS: List/Head/Get + PUT/DELETE 403 denial probes (key={d['target_key']})")
PY

log "3/6 verifying ResourceSpace plugin download hook + normal HTTP download.php as admin"
CHECK_JSON="$EVIDENCE_DIR/check-${RUN_ID}.json"
php_staging check_resource.php "$REF" > "$CHECK_JSON"
python3 - "$CHECK_JSON" "$FIXTURE_BYTES" "$FIXTURE_SHA" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
size, sha = int(sys.argv[2]), sys.argv[3]
assert d["resource_exists"] is True, d
assert d["s3_exists"] is True and d["s3_remote_size"] == size, d
assert d["local_original_size"] <= 1, d
assert d["preview_scr_exists"] is True, d
assert d["download_hook_status"] is True, d
assert d["download_hook_bytes"] == size, d
assert d["download_hook_sha256"] == sha, d
print(f"plugin download hook PASS: bytes={d['download_hook_bytes']} sha256 matches fixture; local preview={d['preview_scr_path']}")
PY

COOKIE_JAR="$WORK_TMP/cookies.txt"
curl -sS -c "$COOKIE_JAR" -b "$COOKIE_JAR" -L --max-time 30 \
    -o "$WORK_TMP/login.html" \
    -X POST "http://127.0.0.1:${APP_PORT}/login.php" \
    --data-urlencode "username=${STAGING_RS_ADMIN_USER}" \
    --data-urlencode "password=${STAGING_RS_ADMIN_PASSWORD}" \
    --data-urlencode "url=/index.php" >/dev/null
grep -q $'\tuser\t' "$COOKIE_JAR" || die "ResourceSpace admin login did not set user cookie"
DOWNLOAD_PATH="$WORK_TMP/download.jpg"
DOWNLOAD_HEADERS="$WORK_TMP/download.headers"
HTTP_CODE="$(curl -sS -L --max-time 60 -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -D "$DOWNLOAD_HEADERS" -o "$DOWNLOAD_PATH" -w '%{http_code}' \
    "http://127.0.0.1:${APP_PORT}/pages/download.php?ref=${REF}&size=&ext=jpg&noattach=false&iaccept=on&usage=0")"
[[ "$HTTP_CODE" == "200" ]] || { cat "$DOWNLOAD_HEADERS" >&2; die "HTTP download failed (status $HTTP_CODE)"; }
DOWNLOAD_SHA="$(shasum -a 256 "$DOWNLOAD_PATH" | awk '{print $1}')"
DOWNLOAD_BYTES="$(wc -c < "$DOWNLOAD_PATH" | tr -d ' ')"
[[ "$DOWNLOAD_BYTES" == "$FIXTURE_BYTES" ]] || die "download bytes $DOWNLOAD_BYTES != fixture $FIXTURE_BYTES"
[[ "$DOWNLOAD_SHA" == "$FIXTURE_SHA" ]] || die "download sha256 mismatch: $DOWNLOAD_SHA != $FIXTURE_SHA"
cp "$DOWNLOAD_PATH" "$EVIDENCE_DIR/resource-download-${RUN_ID}.jpg"
printf 'HTTP %s bytes=%s sha256=%s\n' "$HTTP_CODE" "$DOWNLOAD_BYTES" "$DOWNLOAD_SHA" > "$EVIDENCE_DIR/resource-download-${RUN_ID}.txt"
log "ResourceSpace HTTP download PASS: HTTP $HTTP_CODE bytes=$DOWNLOAD_BYTES sha256=$DOWNLOAD_SHA (identical to fixture)"

# ---------------------------------------------------------------------------
# 4. Worker S3Storage read-only access + preview access + denial probes
# ---------------------------------------------------------------------------
log "4/6 worker S3Storage open_original from MinIO + local preview + read-only enforcement"
WORKER_JSON="$EVIDENCE_DIR/worker-${RUN_ID}.json"
compose exec -T \
    -e "HMCC_SMOKE_REF=${REF}" \
    -e "HMCC_SMOKE_KEY=${S3_KEY}" \
    -e "HMCC_SMOKE_SHA=${FIXTURE_SHA}" \
    -e "HMCC_SMOKE_BYTES=${FIXTURE_BYTES}" \
    hmcc-worker python - <<'PY' > "$WORKER_JSON"
import hashlib, json, os
from botocore.exceptions import ClientError
from hmcc_worker.config import Config
from hmcc_worker.storage import S3Storage

cfg = Config.from_env()
ref = int(os.environ["HMCC_SMOKE_REF"])
expected_key = os.environ["HMCC_SMOKE_KEY"]
expected_sha = os.environ["HMCC_SMOKE_SHA"]
expected_bytes = int(os.environ["HMCC_SMOKE_BYTES"])
assert cfg.s3_bucket and cfg.s3_endpoint and cfg.s3_region, cfg
assert cfg.s3_addressing_style in ("path", "virtual", "auto")
storage = S3Storage(
    filestore_root=cfg.filestore_path,
    scramble_key=cfg.filestore_scramble_key,
    evenspread=cfg.filestore_evenspread,
    metadata_provider=lambda rid: {"file_extension": "jpg"},
    bucket=cfg.s3_bucket,
    prefix=cfg.s3_prefix,
    region_name=cfg.s3_region,
    addressing_style=cfg.s3_addressing_style,
    endpoint_url=cfg.s3_endpoint,
    access_key=cfg.s3_access_key,
    secret_key=cfg.s3_secret_key,
)
computed_key = storage._original_key(ref)
assert computed_key == expected_key, (computed_key, expected_key)
digest = hashlib.sha256()
total = 0
with storage.open_original(ref) as handle:
    while True:
        chunk = handle.read(1024 * 1024)
        if not chunk:
            break
        digest.update(chunk)
        total += len(chunk)
assert total == expected_bytes, (total, expected_bytes)
assert digest.hexdigest() == expected_sha, (digest.hexdigest(), expected_sha)
preview = storage.preview_path(ref, "scr")
assert preview.is_file() and preview.stat().st_size > 1, preview

def denied(fn):
    try:
        fn()
    except ClientError as exc:
        code = str(exc.response.get("Error", {}).get("Code", ""))
        status = exc.response.get("ResponseMetadata", {}).get("HTTPStatusCode")
        return status == 403 or code in ("AccessDenied", "403")
    return False

client = storage._client
probe_key = "hmcc-storage-gate/ro-worker-probe.bin"
put_denied = denied(lambda: client.put_object(Bucket=cfg.s3_bucket, Key=probe_key, Body=b"probe"))
delete_denied = denied(lambda: client.delete_object(Bucket=cfg.s3_bucket, Key=probe_key))
assert put_denied, "worker read-only key allowed PutObject"
assert delete_denied, "worker read-only key allowed DeleteObject"
print(json.dumps({
    "worker_key_mapping": computed_key,
    "region": cfg.s3_region,
    "addressing_style": cfg.s3_addressing_style,
    "original_bytes": total,
    "original_sha256": digest.hexdigest(),
    "preview_path": str(preview),
    "preview_exists_locally": True,
    "read_only_put_denied": put_denied,
    "read_only_delete_denied": delete_denied,
}))
PY
cat "$WORKER_JSON"
python3 - "$WORKER_JSON" "$FIXTURE_SHA" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
assert d["original_sha256"] == sys.argv[2], d
assert d["preview_exists_locally"] is True, d
assert d["read_only_put_denied"] is True and d["read_only_delete_denied"] is True, d
print(f"worker S3Storage PASS: key={d['worker_key_mapping']} region={d['region']} style={d['addressing_style']} sha256 matches; preview local; PUT/DELETE denied")
PY

# ---------------------------------------------------------------------------
# 5. Delete resource via core delete_resource() removes MinIO object + previews
# ---------------------------------------------------------------------------
log "5/6 deleting disposable resource via core delete_resource()"
DELETE_JSON="$EVIDENCE_DIR/delete-${RUN_ID}.json"
if ! php_staging delete_fixture.php "$REF" > "$DELETE_JSON"; then
    cat "$DELETE_JSON" >&2
    die "core delete_resource/cleanup verification failed"
fi
CLEANUP_REF=""
cat "$DELETE_JSON"
python3 - "$DELETE_JSON" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
assert d["delete_returned"] is True, d
assert d["row_exists_after"] is False, d
assert d["s3_exists_after_delete"] is False, d
assert d["resource_dir_exists_after"] is False, d
assert d["preview_exists_after"] is False, d
print("core delete PASS: DB row, local previews and S3 plugin object removed")
PY
if mc_with local "$STAGING_MINIO_ROOT_USER" "$STAGING_MINIO_ROOT_PASSWORD" \
        stat "local/${BUCKET}/${S3_KEY}" >/dev/null 2>&1; then
    die "MinIO object still exists after delete: $S3_KEY"
fi
echo "MinIO stat after delete: 404/not-found confirmed for $S3_KEY"
if mc_with ro "$MC_RO_ACCESS" "$MC_RO_SECRET" stat "ro/${BUCKET}/${S3_KEY}" >/dev/null 2>&1; then
    die "MinIO read-only stat still sees deleted object"
fi
echo "MinIO worker read-only stat after delete: not-found confirmed"

# ---------------------------------------------------------------------------
# 6. Summary evidence file
# ---------------------------------------------------------------------------
SUMMARY="$EVIDENCE_DIR/local-smoke-summary-${RUN_ID}.txt"
cat > "$SUMMARY" <<EOF
HMCC FILM DAM local staging smoke (LOCAL MinIO only; real gate rows remain PENDING)
run_id=$RUN_ID
fixture_bytes=$FIXTURE_BYTES
fixture_sha256=$FIXTURE_SHA
resource_ref=$REF
s3_key=$S3_KEY
validator_app=pass (evidence: $(basename "$APP_EVIDENCE"))
validator_worker_read_only=pass (evidence: $(basename "$RO_EVIDENCE"))
resource_http_download=pass HTTP $HTTP_CODE bytes=$DOWNLOAD_BYTES sha256=$DOWNLOAD_SHA
worker_s3_open_original=pass (read_only put/delete denied; local preview exists)
core_delete_resource=pass (S3 object 404, previews removed)
EOF
log "6/6 ALL LOCAL STAGING SMOKE CHECKS PASSED"
log "evidence saved under $EVIDENCE_DIR (gitignored); summary: $SUMMARY"
echo "NOTE: local MinIO staging dry-run only. Real Wasabi/DO/B2/Cloudflare STORAGE_GATE.md rows remain PENDING."
