#!/usr/bin/env php
<?php
/**
 * HMCC Workspace scheduled jobs wrapper (run from host cron inside the
 * ResourceSpace container).
 *
 * Current scheduled work:
 *  - Quarantine::purgeExpired(): permanently removes expired, human-rejected
 *    resources from _Quarantine for finalized (not reopened) events, using
 *    ResourceSpace core delete_resource() with admin context and audit.
 *
 * Scheduled hooks that run synchronously today (kept here as documented
 * runners for future asynchronous queue work):
 *  - Event finalization: triggered synchronously by review.events.finalize
 *    (Hmcc\Review\Finalizer::finalize).
 *  - Reindex/retry maintenance: ResourceSpace core jobs/worker handle their
 *    own queues; no additional plugin table work is pending.
 *
 * Usage inside the container (cwd /var/www/resourcespace):
 *   php /path/to/hmcc_cron.php
 *
 * Environment overrides:
 *   HMCC_RS_ROOT      ResourceSpace docroot (default /var/www/resourcespace)
 *   HMCC_CRON_USER    ResourceSpace admin user ref (default: first admin-group user, else 1)
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "hmcc_cron: CLI only\n");
    exit(1);
}

$rsRoot = getenv('HMCC_RS_ROOT') ?: '/var/www/resourcespace';
$cronUserRef = (int) (getenv('HMCC_CRON_USER') ?: 0);

if (!is_file($rsRoot . '/include/boot.php')) {
    fwrite(STDERR, "hmcc_cron: ResourceSpace boot.php not found under $rsRoot\n");
    exit(1);
}

$suppress_headers = true;
require $rsRoot . '/include/boot.php';
include_plugin_config('hmcc_workspace');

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

$cronUser = get_user($cronUserRef);
if (!is_array($cronUser) || empty($cronUser['ref'])) {
    fwrite(STDERR, "hmcc_cron: cron admin user $cronUserRef not found\n");
    exit(1);
}
setup_user($cronUser);
$GLOBALS['use_error_exception'] = true;

$pluginRoot = $rsRoot . '/plugins/hmcc_workspace';
if (!is_file($pluginRoot . '/include/Review/Quarantine.php')) {
    fwrite(STDERR, "hmcc_cron: hmcc_workspace plugin is not installed under $pluginRoot\n");
    exit(1);
}
require_once $pluginRoot . '/include/Review/Quarantine.php';

try {
    $purged = \Hmcc\Review\Quarantine::purgeExpired();
    echo 'hmcc_cron: ' . date('Y-m-d H:i:s T') . " quarantine_purged=$purged\n";
} catch (\Hmcc\ApiException $e) {
    if ($e->errorCode === 'quarantine_collection_unavailable') {
        // A fresh/demo install without review setup has no _Quarantine yet.
        echo 'hmcc_cron: ' . date('Y-m-d H:i:s T') . ' quarantine_purged=0 (' . $e->getMessage() . ")\n";
        exit(0);
    }
    fwrite(STDERR, 'hmcc_cron: ERROR ' . $e->getMessage() . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'hmcc_cron: ERROR ' . $e->getMessage() . "\n");
    exit(1);
}

exit(0);
