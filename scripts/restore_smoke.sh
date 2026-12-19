#!/usr/bin/env bash
#
# HMCC restore smoke test: restore a backup dump into a TEMPORARY database
# using a TEMPORARY restricted MySQL user (privileges only on that temp DB),
# verify key ResourceSpace + HMCC tables and counts, then always drop the
# temporary user and database.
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
# Safety:
#   - Admin credentials are used only to check/create/drop the temporary
#     database and temporary user (with ALL PRIVILEGES only on the temp DB).
#   - The dump is preflight-scanned and any USE/CREATE DATABASE/DROP DATABASE/
#     GRANT/REVOKE/user/plugin/LOAD DATA/OUTFILE or similar statement is
#     rejected before provisioning.
#   - Import and verification connect as the random temporary user with
#     `mysql --one-database "$TMP_DB"` and a server-side privilege boundary
#     limited to that temp database, so multi-database or fully-qualified
#     statements cannot touch production data.
#   - Dumps include routines/events/triggers/views with DEFINER clauses that a
#     restricted (non-SUPER) temp user cannot create. After preflight, the SQL
#     stream is scanned with quote/comment awareness and DEFINER clauses
#     outside string data are stripped so objects are created as the temp
#     user. No global privileges are granted; data/string literals are
#     preserved byte-for-byte.
#   - Temporary user/password are random and never logged.
#   - Cleanup drops the temporary database and temporary user in a trap on
#     every exit path and verifies both are gone.
set -euo pipefail

SCRIPT_NAME="$(basename "$0")"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKUP_FILE="${1:-${BACKUP_FILE:-}}"

usage() {
    sed -n '2,42p' "$0" | sed 's/^# \{0,1\}//'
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
TMP_USER="hmccrs_$(date -u +%s)_$$_$RANDOM"
TMP_USER_PASSWORD="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
TEMP_PROVISION_ATTEMPTED=0
TEMP_USER_ATTEMPTED=0
PASS_COUNT=0
FAIL_COUNT=0

# --- admin client: provisioning and cleanup ONLY (SQL via stdin, never argv) -
admin_exec() {
    if [[ "$RESTORE_DB_MODE" == "docker" ]]; then
        MYSQL_PWD="$DB_ADMIN_PASSWORD" docker exec -i -e MYSQL_PWD "$DB_CONTAINER" \
            mysql --user="$DB_ADMIN_USER" --default-character-set=utf8mb4 "$@"
    else
        MYSQL_PWD="$DB_ADMIN_PASSWORD" mysql --host="$DB_HOST" --port="$DB_PORT" \
            --user="$DB_ADMIN_USER" --default-character-set=utf8mb4 "$@"
    fi
}

admin_query() {
    # $1 = SQL (passed on stdin; optional database selection not needed)
    local sql="$1"
    printf '%s\n' "$sql" | admin_exec -N -B
}

# --- restricted temp-user client: import and verification -------------------
restricted_exec() {
    if [[ "$RESTORE_DB_MODE" == "docker" ]]; then
        MYSQL_PWD="$TMP_USER_PASSWORD" docker exec -i -e MYSQL_PWD "$DB_CONTAINER" \
            mysql --protocol=TCP --host=127.0.0.1 --port=3306 \
            --user="$TMP_USER" --default-character-set=utf8mb4 "$@"
    else
        MYSQL_PWD="$TMP_USER_PASSWORD" mysql --host="$DB_HOST" --port="$DB_PORT" \
            --protocol=TCP --user="$TMP_USER" --default-character-set=utf8mb4 "$@"
    fi
}

restricted_query() {
    local database="$1"
    local sql="$2"
    printf '%s\n' "$sql" | restricted_exec -N -B -D "$database"
}

run_restricted_import() {
    local database="$1"
    local sql_file="$2"
    # MariaDB's client --one-database tracks the database name from a
    # positional database argument (not -D) when no USE statement is present.
    restricted_exec --one-database "$database" < "$sql_file"
}

cleanup() {
    local rc=$?
    trap - EXIT INT TERM
    set +e
    local cleanup_failed=0
    if [[ "$TEMP_PROVISION_ATTEMPTED" -eq 1 ]]; then
        log "dropping temporary database and temporary restricted user"
        if ! admin_query "DROP DATABASE IF EXISTS \`$TMP_DB\`;" >/dev/null; then
            log "ERROR: failed to drop temporary database" >&2
            cleanup_failed=1
        fi
        if [[ "$TEMP_USER_ATTEMPTED" -eq 1 ]]; then
            if ! admin_query "DROP USER IF EXISTS '$TMP_USER'@'localhost', '$TMP_USER'@'127.0.0.1', '$TMP_USER'@'%';" >/dev/null; then
                log "ERROR: failed to drop temporary restricted user" >&2
                cleanup_failed=1
            fi
        fi
        local leftover_db leftover_user
        leftover_db="$(admin_query "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$TMP_DB';" 2>/dev/null || echo unknown)"
        if [[ "$leftover_db" != "0" ]]; then
            log "ERROR: temporary database still exists after drop (leftover=$leftover_db)" >&2
            cleanup_failed=1
        fi
        if [[ "$TEMP_USER_ATTEMPTED" -eq 1 ]]; then
            leftover_user="$(admin_query "SELECT COUNT(*) FROM mysql.user WHERE user = '$TMP_USER';" 2>/dev/null || echo unknown)"
            if [[ "$leftover_user" != "0" ]]; then
                log "ERROR: temporary restricted user still exists after drop (leftover=$leftover_user)" >&2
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
if [[ ${#TMP_USER} -gt 32 || ${#TMP_USER_PASSWORD} -lt 32 ]]; then
    die "internal error: temporary user credentials invalid"
fi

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

# --- preflight: reject multi-database / privilege / file statements ---------
unsafe_hits="$(grep -nEi \
    '^[[:space:]]*(USE[[:space:]]|CREATE[[:space:]]+(DATABASE|SCHEMA|USER|ROLE|SERVER|TABLESPACE)|DROP[[:space:]]+(DATABASE|SCHEMA|USER|ROLE|SERVER|TABLESPACE)|ALTER[[:space:]]+(DATABASE|SCHEMA|USER|ROLE|SERVER|EVENT|TABLESPACE)|RENAME[[:space:]]+USER|GRANT[[:space:]]|REVOKE[[:space:]]|SET[[:space:]]+PASSWORD|INSTALL[[:space:]]+PLUGIN|UNINSTALL[[:space:]]+PLUGIN|LOAD[[:space:]]+DATA|FLUSH[[:space:]]+PRIVILEGES|RESET[[:space:]]+MASTER|CHANGE[[:space:]]+MASTER|PURGE[[:space:]]+BINARY[[:space:]]+LOGS)' \
    "$TMP_DIR/restore.sql" | head -n 5 || true)"
if [[ -z "$unsafe_hits" ]]; then
    unsafe_hits="$(grep -nEi 'INTO[[:space:]]+(OUTFILE|DUMPFILE)' "$TMP_DIR/restore.sql" | head -n 5 || true)"
fi
if [[ -n "$unsafe_hits" ]]; then
    log "ERROR: unsafe SQL statement rejected before import (multi-database, privilege or file-write statement)" >&2
    printf '%s\n' "$unsafe_hits" >&2
    exit 1
fi

# --- normalize DEFINER clauses for the restricted temp user ----------------
# The backup dump includes routines/events/triggers/views with DEFINER
# clauses (e.g. DEFINER=`root`@`localhost`). Creating objects with another
# definer requires global SUPER/SET_UID, which the temp user must not have.
# Strip DEFINER=<account> tokens outside strings/ordinary comments (including
# inside executable versioned comments /*!NNNNN ... */) so MariaDB defaults
# the definer to the current temp user. String literals/data are untouched.
command -v awk >/dev/null 2>&1 || die "awk is required to normalize DEFINER clauses for restricted restore"
[[ -r "$SCRIPT_DIR/strip_definers.awk" ]] || die "missing DEFINER normalizer: $SCRIPT_DIR/strip_definers.awk"
awk -f "$SCRIPT_DIR/strip_definers.awk" "$TMP_DIR/restore.sql" > "$TMP_DIR/import.sql"
[[ -s "$TMP_DIR/import.sql" ]] || die "normalized SQL stream is empty"

# Verify admin connection before provisioning; guard against name collision.
if ! existing="$(admin_query "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$TMP_DB';")"; then
    die "could not connect to database server (mode=$RESTORE_DB_MODE admin user=$DB_ADMIN_USER)"
fi
[[ "$existing" == "0" ]] || die "temporary database unexpectedly already exists"
if ! existing_user="$(admin_query "SELECT COUNT(*) FROM mysql.user WHERE user = '$TMP_USER';")"; then
    die "could not query mysql.user for temporary user collision"
fi
[[ "$existing_user" == "0" ]] || die "temporary restricted user unexpectedly already exists"

log "restoring $(basename "$BACKUP_FILE") into temporary database $TMP_DB (mode=$RESTORE_DB_MODE, restricted temp user, --one-database)"

# --- provision temporary database + restricted temporary user --------------
TEMP_PROVISION_ATTEMPTED=1
TEMP_USER_ATTEMPTED=1
provision_sql="CREATE DATABASE \`$TMP_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER '$TMP_USER'@'localhost' IDENTIFIED BY '$TMP_USER_PASSWORD';
CREATE USER '$TMP_USER'@'127.0.0.1' IDENTIFIED BY '$TMP_USER_PASSWORD';
CREATE USER '$TMP_USER'@'%' IDENTIFIED BY '$TMP_USER_PASSWORD';
GRANT ALL PRIVILEGES ON \`$TMP_DB\`.* TO '$TMP_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$TMP_DB\`.* TO '$TMP_USER'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`$TMP_DB\`.* TO '$TMP_USER'@'%';
FLUSH PRIVILEGES;"
if ! admin_query "$provision_sql" >/dev/null 2>"$TMP_DIR/provision.err"; then
    sed -e "s/$TMP_USER/[temp-user]/g" -e "s/$TMP_USER_PASSWORD/[redacted]/g" "$TMP_DIR/provision.err" >&2 || true
    die "could not create temporary database/restricted user (admin needs CREATE/DROP DATABASE and CREATE/DROP USER privileges)"
fi

# --- import using restricted temp user, --one-database, privileges only tmp -
if ! run_restricted_import "$TMP_DB" "$TMP_DIR/import.sql" 2>"$TMP_DIR/import.err"; then
    log "ERROR: mysql import into temporary database failed (restricted temp user / --one-database)" >&2
    if [[ -s "$TMP_DIR/import.err" ]]; then
        sed -e "s/$TMP_USER/[temp-user]/g" -e "s/$TMP_USER_PASSWORD/[redacted]/g" "$TMP_DIR/import.err" >&2 || true
    fi
    exit 1
fi
log "import completed; running verification checks as restricted temp user"

# --- check 1: ResourceSpace schema version ----------------------------------
if upgrade_level="$(restricted_query "$TMP_DB" "SELECT \`value\` FROM \`sysvars\` WHERE \`name\` = 'upgrade_system_level' LIMIT 1;" 2>/dev/null)" \
    && [[ -n "$upgrade_level" ]]; then
    pass "upgrade_system_level=$upgrade_level"
else
    fail "upgrade_system_level missing from sysvars"
fi

# --- check 2: resource count ------------------------------------------------
if resource_count="$(restricted_query "$TMP_DB" "SELECT COUNT(*) FROM resource;" 2>/dev/null)" \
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

if hmcc_tables="$(restricted_query "$TMP_DB" "SELECT table_name FROM information_schema.tables WHERE table_schema = '$TMP_DB' AND table_name REGEXP '^hmcc_' ORDER BY table_name;" 2>/dev/null)"; then
    for table in $EXPECTED_HMCC_TABLES; do
        if printf '%s\n' "$hmcc_tables" | grep -qx "$table"; then
            if count="$(restricted_query "$TMP_DB" "SELECT COUNT(*) FROM \`$table\`;" 2>/dev/null)" \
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
