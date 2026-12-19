<?php
/**
 * Task 14 — Jobs API/service tests.
 *
 * Covers Hmcc\Jobs::list()/retry():
 *  - capability enforcement (hmcc_job_admin; admin 'a' implicit; viewer,
 *    reviewer and unspoofed actor checks)
 *  - pagination, status filter, validation errors, deterministic order,
 *    status counts, payload/result decoding and only hmcc_job reads
 *  - retry of failed/cancelled jobs resets queue fields, preserves
 *    type/payload/dedupe/max_attempts/priority, writes job.retry audit with
 *    before/after, rejects queued/running/succeeded with 409 and unknown with
 *    404
 *  - API envelopes/auth/CSRF for jobs.list and jobs.retry
 *
 * Cleans up created users/groups/jobs/audits in finally (R17).
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function hmcc_jobs_test_clear_caches(): void
{
    clear_query_cache('schema');
    clear_query_cache('plugins');
    $GLOBALS['get_user_cache'] = array();
}

/**
 * Insert one hmcc_job row and return its id.
 */
function hmcc_jobs_test_insert(array $overrides = array()): int
{
    $defaults = array(
        'type' => 'analyze_item',
        'payload_json' => '{"item_id":11,"resource_id":22,"event_id":33,"batch_id":44}',
        'dedupe_key' => 'test:' . bin2hex(random_bytes(6)),
        'status' => 'queued',
        'priority' => 50,
        'attempts' => 0,
        'max_attempts' => 3,
        'available_at' => '2026-12-19 10:00:00',
        'locked_at' => null,
        'locked_by' => null,
        'last_error' => null,
        'result_json' => null,
        'created_at' => '2026-12-19 10:00:00',
        'updated_at' => '2026-12-19 10:00:00',
        'finished_at' => null,
    );
    $row = array_merge($defaults, $overrides);
    ps_query(
        'INSERT INTO hmcc_job
            (type, payload_json, dedupe_key, status, priority, attempts, max_attempts,
             available_at, locked_at, locked_by, last_error, result_json,
             created_at, updated_at, finished_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        array(
            's', $row['type'],
            's', $row['payload_json'],
            's', $row['dedupe_key'],
            's', $row['status'],
            'i', (int) $row['priority'],
            'i', (int) $row['attempts'],
            'i', (int) $row['max_attempts'],
            's', $row['available_at'],
            's', $row['locked_at'],
            's', $row['locked_by'],
            's', $row['last_error'],
            's', $row['result_json'],
            's', $row['created_at'],
            's', $row['updated_at'],
            's', $row['finished_at'],
        )
    );
    return (int) sql_insert_id();
}

function hmcc_jobs_test_row(int $jobId): ?array
{
    $rows = ps_query('SELECT * FROM hmcc_job WHERE id = ?', array('i', $jobId));
    return count($rows) > 0 ? $rows[0] : null;
}

function hmcc_jobs_test_latest_audit(): ?array
{
    $rows = ps_query(
        "SELECT * FROM hmcc_audit WHERE action = 'job.retry' ORDER BY id DESC LIMIT 1",
        array()
    );
    if (count($rows) === 0) {
        return null;
    }
    $row = $rows[0];
    $row['details'] = json_decode((string) ($row['details_json'] ?? ''), true);
    return $row;
}

function test_jobs()
{
    hmcc_review_test_require('include/Api.php');
    hmcc_review_test_require('include/Auth.php');
    hmcc_review_test_require('include/Jobs.php');

    $token = 'JOB' . strtoupper(bin2hex(random_bytes(4)));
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

    try {
        include_plugin_config('hmcc_workspace');
        setup_user(get_user(1));

        // --- users/groups --------------------------------------------------
        $jobAdminGroup = hmcc_review_test_create_group('HMCC Jobs Admin ' . $token, 'hmcc_job_admin');
        $leadNoJobsGroup = hmcc_review_test_create_group('HMCC Jobs Lead ' . $token, 'hmcc_manage_events,hmcc_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC Jobs Reviewer ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC Jobs Viewer ' . $token, 's');
        $fixtures['groups'] = array($jobAdminGroup, $leadNoJobsGroup, $reviewerGroup, $viewerGroup);

        $jobAdmin = hmcc_review_test_create_user('hmcc_jobs_admin_' . strtolower($token), $jobAdminGroup, 'Jobs Admin');
        $leadNoJobs = hmcc_review_test_create_user('hmcc_jobs_lead_' . strtolower($token), $leadNoJobsGroup, 'Lead No Jobs');
        $reviewer = hmcc_review_test_create_user('hmcc_jobs_rev_' . strtolower($token), $reviewerGroup, 'Reviewer');
        $viewer = hmcc_review_test_create_user('hmcc_jobs_view_' . strtolower($token), $viewerGroup, 'Viewer');
        $fixtures['users'] = array($jobAdmin, $leadNoJobs, $reviewer, $viewer);

        // --- fixture jobs --------------------------------------------------
        $jQueued = hmcc_jobs_test_insert(array(
            'type' => 'analyze_item',
            'payload_json' => '{"item_id":101,"resource_id":201,"event_id":301,"batch_id":401}',
            'dedupe_key' => 'jobs-test-' . $token . '-queued',
            'status' => 'queued',
            'priority' => 40,
            'attempts' => 1,
            'max_attempts' => 5,
            'created_at' => '2026-12-19 10:00:00',
            'updated_at' => '2026-12-19 10:00:00',
        ));
        $jRunning = hmcc_jobs_test_insert(array(
            'type' => 'group_duplicates',
            'payload_json' => '{"event_id":301}',
            'dedupe_key' => 'jobs-test-' . $token . '-running',
            'status' => 'running',
            'priority' => 50,
            'attempts' => 1,
            'max_attempts' => 3,
            'locked_at' => '2026-12-19 10:01:00',
            'locked_by' => 'worker-a',
            'created_at' => '2026-12-19 10:01:00',
            'updated_at' => '2026-12-19 10:01:00',
        ));
        // Keep the fresh running fixture relative to DB NOW so it is never
        // considered stale regardless of when the suite runs.
        ps_query('UPDATE hmcc_job SET locked_at = NOW() WHERE id = ?', array('i', $jRunning));
        $jSucceeded = hmcc_jobs_test_insert(array(
            'type' => 'detect_faces_item',
            'payload_json' => '{"resource_id":202,"item_id":102}',
            'dedupe_key' => 'jobs-test-' . $token . '-succeeded',
            'status' => 'succeeded',
            'priority' => 60,
            'attempts' => 1,
            'max_attempts' => 3,
            'result_json' => '{"faces":2,"ok":true}',
            'created_at' => '2026-12-19 10:02:00',
            'updated_at' => '2026-12-19 10:02:05',
            'finished_at' => '2026-12-19 10:02:05',
        ));
        $jFailed = hmcc_jobs_test_insert(array(
            'type' => 'suggest_actions',
            'payload_json' => '{"resource_id":203,"item_id":103,"event_id":301}',
            'dedupe_key' => 'jobs-test-' . $token . '-failed',
            'status' => 'failed',
            'priority' => 70,
            'attempts' => 3,
            'max_attempts' => 3,
            'locked_at' => '2026-12-19 10:03:00',
            'locked_by' => 'worker-b',
            'last_error' => 'Ollama timeout',
            'result_json' => '{"partial":true}',
            'created_at' => '2026-12-19 10:03:00',
            'updated_at' => '2026-12-19 10:05:00',
            'finished_at' => '2026-12-19 10:05:00',
        ));
        $jCancelled = hmcc_jobs_test_insert(array(
            'type' => 'cluster_faces',
            'payload_json' => '{"event_id":301,"reason":"manual"}',
            'dedupe_key' => 'jobs-test-' . $token . '-cancelled',
            'status' => 'cancelled',
            'priority' => 80,
            'attempts' => 0,
            'max_attempts' => 4,
            'last_error' => 'cancelled by operator',
            'result_json' => '{"cancelled":true}',
            'created_at' => '2026-12-19 10:04:00',
            'updated_at' => '2026-12-19 10:04:10',
            'finished_at' => '2026-12-19 10:04:10',
        ));

        // --- permissions ---------------------------------------------------
        foreach (array('viewer' => $viewer, 'reviewer' => $reviewer, 'lead_without_job_admin' => $leadNoJobs) as $label => $denied) {
            setup_user(get_user($denied));
            hmcc_jobs_test_clear_caches();
            hmcc_review_test_expect_error(
                static function () use ($denied): void {
                    \Hmcc\Jobs::list(1, 25, null, $denied);
                },
                "$label list denied",
                403,
                'forbidden'
            );
            hmcc_review_test_expect_error(
                static function () use ($denied, $jFailed): void {
                    \Hmcc\Jobs::retry($jFailed, $denied);
                },
                "$label retry denied",
                403,
                'forbidden'
            );
            test_assert(
                hmcc_jobs_test_row($jFailed)['status'] === 'failed'
                    && hmcc_jobs_test_row($jFailed)['attempts'] == 3,
                "$label denied retry must not modify the job"
            );
        }

        // Session actor must match: a job admin cannot pass another user id.
        setup_user(get_user($jobAdmin));
        hmcc_jobs_test_clear_caches();
        hmcc_review_test_expect_error(
            static function () use ($viewer): void {
                \Hmcc\Jobs::list(1, 25, null, $viewer);
            },
            'spoofed actor list denied',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($jFailed, $viewer): void {
                \Hmcc\Jobs::retry($jFailed, $viewer);
            },
            'spoofed actor retry denied',
            403,
            'forbidden'
        );

        // --- list: shape, order, pagination, filters, counts ----------------
        setup_user(get_user($jobAdmin));
        hmcc_jobs_test_clear_caches();
        $all = \Hmcc\Jobs::list(1, 25, null, $jobAdmin);
        $listedIds = array_map('intval', array_column($all['items'] ?? array(), 'id'));
        $expectedIds = array($jCancelled, $jFailed, $jSucceeded, $jRunning, $jQueued);
        test_assert(
            (int) ($all['total'] ?? -1) === 5
                && (int) ($all['page'] ?? -1) === 1
                && (int) ($all['per_page'] ?? -1) === 25
                && (int) ($all['total_pages'] ?? -1) === 1
                && $listedIds === $expectedIds,
            'list should return newest-first deterministic order with paging metadata, got '
                . var_export($all, true)
        );
        $counts = $all['counts'] ?? array();
        test_assert(
            (int) ($counts['queued'] ?? -1) === 1
                && (int) ($counts['running'] ?? -1) === 1
                && (int) ($counts['succeeded'] ?? -1) === 1
                && (int) ($counts['failed'] ?? -1) === 1
                && (int) ($counts['cancelled'] ?? -1) === 1,
            'list counts should report all statuses, got ' . var_export($counts, true)
        );

        $byId = array();
        foreach ($all['items'] as $item) {
            $byId[(int) $item['id']] = $item;
        }
        foreach (array(
            'id', 'type', 'status', 'dedupe_key', 'payload', 'payload_json', 'attempts',
            'max_attempts', 'priority', 'rerun_requested', 'available_at', 'locked_at', 'locked_by',
            'last_error', 'result_json', 'result', 'created_at', 'updated_at', 'finished_at',
        ) as $key) {
            test_assert(array_key_exists($key, $byId[$jFailed] ?? array()), "job item should include '$key'");
        }
        $failedItem = $byId[$jFailed] ?? array();
        test_assert(
            $failedItem['type'] === 'suggest_actions'
                && $failedItem['status'] === 'failed'
                && $failedItem['dedupe_key'] === 'jobs-test-' . $token . '-failed'
                && is_array($failedItem['payload'])
                && (int) ($failedItem['payload']['resource_id'] ?? 0) === 203
                && is_array($failedItem['result'])
                && ($failedItem['result']['partial'] ?? null) === true
                && (int) $failedItem['attempts'] === 3
                && (int) $failedItem['max_attempts'] === 3
                && (int) $failedItem['priority'] === 70
                && $failedItem['locked_by'] === 'worker-b'
                && $failedItem['last_error'] === 'Ollama timeout'
                && $failedItem['finished_at'] === '2026-12-19 10:05:00',
            'list should expose decoded payload/result and job metadata, got ' . var_export($failedItem, true)
        );
        test_assert(
            !str_contains(json_encode($all), 'DB_PASSWORD')
                && !str_contains(json_encode($all), $token . '-secret'),
            'list must never expose environment secrets'
        );

        // Pagination slices deterministic order and reports total_pages.
        $page1 = \Hmcc\Jobs::list(1, 2, null, $jobAdmin);
        $page2 = \Hmcc\Jobs::list(2, 2, null, $jobAdmin);
        $page3 = \Hmcc\Jobs::list(3, 2, null, $jobAdmin);
        $page4 = \Hmcc\Jobs::list(4, 2, null, $jobAdmin);
        test_assert(
            (int) $page1['total'] === 5 && (int) $page1['total_pages'] === 3
                && array_column($page1['items'], 'id') == array($jCancelled, $jFailed)
                && array_column($page2['items'], 'id') == array($jSucceeded, $jRunning)
                && array_column($page3['items'], 'id') == array($jQueued)
                && ($page4['items'] ?? null) === array()
                && (int) $page4['total'] === 5,
            'pagination should slice in deterministic order and return empty beyond total'
        );

        // Status filter + empty string/null equivalence.
        $failedOnly = \Hmcc\Jobs::list(1, 25, 'failed', $jobAdmin);
        $emptyStatus = \Hmcc\Jobs::list(1, 25, '', $jobAdmin);
        test_assert(
            (int) $failedOnly['total'] === 1
                && (int) ($failedOnly['items'][0]['id'] ?? 0) === $jFailed
                && (int) $emptyStatus['total'] === 5,
            'status filter should narrow total while counts stay global'
        );

        // Validation.
        foreach (array(
            array('page zero', 0, 25, null, 'invalid_page'),
            array('page negative', -1, 25, null, 'invalid_page'),
            array('per page zero', 1, 0, null, 'invalid_per_page'),
            array('per page negative', 1, -5, null, 'invalid_per_page'),
            array('per page over 100', 1, 101, null, 'invalid_per_page'),
            array('invalid status', 1, 25, 'paused', 'invalid_status'),
        ) as $case) {
            hmcc_review_test_expect_error(
                static function () use ($case, $jobAdmin): void {
                    \Hmcc\Jobs::list($case[1], $case[2], $case[3], $jobAdmin);
                },
                $case[0],
                400,
                $case[4]
            );
        }

        // Admin 'a' implicit capability and default-actor resolution.
        setup_user(get_user(1));
        hmcc_jobs_test_clear_caches();
        $adminList = \Hmcc\Jobs::list(1, 25, null, 1);
        $adminDefaultActor = \Hmcc\Jobs::list(1, 25, null, 0);
        test_assert(
            (int) ($adminList['total'] ?? -1) === 5
                && (int) ($adminDefaultActor['total'] ?? -1) === 5,
            'admin should implicitly list jobs and userId=0 should resolve current session'
        );

        // --- retry: failed + cancelled reset and audit ---------------------
        setup_user(get_user($jobAdmin));
        hmcc_jobs_test_clear_caches();
        $auditBefore = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action = 'job.retry'",
            array(),
            0
        );
        $retried = \Hmcc\Jobs::retry($jFailed, $jobAdmin);
        $failedRow = hmcc_jobs_test_row($jFailed);
        test_assert(
            ($retried['id'] ?? 0) === $jFailed
                && ($retried['status'] ?? null) === 'queued'
                && (int) ($retried['attempts'] ?? -1) === 0
                && (int) ($retried['max_attempts'] ?? -1) === 3
                && (int) ($retried['priority'] ?? -1) === 70
                && ($retried['type'] ?? null) === 'suggest_actions'
                && ($retried['dedupe_key'] ?? null) === 'jobs-test-' . $token . '-failed'
                && array_key_exists('locked_at', $retried) && $retried['locked_at'] === null
                && array_key_exists('locked_by', $retried) && $retried['locked_by'] === null
                && array_key_exists('last_error', $retried) && $retried['last_error'] === null
                && array_key_exists('result', $retried) && $retried['result'] === null
                && array_key_exists('result_json', $retried) && $retried['result_json'] === null
                && array_key_exists('finished_at', $retried) && $retried['finished_at'] === null
                && $failedRow['status'] === 'queued'
                && (int) $failedRow['attempts'] === 0
                && $failedRow['available_at'] !== null
                && (int) $failedRow['max_attempts'] === 3
                && (int) $failedRow['priority'] === 70
                && $failedRow['payload_json'] === '{"resource_id":203,"item_id":103,"event_id":301}',
            'retry should reset failed job to queued with preserved identity fields, got '
                . var_export(array($retried, $failedRow), true)
        );
        test_assert(
            (int) ps_value(
                "SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action = 'job.retry'",
                array(),
                0
            ) === $auditBefore + 1,
            'retry should append exactly one job.retry audit row'
        );
        $audit = hmcc_jobs_test_latest_audit();
        test_assert(
            is_array($audit)
                && (int) $audit['actor_user_id'] === $jobAdmin
                && $audit['object_type'] === 'job'
                && (int) $audit['object_id'] === $jFailed
                && ($audit['details']['before']['status'] ?? null) === 'failed'
                && (int) ($audit['details']['before']['attempts'] ?? -1) === 3
                && ($audit['details']['after']['status'] ?? null) === 'queued'
                && (int) ($audit['details']['after']['attempts'] ?? -1) === 0
                && ($audit['details']['dedupe_key'] ?? null) === 'jobs-test-' . $token . '-failed',
            'job.retry audit should record actor, before and after, got ' . var_export($audit, true)
        );
        test_assert(
            ($failedRow['updated_at'] ?? null) >= '2026-12-19 10:05:00',
            'retry should refresh updated_at'
        );

        $retriedCancelled = \Hmcc\Jobs::retry($jCancelled, $jobAdmin);
        test_assert(
            ($retriedCancelled['status'] ?? null) === 'queued'
                && (int) ($retriedCancelled['attempts'] ?? -1) === 0
                && array_key_exists('last_error', $retriedCancelled)
                && $retriedCancelled['last_error'] === null
                && hmcc_jobs_test_row($jCancelled)['status'] === 'queued'
                && hmcc_jobs_test_row($jCancelled)['finished_at'] === null,
            'retry should also allow cancelled jobs and clear terminal fields'
        );

        // Invalid states and unknown.
        foreach (array(
            'queued' => $jQueued,
            'running' => $jRunning,
            'succeeded' => $jSucceeded,
        ) as $state => $jobId) {
            $before = hmcc_jobs_test_row($jobId);
            hmcc_review_test_expect_error(
                static function () use ($jobId, $jobAdmin): void {
                    \Hmcc\Jobs::retry($jobId, $jobAdmin);
                },
                "retry $state rejected",
                409,
                'invalid_state'
            );
            $after = hmcc_jobs_test_row($jobId);
            test_assert(
                $after['status'] === $before['status']
                    && (int) $after['attempts'] === (int) $before['attempts'],
                "retry $state must not modify the job"
            );
        }
        hmcc_review_test_expect_error(
            static function () use ($jobAdmin): void {
                \Hmcc\Jobs::retry(999999999, $jobAdmin);
            },
            'retry unknown job',
            404,
            'not_found'
        );

        // --- API envelopes/auth/CSRF ---------------------------------------
        $apiList = \Hmcc\Api::handle('jobs.list', array('page' => 1, 'per_page' => 2));
        test_assert(
            is_array($apiList)
                && ($apiList['ok'] ?? null) === true
                && count($apiList['data']['items'] ?? array()) === 2
                && (int) ($apiList['data']['per_page'] ?? 0) === 2
                && isset($apiList['data']['counts']),
            'jobs.list API should return paginated envelope, got ' . var_export($apiList, true)
        );
        $apiFilter = \Hmcc\Api::handle('jobs.list', array('status' => 'failed'));
        test_assert(
            is_array($apiFilter) && ($apiFilter['ok'] ?? null) === true
                && (int) ($apiFilter['data']['total'] ?? -1) === 0,
            'jobs.list API should filter by status, got ' . var_export($apiFilter, true)
        );
        $apiInvalid = \Hmcc\Api::handle('jobs.list', array('per_page' => 500));
        test_assert(
            is_array($apiInvalid)
                && ($apiInvalid['ok'] ?? null) === false
                && ($apiInvalid['status'] ?? null) === 400
                && ($apiInvalid['error']['code'] ?? null) === 'invalid_per_page',
            'jobs.list API should surface validation 400 envelope, got ' . var_export($apiInvalid, true)
        );

        // Retry another failed fixture through the API with CSRF.
        $jFailed2 = hmcc_jobs_test_insert(array(
            'type' => 'analyze_item',
            'payload_json' => '{"item_id":104,"resource_id":204,"event_id":301,"batch_id":401}',
            'dedupe_key' => 'jobs-test-' . $token . '-failed2',
            'status' => 'failed',
            'attempts' => 3,
            'max_attempts' => 3,
            'last_error' => 'decode failed',
            'created_at' => '2026-12-19 10:06:00',
            'updated_at' => '2026-12-19 10:06:00',
            'finished_at' => '2026-12-19 10:06:00',
        ));
        $csrf = \Hmcc\Auth::csrfToken();
        $apiNoCsrf = \Hmcc\Api::handle('jobs.retry', array('job_id' => $jFailed2));
        test_assert(
            is_array($apiNoCsrf)
                && ($apiNoCsrf['ok'] ?? null) === false
                && ($apiNoCsrf['status'] ?? null) === 403
                && ($apiNoCsrf['error']['code'] ?? null) === 'forbidden'
                && hmcc_jobs_test_row($jFailed2)['status'] === 'failed',
            'jobs.retry without CSRF should be forbidden (403), got ' . var_export($apiNoCsrf, true)
        );
        $apiUnknown = \Hmcc\Api::handle('jobs.retry', array(
            'job_id' => $jQueued,
            'csrf_token' => $csrf,
        ));
        test_assert(
            is_array($apiUnknown)
                && ($apiUnknown['ok'] ?? null) === false
                && ($apiUnknown['status'] ?? null) === 409
                && ($apiUnknown['error']['code'] ?? null) === 'invalid_state',
            'jobs.retry on non-retryable state should be 409 envelope, got ' . var_export($apiUnknown, true)
        );
        $jFailed3 = hmcc_jobs_test_insert(array(
            'type' => 'analyze_item',
            'payload_json' => '{"item_id":105,"resource_id":205,"event_id":301,"batch_id":401}',
            'dedupe_key' => 'jobs-test-' . $token . '-failed3',
            'status' => 'failed',
            'attempts' => 3,
            'max_attempts' => 3,
            'last_error' => 'decode failed',
            'created_at' => '2026-12-19 10:07:00',
            'updated_at' => '2026-12-19 10:07:00',
            'finished_at' => '2026-12-19 10:07:00',
        ));
        $apiRetry = \Hmcc\Api::handle('jobs.retry', array(
            'job_id' => $jFailed3,
            'csrf_token' => $csrf,
        ));
        test_assert(
            is_array($apiRetry)
                && ($apiRetry['ok'] ?? null) === true
                && ($apiRetry['data']['id'] ?? 0) === $jFailed3
                && ($apiRetry['data']['status'] ?? null) === 'queued'
                && hmcc_jobs_test_row($jFailed3)['status'] === 'queued',
            'jobs.retry API with CSRF should requeue failed job, got ' . var_export($apiRetry, true)
        );

        // Viewer API denials.
        setup_user(get_user($viewer));
        hmcc_jobs_test_clear_caches();
        $viewerCsrf = \Hmcc\Auth::csrfToken();
        $apiViewerList = \Hmcc\Api::handle('jobs.list', array());
        $apiViewerRetry = \Hmcc\Api::handle('jobs.retry', array(
            'job_id' => $jQueued,
            'csrf_token' => $viewerCsrf,
        ));
        test_assert(
            is_array($apiViewerList) && ($apiViewerList['ok'] ?? null) === false
                && ($apiViewerList['status'] ?? null) === 403
                && is_array($apiViewerRetry) && ($apiViewerRetry['ok'] ?? null) === false
                && ($apiViewerRetry['status'] ?? null) === 403
                && hmcc_jobs_test_row($jQueued)['status'] === 'queued',
            'viewer Jobs API calls should be forbidden (403), got '
                . var_export(array($apiViewerList, $apiViewerRetry), true)
        );

        // Unauthenticated API detections.
        $savedAuth = array(
            'userref' => $GLOBALS['userref'] ?? null,
            'username' => $GLOBALS['username'] ?? null,
            'userpermissions' => $GLOBALS['userpermissions'] ?? null,
            'usersession' => $GLOBALS['usersession'] ?? null,
        );
        unset($GLOBALS['userref'], $GLOBALS['username'], $GLOBALS['userpermissions'], $GLOBALS['usersession']);
        $apiUnauthList = \Hmcc\Api::handle('jobs.list', array());
        $apiUnauthRetry = \Hmcc\Api::handle('jobs.retry', array('job_id' => $jQueued));
        foreach ($savedAuth as $key => $value) {
            if ($value !== null) {
                $GLOBALS[$key] = $value;
            }
        }
        test_assert(
            is_array($apiUnauthList) && ($apiUnauthList['ok'] ?? null) === false
                && ($apiUnauthList['status'] ?? null) === 401
                && is_array($apiUnauthRetry) && ($apiUnauthRetry['ok'] ?? null) === false
                && ($apiUnauthRetry['status'] ?? null) === 401,
            'unauthenticated Jobs API calls should be 401, got '
                . var_export(array($apiUnauthList, $apiUnauthRetry), true)
        );

        // Capability bootstrap.
        setup_user(get_user($jobAdmin));
        hmcc_jobs_test_clear_caches();
        $caps = \Hmcc\Auth::capabilities();
        test_assert(
            ($caps['jobs'] ?? null) === true,
            'bootstrap capabilities should expose jobs=true for hmcc_job_admin'
        );
        setup_user(get_user($viewer));
        hmcc_jobs_test_clear_caches();
        $viewerCaps = \Hmcc\Auth::capabilities();
        test_assert(
            ($viewerCaps['jobs'] ?? null) === false,
            'bootstrap capabilities should expose jobs=false for non-admins'
        );

        // Stale running job retry: fresh running rejected above; once its
        // locked_at is older than hmcc_job_stale_seconds it becomes retryable.
        setup_user(get_user($jobAdmin));
        hmcc_jobs_test_clear_caches();
        ps_query(
            "UPDATE hmcc_job
                SET locked_at = DATE_SUB(NOW(), INTERVAL 1 HOUR), locked_by = 'stale-worker',
                    attempts = 1, rerun_requested = 1
              WHERE id = ?",
            array('i', $jRunning)
        );
        $staleRetried = \Hmcc\Jobs::retry($jRunning, $jobAdmin);
        $staleRow = hmcc_jobs_test_row($jRunning);
        test_assert(
            ($staleRetried['status'] ?? null) === 'queued'
                && (int) ($staleRetried['attempts'] ?? -1) === 0
                && $staleRetried['locked_at'] === null
                && $staleRetried['locked_by'] === null
                && (int) ($staleRetried['rerun_requested'] ?? -1) === 0
                && ($staleRow['status'] ?? '') === 'queued'
                && (int) $staleRow['rerun_requested'] === 0,
            'stale running job should be retryable to queued with locks/attempts/rerun reset, got '
                . var_export(array($staleRetried, $staleRow), true)
        );
        $staleAudit = hmcc_jobs_test_latest_audit();
        test_assert(
            is_array($staleAudit)
                && ($staleAudit['details']['before']['status'] ?? null) === 'running'
                && ($staleAudit['details']['after']['status'] ?? null) === 'queued',
            'stale running retry should audit before/after status, got ' . var_export($staleAudit, true)
        );
    } finally {
        setup_user(get_user(1));
        hmcc_review_test_cleanup($fixtures, $configSnapshot);
        hmcc_jobs_test_clear_caches();
        setup_user(get_user(1));
    }
}
