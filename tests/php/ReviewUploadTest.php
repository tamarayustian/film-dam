<?php
/**
 * Task 4 — Card staging upload tests.
 *
 * Covers Hmcc\Review\Uploader::acceptFile():
 *  - permissions (hmcc_review + batch assignment/lead, viewer denied)
 *  - extension/MIME allow-list rejects .exe/.txt/spoofed JPEG cleanly
 *  - accepts a tiny JPEG, creates a hidden _Review staging resource via core
 *    upload/collection functions, hmcc_item + queued analyze_item hmcc_job +
 *    audit, and keeps Library search/asset isolated from viewers
 *  - idempotent retry on (batch_id, original_filename, file_size)
 *  - batch close blocks further uploads
 *  - review.batches.upload API action
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function test_reviewupload()
{
    hmcc_review_test_require('include/Review/Setup.php');
    hmcc_review_test_require('include/Review/Events.php');
    hmcc_review_test_require('include/Review/Uploader.php');
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Library.php';

    $token = 'RUPL' . strtoupper(bin2hex(random_bytes(4)));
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

    try {
        include_plugin_config('hmcc_workspace');
        setup_user(get_user(1));
        // Keep tests fast/offline: do not trigger official CLIP/faces processing
        // on upload in this test (previews still generate normally).
        $GLOBALS['clip_vector_on_upload'] = false;
        $GLOBALS['faces_detect_on_upload'] = false;
        $GLOBALS['faces_tag_on_upload'] = false;

        // ------------------------------------------------------------------
        // 1. Disposable fixtures: workspace, action field, roles/users, setup.
        // ------------------------------------------------------------------
        $workspaceId = hmcc_review_test_create_collection('HMCC Upload Workspace ' . $token, 1);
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

        $leadGroup = hmcc_review_test_create_group('HMCC U Lead ' . $token, 'hmcc_manage_events,hmcc_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC U Reviewer ' . $token, 'hmcc_review');
        $reviewer2Group = hmcc_review_test_create_group('HMCC U Reviewer2 ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC U Viewer ' . $token, 's');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup, $reviewer2Group, $viewerGroup);

        $leadUser = hmcc_review_test_create_user('hmcc_up_lead_' . strtolower($token), $leadGroup, 'HMCC Upload Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_up_rev_' . strtolower($token), $reviewerGroup, 'HMCC Upload Reviewer');
        $reviewer2User = hmcc_review_test_create_user('hmcc_up_rev2_' . strtolower($token), $reviewer2Group, 'HMCC Upload Reviewer 2');
        $viewerUser = hmcc_review_test_create_user('hmcc_up_view_' . strtolower($token), $viewerGroup, 'HMCC Upload Viewer');
        $fixtures['users'] = array($leadUser, $reviewerUser, $reviewer2User, $viewerUser);

        // Run setup as admin so it creates/attaches the test groups.
        setup_user(get_user(1));
        $structure = \Hmcc\Review\Setup::ensureStructure($workspaceId);
        $libraryId = (int) ($structure['library_id'] ?? 0);
        $reviewId = (int) ($structure['review_id'] ?? 0);
        $quarantineId = (int) ($structure['quarantine_id'] ?? 0);
        $fixtures['collections'][] = $libraryId;
        $fixtures['collections'][] = $reviewId;
        $fixtures['collections'][] = $quarantineId;
        test_assert(
            $libraryId > 0 && $reviewId > 0 && $quarantineId > 0,
            'setup should provide library/review/quarantine collections, got ' . var_export($structure, true)
        );

        // Event + assigned batch created by lead.
        setup_user(get_user($leadUser));
        $eventDate = date('Y-m-d', strtotime('2031-09-14'));
        $event = \Hmcc\Review\Events::create($leadUser, $eventDate, 'Upload Event ' . $token);
        $eventId = (int) ($event['id'] ?? 0);
        test_assert($eventId > 0, 'upload test event should be created');

        setup_user(get_user($reviewerUser));
        $batch = \Hmcc\Review\Events::createBatch($eventId, 'Camera A', $reviewerUser, 0);
        $batchId = (int) ($batch['id'] ?? 0);
        test_assert($batchId > 0, 'upload test batch should be created');

        // Tiny valid JPEG + invalid fixtures in host temp dir (never /data).
        $jpegPath = hmcc_review_test_tiny_jpeg('hmcc_tiny_' . strtolower($token) . '.jpg');
        $jpeg2Path = hmcc_review_test_tiny_jpeg('hmcc_tiny2_' . strtolower($token) . '.jpg');
        $exePath = sys_get_temp_dir() . '/hmcc_bad_' . strtolower($token) . '.exe';
        $txtPath = sys_get_temp_dir() . '/hmcc_bad_' . strtolower($token) . '.txt';
        $fakeJpgPath = sys_get_temp_dir() . '/hmcc_fake_' . strtolower($token) . '.jpg';
        file_put_contents($exePath, "MZ-not-a-real-executable\n");
        file_put_contents($txtPath, "plain text notes\n");
        file_put_contents($fakeJpgPath, "this is not a jpeg image\n");
        $tempFiles = array($jpegPath, $jpeg2Path, $exePath, $txtPath, $fakeJpgPath);

        $jpegHash = hash_file('sha256', $jpegPath);
        $jpegSize = filesize($jpegPath);
        test_assert($jpegSize > 0 && $jpegHash !== false, 'tiny JPEG fixture should have content');

        // ------------------------------------------------------------------
        // 2. Permission enforcement: viewer / unassigned reviewer denied.
        // ------------------------------------------------------------------
        $resourcesBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0);
        $itemsBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0);
        $jobsBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0);
        $auditsBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0);

        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($batchId, $viewerUser, $jpegPath, $jpegSize): void {
                \Hmcc\Review\Uploader::acceptFile($batchId, $viewerUser, $jpegPath, 'Camera A 001.jpg', $jpegSize);
            },
            'viewer upload',
            403,
            'forbidden'
        );

        setup_user(get_user($reviewer2User));
        hmcc_review_test_expect_error(
            static function () use ($batchId, $reviewer2User, $jpegPath, $jpegSize): void {
                \Hmcc\Review\Uploader::acceptFile($batchId, $reviewer2User, $jpegPath, 'Camera A 001.jpg', $jpegSize);
            },
            'unassigned reviewer upload',
            403,
            'forbidden'
        );

        // Viewer denied batch close as well.
        hmcc_review_test_expect_error(
            static function () use ($batchId, $viewerUser): void {
                \Hmcc\Review\Uploader::closeBatch($batchId, $viewerUser);
            },
            'viewer batch close',
            403,
            'forbidden'
        );

        $assertNoUploadRows = static function (string $label) use ($resourcesBefore, $itemsBefore, $jobsBefore, $auditsBefore): void {
            test_assert(
                (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0) === $resourcesBefore
                    && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0) === $itemsBefore
                    && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $jobsBefore
                    && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0) === $auditsBefore,
                $label . ': failed upload must not create resource/item/job/audit rows'
            );
        };
        $assertNoUploadRows('permission-denied upload');

        // ------------------------------------------------------------------
        // 3. Validation rejects .exe, .txt, spoofed JPEG, empty/missing files.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        foreach (array(
            array('path' => $exePath, 'name' => 'payload.exe', 'label' => '.exe'),
            array('path' => $txtPath, 'name' => 'notes.txt', 'label' => '.txt'),
            array('path' => $fakeJpgPath, 'name' => 'spoofed.jpg', 'label' => 'spoofed MIME'),
        ) as $badCase) {
            $badPath = $badCase['path'];
            $badName = $badCase['name'];
            hmcc_review_test_expect_error(
                static function () use ($batchId, $reviewerUser, $badPath, $badName): void {
                    \Hmcc\Review\Uploader::acceptFile(
                        $batchId,
                        $reviewerUser,
                        $badPath,
                        $badName,
                        (int) filesize($badPath)
                    );
                },
                'rejected upload ' . $badCase['label'],
                400,
                'unsupported_file_type'
            );
        }
        hmcc_review_test_expect_error(
            static function () use ($batchId, $reviewerUser): void {
                \Hmcc\Review\Uploader::acceptFile($batchId, $reviewerUser, '/nonexistent/missing.jpg', 'missing.jpg', 10);
            },
            'missing source file upload',
            400,
            'file_not_found'
        );
        $assertNoUploadRows('invalid file uploads');

        // ------------------------------------------------------------------
        // 4. Valid JPEG upload creates staging resource + item + queued job.
        // ------------------------------------------------------------------
        $resourceMaxRef = (int) ps_value('SELECT COALESCE(MAX(ref),0) AS `value` FROM resource', array(), 0);
        $item = \Hmcc\Review\Uploader::acceptFile(
            $batchId,
            $reviewerUser,
            $jpegPath,
            '../shoots/Camera A 001.jpg',
            $jpegSize
        );
        $itemId = (int) ($item['id'] ?? 0);
        $resourceId = (int) ($item['resource_id'] ?? 0);
        $fixtures['resources'][] = $resourceId;
        test_assert($itemId > 0 && $resourceId > $resourceMaxRef, 'acceptFile should return new item and resource id, got ' . var_export($item, true));
        test_assert(
            ($item['event_id'] ?? 0) === $eventId
                && ($item['batch_id'] ?? 0) === $batchId
                && ($item['original_filename'] ?? '') === 'Camera A 001.jpg'
                && ($item['file_sha256'] ?? '') === $jpegHash
                && (int) ($item['file_size'] ?? 0) === $jpegSize
                && ($item['mime'] ?? '') === 'image/jpeg'
                && ($item['analysis_state'] ?? '') === 'pending'
                && ($item['review_state'] ?? '') === 'pending'
                && (int) ($item['uploaded_by'] ?? 0) === $reviewerUser,
            'returned item summary mismatch: ' . var_export($item, true)
        );

        $itemRows = ps_query('SELECT * FROM hmcc_item WHERE id = ?', array('i', $itemId));
        test_assert(count($itemRows) === 1, 'hmcc_item row should exist');
        $itemRow = $itemRows[0] ?? array();

        $jobRows = ps_query(
            "SELECT * FROM hmcc_job WHERE type = 'analyze_item' AND dedupe_key = ?",
            array('s', 'analyze_item:' . $resourceId)
        );
        test_assert(count($jobRows) === 1, 'expected one analyze_item job for resource ' . $resourceId . ', got ' . count($jobRows));
        if (count($jobRows) === 1) {
            $job = $jobRows[0];
            $payload = json_decode((string) $job['payload_json'], true);
            test_assert(
                ($job['status'] ?? '') === 'queued'
                    && (int) ($job['attempts'] ?? -1) === 0
                    && (int) ($job['max_attempts'] ?? 0) === 3
                    && ($job['available_at'] ?? null) !== null
                    && is_array($payload)
                    && (int) ($payload['item_id'] ?? 0) === $itemId
                    && (int) ($payload['resource_id'] ?? 0) === $resourceId
                    && (int) ($payload['event_id'] ?? 0) === $eventId
                    && (int) ($payload['batch_id'] ?? 0) === $batchId,
                'analyze_item job should be queued with payload ids, got ' . var_export($job, true)
            );
        }

        $auditRows = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action = 'item.upload'",
            array('i', $itemId)
        );
        test_assert(
            count($auditRows) === 1
                && (int) $auditRows[0]['actor_user_id'] === $reviewerUser
                && (int) $auditRows[0]['event_id'] === $eventId
                && is_array(json_decode((string) $auditRows[0]['details_json'], true)),
            'upload should write item.upload audit row, got ' . var_export($auditRows, true)
        );

        // Staging resource: in _Review collection, custom-access hidden, field 51 set.
        $resourceRow = get_resource_data($resourceId, true);
        test_assert(
            is_array($resourceRow)
                && (int) ($resourceRow['resource_type'] ?? 0) === 1
                && (string) ($resourceRow['file_extension'] ?? '') === 'jpg'
                && (int) ($resourceRow['created_by'] ?? 0) === $reviewerUser
                && (int) ($resourceRow['access'] ?? -1) === RESOURCE_ACCESS_CUSTOM_GROUP,
            'staging resource row mismatch: ' . var_export($resourceRow, true)
        );
        $inReview = (int) ps_value(
            'SELECT COUNT(*) AS `value` FROM collection_resource WHERE collection = ? AND resource = ?',
            array('i', $reviewId, 'i', $resourceId),
            0
        );
        test_assert($inReview === 1, 'staging resource should be added to _Review collection');
        $filenameValue = (string) get_data_by_field($resourceId, 51);
        test_assert(
            $filenameValue === 'Camera A 001.jpg',
            'staging resource filename field 51 should hold sanitized original filename, got ' . var_export($filenameValue, true)
        );
        $customGroups = array_map(
            'intval',
            ps_array('SELECT usergroup AS value FROM resource_custom_access WHERE resource = ?', array('i', $resourceId))
        );
        test_assert(
            in_array($reviewerGroup, $customGroups, true)
                && in_array($leadGroup, $customGroups, true)
                && !in_array($viewerGroup, $customGroups, true),
            'staging resource custom access should include FILM roles and exclude viewers, got ' . json_encode($customGroups)
        );

        // Original temp file was copied, not moved/deleted.
        test_assert(
            is_file($jpegPath) && hash_file('sha256', $jpegPath) === $jpegHash,
            'original temp file must remain untouched after upload'
        );
        $storedOriginal = get_resource_path($resourceId, true, '', false, 'jpg');
        test_assert(is_file($storedOriginal), 'uploaded file should exist in ResourceSpace filestore');

        // Hidden isolation from Library API + resource ACL.
        setup_user(get_user($viewerUser));
        clear_query_cache('schema');
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        $viewerSearch = \Hmcc\Library::search(array('q' => 'Camera A 001'), 1, 10);
        test_assert(
            (int) ($viewerSearch['total'] ?? -1) === 0 && ($viewerSearch['items'] ?? null) === array(),
            'viewer Library search must not see staging resource, got ' . var_export($viewerSearch, true)
        );
        $viewerAsset = \Hmcc\Api::handle('library.asset', array('ref' => $resourceId));
        test_assert(
            ($viewerAsset['ok'] ?? null) === false && ($viewerAsset['status'] ?? null) === 403,
            'viewer library.asset on staging resource must be 403, got ' . var_export($viewerAsset, true)
        );
        $viewerNativeAccess = (int) get_resource_access($resourceId);
        test_assert(
            $viewerNativeAccess === RESOURCE_ACCESS_CONFIDENTIAL,
            'viewer native get_resource_access on staging resource should be confidential, got ' . $viewerNativeAccess
        );

        setup_user(get_user($reviewerUser));
        clear_query_cache('schema');
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        $reviewerAccess = (int) get_resource_access($resourceId);
        test_assert(
            $reviewerAccess === RESOURCE_ACCESS_FULL,
            'assigned reviewer should have full access to staging resource, got ' . $reviewerAccess
        );
        $reviewerLibrarySearch = \Hmcc\Library::search(array('q' => 'Camera A 001'), 1, 10);
        test_assert(
            (int) ($reviewerLibrarySearch['total'] ?? -1) === 0,
            'Library API must keep excluding hidden _Review resources even for reviewers'
        );

        // ------------------------------------------------------------------
        // 5. Idempotent retry on (batch_id, original_filename, file_size).
        // ------------------------------------------------------------------
        $resourceCountAfterFirst = (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0);
        $itemCountAfterFirst = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0);
        $jobCountAfterFirst = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0);
        $retry = \Hmcc\Review\Uploader::acceptFile(
            $batchId,
            $reviewerUser,
            $jpegPath,
            '../shoots/Camera A 001.jpg',
            $jpegSize
        );
        test_assert(
            (int) ($retry['id'] ?? 0) === $itemId && (int) ($retry['resource_id'] ?? 0) === $resourceId,
            'retry should return existing item/resource, got ' . var_export($retry, true)
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0) === $resourceCountAfterFirst
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0) === $itemCountAfterFirst
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $jobCountAfterFirst,
            'idempotent retry must not create duplicate resource/item/job rows'
        );

        // ------------------------------------------------------------------
        // 6. API action review.batches.upload (handler-level multipart payload).
        // ------------------------------------------------------------------
        $csrf = \Hmcc\Auth::csrfToken();
        $apiUpload = \Hmcc\Api::handle('review.batches.upload', array(
            'csrf_token' => $csrf,
            'batch_id' => $batchId,
            'original_filename' => 'Camera A 002.jpg',
            'file' => array(
                'name' => 'Camera A 002.jpg',
                'tmp_name' => $jpeg2Path,
                'size' => (int) filesize($jpeg2Path),
                'error' => UPLOAD_ERR_OK,
                'type' => 'image/jpeg',
            ),
        ));
        $secondResourceId = (int) ($apiUpload['data']['resource_id'] ?? 0);
        $fixtures['resources'][] = $secondResourceId;
        test_assert(
            ($apiUpload['ok'] ?? null) === true
                && $secondResourceId > 0
                && $secondResourceId !== $resourceId
                && ($apiUpload['data']['original_filename'] ?? '') === 'Camera A 002.jpg',
            'review.batches.upload API should create a second staging item, got ' . var_export($apiUpload, true)
        );
        $apiNoCsrf = \Hmcc\Api::handle('review.batches.upload', array(
            'batch_id' => $batchId,
            'original_filename' => 'NoCsrf.jpg',
            'file' => array(
                'name' => 'NoCsrf.jpg',
                'tmp_name' => $jpeg2Path,
                'size' => (int) filesize($jpeg2Path),
                'error' => UPLOAD_ERR_OK,
            ),
        ));
        test_assert(
            ($apiNoCsrf['ok'] ?? null) === false && ($apiNoCsrf['status'] ?? null) === 403,
            'review.batches.upload without CSRF should be 403, got ' . var_export($apiNoCsrf, true)
        );

        // ------------------------------------------------------------------
        // 7. closeBatch freezes upload list and blocks further uploads.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewer2User));
        hmcc_review_test_expect_error(
            static function () use ($batchId, $reviewer2User): void {
                \Hmcc\Review\Uploader::closeBatch($batchId, $reviewer2User);
            },
            'unassigned reviewer close batch',
            403,
            'forbidden'
        );

        setup_user(get_user($reviewerUser));
        $closedBatch = \Hmcc\Review\Uploader::closeBatch($batchId, $reviewerUser);
        test_assert(
            ($closedBatch['upload_closed_at'] ?? null) !== null
                && ($closedBatch['status'] ?? '') === 'analyzing',
            'closeBatch should set upload_closed_at and status analyzing, got ' . var_export($closedBatch, true)
        );
        $closeAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'batch' AND object_id = ? AND action = 'batch.close'",
            array('i', $batchId)
        );
        test_assert(
            count($closeAudit) === 1
                && (int) $closeAudit[0]['actor_user_id'] === $reviewerUser
                && (int) $closeAudit[0]['event_id'] === $eventId,
            'closeBatch should write batch.close audit row, got ' . var_export($closeAudit, true)
        );
        // Idempotent close.
        $closedAgain = \Hmcc\Review\Uploader::closeBatch($batchId, $reviewerUser);
        test_assert(
            ($closedAgain['upload_closed_at'] ?? null) === ($closedBatch['upload_closed_at'] ?? 'x'),
            'repeat closeBatch should be idempotent'
        );

        $countsBeforeClosedUpload = array(
            'resource' => (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0),
            'item' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0),
            'job' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0),
        );
        hmcc_review_test_expect_error(
            static function () use ($batchId, $reviewerUser, $jpeg2Path): void {
                \Hmcc\Review\Uploader::acceptFile(
                    $batchId,
                    $reviewerUser,
                    $jpeg2Path,
                    'Camera A 003.jpg',
                    (int) filesize($jpeg2Path)
                );
            },
            'upload after batch close',
            409,
            'batch_closed'
        );
        setup_user(get_user(1));
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0) === $countsBeforeClosedUpload['resource']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0) === $countsBeforeClosedUpload['item']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $countsBeforeClosedUpload['job'],
            'upload to a closed batch must not create rows'
        );
    } finally {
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
