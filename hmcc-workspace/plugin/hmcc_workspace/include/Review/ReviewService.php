<?php
/**
 * HMCC Review decisions, deferred bookmarks and batch completion.
 *
 * Layout:
 *  - Reviewers (hmcc_review) may list/decide only batches assigned to them via
 *    hmcc_batch.reviewer_user_id; duplicate-group peers from other batches are
 *    surfaced read-only (can_decide=false).
 *  - FILM leads (hmcc_manage_events or admin) may list/decide/complete any
 *    batch in an open event.
 *  - All mutations lock event -> batch -> item rows in a transaction, check
 *    batch/event lock state, and audit before/after values in hmcc_audit.
 *  - Jobs, core resource rows, files and collections are never mutated here;
 *    reject only records the human decision.
 */

namespace Hmcc\Review;

use Hmcc\Api;
use Hmcc\Auth;
use Hmcc\Library;

require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';
require_once __DIR__ . '/Events.php';

class ReviewService
{
    public const DECISIONS = array('keep', 'reject', 'pending');
    public const REASONS = array('blurry', 'duplicate', 'subject unclear', 'technical', 'other');

    /**
     * List review items for an event (optionally one batch) with decoded flags,
     * duplicate-group membership, UI fields and progress counts.
     */
    public static function listItems(int $eventId, ?int $batchId, array $filters, int $userId): array
    {
        Events::requireActorWithAny($userId, array('hmcc_review', 'hmcc_manage_events'));
        $isLead = Auth::can('hmcc_manage_events');

        if ($eventId <= 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        $event = Events::findEvent($eventId);
        if ($event === null) {
            Api::error('not_found', 'Event not found', 404);
        }
        $eventStatus = (string) ($event['status'] ?? '');

        // Resolve batch scope. A batch filter in `filters` is the same scope
        // control as the $batchId argument and must not conflict with it.
        $requestedBatchId = $batchId;
        if (array_key_exists('batch_id', $filters)
            && $filters['batch_id'] !== null
            && $filters['batch_id'] !== ''
            && $filters['batch_id'] !== 'all'
        ) {
            if (!is_numeric($filters['batch_id']) || (int) $filters['batch_id'] <= 0) {
                Api::error('invalid_filter', 'batch_id filter must be a positive integer', 400);
            }
            $filterBatchId = (int) $filters['batch_id'];
            if ($requestedBatchId !== null && $requestedBatchId !== $filterBatchId) {
                Api::error('invalid_filter', 'Conflicting batch_id values', 400);
            }
            $requestedBatchId = $filterBatchId;
        }

        $batch = null;
        if ($requestedBatchId !== null) {
            if ($requestedBatchId <= 0) {
                Api::error('not_found', 'Batch not found', 404);
            }
            $batch = self::findBatchInEvent($requestedBatchId, $eventId);
            if ($batch === null) {
                Api::error('not_found', 'Batch not found', 404);
            }
            if (!$isLead && (int) ($batch['reviewer_user_id'] ?? 0) !== $userId) {
                Api::error('forbidden', 'You are not assigned to this batch', 403);
            }
        }

        $normalized = self::normalizeFilters($filters);

        // Scope items: lead sees the whole event; a normal reviewer only sees
        // batches assigned to them (or the one assigned batch they asked for).
        $sql = 'SELECT i.*, b.card_label AS card_label, b.status AS batch_status,
                       b.reviewer_user_id AS batch_reviewer_user_id
                  FROM hmcc_item i
                  JOIN hmcc_batch b ON b.id = i.batch_id
                 WHERE i.event_id = ?';
        $params = array('i', $eventId);
        if (!$isLead) {
            // Leads/admins manage quarantine; normal reviewers must never see
            // rejected items after finalization/reopen moves them to _Quarantine.
            // Pre-finalization rejections (quarantined_at IS NULL) stay visible
            // to the assigned reviewer while the event is still open.
            $sql .= ' AND i.quarantined_at IS NULL';
        }
        if ($requestedBatchId !== null) {
            $sql .= ' AND i.batch_id = ?';
            $params[] = 'i';
            $params[] = $requestedBatchId;
        } elseif (!$isLead) {
            $sql .= ' AND b.reviewer_user_id = ?';
            $params[] = 'i';
            $params[] = $userId;
        }
        $sql .= ' ORDER BY (i.captured_at IS NULL) ASC, i.captured_at ASC, b.card_label ASC,'
            . ' i.original_filename ASC, i.resource_id ASC, i.id ASC';
        $scopeRows = ps_query($sql, $params);

        // Latest duplicate grouping run for the event (older runs ignored).
        $latestRunId = (int) ps_value(
            'SELECT COALESCE(MAX(id), 0) AS `value` FROM hmcc_duplicate_run WHERE event_id = ?',
            array('i', $eventId),
            0
        );
        $groupMembers = array(); // group_id => list<int> item ids
        $itemGroup = array(); // item_id => ['group_id'=>int, 'similarity'=>?float]
        if ($latestRunId > 0) {
            $memberRows = ps_query(
                'SELECT g.id AS group_id, m.item_id, m.similarity_score, i.quarantined_at
                   FROM hmcc_duplicate_group g
                   JOIN hmcc_duplicate_member m ON m.group_id = g.id
              LEFT JOIN hmcc_item i ON i.id = m.item_id
                  WHERE g.event_id = ? AND g.run_id = ?
                  ORDER BY g.id ASC, m.item_id ASC',
                array('i', $eventId, 'i', $latestRunId)
            );
            foreach ($memberRows as $memberRow) {
                if (!$isLead && ($memberRow['quarantined_at'] ?? null) !== null) {
                    continue;
                }
                $gid = (int) $memberRow['group_id'];
                $mid = (int) $memberRow['item_id'];
                if (!isset($groupMembers[$gid])) {
                    $groupMembers[$gid] = array();
                }
                if (!in_array($mid, $groupMembers[$gid], true)) {
                    $groupMembers[$gid][] = $mid;
                }
                $itemGroup[$mid] = array(
                    'group_id' => $gid,
                    'similarity' => $memberRow['similarity_score'] !== null
                        ? (float) $memberRow['similarity_score']
                        : null,
                );
            }
        }

        // Fetch all duplicate-group member item rows so peers from other
        // batches can be returned as minimal read-only evidence summaries.
        $memberRowsById = array();
        $allMemberIds = array();
        foreach ($itemGroup as $mid => $info) {
            $allMemberIds[] = (int) $mid;
        }
        $allMemberIds = array_values(array_unique($allMemberIds));
        if (!empty($allMemberIds)) {
            $peerSql = 'SELECT i.*, b.card_label AS card_label, b.status AS batch_status,
                               b.reviewer_user_id AS batch_reviewer_user_id
                          FROM hmcc_item i
                     LEFT JOIN hmcc_batch b ON b.id = i.batch_id
                         WHERE i.event_id = ?';
            if (!$isLead) {
                $peerSql .= ' AND i.quarantined_at IS NULL';
            }
            $peerSql .= ' AND i.id IN (' . ps_param_insert(count($allMemberIds)) . ')';
            $peerRows = ps_query(
                $peerSql,
                array_merge(array('i', $eventId), ps_param_fill($allMemberIds, 'i'))
            );
            foreach ($peerRows as $peerRow) {
                $memberRowsById[(int) $peerRow['id']] = $peerRow;
            }
        }

        $decodedById = array();
        $counts = array(
            'total' => 0,
            'pending' => 0,
            'keep' => 0,
            'reject' => 0,
            'deferred' => 0,
            'flagged' => 0,
            'missing_time' => 0,
            'video_issues' => 0,
            'analysis_pending' => 0,
            'analysis_ready' => 0,
            'analysis_failed' => 0,
            'duplicate_items' => 0,
            'blocking' => 0,
            'resolved' => 0,
        );
        foreach ($scopeRows as $row) {
            $itemId = (int) $row['id'];
            $decoded = self::decodeFlags($row['flags_json'] ?? null);
            $decodedById[$itemId] = $decoded;
            $flags = $decoded['flags'];
            $state = (string) ($row['review_state'] ?? 'pending');
            $isDeferred = (int) ($row['deferred'] ?? 0) === 1;
            $counts['total']++;
            if (in_array($state, self::DECISIONS, true)) {
                $counts[$state]++;
            }
            if ($isDeferred) {
                $counts['deferred']++;
            }
            if (!empty($flags)) {
                $counts['flagged']++;
            }
            if (self::isMissingTimeRow($row, $flags)) {
                $counts['missing_time']++;
            }
            if (self::hasVideoIssues($flags)) {
                $counts['video_issues']++;
            }
            $analysisState = (string) ($row['analysis_state'] ?? '');
            if ($analysisState === 'pending') {
                $counts['analysis_pending']++;
            } elseif ($analysisState === 'ready') {
                $counts['analysis_ready']++;
            } elseif ($analysisState === 'failed') {
                $counts['analysis_failed']++;
            }
            if (isset($itemGroup[$itemId])) {
                $counts['duplicate_items']++;
            }
            if ($state === 'pending' || $isDeferred) {
                $counts['blocking']++;
            }
            if (($state === 'keep' || $state === 'reject') && !$isDeferred) {
                $counts['resolved']++;
            }
        }

        $filteredRows = array();
        foreach ($scopeRows as $row) {
            $itemId = (int) $row['id'];
            if (!self::rowMatchesFilters($row, $decodedById[$itemId], $itemGroup, $normalized)) {
                continue;
            }
            $filteredRows[] = $row;
        }

        $resourceCache = array();
        $items = array();
        foreach ($filteredRows as $row) {
            $itemId = (int) $row['id'];
            $groupInfo = null;
            $peers = array();
            if (isset($itemGroup[$itemId])) {
                $gid = (int) $itemGroup[$itemId]['group_id'];
                $memberIds = $groupMembers[$gid] ?? array($itemId);
                foreach ($memberIds as $mid) {
                    if ((int) $mid === $itemId) {
                        continue;
                    }
                    if (!isset($memberRowsById[(int) $mid])) {
                        continue;
                    }
                    $peers[] = self::peerSummary(
                        $memberRowsById[(int) $mid],
                        $userId,
                        $isLead,
                        $eventStatus,
                        $resourceCache
                    );
                }
                $groupInfo = array(
                    'group_id' => $gid,
                    'size' => count($memberIds),
                    'similarity' => $itemGroup[$itemId]['similarity'],
                );
            }
            $visual = self::visualFields($row, $resourceCache);
            $canDecide = self::canDecideOnRow($row, $userId, $isLead, $eventStatus);
            $items[] = self::presentItem(
                $row,
                $decodedById[$itemId],
                $visual,
                $canDecide,
                $groupInfo,
                $peers
            );
        }

        $total = $counts['total'];
        $resolved = $counts['resolved'];
        $progress = array(
            'total' => $total,
            'resolved' => $resolved,
            'remaining' => max(0, $total - $resolved),
            'percent' => $total > 0 ? (int) floor(($resolved / $total) * 100) : 0,
        );

        $batchSummary = null;
        if ($batch !== null) {
            $batchSummary = array(
                'id' => (int) $batch['id'],
                'event_id' => (int) $batch['event_id'],
                'card_label' => (string) ($batch['card_label'] ?? ''),
                'reviewer_user_id' => $batch['reviewer_user_id'] !== null ? (int) $batch['reviewer_user_id'] : null,
                'status' => (string) ($batch['status'] ?? ''),
                'upload_closed_at' => $batch['upload_closed_at'] ?? null,
                'reviewed_by' => $batch['reviewed_by'] !== null ? (int) $batch['reviewed_by'] : null,
                'reviewed_at' => $batch['reviewed_at'] ?? null,
            );
        }

        return array(
            'event_id' => $eventId,
            'event_status' => $eventStatus,
            'event' => $event,
            'batch_id' => $requestedBatchId,
            'batch' => $batchSummary,
            'items' => $items,
            'counts' => $counts,
            'progress' => $progress,
            'filtered_total' => count($items),
        );
    }

    /**
     * Record a human review decision. keep/reject preserve the deferred
     * bookmark (explicit defer(false) clears it); pending undoes a decision
     * while the batch is still open.
     *
     * Optional $options supports optimistic preconditions:
     * expected_updated_at, expected_review_state, expected_deferred.
     */
    public static function decide(
        int $resourceId,
        string $decision,
        int $userId,
        ?string $note = null,
        ?string $reason = null,
        ?array $options = array()
    ): array {
        Events::requireActorWithAny($userId, array('hmcc_review', 'hmcc_manage_events'));
        $options = is_array($options) ? $options : array();
        $isLead = Auth::can('hmcc_manage_events');

        $decision = strtolower(trim($decision));
        if (!in_array($decision, self::DECISIONS, true)) {
            Api::error('invalid_decision', 'Decision must be one of: keep, reject, pending', 400);
        }

        $cleanNote = self::cleanOptionalText($note, 'invalid_note', 'Decision note', 255);
        $cleanReason = null;
        if ($reason !== null) {
            $reasonValue = strtolower(trim($reason));
            if ($reasonValue !== '') {
                if (!in_array($reasonValue, self::REASONS, true)) {
                    Api::error('invalid_reason', 'Reason must be one of: ' . implode(', ', self::REASONS), 400);
                }
                $cleanReason = $reasonValue;
            }
        }
        $decisionNote = null;
        if ($cleanReason !== null && $cleanNote !== null) {
            $decisionNote = $cleanReason . ': ' . $cleanNote;
        } elseif ($cleanReason !== null) {
            $decisionNote = $cleanReason;
        } elseif ($cleanNote !== null) {
            $decisionNote = $cleanNote;
        }
        if ($decisionNote !== null && mb_strlen($decisionNote, 'UTF-8') > 255) {
            Api::error('invalid_note', 'Decision note and reason must be 255 characters or fewer combined', 400);
        }

        if ($resourceId <= 0) {
            Api::error('not_found', 'Item not found', 404);
        }
        $initialRows = ps_query(
            'SELECT id, event_id, batch_id FROM hmcc_item WHERE resource_id = ? LIMIT 1',
            array('i', $resourceId)
        );
        if (count($initialRows) === 0) {
            Api::error('not_found', 'Item not found', 404);
        }
        $eventId = (int) $initialRows[0]['event_id'];
        $batchId = (int) $initialRows[0]['batch_id'];
        $itemId = (int) $initialRows[0]['id'];

        return self::runInTransaction(function () use (
            $itemId,
            $eventId,
            $batchId,
            $resourceId,
            $decision,
            $userId,
            $isLead,
            $cleanNote,
            $cleanReason,
            $decisionNote,
            $options
        ): array {
            $event = self::lockEvent($eventId);
            $batch = self::lockBatch($batchId);
            $item = self::lockItem($itemId);

            if ((int) $item['event_id'] !== (int) $event['id'] || (int) $item['batch_id'] !== (int) $batch['id']) {
                Api::error('invalid_state', 'Item is not part of the expected batch', 409);
            }
            self::assertCanReviewItem($batch, $userId, $isLead);
            $eventStatus = (string) ($event['status'] ?? '');
            $batchStatus = (string) ($batch['status'] ?? '');
            self::assertReviewStateOpen($eventStatus, $batchStatus, $isLead);
            self::assertExpectedPreconditions($options, $item);

            $before = self::auditItemState($item);
            ps_query(
                'UPDATE hmcc_item
                    SET review_state = ?, decided_by = ?, decided_at = NOW(), decision_note = ?,
                        updated_at = GREATEST(NOW(), DATE_ADD(COALESCE(updated_at, NOW()), INTERVAL 1 SECOND))
                  WHERE id = ?',
                array(
                    's', $decision,
                    'i', $userId,
                    's', $decisionNote,
                    'i', $itemId,
                )
            );
            self::moveReadyBatchToInReview($batchId, $batchStatus);
            $fresh = self::fetchJoinedItem($itemId);
            if ($fresh === null) {
                Api::error('not_found', 'Item not found', 404);
            }
            $after = self::auditItemState($fresh);

            Events::audit($userId, 'item.decide', 'item', $itemId, $eventId, array(
                'resource_id' => $resourceId,
                'item_id' => $itemId,
                'batch_id' => $batchId,
                'decision' => $decision,
                'reason' => $cleanReason,
                'note' => $cleanNote,
                'decision_note' => $decisionNote,
                'previous_review_state' => $before['review_state'],
                'review_state' => $after['review_state'],
                'previous_deferred' => $before['deferred'],
                'deferred' => $after['deferred'],
                'decided_by' => $userId,
                'before' => $before,
                'after' => $after,
            ));

            return self::presentSingleItem($fresh, $userId, $isLead, $eventStatus);
        });
    }

    /**
     * Set or clear the reviewer bookmark. A deferred item stays reachable but
     * blocks batch completion until explicitly cleared.
     */
    public static function defer(
        int $resourceId,
        bool $deferred,
        int $userId,
        ?array $options = array()
    ): array {
        Events::requireActorWithAny($userId, array('hmcc_review', 'hmcc_manage_events'));
        $options = is_array($options) ? $options : array();
        $isLead = Auth::can('hmcc_manage_events');

        if ($resourceId <= 0) {
            Api::error('not_found', 'Item not found', 404);
        }
        $initialRows = ps_query(
            'SELECT id, event_id, batch_id FROM hmcc_item WHERE resource_id = ? LIMIT 1',
            array('i', $resourceId)
        );
        if (count($initialRows) === 0) {
            Api::error('not_found', 'Item not found', 404);
        }
        $eventId = (int) $initialRows[0]['event_id'];
        $batchId = (int) $initialRows[0]['batch_id'];
        $itemId = (int) $initialRows[0]['id'];

        return self::runInTransaction(function () use (
            $itemId,
            $eventId,
            $batchId,
            $resourceId,
            $deferred,
            $userId,
            $isLead,
            $options
        ): array {
            $event = self::lockEvent($eventId);
            $batch = self::lockBatch($batchId);
            $item = self::lockItem($itemId);

            if ((int) $item['event_id'] !== (int) $event['id'] || (int) $item['batch_id'] !== (int) $batch['id']) {
                Api::error('invalid_state', 'Item is not part of the expected batch', 409);
            }
            self::assertCanReviewItem($batch, $userId, $isLead);
            $eventStatus = (string) ($event['status'] ?? '');
            $batchStatus = (string) ($batch['status'] ?? '');
            self::assertReviewStateOpen($eventStatus, $batchStatus, $isLead);
            self::assertExpectedPreconditions($options, $item);

            $before = self::auditItemState($item);
            ps_query(
                'UPDATE hmcc_item
                    SET deferred = ?,
                        updated_at = GREATEST(NOW(), DATE_ADD(COALESCE(updated_at, NOW()), INTERVAL 1 SECOND))
                  WHERE id = ?',
                array('i', $deferred ? 1 : 0, 'i', $itemId)
            );
            self::moveReadyBatchToInReview($batchId, $batchStatus);
            $fresh = self::fetchJoinedItem($itemId);
            if ($fresh === null) {
                Api::error('not_found', 'Item not found', 404);
            }
            $after = self::auditItemState($fresh);

            Events::audit($userId, 'item.defer', 'item', $itemId, $eventId, array(
                'resource_id' => $resourceId,
                'item_id' => $itemId,
                'batch_id' => $batchId,
                'deferred' => $deferred,
                'review_state' => $after['review_state'],
                'previous_deferred' => $before['deferred'],
                'after_deferred' => $after['deferred'],
                'before' => $before,
                'after' => $after,
            ));

            return self::presentSingleItem($fresh, $userId, $isLead, $eventStatus);
        });
    }

    /**
     * Complete review for a batch: assigned reviewer or lead, no pending or
     * deferred items, event/batch not locked. Never alters item decisions.
     */
    public static function completeBatch(int $batchId, int $userId, ?array $options = array()): array
    {
        Events::requireActorWithAny($userId, array('hmcc_review', 'hmcc_manage_events'));
        $isLead = Auth::can('hmcc_manage_events');

        if ($batchId <= 0) {
            Api::error('not_found', 'Batch not found', 404);
        }
        $preBatch = Events::findBatch($batchId);
        if ($preBatch === null) {
            Api::error('not_found', 'Batch not found', 404);
        }
        $eventId = (int) $preBatch['event_id'];

        return self::runInTransaction(function () use ($batchId, $eventId, $userId, $isLead): array {
            $event = self::lockEvent($eventId);
            $batch = self::lockBatch($batchId);
            if ((int) $batch['event_id'] !== (int) $event['id']) {
                Api::error('not_found', 'Batch not found', 404);
            }
            self::assertCanReviewItem($batch, $userId, $isLead);

            $eventStatus = (string) ($event['status'] ?? '');
            $batchStatus = (string) ($batch['status'] ?? '');
            self::assertReviewStateOpen($eventStatus, $batchStatus, $isLead);

            $items = ps_query(
                'SELECT id, review_state, deferred FROM hmcc_item WHERE batch_id = ? ORDER BY id ASC FOR UPDATE',
                array('i', $batchId)
            );
            $counts = array(
                'total' => 0,
                'keep' => 0,
                'reject' => 0,
                'pending' => 0,
                'deferred' => 0,
            );
            foreach ($items as $itemRow) {
                $counts['total']++;
                $state = (string) ($itemRow['review_state'] ?? 'pending');
                if (in_array($state, self::DECISIONS, true)) {
                    $counts[$state]++;
                }
                if ((int) ($itemRow['deferred'] ?? 0) === 1) {
                    $counts['deferred']++;
                }
            }
            if ($counts['pending'] > 0 || $counts['deferred'] > 0) {
                $parts = array();
                if ($counts['pending'] > 0) {
                    $parts[] = $counts['pending'] . ' pending';
                }
                if ($counts['deferred'] > 0) {
                    $parts[] = $counts['deferred'] . ' deferred';
                }
                Api::error(
                    'invalid_state',
                    'Cannot complete review: ' . implode(' and ', $parts) . ' item(s) remain unresolved',
                    409
                );
            }

            $before = array(
                'status' => $batchStatus,
                'reviewed_by' => $batch['reviewed_by'] !== null ? (int) $batch['reviewed_by'] : null,
                'reviewed_at' => $batch['reviewed_at'] ?? null,
            );
            ps_query(
                "UPDATE hmcc_batch
                    SET status = 'reviewed', reviewed_by = ?, reviewed_at = NOW(), updated_at = NOW()
                  WHERE id = ?",
                array('i', $userId, 'i', $batchId)
            );
            $freshRows = ps_query('SELECT * FROM hmcc_batch WHERE id = ?', array('i', $batchId));
            if (count($freshRows) === 0) {
                Api::error('not_found', 'Batch not found', 404);
            }
            $fresh = $freshRows[0];
            Events::audit($userId, 'batch.complete', 'batch', $batchId, $eventId, array(
                'card_label' => (string) ($batch['card_label'] ?? ''),
                'previous_status' => $before['status'],
                'status' => 'reviewed',
                'reviewed_by' => $userId,
                'before' => $before,
                'after' => array(
                    'status' => 'reviewed',
                    'reviewed_by' => (int) $fresh['reviewed_by'],
                    'reviewed_at' => $fresh['reviewed_at'],
                ),
                'counts' => $counts,
            ));

            $summary = Events::findBatch($batchId);
            if ($summary === null) {
                Api::error('not_found', 'Batch not found', 404);
            }
            return $summary;
        });
    }

    // ------------------------------------------------------------------
    // Permissions / lock-state rules (single extension point for Task 9).
    // ------------------------------------------------------------------

    private static function assertCanReviewItem(array $batch, int $userId, bool $isLead): void
    {
        if ($isLead) {
            return;
        }
        if ((int) ($batch['reviewer_user_id'] ?? 0) !== $userId) {
            Api::error('forbidden', 'You are not assigned to this batch', 403);
        }
    }

    /**
     * Task 9 extension point (R7): allow lead-only decision changes while the
     * event is reopened. Task 7 permits review mutations only in open events.
     */
    private static function eventAllowsReviewMutations(string $eventStatus, bool $isLead): bool
    {
        if (in_array($eventStatus, array('collecting', 'reviewing', 'ready'), true)) {
            return true;
        }
        // R7: only FILM leads may change decisions (keep/reject/pending/defer)
        // while a finalized event is reopened for corrections.
        return $eventStatus === 'reopened' && $isLead;
    }

    /**
     * Task 9 extension point (R7): when eventAllowsReviewMutations() starts
     * returning true for a reopened event, leads may edit reviewed batches;
     * normal reviewers stay locked out.
     */
    private static function batchAllowsReviewMutations(string $batchStatus, string $eventStatus, bool $isLead): bool
    {
        if ($batchStatus === 'void') {
            return false;
        }
        if ($batchStatus === 'reviewed') {
            return $isLead
                && $eventStatus === 'reopened'
                && self::eventAllowsReviewMutations($eventStatus, $isLead);
        }
        return true;
    }

    private static function assertReviewStateOpen(string $eventStatus, string $batchStatus, bool $isLead): void
    {
        if (!self::eventAllowsReviewMutations($eventStatus, $isLead)) {
            if (in_array($eventStatus, array('finalized', 'cancelled', 'reopened'), true)) {
                Api::error('invalid_state', 'Event is locked in status ' . $eventStatus, 409);
            }
            Api::error('invalid_state', 'Event is not open for review in status ' . $eventStatus, 409);
        }
        if (!self::batchAllowsReviewMutations($batchStatus, $eventStatus, $isLead)) {
            if ($batchStatus === 'reviewed') {
                Api::error('invalid_state', 'This batch has been reviewed and is locked', 409);
            }
            if ($batchStatus === 'void') {
                Api::error('invalid_state', 'This batch has been voided', 409);
            }
            Api::error('invalid_state', 'This batch cannot be changed in status ' . $batchStatus, 409);
        }
    }

    /**
     * First human review activity on a ready batch moves it to in_review.
     * Uploading/analyzing batches keep their existing allowed behaviour.
     */
    private static function moveReadyBatchToInReview(int $batchId, string $batchStatus): void
    {
        if ($batchStatus !== 'ready') {
            return;
        }
        ps_query(
            "UPDATE hmcc_batch SET status = 'in_review', updated_at = NOW() WHERE id = ? AND status = 'ready'",
            array('i', $batchId)
        );
    }

    private static function canDecideOnRow(array $row, int $userId, bool $isLead, string $eventStatus): bool
    {
        if (!self::eventAllowsReviewMutations($eventStatus, $isLead)) {
            return false;
        }
        $batchStatus = (string) ($row['batch_status'] ?? '');
        if (!self::batchAllowsReviewMutations($batchStatus, $eventStatus, $isLead)) {
            return false;
        }
        if ($isLead) {
            return true;
        }
        return (int) ($row['batch_reviewer_user_id'] ?? 0) === $userId;
    }

    // ------------------------------------------------------------------
    // Locking / transactions.
    // ------------------------------------------------------------------

    private static function lockEvent(int $eventId): array
    {
        $rows = ps_query('SELECT * FROM hmcc_event WHERE id = ? FOR UPDATE', array('i', $eventId));
        if (count($rows) === 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        return $rows[0];
    }

    private static function lockBatch(int $batchId): array
    {
        $rows = ps_query('SELECT * FROM hmcc_batch WHERE id = ? FOR UPDATE', array('i', $batchId));
        if (count($rows) === 0) {
            Api::error('not_found', 'Batch not found', 404);
        }
        return $rows[0];
    }

    private static function lockItem(int $itemId): array
    {
        $rows = ps_query('SELECT * FROM hmcc_item WHERE id = ? FOR UPDATE', array('i', $itemId));
        if (count($rows) === 0) {
            Api::error('not_found', 'Item not found', 404);
        }
        return $rows[0];
    }

    private static function fetchJoinedItem(int $itemId): ?array
    {
        $rows = ps_query(
            'SELECT i.*, b.card_label AS card_label, b.status AS batch_status,
                    b.reviewer_user_id AS batch_reviewer_user_id
               FROM hmcc_item i
          LEFT JOIN hmcc_batch b ON b.id = i.batch_id
              WHERE i.id = ?',
            array('i', $itemId)
        );
        return count($rows) > 0 ? $rows[0] : null;
    }

    private static function findBatchInEvent(int $batchId, int $eventId): ?array
    {
        $rows = ps_query(
            'SELECT b.*, e.status AS event_status
               FROM hmcc_batch b
               JOIN hmcc_event e ON e.id = b.event_id
              WHERE b.id = ?',
            array('i', $batchId)
        );
        if (count($rows) === 0) {
            return null;
        }
        if ((int) $rows[0]['event_id'] !== $eventId) {
            return null;
        }
        return $rows[0];
    }

    /**
     * Run $callback in a DB transaction, rolling back on any Throwable and
     * ensuring ps_query uses the read-write connection for FOR UPDATE locks.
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
            if (!db_begin_transaction('hmcc_review')) {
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
                if (!db_end_transaction('hmcc_review')) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction('hmcc_review');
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

    // ------------------------------------------------------------------
    // Validation / filters / presentation helpers.
    // ------------------------------------------------------------------

    private static function cleanOptionalText(?string $value, string $errorCode, string $label, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            Api::error($errorCode, $label . ' must be valid UTF-8', 400);
        }
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
        if (!is_string($clean)) {
            $clean = $value;
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        if ($clean === '') {
            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > $maxLength) {
            Api::error($errorCode, $label . ' must be ' . $maxLength . ' characters or fewer', 400);
        }
        return $clean;
    }

    /**
     * Validate required optimistic preconditions and compare them with the
     * locked item. At least one valid non-empty value must be present so a
     * stale decision can never silently overwrite a newer decision (R7).
     */
    private static function assertExpectedPreconditions(array $options, array $item): void
    {
        $provided = 0;

        if (array_key_exists('expected_updated_at', $options) && $options['expected_updated_at'] !== null) {
            $expected = $options['expected_updated_at'];
            if (!is_string($expected)) {
                Api::error('invalid_precondition', 'expected_updated_at must be a non-empty timestamp string', 400);
            }
            $expectedString = trim($expected);
            if ($expectedString !== '') {
                $provided++;
                if ((string) ($item['updated_at'] ?? '') !== $expectedString) {
                    Api::error('conflict', 'Item has changed since it was loaded; refresh and try again', 409);
                }
            }
        }

        if (array_key_exists('expected_review_state', $options) && $options['expected_review_state'] !== null) {
            $expected = $options['expected_review_state'];
            if (!is_string($expected)) {
                Api::error('invalid_precondition', 'expected_review_state must be keep, reject or pending', 400);
            }
            $expectedString = strtolower(trim($expected));
            if ($expectedString !== '') {
                if (!in_array($expectedString, self::DECISIONS, true)) {
                    Api::error('invalid_precondition', 'expected_review_state must be keep, reject or pending', 400);
                }
                $provided++;
                if ((string) ($item['review_state'] ?? '') !== $expectedString) {
                    Api::error('conflict', 'Item decision has changed since it was loaded; refresh and try again', 409);
                }
            }
        }

        if (array_key_exists('expected_deferred', $options) && $options['expected_deferred'] !== null) {
            $expected = $options['expected_deferred'];
            $expectedBool = null;
            $ignore = false;
            if (is_bool($expected)) {
                $expectedBool = $expected;
            } elseif (is_string($expected)) {
                $trimmed = trim($expected);
                if ($trimmed === '') {
                    $ignore = true;
                } else {
                    $expectedBool = self::parseBool($trimmed);
                }
            } elseif (is_int($expected) || is_float($expected)) {
                $expectedBool = self::parseBool($expected);
            }
            if (!$ignore) {
                if ($expectedBool === null) {
                    Api::error('invalid_precondition', 'expected_deferred must be a boolean', 400);
                }
                $provided++;
                $currentDeferred = (int) ($item['deferred'] ?? 0) === 1;
                if ($currentDeferred !== $expectedBool) {
                    Api::error('conflict', 'Item deferred state has changed since it was loaded; refresh and try again', 409);
                }
            }
        }

        if ($provided === 0) {
            Api::error(
                'precondition_required',
                'An expected item version (updated_at) or state is required; reload the item and retry',
                400
            );
        }
    }

    private static function auditItemState(array $row): array
    {
        return array(
            'review_state' => (string) ($row['review_state'] ?? 'pending'),
            'deferred' => (int) ($row['deferred'] ?? 0),
            'decided_by' => array_key_exists('decided_by', $row) && $row['decided_by'] !== null
                ? (int) $row['decided_by']
                : null,
            'decided_at' => $row['decided_at'] ?? null,
            'decision_note' => $row['decision_note'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        );
    }

    /**
     * @return array{review_state:?string,deferred:?bool,duplicate_only:bool,duplicate_group_id:?int,flags_any:bool,flags_list:list<string>,quality_only:bool,video_only:bool,missing_time:bool,analysis_state:?string}
     */
    private static function normalizeFilters(array $filters): array
    {
        $out = array(
            'review_state' => null,
            'deferred' => null,
            'duplicate_only' => false,
            'duplicate_group_id' => null,
            'flags_any' => false,
            'flags_list' => array(),
            'quality_only' => false,
            'video_only' => false,
            'missing_time' => false,
            'analysis_state' => null,
        );

        if (array_key_exists('review_state', $filters)
            && $filters['review_state'] !== null
            && $filters['review_state'] !== ''
        ) {
            if (!is_scalar($filters['review_state'])) {
                Api::error('invalid_filter', 'review_state filter must be a string', 400);
            }
            $value = strtolower(trim((string) $filters['review_state']));
            if ($value !== '' && $value !== 'all') {
                if ($value === 'unreviewed') {
                    $value = 'pending';
                }
                if (!in_array($value, self::DECISIONS, true)) {
                    Api::error('invalid_filter', 'review_state filter must be pending, keep or reject', 400);
                }
                $out['review_state'] = $value;
            }
        }

        if (array_key_exists('deferred', $filters) && $filters['deferred'] !== null && $filters['deferred'] !== '') {
            $bool = self::parseBool($filters['deferred']);
            if ($bool === null) {
                Api::error('invalid_filter', 'deferred filter must be a boolean', 400);
            }
            if ($bool) {
                $out['deferred'] = true;
            }
        }

        foreach (array('duplicate_only', 'duplicate_group') as $key) {
            if (array_key_exists($key, $filters) && $filters[$key] !== null && $filters[$key] !== '') {
                $bool = self::parseBool($filters[$key]);
                if ($bool === null) {
                    Api::error('invalid_filter', $key . ' filter must be a boolean', 400);
                }
                if ($bool) {
                    $out['duplicate_only'] = true;
                }
            }
        }
        if (array_key_exists('duplicate_group_id', $filters)
            && $filters['duplicate_group_id'] !== null
            && $filters['duplicate_group_id'] !== ''
        ) {
            $value = $filters['duplicate_group_id'];
            if (!is_numeric($value) || (int) $value <= 0) {
                Api::error('invalid_filter', 'duplicate_group_id filter must be a positive integer', 400);
            }
            $out['duplicate_group_id'] = (int) $value;
        }

        if (array_key_exists('flags', $filters) && $filters['flags'] !== null && $filters['flags'] !== '' && $filters['flags'] !== array()) {
            $value = $filters['flags'];
            $bool = self::parseBool($value);
            if ($bool === true || (is_string($value) && in_array(strtolower(trim($value)), array('any', 'all'), true))) {
                $out['flags_any'] = true;
            } elseif ($bool === false) {
                // false/null marker means filter off
            } else {
                $out['flags_list'] = array_values(array_unique(array_merge(
                    $out['flags_list'],
                    self::parseFlagList($value, 'flags')
                )));
            }
        }

        if (array_key_exists('quality_flags', $filters)
            && $filters['quality_flags'] !== null
            && $filters['quality_flags'] !== ''
            && $filters['quality_flags'] !== array()
        ) {
            $value = $filters['quality_flags'];
            $bool = self::parseBool($value);
            if ($bool === true || (is_string($value) && in_array(strtolower(trim($value)), array('any', 'all', 'quality'), true))) {
                $out['quality_only'] = true;
            } elseif ($bool === false) {
                // filter off
            } else {
                $out['flags_list'] = array_values(array_unique(array_merge(
                    $out['flags_list'],
                    self::parseFlagList($value, 'quality_flags')
                )));
            }
        }

        if (array_key_exists('video_issues', $filters)
            && $filters['video_issues'] !== null
            && $filters['video_issues'] !== ''
        ) {
            $value = $filters['video_issues'];
            $bool = self::parseBool($value);
            if ($bool === true || (is_string($value) && in_array(strtolower(trim($value)), array('any', 'all'), true))) {
                $out['video_only'] = true;
            } elseif ($bool === false) {
                // filter off
            } else {
                $out['flags_list'] = array_values(array_unique(array_merge(
                    $out['flags_list'],
                    self::parseFlagList($value, 'video_issues')
                )));
            }
        }

        if (array_key_exists('missing_time', $filters)
            && $filters['missing_time'] !== null
            && $filters['missing_time'] !== ''
        ) {
            $bool = self::parseBool($filters['missing_time']);
            if ($bool === null) {
                Api::error('invalid_filter', 'missing_time filter must be a boolean', 400);
            }
            if ($bool) {
                $out['missing_time'] = true;
            }
        }

        if (array_key_exists('analysis_state', $filters)
            && $filters['analysis_state'] !== null
            && $filters['analysis_state'] !== ''
        ) {
            if (!is_scalar($filters['analysis_state'])) {
                Api::error('invalid_filter', 'analysis_state filter must be a string', 400);
            }
            $value = strtolower(trim((string) $filters['analysis_state']));
            if ($value !== '' && $value !== 'all') {
                if (!in_array($value, array('pending', 'ready', 'failed'), true)) {
                    Api::error('invalid_filter', 'analysis_state filter must be pending, ready or failed', 400);
                }
                $out['analysis_state'] = $value;
            }
        }

        return $out;
    }

    private static function rowMatchesFilters(
        array $row,
        array $decoded,
        array $itemGroup,
        array $filters
    ): bool {
        $itemId = (int) $row['id'];
        $flags = $decoded['flags'];
        $state = (string) ($row['review_state'] ?? 'pending');
        if ($filters['review_state'] !== null && $state !== $filters['review_state']) {
            return false;
        }
        if ($filters['deferred'] === true && (int) ($row['deferred'] ?? 0) !== 1) {
            return false;
        }
        if ($filters['duplicate_only'] && !isset($itemGroup[$itemId])) {
            return false;
        }
        if ($filters['duplicate_group_id'] !== null
            && (!isset($itemGroup[$itemId]) || (int) $itemGroup[$itemId]['group_id'] !== (int) $filters['duplicate_group_id'])
        ) {
            return false;
        }
        if ($filters['flags_any'] && empty($flags)) {
            return false;
        }
        if (!empty($filters['flags_list'])
            && count(array_intersect($flags, $filters['flags_list'])) === 0
        ) {
            return false;
        }
        if ($filters['quality_only'] && !self::hasQualityFlags($flags)) {
            return false;
        }
        if ($filters['video_only'] && !self::hasVideoIssues($flags)) {
            return false;
        }
        if ($filters['missing_time'] && !self::isMissingTimeRow($row, $flags)) {
            return false;
        }
        if ($filters['analysis_state'] !== null
            && (string) ($row['analysis_state'] ?? '') !== $filters['analysis_state']
        ) {
            return false;
        }
        return true;
    }

    private static function parseBool($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            if ((float) $value === 1.0) {
                return true;
            }
            if ((float) $value === 0.0) {
                return false;
            }
            return null;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, array('1', 'true', 'yes', 'on'), true)) {
                return true;
            }
            if (in_array($normalized, array('0', 'false', 'no', 'off'), true)) {
                return false;
            }
        }
        return null;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private static function parseFlagList($value, string $label): array
    {
        if (is_string($value)) {
            $parts = explode(',', $value);
        } elseif (is_array($value)) {
            $parts = $value;
        } else {
            Api::error('invalid_filter', $label . ' filter must be a flag name or list of flag names', 400);
        }
        $flags = array();
        foreach ($parts as $part) {
            if (!is_scalar($part)) {
                Api::error('invalid_filter', $label . ' filter flags must be strings', 400);
            }
            $flag = strtolower(trim((string) $part));
            if ($flag !== '') {
                $flags[] = $flag;
            }
        }
        $flags = array_values(array_unique($flags));
        if (empty($flags)) {
            Api::error('invalid_filter', $label . ' filter must include at least one flag name', 400);
        }
        return $flags;
    }

    private static function decodeFlags($flagsJson): array
    {
        $doc = array();
        if (is_string($flagsJson) && $flagsJson !== '') {
            $decoded = json_decode($flagsJson, true);
            if (is_array($decoded)) {
                $doc = $decoded;
            }
        }
        $flags = array();
        if (isset($doc['flags']) && is_array($doc['flags'])) {
            foreach ($doc['flags'] as $flag) {
                if (is_string($flag) && $flag !== '') {
                    $flags[] = $flag;
                }
            }
        }
        $flags = array_values(array_unique($flags));
        $metrics = (isset($doc['metrics']) && is_array($doc['metrics'])) ? $doc['metrics'] : array();
        $video = (isset($doc['video']) && is_array($doc['video'])) ? $doc['video'] : null;
        $time = (isset($doc['time']) && is_array($doc['time'])) ? $doc['time'] : null;
        return array(
            'flags' => $flags,
            'metrics' => $metrics,
            'video' => $video,
            'time' => $time,
        );
    }

    private static function hasQualityFlags(array $flags): bool
    {
        foreach ($flags as $flag) {
            if (!is_string($flag) || $flag === 'missing_time') {
                continue;
            }
            if (str_starts_with($flag, 'video_')) {
                continue;
            }
            return true;
        }
        return false;
    }

    private static function hasVideoIssues(array $flags): bool
    {
        foreach ($flags as $flag) {
            if (is_string($flag) && str_starts_with($flag, 'video_')) {
                return true;
            }
        }
        return false;
    }

    private static function isMissingTimeRow(array $row, array $flags): bool
    {
        $capturedAt = $row['captured_at'] ?? null;
        if ($capturedAt === null || $capturedAt === '') {
            return true;
        }
        return in_array('missing_time', $flags, true);
    }

    private static function normalizeItem(array $row): array
    {
        foreach (array(
            'id', 'resource_id', 'event_id', 'batch_id', 'file_size', 'deferred',
            'decided_by', 'final_sequence', 'uploaded_by',
        ) as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }
        return $row;
    }

    private static function presentItem(
        array $row,
        array $decoded,
        array $visual,
        bool $canDecide,
        ?array $groupInfo,
        array $peers
    ): array {
        unset($row['batch_status'], $row['batch_reviewer_user_id'], $row['batch_event_id']);
        $item = self::normalizeItem($row);
        $item['card_label'] = (string) ($row['card_label'] ?? '');
        $item['flags'] = $decoded['flags'];
        $item['metrics'] = $decoded['metrics'];
        $item['video'] = $decoded['video'];
        $item['time'] = $decoded['time'];
        $item['can_decide'] = $canDecide;
        $item['title'] = $visual['title'];
        $item['thumb_url'] = $visual['thumb_url'];
        $item['preview_url'] = $visual['preview_url'];
        $item['media_type'] = $visual['media_type'];
        $item['resource_exists'] = $visual['resource_exists'];
        if ($groupInfo !== null) {
            $item['duplicate_group_id'] = (int) $groupInfo['group_id'];
            $item['duplicate_group_size'] = (int) $groupInfo['size'];
            $item['duplicate_similarity'] = $groupInfo['similarity'];
        } else {
            $item['duplicate_group_id'] = null;
            $item['duplicate_group_size'] = 0;
            $item['duplicate_similarity'] = null;
        }
        $item['duplicate_peers'] = $peers;
        return $item;
    }

    private static function presentSingleItem(array $row, int $userId, bool $isLead, string $eventStatus): array
    {
        $decoded = self::decodeFlags($row['flags_json'] ?? null);
        $cache = array();
        $visual = self::visualFields($row, $cache);
        return self::presentItem(
            $row,
            $decoded,
            $visual,
            self::canDecideOnRow($row, $userId, $isLead, $eventStatus),
            null,
            array()
        );
    }

    private static function peerSummary(
        array $peerRow,
        int $userId,
        bool $isLead,
        string $eventStatus,
        array &$resourceCache
    ): array {
        $peerId = (int) $peerRow['id'];
        $decoded = self::decodeFlags($peerRow['flags_json'] ?? null);
        $visual = self::visualFields($peerRow, $resourceCache);
        return array(
            'id' => $peerId,
            'item_id' => $peerId,
            'resource_id' => (int) $peerRow['resource_id'],
            'batch_id' => (int) $peerRow['batch_id'],
            'card_label' => (string) ($peerRow['card_label'] ?? ''),
            'original_filename' => (string) ($peerRow['original_filename'] ?? ''),
            'captured_at' => $peerRow['captured_at'] ?? null,
            'review_state' => (string) ($peerRow['review_state'] ?? 'pending'),
            'deferred' => (int) ($peerRow['deferred'] ?? 0),
            'can_decide' => self::canDecideOnRow($peerRow, $userId, $isLead, $eventStatus),
            'title' => $visual['title'],
            'thumb_url' => $visual['thumb_url'],
            'preview_url' => $visual['preview_url'],
            'media_type' => $visual['media_type'],
            'flags' => $decoded['flags'],
        );
    }

    private static function visualFields(array $itemRow, array &$cache): array
    {
        $resourceId = (int) ($itemRow['resource_id'] ?? 0);
        if (array_key_exists($resourceId, $cache)) {
            return $cache[$resourceId];
        }

        $resourceData = $resourceId > 0 ? get_resource_data($resourceId, true) : false;
        $exists = is_array($resourceData) && !empty($resourceData);
        $mediaType = 'other';
        $title = '';
        $thumbUrl = '';
        $previewUrl = '';

        if ($exists) {
            $mediaType = self::mediaType($resourceData);
            $titleField = Library::configInt('hmcc_view_title_field', 0);
            if ($titleField > 0) {
                $value = get_data_by_field($resourceId, $titleField);
                if (is_scalar($value)) {
                    $title = trim((string) $value);
                }
            }
            $thumbExt = trim((string) ($resourceData['preview_extension'] ?? '')) ?: 'jpg';
            $thumbUrl = (string) get_resource_path(
                $resourceId,
                false,
                'thm',
                false,
                $thumbExt,
                true,
                1,
                false,
                $resourceData['file_modified'] ?? ''
            );
            if ($mediaType === 'video') {
                $preExt = trim((string) ($GLOBALS['ffmpeg_preview_extension'] ?? '')) ?: 'mp4';
                $previewUrl = (string) get_resource_path(
                    $resourceId,
                    false,
                    'pre',
                    false,
                    $preExt,
                    true,
                    1,
                    false,
                    $resourceData['file_modified'] ?? ''
                );
            } else {
                $previewExt = trim((string) ($resourceData['preview_extension'] ?? '')) ?: 'jpg';
                $previewUrl = (string) get_resource_path(
                    $resourceId,
                    false,
                    'scr',
                    false,
                    $previewExt,
                    true,
                    1,
                    false,
                    $resourceData['file_modified'] ?? ''
                );
            }
        }
        if ($title === '') {
            $title = (string) ($itemRow['original_filename'] ?? '');
        }

        return $cache[$resourceId] = array(
            'resource_exists' => $exists,
            'title' => $title,
            'thumb_url' => $thumbUrl,
            'preview_url' => $previewUrl,
            'media_type' => $mediaType,
        );
    }

    private static function mediaType(array $resourceData): string
    {
        $byType = array(1 => 'image', 2 => 'document', 3 => 'video', 4 => 'audio');
        $typeId = (int) ($resourceData['resource_type'] ?? 0);
        if (isset($byType[$typeId])) {
            return $byType[$typeId];
        }
        $extension = strtolower((string) ($resourceData['file_extension'] ?? ''));
        if (in_array($extension, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'tif', 'tiff', 'bmp', 'heic', 'heif'), true)) {
            return 'image';
        }
        if (in_array($extension, array('mp4', 'mov', 'm4v', 'avi', 'mkv', 'webm', 'mpg', 'mpeg', 'wmv', 'flv'), true)) {
            return 'video';
        }
        if (in_array($extension, array('mp3', 'wav', 'aac', 'flac', 'ogg', 'm4a', 'wma'), true)) {
            return 'audio';
        }
        if (in_array($extension, array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf'), true)) {
            return 'document';
        }
        return 'other';
    }
}
