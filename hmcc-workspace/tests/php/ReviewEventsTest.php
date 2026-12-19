<?php
/**
 * Task 4 — Review event/batch model tests.
 *
 * Covers Hmcc\Review\Events validation (date/display name/slug), uniqueness,
 * status rules, audit rows, batch creation/assignment/listing and permissions.
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function test_reviewevents()
{
    hmcc_review_test_require('include/Review/Events.php');
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';

    $token = 'REVT' . strtoupper(bin2hex(random_bytes(4)));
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

        $leadGroup = hmcc_review_test_create_group('HMCC E Lead ' . $token, 'hmcc_manage_events,hmcc_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC E Reviewer ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC E Viewer ' . $token, 's');
        $vOnlyGroup = hmcc_review_test_create_group('HMCC E VOnly ' . $token, 's,v');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup, $viewerGroup, $vOnlyGroup);

        $leadUser = hmcc_review_test_create_user('hmcc_ev_lead_' . strtolower($token), $leadGroup, 'HMCC Event Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_ev_rev_' . strtolower($token), $reviewerGroup, 'HMCC Event Reviewer');
        $reviewer2User = hmcc_review_test_create_user('hmcc_ev_rev2_' . strtolower($token), $reviewerGroup, 'HMCC Event Reviewer 2');
        $viewerUser = hmcc_review_test_create_user('hmcc_ev_view_' . strtolower($token), $viewerGroup, 'HMCC Event Viewer');
        $vOnlyUser = hmcc_review_test_create_user('hmcc_ev_vonly_' . strtolower($token), $vOnlyGroup, 'HMCC Event VOnly');
        $fixtures['users'] = array($leadUser, $reviewerUser, $reviewer2User, $viewerUser, $vOnlyUser);

        // Configure a library workspace ID to prove Events::create stores it.
        hmcc_review_test_set_config(array('hmcc_library_workspace_id' => 4242));

        $eventDate = date('Y-m-d', strtotime('2031-05-17'));
        $eventName = 'Sunday Celebration ' . $token;

        // ------------------------------------------------------------------
        // 1. Permission checks: viewer/reviewer cannot create events.
        // ------------------------------------------------------------------
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($viewerUser, $eventDate, $eventName): void {
                \Hmcc\Review\Events::create($viewerUser, $eventDate, $eventName);
            },
            'viewer event create',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function (): void {
                \Hmcc\Review\Events::list();
            },
            'viewer event list',
            403,
            'forbidden'
        );
        // A 'v' (view all resources) group is not an implicit admin/reviewer.
        setup_user(get_user($vOnlyUser));
        hmcc_review_test_expect_error(
            static function (): void {
                \Hmcc\Review\Events::list();
            },
            'v-only event list',
            403,
            'forbidden'
        );

        setup_user(get_user($reviewerUser));
        hmcc_review_test_expect_error(
            static function () use ($reviewerUser, $eventDate, $eventName): void {
                \Hmcc\Review\Events::create($reviewerUser, $eventDate, $eventName);
            },
            'reviewer event create',
            403,
            'forbidden'
        );

        // ------------------------------------------------------------------
        // 2. Validation: date, display name, slug, uniqueness.
        // ------------------------------------------------------------------
        setup_user(get_user($leadUser));
        foreach (array('2026/12/17', '2026-02-30', '2026-13-01', 'not-a-date', '2026-1-1', '') as $badDate) {
            hmcc_review_test_expect_error(
                static function () use ($leadUser, $badDate, $token): void {
                    \Hmcc\Review\Events::create($leadUser, $badDate, 'Bad Date ' . $token);
                },
                "invalid date '$badDate'",
                400,
                'invalid_event_date'
            );
        }
        foreach (array('', '   ', str_repeat('A', 121)) as $badName) {
            hmcc_review_test_expect_error(
                static function () use ($leadUser, $eventDate, $badName): void {
                    \Hmcc\Review\Events::create($leadUser, $eventDate, $badName);
                },
                'invalid display name',
                400,
                'invalid_display_name'
            );
        }
        hmcc_review_test_expect_error(
            static function () use ($leadUser, $eventDate): void {
                \Hmcc\Review\Events::create($leadUser, $eventDate, '///');
            },
            'display name with empty slug',
            400,
            'invalid_event_slug'
        );

        // Successful creation derives a slug without whitespace/invalid chars.
        $created = \Hmcc\Review\Events::create($leadUser, $eventDate, $eventName, 3);
        $eventId = (int) ($created['id'] ?? 0);
        test_assert($eventId > 0, 'event create should return id, got ' . var_export($created, true));
        test_assert(
            ($created['event_date'] ?? '') === $eventDate
                && ($created['display_name'] ?? '') === $eventName
                && ($created['event_slug'] ?? '') === 'SundayCelebration' . $token
                && ($created['status'] ?? '') === 'collecting'
                && ($created['timezone'] ?? '') === 'Asia/Hong_Kong'
                && (int) ($created['library_workspace_id'] ?? -1) === 4242
                && (int) ($created['created_by'] ?? 0) === $leadUser
                && (int) ($created['reopen_count'] ?? -1) === 0,
            'created event fields mismatch: ' . var_export($created, true)
        );

        // Unicode letters/digits are preserved in the slug.
        $unicodeEvent = \Hmcc\Review\Events::create($leadUser, $eventDate, '新年 崇拜 / 特別聚會 ' . $token);
        $unicodeId = (int) ($unicodeEvent['id'] ?? 0);
        test_assert($unicodeId > 0, 'unicode event should be created');
        test_assert(
            ($unicodeEvent['event_slug'] ?? '') === '新年崇拜特別聚會' . $token,
            'unicode slug should preserve letters/digits and drop whitespace/punctuation, got '
                . var_export($unicodeEvent['event_slug'] ?? null, true)
        );

        // Duplicate (event_date, event_slug) is rejected even with a different display name.
        hmcc_review_test_expect_error(
            static function () use ($leadUser, $eventDate, $token): void {
                \Hmcc\Review\Events::create($leadUser, $eventDate, 'SundayCelebration' . $token);
            },
            'duplicate date+slug event',
            409,
            'duplicate_event'
        );
        // Duplicate (event_date, display_name) is rejected.
        hmcc_review_test_expect_error(
            static function () use ($leadUser, $eventDate, $eventName): void {
                \Hmcc\Review\Events::create($leadUser, $eventDate, $eventName);
            },
            'duplicate date+name event',
            409,
            'duplicate_event'
        );

        // Audit row for event creation.
        $auditRows = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'event' AND object_id = ? AND action = 'event.create' ORDER BY id DESC",
            array('i', $eventId)
        );
        test_assert(count($auditRows) === 1, 'event create should write one audit row, found ' . count($auditRows));
        if (count($auditRows) === 1) {
            $audit = $auditRows[0];
            test_assert(
                (int) $audit['actor_user_id'] === $leadUser
                    && (int) $audit['event_id'] === $eventId
                    && is_array(json_decode((string) $audit['details_json'], true)),
                'event.create audit row should include actor, event id and JSON details, got ' . var_export($audit, true)
            );
        }

        // ------------------------------------------------------------------
        // 3. list()/get(): reviewer allowed, viewer denied.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        $list = \Hmcc\Review\Events::list();
        $found = null;
        foreach ($list as $row) {
            if ((int) ($row['id'] ?? 0) === $eventId) {
                $found = $row;
            }
        }
        test_assert($found !== null, 'reviewer list() should include the created event');
        if ($found !== null) {
            foreach (array('batch_count', 'item_count', 'pending_count', 'keep_count', 'reject_count') as $key) {
                test_assert(array_key_exists($key, $found), "event list row should include '$key'");
            }
            test_assert(
                (int) ($found['batch_count'] ?? -1) === 0 && (int) ($found['item_count'] ?? -1) === 0,
                'new event should start with zero batches/items, got ' . var_export($found, true)
            );
        }
        $got = \Hmcc\Review\Events::get($eventId);
        test_assert(
            ($got['id'] ?? 0) === $eventId && isset($got['batches']) && is_array($got['batches']),
            'Events::get should return event with batches, got ' . var_export($got, true)
        );
        hmcc_review_test_expect_error(
            static function (): void {
                \Hmcc\Review\Events::get(999999);
            },
            'missing event get',
            404,
            'not_found'
        );

        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($eventId): void {
                \Hmcc\Review\Events::get($eventId);
            },
            'viewer event get',
            403,
            'forbidden'
        );

        // ------------------------------------------------------------------
        // 4. Batches: create/list permissions, assignment, uniqueness, audit.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        $batch = \Hmcc\Review\Events::createBatch($eventId, 'Camera A', $reviewerUser, 180);
        $batchId = (int) ($batch['id'] ?? 0);
        test_assert($batchId > 0, 'reviewer should create a batch, got ' . var_export($batch, true));
        test_assert(
            ($batch['event_id'] ?? null) === $eventId
                && ($batch['card_label'] ?? '') === 'Camera A'
                && (int) ($batch['reviewer_user_id'] ?? 0) === $reviewerUser
                && (int) ($batch['clock_offset_seconds'] ?? -999) === 180
                && ($batch['status'] ?? '') === 'uploading'
                && (int) ($batch['created_by'] ?? 0) === $reviewerUser
                && ($batch['upload_closed_at'] ?? null) === null,
            'batch fields mismatch: ' . var_export($batch, true)
        );

        hmcc_review_test_expect_error(
            static function () use ($eventId, $reviewerUser): void {
                \Hmcc\Review\Events::createBatch($eventId, 'Camera A', $reviewerUser, 0);
            },
            'duplicate card label',
            409,
            'duplicate_batch'
        );
        hmcc_review_test_expect_error(
            static function () use ($eventId, $reviewerUser): void {
                \Hmcc\Review\Events::createBatch($eventId, '   ', $reviewerUser, 0);
            },
            'empty card label',
            400,
            'invalid_card_label'
        );
        hmcc_review_test_expect_error(
            static function () use ($eventId, $reviewerUser): void {
                \Hmcc\Review\Events::createBatch($eventId, str_repeat('B', 81), $reviewerUser, 0);
            },
            'too long card label',
            400,
            'invalid_card_label'
        );
        // Reviewer cannot assign another reviewer to a batch.
        hmcc_review_test_expect_error(
            static function () use ($eventId, $reviewerUser, $reviewer2User): void {
                \Hmcc\Review\Events::createBatch($eventId, 'Camera B', $reviewerUser, 0, $reviewer2User);
            },
            'reviewer assigning another reviewer',
            403,
            'forbidden'
        );

        // Lead cannot assign a v-only viewer as reviewer (not an implicit admin).
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($eventId, $leadUser, $vOnlyUser): void {
                \Hmcc\Review\Events::createBatch($eventId, 'Camera VOnly', $leadUser, 0, $vOnlyUser);
            },
            'assign v-only viewer as reviewer',
            400,
            'invalid_reviewer'
        );

        // Lead can create a batch assigned to a reviewer.
        $assignedBatch = \Hmcc\Review\Events::createBatch($eventId, 'Camera B', $leadUser, -90, $reviewerUser);
        $assignedBatchId = (int) ($assignedBatch['id'] ?? 0);
        test_assert($assignedBatchId > 0, 'lead should create assigned batch');
        test_assert(
            (int) ($assignedBatch['reviewer_user_id'] ?? 0) === $reviewerUser
                && (int) ($assignedBatch['created_by'] ?? 0) === $leadUser
                && (int) ($assignedBatch['clock_offset_seconds'] ?? 0) === -90,
            'lead-assigned batch fields mismatch: ' . var_export($assignedBatch, true)
        );

        $batchAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'batch' AND object_id = ? AND action = 'batch.create'",
            array('i', $batchId)
        );
        test_assert(
            count($batchAudit) === 1
                && (int) $batchAudit[0]['actor_user_id'] === $reviewerUser
                && (int) $batchAudit[0]['event_id'] === $eventId,
            'batch create should write audit row with actor/event, got ' . var_export($batchAudit, true)
        );

        setup_user(get_user($reviewerUser));
        $batches = \Hmcc\Review\Events::listBatches($eventId);
        test_assert(count($batches) === 2, 'listBatches(event) should return 2 batches, got ' . count($batches));
        $byId = array();
        foreach ($batches as $b) {
            $byId[(int) ($b['id'] ?? 0)] = $b;
        }
        test_assert(
            isset($byId[$batchId], $byId[$assignedBatchId])
                && (int) ($byId[$batchId]['item_count'] ?? -1) === 0,
            'listBatches should return both created batches with item_count'
        );
        $allBatches = \Hmcc\Review\Events::listBatches();
        test_assert(count($allBatches) >= 2, 'listBatches() without event filter should return batches');
        setup_user(get_user($leadUser));
        $otherEvent = \Hmcc\Review\Events::create($leadUser, date('Y-m-d', strtotime('2031-06-01')), 'Other Event ' . $token);
        $otherEventId = (int) ($otherEvent['id'] ?? 0);
        setup_user(get_user($reviewerUser));
        $otherBatches = \Hmcc\Review\Events::listBatches($otherEventId);
        test_assert($otherBatches === array(), 'listBatches(other event) should be empty');

        // Batch create capability: viewer denied.
        setup_user(get_user($viewerUser));
        hmcc_review_test_expect_error(
            static function () use ($eventId): void {
                \Hmcc\Review\Events::listBatches($eventId);
            },
            'viewer batch list',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($eventId, $viewerUser): void {
                \Hmcc\Review\Events::createBatch($eventId, 'Camera Z', $viewerUser, 0);
            },
            'viewer batch create',
            403,
            'forbidden'
        );

        // ------------------------------------------------------------------
        // 5. closeCards/cancel status rules + audit.
        // ------------------------------------------------------------------
        setup_user(get_user($reviewerUser));
        hmcc_review_test_expect_error(
            static function () use ($eventId, $reviewerUser): void {
                \Hmcc\Review\Events::closeCards($eventId, $reviewerUser);
            },
            'reviewer closeCards',
            403,
            'forbidden'
        );
        hmcc_review_test_expect_error(
            static function () use ($eventId, $reviewerUser): void {
                \Hmcc\Review\Events::cancel($eventId, $reviewerUser);
            },
            'reviewer cancel',
            403,
            'forbidden'
        );

        setup_user(get_user($leadUser));
        $closed = \Hmcc\Review\Events::closeCards($eventId, $leadUser);
        test_assert(
            ($closed['status'] ?? '') === 'reviewing'
                && ($closed['cards_closed_at'] ?? null) !== null,
            'closeCards should move collecting -> reviewing and set cards_closed_at, got ' . var_export($closed, true)
        );
        $closeAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'event' AND object_id = ? AND action = 'event.close_cards'",
            array('i', $eventId)
        );
        test_assert(count($closeAudit) === 1, 'closeCards should write audit row');
        // Idempotent closeCards.
        $closedAgain = \Hmcc\Review\Events::closeCards($eventId, $leadUser);
        test_assert(
            ($closedAgain['cards_closed_at'] ?? null) === ($closed['cards_closed_at'] ?? 'x'),
            'repeat closeCards should be idempotent'
        );
        hmcc_review_test_expect_error(
            static function () use ($leadUser): void {
                \Hmcc\Review\Events::closeCards(999999, $leadUser);
            },
            'missing event closeCards',
            404,
            'not_found'
        );

        // Cancel is allowed before finalization.
        $cancelled = \Hmcc\Review\Events::cancel($otherEventId, $leadUser);
        test_assert(($cancelled['status'] ?? '') === 'cancelled', 'cancel should set status cancelled');
        $cancelAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE object_type = 'event' AND object_id = ? AND action = 'event.cancel'",
            array('i', $otherEventId)
        );
        test_assert(count($cancelAudit) === 1, 'cancel should write audit row');
        // Idempotent repeat cancel does not write another audit row.
        $cancelledAgain = \Hmcc\Review\Events::cancel($otherEventId, $leadUser);
        test_assert(
            ($cancelledAgain['status'] ?? '') === 'cancelled'
                && count(ps_query(
                    "SELECT * FROM hmcc_audit WHERE object_type = 'event' AND object_id = ? AND action = 'event.cancel'",
                    array('i', $otherEventId)
                )) === 1,
            'repeat cancel should be idempotent without duplicate audit'
        );
        // A cancelled event cannot be closed.
        hmcc_review_test_expect_error(
            static function () use ($otherEventId, $leadUser): void {
                \Hmcc\Review\Events::closeCards($otherEventId, $leadUser);
            },
            'closeCards cancelled event',
            409,
            'invalid_state'
        );

        // Finalized events cannot be cancelled or have cards closed.
        $finalEventDate = date('Y-m-d', strtotime('2031-07-01'));
        $finalEvent = \Hmcc\Review\Events::create($leadUser, $finalEventDate, 'Finalized Event ' . $token);
        $finalEventId = (int) ($finalEvent['id'] ?? 0);
        ps_query("UPDATE hmcc_event SET status = 'finalized', finalized_at = NOW(), finalized_by = ? WHERE id = ?", array('i', $leadUser, 'i', $finalEventId));
        hmcc_review_test_expect_error(
            static function () use ($finalEventId, $leadUser): void {
                \Hmcc\Review\Events::cancel($finalEventId, $leadUser);
            },
            'cancel finalized event',
            409,
            'not_cancellable'
        );
        hmcc_review_test_expect_error(
            static function () use ($finalEventId, $leadUser): void {
                \Hmcc\Review\Events::closeCards($finalEventId, $leadUser);
            },
            'closeCards finalized event',
            409,
            'invalid_state'
        );

        // Closed cards / terminal states reject createBatch; reopened/finalized
        // reject cancel and closeCards while holding event-row locks.
        hmcc_review_test_expect_error(
            static function () use ($eventId, $leadUser): void {
                \Hmcc\Review\Events::createBatch($eventId, 'After Close', $leadUser, 0);
            },
            'createBatch after cards closed',
            409,
            'cards_closed'
        );
        hmcc_review_test_expect_error(
            static function () use ($finalEventId, $leadUser): void {
                \Hmcc\Review\Events::createBatch($finalEventId, 'After Finalize', $leadUser, 0);
            },
            'createBatch finalized event',
            409,
            'invalid_state'
        );
        hmcc_review_test_expect_error(
            static function () use ($otherEventId, $leadUser): void {
                \Hmcc\Review\Events::createBatch($otherEventId, 'After Cancel', $leadUser, 0);
            },
            'createBatch cancelled event',
            409,
            'invalid_state'
        );
        $reopenedEvent = \Hmcc\Review\Events::create(
            $leadUser,
            date('Y-m-d', strtotime('2031-07-02')),
            'Reopened Event ' . $token
        );
        $reopenedEventId = (int) ($reopenedEvent['id'] ?? 0);
        ps_query(
            "UPDATE hmcc_event SET status = 'reopened', reopen_count = 1, finalized_at = NOW(), finalized_by = ? WHERE id = ?",
            array('i', $leadUser, 'i', $reopenedEventId)
        );
        hmcc_review_test_expect_error(
            static function () use ($reopenedEventId, $leadUser): void {
                \Hmcc\Review\Events::cancel($reopenedEventId, $leadUser);
            },
            'cancel reopened event',
            409,
            'not_cancellable'
        );
        hmcc_review_test_expect_error(
            static function () use ($reopenedEventId, $leadUser): void {
                \Hmcc\Review\Events::closeCards($reopenedEventId, $leadUser);
            },
            'closeCards reopened event',
            409,
            'invalid_state'
        );

        // ------------------------------------------------------------------
        // 6. API actions through Api::handle().
        // ------------------------------------------------------------------
        setup_user(get_user($leadUser));
        $csrf = \Hmcc\Auth::csrfToken();
        $apiCreate = \Hmcc\Api::handle('review.events.create', array(
            'csrf_token' => $csrf,
            'event_date' => date('Y-m-d', strtotime('2031-08-01')),
            'display_name' => 'API Event ' . $token,
            'expected_cards' => 2,
        ));
        $apiEventId = (int) ($apiCreate['data']['id'] ?? 0);
        test_assert(
            ($apiCreate['ok'] ?? null) === true && $apiEventId > 0,
            'review.events.create API should succeed, got ' . var_export($apiCreate, true)
        );
        $noCsrf = \Hmcc\Api::handle('review.events.create', array(
            'event_date' => date('Y-m-d', strtotime('2031-08-02')),
            'display_name' => 'No CSRF ' . $token,
        ));
        test_assert(
            ($noCsrf['ok'] ?? null) === false && ($noCsrf['status'] ?? null) === 403,
            'review.events.create without CSRF should be 403, got ' . var_export($noCsrf, true)
        );
        $apiList = \Hmcc\Api::handle('review.events.list', array());
        $apiListIds = array_map(static fn($row) => (int) ($row['id'] ?? 0), $apiList['data'] ?? array());
        test_assert(
            ($apiList['ok'] ?? null) === true && in_array($eventId, $apiListIds, true),
            'review.events.list API should include event, got ' . var_export($apiList, true)
        );
        $apiGet = \Hmcc\Api::handle('review.events.get', array('event_id' => $eventId));
        test_assert(
            ($apiGet['ok'] ?? null) === true && (int) ($apiGet['data']['id'] ?? 0) === $eventId,
            'review.events.get API should return event, got ' . var_export($apiGet, true)
        );
        $apiBatch = \Hmcc\Api::handle('review.batches.create', array(
            'csrf_token' => $csrf,
            'event_id' => $apiEventId,
            'card_label' => 'API Card',
            'clock_offset_seconds' => 60,
        ));
        $apiBatchId = (int) ($apiBatch['data']['id'] ?? 0);
        test_assert(
            ($apiBatch['ok'] ?? null) === true && $apiBatchId > 0,
            'review.batches.create API should succeed, got ' . var_export($apiBatch, true)
        );
        $apiBatchList = \Hmcc\Api::handle('review.batches.list', array('event_id' => $apiEventId));
        test_assert(
            ($apiBatchList['ok'] ?? null) === true
                && count($apiBatchList['data'] ?? array()) === 1
                && (int) ($apiBatchList['data'][0]['id'] ?? 0) === $apiBatchId,
            'review.batches.list API should return the batch, got ' . var_export($apiBatchList, true)
        );
        $apiClose = \Hmcc\Api::handle('review.events.close_cards', array(
            'csrf_token' => $csrf,
            'event_id' => $apiEventId,
        ));
        test_assert(
            ($apiClose['ok'] ?? null) === true && ($apiClose['data']['status'] ?? '') === 'reviewing',
            'review.events.close_cards API should succeed, got ' . var_export($apiClose, true)
        );
    } finally {
        hmcc_review_test_cleanup($fixtures, $configSnapshot);
    }
}
