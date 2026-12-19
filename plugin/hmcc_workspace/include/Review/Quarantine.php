<?php
/**
 * HMCC quarantine purge service (scheduled/cron only).
 *
 * purgeExpired() permanently removes ONLY human-rejected items that:
 *  - are in the configured _Quarantine collection,
 *  - have quarantined_at/purge_after set with purge_after <= now,
 *  - belong to a batch in 'reviewed' and an event in 'finalized' status
 *    (reopened/cancelled/other events are never purged).
 *
 * Deletion uses ResourceSpace core delete_resource() with admin context and
 * verifies the resource is gone before cleaning related plugin rows. Audit
 * rows (hmcc_audit) are append-only and always preserved; the purge itself
 * appends quarantine.purge audit rows with pre-delete resource info.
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

    public static function isInternalDelete(): bool
    {
        return self::$internalDelete;
    }

    public static function purgeExpired(?string $now = null): int
    {
        if (!Auth::isAuthenticated() || !Auth::can('hmcc_job_admin')) {
            Api::error('forbidden', 'You do not have permission to perform this action', 403);
        }

        $nowValue = $now === null || trim($now) === '' ? date('Y-m-d H:i:s') : trim($now);
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $nowValue)) {
            Api::error('invalid_now', 'now must be YYYY-MM-DD HH:MM:SS', 400);
        }
        $dt = \DateTime::createFromFormat('!Y-m-d H:i:s', $nowValue);
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $nowValue) {
            Api::error('invalid_now', 'now must be a valid YYYY-MM-DD HH:MM:SS timestamp', 400);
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
               JOIN collection_resource cr ON cr.resource = i.resource_id AND cr.collection = ?
              WHERE i.review_state = 'reject'
                AND i.quarantined_at IS NOT NULL
                AND i.purge_after IS NOT NULL
                AND i.purge_after <= ?
                AND e.status = 'finalized'
                AND b.status = 'reviewed'
              ORDER BY i.purge_after ASC, i.id ASC",
            array('i', $quarantineId, 's', $nowValue)
        );

        // Ensure core ResourceSpace delete/filesystem operations run with admin
        // context even if a non-admin capability holder invoked the service.
        $switchedToAdmin = false;
        if ($actorUserId !== 1) {
            setup_user(get_user(1));
            $switchedToAdmin = true;
        }

        $purged = 0;
        try {
            foreach ($rows as $row) {
                $itemId = (int) $row['id'];
                $resourceId = (int) $row['resource_id'];
                $eventId = (int) $row['event_id'];
                $before = array(
                    'item_id' => $itemId,
                    'resource_id' => $resourceId,
                    'event_id' => $eventId,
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
                if ($resourceExisted) {
                    $before['resource_title'] = (string) ($resourceData['title'] ?? '');
                    $before['file_extension'] = (string) ($resourceData['file_extension'] ?? '');
                    $deleted = self::deleteResourcePermanently($resourceId);
                    if (!$deleted) {
                        error_log('HMCC quarantine purge failed for resource ' . $resourceId . ' (item ' . $itemId . ')');
                        continue;
                    }
                }

                // Core resource is gone (or was already missing): clean plugin rows.
                ps_query('DELETE FROM hmcc_duplicate_member WHERE item_id = ?', array('i', $itemId));
                ps_query('DELETE FROM hmcc_face_observation WHERE resource_id = ?', array('i', $resourceId));
                ps_query('DELETE FROM hmcc_face_cluster_member WHERE resource_id = ?', array('i', $resourceId));
                ps_query('DELETE FROM hmcc_action_suggestion WHERE resource_id = ?', array('i', $resourceId));
                ps_query('DELETE FROM hmcc_item WHERE id = ?', array('i', $itemId));

                $auditActor = $actorUserId > 0 ? $actorUserId : 1;
                Events::audit($auditActor, 'quarantine.purge', 'item', $itemId, $eventId, array_merge($before, array(
                    'resource_deleted' => $resourceExisted,
                    'resource_already_missing' => !$resourceExisted,
                    'purged_at' => date('Y-m-d H:i:s'),
                )));
                $purged++;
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
}
