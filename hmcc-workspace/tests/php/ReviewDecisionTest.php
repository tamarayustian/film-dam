<?php
/**
 * Task 7 — Review decisions, deferred bookmarks, batch completion and API.
 *
 * Covers Hmcc\Review\ReviewService:
 *  - listItems permissions/scope (viewer denied, assigned batches only,
 *    read-only duplicate peers from other batches, lead sees all), flags
 *    decoding, duplicate membership from the latest run, filters, counts and
 *    deterministic ordering
 *  - decide keep/reject/pending (undo before completion), defer toggle,
 *    decision note/reason validation, audit before/after, reject never
 *    deletes the resource/files
 *  - batch completion blocks on pending/deferred items, succeeds when
 *    resolved, locks reviewed batches, checks event status/void batches
 *  - optimistic expected_updated_at/expected_review_state/expected_deferred
 *    preconditions return 409 conflict on stale state/timestamp
 *  - API actions review.items.list/decide/defer and review.batches.complete
 *    (auth, CSRF, R5 envelopes/status codes)
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function test_reviewdecision()
{
    hmcc_review_test_require('include/Review/ReviewService.php');
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Library.php';

    $token = 'RDEC' . strtoupper(bin2hex(random_bytes(4)));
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
    );
    $tempFiles = array();
    $savedUploadHooks = array(
        'clip_vector_on_upload' => $GLOBALS['clip_vector_on_upload'] ?? null,
        'faces_detect_on_upload' => $GLOBALS['faces_detect_on_upload'] ?? null,
        'faces_tag_on_upload' => $GLOBALS['faces_tag_on_upload'] ?? null,
    );
    $eventId = 0;

    try {
        include_plugin_config('hmcc_workspace');
        setup_user(get_user(1));
        $GLOBALS['clip_vector_on_upload'] = false;
        $GLOBALS['faces_detect_on_upload'] = false;
        $GLOBALS['faces_tag_on_upload'] = false;

        // ------------------------------------------------------------------
        // 1. Disposable fixtures: workspace, action field, roles, event/batches.
        // ------------------------------------------------------------------
        $workspaceId = hmcc_review_test_create_collection('HMCC Decision Workspace ' . $token, 1);
        $fixtures['collections'][] = $workspaceId;

        $actionField = hmcc_review_test_create_action_field($token);
        $fixtures['action_field'] = $actionField;
        test_assert($actionField > 0, 'decision test action field should be created');

        hmcc_review_test_set_config(array(
            'hmcc_person_field' => 29,
            'hmcc_action_field' => $actionField,
            'hmcc_library_workspace_id' => 0,
            'hmcc_library_collection_id' => 0,
            'hmcc_staging_collection_id' => 0,
            'hmcc_quarantine_collection_id' => 0,
        ));

        $leadGroup = hmcc_review_test_create_group('HMCC D Lead ' . $token, 'hmcc_manage_events,hmcc_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC D Reviewer ' . $token, 'hmcc_review');
        $reviewer2Group = hmcc_review_test_create_group('HMCC D Reviewer2 ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC D Viewer ' . $token, 's');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup, $reviewer2Group, $viewerGroup);

        $leadUser = hmcc_review_test_create_user('hmcc_d_lead_' . strtolower($token), $leadGroup, 'HMCC Decision Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_d_rev_' . strtolower($token), $reviewerGroup, 'HMCC Decision Reviewer');
        $reviewer2User = hmcc_review_test_create_user('hmcc_d_rev2_' . strtolower($token), $reviewer2Group, 'HMCC Decision Reviewer 2');
        $viewerUser = hmcc_review_test_create_user('hmcc_d_view_' . strtolower($token), $viewerGroup, 'HMCC Decision Viewer');
        $fixtures['users'] = array($leadUser, $reviewerUser, $reviewer2User, $viewerUser);

        setup_user(get_user(1));
        $structure = \Hmcc\Review\Setup::ensureStructure($workspaceId);
        $reviewId = (int) ($structure['review_id'] ?? 0);
        $fixtures['collections'][] = (int) ($structure['library_id'] ?? 0);
        $fixtures['collections'][] = $reviewId;
        $fixtures['collections'][] = (int) ($structure['quarantine_id'] ?? 0);
        test_assert($reviewId > 0, 'review setup should return _Review collection');

        // Main event + two assigned batches + a second event/batch for locks.
        setup_user(get_user($leadUser));
        $event = \Hmcc\Review\Events::create($leadUser, '2031-09-14', 'Decision Event ' . $token);
        $eventId = (int) ($event['id'] ?? 0);
        test_assert($eventId > 0, 'main decision event should be created');

        $event2 = \Hmcc\Review\Events::create($leadUser, '2031-09-15', 'Decision Lock Event ' . $token);
        $event2Id = (int) ($event2['id'] ?? 0);
        $batch2 = \Hmcc\Review\Events::createBatch($event2Id, 'Lock Card', $leadUser, 0);
        $batch2Id = (int) ($batch2['id'] ?? 0);
        test_assert($event2Id > 0 && $batch2Id > 0, 'second event/batch should be created');

        setup_user(get_user($reviewerUser));
        $batchA = \Hmcc\Review\Events::createBatch($eventId, 'Camera A', $reviewerUser, 0);
        $batchAId = (int) ($batchA['id'] ?? 0);
        setup_user(get_user($reviewer2User));
        $batchB = \Hmcc\Review\Events::createBatch($eventId, 'Camera B', $reviewer2User, 0);
        $batchBId = (int) ($batchB['id'] ?? 0);
        test_assert($batchAId > 0 && $batchBId > 0, 'assigned batches should be created');

        // Tiny valid JPEG fixture reused for each upload under unique names.
        $jpegPath = hmcc_review_test_tiny_jpeg('hmcc_decision_' . strtolower($token) . '.jpg');
        $tempFiles[] = $jpegPath;
        $jpegSize = (int) filesize($jpegPath);

        $uploadItem = static function (int $batchId, int $actor, string $name) use ($jpegPath, $jpegSize, &$fixtures): array {
            setup_user(get_user($actor));
            $item = \Hmcc\Review\Uploader::acceptFile($batchId, $actor, $jpegPath, $name, $jpegSize);
            $fixtures['resources'][] = (int) ($item['resource_id'] ?? 0);
            return $item;
        };

        $a1 = $uploadItem($batchAId, $reviewerUser, 'Camera A 001.jpg');
        $a2 = $uploadItem($batchAId, $reviewerUser, 'Camera A 002.jpg');
        $a3 = $uploadItem($batchAId, $reviewerUser, 'Camera A 003.jpg');
        $b1 = $uploadItem($batchBId, $reviewer2User, 'Camera B 001.jpg');
        $b2 = $uploadItem($batchBId, $reviewer2User, 'Camera B 002.jpg');
        $lockItem = $uploadItem($batch2Id, $leadUser, 'Lock Card 001.jpg');

        $a1Id = (int) $a1['id'];
        $a2Id = (int) $a2['id'];
        $a3Id = (int) $a3['id'];
        $b1Id = (int) $b1['id'];
        $b2Id = (int) $b2['id'];
        $lockItemId = (int) $lockItem['id'];
        $a1Res = (int) $a1['resource_id'];
        $a2Res = (int) $a2['resource_id'];
        $a3Res = (int) $a3['resource_id'];
        $b1Res = (int) $b1['resource_id'];
        $b2Res = (int) $b2['resource_id'];
        $lockRes = (int) $lockItem['resource_id'];
        test_assert(
            $a1Id > 0 && $a2Id > 0 && $a3Id > 0 && $b1Id > 0 && $b2Id > 0 && $lockItemId > 0,
            'all fixture uploads should create hmcc_item rows'
        );

        // Seed analysis outputs/flags (only our rows).
        $seedItem = static function (int $itemId, ?string $capturedAt, string $analysisState, ?string $flagsJson, ?string $analysisError = null): void {
            ps_query(
                'UPDATE hmcc_item
                    SET captured_at = ?, captured_at_raw = ?, time_source = ?,
                        analysis_state = ?, analysis_error = ?, flags_json = ?, updated_at = NOW()
                  WHERE id = ?',
                array(
                    's', $capturedAt,
                    's', $capturedAt === null ? null : '2031:09:14 09:30:00',
                    's', $capturedAt === null ? null : 'exif',
                    's', $analysisState,
                    's', $analysisError,
                    's', $flagsJson,
                    'i', $itemId,
                )
            );
        };
        $seedItem($a1Id, '2031-09-14 09:30:00', 'ready', '{"flags":["blur_review"],"metrics":{"sharpness":0.12},"blur_review":true}');
        $seedItem($a2Id, null, 'failed', '{"flags":["missing_time"],"metrics":{}}', 'preview decode failed');
        $seedItem($a3Id, '2031-09-14 09:31:00', 'ready', '{"flags":["video_high_motion","video_vertical"],"metrics":{"motion":0.9}}');
        $seedItem($b1Id, '2031-09-14 09:30:05', 'ready', '{"flags":[],"metrics":{}}');
        $seedItem($b2Id, '2031-09-14 09:29:00', 'pending', null);
        $seedItem($lockItemId, '2031-09-15 10:00:00', 'ready', null);

        // Duplicate runs: older run groups A1+A2, latest run groups A1+B1.
        ps_query(
            'INSERT INTO hmcc_duplicate_run (event_id, run_key, created_at) VALUES (?, ?, NOW())',
            array('i', $eventId, 's', 'old-run-' . $token)
        );
        $oldRunId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_group (event_id, run_id, created_at) VALUES (?, ?, NOW())',
            array('i', $eventId, 'i', $oldRunId)
        );
        $oldGroupId = (int) sql_insert_id();
        foreach (array(array($a1Id, 0.91), array($a2Id, 0.88)) as $member) {
            ps_query(
                'INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) VALUES (?, ?, ?)',
                array('i', $oldGroupId, 'i', $member[0], 'd', $member[1])
            );
        }

        ps_query(
            'INSERT INTO hmcc_duplicate_run (event_id, run_key, created_at) VALUES (?, ?, NOW())',
            array('i', $eventId, 's', 'latest-run-' . $token)
        );
        $latestRunId = (int) sql_insert_id();
        ps_query(
            'INSERT INTO hmcc_duplicate_group (event_id, run_id, created_at) VALUES (?, ?, NOW())',
            array('i', $eventId, 'i', $latestRunId)
        );
        $latestGroupId = (int) sql_insert_id();
        foreach (array(array($a1Id, 0.95), array($b1Id, 0.95)) as $member) {
            ps_query(
                'INSERT INTO hmcc_duplicate_member (group_id, item_id, similarity_score) VALUES (?, ?, ?)',
                array('i', $latestGroupId, 'i', $member[0], 'd', $member[1])
            );
        }
        test_assert($oldRunId > 0 && $latestRunId > $oldRunId && $latestGroupId > 0, 'duplicate runs/groups should be seeded');

        // ------------------------------------------------------------------
        // 2. listItems: permissions, scope, flags, duplicate membership, order.
        // ------------------------------------------------------------------
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($eventId, $viewerUser): void {
                \Hmcc\Review\ReviewService::listItems($eventId, null, array(), $viewerUser);
            },
            'viewer listItems',
            403,
            'forbidden'
        );

        setup_user(get_user($reviewer2User));
        hmcc_review_test_expect_error(
            static function () use ($eventId, $batchAId, $reviewer2User): void {
                \Hmcc\Review\ReviewService::listItems($eventId, $batchAId, array(), $reviewer2User);
            },
            'unassigned reviewer list batch',
            403,
            'forbidden'
        );

        // Reviewer without batch_id only receives their own assigned batch items.
        $reviewer2List = \Hmcc\Review\ReviewService::listItems($eventId, null, array(), $reviewer2User);
        $reviewer2Ids = array_map(static fn($row) => (int) $row['id'], $reviewer2List['items']);
        test_assert(
            $reviewer2Ids === array($b2Id, $b1Id),
            'reviewer2 event list should return only assigned batch items ordered by capture time, got '
                . json_encode($reviewer2Ids)
        );
        test_assert(
            (int) ($reviewer2List['counts']['total'] ?? -1) === 2
                && (int) ($reviewer2List['counts']['pending'] ?? -1) === 2,
            'reviewer2 list counts should cover only their assigned batch, got '
                . json_encode($reviewer2List['counts'] ?? null)
        );

        setup_user(get_user($reviewerUser));
        hmcc_review_test_expect_error(
            static function () use ($eventId, $batchBId, $reviewerUser): void {
                \Hmcc\Review\ReviewService::listItems($eventId, $batchBId, array(), $reviewerUser);
            },
            'reviewer1 unassigned batch list',
            403,
            'forbidden'
        );

        $listA = \Hmcc\Review\ReviewService::listItems($eventId, $batchAId, array(), $reviewerUser);
        $listAIds = array_map(static fn($row) => (int) $row['id'], $listA['items']);
        test_assert(
            $listAIds === array($a1Id, $a3Id, $a2Id),
            'batch A list should order captured_at asc with nulls last: A1, A3, A2; got ' . json_encode($listAIds)
        );
        test_assert(
            (int) ($listA['counts']['total'] ?? -1) === 3
                && (int) ($listA['counts']['pending'] ?? -1) === 3
                && (int) ($listA['counts']['keep'] ?? -1) === 0
                && (int) ($listA['counts']['reject'] ?? -1) === 0
                && (int) ($listA['counts']['deferred'] ?? -1) === 0
                && (int) ($listA['counts']['flagged'] ?? -1) === 3
                && (int) ($listA['counts']['missing_time'] ?? -1) === 1
                && (int) ($listA['counts']['video_issues'] ?? -1) === 1
                && (int) ($listA['counts']['duplicate_items'] ?? -1) === 1
                && (int) ($listA['counts']['blocking'] ?? -1) === 3
                && (int) ($listA['counts']['analysis_pending'] ?? -1) === 0
                && (int) ($listA['counts']['analysis_failed'] ?? -1) === 1,
            'batch A counts mismatch, got ' . json_encode($listA['counts'] ?? null)
        );
        $byId = array();
        foreach ($listA['items'] as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $a1Row = $byId[$a1Id] ?? array();
        test_assert(
            ($a1Row['review_state'] ?? '') === 'pending'
                && (int) ($a1Row['deferred'] ?? -1) === 0
                && ($a1Row['flags'] ?? null) === array('blur_review')
                && abs((float) ($a1Row['metrics']['sharpness'] ?? -1) - 0.12) < 0.0001
                && ($a1Row['can_decide'] ?? null) === true
                && ($a1Row['card_label'] ?? '') === 'Camera A'
                && ($a1Row['media_type'] ?? '') === 'image'
                && is_string($a1Row['thumb_url'] ?? null)
                && is_string($a1Row['preview_url'] ?? null)
                && ($a1Row['resource_exists'] ?? null) === true,
            'A1 listed item fields/flags/UI fields mismatch: ' . var_export($a1Row, true)
        );
        test_assert(
            (int) ($a1Row['duplicate_group_id'] ?? 0) === $latestGroupId
                && (int) ($a1Row['duplicate_group_size'] ?? 0) === 2
                && count($a1Row['duplicate_peers'] ?? array()) === 1
                && (int) ($a1Row['duplicate_peers'][0]['item_id'] ?? 0) === $b1Id
                && (int) ($a1Row['duplicate_peers'][0]['resource_id'] ?? 0) === $b1Res
                && (int) ($a1Row['duplicate_peers'][0]['batch_id'] ?? 0) === $batchBId
                && ($a1Row['duplicate_peers'][0]['card_label'] ?? '') === 'Camera B'
                && ($a1Row['duplicate_peers'][0]['can_decide'] ?? null) === false,
            'A1 should show latest-run duplicate group with read-only B1 peer, got '
                . var_export($a1Row['duplicate_peers'] ?? ($a1Row['duplicate_group_id'] ?? null), true)
        );
        $a2Row = $byId[$a2Id] ?? array();
        test_assert(
            array_key_exists('captured_at', $a2Row) && $a2Row['captured_at'] === null
                && ($a2Row['flags'] ?? null) === array('missing_time')
                && ($a2Row['analysis_state'] ?? '') === 'failed'
                && ($a2Row['analysis_error'] ?? '') === 'preview decode failed'
                && array_key_exists('duplicate_group_id', $a2Row)
                && $a2Row['duplicate_group_id'] === null
                && ($a2Row['duplicate_peers'] ?? null) === array(),
            'A2 missing-time/failed item must ignore the older duplicate run, got ' . var_export($a2Row, true)
        );
        $a3Row = $byId[$a3Id] ?? array();
        test_assert(
            ($a3Row['flags'] ?? null) === array('video_high_motion', 'video_vertical')
                && ($a3Row['can_decide'] ?? null) === true
                && $a3Row['duplicate_group_id'] === null,
            'A3 video flags/duplicate state mismatch: ' . var_export($a3Row['flags'] ?? null, true)
        );

        setup_user(get_user($reviewer2User));
        $listB = \Hmcc\Review\ReviewService::listItems($eventId, $batchBId, array(), $reviewer2User);
        $b1Row = null;
        foreach ($listB['items'] as $row) {
            if ((int) $row['id'] === $b1Id) {
                $b1Row = $row;
            }
        }
        test_assert(
            is_array($b1Row)
                && (int) $b1Row['duplicate_group_id'] === $latestGroupId
                && (int) $b1Row['duplicate_group_size'] === 2
                && (int) ($b1Row['duplicate_peers'][0]['item_id'] ?? 0) === $a1Id
                && (int) ($b1Row['duplicate_peers'][0]['resource_id'] ?? 0) === $a1Res
                && ($b1Row['duplicate_peers'][0]['card_label'] ?? '') === 'Camera A'
                && ($b1Row['duplicate_peers'][0]['can_decide'] ?? null) === false,
            'reviewer2 should see A1 as read-only duplicate peer, got ' . var_export($b1Row, true)
        );

        setup_user(get_user($leadUser));
        $leadList = \Hmcc\Review\ReviewService::listItems($eventId, null, array(), $leadUser);
        $leadIds = array_map(static fn($row) => (int) $row['id'], $leadList['items']);
        test_assert(
            $leadIds === array($b2Id, $a1Id, $b1Id, $a3Id, $a2Id),
            'lead event list should include all batches ordered by captured_at with nulls last, got '
                . json_encode($leadIds)
        );
        test_assert(
            (int) ($leadList['counts']['total'] ?? -1) === 5
                && (int) ($leadList['counts']['flagged'] ?? -1) === 3
                && (int) ($leadList['counts']['missing_time'] ?? -1) === 1
                && (int) ($leadList['counts']['video_issues'] ?? -1) === 1
                && (int) ($leadList['counts']['duplicate_items'] ?? -1) === 2
                && (int) ($leadList['counts']['analysis_pending'] ?? -1) === 1
                && (int) ($leadList['counts']['analysis_ready'] ?? -1) === 3
                && (int) ($leadList['counts']['analysis_failed'] ?? -1) === 1,
            'lead event counts mismatch, got ' . json_encode($leadList['counts'] ?? null)
        );
        $leadA1 = null;
        foreach ($leadList['items'] as $row) {
            if ((int) $row['id'] === $a1Id) {
                $leadA1 = $row;
            }
        }
        test_assert(
            is_array($leadA1)
                && ($leadA1['can_decide'] ?? null) === true
                && ($leadA1['duplicate_peers'][0]['can_decide'] ?? null) === true,
            'lead should be allowed to decide cross-batch duplicate peers'
        );

        $leadBatchA = \Hmcc\Review\ReviewService::listItems($eventId, $batchAId, array(), $leadUser);
        test_assert(
            array_map(static fn($row) => (int) $row['id'], $leadBatchA['items']) === array($a1Id, $a3Id, $a2Id),
            'lead list for one batch should return only that batch'
        );

        hmcc_review_test_expect_error(
            static function () use ($eventId, $leadUser): void {
                \Hmcc\Review\ReviewService::listItems($eventId, 99999999, array(), $leadUser);
            },
            'missing batch list',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($eventId, $batch2Id, $leadUser): void {
                \Hmcc\Review\ReviewService::listItems($eventId, $batch2Id, array(), $leadUser);
            },
            'batch from another event list',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($leadUser): void {
                \Hmcc\Review\ReviewService::listItems(99999999, null, array(), $leadUser);
            },
            'missing event list',
            404,
            'not_found'
        );

        // ------------------------------------------------------------------
        // 3. Filters.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        $filterItems = static function (array $filters) use ($eventId, $batchAId, $reviewerUser): array {
            $result = \Hmcc\Review\ReviewService::listItems($eventId, $batchAId, $filters, $reviewerUser);
            return array_map(static fn($row) => (int) $row['id'], $result['items']);
        };
        test_assert($filterItems(array('review_state' => 'pending')) === array($a1Id, $a3Id, $a2Id), 'filter review_state=pending');
        test_assert($filterItems(array('review_state' => 'unreviewed')) === array($a1Id, $a3Id, $a2Id), 'filter review_state=unreviewed alias');
        test_assert($filterItems(array('review_state' => 'keep')) === array(), 'filter review_state=keep empty initially');
        test_assert($filterItems(array('deferred' => true)) === array(), 'filter deferred=true empty initially');
        test_assert($filterItems(array('deferred' => false)) === array($a1Id, $a3Id, $a2Id), 'filter deferred=false');
        test_assert($filterItems(array('duplicate_only' => true)) === array($a1Id), 'filter duplicate_only');
        test_assert($filterItems(array('duplicate_group' => true)) === array($a1Id), 'filter duplicate_group boolean');
        test_assert($filterItems(array('duplicate_group_id' => $latestGroupId)) === array($a1Id), 'filter duplicate_group_id specific');
        test_assert($filterItems(array('duplicate_group_id' => 99999999)) === array(), 'filter duplicate_group_id unknown');
        test_assert($filterItems(array('quality_flags' => true)) === array($a1Id), 'filter quality_flags marker excludes video/missing_time');
        test_assert($filterItems(array('flags' => 'blur_review')) === array($a1Id), 'filter flags string');
        test_assert($filterItems(array('flags' => array('video_vertical'))) === array($a3Id), 'filter flags array');
        test_assert($filterItems(array('video_issues' => true)) === array($a3Id), 'filter video_issues');
        test_assert($filterItems(array('video_issues' => false)) === array($a1Id, $a3Id, $a2Id), 'filter video_issues false');
        test_assert($filterItems(array('missing_time' => true)) === array($a2Id), 'filter missing_time');
        test_assert($filterItems(array('missing_time' => false)) === array($a1Id, $a3Id, $a2Id), 'filter missing_time false means off');
        test_assert($filterItems(array('analysis_state' => 'failed')) === array($a2Id), 'filter analysis_state failed');
        test_assert($filterItems(array('analysis_state' => 'ready')) === array($a1Id, $a3Id), 'filter analysis_state ready');
        test_assert($filterItems(array('analysis_state' => 'pending')) === array(), 'filter analysis_state pending empty');
        test_assert($filterItems(array('batch_id' => $batchAId)) === array($a1Id, $a3Id, $a2Id), 'filter batch_id own batch');
        hmcc_review_test_expect_error(
            static function () use ($eventId, $reviewerUser, $batchBId): void {
                \Hmcc\Review\ReviewService::listItems($eventId, null, array('batch_id' => $batchBId), $reviewerUser);
            },
            'filter batch_id unassigned batch',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($eventId, $batchAId, $reviewerUser): void {
                \Hmcc\Review\ReviewService::listItems($eventId, $batchAId, array('review_state' => 'bogus'), $reviewerUser);
            },
            'invalid review_state filter',
            400,
            'invalid_filter'
        );

        setup_user(get_user($reviewer2User));
        $bDupOnly = \Hmcc\Review\ReviewService::listItems($eventId, $batchBId, array('duplicate_only' => true), $reviewer2User);
        test_assert(
            array_map(static fn($row) => (int) $row['id'], $bDupOnly['items']) === array($b1Id),
            'reviewer2 duplicate_only should return B1'
        );

        // ------------------------------------------------------------------
        // 4. Permission + validation denials before mutations.
        // ------------------------------------------------------------------
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $viewerUser): void {
                hmcc_decision_decide($a1Res, 'keep', $viewerUser);
            },
            'viewer decide',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $viewerUser): void {
                hmcc_decision_defer($a1Res, true, $viewerUser);
            },
            'viewer defer',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($batchAId, $viewerUser): void {
                \Hmcc\Review\ReviewService::completeBatch($batchAId, $viewerUser);
            },
            'viewer complete batch',
            403,
            'forbidden'
        );

        setup_user(get_user($reviewer2User));
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewer2User): void {
                hmcc_decision_decide($a1Res, 'keep', $reviewer2User);
            },
            'unassigned reviewer decide',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewer2User): void {
                hmcc_decision_defer($a1Res, true, $reviewer2User);
            },
            'unassigned reviewer defer',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($batchAId, $reviewer2User): void {
                \Hmcc\Review\ReviewService::completeBatch($batchAId, $reviewer2User);
            },
            'unassigned reviewer complete batch',
            403,
            'forbidden'
        );

        setup_user(get_user($reviewerUser));
        hmcc_review_test_expect_error(
            static function () use ($reviewerUser): void {
                hmcc_decision_decide(99999999, 'keep', $reviewerUser);
            },
            'unknown resource decide',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($reviewerUser): void {
                hmcc_decision_defer(99999999, true, $reviewerUser);
            },
            'unknown resource defer',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($reviewerUser): void {
                \Hmcc\Review\ReviewService::completeBatch(99999999, $reviewerUser);
            },
            'unknown batch complete',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewerUser): void {
                hmcc_decision_decide($a1Res, 'approve', $reviewerUser);
            },
            'invalid decision value',
            400,
            'invalid_decision'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewerUser): void {
                hmcc_decision_decide($a1Res, 'keep', $reviewerUser, str_repeat('x', 256));
            },
            'overlong decision note',
            400,
            'invalid_note'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewerUser): void {
                hmcc_decision_decide($a1Res, 'reject', $reviewerUser, null, 'not-allowed');
            },
            'invalid decision reason',
            400,
            'invalid_reason'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewerUser): void {
                \Hmcc\Review\ReviewService::decide($a1Res, 'keep', $reviewerUser);
            },
            'decide missing precondition',
            400,
            'precondition_required'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewerUser): void {
                \Hmcc\Review\ReviewService::decide($a1Res, 'keep', $reviewerUser, null, null, array('expected_updated_at' => ''));
            },
            'decide empty precondition',
            400,
            'precondition_required'
        );
        hmcc_review_test_expect_error(
            static function () use ($a1Res, $reviewerUser): void {
                \Hmcc\Review\ReviewService::defer($a1Res, true, $reviewerUser);
            },
            'defer missing precondition',
            400,
            'precondition_required'
        );
        $workflowPreconditionCases = array(
            array('label' => 'decide null precondition', 'action' => 'decide', 'options' => array('expected_updated_at' => null), 'code' => 'precondition_required'),
            array('label' => 'decide whitespace precondition', 'action' => 'decide', 'options' => array('expected_updated_at' => '   '), 'code' => 'precondition_required'),
            array('label' => 'decide boolean false expected_updated_at', 'action' => 'decide', 'options' => array('expected_updated_at' => false), 'code' => 'invalid_precondition'),
            array('label' => 'decide boolean true expected_updated_at', 'action' => 'decide', 'options' => array('expected_updated_at' => true), 'code' => 'invalid_precondition'),
            array('label' => 'decide zero expected_updated_at', 'action' => 'decide', 'options' => array('expected_updated_at' => 0), 'code' => 'invalid_precondition'),
            array('label' => 'decide array expected_updated_at', 'action' => 'decide', 'options' => array('expected_updated_at' => array()), 'code' => 'invalid_precondition'),
            array('label' => 'decide boolean expected_review_state', 'action' => 'decide', 'options' => array('expected_review_state' => false), 'code' => 'invalid_precondition'),
            array('label' => 'decide invalid expected_review_state', 'action' => 'decide', 'options' => array('expected_review_state' => 'bogus'), 'code' => 'invalid_precondition'),
            array('label' => 'decide malformed expected_deferred string', 'action' => 'decide', 'options' => array('expected_deferred' => 'maybe'), 'code' => 'invalid_precondition'),
            array('label' => 'decide malformed expected_deferred int', 'action' => 'decide', 'options' => array('expected_deferred' => 2), 'code' => 'invalid_precondition'),
            array('label' => 'decide array expected_deferred', 'action' => 'decide', 'options' => array('expected_deferred' => array()), 'code' => 'invalid_precondition'),
            array('label' => 'defer boolean false expected_updated_at', 'action' => 'defer', 'options' => array('expected_updated_at' => false), 'code' => 'invalid_precondition'),
            array('label' => 'defer zero expected_updated_at', 'action' => 'defer', 'options' => array('expected_updated_at' => 0), 'code' => 'invalid_precondition'),
            array('label' => 'defer null precondition', 'action' => 'defer', 'options' => array('expected_updated_at' => null), 'code' => 'precondition_required'),
            array('label' => 'defer whitespace precondition', 'action' => 'defer', 'options' => array('expected_updated_at' => '   '), 'code' => 'precondition_required'),
            array('label' => 'defer boolean expected_review_state', 'action' => 'defer', 'options' => array('expected_review_state' => false), 'code' => 'invalid_precondition'),
            array('label' => 'defer malformed expected_deferred string', 'action' => 'defer', 'options' => array('expected_deferred' => 'maybe'), 'code' => 'invalid_precondition'),
            array('label' => 'defer malformed expected_deferred int', 'action' => 'defer', 'options' => array('expected_deferred' => 3), 'code' => 'invalid_precondition'),
            array('label' => 'defer array expected_deferred', 'action' => 'defer', 'options' => array('expected_deferred' => array()), 'code' => 'invalid_precondition'),
        );
        foreach ($workflowPreconditionCases as $case) {
            hmcc_review_test_expect_error(
                static function () use ($case, $a1Res, $reviewerUser): void {
                    if ($case['action'] === 'decide') {
                        \Hmcc\Review\ReviewService::decide($a1Res, 'keep', $reviewerUser, null, null, $case['options']);
                    } else {
                        \Hmcc\Review\ReviewService::defer($a1Res, true, $reviewerUser, $case['options']);
                    }
                },
                $case['label'],
                400,
                $case['code']
            );
        }
        test_assert(
            (string) ps_value('SELECT review_state AS `value` FROM hmcc_item WHERE id = ?', array('i', $a1Id), '') === 'pending'
                && (int) ps_value("SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action IN ('item.decide','item.defer')", array('i', $a1Id), 0) === 0,
            'denied/invalid calls must not mutate items or write audit rows'
        );

        // ------------------------------------------------------------------
        // 5. Decisions, audit, defer/undo, resource preservation.
        // ------------------------------------------------------------------
        $keepA1 = hmcc_decision_decide($a1Res, 'keep', $reviewerUser, 'best shot', 'other');
        $a1Db = ps_query('SELECT * FROM hmcc_item WHERE id = ?', array('i', $a1Id))[0] ?? array();
        test_assert(
            ($keepA1['id'] ?? 0) === $a1Id
                && ($keepA1['resource_id'] ?? 0) === $a1Res
                && ($keepA1['review_state'] ?? '') === 'keep'
                && (int) ($keepA1['decided_by'] ?? 0) === $reviewerUser
                && ($keepA1['decided_at'] ?? null) !== null
                && ($keepA1['decision_note'] ?? '') === 'other: best shot'
                && (int) ($keepA1['deferred'] ?? -1) === 0
                && ($a1Db['review_state'] ?? '') === 'keep'
                && (int) ($a1Db['decided_by'] ?? 0) === $reviewerUser
                && ($a1Db['decision_note'] ?? '') === 'other: best shot',
            'decide keep should update item/note/actor, got response=' . var_export($keepA1, true) . ' db=' . var_export($a1Db, true)
        );
        $a1Audit = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action = 'item.decide' ORDER BY id ASC",
            array('i', $a1Id)
        );
        test_assert(count($a1Audit) === 1, 'keep decision should write one item.decide audit row, got ' . count($a1Audit));
        if (count($a1Audit) === 1) {
            $details = json_decode((string) $a1Audit[0]['details_json'], true);
            test_assert(
                (int) $a1Audit[0]['actor_user_id'] === $reviewerUser
                    && (int) $a1Audit[0]['event_id'] === $eventId
                    && is_array($details)
                    && ($details['decision'] ?? '') === 'keep'
                    && ($details['reason'] ?? '') === 'other'
                    && ($details['note'] ?? '') === 'best shot'
                    && ($details['decision_note'] ?? '') === 'other: best shot'
                    && (int) ($details['resource_id'] ?? 0) === $a1Res
                    && (int) ($details['batch_id'] ?? 0) === $batchAId
                    && ($details['before']['review_state'] ?? '') === 'pending'
                    && (int) ($details['before']['deferred'] ?? -1) === 0
                    && ($details['after']['review_state'] ?? '') === 'keep'
                    && (int) ($details['after']['deferred'] ?? -1) === 0
                    && (int) ($details['after']['decided_by'] ?? 0) === $reviewerUser,
                'item.decide audit row details mismatch: ' . var_export($details, true)
            );
        }

        // Upload retry/idempotency is unaffected by decisions.
        $resourceCountBeforeRetry = (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0);
        $itemCountBeforeRetry = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0);
        $retry = \Hmcc\Review\Uploader::acceptFile($batchAId, $reviewerUser, $jpegPath, 'Camera A 001.jpg', $jpegSize);
        test_assert(
            (int) ($retry['id'] ?? 0) === $a1Id
                && ($retry['review_state'] ?? '') === 'keep'
                && ($retry['deduplicated'] ?? false) === true
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0) === $resourceCountBeforeRetry
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0) === $itemCountBeforeRetry,
            'upload retry after a decision must return the same item with its decision intact and create no duplicates'
        );

        $rejectA2 = hmcc_decision_decide($a2Res, 'reject', $reviewerUser, null, 'blurry');
        test_assert(
            ($rejectA2['review_state'] ?? '') === 'reject'
                && ($rejectA2['decision_note'] ?? '') === 'blurry'
                && (int) ($rejectA2['decided_by'] ?? 0) === $reviewerUser,
            'decide reject with reason should store reason as decision_note, got ' . var_export($rejectA2, true)
        );
        $a2Db = ps_query('SELECT * FROM hmcc_item WHERE id = ?', array('i', $a2Id))[0] ?? array();
        test_assert(
            ($a2Db['review_state'] ?? '') === 'reject'
                && ($a2Db['quarantined_at'] ?? null) === null
                && ($a2Db['purge_after'] ?? null) === null
                && is_array(get_resource_data($a2Res, true))
                && is_file(get_resource_path($a2Res, true, '', false, 'jpg'))
                && (int) ps_value(
                    'SELECT COUNT(*) AS `value` FROM collection_resource WHERE collection = ? AND resource = ?',
                    array('i', $reviewId, 'i', $a2Res),
                    0
                ) === 1,
            'reject must not delete the resource/files or move/stage it for quarantine yet'
        );

        $pendingError = hmcc_review_test_expect_api_error(
            static function () use ($batchAId, $reviewerUser): void {
                \Hmcc\Review\ReviewService::completeBatch($batchAId, $reviewerUser);
            },
            'complete batch with pending item'
        );
        test_assert(
            $pendingError instanceof \Hmcc\ApiException
                && $pendingError->status === 409
                && $pendingError->errorCode === 'invalid_state'
                && stripos($pendingError->getMessage(), 'pending') !== false,
            'completion with a pending item should fail 409 with a clear pending message, got '
                . ($pendingError ? $pendingError->status . ' ' . $pendingError->errorCode . ' ' . $pendingError->getMessage() : 'none')
        );
        test_assert(
            (string) ps_value('SELECT status AS `value` FROM hmcc_batch WHERE id = ?', array('i', $batchAId), '') === 'uploading'
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'batch' AND object_id = ? AND action = 'batch.complete'",
                    array('i', $batchAId),
                    0
                ) === 0,
            'pending-item completion failure must not change batch status or write batch.complete audit'
        );

        // Undo pending before completion, then defer bookmark semantics.
        hmcc_decision_decide($a3Res, 'keep', $reviewerUser);
        $undoA3 = hmcc_decision_decide($a3Res, 'pending', $reviewerUser);
        test_assert(
            ($undoA3['review_state'] ?? '') === 'pending'
                && array_key_exists('decision_note', $undoA3) && $undoA3['decision_note'] === null
                && (int) ($undoA3['decided_by'] ?? 0) === $reviewerUser
                && ($undoA3['decided_at'] ?? null) !== null,
            'undo to pending should reset review_state and note before completion, got ' . var_export($undoA3, true)
        );
        $deferA3 = hmcc_decision_defer($a3Res, true, $reviewerUser);
        test_assert(
            (int) ($deferA3['deferred'] ?? -1) === 1
                && ($deferA3['review_state'] ?? '') === 'pending',
            'defer(true) should set deferred=1 without changing review_state, got ' . var_export($deferA3, true)
        );
        $deferAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action = 'item.defer' ORDER BY id ASC",
            array('i', $a3Id)
        );
        test_assert(count($deferAudit) === 1, 'defer should write item.defer audit row');
        if (count($deferAudit) === 1) {
            $d = json_decode((string) $deferAudit[0]['details_json'], true);
            test_assert(
                (int) $deferAudit[0]['actor_user_id'] === $reviewerUser
                    && (int) $deferAudit[0]['event_id'] === $eventId
                    && (int) ($d['before']['deferred'] ?? -1) === 0
                    && (int) ($d['after']['deferred'] ?? -1) === 1
                    && ($d['deferred'] ?? null) === true,
                'item.defer audit before/after mismatch: ' . var_export($d, true)
            );
        }
        $keepDeferredA3 = hmcc_decision_decide($a3Res, 'keep', $reviewerUser);
        test_assert(
            ($keepDeferredA3['review_state'] ?? '') === 'keep'
                && (int) ($keepDeferredA3['deferred'] ?? -1) === 1,
            'deciding keep/reject must preserve an existing deferred bookmark until cleared explicitly, got '
                . var_export($keepDeferredA3, true)
        );

        // Complete fails while deferred blocks.
        $deferredError = hmcc_review_test_expect_api_error(
            static function () use ($batchAId, $reviewerUser): void {
                \Hmcc\Review\ReviewService::completeBatch($batchAId, $reviewerUser);
            },
            'complete batch with deferred item'
        );
        test_assert(
            $deferredError instanceof \Hmcc\ApiException
                && $deferredError->status === 409
                && $deferredError->errorCode === 'invalid_state'
                && stripos($deferredError->getMessage(), 'deferred') !== false,
            'completion with a deferred item should fail 409 with a clear deferred message, got '
                . ($deferredError ? $deferredError->status . ' ' . $deferredError->errorCode . ' ' . $deferredError->getMessage() : 'none')
        );
        test_assert(
            (string) ps_value('SELECT status AS `value` FROM hmcc_batch WHERE id = ?', array('i', $batchAId), '') === 'uploading'
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'batch' AND object_id = ? AND action = 'batch.complete'",
                    array('i', $batchAId),
                    0
                ) === 0,
            'failed completion must not change batch status or write batch.complete audit'
        );
        $undeferA3 = hmcc_decision_defer($a3Res, false, $reviewerUser);
        test_assert(
            (int) ($undeferA3['deferred'] ?? -1) === 0
                && ($undeferA3['review_state'] ?? '') === 'keep',
            'defer(false) should clear bookmark without changing the keep decision, got ' . var_export($undeferA3, true)
        );
        test_assert(
            (int) ps_value(
                "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action = 'item.defer'",
                array('i', $a3Id),
                0
            ) === 2,
            'clearing deferred should write a second item.defer audit row'
        );

        // ------------------------------------------------------------------
        // 6. Optimistic preconditions (stale state/timestamp -> 409 conflict).
        // ------------------------------------------------------------------
        $a2Fresh = ps_query('SELECT review_state, updated_at FROM hmcc_item WHERE id = ?', array('i', $a2Id))[0] ?? array();
        $a2OldToken = (string) ($a2Fresh['updated_at'] ?? '');
        $a2KeepOpt = hmcc_decision_decide(
            $a2Res,
            'keep',
            $reviewerUser,
            null,
            null,
            array('expected_review_state' => 'reject', 'expected_updated_at' => $a2OldToken)
        );
        test_assert(
            ($a2KeepOpt['review_state'] ?? '') === 'keep'
                && ($a2KeepOpt['updated_at'] ?? '') !== ''
                && $a2KeepOpt['updated_at'] !== $a2OldToken,
            'matching expected state/timestamp should succeed and advance updated_at, got '
                . var_export($a2KeepOpt, true) . ' old=' . $a2OldToken
        );
        $a2AuditCount = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action = 'item.decide'",
            array('i', $a2Id),
            0
        );
        hmcc_review_test_expect_error(
            static function () use ($a2Res, $reviewerUser, $a2OldToken): void {
                hmcc_decision_decide(
                    $a2Res,
                    'reject',
                    $reviewerUser,
                    null,
                    null,
                    array('expected_updated_at' => $a2OldToken)
                );
            },
            'stale expected_updated_at conflict',
            409,
            'conflict'
        );
        hmcc_review_test_expect_error(
            static function () use ($a2Res, $reviewerUser): void {
                hmcc_decision_decide(
                    $a2Res,
                    'reject',
                    $reviewerUser,
                    null,
                    null,
                    array('expected_review_state' => 'pending')
                );
            },
            'stale expected_review_state conflict',
            409,
            'conflict'
        );
        test_assert(
            (string) ps_value('SELECT review_state AS `value` FROM hmcc_item WHERE id = ?', array('i', $a2Id), '') === 'keep'
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action = 'item.decide'",
                    array('i', $a2Id),
                    0
                ) === $a2AuditCount,
            'stale decision must not mutate item or add audit rows'
        );
        // Restore A2 to reject using fresh token/state.
        $a2Now = ps_query('SELECT review_state, updated_at FROM hmcc_item WHERE id = ?', array('i', $a2Id))[0] ?? array();
        $a2RejectFinal = hmcc_decision_decide(
            $a2Res,
            'reject',
            $reviewerUser,
            null,
            'duplicate',
            array(
                'expected_updated_at' => (string) ($a2Now['updated_at'] ?? ''),
                'expected_review_state' => (string) ($a2Now['review_state'] ?? ''),
            )
        );
        test_assert(
            ($a2RejectFinal['review_state'] ?? '') === 'reject'
                && ($a2RejectFinal['decision_note'] ?? '') === 'duplicate',
            'A2 should accept a fresh-token reject decision'
        );

        $a3Token = (string) ps_value('SELECT updated_at AS `value` FROM hmcc_item WHERE id = ?', array('i', $a3Id), '');
        hmcc_review_test_expect_error(
            static function () use ($a3Res, $reviewerUser): void {
                hmcc_decision_defer($a3Res, true, $reviewerUser, array('expected_deferred' => true));
            },
            'defer stale expected_deferred conflict',
            409,
            'conflict'
        );
        $deferOpt = hmcc_decision_defer(
            $a3Res,
            true,
            $reviewerUser,
            array('expected_deferred' => false, 'expected_updated_at' => $a3Token)
        );
        $a3NewToken = (string) ($deferOpt['updated_at'] ?? '');
        test_assert(
            (int) ($deferOpt['deferred'] ?? -1) === 1 && $a3NewToken !== '' && $a3NewToken !== $a3Token,
            'defer matching expected options should succeed and advance updated_at'
        );
        hmcc_review_test_expect_error(
            static function () use ($a3Res, $reviewerUser, $a3Token): void {
                hmcc_decision_defer($a3Res, false, $reviewerUser, array('expected_updated_at' => $a3Token));
            },
            'defer stale expected_updated_at conflict',
            409,
            'conflict'
        );
        $undeferOpt = hmcc_decision_defer(
            $a3Res,
            false,
            $reviewerUser,
            array('expected_updated_at' => $a3NewToken, 'expected_deferred' => true, 'expected_review_state' => 'keep')
        );
        test_assert((int) ($undeferOpt['deferred'] ?? -1) === 0, 'defer false with fresh token should clear deferred');

        // ------------------------------------------------------------------
        // 7. Lead decisions/completion on batch B; completed/locked states.
        // ------------------------------------------------------------------
        setup_user(get_user($leadUser));
        $leadKeepB1 = hmcc_decision_decide($b1Res, 'keep', $leadUser);
        $leadKeepB2 = hmcc_decision_decide($b2Res, 'keep', $leadUser);
        test_assert(
            ($leadKeepB1['review_state'] ?? '') === 'keep'
                && (int) ($leadKeepB1['decided_by'] ?? 0) === $leadUser
                && ($leadKeepB2['review_state'] ?? '') === 'keep'
                && (int) ($leadKeepB2['decided_by'] ?? 0) === $leadUser,
            'lead should be able to decide any item in the event'
        );
        $leadCompleteB = \Hmcc\Review\ReviewService::completeBatch($batchBId, $leadUser);
        $batchBDb = ps_query('SELECT * FROM hmcc_batch WHERE id = ?', array('i', $batchBId))[0] ?? array();
        test_assert(
            ($leadCompleteB['status'] ?? '') === 'reviewed'
                && (int) ($leadCompleteB['reviewed_by'] ?? 0) === $leadUser
                && ($leadCompleteB['reviewed_at'] ?? null) !== null
                && ($batchBDb['status'] ?? '') === 'reviewed'
                && (int) ($batchBDb['reviewed_by'] ?? 0) === $leadUser,
            'lead completeBatch should set reviewed/reviewed_by/reviewed_at, got ' . var_export($batchBDb, true)
        );
        $completeAuditB = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'batch' AND object_id = ? AND action = 'batch.complete'",
            array('i', $batchBId)
        );
        test_assert(
            count($completeAuditB) === 1
                && (int) $completeAuditB[0]['actor_user_id'] === $leadUser
                && (int) $completeAuditB[0]['event_id'] === $eventId,
            'batch.complete audit should record actor/event'
        );

        setup_user(get_user($reviewer2User));
        hmcc_review_test_expect_error(
            static function () use ($b1Res, $reviewer2User): void {
                hmcc_decision_decide($b1Res, 'reject', $reviewer2User);
            },
            'decide after batch reviewed',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($b1Res, $reviewer2User): void {
                hmcc_decision_defer($b1Res, true, $reviewer2User);
            },
            'defer after batch reviewed',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($batchBId, $reviewer2User): void {
                \Hmcc\Review\ReviewService::completeBatch($batchBId, $reviewer2User);
            },
            'complete after batch reviewed',
            409,
            'invalid_state'
        );

        // Batch void / event finalized/cancelled locks on our second event.
        setup_user(get_user($leadUser));
        ps_query("UPDATE hmcc_batch SET status = 'void', updated_at = NOW() WHERE id = ?", array('i', $batch2Id));
        hmcc_review_test_expect_error(
            static function () use ($lockRes, $leadUser): void {
                hmcc_decision_decide($lockRes, 'keep', $leadUser);
            },
            'decide in void batch',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($lockRes, $leadUser): void {
                hmcc_decision_defer($lockRes, true, $leadUser);
            },
            'defer in void batch',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($batch2Id, $leadUser): void {
                \Hmcc\Review\ReviewService::completeBatch($batch2Id, $leadUser);
            },
            'complete void batch',
            409,
            'invalid_state'
        );
        ps_query("UPDATE hmcc_batch SET status = 'analyzing', updated_at = NOW() WHERE id = ?", array('i', $batch2Id));
        ps_query("UPDATE hmcc_event SET status = 'finalized', updated_at = NOW() WHERE id = ?", array('i', $event2Id));
        hmcc_review_test_expect_error(
            static function () use ($lockRes, $leadUser): void {
                hmcc_decision_decide($lockRes, 'keep', $leadUser);
            },
            'decide in finalized event',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($lockRes, $leadUser): void {
                hmcc_decision_defer($lockRes, true, $leadUser);
            },
            'defer in finalized event',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($batch2Id, $leadUser): void {
                \Hmcc\Review\ReviewService::completeBatch($batch2Id, $leadUser);
            },
            'complete in finalized event',
            409,
            'invalid_state'
        );
        ps_query("UPDATE hmcc_event SET status = 'cancelled', updated_at = NOW() WHERE id = ?", array('i', $event2Id));
        hmcc_review_test_expect_error(
            static function () use ($lockRes, $leadUser): void {
                hmcc_decision_decide($lockRes, 'keep', $leadUser);
            },
            'decide in cancelled event',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($lockRes, $leadUser): void {
                hmcc_decision_defer($lockRes, true, $leadUser);
            },
            'defer in cancelled event',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($batch2Id, $leadUser): void {
                \Hmcc\Review\ReviewService::completeBatch($batch2Id, $leadUser);
            },
            'complete in cancelled event',
            409,
            'invalid_state'
        );

        // ------------------------------------------------------------------
        // 8. API actions: auth/CSRF/envelopes and completing batch A.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        $csrf = \Hmcc\Auth::csrfToken();

        // Read action still requires an authenticated session.
        $savedGlobals = array(
            'userref' => $GLOBALS['userref'] ?? null,
            'username' => $GLOBALS['username'] ?? null,
            'userpermissions' => $GLOBALS['userpermissions'] ?? null,
            'usersession' => $GLOBALS['usersession'] ?? null,
        );
        unset($GLOBALS['userref'], $GLOBALS['username'], $GLOBALS['userpermissions'], $GLOBALS['usersession']);
        $unauthList = \Hmcc\Api::handle('review.items.list', array('event_id' => $eventId));
        foreach ($savedGlobals as $key => $value) {
            if ($value !== null) {
                $GLOBALS[$key] = $value;
            }
        }
        setup_user(get_user($reviewerUser));
        test_assert(
            ($unauthList['ok'] ?? null) === false
                && ($unauthList['status'] ?? null) === 401
                && ($unauthList['error']['code'] ?? '') === 'unauthenticated',
            'unauthenticated review.items.list should return 401 envelope, got ' . var_export($unauthList, true)
        );

        setup_user(get_user($viewerUser));
        $viewerListApi = \Hmcc\Api::handle('review.items.list', array('event_id' => $eventId));
        test_assert(
            ($viewerListApi['ok'] ?? null) === false
                && ($viewerListApi['status'] ?? null) === 403
                && ($viewerListApi['error']['code'] ?? '') === 'forbidden',
            'viewer review.items.list should be forbidden 403, got ' . var_export($viewerListApi, true)
        );

        setup_user(get_user($reviewerUser));
        $csrf = \Hmcc\Auth::csrfToken();
        $apiList = \Hmcc\Api::handle('review.items.list', array(
            'event_id' => $eventId,
            'batch_id' => $batchAId,
            'filters' => array('review_state' => 'keep'),
        ));
        test_assert(
            ($apiList['ok'] ?? null) === true
                && count($apiList['data']['items'] ?? array()) === 2
                && (int) ($apiList['data']['counts']['total'] ?? -1) === 3
                && (int) ($apiList['data']['counts']['keep'] ?? -1) === 2
                && (int) ($apiList['data']['counts']['reject'] ?? -1) === 1
                && (int) ($apiList['data']['counts']['deferred'] ?? -1) === 0,
            'review.items.list API should return filtered items and scope counts, got ' . var_export($apiList, true)
        );

        $noCsrf = \Hmcc\Api::handle('review.items.decide', array(
            'resource_id' => $a3Res,
            'decision' => 'keep',
        ));
        test_assert(
            ($noCsrf['ok'] ?? null) === false && ($noCsrf['status'] ?? null) === 403
                && ($noCsrf['error']['code'] ?? '') === 'forbidden',
            'mutation without CSRF should be 403, got ' . var_export($noCsrf, true)
        );
        $apiInvalidDecision = \Hmcc\Api::handle('review.items.decide', array(
            'csrf_token' => $csrf,
            'resource_id' => $a1Res,
            'decision' => 'approve',
        ));
        test_assert(
            ($apiInvalidDecision['ok'] ?? null) === false
                && ($apiInvalidDecision['status'] ?? null) === 400
                && ($apiInvalidDecision['error']['code'] ?? '') === 'invalid_decision',
            'API invalid decision should return 400 validation envelope, got ' . var_export($apiInvalidDecision, true)
        );

        $a1BeforeMalformed = ps_query('SELECT review_state, deferred, updated_at, decided_by, decided_at, decision_note FROM hmcc_item WHERE id = ?', array('i', $a1Id))[0] ?? array();
        $a1AuditBeforeMalformed = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action IN ('item.decide','item.defer')",
            array('i', $a1Id),
            0
        );
        $apiDecideNoPre = \Hmcc\Api::handle('review.items.decide', array(
            'csrf_token' => $csrf,
            'resource_id' => $a1Res,
            'decision' => 'keep',
        ));
        $apiDeferNoPre = \Hmcc\Api::handle('review.items.defer', array(
            'csrf_token' => $csrf,
            'resource_id' => $a1Res,
            'deferred' => true,
        ));
        test_assert(
            ($apiDecideNoPre['ok'] ?? null) === false
                && ($apiDecideNoPre['status'] ?? null) === 400
                && ($apiDecideNoPre['error']['code'] ?? '') === 'precondition_required'
                && ($apiDeferNoPre['ok'] ?? null) === false
                && ($apiDeferNoPre['status'] ?? null) === 400
                && ($apiDeferNoPre['error']['code'] ?? '') === 'precondition_required',
            'API missing precondition should return 400 precondition_required, got decide='
                . var_export($apiDecideNoPre, true) . ' defer=' . var_export($apiDeferNoPre, true)
        );

        $apiPreconditionCases = array(
            array('label' => 'API decide expected_updated_at false', 'action' => 'review.items.decide', 'fields' => array('resource_id' => $a1Res, 'decision' => 'keep', 'expected_updated_at' => false), 'code' => 'invalid_precondition'),
            array('label' => 'API decide expected_updated_at 0', 'action' => 'review.items.decide', 'fields' => array('resource_id' => $a1Res, 'decision' => 'keep', 'expected_updated_at' => 0), 'code' => 'invalid_precondition'),
            array('label' => 'API decide expected_updated_at empty array', 'action' => 'review.items.decide', 'fields' => array('resource_id' => $a1Res, 'decision' => 'keep', 'expected_updated_at' => array()), 'code' => 'invalid_precondition'),
            array('label' => 'API decide expected_review_state false', 'action' => 'review.items.decide', 'fields' => array('resource_id' => $a1Res, 'decision' => 'keep', 'expected_review_state' => false), 'code' => 'invalid_precondition'),
            array('label' => 'API decide expected_deferred malformed', 'action' => 'review.items.decide', 'fields' => array('resource_id' => $a1Res, 'decision' => 'keep', 'expected_deferred' => 'maybe'), 'code' => 'invalid_precondition'),
            array('label' => 'API decide whitespace expected_updated_at', 'action' => 'review.items.decide', 'fields' => array('resource_id' => $a1Res, 'decision' => 'keep', 'expected_updated_at' => '   '), 'code' => 'precondition_required'),
            array('label' => 'API defer expected_updated_at false', 'action' => 'review.items.defer', 'fields' => array('resource_id' => $a1Res, 'deferred' => true, 'expected_updated_at' => false), 'code' => 'invalid_precondition'),
            array('label' => 'API defer expected_updated_at 0', 'action' => 'review.items.defer', 'fields' => array('resource_id' => $a1Res, 'deferred' => true, 'expected_updated_at' => 0), 'code' => 'invalid_precondition'),
            array('label' => 'API defer expected_review_state malformed', 'action' => 'review.items.defer', 'fields' => array('resource_id' => $a1Res, 'deferred' => true, 'expected_review_state' => 'bogus'), 'code' => 'invalid_precondition'),
            array('label' => 'API defer expected_deferred empty array', 'action' => 'review.items.defer', 'fields' => array('resource_id' => $a1Res, 'deferred' => true, 'expected_deferred' => array()), 'code' => 'invalid_precondition'),
            array('label' => 'API defer whitespace expected_updated_at', 'action' => 'review.items.defer', 'fields' => array('resource_id' => $a1Res, 'deferred' => true, 'expected_updated_at' => '   '), 'code' => 'precondition_required'),
        );
        foreach ($apiPreconditionCases as $case) {
            $apiBadPre = \Hmcc\Api::handle($case['action'], array_merge(
                array('csrf_token' => $csrf),
                $case['fields']
            ));
            test_assert(
                ($apiBadPre['ok'] ?? null) === false
                    && ($apiBadPre['status'] ?? null) === 400
                    && ($apiBadPre['error']['code'] ?? '') === $case['code'],
                $case['label'] . ' should return 400 ' . $case['code'] . ', got ' . var_export($apiBadPre, true)
            );
        }
        $a1AfterMalformed = ps_query('SELECT review_state, deferred, updated_at, decided_by, decided_at, decision_note FROM hmcc_item WHERE id = ?', array('i', $a1Id))[0] ?? array();
        $a1AuditAfterMalformed = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action IN ('item.decide','item.defer')",
            array('i', $a1Id),
            0
        );
        test_assert(
            $a1AfterMalformed === $a1BeforeMalformed && $a1AuditAfterMalformed === $a1AuditBeforeMalformed,
            'missing/malformed API preconditions must not mutate A1 or add audit rows, before=' . var_export($a1BeforeMalformed, true)
                . ' after=' . var_export($a1AfterMalformed, true)
                . ' audits=' . $a1AuditBeforeMalformed . '/' . $a1AuditAfterMalformed
        );

        // Nested `input` payload is accepted for decisions.
        $a3TokenForApi = (string) ps_value(
            'SELECT updated_at AS `value` FROM hmcc_item WHERE id = ?',
            array('i', $a3Id),
            ''
        );
        $apiDecide = \Hmcc\Api::handle('review.items.decide', array(
            'csrf_token' => $csrf,
            'input' => array(
                'resource_id' => $a3Res,
                'decision' => 'keep',
                'note' => 'api note',
                'expected_updated_at' => $a3TokenForApi,
            ),
        ));
        test_assert(
            ($apiDecide['ok'] ?? null) === true
                && ($apiDecide['data']['review_state'] ?? '') === 'keep'
                && ($apiDecide['data']['decision_note'] ?? '') === 'api note'
                && (int) ($apiDecide['data']['decided_by'] ?? 0) === $reviewerUser,
            'review.items.decide should accept nested input payload, got ' . var_export($apiDecide, true)
        );

        setup_user(get_user($reviewer2User));
        $csrf2 = \Hmcc\Auth::csrfToken();
        $apiUnassigned = \Hmcc\Api::handle('review.items.decide', array(
            'csrf_token' => $csrf2,
            'resource_id' => $a3Res,
            'decision' => 'reject',
        ));
        test_assert(
            ($apiUnassigned['ok'] ?? null) === false && ($apiUnassigned['status'] ?? null) === 403
                && ($apiUnassigned['error']['code'] ?? '') === 'forbidden',
            'API unassigned reviewer decision should be 403, got ' . var_export($apiUnassigned, true)
        );

        setup_user(get_user($reviewerUser));
        $csrf = \Hmcc\Auth::csrfToken();
        $apiMissing = \Hmcc\Api::handle('review.items.decide', array(
            'csrf_token' => $csrf,
            'resource_id' => 99999999,
            'decision' => 'keep',
        ));
        test_assert(
            ($apiMissing['ok'] ?? null) === false && ($apiMissing['status'] ?? null) === 404
                && ($apiMissing['error']['code'] ?? '') === 'not_found',
            'API unknown resource should be 404, got ' . var_export($apiMissing, true)
        );
        $apiStale = \Hmcc\Api::handle('review.items.decide', array(
            'csrf_token' => $csrf,
            'resource_id' => $a2Res,
            'decision' => 'keep',
            'expected_review_state' => 'pending',
        ));
        test_assert(
            ($apiStale['ok'] ?? null) === false && ($apiStale['status'] ?? null) === 409
                && ($apiStale['error']['code'] ?? '') === 'conflict',
            'API stale expected state should return 409 conflict, got ' . var_export($apiStale, true)
        );

        $a3TokenForDeferOn = (string) ps_value(
            'SELECT updated_at AS `value` FROM hmcc_item WHERE id = ?',
            array('i', $a3Id),
            ''
        );
        $apiDeferOn = \Hmcc\Api::handle('review.items.defer', array(
            'csrf_token' => $csrf,
            'resource_id' => $a3Res,
            'deferred' => true,
            'expected_updated_at' => $a3TokenForDeferOn,
        ));
        $a3TokenForDeferOff = (string) ps_value(
            'SELECT updated_at AS `value` FROM hmcc_item WHERE id = ?',
            array('i', $a3Id),
            ''
        );
        $apiDeferOff = \Hmcc\Api::handle('review.items.defer', array(
            'csrf_token' => $csrf,
            'resource_id' => $a3Res,
            'deferred' => false,
            'expected_updated_at' => $a3TokenForDeferOff,
        ));
        test_assert(
            ($apiDeferOn['ok'] ?? null) === true
                && (int) ($apiDeferOn['data']['deferred'] ?? -1) === 1
                && ($apiDeferOff['ok'] ?? null) === true
                && (int) ($apiDeferOff['data']['deferred'] ?? -1) === 0,
            'review.items.defer API should toggle deferred, got on=' . var_export($apiDeferOn, true)
                . ' off=' . var_export($apiDeferOff, true)
        );

        $apiCompleteNoCsrf = \Hmcc\Api::handle('review.batches.complete', array('batch_id' => $batchAId));
        test_assert(
            ($apiCompleteNoCsrf['ok'] ?? null) === false && ($apiCompleteNoCsrf['status'] ?? null) === 403,
            'review.batches.complete without CSRF should be 403'
        );
        $apiComplete = \Hmcc\Api::handle('review.batches.complete', array(
            'csrf_token' => $csrf,
            'batch_id' => $batchAId,
        ));
        test_assert(
            ($apiComplete['ok'] ?? null) === true
                && ($apiComplete['data']['status'] ?? '') === 'reviewed'
                && (int) ($apiComplete['data']['reviewed_by'] ?? 0) === $reviewerUser
                && ($apiComplete['data']['reviewed_at'] ?? null) !== null,
            'review.batches.complete API should complete batch A, got ' . var_export($apiComplete, true)
        );

        // Post-completion: batch row, audit, decisions preserved, read-only list.
        $batchADb = ps_query('SELECT * FROM hmcc_batch WHERE id = ?', array('i', $batchAId))[0] ?? array();
        test_assert(
            ($batchADb['status'] ?? '') === 'reviewed'
                && (int) ($batchADb['reviewed_by'] ?? 0) === $reviewerUser
                && ($batchADb['reviewed_at'] ?? null) !== null,
            'batch A DB row should be reviewed with reviewer/time, got ' . var_export($batchADb, true)
        );
        $batchAAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'batch' AND object_id = ? AND action = 'batch.complete' ORDER BY id ASC",
            array('i', $batchAId)
        );
        test_assert(count($batchAAudit) === 1, 'batch A completion should write exactly one batch.complete audit row');
        if (count($batchAAudit) === 1) {
            $bd = json_decode((string) $batchAAudit[0]['details_json'], true);
            test_assert(
                (int) $batchAAudit[0]['actor_user_id'] === $reviewerUser
                    && (int) $batchAAudit[0]['event_id'] === $eventId
                    && ($bd['before']['status'] ?? '') === 'uploading'
                    && ($bd['after']['status'] ?? '') === 'reviewed'
                    && (int) ($bd['after']['reviewed_by'] ?? 0) === $reviewerUser
                    && ($bd['after']['reviewed_at'] ?? null) !== null
                    && (int) ($bd['counts']['total'] ?? -1) === 3
                    && (int) ($bd['counts']['keep'] ?? -1) === 2
                    && (int) ($bd['counts']['reject'] ?? -1) === 1
                    && (int) ($bd['counts']['pending'] ?? -1) === 0
                    && (int) ($bd['counts']['deferred'] ?? -1) === 0,
                'batch.complete audit details before/after/counts mismatch: ' . var_export($bd, true)
            );
        }
        $finalStates = array();
        foreach (ps_query('SELECT id, review_state, deferred, decided_by FROM hmcc_item WHERE batch_id = ? ORDER BY id', array('i', $batchAId)) as $r) {
            $finalStates[(int) $r['id']] = $r;
        }
        test_assert(
            ($finalStates[$a1Id]['review_state'] ?? '') === 'keep'
                && ($finalStates[$a2Id]['review_state'] ?? '') === 'reject'
                && ($finalStates[$a3Id]['review_state'] ?? '') === 'keep'
                && (int) ($finalStates[$a1Id]['deferred'] ?? -1) === 0
                && (int) ($finalStates[$a2Id]['deferred'] ?? -1) === 0
                && (int) ($finalStates[$a3Id]['deferred'] ?? -1) === 0,
            'completion must preserve item decisions/deferred state, got ' . json_encode($finalStates)
        );

        $listAfterComplete = \Hmcc\Review\ReviewService::listItems($eventId, $batchAId, array(), $reviewerUser);
        $allReadOnly = true;
        foreach ($listAfterComplete['items'] as $row) {
            if (($row['can_decide'] ?? null) !== false) {
                $allReadOnly = false;
            }
        }
        test_assert(
            count($listAfterComplete['items']) === 3 && $allReadOnly,
            'assigned reviewer can still view reviewed batch with can_decide=false'
        );
        hmcc_review_test_expect_error(
            static function () use ($a3Res, $reviewerUser): void {
                hmcc_decision_decide($a3Res, 'reject', $reviewerUser);
            },
            'post-completion decide locked',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($a3Res, $reviewerUser): void {
                hmcc_decision_defer($a3Res, true, $reviewerUser);
            },
            'post-completion defer locked',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($batchAId, $reviewerUser): void {
                \Hmcc\Review\ReviewService::completeBatch($batchAId, $reviewerUser);
            },
            'repeat completion rejected',
            409,
            'invalid_state'
        );
        $apiLocked = \Hmcc\Api::handle('review.items.decide', array(
            'csrf_token' => $csrf,
            'resource_id' => $a3Res,
            'decision' => 'reject',
        ));
        test_assert(
            ($apiLocked['ok'] ?? null) === false && ($apiLocked['status'] ?? null) === 409
                && ($apiLocked['error']['code'] ?? '') === 'invalid_state',
            'API decision after reviewed batch should return 409 invalid_state, got ' . var_export($apiLocked, true)
        );
        $apiCompleteAgain = \Hmcc\Api::handle('review.batches.complete', array(
            'csrf_token' => $csrf,
            'batch_id' => $batchAId,
        ));
        test_assert(
            ($apiCompleteAgain['ok'] ?? null) === false && ($apiCompleteAgain['status'] ?? null) === 409,
            'API repeat completion should return 409'
        );

        // ------------------------------------------------------------------
        // 9. Upload admission vs completeBatch/closeBatch interleaving.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        $raceBatch = \Hmcc\Review\Events::createBatch($eventId, 'Race Card', $reviewerUser, 0);
        $raceBatchId = (int) ($raceBatch['id'] ?? 0);
        test_assert($raceBatchId > 0, 'race test batch should be created');
        $raceItem = \Hmcc\Review\Uploader::acceptFile($raceBatchId, $reviewerUser, $jpegPath, 'Race 001.jpg', $jpegSize);
        $fixtures['resources'][] = (int) ($raceItem['resource_id'] ?? 0);
        $raceItemId = (int) ($raceItem['id'] ?? 0);
        $raceRes = (int) ($raceItem['resource_id'] ?? 0);
        $raceKeep = hmcc_decision_decide($raceRes, 'keep', $reviewerUser);
        test_assert(
            $raceItemId > 0 && ($raceKeep['review_state'] ?? '') === 'keep',
            'race batch initial item should be uploaded and kept'
        );

        $statusRows = ps_query("SHOW TABLE STATUS LIKE 'resource'", array());
        $raceNextResourceId = (int) ($statusRows[0]['Auto_increment'] ?? 0);
        if ($raceNextResourceId > 0) {
            $fixtures['resources'][] = $raceNextResourceId;
        }
        $raceCountsBefore = array(
            'resource' => (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0),
            'item' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0),
            'job' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0),
            'upload_audit' => (int) ps_value(
                "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action = 'item.upload' AND event_id = ?",
                array('i', $eventId),
                0
            ),
        );
        \Hmcc\Review\Uploader::setBeforeAdmissionHook(
            static function () use ($raceBatchId, $leadUser, $reviewerUser): void {
                setup_user(get_user($leadUser));
                \Hmcc\Review\ReviewService::completeBatch($raceBatchId, $leadUser);
                setup_user(get_user($reviewerUser));
            }
        );
        $raceError = hmcc_review_test_expect_api_error(
            static function () use ($raceBatchId, $reviewerUser, $jpegPath, $jpegSize): void {
                \Hmcc\Review\Uploader::acceptFile($raceBatchId, $reviewerUser, $jpegPath, 'Race 002.jpg', $jpegSize);
            },
            'upload racing with completeBatch'
        );
        \Hmcc\Review\Uploader::setBeforeAdmissionHook(null);
        test_assert(
            $raceError instanceof \Hmcc\ApiException
                && $raceError->status === 409
                && $raceError->errorCode === 'batch_closed',
            'upload that lost the race to completeBatch should abort 409 batch_closed, got '
                . ($raceError ? $raceError->status . ' ' . $raceError->errorCode . ' ' . $raceError->getMessage() : 'none')
        );
        $raceBatchDb = ps_query('SELECT * FROM hmcc_batch WHERE id = ?', array('i', $raceBatchId))[0] ?? array();
        $raceItems = ps_query('SELECT * FROM hmcc_item WHERE batch_id = ? ORDER BY id', array('i', $raceBatchId));
        $racePending = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM hmcc_item WHERE batch_id = ? AND (review_state = 'pending' OR deferred = 1)",
            array('i', $raceBatchId),
            0
        );
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        test_assert(
            ($raceBatchDb['status'] ?? '') === 'reviewed'
                && (int) ($raceBatchDb['reviewed_by'] ?? 0) === $leadUser
                && count($raceItems) === 1
                && (int) ($raceItems[0]['id'] ?? 0) === $raceItemId
                && ($raceItems[0]['original_filename'] ?? '') === 'Race 001.jpg'
                && ($raceItems[0]['review_state'] ?? '') === 'keep'
                && $racePending === 0,
            'reviewed race batch must never end with a pending/deferred item, got items=' . var_export($raceItems, true)
        );
        test_assert(
            get_resource_data($raceNextResourceId, true) === false
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE batch_id = ? AND original_filename = ?', array('i', $raceBatchId, 's', 'Race 002.jpg'), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job WHERE dedupe_key = ?', array('s', 'analyze_item:' . $raceNextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0) === $raceCountsBefore['resource']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0) === $raceCountsBefore['item']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $raceCountsBefore['job']
                && (int) ps_value("SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action = 'item.upload' AND event_id = ?", array('i', $eventId), 0) === $raceCountsBefore['upload_audit'],
            'aborted race upload must clean its staging resource and leave no item/job/upload-audit rows'
        );

        $closeRaceBatch = \Hmcc\Review\Events::createBatch($eventId, 'Close Race Card', $reviewerUser, 0);
        $closeRaceBatchId = (int) ($closeRaceBatch['id'] ?? 0);
        test_assert($closeRaceBatchId > 0, 'close-race batch should be created');
        $statusRows = ps_query("SHOW TABLE STATUS LIKE 'resource'", array());
        $closeRaceNextResourceId = (int) ($statusRows[0]['Auto_increment'] ?? 0);
        if ($closeRaceNextResourceId > 0) {
            $fixtures['resources'][] = $closeRaceNextResourceId;
        }
        $closeRaceCountsBefore = array(
            'resource' => (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0),
            'item' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0),
            'job' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0),
        );
        \Hmcc\Review\Uploader::setBeforeAdmissionHook(
            static function () use ($closeRaceBatchId, $reviewerUser): void {
                \Hmcc\Review\Uploader::closeBatch($closeRaceBatchId, $reviewerUser);
            }
        );
        $closeRaceError = hmcc_review_test_expect_api_error(
            static function () use ($closeRaceBatchId, $reviewerUser, $jpegPath, $jpegSize): void {
                \Hmcc\Review\Uploader::acceptFile($closeRaceBatchId, $reviewerUser, $jpegPath, 'Close Race 001.jpg', $jpegSize);
            },
            'upload racing with closeBatch'
        );
        \Hmcc\Review\Uploader::setBeforeAdmissionHook(null);
        test_assert(
            $closeRaceError instanceof \Hmcc\ApiException
                && $closeRaceError->status === 409
                && $closeRaceError->errorCode === 'batch_closed',
            'upload that lost the race to closeBatch should abort 409 batch_closed, got '
                . ($closeRaceError ? $closeRaceError->status . ' ' . $closeRaceError->errorCode . ' ' . $closeRaceError->getMessage() : 'none')
        );
        $closeRaceDb = ps_query('SELECT * FROM hmcc_batch WHERE id = ?', array('i', $closeRaceBatchId))[0] ?? array();
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        test_assert(
            ($closeRaceDb['status'] ?? '') === 'ready'
                && ($closeRaceDb['analyzed_at'] ?? null) !== null
                && ($closeRaceDb['upload_closed_at'] ?? null) !== null
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE batch_id = ?', array('i', $closeRaceBatchId), 0) === 0
                && get_resource_data($closeRaceNextResourceId, true) === false
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job WHERE dedupe_key = ?', array('s', 'analyze_item:' . $closeRaceNextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0) === $closeRaceCountsBefore['resource']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0) === $closeRaceCountsBefore['item']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $closeRaceCountsBefore['job'],
            'aborted close-race upload must leave the batch closed ready with no item/resource/job rows, got '
                . var_export($closeRaceDb, true)
        );

        // Batch lifecycle: closeBatch with completed analyses -> ready/analyzed_at;
        // first human decision on a ready batch moves it to in_review.
        setup_user(get_user($reviewerUser));
        $lifecycleBatch = \Hmcc\Review\Events::createBatch($eventId, 'Lifecycle Card', $reviewerUser, 0);
        $lifecycleBatchId = (int) ($lifecycleBatch['id'] ?? 0);
        test_assert($lifecycleBatchId > 0, 'lifecycle batch should be created');
        $lifecycleItem = \Hmcc\Review\Uploader::acceptFile(
            $lifecycleBatchId,
            $reviewerUser,
            $jpegPath,
            'Lifecycle 001.jpg',
            $jpegSize
        );
        $fixtures['resources'][] = (int) ($lifecycleItem['resource_id'] ?? 0);
        $lifecycleItemId = (int) ($lifecycleItem['id'] ?? 0);
        $lifecycleRes = (int) ($lifecycleItem['resource_id'] ?? 0);
        ps_query(
            "UPDATE hmcc_item
                SET captured_at = '2031-09-14 09:30:00', captured_at_raw = '2031:09:14 09:30:00',
                    time_source = 'exif', analysis_state = 'ready', updated_at = NOW()
              WHERE id = ?",
            array('i', $lifecycleItemId)
        );
        $closedReady = \Hmcc\Review\Uploader::closeBatch($lifecycleBatchId, $reviewerUser);
        test_assert(
            ($closedReady['status'] ?? '') === 'ready'
                && ($closedReady['upload_closed_at'] ?? null) !== null
                && ($closedReady['analyzed_at'] ?? null) !== null,
            'closeBatch with all analyses complete should set ready and analyzed_at, got '
                . var_export($closedReady, true)
        );
        $lifecycleKeep = hmcc_decision_decide($lifecycleRes, 'keep', $reviewerUser);
        $lifecycleBatchDb = ps_query('SELECT * FROM hmcc_batch WHERE id = ?', array('i', $lifecycleBatchId))[0] ?? array();
        test_assert(
            ($lifecycleKeep['review_state'] ?? '') === 'keep'
                && ($lifecycleBatchDb['status'] ?? '') === 'in_review',
            'decide on a ready batch should move batch status to in_review, got '
                . var_export($lifecycleBatchDb, true)
        );
    } finally {
        if (class_exists('Hmcc\\Review\\Uploader')) {
            \Hmcc\Review\Uploader::setBeforeAdmissionHook(null);
        }
        // Remove duplicate-run rows created for this test event only.
        if ($eventId > 0) {
            try {
                ps_query(
                    'DELETE FROM hmcc_duplicate_member
                      WHERE group_id IN (SELECT id FROM hmcc_duplicate_group WHERE event_id = ?)',
                    array('i', $eventId)
                );
                ps_query('DELETE FROM hmcc_duplicate_group WHERE event_id = ?', array('i', $eventId));
                ps_query('DELETE FROM hmcc_duplicate_run WHERE event_id = ?', array('i', $eventId));
            } catch (\Throwable $ignore) {
                // Best-effort duplicate fixture cleanup.
            }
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

function hmcc_decision_current_item_state(int $resourceId): array
{
    $rows = ps_query(
        'SELECT review_state, deferred, updated_at FROM hmcc_item WHERE resource_id = ? LIMIT 1',
        array('i', $resourceId)
    );
    return $rows[0] ?? array();
}

function hmcc_decision_decide(
    int $resourceId,
    string $decision,
    int $userId,
    ?string $note = null,
    ?string $reason = null,
    ?array $options = null
): array {
    if ($options === null) {
        $state = hmcc_decision_current_item_state($resourceId);
        $options = array('expected_updated_at' => (string) ($state['updated_at'] ?? ''));
    }
    return \Hmcc\Review\ReviewService::decide($resourceId, $decision, $userId, $note, $reason, $options);
}

function hmcc_decision_defer(int $resourceId, bool $deferred, int $userId, ?array $options = null): array
{
    if ($options === null) {
        $state = hmcc_decision_current_item_state($resourceId);
        $options = array('expected_updated_at' => (string) ($state['updated_at'] ?? ''));
    }
    return \Hmcc\Review\ReviewService::defer($resourceId, $deferred, $userId, $options);
}
