<?php
/**
 * HMCC Review event and batch model.
 *
 * Events are created by FILM leads (hmcc_manage_events), collect card batches
 * and progress through collecting -> reviewing -> ready -> finalized; a lead
 * may cancel before finalization. Every state change writes hmcc_audit.
 */

namespace Hmcc\Review;

use Hmcc\Api;
use Hmcc\Auth;
use Hmcc\Library;

require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';

class Events
{
    public const TIMEZONE = 'Asia/Hong_Kong';
    public const EVENT_REOPEN_LOCK_TIMEOUT_SECONDS = 5;

    /**
     * Named DB lock serializing quarantine purge and event reopen per event.
     * Held across purge core deletion and reopen commit so purge can never
     * delete a resource after a concurrent reopen has committed.
     */
    public static function eventReopenLockName(int $eventId): string
    {
        return 'hmcc_event_reopen:' . $eventId;
    }

    public static function acquireEventReopenLock(int $eventId, ?int $timeout = null): bool
    {
        $timeout = $timeout === null ? self::EVENT_REOPEN_LOCK_TIMEOUT_SECONDS : $timeout;
        try {
            $rows = ps_query(
                'SELECT GET_LOCK(?, ?) AS value',
                array('s', self::eventReopenLockName($eventId), 'i', $timeout),
                '',
                -1,
                true,
                0
            );
        } catch (\Throwable $e) {
            return false;
        }
        $value = $rows[0]['value'] ?? null;
        return $value !== null && (int) $value === 1;
    }

    public static function releaseEventReopenLock(int $eventId): void
    {
        try {
            ps_query(
                'SELECT RELEASE_LOCK(?) AS value',
                array('s', self::eventReopenLockName($eventId)),
                '',
                -1,
                true,
                0
            );
        } catch (\Throwable $ignore) {
            // Lock is also released automatically when the DB connection closes.
        }
    }

    public static function requireAuthenticated(): void
    {
        if (!Auth::isAuthenticated()) {
            Api::error('unauthenticated', 'Authentication required', 401);
        }
    }

    public static function requireReviewAccess(): void
    {
        self::requireAuthenticated();
        if (!Auth::can('hmcc_review') && !Auth::can('hmcc_manage_events')) {
            Api::error('forbidden', 'You do not have permission to perform this action', 403);
        }
    }

    /**
     * Require the authenticated session to be $userId and to hold $capability.
     */
    public static function requireActor(int $userId, string $capability): void
    {
        self::requireActorWithAny($userId, array($capability));
    }

    /**
     * @param list<string> $capabilities
     */
    public static function requireActorWithAny(int $userId, array $capabilities): void
    {
        self::requireAuthenticated();
        if ((int) ($GLOBALS['userref'] ?? 0) !== $userId) {
            Api::error('forbidden', 'You do not have permission to perform this action', 403);
        }
        foreach ($capabilities as $capability) {
            if (Auth::can($capability)) {
                return;
            }
        }
        Api::error('forbidden', 'You do not have permission to perform this action', 403);
    }

    /**
     * Append an audit row (spec §5.7).
     */
    public static function audit(
        int $actorUserId,
        string $action,
        string $objectType,
        int $objectId,
        int $eventId,
        array $details = array()
    ): int {
        ps_query(
            'INSERT INTO hmcc_audit (actor_user_id, action, object_type, object_id, event_id, details_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())',
            array(
                'i', $actorUserId,
                's', $action,
                's', $objectType,
                'i', $objectId,
                'i', $eventId,
                's', json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            )
        );
        return (int) sql_insert_id();
    }

    /**
     * Create a collecting event for a FILM lead.
     */
    public static function create(int $userId, string $eventDate, string $displayName, ?int $expectedCards = null): array
    {
        self::requireActor($userId, 'hmcc_manage_events');

        $eventDate = trim($eventDate);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)) {
            Api::error('invalid_event_date', 'Event date must be a valid YYYY-MM-DD date', 400);
        }
        list($year, $month, $day) = array_map('intval', explode('-', $eventDate));
        if (!checkdate($month, $day, $year)) {
            Api::error('invalid_event_date', 'Event date must be a real calendar date', 400);
        }

        $displayName = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $displayName));
        $displayName = preg_replace('/\s+/u', ' ', $displayName);
        if (!is_string($displayName) || $displayName === '') {
            Api::error('invalid_display_name', 'Event name must not be empty', 400);
        }
        if (mb_strlen($displayName, 'UTF-8') > 120) {
            Api::error('invalid_display_name', 'Event name must be 120 characters or fewer', 400);
        }

        if ($expectedCards !== null && $expectedCards <= 0) {
            Api::error('invalid_expected_cards', 'Expected cards must be a positive number', 400);
        }

        $eventSlug = self::deriveSlug($displayName);
        if ($eventSlug === '') {
            Api::error('invalid_event_slug', 'Event name must contain at least one letter or digit', 400);
        }

        $duplicate = ps_query(
            'SELECT id FROM hmcc_event WHERE event_date = ? AND (event_slug = ? OR display_name = ?) LIMIT 1',
            array('s', $eventDate, 's', $eventSlug, 's', $displayName)
        );
        if (count($duplicate) > 0) {
            Api::error('duplicate_event', 'An event with the same date and name or slug already exists', 409);
        }

        $workspaceId = Library::configInt('hmcc_library_workspace_id', 0);

        try {
            ps_query(
                'INSERT INTO hmcc_event
                    (event_date, display_name, event_slug, library_workspace_id, timezone, status, reopen_count, created_by, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
                array(
                    's', $eventDate,
                    's', $displayName,
                    's', $eventSlug,
                    'i', $workspaceId,
                    's', self::TIMEZONE,
                    's', 'collecting',
                    'i', 0,
                    'i', $userId,
                )
            );
        } catch (\Throwable $e) {
            if (self::isDuplicateKeyError($e)) {
                Api::error('duplicate_event', 'An event with the same date and name or slug already exists', 409);
            }
            throw $e;
        }

        $eventId = (int) sql_insert_id();
        if ($eventId <= 0) {
            Api::error('event_create_failed', 'Could not create the event', 500);
        }

        self::audit($userId, 'event.create', 'event', $eventId, $eventId, array(
            'event_date' => $eventDate,
            'display_name' => $displayName,
            'event_slug' => $eventSlug,
            'expected_cards' => $expectedCards,
            'library_workspace_id' => $workspaceId,
        ));

        $event = self::fetchEventWithCounts($eventId);
        if ($event === null) {
            Api::error('event_create_failed', 'Could not load the created event', 500);
        }
        return $event;
    }

    /**
     * Derive a filename-safe slug without whitespace while retaining Unicode
     * letters/digits (spec §7).
     */
    public static function deriveSlug(string $displayName): string
    {
        $slug = preg_replace('/[^\p{L}\p{N}_-]+/u', '', $displayName);
        if (!is_string($slug)) {
            return '';
        }
        return mb_substr($slug, 0, 100, 'UTF-8');
    }

    /**
     * @return list<array>
     */
    public static function list(): array
    {
        self::requireReviewAccess();
        $rows = ps_query(
            self::eventSelectSql() . ' ORDER BY e.event_date DESC, e.id DESC',
            array()
        );
        return array_map(array(self::class, 'normalizeEvent'), $rows);
    }

    public static function get(int $eventId): array
    {
        self::requireReviewAccess();
        if ($eventId <= 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        $event = self::fetchEventWithCounts($eventId);
        if ($event === null) {
            Api::error('not_found', 'Event not found', 404);
        }
        $event['batches'] = self::listBatches($eventId);
        return $event;
    }

    /**
     * Lead marks all cards accounted for; collecting -> reviewing.
     */
    public static function closeCards(int $eventId, int $userId): array
    {
        self::requireActor($userId, 'hmcc_manage_events');
        if ($eventId <= 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        $closedId = self::runInTransaction(function () use ($eventId, $userId): int {
            $event = self::lockEvent($eventId);
            $status = (string) $event['status'];
            if (!in_array($status, array('collecting', 'reviewing', 'ready'), true)) {
                Api::error('invalid_state', 'Cards cannot be closed for an event in status ' . $status, 409);
            }
            if (($event['cards_closed_at'] ?? null) !== null) {
                return $eventId;
            }

            $newStatus = $status === 'collecting' ? 'reviewing' : $status;
            ps_query(
                'UPDATE hmcc_event
                    SET status = ?, cards_closed_at = NOW(), updated_at = NOW()
                  WHERE id = ? AND status = ? AND cards_closed_at IS NULL',
                array('s', $newStatus, 'i', $eventId, 's', $status)
            );
            if (sql_affected_rows() !== 1) {
                Api::error('invalid_state', 'Cards could not be closed for an event in status ' . $status, 409);
            }
            self::audit($userId, 'event.close_cards', 'event', $eventId, $eventId, array(
                'previous_status' => $status,
                'status' => $newStatus,
            ));
            return $eventId;
        });
        return self::get($closedId);
    }

    /**
     * Lead cancels an event before finalization.
     */
    public static function cancel(int $eventId, int $userId): array
    {
        self::requireActor($userId, 'hmcc_manage_events');
        if ($eventId <= 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        self::runInTransaction(function () use ($eventId, $userId): void {
            $event = self::lockEvent($eventId);
            $status = (string) $event['status'];
            if ($status === 'cancelled') {
                return;
            }
            if (in_array($status, array('finalized', 'reopened'), true)) {
                Api::error('not_cancellable', 'A finalized event cannot be cancelled', 409);
            }
            if (!in_array($status, array('collecting', 'reviewing', 'ready'), true)) {
                Api::error('invalid_state', 'Event cannot be cancelled in status ' . $status, 409);
            }

            ps_query(
                "UPDATE hmcc_event SET status = 'cancelled', updated_at = NOW() WHERE id = ? AND status = ?",
                array('i', $eventId, 's', $status)
            );
            if (sql_affected_rows() !== 1) {
                Api::error('invalid_state', 'Event status changed before cancellation; refresh and try again', 409);
            }
            self::audit($userId, 'event.cancel', 'event', $eventId, $eventId, array(
                'previous_status' => $status,
                'status' => 'cancelled',
            ));
        });
        return self::get($eventId);
    }

    /**
     * Create a card batch for an event (reviewer or lead).
     */
    public static function createBatch(
        int $eventId,
        string $cardLabel,
        int $userId,
        int $clockOffsetSeconds = 0,
        ?int $reviewerUserId = null
    ): array {
        self::requireActorWithAny($userId, array('hmcc_review', 'hmcc_manage_events'));

        $cardLabel = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $cardLabel));
        if (!is_string($cardLabel) || $cardLabel === '') {
            Api::error('invalid_card_label', 'Card label must not be empty', 400);
        }
        if (mb_strlen($cardLabel, 'UTF-8') > 80) {
            Api::error('invalid_card_label', 'Card label must be 80 characters or fewer', 400);
        }

        $assignedReviewer = $reviewerUserId === null ? $userId : $reviewerUserId;
        if ($reviewerUserId !== null && $reviewerUserId !== $userId && !Auth::can('hmcc_manage_events')) {
            Api::error('forbidden', 'Only a FILM lead can assign a different reviewer', 403);
        }

        $batchId = self::runInTransaction(function () use (
            $eventId,
            $cardLabel,
            $userId,
            $clockOffsetSeconds,
            $assignedReviewer
        ): int {
            $event = self::lockEvent($eventId);
            if (!in_array((string) $event['status'], array('collecting', 'reviewing'), true)) {
                Api::error('invalid_state', 'Event is not accepting uploads in its current status', 409);
            }
            if (($event['cards_closed_at'] ?? null) !== null) {
                Api::error('cards_closed', 'Cards have been closed for this event', 409);
            }

            $reviewer = get_user($assignedReviewer);
            if (!is_array($reviewer) || empty($reviewer['ref'])) {
                Api::error('invalid_reviewer', 'Assigned reviewer does not exist', 400);
            }
            if (!self::userCanReview($assignedReviewer)) {
                Api::error('invalid_reviewer', 'Assigned reviewer does not hold review permission', 400);
            }

            $duplicate = ps_query(
                'SELECT id FROM hmcc_batch WHERE event_id = ? AND card_label = ? FOR UPDATE',
                array('i', $eventId, 's', $cardLabel)
            );
            if (count($duplicate) > 0) {
                Api::error('duplicate_batch', 'A batch with this card label already exists for the event', 409);
            }

            try {
                ps_query(
                    'INSERT INTO hmcc_batch
                        (event_id, card_label, reviewer_user_id, clock_offset_seconds, status, created_by, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
                    array(
                        'i', $eventId,
                        's', $cardLabel,
                        'i', $assignedReviewer,
                        'i', $clockOffsetSeconds,
                        's', 'uploading',
                        'i', $userId,
                    )
                );
            } catch (\Throwable $e) {
                if (self::isDuplicateKeyError($e)) {
                    Api::error('duplicate_batch', 'A batch with this card label already exists for the event', 409);
                }
                throw $e;
            }

            $createdId = (int) sql_insert_id();
            if ($createdId <= 0) {
                Api::error('batch_create_failed', 'Could not create the batch', 500);
            }

            self::audit($userId, 'batch.create', 'batch', $createdId, $eventId, array(
                'event_id' => $eventId,
                'card_label' => $cardLabel,
                'reviewer_user_id' => $assignedReviewer,
                'clock_offset_seconds' => $clockOffsetSeconds,
            ));
            return $createdId;
        });

        $batch = self::fetchBatch($batchId);
        if ($batch === null) {
            Api::error('batch_create_failed', 'Could not load the created batch', 500);
        }
        return $batch;
    }

    /**
     * List card batches, optionally filtered by event.
     *
     * @return list<array>
     */
    public static function listBatches(?int $eventId = null): array
    {
        self::requireReviewAccess();
        $sql = 'SELECT b.*, e.display_name AS event_name,
                       (SELECT COUNT(*) FROM hmcc_item i WHERE i.batch_id = b.id) AS item_count
                  FROM hmcc_batch b
             LEFT JOIN hmcc_event e ON e.id = b.event_id';
        $params = array();
        if ($eventId !== null) {
            $sql .= ' WHERE b.event_id = ?';
            $params = array('i', $eventId);
        }
        $sql .= ' ORDER BY b.created_at DESC, b.id DESC';
        $rows = ps_query($sql, $params);
        return array_map(array(self::class, 'normalizeBatch'), $rows);
    }

    public static function findBatch(int $batchId): ?array
    {
        if ($batchId <= 0) {
            return null;
        }
        $rows = ps_query(
            'SELECT b.*, e.display_name AS event_name, e.status AS event_status,
                    (SELECT COUNT(*) FROM hmcc_item i WHERE i.batch_id = b.id) AS item_count
               FROM hmcc_batch b
          LEFT JOIN hmcc_event e ON e.id = b.event_id
              WHERE b.id = ?',
            array('i', $batchId)
        );
        if (count($rows) === 0) {
            return null;
        }
        return self::normalizeBatch($rows[0]);
    }

    public static function fetchBatch(int $batchId): ?array
    {
        return self::findBatch($batchId);
    }

    public static function findEvent(int $eventId): ?array
    {
        return self::fetchRawEvent($eventId);
    }

    private static function eventSelectSql(): string
    {
        return "SELECT e.*,
                       UNIX_TIMESTAMP(e.quarantine_deadline) AS quarantine_deadline_ts,
                       UNIX_TIMESTAMP((SELECT MIN(i.purge_after) FROM hmcc_item i
                          JOIN hmcc_batch b ON b.id = i.batch_id
                          WHERE i.event_id = e.id AND i.review_state = 'reject'
                            AND i.purge_after IS NOT NULL AND b.status <> 'void')) AS earliest_purge_after_ts,
                       (SELECT COUNT(*) FROM hmcc_batch b WHERE b.event_id = e.id) AS batch_count,
                       (SELECT COUNT(*) FROM hmcc_batch b WHERE b.event_id = e.id AND b.upload_closed_at IS NULL) AS open_batch_count,
                       (SELECT COUNT(*) FROM hmcc_item i WHERE i.event_id = e.id) AS item_count,
                       (SELECT COUNT(*) FROM hmcc_item i WHERE i.event_id = e.id AND i.review_state = 'pending') AS pending_count,
                       (SELECT COUNT(*) FROM hmcc_item i WHERE i.event_id = e.id AND i.review_state = 'keep') AS keep_count,
                       (SELECT COUNT(*) FROM hmcc_item i WHERE i.event_id = e.id AND i.review_state = 'reject') AS reject_count,
                       (SELECT MIN(i.purge_after) FROM hmcc_item i
                          JOIN hmcc_batch b ON b.id = i.batch_id
                          WHERE i.event_id = e.id AND i.review_state = 'reject'
                            AND i.purge_after IS NOT NULL AND b.status <> 'void') AS earliest_purge_after
                  FROM hmcc_event e";
    }

    private static function fetchEventWithCounts(int $eventId): ?array
    {
        if ($eventId <= 0) {
            return null;
        }
        $rows = ps_query(self::eventSelectSql() . ' WHERE e.id = ?', array('i', $eventId));
        if (count($rows) === 0) {
            return null;
        }
        return self::normalizeEvent($rows[0]);
    }

    private static function fetchRawEvent(int $eventId): ?array
    {
        if ($eventId <= 0) {
            return null;
        }
        $rows = ps_query('SELECT * FROM hmcc_event WHERE id = ?', array('i', $eventId));
        if (count($rows) === 0) {
            return null;
        }
        return self::normalizeEvent($rows[0]);
    }

    private static function lockEvent(int $eventId): array
    {
        if ($eventId <= 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        $rows = ps_query('SELECT * FROM hmcc_event WHERE id = ? FOR UPDATE', array('i', $eventId));
        if (count($rows) === 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        return $rows[0];
    }

    /**
     * Run $callback in a DB transaction (same pattern as the other services).
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    private static function runInTransaction(callable $callback)
    {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        $previousFlag = $GLOBALS['sql_transaction_in_progress'] ?? null;
        $previousUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['use_error_exception'] = true;

        if ($useCoreTransactions) {
            if (!db_begin_transaction('hmcc_events')) {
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
                if (!db_end_transaction('hmcc_events')) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction('hmcc_events');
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

    private static function normalizeEvent(array $row): array
    {
        foreach (array(
            'id', 'library_workspace_id', 'final_collection_id', 'finalized_by',
            'reopen_count', 'created_by', 'batch_count', 'open_batch_count',
            'item_count', 'pending_count', 'keep_count', 'reject_count',
            'quarantine_deadline_ts', 'earliest_purge_after_ts',
        ) as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }
        if (isset($row['keep_count']) || isset($row['reject_count'])) {
            $row['resolved_count'] = (int) ($row['keep_count'] ?? 0) + (int) ($row['reject_count'] ?? 0);
        }
        return $row;
    }

    private static function normalizeBatch(array $row): array
    {
        foreach (array(
            'id', 'event_id', 'reviewer_user_id', 'clock_offset_seconds',
            'reviewed_by', 'created_by', 'item_count',
        ) as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }
        return $row;
    }

    private static function userCanReview(int $userId): bool
    {
        $rows = ps_query(
            'SELECT g.permissions
               FROM user u
          LEFT JOIN usergroup g ON g.ref = u.usergroup
              WHERE u.ref = ?',
            array('i', $userId)
        );
        if (count($rows) === 0) {
            return false;
        }
        $tokens = array_map('trim', explode(',', (string) ($rows[0]['permissions'] ?? '')));
        // Auth::can() grants the implicit admin exemption only with 'a';
        // 'v' (view all resources) is not a FILM review capability.
        foreach (array('hmcc_review', 'hmcc_manage_events', 'a') as $perm) {
            if (in_array($perm, $tokens, true)) {
                return true;
            }
        }
        return false;
    }

    private static function isDuplicateKeyError(\Throwable $e): bool
    {
        $message = $e->getMessage();
        return (int) $e->getCode() === 1062
            || stripos($message, 'Duplicate entry') !== false
            || stripos($message, '1062') !== false;
    }
}
