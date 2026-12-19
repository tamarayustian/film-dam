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
        'event' => 0,
        'hidden_collections' => array(),
        'hidden_created' => array(),
        'person_field' => 0,
        'person_node_baseline' => array(),
        'title_field' => 0,
        'title_node_baseline' => array(),
        'keyword_max' => 0,
        'audit_max' => (int) ps_value('SELECT COALESCE(MAX(id), 0) AS value FROM hmcc_audit', array(), 0),
    );

    try {
        $token = 'HMCCTEST' . strtoupper(bin2hex(random_bytes(4)));
        $titleField = (int) (\Hmcc\Library::configInt('hmcc_view_title_field', 8));
        $fixtures['title_field'] = $titleField;
        $fixtures['title_node_baseline'] = array_map(
            'intval',
            ps_array('SELECT ref AS value FROM node WHERE resource_type_field = ?', array('i', $titleField))
        );
        $fixtures['keyword_max'] = (int) ps_value(
            'SELECT COALESCE(MAX(ref), 0) AS value FROM keyword',
            array(),
            0
        );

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

        // The default configured person field (29) is a single-line text field.
        $personField = \Hmcc\Library::configInt('hmcc_person_field', 0);
        $fixtures['person_field'] = $personField;
        test_assert(
            $personField === 29,
            'configured default person field should be 29, got ' . $personField
        );
        $personFieldInfo = get_resource_type_field($personField);
        test_assert(
            is_array($personFieldInfo)
                && (int) ($personFieldInfo['type'] ?? -1) === FIELD_TYPE_TEXT_BOX_SINGLE_LINE,
            'default person field 29 should be a single-line text field, got '
                . var_export($personFieldInfo, true)
        );
        $fixtures['person_node_baseline'] = array_map(
            'intval',
            ps_array('SELECT ref AS value FROM node WHERE resource_type_field = ?', array('i', $personField))
        );

        // Configure a test Dynamic Keywords List action field and node refs for
        // the seeded ten action labels (R4). The 'smiling' node deliberately has
        // a display name different from its label to prove node_ref mapping.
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
            $nodeName = $label === 'smiling' ? 'Smiling Display ' . $token : $label;
            $nodeRef = set_node(null, $fieldRef, $nodeName, null, null);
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
                && in_array('actions', $asset['editable_fields'] ?? array(), true)
                && in_array('people', $asset['editable_fields'] ?? array(), true),
            'admin editable_fields should include title, actions and people, got ' . var_export($asset['editable_fields'] ?? null, true)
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
        $titleAuditRows = ps_query(
            "SELECT * FROM hmcc_audit
              WHERE action = 'item.manual_metadata' AND object_type = 'resource' AND object_id = ?
              ORDER BY id DESC LIMIT 1",
            array('i', $ref)
        );
        $titleAuditDetails = count($titleAuditRows) === 1
            ? json_decode((string) ($titleAuditRows[0]['details_json'] ?? ''), true)
            : null;
        test_assert(
            is_array($titleAuditDetails)
                && (int) ($titleAuditRows[0]['actor_user_id'] ?? 0) === 1
                && ($titleAuditDetails['resource_id'] ?? 0) === $ref
                && ($titleAuditDetails['source'] ?? '') === 'manual'
                && in_array('title', $titleAuditDetails['changed_fields'] ?? array(), true)
                && ($titleAuditDetails['title']['after'] ?? null) === $editedTitle
                && array_key_exists('before', $titleAuditDetails['title'] ?? array()),
            'manual title edit should append item.manual_metadata audit with before/after, got '
                . var_export(array($titleAuditRows, $titleAuditDetails), true)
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
        $actionAuditRows = ps_query(
            "SELECT * FROM hmcc_audit
              WHERE action = 'item.manual_metadata' AND object_type = 'resource' AND object_id = ?
              ORDER BY id DESC LIMIT 1",
            array('i', $ref)
        );
        $actionAuditDetails = count($actionAuditRows) === 1
            ? json_decode((string) ($actionAuditRows[0]['details_json'] ?? ''), true)
            : null;
        test_assert(
            is_array($actionAuditDetails)
                && (int) ($actionAuditRows[0]['actor_user_id'] ?? 0) === 1
                && in_array('actions', $actionAuditDetails['changed_fields'] ?? array(), true)
                && ($actionAuditDetails['actions']['source'] ?? '') === 'manual'
                && in_array('smiling', $actionAuditDetails['actions']['after'] ?? array(), true)
                && in_array('praying', $actionAuditDetails['actions']['after'] ?? array(), true)
                && is_array($actionAuditDetails['actions']['before_nodes'] ?? null)
                && is_array($actionAuditDetails['actions']['after_nodes'] ?? null),
            'manual action edit should audit labels/nodes as source=manual, got '
                . var_export(array($actionAuditRows, $actionAuditDetails), true)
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

        // The edited action stored the node referenced by hmcc_action_label.node_ref,
        // whose node name ('Smiling Display ...') differs from the label.
        $smilingNodeId = (int) ($actionLabelNodes['smiling'] ?? 0);
        $storedActionNodes = array_map('intval', get_resource_nodes($ref, $fieldRef, false));
        test_assert(
            $smilingNodeId > 0 && in_array($smilingNodeId, $storedActionNodes, true),
            'smiling edit should store the node referenced by hmcc_action_label.node_ref'
        );

        // A node_ref pointing at a node outside the configured action field is
        // treated as unavailable (no name fallback) for both edit and search.
        $otherFieldNode = (int) ps_value(
            'SELECT ref AS value FROM node WHERE resource_type_field <> ? LIMIT 1',
            array('i', $fieldRef),
            0
        );
        test_assert($otherFieldNode > 0, 'test should find a node outside the action field');
        ps_query(
            "UPDATE hmcc_action_label SET node_ref = ? WHERE label = 'praying'",
            array('i', $otherFieldNode)
        );
        $unavailableAction = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('actions' => array('praying')),
        ));
        test_assert(
            is_array($unavailableAction)
                && ($unavailableAction['ok'] ?? null) === false
                && ($unavailableAction['status'] ?? null) === 400
                && ($unavailableAction['error']['code'] ?? null) === 'action_label_unavailable',
            'node_ref outside the configured action field should be rejected with 400 action_label_unavailable, got '
                . var_export($unavailableAction, true)
        );
        $unavailableSearch = \Hmcc\Library::search(array('q' => $token, 'action' => 'praying'), 1, 10);
        test_assert(
            (int) ($unavailableSearch['total'] ?? -1) === 0,
            'action search must not match when the label node_ref is invalid'
        );
        ps_query(
            "UPDATE hmcc_action_label SET node_ref = ? WHERE label = 'praying'",
            array('i', (int) $actionLabelNodes['praying'])
        );
        $restoredPrayingSearch = \Hmcc\Library::search(array('q' => $token, 'action' => 'praying'), 1, 10);
        test_assert(
            in_array((int) $ref, array_column($restoredPrayingSearch['items'] ?? array(), 'ref'), true),
            'restored node_ref should make action search match again'
        );

        // ------------------------------------------------------------------
        // 3a. People default text field (29): read, filter, edit, clear.
        // ------------------------------------------------------------------
        $alice = 'Alice ' . $token;
        $bob = 'Bob ' . $token;
        $peopleEdit = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('people' => array($bob, $alice)),
        ));
        $expectedPeople = array($alice, $bob);
        sort($expectedPeople, SORT_STRING);
        test_assert(
            is_array($peopleEdit)
                && ($peopleEdit['ok'] ?? null) === true
                && ($peopleEdit['data']['people'] ?? null) === $expectedPeople,
            'admin should edit people on the default text field, got ' . var_export($peopleEdit, true)
        );
        $freshPeopleAsset = \Hmcc\Library::asset($ref);
        test_assert(
            ($freshPeopleAsset['people'] ?? null) === $expectedPeople,
            'edited people should persist in asset(), got ' . var_export($freshPeopleAsset['people'] ?? null, true)
        );
        $peopleAuditRows = ps_query(
            "SELECT * FROM hmcc_audit
              WHERE action = 'item.manual_metadata' AND object_type = 'resource' AND object_id = ?
              ORDER BY id DESC LIMIT 1",
            array('i', $ref)
        );
        $peopleAuditDetails = count($peopleAuditRows) === 1
            ? json_decode((string) ($peopleAuditRows[0]['details_json'] ?? ''), true)
            : null;
        test_assert(
            is_array($peopleAuditDetails)
                && in_array('people', $peopleAuditDetails['changed_fields'] ?? array(), true)
                && ($peopleAuditDetails['people']['after'] ?? null) === $expectedPeople
                && is_array($peopleAuditDetails['people']['before'] ?? null),
            'manual people edit should append item.manual_metadata audit with before/after, got '
                . var_export(array($peopleAuditRows, $peopleAuditDetails), true)
        );
        $aliceSearch = \Hmcc\Library::search(array('person' => $alice), 1, 10);
        $aliceItem = null;
        foreach ($aliceSearch['items'] ?? array() as $item) {
            if ((int) ($item['ref'] ?? 0) === (int) $ref) {
                $aliceItem = $item;
            }
        }
        test_assert(
            (int) ($aliceSearch['total'] ?? -1) === 1
                && $aliceItem !== null
                && ($aliceItem['people'] ?? null) === $expectedPeople,
            'person filter should match the text-field person and return people, got '
                . var_export($aliceSearch, true)
        );
        $bobSearch = \Hmcc\Library::search(array('q' => $token, 'person' => $bob), 1, 10);
        test_assert(
            in_array((int) $ref, array_column($bobSearch['items'] ?? array(), 'ref'), true),
            'person filter should match any comma-separated person name'
        );
        $missingPersonSearch = \Hmcc\Library::search(array('person' => 'Nobody ' . $token), 1, 10);
        test_assert(
            (int) ($missingPersonSearch['total'] ?? -1) === 0,
            'unknown person filter should return no results'
        );
        $peopleClear = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('people' => array()),
        ));
        test_assert(
            is_array($peopleClear)
                && ($peopleClear['ok'] ?? null) === true
                && ($peopleClear['data']['people'] ?? null) === array(),
            'empty people list should clear text-field people, got ' . var_export($peopleClear, true)
        );
        $afterClearSearch = \Hmcc\Library::search(array('person' => $alice), 1, 10);
        test_assert(
            (int) ($afterClearSearch['total'] ?? -1) === 0,
            'cleared people should no longer match person filter'
        );
        $badPeopleShape = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('people' => 'not-a-list'),
        ));
        test_assert(
            is_array($badPeopleShape)
                && ($badPeopleShape['ok'] ?? null) === false
                && ($badPeopleShape['status'] ?? null) === 400
                && ($badPeopleShape['error']['code'] ?? null) === 'invalid_people',
            'non-list people should be rejected with 400 invalid_people, got '
                . var_export($badPeopleShape, true)
        );
        $badPeopleName = \Hmcc\Api::handle('library.update_meta', array(
            'ref' => $ref,
            'csrf_token' => $adminToken,
            'patch' => array('people' => array('   ')),
        ));
        test_assert(
            is_array($badPeopleName)
                && ($badPeopleName['ok'] ?? null) === false
                && ($badPeopleName['status'] ?? null) === 400
                && ($badPeopleName['error']['code'] ?? null) === 'invalid_people',
            'blank person name should be rejected with 400 invalid_people, got '
                . var_export($badPeopleName, true)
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
        // 3b. Event fixtures: hmcc_event/hmcc_item search filter and name.
        // ------------------------------------------------------------------
        $eventDate = date('Y-m-d');
        $eventName = 'HMCC Test Event ' . $token;
        $eventSlug = 'hmcc-test-' . strtolower($token);
        ps_query(
            'INSERT INTO hmcc_event (event_date, display_name, event_slug, library_workspace_id, timezone)
             VALUES (?, ?, ?, ?, ?)',
            array('s', $eventDate, 's', $eventName, 's', $eventSlug, 'i', 0, 's', 'Asia/Hong_Kong')
        );
        $eventId = (int) sql_insert_id();
        $fixtures['event'] = $eventId;
        test_assert($eventId > 0, 'test hmcc_event fixture should be created');
        ps_query(
            'INSERT INTO hmcc_item
                (resource_id, event_id, batch_id, original_filename, file_sha256, analysis_state, review_state, deferred)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            array(
                'i', $ref,
                'i', $eventId,
                'i', 0,
                's', 'hmcc-test-' . strtolower($token) . '.jpg',
                's', hash('sha256', $token),
                's', 'ready',
                's', 'keep',
                'i', 0,
            )
        );
        $eventSearch = \Hmcc\Library::search(array('event_id' => $eventId), 1, 10);
        $eventItem = null;
        foreach ($eventSearch['items'] ?? array() as $item) {
            if ((int) ($item['ref'] ?? 0) === (int) $ref) {
                $eventItem = $item;
            }
        }
        test_assert(
            (int) ($eventSearch['total'] ?? -1) === 1
                && $eventItem !== null
                && (int) ($eventItem['event_id'] ?? 0) === $eventId,
            'event_id filter should return only the fixture event resource, got '
                . var_export($eventSearch, true)
        );
        $unknownEventSearch = \Hmcc\Library::search(array('event_id' => 999999), 1, 10);
        test_assert(
            (int) ($unknownEventSearch['total'] ?? -1) === 0
                && ($unknownEventSearch['items'] ?? null) === array(),
            'unknown event_id should return empty results'
        );
        $eventAssetEnv = \Hmcc\Api::handle('library.asset', array('ref' => $ref));
        test_assert(
            ($eventAssetEnv['ok'] ?? null) === true
                && ($eventAssetEnv['data']['event_name'] ?? null) === $eventName,
            'asset event_name should reflect hmcc_item/hmcc_event fixture, got '
                . var_export($eventAssetEnv, true)
        );

        // ------------------------------------------------------------------
        // 3c. Hidden _Review/_Quarantine collections are excluded from search
        //     (bounded SQL predicates) and return 403 from library.asset.
        // ------------------------------------------------------------------
        $hiddenIds = array();
        foreach (array('_Review', '_Quarantine') as $hiddenName) {
            $existingCollection = (int) ps_value(
                'SELECT ref AS value FROM collection WHERE name = ? LIMIT 1',
                array('s', $hiddenName),
                0
            );
            if ($existingCollection > 0) {
                $hiddenIds[$hiddenName] = $existingCollection;
            } else {
                ps_query(
                    'INSERT INTO collection (name, user, created, public, allow_changes, cant_delete, type)
                     VALUES (?, 1, NOW(), 0, 0, 0, 0)',
                    array('s', $hiddenName)
                );
                $hiddenIds[$hiddenName] = (int) sql_insert_id();
                $fixtures['hidden_created'][$hiddenName] = true;
            }
            $fixtures['hidden_collections'][$hiddenName] = $hiddenIds[$hiddenName];
            test_assert($hiddenIds[$hiddenName] > 0, "hidden collection fixture '$hiddenName' should exist");
        }
        foreach (array('_Review', '_Quarantine') as $hiddenName) {
            $hiddenCollectionId = $hiddenIds[$hiddenName];
            ps_query(
                'DELETE FROM collection_resource WHERE resource = ? AND collection IN (?, ?)',
                array('i', $ref, 'i', $hiddenIds['_Review'], 'i', $hiddenIds['_Quarantine'])
            );
            ps_query(
                'INSERT INTO collection_resource (collection, resource) VALUES (?, ?)',
                array('i', $hiddenCollectionId, 'i', $ref)
            );
            $hiddenSearch = \Hmcc\Library::search(array('q' => $token), 1, 10);
            test_assert(
                (int) ($hiddenSearch['total'] ?? -1) === 0
                    && !in_array((int) $ref, array_column($hiddenSearch['items'] ?? array(), 'ref'), true),
                "resource in $hiddenName must be absent from library.search, got "
                    . var_export($hiddenSearch, true)
            );
            $hiddenAssetEnv = \Hmcc\Api::handle('library.asset', array('ref' => $ref));
            test_assert(
                is_array($hiddenAssetEnv)
                    && ($hiddenAssetEnv['ok'] ?? null) === false
                    && ($hiddenAssetEnv['status'] ?? null) === 403
                    && ($hiddenAssetEnv['error']['code'] ?? null) === 'forbidden',
                "resource in $hiddenName must return 403 from library.asset, got "
                    . var_export($hiddenAssetEnv, true)
            );
        }
        ps_query(
            'DELETE FROM collection_resource WHERE resource = ? AND collection IN (?, ?)',
            array('i', $ref, 'i', $hiddenIds['_Review'], 'i', $hiddenIds['_Quarantine'])
        );
        $visibleAgain = \Hmcc\Library::search(array('q' => $token), 1, 10);
        test_assert(
            in_array((int) $ref, array_column($visibleAgain['items'] ?? array(), 'ref'), true),
            'resource should be visible again after leaving hidden collections'
        );
        $visibleAssetAgain = \Hmcc\Api::handle('library.asset', array('ref' => $ref));
        test_assert(
            ($visibleAssetAgain['ok'] ?? null) === true,
            'resource asset should be readable again after leaving hidden collections'
        );
        $hiddenPagination1 = \Hmcc\Library::search(array(), 1, 5);
        $hiddenPagination2 = \Hmcc\Library::search(array(), 2, 5);
        test_assert(
            count($hiddenPagination1['items'] ?? array()) === 5
                && count($hiddenPagination2['items'] ?? array()) === 5
                && count(array_intersect(
                    array_column($hiddenPagination1['items'] ?? array(), 'ref'),
                    array_column($hiddenPagination2['items'] ?? array(), 'ref')
                )) === 0
                && (int) ($hiddenPagination1['total'] ?? -1) === (int) ($hiddenPagination2['total'] ?? -2)
                && (int) ($hiddenPagination1['total'] ?? 0) > 5,
            'pagination with hidden collections present should stay bounded and distinct'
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

    $resourceRef = (int) ($fixtures['resource'] ?? 0);
    $eventId = (int) ($fixtures['event'] ?? 0);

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

    // Delete event/item fixtures.
    if ($resourceRef > 0) {
        ps_query('DELETE FROM hmcc_item WHERE resource_id = ?', array('i', $resourceRef));
    }
    if ($eventId > 0) {
        ps_query('DELETE FROM hmcc_item WHERE event_id = ?', array('i', $eventId));
        ps_query('DELETE FROM hmcc_event WHERE id = ?', array('i', $eventId));
    }

    // Remove hidden-collection fixture links; only delete collections created
    // by this test (pre-existing _Review/_Quarantine collections stay).
    if ($resourceRef > 0) {
        foreach (($fixtures['hidden_collections'] ?? array()) as $collectionId) {
            $collectionId = (int) $collectionId;
            if ($collectionId > 0) {
                ps_query(
                    'DELETE FROM collection_resource WHERE collection = ? AND resource = ?',
                    array('i', $collectionId, 'i', $resourceRef)
                );
            }
        }
    }
    foreach (($fixtures['hidden_created'] ?? array()) as $hiddenName => $created) {
        if ($created && isset($fixtures['hidden_collections'][$hiddenName])) {
            $collectionId = (int) $fixtures['hidden_collections'][$hiddenName];
            ps_query('DELETE FROM collection_resource WHERE collection = ?', array('i', $collectionId));
            ps_query('DELETE FROM collection WHERE ref = ?', array('i', $collectionId));
        }
    }

    // Delete the test resource (nodes, data, custom access, collection links, keywords).
    if ($resourceRef > 0) {
        ps_query('DELETE FROM resource_custom_access WHERE resource = ?', array('i', $resourceRef));
        delete_resource($resourceRef);
        // Fallbacks in case core delete_resource skipped an entry.
        ps_query('DELETE FROM resource_custom_access WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource_node WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource_data WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource_keyword WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM collection_resource WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource_log WHERE resource = ?', array('i', $resourceRef));
        ps_query('DELETE FROM hmcc_item WHERE resource_id = ?', array('i', $resourceRef));
        ps_query('DELETE FROM resource WHERE ref = ?', array('i', $resourceRef));
    }

    // Delete person-field text nodes created by this test.
    $personField = (int) ($fixtures['person_field'] ?? 0);
    $personBaseline = array_map('intval', $fixtures['person_node_baseline'] ?? array());
    if ($personField > 0) {
        $personNodes = array_map(
            'intval',
            ps_array('SELECT ref AS value FROM node WHERE resource_type_field = ?', array('i', $personField))
        );
        $newPersonNodes = array_values(array_diff($personNodes, $personBaseline));
        foreach (array_chunk($newPersonNodes, 200) as $chunk) {
            if (empty($chunk)) {
                continue;
            }
            ps_query(
                'DELETE FROM resource_node WHERE node IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
            ps_query(
                'DELETE FROM node_keyword WHERE node IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
            ps_query(
                'DELETE FROM node WHERE ref IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
        }
    }

    // Delete title-field nodes created by this test.
    $titleField = (int) ($fixtures['title_field'] ?? 0);
    $titleBaseline = array_map('intval', $fixtures['title_node_baseline'] ?? array());
    if ($titleField > 0) {
        $titleNodes = array_map(
            'intval',
            ps_array('SELECT ref AS value FROM node WHERE resource_type_field = ?', array('i', $titleField))
        );
        $newTitleNodes = array_values(array_diff($titleNodes, $titleBaseline));
        foreach (array_chunk($newTitleNodes, 200) as $chunk) {
            if (empty($chunk)) {
                continue;
            }
            ps_query(
                'DELETE FROM resource_node WHERE node IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
            ps_query(
                'DELETE FROM node_keyword WHERE node IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
            ps_query(
                'DELETE FROM node WHERE ref IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
        }
    }

    // Delete the test Dynamic Keywords List field and its nodes.
    $fieldRef = (int) ($fixtures['field'] ?? 0);
    if ($fieldRef > 0) {
        $fieldNodes = array_map(
            'intval',
            ps_array('SELECT ref AS value FROM node WHERE resource_type_field = ?', array('i', $fieldRef))
        );
        ps_query('DELETE FROM resource_keyword WHERE resource_type_field = ?', array('i', $fieldRef));
        foreach (array_chunk($fieldNodes, 200) as $chunk) {
            if (empty($chunk)) {
                continue;
            }
            ps_query(
                'DELETE FROM resource_node WHERE node IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
            ps_query(
                'DELETE FROM node_keyword WHERE node IN (' . ps_param_insert(count($chunk)) . ')',
                ps_param_fill($chunk, 'i')
            );
        }
        delete_resource_type_field($fieldRef);
        ps_query('DELETE FROM resource_type_field_resource_type WHERE resource_type_field = ?', array('i', $fieldRef));
        ps_query('DELETE FROM node WHERE resource_type_field = ?', array('i', $fieldRef));
        ps_query('DELETE FROM resource_type_field WHERE ref = ?', array('i', $fieldRef));
    }

    // Delete keywords created by this test that are no longer referenced.
    $keywordMax = (int) ($fixtures['keyword_max'] ?? 0);
    if ($keywordMax > 0) {
        ps_query(
            'DELETE FROM keyword
              WHERE ref > ?
                AND ref NOT IN (SELECT keyword FROM node_keyword)
                AND ref NOT IN (SELECT keyword FROM resource_keyword)',
            array('i', $keywordMax)
        );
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

    // Delete manual-metadata audit rows created by this test only (R17).
    if (array_key_exists('audit_max', $fixtures)) {
        ps_query(
            'DELETE FROM hmcc_audit WHERE id > ? AND object_type = ? AND object_id > 0',
            array('i', (int) $fixtures['audit_max'], 's', 'resource')
        );
    }

    $GLOBALS['get_resource_data_cache'] = array();
    $GLOBALS['resource_access_cache'] = array();
    clear_query_cache('schema');
    clear_query_cache('plugins');
    setup_user(get_user(1));
}
