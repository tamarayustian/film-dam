<?php
/**
 * HMCC action suggestion backfill job enqueue service (Task 12).
 *
 * R10 boundary: this service reads ResourceSpace core rows read-only and
 * writes ONLY hmcc_job (deduped suggest_actions jobs) and hmcc_audit
 * (actions.backfill). It never writes core tables, never creates action
 * suggestions directly, and never approves/rejects anything.
 *
 * Scope:
 *  - event_id: hmcc_item rows for the event with review_state='keep',
 *    quarantined_at IS NULL, non-void batch and non-cancelled event.
 *  - collection_id: resources linked to the collection; accepted items only
 *    (keep, not quarantined, non-void batch/event) plus existing library
 *    resources with no hmcc_item row that are active/readable/not hidden.
 *  - resource_ids: explicit ids; each must exist (404 when unknown) and be
 *    active/readable/not hidden with the same item acceptance rule. Existing
 *    library assets without hmcc_item are allowed.
 *  Combinations of scopes are intersected. At least one explicit filter
 *  (event_id, collection_id or resource_ids) is required to avoid accidental
 *  library-wide runs.
 *
 * Limits: per-call limit defaults to 50 (configurable with plugin config
 * hmcc_action_backfill_limit, hard-capped at 50); when more resources are
 * eligible the summary reports limited=true/remaining and only the effective
 * limit is processed. Existing queued/running suggest_actions jobs are
 * skipped untouched; terminal jobs (succeeded/failed/cancelled) are requeued
 * with attempts=0, available_at=NOW() and refreshed payload; missing jobs
 * are inserted queued (type suggest_actions, priority 50, max_attempts 3,
 * dedupe_key suggest_actions:{resource_id}).
 *
 * Capabilities: requires hmcc_action_review or hmcc_job_admin (admin 'a'
 * implicit via Auth) and the authenticated session must match $userId.
 */
namespace Hmcc\Actions;

use Hmcc\Api;
use Hmcc\Library;
use Hmcc\Review\Events;

require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';
require_once dirname(__DIR__) . '/Review/Events.php';

class ActionRun
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 50;
    public const JOB_TYPE = 'suggest_actions';
    public const JOB_PRIORITY = 50;
    public const JOB_MAX_ATTEMPTS = 3;

    /**
     * Enqueue deduped suggest_actions jobs for accepted assets in scope.
     */
    public static function backfill(int $userId, array $scope): array
    {
        Events::requireActorWithAny($userId, array('hmcc_action_review', 'hmcc_job_admin'));

        $eventId = self::optionalPositiveInt($scope, 'event_id', 'invalid_event_id');
        $collectionId = self::optionalPositiveInt($scope, 'collection_id', 'invalid_collection_id');
        $resourceIds = self::parseResourceIds($scope);
        $requestedLimit = null;
        if (array_key_exists('limit', $scope) && $scope['limit'] !== null && $scope['limit'] !== '') {
            $requestedLimit = self::parsePositiveInt($scope['limit'], 'invalid_limit');
        }

        if ($eventId === null && $collectionId === null && $resourceIds === null) {
            Api::error(
                'invalid_scope',
                'At least one of event_id, collection_id or resource_ids is required',
                400
            );
        }

        // Validate explicit scope references exist (404).
        if ($eventId !== null) {
            $events = ps_query('SELECT id FROM hmcc_event WHERE id = ?', array('i', $eventId));
            if (count($events) === 0) {
                Api::error('not_found', 'Event not found', 404);
            }
        }
        if ($collectionId !== null) {
            $collections = ps_query('SELECT ref FROM collection WHERE ref = ?', array('i', $collectionId));
            if (count($collections) === 0) {
                Api::error('not_found', 'Collection not found', 404);
            }
        }
        if ($resourceIds !== null) {
            self::assertResourcesExist($resourceIds);
        }

        $requestedScope = array();
        if ($eventId !== null) {
            $requestedScope['event_id'] = $eventId;
        }
        if ($collectionId !== null) {
            $requestedScope['collection_id'] = $collectionId;
        }
        if ($resourceIds !== null) {
            $requestedScope['resource_ids'] = $resourceIds;
        }

        // Pre-scope candidate sets + reasons discovered while resolving scope.
        $skipped = array();
        $scopeSets = array();

        if ($eventId !== null) {
            $eventSet = array();
            $eventItems = ps_query(
                "SELECT i.resource_id, i.id AS item_id, i.event_id, i.review_state, i.quarantined_at,
                        b.status AS batch_status, e.status AS event_status
                   FROM hmcc_item i
                   LEFT JOIN hmcc_batch b ON b.id = i.batch_id
                   LEFT JOIN hmcc_event e ON e.id = i.event_id
                  WHERE i.event_id = ?
                  ORDER BY i.resource_id ASC, i.id ASC",
                array('i', $eventId)
            );
            foreach ($eventItems as $row) {
                $rid = (int) $row['resource_id'];
                $reason = self::itemRejectionReason($row);
                if ($reason !== null) {
                    $skipped[$rid] = $reason;
                    continue;
                }
                $eventSet[] = $rid;
            }
            $scopeSets[] = $eventSet;
        }

        if ($collectionId !== null) {
            $collectionRows = ps_query(
                'SELECT cr.resource AS resource_id FROM collection_resource cr
                  WHERE cr.collection = ? ORDER BY cr.resource ASC',
                array('i', $collectionId)
            );
            $collectionSet = array();
            foreach ($collectionRows as $row) {
                $collectionSet[] = (int) $row['resource_id'];
            }
            $scopeSets[] = $collectionSet;
        }

        if ($resourceIds !== null) {
            $scopeSets[] = $resourceIds;
        }

        // Intersect provided scopes deterministically; preserve sorted order.
        $candidateIds = array_shift($scopeSets);
        foreach ($scopeSets as $otherSet) {
            $candidateIds = array_values(array_intersect($candidateIds, $otherSet));
        }
        $candidateIds = array_values(array_unique(array_map('intval', $candidateIds)));
        sort($candidateIds, SORT_NUMERIC);

        // Fetch resource + item metadata for final eligibility filtering.
        $resourceRows = self::fetchResourceRows($candidateIds);
        $itemRows = self::fetchItemRows($candidateIds);
        $readableIds = count($candidateIds) > 0
            ? Library::readableResourceIds($candidateIds)
            : array();
        $readableSet = array_fill_keys($readableIds, true);

        $eligible = array();
        $metaByResource = array();
        foreach ($candidateIds as $rid) {
            $resource = $resourceRows[$rid] ?? null;
            if ($resource === null) {
                $skipped[$rid] = 'resource_missing';
                continue;
            }
            if ((int) ($resource['archive'] ?? 0) !== 0) {
                $skipped[$rid] = 'resource_inactive';
                continue;
            }
            if (!isset($readableSet[$rid])) {
                $skipped[$rid] = 'hidden_or_unreadable';
                continue;
            }
            $item = $itemRows[$rid] ?? null;
            if ($item !== null) {
                $reason = self::itemRejectionReason($item);
                if ($reason !== null) {
                    $skipped[$rid] = $reason;
                    continue;
                }
                $metaByResource[$rid] = array(
                    'item_id' => (int) $item['item_id'],
                    'event_id' => (int) ($item['event_id'] ?? 0),
                );
            }
            $eligible[] = $rid;
        }

        $cap = min(self::MAX_LIMIT, max(1, Library::configInt('hmcc_action_backfill_limit', self::DEFAULT_LIMIT)));
        $requestedLimit = $requestedLimit === null ? $cap : $requestedLimit;
        $effectiveLimit = min($requestedLimit, $cap, self::MAX_LIMIT);
        // Existing queued/running jobs are skipped without consuming the cap so
        // repeated scoped calls can progress past already-queued resources.
        $selected = $eligible;

        $queueResult = self::runInTransaction('hmcc_action_backfill', function () use (
            $selected,
            $metaByResource,
            $requestedScope,
            $requestedLimit,
            $effectiveLimit,
            $skipped,
            $eventId,
            $userId
        ): array {
            $created = 0;
            $requeued = 0;
            $existing = 0;
            $limited = false;
            $remaining = 0;
            $resources = array();
            $jobActions = array();
            foreach ($selected as $rid) {
                $meta = $metaByResource[$rid] ?? array();
                $payload = array(
                    'resource_id' => $rid,
                    'reason' => 'actions.backfill',
                    'scope' => $requestedScope,
                );
                if (isset($meta['item_id'])) {
                    $payload['item_id'] = $meta['item_id'];
                }
                if (!empty($meta['event_id'])) {
                    $payload['event_id'] = $meta['event_id'];
                }
                $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $dedupe = self::JOB_TYPE . ':' . $rid;
                $existingRows = ps_query(
                    'SELECT id, status, rerun_requested FROM hmcc_job WHERE dedupe_key = ? FOR UPDATE',
                    array('s', $dedupe)
                );
                if (count($existingRows) === 0) {
                    if ($created + $requeued >= $effectiveLimit) {
                        $limited = true;
                        $remaining++;
                        $jobActions[$rid] = 'limited';
                        continue;
                    }
                    ps_query(
                        "INSERT INTO hmcc_job
                            (type, payload_json, dedupe_key, status, priority, attempts, max_attempts,
                             rerun_requested, available_at, created_at, updated_at)
                         VALUES (?, ?, ?, 'queued', ?, 0, ?, 0, NOW(), NOW(), NOW())",
                        array(
                            's', self::JOB_TYPE,
                            's', (string) $payloadJson,
                            's', $dedupe,
                            'i', self::JOB_PRIORITY,
                            'i', self::JOB_MAX_ATTEMPTS,
                        )
                    );
                    $created++;
                    $resources[] = $rid;
                    $jobActions[$rid] = 'created';
                    continue;
                }
                $jobRow = $existingRows[0];
                $status = (string) ($jobRow['status'] ?? '');
                if ($status === 'running') {
                    // A rerun requested while the current execution is in
                    // flight updates payload/priority but preserves the running
                    // lock/attempts and flags rerun_requested for the worker.
                    ps_query(
                        'UPDATE hmcc_job
                            SET type = ?, payload_json = ?, priority = ?, rerun_requested = 1, updated_at = NOW()
                          WHERE id = ?',
                        array(
                            's', self::JOB_TYPE,
                            's', (string) $payloadJson,
                            'i', self::JOB_PRIORITY,
                            'i', (int) $jobRow['id'],
                        )
                    );
                    $existing++;
                    $jobActions[$rid] = 'existing';
                    continue;
                }
                if ($status === 'queued') {
                    $existing++;
                    $jobActions[$rid] = 'existing';
                    continue;
                }
                if ($created + $requeued >= $effectiveLimit) {
                    $limited = true;
                    $remaining++;
                    $jobActions[$rid] = 'limited';
                    continue;
                }
                ps_query(
                    "UPDATE hmcc_job
                        SET type = ?, payload_json = ?, status = 'queued', priority = ?,
                            attempts = 0, max_attempts = ?, available_at = NOW(),
                            locked_at = NULL, locked_by = NULL, last_error = NULL,
                            result_json = NULL, finished_at = NULL, rerun_requested = 0, updated_at = NOW()
                      WHERE id = ?",
                    array(
                        's', self::JOB_TYPE,
                        's', (string) $payloadJson,
                        'i', self::JOB_PRIORITY,
                        'i', self::JOB_MAX_ATTEMPTS,
                        'i', (int) $jobRow['id'],
                    )
                );
                $requeued++;
                $resources[] = $rid;
                $jobActions[$rid] = 'requeued';
            }

            $details = array(
                'scope' => $requestedScope,
                'requested_limit' => $requestedLimit,
                'limit' => $effectiveLimit,
                'created' => $created,
                'requeued' => $requeued,
                'existing' => $existing,
                'skipped' => count($skipped),
                'skipped_resources' => count($skipped),
                'skip_reasons' => $skipped,
                'limited' => $limited,
                'remaining' => $remaining,
                'resources' => $resources,
                'job_actions' => $jobActions,
            );
            $auditId = self::appendAudit($userId, $eventId, $details);

            return array(
                'created' => $created,
                'requeued' => $requeued,
                'existing' => $existing,
                'skipped' => count($skipped),
                'resources' => $resources,
                'skip_reasons' => $skipped,
                'limited' => $limited,
                'remaining' => $remaining,
                'limit' => $effectiveLimit,
                'requested_limit' => $requestedLimit,
                'scope' => $requestedScope,
                'job_actions' => $jobActions,
                'audit_id' => $auditId,
            );
        });

        return $queueResult;
    }

    private static function optionalPositiveInt(array $scope, string $key, string $code): ?int
    {
        if (!array_key_exists($key, $scope) || $scope[$key] === null || $scope[$key] === '') {
            return null;
        }
        return self::parsePositiveInt($scope[$key], $code);
    }

    private static function parsePositiveInt($value, string $code): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/', trim($value))) {
            $trimmed = trim($value);
            $parsed = (int) $trimmed;
            if ($parsed > 0) {
                return $parsed;
            }
        }
        Api::error($code, str_replace('_', ' ', $code) . ' must be a positive integer', 400);
    }

    /**
     * @return list<int>|null
     */
    private static function parseResourceIds(array $scope): ?array
    {
        if (!array_key_exists('resource_ids', $scope) || $scope['resource_ids'] === null) {
            return null;
        }
        $raw = $scope['resource_ids'];
        if (!is_array($raw)) {
            Api::error('invalid_resource_ids', 'resource_ids must be a list of positive integers', 400);
        }
        if (count($raw) === 0) {
            Api::error('invalid_scope', 'resource_ids must not be empty', 400);
        }
        $ids = array();
        foreach ($raw as $value) {
            if (is_int($value) && $value > 0) {
                $id = $value;
            } elseif (is_string($value) && preg_match('/^[0-9]+$/', trim($value)) && (int) trim($value) > 0) {
                $id = (int) trim($value);
            } else {
                Api::error('invalid_resource_ids', 'resource_ids must be a list of positive integers', 400);
            }
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    private static function assertResourcesExist(array $resourceIds): void
    {
        if (count($resourceIds) === 0) {
            return;
        }
        $params = ps_param_fill($resourceIds, 'i');
        $rows = ps_query(
            'SELECT ref FROM resource WHERE ref IN (' . ps_param_insert(count($resourceIds)) . ')',
            $params
        );
        $found = array();
        foreach ($rows as $row) {
            $found[(int) $row['ref']] = true;
        }
        foreach ($resourceIds as $rid) {
            if (!isset($found[$rid])) {
                Api::error('not_found', 'Resource ' . $rid . ' not found', 404);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function fetchResourceRows(array $ids): array
    {
        if (count($ids) === 0) {
            return array();
        }
        $rows = ps_query(
            'SELECT ref, archive FROM resource WHERE ref IN (' . ps_param_insert(count($ids)) . ')',
            ps_param_fill($ids, 'i')
        );
        $map = array();
        foreach ($rows as $row) {
            $map[(int) $row['ref']] = $row;
        }
        return $map;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function fetchItemRows(array $ids): array
    {
        if (count($ids) === 0) {
            return array();
        }
        $rows = ps_query(
            "SELECT i.resource_id, i.id AS item_id, i.event_id, i.review_state, i.quarantined_at,
                    b.status AS batch_status, e.status AS event_status
               FROM hmcc_item i
               LEFT JOIN hmcc_batch b ON b.id = i.batch_id
               LEFT JOIN hmcc_event e ON e.id = i.event_id
              WHERE i.resource_id IN (" . ps_param_insert(count($ids)) . ')
              ORDER BY i.id ASC',
            ps_param_fill($ids, 'i')
        );
        $map = array();
        foreach ($rows as $row) {
            $map[(int) $row['resource_id']] = $row;
        }
        return $map;
    }

    /**
     * Return null when the item row is accepted for action suggestions.
     */
    private static function itemRejectionReason(array $row): ?string
    {
        if ((string) ($row['event_status'] ?? '') === 'cancelled') {
            return 'event_cancelled';
        }
        if ((string) ($row['batch_status'] ?? '') === 'void') {
            return 'batch_void';
        }
        if ((string) ($row['review_state'] ?? '') === 'reject') {
            return 'item_rejected';
        }
        if (($row['quarantined_at'] ?? null) !== null) {
            return 'item_quarantined';
        }
        if ((string) ($row['review_state'] ?? '') !== 'keep') {
            return 'item_not_accepted';
        }
        return null;
    }

    private static function appendAudit(int $userId, ?int $eventId, array $details): int
    {
        ps_query(
            'INSERT INTO hmcc_audit (actor_user_id, action, object_type, object_id, event_id, details_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())',
            array(
                'i', $userId,
                's', 'actions.backfill',
                's', 'action_backfill',
                'i', 0,
                's', $eventId, // null binds SQL NULL; non-null is the scoped event id
                's', json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            )
        );
        return (int) sql_insert_id();
    }

    /**
     * Run callback in a DB transaction (mirrors Finalizer/Quarantine pattern).
     */
    private static function runInTransaction(string $name, callable $callback)
    {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        $previousFlag = $GLOBALS['sql_transaction_in_progress'] ?? null;
        $previousUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['use_error_exception'] = true;

        if ($useCoreTransactions) {
            if (!db_begin_transaction($name)) {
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
                if (!db_end_transaction($name)) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction($name);
                } else {
                    ps_query('ROLLBACK', array(), '', -1, false, 0);
                }
            } catch (\Throwable $ignore) {
                // Preserve original failure.
            }
            throw $e;
        } finally {
            $GLOBALS['use_error_exception'] = $previousUseError;
            if ($useCoreTransactions && $previousFlag === null) {
                unset($GLOBALS['sql_transaction_in_progress']);
            } else {
                $GLOBALS['sql_transaction_in_progress'] = $previousFlag;
            }
        }
    }
}
