#!/usr/bin/env bash
#
# HMCC FILM nightly backup: MariaDB/ResourceSpace dump (encrypted with age)
# uploaded to Backblaze B2, plus an append-only checksum copy of Wasabi
# originals into B2.
#
# Usage:
#   DB_PASSWORD=... AGE_RECIPIENT=age1... \
#   B2_REMOTE=b2 B2_BUCKET=hmcc-film-backup \
#   WASABI_REMOTE=wasabi WASABI_BUCKET=hmcc-film-originals \
#   ./scripts/backup.sh [--dry-run]
#
# Environment (see deploy/.env.example):
#   DB_HOST (127.0.0.1), DB_PORT (3306), DB_NAME (resourcespace),
#   DB_USER (resourcespace), DB_PASSWORD (required unless MYSQL_PWD set)
#   AGE_RECIPIENT or AGE_KEY_FILE (age identity; public key derived) or
#   AGE_RECIPIENTS_FILE (age -R recipients file)
#   B2_REMOTE + B2_BUCKET (required)
#   WASABI_REMOTE + WASABI_BUCKET (required for originals copy)
#   BACKUP_DIR (/var/backups/hmcc), BACKUP_TMP_DIR (system temp)
#   RCLONE_CONFIG, RCLONE_TRANSFERS (4), RCLONE_CHECKERS (8)
#   ORIGINALS_PREFIX (hmcc-originals) — prefix under B2 bucket
#   BACKUP_DB_PREFIX (hmcc-db)
#
# Notes:
#  - Uses MYSQL_PWD (never argv/--password) and never prints secrets.
#  - Originals are copied with `rclone copy --checksum`, which is
#    append/update-only and NEVER deletes files from B2. Run `rclone check`
#    periodically; lifecycle deletion is a separate deliberate operation.
#  - Exits non-zero on the first failed step; temporary files are always
#    removed via trap.
set -euo pipefail

SCRIPT_NAME="$(basename "$0")"
DRY_RUN=0

usage() {
    sed -n '2,36p' "$0" | sed 's/^# \{0,1\}//'
}

for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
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

require_tool() {
    local tool="$1"
    if ! command -v "$tool" >/dev/null 2>&1; then
        die "required tool '$tool' was not found in PATH"
    fi
}

file_size() {
    local file="$1"
    if command -v stat >/dev/null 2>&1; then
        stat -c '%s' "$file" 2>/dev/null || stat -f '%z' "$file"
    else
        wc -c < "$file" | tr -d ' '
    fi
}

# --- configuration / validation ----------------------------------------------
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-resourcespace}"
DB_USER="${DB_USER:-resourcespace}"
DB_PASSWORD="${DB_PASSWORD:-${MYSQL_PWD:-}}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/hmcc}"
BACKUP_TMP_DIR="${BACKUP_TMP_DIR:-}"
AGE_RECIPIENT="${AGE_RECIPIENT:-}"
AGE_KEY_FILE="${AGE_KEY_FILE:-}"
AGE_RECIPIENTS_FILE="${AGE_RECIPIENTS_FILE:-}"
B2_REMOTE="${B2_REMOTE:-}"
B2_BUCKET="${B2_BUCKET:-}"
WASABI_REMOTE="${WASABI_REMOTE:-}"
WASABI_BUCKET="${WASABI_BUCKET:-}"
ORIGINALS_PREFIX="${ORIGINALS_PREFIX:-hmcc-originals}"
BACKUP_DB_PREFIX="${BACKUP_DB_PREFIX:-hmcc-db}"
RCLONE_CONFIG="${RCLONE_CONFIG:-}"
RCLONE_TRANSFERS="${RCLONE_TRANSFERS:-4}"
RCLONE_CHECKERS="${RCLONE_CHECKERS:-8}"

[[ -n "$DB_NAME" ]] || die "DB_NAME must not be empty"
[[ -n "$DB_USER" ]] || die "DB_USER must not be empty"
[[ -n "$DB_PASSWORD" ]] || die "DB_PASSWORD (or MYSQL_PWD) is required"
[[ -n "$B2_REMOTE" && -n "$B2_BUCKET" ]] || die "B2_REMOTE and B2_BUCKET are required"
[[ -n "$WASABI_REMOTE" && -n "$WASABI_BUCKET" ]] || die "WASABI_REMOTE and WASABI_BUCKET are required"

if [[ -n "$AGE_RECIPIENT" ]]; then
    AGE_MODE="recipient"
elif [[ -n "$AGE_RECIPIENTS_FILE" ]]; then
    [[ -r "$AGE_RECIPIENTS_FILE" ]] || die "AGE_RECIPIENTS_FILE is not readable"
    AGE_MODE="recipients_file"
elif [[ -n "$AGE_KEY_FILE" ]]; then
    [[ -r "$AGE_KEY_FILE" ]] || die "AGE_KEY_FILE is not readable"
    AGE_MODE="key_file"
else
    die "one of AGE_RECIPIENT, AGE_KEY_FILE or AGE_RECIPIENTS_FILE is required"
fi

require_tool mysqldump
require_tool gzip
require_tool age
require_tool rclone
if [[ "$AGE_MODE" == "key_file" ]]; then
    require_tool age-keygen
fi

if [[ -n "$BACKUP_TMP_DIR" ]]; then
    mkdir -p "$BACKUP_TMP_DIR" 2>/dev/null || die "could not create BACKUP_TMP_DIR"
    TMP_BASE="$BACKUP_TMP_DIR"
else
    TMP_BASE="${TMPDIR:-/tmp}"
fi
WORK_DIR="$(mktemp -d "$TMP_BASE/hmcc-backup.XXXXXX")" || die "could not create temporary backup directory"
cleanup() {
    rm -rf "$WORK_DIR"
}
trap cleanup EXIT INT TERM

TS="$(date -u +%Y%m%dT%H%M%SZ)"
OUT_NAME="${BACKUP_DB_PREFIX}-${TS}.sql.gz.age"
DUMP_ENC="$WORK_DIR/$OUT_NAME"
LOCAL_DIR="$BACKUP_DIR/db"
LOCAL_PATH="$LOCAL_DIR/$OUT_NAME"
B2_ROOT="$B2_REMOTE:$B2_BUCKET"
B2_DB_TARGET="$B2_ROOT/hmcc-backups/db"
B2_ORIGINALS_TARGET="$B2_ROOT/$ORIGINALS_PREFIX"
WASABI_ROOT="$WASABI_REMOTE:$WASABI_BUCKET"

log "starting HMCC backup (dry_run=$DRY_RUN) db=$DB_NAME@$DB_HOST:$DB_PORT b2=$B2_ROOT wasabi=$WASABI_ROOT"

# --- 1. consistent DB dump + gzip + age encryption ---------------------------
log "step 1/4: dumping database '$DB_NAME' with --single-transaction --routines --events --triggers"
if [[ "$DRY_RUN" -eq 1 ]]; then
    log "dry-run: would run mysqldump (via MYSQL_PWD) | gzip | age > $OUT_NAME"
else
    if [[ "$AGE_MODE" == "recipient" ]]; then
        # shellcheck disable=SC2016
        MYSQL_PWD="$DB_PASSWORD" mysqldump \
            --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" \
            --single-transaction --routines --events --triggers \
            --no-tablespaces --default-character-set=utf8mb4 \
            "$DB_NAME" \
            | gzip -c \
            | age -r "$AGE_RECIPIENT" > "$DUMP_ENC"
    elif [[ "$AGE_MODE" == "recipients_file" ]]; then
        MYSQL_PWD="$DB_PASSWORD" mysqldump \
            --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" \
            --single-transaction --routines --events --triggers \
            --no-tablespaces --default-character-set=utf8mb4 \
            "$DB_NAME" \
            | gzip -c \
            | age -R "$AGE_RECIPIENTS_FILE" > "$DUMP_ENC"
    else
        RECIPIENT="$(age-keygen -y "$AGE_KEY_FILE")" || die "could not derive age recipient from AGE_KEY_FILE"
        MYSQL_PWD="$DB_PASSWORD" mysqldump \
            --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" \
            --single-transaction --routines --events --triggers \
            --no-tablespaces --default-character-set=utf8mb4 \
            "$DB_NAME" \
            | gzip -c \
            | age -r "$RECIPIENT" > "$DUMP_ENC"
    fi
    [[ -s "$DUMP_ENC" ]] || die "encrypted database dump is empty"
    DUMP_BYTES="$(file_size "$DUMP_ENC")"
    log "encrypted dump created: $OUT_NAME size_bytes=$DUMP_BYTES"
fi

# --- 2. keep a local copy in BACKUP_DIR --------------------------------------
log "step 2/4: saving local copy under $LOCAL_DIR"
if [[ "$DRY_RUN" -eq 1 ]]; then
    log "dry-run: would mkdir -p $LOCAL_DIR and copy $OUT_NAME"
else
    mkdir -p "$LOCAL_DIR" || die "could not create $LOCAL_DIR"
    cp "$DUMP_ENC" "$LOCAL_PATH" || die "could not write local backup copy"
    log "local backup saved: $LOCAL_PATH size_bytes=$(file_size "$LOCAL_PATH")"
fi

# --- 3. upload encrypted dump to B2 ------------------------------------------
log "step 3/4: uploading encrypted dump to $B2_DB_TARGET"
if [[ "$DRY_RUN" -eq 1 ]]; then
    log "dry-run: would run rclone copy $OUT_NAME $B2_DB_TARGET --checksum${RCLONE_CONFIG:+ --config $RCLONE_CONFIG}"
else
    RCLONE_ARGS=(copy "$LOCAL_PATH" "$B2_DB_TARGET" --checksum --stats-one-line)
    if [[ -n "$RCLONE_CONFIG" ]]; then
        RCLONE_ARGS+=(--config "$RCLONE_CONFIG")
    fi
    rclone "${RCLONE_ARGS[@]}" || die "rclone upload of database dump to B2 failed"
    log "database dump uploaded to B2: $B2_DB_TARGET/$OUT_NAME"
fi

# --- 4. copy Wasabi originals to B2 (append-only, checksum, no deletes) -----
log "step 4/4: copying originals from $WASABI_ROOT to $B2_ORIGINALS_TARGET (checksum, no deletes)"
if [[ "$DRY_RUN" -eq 1 ]]; then
    log "dry-run: would run rclone copy $WASABI_ROOT $B2_ORIGINALS_TARGET --checksum --fast-list --transfers $RCLONE_TRANSFERS --checkers $RCLONE_CHECKERS"
else
    RCLONE_ARGS=(
        copy "$WASABI_ROOT" "$B2_ORIGINALS_TARGET"
        --checksum --fast-list --stats-one-line
        --transfers "$RCLONE_TRANSFERS" --checkers "$RCLONE_CHECKERS"
    )
    if [[ -n "$RCLONE_CONFIG" ]]; then
        RCLONE_ARGS+=(--config "$RCLONE_CONFIG")
    fi
    rclone "${RCLONE_ARGS[@]}" || die "rclone originals copy to B2 failed"
    log "originals copy to B2 completed (append/update only; destination deletions are not performed)"
fi

log "HMCC backup completed successfully (db_archive=$OUT_NAME)"
