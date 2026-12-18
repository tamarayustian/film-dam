#!/usr/bin/env bash
#
# Run the HMCC Workspace PHP tests inside the running ResourceSpace 11 demo.
#
# Usage:
#   ./scripts/test_php.sh [tests/php/<Test>.php]
#
# Copies the plugin and tests into the resourcespace11 container, then runs the
# runner with cwd /var/www/resourcespace so core paths resolve. The runner
# activates the plugin, installs its schema, and prints PASS/FAIL per test,
# exiting non-zero on any failure.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

CONTAINER="resourcespace11"
PLUGIN_SRC="$REPO_DIR/plugin/hmcc_workspace"
PLUGIN_DST="/var/www/resourcespace/plugins/hmcc_workspace"
TESTS_SRC="$REPO_DIR/tests/php"
TESTS_DST="/tmp/hmcc_tests"

TEST_ARG="${1:-}"

echo "==> Copying plugin into $CONTAINER:$PLUGIN_DST"
docker exec "$CONTAINER" rm -rf "$PLUGIN_DST"
docker cp "$PLUGIN_SRC" "$CONTAINER:$PLUGIN_DST"

echo "==> Copying tests into $CONTAINER:$TESTS_DST"
docker exec "$CONTAINER" rm -rf "$TESTS_DST"
docker cp "$TESTS_SRC" "$CONTAINER:$TESTS_DST"

if [[ -n "$TEST_ARG" ]]; then
    TEST_FILE="$(basename "$TEST_ARG")"
    docker exec -w /var/www/resourcespace "$CONTAINER" php "$TESTS_DST/run.php" "$TEST_FILE"
else
    docker exec -w /var/www/resourcespace "$CONTAINER" php "$TESTS_DST/run.php"
fi
