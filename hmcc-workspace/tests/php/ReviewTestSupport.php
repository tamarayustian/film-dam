<?php
/**
 * Shared fixtures/cleanup helpers for Task 4 review tests.
 *
 * All helpers assume the test runner has booted ResourceSpace as admin and
 * enabled $GLOBALS['use_error_exception']. Cleanup restores the demo baseline:
 * created resources/collections/users/groups/fields/config/plugin rows are
 * removed in finally blocks by each test.
 */

function hmcc_review_test_require(string $relative): void
{
    $path = '/var/www/resourcespace/plugins/hmcc_workspace/' . ltrim($relative, '/');
    if (!is_file($path)) {
        throw new RuntimeException('Missing implementation file: ' . $relative);
    }
    require_once $path;
}

function hmcc_review_test_baselines(): array
{
    setup_user(get_user(1));
    $baselines = array();
    $pkMap = array(
        'hmcc_event' => 'id',
        'hmcc_batch' => 'id',
        'hmcc_item' => 'id',
        'hmcc_job' => 'id',
        'hmcc_action_suggestion' => 'id',
        'hmcc_audit' => 'id',
        'collection' => 'ref',
        'user' => 'ref',
        'usergroup' => 'ref',
        'resource_type_field' => 'ref',
        'node' => 'ref',
        'keyword' => 'ref',
        'resource' => 'ref',
        'resource_log' => 'ref',
    );
    foreach ($pkMap as $table => $pk) {
        $baselines[$table . '_max'] = (int) ps_value(
            "SELECT COALESCE(MAX(`$pk`), 0) AS `value` FROM `$table`",
            array(),
            0
        );
    }
    $baselines['node_max'] = (int) ps_value('SELECT COALESCE(MAX(ref), 0) AS `value` FROM node', array(), 0);
    $baselines['keyword_max'] = (int) ps_value('SELECT COALESCE(MAX(ref), 0) AS `value` FROM keyword', array(), 0);
    $baselines['resource_max'] = (int) ps_value('SELECT COALESCE(MAX(ref), 0) AS `value` FROM resource', array(), 0);
    return $baselines;
}

function hmcc_review_test_capture_labels(): array
{
    $labels = array();
    foreach (ps_query('SELECT label, node_ref FROM hmcc_action_label ORDER BY label', array()) as $row) {
        $labels[(string) $row['label']] = $row['node_ref'] === null ? null : (int) $row['node_ref'];
    }
    return $labels;
}

function hmcc_review_test_snapshot_config(): array
{
    return array(
        'stored' => get_plugin_config('hmcc_workspace'),
        'globals' => array(
            'hmcc_person_field' => $GLOBALS['hmcc_person_field'] ?? null,
            'hmcc_action_field' => $GLOBALS['hmcc_action_field'] ?? null,
            'hmcc_library_workspace_id' => $GLOBALS['hmcc_library_workspace_id'] ?? null,
            'hmcc_library_collection_id' => $GLOBALS['hmcc_library_collection_id'] ?? null,
            'hmcc_staging_collection_id' => $GLOBALS['hmcc_staging_collection_id'] ?? null,
            'hmcc_quarantine_collection_id' => $GLOBALS['hmcc_quarantine_collection_id'] ?? null,
            'hmcc_review_collection_id' => $GLOBALS['hmcc_review_collection_id'] ?? null,
        ),
    );
}

function hmcc_review_test_set_config(array $overrides): void
{
    $stored = get_plugin_config('hmcc_workspace');
    $config = is_array($stored) ? $stored : array();
    foreach ($overrides as $key => $value) {
        $config[$key] = $value;
        $GLOBALS[$key] = $value;
    }
    set_plugin_config('hmcc_workspace', $config);
    clear_query_cache('plugins');
    clear_query_cache('schema');
    $GLOBALS['get_resource_data_cache'] = array();
    $GLOBALS['resource_access_cache'] = array();
}

function hmcc_review_test_restore_config(array $snapshot): void
{
    if (($snapshot['stored'] ?? null) === null) {
        ps_query(
            "UPDATE plugins SET config = NULL, config_json = NULL WHERE name = 'hmcc_workspace'",
            array()
        );
        clear_query_cache('plugins');
    } else {
        set_plugin_config('hmcc_workspace', $snapshot['stored']);
    }
    foreach (($snapshot['globals'] ?? array()) as $key => $value) {
        if ($value === null) {
            unset($GLOBALS[$key]);
        } else {
            $GLOBALS[$key] = $value;
        }
    }
    clear_query_cache('plugins');
    clear_query_cache('schema');
    $GLOBALS['get_resource_data_cache'] = array();
    $GLOBALS['resource_access_cache'] = array();
}

function hmcc_review_test_create_group(string $name, string $permissions): int
{
    ps_query(
        'INSERT INTO usergroup (name, permissions, parent) VALUES (?, ?, 0)',
        array('s', $name, 's', $permissions)
    );
    return (int) sql_insert_id();
}

function hmcc_review_test_create_user(string $username, int $usergroupId, string $fullname = 'HMCC Test User'): int
{
    $session = bin2hex(random_bytes(16));
    ps_query(
        'INSERT INTO user (username, password, fullname, email, usergroup, approved, session, created)
         VALUES (?, ?, ?, ?, ?, 1, ?, NOW())',
        array(
            's', $username,
            's', rs_password_hash('HmccTestPass!123'),
            's', $fullname,
            's', $username . '@example.invalid',
            'i', $usergroupId,
            's', $session,
        )
    );
    return (int) sql_insert_id();
}

function hmcc_review_test_create_action_field(string $token): int
{
    return (int) create_resource_type_field(
        'HMCC Review Actions ' . $token,
        0,
        FIELD_TYPE_DYNAMIC_KEYWORDS_LIST,
        'hmccreview' . strtolower($token)
    );
}

function hmcc_review_test_create_collection(string $name, int $owner = 1, ?int $parent = null): int
{
    $extra = array('type' => COLLECTION_TYPE_STANDARD);
    if ($parent !== null) {
        $extra['parent'] = $parent;
    }
    return (int) create_collection($owner, $name, 0, 0, 0, false, $extra);
}

function hmcc_review_test_expect_api_error(callable $fn, string $label): ?\Hmcc\ApiException
{
    try {
        $fn();
    } catch (\Hmcc\ApiException $e) {
        return $e;
    } catch (\Throwable $e) {
        test_assert(
            false,
            $label . ': expected ApiException, got ' . get_class($e) . ': ' . $e->getMessage()
        );
        return null;
    }
    test_assert(false, $label . ': expected ApiException but no error was raised');
    return null;
}

function hmcc_review_test_expect_error(
    callable $fn,
    string $label,
    int $expectedStatus,
    ?string $expectedCode = null
): void {
    $e = hmcc_review_test_expect_api_error($fn, $label);
    if ($e === null) {
        return;
    }
    test_assert(
        $e->status === $expectedStatus,
        $label . ': expected status ' . $expectedStatus . ', got ' . $e->status . ' (' . $e->errorCode . ': ' . $e->getMessage() . ')'
    );
    if ($expectedCode !== null) {
        test_assert(
            $e->errorCode === $expectedCode,
            $label . ': expected error code ' . $expectedCode . ', got ' . $e->errorCode . ' (' . $e->getMessage() . ')'
        );
    }
}

/**
 * Remove created resources using core delete_resource() in permanent mode.
 */
function hmcc_review_test_delete_resources(array $refs): void
{
    $refs = array_values(array_unique(array_filter(array_map('intval', $refs))));
    if (empty($refs)) {
        return;
    }
    setup_user(get_user(1));
    $savedDeletionState = $GLOBALS['resource_deletion_state'] ?? null;
    $GLOBALS['resource_deletion_state'] = null;
    try {
        foreach ($refs as $ref) {
            if (is_array(get_resource_data($ref))) {
                delete_resource($ref);
            }
            // Fallbacks in case core deletion skipped an entry in CLI/HTTP context.
            ps_query('DELETE FROM resource_custom_access WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM resource_clip_vector WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM resource_face WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM resource_node WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM resource_data WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM resource_keyword WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM collection_resource WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM resource_log WHERE resource = ?', array('i', $ref));
            ps_query('DELETE FROM hmcc_item WHERE resource_id = ?', array('i', $ref));
            ps_query('DELETE FROM resource WHERE ref = ?', array('i', $ref));
        }
    } finally {
        $GLOBALS['resource_deletion_state'] = $savedDeletionState;
    }
    $GLOBALS['get_resource_data_cache'] = array();
    $GLOBALS['resource_access_cache'] = array();
    clear_query_cache('stats');
}

function hmcc_review_test_delete_collections(array $ids): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    foreach ($ids as $id) {
        ps_query('DELETE FROM collection_resource WHERE collection = ?', array('i', $id));
        ps_query('DELETE FROM collection_keyword WHERE collection = ?', array('i', $id));
        ps_query('DELETE FROM collection_log WHERE collection = ?', array('i', $id));
        ps_query('DELETE FROM external_access_keys WHERE collection = ?', array('i', $id));
        ps_query('DELETE FROM user_collection WHERE collection = ?', array('i', $id));
        ps_query('DELETE FROM usergroup_collection WHERE collection = ?', array('i', $id));
        ps_query('DELETE FROM collection WHERE ref = ?', array('i', $id));
    }
    $GLOBALS['get_collection_cache'] = array();
    clear_query_cache('collection_access');
}

function hmcc_review_test_delete_users_groups(array $userIds, array $groupIds): void
{
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    $groupIds = array_values(array_unique(array_filter(array_map('intval', $groupIds))));
    foreach ($userIds as $userId) {
        $ownedCollections = array_map(
            'intval',
            ps_array('SELECT ref AS value FROM collection WHERE `user` = ?', array('i', $userId))
        );
        hmcc_review_test_delete_collections($ownedCollections);
        ps_query('DELETE FROM user_collection WHERE user = ?', array('i', $userId));
        ps_query('DELETE FROM resource_custom_access WHERE user = ?', array('i', $userId));
        ps_query('DELETE FROM user WHERE ref = ?', array('i', $userId));
    }
    foreach ($groupIds as $groupId) {
        ps_query('DELETE FROM usergroup_collection WHERE usergroup = ?', array('i', $groupId));
        ps_query('DELETE FROM resource_custom_access WHERE usergroup = ?', array('i', $groupId));
        ps_query('DELETE FROM usergroup WHERE ref = ?', array('i', $groupId));
    }
    $GLOBALS['get_user_cache'] = array();
}

function hmcc_review_test_delete_action_field(int $fieldRef, array $labelBaseline): void
{
    if ($fieldRef > 0) {
        $nodes = array_map(
            'intval',
            ps_array('SELECT ref AS value FROM node WHERE resource_type_field = ?', array('i', $fieldRef))
        );
        ps_query('DELETE FROM resource_keyword WHERE resource_type_field = ?', array('i', $fieldRef));
        if (!empty($nodes)) {
            ps_query(
                'DELETE FROM resource_node WHERE node IN (' . ps_param_insert(count($nodes)) . ')',
                ps_param_fill($nodes, 'i')
            );
            ps_query(
                'DELETE FROM node_keyword WHERE node IN (' . ps_param_insert(count($nodes)) . ')',
                ps_param_fill($nodes, 'i')
            );
        }
        delete_resource_type_field($fieldRef);
        ps_query('DELETE FROM resource_type_field_resource_type WHERE resource_type_field = ?', array('i', $fieldRef));
        ps_query('DELETE FROM node WHERE resource_type_field = ?', array('i', $fieldRef));
        ps_query('DELETE FROM resource_type_field WHERE ref = ?', array('i', $fieldRef));
    }
    foreach ($labelBaseline as $label => $nodeRef) {
        if ($nodeRef === null) {
            ps_query('UPDATE hmcc_action_label SET node_ref = NULL WHERE label = ?', array('s', $label));
        } else {
            ps_query(
                'UPDATE hmcc_action_label SET node_ref = ? WHERE label = ?',
                array('i', (int) $nodeRef, 's', $label)
            );
        }
    }
    clear_query_cache('schema');
}

/**
 * Delete nodes/keywords created during a test (after resources/fields removed).
 */
function hmcc_review_test_remove_new_nodes_keywords(int $nodeMax, int $keywordMax): void
{
    $newNodes = array_map(
        'intval',
        ps_array('SELECT ref AS value FROM node WHERE ref > ?', array('i', $nodeMax))
    );
    if (!empty($newNodes)) {
        ps_query(
            'DELETE FROM resource_node WHERE node IN (' . ps_param_insert(count($newNodes)) . ')',
            ps_param_fill($newNodes, 'i')
        );
        ps_query(
            'DELETE FROM node_keyword WHERE node IN (' . ps_param_insert(count($newNodes)) . ')',
            ps_param_fill($newNodes, 'i')
        );
        ps_query(
            'DELETE FROM node WHERE ref IN (' . ps_param_insert(count($newNodes)) . ')',
            ps_param_fill($newNodes, 'i')
        );
    }
    if ($keywordMax > 0) {
        ps_query(
            'DELETE FROM keyword
              WHERE ref > ?
                AND ref NOT IN (SELECT keyword FROM node_keyword)
                AND ref NOT IN (SELECT keyword FROM resource_keyword)',
            array('i', $keywordMax)
        );
    }
}

/**
 * Delete all hmcc rows inserted after the captured baseline ids.
 */
function hmcc_review_test_clean_hmcc_rows(array $baselines): void
{
    foreach (array('hmcc_audit', 'hmcc_job', 'hmcc_action_suggestion', 'hmcc_item', 'hmcc_batch', 'hmcc_event') as $table) {
        $max = (int) ($baselines[$table . '_max'] ?? 0);
        ps_query("DELETE FROM `$table` WHERE id > ?", array('i', $max));
    }
}

function hmcc_review_test_cleanup(array $fixtures, array $configSnapshot): void
{
    setup_user(get_user(1));

    // Restore config while admin context is active.
    hmcc_review_test_restore_config($configSnapshot);

    // Delete resources created by uploads/tests.
    hmcc_review_test_delete_resources($fixtures['resources'] ?? array());

    // Restore action label node_refs before dropping the temp field/nodes.
    $labelBaseline = $fixtures['label_baseline'] ?? array();
    if ($labelBaseline === array()) {
        $labelBaseline = hmcc_review_test_capture_labels();
    }
    hmcc_review_test_delete_action_field((int) ($fixtures['action_field'] ?? 0), $labelBaseline);

    // Delete created collections (workspace + children).
    hmcc_review_test_delete_collections($fixtures['collections'] ?? array());

    // Delete test users/groups (after their owned selection collections).
    hmcc_review_test_delete_users_groups($fixtures['users'] ?? array(), $fixtures['groups'] ?? array());

    // Remove nodes/keywords left over in core metadata fields.
    hmcc_review_test_remove_new_nodes_keywords(
        (int) ($fixtures['node_max'] ?? 0),
        (int) ($fixtures['keyword_max'] ?? 0)
    );

    // Clean plugin workflow rows created by this test.
    hmcc_review_test_clean_hmcc_rows($fixtures['baselines'] ?? array());

    $GLOBALS['get_resource_data_cache'] = array();
    $GLOBALS['resource_access_cache'] = array();
    $GLOBALS['get_collection_cache'] = array();
    clear_query_cache('schema');
    clear_query_cache('plugins');
    setup_user(get_user(1));
}

/**
 * Create a tiny valid JPEG fixture under /tmp. Returns the path.
 */
function hmcc_review_test_tiny_jpeg(string $name): string
{
    $path = sys_get_temp_dir() . '/' . $name;
    $image = imagecreatetruecolor(8, 8);
    $color = imagecolorallocate($image, 20, 120, 200);
    imagefill($image, 0, 0, $color);
    imagejpeg($image, $path, 80);
    imagedestroy($image);
    return $path;
}
