<?php
/**
 * Task 9 — Event finalization, reopen, quarantine and purge integration tests.
 *
 * Uses disposable workspace/collections/users/action-field/resources and
 * restores the demo baseline in a finally block. Covers:
 *  - finalizer permissions/precondition blockers (cards closed, reviewed
 *    batches, pending/deferred, analysis ready, capture timestamp, kept items,
 *    collection collision, missing resource, no kept items)
 *  - success moves collections, updates title/filename/owner fields, event
 *    finalized + final_collection_id, audit, enrichment jobs, quarantines
 *    rejected items with purge_after=+30d
 *  - rerun refusal, reopen permissions/deadline/audit, lead-only decisions and
 *    deferrals while reopened via ReviewService, deterministic re-finalization
 *    with before/after audit, restored items and preserved deadlines
 *  - purge: early no-op, reopened excluded, expired rejected-only deletion via
 *    core delete_resource, plugin row cleanup, audit preserved, viewer/API
 *    unavailable.
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function test_finalizer()
{
    hmcc_review_test_require('include/Review/Setup.php');
    hmcc_review_test_require('include/Review/Events.php');
    hmcc_review_test_require('include/Review/Uploader.php');
    hmcc_review_test_require('include/Review/ReviewService.php');
    hmcc_review_test_require('include/Review/Finalizer.php');
    hmcc_review_test_require('include/Review/Quarantine.php');
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Library.php';

    $token = 'FIN' . strtoupper(bin2hex(random_bytes(3)));
    $configSnapshot = hmcc_review_test_snapshot_config();
    $baselines = hmcc_review_test_baselines();
    $fixtures = array(
        'baselines' => $baselines,
        'label_baseline' => hmcc_review_test_capture_labels(),
        'node_max' => $baselines['node_max'],
        'keyword_max' => $baselines['keyword_max'],
        'action_field' => 0,
        'collections' => array(),
        'groups' => array(),
        'users' => array(),
        'resources' => array(),
        'items' => array(),
        'events' => array(),
    );
    $tempFiles = array();
    $savedUploadHooks = array(
        'clip_vector_on_upload' => $GLOBALS['clip_vector_on_upload'] ?? null,
        'faces_detect_on_upload' => $GLOBALS['faces_detect_on_upload'] ?? null,
        'faces_tag_on_upload' => $GLOBALS['faces_tag_on_upload'] ?? null,
    );
    $libraryId = 0;
    $mainEventId = 0;

    try {
        include_plugin_config('hmcc_workspace');
        setup_user(get_user(1));
        $GLOBALS['clip_vector_on_upload'] = false;
        $GLOBALS['faces_detect_on_upload'] = false;
        $GLOBALS['faces_tag_on_upload'] = false;

        // ------------------------------------------------------------------
        // 1. Disposable fixtures.
        // ------------------------------------------------------------------
        $workspaceId = hmcc_review_test_create_collection('HMCC Finalizer Workspace ' . $token, 1);
        $fixtures['collections'][] = $workspaceId;

        $actionField = hmcc_review_test_create_action_field($token);
        $fixtures['action_field'] = $actionField;
        test_assert($actionField > 0, 'test action field should be created');
        hmcc_review_test_set_config(array(
            'hmcc_person_field' => 29,
            'hmcc_action_field' => $actionField,
            'hmcc_library_workspace_id' => 0,
            'hmcc_library_collection_id' => 0,
            'hmcc_staging_collection_id' => 0,
            'hmcc_quarantine_collection_id' => 0,
        ));

        $leadGroup = hmcc_review_test_create_group('HMCC F Lead ' . $token, 'hmcc_manage_events,hmcc_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC F Reviewer ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC F Viewer ' . $token, 's');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup, $viewerGroup);

        $leadUser = hmcc_review_test_create_user('hmcc_f_lead_' . strtolower($token), $leadGroup, 'HMCC Finalizer Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_f_rev_' . strtolower($token), $reviewerGroup, 'HMCC Finalizer Reviewer');
        $viewerUser = hmcc_review_test_create_user('hmcc_f_view_' . strtolower($token), $viewerGroup, 'HMCC Finalizer Viewer');
        $fixtures['users'] = array($leadUser, $reviewerUser, $viewerUser);

        setup_user(get_user(1));
        $structure = \Hmcc\Review\Setup::ensureStructure($workspaceId);
        $libraryId = (int) ($structure['library_id'] ?? 0);
        $reviewId = (int) ($structure['review_id'] ?? 0);
        $quarantineId = (int) ($structure['quarantine_id'] ?? 0);
        $fixtures['collections'][] = $libraryId;
        $fixtures['collections'][] = $reviewId;
        $fixtures['collections'][] = $quarantineId;
        test_assert($libraryId > 0 && $reviewId > 0 && $quarantineId > 0, 'setup should create library/review/quarantine');

        $jpegPath = hmcc_review_test_tiny_jpeg('hmcc_finalizer_' . strtolower($token) . '.jpg');
        $tempFiles[] = $jpegPath;
        $jpegSize = (int) filesize($jpegPath);

        $upload = static function (int $batchId, string $filename) use ($jpegPath, $jpegSize, $reviewerUser, &$fixtures): array {
            setup_user(get_user($reviewerUser));
            $item = \Hmcc\Review\Uploader::acceptFile($batchId, $reviewerUser, $jpegPath, $filename, $jpegSize);
            $fixtures['resources'][] = (int) ($item['resource_id'] ?? 0);
            $fixtures['items'][] = (int) ($item['id'] ?? 0);
            return $item;
        };
        $seedItem = static function (int $itemId, ?string $capturedAt, string $analysisState = 'ready'): void {
            ps_query(
                'UPDATE hmcc_item
                    SET captured_at = ?, captured_at_raw = ?, time_source = ?,
                        analysis_state = ?, analysis_error = NULL, flags_json = NULL, updated_at = NOW()
                  WHERE id = ?',
                array(
                    's', $capturedAt,
                    's', $capturedAt === null ? null : '2031:10:04 09:00:00',
                    's', $capturedAt === null ? null : 'exif',
                    's', $analysisState,
                    'i', $itemId,
                )
            );
        };
        $decide = static function (int $resourceId, string $decision, int $actor) : array {
            $updatedAt = (string) ps_value(
                'SELECT updated_at AS `value` FROM hmcc_item WHERE resource_id = ?',
                array('i', $resourceId),
                ''
            );
            return \Hmcc\Review\ReviewService::decide(
                $resourceId,
                $decision,
                $actor,
                null,
                null,
                array('expected_updated_at' => $updatedAt)
            );
        };
        $createFinalizedEvent = static function (string $eventName, string $eventDate, bool $withReject) use (
            $leadUser,
            $reviewerUser,
            $upload,
            $seedItem,
            $decide,
            &$fixtures
        ): array {
            setup_user(get_user($leadUser));
            $ev = \Hmcc\Review\Events::create($leadUser, $eventDate, $eventName);
            $eventId = (int) ($ev['id'] ?? 0);
            $fixtures['events'][] = $eventId;
            setup_user(get_user($reviewerUser));
            $batch = \Hmcc\Review\Events::createBatch($eventId, 'Card One', $reviewerUser, 0);
            $batchId = (int) ($batch['id'] ?? 0);
            $keep = $upload($batchId, 'KEEP.jpg');
            $keepItemId = (int) $keep['id'];
            $keepRes = (int) $keep['resource_id'];
            $seedItem($keepItemId, $eventDate . ' 09:00:00');
            $reject = null;
            if ($withReject) {
                $reject = $upload($batchId, 'REJECT.jpg');
                $seedItem((int) $reject['id'], $eventDate . ' 09:01:00');
            }
            setup_user(get_user($leadUser));
            \Hmcc\Review\Events::closeCards($eventId, $leadUser);
            \Hmcc\Review\Uploader::closeBatch($batchId, $leadUser);
            setup_user(get_user($reviewerUser));
            $decide($keepRes, 'keep', $reviewerUser);
            if ($withReject) {
                $decide((int) $reject['resource_id'], 'reject', $reviewerUser);
            }
            \Hmcc\Review\ReviewService::completeBatch($batchId, $reviewerUser);
            setup_user(get_user($leadUser));
            $fin = \Hmcc\Review\Finalizer::finalize($eventId, $leadUser);
            $finalId = (int) ($fin['final_collection_id'] ?? 0);
            if ($finalId > 0) {
                $fixtures['collections'][] = $finalId;
            }
            return array(
                'event_id' => $eventId,
                'batch_id' => $batchId,
                'keep_item_id' => $keepItemId,
                'keep_resource_id' => $keepRes,
                'reject_item_id' => $withReject ? (int) $reject['id'] : 0,
                'reject_resource_id' => $withReject ? (int) $reject['resource_id'] : 0,
                'final_collection_id' => $finalId,
                'summary' => $fin,
            );
        };

        // Main event: 2 batches, 4 items (3 keep incl. same-second tie-break, 1 reject).
        setup_user(get_user($leadUser));
        $mainEvent = \Hmcc\Review\Events::create($leadUser, '2031-10-04', 'Sunday Celebration ' . $token);
        $mainEventId = (int) ($mainEvent['id'] ?? 0);
        $fixtures['events'][] = $mainEventId;
        $mainSlug = (string) ($mainEvent['event_slug'] ?? '');
        $finalName = '20311004_Sunday Celebration ' . $token;
        test_assert($mainEventId > 0 && $mainSlug !== '', 'main event should be created');

        setup_user(get_user($reviewerUser));
        $batchA = \Hmcc\Review\Events::createBatch($mainEventId, 'Camera A', $reviewerUser, 0);
        $batchB = \Hmcc\Review\Events::createBatch($mainEventId, 'Camera B', $reviewerUser, 0);
        $batchAId = (int) ($batchA['id'] ?? 0);
        $batchBId = (int) ($batchB['id'] ?? 0);
        test_assert($batchAId > 0 && $batchBId > 0, 'main batches should be created');

        $a1 = $upload($batchAId, 'IMG_0002.JPG'); // Camera A, 09:00:00 keep -> seq 2
        $a2 = $upload($batchAId, 'IMG_0001.JPG'); // Camera A, 09:00:00 keep -> seq 1
        $a3 = $upload($batchAId, 'IMG_0004.jpg'); // Camera A, 09:01:00 reject
        $b1 = $upload($batchBId, 'IMG_0003.jpg'); // Camera B, 09:00:00 keep -> seq 3
        $a1Id = (int) $a1['id']; $a1Res = (int) $a1['resource_id'];
        $a2Id = (int) $a2['id']; $a2Res = (int) $a2['resource_id'];
        $a3Id = (int) $a3['id']; $a3Res = (int) $a3['resource_id'];
        $b1Id = (int) $b1['id']; $b1Res = (int) $b1['resource_id'];
        $seedItem($a1Id, '2031-10-04 09:00:00');
        $seedItem($a2Id, '2031-10-04 09:00:00');
        $seedItem($a3Id, '2031-10-04 09:01:00');
        $seedItem($b1Id, '2031-10-04 09:00:00');

        // Latest duplicate run groups rejected A3 with kept A1 so quarantine
        // visibility filtering can be verified for items and peer summaries.
        ps_query(
            'INSERT INTO hmcc_duplicate_run (event_id, run_key, created_at) VALUES (?, ?, NOW())',
            array('i', $mainEventId, 's', 'quarantine-leak-' . $token)
        );
        $leakRunId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_group (event_id, run_id, created_at) VALUES (?, ?, NOW())',
            array('i', $mainEventId, 'i', $leakRunId)
        );
        $leakGroupId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) VALUES (?, ?, 0.95)',
            array('i', $leakGroupId, 'i', $a3Id)
        );
        ps_query(
            'INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) VALUES (?, ?, 0.94)',
            array('i', $leakGroupId, 'i', $a1Id)
        );

        // Initial resource owner is the reviewer; finalizer must transfer to owner 1.
        $ownerBefore = (int) ps_value('SELECT created_by AS `value` FROM resource WHERE ref = ?', array('i', $a2Res), 0);
        test_assert($ownerBefore === $reviewerUser, 'staging resource should initially be owned by uploader, got ' . $ownerBefore);

        // ------------------------------------------------------------------
        // 2. Permission + precondition blockers.
        // ------------------------------------------------------------------
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $viewerUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $viewerUser);
            },
            'viewer cannot finalize',
            403,
            'forbidden'
        );

        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'finalize before cards closed',
            409,
            'cards_not_closed'
        );

        \Hmcc\Review\Events::closeCards($mainEventId, $leadUser);
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'finalize while batches uploading',
            409,
            'batches_not_reviewed'
        );
        \Hmcc\Review\Uploader::closeBatch($batchAId, $leadUser);
        \Hmcc\Review\Uploader::closeBatch($batchBId, $leadUser);
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'finalize while batches analyzing',
            409,
            'batches_not_reviewed'
        );

        // Resolve all items and complete both batches as the reviewer.
        setup_user(get_user($reviewerUser));
        $decide($a1Res, 'keep', $reviewerUser);
        $decide($a2Res, 'keep', $reviewerUser);
        $decide($a3Res, 'reject', $reviewerUser);
        $decide($b1Res, 'keep', $reviewerUser);
        \Hmcc\Review\ReviewService::completeBatch($batchAId, $reviewerUser);
        \Hmcc\Review\ReviewService::completeBatch($batchBId, $reviewerUser);

        // Staging/rejected items not yet finalized (quarantined_at NULL) stay
        // visible to the assigned reviewer while the event is still open.
        $stagingList = \Hmcc\Review\ReviewService::listItems($mainEventId, $batchAId, array(), $reviewerUser);
        $stagingIds = array_map(static fn($row) => (int) $row['id'], $stagingList['items'] ?? array());
        $stagingA3 = null;
        foreach (($stagingList['items'] ?? array()) as $row) {
            if ((int) $row['id'] === $a3Id) {
                $stagingA3 = $row;
            }
        }
        test_assert(
            count($stagingIds) === 3
                && in_array($a3Id, $stagingIds, true)
                && (int) ($stagingList['counts']['reject'] ?? -1) === 1
                && is_array($stagingA3)
                && ($stagingA3['review_state'] ?? '') === 'reject'
                && ($stagingA3['quarantined_at'] ?? null) === null,
            'assigned reviewer should still see staging rejected item before finalization'
        );

        setup_user(get_user($leadUser));
        // Pending/deferred item blocker (simulate an item changed outside the reviewed lock).
        ps_query("UPDATE hmcc_item SET review_state = 'pending' WHERE id = ?", array('i', $a1Id));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'finalize with pending item',
            409,
            'unresolved_items'
        );
        ps_query("UPDATE hmcc_item SET review_state = 'keep', deferred = 1 WHERE id = ?", array('i', $a1Id));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'finalize with deferred item',
            409,
            'unresolved_items'
        );
        ps_query('UPDATE hmcc_item SET deferred = 0 WHERE id = ?', array('i', $a1Id));

        // Analysis not ready blocker for kept item.
        ps_query("UPDATE hmcc_item SET analysis_state = 'pending' WHERE id = ?", array('i', $a1Id));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'finalize with analysis not ready',
            409,
            'analysis_not_ready'
        );
        ps_query("UPDATE hmcc_item SET analysis_state = 'ready' WHERE id = ?", array('i', $a1Id));

        // Missing capture timestamp blocker for kept item.
        ps_query('UPDATE hmcc_item SET captured_at = NULL WHERE id = ?', array('i', $a1Id));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'finalize with missing captured_at',
            409,
            'missing_captured_at'
        );
        $seedItem($a1Id, '2031-10-04 09:00:00');

        // Existing final collection collision must refuse, never merge.
        $collisionId = hmcc_review_test_create_collection($finalName, 1, $libraryId);
        $fixtures['collections'][] = $collisionId;
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'final collection collision',
            409,
            'collection_collision'
        );
        hmcc_review_test_delete_collections(array($collisionId));
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM collection WHERE ref = ?', array('i', $collisionId), 0) === 0,
            'collision fixture collection should be removed'
        );

        // No kept items blocker on a separate event.
        setup_user(get_user($leadUser));
        $nkEvent = \Hmcc\Review\Events::create($leadUser, '2031-10-05', 'No Keep Event ' . $token);
        $nkEventId = (int) ($nkEvent['id'] ?? 0);
        $fixtures['events'][] = $nkEventId;
        setup_user(get_user($reviewerUser));
        $nkBatch = \Hmcc\Review\Events::createBatch($nkEventId, 'Card NK', $reviewerUser, 0);
        $nkBatchId = (int) ($nkBatch['id'] ?? 0);
        $nkItem = $upload($nkBatchId, 'NK_0001.jpg');
        $nkItemId = (int) $nkItem['id'];
        $nkRes = (int) $nkItem['resource_id'];
        $seedItem($nkItemId, '2031-10-05 10:00:00');
        setup_user(get_user($leadUser));
        \Hmcc\Review\Events::closeCards($nkEventId, $leadUser);
        \Hmcc\Review\Uploader::closeBatch($nkBatchId, $leadUser);
        setup_user(get_user($reviewerUser));
        $decide($nkRes, 'reject', $reviewerUser);
        \Hmcc\Review\ReviewService::completeBatch($nkBatchId, $reviewerUser);
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($nkEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($nkEventId, $leadUser);
            },
            'finalize with no kept items',
            409,
            'no_kept_items'
        );

        // Missing kept resource blocker on another event.
        $mrEvent = \Hmcc\Review\Events::create($leadUser, '2031-10-06', 'Missing Resource Event ' . $token);
        $mrEventId = (int) ($mrEvent['id'] ?? 0);
        $fixtures['events'][] = $mrEventId;
        setup_user(get_user($reviewerUser));
        $mrBatch = \Hmcc\Review\Events::createBatch($mrEventId, 'Card MR', $reviewerUser, 0);
        $mrBatchId = (int) ($mrBatch['id'] ?? 0);
        $mrItem = $upload($mrBatchId, 'MR_0001.jpg');
        $mrItemId = (int) $mrItem['id'];
        $mrRes = (int) $mrItem['resource_id'];
        $seedItem($mrItemId, '2031-10-06 10:00:00');
        setup_user(get_user($leadUser));
        \Hmcc\Review\Events::closeCards($mrEventId, $leadUser);
        \Hmcc\Review\Uploader::closeBatch($mrBatchId, $leadUser);
        setup_user(get_user($reviewerUser));
        $decide($mrRes, 'keep', $reviewerUser);
        \Hmcc\Review\ReviewService::completeBatch($mrBatchId, $reviewerUser);
        setup_user(get_user(1));
        $savedDeletion = $GLOBALS['resource_deletion_state'] ?? null;
        $GLOBALS['resource_deletion_state'] = null;
        try {
            \delete_resource($mrRes);
        } finally {
            $GLOBALS['resource_deletion_state'] = $savedDeletion;
        }
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($mrEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mrEventId, $leadUser);
            },
            'finalize with missing kept resource',
            409,
            'resource_missing'
        );

        // ------------------------------------------------------------------
        // 3. API permissions + successful finalization.
        // ------------------------------------------------------------------
        setup_user(get_user($viewerUser));
        $viewerCsrf = \Hmcc\Auth::csrfToken();
        $viewerApiFinalize = \Hmcc\Api::handle('review.events.finalize', array(
            'csrf_token' => $viewerCsrf,
            'event_id' => $mainEventId,
        ));
        test_assert(
            ($viewerApiFinalize['ok'] ?? null) === false
                && ($viewerApiFinalize['status'] ?? null) === 403
                && ($viewerApiFinalize['error']['code'] ?? '') === 'forbidden',
            'viewer API finalize should be 403 forbidden, got ' . var_export($viewerApiFinalize, true)
        );

        setup_user(get_user($leadUser));
        $leadCsrf = \Hmcc\Auth::csrfToken();
        $noCsrfFinalize = \Hmcc\Api::handle('review.events.finalize', array('event_id' => $mainEventId));
        test_assert(
            ($noCsrfFinalize['ok'] ?? null) === false
                && ($noCsrfFinalize['status'] ?? null) === 403
                && ($noCsrfFinalize['error']['code'] ?? '') === 'forbidden',
            'finalize without CSRF should be 403, got ' . var_export($noCsrfFinalize, true)
        );

        $beforeFinalize = time();
        $apiFinalize = \Hmcc\Api::handle('review.events.finalize', array(
            'csrf_token' => $leadCsrf,
            'event_id' => $mainEventId,
        ));
        $afterFinalize = time();
        test_assert(
            ($apiFinalize['ok'] ?? null) === true,
            'lead API finalize should succeed, got ' . var_export($apiFinalize, true)
        );
        $summary = is_array($apiFinalize['data'] ?? null) ? $apiFinalize['data'] : array();
        $finalId = (int) ($summary['final_collection_id'] ?? 0);
        if ($finalId > 0) {
            $fixtures['collections'][] = $finalId;
        }
        test_assert(
            (int) ($summary['kept_count'] ?? -1) === 3
                && (int) ($summary['rejected_count'] ?? -1) === 1
                && $finalId > 0
                && ($summary['status'] ?? '') === 'finalized'
                && ($summary['event']['status'] ?? '') === 'finalized',
            'finalize summary mismatch: ' . var_export($summary, true)
        );

        $finalCollection = is_array(get_collection($finalId, true)) ? get_collection($finalId, true) : array();
        test_assert(
            ($finalCollection['name'] ?? '') === $finalName
                && (int) ($finalCollection['parent'] ?? 0) === $libraryId
                && (int) ($finalCollection['type'] ?? -1) === COLLECTION_TYPE_STANDARD,
            'final collection should be standard child of Library with exact name, got ' . var_export($finalCollection, true)
        );

        $evRow = ps_query('SELECT * FROM hmcc_event WHERE id = ?', array('i', $mainEventId))[0] ?? array();
        test_assert(
            ($evRow['status'] ?? '') === 'finalized'
                && (int) ($evRow['finalized_by'] ?? 0) === $leadUser
                && ($evRow['finalized_at'] ?? null) !== null
                && (int) ($evRow['final_collection_id'] ?? 0) === $finalId
                && ($evRow['quarantine_deadline'] ?? null) !== null
                && (int) ($evRow['reopen_count'] ?? -1) === 0,
            'event row should be finalized with collection/finalizer/deadline fields, got ' . var_export($evRow, true)
        );

        // Expected deterministic names (same-second A2 before A1, then B1).
        $expectedA2 = '20311004_' . $mainSlug . '_1.jpg';
        $expectedA1 = '20311004_' . $mainSlug . '_2.jpg';
        $expectedB1 = '20311004_' . $mainSlug . '_3.jpg';
        $itemRows = array();
        foreach (ps_query('SELECT * FROM hmcc_item WHERE event_id = ?', array('i', $mainEventId)) as $row) {
            $itemRows[(int) $row['id']] = $row;
        }
        test_assert(
            (int) ($itemRows[$a2Id]['final_sequence'] ?? 0) === 1
                && ($itemRows[$a2Id]['final_filename'] ?? '') === $expectedA2
                && (int) ($itemRows[$a1Id]['final_sequence'] ?? 0) === 2
                && ($itemRows[$a1Id]['final_filename'] ?? '') === $expectedA1
                && (int) ($itemRows[$b1Id]['final_sequence'] ?? 0) === 3
                && ($itemRows[$b1Id]['final_filename'] ?? '') === $expectedB1
                && $itemRows[$a3Id]['final_sequence'] === null
                && $itemRows[$a3Id]['final_filename'] === null,
            'final sequences/filenames mismatch: ' . var_export($itemRows, true)
        );

        // Collection moves.
        $collectionsOf = static function (int $resourceId): array {
            $rows = ps_query('SELECT collection FROM collection_resource WHERE resource = ?', array('i', $resourceId));
            return array_map('intval', array_column($rows, 'collection'));
        };
        foreach (array($a1Res, $a2Res, $b1Res) as $keptRes) {
            $cols = $collectionsOf($keptRes);
            test_assert(
                in_array($finalId, $cols, true) && !in_array($reviewId, $cols, true) && !in_array($quarantineId, $cols, true),
                'kept resource ' . $keptRes . ' should move to final collection only, got ' . json_encode($cols)
            );
        }
        $rejectedCols = $collectionsOf($a3Res);
        test_assert(
            in_array($quarantineId, $rejectedCols, true)
                && !in_array($reviewId, $rejectedCols, true)
                && !in_array($finalId, $rejectedCols, true),
            'rejected resource should move to quarantine only, got ' . json_encode($rejectedCols)
        );
        test_assert(
            is_array(get_resource_data($a3Res)) && ($itemRows[$a3Id]['review_state'] ?? '') === 'reject',
            'rejected resource should still exist in quarantine'
        );

        // Title/filename fields + owner transfer for kept items.
        foreach (array(
            array($a1Res, '20311004_' . $mainSlug . '_2', $expectedA1),
            array($a2Res, '20311004_' . $mainSlug . '_1', $expectedA2),
            array($b1Res, '20311004_' . $mainSlug . '_3', $expectedB1),
        ) as $keptInfo) {
            $title = hmcc_finalizer_field_value($keptInfo[0], 8);
            $filenameField = hmcc_finalizer_field_value($keptInfo[0], 51);
            $owner = (int) ps_value('SELECT created_by AS `value` FROM resource WHERE ref = ?', array('i', $keptInfo[0]), 0);
            test_assert(
                $title === $keptInfo[1] && $filenameField === $keptInfo[2] && $owner === 1,
                'kept resource ' . $keptInfo[0] . ' fields/owner mismatch: title='
                    . var_export($title, true) . ' filename=' . var_export($filenameField, true) . ' owner=' . $owner
            );
        }

        // Rejected quarantine timestamps: now + 30 days.
        $rejectedRow = ps_query('SELECT * FROM hmcc_item WHERE id = ?', array('i', $a3Id))[0] ?? array();
        $quarantinedAt = $rejectedRow['quarantined_at'] ?? null;
        $purgeAfter = $rejectedRow['purge_after'] ?? null;
        test_assert(
            is_string($quarantinedAt) && $quarantinedAt !== '' && is_string($purgeAfter) && $purgeAfter !== '',
            'rejected item should have quarantined_at/purge_after, got ' . var_export($rejectedRow, true)
        );
        $qTs = strtotime((string) $quarantinedAt);
        $pTs = strtotime((string) $purgeAfter);
        test_assert(
            $qTs >= $beforeFinalize - 2 && $qTs <= $afterFinalize + 5
                && ($pTs - $qTs) === 30 * 86400,
            'rejected purge_after should be planted_at + 30 days, got ' . var_export(array($quarantinedAt, $purgeAfter), true)
        );
        test_assert(
            ($evRow['quarantine_deadline'] ?? null) === (string) $purgeAfter
                && ($summary['quarantine_deadline'] ?? null) === (string) $purgeAfter,
            'event quarantine_deadline should equal earliest rejected purge_after, got event='
                . var_export($evRow['quarantine_deadline'] ?? null, true)
                . ' summary=' . var_export($summary['quarantine_deadline'] ?? null, true)
                . ' item=' . var_export($purgeAfter, true)
        );
        $mainEventView = \Hmcc\Review\Events::get($mainEventId);
        $expectedDeadlineTs = (int) ps_value(
            'SELECT UNIX_TIMESTAMP(?) AS value',
            array('s', (string) $purgeAfter),
            0
        );
        $expectedEarliestTs = (int) ps_value(
            'SELECT UNIX_TIMESTAMP(?) AS value',
            array('s', (string) $purgeAfter),
            0
        );
        test_assert(
            array_key_exists('quarantine_deadline', $mainEventView)
                && ($mainEventView['quarantine_deadline'] ?? null) === (string) $purgeAfter
                && ($mainEventView['earliest_purge_after'] ?? null) === (string) $purgeAfter
                && array_key_exists('quarantine_deadline_ts', $mainEventView)
                && array_key_exists('earliest_purge_after_ts', $mainEventView)
                && (int) ($mainEventView['quarantine_deadline_ts'] ?? -1) === $expectedDeadlineTs
                && (int) ($mainEventView['earliest_purge_after_ts'] ?? -1) === $expectedEarliestTs,
            'Events::get should expose quarantine_deadline/earliest_purge_after and epoch fields, got '
                . var_export($mainEventView, true)
        );
        $listedMainEvent = null;
        foreach (\Hmcc\Review\Events::list() as $listedEvent) {
            if ((int) ($listedEvent['id'] ?? 0) === $mainEventId) {
                $listedMainEvent = $listedEvent;
            }
        }
        test_assert(
            is_array($listedMainEvent)
                && ($listedMainEvent['quarantine_deadline'] ?? null) === (string) $purgeAfter
                && (int) ($listedMainEvent['quarantine_deadline_ts'] ?? -1) === $expectedDeadlineTs
                && (int) ($listedMainEvent['earliest_purge_after_ts'] ?? -1) === $expectedEarliestTs,
            'Events::list should expose epoch deadline fields matching DB values, got '
                . var_export($listedMainEvent, true)
        );

        // Quarantined rejected items are never visible to normal reviewers
        // after finalization; leads still see/manage them.
        setup_user(get_user($reviewerUser));
        $reviewerFinalList = \Hmcc\Review\ReviewService::listItems($mainEventId, $batchAId, array(), $reviewerUser);
        $reviewerFinalIds = array_map(static fn($row) => (int) $row['id'], $reviewerFinalList['items'] ?? array());
        $reviewerA1 = null;
        foreach (($reviewerFinalList['items'] ?? array()) as $row) {
            if ((int) $row['id'] === $a1Id) {
                $reviewerA1 = $row;
            }
        }
        test_assert(
            count($reviewerFinalIds) === 2
                && in_array($a1Id, $reviewerFinalIds, true)
                && in_array($a2Id, $reviewerFinalIds, true)
                && !in_array($a3Id, $reviewerFinalIds, true)
                && (int) ($reviewerFinalList['counts']['total'] ?? -1) === 2
                && (int) ($reviewerFinalList['counts']['reject'] ?? -1) === 0
                && (int) ($reviewerFinalList['counts']['duplicate_items'] ?? -1) === 1
                && is_array($reviewerA1)
                && ($reviewerA1['duplicate_peers'] ?? null) === array()
                && (int) ($reviewerA1['duplicate_group_size'] ?? -1) === 1,
            'normal reviewer list must exclude quarantined item and its peer summary, got '
                . var_export($reviewerFinalList, true)
        );
        $reviewerEventFinal = \Hmcc\Review\ReviewService::listItems($mainEventId, null, array(), $reviewerUser);
        $reviewerEventFinalIds = array_map(
            static fn($row) => (int) $row['id'],
            $reviewerEventFinal['items'] ?? array()
        );
        test_assert(
            !in_array($a3Id, $reviewerEventFinalIds, true)
                && (int) ($reviewerEventFinal['counts']['total'] ?? -1) === 3
                && (int) ($reviewerEventFinal['counts']['reject'] ?? -1) === 0,
            'normal reviewer event list must exclude quarantine item from counts/items'
        );
        setup_user(get_user($leadUser));
        $leadFinalBatch = \Hmcc\Review\ReviewService::listItems($mainEventId, $batchAId, array(), $leadUser);
        $leadFinalA3 = null;
        $leadFinalA1 = null;
        foreach (($leadFinalBatch['items'] ?? array()) as $row) {
            if ((int) $row['id'] === $a3Id) {
                $leadFinalA3 = $row;
            }
            if ((int) $row['id'] === $a1Id) {
                $leadFinalA1 = $row;
            }
        }
        test_assert(
            count($leadFinalBatch['items'] ?? array()) === 3
                && is_array($leadFinalA3)
                && ($leadFinalA3['review_state'] ?? '') === 'reject'
                && ($leadFinalA3['quarantined_at'] ?? null) !== null
                && is_array($leadFinalA1)
                && (int) ($leadFinalA1['duplicate_group_size'] ?? -1) === 2
                && count($leadFinalA1['duplicate_peers'] ?? array()) === 1
                && (int) ($leadFinalA1['duplicate_peers'][0]['item_id'] ?? 0) === $a3Id,
            'lead should still list quarantined item and its peer summary, got '
                . var_export(array($leadFinalBatch, $leadFinalA1, $leadFinalA3), true)
        );
        setup_user(get_user($leadUser));

        // Audit event.finalize with before/after filenames + collection info.
        $finAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'event.finalize' AND object_type = 'event' AND object_id = ? ORDER BY id ASC",
            array('i', $mainEventId)
        );
        test_assert(count($finAudit) === 1, 'finalize should write one event.finalize audit row, got ' . count($finAudit));
        if (count($finAudit) === 1) {
            $details = json_decode((string) ($finAudit[0]['details_json'] ?? ''), true);
            $auditKept = is_array($details['kept'] ?? null) ? $details['kept'] : array();
            $auditFilenames = array_map(static fn($entry) => (string) ($entry['final_filename'] ?? ''), $auditKept);
            $hasBefore = false;
            foreach ($auditKept as $entry) {
                if (array_key_exists('before_final_filename', $entry) && array_key_exists('moved_from', $entry)) {
                    $hasBefore = true;
                }
            }
            test_assert(
                is_array($details)
                    && (int) ($details['final_collection_id'] ?? 0) === $finalId
                    && ($details['final_collection_name'] ?? '') === $finalName
                    && in_array($expectedA2, $auditFilenames, true)
                    && in_array($expectedA1, $auditFilenames, true)
                    && in_array($expectedB1, $auditFilenames, true)
                    && $hasBefore
                    && is_array($details['naming'] ?? null)
                    && count($details['rejected'] ?? array()) === 1,
                'event.finalize audit should record collection, naming, before/after and keeps/rejects, got ' . var_export($details, true)
            );
        }

        // Enrichment jobs enqueued deduped for each kept resource, never rejected.
        foreach (array(
            array($a1Id, $a1Res),
            array($a2Id, $a2Res),
            array($b1Id, $b1Res),
        ) as $keptPair) {
            foreach (array('detect_faces_item', 'suggest_actions') as $jobType) {
                $jobs = ps_query(
                    'SELECT * FROM hmcc_job WHERE type = ? AND dedupe_key = ?',
                    array('s', $jobType, 's', $jobType . ':' . $keptPair[1])
                );
                test_assert(
                    count($jobs) === 1,
                    "expected one $jobType job for kept resource {$keptPair[1]}, got " . count($jobs)
                );
                if (count($jobs) === 1) {
                    $job = $jobs[0];
                    $payload = json_decode((string) ($job['payload_json'] ?? ''), true);
                    test_assert(
                        ($job['status'] ?? '') === 'queued'
                            && (int) ($job['attempts'] ?? -1) === 0
                            && (int) ($job['max_attempts'] ?? 0) === 3
                            && ($job['available_at'] ?? null) !== null
                            && is_array($payload)
                            && (int) ($payload['resource_id'] ?? 0) === $keptPair[1]
                            && (int) ($payload['item_id'] ?? 0) === $keptPair[0]
                            && (int) ($payload['event_id'] ?? 0) === $mainEventId,
                        "enrichment job $jobType shape mismatch: " . var_export($job, true)
                    );
                }
            }
        }
        $rejectedJobs = (int) ps_value(
            'SELECT COUNT(*) AS `value` FROM hmcc_job WHERE dedupe_key IN (?, ?)',
            array('s', 'detect_faces_item:' . $a3Res, 's', 'suggest_actions:' . $a3Res),
            0
        );
        test_assert($rejectedJobs === 0, 'rejected resource must not get enrichment jobs');

        $jobsAtFinalize = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0);

        // Rerun on finalized event refuses and changes nothing.
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
            },
            'rerun finalize on finalized event',
            409,
            'invalid_state'
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $jobsAtFinalize,
            'refused rerun should not enqueue more jobs'
        );

        // ------------------------------------------------------------------
        // 4. Reopen rules, lead-only ReviewService changes, re-finalization.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $reviewerUser): void {
                \Hmcc\Review\Finalizer::reopen($mainEventId, $reviewerUser);
            },
            'reviewer cannot reopen',
            403,
            'forbidden'
        );
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $viewerUser): void {
                \Hmcc\Review\Finalizer::reopen($mainEventId, $viewerUser);
            },
            'viewer cannot reopen',
            403,
            'forbidden'
        );

        setup_user(get_user($leadUser));
        $noCsrfReopen = \Hmcc\Api::handle('review.events.reopen', array('event_id' => $mainEventId));
        test_assert(
            ($noCsrfReopen['ok'] ?? null) === false && ($noCsrfReopen['status'] ?? null) === 403,
            'reopen without CSRF should be 403, got ' . var_export($noCsrfReopen, true)
        );
        $apiReopen = \Hmcc\Api::handle('review.events.reopen', array(
            'csrf_token' => $leadCsrf,
            'event_id' => $mainEventId,
        ));
        test_assert(
            ($apiReopen['ok'] ?? null) === true
                && ($apiReopen['data']['status'] ?? '') === 'reopened'
                && (int) ($apiReopen['data']['reopen_count'] ?? 0) === 1,
            'lead API reopen should succeed, got ' . var_export($apiReopen, true)
        );
        $reopenedEv = ps_query('SELECT * FROM hmcc_event WHERE id = ?', array('i', $mainEventId))[0] ?? array();
        test_assert(
            ($reopenedEv['status'] ?? '') === 'reopened'
                && (int) ($reopenedEv['reopen_count'] ?? 0) === 1
                && (int) ($reopenedEv['final_collection_id'] ?? 0) === $finalId,
            'event should be reopened with counter increment, got ' . var_export($reopenedEv, true)
        );
        test_assert(
            count(ps_query(
                "SELECT id FROM hmcc_audit WHERE action = 'event.reopen' AND object_type = 'event' AND object_id = ?",
                array('i', $mainEventId)
            )) === 1,
            'reopen should write one event.reopen audit row'
        );
        // Resources stay as-is during reopen.
        test_assert(
            in_array($finalId, $collectionsOf($a1Res), true)
                && in_array($quarantineId, $collectionsOf($a3Res), true)
                && hmcc_finalizer_field_value($a2Res, 51) === $expectedA2,
            'reopen must leave resources in collections until re-finalize'
        );
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::reopen($mainEventId, $leadUser);
            },
            'reopen already reopened event',
            409,
            'invalid_state'
        );

        // Reviewer still locked out of decisions while reopened; lead allowed.
        setup_user(get_user($reviewerUser));
        $revList = \Hmcc\Review\ReviewService::listItems($mainEventId, null, array(), $reviewerUser);
        $anyRevDecide = false;
        foreach (($revList['items'] ?? array()) as $item) {
            if (!empty($item['can_decide'])) {
                $anyRevDecide = true;
            }
        }
        test_assert($anyRevDecide === false, 'reviewer must not have can_decide while event reopened');
        $revReopenedIds = array_map(static fn($row) => (int) $row['id'], $revList['items'] ?? array());
        test_assert(
            !in_array($a3Id, $revReopenedIds, true)
                && count($revReopenedIds) === 3
                && (int) ($revList['counts']['reject'] ?? -1) === 0,
            'reviewer list must keep quarantined rejected item hidden after reopen'
        );
        hmcc_review_test_expect_error(
            static function () use ($a3Res, $reviewerUser, $decide): void {
                $decide($a3Res, 'keep', $reviewerUser);
            },
            'reviewer decide while reopened',
            409,
            'invalid_state'
        );

        setup_user(get_user($leadUser));
        $leadList = \Hmcc\Review\ReviewService::listItems($mainEventId, null, array(), $leadUser);
        $anyLeadDecide = false;
        foreach (($leadList['items'] ?? array()) as $item) {
            if (!empty($item['can_decide'])) {
                $anyLeadDecide = true;
            }
        }
        test_assert($anyLeadDecide === true, 'lead must have can_decide while event reopened');
        $leadReopenedA3 = null;
        foreach (($leadList['items'] ?? array()) as $row) {
            if ((int) $row['id'] === $a3Id) {
                $leadReopenedA3 = $row;
            }
        }
        test_assert(
            is_array($leadReopenedA3)
                && ($leadReopenedA3['review_state'] ?? '') === 'reject'
                && ($leadReopenedA3['quarantined_at'] ?? null) !== null
                && count($leadList['items'] ?? array()) === 4,
            'lead list should include quarantined rejected item after reopen'
        );

        // Restore rejected A3 -> keep, and reject previously kept A1.
        $decide($a3Res, 'keep', $leadUser);
        $decide($a1Res, 'reject', $leadUser);
        // Lead defer/undefer is also allowed while reopened.
        $deferredB1 = \Hmcc\Review\ReviewService::defer(
            $b1Res,
            true,
            $leadUser,
            array('expected_updated_at' => (string) ps_value('SELECT updated_at AS `value` FROM hmcc_item WHERE resource_id = ?', array('i', $b1Res), ''))
        );
        test_assert((int) ($deferredB1['deferred'] ?? 0) === 1, 'lead defer should work while reopened');
        $undeferredB1 = \Hmcc\Review\ReviewService::defer(
            $b1Res,
            false,
            $leadUser,
            array('expected_updated_at' => (string) ($deferredB1['updated_at'] ?? ''))
        );
        test_assert((int) ($undeferredB1['deferred'] ?? -1) === 0, 'lead undefer should work while reopened');

        // Re-finalize enqueue upserts: running jobs keep running/attempts/locks
        // and flag rerun_requested=1; terminal jobs requeue with flag reset 0.
        $runningFaceJobId = (int) ps_value(
            'SELECT id AS `value` FROM hmcc_job WHERE dedupe_key = ?',
            array('s', 'detect_faces_item:' . $a2Res),
            0
        );
        $terminalActionJobId = (int) ps_value(
            'SELECT id AS `value` FROM hmcc_job WHERE dedupe_key = ?',
            array('s', 'suggest_actions:' . $a2Res),
            0
        );
        test_assert(
            $runningFaceJobId > 0 && $terminalActionJobId > 0,
            'existing enrichment jobs should exist before re-finalize upsert check'
        );
        ps_query(
            "UPDATE hmcc_job
                SET status = 'running', attempts = 1, locked_at = NOW(), locked_by = 'worker-rerun',
                    rerun_requested = 0, payload_json = '{\"stale\":true}'
              WHERE id = ?",
            array('i', $runningFaceJobId)
        );
        ps_query(
            "UPDATE hmcc_job
                SET status = 'succeeded', attempts = 2, finished_at = NOW(), rerun_requested = 1,
                    payload_json = '{\"stale\":true}'
              WHERE id = ?",
            array('i', $terminalActionJobId)
        );

        $a3QuarantineBefore = ps_query(
            'SELECT quarantined_at, purge_after FROM hmcc_item WHERE id = ?',
            array('i', $a3Id)
        )[0] ?? array();

        $refinalize = \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
        test_assert(
            ($refinalize['status'] ?? '') === 'finalized'
                && (int) ($refinalize['final_collection_id'] ?? 0) === $finalId
                && (int) ($refinalize['kept_count'] ?? -1) === 3
                && (int) ($refinalize['rejected_count'] ?? -1) === 1,
            're-finalize summary mismatch: ' . var_export($refinalize, true)
        );
        $runningFaceJobRow = ps_query('SELECT * FROM hmcc_job WHERE id = ?', array('i', $runningFaceJobId))[0] ?? array();
        $terminalActionJobRow = ps_query('SELECT * FROM hmcc_job WHERE id = ?', array('i', $terminalActionJobId))[0] ?? array();
        $runningFacePayload = json_decode((string) ($runningFaceJobRow['payload_json'] ?? ''), true);
        $terminalActionPayload = json_decode((string) ($terminalActionJobRow['payload_json'] ?? ''), true);
        test_assert(
            ($runningFaceJobRow['status'] ?? '') === 'running'
                && (int) ($runningFaceJobRow['attempts'] ?? -1) === 1
                && ($runningFaceJobRow['locked_by'] ?? '') === 'worker-rerun'
                && ($runningFaceJobRow['locked_at'] ?? null) !== null
                && (int) ($runningFaceJobRow['rerun_requested'] ?? -1) === 1
                && is_array($runningFacePayload)
                && (int) ($runningFacePayload['resource_id'] ?? 0) === $a2Res,
            'running job upsert should update payload and set rerun_requested while preserving running state, got '
                . var_export($runningFaceJobRow, true)
        );
        test_assert(
            ($terminalActionJobRow['status'] ?? '') === 'queued'
                && (int) ($terminalActionJobRow['attempts'] ?? -1) === 0
                && ($terminalActionJobRow['finished_at'] ?? null) === null
                && (int) ($terminalActionJobRow['rerun_requested'] ?? -1) === 0
                && is_array($terminalActionPayload)
                && (int) ($terminalActionPayload['resource_id'] ?? 0) === $a2Res,
            'terminal job upsert should requeue and reset rerun_requested=0, got '
                . var_export($terminalActionJobRow, true)
        );
        test_assert(
            (int) ps_value(
                'SELECT COUNT(*) AS `value` FROM collection WHERE parent = ? AND name = ? AND type = ?',
                array('i', $libraryId, 's', $finalName, 'i', COLLECTION_TYPE_STANDARD),
                0
            ) === 1,
            're-finalize must reuse the existing event collection, not create another'
        );

        // Restored A3 now kept at seq 3; B1 shifts 3->2; A1 rejected/quarantined.
        $expectedA3 = '20311004_' . $mainSlug . '_3.jpg';
        $expectedB1New = '20311004_' . $mainSlug . '_2.jpg';
        $rowsAfter = array();
        foreach (ps_query('SELECT * FROM hmcc_item WHERE event_id = ?', array('i', $mainEventId)) as $row) {
            $rowsAfter[(int) $row['id']] = $row;
        }
        test_assert(
            (int) ($rowsAfter[$a2Id]['final_sequence'] ?? 0) === 1
                && ($rowsAfter[$a2Id]['final_filename'] ?? '') === $expectedA2
                && (int) ($rowsAfter[$b1Id]['final_sequence'] ?? 0) === 2
                && ($rowsAfter[$b1Id]['final_filename'] ?? '') === $expectedB1New
                && (int) ($rowsAfter[$a3Id]['final_sequence'] ?? 0) === 3
                && ($rowsAfter[$a3Id]['final_filename'] ?? '') === $expectedA3
                && $rowsAfter[$a3Id]['quarantined_at'] === null
                && $rowsAfter[$a3Id]['purge_after'] === null
                && $rowsAfter[$a1Id]['final_sequence'] === null
                && $rowsAfter[$a1Id]['final_filename'] === null
                && ($rowsAfter[$a1Id]['quarantined_at'] ?? null) !== null
                && ($rowsAfter[$a1Id]['purge_after'] ?? null) !== null,
            're-finalize item reconciliation mismatch: ' . var_export($rowsAfter, true)
        );
        // A3 restored fields/owner; A1 quarantined with fresh deadline.
        test_assert(
            hmcc_finalizer_field_value($a3Res, 8) === '20311004_' . $mainSlug . '_3'
                && hmcc_finalizer_field_value($a3Res, 51) === $expectedA3
                && hmcc_finalizer_field_value($b1Res, 51) === $expectedB1New
                && (int) ps_value('SELECT created_by AS `value` FROM resource WHERE ref = ?', array('i', $a3Res), 0) === 1
                && in_array($finalId, $collectionsOf($a3Res), true)
                && !in_array($quarantineId, $collectionsOf($a3Res), true)
                && in_array($quarantineId, $collectionsOf($a1Res), true)
                && !in_array($finalId, $collectionsOf($a1Res), true),
            're-finalize moves/fields for restored/rejected items mismatch'
        );
        $a1Q = strtotime((string) ($rowsAfter[$a1Id]['quarantined_at'] ?? ''));
        $a1P = strtotime((string) ($rowsAfter[$a1Id]['purge_after'] ?? ''));
        test_assert($a1P - $a1Q === 30 * 86400, 'newly rejected A1 should get +30d purge_after');
        $a1PurgeAfterAfterRefinalize = (string) ($rowsAfter[$a1Id]['purge_after'] ?? '');
        $evDeadlineAfterRefinalize = (string) ps_value(
            'SELECT quarantine_deadline AS `value` FROM hmcc_event WHERE id = ?',
            array('i', $mainEventId),
            ''
        );
        test_assert(
            $evDeadlineAfterRefinalize === $a1PurgeAfterAfterRefinalize
                && ($refinalize['quarantine_deadline'] ?? null) === $a1PurgeAfterAfterRefinalize,
            're-finalize should update quarantine_deadline to the earliest remaining rejected item, got '
                . var_export($evDeadlineAfterRefinalize, true) . ' expected ' . var_export($a1PurgeAfterAfterRefinalize, true)
        );
        test_assert(
            $a3QuarantineBefore['quarantined_at'] !== null,
            'restored A3 fixture should have had previous quarantine timestamps'
        );

        // Second finalize audit includes before/after filename changes.
        $finAudits = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'event.finalize' AND object_type = 'event' AND object_id = ? ORDER BY id ASC",
            array('i', $mainEventId)
        );
        test_assert(count($finAudits) === 2, 're-finalize should append a second event.finalize audit row');
        if (count($finAudits) === 2) {
            $second = json_decode((string) ($finAudits[1]['details_json'] ?? ''), true);
            $byItem = array();
            foreach (($second['kept'] ?? array()) as $entry) {
                $byItem[(int) ($entry['item_id'] ?? 0)] = $entry;
            }
            test_assert(
                ($byItem[$b1Id]['before_final_filename'] ?? '') === $expectedB1
                    && ($byItem[$b1Id]['final_filename'] ?? '') === $expectedB1New
                    && array_key_exists($a3Id, $byItem)
                    && array_key_exists('before_final_filename', $byItem[$a3Id])
                    && $byItem[$a3Id]['before_final_filename'] === null
                    && ($byItem[$a3Id]['final_filename'] ?? '') === $expectedA3,
                're-finalize audit should record before/after filenames, got ' . var_export($second['kept'] ?? null, true)
            );
        }
        // Enrichment jobs dedupe: no duplicates; A3 now has jobs; A2 still one each.
        foreach (array($a2Res, $b1Res, $a3Res) as $keptRes) {
            foreach (array('detect_faces_item', 'suggest_actions') as $jobType) {
                test_assert(
                    (int) ps_value(
                        'SELECT COUNT(*) AS `value` FROM hmcc_job WHERE dedupe_key = ? AND type = ?',
                        array('s', $jobType . ':' . $keptRes, 's', $jobType),
                        0
                    ) === 1,
                    "deduped $jobType job should exist once for kept resource $keptRes after re-finalize"
                );
            }
        }

        // ------------------------------------------------------------------
        // 5. Reopen deadline refusal + purge eligibility.
        // ------------------------------------------------------------------
        ps_query(
            'UPDATE hmcc_item SET purge_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?',
            array('i', $a1Id)
        );
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::reopen($mainEventId, $leadUser);
            },
            'reopen after earliest purge deadline',
            409,
            'reopen_deadline_passed'
        );
        test_assert(
            (string) ps_value('SELECT status AS `value` FROM hmcc_event WHERE id = ?', array('i', $mainEventId), '') === 'finalized',
            'failed reopen must leave event finalized'
        );
        ps_query(
            'UPDATE hmcc_item SET purge_after = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE id = ?',
            array('i', $a1Id)
        );

        // Early purge does nothing and never touches kept/rejected before deadline.
        setup_user(get_user(1));
        $early = \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s'));
        test_assert($early === 0, 'early purge should delete 0 items, got ' . $early);
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $a1Id), 0) === 1
                && is_array(get_resource_data($a1Res)),
            'early purge must not remove unexpired rejected item/resource'
        );

        // Reopen before deadline; purge must skip reopened events even if deadline passes.
        setup_user(get_user($leadUser));
        $reopen2 = \Hmcc\Review\Finalizer::reopen($mainEventId, $leadUser);
        test_assert(
            ($reopen2['status'] ?? '') === 'reopened' && (int) ($reopen2['reopen_count'] ?? 0) === 2,
            'second reopen before deadline should succeed, got ' . var_export($reopen2, true)
        );
        // Reject a previously kept item on reopening; its new deadline is
        // later than existing rejected A1's preserved deadline.
        $decide($b1Res, 'reject', $leadUser);
        ps_query(
            'UPDATE hmcc_item SET purge_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?',
            array('i', $a1Id)
        );
        $pastPurgeAfter = (string) ps_value('SELECT purge_after AS `value` FROM hmcc_item WHERE id = ?', array('i', $a1Id), '');
        setup_user(get_user(1));
        $reopenedPurge = \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s'));
        test_assert($reopenedPurge === 0, 'reopened event must be excluded from purge, got ' . $reopenedPurge);
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $a1Id), 0) === 1
                && is_array(get_resource_data($a1Res)),
            'reopened event rejected item/resource must remain'
        );

        // Re-finalize preserves existing quarantine timestamps/purge_after for still-rejected item.
        setup_user(get_user($leadUser));
        $final3 = \Hmcc\Review\Finalizer::finalize($mainEventId, $leadUser);
        test_assert(($final3['status'] ?? '') === 'finalized', 'third finalize should succeed');
        $preservedPurgeAfter = (string) ps_value('SELECT purge_after AS `value` FROM hmcc_item WHERE id = ?', array('i', $a1Id), '');
        test_assert(
            $preservedPurgeAfter === $pastPurgeAfter,
            're-finalize must preserve existing quarantine purge_after, got ' . $preservedPurgeAfter . ' expected ' . $pastPurgeAfter
        );
        $b1AfterThird = ps_query('SELECT * FROM hmcc_item WHERE id = ?', array('i', $b1Id))[0] ?? array();
        $b1NewPurgeAfter = (string) ($b1AfterThird['purge_after'] ?? '');
        test_assert(
            ($b1AfterThird['review_state'] ?? '') === 'reject'
                && ($b1AfterThird['quarantined_at'] ?? null) !== null
                && $b1NewPurgeAfter !== ''
                && strtotime($b1NewPurgeAfter) > strtotime($pastPurgeAfter)
                && $b1AfterThird['final_sequence'] === null
                && $b1AfterThird['final_filename'] === null,
            'newly rejected B1 should get fresh later quarantine deadline/cleared name, got ' . var_export($b1AfterThird, true)
        );
        test_assert(
            (string) ps_value(
                'SELECT quarantine_deadline AS `value` FROM hmcc_event WHERE id = ?',
                array('i', $mainEventId),
                ''
            ) === $pastPurgeAfter,
            're-finalize must keep earliest preserved deadline (not later new reject deadline)'
        );

        // Seed related plugin rows for rejected A1 and kept A2 to check purge cleanup scope.
        ps_query(
            "INSERT INTO hmcc_face_observation (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, embedding_blob, model, created_at)
             VALUES (?, 'resource_face', NULL, NULL, NULL, 0.9, UNHEX('00000000'), 'test', NOW())",
            array('i', $a1Res)
        );
        ps_query(
            "INSERT INTO hmcc_face_observation (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, embedding_blob, model, created_at)
             VALUES (?, 'resource_face', NULL, NULL, NULL, 0.9, UNHEX('00000000'), 'test', NOW())",
            array('i', $a2Res)
        );
        ps_query(
            "INSERT INTO hmcc_action_suggestion (resource_id, label, confidence, provider, model, prompt_version, status, created_at)
             VALUES (?, 'smiling', 0.9, 'ollama', 'test-model', 'v1', 'pending', NOW())",
            array('i', $a1Res)
        );
        ps_query(
            "INSERT INTO hmcc_action_suggestion (resource_id, label, confidence, provider, model, prompt_version, status, created_at)
             VALUES (?, 'smiling', 0.9, 'ollama', 'test-model', 'v1', 'pending', NOW())",
            array('i', $a2Res)
        );
        ps_query(
            'INSERT INTO hmcc_duplicate_run (event_id, run_key, created_at) VALUES (?, ?, NOW())',
            array('i', $mainEventId, 's', 'purge-run-' . $token)
        );
        $purgeRunId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_group (event_id, run_id, created_at) VALUES (?, ?, NOW())',
            array('i', $mainEventId, 'i', $purgeRunId)
        );
        $purgeGroupId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) VALUES (?, ?, 0.95)',
            array('i', $purgeGroupId, 'i', $a1Id)
        );
        ps_query(
            'INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) VALUES (?, ?, 0.90)',
            array('i', $purgeGroupId, 'i', $a2Id)
        );

        // Viewer cannot invoke purge; no public API action exists.
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function (): void {
                \Hmcc\Review\Quarantine::purgeExpired();
            },
            'viewer cannot run purge',
            403,
            'forbidden'
        );
        setup_user(get_user(1));
        $unknownPurgeAction = \Hmcc\Api::handle('review.quarantine.purge', array());
        test_assert(
            ($unknownPurgeAction['ok'] ?? null) === false
                && ($unknownPurgeAction['status'] ?? null) === 400
                && ($unknownPurgeAction['error']['code'] ?? '') === 'unknown_action',
            'no public quarantine purge API action should exist, got ' . var_export($unknownPurgeAction, true)
        );

        $auditBeforePurge = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action IN ('event.finalize','event.reopen') AND event_id = ?",
            array('i', $mainEventId),
            0
        );

        // Now purge: only expired rejected A1 in finalized event/quarantine.
        $purged = \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s'));
        test_assert($purged === 1, 'purge should delete exactly one expired rejected item, got ' . $purged);
        test_assert(
            \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s')) === 0,
            'second purge call should be idempotent/no-op'
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM resource WHERE ref = ?', array('i', $a1Res), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $a1Id), 0) === 0,
            'purged resource and hmcc_item should be permanently deleted'
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ?', array('i', $a1Res), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_action_suggestion WHERE resource_id = ?', array('i', $a1Res), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_duplicate_member WHERE item_id = ?', array('i', $a1Id), 0) === 0,
            'purge should clean related plugin rows for deleted resource/item'
        );
        test_assert(
            is_array(get_resource_data($a2Res))
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $a2Id), 0) === 1
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ?', array('i', $a2Res), 0) === 1
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_action_suggestion WHERE resource_id = ?', array('i', $a2Res), 0) === 1
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_duplicate_member WHERE item_id = ?', array('i', $a2Id), 0) === 1,
            'purge must not touch kept items/resources or their plugin rows'
        );
        $purgeAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'quarantine.purge' AND event_id = ? ORDER BY id ASC",
            array('i', $mainEventId)
        );
        test_assert(count($purgeAudit) === 1, 'purge should write one quarantine.purge audit row, got ' . count($purgeAudit));
        if (count($purgeAudit) === 1) {
            $purgeDetails = json_decode((string) ($purgeAudit[0]['details_json'] ?? ''), true);
            test_assert(
                (int) ($purgeDetails['item_id'] ?? 0) === $a1Id
                    && (int) ($purgeDetails['resource_id'] ?? 0) === $a1Res
                    && (int) ($purgeDetails['event_id'] ?? 0) === $mainEventId
                    && !empty($purgeDetails['original_filename']),
                'quarantine.purge audit details mismatch: ' . var_export($purgeDetails, true)
            );
        }
        test_assert(
            (int) ps_value(
                "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action IN ('event.finalize','event.reopen') AND event_id = ?",
                array('i', $mainEventId),
                0
            ) === $auditBeforePurge,
            'purge must preserve append-only event finalize/reopen audit rows'
        );
        // B1 (rejected later on reopen) has a later deadline and stays; reopen
        // is already blocked by the persisted past event deadline.
        test_assert(
            is_array(get_resource_data($b1Res))
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $b1Id), 0) === 1,
            'later-deadline rejected B1 should remain after first purge'
        );
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::reopen($mainEventId, $leadUser);
            },
            'reopen refused by persisted deadline with later remaining reject',
            409,
            'reopen_deadline_passed'
        );
        setup_user(get_user(1));
        $futureNow = date('Y-m-d H:i:s', strtotime('+31 days'));
        $purgedB1 = \Hmcc\Review\Quarantine::purgeExpired($futureNow);
        test_assert($purgedB1 === 1, 'future purge should delete remaining expired B1, got ' . $purgedB1);
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM resource WHERE ref = ?', array('i', $b1Res), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $b1Id), 0) === 0,
            'B1 resource and item should be purged at its deadline'
        );
        $allPurgeAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'quarantine.purge' AND event_id = ? ORDER BY id ASC",
            array('i', $mainEventId)
        );
        test_assert(count($allPurgeAudit) === 2, 'two purge audit rows expected after B1 purge, got ' . count($allPurgeAudit));
        $b1AuditFound = false;
        foreach ($allPurgeAudit as $row) {
            $d = json_decode((string) ($row['details_json'] ?? ''), true);
            if ((int) ($d['item_id'] ?? 0) === $b1Id && (int) ($d['resource_id'] ?? 0) === $b1Res) {
                $b1AuditFound = true;
                test_assert(
                    ($d['resource_deleted'] ?? null) === true
                        && ($d['resource_missing'] ?? null) === false
                        && ($d['resource_existed_before_purge'] ?? null) === true,
                    'normal purge audit should mark resource deleted, got ' . var_export($d, true)
                );
            }
        }
        test_assert($b1AuditFound, 'B1 quarantine.purge audit row should exist');
        test_assert(
            (int) ps_value(
                "SELECT COUNT(*) AS `value` FROM hmcc_item WHERE event_id = ? AND review_state = 'reject'",
                array('i', $mainEventId),
                0
            ) === 0,
            'all rejected rows for main event should be purged'
        );
        $evAfterAllPurge = \Hmcc\Review\Events::get($mainEventId);
        test_assert(
            ($evAfterAllPurge['earliest_purge_after'] ?? null) === null
                && array_key_exists('earliest_purge_after_ts', $evAfterAllPurge)
                && $evAfterAllPurge['earliest_purge_after_ts'] === null
                && ($evAfterAllPurge['quarantine_deadline'] ?? null) === $pastPurgeAfter
                && (int) ($evAfterAllPurge['quarantine_deadline_ts'] ?? -1)
                    === (int) ps_value('SELECT UNIX_TIMESTAMP(?) AS value', array('s', (string) $pastPurgeAfter), 0),
            'Event query should retain persisted deadline and epoch when rejected rows are gone, got '
                . var_export($evAfterAllPurge, true)
        );
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($mainEventId, $leadUser): void {
                \Hmcc\Review\Finalizer::reopen($mainEventId, $leadUser);
            },
            'reopen refused after deadline and all rejected rows purged',
            409,
            'reopen_deadline_passed'
        );
        test_assert(
            (string) ps_value('SELECT status AS `value` FROM hmcc_event WHERE id = ?', array('i', $mainEventId), '') === 'finalized',
            'reopen refusal after purge must leave event finalized'
        );

        // Event with no rejected items has NULL event deadline and can reopen.
        $noReject = $createFinalizedEvent('No Reject Event ' . $token, '2031-10-09', false);
        $nrEventId = (int) $noReject['event_id'];
        test_assert(
            (int) ($noReject['summary']['rejected_count'] ?? -1) === 0
                && array_key_exists('quarantine_deadline', $noReject['summary'])
                && $noReject['summary']['quarantine_deadline'] === null,
            'no-reject finalize summary should have rejected_count=0/deadline null, got ' . var_export($noReject['summary'], true)
        );
        $nrEv = \Hmcc\Review\Events::get($nrEventId);
        test_assert(
            ($nrEv['status'] ?? '') === 'finalized'
                && array_key_exists('quarantine_deadline', $nrEv)
                && $nrEv['quarantine_deadline'] === null
                && array_key_exists('earliest_purge_after', $nrEv)
                && $nrEv['earliest_purge_after'] === null
                && array_key_exists('quarantine_deadline_ts', $nrEv)
                && $nrEv['quarantine_deadline_ts'] === null
                && array_key_exists('earliest_purge_after_ts', $nrEv)
                && $nrEv['earliest_purge_after_ts'] === null,
            'no-reject event deadline and epoch fields should be null, got ' . var_export($nrEv, true)
        );
        setup_user(get_user($leadUser));
        $nrReopen = \Hmcc\Review\Finalizer::reopen($nrEventId, $leadUser);
        test_assert(
            ($nrReopen['status'] ?? '') === 'reopened' && (int) ($nrReopen['reopen_count'] ?? 0) === 1,
            'no-reject event should be reopenable, got ' . var_export($nrReopen, true)
        );
        $nrFin = \Hmcc\Review\Finalizer::finalize($nrEventId, $leadUser);
        test_assert(
            ($nrFin['status'] ?? '') === 'finalized'
                && (string) ps_value('SELECT COALESCE(quarantine_deadline, "") AS `value` FROM hmcc_event WHERE id = ?', array('i', $nrEventId), '') === '',
            'no-reject re-finalize should keep deadline null'
        );

        // Purge selection works when resource was deleted externally (core
        // delete removed collection_resource) and cleans/audits with resource_missing.
        $mrp = $createFinalizedEvent('Missing Reject Event ' . $token, '2031-10-07', true);
        $mrpEventId = (int) $mrp['event_id'];
        $mrpRejectId = (int) $mrp['reject_item_id'];
        $mrpRejectRes = (int) $mrp['reject_resource_id'];
        ps_query(
            "INSERT INTO hmcc_face_observation (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, embedding_blob, model, created_at)
             VALUES (?, 'resource_face', NULL, NULL, NULL, 0.9, UNHEX('00000000'), 'test', NOW())",
            array('i', $mrpRejectRes)
        );
        ps_query(
            "INSERT INTO hmcc_action_suggestion (resource_id, label, confidence, provider, model, prompt_version, status, created_at)
             VALUES (?, 'smiling', 0.9, 'ollama', 'test-model', 'v1', 'pending', NOW())",
            array('i', $mrpRejectRes)
        );
        ps_query(
            'INSERT INTO hmcc_duplicate_run (event_id, run_key, created_at) VALUES (?, ?, NOW())',
            array('i', $mrpEventId, 's', 'missing-run-' . $token)
        );
        $mrpRunId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_group (event_id, run_id, created_at) VALUES (?, ?, NOW())',
            array('i', $mrpEventId, 'i', $mrpRunId)
        );
        $mrpGroupId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) VALUES (?, ?, 0.95)',
            array('i', $mrpGroupId, 'i', $mrpRejectId)
        );
        setup_user(get_user(1));
        $savedDel = $GLOBALS['resource_deletion_state'] ?? null;
        $GLOBALS['resource_deletion_state'] = null;
        try {
            \delete_resource($mrpRejectRes);
        } finally {
            $GLOBALS['resource_deletion_state'] = $savedDel;
        }
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM collection_resource WHERE resource = ?', array('i', $mrpRejectRes), 0) === 0
                && is_array(ps_query('SELECT * FROM hmcc_item WHERE id = ?', array('i', $mrpRejectId))[0] ?? null),
            'externally deleted resource should lose collection_resource rows but keep hmcc_item'
        );
        ps_query(
            'UPDATE hmcc_item SET purge_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?',
            array('i', $mrpRejectId)
        );
        setup_user(get_user(1));
        $mrpPurged = \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s'));
        test_assert($mrpPurged === 1, 'purge should clean externally deleted missing resource, got ' . $mrpPurged);
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $mrpRejectId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ?', array('i', $mrpRejectRes), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_action_suggestion WHERE resource_id = ?', array('i', $mrpRejectRes), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_duplicate_member WHERE item_id = ?', array('i', $mrpRejectId), 0) === 0,
            'missing-resource purge should clean plugin rows'
        );
        $mrpAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'quarantine.purge' AND object_type = 'item' AND object_id = ? ORDER BY id ASC",
            array('i', $mrpRejectId)
        );
        test_assert(count($mrpAudit) === 1, 'missing-resource purge should audit once, got ' . count($mrpAudit));
        if (count($mrpAudit) === 1) {
            $md = json_decode((string) ($mrpAudit[0]['details_json'] ?? ''), true);
            test_assert(
                ($md['resource_missing'] ?? null) === true
                    && ($md['resource_deleted'] ?? null) === false
                    && ($md['resource_existed_before_purge'] ?? null) === false
                    && (int) ($md['item_id'] ?? 0) === $mrpRejectId
                    && (int) ($md['resource_id'] ?? 0) === $mrpRejectRes
                    && ($md['original_filename'] ?? '') === 'REJECT.jpg'
                    && !empty($md['purged_at']),
                'missing-resource purge audit details mismatch: ' . var_export($md, true)
            );
        }

        // Retry recovery: failure after core delete rolls back cleanup; retry
        // cleans/audits exactly once with resource_missing payload.
        $rtp = $createFinalizedEvent('Retry Purge Event ' . $token, '2031-10-08', true);
        $rtpEventId = (int) $rtp['event_id'];
        $rtpRejectId = (int) $rtp['reject_item_id'];
        $rtpRejectRes = (int) $rtp['reject_resource_id'];
        ps_query(
            "INSERT INTO hmcc_face_observation (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, embedding_blob, model, created_at)
             VALUES (?, 'resource_face', NULL, NULL, NULL, 0.9, UNHEX('00000000'), 'test', NOW())",
            array('i', $rtpRejectRes)
        );
        ps_query(
            'UPDATE hmcc_item SET purge_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?',
            array('i', $rtpRejectId)
        );
        \Hmcc\Review\Quarantine::setAfterDeleteHook(static function (): void {
            throw new \RuntimeException('forced cleanup failure');
        });
        setup_user(get_user(1));
        $failedPurge = \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s'));
        test_assert($failedPurge === 0, 'failed post-delete cleanup should not count as purged, got ' . $failedPurge);
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM resource WHERE ref = ?', array('i', $rtpRejectRes), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $rtpRejectId), 0) === 1
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ?', array('i', $rtpRejectRes), 0) === 1,
            'failed cleanup after core delete should leave item selectable and plugin cleanup rolled back'
        );
        test_assert(
            (int) ps_value(
                "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action = 'quarantine.purge' AND object_id = ?",
                array('i', $rtpRejectId),
                0
            ) === 0,
            'failed cleanup should not write a purge audit yet'
        );
        \Hmcc\Review\Quarantine::setAfterDeleteHook(null);
        setup_user(get_user(1));
        $retryPurge = \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s'));
        test_assert($retryPurge === 1, 'retry purge should clean/audit missing-resource item, got ' . $retryPurge);
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $rtpRejectId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ?', array('i', $rtpRejectRes), 0) === 0,
            'retry purge should remove item and plugin rows'
        );
        $rtpAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'quarantine.purge' AND object_type = 'item' AND object_id = ? ORDER BY id ASC",
            array('i', $rtpRejectId)
        );
        test_assert(count($rtpAudit) === 1, 'retry purge should write exactly one audit row, got ' . count($rtpAudit));
        if (count($rtpAudit) === 1) {
            $rd = json_decode((string) ($rtpAudit[0]['details_json'] ?? ''), true);
            test_assert(
                ($rd['resource_missing'] ?? null) === true
                    && ($rd['resource_deleted'] ?? null) === false
                    && (int) ($rd['item_id'] ?? 0) === $rtpRejectId
                    && (int) ($rd['resource_id'] ?? 0) === $rtpRejectRes
                    && ($rd['original_filename'] ?? '') === 'REJECT.jpg'
                    && !empty($rd['purged_at']),
                'retry purge audit should include missing resource info, got ' . var_export($rd, true)
            );
        }
        test_assert(
            \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s')) === 0
                && count(ps_query(
                    "SELECT id FROM hmcc_audit WHERE action = 'quarantine.purge' AND object_type = 'item' AND object_id = ?",
                    array('i', $rtpRejectId)
                )) === 1,
            'retry purge should be idempotent with one audit row'
        );
        test_assert(
            (int) ps_value('SELECT IS_FREE_LOCK(?) AS value', array('s', 'hmcc_event_reopen:' . $rtpEventId), 0) === 1,
            'purge should release the per-event reopen lock'
        );

        // Revalidation immediately before core deletion: if reopen/state change
        // happens after selection, no resource may be deleted or audited.
        $raceEvent = $createFinalizedEvent('Reopen Race Event ' . $token, '2031-10-10', true);
        $raceEventId = (int) $raceEvent['event_id'];
        $raceRejectId = (int) $raceEvent['reject_item_id'];
        $raceRejectRes = (int) $raceEvent['reject_resource_id'];
        ps_query(
            'UPDATE hmcc_item SET purge_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?',
            array('i', $raceRejectId)
        );
        $raceHookFired = false;
        \Hmcc\Review\Quarantine::setBeforeCoreDeleteHook(
            static function () use ($raceEventId, &$raceHookFired): void {
                $raceHookFired = true;
                ps_query(
                    "UPDATE hmcc_event SET status = 'reopened', updated_at = NOW() WHERE id = ?",
                    array('i', $raceEventId)
                );
            }
        );
        setup_user(get_user(1));
        $racePurged = \Hmcc\Review\Quarantine::purgeExpired(date('Y-m-d H:i:s'));
        \Hmcc\Review\Quarantine::setBeforeCoreDeleteHook(null);
        test_assert(
            $raceHookFired === true
                && $racePurged === 0
                && is_array(get_resource_data($raceRejectRes))
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE id = ?', array('i', $raceRejectId), 0) === 1
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action = 'quarantine.purge' AND object_id = ?",
                    array('i', $raceRejectId),
                    0
                ) === 0,
            'purge must skip core deletion and cleanup when event state changes before delete, got purged=' . $racePurged
        );
        test_assert(
            (int) ps_value('SELECT IS_FREE_LOCK(?) AS value', array('s', 'hmcc_event_reopen:' . $raceEventId), 0) === 1,
            'skipped purge must still release the per-event reopen lock'
        );
    } finally {
        setup_user(get_user(1));
        if (class_exists('Hmcc\\Review\\Quarantine', false)) {
            \Hmcc\Review\Quarantine::setAfterDeleteHook(null);
            \Hmcc\Review\Quarantine::setBeforeCoreDeleteHook(null);
        }
        // Clean test-scoped extra plugin rows before shared cleanup removes resources/events.
        try {
            $resources = array_values(array_unique(array_filter(array_map('intval', $fixtures['resources']))));
            $items = array_values(array_unique(array_filter(array_map('intval', $fixtures['items']))));
            $events = array_values(array_unique(array_filter(array_map('intval', $fixtures['events']))));
            if (!empty($resources)) {
                $in = ps_param_insert(count($resources));
                $fill = ps_param_fill($resources, 'i');
                ps_query("DELETE FROM hmcc_face_observation WHERE resource_id IN ($in)", $fill);
                ps_query("DELETE FROM hmcc_face_cluster_member WHERE resource_id IN ($in)", $fill);
                ps_query("DELETE FROM hmcc_action_suggestion WHERE resource_id IN ($in)", $fill);
            }
            if (!empty($items)) {
                $in = ps_param_insert(count($items));
                $fill = ps_param_fill($items, 'i');
                ps_query("DELETE FROM hmcc_duplicate_member WHERE item_id IN ($in)", $fill);
            }
            if (!empty($events)) {
                $in = ps_param_insert(count($events));
                $fill = ps_param_fill($events, 'i');
                $groups = ps_array("SELECT id AS `value` FROM hmcc_duplicate_group WHERE event_id IN ($in)", $fill);
                $groups = array_values(array_filter(array_map('intval', $groups)));
                if (!empty($groups)) {
                    ps_query(
                        'DELETE FROM hmcc_duplicate_member WHERE group_id IN (' . ps_param_insert(count($groups)) . ')',
                        ps_param_fill($groups, 'i')
                    );
                }
                ps_query("DELETE FROM hmcc_duplicate_group WHERE event_id IN ($in)", $fill);
                ps_query("DELETE FROM hmcc_duplicate_run WHERE event_id IN ($in)", $fill);
            }
            if ($libraryId > 0) {
                foreach (ps_array('SELECT ref AS `value` FROM collection WHERE parent = ?', array('i', $libraryId)) as $childRef) {
                    $fixtures['collections'][] = (int) $childRef;
                }
            }
        } catch (\Throwable $ignore) {
            // Best-effort test-only plugin row cleanup.
        }
        foreach ($savedUploadHooks as $key => $value) {
            if ($value === null) {
                unset($GLOBALS[$key]);
            } else {
                $GLOBALS[$key] = $value;
            }
        }
        foreach ($tempFiles as $file) {
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
        }
        hmcc_review_test_cleanup($fixtures, $configSnapshot);
    }
}

/**
 * Read one metadata field value (first node name) for a resource.
 */
function hmcc_finalizer_field_value(int $resourceId, int $field): string
{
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
