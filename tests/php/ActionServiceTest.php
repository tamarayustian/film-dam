<?php
/**
 * Task 13 — human action-tag review API and taxonomy node service tests.
 *
 * Uses disposable action field/nodes, resources, event/batch/item rows,
 * collections, users/groups, action suggestions and config overrides; all
 * fixtures are removed and baseline/config restored in finally (R17).
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function hmcc_actions_test_clear_caches(): void
{
    $GLOBALS['get_resource_data_cache'] = array();
    $GLOBALS['resource_access_cache'] = array();
    $GLOBALS['get_collection_cache'] = array();
    clear_query_cache('schema');
    clear_query_cache('plugins');
}

function hmcc_actions_test_insert_event(string $token, string $label): int
{
    ps_query(
        'INSERT INTO hmcc_event
            (event_date, display_name, event_slug, library_workspace_id, timezone, status, reopen_count, created_by, created_at, updated_at)
         VALUES (?, ?, ?, 0, ?, ?, 0, 1, NOW(), NOW())',
        array(
            's', '2031-12-19',
            's', 'ActionService Event ' . $label . ' ' . $token,
            's', 'ActionService' . $label . $token,
            's', 'Asia/Hong_Kong',
            's', 'finalized',
        )
    );
    return (int) sql_insert_id();
}

function hmcc_actions_test_insert_batch(int $eventId, string $label): int
{
    ps_query(
        "INSERT INTO hmcc_batch
            (event_id, card_label, clock_offset_seconds, status, created_by, created_at, updated_at)
         VALUES (?, ?, 0, 'reviewed', 1, NOW(), NOW())",
        array('i', $eventId, 's', $label)
    );
    return (int) sql_insert_id();
}

function hmcc_actions_test_insert_item(int $resourceId, int $eventId, int $batchId): int
{
    ps_query(
        "INSERT INTO hmcc_item
            (resource_id, event_id, batch_id, original_filename, file_sha256, file_size, mime,
             analysis_state, review_state, deferred, uploaded_by, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 1024, 'image/jpeg', 'ready', 'keep', 0, 1, NOW(), NOW())",
        array(
            'i', $resourceId,
            'i', $eventId,
            'i', $batchId,
            's', 'actions_' . $resourceId . '.jpg',
            's', str_pad((string) $resourceId, 64, 'b'),
        )
    );
    return (int) sql_insert_id();
}

function hmcc_actions_test_insert_suggestion(
    int $resourceId,
    string $label,
    ?float $confidence,
    string $status = 'pending',
    string $model = 'test-model',
    string $promptVersion = 'v1',
    ?float $frameTime = null,
    ?string $evidence = null,
    ?string $analysisRun = null,
    ?int $reviewedBy = null,
    ?string $reviewedAt = null,
    string $createdAt = '2026-12-19 10:00:00'
): int {
    ps_query(
        'INSERT INTO hmcc_action_suggestion
            (resource_id, label, confidence, provider, model, prompt_version, frame_time_seconds,
             evidence_note, status, reviewed_by, reviewed_at, created_at, analysis_run)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        array(
            'i', $resourceId,
            's', $label,
            'd', $confidence,
            's', 'ollama',
            's', $model,
            's', $promptVersion,
            'd', $frameTime,
            's', $evidence,
            's', $status,
            'i', $reviewedBy,
            's', $reviewedAt,
            's', $createdAt,
            's', $analysisRun,
        )
    );
    return (int) sql_insert_id();
}

function hmcc_actions_test_suggestion(int $id): ?array
{
    $rows = ps_query('SELECT * FROM hmcc_action_suggestion WHERE id = ?', array('i', $id));
    return count($rows) > 0 ? $rows[0] : null;
}

function hmcc_actions_test_nodes(int $resourceId, int $field): array
{
    return array_values(array_map('intval', get_resource_nodes($resourceId, $field, false)));
}

function hmcc_actions_test_node_in_field(int $nodeId, int $field): bool
{
    return (int) ps_value(
        'SELECT COUNT(*) AS `value` FROM node WHERE ref = ? AND resource_type_field = ?',
        array('i', $nodeId, 'i', $field),
        0
    ) > 0;
}

function hmcc_actions_test_label_node_ref(string $label): ?int
{
    $rows = ps_query('SELECT node_ref FROM hmcc_action_label WHERE label = ?', array('s', $label));
    if (count($rows) === 0 || $rows[0]['node_ref'] === null) {
        return null;
    }
    return (int) $rows[0]['node_ref'];
}

function hmcc_actions_test_audit_count(?string $action = null): int
{
    if ($action === null) {
        return (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_audit', array(), 0);
    }
    return (int) ps_value(
        'SELECT COUNT(*) AS `value` FROM hmcc_audit WHERE action = ?',
        array('s', $action),
        0
    );
}

function hmcc_actions_test_latest_audit(): ?array
{
    $rows = ps_query("SELECT * FROM hmcc_audit WHERE action = 'actions.decide' ORDER BY id DESC LIMIT 1", array());
    if (count($rows) === 0) {
        return null;
    }
    $row = $rows[0];
    $row['details'] = json_decode((string) ($row['details_json'] ?? ''), true);
    return $row;
}

function hmcc_actions_test_search_refs(string $title, string $action): array
{
    $result = \Hmcc\Library::search(array('q' => $title, 'action' => $action), 1, 20);
    return array_map('intval', array_column($result['items'] ?? array(), 'ref'));
}

function hmcc_actions_test_find_suggestion(array $suggestions, int $id): ?array
{
    foreach ($suggestions as $suggestion) {
        if ((int) ($suggestion['id'] ?? 0) === $id) {
            return $suggestion;
        }
    }
    return null;
}

function test_actionservice()
{
    hmcc_review_test_require('include/Api.php');
    hmcc_review_test_require('include/Auth.php');
    hmcc_review_test_require('include/Library.php');
    hmcc_review_test_require('include/Review/Events.php');
    hmcc_review_test_require('include/Actions/ActionService.php');
    include_plugin_config('hmcc_workspace');

    $token = 'ACT' . strtoupper(bin2hex(random_bytes(4)));
    $configSnapshot = hmcc_review_test_snapshot_config();
    $baselines = hmcc_review_test_baselines();
    $labelBaseline = hmcc_review_test_capture_labels();
    $fixtures = array(
        'baselines' => $baselines,
        'label_baseline' => $labelBaseline,
        'node_max' => $baselines['node_max'],
        'keyword_max' => $baselines['keyword_max'],
        'action_field' => 0,
        'collections' => array(),
        'groups' => array(),
        'users' => array(),
        'resources' => array(),
    );
    $invalidField = 0;

    try {
        include_plugin_config('hmcc_workspace');
        setup_user(get_user(1));

        // --- disposable action field + taxonomy reset ----------------------
        $nodeOwnedCol = ps_query("SHOW COLUMNS FROM hmcc_action_suggestion LIKE 'node_owned'", array());
        test_assert(
            count($nodeOwnedCol) === 1
                && strtoupper((string) ($nodeOwnedCol[0]['Null'] ?? '')) === 'NO'
                && (string) ($nodeOwnedCol[0]['Default'] ?? '') === '0',
            'hmcc_action_suggestion.node_owned should exist as NOT NULL DEFAULT 0, got '
                . var_export($nodeOwnedCol, true)
        );
        $actionField = (int) create_resource_type_field(
            'HMCC ActionService Actions ' . $token,
            0,
            FIELD_TYPE_DYNAMIC_KEYWORDS_LIST,
            'hmccactions' . strtolower($token)
        );
        test_assert($actionField > 0, 'disposable Dynamic Keywords List action field should be created');
        $fixtures['action_field'] = $actionField;
        ps_query('UPDATE hmcc_action_label SET node_ref = NULL', array());
        hmcc_review_test_set_config(array('hmcc_action_field' => $actionField));

        // --- users/groups --------------------------------------------------
        $actionGroup = hmcc_review_test_create_group('HMCC Action Review ' . $token, 'hmcc_action_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC Action Reviewer ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC Action Viewer ' . $token, 's');
        $fixtures['groups'] = array($actionGroup, $reviewerGroup, $viewerGroup);
        $actionUser = hmcc_review_test_create_user('hmcc_act_review_' . strtolower($token), $actionGroup, 'Action Reviewer');
        $reviewerUser = hmcc_review_test_create_user('hmcc_act_rev_' . strtolower($token), $reviewerGroup, 'Reviewer');
        $viewerUser = hmcc_review_test_create_user('hmcc_act_view_' . strtolower($token), $viewerGroup, 'Viewer');
        $fixtures['users'] = array($actionUser, $reviewerUser, $viewerUser);

        // --- resources -----------------------------------------------------
        $titleField = \Hmcc\Library::configInt('hmcc_view_title_field', 8);
        $res = array();
        $titles = array();
        foreach (array('A', 'B', 'C', 'D', 'M', 'L1', 'L2', 'LV', 'L3', 'LH', 'LR', 'LA') as $key) {
            $isVideo = $key === 'LV';
            $ext = $isVideo ? 'mp4' : 'jpg';
            $type = $isVideo ? 3 : 1;
            $ref = (int) create_resource($type, 0, 1, 'hmcc_action_test', $ext, false);
            test_assert($ref > 0, "action test resource $key should be created");
            $res[$key] = $ref;
            $fixtures['resources'][] = $ref;
            $title = 'ActionTitle' . $key . $token;
            $titles[$key] = $title;
            $errors = array();
            $saved = update_field($ref, $titleField, $title, $errors, false);
            test_assert($saved === true, "title for resource $key should save: " . implode(', ', $errors));
        }
        hmcc_actions_test_clear_caches();

        // --- events / batches / items / collections ------------------------
        $event1 = hmcc_actions_test_insert_event($token, 'One');
        $event2 = hmcc_actions_test_insert_event($token, 'Two');
        $batch1 = hmcc_actions_test_insert_batch($event1, 'List Card 1');
        $batch2 = hmcc_actions_test_insert_batch($event2, 'List Card 2');
        foreach (array('L1', 'L2', 'LV', 'LH', 'LR', 'LA') as $key) {
            hmcc_actions_test_insert_item($res[$key], $event1, $batch1);
        }
        hmcc_actions_test_insert_item($res['L3'], $event2, $batch2);

        $listCollection = hmcc_review_test_create_collection('HMCC Action List ' . $token, 1);
        $hiddenCollection = hmcc_review_test_create_collection('HMCC Action Hidden ' . $token, 1);
        $fixtures['collections'] = array($listCollection, $hiddenCollection);
        foreach (array('L1', 'L3') as $key) {
            ps_query(
                'INSERT IGNORE INTO collection_resource (collection, resource) VALUES (?, ?)',
                array('i', $listCollection, 'i', $res[$key])
            );
        }
        ps_query(
            'INSERT IGNORE INTO collection_resource (collection, resource) VALUES (?, ?)',
            array('i', $hiddenCollection, 'i', $res['LH'])
        );
        hmcc_review_test_set_config(array(
            'hmcc_action_field' => $actionField,
            'hmcc_staging_collection_id' => $hiddenCollection,
        ));

        // Restricted (admin group only) and archived list fixtures.
        $adminGroupId = (int) (get_user(1)['usergroup'] ?? 0);
        ps_query(
            'UPDATE resource SET access = ? WHERE ref = ?',
            array('i', RESOURCE_ACCESS_CUSTOM_GROUP, 'i', $res['LR'])
        );
        ps_query(
            'INSERT INTO resource_custom_access (resource, usergroup, user, access) VALUES (?, ?, NULL, ?)',
            array('i', $res['LR'], 'i', $adminGroupId, 'i', RESOURCE_ACCESS_FULL)
        );
        ps_query('UPDATE resource SET archive = 1 WHERE ref = ?', array('i', $res['LA']));
        hmcc_actions_test_clear_caches();

        // --- suggestions for decision tests --------------------------------
        $sApprove = hmcc_actions_test_insert_suggestion(
            $res['A'],
            'smiling',
            0.87,
            'pending',
            'decide-model',
            'v1',
            null,
            'person is smiling',
            'run-' . $token . '-a',
            null,
            null,
            '2026-12-19 10:00:01'
        );
        $sReject = hmcc_actions_test_insert_suggestion($res['B'], 'praying', 0.64, 'pending', 'decide-model', 'v1');
        $sBadLabel = hmcc_actions_test_insert_suggestion($res['A'], 'dancing', 0.99, 'pending', 'decide-model', 'v1');

        // --- permissions: viewer/reviewer/spoof denied ---------------------
        $auditStart = hmcc_actions_test_audit_count();
        foreach (array('viewer' => $viewerUser, 'reviewer' => $reviewerUser) as $name => $deniedUser) {
            setup_user(get_user($deniedUser));
            hmcc_actions_test_clear_caches();
            hmcc_review_test_expect_error(
                static function () use ($deniedUser): void {
                    \Hmcc\Actions\ActionService::listPending(array(), 1, 20, $deniedUser);
                },
                "$name listPending denied",
                403,
                'forbidden'
            );
            hmcc_review_test_expect_error(
                static function () use ($deniedUser, $res): void {
                    \Hmcc\Actions\ActionService::listForAsset($res['A'], $deniedUser);
                },
                "$name listForAsset denied",
                403,
                'forbidden'
            );
            hmcc_review_test_expect_error(
                static function () use ($deniedUser, $sApprove): void {
                    \Hmcc\Actions\ActionService::decide($sApprove, 'approved', $deniedUser);
                },
                "$name decide denied",
                403,
                'forbidden'
            );
        }
        setup_user(get_user($actionUser));
        hmcc_review_test_expect_error(
            static function () use ($viewerUser, $sApprove): void {
                \Hmcc\Actions\ActionService::decide($sApprove, 'approved', $viewerUser);
            },
            'spoofed actor id',
            403,
            'forbidden'
        );
        test_assert(
            hmcc_actions_test_audit_count() === $auditStart
                && hmcc_actions_test_suggestion($sApprove)['status'] === 'pending'
                && hmcc_actions_test_nodes($res['A'], $actionField) === array(),
            'denied calls must not write audit rows, statuses or runtime nodes'
        );

        // --- invalid decision / unknown suggestion -------------------------
        hmcc_review_test_expect_error(
            static function () use ($sApprove, $actionUser): void {
                \Hmcc\Actions\ActionService::decide($sApprove, 'maybe', $actionUser);
            },
            'invalid decision',
            400,
            'invalid_decision'
        );
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionService::decide(999999999, 'approved', $actionUser);
            },
            'unknown suggestion',
            404,
            'not_found'
        );
        hmcc_review_test_expect_error(
            static function () use ($sBadLabel, $actionUser): void {
                \Hmcc\Actions\ActionService::decide($sBadLabel, 'approved', $actionUser);
            },
            'arbitrary suggestion label rejected',
            400,
            'unknown_action_label'
        );
        test_assert(
            hmcc_actions_test_suggestion($sBadLabel)['status'] === 'pending'
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM node WHERE resource_type_field = ? AND name = 'dancing'",
                    array('i', $actionField),
                    0
                ) === 0,
            'unknown labels must never create nodes or change suggestion status'
        );

        // --- approve pending: node_ref self-heal + core node + search ------
        test_assert(
            hmcc_actions_test_label_node_ref('smiling') === null,
            'smiling node_ref starts unset to exercise self-heal'
        );
        $approveResult = \Hmcc\Actions\ActionService::decide($sApprove, 'approved', $actionUser);
        $smilingNode = (int) ($approveResult['node_ref'] ?? 0);
        $approvedRow = hmcc_actions_test_suggestion($sApprove);
        test_assert(
            $approveResult['status'] === 'approved'
                && $approveResult['previous_status'] === 'pending'
                && (int) $approveResult['suggestion_id'] === $sApprove
                && $smilingNode > 0,
            'approve should return approved status and node_ref, got ' . var_export($approveResult, true)
        );
        test_assert(
            $approvedRow['status'] === 'approved'
                && (int) $approvedRow['reviewed_by'] === $actionUser
                && $approvedRow['reviewed_at'] !== null
                && (int) $approvedRow['node_owned'] === 1
                && ($approveResult['node_owned'] ?? null) === 1,
            'approved suggestion should persist status/reviewer/timestamp and own a newly added node, got ' . var_export($approvedRow, true)
        );
        test_assert(
            hmcc_actions_test_label_node_ref('smiling') === $smilingNode
                && hmcc_actions_test_node_in_field($smilingNode, $actionField),
            'hmcc_action_label.node_ref should self-heal to a node in the configured field'
        );
        test_assert(
            in_array($smilingNode, hmcc_actions_test_nodes($res['A'], $actionField), true),
            'approved suggestion should add its taxonomy node to the resource via core helpers'
        );
        test_assert(
            in_array($res['A'], hmcc_actions_test_search_refs($titles['A'], 'smiling'), true),
            'approved action tag should be searchable via the action field facet'
        );
        $assetA = \Hmcc\Actions\ActionService::listForAsset($res['A'], $actionUser);
        test_assert(
            in_array('smiling', $assetA['actions'] ?? array(), true)
                && count($assetA['suggestions'] ?? array()) === 1,
            'approved action should appear in current action tags and asset suggestions, got '
                . var_export($assetA, true)
        );
        $auditApprove = hmcc_actions_test_latest_audit();
        test_assert(
            is_array($auditApprove)
                && (int) $auditApprove['actor_user_id'] === $actionUser
                && (int) $auditApprove['object_id'] === $sApprove
                && ($auditApprove['details']['before']['status'] ?? null) === 'pending'
                && ($auditApprove['details']['after']['status'] ?? null) === 'approved'
                && ($auditApprove['details']['node_added'] ?? false) === true
                && ($auditApprove['details']['node_owned_before'] ?? null) === 0
                && ($auditApprove['details']['node_owned_after'] ?? null) === 1
                && (int) ($auditApprove['details']['node_ref'] ?? 0) === $smilingNode,
            'approve audit should record before/after status and node change, got '
                . var_export($auditApprove, true)
        );
        // Unrelated pending suggestion untouched.
        test_assert(
            hmcc_actions_test_suggestion($sReject)['status'] === 'pending'
                && hmcc_actions_test_suggestion($sBadLabel)['status'] === 'pending',
            'approving one suggestion must not change other suggestion rows'
        );

        // --- reject pending: no node added, not searchable -----------------
        $rejectResult = \Hmcc\Actions\ActionService::decide($sReject, 'rejected', $actionUser);
        $rejectedRow = hmcc_actions_test_suggestion($sReject);
        test_assert(
            $rejectResult['status'] === 'rejected'
                && $rejectedRow['status'] === 'rejected'
                && (int) $rejectedRow['reviewed_by'] === $actionUser
                && $rejectedRow['reviewed_at'] !== null,
            'reject pending should set rejected/reviewer/time, got ' . var_export($rejectedRow, true)
        );
        test_assert(
            hmcc_actions_test_nodes($res['B'], $actionField) === array()
                && hmcc_actions_test_search_refs($titles['B'], 'praying') === array()
                && hmcc_actions_test_label_node_ref('praying') === null,
            'reject pending must not add a resource node, create a taxonomy node or become searchable'
        );

        // --- reject approved sole: remove node -----------------------------
        $soleReject = \Hmcc\Actions\ActionService::decide($sApprove, 'rejected', $actionUser);
        test_assert(
            $soleReject['status'] === 'rejected'
                && ($soleReject['node_removed'] ?? false) === true
                && (int) hmcc_actions_test_suggestion($sApprove)['node_owned'] === 0
                && !in_array($smilingNode, hmcc_actions_test_nodes($res['A'], $actionField), true)
                && hmcc_actions_test_search_refs($titles['A'], 'smiling') === array(),
            'rejecting the only approved suggestion should remove the owned node and search result, got '
                . var_export($soleReject, true)
        );

        // --- re-decide lifecycle on resource C -----------------------------
        $sLife = hmcc_actions_test_insert_suggestion($res['C'], 'worship', 0.76, 'pending', 'life-model', 'v1');
        $auditBeforeLife = hmcc_actions_test_audit_count('actions.decide');
        $lifeApprove = \Hmcc\Actions\ActionService::decide($sLife, 'approved', $actionUser);
        $worshipNode = (int) $lifeApprove['node_ref'];
        test_assert(
            $worshipNode > 0
                && (int) hmcc_actions_test_suggestion($sLife)['node_owned'] === 1
                && in_array($worshipNode, hmcc_actions_test_nodes($res['C'], $actionField), true)
                && in_array($res['C'], hmcc_actions_test_search_refs($titles['C'], 'worship'), true),
            'first approve in lifecycle should own/add node and search result'
        );
        $lifeReject = \Hmcc\Actions\ActionService::decide($sLife, 'rejected', $actionUser);
        test_assert(
            $lifeReject['status'] === 'rejected'
                && ($lifeReject['node_removed'] ?? false) === true
                && (int) hmcc_actions_test_suggestion($sLife)['node_owned'] === 0
                && !in_array($worshipNode, hmcc_actions_test_nodes($res['C'], $actionField), true)
                && hmcc_actions_test_search_refs($titles['C'], 'worship') === array(),
            'reject after approve should remove owned node and search result'
        );
        $lifePending = \Hmcc\Actions\ActionService::decide($sLife, 'pending', $actionUser);
        $lifePendingRow = hmcc_actions_test_suggestion($sLife);
        test_assert(
            $lifePending['status'] === 'pending'
                && $lifePendingRow['reviewed_by'] === null
                && $lifePendingRow['reviewed_at'] === null
                && (int) $lifePendingRow['node_owned'] === 0
                && hmcc_actions_test_nodes($res['C'], $actionField) === array(),
            'reset to pending should clear reviewer/time/ownership and keep no node, got ' . var_export($lifePendingRow, true)
        );
        $lifeApprove2 = \Hmcc\Actions\ActionService::decide($sLife, 'approved', $actionUser);
        test_assert(
            $lifeApprove2['status'] === 'approved'
                && (int) hmcc_actions_test_suggestion($sLife)['node_owned'] === 1
                && in_array($worshipNode, hmcc_actions_test_nodes($res['C'], $actionField), true),
            're-approve after pending should re-own/restore node'
        );
        $lifePending2 = \Hmcc\Actions\ActionService::decide($sLife, 'pending', $actionUser);
        $lifePending2Row = hmcc_actions_test_suggestion($sLife);
        test_assert(
            $lifePending2['status'] === 'pending'
                && ($lifePending2['node_removed'] ?? false) === true
                && $lifePending2Row['reviewed_by'] === null
                && $lifePending2Row['reviewed_at'] === null
                && (int) $lifePending2Row['node_owned'] === 0
                && hmcc_actions_test_nodes($res['C'], $actionField) === array()
                && hmcc_actions_test_search_refs($titles['C'], 'worship') === array(),
            'approved -> pending should remove owned node and clear reviewer/time/ownership'
        );
        test_assert(
            hmcc_actions_test_audit_count('actions.decide') === $auditBeforeLife + 5,
            'each decision should append one audit row'
        );

        // --- two approvals same resource+label: reject keeps node until last
        $sD1 = hmcc_actions_test_insert_suggestion($res['D'], 'talking', 0.81, 'pending', 'd-model-1', 'v1');
        $sD2 = hmcc_actions_test_insert_suggestion($res['D'], 'talking', 0.79, 'pending', 'd-model-2', 'v1');
        $dApprove1 = \Hmcc\Actions\ActionService::decide($sD1, 'approved', $actionUser);
        $dApprove2 = \Hmcc\Actions\ActionService::decide($sD2, 'approved', $actionUser);
        $talkingNode = (int) $dApprove1['node_ref'];
        test_assert(
            $talkingNode > 0
                && (int) $dApprove2['node_ref'] === $talkingNode
                && (int) hmcc_actions_test_suggestion($sD1)['node_owned'] === 1
                && (int) hmcc_actions_test_suggestion($sD2)['node_owned'] === 0
                && in_array($talkingNode, hmcc_actions_test_nodes($res['D'], $actionField), true),
            'first approval should own the node and second approval should not claim ownership'
        );
        $dReject1 = \Hmcc\Actions\ActionService::decide($sD1, 'rejected', $actionUser);
        test_assert(
            $dReject1['status'] === 'rejected'
                && ($dReject1['node_removed'] ?? true) === false
                && ($dReject1['node_kept'] ?? false) === true
                && (int) ($dReject1['ownership_transferred_to'] ?? 0) === $sD2
                && (int) hmcc_actions_test_suggestion($sD1)['node_owned'] === 0
                && (int) hmcc_actions_test_suggestion($sD2)['node_owned'] === 1
                && in_array($talkingNode, hmcc_actions_test_nodes($res['D'], $actionField), true)
                && in_array($res['D'], hmcc_actions_test_search_refs($titles['D'], 'talking'), true)
                && hmcc_actions_test_suggestion($sD2)['status'] === 'approved',
            'rejecting the owning approval while another remains must keep node and transfer ownership, got '
                . var_export($dReject1, true)
        );
        $dReject2 = \Hmcc\Actions\ActionService::decide($sD2, 'rejected', $actionUser);
        test_assert(
            ($dReject2['node_removed'] ?? false) === true
                && (int) hmcc_actions_test_suggestion($sD2)['node_owned'] === 0
                && !in_array($talkingNode, hmcc_actions_test_nodes($res['D'], $actionField), true)
                && hmcc_actions_test_search_refs($titles['D'], 'talking') === array(),
            'rejecting the last remaining owning approval should remove node and search result'
        );

        // --- manual tag independence ---------------------------------------
        setup_user(get_user(1));
        $manualAsset = \Hmcc\Library::updateMeta($res['M'], array('actions' => array('smiling')));
        test_assert(
            in_array('smiling', $manualAsset['actions'] ?? array(), true)
                && in_array($res['M'], hmcc_actions_test_search_refs($titles['M'], 'smiling'), true),
            'manual action tag should persist and be searchable before suggestion rejection'
        );
        setup_user(get_user($actionUser));
        hmcc_actions_test_clear_caches();
        $sManual = hmcc_actions_test_insert_suggestion($res['M'], 'smiling', 0.88, 'pending', 'manual-model', 'v1');
        $manualReject = \Hmcc\Actions\ActionService::decide($sManual, 'rejected', $actionUser);
        $manualAfter = \Hmcc\Actions\ActionService::listForAsset($res['M'], $actionUser);
        test_assert(
            $manualReject['status'] === 'rejected'
                && ($manualReject['node_removed'] ?? true) === false
                && in_array($smilingNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && in_array($res['M'], hmcc_actions_test_search_refs($titles['M'], 'smiling'), true)
                && in_array('smiling', $manualAfter['actions'] ?? array(), true),
            'rejecting a pending suggestion must not remove a manually added action tag'
        );

        // --- manual tag survives approve then reject/reset lifecycle --------
        $sManualApprove = hmcc_actions_test_insert_suggestion($res['M'], 'smiling', 0.91, 'pending', 'manual-approve', 'v1');
        $manualApprove = \Hmcc\Actions\ActionService::decide($sManualApprove, 'approved', $actionUser);
        $manualApproveRow = hmcc_actions_test_suggestion($sManualApprove);
        test_assert(
            $manualApprove['status'] === 'approved'
                && ($manualApprove['node_added'] ?? true) === false
                && (int) ($manualApprove['node_owned'] ?? -1) === 0
                && (int) $manualApproveRow['node_owned'] === 0
                && in_array($smilingNode, hmcc_actions_test_nodes($res['M'], $actionField), true),
            'approving a suggestion when the manual node already exists must not claim ownership, got '
                . var_export($manualApprove, true)
        );
        $manualApproveAudit = hmcc_actions_test_latest_audit();
        test_assert(
            is_array($manualApproveAudit)
                && ($manualApproveAudit['details']['node_added'] ?? null) === false
                && ($manualApproveAudit['details']['node_owned_after'] ?? null) === 0
                && ($manualApproveAudit['details']['before']['node_present'] ?? null) === true,
            'audit for approval over existing manual node should record no node_added and no ownership, got '
                . var_export($manualApproveAudit, true)
        );
        $manualRejectApproved = \Hmcc\Actions\ActionService::decide($sManualApprove, 'rejected', $actionUser);
        test_assert(
            $manualRejectApproved['status'] === 'rejected'
                && ($manualRejectApproved['node_removed'] ?? true) === false
                && ($manualRejectApproved['node_kept'] ?? false) === true
                && (int) ($manualRejectApproved['node_owned'] ?? -1) === 0
                && (int) hmcc_actions_test_suggestion($sManualApprove)['node_owned'] === 0
                && in_array($smilingNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && in_array($res['M'], hmcc_actions_test_search_refs($titles['M'], 'smiling'), true),
            'rejecting a suggestion approved over a manual tag must preserve the manual node and search, got '
                . var_export($manualRejectApproved, true)
        );
        $manualRejectApprovedAudit = hmcc_actions_test_latest_audit();
        test_assert(
            is_array($manualRejectApprovedAudit)
                && ($manualRejectApprovedAudit['details']['node_removed'] ?? null) === false
                && ($manualRejectApprovedAudit['details']['node_kept'] ?? null) === true
                && ($manualRejectApprovedAudit['details']['node_owned_before'] ?? null) === 0
                && ($manualRejectApprovedAudit['details']['node_owned_after'] ?? null) === 0,
            'audit for rejecting non-owned approval should record node kept and unchanged ownership, got '
                . var_export($manualRejectApprovedAudit, true)
        );

        $sManualReset = hmcc_actions_test_insert_suggestion($res['M'], 'smiling', 0.89, 'pending', 'manual-reset', 'v1');
        $manualResetApprove = \Hmcc\Actions\ActionService::decide($sManualReset, 'approved', $actionUser);
        test_assert(
            $manualResetApprove['status'] === 'approved'
                && (int) ($manualResetApprove['node_owned'] ?? -1) === 0
                && ($manualResetApprove['node_added'] ?? true) === false,
            'second manual-over-existing approval should also remain unowned'
        );
        $manualReset = \Hmcc\Actions\ActionService::decide($sManualReset, 'pending', $actionUser);
        $manualResetRow = hmcc_actions_test_suggestion($sManualReset);
        test_assert(
            $manualReset['status'] === 'pending'
                && ($manualReset['node_removed'] ?? true) === false
                && ($manualReset['node_kept'] ?? false) === true
                && (int) $manualResetRow['node_owned'] === 0
                && $manualResetRow['reviewed_by'] === null
                && $manualResetRow['reviewed_at'] === null
                && in_array($smilingNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && in_array($res['M'], hmcc_actions_test_search_refs($titles['M'], 'smiling'), true),
            'resetting an approval to pending over a manual tag must preserve the manual node and search, got '
                . var_export($manualReset, true)
        );

        $sManualTwo1 = hmcc_actions_test_insert_suggestion($res['M'], 'smiling', 0.85, 'pending', 'manual-two-1', 'v1');
        $sManualTwo2 = hmcc_actions_test_insert_suggestion($res['M'], 'smiling', 0.83, 'pending', 'manual-two-2', 'v1');
        $manualTwoApprove1 = \Hmcc\Actions\ActionService::decide($sManualTwo1, 'approved', $actionUser);
        $manualTwoApprove2 = \Hmcc\Actions\ActionService::decide($sManualTwo2, 'approved', $actionUser);
        test_assert(
            (int) ($manualTwoApprove1['node_owned'] ?? -1) === 0
                && (int) ($manualTwoApprove2['node_owned'] ?? -1) === 0
                && (int) hmcc_actions_test_suggestion($sManualTwo1)['node_owned'] === 0
                && (int) hmcc_actions_test_suggestion($sManualTwo2)['node_owned'] === 0,
            'multiple approvals over a manual tag must all remain unowned'
        );
        $manualTwoReject1 = \Hmcc\Actions\ActionService::decide($sManualTwo1, 'rejected', $actionUser);
        test_assert(
            $manualTwoReject1['status'] === 'rejected'
                && ($manualTwoReject1['node_removed'] ?? true) === false
                && ($manualTwoReject1['node_kept'] ?? false) === true
                && (int) ($manualTwoReject1['ownership_transferred_to'] ?? 0) === 0
                && in_array($smilingNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && in_array($res['M'], hmcc_actions_test_search_refs($titles['M'], 'smiling'), true),
            'rejecting first of two approvals over a manual tag must keep node without transferring ownership, got '
                . var_export($manualTwoReject1, true)
        );
        $manualTwoReject2 = \Hmcc\Actions\ActionService::decide($sManualTwo2, 'rejected', $actionUser);
        $manualAfterBoth = \Hmcc\Actions\ActionService::listForAsset($res['M'], $actionUser);
        test_assert(
            $manualTwoReject2['status'] === 'rejected'
                && ($manualTwoReject2['node_removed'] ?? true) === false
                && ($manualTwoReject2['node_kept'] ?? false) === true
                && (int) ($manualTwoReject2['node_owned'] ?? -1) === 0
                && in_array($smilingNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && in_array($res['M'], hmcc_actions_test_search_refs($titles['M'], 'smiling'), true)
                && in_array('smiling', $manualAfterBoth['actions'] ?? array(), true),
            'rejecting both approvals over a manual tag must leave the manual node/search intact, got '
                . var_export($manualTwoReject2, true)
        );

        // --- manual remove/re-add clears suggestion ownership --------------
        $sManualSync = hmcc_actions_test_insert_suggestion($res['M'], 'praying', 0.86, 'pending', 'manual-sync', 'v1');
        setup_user(get_user($actionUser));
        $manualSyncApprove = \Hmcc\Actions\ActionService::decide($sManualSync, 'approved', $actionUser);
        $manualSyncNode = (int) ($manualSyncApprove['node_ref'] ?? 0);
        test_assert(
            $manualSyncApprove['status'] === 'approved'
                && $manualSyncNode > 0
                && (int) ($manualSyncApprove['node_owned'] ?? -1) === 1
                && (int) hmcc_actions_test_suggestion($sManualSync)['node_owned'] === 1,
            'approval creating the action node should own it before manual edit, got '
                . var_export($manualSyncApprove, true)
        );
        setup_user(get_user(1));
        $unchangedAuditBefore = hmcc_actions_test_audit_count('item.manual_metadata');
        $unchangedAsset = \Hmcc\Library::updateMeta($res['M'], array('actions' => array('smiling', 'praying')));
        test_assert(
            in_array('praying', $unchangedAsset['actions'] ?? array(), true)
                && (int) hmcc_actions_test_suggestion($sManualSync)['node_owned'] === 1
                && hmcc_actions_test_audit_count('item.manual_metadata') === $unchangedAuditBefore,
            'unchanged manual action list must not clear ownership or append audit'
        );
        $manualRemove = \Hmcc\Library::updateMeta($res['M'], array('actions' => array('smiling')));
        $removeAudit = ps_query(
            "SELECT * FROM hmcc_audit
              WHERE action = 'item.manual_metadata' AND object_type = 'resource' AND object_id = ?
              ORDER BY id DESC LIMIT 1",
            array('i', $res['M'])
        );
        $removeDetails = count($removeAudit) === 1
            ? json_decode((string) $removeAudit[0]['details_json'], true)
            : null;
        test_assert(
            !in_array('praying', $manualRemove['actions'] ?? array(), true)
                && !in_array($manualSyncNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && (int) hmcc_actions_test_suggestion($sManualSync)['node_owned'] === 0
                && is_array($removeDetails)
                && ($removeDetails['actions']['source'] ?? '') === 'manual'
                && in_array('praying', $removeDetails['actions']['ownership_cleared_labels'] ?? array(), true)
                && in_array('praying', $removeDetails['actions']['before'] ?? array(), true)
                && !in_array('praying', $removeDetails['actions']['after'] ?? array(), true),
            'manual action removal should clear suggestion ownership and audit as manual, got '
                . var_export(array($manualRemove, $removeAudit, hmcc_actions_test_suggestion($sManualSync)), true)
        );
        $manualReAdd = \Hmcc\Library::updateMeta($res['M'], array('actions' => array('smiling', 'praying')));
        test_assert(
            in_array('praying', $manualReAdd['actions'] ?? array(), true)
                && in_array($manualSyncNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && (int) hmcc_actions_test_suggestion($sManualSync)['node_owned'] === 0,
            'manual action re-add should restore the node without claiming ownership, got '
                . var_export($manualReAdd, true)
        );
        setup_user(get_user($actionUser));
        hmcc_actions_test_clear_caches();
        $manualSyncReject = \Hmcc\Actions\ActionService::decide($sManualSync, 'rejected', $actionUser);
        test_assert(
            $manualSyncReject['status'] === 'rejected'
                && ($manualSyncReject['node_removed'] ?? true) === false
                && ($manualSyncReject['node_kept'] ?? false) === true
                && (int) hmcc_actions_test_suggestion($sManualSync)['node_owned'] === 0
                && in_array($manualSyncNode, hmcc_actions_test_nodes($res['M'], $actionField), true)
                && in_array($res['M'], hmcc_actions_test_search_refs($titles['M'], 'praying'), true),
            'rejecting an approval after manual remove/re-add must preserve the manual node and search, got '
                . var_export($manualSyncReject, true)
        );

        // --- pending list fixtures -----------------------------------------
        $sL1s = hmcc_actions_test_insert_suggestion($res['L1'], 'smiling', 0.95, 'pending', 'list-model', 'v1', null, 'lots of smiles', 'run-l1s', null, null, '2026-12-19 11:00:01');
        $sL1p = hmcc_actions_test_insert_suggestion($res['L1'], 'praying', 0.40, 'pending', 'list-model', 'v1', null, 'hands folded', 'run-l1p', null, null, '2026-12-19 11:00:02');
        $sL1app = hmcc_actions_test_insert_suggestion($res['L1'], 'worship', 0.90, 'approved', 'list-model', 'v1', null, 'approved evidence', 'run-l1w', 1, '2026-12-19 11:05:00', '2026-12-19 11:00:03');
        $sL1rej = hmcc_actions_test_insert_suggestion($res['L1'], 'communion', 0.61, 'rejected', 'list-model', 'v1', null, 'rejected evidence', 'run-l1c', 1, '2026-12-19 11:06:00', '2026-12-19 11:00:04');
        $sL2 = hmcc_actions_test_insert_suggestion($res['L2'], 'smiling', 0.70, 'pending', 'list-model', 'v1', null, 'gentle smile', 'run-l2', null, null, '2026-12-19 11:00:05');
        $sLV = hmcc_actions_test_insert_suggestion($res['LV'], 'talking', 0.85, 'pending', 'list-video-model', 'v2', 2.5, 'speaking at frame', 'run-lv', null, null, '2026-12-19 11:00:06');
        $sL3 = hmcc_actions_test_insert_suggestion($res['L3'], 'laughing', 0.99, 'pending', 'list-model', 'v1', null, 'laughing joyfully', 'run-l3', null, null, '2026-12-19 11:00:07');
        $sLH = hmcc_actions_test_insert_suggestion($res['LH'], 'smiling', 0.99, 'pending', 'list-model', 'v1', null, 'hidden secret note', 'run-lh', null, null, '2026-12-19 11:00:08');
        $sLR = hmcc_actions_test_insert_suggestion($res['LR'], 'smiling', 0.98, 'pending', 'list-model', 'v1', null, 'restricted secret note', 'run-lr', null, null, '2026-12-19 11:00:09');
        $sLA = hmcc_actions_test_insert_suggestion($res['LA'], 'smiling', 0.97, 'pending', 'list-model', 'v1', null, 'archived secret note', 'run-la', null, null, '2026-12-19 11:00:10');

        // Manual tag on L1 so listForAsset exposes current action tags.
        setup_user(get_user(1));
        \Hmcc\Library::updateMeta($res['L1'], array('actions' => array('smiling')));
        setup_user(get_user($actionUser));
        hmcc_actions_test_clear_caches();

        // --- listPending: filters, order, pagination, privacy --------------
        $pendingEvent1 = \Hmcc\Actions\ActionService::listPending(
            array('event_id' => $event1),
            1,
            20,
            $actionUser
        );
        $pendingIds = array_map('intval', array_column($pendingEvent1['items'] ?? array(), 'id'));
        test_assert(
            (int) ($pendingEvent1['total'] ?? -1) === 4
                && $pendingIds === array($sL1s, $sLV, $sL2, $sL1p),
            'event filter should return readable pending suggestions in confidence order (excluding hidden/restricted/archived/non-pending), got '
                . var_export($pendingEvent1, true)
        );
        $itemBySuggestion = array();
        foreach ($pendingEvent1['items'] ?? array() as $item) {
            $itemBySuggestion[(int) $item['id']] = $item;
        }
        $lvItem = $itemBySuggestion[$sLV] ?? array();
        foreach (array(
            'id', 'suggestion_id', 'resource_id', 'label', 'confidence', 'provider', 'model',
            'prompt_version', 'frame_time_seconds', 'evidence_note', 'analysis_run', 'status',
            'created_at', 'title', 'media_type', 'preview_url', 'thumb_url', 'native_url',
            'event_id', 'event_name',
        ) as $key) {
            test_assert(array_key_exists($key, $lvItem), "pending item should include '$key'");
        }
        test_assert(
            (int) $lvItem['suggestion_id'] === $sLV
                && (int) $lvItem['resource_id'] === $res['LV']
                && $lvItem['label'] === 'talking'
                && abs((float) $lvItem['confidence'] - 0.85) < 0.0001
                && abs((float) $lvItem['frame_time_seconds'] - 2.5) < 0.001
                && $lvItem['evidence_note'] === 'speaking at frame'
                && $lvItem['model'] === 'list-video-model'
                && $lvItem['prompt_version'] === 'v2'
                && $lvItem['analysis_run'] === 'run-lv'
                && $lvItem['status'] === 'pending'
                && $lvItem['media_type'] === 'video'
                && $lvItem['title'] === $titles['LV']
                && is_string($lvItem['preview_url']) && $lvItem['preview_url'] !== ''
                && is_string($lvItem['thumb_url']) && $lvItem['thumb_url'] !== ''
                && (int) $lvItem['event_id'] === $event1
                && str_contains((string) $lvItem['event_name'], 'One ' . $token),
            'video pending item should expose evidence, frame time, metadata, media and event info, got '
                . var_export($lvItem, true)
        );
        $allPendingEvent1 = \Hmcc\Actions\ActionService::listPending(array('event_id' => $event1), 1, 100, $actionUser);
        $pendingResourceIds = array_unique(array_map('intval', array_column($allPendingEvent1['items'] ?? array(), 'resource_id')));
        test_assert(
            !in_array($res['LH'], $pendingResourceIds, true)
                && !in_array($res['LR'], $pendingResourceIds, true)
                && !in_array($res['LA'], $pendingResourceIds, true)
                && !str_contains(json_encode($allPendingEvent1), 'secret note')
                && !str_contains(json_encode($allPendingEvent1), 'secret'),
            'listPending must exclude hidden, restricted and archived resources without leaking titles/evidence'
        );

        // Pagination and deterministic order.
        $page1 = \Hmcc\Actions\ActionService::listPending(array('event_id' => $event1), 1, 2, $actionUser);
        $page2 = \Hmcc\Actions\ActionService::listPending(array('event_id' => $event1), 2, 2, $actionUser);
        $page3 = \Hmcc\Actions\ActionService::listPending(array('event_id' => $event1), 3, 2, $actionUser);
        test_assert(
            (int) $page1['total'] === 4 && count($page1['items']) === 2
                && (int) $page2['total'] === 4 && count($page2['items']) === 2
                && (int) $page3['total'] === 4 && count($page3['items']) === 0
                && array_column($page1['items'], 'id') === array_slice($pendingIds, 0, 2)
                && array_column($page2['items'], 'id') === array_slice($pendingIds, 2, 2),
            'pagination should slice deterministic confidence order and report total'
        );
        $capped = \Hmcc\Actions\ActionService::listPending(array('event_id' => $event1), 1, 500, $actionUser);
        test_assert(
            (int) ($capped['per_page'] ?? 0) === 100,
            'perPage should cap at 100, got ' . var_export($capped['per_page'] ?? null, true)
        );
        $repeat = \Hmcc\Actions\ActionService::listPending(array('event_id' => $event1), 1, 20, $actionUser);
        test_assert(
            array_column($repeat['items'], 'id') === $pendingIds,
            'listPending order should be deterministic across calls'
        );

        // Filter combinations.
        $labelFiltered = \Hmcc\Actions\ActionService::listPending(
            array('event_id' => $event1, 'label' => 'smiling'),
            1,
            20,
            $actionUser
        );
        test_assert(
            (int) $labelFiltered['total'] === 2
                && array_column($labelFiltered['items'], 'id') === array($sL1s, $sL2),
            'label filter should return matching readable pending suggestions in confidence order'
        );
        $minFiltered = \Hmcc\Actions\ActionService::listPending(
            array('event_id' => $event1, 'min_confidence' => 0.8),
            1,
            20,
            $actionUser
        );
        test_assert(
            (int) $minFiltered['total'] === 2
                && array_column($minFiltered['items'], 'id') === array($sL1s, $sLV),
            'min_confidence should filter inclusive at threshold'
        );
        $aliasFiltered = \Hmcc\Actions\ActionService::listPending(
            array('event_id' => $event1, 'confidence_min' => '0.8'),
            1,
            20,
            $actionUser
        );
        test_assert(
            array_column($aliasFiltered['items'], 'id') === array($sL1s, $sLV),
            'confidence_min should alias min_confidence'
        );
        $maxFiltered = \Hmcc\Actions\ActionService::listPending(
            array('event_id' => $event1, 'max_confidence' => 0.80),
            1,
            20,
            $actionUser
        );
        test_assert(
            (int) $maxFiltered['total'] === 2
                && array_column($maxFiltered['items'], 'id') === array($sL2, $sL1p),
            'max_confidence should filter at upper threshold'
        );
        $windowFiltered = \Hmcc\Actions\ActionService::listPending(
            array('event_id' => $event1, 'min_confidence' => 0.5, 'max_confidence' => 0.8),
            1,
            20,
            $actionUser
        );
        test_assert(
            (int) $windowFiltered['total'] === 1
                && array_column($windowFiltered['items'], 'id') === array($sL2),
            'min+max confidence window should intersect'
        );
        $collectionFiltered = \Hmcc\Actions\ActionService::listPending(
            array('collection_id' => $listCollection),
            1,
            20,
            $actionUser
        );
        $collectionIds = array_map('intval', array_column($collectionFiltered['items'] ?? array(), 'id'));
        sort($collectionIds);
        $expectedCollectionIds = array($sL1s, $sL1p, $sL3);
        sort($expectedCollectionIds);
        test_assert(
            (int) $collectionFiltered['total'] === 3 && $collectionIds === $expectedCollectionIds,
            'collection filter should include pending suggestions for readable linked resources'
        );
        $resourceFiltered = \Hmcc\Actions\ActionService::listPending(
            array('resource_id' => $res['L1']),
            1,
            20,
            $actionUser
        );
        test_assert(
            (int) $resourceFiltered['total'] === 2
                && array_column($resourceFiltered['items'], 'id') === array($sL1s, $sL1p),
            'resource filter should return both pending labels on L1'
        );
        $emptyHidden = \Hmcc\Actions\ActionService::listPending(
            array('resource_id' => $res['LH']),
            1,
            20,
            $actionUser
        );
        test_assert(
            ($emptyHidden['items'] ?? null) === array()
                && (int) ($emptyHidden['total'] ?? -1) === 0,
            'filtering by a hidden resource should return an empty readable result shape'
        );

        // Invalid filters / pagination validation.
        foreach (array(
            array('label filter invalid', array('label' => 'dancing'), 1, 20, 'invalid_label'),
            array('min_confidence high', array('min_confidence' => 1.5), 1, 20, 'invalid_confidence'),
            array('min_confidence negative', array('min_confidence' => -0.1), 1, 20, 'invalid_confidence'),
            array('min_confidence non-numeric', array('min_confidence' => 'abc'), 1, 20, 'invalid_confidence'),
            array('max_confidence high', array('max_confidence' => 2), 1, 20, 'invalid_confidence'),
            array('confidence window inverted', array('min_confidence' => 0.8, 'max_confidence' => 0.2), 1, 20, 'invalid_confidence'),
            array('invalid event_id', array('event_id' => 0), 1, 20, 'invalid_event_id'),
            array('invalid collection_id', array('collection_id' => -2), 1, 20, 'invalid_collection_id'),
            array('invalid resource_id', array('resource_id' => 'abc'), 1, 20, 'invalid_resource_id'),
            array('invalid page', array('event_id' => $event1), 0, 20, 'invalid_page'),
            array('invalid per page', array('event_id' => $event1), 1, 0, 'invalid_per_page'),
        ) as $case) {
            hmcc_review_test_expect_error(
                static function () use ($case, $actionUser): void {
                    \Hmcc\Actions\ActionService::listPending($case[1], $case[2], $case[3], $actionUser);
                },
                $case[0],
                400,
                $case[4]
            );
        }

        // Admin implicit permission allowed as well.
        setup_user(get_user(1));
        hmcc_actions_test_clear_caches();
        $adminPending = \Hmcc\Actions\ActionService::listPending(array('resource_id' => $res['L1']), 1, 20, 1);
        test_assert(
            (int) ($adminPending['total'] ?? -1) === 2,
            'admin should be allowed to list pending action suggestions'
        );
        setup_user(get_user($actionUser));
        hmcc_actions_test_clear_caches();

        // --- listForAsset --------------------------------------------------
        $assetL1 = \Hmcc\Actions\ActionService::listForAsset($res['L1'], $actionUser);
        $l1SuggestionIds = array_map('intval', array_column($assetL1['suggestions'] ?? array(), 'id'));
        sort($l1SuggestionIds);
        $expectedL1 = array($sL1s, $sL1p, $sL1app, $sL1rej);
        sort($expectedL1);
        test_assert(
            (int) ($assetL1['resource_id'] ?? 0) === $res['L1']
                && $l1SuggestionIds === $expectedL1
                && in_array('smiling', $assetL1['actions'] ?? array(), true)
                && ($assetL1['resource']['title'] ?? null) === $titles['L1']
                && (int) ($assetL1['resource']['event_id'] ?? 0) === $event1,
            'listForAsset should return all statuses, resource summary and current action tags, got '
                . var_export($assetL1, true)
        );
        $statusesById = array();
        foreach ($assetL1['suggestions'] ?? array() as $suggestion) {
            $statusesById[(int) $suggestion['id']] = array(
                'status' => $suggestion['status'] ?? null,
                'model' => $suggestion['model'] ?? null,
                'prompt' => $suggestion['prompt_version'] ?? null,
                'evidence' => $suggestion['evidence_note'] ?? null,
                'reviewed_by' => $suggestion['reviewed_by'] ?? null,
            );
        }
        test_assert(
            ($statusesById[$sL1s]['status'] ?? null) === 'pending'
                && ($statusesById[$sL1app]['status'] ?? null) === 'approved'
                && ($statusesById[$sL1rej]['status'] ?? null) === 'rejected'
                && ($statusesById[$sL1s]['model'] ?? null) === 'list-model'
                && ($statusesById[$sL1s]['prompt'] ?? null) === 'v1'
                && ($statusesById[$sL1s]['evidence'] ?? null) === 'lots of smiles'
                && (int) ($statusesById[$sL1app]['reviewed_by'] ?? 0) === 1
                && (int) ($statusesById[$sL1rej]['reviewed_by'] ?? 0) === 1,
            'listForAsset suggestions should expose statuses and joined evidence/model/prompt/reviewer'
        );
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionService::listForAsset(999999999, $actionUser);
            },
            'listForAsset unknown resource',
            404,
            'not_found'
        );
        foreach (array('LH' => $res['LH'], 'LR' => $res['LR'], 'LA' => $res['LA']) as $key => $resourceId) {
            hmcc_review_test_expect_error(
                static function () use ($resourceId, $actionUser): void {
                    \Hmcc\Actions\ActionService::listForAsset($resourceId, $actionUser);
                },
                "listForAsset unreadable $key",
                403,
                'forbidden'
            );
        }

        // --- config validation: no node/status/audit writes ----------------
        $auditBeforeConfig = hmcc_actions_test_audit_count();
        $nodesBeforeConfig = hmcc_actions_test_nodes($res['L1'], $actionField);
        $statusBeforeConfig = hmcc_actions_test_suggestion($sL1s)['status'];
        hmcc_review_test_set_config(array('hmcc_action_field' => 0));
        hmcc_review_test_expect_error(
            static function () use ($actionUser): void {
                \Hmcc\Actions\ActionService::listPending(array(), 1, 20, $actionUser);
            },
            'unconfigured action field listPending',
            400,
            'action_field_unavailable'
        );
        hmcc_review_test_expect_error(
            static function () use ($res, $actionUser): void {
                \Hmcc\Actions\ActionService::listForAsset($res['L1'], $actionUser);
            },
            'unconfigured action field listForAsset',
            400,
            'action_field_unavailable'
        );
        hmcc_review_test_expect_error(
            static function () use ($sL1s, $actionUser): void {
                \Hmcc\Actions\ActionService::decide($sL1s, 'approved', $actionUser);
            },
            'unconfigured action field decide',
            400,
            'action_field_unavailable'
        );
        $invalidField = (int) create_resource_type_field(
            'HMCC ActionService Invalid ' . $token,
            0,
            FIELD_TYPE_TEXT_BOX_SINGLE_LINE,
            'hmccactioninvalid' . strtolower($token)
        );
        test_assert($invalidField > 0, 'disposable non-list invalid action field should be created');
        hmcc_review_test_set_config(array('hmcc_action_field' => $invalidField));
        hmcc_review_test_expect_error(
            static function () use ($sL1s, $actionUser): void {
                \Hmcc\Actions\ActionService::decide($sL1s, 'approved', $actionUser);
            },
            'invalid action field type decide',
            400,
            'action_field_unavailable'
        );
        test_assert(
            hmcc_actions_test_audit_count() === $auditBeforeConfig
                && hmcc_actions_test_nodes($res['L1'], $actionField) === $nodesBeforeConfig
                && hmcc_actions_test_suggestion($sL1s)['status'] === $statusBeforeConfig,
            'config errors must not write audit rows, nodes or suggestion statuses'
        );
        hmcc_review_test_set_config(array('hmcc_action_field' => $actionField));
        hmcc_actions_test_clear_caches();

        // --- API envelopes, CSRF, auth and permissions ---------------------
        $apiPending = \Hmcc\Api::handle('actions.pending', array(
            'filters' => array('event_id' => $event1),
            'page' => 1,
            'per_page' => 2,
        ));
        test_assert(
            is_array($apiPending)
                && ($apiPending['ok'] ?? null) === true
                && count($apiPending['data']['items'] ?? array()) === 2
                && (int) ($apiPending['data']['total'] ?? -1) === 4,
            'actions.pending nested filters API should return ok paginated envelope, got '
                . var_export($apiPending, true)
        );
        $apiTopLevel = \Hmcc\Api::handle('actions.pending', array(
            'event_id' => $event1,
            'label' => 'smiling',
        ));
        test_assert(
            is_array($apiTopLevel)
                && ($apiTopLevel['ok'] ?? null) === true
                && (int) ($apiTopLevel['data']['total'] ?? -1) === 2,
            'actions.pending should accept top-level filters, got ' . var_export($apiTopLevel, true)
        );
        $apiAsset = \Hmcc\Api::handle('actions.asset', array('resource_id' => $res['L1']));
        test_assert(
            is_array($apiAsset)
                && ($apiAsset['ok'] ?? null) === true
                && count($apiAsset['data']['suggestions'] ?? array()) === 4,
            'actions.asset API should return ok envelope, got ' . var_export($apiAsset, true)
        );
        $apiAssetMissing = \Hmcc\Api::handle('actions.asset', array());
        test_assert(
            is_array($apiAssetMissing)
                && ($apiAssetMissing['ok'] ?? null) === false
                && ($apiAssetMissing['status'] ?? null) === 400,
            'actions.asset without resource_id should be 400, got ' . var_export($apiAssetMissing, true)
        );

        $csrf = \Hmcc\Auth::csrfToken();
        $apiNoCsrf = \Hmcc\Api::handle('actions.decide', array(
            'suggestion_id' => $sL2,
            'decision' => 'approved',
        ));
        test_assert(
            is_array($apiNoCsrf)
                && ($apiNoCsrf['ok'] ?? null) === false
                && ($apiNoCsrf['status'] ?? null) === 403
                && ($apiNoCsrf['error']['code'] ?? null) === 'forbidden'
                && hmcc_actions_test_suggestion($sL2)['status'] === 'pending',
            'actions.decide without CSRF should be forbidden (403), got ' . var_export($apiNoCsrf, true)
        );
        $apiBadDecision = \Hmcc\Api::handle('actions.decide', array(
            'suggestion_id' => $sL2,
            'decision' => 'maybe',
            'csrf_token' => $csrf,
        ));
        test_assert(
            is_array($apiBadDecision)
                && ($apiBadDecision['ok'] ?? null) === false
                && ($apiBadDecision['status'] ?? null) === 400
                && ($apiBadDecision['error']['code'] ?? null) === 'invalid_decision',
            'actions.decide invalid decision should be 400 envelope, got ' . var_export($apiBadDecision, true)
        );
        $apiUnknown = \Hmcc\Api::handle('actions.decide', array(
            'suggestion_id' => 999999999,
            'decision' => 'approved',
            'csrf_token' => $csrf,
        ));
        test_assert(
            is_array($apiUnknown)
                && ($apiUnknown['ok'] ?? null) === false
                && ($apiUnknown['status'] ?? null) === 404
                && ($apiUnknown['error']['code'] ?? null) === 'not_found',
            'actions.decide unknown suggestion should be 404 envelope, got ' . var_export($apiUnknown, true)
        );
        $apiDecide = \Hmcc\Api::handle('actions.decide', array(
            'suggestion_id' => $sL2,
            'decision' => 'approved',
            'csrf_token' => $csrf,
        ));
        test_assert(
            is_array($apiDecide)
                && ($apiDecide['ok'] ?? null) === true
                && ($apiDecide['data']['status'] ?? null) === 'approved'
                && hmcc_actions_test_suggestion($sL2)['status'] === 'approved',
            'actions.decide valid mutation should approve and return ok envelope, got '
                . var_export($apiDecide, true)
        );

        setup_user(get_user($viewerUser));
        hmcc_actions_test_clear_caches();
        $apiViewerPending = \Hmcc\Api::handle('actions.pending', array());
        $apiViewerAsset = \Hmcc\Api::handle('actions.asset', array('resource_id' => $res['L1']));
        $viewerCsrf = \Hmcc\Auth::csrfToken();
        $apiViewerDecide = \Hmcc\Api::handle('actions.decide', array(
            'suggestion_id' => $sL1s,
            'decision' => 'approved',
            'csrf_token' => $viewerCsrf,
        ));
        test_assert(
            is_array($apiViewerPending) && ($apiViewerPending['ok'] ?? null) === false
                && ($apiViewerPending['status'] ?? null) === 403
                && is_array($apiViewerAsset) && ($apiViewerAsset['ok'] ?? null) === false
                && ($apiViewerAsset['status'] ?? null) === 403
                && is_array($apiViewerDecide) && ($apiViewerDecide['ok'] ?? null) === false
                && ($apiViewerDecide['status'] ?? null) === 403,
            'viewer API actions should be forbidden (403), got '
                . var_export(array($apiViewerPending, $apiViewerAsset, $apiViewerDecide), true)
        );

        $savedAuth = array(
            'userref' => $GLOBALS['userref'] ?? null,
            'username' => $GLOBALS['username'] ?? null,
            'userpermissions' => $GLOBALS['userpermissions'] ?? null,
            'usersession' => $GLOBALS['usersession'] ?? null,
        );
        unset($GLOBALS['userref'], $GLOBALS['username'], $GLOBALS['userpermissions'], $GLOBALS['usersession']);
        $apiUnauthPending = \Hmcc\Api::handle('actions.pending', array());
        $apiUnauthAsset = \Hmcc\Api::handle('actions.asset', array('resource_id' => $res['L1']));
        $apiUnauthDecide = \Hmcc\Api::handle('actions.decide', array(
            'suggestion_id' => $sL1s,
            'decision' => 'approved',
        ));
        if ($savedAuth['userref'] !== null) {
            $GLOBALS['userref'] = $savedAuth['userref'];
        }
        if ($savedAuth['username'] !== null) {
            $GLOBALS['username'] = $savedAuth['username'];
        }
        if ($savedAuth['userpermissions'] !== null) {
            $GLOBALS['userpermissions'] = $savedAuth['userpermissions'];
        }
        if ($savedAuth['usersession'] !== null) {
            $GLOBALS['usersession'] = $savedAuth['usersession'];
        }
        test_assert(
            is_array($apiUnauthPending) && ($apiUnauthPending['ok'] ?? null) === false
                && ($apiUnauthPending['status'] ?? null) === 401
                && is_array($apiUnauthAsset) && ($apiUnauthAsset['ok'] ?? null) === false
                && ($apiUnauthAsset['status'] ?? null) === 401
                && is_array($apiUnauthDecide) && ($apiUnauthDecide['ok'] ?? null) === false
                && ($apiUnauthDecide['status'] ?? null) === 401,
            'unauthenticated API actions should be 401, got '
                . var_export(array($apiUnauthPending, $apiUnauthAsset, $apiUnauthDecide), true)
        );
        setup_user(get_user(1));
    } finally {
        setup_user(get_user(1));
        if ($invalidField > 0) {
            hmcc_review_test_delete_action_field($invalidField, array());
        }
        $resourceIds = array_values(array_unique(array_filter(array_map('intval', $fixtures['resources'] ?? array()))));
        if (!empty($resourceIds)) {
            ps_query(
                'UPDATE resource SET archive = 0 WHERE ref IN (' . ps_param_insert(count($resourceIds)) . ')',
                ps_param_fill($resourceIds, 'i')
            );
        }
        hmcc_review_test_cleanup($fixtures, $configSnapshot);
        hmcc_actions_test_clear_caches();
        setup_user(get_user(1));
    }
}
