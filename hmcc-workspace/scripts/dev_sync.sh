#!/usr/bin/env bash
#
# Sync the hmcc_workspace plugin into the running ResourceSpace 11 demo,
# activate it, and idempotently install its schema + seed rows.
#
# Usage:
#   ./scripts/dev_sync.sh
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

CONTAINER="resourcespace11"
PLUGIN_SRC="$REPO_DIR/plugin/hmcc_workspace"
PLUGIN_DST="/var/www/resourcespace/plugins/hmcc_workspace"

echo "==> Copying plugin into $CONTAINER:$PLUGIN_DST"
docker exec "$CONTAINER" rm -rf "$PLUGIN_DST"
docker cp "$PLUGIN_SRC" "$CONTAINER:$PLUGIN_DST"
docker exec "$CONTAINER" chown -R www-data:www-data "$PLUGIN_DST"

echo "==> Activating plugin and installing schema (idempotent)"
docker exec -i "$CONTAINER" php <<'PHP'
<?php
$suppress_headers = true;
require '/var/www/resourcespace/include/boot.php';
setup_user(get_user(1));

// Surface SQL errors as exceptions so a failed install exits non-zero.
$GLOBALS['use_error_exception'] = true;

activate_plugin('hmcc_workspace');
CheckDBStruct('/var/www/resourcespace/plugins/hmcc_workspace/dbstruct', true);
require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Schema.php';
hmcc_apply_schema_constraints();

$tables = array(
    'hmcc_event', 'hmcc_batch', 'hmcc_item',
    'hmcc_duplicate_run', 'hmcc_duplicate_group', 'hmcc_duplicate_member',
    'hmcc_action_label', 'hmcc_action_suggestion',
    'hmcc_person', 'hmcc_face_observation', 'hmcc_face_cluster', 'hmcc_face_cluster_member',
    'hmcc_job', 'hmcc_audit',
);
$rows = ps_query("SHOW TABLES LIKE 'hmcc\\_%'", array(), '', -1, false);
$found = array();
foreach ($rows as $row) {
    $found[] = reset($row);
}
$missing = array_diff($tables, $found);
if (count($missing) > 0) {
    fwrite(STDERR, "dev_sync: missing tables: " . implode(', ', $missing) . "\n");
    exit(1);
}
$labels = (int) ps_value("SELECT COUNT(*) AS `value` FROM hmcc_action_label", array(), 0);
echo "dev_sync: 14 hmcc_* tables present, $labels action labels seeded\n";
PHP
