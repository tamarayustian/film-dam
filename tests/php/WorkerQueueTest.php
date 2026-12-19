<?php
/**
 * Task 5 — worker queue shape test.
 *
 * Uploading a staging capture must enqueue exactly one queued analyze_item
 * hmcc_job with the documented dedupe key and payload JSON:
 * {item_id, resource_id, event_id, batch_id}.
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function test_workerqueue()
{
    hmcc_review_test_require('include/Review/Setup.php');
    hmcc_review_test_require('include/Review/Events.php');
    hmcc_review_test_require('include/Review/Uploader.php');
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Library.php';

    $token = 'WQ' . strtoupper(bin2hex(random_bytes(4)));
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
        $GLOBALS['clip_vector_on_upload'] = false;
        $GLOBALS['faces_detect_on_upload'] = false;
        $GLOBALS['faces_tag_on_upload'] = false;

        $workspaceId = hmcc_review_test_create_collection('HMCC Worker Queue Workspace ' . $token, 1);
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

        $leadGroup = hmcc_review_test_create_group('HMCC WQ Lead ' . $token, 'hmcc_manage_events,hmcc_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC WQ Reviewer ' . $token, 'hmcc_review');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup);

        $leadUser = hmcc_review_test_create_user('hmcc_wq_lead_' . strtolower($token), $leadGroup, 'HMCC WQ Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_wq_rev_' . strtolower($token), $reviewerGroup, 'HMCC WQ Reviewer');
        $fixtures['users'] = array($leadUser, $reviewerUser);

        setup_user(get_user(1));
        $structure = \Hmcc\Review\Setup::ensureStructure($workspaceId);
        $fixtures['collections'][] = (int) ($structure['library_id'] ?? 0);
        $fixtures['collections'][] = (int) ($structure['review_id'] ?? 0);
        $fixtures['collections'][] = (int) ($structure['quarantine_id'] ?? 0);
        test_assert((int) ($structure['review_id'] ?? 0) > 0, 'review collection should exist');

        setup_user(get_user($leadUser));
        $event = \Hmcc\Review\Events::create($leadUser, '2031-09-15', 'Worker Queue Event ' . $token);
        $eventId = (int) ($event['id'] ?? 0);
        test_assert($eventId > 0, 'event should be created');

        setup_user(get_user($reviewerUser));
        $batch = \Hmcc\Review\Events::createBatch($eventId, 'Card WQ', $reviewerUser, 0);
        $batchId = (int) ($batch['id'] ?? 0);
        test_assert($batchId > 0, 'batch should be created');

        $jpegPath = hmcc_review_test_tiny_jpeg('hmcc_wq_' . strtolower($token) . '.jpg');
        $tempFiles[] = $jpegPath;
        $jpegSize = (int) filesize($jpegPath);

        $item = \Hmcc\Review\Uploader::acceptFile(
            $batchId,
            $reviewerUser,
            $jpegPath,
            'Card WQ 001.jpg',
            $jpegSize
        );
        $itemId = (int) ($item['id'] ?? 0);
        $resourceId = (int) ($item['resource_id'] ?? 0);
        $fixtures['resources'][] = $resourceId;
        test_assert($itemId > 0 && $resourceId > 0, 'upload should create item and resource');

        $jobs = ps_query(
            "SELECT * FROM hmcc_job WHERE type = 'analyze_item' AND dedupe_key = ?",
            array('s', 'analyze_item:' . $resourceId)
        );
        test_assert(
            count($jobs) === 1,
            'expected exactly one analyze_item job for resource ' . $resourceId . ', got ' . count($jobs)
        );
        if (count($jobs) === 1) {
            $job = $jobs[0];
            test_assert(
                ($job['type'] ?? '') === 'analyze_item'
                    && ($job['dedupe_key'] ?? '') === 'analyze_item:' . $resourceId
                    && ($job['status'] ?? '') === 'queued'
                    && (int) ($job['priority'] ?? 0) === 50
                    && (int) ($job['attempts'] ?? -1) === 0
                    && (int) ($job['max_attempts'] ?? 0) === 3
                    && ($job['available_at'] ?? null) !== null
                    && ($job['locked_at'] ?? null) === null
                    && ($job['locked_by'] ?? null) === null,
                'analyze_item job column mismatch: ' . var_export($job, true)
            );
            $payload = json_decode((string) ($job['payload_json'] ?? ''), true);
            test_assert(
                is_array($payload)
                    && count($payload) === 4
                    && array_key_exists('item_id', $payload)
                    && array_key_exists('resource_id', $payload)
                    && array_key_exists('event_id', $payload)
                    && array_key_exists('batch_id', $payload)
                    && (int) $payload['item_id'] === $itemId
                    && (int) $payload['resource_id'] === $resourceId
                    && (int) $payload['event_id'] === $eventId
                    && (int) $payload['batch_id'] === $batchId,
                'analyze_item payload_json should be {item_id,resource_id,event_id,batch_id}, got '
                    . var_export($job['payload_json'] ?? null, true)
            );
            // Exactly one job overall should reference this item/resource.
            $matching = 0;
            foreach (ps_query('SELECT id, payload_json FROM hmcc_job', array()) as $row) {
                $decoded = json_decode((string) ($row['payload_json'] ?? ''), true);
                if (is_array($decoded) && (int) ($decoded['item_id'] ?? 0) === $itemId) {
                    $matching++;
                }
            }
            test_assert($matching === 1, 'upload should enqueue exactly one job for item ' . $itemId . ', got ' . $matching);
        }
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
