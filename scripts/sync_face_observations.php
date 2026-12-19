#!/usr/bin/env php
<?php
/**
 * HMCC Workspace: backfill existing official ResourceSpace face rows into
 * hmcc_face_observation.
 *
 * Reads ResourceSpace core resource_face rows for active library resources
 * (excluding rejected/quarantined items), normalises the 512-d float32 vector
 * to a unit-length little-endian 2048-byte embedding blob, validates the bbox
 * and inserts missing observations with:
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
$GLOBALS['use_error_exception'] = true;

/**
 * Normalise a 2048-byte float32 embedding into a unit-length little-endian
 * 2048-byte blob. Returns null if invalid.
 */
function hmcc_sync_face_embedding($raw): ?string
{
    if (!is_string($raw) || strlen($raw) !== 2048) {
        return null;
    }
    $values = unpack('g*', $raw);
    if (!is_array($values) || count($values) !== 512) {
        return null;
    }
    $sumSquares = 0.0;
    foreach ($values as $value) {
        if (!is_finite($value)) {
            return null;
        }
        $sumSquares += $value * $value;
    }
    $norm = sqrt($sumSquares);
    if (!is_finite($norm) || $norm <= 0.0) {
        return null;
    }
    $normalized = array();
    foreach ($values as $value) {
        $normalized[] = $value / $norm;
    }
    $blob = pack('g*', ...$normalized);
    return strlen($blob) === 2048 ? $blob : null;
}

/**
 * Validate a core resource_face bbox JSON array [x1,y1,x2,y2].
 */
function hmcc_sync_face_bbox($raw): ?string
{
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || count($decoded) !== 4) {
        return null;
    }
    $coords = array();
    foreach ($decoded as $value) {
        if (is_bool($value) || !is_numeric($value)) {
            return null;
        }
        $float = (float) $value;
        if (!is_finite($float)) {
            return null;
        }
        $coords[] = $float;
    }
    if ($coords[2] <= $coords[0] || $coords[3] <= $coords[1]) {
        return null;
    }
    $encoded = json_encode($coords, JSON_PRESERVE_ZERO_FRACTION);
    return is_string($encoded) ? $encoded : null;
}

try {
    $totalOfficial = (int) ps_value('SELECT COUNT(*) AS `value` FROM resource_face', array(), 0);
    $rows = ps_query(
        "SELECT rf.ref, rf.resource, rf.bbox, rf.det_score, rf.vector_blob,
                EXISTS(
                    SELECT 1 FROM hmcc_face_observation o
                     WHERE o.source = 'resource_face' AND o.source_ref = rf.ref
                ) AS already_mirrored
           FROM resource_face rf
           JOIN resource r ON r.ref = rf.resource
      LEFT JOIN hmcc_item i ON i.resource_id = rf.resource
          WHERE COALESCE(r.archive, 0) = 0
            AND (i.id IS NULL OR (i.review_state <> 'reject' AND i.quarantined_at IS NULL))
          ORDER BY rf.ref ASC",
        array()
    );

    $scanned = count($rows);
    $existing = 0;
    $toInsert = 0;
    $inserted = 0;
    $skippedInvalid = 0;
    $enqueued = false;
    $wouldInsert = array();

    foreach ($rows as $row) {
        if ((int) ($row['already_mirrored'] ?? 0) === 1) {
            $existing++;
            continue;
        }
        $bboxJson = hmcc_sync_face_bbox($row['bbox'] ?? null);
        $embedding = hmcc_sync_face_embedding($row['vector_blob'] ?? null);
        $score = null;
        if (isset($row['det_score']) && is_numeric($row['det_score'])) {
            $scoreFloat = (float) $row['det_score'];
            if (is_finite($scoreFloat)) {
                $score = $scoreFloat;
            }
        }
        if ($bboxJson === null || $embedding === null) {
            $skippedInvalid++;
            continue;
        }
        $toInsert++;
        if ($dryRun) {
            continue;
        }
        if ($limit > 0 && $inserted >= $limit) {
            continue;
        }
        $wouldInsert[] = array(
            'resource_id' => (int) $row['resource'],
            'source_ref' => (int) $row['ref'],
            'bbox_json' => $bboxJson,
            'det_score' => $score,
            'embedding_hex' => bin2hex($embedding),
        );
    }

    if (!$dryRun && count($wouldInsert) > 0) {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        if ($useCoreTransactions) {
            if (!db_begin_transaction('hmcc_sync_faces')) {
                throw new RuntimeException('Could not start transaction');
            }
        } else {
            ps_query('START TRANSACTION', array(), '', -1, false, 0);
        }
        try {
            foreach ($wouldInsert as $item) {
                if ($item['det_score'] === null) {
                    ps_query(
                        "INSERT INTO hmcc_face_observation
                            (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score,
                             embedding_blob, model, created_at)
                         VALUES (?, 'resource_face', ?, NULL, ?, NULL, UNHEX(?), 'official:insightface', NOW())",
                        array(
                            'i', $item['resource_id'],
                            'i', $item['source_ref'],
                            's', $item['bbox_json'],
                            's', $item['embedding_hex'],
                        )
                    );
                } else {
                    ps_query(
                        "INSERT INTO hmcc_face_observation
                            (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score,
                             embedding_blob, model, created_at)
                         VALUES (?, 'resource_face', ?, NULL, ?, ?, UNHEX(?), 'official:insightface', NOW())",
                        array(
                            'i', $item['resource_id'],
                            'i', $item['source_ref'],
                            's', $item['bbox_json'],
                            'd', $item['det_score'],
                            's', $item['embedding_hex'],
                        )
                    );
                }
                $inserted++;
            }
            if ($inserted > 0 && !$noEnqueue) {
                $payload = json_encode(array('trigger' => 'sync_face_observations'), JSON_UNESCAPED_SLASHES);
                ps_query(
                    "INSERT INTO hmcc_job
                        (type, payload_json, dedupe_key, status, priority, attempts, max_attempts,
                         available_at, created_at, updated_at)
                     VALUES ('cluster_faces', ?, 'cluster_faces', 'queued', 50, 0, 3, NOW(), NOW(), NOW())
                     ON DUPLICATE KEY UPDATE
                        payload_json = VALUES(payload_json),
                        priority = VALUES(priority),
                        available_at = IF(status IN ('succeeded','failed','cancelled'), NOW(), available_at),
                        locked_at = IF(status IN ('succeeded','failed','cancelled'), NULL, locked_at),
                        locked_by = IF(status IN ('succeeded','failed','cancelled'), NULL, locked_by),
                        last_error = IF(status IN ('succeeded','failed','cancelled'), NULL, last_error),
                        finished_at = IF(status IN ('succeeded','failed','cancelled'), NULL, finished_at),
                        attempts = IF(status IN ('succeeded','failed','cancelled'), 0, attempts),
                        status = IF(status IN ('succeeded','failed','cancelled'), 'queued', status),
                        updated_at = NOW()",
                    array('s', (string) $payload)
                );
                $enqueued = true;
            }
            if ($useCoreTransactions) {
                if (!db_end_transaction('hmcc_sync_faces')) {
                    throw new RuntimeException('Could not commit transaction');
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction('hmcc_sync_faces');
                } else {
                    ps_query('ROLLBACK', array(), '', -1, false, 0);
                }
            } catch (\Throwable $ignore) {
            }
            throw $e;
        }
    }

    $inactiveSkipped = max(0, $totalOfficial - $scanned);
    echo 'sync_face_observations: ' . date('Y-m-d H:i:s T')
        . ' core_rows=' . $totalOfficial
        . ' scanned=' . $scanned
        . ' existing=' . $existing
        . ' to_insert=' . $toInsert
        . ' inserted=' . $inserted
        . ' skipped_invalid=' . $skippedInvalid
        . ' skipped_inactive_or_rejected=' . $inactiveSkipped
        . ' enqueued_cluster=' . ($enqueued ? 1 : 0)
        . ' dry_run=' . ($dryRun ? 1 : 0)
        . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'sync_face_observations: ERROR ' . $e->getMessage() . "\n");
    exit(1);
}
