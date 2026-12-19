<?php
/**
 * Backfill official ResourceSpace resource_face rows into
 * hmcc_face_observation.
 *
 * Shared implementation used by scripts/sync_face_observations.php and PHP
 * tests. Reads core resource_face/resource/hmcc_item only; writes only
 * hmcc_face_observation and (optionally) a deduped hmcc_job cluster_faces row.
 * Never deletes or overwrites existing observations.
 */

namespace Hmcc\People;

class FaceObservationSync
{
    public const MODEL = 'official:insightface';

    /**
     * Normalise a 2048-byte float32 embedding into a unit-length
     * little-endian 2048-byte blob. Returns null if invalid.
     */
    public static function normalizeEmbedding($raw): ?string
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
    public static function validateBbox($raw): ?string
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

    /**
     * Mirror missing official faces into hmcc_face_observation.
     *
     * @param int $limit maximum number of new observations to plan/insert (0 = no limit)
     * @param bool $dryRun count/validate only; no writes and no job enqueue
     * @param bool $enqueue enqueue deduped cluster_faces job when rows inserted
     * @param list<int> $resourceIds optional scope (empty = all official rows)
     * @return array<string,int|bool>
     */
    public static function run(int $limit = 0, bool $dryRun = false, bool $enqueue = true, array $resourceIds = array()): array
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('limit must be >= 0');
        }

        $scopeSql = '';
        $scopeParams = array();
        if (!empty($resourceIds)) {
            $scopeIds = array();
            foreach ($resourceIds as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $scopeIds[$id] = $id;
                }
            }
            if (empty($scopeIds)) {
                return array(
                    'core_rows' => 0,
                    'scanned' => 0,
                    'existing' => 0,
                    'to_insert' => 0,
                    'inserted' => 0,
                    'skipped_invalid' => 0,
                    'skipped_inactive_or_rejected' => 0,
                    'limited_out' => 0,
                    'enqueued_cluster' => false,
                    'dry_run' => $dryRun,
                );
            }
            $scopeIds = array_values($scopeIds);
            $scopeSql = ' AND rf.resource IN (' . ps_param_insert(count($scopeIds)) . ')';
            $scopeParams = ps_param_fill($scopeIds, 'i');
        }

        $totalOfficial = (int) ps_value(
            'SELECT COUNT(*) AS `value` FROM resource_face rf WHERE 1=1' . $scopeSql,
            $scopeParams,
            0
        );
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
                AND (i.id IS NULL OR (i.review_state <> 'reject' AND i.quarantined_at IS NULL))"
                . $scopeSql
                . ' ORDER BY rf.ref ASC',
            $scopeParams
        );

        $scanned = count($rows);
        $existing = 0;
        $toInsert = 0;
        $skippedInvalid = 0;
        $limitedOut = 0;
        $planned = array();

        foreach ($rows as $row) {
            if ((int) ($row['already_mirrored'] ?? 0) === 1) {
                $existing++;
                continue;
            }
            $bboxJson = self::validateBbox($row['bbox'] ?? null);
            $embedding = self::normalizeEmbedding($row['vector_blob'] ?? null);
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
            if ($limit > 0 && $toInsert >= $limit) {
                $limitedOut++;
                continue;
            }
            $toInsert++;
            if ($dryRun) {
                continue;
            }
            $planned[] = array(
                'resource_id' => (int) $row['resource'],
                'source_ref' => (int) $row['ref'],
                'bbox_json' => $bboxJson,
                'det_score' => $score,
                'embedding_hex' => bin2hex($embedding),
            );
        }

        $inserted = 0;
        $enqueued = false;
        if (!$dryRun && count($planned) > 0) {
            $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
            if ($useCoreTransactions) {
                if (!db_begin_transaction('hmcc_sync_faces')) {
                    throw new \RuntimeException('Could not start transaction');
                }
            } else {
                ps_query('START TRANSACTION', array(), '', -1, false, 0);
            }
            try {
                foreach ($planned as $item) {
                    if ($item['det_score'] === null) {
                        ps_query(
                            "INSERT INTO hmcc_face_observation
                                (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score,
                                 embedding_blob, model, created_at)
                             VALUES (?, 'resource_face', ?, NULL, ?, NULL, UNHEX(?), ?, NOW())",
                            array(
                                'i', $item['resource_id'],
                                'i', $item['source_ref'],
                                's', $item['bbox_json'],
                                's', $item['embedding_hex'],
                                's', self::MODEL,
                            )
                        );
                    } else {
                        ps_query(
                            "INSERT INTO hmcc_face_observation
                                (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score,
                                 embedding_blob, model, created_at)
                             VALUES (?, 'resource_face', ?, NULL, ?, ?, UNHEX(?), ?, NOW())",
                            array(
                                'i', $item['resource_id'],
                                'i', $item['source_ref'],
                                's', $item['bbox_json'],
                                'd', $item['det_score'],
                                's', $item['embedding_hex'],
                                's', self::MODEL,
                            )
                        );
                    }
                    $inserted++;
                }
                if ($inserted > 0 && $enqueue) {
                    $payload = json_encode(array('trigger' => 'sync_face_observations'), JSON_UNESCAPED_SLASHES);
                    ps_query(
                        "INSERT INTO hmcc_job
                            (type, payload_json, dedupe_key, status, priority, attempts, max_attempts,
                             rerun_requested, available_at, created_at, updated_at)
                         VALUES ('cluster_faces', ?, 'cluster_faces', 'queued', 50, 0, 3, 0, NOW(), NOW(), NOW())
                         ON DUPLICATE KEY UPDATE
                            payload_json = VALUES(payload_json),
                            priority = VALUES(priority),
                            rerun_requested = IF(status = 'running', 1,
                                IF(status IN ('succeeded','failed','cancelled'), 0, rerun_requested)),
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
                        throw new \RuntimeException('Could not commit transaction');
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

        return array(
            'core_rows' => $totalOfficial,
            'scanned' => $scanned,
            'existing' => $existing,
            'to_insert' => $toInsert,
            'inserted' => $inserted,
            'skipped_invalid' => $skippedInvalid,
            'skipped_inactive_or_rejected' => max(0, $totalOfficial - $scanned),
            'limited_out' => $limitedOut,
            'enqueued_cluster' => $enqueued,
            'dry_run' => $dryRun,
        );
    }
}
