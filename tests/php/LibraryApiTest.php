<?php
/**
 * Permission-aware Library API tests (Task 3).
 *
 * Exercises Hmcc\Library + the `library.search`, `library.asset` and
 * `library.update_meta` actions against the running ResourceSpace 11 demo.
 * All DB mutations (test resource, test field/nodes, action-label node refs,
 * plugin config, test user and collections) are removed in a finally block.
 */
function test_libraryapi()
{
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Library.php';

    include_plugin_config('hmcc_workspace');
    setup_user(get_user(1));

    $savedConfig = get_plugin_config('hmcc_workspace');
    $savedActionGlobal = $GLOBALS['hmcc_action_field'] ?? 0;
    $fixtures = array(
        'resource' => 0,
        'field' => 0,
        'user' => 0,
        'labels' => array(),
    );

    try {
        $token = 'HMCCTEST' . strtoupper(bin2hex(random_bytes(4)));
        $titleField = (int) (\Hmcc\Library::configInt('hmcc_view_title_field', 8));

        // ------------------------------------------------------------------
        // 1. Admin search: demo resources, shape, permissions context.
        // ------------------------------------------------------------------
        $all = \Hmcc\Library::search(array(), 1, 10);
        test_assert(
            is_array($all)
                && isset($all['items'], $all['total'], $all['page'], $all['per_page']),
            'search should return items/total/page/per_page, got ' . var_export($all, true)
        );
        test_assert(
            (int) $all['total'] >= 1
                && (int) $all['page'] === 1
                && (int) $all['per_page'] === 10
                && count($all['items']) === 10,
            'admin search should page 10 demo resources, total=' . ($all['total'] ?? '?')
        );

        $first = $all['items'][0] ?? array();
        foreach (array('ref', 'title', 'thumb_url', 'preview_url', 'media_type', 'event_id', 'people', 'actions', 'can_edit') as $key) {
            test_assert(array_key_exists($key, $first), "search item should include '$key'");
        }
        test_assert(
            is_int($first['ref'] ?? null)
                && is_string($first['title'] ?? null)
                && is_string($first['thumb_url'] ?? null) && $first['thumb_url'] !== ''
                && is_string($first['preview_url'] ?? null) && $first['preview_url'] !== ''
                && is_string($first['media_type'] ?? null)
                && is_array($first['people'] ?? null)
                && is_array($first['actions'] ?? null)
                && is_bool($first['can_edit'] ?? null),
            'search item should have typed fields, got ' . var_export($first, true)
        );
        test_assert(
            str_contains((string) ($first['thumb_url'] ?? ''), 'download.php')
                && str_contains((string) ($first['preview_url'] ?? ''), 'download.php'),
            'thumb/preview URLs should use ResourceSpace download.php URLs'
        );

        // Pagination: page 1 and page 2 are disjoint and share the total.
        $page1 = \Hmcc\Library::search(array(), 1, 5);
        $page2 = \Hmcc\Library::search(array(), 2, 5);
        $refs1 = array_column($page1['items'] ?? array(), 'ref');
        $refs2 = array_column($page2['items'] ?? array(), 'ref');
        test_assert(
            count($refs1) === 5 && count($refs2) === 5 && count(array_intersect($refs1, $refs2)) === 0,
            'pagination should return distinct pages of 5 results'
        );
        test_assert(
            (int) ($page1['total'] ?? -1) === (int) ($page2['total'] ?? -2),
            'pagination pages should report the same total'
        );

        // Keyword filter: Dunking matches demo resources but not all of them.
        $dunking = \Hmcc\Library::search(array('q' => 'Dunking'), 1, 20);
        test_assert(
            (int) ($dunking['total'] ?? 0) > 0
                && (int) ($dunking['total'] ?? 0) < (int) $all['total']
                && count($dunking['items'] ?? array()) > 0
                && count($dunking['items'] ?? array()) <= 20,
            'q=Dunking should return a filtered non-empty subset, total=' . ($dunking['total'] ?? '?')
        );

        // Media type / restype filter.
        $videos = \Hmcc\Library::search(array('media_type' => 'video'), 1, 48);
        test_assert(
            (int) ($videos['total'] ?? 0) > 0
                && (int) ($videos['total'] ?? 0) < (int) $all['total'],
            'media_type=video should return only a subset of demo resources'
        );
        foreach ($videos['items'] ?? array() as $item) {
            test_assert(
                ($item['media_type'] ?? '') === 'video',
                'media_type=video returned a non-video item: ' . var_export($item, true)
            );
        }
        $images = \Hmcc\Library::search(array('media_type' => 'image'), 1, 5);
        test_assert(
            (int) ($images['total'] ?? 0) > 0
                && count($images['items'] ?? array()) === 5,
            'media_type=image should return photos'
        );
        foreach ($images['items'] ?? array() as $item) {
            test_assert(($item['media_type'] ?? '') === 'image', 'media_type=image returned non-image');
        }
        $dunkingVideos = \Hmcc\Library::search(array('q' => 'Dunking', 'media_type' => 'video'), 1, 20);
        test_assert(
            (int) ($dunkingVideos['total'] ?? -1) === 0 && ($dunkingVideos['items'] ?? null) === array(),
            'combined q + media_type filter should intersect to zero results'
        );
        $unknownMedia = \Hmcc\Library::search(array('media_type' => 'hologram'), 1, 10);
        test_assert(
            (int) ($unknownMedia['total'] ?? -1) === 0 && ($unknownMedia['items'] ?? null) === array(),
            'unknown media_type should return an empty result set'
        );

        // API envelope for search.
        $apiSearch = \Hmcc\Api::handle('library.search', array(
            'filters' => array('q' => 'Dunking'),
            'page' => 1,
            'per_page' => 5,
        ));
        test_assert(
            is_array($apiSearch)
                && ($apiSearch['ok'] ?? null) === true
                && count($apiSearch['data']['items'] ?? array()) === 5
                && (int) ($apiSearch['data']['total'] ?? 0) > 0,
            'library.search action should return an ok envelope, got ' . var_export($apiSearch, true)
        );

        // The HTTP front controller includes the route's `action` key in the
        // dispatched input; it must not be mistaken for the action-label
        // filter (which lives at filters.action).
        $apiSearchWithRoute = \Hmcc\Api::handle('library.search', array(
            'action' => 'library.search',
            'filters' => array('q' => 'Dunking'),
            'page' => 1,
            'per_page' => 5,
        ));
        test_assert(
            is_array($apiSearchWithRoute)
                && ($apiSearchWithRoute['ok'] ?? null) === true
                && count($apiSearchWithRoute['data']['items'] ?? array()) > 0
                && (int) ($apiSearchWithRoute['data']['total'] ?? 0) > 0,
            'library.search must not treat the route action key as an action filter, got '
                . var_export($apiSearchWithRoute, true)
        );

        // Unauthenticated read actions return a 401 envelope.
        $savedGlobals = array(
            'userref' => $GLOBALS['userref'] ?? null,
            'username' => $GLOBALS['username'] ?? null,
            'usersession' => $GLOBALS['usersession'] ?? null,
            'userpermissions' => $GLOBALS['userpermissions'] ?? null,
        );
        unset($GLOBALS['userref'], $GLOBALS['username'], $GLOBALS['usersession'], $GLOBALS['userpermissions']);
        $unauthSearch = \Hmcc\Api::handle('library.search', array());
        test_assert(
            is_array($unauthSearch)
                && ($unauthSearch['ok'] ?? null) === false
                && ($unauthSearch['status'] ?? null) === 401,
            'unauthenticated library.search should return 401, got ' . var_export($unauthSearch, true)
        );
        $GLOBALS['userref'] = $savedGlobals['userref'];
        $GLOBALS['username'] = $savedGlobals['username'];
        $GLOBALS['usersession'] = $savedGlobals['usersession'];
        $GLOBALS['userpermissions'] = $savedGlobals['userpermissions'];
        setup_user(get_user(1));

        // ------------------------------------------------------------------
        // 2. Create isolated test fixtures: resource + action field + nodes.
        // ------------------------------------------------------------------
        $resourceType = \Hmcc\Library::configInt('hmcc_person_field', 29) > 0 ? 1 : 1;
        $ref = create_resource($resourceType, 0, 1, 'hmcc_library_test', 'jpg', false);
        $fixtures['resource'] = (int) $ref;
        test_assert(is_int($ref) && $ref > 0, 'test resource should be created');

        $rootTitle = 'HMCC Library Test ' . $token;
        $fieldErrors = array();
        $titleOk = update_field($ref, $titleField, $rootTitle, $fieldErrors, false);
        test_assert($titleOk === true, 'test resource title should save: ' . implode(', ', $fieldErrors));

        // Configure a test Dynamic Keywords List action field and node refs for
        // the seeded ten action labels (R4).
        $fieldTitle = 'HMCC Test Actions ' . $token;
        $fieldRef = create_resource_type_field(
            $fieldTitle,
            0,
            FIELD_TYPE_DYNAMIC_KEYWORDS_LIST,
            'hmcctest' . strtolower($token)
        );
        $fixtures['field'] = (int) $fieldRef;
        test_assert((int) $fieldRef > 0, 'test action field should be created');

        $seedLabels = ps_query('SELECT label, node_ref FROM hmcc_action_label ORDER BY label', array());
        test_assert(count($seedLabels) === 10, 'hmcc_action_label should contain ten seeded labels');
        $actionLabelNodes = array();
        foreach ($seedLabels as $labelRow) {
            $label = (string) $labelRow['label'];
            $fixtures['labels'][$label] = $labelRow['node_ref'] === null ? null : (int) $labelRow['node_ref'];
            $nodeRef = set_node(null, $fieldRef, $label, null, null);
            test_assert((int) $nodeRef > 0, "action label node '$label' should be created");
            if ((int) $nodeRef > 0) {
                $actionLabelNodes[$label] = (int) $nodeRef;
                ps_query(
                    'UPDATE hmcc_action_label SET node_ref = ? WHERE label = ?',
                    array('i', (int) $nodeRef, 's', $label)
                );
            }
        }

        $testConfig = is_array($savedConfig) ? $savedConfig : array();
        $testConfig['hmcc_action_field'] = (int) $fieldRef;
        set_plugin_config('hmcc_workspace', $testConfig);
        $GLOBALS['hmcc_action_field'] = (int) $fieldRef;
        clear_query_cache('schema');
        clear_query_cache('plugins');
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        // Admin can find the new resource and read its asset details.
        $adminFound = \Hmcc\Library::search(array('q' => $token), 1, 10);
        $adminFoundRefs = array_column($adminFound['items'] ?? array(), 'ref');
        test_assert(
            in_array((int) $ref, $adminFoundRefs, true),
            "admin search should find test resource $ref, got " . var_export($adminFound, true)
        );

        $assetEnvelope = \Hmcc\Api::handle('library.asset', array('ref' => $ref));
        test_assert(
            is_array($assetEnvelope) && ($assetEnvelope['ok'] ?? null) === true,
            'admin library.asset should succeed, got ' . var_export($assetEnvelope, true)
        );
        $asset = $assetEnvelope['data'] ?? array();
        foreach (array('ref', 'title', 'description', 'media_type', 'preview_url', 'download_url', 'native_url', 'people', 'actions', 'event_name', 'can_edit', 'editable_fields') as $key) {
            test_assert(array_key_exists($key, $asset), "asset should include '$key'");
        }
        test_assert(($asset['ref'] ?? null) === (int) $ref, 'asset ref should match');
        test_assert(($asset['title'] ?? null) === $rootTitle, 'asset title should match created title');
        test_assert(($asset['can_edit'] ?? null) === true, 'admin should have can_edit=true');
        test_assert(
            in_array('title', $asset['editable_fields'] ?? array(), true)
                && in_array('actions', $asset['editable_fields'] ?? array(), true),
            'admin editable_fields should include title and actions, got ' . var_export($asset['editable_fields'] ?? null, true)
        );
        test_assert(
            str_contains((string) ($asset['native_url'] ?? ''), 'pages/view.php')
                && str_contains((string) ($asset['native_url'] ?? ''), 'ref=' . $ref),
            'asset native_url should link to ResourceSpace view page'
        );
        test_assert(
            str_contains((string) ($asset['download_url'] ?? ''), 'download.php')
                && str_contains((string) ($asset['preview_url'] ?? ''), 'download.php'),
            'asset preview/download URLs should use ResourceSpace download URLs'
        );

        // Missing resource -> 404 envelope.
        $missingAsset = \Hmcc\Api::handle('library.asset', array('ref' => 999999));
        test_assert(
            is_array($missingAsset)
                && ($missingAsset['ok'] ?? null) === false
                && ($missingAsset['status'] ?? null) === 404,
            'library.asset for missing ref should be 404, got ' . var_export($missingAsset, true)
        );

        // ------------------------------------------------------------------
        // 3. Admin manual edits: title, actions, validation errors.
        // ------------------------------------------------------------------
        $adminToken = \Hmcc\Auth::csrfToken();
        $editedTitle = 'HMCC Edited Title ' . $token;
        $titleEdit = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('title' => $editedTitle),
        ));
        test_assert(
            is_array($titleEdit)
                && ($titleEdit['ok'] ?? null) === true
                && ($titleEdit['data']['title'] ?? null) === $editedTitle,
            'admin should edit title, got ' . var_export($titleEdit, true)
        );
        $freshAsset = \Hmcc\Library::asset($ref);
        test_assert(($freshAsset['title'] ?? null) === $editedTitle, 'saved title should persist in asset()');
        $titleSearch = \Hmcc\Library::search(array('q' => $editedTitle), 1, 10);
        test_assert(
            in_array((int) $ref, array_column($titleSearch['items'] ?? array(), 'ref'), true),
            'edited title should be searchable after update'
        );

        $actionsEdit = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('actions' => array('smiling', 'praying')),
        ));
        $savedActions = $actionsEdit['data']['actions'] ?? array();
        sort($savedActions);
        test_assert(
            is_array($actionsEdit)
                && ($actionsEdit['ok'] ?? null) === true
                && $savedActions === array('praying', 'smiling'),
            'admin should edit action labels, got ' . var_export($actionsEdit, true)
        );
        $freshAsset = \Hmcc\Library::asset($ref);
        $freshActions = $freshAsset['actions'] ?? array();
        sort($freshActions);
        test_assert(
            $freshActions === array('praying', 'smiling'),
            'action labels should persist in asset(), got ' . var_export($freshActions, true)
        );

        // Action search facet works via node filter (taxonomy only).
        $smilingSearch = \Hmcc\Library::search(array('q' => $token, 'action' => 'smiling'), 1, 10);
        test_assert(
            in_array((int) $ref, array_column($smilingSearch['items'] ?? array(), 'ref'), true),
            'action=smiling search should find the tagged test resource'
        );
        $worshipSearch = \Hmcc\Library::search(array('q' => $token, 'action' => 'worship'), 1, 10);
        test_assert(
            (int) ($worshipSearch['total'] ?? -1) === 0,
            'action=worship search should not match the test resource'
        );
        $unknownActionSearch = \Hmcc\Library::search(array('q' => $token, 'action' => 'dancing'), 1, 10);
        test_assert(
            (int) ($unknownActionSearch['total'] ?? -1) === 0,
            'unknown action search label should return no results'
        );

        // Unknown action label is rejected and existing tags are unchanged.
        $badAction = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('actions' => array('dancing')),
        ));
        test_assert(
            is_array($badAction)
                && ($badAction['ok'] ?? null) === false
                && ($badAction['status'] ?? null) === 400
                && ($badAction['error']['code'] ?? null) === 'unknown_action_label',
            'unknown action label should be rejected with 400 unknown_action_label, got ' . var_export($badAction, true)
        );
        $afterBad = \Hmcc\Library::asset($ref);
        test_assert(
            ($afterBad['actions'] ?? array()) === $freshActions,
            'rejected action label must not change existing actions'
        );

        // Unknown person without an existing person node is rejected.
        $badPerson = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('people' => array('No Such Person ' . $token)),
        ));
        test_assert(
            is_array($badPerson)
                && ($badPerson['ok'] ?? null) === false
                && ($badPerson['status'] ?? null) === 400
                && ($badPerson['error']['code'] ?? null) === 'unknown_person',
            'unknown person should be rejected with 400 unknown_person, got ' . var_export($badPerson, true)
        );

        // Empty title is rejected.
        $badTitle = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('title' => '   '),
        ));
        test_assert(
            is_array($badTitle)
                && ($badTitle['ok'] ?? null) === false
                && ($badTitle['status'] ?? null) === 400,
            'empty title should be rejected with 400, got ' . var_export($badTitle, true)
        );

        // ------------------------------------------------------------------
        // 4. Restricted library viewer: no edit, hidden secret resource.
        // ------------------------------------------------------------------
        $viewerName = 'hmcc_test_' . strtolower($token);
        $viewerSession = bin2hex(random_bytes(16));
        ps_query(
            'INSERT INTO user (username, password, fullname, email, usergroup, approved, session, created) VALUES (?, ?, ?, ?, ?, 1, ?, NOW())',
            array(
                's', $viewerName,
                's', rs_password_hash('HmccTestPass!123'),
                's', 'HMCC Library Test Viewer',
                's', $viewerName . '@example.invalid',
                'i', 2,
                's', $viewerSession,
            )
        );
        $viewerId = (int) sql_insert_id();
        $fixtures['user'] = $viewerId;
        test_assert($viewerId > 0, 'test restricted viewer user should be created');

        setup_user(get_user($viewerId));
        clear_query_cache('schema');
        clear_query_cache('plugins');
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        test_assert(\Hmcc\Auth::isAuthenticated(), 'test viewer should be authenticated');

        // Visible resource: viewer can browse it but cannot edit it.
        $viewerSearch = \Hmcc\Library::search(array('q' => $token), 1, 10);
        $viewerItem = null;
        foreach ($viewerSearch['items'] ?? array() as $item) {
            if ((int) $item['ref'] === (int) $ref) {
                $viewerItem = $item;
            }
        }
        test_assert($viewerItem !== null, 'viewer should see the visible test resource');
        test_assert(
            $viewerItem !== null && ($viewerItem['can_edit'] ?? null) === false,
            'viewer must receive can_edit=false on the visible test resource'
        );

        $viewerAssetEnv = \Hmcc\Api::handle('library.asset', array('ref' => $ref));
        test_assert(
            ($viewerAssetEnv['ok'] ?? null) === true
                && ($viewerAssetEnv['data']['can_edit'] ?? null) === false
                && ($viewerAssetEnv['data']['editable_fields'] ?? null) === array(),
            'viewer asset should be readable with can_edit=false and no editable_fields, got ' . var_export($viewerAssetEnv, true)
        );

        $viewerToken = \Hmcc\Auth::csrfToken();
        $viewerEdit = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $viewerToken,
            'patch' => array('title' => 'Viewer should not edit'),
        ));
        test_assert(
            is_array($viewerEdit)
                && ($viewerEdit['ok'] ?? null) === false
                && ($viewerEdit['status'] ?? null) === 403
                && ($viewerEdit['error']['code'] ?? null) === 'forbidden',
            'viewer without edit access must be denied with 403 forbidden, got ' . var_export($viewerEdit, true)
        );
        $titleAfterViewer = \Hmcc\Library::asset($ref);
        test_assert(
            ($titleAfterViewer['title'] ?? null) === $editedTitle,
            'denied viewer update must not change the title'
        );

        // Make the test resource secret/custom-access for the admin group only.
        setup_user(get_user(1));
        ps_query(
            'UPDATE resource SET access = ? WHERE ref = ?',
            array('i', RESOURCE_ACCESS_CUSTOM_GROUP, 'i', $ref)
        );
        ps_query(
            'INSERT INTO resource_custom_access (resource, usergroup, user, access) VALUES (?, ?, NULL, ?)',
            array('i', $ref, 'i', 3, 'i', RESOURCE_ACCESS_FULL)
        );
        clear_query_cache('schema');
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        // Admin still sees the secret/custom-access resource.
        $adminSecretSearch = \Hmcc\Library::search(array('q' => $token), 1, 10);
        test_assert(
            in_array((int) $ref, array_column($adminSecretSearch['items'] ?? array(), 'ref'), true),
            'admin should still see the custom-access test resource'
        );

        setup_user(get_user($viewerId));
        clear_query_cache('schema');
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        $hiddenSearch = \Hmcc\Api::handle('library.search', array('q' => $token));
        $hiddenData = $hiddenSearch['data'] ?? array();
        test_assert(
            ($hiddenSearch['ok'] ?? null) === true
                && (int) ($hiddenData['total'] ?? -1) === 0
                && ($hiddenData['items'] ?? null) === array(),
            'viewer search must not leak secret/custom-access resource, got ' . var_export($hiddenSearch, true)
        );

        $hiddenAsset = \Hmcc\Api::handle('library.asset', array('ref' => $ref));
        test_assert(
            is_array($hiddenAsset)
                && ($hiddenAsset['ok'] ?? null) === false
                && ($hiddenAsset['status'] ?? null) === 403
                && ($hiddenAsset['error']['code'] ?? null) === 'forbidden',
            'viewer must not read secret/custom-access resource by ref (403), got ' . var_export($hiddenAsset, true)
        );

        $hiddenDirect = \Hmcc\Library::search(array('q' => $token), 1, 10);
        test_assert(
            (int) ($hiddenDirect['total'] ?? -1) === 0,
            'direct Library::search must not leak secret resource'
        );

        setup_user(get_user(1));
        clear_query_cache('schema');
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
    } finally {
        hmcc_library_test_cleanup($fixtures, $savedConfig, $savedActionGlobal);
    }
}

/**
 * Remove every DB fixture created by test_libraryapi() and restore config.
 */
function hmcc_library_test_cleanup(array $fixtures, $savedConfig, $savedActionGlobal)
{
    setup_user(get_user(1));

    // Restore seeded action-label node references.
    if (is_array($fixtures['labels'] ?? null)) {
        foreach ($fixtures['labels'] as $label => $originalRef) {
            if ($originalRef === null) {
                ps_query(
                    'UPDATE hmcc_action_label SET node_ref = NULL WHERE label = ?',
                    array('s', $label)
                );
            } else {
                ps_query(
                    'UPDATE hmcc_action_label SET node_ref = ? WHERE label = ?',
                    array('i', (int) $originalRef, 's', $label)
                );
            }
        }
    }

    // Restore plugin config exactly as it was before the test.
    if ($savedConfig === null) {
        ps_query(
            "UPDATE plugins SET config = NULL, config_json = NULL WHERE name = 'hmcc_workspace'",
            array()
        );
        clear_query_cache('plugins');
    } else {
        set_plugin_config('hmcc_workspace', $savedConfig);
    }
    $GLOBALS['hmcc_action_field'] = $savedActionGlobal;

    // Delete the test resource (nodes, data, custom access, collection links).
    $resourceRef = (int) ($fixtures['resource'] ?? 0);
    if ($resourceRef > 0) {
        ps_query('DELETE FROM resource_custom_access WHERE resource = ?', array('i', $resourceRef));
        delete_resource($resourceRef);
        // Fallbacks in case core delete_resource skipped an entry.
        ps_query('DELETE FROM resource_custom_access WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource_node WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource_data WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM collection_resource WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource_log WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource WHERE ref = ?', array('i', $resourceRef));
    }

    // Delete the test Dynamic Keywords List field and its nodes.
    $fieldRef = (int) ($fixtures['field'] ?? 0);
    if ($fieldRef > 0) {
        delete_resource_type_field($fieldRef);
        ps_query('DELETE FROM resource_type_field_resource_type WHERE resource_type_field = ?', array('i', $fieldRef));
        ps_query('DELETE FROM node_keyword WHERE node = (SELECT ref FROM node WHERE resource_type_field = ? LIMIT 1)', array('i', $fieldRef));
        ps_query('DELETE FROM resource_node WHERE node IN (SELECT ref FROM node WHERE resource_type_field = ?)', array('i', $fieldRef));
        ps_query('DELETE FROM node WHERE resource_type_field = ?', array('i', $fieldRef));
        ps_query('DELETE FROM resource_type_field WHERE ref = ?', array('i', $fieldRef));
    }

    // Delete the test user and any collections created for it by setup_user().
    $userId = (int) ($fixtures['user'] ?? 0);
    if ($userId > 0) {
        $collectionRefs = ps_array('SELECT ref AS value FROM collection WHERE user = ?', array('i', $userId));
        foreach ($collectionRefs as $collectionRef) {
            ps_query('DELETE FROM collection_resource WHERE collection = ?', array('i', $collectionRef));
            ps_query('DELETE FROM collection_keyword WHERE collection = ?', array('i', $collectionRef));
            ps_query('DELETE FROM collection_log WHERE collection = ?', array('i', $collectionRef));
            ps_query('DELETE FROM user_collection WHERE collection = ?', array('i', $collectionRef));
            ps_query('DELETE FROM usergroup_collection WHERE collection = ?', array('i', $collectionRef));
            ps_query('DELETE FROM collection WHERE ref = ?', array('i', $collectionRef));
        }
        ps_query('DELETE FROM user_collection WHERE user = ?', array('i', $userId));
        ps_query('DELETE FROM resource_custom_access WHERE user = ?', array('i', $userId));
        ps_query('DELETE FROM user WHERE ref = ?', array('i', $userId));
    }

    $GLOBALS['get_resource_data_cache'] = array();
    $GLOBALS['resource_access_cache'] = array();
    clear_query_cache('schema');
    clear_query_cache('plugins');
    setup_user(get_user(1));
}
