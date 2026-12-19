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
        $vOnlyGroup = hmcc_review_test_create_group('HMCC U VOnly ' . $token, 's,v');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup, $reviewer2Group, $viewerGroup, $vOnlyGroup);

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
                && !in_array($viewerGroup, $customGroups, true)
                && !in_array($vOnlyGroup, $customGroups, true),
            'staging resource custom access should include FILM roles and exclude viewer/v-only groups, got ' . json_encode($customGroups)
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
        // 6b. DB unique key + true concurrent duplicate upload.
        // ------------------------------------------------------------------
        $uniqueRow = ps_query(
            "SELECT NON_UNIQUE FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'hmcc_item'
                AND index_name = 'uq_batch_filename_size' LIMIT 1",
            array()
        );
        test_assert(
            count($uniqueRow) === 1 && (int) $uniqueRow[0]['NON_UNIQUE'] === 0,
            'hmcc_item must enforce unique (batch_id, original_filename, file_size)'
        );

        $concurrentBatch = \Hmcc\Review\Events::createBatch($eventId, 'Camera Concurrent', $reviewerUser, 0);
        $concurrentBatchId = (int) ($concurrentBatch['id'] ?? 0);
        test_assert($concurrentBatchId > 0, 'concurrent test batch should be created');

        $workerScript = sys_get_temp_dir() . '/hmcc_worker_' . strtolower($token) . '.php';
        $tempFiles[] = $workerScript;
        $workerCode = <<<'PHP'
<?php
$suppress_headers = true;
require '/var/www/resourcespace/include/boot.php';
$GLOBALS['use_error_exception'] = true;
$GLOBALS['clip_vector_on_upload'] = false;
$GLOBALS['faces_detect_on_upload'] = false;
$GLOBALS['faces_tag_on_upload'] = false;
include_plugin_config('hmcc_workspace');
setup_user(get_user((int) $argv[1]));
if (!function_exists('HookHmcc_workspaceAllUpload_file_permission_check_override')) {
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/hooks/all.php';
}
require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Review/Events.php';
require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Review/Uploader.php';
$startAt = (float) $argv[6];
while (microtime(true) < $startAt) {
    usleep(1000);
}
try {
    $item = \Hmcc\Review\Uploader::acceptFile(
        (int) $argv[2],
        (int) $argv[1],
        $argv[3],
        $argv[4],
        (int) $argv[5]
    );
    echo json_encode(array('ok' => true, 'data' => $item));
} catch (\Throwable $e) {
    echo json_encode(array(
        'ok' => false,
        'code' => $e instanceof \Hmcc\ApiException ? $e->errorCode : get_class($e),
        'status' => $e instanceof \Hmcc\ApiException ? $e->status : 0,
        'message' => $e->getMessage(),
    ));
}
PHP;
        file_put_contents($workerScript, $workerCode);
        $startAt = microtime(true) + 0.75;
        $makeWorkerCmd = static function () use ($workerScript, $reviewerUser, $concurrentBatchId, $jpegPath, $jpegSize, $startAt): string {
            return escapeshellarg(PHP_BINARY)
                . ' ' . escapeshellarg($workerScript)
                . ' ' . escapeshellarg((string) $reviewerUser)
                . ' ' . escapeshellarg((string) $concurrentBatchId)
                . ' ' . escapeshellarg($jpegPath)
                . ' ' . escapeshellarg('Camera Concurrent 001.jpg')
                . ' ' . escapeshellarg((string) $jpegSize)
                . ' ' . escapeshellarg(sprintf('%.6f', $startAt));
        };
        $startProc = static function (string $cmd): array {
            $descriptors = array(
                0 => array('pipe', 'r'),
                1 => array('pipe', 'w'),
                2 => array('pipe', 'w'),
            );
            $proc = proc_open($cmd, $descriptors, $pipes);
            if (!is_resource($proc)) {
                return array('proc' => null, 'pipes' => array(), 'error' => 'proc_open failed');
            }
            fclose($pipes[0]);
            return array('proc' => $proc, 'pipes' => $pipes, 'error' => '');
        };
        $p1 = $startProc($makeWorkerCmd());
        $p2 = $startProc($makeWorkerCmd());
        $finishProc = static function (array $started): array {
            if (!is_resource($started['proc'] ?? null)) {
                return array('exit' => -1, 'out' => '', 'err' => (string) ($started['error'] ?? 'proc_open failed'));
            }
            $out = stream_get_contents($started['pipes'][1]);
            $err = stream_get_contents($started['pipes'][2]);
            fclose($started['pipes'][1]);
            fclose($started['pipes'][2]);
            $exit = proc_close($started['proc']);
            return array('exit' => $exit, 'out' => (string) $out, 'err' => (string) $err);
        };
        $r1 = $finishProc($p1);
        $r2 = $finishProc($p2);
        $decodeWorker = static function (array $result, string $label): array {
            $out = trim($result['out']);
            if (preg_match('/\{.*\}\s*$/s', $out, $m)) {
                $decoded = json_decode($m[0], true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
            test_assert(false, $label . ': worker produced no JSON (exit ' . $result['exit'] . '): ' . $out . ' ERR: ' . $result['err']);
            return array('ok' => false);
        };
        $w1 = $decodeWorker($r1, 'concurrent worker 1');
        $w2 = $decodeWorker($r2, 'concurrent worker 2');
        $workerResults = array($w1, $w2);
        foreach ($workerResults as $wr) {
            if (($wr['ok'] ?? false) === true) {
                $fixtures['resources'][] = (int) ($wr['data']['resource_id'] ?? 0);
            }
        }
        test_assert(
            ($w1['ok'] ?? false) === true && ($w2['ok'] ?? false) === true,
            'both concurrent duplicate uploads should succeed, got ' . json_encode($workerResults)
        );
        if (($w1['ok'] ?? false) === true && ($w2['ok'] ?? false) === true) {
            $cItem1 = (int) ($w1['data']['id'] ?? 0);
            $cItem2 = (int) ($w2['data']['id'] ?? 0);
            $cRes1 = (int) ($w1['data']['resource_id'] ?? 0);
            $cRes2 = (int) ($w2['data']['resource_id'] ?? 0);
            test_assert(
                $cItem1 > 0 && $cItem1 === $cItem2 && $cRes1 > 0 && $cRes1 === $cRes2,
                'concurrent uploads must return the same hmcc_item/resource, got ' . json_encode($workerResults)
            );
            test_assert(
                (($w1['data']['deduplicated'] ?? null) === false && ($w2['data']['deduplicated'] ?? null) === true)
                    || (($w1['data']['deduplicated'] ?? null) === true && ($w2['data']['deduplicated'] ?? null) === false),
                'exactly one concurrent upload should report deduplicated=true, got ' . json_encode($workerResults)
            );
            $concItems = ps_query(
                'SELECT id, resource_id FROM hmcc_item WHERE batch_id = ? AND original_filename = ? AND file_size = ?',
                array('i', $concurrentBatchId, 's', 'Camera Concurrent 001.jpg', 'i', $jpegSize)
            );
            $concJobs = ps_query(
                "SELECT id FROM hmcc_job WHERE type = 'analyze_item' AND dedupe_key = ?",
                array('s', 'analyze_item:' . $cRes1)
            );
            $concAudits = ps_query(
                "SELECT id FROM hmcc_audit WHERE object_type = 'item' AND object_id = ? AND action = 'item.upload'",
                array('i', $cItem1)
            );
            $concResCount = (int) ps_value('SELECT COUNT(*) AS `value` FROM resource WHERE ref = ?', array('i', $cRes1), 0);
            test_assert(
                count($concItems) === 1
                    && count($concJobs) === 1
                    && count($concAudits) === 1
                    && $concResCount === 1,
                'concurrent race must create exactly one resource/item/job/audit, got items='
                    . count($concItems) . ' jobs=' . count($concJobs) . ' audits=' . count($concAudits) . ' resources=' . $concResCount
            );
            $lockName = 'hmcc_upload_' . sha1($concurrentBatchId . '|Camera Concurrent 001.jpg|' . $jpegSize);
            $freeLock = ps_query('SELECT IS_FREE_LOCK(?) AS value', array('s', $lockName), '', -1, true, 0);
            test_assert(
                isset($freeLock[0]['value']) && (int) $freeLock[0]['value'] === 1,
                'advisory upload lock should be released after both workers finish'
            );
        }

        // ------------------------------------------------------------------
        // 6c. Failure after resource creation cleans up via core delete_resource.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        $failureBatch = \Hmcc\Review\Events::createBatch($eventId, 'Camera Failure', $reviewerUser, 0);
        $failureBatchId = (int) ($failureBatch['id'] ?? 0);
        test_assert($failureBatchId > 0, 'failure test batch should be created');

        $statusRows = ps_query("SHOW TABLE STATUS LIKE 'resource'", array());
        $nextResourceId = (int) ($statusRows[0]['Auto_increment'] ?? 0);
        test_assert($nextResourceId > 0, 'could determine next resource id');

        $beforeFailure = array(
            'resource' => (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0),
            'item' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0),
            'job' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0),
            'audit' => (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0),
        );
        $GLOBALS['use_error_exception'] = true;
        ps_query('DROP TRIGGER IF EXISTS hmcc_test_fail_job_insert', array());
        try {
            ps_query(
                "CREATE TRIGGER hmcc_test_fail_job_insert BEFORE INSERT ON hmcc_job
                 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced analyze_item failure'",
                array()
            );
            hmcc_review_test_expect_error(
                static function () use ($failureBatchId, $reviewerUser, $jpegPath, $jpegSize): void {
                    \Hmcc\Review\Uploader::acceptFile(
                        $failureBatchId,
                        $reviewerUser,
                        $jpegPath,
                        'Camera Failure 001.jpg',
                        $jpegSize
                    );
                },
                'forced job insert failure',
                500,
                'upload_failed'
            );
        } finally {
            ps_query('DROP TRIGGER IF EXISTS hmcc_test_fail_job_insert', array());
        }
        $fixtures['resources'][] = $nextResourceId;
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        test_assert(
            get_resource_data($nextResourceId, true) === false,
            'failed upload must not leave resource row ' . $nextResourceId
        );
        $failedPath = get_resource_path($nextResourceId, true, '', false, 'jpg');
        $failedPreviewPath = get_resource_path($nextResourceId, true, 'thm', false, 'jpg');
        test_assert(
            !is_file($failedPath)
                && !is_file($failedPreviewPath)
                && !is_dir(dirname($failedPath)),
            'failed upload must remove filestore files/previews and resource directory for ' . $nextResourceId
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM resource_custom_access WHERE resource = ?', array('i', $nextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM collection_resource WHERE resource = ?', array('i', $nextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource_node WHERE resource = ?', array('i', $nextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource_data WHERE resource = ?', array('i', $nextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource_keyword WHERE resource = ?', array('i', $nextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource_clip_vector WHERE resource = ?', array('i', $nextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource_face WHERE resource = ?', array('i', $nextResourceId), 0) === 0,
            'failed upload cleanup must leave no related core rows for resource ' . $nextResourceId
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE batch_id = ? AND original_filename = ?', array('i', $failureBatchId, 's', 'Camera Failure 001.jpg'), 0) === 0
                && (int) ps_value("SELECT COUNT(*) AS `value` FROM hmcc_job WHERE dedupe_key = ?", array('s', 'analyze_item:' . $nextResourceId), 0) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM resource', array(), 0) === $beforeFailure['resource']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item', array(), 0) === $beforeFailure['item']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $beforeFailure['job']
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0) === $beforeFailure['audit'],
            'forced failure must clean hmcc rows/counts; before=' . json_encode($beforeFailure)
        );

        // Forced core delete failure must report a clear cleanup error (no raw fallback).
        $statusRows = ps_query("SHOW TABLE STATUS LIKE 'resource'", array());
        $cleanupFailResourceId = (int) ($statusRows[0]['Auto_increment'] ?? 0);
        $fixtures['resources'][] = $cleanupFailResourceId;
        $GLOBALS['use_error_exception'] = true;
        ps_query('DROP TRIGGER IF EXISTS hmcc_test_fail_job_insert', array());
        ps_query('DROP TRIGGER IF EXISTS hmcc_test_fail_resource_delete', array());
        $cleanupError = null;
        try {
            ps_query(
                "CREATE TRIGGER hmcc_test_fail_job_insert BEFORE INSERT ON hmcc_job
                 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced analyze_item failure'",
                array()
            );
            ps_query(
                "CREATE TRIGGER hmcc_test_fail_resource_delete BEFORE DELETE ON resource
                 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced delete_resource failure'",
                array()
            );
            $cleanupError = hmcc_review_test_expect_api_error(
                static function () use ($failureBatchId, $reviewerUser, $jpegPath, $jpegSize): void {
                    \Hmcc\Review\Uploader::acceptFile(
                        $failureBatchId,
                        $reviewerUser,
                        $jpegPath,
                        'Camera Failure 002.jpg',
                        $jpegSize
                    );
                },
                'forced core delete failure'
            );
            test_assert(
                $cleanupError instanceof \Hmcc\ApiException
                    && $cleanupError->status === 500
                    && $cleanupError->errorCode === 'upload_cleanup_failed',
                'core cleanup failure should report upload_cleanup_failed 500, got '
                    . ($cleanupError ? $cleanupError->errorCode . ' ' . $cleanupError->status . ' ' . $cleanupError->getMessage() : 'none')
            );
            test_assert(
                is_array(get_resource_data($cleanupFailResourceId, true)),
                'when core delete fails the lagging resource is reported, not silently raw-deleted'
            );
            test_assert(
                (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_item WHERE batch_id = ? AND original_filename = ?', array('i', $failureBatchId, 's', 'Camera Failure 002.jpg'), 0) === 0
                    && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job WHERE dedupe_key = ?', array('s', 'analyze_item:' . $cleanupFailResourceId), 0) === 0,
                'hmcc rows should be cleaned even when core cleanup fails'
            );
        } finally {
            ps_query('DROP TRIGGER IF EXISTS hmcc_test_fail_job_insert', array());
            ps_query('DROP TRIGGER IF EXISTS hmcc_test_fail_resource_delete', array());
        }
        if (is_array(get_resource_data($cleanupFailResourceId, true))) {
            $savedDeletionState = $GLOBALS['resource_deletion_state'] ?? null;
            $GLOBALS['resource_deletion_state'] = null;
            delete_resource($cleanupFailResourceId);
            $GLOBALS['resource_deletion_state'] = $savedDeletionState;
        }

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
        foreach (array('hmcc_test_fail_job_insert', 'hmcc_test_fail_resource_delete') as $triggerName) {
            try {
                ps_query('DROP TRIGGER IF EXISTS `' . $triggerName . '`', array());
            } catch (\Throwable $ignore) {
                // Best-effort test trigger cleanup.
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
