<?php
/**
 * Task 12 — action suggestion backfill API/worker job enqueue tests.
 *
 * Uses disposable resources/collections/users/groups + hmcc_event/batch/item
 * rows and restores the demo baseline in a finally block. Covers:
 *  - permission denials (viewer/reviewer/spoofed actor) and allowed roles
 *    (hmcc_action_review, hmcc_job_admin, lead, admin implicit)
 *  - scope validation (empty/invalid/unknown event/collection/resources/limit)
 *  - event scope selects accepted keep items only and excludes rejected,
 *    quarantined, pending, void-batch, cancelled and other-event resources
 *  - dedupe on queued jobs, terminal job requeue (attempts reset, available now)
 *  - collection scope, resource_ids scope, existing library assets w/o item
 *  - limit cap and limited reporting
 *  - audit rows with actor/scope/counts/skipped/limited
 *  - API CSRF/auth/envelope and error statuses
 *  - no core table writes (only hmcc_job/hmcc_audit)
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function hmcc_actionrun_insert_event(string $token, string $name, string $status = 'finalized'): int
{
    ps_query(
        'INSERT INTO hmcc_event
            (event_date, display_name, event_slug, library_workspace_id, timezone, status, reopen_count, created_by, created_at, updated_at)
         VALUES (?, ?, ?, 0, ?, ?, 0, 1, NOW(), NOW())',
        array(
            's', '2031-12-0' . (1 + (crc32($token) % 8)),
            's', $name,
            's', 'ActionRun' . $token,
            's', 'Asia/Hong_Kong',
            's', $status,
        )
    );
    return (int) sql_insert_id();
}

function hmcc_actionrun_insert_batch(int $eventId, string $label, string $status = 'reviewed'): int
{
    ps_query(
        'INSERT INTO hmcc_batch
            (event_id, card_label, clock_offset_seconds, status, created_by, created_at, updated_at)
         VALUES (?, ?, 0, ?, 1, NOW(), NOW())',
        array('i', $eventId, 's', $label, 's', $status)
    );
    return (int) sql_insert_id();
}

function hmcc_actionrun_insert_item(
    int $resourceId,
    int $eventId,
    int $batchId,
    string $reviewState = 'keep',
    ?string $quarantinedAt = null
): int {
    ps_query(
        'INSERT INTO hmcc_item
            (resource_id, event_id, batch_id, original_filename, file_sha256, file_size, mime,
             analysis_state, review_state, deferred, quarantined_at, uploaded_by, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 1234, ?, ?, ?, 0, ?, 1, NOW(), NOW())',
        array(
            'i', $resourceId,
            'i', $eventId,
            'i', $batchId,
            's', 'actionrun_' . $resourceId . '.jpg',
            's', str_pad((string) $resourceId, 64, 'a'),
            's', 'image/jpeg',
            's', 'ready',
            's', $reviewState,
            's', $quarantinedAt,
        )
    );
    return (int) sql_insert_id();
}

function hmcc_actionrun_jobs_for(array $resourceIds): array
{
    $out = array();
    foreach ($resourceIds as $resourceId) {
        $rows = ps_query(
            'SELECT * FROM hmcc_job WHERE dedupe_key = ?',
            array('s', 'suggest_actions:' . (int) $resourceId)
        );
        if (count($rows) > 0) {
            $out[(int) $resourceId] = $rows[0];
        }
    }
    return $out;
}

function test_actionrun()
{
    hmcc_review_test_require('include/Api.php');
    hmcc_review_test_require('include/Auth.php');
    hmcc_review_test_require('include/Library.php');
    hmcc_review_test_require('include/Review/Events.php');
    hmcc_review_test_require('include/Review/Setup.php');
    hmcc_review_test_require('include/Actions/ActionRun.php');
    include_plugin_config('hmcc_workspace');

    $token = 'ACT' . strtoupper(bin2hex(random_bytes(3)));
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
        $actionGroup = hmcc_review_test_create_group('HMCC ActionRun Action ' . $token, 'hmcc_action_review');
        $jobGroup = hmcc_review_test_create_group('HMCC ActionRun Job ' . $token, 'hmcc_job_admin');
        $leadGroup = hmcc_review_test_create_group('HMCC ActionRun Lead ' . $token, 'hmcc_manage_events,hmcc_review,hmcc_action_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC ActionRun Reviewer ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC ActionRun Viewer ' . $token, 's');
        $fixtures['groups'] = array($actionGroup, $jobGroup, $leadGroup, $reviewerGroup, $viewerGroup);

        $actionUser = hmcc_review_test_create_user('hmcc_ar_action_' . strtolower($token), $actionGroup, 'Action Reviewer');
        $jobUser = hmcc_review_test_create_user('hmcc_ar_job_' . strtolower($token), $jobGroup, 'Job Admin');
        $leadUser = hmcc_review_test_create_user('hmcc_ar_lead_' . strtolower($token), $leadGroup, 'Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_ar_rev_' . strtolower($token), $reviewerGroup, 'Reviewer');
        $viewerUser = hmcc_review_test_create_user('hmcc_ar_view_' . strtolower($token), $viewerGroup, 'Viewer');
        $fixtures['users'] = array($actionUser, $jobUser, $leadUser, $reviewerUser, $viewerUser);

        // --- resources -----------------------------------------------------
        $labels = array('A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I');
        $res = array();
        foreach ($labels as $label) {
            $ref = (int) create_resource(1, 0, 1, 'hmcc_actionrun_test', 'jpg', false);
            test_assert($ref > 0, "actionrun resource $label should be created");
            $res[$label] = $ref;
            $fixtures['resources'][] = $ref;
        }

        // --- collections ---------------------------------------------------
        $collection = hmcc_review_test_create_collection('HMCC ActionRun Collection ' . $token, 1);
        $hiddenCollection = hmcc_review_test_create_collection('HMCC ActionRun Hidden ' . $token, 1);
        $limitCollection = hmcc_review_test_create_collection('HMCC ActionRun Limit ' . $token, 1);
        $fixtures['collections'][] = $collection;
        $fixtures['collections'][] = $hiddenCollection;
        $fixtures['collections'][] = $limitCollection;
        hmcc_review_test_set_config(array(
            'hmcc_staging_collection_id' => $hiddenCollection,
            'hmcc_review_collection_id' => $hiddenCollection,
            'hmcc_quarantine_collection_id' => 0,
            'hmcc_action_field' => 0,
        ));

        $link = static function (int $collectionId, int $resourceId): void {
            ps_query(
                'INSERT IGNORE INTO collection_resource (collection, resource) VALUES (?, ?)',
                array('i', $collectionId, 'i', $resourceId)
            );
        };
        foreach (array('A', 'B', 'D', 'H', 'I') as $label) {
            $link($collection, $res[$label]);
        }
        $link($hiddenCollection, $res['I']);

        // Limit collection has 3 fresh resources K, L, M.
        $resK = (int) create_resource(1, 0, 1, 'hmcc_actionrun_test', 'jpg', false);
        $resL = (int) create_resource(1, 0, 1, 'hmcc_actionrun_test', 'jpg', false);
        $resM = (int) create_resource(1, 0, 1, 'hmcc_actionrun_test', 'jpg', false);
        $resCancel = (int) create_resource(1, 0, 1, 'hmcc_actionrun_test', 'jpg', false);
        $fixtures['resources'][] = $resK;
        $fixtures['resources'][] = $resL;
        $fixtures['resources'][] = $resM;
        $fixtures['resources'][] = $resCancel;
        $link($limitCollection, $resK);
        $link($limitCollection, $resL);
        $link($limitCollection, $resM);

        // --- event / batches / items --------------------------------------
        $eventId = hmcc_actionrun_insert_event($token, 'ActionRun Event ' . $token);
        $event2Id = hmcc_actionrun_insert_event($token . 'B', 'ActionRun Event2 ' . $token);
        $cancelledEventId = hmcc_actionrun_insert_event($token . 'C', 'ActionRun Cancelled ' . $token, 'cancelled');
        $batchMain = hmcc_actionrun_insert_batch($eventId, 'Card Main');
        $batchVoid = hmcc_actionrun_insert_batch($eventId, 'Card Void', 'void');
        $batchOther = hmcc_actionrun_insert_batch($event2Id, 'Card Other');
        $batchCancelled = hmcc_actionrun_insert_batch($cancelledEventId, 'Card Cancelled');

        $itemA = hmcc_actionrun_insert_item($res['A'], $eventId, $batchMain, 'keep');
        $itemB = hmcc_actionrun_insert_item($res['B'], $eventId, $batchMain, 'keep');
        $itemC = hmcc_actionrun_insert_item($res['C'], $eventId, $batchMain, 'keep', '2026-12-19 12:00:00');
        $itemD = hmcc_actionrun_insert_item($res['D'], $eventId, $batchMain, 'reject', '2026-12-19 12:00:00');
        $itemE = hmcc_actionrun_insert_item($res['E'], $eventId, $batchMain, 'pending');
        $itemF = hmcc_actionrun_insert_item($res['F'], $eventId, $batchVoid, 'keep');
        $itemG = hmcc_actionrun_insert_item($res['G'], $event2Id, $batchOther, 'keep');
        $itemI = hmcc_actionrun_insert_item($res['I'], $eventId, $batchMain, 'keep');
        $itemCancel = hmcc_actionrun_insert_item($resCancel, $cancelledEventId, $batchCancelled, 'keep');
        // H has no hmcc_item row: existing library asset backfill.
        // D is also linked to collection; I hidden; A/B/H collection eligible.

        $jobsBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0);
        $auditBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0);

        // --- permission denials -------------------------------------------
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($viewerUser, $eventId): void {
                \Hmcc\Actions\ActionRun::backfill($viewerUser, array('event_id' => $eventId));
            },
            'viewer backfill',
            403,
            'forbidden'
        );
        setup_user(get_user($reviewerUser));
        hmcc_review_test_expect_error(
            static function () use ($reviewerUser, $eventId): void {
                \Hmcc\Actions\ActionRun::backfill($reviewerUser, array('event_id' => $eventId));
            },
            'reviewer backfill',
            403,
            'forbidden'
        );
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($viewerUser, $eventId): void {
                \Hmcc\Actions\ActionRun::backfill($viewerUser, array('event_id' => $eventId));
            },
            'spoofed actor id',
            403,
            'forbidden'
        );
        setup_user(get_user($actionUser));
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $jobsBefore
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0) === $auditBefore,
            'denied backfill calls must not write jobs or audit rows'
        );

        // --- allowed roles & scope validation -----------------------------
        $allowedRoles = array(
            'action reviewer' => $actionUser,
            'job admin' => $jobUser,
            'lead with action review' => $leadUser,
            'admin implicit' => 1,
        );
        foreach ($allowedRoles as $roleLabel => $userId) {
            setup_user(get_user($userId));
            $scopeError = null;
            hmcc_review_test_expect_error(
                static function () use ($userId): void {
                    \Hmcc\Actions\ActionRun::backfill($userId, array());
                },
                $roleLabel . ' empty scope',
                400,
                'invalid_scope'
            );
        }

        setup_user(get_user($actionUser));
        foreach (array(
            array('limit' => 10),
            array(),
        ) as $badScope) {
            hmcc_review_test_expect_error(
                static function () use ($actionUser, $badScope): void {
                    \Hmcc\Actions\ActionRun::backfill($actionUser, $badScope);
                },
                'scope missing explicit filter',
                400,
                'invalid_scope'
            );
        }
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionRun::backfill($actionUser, array('event_id' => 999999999));
            },
            'unknown event',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionRun::backfill($actionUser, array('collection_id' => 999999999));
            },
            'unknown collection',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionRun::backfill($actionUser, array('resource_ids' => array()));
            },
            'empty resource_ids',
            400,
            'invalid_scope'
        );
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionRun::backfill($actionUser, array('resource_ids' => array('abc')));
            },
            'non-numeric resource_ids',
            400,
            'invalid_resource_ids'
        );
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionRun::backfill($actionUser, array('resource_ids' => array(999999999)));
            },
            'unknown resource in resource_ids',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($actionUser, $eventId): void {
                \Hmcc\Actions\ActionRun::backfill($actionUser, array('event_id' => 'abc'));
            },
            'non-numeric event_id',
            400,
            'invalid_event_id'
        );
        foreach (array(0, -1, 'abc', 1.5) as $badLimit) {
            hmcc_review_test_expect_error(
                static function () use ($actionUser, $eventId, $badLimit): void {
                    \Hmcc\Actions\ActionRun::backfill($actionUser, array('event_id' => $eventId, 'limit' => $badLimit));
                },
                'invalid limit ' . var_export($badLimit, true),
                400,
                'invalid_limit'
            );
        }
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $jobsBefore
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0) === $auditBefore,
            'invalid scopes must not write jobs or audit rows'
        );

        // --- event scope: accepted keep items only ------------------------
        setup_user(get_user($actionUser));
        $eventResult = \Hmcc\Actions\ActionRun::backfill($actionUser, array('event_id' => $eventId));
        test_assert(
            (int) ($eventResult['created'] ?? -1) === 2
                && (int) ($eventResult['requeued'] ?? -1) === 0
                && (int) ($eventResult['existing'] ?? -1) === 0
                && (int) ($eventResult['skipped'] ?? 0) >= 4
                && ($eventResult['limited'] ?? true) === false
                && array_values($eventResult['resources'] ?? array()) === array($res['A'], $res['B']),
            'event scope should create exactly two jobs for accepted keep items A,B, got '
                . var_export($eventResult, true)
        );
        $eventsJobs = hmcc_actionrun_jobs_for(array(
            $res['A'], $res['B'], $res['C'], $res['D'], $res['E'], $res['F'], $res['G'], $res['I'], $resCancel,
        ));
        test_assert(
            array_keys($eventsJobs) === array($res['A'], $res['B']) || (
                isset($eventsJobs[$res['A']], $eventsJobs[$res['B']])
                && !isset($eventsJobs[$res['C']], $eventsJobs[$res['D']], $eventsJobs[$res['E']],
                    $eventsJobs[$res['F']], $eventsJobs[$res['G']], $eventsJobs[$res['I']], $eventsJobs[$resCancel])
            ),
            'only A and B should have suggest_actions jobs, got ' . implode(',', array_keys($eventsJobs))
        );
        foreach (array('A' => $itemA, 'B' => $itemB) as $label => $itemId) {
            $job = $eventsJobs[$res[$label]] ?? null;
            test_assert(is_array($job), "job for $label should exist");
            if (!is_array($job)) {
                continue;
            }
            $payload = json_decode((string) ($job['payload_json'] ?? ''), true);
            test_assert(
                ($job['type'] ?? '') === 'suggest_actions'
                    && ($job['dedupe_key'] ?? '') === 'suggest_actions:' . $res[$label]
                    && ($job['status'] ?? '') === 'queued'
                    && (int) ($job['priority'] ?? 0) === 50
                    && (int) ($job['attempts'] ?? -1) === 0
                    && (int) ($job['max_attempts'] ?? 0) === 3
                    && ($job['available_at'] ?? null) !== null
                    && ($job['locked_at'] ?? null) === null
                    && ($job['locked_by'] ?? null) === null,
                "job shape mismatch for $label: " . var_export($job, true)
            );
            test_assert(
                is_array($payload)
                    && (int) ($payload['resource_id'] ?? 0) === $res[$label]
                    && (int) ($payload['item_id'] ?? 0) === $itemId
                    && (int) ($payload['event_id'] ?? 0) === $eventId
                    && ($payload['reason'] ?? '') === 'actions.backfill'
                    && is_array($payload['scope'] ?? null)
                    && (int) ($payload['scope']['event_id'] ?? 0) === $eventId,
                "job payload mismatch for $label: " . var_export($payload, true)
            );
        }
        $audits = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'actions.backfill' ORDER BY id DESC LIMIT 1",
            array()
        );
        test_assert(count($audits) === 1, 'event backfill should write one actions.backfill audit row');
        if (count($audits) === 1) {
            $audit = $audits[0];
            $details = json_decode((string) ($audit['details_json'] ?? ''), true);
            test_assert(
                (int) ($audit['actor_user_id'] ?? 0) === $actionUser
                    && ($audit['action'] ?? '') === 'actions.backfill'
                    && ($audit['object_type'] ?? '') === 'action_backfill'
                    && (int) ($audit['event_id'] ?? 0) === $eventId
                    && is_array($details)
                    && (int) ($details['scope']['event_id'] ?? 0) === $eventId
                    && (int) ($details['created'] ?? -1) === 2
                    && (int) ($details['requeued'] ?? -1) === 0
                    && (int) ($details['existing'] ?? -1) === 0
                    && (int) ($details['skipped'] ?? 0) >= 4
                    && ($details['limited'] ?? true) === false
                    && is_array($details['skip_reasons'] ?? null)
                    && array_values($details['resources'] ?? array()) === array($res['A'], $res['B']),
                'backfill audit details mismatch: ' . var_export($audit, true)
            );
        }

        // --- rerun dedupes queued jobs ------------------------------------
        $jobIdsBefore = array_map(static fn($j) => (int) $j['id'], $eventsJobs);
        $rerun = \Hmcc\Actions\ActionRun::backfill($actionUser, array('event_id' => $eventId));
        test_assert(
            (int) ($rerun['created'] ?? -1) === 0
                && (int) ($rerun['requeued'] ?? -1) === 0
                && (int) ($rerun['existing'] ?? -1) === 2
                && (int) ($rerun['skipped'] ?? 0) >= 4,
            'rerun should dedupe queued jobs, got ' . var_export($rerun, true)
        );
        $afterRerun = hmcc_actionrun_jobs_for(array($res['A'], $res['B']));
        test_assert(
            array_map(static fn($j) => (int) $j['id'], $afterRerun) === $jobIdsBefore
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job WHERE type = ?', array('s', 'suggest_actions'), 0) === 2,
            'queued jobs must not be duplicated or recreated on rerun'
        );

        // --- running dedupe job: update payload/priority + rerun_requested --
        ps_query(
            "UPDATE hmcc_job
                SET status = 'running', attempts = 1, locked_at = NOW(), locked_by = 'worker-run',
                    priority = 20, rerun_requested = 0, payload_json = '{\"stale\":true}'
              WHERE dedupe_key = ?",
            array('s', 'suggest_actions:' . $res['A'])
        );
        $runningRerun = \Hmcc\Actions\ActionRun::backfill($actionUser, array('event_id' => $eventId));
        $runningJob = hmcc_actionrun_jobs_for(array($res['A']))[$res['A']] ?? array();
        $runningPayload = json_decode((string) ($runningJob['payload_json'] ?? ''), true);
        test_assert(
            (int) ($runningRerun['created'] ?? -1) === 0
                && (int) ($runningRerun['requeued'] ?? -1) === 0
                && (int) ($runningRerun['existing'] ?? -1) === 2
                && ($runningJob['status'] ?? '') === 'running'
                && (int) ($runningJob['attempts'] ?? -1) === 1
                && ($runningJob['locked_by'] ?? '') === 'worker-run'
                && ($runningJob['locked_at'] ?? null) !== null
                && (int) ($runningJob['rerun_requested'] ?? -1) === 1
                && (int) ($runningJob['priority'] ?? -1) === 50
                && is_array($runningPayload)
                && (int) ($runningPayload['resource_id'] ?? 0) === $res['A']
                && (int) ($runningPayload['event_id'] ?? 0) === $eventId,
            'rerun of a running job should preserve running state/attempts/locks, update payload/priority and set rerun_requested=1, got '
                . var_export(array($runningRerun, $runningJob), true)
        );

        // --- terminal jobs requeued (succeeded/failed/cancelled) ----------
        ps_query(
            "UPDATE hmcc_job SET status = 'succeeded', attempts = 2, locked_at = NOW(), locked_by = 'old-worker',
                    finished_at = NOW(), result_json = '{}', last_error = '(inherited)' WHERE dedupe_key = ?",
            array('s', 'suggest_actions:' . $res['A'])
        );
        ps_query(
            "UPDATE hmcc_job SET status = 'cancelled', attempts = 1, locked_at = NOW(), locked_by = 'old-worker',
                    finished_at = NOW(), result_json = '{}', last_error = 'cancelled' WHERE dedupe_key = ?",
            array('s', 'suggest_actions:' . $res['B'])
        );
        setup_user(get_user($leadUser));
        $requeue = \Hmcc\Actions\ActionRun::backfill($leadUser, array('event_id' => $eventId));
        test_assert(
            (int) ($requeue['created'] ?? -1) === 0
                && (int) ($requeue['requeued'] ?? -1) === 2
                && (int) ($requeue['existing'] ?? -1) === 0,
            'terminal jobs should be requeued, got ' . var_export($requeue, true)
        );
        $requeuedJobs = hmcc_actionrun_jobs_for(array($res['A'], $res['B']));
        foreach (array('A', 'B') as $label) {
            $job = $requeuedJobs[$res[$label]];
            test_assert(
                ($job['type'] ?? '') === 'suggest_actions'
                    && ($job['status'] ?? '') === 'queued'
                    && (int) ($job['attempts'] ?? -1) === 0
                    && (int) ($job['max_attempts'] ?? 0) === 3
                    && ($job['available_at'] ?? null) !== null
                    && ($job['locked_at'] ?? null) === null
                    && ($job['locked_by'] ?? null) === null
                    && ($job['finished_at'] ?? null) === null
                    && ($job['last_error'] ?? null) === null
                    && ($job['result_json'] ?? null) === null
                    && (int) ($job['rerun_requested'] ?? -1) === 0,
                "terminal job $label should be requeued cleanly, got " . var_export($job, true)
            );
        }
        // Failed status also requeues.
        ps_query(
            "UPDATE hmcc_job SET status = 'failed', attempts = 3, last_error = 'boom', finished_at = NOW() WHERE dedupe_key = ?",
            array('s', 'suggest_actions:' . $res['A'])
        );
        setup_user(get_user($actionUser));
        $requeueFailed = \Hmcc\Actions\ActionRun::backfill($actionUser, array('event_id' => $eventId));
        test_assert(
            (int) ($requeueFailed['requeued'] ?? -1) === 1
                && (int) ($requeueFailed['existing'] ?? -1) === 1,
            'failed job should requeue while queued job is preserved, got ' . var_export($requeueFailed, true)
        );
        test_assert(
            (string) ps_value(
                'SELECT status AS `value` FROM hmcc_job WHERE dedupe_key = ?',
                array('s', 'suggest_actions:' . $res['A']),
                ''
            ) === 'queued',
            'failed job should be queued again'
        );

        // --- resource_ids scope (including library asset w/o item) --------
        setup_user(get_user($jobUser));
        $explicit = \Hmcc\Actions\ActionRun::backfill($jobUser, array(
            'resource_ids' => array($res['G'], $res['D'], $res['E'], $res['I']),
        ));
        test_assert(
            (int) ($explicit['created'] ?? -1) === 1
                && (int) ($explicit['existing'] ?? -1) === 0
                && (int) ($explicit['requeued'] ?? -1) === 0
                && array_values($explicit['resources'] ?? array()) === array($res['G']),
            'resource_ids scope should queue only accepted G and skip D/E/I, got ' . var_export($explicit, true)
        );
        $jobG = hmcc_actionrun_jobs_for(array($res['G']))[$res['G']] ?? null;
        test_assert(is_array($jobG), 'G should get a suggest_actions job');
        if (is_array($jobG)) {
            $payloadG = json_decode((string) ($jobG['payload_json'] ?? ''), true);
            test_assert(
                (int) ($payloadG['resource_id'] ?? 0) === $res['G']
                    && (int) ($payloadG['item_id'] ?? 0) === $itemG
                    && (int) ($payloadG['event_id'] ?? 0) === $event2Id
                    && ($payloadG['reason'] ?? '') === 'actions.backfill'
                    && ($payloadG['scope']['resource_ids'] ?? null) === array($res['G'], $res['D'], $res['E'], $res['I']),
                'resource_ids job payload mismatch: ' . var_export($payloadG, true)
            );
        }
        test_assert(
            !isset(hmcc_actionrun_jobs_for(array($res['D'], $res['E'], $res['I']))[$res['D']]),
            'rejected D must not get a backfill job'
        );
        $explicitRerun = \Hmcc\Actions\ActionRun::backfill($jobUser, array('resource_ids' => array($res['G'])));
        test_assert(
            (int) ($explicitRerun['created'] ?? -1) === 0 && (int) ($explicitRerun['existing'] ?? -1) === 1,
            'resource_ids rerun should dedupe G, got ' . var_export($explicitRerun, true)
        );

        // --- collection scope (A/B existing, H library asset created) -----
        setup_user(get_user($jobUser));
        $collectionResult = \Hmcc\Actions\ActionRun::backfill($jobUser, array('collection_id' => $collection));
        test_assert(
            (int) ($collectionResult['created'] ?? -1) === 1
                && (int) ($collectionResult['existing'] ?? -1) === 2
                && (int) ($collectionResult['requeued'] ?? -1) === 0
                && array_values($collectionResult['resources'] ?? array()) === array($res['H']),
            'collection scope should create H and dedupe A/B, skip D/I, got ' . var_export($collectionResult, true)
        );
        $jobH = hmcc_actionrun_jobs_for(array($res['H']))[$res['H']] ?? null;
        test_assert(is_array($jobH), 'library asset H should get a suggest_actions job');
        if (is_array($jobH)) {
            $payloadH = json_decode((string) ($jobH['payload_json'] ?? ''), true);
            test_assert(
                (int) ($payloadH['resource_id'] ?? 0) === $res['H']
                    && !array_key_exists('item_id', $payloadH)
                    && !array_key_exists('event_id', $payloadH)
                    && ($payloadH['reason'] ?? '') === 'actions.backfill'
                    && (int) ($payloadH['scope']['collection_id'] ?? 0) === $collection,
                'library asset payload should omit item/event and include scope, got ' . var_export($payloadH, true)
            );
        }
        test_assert(
            !isset(hmcc_actionrun_jobs_for(array($res['D'], $res['I']))[$res['D']])
                && !isset(hmcc_actionrun_jobs_for(array($res['D'], $res['I']))[$res['I']]),
            'collection scope must exclude rejected and hidden resources'
        );
        $collectionAudits = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'actions.backfill' ORDER BY id DESC LIMIT 1",
            array()
        );
        test_assert(count($collectionAudits) === 1, 'collection backfill should write an audit row');
        if (count($collectionAudits) === 1) {
            $collectionAudit = $collectionAudits[0];
            $collectionDetails = json_decode((string) ($collectionAudit['details_json'] ?? ''), true);
            test_assert(
                (int) ($collectionAudit['actor_user_id'] ?? 0) === $jobUser
                    && ($collectionAudit['event_id'] ?? null) === null
                    && is_array($collectionDetails)
                    && (int) ($collectionDetails['scope']['collection_id'] ?? 0) === $collection
                    && (int) ($collectionDetails['created'] ?? -1) === 1
                    && (int) ($collectionDetails['existing'] ?? -1) === 2
                    && (int) ($collectionDetails['skipped'] ?? -1) === 2
                    && is_array($collectionDetails['skip_reasons'] ?? null),
                'collection backfill audit should record actor/scope/counts and null event_id, got '
                    . var_export($collectionAudit, true)
            );
        }

        // --- limit cap / limited reporting --------------------------------
        setup_user(get_user($actionUser));
        $limited = \Hmcc\Actions\ActionRun::backfill($actionUser, array(
            'collection_id' => $limitCollection,
            'limit' => 2,
        ));
        test_assert(
            (int) ($limited['created'] ?? -1) === 2
                && ($limited['limited'] ?? false) === true
                && (int) ($limited['remaining'] ?? 0) === 1
                && (int) ($limited['limit'] ?? 0) === 2
                && count($limited['resources'] ?? array()) === 2,
            'limit=2 should cap newly queued jobs and report limited/remaining, got ' . var_export($limited, true)
        );
        // Existing queued jobs do not consume the cap, so a scoped rerun progresses.
        $progress = \Hmcc\Actions\ActionRun::backfill($actionUser, array(
            'collection_id' => $limitCollection,
            'limit' => 2,
        ));
        test_assert(
            (int) ($progress['created'] ?? -1) === 1
                && (int) ($progress['existing'] ?? -1) === 2
                && ($progress['limited'] ?? true) === false
                && (int) ($progress['remaining'] ?? -1) === 0,
            'existing jobs should not consume the per-call cap, got ' . var_export($progress, true)
        );
        $capCheck = \Hmcc\Actions\ActionRun::backfill($actionUser, array(
            'collection_id' => $limitCollection,
            'limit' => 999,
        ));
        test_assert(
            (int) ($capCheck['limit'] ?? 0) === 50
                && (int) ($capCheck['requested_limit'] ?? 0) === 999
                && (int) ($capCheck['existing'] ?? -1) === 3
                && (int) ($capCheck['created'] ?? -1) === 0
                && ($capCheck['limited'] ?? true) === false,
            'limit=999 should be capped to 50 and dedupe all three jobs, got ' . var_export($capCheck, true)
        );
        test_assert(
            (int) ps_value(
                'SELECT COUNT(*) AS `value` FROM hmcc_job WHERE dedupe_key IN (?, ?, ?)',
                array('s', 'suggest_actions:' . $resK, 's', 'suggest_actions:' . $resL, 's', 'suggest_actions:' . $resM),
                0
            ) === 3,
            'limit collection should have exactly three jobs'
        );

        // --- API actions: CSRF / auth / envelope --------------------------
        $jobsBeforeApi = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0);
        $auditBeforeApi = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0);
        setup_user(get_user($actionUser));
        $csrf = \Hmcc\Auth::csrfToken();
        $noCsrf = \Hmcc\Api::handle('actions.backfill', array(
            'scope' => array('event_id' => $eventId),
        ));
        test_assert(
            ($noCsrf['ok'] ?? null) === false
                && (int) ($noCsrf['status'] ?? 0) === 403
                && ($noCsrf['error']['code'] ?? '') === 'forbidden',
            'actions.backfill without CSRF should be forbidden, got ' . var_export($noCsrf, true)
        );
        setup_user(get_user($viewerUser));
        $viewerCsrf = \Hmcc\Auth::csrfToken();
        $viewerApi = \Hmcc\Api::handle('actions.backfill', array(
            'csrf_token' => $viewerCsrf,
            'scope' => array('event_id' => $eventId),
        ));
        test_assert(
            ($viewerApi['ok'] ?? null) === false
                && (int) ($viewerApi['status'] ?? 0) === 403
                && ($viewerApi['error']['code'] ?? '') === 'forbidden',
            'viewer actions.backfill should be 403, got ' . var_export($viewerApi, true)
        );
        setup_user(get_user($actionUser));
        $csrf = \Hmcc\Auth::csrfToken();
        $badScopeApi = \Hmcc\Api::handle('actions.backfill', array(
            'csrf_token' => $csrf,
            'scope' => array(),
        ));
        test_assert(
            ($badScopeApi['ok'] ?? null) === false
                && (int) ($badScopeApi['status'] ?? 0) === 400
                && ($badScopeApi['error']['code'] ?? '') === 'invalid_scope',
            'empty scope via API should be 400 invalid_scope, got ' . var_export($badScopeApi, true)
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $jobsBeforeApi
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0) === $auditBeforeApi,
            'rejected API calls must not write jobs or audit rows'
        );
        $apiOk = \Hmcc\Api::handle('actions.backfill', array(
            'csrf_token' => $csrf,
            'scope' => array('event_id' => $eventId, 'limit' => 1),
        ));
        test_assert(
            ($apiOk['ok'] ?? null) === true
                && (int) ($apiOk['data']['existing'] ?? -1) === 2
                && (int) ($apiOk['data']['limit'] ?? 0) === 1
                && (int) ($apiOk['data']['created'] ?? -1) === 0
                && ($apiOk['data']['limited'] ?? true) === false
                && (int) ($apiOk['data']['remaining'] ?? -1) === 0,
            'actions.backfill API should return success summary via nested scope, got ' . var_export($apiOk, true)
        );
        $apiTopLevel = \Hmcc\Api::handle('actions.backfill', array(
            'csrf_token' => $csrf,
            'resource_ids' => array($res['G']),
        ));
        test_assert(
            ($apiTopLevel['ok'] ?? null) === true
                && (int) ($apiTopLevel['data']['existing'] ?? -1) === 1,
            'actions.backfill API should accept top-level resource_ids, got ' . var_export($apiTopLevel, true)
        );

        // Unauthenticated API call -> 401 envelope.
        $savedGlobals = array(
            'userref' => $GLOBALS['userref'] ?? null,
            'username' => $GLOBALS['username'] ?? null,
            'userpermissions' => $GLOBALS['userpermissions'] ?? null,
            'usersession' => $GLOBALS['usersession'] ?? null,
        );
        unset($GLOBALS['userref'], $GLOBALS['username'], $GLOBALS['userpermissions'], $GLOBALS['usersession']);
        $unauth = \Hmcc\Api::handle('actions.backfill', array(
            'csrf_token' => $csrf,
            'scope' => array('event_id' => $eventId),
        ));
        $GLOBALS['userref'] = $savedGlobals['userref'];
        $GLOBALS['username'] = $savedGlobals['username'];
        $GLOBALS['userpermissions'] = $savedGlobals['userpermissions'];
        $GLOBALS['usersession'] = $savedGlobals['usersession'];
        setup_user(get_user(1));
        test_assert(
            ($unauth['ok'] ?? null) === false && (int) ($unauth['status'] ?? 0) === 401,
            'unauthenticated actions.backfill should be 401, got ' . var_export($unauth, true)
        );

        // No core table writes by backfill: only hmcc_job/hmcc_audit rows appear
        // after the earlier baseline; verify no hmcc_action_suggestion rows and
        // only the expected hmcc_job rows were created.
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_action_suggestion WHERE resource_id IN (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                array(
                    'i', $res['A'], 'i', $res['B'], 'i', $res['C'], 'i', $res['D'], 'i', $res['E'],
                    'i', $res['F'], 'i', $res['G'], 'i', $res['H'], 'i', $res['I'],
                ),
                0
            ) === 0,
            'PHP backfill must not create action suggestions directly'
        );
    } finally {
        hmcc_review_test_cleanup($fixtures, $configSnapshot);
    }
}
