<?php
/**
 * HMCC Workspace job administration service (Task 14).
 *
 * Reads hmcc_job only and exposes a narrow admin view for the Jobs/status
 * page. Every read and mutation requires an authenticated ResourceSpace
 * session holding hmcc_job_admin (admin 'a' is implicit via Auth::can) and the
 * actor userId must match the session actor.
 *
 * - list(): filtered, paginated queue view with decoded payload/result,
 *   deterministic order created_at DESC, priority ASC, id DESC, and global
 *   per-status counts. Never exposes environment/config values.
 * - retry(): explicitly requeues failed or cancelled jobs only, clearing
 *   terminal fields/attempts while preserving identity/payload/priority/
 *   max_attempts, inside a transaction with a job.retry audit row.
 *   queued/running/succeeded jobs are rejected with 409 invalid_state.
 */

namespace Hmcc;

use Hmcc\Review\Events;

require_once __DIR__ . '/Auth.php';
require_once dirname(__DIR__) . '/include/Review/Events.php';

class Jobs
{
    public const STATUSES = array('queued', 'running', 'succeeded', 'failed', 'cancelled');
    public const DEFAULT_PER_PAGE = 25;
    public const MAX_PER_PAGE = 100;

    public const LIST_COLUMNS = 'id, type, payload_json, dedupe_key, status, priority, attempts,
        max_attempts, available_at, locked_at, locked_by, last_error, result_json,
        rerun_requested, created_at, updated_at, finished_at';

    /**
     * Paginated job list for job administrators.
     *
     * @return array{items:list<array>,total:int,page:int,per_page:int,total_pages:int,counts:array<string,int>}
     */
    public static function list(
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE,
        ?string $status = null,
        int $userId = 0
    ): array {
        $actorId = self::resolveActor($userId);
        Events::requireActor($actorId, 'hmcc_job_admin');

        if ($page < 1) {
            Api::error('invalid_page', 'page must be a positive integer', 400);
        }
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            Api::error(
                'invalid_per_page',
                'per_page must be between 1 and ' . self::MAX_PER_PAGE,
                400
            );
        }

        $statusFilter = null;
        if ($status !== null) {
            $normalized = strtolower(trim($status));
            if ($normalized !== '') {
                if (!in_array($normalized, self::STATUSES, true)) {
                    Api::error(
                        'invalid_status',
                        'status must be one of: ' . implode(', ', self::STATUSES),
                        400
                    );
                }
                $statusFilter = $normalized;
            }
        }

        $where = '';
        $params = array();
        if ($statusFilter !== null) {
            $where = ' WHERE status = ?';
            $params = array('s', $statusFilter);
        }

        $total = (int) ps_value(
            'SELECT COUNT(*) AS `value` FROM hmcc_job' . $where,
            $params,
            0
        );

        $counts = array_fill_keys(self::STATUSES, 0);
        $countRows = ps_query(
            'SELECT status, COUNT(*) AS `count` FROM hmcc_job GROUP BY status',
            array()
        );
        foreach ($countRows as $countRow) {
            $key = (string) ($countRow['status'] ?? '');
            if (array_key_exists($key, $counts)) {
                $counts[$key] = (int) ($countRow['count'] ?? 0);
            }
        }

        $offset = ($page - 1) * $perPage;
        $limitSql = (int) $perPage;
        $offsetSql = (int) $offset;
        $rows = ps_query(
            'SELECT ' . self::LIST_COLUMNS . ' FROM hmcc_job' . $where
                . ' ORDER BY created_at DESC, priority ASC, id DESC'
                . ' LIMIT ' . $limitSql . ' OFFSET ' . $offsetSql,
            $params
        );

        $items = array();
        foreach ($rows as $row) {
            $items[] = self::normalizeJob($row);
        }

        return array(
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 0,
            'counts' => $counts,
        );
    }

    /**
     * Requeue a failed, cancelled or stale running job after an explicit admin
     * decision. Running jobs are stale when locked_at is older than the
     * configured hmcc_job_stale_seconds threshold (default 1800; <=0 falls
     * back to 1800). Fresh running jobs are rejected with 409. Returns the
     * refreshed job row.
     */
    public static function retry(int $jobId, int $userId): array
    {
        $actorId = self::resolveActor($userId);
        Events::requireActor($actorId, 'hmcc_job_admin');

        if ($jobId <= 0) {
            Api::error('not_found', 'Job not found', 404);
        }
        $staleSeconds = self::staleSeconds();

        return self::runInTransaction('hmcc_jobs_retry', function () use ($jobId, $actorId, $staleSeconds): array {
            $rows = ps_query(
                'SELECT ' . self::LIST_COLUMNS . ',
                        TIMESTAMPDIFF(SECOND, locked_at, NOW()) AS locked_age_seconds
                   FROM hmcc_job WHERE id = ? FOR UPDATE',
                array('i', $jobId)
            );
            if (count($rows) === 0) {
                Api::error('not_found', 'Job not found', 404);
            }
            $before = $rows[0];
            $previousStatus = (string) ($before['status'] ?? '');
            $retryable = in_array($previousStatus, array('failed', 'cancelled'), true);
            if ($previousStatus === 'running') {
                $lockedAge = $before['locked_age_seconds'] ?? null;
                if (($before['locked_at'] ?? null) !== null
                    && $lockedAge !== null
                    && (int) $lockedAge >= $staleSeconds
                ) {
                    $retryable = true;
                }
            }
            if (!$retryable) {
                Api::error(
                    'invalid_state',
                    'Only failed, cancelled or stale running jobs can be retried (current status: '
                        . $previousStatus . ')',
                    409
                );
            }

            ps_query(
                "UPDATE hmcc_job
                    SET status = 'queued',
                        attempts = 0,
                        available_at = NOW(),
                        locked_at = NULL,
                        locked_by = NULL,
                        last_error = NULL,
                        result_json = NULL,
                        finished_at = NULL,
                        rerun_requested = 0,
                        updated_at = NOW()
                  WHERE id = ?",
                array('i', $jobId)
            );

            $afterRows = ps_query(
                'SELECT ' . self::LIST_COLUMNS . ' FROM hmcc_job WHERE id = ?',
                array('i', $jobId)
            );
            if (count($afterRows) === 0) {
                Api::error('not_found', 'Job not found', 404);
            }
            $afterRow = $afterRows[0];
            $after = self::normalizeJob($afterRow);

            $eventId = self::eventIdFromPayload($before['payload_json'] ?? null);
            $beforeNormalized = self::normalizeJob($before);
            $auditId = Events::audit($actorId, 'job.retry', 'job', $jobId, $eventId, array(
                'job_id' => $jobId,
                'type' => (string) ($afterRow['type'] ?? ''),
                'dedupe_key' => $afterRow['dedupe_key'] ?? null,
                'before' => array(
                    'status' => $previousStatus,
                    'attempts' => (int) ($beforeNormalized['attempts'] ?? 0),
                    'max_attempts' => (int) ($beforeNormalized['max_attempts'] ?? 0),
                    'priority' => (int) ($beforeNormalized['priority'] ?? 0),
                    'available_at' => $beforeNormalized['available_at'],
                    'locked_at' => $beforeNormalized['locked_at'],
                    'locked_by' => $beforeNormalized['locked_by'],
                    'last_error' => $beforeNormalized['last_error'],
                    'result_json' => $beforeNormalized['result_json'],
                    'finished_at' => $beforeNormalized['finished_at'],
                ),
                'after' => array(
                    'status' => 'queued',
                    'attempts' => (int) ($after['attempts'] ?? 0),
                    'max_attempts' => (int) ($after['max_attempts'] ?? 0),
                    'priority' => (int) ($after['priority'] ?? 0),
                    'available_at' => $after['available_at'],
                    'locked_at' => $after['locked_at'],
                    'locked_by' => $after['locked_by'],
                    'last_error' => $after['last_error'],
                    'result_json' => $after['result_json'],
                    'finished_at' => $after['finished_at'],
                ),
                'audit_id' => null,
            ));
            // Store the audit row id in the returned job summary for callers
            // that surface it; the persisted job row remains unchanged.
            $after['audit_id'] = $auditId;
            return $after;
        });
    }

    /**
     * Resolve userId=0 to the current session actor; explicit ids must still
     * match the session (checked by Events::requireActor()).
     */
    private static function resolveActor(int $userId): int
    {
        if ($userId > 0) {
            return $userId;
        }
        return (int) ($GLOBALS['userref'] ?? 0);
    }

    private static function staleSeconds(): int
    {
        $value = Library::configInt('hmcc_job_stale_seconds', 1800);
        return $value > 0 ? $value : 1800;
    }

    /**
     * Normalize one hmcc_job row for API/UI output.
     */
    private static function normalizeJob(array $row): array
    {
        $payloadJson = $row['payload_json'] ?? null;
        $resultJson = $row['result_json'] ?? null;

        return array(
            'id' => (int) ($row['id'] ?? 0),
            'type' => (string) ($row['type'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'dedupe_key' => $row['dedupe_key'] !== null ? (string) $row['dedupe_key'] : null,
            'payload_json' => $payloadJson !== null ? (string) $payloadJson : null,
            'payload' => self::decodeJson($payloadJson),
            'priority' => (int) ($row['priority'] ?? 0),
            'attempts' => (int) ($row['attempts'] ?? 0),
            'max_attempts' => (int) ($row['max_attempts'] ?? 0),
            'rerun_requested' => (int) ($row['rerun_requested'] ?? 0),
            'available_at' => self::nullableString($row['available_at'] ?? null),
            'locked_at' => self::nullableString($row['locked_at'] ?? null),
            'locked_by' => self::nullableString($row['locked_by'] ?? null),
            'last_error' => self::nullableString($row['last_error'] ?? null),
            'result_json' => $resultJson !== null ? (string) $resultJson : null,
            'result' => self::decodeJson($resultJson),
            'created_at' => self::nullableString($row['created_at'] ?? null),
            'updated_at' => self::nullableString($row['updated_at'] ?? null),
            'finished_at' => self::nullableString($row['finished_at'] ?? null),
        );
    }

    private static function nullableString($value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Decode a JSON column; return null for NULL/empty, decoded value when
     * valid JSON, or the raw string when malformed.
     */
    private static function decodeJson($raw)
    {
        if ($raw === null) {
            return null;
        }
        $text = (string) $raw;
        if (trim($text) === '') {
            return null;
        }
        $decoded = json_decode($text, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
        return $text;
    }

    private static function eventIdFromPayload($raw): ?int
    {
        $decoded = self::decodeJson($raw);
        if (is_array($decoded) && isset($decoded['event_id']) && is_numeric($decoded['event_id'])) {
            $eventId = (int) $decoded['event_id'];
            if ($eventId > 0) {
                return $eventId;
            }
        }
        return null;
    }

    private static function runInTransaction(string $label, callable $callback)
    {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        $previousFlag = $GLOBALS['sql_transaction_in_progress'] ?? null;
        $previousUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['use_error_exception'] = true;

        if ($useCoreTransactions) {
            if (!db_begin_transaction($label)) {
                $GLOBALS['use_error_exception'] = $previousUseError;
                Api::error('transaction_failed', 'Could not start a database transaction', 500);
            }
        } else {
            $GLOBALS['sql_transaction_in_progress'] = true;
            ps_query('START TRANSACTION', array(), '', -1, false, 0);
        }

        try {
            $result = $callback();
            if ($useCoreTransactions) {
                if (!db_end_transaction($label)) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction($label);
                } else {
                    ps_query('ROLLBACK', array(), '', -1, false, 0);
                }
            } catch (\Throwable $ignore) {
                // Preserve the original failure.
            }
            throw $e;
        } finally {
            $GLOBALS['use_error_exception'] = $previousUseError;
            if (!$useCoreTransactions) {
                if ($previousFlag === null) {
                    unset($GLOBALS['sql_transaction_in_progress']);
                } else {
                    $GLOBALS['sql_transaction_in_progress'] = $previousFlag;
                }
            } elseif ($previousFlag !== null) {
                $GLOBALS['sql_transaction_in_progress'] = $previousFlag;
            }
        }
    }
}
