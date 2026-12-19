#!/usr/bin/env bash
#
# HMCC FILM DAM local S3 staging-prep bootstrap (MinIO + ResourceSpace 11 + hmcc-worker).
#
# Usage:
#   ./deploy/staging/bootstrap.sh            # idempotent setup/start
#   ./deploy/staging/bootstrap.sh --smoke    # bootstrap then run local smoke checks
#   ./deploy/staging/bootstrap.sh --reset    # destroy ONLY hmcc-staging volumes/generated, then bootstrap
#
# Uses project `hmcc-staging`, dedicated DB/volumes/ports (8083 app, 19000/19001 MinIO).
# Never touches the resourcespace11 demo stack on port 8082 or outer /data /docs.
# Real Wasabi/DO/B2/Cloudflare gate rows in deploy/STORAGE_GATE.md remain PENDING.
set -euo pipefail

STAGING_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WORKSPACE_DIR="$(cd "$STAGING_DIR/../.." && pwd)"
COMPOSE_FILE="$STAGING_DIR/docker-compose.yml"
ENV_FILE="$STAGING_DIR/.env"
ENV_EXAMPLE="$STAGING_DIR/.env.example"
GENERATED_DIR="$STAGING_DIR/generated"
CONFIG_FILE="$GENERATED_DIR/resourcespace-config.php"
PROJECT="hmcc-staging"

S3_STORAGE_URL="${S3_STORAGE_URL:-https://github.com/sdbowman/ResourceSpace-S3-Storage-Plugin.git}"
S3_STORAGE_COMMIT="${S3_STORAGE_COMMIT:-f78b797627fe46deccd61b7862afc196f50c3852}"
S3_STORAGE_LOCAL_CLONE="${HMCC_S3_STORAGE_LOCAL_CLONE:-}"

RESET=0
RUN_SMOKE=0
for arg in "$@"; do
    case "$arg" in
        --reset) RESET=1 ;;
        --smoke) RUN_SMOKE=1 ;;
        -h|--help)
            sed -n '2,16p' "$0"
            exit 0
            ;;
        *)
            echo "bootstrap: unknown argument '$arg' (use --help)" >&2
            exit 2
            ;;
    esac
done

log() { printf '[staging-bootstrap] %s\n' "$*"; }
die() { printf '[staging-bootstrap] ERROR: %s\n' "$*" >&2; exit 1; }

for tool in docker curl git python3 patch tar; do
    command -v "$tool" >/dev/null 2>&1 || die "required host tool '$tool' not found"
done
docker info >/dev/null 2>&1 || die "Docker daemon is not available"
docker compose version >/dev/null 2>&1 || die "Docker Compose v2 is required"

compose() {
    docker compose \
        --project-directory "$STAGING_DIR" \
        -p "$PROJECT" \
        --env-file "$ENV_FILE" \
        -f "$COMPOSE_FILE" \
        "$@"
}

if [[ "$RESET" == "1" ]]; then
    log "resetting ONLY $PROJECT containers/volumes and generated files (demo stack untouched)"
    if [[ -f "$ENV_FILE" ]]; then
        compose down -v --remove-orphans || true
    else
        docker compose --project-directory "$STAGING_DIR" -p "$PROJECT" --env-file "$ENV_EXAMPLE" -f "$COMPOSE_FILE" down -v --remove-orphans || true
    fi
    # Remove explicitly named staging volumes in case a previous run was interrupted.
    for vol in hmcc_staging_db_data hmcc_staging_minio_data hmcc_staging_rs_filestore hmcc_staging_worker_scratch; do
        docker volume rm "$vol" >/dev/null 2>&1 || true
    done
    rm -rf "$GENERATED_DIR"
fi

# --- generate .env with random local-only credentials -----------------------
if [[ ! -f "$ENV_FILE" ]]; then
    log "generating $ENV_FILE (mode 600, random local-only secrets)"
    python3 - "$ENV_FILE" <<'PY'
import os
import secrets
import sys
from pathlib import Path

def token(nbytes):
    return secrets.token_hex(nbytes)

path = Path(sys.argv[1])
password = "Hmcc@" + token(8) + "A9"
values = {
    "COMPOSE_PROJECT_NAME": "hmcc-staging",
    "STAGING_DB_NAME": "hmcc_staging",
    "STAGING_DB_USER": "hmcc_staging",
    "STAGING_DB_PASSWORD": token(24),
    "STAGING_DB_ROOT_PASSWORD": token(24),
    "STAGING_RS_ADMIN_USER": "admin",
    "STAGING_RS_ADMIN_PASSWORD": password,
    "STAGING_RS_ADMIN_EMAIL": "admin@staging.local",
    "STAGING_RS_BASEURL": "http://localhost:8083",
    "STAGING_RS_SCRAMBLE_KEY": token(32),
    "STAGING_RS_API_SCRAMBLE_KEY": token(32),
    "STAGING_RS_EVENSPREAD": "true",
    "STAGING_S3_PROVIDER": "Other",
    "STAGING_S3_ENDPOINT": "http://minio:9000",
    "STAGING_S3_REGION": "us-east-1",
    "STAGING_S3_ADDRESSING_STYLE": "path",
    "STAGING_S3_BUCKET": "hmcc-staging-originals",
    "STAGING_MINIO_ROOT_USER": "hmcc-staging-root",
    "STAGING_MINIO_ROOT_PASSWORD": token(24),
    "STAGING_S3_APP_ACCESS_KEY": "hmccapp" + token(6),
    "STAGING_S3_APP_SECRET_KEY": token(24),
    "STAGING_S3_WORKER_ACCESS_KEY": "hmccro" + token(6),
    "STAGING_S3_WORKER_SECRET_KEY": token(24),
    "STAGING_APP_PORT": "8083",
    "STAGING_MINIO_API_PORT": "19000",
    "STAGING_MINIO_CONSOLE_PORT": "19001",
    "STAGING_RS_IMAGE": "davidloe/resourcespace:11.0",
    "STAGING_MINIO_IMAGE": "pgsty/minio:RELEASE.2026-08-04T00-00-00Z",
    "STAGING_WORKER_IMAGE": "hmcc-worker:staging",
    "HMCC_WORKER_POLL_SECONDS": "2",
    "HMCC_CLIP_URL": "http://clip:8000",
    "HMCC_FACES_URL": "http://faces:8001",
    "HMCC_OLLAMA_URL": "http://ollama:11434",
    "HMCC_OLLAMA_ALLOWED_HOSTS": "ollama",
    "HMCC_ACTION_MODEL": "",
}
lines = [
    "# Generated local staging-only environment (gitignored, mode 600).",
    "# NEVER put real Wasabi/DO/B2/Cloudflare/production credentials here.",
]
for key, value in values.items():
    lines.append(f"{key}={value}")
path.write_text("\n".join(lines) + "\n")
os.chmod(path, 0o600)
PY
fi
if grep -q 'CHANGE_ME' "$ENV_FILE"; then
    die "$ENV_FILE contains CHANGE_ME placeholders; remove it and rerun bootstrap to generate local secrets"
fi
chmod 600 "$ENV_FILE" 2>/dev/null || true
set -a
# shellcheck disable=SC1090
. "$ENV_FILE"
set +a

APP_PORT="${STAGING_APP_PORT:-8083}"
MINIO_API_PORT="${STAGING_MINIO_API_PORT:-19000}"
MINIO_CONSOLE_PORT="${STAGING_MINIO_CONSOLE_PORT:-19001}"
RS_IMAGE="${STAGING_RS_IMAGE:-davidloe/resourcespace:11.0}"

# --- ports: fail early if a non-staging process owns them -------------------
port_in_use() {
    lsof -nP -iTCP:"$1" -sTCP:LISTEN >/dev/null 2>&1
}
staging_running=0
if docker ps --format '{{.Names}}' | grep -q '^hmcc-staging-'; then
    staging_running=1
fi
if [[ "$staging_running" == "0" ]]; then
    for port in "$APP_PORT" "$MINIO_API_PORT" "$MINIO_CONSOLE_PORT"; do
        if port_in_use "$port"; then
            die "port $port is already in use by another process; free it or change STAGING_*_PORT in $ENV_FILE"
        fi
    done
fi

# --- generated adapted s3_storage plugin (never committed, SDK not in repo) --
log "preparing generated adapted s3_storage plugin (upstream $S3_STORAGE_COMMIT)"
mkdir -p "$GENERATED_DIR/plugins" "$GENERATED_DIR/src"
PLUGIN_DST="$GENERATED_DIR/plugins/s3_storage"
rm -rf "$PLUGIN_DST"
if [[ -n "$S3_STORAGE_LOCAL_CLONE" ]]; then
    [[ -d "$S3_STORAGE_LOCAL_CLONE/.git" ]] || die "HMCC_S3_STORAGE_LOCAL_CLONE is not a git clone: $S3_STORAGE_LOCAL_CLONE"
    SRC="$S3_STORAGE_LOCAL_CLONE"
else
    SRC="$GENERATED_DIR/src/rs-s3-storage-plugin"
    if [[ ! -d "$SRC/.git" ]]; then
        log "cloning $S3_STORAGE_URL into $SRC"
        git clone --quiet "$S3_STORAGE_URL" "$SRC"
    fi
    git -C "$SRC" fetch --quiet origin "$S3_STORAGE_COMMIT" >/dev/null 2>&1 || true
fi
git -C "$SRC" cat-file -e "${S3_STORAGE_COMMIT}^{commit}" 2>/dev/null \
    || die "pinned s3_storage commit $S3_STORAGE_COMMIT not found in $SRC"
git -C "$SRC" archive "$S3_STORAGE_COMMIT" s3_storage | tar -x -C "$GENERATED_DIR/plugins"
[[ -f "$PLUGIN_DST/include/s3_storage_functions.php" ]] || die "s3_storage archive extraction failed"
patch -p1 -d "$GENERATED_DIR/plugins" < "$STAGING_DIR/patches/s3_storage-rs11.patch" >/dev/null
printf '%s\n' "$S3_STORAGE_COMMIT" > "$PLUGIN_DST/SOURCE_COMMIT"

# Append local staging config overrides (secrets come from container env, not git).
cat >> "$PLUGIN_DST/config/config.php" <<'PHP'

// --- HMCC local staging generated overrides (gitignored) --------------------
// S3 is local MinIO; secrets are injected via the resourceSpace container env.
$s3_storage_enable = true;
$s3_storage_provider = getenv('HMCC_STAGING_S3_PROVIDER') ?: 'Other';
$s3_storage_endpoint = getenv('HMCC_STAGING_S3_ENDPOINT') ?: 'http://minio:9000';
$s3_storage_path_endpoint = true;
$s3_storage_region = getenv('HMCC_STAGING_S3_REGION') ?: 'us-east-1';
$s3_storage_security_option = true;
$s3_storage_key = getenv('HMCC_STAGING_S3_APP_ACCESS_KEY') ?: '';
$s3_storage_secret = getenv('HMCC_STAGING_S3_APP_SECRET_KEY') ?: '';
$s3_storage_bucket = getenv('HMCC_STAGING_S3_BUCKET') ?: 'hmcc-staging-originals';
$s3_storage_class = 'STANDARD';
$s3_storage_original_default = true;
$s3_storage_csv_default = true;
$s3_storage_temp_purge = 1;
$s3_storage_enable_stats = false;
PHP

mkdir -p "$GENERATED_DIR/evidence"
if [[ ! -f "$CONFIG_FILE" ]]; then
    : > "$CONFIG_FILE"
fi
chmod 600 "$CONFIG_FILE" 2>/dev/null || true

# --- start DB + MinIO + provision bucket/users once -------------------------
log "starting staging DB and MinIO"
compose up -d db minio >/dev/null

wait_health() {
    local container="$1" label="$2"
    for _ in $(seq 1 60); do
        status="$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$container" 2>/dev/null || true)"
        if [[ "$status" == "healthy" || "$status" == "running" ]]; then
            return 0
        fi
        sleep 2
    done
    compose logs --tail=80 "$label" >&2 || true
    die "container $container did not become healthy"
}
wait_health hmcc-staging-db db
wait_health hmcc-staging-minio minio

log "running idempotent MinIO init (bucket + least-privilege app/worker users)"
compose up -d minio-init >/dev/null
init_status=""
for _ in $(seq 1 60); do
    init_status="$(docker inspect --format '{{.State.Status}}' hmcc-staging-minio-init 2>/dev/null || true)"
    if [[ "$init_status" == "exited" ]]; then
        break
    fi
    sleep 1
done
init_code="$(docker inspect --format '{{.State.ExitCode}}' hmcc-staging-minio-init 2>/dev/null || echo 1)"
if [[ "$init_status" != "exited" || "$init_code" != "0" ]]; then
    compose logs minio-init >&2 || true
    die "minio-init failed (status=$init_status exit=$init_code)"
fi

# --- start ResourceSpace and run setup wizard if config is empty ------------
log "starting ResourceSpace container"
compose up -d resourcespace >/dev/null

wait_http() {
    local url="$1"
    for _ in $(seq 1 60); do
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$url" || true)"
        if [[ "$code" == "200" || "$code" == "302" || "$code" == "303" ]]; then
            return 0
        fi
        sleep 2
    done
    compose logs --tail=80 resourcespace >&2 || true
    die "ResourceSpace did not respond at $url"
}
wait_http "http://127.0.0.1:${APP_PORT}/pages/setup.php"

if [[ ! -s "$CONFIG_FILE" ]]; then
    log "running ResourceSpace setup wizard POST"
    setup_body="$(mktemp "${TMPDIR:-/tmp}/hmcc-staging-setup.XXXXXX")"
    setup_code="$(curl -sS --max-time 240 -o "$setup_body" -w '%{http_code}' \
        -X POST "http://127.0.0.1:${APP_PORT}/pages/setup.php" \
        --data-urlencode "submit=Begin installation!" \
        --data-urlencode "mysql_server=db" \
        --data-urlencode "mysql_db=${STAGING_DB_NAME}" \
        --data-urlencode "mysql_username=${STAGING_DB_USER}" \
        --data-urlencode "mysql_password=${STAGING_DB_PASSWORD}" \
        --data-urlencode "mysql_bin_path=/usr/bin" \
        --data-urlencode "baseurl=http://localhost" \
        --data-urlencode "admin_fullname=HMCC Staging Admin" \
        --data-urlencode "admin_email=${STAGING_RS_ADMIN_EMAIL}" \
        --data-urlencode "admin_username=${STAGING_RS_ADMIN_USER}" \
        --data-urlencode "admin_password=${STAGING_RS_ADMIN_PASSWORD}" \
        --data-urlencode "email_from=${STAGING_RS_ADMIN_EMAIL}" \
        --data-urlencode "imagemagick_path=/usr/bin" \
        --data-urlencode "ghostscript_path=/usr/bin" \
        --data-urlencode "ffmpeg_path=/usr/bin" \
        --data-urlencode "exiftool_path=/usr/bin" \
        --data-urlencode "pdftotext_path=/usr/bin" \
        --data-urlencode "applicationname=HMCC Staging" \
        --data-urlencode "defaultlanguage=en" \
        --data-urlencode "use_smtp=" \
        --data-urlencode "structureplugin=" || true)"
    # setup.php renders translated success text (not class keys), so verify
    # the generated config file itself was written with the DB settings.
    if [[ ! -s "$CONFIG_FILE" ]] || ! grep -q '\$mysql_server' "$CONFIG_FILE" || ! grep -q '\$scramble_key' "$CONFIG_FILE"; then
        echo "--- setup response errors (truncated) ---" >&2
        python3 - "$setup_body" >&2 <<'PY' || head -c 4000 "$setup_body" >&2 || true
import re, sys
html = open(sys.argv[1], errors="replace").read()
for m in re.findall(r'<div[^>]*class="[^"]*(?:erroritem|warnitem|errorheader|warnheader)[^"]*"[^>]*>(.*?)</div>', html, re.S):
    text = re.sub(r"<[^>]+>", " ", m)
    print(" ".join(text.split()))
PY
        rm -f "$setup_body"
        die "ResourceSpace setup failed (HTTP ${setup_code})"
    fi
    rm -f "$setup_body"
    log "ResourceSpace setup wizard succeeded"
else
    log "reusing existing generated ResourceSpace config"
fi

# --- patch generated config in place (keeps bind-mount inode) ---------------
log "patching generated ResourceSpace config (baseurl/plugins/keys)"
python3 - "$CONFIG_FILE" <<'PY'
import os
import re
import sys
from pathlib import Path

path = Path(sys.argv[1])
text = path.read_text()
start_marker = "// BEGIN HMCC STAGING GENERATED OVERRIDES"
end_marker = "// END HMCC STAGING GENERATED OVERRIDES"

def php_str(name, default=""):
    value = os.environ.get(name, default)
    return str(value).replace("\\", "\\\\").replace("'", "\\'")

block = "\n".join([
    start_marker,
    "$baseurl = '" + php_str("STAGING_RS_BASEURL", "http://localhost:8083") + "';",
    "$scramble_key = '" + php_str("STAGING_RS_SCRAMBLE_KEY") + "';",
    "$api_scramble_key = '" + php_str("STAGING_RS_API_SCRAMBLE_KEY") + "';",
    "$hide_real_filepath = true;",
    "$filestore_evenspread = " + ("true" if php_str("STAGING_RS_EVENSPREAD", "true").lower() in ("1", "true", "yes", "on") else "false") + ";",
    "$plugins = array(",
    "    'transform',",
    "    'rse_version',",
    "    'lightbox_preview',",
    "    'rse_search_notifications',",
    "    'rse_workflow',",
    "    'licensemanager',",
    "    'consentmanager',",
    ");",
    "// s3_storage and hmcc_workspace are activated into the plugins table by",
    "// scripts/activate.php; keeping them out of config $plugins avoids boot.php",
    "// inserting non-float yaml versions directly into plugins.inst_version.",
    end_marker,
])

pattern = re.compile(re.escape(start_marker) + r".*?" + re.escape(end_marker) + r"\n?", re.S)
text = pattern.sub("", text)
if text.rstrip().endswith("?>"):
    idx = text.rfind("?>")
    text = text[:idx] + block + "\n" + text[idx:]
else:
    if not text.endswith("\n"):
        text += "\n"
    text += "\n" + block + "\n"
with path.open("w") as handle:
    handle.write(text)
PY

# --- activate plugins + install hmcc schema (idempotent) --------------------
log "activating plugins and installing HMCC schema"
activate_out="$(compose exec -T \
    -e "HMCC_STAGING_ADMIN_USER=${STAGING_RS_ADMIN_USER}" \
    -e "HMCC_STAGING_ADMIN_PASSWORD=${STAGING_RS_ADMIN_PASSWORD}" \
    resourcespace php /opt/hmcc-staging/activate.php 2>&1 || true)"
echo "$activate_out"
grep -q 'staging_activate: plugins=s3_storage,hmcc_workspace active;' <<< "$activate_out" \
    || die "plugin activation/HMCC schema install failed (see output above)"

log "restarting ResourceSpace with patched config and starting hmcc-worker"
compose restart resourcespace >/dev/null
wait_http "http://127.0.0.1:${APP_PORT}/login.php"
compose up -d --build hmcc-worker >/dev/null
sleep 3
worker_status="$(docker inspect --format '{{.State.Status}}' hmcc-staging-hmcc-worker 2>/dev/null || true)"
if [[ "$worker_status" != "running" ]]; then
    compose logs --tail=80 hmcc-worker >&2 || true
    die "hmcc-worker is not running (status=$worker_status)"
fi

echo
log "local staging stack is ready (LOCAL MinIO staging only; real cloud gate rows remain PENDING)"
echo "  ResourceSpace : http://localhost:${APP_PORT}  (admin user: ${STAGING_RS_ADMIN_USER} / password in ${ENV_FILE})"
echo "  MinIO API     : http://127.0.0.1:${MINIO_API_PORT}  (bucket: ${STAGING_S3_BUCKET}, region: ${STAGING_S3_REGION}, path-style)"
echo "  MinIO Console : http://127.0.0.1:${MINIO_CONSOLE_PORT}  (root user: ${STAGING_MINIO_ROOT_USER} / password in ${ENV_FILE})"
echo "  App key id    : ${STAGING_S3_APP_ACCESS_KEY} (secret in ${ENV_FILE})"
echo "  Worker key id : ${STAGING_S3_WORKER_ACCESS_KEY} (read-only; secret in ${ENV_FILE})"
echo "  Env file      : ${ENV_FILE} (mode 600, gitignored)"
echo "  Evidence dir  : ${GENERATED_DIR}/evidence (gitignored)"
echo "  Smoke check   : ./deploy/staging/smoke.sh"
echo

if [[ "$RUN_SMOKE" == "1" ]]; then
    exec "$STAGING_DIR/smoke.sh"
fi
