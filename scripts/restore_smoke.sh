#!/usr/bin/env bash
#
# HMCC restore smoke test: restore a backup dump into a TEMPORARY database
# (never the production database), verify key ResourceSpace + HMCC tables and
# counts, then always drop the temporary database.
#
# Usage:
#   ./scripts/restore_smoke.sh [backup-file]
#   BACKUP_FILE=hmcc-db-20261219T031500Z.sql.gz ./scripts/restore_smoke.sh
#
# Supports plaintext ".sql", gzip ".sql.gz", and age-encrypted ".sql.gz.age"
# (or any ".age" containing gzip/plain SQL; requires the age identity via
# AGE_KEY_FILE / AGE_IDENTITY_FILE).
#
# Database connection:
#   RESTORE_DB_MODE=auto|host|docker (default auto: host mysql if available,
#     otherwise docker exec into DB_CONTAINER, default resourcespace11-db)
#   DB_CONTAINER (resourcespace11-db)
#   DB_HOST (127.0.0.1), DB_PORT (3306)
#   DB_ADMIN_USER (root), DB_ADMIN_PASSWORD (required unless passwordless)
#   EXPECTED_RESOURCE_COUNT (optional: fail if restored resource count differs)
#
# This script creates a fresh database named hmcc_restore_smoke_<utc>_<pid>_<rand>,
# loads the dump into it, runs read-only checks, prints a PASS/FAIL summary,
# and drops the temporary database in a trap on every exit path.
set -euo pipefail

SCRIPT_NAME="$(basename "$0")"
BACKUP_FILE="${1:-${BACKUP_FILE:-}}"

usage() {
    sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'
}

if [[ "${1:-}" == "--help" || "${1:-}" == "-h" ]]; then
    usage
    exit 0
fi
for arg in "${@:2}"; do
    case "$arg" in
        --help|-h) usage; exit 0 ;;
        *) echo "$SCRIPT_NAME: unknown argument: $arg" >&2; exit 2 ;;
    esac
done

log() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*"
}

die() {
    log "ERROR: $*" >&2
    exit 1
}

[[ -n "$BACKUP_FILE" ]] || die "usage: $SCRIPT_NAME <backup-file> (or set BACKUP_FILE)"
[[ -r "$BACKUP_FILE" && -s "$BACKUP_FILE" ]] || die "backup file is missing, unreadable or empty: $BACKUP_FILE"

DB_CONTAINER="${DB_CONTAINER:-resourcespace11-db}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_ADMIN_USER="${DB_ADMIN_USER:-root}"
DB_ADMIN_PASSWORD="${DB_ADMIN_PASSWORD:-}"
RESTORE_DB_MODE="${RESTORE_DB_MODE:-auto}"
EXPECTED_RESOURCE_COUNT="${EXPECTED_RESOURCE_COUNT:-}"
AGE_KEY_FILE="${AGE_KEY_FILE:-${AGE_IDENTITY_FILE:-}}"

if [[ "$RESTORE_DB_MODE" == "auto" ]]; then
    if command -v mysql >/dev/null 2>&1; then
        RESTORE_DB_MODE="host"
    elif command -v docker >/dev/null 2>&1 && docker ps --format '{{.Names}}' 2>/dev/null | grep -qx "$DB_CONTAINER"; then
        RESTORE_DB_MODE="docker"
    else
        die "no database client available: install mysql client or start docker container '$DB_CONTAINER' (or set RESTORE_DB_MODE)"
    fi
fi
if [[ "$RESTORE_DB_MODE" == "host" ]]; then
    command -v mysql >/dev/null 2>&1 || die "mysql client not found for host mode"
elif [[ "$RESTORE_DB_MODE" == "docker" ]]; then
    command -v docker >/dev/null 2>&1 || die "docker not found for docker mode"
    docker ps --format '{{.Names}}' 2>/dev/null | grep -qx "$DB_CONTAINER" \
        || die "docker container '$DB_CONTAINER' is not running"
else
    die "RESTORE_DB_MODE must be auto, host or docker"
fi

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/hmcc-restore-smoke.XXXXXX")" || die "could not create temp directory"
TMP_DB="hmcc_restore_smoke_$(date -u +%Y%m%d%H%M%S)_$$_$RANDOM"
DB_CREATED=0
PASS_COUNT=0
FAIL_COUNT=0

mysql_query() {
    # $1 = database (optional), $2 = SQL. Password travels via MYSQL_PWD only.
    local database="$1"
    local sql="$2"
    if [[ "$RESTORE_DB_MODE" == "docker" ]]; then
        if [[ -n "$database" ]]; then
            MYSQL_PWD="$DB_ADMIN_PASSWORD" docker exec -i -e MYSQL_PWD "$DB_CONTAINER" \
                mysql --user="$DB_ADMIN_USER" --default-character-set=utf8mb4 -N -B -D "$database" -e "$sql"
        else
            MYSQL_PWD="$DB_ADMIN_PASSWORD" docker exec -i -e MYSQL_PWD "$DB_CONTAINER" \
                mysql --user="$DB_ADMIN_USER" --default-character-set=utf8mb4 -N -B -e "$sql"
        fi
    else
        if [[ -n "$database" ]]; then
            MYSQL_PWD="$DB_ADMIN_PASSWORD" mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_ADMIN_USER" \
                --default-character-set=utf8mb4 -N -B -D "$database" -e "$sql"
        else
            MYSQL_PWD="$DB_ADMIN_PASSWORD" mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_ADMIN_USER" \
                --default-character-set=utf8mb4 -N -B -e "$sql"
        fi
    fi
}

run_mysql_import() {
    local database="$1"
    if [[ "$RESTORE_DB_MODE" == "docker" ]]; then
        MYSQL_PWD="$DB_ADMIN_PASSWORD" docker exec -i -e MYSQL_PWD "$DB_CONTAINER" \
            mysql --user="$DB_ADMIN_USER" --default-character-set=utf8mb4 "$database"
    else
        MYSQL_PWD="$DB_ADMIN_PASSWORD" mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_ADMIN_USER" \
            --default-character-set=utf8mb4 "$database"
    fi
}

cleanup() {
    local rc=$?
    trap - EXIT INT TERM
    set +e
    local cleanup_failed=0
    if [[ "$DB_CREATED" -eq 1 ]]; then
        log "dropping temporary database $TMP_DB"
        if ! mysql_query "" "DROP DATABASE IF EXISTS \`$TMP_DB\`;"; then
            log "ERROR: failed to drop temporary database $TMP_DB" >&2
            cleanup_failed=1
        else
            leftover="$(mysql_query "" "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$TMP_DB';" 2>/dev/null || echo unknown)"
            if [[ "$leftover" != "0" ]]; then
                log "ERROR: temporary database $TMP_DB still exists after drop (leftover=$leftover)" >&2
                cleanup_failed=1
            fi
        fi
    fi
    rm -rf "$TMP_DIR"
    if [[ "$cleanup_failed" -ne 0 && "$rc" -eq 0 ]]; then
        rc=1
    fi
    exit "$rc"
}
trap cleanup EXIT INT TERM

pass() {
    PASS_COUNT=$((PASS_COUNT + 1))
    printf 'CHECK PASS %s\n' "$*"
}

fail() {
    FAIL_COUNT=$((FAIL_COUNT + 1))
    printf 'CHECK FAIL %s\n' "$*" >&2
}

case "$TMP_DB" in
    hmcc_restore_smoke_*)
        if [[ ${#TMP_DB} -gt 64 ]]; then
            die "temporary database name exceeds 64 characters"
        fi
        ;;
    *) die "internal error: unsafe temporary database name" ;;
esac

# Verify connection before doing anything; also guard against name collision.
if ! existing="$(mysql_query "" "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$TMP_DB';")"; then
    die "could not connect to database server (mode=$RESTORE_DB_MODE user=$DB_ADMIN_USER)"
fi
[[ "$existing" == "0" ]] || die "temporary database $TMP_DB unexpectedly already exists"

# Decode/decrypt/decompress to a temporary SQL file.
case "$BACKUP_FILE" in
    *.age)
        command -v age >/dev/null 2>&1 || die "age is required to restore an encrypted backup but was not found in PATH"
        [[ -n "$AGE_KEY_FILE" && -r "$AGE_KEY_FILE" ]] || die "AGE_KEY_FILE (age identity) is required for encrypted backup $BACKUP_FILE"
        command -v gzip >/dev/null 2>&1 || die "gzip is required"
        log "decrypting age backup with identity file"
        age -d -i "$AGE_KEY_FILE" "$BACKUP_FILE" > "$TMP_DIR/decrypted"
        magic="$(head -c 2 "$TMP_DIR/decrypted" | od -An -tx1 | tr -d ' \n')"
        if [[ "$magic" == "1f8b" ]]; then
            gzip -dc "$TMP_DIR/decrypted" > "$TMP_DIR/restore.sql"
        else
            cp "$TMP_DIR/decrypted" "$TMP_DIR/restore.sql"
        fi
        ;;
    *.gz)
        command -v gzip >/dev/null 2>&1 || die "gzip is required"
        log "decompressing gzip backup"
        gzip -dc "$BACKUP_FILE" > "$TMP_DIR/restore.sql"
        ;;
    *.sql)
        cp "$BACKUP_FILE" "$TMP_DIR/restore.sql"
        ;;
    *)
        die "unsupported backup file extension (expected .sql, .sql.gz or .sql.gz.age): $BACKUP_FILE"
        ;;
esac
[[ -s "$TMP_DIR/restore.sql" ]] || die "restored SQL stream is empty"

log "restoring $(basename "$BACKUP_FILE") into temporary database $TMP_DB (mode=$RESTORE_DB_MODE)"
if ! mysql_query "" "CREATE DATABASE \`$TMP_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"; then
    die "could not create temporary database $TMP_DB"
fi
DB_CREATED=1

if ! run_mysql_import "$TMP_DB" < "$TMP_DIR/restore.sql"; then
    log "ERROR: mysql import into $TMP_DB failed" >&2
    exit 1
fi
log "import completed; running verification checks"

# --- check 1: ResourceSpace schema version ----------------------------------
if upgrade_level="$(mysql_query "$TMP_DB" "SELECT \`value\` FROM \`sysvars\` WHERE \`name\` = 'upgrade_system_level' LIMIT 1;" 2>/dev/null)" \
    && [[ -n "$upgrade_level" ]]; then
    pass "upgrade_system_level=$upgrade_level"
else
    fail "upgrade_system_level missing from sysvars"
fi

# --- check 2: resource count ------------------------------------------------
if resource_count="$(mysql_query "$TMP_DB" "SELECT COUNT(*) FROM resource;" 2>/dev/null)" \
    && [[ "$resource_count" =~ ^[0-9]+$ ]]; then
    resource_ok=1
    if [[ -n "$EXPECTED_RESOURCE_COUNT" ]]; then
        if [[ "$resource_count" != "$EXPECTED_RESOURCE_COUNT" ]]; then
            resource_ok=0
        fi
    elif [[ "$resource_count" -lt 1 ]]; then
        resource_ok=0
    fi
    if [[ "$resource_ok" -eq 1 ]]; then
        if [[ -n "$EXPECTED_RESOURCE_COUNT" ]]; then
            pass "resource_count=$resource_count (expected=$EXPECTED_RESOURCE_COUNT)"
        else
            pass "resource_count=$resource_count"
        fi
    else
        fail "resource_count=$resource_count (expected=${EXPECTED_RESOURCE_COUNT:-at least 1})"
    fi
else
    fail "resource count query failed or returned non-numeric result"
fi

# --- check 3: hmcc_* tables and counts --------------------------------------
EXPECTED_HMCC_TABLES="hmcc_action_label hmcc_action_suggestion hmcc_audit hmcc_batch hmcc_duplicate_group hmcc_duplicate_member hmcc_duplicate_run hmcc_event hmcc_face_cluster hmcc_face_cluster_member hmcc_face_observation hmcc_item hmcc_job hmcc_person"

if hmcc_tables="$(mysql_query "$TMP_DB" "SELECT table_name FROM information_schema.tables WHERE table_schema = '$TMP_DB' AND table_name REGEXP '^hmcc_' ORDER BY table_name;" 2>/dev/null)"; then
    for table in $EXPECTED_HMCC_TABLES; do
        if printf '%s\n' "$hmcc_tables" | grep -qx "$table"; then
            if count="$(mysql_query "$TMP_DB" "SELECT COUNT(*) FROM \`$table\`;" 2>/dev/null)" \
                && [[ "$count" =~ ^[0-9]+$ ]]; then
                pass "hmcc_table=$table rows=$count"
            else
                fail "hmcc_table=$table count query failed"
            fi
        else
            fail "hmcc_table=$table missing"
        fi
    done
else
    fail "could not list hmcc_* tables in restored database"
fi

# --- summary ----------------------------------------------------------------
if [[ "$FAIL_COUNT" -eq 0 ]]; then
    printf 'RESTORE_SMOKE: PASS checks_passed=%d checks_failed=0 backup=%s temporary_db=%s\n' \
        "$PASS_COUNT" "$(basename "$BACKUP_FILE")" "$TMP_DB"
    exit 0
fi
printf 'RESTORE_SMOKE: FAIL checks_passed=%d checks_failed=%d backup=%s temporary_db=%s\n' \
    "$PASS_COUNT" "$FAIL_COUNT" "$(basename "$BACKUP_FILE")" "$TMP_DB" >&2
exit 1
