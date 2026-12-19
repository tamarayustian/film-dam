#!/usr/bin/env bash
#
# HMCC Workspace end-to-end acceptance smoke against the running local demo
# stack (resourcespace11 / resourcespace11-db / filestore volume).
#
# Flow:
#   setup PHP (disposable users/groups/fields/collections/event/batches/uploads,
#     validation rejects, CLIP vector fixtures, early finalize refusal)
#   -> real hmcc-worker image runs analyze_item then group_duplicates
#   -> verify PHP (analysis/timezone/ties, duplicate candidates, hidden staging,
#     permission denials, review decisions/optimistic precondition/undo/defer,
#     finalize chronological naming, reopen/lead change/re-finalize, quarantine
#     purge with mocked deadline, human People confirm/split/assign, human
#     Actions approve/reject + manual tag preservation, Review Focus checks)
#   -> real hmcc-worker image reruns analyze_item + group_duplicates
#   -> postcheck PHP (human decisions/names/tags unchanged after rerun)
#   -> cleanup PHP restores config/rows/resources and verifies demo baseline
#
# Cleanup always runs via trap on success/failure. Pre-existing/orphan rows are
# never deleted (R17): only fixture rows above captured baselines are removed.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

CONTAINER="${HMCC_E2E_CONTAINER:-resourcespace11}"
DB_CONTAINER="${HMCC_E2E_DB_CONTAINER:-resourcespace11-db}"
DB_USER="${HMCC_E2E_DB_USER:-resourcespace}"
DB_PASSWORD="${HMCC_E2E_DB_PASSWORD:-admin123}"
DB_NAME="${HMCC_E2E_DB_NAME:-resourcespace}"
NETWORK="${HMCC_E2E_NETWORK:-resourcespace11-demo_rs-network}"
FILESTORE_VOLUME="${HMCC_E2E_FILESTORE_VOLUME:-resourcespace11-demo_rs_filestore}"
WORKER_IMAGE="${HMCC_E2E_WORKER_IMAGE:-hmcc-worker:dev}"

TOKEN="E2E$(date -u +%H%M%S)${RANDOM}"
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/hmcc-e2e.XXXXXX")"
STATE_HOST="$TMP_DIR/state.json"
FIXTURE_DIR="/tmp/hmcc_e2e_${TOKEN}"
STATE_CTR="${FIXTURE_DIR}/state.json"
TEST_DST="/tmp/hmcc_e2e_tests"
STATE_CAPTURED=0

log() {
    printf '[e2e %s] %s\n' "$(date -u +%H:%M:%S)" "$*"
}

die() {
    log "ERROR: $*" >&2
    exit 1
}

cleanup_all() {
    local rc=$?
    trap - EXIT INT TERM
    set +e
    local cleanup_rc=0
    log "cleanup started (exit_code=$rc)"
    if [[ "$STATE_CAPTURED" == "1" && -f "$STATE_HOST" ]]; then
        if docker cp "$STATE_HOST" "${CONTAINER}:${STATE_CTR}" >/dev/null 2>&1; then
            docker exec "$CONTAINER" php "$TEST_DST/e2e/e2e_flow.php" cleanup "$STATE_CTR"
            cleanup_rc=$?
        else
            log "could not copy state file into container for cleanup" >&2
            cleanup_rc=1
        fi
    else
        log "no state file captured; no fixtures to remove"
    fi
    docker exec "$CONTAINER" rm -rf "$FIXTURE_DIR" "$TEST_DST" >/dev/null 2>&1 || true
    rm -rf "$TMP_DIR"
    if [[ "$cleanup_rc" -ne 0 ]]; then
        log "cleanup FAILED (rc=$cleanup_rc)" >&2
        if [[ "$rc" -eq 0 ]]; then
            rc=$cleanup_rc
        fi
    else
        log "cleanup finished"
    fi
    exit "$rc"
}
trap cleanup_all EXIT INT TERM

for tool in docker curl; do
    command -v "$tool" >/dev/null 2>&1 || die "required tool '$tool' not found"
done

log "checking demo stack containers ($CONTAINER, $DB_CONTAINER)"
docker ps --format '{{.Names}}' | grep -qx "$CONTAINER" || die "container $CONTAINER is not running"
docker ps --format '{{.Names}}' | grep -qx "$DB_CONTAINER" || die "container $DB_CONTAINER is not running"
docker volume inspect "$FILESTORE_VOLUME" >/dev/null 2>&1 || die "filestore volume $FILESTORE_VOLUME not found"
docker network inspect "$NETWORK" >/dev/null 2>&1 || die "docker network $NETWORK not found"

# Sync plugin + test helpers into the ResourceSpace container (same pattern as test_php.sh).
log "syncing plugin and e2e harness into $CONTAINER"
docker exec "$CONTAINER" rm -rf /var/www/resourcespace/plugins/hmcc_workspace "$TEST_DST"
docker cp "$REPO_DIR/plugin/hmcc_workspace" "$CONTAINER:/var/www/resourcespace/plugins/hmcc_workspace"
docker cp "$REPO_DIR/tests" "$CONTAINER:$TEST_DST"
docker exec "$CONTAINER" chown -R www-data:www-data /var/www/resourcespace/plugins/hmcc_workspace

# Ensure the worker image exists (check_all.sh builds it before calling us).
if ! docker image inspect "$WORKER_IMAGE" >/dev/null 2>&1; then
    log "building worker image $WORKER_IMAGE"
    docker build -q -t "$WORKER_IMAGE" "$REPO_DIR/worker" >/dev/null
fi

# --- disposable media fixtures inside the ResourceSpace container -----------
log "generating disposable JPEG/MP4 fixtures in $FIXTURE_DIR"
docker exec "$CONTAINER" mkdir -p "$FIXTURE_DIR"
docker exec -e FIXTURE_DIR="$FIXTURE_DIR" -i "$CONTAINER" php <<'PHP'
<?php
$dir = getenv('FIXTURE_DIR');
foreach (array('IMG_0001.jpg', 'IMG_0002.jpg', 'IMG_0003.jpg', 'IMG_0004.jpg') as $name) {
    $im = imagecreatetruecolor(1200, 800);
    $dark = imagecolorallocate($im, 40, 40, 40);
    $light = imagecolorallocate($im, 215, 215, 215);
    for ($y = 0; $y < 800; $y += 16) {
        for ($x = 0; $x < 1200; $x += 16) {
            $color = ((int) ($x / 16) + (int) ($y / 16)) % 2 === 0 ? $dark : $light;
            imagefilledrectangle($im, $x, $y, $x + 15, $y + 15, $color);
        }
    }
    imagejpeg($im, $dir . '/' . $name, 92);
    imagedestroy($im);
}
PHP
docker exec "$CONTAINER" exiftool -overwrite_original \
    -DateTimeOriginal='2031:09:14 09:30:00' \
    "$FIXTURE_DIR/IMG_0001.jpg" "$FIXTURE_DIR/IMG_0002.jpg" "$FIXTURE_DIR/IMG_0003.jpg" >/dev/null
docker exec "$CONTAINER" exiftool -overwrite_original \
    -DateTimeOriginal='2031:09:14 09:31:00' \
    "$FIXTURE_DIR/IMG_0004.jpg" >/dev/null
docker exec "$CONTAINER" ffmpeg -y -v error \
    -f lavfi -i testsrc2=size=640x360:rate=10:duration=3 \
    -c:v libx264 -pix_fmt yuv420p \
    -metadata creation_time=2031-09-14T01:31:05Z \
    "$FIXTURE_DIR/VIDEO_0001.mp4"

# Scramble key for worker filestore path resolution (demo config only; not printed).
SCRAMBLE_KEY="$(docker exec "$CONTAINER" php -r 'include "/var/www/resourcespace/include/config.php"; echo isset($scramble_key) ? $scramble_key : "";')"
[[ -n "$SCRAMBLE_KEY" ]] || die "could not read ResourceSpace scramble key from container config"

cp "$REPO_DIR/tests/e2e/run_worker_jobs.py" "$TMP_DIR/run_worker_jobs.py"

# --- phase 1: setup fixtures/uploads ---------------------------------------
log "phase 1/5: setup fixtures, permissions seed, uploads and validation"
set +e
docker exec "$CONTAINER" php "$TEST_DST/e2e/e2e_flow.php" setup "$TOKEN" "$FIXTURE_DIR" "$STATE_CTR"
SETUP_RC=$?
set -e
if docker cp "${CONTAINER}:${STATE_CTR}" "$STATE_HOST" >/dev/null 2>&1; then
    STATE_CAPTURED=1
fi
if [[ "$SETUP_RC" -ne 0 ]]; then
    die "setup phase failed (rc=$SETUP_RC)"
fi
[[ "$STATE_CAPTURED" == "1" ]] || die "state file was not produced by setup"

run_worker_stage() {
    local stage="$1"
    log "phase $stage: running real hmcc-worker image ($WORKER_IMAGE)"
    docker run --rm --network "$NETWORK" \
        -e HMCC_DB_HOST="$DB_CONTAINER" \
        -e HMCC_DB_PORT=3306 \
        -e HMCC_DB_NAME="$DB_NAME" \
        -e HMCC_DB_USER="$DB_USER" \
        -e HMCC_DB_PASSWORD="$DB_PASSWORD" \
        -e HMCC_FILESTORE_PATH=/var/www/resourcespace/filestore \
        -e HMCC_FILESTORE_SCRAMBLE_KEY="$SCRAMBLE_KEY" \
        -e HMCC_FILESTORE_EVENSPREAD=true \
        -e HMCC_WORKER_ID="hmcc-e2e-worker-${stage}-$$" \
        -e HMCC_WORKER_POLL_SECONDS=1 \
        -e HMCC_E2E_STATE=/e2e/state.json \
        -e HMCC_E2E_STAGE="$stage" \
        -v "${FILESTORE_VOLUME}:/var/www/resourcespace/filestore:ro" \
        -v "${TMP_DIR}:/e2e:ro" \
        "$WORKER_IMAGE" python /e2e/run_worker_jobs.py
}

# --- phase 2: real worker analyze_item + group_duplicates -------------------
run_worker_stage "all"

# --- phase 3: verify full workflow + all assertions -------------------------
log "phase 3/5: verify workflow, permissions, naming, quarantine, people, actions"
docker exec "$CONTAINER" php "$TEST_DST/e2e/e2e_flow.php" verify "$TOKEN" "$STATE_CTR"

# --- phase 4: rerun worker after human decisions ----------------------------
run_worker_stage "rerun"

# --- phase 5: postcheck no auto changes after rerun -------------------------
log "phase 5/5: postcheck human decisions unchanged after worker rerun"
docker exec "$CONTAINER" php "$TEST_DST/e2e/e2e_flow.php" postcheck "$TOKEN" "$STATE_CTR"

log "E2E SMOKE PASS"
# cleanup runs from EXIT trap and verifies demo baseline restoration
