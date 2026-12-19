<?php
/**
 * HMCC event finalization and reopen.
 *
 * Layout:
 *  - buildSequence() is a pure deterministic naming helper: items sort by
 *    (captured_at, card_label, original_filename, resource_id) and get
 *    contiguous 1..N filenames YYYYMMDD_EventSlug_N.ext (lowercased ext).
 *  - finalize() requires hmcc_manage_events, locks the event row, validates
 *    every precondition, then moves kept resources into the event collection
 *    under Library (safe re-finalize on reopened events reuses the collection),
 *    updates title/filename fields + central owner, clears/writes quarantine
 *    timestamps for rejected items, enqueues deduped optional enrichment jobs,
 *    marks the event finalized and audits before/after state.
 *  - reopen() requires a finalized event before the earliest quarantine purge
 *    deadline; sets status reopened and pauses purge without moving resources.
 *  - All ResourceSpace mutations use core collection/field/resource functions;
 *    rejected resources are never deleted here.
 */

namespace Hmcc\Review;

use Hmcc\Api;
use Hmcc\Auth;
use Hmcc\Library;

require_once dirname(__DIR__) . '/Api.php';
require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';
require_once __DIR__ . '/Setup.php';
require_once __DIR__ . '/Events.php';

class Finalizer
{
    public const FINALIZE_STATUSES = array('collecting', 'reviewing', 'ready', 'reopened');

    /**
     * Pure chronological naming sequence.
     *
     * @param array<int, array{item_id?:int,id?:int,resource_id:int,captured_at:?string,card_label?:string,original_filename?:string,extension?:string}> $items
     * @return array<int, array{sequence:int,final_base:string,final_filename:string}>
     */
    public static function buildSequence(array $items, string $eventDate, string $eventSlug): array
    {
        $eventDate = trim($eventDate);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)) {
            Api::error('invalid_event_date', 'Event date must be a valid YYYY-MM-DD date', 400);
        }
        list($year, $month, $day) = array_map('intval', explode('-', $eventDate));
        if (!checkdate($month, $day, $year)) {
            Api::error('invalid_event_date', 'Event date must be a real calendar date', 400);
        }
        $eventSlug = trim($eventSlug);
        if ($eventSlug === '') {
            Api::error('invalid_event_slug', 'Event slug must not be empty', 400);
        }
        $compactDate = sprintf('%04d%02d%02d', $year, $month, $day);

        $normalized = array();
        $seen = array();
        foreach ($items as $raw) {
            if (!is_array($raw)) {
                Api::error('invalid_item', 'Sequence items must be arrays', 400);
            }
            $itemId = 0;
            if (array_key_exists('item_id', $raw) && $raw['item_id'] !== null) {
                $itemId = (int) $raw['item_id'];
            } elseif (array_key_exists('id', $raw) && $raw['id'] !== null) {
                $itemId = (int) $raw['id'];
            }
            if ($itemId <= 0) {
                Api::error('invalid_item', 'Every sequence item needs a positive item_id', 400);
            }
            if (isset($seen[$itemId])) {
                Api::error('invalid_item', 'Duplicate item_id ' . $itemId . ' in sequence input', 400);
            }
            $seen[$itemId] = true;
            $resourceId = (int) ($raw['resource_id'] ?? 0);
            if ($resourceId <= 0) {
                Api::error('invalid_item', 'Every sequence item needs a positive resource_id', 400);
            }

            $capturedAt = self::normalizeCapturedAt($raw['captured_at'] ?? null);
            if ($capturedAt === null) {
                Api::error(
                    'missing_captured_at',
                    'Item ' . $itemId . ' has no valid capture timestamp (expected YYYY-MM-DD HH:MM:SS)',
                    400
                );
            }

            $cardLabel = isset($raw['card_label']) && is_scalar($raw['card_label'])
                ? (string) $raw['card_label']
                : '';
            $originalFilename = isset($raw['original_filename']) && is_scalar($raw['original_filename'])
                ? (string) $raw['original_filename']
                : '';
            $extension = '';
            if (array_key_exists('extension', $raw) && $raw['extension'] !== null) {
                $extension = strtolower(ltrim(trim((string) $raw['extension']), '.'));
            }
            if ($extension === '' && $originalFilename !== '') {
                $extension = strtolower((string) pathinfo($originalFilename, PATHINFO_EXTENSION));
            }
            if ($extension === '') {
                Api::error('missing_extension', 'Item ' . $itemId . ' has no valid file extension', 400);
            }

            $normalized[] = array(
                'item_id' => $itemId,
                'resource_id' => $resourceId,
                'captured_at' => $capturedAt,
                'card_label' => $cardLabel,
                'original_filename' => $originalFilename,
                'extension' => $extension,
            );
        }

        usort($normalized, static function (array $a, array $b): int {
            $cmp = strcmp($a['captured_at'], $b['captured_at']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp($a['card_label'], $b['card_label']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp($a['original_filename'], $b['original_filename']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = $a['resource_id'] <=> $b['resource_id'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['item_id'] <=> $b['item_id'];
        });

        $result = array();
        foreach ($normalized as $index => $item) {
            $sequence = $index + 1;
            $finalBase = $compactDate . '_' . $eventSlug . '_' . $sequence;
            $result[$item['item_id']] = array(
                'sequence' => $sequence,
                'final_base' => $finalBase,
                'final_filename' => $finalBase . '.' . $item['extension'],
            );
        }
        return $result;
    }

    /**
     * Finalize (or re-finalize a reopened) event.
     */
    public static function finalize(int $eventId, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_manage_events');
        if ($eventId <= 0) {
            Api::error('not_found', 'Event not found', 404);
        }

        return self::runInTransaction(function () use ($eventId, $userId): array {
            $eventRows = ps_query('SELECT * FROM hmcc_event WHERE id = ? FOR UPDATE', array('i', $eventId));
            if (count($eventRows) === 0) {
                Api::error('not_found', 'Event not found', 404);
            }
            $event = $eventRows[0];
            $status = (string) ($event['status'] ?? '');
            if ($status === 'finalized') {
                Api::error('invalid_state', 'Event is already finalized', 409);
            }
            if ($status === 'cancelled') {
                Api::error('invalid_state', 'Event is cancelled and cannot be finalized', 409);
            }
            if (!in_array($status, self::FINALIZE_STATUSES, true)) {
                Api::error('invalid_state', 'Event cannot be finalized in status ' . $status, 409);
            }
            if (($event['cards_closed_at'] ?? null) === null || $event['cards_closed_at'] === '') {
                Api::error('cards_not_closed', 'Cards must be closed before finalizing this event', 409);
            }

            $batchRows = ps_query(
                'SELECT * FROM hmcc_batch WHERE event_id = ? ORDER BY id ASC FOR UPDATE',
                array('i', $eventId)
            );
            $batchById = array();
            $unreviewedBatches = array();
            foreach ($batchRows as $batchRow) {
                $batchId = (int) $batchRow['id'];
                $batchById[$batchId] = $batchRow;
                $batchStatus = (string) ($batchRow['status'] ?? '');
                if ($batchStatus === 'void') {
                    continue;
                }
                if ($batchStatus !== 'reviewed') {
                    $unreviewedBatches[] = (string) ($batchRow['card_label'] ?? ('Batch #' . $batchId)) . ' (' . $batchStatus . ')';
                }
            }
            if (!empty($unreviewedBatches)) {
                Api::error(
                    'batches_not_reviewed',
                    'All card batches must be reviewed before finalizing: ' . implode(', ', $unreviewedBatches),
                    409
                );
            }

            $itemRows = ps_query(
                'SELECT * FROM hmcc_item WHERE event_id = ? ORDER BY id ASC FOR UPDATE',
                array('i', $eventId)
            );
            $activeItems = array();
            foreach ($itemRows as $itemRow) {
                $batch = $batchById[(int) $itemRow['batch_id']] ?? null;
                if ($batch === null || (string) ($batch['status'] ?? '') === 'void') {
                    continue;
                }
                $activeItems[] = $itemRow;
            }

            $pendingCount = 0;
            $deferredCount = 0;
            $keptItems = array();
            $rejectedItems = array();
            foreach ($activeItems as $itemRow) {
                $state = (string) ($itemRow['review_state'] ?? 'pending');
                if ((int) ($itemRow['deferred'] ?? 0) === 1) {
                    $deferredCount++;
                }
                if ($state === 'keep') {
                    $keptItems[] = $itemRow;
                } elseif ($state === 'reject') {
                    $rejectedItems[] = $itemRow;
                } else {
                    if ((int) ($itemRow['deferred'] ?? 0) !== 1) {
                        $pendingCount++;
                    } else {
                        $deferredCount++;
                    }
                }
            }
            if ($pendingCount > 0 || $deferredCount > 0) {
                $parts = array();
                if ($pendingCount > 0) {
                    $parts[] = $pendingCount . ' pending';
                }
                if ($deferredCount > 0) {
                    $parts[] = $deferredCount . ' deferred';
                }
                Api::error(
                    'unresolved_items',
                    'Cannot finalize: ' . implode(' and ', $parts) . ' item(s) remain unresolved',
                    409
                );
            }

            if (count($keptItems) === 0) {
                Api::error('no_kept_items', 'At least one item must be kept before finalizing the event', 409);
            }

            $notReadyCount = 0;
            $missingTimeCount = 0;
            foreach ($keptItems as $itemRow) {
                if ((string) ($itemRow['analysis_state'] ?? '') !== 'ready') {
                    $notReadyCount++;
                }
                if (self::normalizeCapturedAt($itemRow['captured_at'] ?? null) === null) {
                    $missingTimeCount++;
                }
            }
            if ($notReadyCount > 0) {
                Api::error(
                    'analysis_not_ready',
                    'Cannot finalize: ' . $notReadyCount . ' kept item(s) are not analysis-ready',
                    409
                );
            }
            if ($missingTimeCount > 0) {
                Api::error(
                    'missing_captured_at',
                    'Cannot finalize: ' . $missingTimeCount . ' kept item(s) are missing a valid capture timestamp',
                    409
                );
            }

            $keptResources = array();
            foreach ($keptItems as $itemRow) {
                $resourceId = (int) $itemRow['resource_id'];
                $resourceData = get_resource_data($resourceId, false);
                if (!is_array($resourceData) || empty($resourceData)) {
                    Api::error(
                        'resource_missing',
                        'Kept item resource ' . $resourceId . ' (item ' . (int) $itemRow['id'] . ') no longer exists',
                        409
                    );
                }
                $keptResources[$resourceId] = $resourceData;
            }

            // Resolve configured collections and fields.
            $workspaceId = (int) ($event['library_workspace_id'] ?? 0);
            if ($workspaceId <= 0) {
                $workspaceId = Library::configInt('hmcc_library_workspace_id', 0);
            }
            $libraryCollectionId = Library::configInt('hmcc_library_collection_id', 0);
            if ($libraryCollectionId <= 0 && $workspaceId > 0) {
                $libraryCollectionId = (int) ps_value(
                    'SELECT ref AS `value` FROM collection WHERE parent = ? AND name = ? AND type = ? ORDER BY ref ASC LIMIT 1',
                    array('i', $workspaceId, 's', Setup::LIBRARY_COLLECTION, 'i', COLLECTION_TYPE_STANDARD),
                    0
                );
            }
            $libraryCollection = $libraryCollectionId > 0 ? get_collection($libraryCollectionId, true) : false;
            if (!is_array($libraryCollection)) {
                Api::error('library_collection_unavailable', 'The Library collection is not configured; run setup first', 400);
            }
            $stagingId = Library::configInt('hmcc_staging_collection_id', 0);
            if ($stagingId <= 0) {
                $stagingId = Library::configInt('hmcc_review_collection_id', 0);
            }
            if ($stagingId <= 0 && $workspaceId > 0) {
                $stagingId = (int) ps_value(
                    'SELECT ref AS `value` FROM collection WHERE parent = ? AND name = ? AND type = ? ORDER BY ref ASC LIMIT 1',
                    array('i', $workspaceId, 's', Setup::REVIEW_COLLECTION, 'i', COLLECTION_TYPE_STANDARD),
                    0
                );
            }
            if ($stagingId <= 0 || !is_array(get_collection($stagingId, true))) {
                Api::error('review_collection_unavailable', 'The _Review collection is not configured; run setup first', 400);
            }
            $quarantineId = Library::configInt('hmcc_quarantine_collection_id', 0);
            if ($quarantineId <= 0 && $workspaceId > 0) {
                $quarantineId = (int) ps_value(
                    'SELECT ref AS `value` FROM collection WHERE parent = ? AND name = ? AND type = ? ORDER BY ref ASC LIMIT 1',
                    array('i', $workspaceId, 's', Setup::QUARANTINE_COLLECTION, 'i', COLLECTION_TYPE_STANDARD),
                    0
                );
            }
            if ($quarantineId <= 0 || !is_array(get_collection($quarantineId, true))) {
                Api::error('quarantine_collection_unavailable', 'The _Quarantine collection is not configured; run setup first', 400);
            }

            $titleField = Library::configInt('hmcc_view_title_field', 8);
            if ($titleField <= 0 || !is_array(get_resource_type_field($titleField))) {
                Api::error('view_title_field_unavailable', 'The configured title/view field does not exist', 400);
            }
            $filenameField = Library::configInt('hmcc_filename_field', 51);
            if ($filenameField <= 0 || !is_array(get_resource_type_field($filenameField))) {
                Api::error('filename_field_unavailable', 'The configured filename field does not exist', 400);
            }
            $retentionDays = Library::configInt('hmcc_quarantine_retention_days', 30);
            if ($retentionDays <= 0) {
                $retentionDays = 30;
            }

            $eventDate = (string) $event['event_date'];
            $eventSlug = (string) $event['event_slug'];
            $displayName = (string) $event['display_name'];
            $compactDate = str_replace('-', '', $eventDate);
            $finalName = $compactDate . '_' . $displayName;

            // Find or create the event final collection; never merge a collision.
            $existingRows = ps_query(
                'SELECT ref FROM collection WHERE parent = ? AND name = ? AND type = ? ORDER BY ref ASC',
                array('i', $libraryCollectionId, 's', $finalName, 'i', COLLECTION_TYPE_STANDARD)
            );
            if (count($existingRows) > 1) {
                Api::error(
                    'collection_collision',
                    "Multiple collections named '$finalName' already exist under Library; resolve the collision first",
                    409
                );
            }
            $previousFinalId = (int) ($event['final_collection_id'] ?? 0);
            $finalId = 0;
            $collectionCreated = false;
            if (count($existingRows) === 1) {
                $existingId = (int) $existingRows[0]['ref'];
                if ($previousFinalId > 0 && $previousFinalId === $existingId) {
                    $finalId = $existingId;
                } else {
                    Api::error(
                        'collection_collision',
                        "Final collection '$finalName' already exists and is not this event's final collection; resolve the collision first",
                        409
                    );
                }
            } else {
                if ($previousFinalId > 0) {
                    Api::error(
                        'final_collection_missing',
                        "The event's final collection ($finalName) no longer exists under Library",
                        409
                    );
                }
                $ownerAccountId = self::resolveOwnerAccountId($event, $libraryCollection);
                $created = (int) create_collection(
                    $ownerAccountId,
                    $finalName,
                    0,
                    0,
                    0,
                    false,
                    array(
                        'parent' => $libraryCollectionId,
                        'type' => COLLECTION_TYPE_STANDARD,
                    )
                );
                if ($created <= 0) {
                    Api::error('final_collection_create_failed', "Could not create the final collection '$finalName'", 500);
                }
                $finalId = $created;
                $collectionCreated = true;
                self::mirrorLibraryAccess($libraryCollectionId, $finalId);
            }

            // Build deterministic sequence from kept items.
            $sequenceInput = array();
            foreach ($keptItems as $itemRow) {
                $itemId = (int) $itemRow['id'];
                $resourceId = (int) $itemRow['resource_id'];
                $originalFilename = (string) ($itemRow['original_filename'] ?? '');
                $extension = strtolower((string) pathinfo($originalFilename, PATHINFO_EXTENSION));
                if ($extension === '') {
                    $resourceData = $keptResources[$resourceId] ?? get_resource_data($resourceId, false);
                    $extension = strtolower((string) ($resourceData['file_extension'] ?? ''));
                }
                if ($extension === '') {
                    Api::error('missing_extension', 'Kept item ' . $itemId . ' has no valid file extension', 409);
                }
                $batch = $batchById[(int) $itemRow['batch_id']] ?? array();
                $sequenceInput[] = array(
                    'item_id' => $itemId,
                    'resource_id' => $resourceId,
                    'captured_at' => (string) $itemRow['captured_at'],
                    'card_label' => (string) ($batch['card_label'] ?? ''),
                    'original_filename' => $originalFilename,
                    'extension' => $extension,
                );
            }
            $sequence = self::buildSequence($sequenceInput, $eventDate, $eventSlug);

            // Capture current resource metadata/collection membership for audit.
            $keptById = array();
            foreach ($keptItems as $itemRow) {
                $keptById[(int) $itemRow['id']] = $itemRow;
            }
            $ownerAccountId = self::resolveOwnerAccountId($event, $libraryCollection);

            // Clear existing sequence/filenames first so re-finalization cannot
            // collide on the (event_id, final_sequence) unique key.
            $activeItemIds = array_map(static fn($row) => (int) $row['id'], $activeItems);
            if (!empty($activeItemIds)) {
                ps_query(
                    'UPDATE hmcc_item SET final_sequence = NULL, final_filename = NULL
                      WHERE id IN (' . ps_param_insert(count($activeItemIds)) . ')',
                    ps_param_fill($activeItemIds, 'i')
                );
            }

            $keptAudit = array();
            $rejectedAudit = array();
            $keptSummaries = array();
            $rejectedSummaries = array();
            $filenames = array();

            foreach ($keptItems as $itemRow) {
                $itemId = (int) $itemRow['id'];
                $resourceId = (int) $itemRow['resource_id'];
                $resourceData = $keptResources[$resourceId] ?? get_resource_data($resourceId, false);
                if (!is_array($resourceData) || empty($resourceData)) {
                    Api::error('resource_missing', 'Kept item resource ' . $resourceId . ' no longer exists', 409);
                }
                $seq = $sequence[$itemId];
                $batch = $batchById[(int) $itemRow['batch_id']] ?? array();
                $beforeCollections = self::resourceCollectionIds($resourceId);
                $titleBefore = self::readFieldValue($resourceId, $titleField);
                $filenameBefore = self::readFieldValue($resourceId, $filenameField);
                $oldOwner = (int) ($resourceData['created_by'] ?? 0);
                $beforeSeq = $itemRow['final_sequence'] !== null ? (int) $itemRow['final_sequence'] : null;
                $beforeFinalFilename = $itemRow['final_filename'] ?? null;

                // Move from staging/quarantine/previous final collection into this event's final collection.
                $toRemove = array($stagingId, $quarantineId);
                if ($previousFinalId > 0 && $previousFinalId !== $finalId) {
                    $toRemove[] = $previousFinalId;
                }
                foreach (array_values(array_unique($toRemove)) as $sourceCollection) {
                    if (in_array($sourceCollection, $beforeCollections, true)) {
                        $removed = remove_resource_from_collection($resourceId, $sourceCollection, true);
                        if ($removed !== true) {
                            Api::error(
                                'move_failed',
                                'Could not remove resource ' . $resourceId . ' from collection ' . $sourceCollection,
                                500
                            );
                        }
                    }
                }
                if (!in_array($finalId, $beforeCollections, true)) {
                    $added = add_resource_to_collection($resourceId, $finalId, true);
                    if ($added !== true) {
                        Api::error(
                            'move_failed',
                            'Could not move resource ' . $resourceId . ' to final collection ' . $finalId,
                            500
                        );
                    }
                }

                // Title/view and filename fields via core update_field.
                $errors = array();
                $savedTitle = update_field($resourceId, $titleField, $seq['final_base'], $errors, true);
                if (!$savedTitle) {
                    Api::error(
                        'field_update_failed',
                        'Could not set title field for resource ' . $resourceId . ': ' . self::firstError($errors, 'update_field failed'),
                        500
                    );
                }
                $errors = array();
                $savedFilename = update_field($resourceId, $filenameField, $seq['final_filename'], $errors, true);
                if (!$savedFilename) {
                    Api::error(
                        'field_update_failed',
                        'Could not set filename field for resource ' . $resourceId . ': ' . self::firstError($errors, 'update_field failed'),
                        500
                    );
                }

                // Transfer ownership to the central library owner account.
                if ($oldOwner !== $ownerAccountId) {
                    ps_query('UPDATE resource SET created_by = ? WHERE ref = ?', array('i', $ownerAccountId, 'i', $resourceId));
                    resource_log(
                        $resourceId,
                        LOG_CODE_CREATED_BY_CHANGED,
                        0,
                        '',
                        self::ownerLabel($oldOwner),
                        self::ownerLabel($ownerAccountId)
                    );
                }
                // Release staging group ACL now that the asset is in the
                // visible Library; normal ResourceSpace workspace/collection
                // ACLs apply to finalized library resources.
                self::setKeptResourceAccess($resourceId);
                unset($GLOBALS['get_resource_data_cache'][$resourceId]);
                unset($GLOBALS['resource_access_cache'][$resourceId]);

                ps_query(
                    'UPDATE hmcc_item
                        SET final_sequence = ?, final_filename = ?, quarantined_at = NULL, purge_after = NULL,
                            updated_at = NOW()
                      WHERE id = ?',
                    array(
                        'i', $seq['sequence'],
                        's', $seq['final_filename'],
                        'i', $itemId,
                    )
                );

                $filenames[$itemId] = $seq['final_filename'];
                $keptSummaries[] = array(
                    'item_id' => $itemId,
                    'resource_id' => $resourceId,
                    'original_filename' => (string) ($itemRow['original_filename'] ?? ''),
                    'card_label' => (string) ($batch['card_label'] ?? ''),
                    'sequence' => $seq['sequence'],
                    'final_base' => $seq['final_base'],
                    'final_filename' => $seq['final_filename'],
                );
                $keptAudit[] = array(
                    'item_id' => $itemId,
                    'resource_id' => $resourceId,
                    'original_filename' => (string) ($itemRow['original_filename'] ?? ''),
                    'card_label' => (string) ($batch['card_label'] ?? ''),
                    'before_sequence' => $beforeSeq,
                    'before_final_filename' => $beforeFinalFilename,
                    'final_sequence' => $seq['sequence'],
                    'final_base' => $seq['final_base'],
                    'final_filename' => $seq['final_filename'],
                    'title_field_before' => $titleBefore,
                    'title_field_after' => $seq['final_base'],
                    'filename_field_before' => $filenameBefore,
                    'filename_field_after' => $seq['final_filename'],
                    'owner_before' => $oldOwner,
                    'owner_after' => $ownerAccountId,
                    'moved_from' => $beforeCollections,
                    'moved_to' => $finalId,
                    'quarantined_at_before' => $itemRow['quarantined_at'] ?? null,
                    'purge_after_before' => $itemRow['purge_after'] ?? null,
                );
            }

            foreach ($rejectedItems as $itemRow) {
                $itemId = (int) $itemRow['id'];
                $resourceId = (int) $itemRow['resource_id'];
                $batch = $batchById[(int) $itemRow['batch_id']] ?? array();
                $beforeCollections = self::resourceCollectionIds($resourceId);
                $beforeSeq = $itemRow['final_sequence'] !== null ? (int) $itemRow['final_sequence'] : null;
                $beforeFinalFilename = $itemRow['final_filename'] ?? null;
                $beforeQ = $itemRow['quarantined_at'] ?? null;
                $beforeP = $itemRow['purge_after'] ?? null;
                $resourceExists = is_array(get_resource_data($resourceId, false));
                if ($resourceExists) {
                    $toRemove = array($stagingId, $previousFinalId);
                    foreach (array_values(array_unique(array_filter($toRemove))) as $sourceCollection) {
                        if ($sourceCollection === $quarantineId) {
                            continue;
                        }
                        if (in_array($sourceCollection, $beforeCollections, true)) {
                            $removed = remove_resource_from_collection($resourceId, $sourceCollection, true);
                            if ($removed !== true) {
                                Api::error(
                                    'move_failed',
                                    'Could not remove rejected resource ' . $resourceId . ' from collection ' . $sourceCollection,
                                    500
                                );
                            }
                        }
                    }
                    if (!in_array($quarantineId, $beforeCollections, true)) {
                        $added = add_resource_to_collection($resourceId, $quarantineId, true);
                        if ($added !== true) {
                            Api::error(
                                'move_failed',
                                'Could not move rejected resource ' . $resourceId . ' to quarantine',
                                500
                            );
                        }
                    }
                    // Keep quarantined rejects restricted to lead/admin groups
                    // (including resources previously finalized then rejected
                    // on reopen).
                    self::setQuarantineResourceAccess($resourceId);
                }

                $preserveQuarantine = $beforeQ !== null && $beforeQ !== '' && $beforeP !== null && $beforeP !== '';
                if ($preserveQuarantine) {
                    ps_query(
                        'UPDATE hmcc_item
                            SET final_sequence = NULL, final_filename = NULL, updated_at = NOW()
                          WHERE id = ?',
                        array('i', $itemId)
                    );
                    $afterQ = $beforeQ;
                    $afterP = $beforeP;
                } else {
                    ps_query(
                        'UPDATE hmcc_item
                            SET final_sequence = NULL, final_filename = NULL,
                                quarantined_at = NOW(), purge_after = DATE_ADD(NOW(), INTERVAL ? DAY),
                                updated_at = NOW()
                          WHERE id = ?',
                        array('i', $retentionDays, 'i', $itemId)
                    );
                    $freshQ = ps_query(
                        'SELECT quarantined_at, purge_after FROM hmcc_item WHERE id = ?',
                        array('i', $itemId)
                    );
                    $afterQ = $freshQ[0]['quarantined_at'] ?? null;
                    $afterP = $freshQ[0]['purge_after'] ?? null;
                }
                $rejectedSummaries[] = array(
                    'item_id' => $itemId,
                    'resource_id' => $resourceId,
                    'original_filename' => (string) ($itemRow['original_filename'] ?? ''),
                    'card_label' => (string) ($batch['card_label'] ?? ''),
                    'quarantined_at' => $afterQ,
                    'purge_after' => $afterP,
                    'quarantine_preserved' => $preserveQuarantine,
                );
                $rejectedAudit[] = array(
                    'item_id' => $itemId,
                    'resource_id' => $resourceId,
                    'original_filename' => (string) ($itemRow['original_filename'] ?? ''),
                    'card_label' => (string) ($batch['card_label'] ?? ''),
                    'before_review_state' => (string) ($itemRow['review_state'] ?? ''),
                    'review_state' => 'reject',
                    'before_final_sequence' => $beforeSeq,
                    'before_final_filename' => $beforeFinalFilename,
                    'quarantined_at' => $afterQ,
                    'purge_after' => $afterP,
                    'quarantine_preserved' => $preserveQuarantine,
                    'moved_from' => $beforeCollections,
                    'moved_to' => $resourceExists ? $quarantineId : null,
                    'resource_exists' => $resourceExists,
                );
            }

            // Optional enrichment jobs, deduped/requeued per kept resource.
            $enqueuedFaces = 0;
            $enqueuedActions = 0;
            foreach ($keptSummaries as $kept) {
                self::enqueueEnrichmentJob('detect_faces_item', (int) $kept['resource_id'], (int) $kept['item_id'], $eventId);
                $enqueuedFaces++;
                self::enqueueEnrichmentJob('suggest_actions', (int) $kept['resource_id'], (int) $kept['item_id'], $eventId);
                $enqueuedActions++;
            }

            // Persist the earliest real quarantine purge deadline at event level
            // so reopen remains blocked even after rejected rows are purged.
            $eventDeadline = self::resolveEventQuarantineDeadline($eventId);

            ps_query(
                "UPDATE hmcc_event
                    SET status = 'finalized', finalized_by = ?, finalized_at = NOW(),
                        final_collection_id = ?, quarantine_deadline = ?, updated_at = NOW()
                  WHERE id = ?",
                array('i', $userId, 'i', $finalId, 's', $eventDeadline, 'i', $eventId)
            );

            $auditDetails = array(
                'previous_status' => $status,
                'status' => 'finalized',
                'final_collection_id' => $finalId,
                'final_collection_name' => $finalName,
                'collection_created' => $collectionCreated,
                'previous_final_collection_id' => $previousFinalId > 0 ? $previousFinalId : null,
                'quarantine_deadline' => $eventDeadline,
                'kept_count' => count($keptSummaries),
                'rejected_count' => count($rejectedSummaries),
                'kept' => $keptAudit,
                'rejected' => $rejectedAudit,
                'naming' => array(
                    'event_date' => $eventDate,
                    'event_slug' => $eventSlug,
                    'sequence' => $sequence,
                ),
                'enrichment_jobs' => array(
                    'detect_faces_item' => $enqueuedFaces,
                    'suggest_actions' => $enqueuedActions,
                ),
                'finalized_by' => $userId,
            );
            Events::audit($userId, 'event.finalize', 'event', $eventId, $eventId, $auditDetails);

            $GLOBALS['get_resource_data_cache'] = array();
            $GLOBALS['resource_access_cache'] = array();
            $GLOBALS['get_collection_cache'] = array();
            clear_query_cache('schema');

            $freshEvent = Events::get($eventId);
            return array(
                'event' => $freshEvent,
                'event_id' => $eventId,
                'status' => 'finalized',
                'final_collection_id' => $finalId,
                'final_collection_name' => $finalName,
                'collection_created' => $collectionCreated,
                'quarantine_deadline' => $eventDeadline,
                'kept_count' => count($keptSummaries),
                'rejected_count' => count($rejectedSummaries),
                'kept' => $keptSummaries,
                'rejected' => $rejectedSummaries,
                'sequence' => $sequence,
                'filenames' => $filenames,
                'enrichment_jobs' => array(
                    'detect_faces_item' => $enqueuedFaces,
                    'suggest_actions' => $enqueuedActions,
                ),
            );
        });
    }

    /**
     * Reopen a finalized event before the earliest quarantine purge deadline.
     */
    public static function reopen(int $eventId, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_manage_events');
        if ($eventId <= 0) {
            Api::error('not_found', 'Event not found', 404);
        }
        if (!Events::acquireEventReopenLock($eventId)) {
            Api::error('event_busy', 'Event is currently being processed; try again', 409);
        }
        try {
            return self::runInTransaction(function () use ($eventId, $userId): array {
            $eventRows = ps_query('SELECT * FROM hmcc_event WHERE id = ? FOR UPDATE', array('i', $eventId));
            if (count($eventRows) === 0) {
                Api::error('not_found', 'Event not found', 404);
            }
            $event = $eventRows[0];
            $status = (string) ($event['status'] ?? '');
            if ($status !== 'finalized') {
                Api::error('invalid_state', 'Only finalized events can be reopened (current status ' . $status . ')', 409);
            }

            $deadlineRows = ps_query(
                "SELECT NOW() AS db_now,
                        (SELECT MIN(i.purge_after)
                           FROM hmcc_item i
                           JOIN hmcc_batch b ON b.id = i.batch_id
                          WHERE i.event_id = ?
                            AND b.status <> 'void'
                            AND i.review_state = 'reject'
                            AND i.purge_after IS NOT NULL) AS earliest_purge_after",
                array('i', $eventId)
            );
            $dbNow = (string) ($deadlineRows[0]['db_now'] ?? date('Y-m-d H:i:s'));
            $nowTs = strtotime($dbNow);
            $eventDeadline = $event['quarantine_deadline'] ?? null;
            $earliest = $deadlineRows[0]['earliest_purge_after'] ?? null;

            // Persisted event-level deadline survives purge deleting rejected
            // item rows; remaining min(deadline) is an extra backstop.
            foreach (array($eventDeadline, $earliest) as $candidateDeadline) {
                if ($candidateDeadline !== null && $candidateDeadline !== '') {
                    $deadlineTs = strtotime((string) $candidateDeadline);
                    if ($nowTs !== false && $deadlineTs !== false && $nowTs >= $deadlineTs) {
                        Api::error(
                            'reopen_deadline_passed',
                            'Quarantine purge deadline has passed; this event can no longer be reopened',
                            409
                        );
                    }
                }
            }

            $previousCount = (int) ($event['reopen_count'] ?? 0);
            $newCount = $previousCount + 1;
            ps_query(
                "UPDATE hmcc_event SET status = 'reopened', reopen_count = ?, updated_at = NOW() WHERE id = ?",
                array('i', $newCount, 'i', $eventId)
            );
            $finalCollectionId = (int) ($event['final_collection_id'] ?? 0);
            Events::audit($userId, 'event.reopen', 'event', $eventId, $eventId, array(
                'previous_status' => 'finalized',
                'status' => 'reopened',
                'previous_reopen_count' => $previousCount,
                'reopen_count' => $newCount,
                'quarantine_deadline' => ($eventDeadline !== null && $eventDeadline !== '') ? (string) $eventDeadline : null,
                'earliest_purge_after' => ($earliest !== null && $earliest !== '') ? (string) $earliest : null,
                'final_collection_id' => $finalCollectionId > 0 ? $finalCollectionId : null,
                'reopened_by' => $userId,
            ));

            $freshEvent = Events::get($eventId);
            return array(
                'event' => $freshEvent,
                'event_id' => $eventId,
                'status' => 'reopened',
                'reopen_count' => $newCount,
                'quarantine_deadline' => ($eventDeadline !== null && $eventDeadline !== '') ? (string) $eventDeadline : null,
                'earliest_purge_after' => ($earliest !== null && $earliest !== '') ? (string) $earliest : null,
            );
            });
        } finally {
            Events::releaseEventReopenLock($eventId);
        }
    }

    // ------------------------------------------------------------------
    // Internal helpers.
    // ------------------------------------------------------------------

    private static function normalizeCapturedAt($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $trimmed)) {
            return null;
        }
        $dt = \DateTime::createFromFormat('!Y-m-d H:i:s', $trimmed);
        if ($dt === false) {
            return null;
        }
        $errors = \DateTime::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return null;
        }
        if ($dt->format('Y-m-d H:i:s') !== $trimmed) {
            return null;
        }
        return $trimmed;
    }

    private static function resolveOwnerAccountId(array $event, $libraryCollection): int
    {
        $workspaceId = (int) ($event['library_workspace_id'] ?? 0);
        if ($workspaceId > 0) {
            $workspace = get_collection($workspaceId, true);
            if (is_array($workspace) && (int) ($workspace['user'] ?? 0) > 0) {
                return (int) $workspace['user'];
            }
        }
        if (is_array($libraryCollection) && (int) ($libraryCollection['user'] ?? 0) > 0) {
            return (int) $libraryCollection['user'];
        }
        return 1;
    }

    private static function setKeptResourceAccess(int $resourceId): void
    {
        ps_query(
            'UPDATE resource SET access = ? WHERE ref = ?',
            array('i', RESOURCE_ACCESS_FULL, 'i', $resourceId)
        );
        ps_query('DELETE FROM resource_custom_access WHERE resource = ?', array('i', $resourceId));
    }

    private static function setQuarantineResourceAccess(int $resourceId): void
    {
        ps_query(
            'UPDATE resource SET access = ? WHERE ref = ?',
            array('i', RESOURCE_ACCESS_CUSTOM_GROUP, 'i', $resourceId)
        );
        ps_query('DELETE FROM resource_custom_access WHERE resource = ?', array('i', $resourceId));
        foreach (array_values(array_unique(array_map('intval', Setup::leadGroupIds()))) as $groupId) {
            if ($groupId <= 0) {
                continue;
            }
            ps_query(
                'INSERT INTO resource_custom_access (resource, usergroup, user, access) VALUES (?, ?, NULL, ?)',
                array('i', $resourceId, 'i', $groupId, 'i', RESOURCE_ACCESS_FULL)
            );
        }
    }

    private static function mirrorLibraryAccess(int $libraryCollectionId, int $finalCollectionId): void
    {
        $groupRows = ps_query(
            'SELECT usergroup, request_feedback FROM usergroup_collection WHERE collection = ?',
            array('i', $libraryCollectionId)
        );
        foreach ($groupRows as $groupRow) {
            ps_query(
                'INSERT IGNORE INTO usergroup_collection (usergroup, collection, request_feedback) VALUES (?, ?, ?)',
                array(
                    'i', (int) $groupRow['usergroup'],
                    'i', $finalCollectionId,
                    'i', (int) ($groupRow['request_feedback'] ?? 0),
                )
            );
        }
        $userRows = ps_query(
            'SELECT `user`, request_feedback FROM user_collection WHERE collection = ?',
            array('i', $libraryCollectionId)
        );
        foreach ($userRows as $userRow) {
            ps_query(
                'INSERT IGNORE INTO user_collection (`user`, collection, request_feedback) VALUES (?, ?, ?)',
                array(
                    'i', (int) $userRow['user'],
                    'i', $finalCollectionId,
                    'i', (int) ($userRow['request_feedback'] ?? 0),
                )
            );
        }
        $GLOBALS['get_collection_cache'] = array();
        clear_query_cache('collection_access');
    }

    /**
     * @return list<int>
     */
    private static function resourceCollectionIds(int $resourceId): array
    {
        $rows = ps_query(
            'SELECT collection FROM collection_resource WHERE resource = ? ORDER BY collection ASC',
            array('i', $resourceId)
        );
        return array_values(array_map('intval', array_column($rows, 'collection')));
    }

    private static function readFieldValue(int $resourceId, int $field): string
    {
        if ($field <= 0) {
            return '';
        }
        $rows = ps_query(
            'SELECT n.name
               FROM resource_node rn
               JOIN node n ON n.ref = rn.node
              WHERE rn.resource = ? AND n.resource_type_field = ?
              ORDER BY n.ref ASC
              LIMIT 1',
            array('i', $resourceId, 'i', $field)
        );
        return (string) ($rows[0]['name'] ?? '');
    }

    private static function resolveEventQuarantineDeadline(int $eventId): ?string
    {
        $rows = ps_query(
            "SELECT MIN(i.purge_after) AS `value`
               FROM hmcc_item i
               JOIN hmcc_batch b ON b.id = i.batch_id
              WHERE i.event_id = ?
                AND i.review_state = 'reject'
                AND i.purge_after IS NOT NULL
                AND b.status <> 'void'",
            array('i', $eventId)
        );
        $value = $rows[0]['value'] ?? null;
        return ($value !== null && $value !== '') ? (string) $value : null;
    }

    private static function ownerLabel(int $userId): string
    {
        if ($userId <= 0) {
            return '0';
        }
        $user = get_user($userId);
        if (is_array($user)) {
            $name = (string) ($user['fullname'] ?? '');
            if ($name === '') {
                $name = (string) ($user['username'] ?? '');
            }
            if ($name !== '') {
                return $userId . ' (' . $name . ')';
            }
        }
        return (string) $userId;
    }

    private static function enqueueEnrichmentJob(string $type, int $resourceId, int $itemId, int $eventId): void
    {
        $payload = json_encode(
            array('resource_id' => $resourceId, 'item_id' => $itemId, 'event_id' => $eventId),
            JSON_UNESCAPED_SLASHES
        );
        $dedupe = $type . ':' . $resourceId;
        ps_query(
            "INSERT INTO hmcc_job
                (type, payload_json, dedupe_key, status, priority, attempts, max_attempts,
                 rerun_requested, available_at, created_at, updated_at)
             VALUES (?, ?, ?, 'queued', 50, 0, 3, 0, NOW(), NOW(), NOW())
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
            array('s', $type, 's', (string) $payload, 's', $dedupe)
        );
    }

    private static function firstError(array $errors, string $fallback): string
    {
        foreach ($errors as $error) {
            if (is_string($error) && trim($error) !== '') {
                return $error;
            }
        }
        return $fallback;
    }

    /**
     * Run $callback in a DB transaction; nested core transactions use named
     * savepoints via ResourceSpace's db_begin_transaction()/db_end_transaction().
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
            if (!db_begin_transaction('hmcc_finalize')) {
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
                if (!db_end_transaction('hmcc_finalize')) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction('hmcc_finalize');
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
