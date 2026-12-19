#!/usr/bin/env bash
#
# Targeted tests for scripts/restore_smoke.sh DEFINER handling:
# 1. awk normalizer unit check: DEFINER clauses in executable statements are
#    stripped while data/view strings containing DEFINER text stay unchanged.
# 2. Full restore_smoke.sh run against tests/restore/definer_fixture.sql with
#    trigger/view/routine/event + DEFINER clauses passes using the restricted
#    temporary user (no SUPER/global privileges).
# 3. Malicious dumps (USE mysql; and a fully-qualified read of production
#    resourcespace) fail, and temp DB/user cleanup leaves no leftovers.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
RESTORE="$REPO_DIR/scripts/restore_smoke.sh"
NORMALIZER="$REPO_DIR/scripts/strip_definers.awk"
FIXTURE="$REPO_DIR/tests/restore/definer_fixture.sql"

DB_ADMIN_USER="${DB_ADMIN_USER:-root}"
DB_ADMIN_PASSWORD="${DB_ADMIN_PASSWORD:?DB_ADMIN_PASSWORD is required for restore smoke test}"
DB_CONTAINER="${DB_CONTAINER:-resourcespace11-db}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
RESTORE_DB_MODE="${RESTORE_DB_MODE:-docker}"

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/hmcc-restore-test.XXXXXX")"
cleanup() {
    rm -rf "$TMP_DIR"
}
trap cleanup EXIT INT TERM

log() {
    printf '[restore-test] %s\n' "$*"
}

admin_query() {
    local sql="$1"
    if [[ "$RESTORE_DB_MODE" == "docker" ]]; then
        MYSQL_PWD="$DB_ADMIN_PASSWORD" docker exec -i -e MYSQL_PWD "$DB_CONTAINER" \
            mysql --user="$DB_ADMIN_USER" -N -B -e "$sql"
    else
        MYSQL_PWD="$DB_ADMIN_PASSWORD" mysql --host="$DB_HOST" --port="$DB_PORT" \
            --user="$DB_ADMIN_USER" -N -B -e "$sql"
    fi
}

# --- 1. Normalizer unit check -----------------------------------------------
log "checking DEFINER normalizer preserves string data and strips executable clauses"
cat > "$TMP_DIR/input.sql" <<'SQL'
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `trg` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET NEW.x = 'DEFINER=''root''@''localhost'''; END */;
CREATE DEFINER=`root`@`localhost` PROCEDURE `p`()
BEGIN
  SELECT 'CREATE DEFINER=`evil`@`evil`' AS s;
END;
INSERT INTO `t` VALUES ('DEFINER=`root`@`localhost`'),('/*!50017 DEFINER=`root`@`localhost`*/');
SQL
cat > "$TMP_DIR/expected.sql" <<'SQL'
/*!50013  SQL SECURITY DEFINER */
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET NEW.x = 'DEFINER=''root''@''localhost'''; END */;
CREATE  PROCEDURE `p`()
BEGIN
  SELECT 'CREATE DEFINER=`evil`@`evil`' AS s;
END;
INSERT INTO `t` VALUES ('DEFINER=`root`@`localhost`'),('/*!50017 DEFINER=`root`@`localhost`*/');
SQL
awk -f "$NORMALIZER" "$TMP_DIR/input.sql" > "$TMP_DIR/output.sql"
diff -u "$TMP_DIR/expected.sql" "$TMP_DIR/output.sql"

# --- baseline leftover counts ------------------------------------------------
before_db="$(admin_query "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE 'hmcc_restore_smoke_%';")"
before_users="$(admin_query "SELECT COUNT(*) FROM mysql.user WHERE user LIKE 'hmccrs_%';")"

# --- 2. Fixture restore with DEFINER objects --------------------------------
log "running restore_smoke.sh on DEFINER fixture"
RESTORE_DB_MODE="$RESTORE_DB_MODE" DB_CONTAINER="$DB_CONTAINER" \
DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_ADMIN_USER="$DB_ADMIN_USER" \
DB_ADMIN_PASSWORD="$DB_ADMIN_PASSWORD" EXPECTED_RESOURCE_COUNT=1 \
    "$RESTORE" "$FIXTURE" > "$TMP_DIR/fixture.out" 2> "$TMP_DIR/fixture.err"
grep -q 'RESTORE_SMOKE: PASS' "$TMP_DIR/fixture.out"

# --- 3. Malicious dumps fail safely -----------------------------------------
log "checking preflight rejects USE mysql"
cp "$FIXTURE" "$TMP_DIR/use_mysql.sql"
printf '\nUSE `mysql`;\n' >> "$TMP_DIR/use_mysql.sql"
if RESTORE_DB_MODE="$RESTORE_DB_MODE" DB_CONTAINER="$DB_CONTAINER" \
    DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_ADMIN_USER="$DB_ADMIN_USER" \
    DB_ADMIN_PASSWORD="$DB_ADMIN_PASSWORD" \
    "$RESTORE" "$TMP_DIR/use_mysql.sql" > "$TMP_DIR/use.out" 2> "$TMP_DIR/use.err"; then
    echo "expected USE mysql dump to be rejected" >&2
    exit 1
fi
grep -qi 'unsafe SQL statement rejected' "$TMP_DIR/use.err" || {
    echo "USE mysql rejection did not report preflight error" >&2
    cat "$TMP_DIR/use.err" >&2
    exit 1
}

log "checking restricted temp user cannot read production database"
cp "$FIXTURE" "$TMP_DIR/qualified_read.sql"
printf '\nSELECT COUNT(*) FROM `resourcespace`.`resource`;\n' >> "$TMP_DIR/qualified_read.sql"
if RESTORE_DB_MODE="$RESTORE_DB_MODE" DB_CONTAINER="$DB_CONTAINER" \
    DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_ADMIN_USER="$DB_ADMIN_USER" \
    DB_ADMIN_PASSWORD="$DB_ADMIN_PASSWORD" \
    "$RESTORE" "$TMP_DIR/qualified_read.sql" > "$TMP_DIR/qualified.out" 2> "$TMP_DIR/qualified.err"; then
    echo "expected qualified production read to fail for restricted temp user" >&2
    exit 1
fi
grep -qi 'import into temporary database failed' "$TMP_DIR/qualified.err" || {
    echo "qualified read did not fail at restricted import" >&2
    cat "$TMP_DIR/qualified.err" >&2
    exit 1
}

# --- cleanup verification ----------------------------------------------------
after_db="$(admin_query "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE 'hmcc_restore_smoke_%';")"
after_users="$(admin_query "SELECT COUNT(*) FROM mysql.user WHERE user LIKE 'hmccrs_%';")"
if [[ "$after_db" != "$before_db" || "$after_users" != "$before_users" ]]; then
    echo "restore smoke left temporary DB/user behind (db $before_db->$after_db, users $before_users->$after_users)" >&2
    exit 1
fi
log "PASS restore smoke DEFINER/malicious/local-cleanup tests"
