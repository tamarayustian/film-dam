<?php
/**
 * Task 4 — Review setup/mapping tests.
 *
 * Verifies Hmcc\Review\Setup::ensureStructure():
 *  - requires hmcc_manage_events (reviewer/viewer denied)
 *  - validates configured person field + Dynamic Keywords List action field
 *  - finds/creates Library, _Review, _Quarantine under the workspace
 *  - applies private collection ACLs (Library for viewers, hidden collections
 *    only for FILM roles) and seeds action-label node_refs
 *  - persists collection/workspace IDs into plugin config
 *  - is idempotent on repeat calls
 *
 * Uses a disposable workspace/action field/test groups and restores the demo
 * baseline in a finally block.
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function test_reviewsetup()
{
    hmcc_review_test_require('include/Review/Setup.php');
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Library.php';

    $token = 'RSET' . strtoupper(bin2hex(random_bytes(4)));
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

        // Fixtures: disposable workspace + role groups/users.
        $workspaceId = hmcc_review_test_create_collection('HMCC Setup Workspace ' . $token, 1);
        $fixtures['collections'][] = $workspaceId;
        test_assert($workspaceId > 0, 'disposable workspace collection should be created');

        $leadGroup = hmcc_review_test_create_group('HMCC Lead ' . $token, 'hmcc_manage_events,hmcc_review');
        $reviewerGroup = hmcc_review_test_create_group('HMCC Reviewer ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC Viewer ' . $token, 's');
        $vOnlyGroup = hmcc_review_test_create_group('HMCC VOnly ' . $token, 's,v');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup, $viewerGroup, $vOnlyGroup);

        $leadUser = hmcc_review_test_create_user('hmcc_lead_' . strtolower($token), $leadGroup, 'HMCC Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_reviewer_' . strtolower($token), $reviewerGroup, 'HMCC Reviewer');
        $viewerUser = hmcc_review_test_create_user('hmcc_viewer_' . strtolower($token), $viewerGroup, 'HMCC Viewer');
        $fixtures['users'] = array($leadUser, $reviewerUser, $viewerUser);
        test_assert($leadUser > 0 && $reviewerUser > 0 && $viewerUser > 0, 'test users should be created');

        // 1. Default action field is unconfigured (0) -> clear failure, no collections created.
        hmcc_review_test_set_config(array(
            'hmcc_person_field' => 29,
            'hmcc_action_field' => 0,
            'hmcc_library_workspace_id' => 0,
            'hmcc_library_collection_id' => 0,
            'hmcc_staging_collection_id' => 0,
            'hmcc_quarantine_collection_id' => 0,
        ));

        setup_user(get_user($leadUser));
        test_assert(\Hmcc\Auth::can('hmcc_manage_events'), 'lead fixture should hold hmcc_manage_events');
        hmcc_review_test_expect_error(
            static function () use ($workspaceId): void {
                \Hmcc\Review\Setup::ensureStructure($workspaceId);
            },
            'unconfigured action field setup',
            400,
            'action_field_unavailable'
        );
        $childrenAfterFail = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM collection WHERE parent = ? AND name IN ('Library','_Review','_Quarantine')",
            array('i', $workspaceId),
            0
        );
        test_assert($childrenAfterFail === 0, 'failed setup must not create partial collections, found ' . $childrenAfterFail);

        // 2. Create a real Dynamic Keywords List action field and configure it.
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

        // 3. Reviewer (no hmcc_manage_events) is denied.
        setup_user(get_user($reviewerUser));
        hmcc_review_test_expect_error(
            static function () use ($workspaceId): void {
                \Hmcc\Review\Setup::ensureStructure($workspaceId);
            },
            'reviewer setup permission',
            403,
            'forbidden'
        );

        // 4. Invalid person field fails clearly.
        setup_user(get_user($leadUser));
        hmcc_review_test_set_config(array('hmcc_person_field' => 999999));
        hmcc_review_test_expect_error(
            static function () use ($workspaceId): void {
                \Hmcc\Review\Setup::ensureStructure($workspaceId);
            },
            'missing person field setup',
            400,
            'person_field_unavailable'
        );
        hmcc_review_test_set_config(array('hmcc_person_field' => 29));

        // Invalid action field type (field 29 is a text field, not Dynamic Keywords List).
        hmcc_review_test_set_config(array('hmcc_action_field' => 29));
        hmcc_review_test_expect_error(
            static function () use ($workspaceId): void {
                \Hmcc\Review\Setup::ensureStructure($workspaceId);
            },
            'non-keyword action field setup',
            400,
            'action_field_unavailable'
        );
        hmcc_review_test_set_config(array('hmcc_action_field' => $actionField));

        // Missing workspace fails clearly.
        hmcc_review_test_expect_error(
            static function (): void {
                \Hmcc\Review\Setup::ensureStructure(999999);
            },
            'missing workspace setup',
            404,
            'workspace_not_found'
        );

        // 5. Successful setup as a FILM lead (hmcc_manage_events capability, not admin).
        setup_user(get_user($leadUser));
        $result = \Hmcc\Review\Setup::ensureStructure($workspaceId);
        foreach (array('library_id', 'review_id', 'quarantine_id') as $key) {
            test_assert(
                isset($result[$key]) && is_int($result[$key]) && $result[$key] > 0,
                "ensureStructure result should include positive int $key, got " . var_export($result, true)
            );
        }
        $libraryId = (int) ($result['library_id'] ?? 0);
        $reviewId = (int) ($result['review_id'] ?? 0);
        $quarantineId = (int) ($result['quarantine_id'] ?? 0);
        test_assert(
            count(array_unique(array($workspaceId, $libraryId, $reviewId, $quarantineId))) === 4,
            'workspace and child collections must be distinct'
        );
        $fixtures['collections'][] = $libraryId;
        $fixtures['collections'][] = $reviewId;
        $fixtures['collections'][] = $quarantineId;

        foreach (array(
            'library_id' => array($libraryId, 'Library'),
            'review_id' => array($reviewId, '_Review'),
            'quarantine_id' => array($quarantineId, '_Quarantine'),
        ) as $key => $info) {
            $collection = get_collection($info[0], true);
            test_assert(
                is_array($collection) && ($collection['name'] ?? '') === $info[1],
                "ensureStructure $key should point to a collection named {$info[1]}, got " . var_export($collection, true)
            );
            test_assert(
                is_array($collection)
                    && (int) ($collection['parent'] ?? 0) === $workspaceId
                    && (int) ($collection['type'] ?? -1) === COLLECTION_TYPE_STANDARD,
                "ensureStructure $key should be a standard child of workspace $workspaceId"
            );
            test_assert(
                is_array($collection) && (int) ($collection['public'] ?? -1) === 0,
                "ensureStructure $key must not be public"
            );
        }

        // Config persistence (spec §5.8).
        $stored = get_plugin_config('hmcc_workspace');
        test_assert(is_array($stored), 'plugin config should be stored as an array');
        $stored = is_array($stored) ? $stored : array();
        test_assert(
            (int) ($stored['hmcc_library_workspace_id'] ?? 0) === $workspaceId
                && (int) ($stored['hmcc_library_collection_id'] ?? 0) === $libraryId
                && (int) ($stored['hmcc_staging_collection_id'] ?? 0) === $reviewId
                && (int) ($stored['hmcc_quarantine_collection_id'] ?? 0) === $quarantineId,
            'setup should persist workspace/collection IDs into plugin config, got ' . var_export($stored, true)
        );
        test_assert(
            \Hmcc\Library::configInt('hmcc_library_collection_id', 0) === $libraryId
                && \Hmcc\Library::configInt('hmcc_staging_collection_id', 0) === $reviewId
                && \Hmcc\Library::configInt('hmcc_quarantine_collection_id', 0) === $quarantineId,
            'Library::configInt should resolve the persisted collection IDs'
        );

        // ACLs: usergroup_collection attachments.
        $attachedGroups = static function (int $collectionId): array {
            $rows = ps_query(
                'SELECT usergroup FROM usergroup_collection WHERE collection = ?',
                array('i', $collectionId)
            );
            return array_map('intval', array_column($rows, 'usergroup'));
        };
        $adminGroup = (int) (get_user(1)['usergroup'] ?? 0);
        $libraryGroups = $attachedGroups($libraryId);
        $reviewGroups = $attachedGroups($reviewId);
        $quarantineGroups = $attachedGroups($quarantineId);

        test_assert(
            in_array($viewerGroup, $libraryGroups, true)
                && in_array($vOnlyGroup, $libraryGroups, true)
                && in_array($reviewerGroup, $libraryGroups, true)
                && in_array($leadGroup, $libraryGroups, true),
            'Library collection should be shared with library viewers, reviewers and leads, got ' . json_encode($libraryGroups)
        );
        test_assert(
            in_array($reviewerGroup, $reviewGroups, true)
                && in_array($leadGroup, $reviewGroups, true)
                && in_array($adminGroup, $reviewGroups, true)
                && !in_array($viewerGroup, $reviewGroups, true)
                && !in_array($vOnlyGroup, $reviewGroups, true),
            '_Review should be restricted to reviewer/lead/admin(a) groups and exclude v-only viewers, got ' . json_encode($reviewGroups)
        );
        test_assert(
            in_array($leadGroup, $quarantineGroups, true)
                && in_array($adminGroup, $quarantineGroups, true)
                && !in_array($reviewerGroup, $quarantineGroups, true)
                && !in_array($viewerGroup, $quarantineGroups, true)
                && !in_array($vOnlyGroup, $quarantineGroups, true),
            '_Quarantine should be restricted to lead/admin(a) groups and exclude v-only viewers, got ' . json_encode($quarantineGroups)
        );
        test_assert(
            !in_array($viewerGroup, $reviewGroups, true)
                && !in_array($viewerGroup, $quarantineGroups, true)
                && !in_array($vOnlyGroup, $reviewGroups, true)
                && !in_array($vOnlyGroup, $quarantineGroups, true),
            'general and v-only viewers must not inherit access to hidden review/quarantine collections'
        );

        // Action labels mapped to nodes in the configured field.
        $labelRows = ps_query('SELECT label, node_ref FROM hmcc_action_label ORDER BY label', array());
        test_assert(count($labelRows) === 10, 'expected ten action labels');
        foreach ($labelRows as $row) {
            $label = (string) $row['label'];
            $nodeRef = $row['node_ref'] === null ? 0 : (int) $row['node_ref'];
            test_assert($nodeRef > 0, "action label '$label' should have a node_ref after setup");
            if ($nodeRef > 0) {
                $node = ps_query(
                    'SELECT ref, name, resource_type_field FROM node WHERE ref = ?',
                    array('i', $nodeRef)
                );
                test_assert(
                    count($node) === 1
                        && (int) $node[0]['resource_type_field'] === $actionField
                        && (string) $node[0]['name'] === $label,
                    "action label '$label' node_ref $nodeRef should point to a node in field $actionField named '$label'"
                );
            }
        }

        // 6. Idempotence: repeat setup returns same IDs and creates no duplicates.
        $collectionCountBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM collection', array(), 0);
        $nodeCountBefore = (int) ps_value('SELECT COUNT(*) AS `value` FROM node', array(), 0);
        setup_user(get_user(1));
        $second = \Hmcc\Review\Setup::ensureStructure($workspaceId);
        test_assert(
            (int) ($second['library_id'] ?? 0) === $libraryId
                && (int) ($second['review_id'] ?? 0) === $reviewId
                && (int) ($second['quarantine_id'] ?? 0) === $quarantineId,
            'repeat setup should return the same collection IDs, got ' . var_export($second, true)
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM collection', array(), 0) === $collectionCountBefore
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM node', array(), 0) === $nodeCountBefore,
            'repeat setup must not create duplicate collections or action nodes'
        );
        $childrenCount = (int) ps_value(
            "SELECT COUNT(*) AS `value` FROM collection WHERE parent = ? AND name IN ('Library','_Review','_Quarantine')",
            array('i', $workspaceId),
            0
        );
        test_assert($childrenCount === 3, 'workspace should contain exactly three setup collections, found ' . $childrenCount);
    } finally {
        hmcc_review_test_cleanup($fixtures, $configSnapshot);
    }
}
