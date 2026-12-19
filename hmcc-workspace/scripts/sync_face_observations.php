#!/usr/bin/env php
<?php
/**
 * HMCC Workspace: backfill existing official ResourceSpace face rows into
 * hmcc_face_observation.
 *
 * Reads core resource_face rows for active library resources (excluding
 * rejected/quarantined items), normalises the 512-d float32 vector to a
 * unit-length little-endian 2048-byte embedding blob, validates the bbox and
 * inserts missing observations with:
 *   source='resource_face', source_ref=resource_face.ref,
 *   model='official:insightface'
 *
 * Idempotent on (source='resource_face', source_ref). Existing plugin
 * observation rows are never deleted or overwritten. After inserting new
 * observations a single deduped cluster_faces job is enqueued (unless
 * --no-enqueue or --dry-run), matching the worker's queue upsert semantics.
 *
 * Usage inside the ResourceSpace container (cwd /var/www/resourcespace):
 *   php sync_face_observations.php [--dry-run] [--no-enqueue] [--limit=N]
 *
 * Environment overrides:
 *   HMCC_RS_ROOT    ResourceSpace docroot (default /var/www/resourcespace)
 *   HMCC_SYNC_USER  ResourceSpace admin user ref (falls back to first admin)
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "sync_face_observations: CLI only\n");
    exit(1);
}

$rsRoot = getenv('HMCC_RS_ROOT') ?: '/var/www/resourcespace';
$cronUserRef = (int) (getenv('HMCC_SYNC_USER') ?: getenv('HMCC_CRON_USER') ?: 0);
$dryRun = false;
$noEnqueue = false;
$limit = 0;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--no-enqueue') {
        $noEnqueue = true;
    } elseif (str_starts_with($arg, '--limit=')) {
        $limit = (int) substr($arg, 8);
        if ($limit <= 0) {
            fwrite(STDERR, "sync_face_observations: --limit must be a positive integer\n");
            exit(2);
        }
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php sync_face_observations.php [--dry-run] [--no-enqueue] [--limit=N]\n";
        exit(0);
    } else {
        fwrite(STDERR, "sync_face_observations: unknown argument $arg\n");
        exit(2);
    }
}

if (!is_file($rsRoot . '/include/boot.php')) {
    fwrite(STDERR, "sync_face_observations: ResourceSpace boot.php not found under $rsRoot\n");
    exit(1);
}

$suppress_headers = true;
require $rsRoot . '/include/boot.php';
include_plugin_config('hmcc_workspace');

$syncClass = $rsRoot . '/plugins/hmcc_workspace/include/People/FaceObservationSync.php';
if (!is_file($syncClass)) {
    fwrite(STDERR, "sync_face_observations: hmcc_workspace plugin is not installed under $rsRoot/plugins/hmcc_workspace\n");
    exit(1);
}

if ($cronUserRef <= 0 && function_exists('ps_query')) {
    $adminRows = ps_query(
        "SELECT u.ref AS `value`
           FROM `user` u
           JOIN usergroup g ON g.ref = u.usergroup
          WHERE FIND_IN_SET('a', REPLACE(COALESCE(g.permissions, ''), ' ', '')) > 0
          ORDER BY u.ref ASC
          LIMIT 1",
        array()
    );
    $cronUserRef = (int) ($adminRows[0]['value'] ?? 0);
}
if ($cronUserRef <= 0) {
    $cronUserRef = 1;
}
$adminUser = get_user($cronUserRef);
if (!is_array($adminUser) || empty($adminUser['ref'])) {
    fwrite(STDERR, "sync_face_observations: admin user $cronUserRef not found\n");
    exit(1);
}
setup_user($adminUser);
require_once $syncClass;
$GLOBALS['use_error_exception'] = true;

try {
    $counts = \Hmcc\People\FaceObservationSync::run($limit, $dryRun, !$noEnqueue);
    echo 'sync_face_observations: ' . date('Y-m-d H:i:s T')
        . ' core_rows=' . (int) $counts['core_rows']
        . ' scanned=' . (int) $counts['scanned']
        . ' existing=' . (int) $counts['existing']
        . ' to_insert=' . (int) $counts['to_insert']
        . ' inserted=' . (int) $counts['inserted']
        . ' skipped_invalid=' . (int) $counts['skipped_invalid']
        . ' skipped_inactive_or_rejected=' . (int) $counts['skipped_inactive_or_rejected']
        . ' limited_out=' . (int) $counts['limited_out']
        . ' enqueued_cluster=' . ($counts['enqueued_cluster'] ? 1 : 0)
        . ' dry_run=' . ($dryRun ? 1 : 0)
        . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'sync_face_observations: ERROR ' . $e->getMessage() . "\n");
    exit(1);
}
