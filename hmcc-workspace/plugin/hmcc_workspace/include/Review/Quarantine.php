<?php
/**
 * HMCC quarantine purge service (scheduled/cron only).
 *
 * purgeExpired() permanently removes ONLY human-rejected items that:
 *  - have quarantined_at/purge_after set with purge_after <= now,
 *  - belong to a batch in 'reviewed' and an event in 'finalized' status
 *    (reopened/cancelled/other events/void batches are never purged).
 *
 * Eligibility is selected from plugin row/event/batch state, not live
 * collection membership: core delete_resource() itself removes
 * collection_resource rows, and an externally deleted resource must still be
 * cleaned up and audited. Core deletion uses delete_resource() with admin
 * context and is verified. Post-delete plugin cleanup, audit and item removal
 * happen atomically in one transaction so a failure after core deletion leaves
 * the item selectable on retry and eventually audited exactly once.
 */

namespace Hmcc\Review;

use Hmcc\Api;
use Hmcc\Auth;
use Hmcc\Library;

require_once dirname(__DIR__) . '/Api.php';
require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';
require_once __DIR__ . '/Events.php';

class Quarantine
{
    private static bool $internalDelete = false;

    /** @var callable|null Test-only hook run after post-delete cleanup and before audit inside the cleanup transaction. */
    private static $afterDeleteHook = null;

    /** @var callable|null Test-only hook run after eligibility selection and before core deletion. */
    private static $beforeCoreDeleteHook = null;

    public static function isInternalDelete(): bool
    {
        return self::$internalDelete;
    }

    /**
     * Test-only hook (pass null to clear). Lets tests inject a failure after
     * core delete_resource() succeeded to verify retry recovery/audit-once.
     */
    public static function setAfterDeleteHook(?callable $hook): void
    {
        self::$afterDeleteHook = $hook;
    }

    /**
     * Test-only hook (pass null to clear). Lets tests interleave a reopen/state
     * change between purge selection and core delete to verify revalidation.
     */
    public static function setBeforeCoreDeleteHook(?callable $hook): void
    {
        self::$beforeCoreDeleteHook = $hook;
    }

    public static function purgeExpired(?string $now = null): int
    {
        if (!Auth::isAuthenticated() || !Auth::can('hmcc_job_admin')) {
            Api::error('forbidden', 'You do not have permission to perform this action', 403);
        }

        $dbNow = (string) ps_value('SELECT NOW() AS `value`', array(), '');
        if ($dbNow === '') {
            $dbNow = date('Y-m-d H:i:s');
        }
        if ($now === null || trim($now) === '') {
            $nowValue = $dbNow;
        } else {
            $nowValue = trim($now);
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $nowValue)) {
                Api::error('invalid_now', 'now must be YYYY-MM-DD HH:MM:SS', 400);
            }
            $dt = \DateTime::createFromFormat('!Y-m-d H:i:s', $nowValue);
            if ($dt === false || $dt->format('Y-m-d H:i:s') !== $nowValue) {
                Api::error('invalid_now', 'now must be a valid YYYY-MM-DD HH:MM:SS timestamp', 400);
            }
        }

        $quarantineId = Library::configInt('hmcc_quarantine_collection_id', 0);
        if ($quarantineId <= 0 || !is_array(get_collection($quarantineId, true))) {
            Api::error(
                'quarantine_collection_unavailable',
                'The _Quarantine collection is not configured; run setup first',
                400
            );
        }

        $actorUserId = (int) ($GLOBALS['userref'] ?? 0);
        $rows = ps_query(
            "SELECT i.id, i.resource_id, i.event_id, i.batch_id, i.original_filename, i.final_filename,
                    i.quarantined_at, i.purge_after,
                    b.card_label, e.display_name AS event_name, e.event_date
               FROM hmcc_item i
               JOIN hmcc_event e ON e.id = i.event_id
               JOIN hmcc_batch b ON b.id = i.batch_id
              WHERE i.review_state = 'reject'
                AND i.quarantined_at IS NOT NULL
                AND i.purge_after IS NOT NULL
                AND i.purge_after <= ?
                AND e.status = 'finalized'
                AND b.status = 'reviewed'
              ORDER BY i.purge_after ASC, i.id ASC",
            array('s', $nowValue)
        );

        // Ensure core ResourceSpace delete/filesystem operations run with admin
        // context (configured cron user or a real admin group user).
        $adminUserId = self::resolveAdminUserId();
        $switchedToAdmin = false;
        if ($actorUserId !== $adminUserId) {
            $adminUser = get_user($adminUserId);
            if (is_array($adminUser) && !empty($adminUser['ref'])) {
                setup_user($adminUser);
                $switchedToAdmin = true;
            }
        }

        $purged = 0;
        try {
            foreach ($rows as $row) {
                $eventId = (int) ($row['event_id'] ?? 0);
                if ($eventId <= 0) {
                    continue;
                }
                // Serialize with Finalizer::reopen() per event: the named lock
                // is held across revalidation, core delete and cleanup commit.
                if (!Events::acquireEventReopenLock($eventId)) {
                    error_log(
                        'HMCC quarantine purge skipped item ' . (int) ($row['id'] ?? 0)
                        . ': event ' . $eventId . ' is locked by another operation'
                    );
                    continue;
                }
                try {
                    $itemId = (int) $row['id'];
                    $fresh = self::loadPurgeEligibleRow($itemId, $nowValue);
                    if ($fresh === null) {
                        continue;
                    }
                    $row = $fresh;
                    $resourceId = (int) $row['resource_id'];
                    $before = array(
                        'item_id' => $itemId,
                        'resource_id' => $resourceId,
                        'event_id' => (int) $row['event_id'],
                        'batch_id' => (int) $row['batch_id'],
                        'card_label' => (string) ($row['card_label'] ?? ''),
                        'event_name' => (string) ($row['event_name'] ?? ''),
                        'event_date' => (string) ($row['event_date'] ?? ''),
                        'original_filename' => (string) ($row['original_filename'] ?? ''),
                        'final_filename' => $row['final_filename'] !== null ? (string) $row['final_filename'] : null,
                        'quarantined_at' => $row['quarantined_at'] ?? null,
                        'purge_after' => $row['purge_after'] ?? null,
                    );

                    $resourceData = get_resource_data($resourceId, false);
                    $resourceExisted = is_array($resourceData) && !empty($resourceData);
                    $before['resource_existed_before_purge'] = $resourceExisted;
                    $before['resource_title'] = $resourceExisted ? (string) ($resourceData['title'] ?? '') : null;
                    $before['file_extension'] = $resourceExisted ? (string) ($resourceData['file_extension'] ?? '') : null;

                    if (self::$beforeCoreDeleteHook !== null) {
                        $hook = self::$beforeCoreDeleteHook;
                        $hook($row);
                    }

                    // Final state recheck immediately before irreversible core
                    // deletion: never delete after reopen/cancel/manual change.
                    if (self::loadPurgeEligibleRow($itemId, $nowValue) === null) {
                        continue;
                    }

                    if ($resourceExisted) {
                        $deleted = self::deleteResourcePermanently($resourceId);
                        if (!$deleted) {
                            error_log(
                                'HMCC quarantine purge failed for resource ' . $resourceId . ' (item ' . $itemId . ')'
                            );
                            continue;
                        }
                    }

                    $auditActor = $actorUserId > 0 ? $actorUserId : $adminUserId;
                    $committed = self::finalizePurgeItem(
                        $row,
                        $before,
                        $resourceExisted,
                        $nowValue,
                        $auditActor
                    );
                    if ($committed) {
                        $purged++;
                    }
                } catch (\Throwable $e) {
                    // Keep the item selectable for the next cron retry; core
                    // deletion may already have occurred, which is recoverable.
                    error_log(
                        'HMCC quarantine purge post-delete step failed for item '
                        . (int) ($row['id'] ?? 0) . ': ' . $e->getMessage()
                    );
                } finally {
                    Events::releaseEventReopenLock($eventId);
                }
            }
        } finally {
            if ($switchedToAdmin) {
                $originalUser = $actorUserId > 0 ? get_user($actorUserId) : null;
                if (is_array($originalUser)) {
                    setup_user($originalUser);
                }
            }
            $GLOBALS['get_resource_data_cache'] = array();
            $GLOBALS['resource_access_cache'] = array();
            clear_query_cache('stats');
        }

        return $purged;
    }

    /**
     * Re-read one candidate item with event/batch state and verify it is still
     * eligible for irreversible purge at $nowValue. Returns null otherwise.
     */
    private static function loadPurgeEligibleRow(int $itemId, string $nowValue): ?array
    {
        $rows = ps_query(
            "SELECT i.*, b.card_label, b.status AS batch_status,
                    e.display_name AS event_name, e.event_date, e.status AS event_status
               FROM hmcc_item i
               JOIN hmcc_event e ON e.id = i.event_id
               JOIN hmcc_batch b ON b.id = i.batch_id
              WHERE i.id = ?",
            array('i', $itemId)
        );
        if (count($rows) === 0) {
            return null;
        }
        $item = $rows[0];
        if ((string) ($item['review_state'] ?? '') !== 'reject'
            || ($item['quarantined_at'] ?? null) === null
            || ($item['purge_after'] ?? null) === null
        ) {
            return null;
        }
        $purgeTs = strtotime((string) $item['purge_after']);
        $nowTs = strtotime($nowValue);
        if ($purgeTs === false || $nowTs === false || $purgeTs > $nowTs) {
            return null;
        }
        if ((string) ($item['event_status'] ?? '') !== 'finalized'
            || (string) ($item['batch_status'] ?? '') !== 'reviewed'
        ) {
            return null;
        }
        return $item;
    }

    /**
     * Atomically clean plugin rows, append the quarantine.purge audit and
     * delete the hmcc_item row. If any step fails the transaction rolls back,
     * leaving the item selectable on retry (resource may already be gone).
     */
    private static function finalizePurgeItem(
        array $row,
        array $before,
        bool $resourceExisted,
        string $nowValue,
        int $auditActor
    ): bool {
        $itemId = (int) $row['id'];
        $resourceId = (int) $row['resource_id'];

        return self::runInTransaction('hmcc_quarantine_purge', function () use (
            $row,
            $itemId,
            $resourceId,
            $before,
            $resourceExisted,
            $nowValue,
            $auditActor
        ): bool {
            $freshRows = ps_query('SELECT * FROM hmcc_item WHERE id = ? FOR UPDATE', array('i', $itemId));
            if (count($freshRows) === 0) {
                return false; // Already completed by another run.
            }
            $item = $freshRows[0];
            if ((string) ($item['review_state'] ?? '') !== 'reject'
                || ($item['quarantined_at'] ?? null) === null
                || ($item['purge_after'] ?? null) === null
                || strtotime((string) $item['purge_after']) === false
                || strtotime((string) $item['purge_after']) > strtotime($nowValue)
            ) {
                return false;
            }
            $stateRows = ps_query(
                'SELECT e.status AS event_status, b.status AS batch_status
                   FROM hmcc_event e
                   JOIN hmcc_batch b ON b.id = ?
                  WHERE e.id = ?',
                array('i', (int) $item['batch_id'], 'i', (int) $item['event_id'])
            );
            if (count($stateRows) === 0
                || (string) ($stateRows[0]['event_status'] ?? '') !== 'finalized'
                || (string) ($stateRows[0]['batch_status'] ?? '') !== 'reviewed'
            ) {
                return false;
            }

            ps_query('DELETE FROM hmcc_duplicate_member WHERE item_id = ?', array('i', $itemId));
            ps_query('DELETE FROM hmcc_face_observation WHERE resource_id = ?', array('i', $resourceId));
            ps_query('DELETE FROM hmcc_face_cluster_member WHERE resource_id = ?', array('i', $resourceId));
            ps_query('DELETE FROM hmcc_action_suggestion WHERE resource_id = ?', array('i', $resourceId));

            if (self::$afterDeleteHook !== null) {
                $hook = self::$afterDeleteHook;
                $hook($row);
            }

            $purgedAt = (string) ps_value('SELECT NOW() AS `value`', array(), '');
            $details = array_merge($before, array(
                'item_id' => $itemId,
                'resource_id' => $resourceId,
                'event_id' => (int) $item['event_id'],
                'batch_id' => (int) $item['batch_id'],
                'resource_existed_before_purge' => $resourceExisted,
                'resource_deleted' => $resourceExisted,
                'resource_missing' => !$resourceExisted,
                'purged_at' => $purgedAt !== '' ? $purgedAt : $nowValue,
            ));
            Events::audit($auditActor, 'quarantine.purge', 'item', $itemId, (int) $item['event_id'], $details);
            ps_query('DELETE FROM hmcc_item WHERE id = ?', array('i', $itemId));
            return true;
        });
    }

    private static function resolveAdminUserId(): int
    {
        $env = getenv('HMCC_CRON_USER');
        if (is_string($env) && preg_match('/^\d+$/', trim($env)) && (int) trim($env) > 0) {
            $configured = get_user((int) trim($env));
            if (is_array($configured) && !empty($configured['ref'])) {
                return (int) $configured['ref'];
            }
        }
        $rows = ps_query(
            "SELECT u.ref AS `value`
               FROM `user` u
               JOIN usergroup g ON g.ref = u.usergroup
              WHERE FIND_IN_SET('a', REPLACE(COALESCE(g.permissions, ''), ' ', '')) > 0
              ORDER BY u.ref ASC
              LIMIT 1",
            array()
        );
        if (count($rows) > 0 && (int) ($rows[0]['value'] ?? 0) > 0) {
            return (int) $rows[0]['value'];
        }
        return 1;
    }

    private static function deleteResourcePermanently(int $resourceId): bool
    {
        $savedDeletionState = $GLOBALS['resource_deletion_state'] ?? null;
        $savedUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['resource_deletion_state'] = null;
        $GLOBALS['use_error_exception'] = true;
        self::$internalDelete = true;
        $deleted = false;
        $error = '';
        try {
            $deleted = delete_resource($resourceId);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        } finally {
            self::$internalDelete = false;
            $GLOBALS['resource_deletion_state'] = $savedDeletionState;
            $GLOBALS['use_error_exception'] = $savedUseError;
        }

        unset($GLOBALS['get_resource_data_cache'][$resourceId]);
        unset($GLOBALS['resource_access_cache'][$resourceId]);
        $stillExists = is_array(get_resource_data($resourceId, false));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        if ($deleted !== true || $stillExists) {
            error_log(
                'HMCC quarantine purge delete_resource failed for resource ' . $resourceId . ': '
                . ($error !== '' ? $error : ($deleted === false ? 'delete_resource returned false' : 'resource still exists'))
            );
            return false;
        }
        return true;
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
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
            }
        }
    }
}
