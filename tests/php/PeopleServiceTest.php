<?php
/**
 * Task 11 — human-approved People/face grouping service tests.
 *
 * Covers PeopleService node-backed field 29 writes via core node functions,
 * resource_face.node updates, permissions, audit, confirm/assign/merge/split/
 * rename/ignore, idempotency/conflicts, listPeople/listSuggestions, asset
 * face_observations summary, face crop, API envelopes and the text-field
 * fallback (demo default field 29).
 *
 * Disposable fixtures only: a temporary Dynamic Keywords List person field,
 * test resources/official resource_face rows, observations/clusters, users,
 * groups and config overrides; everything is restored in finally.
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function hmcc_people_test_blob(): string
{
    return pack('g*', ...array_fill(0, 512, 0.0441941738));
}

function hmcc_people_test_add_resource_face(int $resourceId, string $bbox = '[10,10,50,50]', float $score = 0.91): int
{
    ps_query(
        "INSERT INTO resource_face (resource, bbox, det_score, vector_blob, created) VALUES (?, ?, ?, UNHEX(?), NOW())",
        array('i', $resourceId, 's', $bbox, 'd', $score, 's', bin2hex(hmcc_people_test_blob()))
    );
    return (int) sql_insert_id();
}

function hmcc_people_test_add_observation(
    int $resourceId,
    ?int $sourceRef,
    string $source = 'resource_face',
    ?float $frameTime = null,
    string $bbox = '[10,10,50,50]',
    float $score = 0.91
): int {
    if ($source === 'resource_face' && $sourceRef !== null) {
        ps_query(
            "INSERT INTO hmcc_face_observation
                (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, embedding_blob, model, created_at)
             VALUES (?, 'resource_face', ?, NULL, ?, ?, UNHEX(?), 'official:insightface', NOW())",
            array('i', $resourceId, 'i', $sourceRef, 's', $bbox, 'd', $score, 's', bin2hex(hmcc_people_test_blob()))
        );
    } elseif ($source === 'resource_face') {
        ps_query(
            "INSERT INTO hmcc_face_observation
                (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, embedding_blob, model, created_at)
             VALUES (?, 'resource_face', NULL, NULL, ?, ?, UNHEX(?), 'local:insightface', NOW())",
            array('i', $resourceId, 's', $bbox, 'd', $score, 's', bin2hex(hmcc_people_test_blob()))
        );
    } else {
        ps_query(
            "INSERT INTO hmcc_face_observation
                (resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score, embedding_blob, model, created_at)
             VALUES (?, 'video_frame', NULL, ?, ?, ?, UNHEX(?), 'local:insightface', NOW())",
            array('i', $resourceId, 'd', $frameTime, 's', $bbox, 'd', $score, 's', bin2hex(hmcc_people_test_blob()))
        );
    }
    return (int) sql_insert_id();
}

function hmcc_people_test_add_cluster(string $status = 'candidate', ?int $suggestedPersonId = null, ?int $personId = null): int
{
    ps_query(
        "INSERT INTO hmcc_face_cluster (run_id, status, suggested_person_id, person_id, created_at, updated_at)
         VALUES (NULL, ?, ?, ?, NOW(), NOW())",
        array('s', $status, 'i', $suggestedPersonId, 'i', $personId)
    );
    return (int) sql_insert_id();
}

function hmcc_people_test_add_member(int $clusterId, int $observationId, int $resourceId, float $similarity = 0.8): void
{
    ps_query(
        "INSERT INTO hmcc_face_cluster_member (cluster_id, observation_id, resource_id, similarity_score, is_reference)
         VALUES (?, ?, ?, ?, 0)",
        array('i', $clusterId, 'i', $observationId, 'i', $resourceId, 'd', $similarity)
    );
}

function hmcc_people_test_audit_count(?string $action = null): int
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

function hmcc_people_test_person(int $id): ?array
{
    $rows = ps_query('SELECT * FROM hmcc_person WHERE id = ?', array('i', $id));
    return count($rows) > 0 ? $rows[0] : null;
}

function hmcc_people_test_cluster(int $id): ?array
{
    $rows = ps_query('SELECT * FROM hmcc_face_cluster WHERE id = ?', array('i', $id));
    return count($rows) > 0 ? $rows[0] : null;
}

function hmcc_people_test_resource_nodes(int $resourceId, int $fieldId): array
{
    return array_values(array_map('intval', get_resource_nodes($resourceId, $fieldId, false)));
}

function hmcc_people_test_resource_people(int $resourceId): array
{
    $asset = \Hmcc\Library::asset($resourceId);
    return $asset['people'] ?? array();
}

function hmcc_people_test_face_node(int $resourceFaceRef): ?int
{
    $val = ps_value(
        'SELECT node AS `value` FROM resource_face WHERE ref = ?',
        array('i', $resourceFaceRef),
        null
    );
    return $val === null || $val === '' ? null : (int) $val;
}

function test_peopleservice()
{
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Library.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/People/PeopleService.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/People/FaceObservationSync.php';
    include_plugin_config('hmcc_workspace');

    $token = 'PPL' . strtoupper(bin2hex(random_bytes(4)));
    $configSnapshot = hmcc_review_test_snapshot_config();
    $baselines = hmcc_review_test_baselines();
    $extraBaselines = array(
        'hmcc_person' => (int) ps_value('SELECT COALESCE(MAX(id),0) AS `value` FROM hmcc_person', array(), 0),
        'hmcc_face_observation' => (int) ps_value('SELECT COALESCE(MAX(id),0) AS `value` FROM hmcc_face_observation', array(), 0),
        'hmcc_face_cluster' => (int) ps_value('SELECT COALESCE(MAX(id),0) AS `value` FROM hmcc_face_cluster', array(), 0),
        'hmcc_audit' => (int) ps_value('SELECT COALESCE(MAX(id),0) AS `value` FROM hmcc_audit', array(), 0),
        'hmcc_job' => (int) ps_value('SELECT COALESCE(MAX(id),0) AS `value` FROM hmcc_job', array(), 0),
    );
    $labelBaseline = hmcc_review_test_capture_labels();
    $fixtures = array(
        'resources' => array(),
        'groups' => array(),
        'users' => array(),
        'field' => 0,
        'preview_files' => array(),
        'baselines' => $baselines,
        'extra' => $extraBaselines,
        'label_baseline' => $labelBaseline,
        'quarantine_collection_id' => 0,
        'quarantine_collection_created' => false,
        'quarantine_linked_resource' => 0,
    );

    try {
        // --- fixtures ------------------------------------------------------
        $personField = (int) create_resource_type_field(
            'HMCC Test People ' . $token,
            0,
            FIELD_TYPE_DYNAMIC_KEYWORDS_LIST,
            'hmccpeople' . strtolower($token)
        );
        test_assert($personField > 0, 'disposable Dynamic Keywords List person field should be created');
        $fixtures['field'] = $personField;
        hmcc_review_test_set_config(array(
            'hmcc_person_field' => $personField,
            'hmcc_action_field' => 0,
        ));

        $leadGroup = hmcc_review_test_create_group('HMCC People Lead ' . $token, 'hmcc_people_manage');
        $reviewerGroup = hmcc_review_test_create_group('HMCC People Reviewer ' . $token, 'hmcc_review');
        $viewerGroup = hmcc_review_test_create_group('HMCC People Viewer ' . $token, 's');
        $leadUser = hmcc_review_test_create_user('hmcc_ppl_lead_' . strtolower($token), $leadGroup, 'HMCC People Lead');
        $reviewerUser = hmcc_review_test_create_user('hmcc_ppl_rev_' . strtolower($token), $reviewerGroup, 'HMCC People Reviewer');
        $viewerUser = hmcc_review_test_create_user('hmcc_ppl_view_' . strtolower($token), $viewerGroup, 'HMCC People Viewer');
        $fixtures['groups'] = array($leadGroup, $reviewerGroup, $viewerGroup);
        $fixtures['users'] = array($leadUser, $reviewerUser, $viewerUser);

        $resourceRefs = array();
        foreach (array('A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L') as $label) {
            $ref = (int) create_resource(1, 0, 1, 'hmcc_people_test', 'jpg', false);
            test_assert($ref > 0, "people test resource $label should be created");
            $resourceRefs[$label] = $ref;
            $fixtures['resources'][] = $ref;
        }
        list($resA, $resB, $resC, $resD, $resE, $resF, $resG) = array(
            $resourceRefs['A'], $resourceRefs['B'], $resourceRefs['C'], $resourceRefs['D'],
            $resourceRefs['E'], $resourceRefs['F'], $resourceRefs['G'],
        );
        $resH = $resourceRefs['H'];
        $resI = $resourceRefs['I'];
        $resJ = $resourceRefs['J'];
        $resK = $resourceRefs['K'];
        $resL = $resourceRefs['L'];

        // Official resource_face fixtures for photo observations.
        $rfA1 = hmcc_people_test_add_resource_face($resA);
        $rfA2 = hmcc_people_test_add_resource_face($resA, '[60,10,95,55]');
        $rfA3 = hmcc_people_test_add_resource_face($resA, '[20,60,70,110]');
        $rfB1 = hmcc_people_test_add_resource_face($resB);
        $rfB2 = hmcc_people_test_add_resource_face($resB, '[60,10,95,55]');
        $rfC1 = hmcc_people_test_add_resource_face($resC);
        $rfC2 = hmcc_people_test_add_resource_face($resC, '[60,10,95,55]');
        $rfD1 = hmcc_people_test_add_resource_face($resD);
        $rfD2 = hmcc_people_test_add_resource_face($resD, '[60,10,95,55]');
        $rfD3 = hmcc_people_test_add_resource_face($resD, '[20,60,70,110]');
        $rfE1 = hmcc_people_test_add_resource_face($resE);
        $rfE2 = hmcc_people_test_add_resource_face($resE, '[60,10,95,55]');
        $rfE3 = hmcc_people_test_add_resource_face($resE, '[20,60,70,110]');

        $obsA1 = hmcc_people_test_add_observation($resA, $rfA1);
        $obsA2 = hmcc_people_test_add_observation($resA, $rfA2, 'resource_face', null, '[60,10,95,55]');
        $obsA3 = hmcc_people_test_add_observation($resA, $rfA3, 'resource_face', null, '[20,60,70,110]');
        $obsB1 = hmcc_people_test_add_observation($resB, $rfB1);
        $obsB2 = hmcc_people_test_add_observation($resB, $rfB2, 'resource_face', null, '[60,10,95,55]');
        $obsBV = hmcc_people_test_add_observation($resB, null, 'video_frame', 1.25);
        $obsC1 = hmcc_people_test_add_observation($resC, $rfC1);
        $obsC2 = hmcc_people_test_add_observation($resC, $rfC2, 'resource_face', null, '[60,10,95,55]');
        $obsD1 = hmcc_people_test_add_observation($resD, $rfD1);
        $obsD2 = hmcc_people_test_add_observation($resD, $rfD2, 'resource_face', null, '[60,10,95,55]');
        $obsD3 = hmcc_people_test_add_observation($resD, $rfD3, 'resource_face', null, '[20,60,70,110]');
        $obsE1 = hmcc_people_test_add_observation($resE, $rfE1);
        $obsE2 = hmcc_people_test_add_observation($resE, $rfE2, 'resource_face', null, '[60,10,95,55]');
        $obsE3 = hmcc_people_test_add_observation($resE, $rfE3, 'resource_face', null, '[20,60,70,110]');

        // Candidate cluster 1 spans resources A and B (incl. a video frame).
        $cluster1 = hmcc_people_test_add_cluster('candidate');
        foreach (array(array($obsA1, $resA), array($obsA2, $resA), array($obsB1, $resB), array($obsB2, $resB), array($obsBV, $resB)) as $pair) {
            hmcc_people_test_add_member($cluster1, $pair[0], $pair[1]);
        }
        // Candidate cluster 2 on C with a suggestion hint (Alice not created yet).
        $cluster2 = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($cluster2, $obsC1, $resC);
        // Candidate cluster 3 on D for ignore/target checks.
        $clusterD = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($clusterD, $obsD1, $resD);
        hmcc_people_test_add_member($clusterD, $obsD2, $resD);
        // Candidate cluster E -> Bob.
        $clusterE = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($clusterE, $obsE1, $resE);

        // Initially no confirmed people and candidate writes nothing to core.
        setup_user(get_user($leadUser));
        test_assert(\Hmcc\Auth::can('hmcc_people_manage'), 'lead fixture should hold hmcc_people_manage');
        test_assert(
            hmcc_people_test_resource_nodes($resA, $personField) === array()
                && hmcc_people_test_face_node($rfA1) === null,
            'candidate clusters must not write core person nodes or resource_face.node before confirmation'
        );
        $listedBefore = \Hmcc\People\PeopleService::listPeople();
        test_assert($listedBefore === array(), 'listPeople should be empty before any confirmation');
        $suggestionsBefore = \Hmcc\People\PeopleService::listSuggestions();
        test_assert(
            count($suggestionsBefore) === 4
                && in_array($cluster1, array_column($suggestionsBefore, 'id'), true),
            'listSuggestions should return candidate clusters, got ' . var_export($suggestionsBefore, true)
        );

        // --- permissions: viewer and reviewer denied reads + mutations ----
        foreach (array($viewerUser, $reviewerUser) as $deniedUser) {
            setup_user(get_user($deniedUser));
            hmcc_review_test_expect_error(
                static function (): void { \Hmcc\People\PeopleService::listPeople(); },
                'denied listPeople',
                403
            );
            hmcc_review_test_expect_error(
                static function (): void { \Hmcc\People\PeopleService::listSuggestions(); },
                'denied listSuggestions',
                403
            );
            hmcc_review_test_expect_error(
                static function () use ($cluster1, $deniedUser): void {
                    \Hmcc\People\PeopleService::confirmCluster($cluster1, 'Denied', null, $deniedUser);
                },
                'denied confirm',
                403
            );
            hmcc_review_test_expect_error(
                static function () use ($cluster1, $deniedUser): void {
                    \Hmcc\People\PeopleService::ignoreCluster($cluster1, $deniedUser);
                },
                'denied ignore',
                403
            );
            hmcc_review_test_expect_error(
                static function () use ($cluster1, $deniedUser): void {
                    \Hmcc\People\PeopleService::renamePerson(1, 'Denied', $deniedUser);
                },
                'denied rename',
                403
            );
        }
        // Lead fixture with mismatched actor ID is rejected server-side.
        setup_user(get_user($leadUser));
        hmcc_review_test_expect_error(
            static function () use ($cluster1, $viewerUser): void {
                \Hmcc\People\PeopleService::confirmCluster($cluster1, 'Spoof', null, $viewerUser);
            },
            'spoofed actor id',
            403
        );
        test_assert(
            hmcc_people_test_audit_count() === $extraBaselines['hmcc_audit']
                && hmcc_people_test_resource_nodes($resA, $personField) === array(),
            'denied calls must not write audit rows or person nodes'
        );

        // --- confirm cluster as new person (node-backed field) ------------
        $confirm = \Hmcc\People\PeopleService::confirmCluster($cluster1, 'Alice', null, $leadUser);
        $aliceId = (int) ($confirm['person']['id'] ?? 0);
        $aliceNode = (int) ($confirm['node_ref'] ?? 0);
        test_assert($aliceId > 0 && $aliceNode > 0, 'confirm should create person + node, got ' . var_export($confirm, true));
        $alice = hmcc_people_test_person($aliceId);
        test_assert(
            is_array($alice)
                && $alice['status'] === 'active'
                && (int) $alice['node_ref'] === $aliceNode
                && $alice['display_name'] === 'Alice',
            'hmcc_person should be active with node_ref, got ' . var_export($alice, true)
        );
        $cluster1Row = hmcc_people_test_cluster($cluster1);
        test_assert(
            is_array($cluster1Row)
                && $cluster1Row['status'] === 'confirmed'
                && (int) $cluster1Row['person_id'] === $aliceId
                && (int) $cluster1Row['confirmed_by'] === $leadUser
                && $cluster1Row['confirmed_at'] !== null,
            'cluster should be confirmed with person/actor/timestamp, got ' . var_export($cluster1Row, true)
        );
        foreach (array($resA, $resB) as $resourceId) {
            test_assert(
                in_array($aliceNode, hmcc_people_test_resource_nodes($resourceId, $personField), true),
                "resource $resourceId should receive person node"
            );
        }
        foreach (array($rfA1, $rfA2, $rfB1, $rfB2) as $rfRef) {
            test_assert(
                hmcc_people_test_face_node($rfRef) === $aliceNode,
                "official resource_face $rfRef should have node set to $aliceNode"
            );
        }
        $searchAlice = \Hmcc\Library::search(array('person' => 'Alice'), 1, 20);
        $searchAliceRefs = array_column($searchAlice['items'] ?? array(), 'ref');
        test_assert(
            in_array($resA, $searchAliceRefs, true) && in_array($resB, $searchAliceRefs, true),
            'confirmed person node should be searchable via Library person filter, got ' . var_export($searchAliceRefs, true)
        );
        $auditAfterConfirm = hmcc_people_test_audit_count('people.confirm_cluster');
        test_assert($auditAfterConfirm === 1, 'confirm should write one audit row, got ' . $auditAfterConfirm);
        $confirmAudit = ps_query(
            "SELECT * FROM hmcc_audit WHERE action = 'people.confirm_cluster' ORDER BY id DESC LIMIT 1",
            array()
        );
        $confirmDetails = json_decode((string) ($confirmAudit[0]['details_json'] ?? ''), true);
        test_assert(
            is_array($confirmDetails)
                && (int) ($confirmAudit[0]['actor_user_id'] ?? 0) === $leadUser
                && (int) ($confirmAudit[0]['object_id'] ?? 0) === $cluster1
                && ($confirmDetails['after']['name'] ?? null) === 'Alice'
                && in_array($resA, $confirmDetails['resources'] ?? array(), true),
            'confirm audit should record actor, action, object, name and resources, got '
                . var_export($confirmDetails, true)
        );
        // Other candidate clusters untouched by confirmation.
        test_assert(
            hmcc_people_test_cluster($cluster2)['status'] === 'candidate'
                && hmcc_people_test_cluster($clusterD)['status'] === 'candidate',
            'confirm must not modify other candidate clusters'
        );

        // Idempotent rerun (same existing person / same name) writes nothing.
        $auditBeforeRerun = hmcc_people_test_audit_count();
        $nodeCountBeforeRerun = count(hmcc_people_test_resource_nodes($resA, $personField));
        $rerun = \Hmcc\People\PeopleService::confirmCluster($cluster1, 'Alice', null, $leadUser);
        $rerunExisting = \Hmcc\People\PeopleService::confirmCluster($cluster1, '', $aliceId, $leadUser);
        test_assert(
            (int) ($rerun['person']['id'] ?? 0) === $aliceId
                && (int) ($rerunExisting['person']['id'] ?? 0) === $aliceId
                && hmcc_people_test_audit_count() === $auditBeforeRerun
                && count(hmcc_people_test_resource_nodes($resA, $personField)) === $nodeCountBeforeRerun,
            'idempotent confirm rerun should return existing person without duplicate nodes/audit'
        );
        // Conflict: confirmed cluster cannot be confirmed to a different person/name.
        hmcc_review_test_expect_error(
            static function () use ($cluster1, $leadUser): void {
                \Hmcc\People\PeopleService::confirmCluster($cluster1, 'Different', null, $leadUser);
            },
            'confirmed cluster different name conflict',
            409
        );
        // Unknown IDs -> 404; invalid names -> 400.
        hmcc_review_test_expect_error(
            static function () use ($leadUser): void {
                \Hmcc\People\PeopleService::confirmCluster(99999999, 'Nobody', null, $leadUser);
            },
            'confirm unknown cluster',
            404
        );
        hmcc_review_test_expect_error(
            static function () use ($cluster2, $leadUser): void {
                \Hmcc\People\PeopleService::confirmCluster($cluster2, '   ', null, $leadUser);
            },
            'confirm blank name',
            400
        );
        hmcc_review_test_expect_error(
            static function () use ($cluster2, $leadUser): void {
                \Hmcc\People\PeopleService::confirmCluster($cluster2, str_repeat('x', 201), null, $leadUser);
            },
            'confirm long name',
            400
        );
        // Duplicate active person name rejected.
        hmcc_review_test_expect_error(
            static function () use ($cluster2, $leadUser): void {
                \Hmcc\People\PeopleService::confirmCluster($cluster2, 'Alice', null, $leadUser);
            },
            'duplicate active person name',
            409
        );

        // Suggested candidate with duplicate name? None yet; assign to existing.
        ps_query('UPDATE hmcc_face_cluster SET suggested_person_id = ? WHERE id = ?', array('i', $aliceId, 'i', $cluster2));
        $suggestionsWithHint = \Hmcc\People\PeopleService::listSuggestions();
        $cluster2Summary = null;
        foreach ($suggestionsWithHint as $suggestion) {
            if ((int) $suggestion['id'] === $cluster2) {
                $cluster2Summary = $suggestion;
            }
        }
        test_assert(
            is_array($cluster2Summary)
                && (int) ($cluster2Summary['suggested_person_id'] ?? 0) === $aliceId
                && ($cluster2Summary['suggested_person_name'] ?? null) === 'Alice',
            'suggestion should expose suggested person hint without confirming, got ' . var_export($cluster2Summary, true)
        );
        // Candidate hint still writes no core node.
        test_assert(
            hmcc_people_test_resource_nodes($resC, $personField) === array()
                && hmcc_people_test_face_node($rfC1) === null,
            'suggested candidate must not write node before human assignment'
        );

        // confirm existingPersonId mismatch display name -> 400 safe rejection.
        hmcc_review_test_expect_error(
            static function () use ($cluster2, $aliceId, $leadUser): void {
                \Hmcc\People\PeopleService::confirmCluster($cluster2, 'Wrong Name', $aliceId, $leadUser);
            },
            'confirm existing person name mismatch',
            400
        );

        // --- assign cluster2 to Alice -------------------------------------
        $assignAuditBefore = hmcc_people_test_audit_count('people.assign_cluster');
        $assign = \Hmcc\People\PeopleService::assignToPerson($cluster2, $aliceId, $leadUser);
        test_assert(
            (int) ($assign['person']['id'] ?? 0) === $aliceId
                && (int) ($assign['node_ref'] ?? 0) === $aliceNode
                && hmcc_people_test_cluster($cluster2)['status'] === 'confirmed'
                && (int) hmcc_people_test_cluster($cluster2)['person_id'] === $aliceId
                && hmcc_people_test_audit_count('people.assign_cluster') === $assignAuditBefore + 1,
            'assignToPerson should confirm cluster to existing person with audit, got ' . var_export($assign, true)
        );
        test_assert(
            in_array($aliceNode, hmcc_people_test_resource_nodes($resC, $personField), true)
                && hmcc_people_test_face_node($rfC1) === $aliceNode,
            'assign should add existing person node to resource C and face node'
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_person WHERE status = ?', array('s', 'active'), 0) === 1,
            'assign must not create a new person'
        );
        // Idempotent assign rerun.
        $assignAudit = hmcc_people_test_audit_count('people.assign_cluster');
        $assignRerun = \Hmcc\People\PeopleService::assignToPerson($cluster2, $aliceId, $leadUser);
        test_assert(
            (int) ($assignRerun['person']['id'] ?? 0) === $aliceId
                && hmcc_people_test_audit_count('people.assign_cluster') === $assignAudit,
            'idempotent assign rerun should not duplicate audit'
        );
        // Assign confirmed cluster to another person -> 409.
        $clusterE0 = hmcc_people_test_cluster($clusterE);
        test_assert($clusterE0['status'] === 'candidate', 'clusterE should still be candidate');

        // --- merge people: create Bob on E, assign Bob also to A -------------
        $bobConfirm = \Hmcc\People\PeopleService::confirmCluster($clusterE, 'Bob', null, $leadUser);
        $bobId = (int) ($bobConfirm['person']['id'] ?? 0);
        $bobNode = (int) ($bobConfirm['node_ref'] ?? 0);
        test_assert($bobId > 0 && $bobNode > 0 && $bobId !== $aliceId, 'Bob person should be created');
        $clusterBobA = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($clusterBobA, $obsA3, $resA);
        $bobAssign = \Hmcc\People\PeopleService::assignToPerson($clusterBobA, $bobId, $leadUser);
        test_assert((int) ($bobAssign['person']['id'] ?? 0) === $bobId, 'Bob assign to A works');
        test_assert(
            in_array($bobNode, hmcc_people_test_resource_nodes($resA, $personField), true)
                && in_array($aliceNode, hmcc_people_test_resource_nodes($resA, $personField), true),
            'resource A should have both Alice and Bob nodes before merge'
        );
        // Candidate suggestion referencing Bob should be remapped on merge.
        $clusterE2 = hmcc_people_test_add_cluster('candidate', $bobId);
        hmcc_people_test_add_member($clusterE2, $obsE2, $resE);
        // Another candidate suggestion on D referencing Bob? not needed.
        $merge = \Hmcc\People\PeopleService::mergePeople($bobId, $aliceId, $leadUser);
        test_assert(
            (int) ($merge['target_person']['id'] ?? 0) === $aliceId
                && (int) ($merge['source_person']['id'] ?? 0) === $bobId,
            'mergePeople result should include source/target, got ' . var_export($merge, true)
        );
        $bobAfter = hmcc_people_test_person($bobId);
        test_assert(
            $bobAfter['status'] === 'merged' && (int) $bobAfter['merged_into_id'] === $aliceId,
            'source person should be retired as merged into target, got ' . var_export($bobAfter, true)
        );
        test_assert(
            hmcc_people_test_person($aliceId)['status'] === 'active',
            'target person should remain active after merge'
        );
        // E gained Alice and lost Bob; A kept Alice and lost Bob.
        $nodesE = hmcc_people_test_resource_nodes($resE, $personField);
        $nodesA = hmcc_people_test_resource_nodes($resA, $personField);
        test_assert(
            in_array($aliceNode, $nodesE, true) && !in_array($bobNode, $nodesE, true),
            'resource E should move from Bob node to Alice node, got ' . var_export($nodesE, true)
        );
        test_assert(
            in_array($aliceNode, $nodesA, true) && !in_array($bobNode, $nodesA, true),
            'resource A should keep Alice and drop stale Bob node, got ' . var_export($nodesA, true)
        );
        test_assert(
            hmcc_people_test_face_node($rfA3) === $aliceNode && hmcc_people_test_face_node($rfE1) === $aliceNode,
            'resource_face.node should be remapped from source to target node'
        );
        test_assert(
            (int) hmcc_people_test_cluster($clusterE)['person_id'] === $aliceId
                && (int) hmcc_people_test_cluster($clusterBobA)['person_id'] === $aliceId,
            'confirmed clusters of source person should move to target person'
        );
        test_assert(
            (int) hmcc_people_test_cluster($clusterE2)['suggested_person_id'] === $aliceId,
            'suggested_person_id references to source should move to target'
        );
        test_assert(
            (int) ps_value('SELECT COUNT(*) AS `value` FROM resource WHERE ref = ?', array('i', $resE), 0) === 1,
            'merge must not delete resources'
        );
        // Merge errors.
        hmcc_review_test_expect_error(
            static function () use ($aliceId, $leadUser): void {
                \Hmcc\People\PeopleService::mergePeople($aliceId, $aliceId, $leadUser);
            },
            'merge same person',
            400
        );
        hmcc_review_test_expect_error(
            static function () use ($bobId, $aliceId, $leadUser): void {
                \Hmcc\People\PeopleService::mergePeople($bobId, $aliceId, $leadUser);
            },
            'merge merged source',
            409
        );
        hmcc_review_test_expect_error(
            static function () use ($aliceId, $leadUser): void {
                \Hmcc\People\PeopleService::mergePeople($aliceId, 99999999, $leadUser);
            },
            'merge unknown target',
            404
        );

        // --- rename person + duplicate conflict ---------------------------
        // Create Carol on a candidate cluster on D (obsD3).
        $clusterCarol = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($clusterCarol, $obsD3, $resD);
        $carolConfirm = \Hmcc\People\PeopleService::confirmCluster($clusterCarol, 'Carol', null, $leadUser);
        $carolId = (int) ($carolConfirm['person']['id'] ?? 0);
        test_assert($carolId > 0, 'Carol person should be created');
        hmcc_review_test_expect_error(
            static function () use ($aliceId, $leadUser): void {
                \Hmcc\People\PeopleService::renamePerson($aliceId, 'Carol', $leadUser);
            },
            'rename duplicate active name',
            409
        );
        hmcc_review_test_expect_error(
            static function () use ($aliceId, $leadUser): void {
                \Hmcc\People\PeopleService::renamePerson($aliceId, ' ', $leadUser);
            },
            'rename blank name',
            400
        );
        $rename = \Hmcc\People\PeopleService::renamePerson($aliceId, 'Alice Chen', $leadUser);
        test_assert(
            ($rename['person']['display_name'] ?? null) === 'Alice Chen'
                && (int) ($rename['person']['node_ref'] ?? 0) === $aliceNode
                && hmcc_people_test_person($aliceId)['display_name'] === 'Alice Chen',
            'rename should update hmcc_person and keep node ref, got ' . var_export($rename, true)
        );
        $nodeRow = ps_query('SELECT name FROM node WHERE ref = ?', array('i', $aliceNode));
        test_assert(
            count($nodeRow) === 1 && $nodeRow[0]['name'] === 'Alice Chen',
            'rename should update core node name, got ' . var_export($nodeRow, true)
        );
        test_assert(
            in_array($aliceNode, hmcc_people_test_resource_nodes($resA, $personField), true)
                && in_array('Alice Chen', hmcc_people_test_resource_people($resA), true),
            'rename should reflect on assigned resources via shared node'
        );
        $searchRenamed = \Hmcc\Library::search(array('person' => 'Alice Chen'), 1, 20);
        test_assert(
            in_array($resA, array_column($searchRenamed['items'] ?? array(), 'ref'), true)
                && in_array($resC, array_column($searchRenamed['items'] ?? array(), 'ref'), true),
            'renamed person should be searchable'
        );
        $renameAuditCount = hmcc_people_test_audit_count('people.rename');
        test_assert($renameAuditCount >= 1, 'rename should audit old/new name');

        // --- split confirmed cluster: resources losing all old person faces ---
        // cluster1 is Alice confirmed on A (obsA1,obsA2) and B (obsB1,obsB2,obsBV).
        // Move all B faces (including video) out: B loses Alice name, A stays.
        $split = \Hmcc\People\PeopleService::splitFaces($cluster1, array($obsB1, $obsB2, $obsBV), $leadUser);
        $newSplitClusterId = (int) ($split['cluster']['id'] ?? 0);
        test_assert(
            $newSplitClusterId > 0 && $newSplitClusterId !== $cluster1,
            'split should create a new candidate cluster, got ' . var_export($split, true)
        );
        $newSplitCluster = hmcc_people_test_cluster($newSplitClusterId);
        test_assert(
            $newSplitCluster['status'] === 'candidate'
                && $newSplitCluster['person_id'] === null
                && (int) $newSplitCluster['suggested_person_id'] === $aliceId,
            'split cluster should be candidate with old person hint only, got ' . var_export($newSplitCluster, true)
        );
        $newMembers = array_map(
            'intval',
            ps_array('SELECT observation_id AS value FROM hmcc_face_cluster_member WHERE cluster_id = ? ORDER BY observation_id', array('i', $newSplitClusterId))
        );
        $oldMembers = array_map(
            'intval',
            ps_array('SELECT observation_id AS value FROM hmcc_face_cluster_member WHERE cluster_id = ? ORDER BY observation_id', array('i', $cluster1))
        );
        $expectedNewMembers = array($obsB1, $obsB2, $obsBV);
        $expectedOldMembers = array($obsA1, $obsA2);
        sort($expectedNewMembers);
        sort($expectedOldMembers);
        test_assert(
            $newMembers === $expectedNewMembers && $oldMembers === $expectedOldMembers,
            'split should move selected observations only, new=' . var_export($newMembers, true)
                . ' old=' . var_export($oldMembers, true)
        );
        test_assert(
            hmcc_people_test_cluster($cluster1)['status'] === 'confirmed'
                && (int) hmcc_people_test_cluster($cluster1)['person_id'] === $aliceId,
            'confirmed original cluster should remain confirmed for remaining faces'
        );
        $nodesBAfterSplit = hmcc_people_test_resource_nodes($resB, $personField);
        test_assert(
            !in_array($aliceNode, $nodesBAfterSplit, true),
            'resource B lost all confirmed faces for Alice and should lose person node, got ' . var_export($nodesBAfterSplit, true)
        );
        test_assert(
            in_array($aliceNode, hmcc_people_test_resource_nodes($resA, $personField), true),
            'resource A still has a confirmed face for Alice and must retain node'
        );
        test_assert(
            hmcc_people_test_face_node($rfB1) === null && hmcc_people_test_face_node($rfB2) === null,
            'resource_face.node for moved photo observations should be cleared'
        );
        test_assert(
            hmcc_people_test_face_node($rfA1) === $aliceNode,
            'resource_face.node for remaining confirmed face should stay'
        );
        test_assert(
            hmcc_people_test_face_node($rfB1) === null && hmcc_people_test_face_node($rfB2) === null,
            'moved faces should have cleared resource_face.node'
        );
        // Split validation errors.
        hmcc_review_test_expect_error(
            static function () use ($cluster1, $leadUser): void {
                \Hmcc\People\PeopleService::splitFaces($cluster1, array(), $leadUser);
            },
            'split empty selection',
            400
        );
        hmcc_review_test_expect_error(
            static function () use ($cluster1, $obsC1, $leadUser): void {
                \Hmcc\People\PeopleService::splitFaces($cluster1, array($obsC1), $leadUser);
            },
            'split observation not member',
            404
        );
        hmcc_review_test_expect_error(
            static function () use ($leadUser): void {
                \Hmcc\People\PeopleService::splitFaces(99999999, array(1), $leadUser);
            },
            'split unknown cluster',
            404
        );

        // --- split candidate cluster: no core changes ----------------------
        $clusterCand = hmcc_people_test_add_cluster('candidate');
        // observation can only be in one cluster: move obsD1 out of clusterD first for this fixture.
        ps_query('DELETE FROM hmcc_face_cluster_member WHERE observation_id = ?', array('i', $obsD1));
        hmcc_people_test_add_member($clusterCand, $obsC2, $resC);
        hmcc_people_test_add_member($clusterCand, $obsD1, $resD);
        ps_query('UPDATE hmcc_face_cluster SET suggested_person_id = ? WHERE id = ?', array('i', $aliceId, 'i', $clusterCand));
        $coreBeforeCandidateSplit = array(
            'C' => hmcc_people_test_resource_nodes($resC, $personField),
            'D' => hmcc_people_test_resource_nodes($resD, $personField),
            'rfC2' => hmcc_people_test_face_node($rfC2),
            'rfD1' => hmcc_people_test_face_node($rfD1),
            'audit' => hmcc_people_test_audit_count(),
        );
        $candidateSplit = \Hmcc\People\PeopleService::splitFaces($clusterCand, array($obsD1), $leadUser);
        $candNewId = (int) ($candidateSplit['cluster']['id'] ?? 0);
        test_assert(
            $candNewId > 0
                && hmcc_people_test_cluster($candNewId)['status'] === 'candidate'
                && hmcc_people_test_cluster($candNewId)['person_id'] === null,
            'candidate split should create new candidate cluster'
        );
        test_assert(
            hmcc_people_test_resource_nodes($resC, $personField) === $coreBeforeCandidateSplit['C']
                && hmcc_people_test_resource_nodes($resD, $personField) === $coreBeforeCandidateSplit['D']
                && hmcc_people_test_face_node($rfC2) === $coreBeforeCandidateSplit['rfC2']
                && hmcc_people_test_face_node($rfD1) === $coreBeforeCandidateSplit['rfD1'],
            'split of candidate cluster must not change core person nodes or resource_face.node'
        );
        test_assert(
            hmcc_people_test_audit_count() === $coreBeforeCandidateSplit['audit'] + 1,
            'split should write one audit row'
        );
        test_assert(
            hmcc_people_test_cluster($clusterCand) !== null
                && count(ps_query('SELECT 1 FROM hmcc_face_cluster_member WHERE cluster_id = ?', array('i', $clusterCand))) === 1,
            'split of candidate leaves remaining member in original cluster'
        );

        // --- ignore cluster -------------------------------------------------
        // clusterD now contains obsD2 only (obsD1 moved out) and is candidate.
        $ignoreAuditBefore = hmcc_people_test_audit_count('people.ignore_cluster');
        $resDNodesBefore = hmcc_people_test_resource_nodes($resD, $personField);
        $ignored = \Hmcc\People\PeopleService::ignoreCluster($clusterD, $leadUser);
        test_assert(
            hmcc_people_test_cluster($clusterD)['status'] === 'ignored'
                && hmcc_people_test_audit_count('people.ignore_cluster') === $ignoreAuditBefore + 1
                && hmcc_people_test_resource_nodes($resD, $personField) === $resDNodesBefore,
            'ignore should mark ignored, audit, and write no core field/node'
        );
        $ignoreRerun = \Hmcc\People\PeopleService::ignoreCluster($clusterD, $leadUser);
        test_assert(
            hmcc_people_test_audit_count('people.ignore_cluster') === $ignoreAuditBefore + 1
                && hmcc_people_test_cluster($clusterD)['status'] === 'ignored',
            'ignore rerun should be idempotent'
        );
        hmcc_review_test_expect_error(
            static function () use ($clusterD, $leadUser): void {
                \Hmcc\People\PeopleService::confirmCluster($clusterD, 'Ignored', null, $leadUser);
            },
            'confirm ignored cluster conflict',
            409
        );
        hmcc_review_test_expect_error(
            static function () use ($clusterD, $aliceId, $leadUser): void {
                \Hmcc\People\PeopleService::assignToPerson($clusterD, $aliceId, $leadUser);
            },
            'assign ignored cluster conflict',
            409
        );
        hmcc_review_test_expect_error(
            static function () use ($cluster1, $leadUser): void {
                \Hmcc\People\PeopleService::ignoreCluster($cluster1, $leadUser);
            },
            'ignore confirmed cluster conflict',
            409
        );
        hmcc_review_test_expect_error(
            static function () use ($leadUser): void {
                \Hmcc\People\PeopleService::ignoreCluster(99999999, $leadUser);
            },
            'ignore unknown cluster',
            404
        );
        $suggestionsAfterIgnore = \Hmcc\People\PeopleService::listSuggestions();
        $suggestionIds = array_column($suggestionsAfterIgnore, 'id');
        test_assert(
            !in_array($clusterD, $suggestionIds, true) && !in_array($cluster1, $suggestionIds, true),
            'listSuggestions should hide ignored and confirmed clusters, got ' . var_export($suggestionIds, true)
        );

        // --- listPeople / listSuggestions shape ----------------------------
        $people = \Hmcc\People\PeopleService::listPeople();
        $peopleByName = array();
        foreach ($people as $personRow) {
            $peopleByName[$personRow['display_name']] = $personRow;
        }
        test_assert(
            isset($peopleByName['Alice Chen'], $peopleByName['Carol'])
                && !isset($peopleByName['Bob'])
                && (int) ($peopleByName['Alice Chen']['id'] ?? 0) === $aliceId,
            'listPeople should return active confirmed people only, got ' . var_export(array_column($people, 'display_name'), true)
        );
        $aliceSummary = $peopleByName['Alice Chen'] ?? array();
        test_assert(
            (int) ($aliceSummary['node_ref'] ?? 0) === $aliceNode
                && (int) ($aliceSummary['face_count'] ?? 0) >= 5
                && (int) ($aliceSummary['asset_count'] ?? 0) >= 3
                && is_string($aliceSummary['cover_url'] ?? null)
                && str_contains($aliceSummary['cover_url'], 'face_crop.php'),
            'listPeople person summary should include node_ref/counts/cover crop URL, got ' . var_export($aliceSummary, true)
        );
        $names = array_column($people, 'display_name');
        $sortedNames = $names;
        sort($sortedNames, SORT_NATURAL | SORT_FLAG_CASE);
        test_assert($names === $sortedNames, 'listPeople order should be deterministic (name), got ' . var_export($names, true));

        $suggestions = \Hmcc\People\PeopleService::listSuggestions();
        test_assert(count($suggestions) > 0, 'listSuggestions should include remaining candidate clusters');
        $firstSuggestion = $suggestions[0];
        test_assert(
            isset($firstSuggestion['id'], $firstSuggestion['members'], $firstSuggestion['face_count'], $firstSuggestion['asset_count'], $firstSuggestion['resources'])
                && is_array($firstSuggestion['members'])
                && count($firstSuggestion['members']) === (int) $firstSuggestion['face_count'],
            'suggestion summary shape invalid: ' . var_export($firstSuggestion, true)
        );
        $hasVideoMember = false;
        foreach ($suggestions as $suggestion) {
            foreach ($suggestion['members'] as $member) {
                foreach (array('id', 'resource_id', 'source', 'source_ref', 'frame_time_seconds', 'bbox', 'det_score', 'crop_url') as $key) {
                    test_assert(array_key_exists($key, $member), "suggestion member missing '$key'");
                }
                if (($member['source'] ?? '') === 'video_frame') {
                    $hasVideoMember = true;
                    test_assert(
                        abs((float) $member['frame_time_seconds'] - 1.25) < 0.001
                            && is_array($member['bbox']),
                        'video member should preserve frame time/bbox, got ' . var_export($member, true)
                    );
                }
            }
        }
        test_assert($hasVideoMember, 'suggestions should include the split video-frame candidate member');

        // --- ACL / hidden-collection filtering (People APIs + face crop) ----
        // Capture Alice's readable counts before adding hidden/restricted
        // resources; filtered counts must not change afterwards.
        $aliceFaceBefore = (int) ($aliceSummary['face_count'] ?? 0);
        $aliceAssetBefore = (int) ($aliceSummary['asset_count'] ?? 0);
        $aliceCoverBefore = $aliceSummary['cover_observation_id'] ?? null;

        // Disposable official rows/observations for AC/filter tests.
        $secretRestrictedTitle = 'Secret Restricted Title ' . $token;
        $secretQuarantineTitle = 'Secret Quarantine Title ' . $token;
        $secretArchivedTitle = 'Secret Archived Title ' . $token;
        $rfJ1 = hmcc_people_test_add_resource_face($resJ);
        $rfJ2 = hmcc_people_test_add_resource_face($resJ, '[60,10,95,55]');
        $obsJ1 = hmcc_people_test_add_observation($resJ, $rfJ1);
        $obsJ2 = hmcc_people_test_add_observation($resJ, $rfJ2, 'resource_face', null, '[60,10,95,55]');
        $rfK1 = hmcc_people_test_add_resource_face($resK);
        $rfK2 = hmcc_people_test_add_resource_face($resK, '[60,10,95,55]');
        $rfK3 = hmcc_people_test_add_resource_face($resK, '[20,60,70,110]');
        $obsK1 = hmcc_people_test_add_observation($resK, $rfK1);
        $obsK2 = hmcc_people_test_add_observation($resK, $rfK2, 'resource_face', null, '[60,10,95,55]');
        $obsK3 = hmcc_people_test_add_observation($resK, $rfK3, 'resource_face', null, '[20,60,70,110]');
        $rfB3 = hmcc_people_test_add_resource_face($resB, '[20,60,70,110]');
        $obsB3 = hmcc_people_test_add_observation($resB, $rfB3, 'resource_face', null, '[20,60,70,110]');
        $rfL1 = hmcc_people_test_add_resource_face($resL);
        $obsL1 = hmcc_people_test_add_observation($resL, $rfL1);

        // Restricted resource J: confirm a "Hidden Only" person and create a
        // candidate suggestion while J is readable, then restrict J to the
        // admin group so the lead manager cannot read it.
        $clusterJ = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($clusterJ, $obsJ1, $resJ);
        $hiddenPersonConfirm = \Hmcc\People\PeopleService::confirmCluster($clusterJ, 'Hidden Only', null, $leadUser);
        $hiddenPersonId = (int) ($hiddenPersonConfirm['person']['id'] ?? 0);
        $clusterJRestricted = hmcc_people_test_add_cluster('candidate', $aliceId);
        hmcc_people_test_add_member($clusterJRestricted, $obsJ2, $resJ);

        // Quarantined resource K: assign a confirmed face to Alice, plus a
        // hidden-only candidate and a mixed candidate (K hidden + B readable).
        $clusterK = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($clusterK, $obsK1, $resK);
        \Hmcc\People\PeopleService::assignToPerson($clusterK, $aliceId, $leadUser);
        $clusterKOnly = hmcc_people_test_add_cluster('candidate', $aliceId);
        hmcc_people_test_add_member($clusterKOnly, $obsK3, $resK);
        $clusterMixed = hmcc_people_test_add_cluster('candidate', $aliceId);
        hmcc_people_test_add_member($clusterMixed, $obsK2, $resK);
        hmcc_people_test_add_member($clusterMixed, $obsB3, $resB);

        // Archived resource L candidate (must be excluded for every viewer).
        $clusterL = hmcc_people_test_add_cluster('candidate', $aliceId);
        hmcc_people_test_add_member($clusterL, $obsL1, $resL);

        // Titles that must never appear in filtered People API payloads.
        $titleErrors = array();
        update_field($resJ, 8, $secretRestrictedTitle, $titleErrors, false);
        update_field($resK, 8, $secretQuarantineTitle, $titleErrors, false);
        update_field($resL, 8, $secretArchivedTitle, $titleErrors, false);

        // Find/create a disposable hidden _Quarantine collection and link K.
        $quarantineRows = ps_query("SELECT ref FROM collection WHERE name = '_Quarantine' ORDER BY ref ASC LIMIT 1", array());
        if (count($quarantineRows) > 0) {
            $quarantineId = (int) $quarantineRows[0]['ref'];
        } else {
            $quarantineId = hmcc_review_test_create_collection('_Quarantine', 1);
            $fixtures['quarantine_collection_created'] = true;
        }
        $fixtures['quarantine_collection_id'] = $quarantineId;
        $fixtures['quarantine_linked_resource'] = $resK;
        ps_query(
            'INSERT IGNORE INTO collection_resource (collection, resource) VALUES (?, ?)',
            array('i', $quarantineId, 'i', $resK)
        );

        // Restrict J to admin group only and archive L.
        setup_user(get_user(1));
        $adminUserData = get_user(1);
        $adminGroupId = (int) ($adminUserData['usergroup'] ?? 0);
        ps_query(
            'UPDATE resource SET access = ? WHERE ref = ?',
            array('i', RESOURCE_ACCESS_CUSTOM_GROUP, 'i', $resJ)
        );
        ps_query(
            'INSERT INTO resource_custom_access (resource, usergroup, user, access) VALUES (?, ?, NULL, ?)',
            array('i', $resJ, 'i', $adminGroupId, 'i', RESOURCE_ACCESS_FULL)
        );
        ps_query('UPDATE resource SET archive = 1 WHERE ref = ?', array('i', $resL));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        // Lead manager (hmcc_people_manage, no access to J) sees only
        // readable resources in people counts/covers and suggestions.
        setup_user(get_user($leadUser));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        $leadPeopleAfter = \Hmcc\People\PeopleService::listPeople();
        $leadPeopleByName = array();
        foreach ($leadPeopleAfter as $personRow) {
            $leadPeopleByName[$personRow['display_name']] = $personRow;
        }
        $leadAlice = $leadPeopleByName['Alice Chen'] ?? array();
        test_assert(
            (int) ($leadAlice['face_count'] ?? -1) === $aliceFaceBefore
                && (int) ($leadAlice['asset_count'] ?? -1) === $aliceAssetBefore
                && ($leadAlice['cover_observation_id'] ?? null) === $aliceCoverBefore,
            'listPeople must exclude hidden/quarantine/unreadable resources from counts/covers, got '
                . var_export($leadAlice, true)
        );
        $leadHiddenOnly = $leadPeopleByName['Hidden Only'] ?? null;
        test_assert(
            is_array($leadHiddenOnly)
                && (int) ($leadHiddenOnly['face_count'] ?? -1) === 0
                && (int) ($leadHiddenOnly['asset_count'] ?? -1) === 0
                && ($leadHiddenOnly['cover_url'] ?? null) === null
                && ($leadHiddenOnly['cover_observation_id'] ?? null) === null,
            'listPeople must not expose restricted-resource counts/covers, got '
                . var_export($leadHiddenOnly, true)
        );

        $leadSuggestions = \Hmcc\People\PeopleService::listSuggestions();
        $leadSuggestionIds = array_column($leadSuggestions, 'id');
        $leadMixed = null;
        foreach ($leadSuggestions as $suggestion) {
            if ((int) $suggestion['id'] === $clusterMixed) {
                $leadMixed = $suggestion;
            }
        }
        test_assert(
            !in_array($clusterKOnly, $leadSuggestionIds, true)
                && !in_array($clusterJRestricted, $leadSuggestionIds, true)
                && !in_array($clusterL, $leadSuggestionIds, true),
            'listSuggestions must omit clusters whose resources are hidden/restricted/archived, got '
                . var_export($leadSuggestionIds, true)
        );
        test_assert(
            is_array($leadMixed)
                && (int) ($leadMixed['face_count'] ?? 0) === 1
                && (int) ($leadMixed['asset_count'] ?? 0) === 1
                && ($leadMixed['resources'] ?? null) === array($resB)
                && count($leadMixed['members'] ?? array()) === 1
                && (int) ($leadMixed['members'][0]['id'] ?? 0) === $obsB3
                && (int) ($leadMixed['members'][0]['resource_id'] ?? 0) === $resB,
            'mixed suggestion should only include readable members/resources, got '
                . var_export($leadMixed, true)
        );
        $leadSuggestionJson = json_encode($leadSuggestions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $leakedHiddenResource = false;
        $leakedHiddenObs = false;
        foreach ($leadSuggestions as $suggestion) {
            foreach (($suggestion['resources'] ?? array()) as $resId) {
                if (in_array((int) $resId, array($resJ, $resK, $resL), true)) {
                    $leakedHiddenResource = true;
                }
            }
            foreach (($suggestion['members'] ?? array()) as $member) {
                if (in_array((int) ($member['resource_id'] ?? 0), array($resJ, $resK, $resL), true)
                    || in_array((int) ($member['id'] ?? 0), array($obsJ1, $obsJ2, $obsK1, $obsK2, $obsK3, $obsL1), true)) {
                    $leakedHiddenObs = true;
                }
            }
        }
        test_assert(
            !$leakedHiddenResource
                && !$leakedHiddenObs
                && !str_contains((string) $leadSuggestionJson, $secretRestrictedTitle)
                && !str_contains((string) $leadSuggestionJson, $secretQuarantineTitle)
                && !str_contains((string) $leadSuggestionJson, $secretArchivedTitle),
            'suggestion payload must not leak hidden/restricted titles or observations'
        );
        // Asset face strip/filtering for restricted, hidden and archived resources.
        hmcc_review_test_expect_error(
            static function () use ($resJ): void {
                \Hmcc\Library::asset($resJ);
            },
            'restricted asset asset() denied',
            403
        );
        hmcc_review_test_expect_error(
            static function () use ($resK): void {
                \Hmcc\Library::asset($resK);
            },
            'quarantine asset asset() denied',
            403
        );
        hmcc_review_test_expect_error(
            static function () use ($resL): void {
                \Hmcc\Library::asset($resL);
            },
            'archived asset asset() denied',
            403
        );
        test_assert(
            \Hmcc\People\PeopleService::faceObservationsForAsset($resJ) === array()
                && \Hmcc\People\PeopleService::faceObservationsForAsset($resK) === array()
                && \Hmcc\People\PeopleService::faceObservationsForAsset($resL) === array(),
            'faceObservationsForAsset must return nothing for unreadable/hidden/archived resources'
        );
        hmcc_review_test_expect_error(
            static function () use ($obsJ1): void {
                \Hmcc\People\PeopleService::faceCrop($obsJ1);
            },
            'restricted face crop denied for lead',
            403
        );
        hmcc_review_test_expect_error(
            static function () use ($obsK1): void {
                \Hmcc\People\PeopleService::faceCrop($obsK1);
            },
            'quarantine face crop denied for lead',
            403
        );
        hmcc_review_test_expect_error(
            static function () use ($obsL1): void {
                \Hmcc\People\PeopleService::faceCrop($obsL1);
            },
            'archived face crop denied for lead',
            403
        );

        // Admin can read restricted J (counts appear) but never hidden
        // _Quarantine or archived resources.
        setup_user(get_user(1));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        $adminPeople = array();
        foreach (\Hmcc\People\PeopleService::listPeople() as $personRow) {
            $adminPeople[$personRow['display_name']] = $personRow;
        }
        test_assert(
            (int) ($adminPeople['Hidden Only']['face_count'] ?? 0) === 1
                && (int) ($adminPeople['Hidden Only']['asset_count'] ?? 0) === 1
                && (int) ($adminPeople['Alice Chen']['face_count'] ?? -1) === $aliceFaceBefore
                && (int) ($adminPeople['Alice Chen']['asset_count'] ?? -1) === $aliceAssetBefore,
            'admin listPeople should include readable restricted J but not hidden/archived resources, got '
                . var_export($adminPeople, true)
        );
        $adminSuggestions = \Hmcc\People\PeopleService::listSuggestions();
        $adminSuggestionIds = array_column($adminSuggestions, 'id');
        $adminMixed = null;
        foreach ($adminSuggestions as $suggestion) {
            if ((int) $suggestion['id'] === $clusterMixed) {
                $adminMixed = $suggestion;
            }
        }
        test_assert(
            in_array($clusterJRestricted, $adminSuggestionIds, true)
                && !in_array($clusterKOnly, $adminSuggestionIds, true)
                && !in_array($clusterL, $adminSuggestionIds, true)
                && is_array($adminMixed)
                && ($adminMixed['resources'] ?? null) === array($resB),
            'admin suggestions should respect ACL (J visible) but always exclude quarantine/archived, got '
                . var_export($adminSuggestionIds, true)
        );
        hmcc_review_test_expect_error(
            static function () use ($obsK1): void {
                \Hmcc\People\PeopleService::faceCrop($obsK1);
            },
            'quarantine face crop denied for admin',
            403
        );
        setup_user(get_user($leadUser));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        // --- sync_face_observations core class: limit + idempotency ----------
        $rfH1 = hmcc_people_test_add_resource_face($resH);
        $rfH2 = hmcc_people_test_add_resource_face($resH, '[60,10,95,55]');
        $rfH3 = hmcc_people_test_add_resource_face($resH, '[20,60,70,110]');
        $rfI1 = hmcc_people_test_add_resource_face($resI, 'not-json');
        $rfI2 = hmcc_people_test_add_resource_face($resI, '[5,5,45,45]');
        $jobsBeforeSync = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0);

        // Dry run: valid row counted, invalid skipped, no writes, no job.
        $dry = \Hmcc\People\FaceObservationSync::run(0, true, true, array($resI));
        test_assert(
            (int) $dry['scanned'] === 2
                && (int) $dry['existing'] === 0
                && (int) $dry['to_insert'] === 1
                && (int) $dry['inserted'] === 0
                && (int) $dry['skipped_invalid'] === 1
                && (int) $dry['limited_out'] === 0
                && $dry['enqueued_cluster'] === false
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ? AND source = 'resource_face'",
                    array('i', $resI),
                    0
                ) === 0
                && (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_job', array(), 0) === $jobsBeforeSync,
            'sync dry-run should not insert rows or enqueue jobs, got ' . var_export($dry, true)
        );

        // Actual limited backfill: 3 valid rows on H, limit 2.
        $sync1 = \Hmcc\People\FaceObservationSync::run(2, false, false, array($resH));
        test_assert(
            (int) $sync1['scanned'] === 3
                && (int) $sync1['existing'] === 0
                && (int) $sync1['to_insert'] === 2
                && (int) $sync1['inserted'] === 2
                && (int) $sync1['limited_out'] === 1
                && $sync1['enqueued_cluster'] === false,
            'sync --limit=2 should plan/insert only 2 rows, got ' . var_export($sync1, true)
        );
        $syncRefs1 = array_map(
            'intval',
            ps_array(
                "SELECT source_ref AS value FROM hmcc_face_observation WHERE resource_id = ? AND source = 'resource_face' ORDER BY source_ref",
                array('i', $resH)
            )
        );
        test_assert(
            $syncRefs1 === array($rfH1, $rfH2)
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ? AND LENGTH(embedding_blob) = 2048 AND model = 'official:insightface'",
                    array('i', $resH),
                    0
                ) === 2,
            'sync limit inserted exactly the first two official rows with normalised blobs, got '
                . var_export($syncRefs1, true)
        );

        // Rerun with same limit fills only the remaining row.
        $sync2 = \Hmcc\People\FaceObservationSync::run(2, false, false, array($resH));
        test_assert(
            (int) $sync2['existing'] === 2
                && (int) $sync2['to_insert'] === 1
                && (int) $sync2['inserted'] === 1
                && (int) $sync2['limited_out'] === 0,
            'sync rerun should be idempotent and only fill remaining rows, got ' . var_export($sync2, true)
        );
        $sync3 = \Hmcc\People\FaceObservationSync::run(2, false, false, array($resH));
        test_assert(
            (int) $sync3['existing'] === 3
                && (int) $sync3['to_insert'] === 0
                && (int) $sync3['inserted'] === 0
                && (int) $sync3['limited_out'] === 0
                && (int) ps_value(
                    "SELECT COUNT(*) AS `value` FROM hmcc_face_observation WHERE resource_id = ? AND source = 'resource_face'",
                    array('i', $resH),
                    0
                ) === 3,
            'sync rerun after completion must insert nothing, got ' . var_export($sync3, true)
        );

        // Running cluster_faces job upsert: insert resI's remaining valid face
        // and verify the existing running job keeps locks/attempts while
        // payload updates and rerun_requested is set.
        $preexistingClusterJobs = ps_query(
            "SELECT id FROM hmcc_job WHERE dedupe_key = 'cluster_faces' LIMIT 1",
            array()
        );
        if (count($preexistingClusterJobs) === 0) {
            ps_query(
                "INSERT INTO hmcc_job
                    (type, payload_json, dedupe_key, status, priority, attempts, max_attempts,
                     locked_at, locked_by, rerun_requested, available_at, created_at, updated_at)
                 VALUES ('cluster_faces', '{\"trigger\":\"old\"}', 'cluster_faces', 'running', 50, 2, 3,
                         NOW(), 'worker-sync', 0, NOW(), NOW(), NOW())",
                array()
            );
            $clusterJobId = (int) sql_insert_id();
            $syncEnqueue = \Hmcc\People\FaceObservationSync::run(0, false, true, array($resI));
            $clusterJobRow = ps_query('SELECT * FROM hmcc_job WHERE id = ?', array('i', $clusterJobId))[0] ?? array();
            $clusterPayload = json_decode((string) ($clusterJobRow['payload_json'] ?? ''), true);
            test_assert(
                (int) ($syncEnqueue['inserted'] ?? 0) === 1
                    && $syncEnqueue['enqueued_cluster'] === true
                    && ($clusterJobRow['status'] ?? '') === 'running'
                    && (int) ($clusterJobRow['attempts'] ?? -1) === 2
                    && ($clusterJobRow['locked_by'] ?? '') === 'worker-sync'
                    && ($clusterJobRow['locked_at'] ?? null) !== null
                    && (int) ($clusterJobRow['rerun_requested'] ?? -1) === 1
                    && is_array($clusterPayload)
                    && ($clusterPayload['trigger'] ?? '') === 'sync_face_observations',
                'sync cluster_faces upsert should preserve running job and flag rerun_requested, got '
                    . var_export(array($syncEnqueue, $clusterJobRow), true)
            );
        }

        // --- asset face_observations summary -------------------------------
        $asset = \Hmcc\Library::asset($resA);
        test_assert(
            isset($asset['face_observations']) && is_array($asset['face_observations'])
                && count($asset['face_observations']) >= 3,
            'Library::asset should include face_observations summary, got ' . var_export($asset['face_observations'] ?? null, true)
        );
        $assetFaceByObs = array();
        foreach ($asset['face_observations'] as $faceObs) {
            $assetFaceByObs[(int) $faceObs['id']] = $faceObs;
            foreach (array('id', 'source', 'source_ref', 'frame_time_seconds', 'bbox', 'det_score', 'crop_url', 'cluster_id', 'cluster_status', 'person_id', 'person_name') as $key) {
                test_assert(array_key_exists($key, $faceObs), "asset face observation missing '$key'");
            }
        }
        test_assert(
            ($assetFaceByObs[$obsA1]['person_id'] ?? null) === $aliceId
                && ($assetFaceByObs[$obsA1]['person_name'] ?? null) === 'Alice Chen'
                && ($assetFaceByObs[$obsA1]['cluster_status'] ?? null) === 'confirmed'
                && ($assetFaceByObs[$obsA1]['source'] ?? '') === 'resource_face'
                && is_string($assetFaceByObs[$obsA1]['crop_url'] ?? null)
                && str_contains($assetFaceByObs[$obsA1]['crop_url'], 'face_crop.php'),
            'confirmed asset face should include person name and crop URL, got ' . var_export($assetFaceByObs[$obsA1] ?? null, true)
        );
        // Pending cluster with suggested person must not leak person fields.
        $pendingCluster = hmcc_people_test_add_cluster('candidate', $aliceId);
        $pendingObs = hmcc_people_test_add_observation($resC, null, 'resource_face', null, '[70,70,90,90]');
        hmcc_people_test_add_member($pendingCluster, $pendingObs, $resC);
        $assetC = \Hmcc\Library::asset($resC);
        $pendingSummary = null;
        foreach ($assetC['face_observations'] as $faceObs) {
            if ((int) $faceObs['id'] === $pendingObs) {
                $pendingSummary = $faceObs;
            }
        }
        test_assert(
            is_array($pendingSummary)
                && ($pendingSummary['cluster_status'] ?? null) === 'candidate'
                && ($pendingSummary['person_id'] ?? null) === null
                && ($pendingSummary['person_name'] ?? null) === null,
            'pending cluster asset face must not leak person name/id, got ' . var_export($pendingSummary, true)
        );
        // Video observation summary shows frame time and no person until confirmed.
        $assetB = \Hmcc\Library::asset($resB);
        $videoSummary = null;
        foreach ($assetB['face_observations'] as $faceObs) {
            if ((int) $faceObs['id'] === $obsBV) {
                $videoSummary = $faceObs;
            }
        }
        test_assert(
            is_array($videoSummary)
                && ($videoSummary['source'] ?? '') === 'video_frame'
                && abs((float) $videoSummary['frame_time_seconds'] - 1.25) < 0.001
                && ($videoSummary['cluster_status'] ?? null) === 'candidate'
                && ($videoSummary['person_name'] ?? null) === null,
            'video asset face observation should expose frame time and no name for candidate, got ' . var_export($videoSummary, true)
        );

        // --- face crop -----------------------------------------------------
        $previewPath = get_resource_path($resA, true, 'scr', false, 'jpg');
        $dir = dirname($previewPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $img = imagecreatetruecolor(200, 200);
        $c1 = imagecolorallocate($img, 30, 120, 200);
        $c2 = imagecolorallocate($img, 200, 80, 30);
        imagefilledrectangle($img, 0, 0, 199, 199, $c1);
        imagefilledrectangle($img, 10, 10, 150, 150, $c2);
        imagejpeg($img, $previewPath, 85);
        imagedestroy($img);
        $fixtures['preview_files'][] = $previewPath;

        // Library-capable readable viewer (no people/review/manage
        // capability) can fetch crops for readable assets, matching
        // Library::asset's crop_url contract.
        setup_user(get_user($viewerUser));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        $viewerCrop = \Hmcc\People\PeopleService::faceCrop($obsA1);
        test_assert(
            is_array($viewerCrop)
                && ($viewerCrop['mime'] ?? '') === 'image/jpeg'
                && is_string($viewerCrop['bytes'] ?? null)
                && strlen($viewerCrop['bytes']) > 100,
            'readable library viewer should fetch face crop without extra capability, got '
                . var_export(is_array($viewerCrop) ? array_diff_key($viewerCrop, array('bytes' => true)) : $viewerCrop, true)
        );
        $viewerCropApi = \Hmcc\Api::handle('people.face_crop', array('observation_id' => $obsA1));
        test_assert(
            is_array($viewerCropApi)
                && ($viewerCropApi['ok'] ?? null) === true
                && str_starts_with((string) ($viewerCropApi['data']['data_url'] ?? ''), 'data:image/jpeg;base64,'),
            'readable viewer people.face_crop API should succeed, got ' . var_export($viewerCropApi, true)
        );
        setup_user(get_user($leadUser));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        $crop = \Hmcc\People\PeopleService::faceCrop($obsA1);
        test_assert(
            is_array($crop)
                && ($crop['mime'] ?? '') === 'image/jpeg'
                && is_string($crop['bytes'] ?? null)
                && strlen($crop['bytes']) > 100
                && (int) ($crop['width'] ?? 0) > 0
                && (int) ($crop['height'] ?? 0) > 0,
            'faceCrop should return cropped JPEG bytes metadata, got ' . var_export(
                is_array($crop) ? array_diff_key($crop, array('bytes' => true)) : $crop,
                true
            )
        );
        if (is_array($crop) && isset($crop['bytes'])) {
            $size = @getimagesizefromstring($crop['bytes']);
            test_assert(
                is_array($size) && ($size[2] ?? 0) === IMAGETYPE_JPEG,
                'faceCrop bytes should be a valid JPEG image'
            );
        }
        $cropApi = \Hmcc\Api::handle('people.face_crop', array('observation_id' => $obsA1));
        test_assert(
            is_array($cropApi)
                && ($cropApi['ok'] ?? null) === true
                && is_string($cropApi['data']['data_url'] ?? null)
                && str_starts_with($cropApi['data']['data_url'], 'data:image/jpeg;base64,'),
            'people.face_crop API should return a JPEG data URL, got ' . var_export($cropApi, true)
        );
        hmcc_review_test_expect_error(
            static function (): void {
                \Hmcc\People\PeopleService::faceCrop(99999999);
            },
            'face crop unknown observation',
            404
        );

        // --- API action permissions/CSRF + envelope ------------------------
        // Read as lead works.
        $apiList = \Hmcc\Api::handle('people.list', array());
        test_assert(
            is_array($apiList) && ($apiList['ok'] ?? null) === true
                && is_array($apiList['data'] ?? null),
            'people.list API should return ok envelope for lead, got ' . var_export($apiList, true)
        );
        // Mutation without CSRF forbidden.
        $apiNoCsrf = \Hmcc\Api::handle('people.confirm', array(
            'cluster_id' => $clusterD,
            'display_name' => 'Should Not Write',
        ));
        test_assert(
            is_array($apiNoCsrf) && ($apiNoCsrf['ok'] ?? null) === false
                && ($apiNoCsrf['status'] ?? null) === 403
                && ($apiNoCsrf['error']['code'] ?? null) === 'forbidden',
            'people.confirm without CSRF should be 403, got ' . var_export($apiNoCsrf, true)
        );
        // Read as viewer forbidden.
        setup_user(get_user($viewerUser));
        $apiViewerList = \Hmcc\Api::handle('people.list', array());
        test_assert(
            is_array($apiViewerList) && ($apiViewerList['ok'] ?? null) === false
                && ($apiViewerList['status'] ?? null) === 403,
            'viewer people.list should be forbidden, got ' . var_export($apiViewerList, true)
        );
        setup_user(get_user($leadUser));

        // --- text-field fallback smoke (demo default field 29) -------------
        hmcc_review_test_set_config(array('hmcc_person_field' => 29));
        $field29Before = get_resource_type_field(29);
        test_assert(
            is_array($field29Before) && (int) ($field29Before['type'] ?? -1) === FIELD_TYPE_TEXT_BOX_SINGLE_LINE,
            'demo field 29 should remain a single-line text field'
        );
        $rfF1 = hmcc_people_test_add_resource_face($resF);
        $rfG1 = hmcc_people_test_add_resource_face($resG);
        $obsF1 = hmcc_people_test_add_observation($resF, $rfF1);
        $obsG1 = hmcc_people_test_add_observation($resG, $rfG1);
        $textCluster = hmcc_people_test_add_cluster('candidate');
        hmcc_people_test_add_member($textCluster, $obsF1, $resF);
        hmcc_people_test_add_member($textCluster, $obsG1, $resG);
        $textConfirm = \Hmcc\People\PeopleService::confirmCluster($textCluster, 'Text Person', null, $leadUser);
        $textPersonId = (int) ($textConfirm['person']['id'] ?? 0);
        test_assert(
            $textPersonId > 0
                && array_key_exists('node_ref', $textConfirm)
                && $textConfirm['node_ref'] === null
                && hmcc_people_test_person($textPersonId)['node_ref'] === null,
            'text-mode confirm should create person with null node_ref, got ' . var_export($textConfirm, true)
        );
        test_assert(
            hmcc_people_test_resource_people($resF) === array('Text Person')
                && hmcc_people_test_resource_people($resG) === array('Text Person'),
            'text-mode confirm should add comma-separated name to field 29, got '
                . var_export(hmcc_people_test_resource_people($resF), true) . '/'
                . var_export(hmcc_people_test_resource_people($resG), true)
        );
        test_assert(
            hmcc_people_test_face_node($rfF1) === null && hmcc_people_test_face_node($rfG1) === null,
            'text mode must not set resource_face.node'
        );
        $textSearch = \Hmcc\Library::search(array('person' => 'Text Person'), 1, 20);
        $textSearchRefs = array_column($textSearch['items'] ?? array(), 'ref');
        test_assert(
            in_array($resF, $textSearchRefs, true) && in_array($resG, $textSearchRefs, true),
            'text-mode person name should be searchable via Library person filter, got ' . var_export($textSearchRefs, true)
        );
        // Idempotent rerun doesn't duplicate name.
        \Hmcc\People\PeopleService::confirmCluster($textCluster, 'Text Person', null, $leadUser);
        test_assert(
            hmcc_people_test_resource_people($resF) === array('Text Person'),
            'text-mode rerun should not duplicate the person name'
        );
        // Rename text person.
        \Hmcc\People\PeopleService::renamePerson($textPersonId, 'Text Renamed', $leadUser);
        test_assert(
            hmcc_people_test_resource_people($resF) === array('Text Renamed')
                && hmcc_people_test_resource_people($resG) === array('Text Renamed'),
            'text-mode rename should replace the name on assigned resources, got '
                . var_export(hmcc_people_test_resource_people($resF), true)
        );
        // Split G out of confirmed text cluster: G loses name; F keeps it.
        \Hmcc\People\PeopleService::splitFaces($textCluster, array($obsG1), $leadUser);
        test_assert(
            hmcc_people_test_resource_people($resF) === array('Text Renamed')
                && hmcc_people_test_resource_people($resG) === array(),
            'text-mode split should remove name only from resource losing all faces, got F='
                . var_export(hmcc_people_test_resource_people($resF), true) . ' G='
                . var_export(hmcc_people_test_resource_people($resG), true)
        );
        $field29After = get_resource_type_field(29);
        test_assert(
            is_array($field29After)
                && (int) ($field29After['type'] ?? -1) === FIELD_TYPE_TEXT_BOX_SINGLE_LINE,
            'text fallback must not alter core field 29 metadata'
        );
    } finally {
        setup_user(get_user(1));
        // Restore config (person field) before cleaning field.
        hmcc_review_test_restore_config($configSnapshot);
        $fixtureResourceIds = array_values(array_unique(array_filter(array_map('intval', $fixtures['resources'] ?? array()))));
        if (!empty($fixtureResourceIds)) {
            $resParams = ps_param_fill($fixtureResourceIds, 'i');
            ps_query(
                'UPDATE resource SET archive = 0 WHERE ref IN (' . ps_param_insert(count($fixtureResourceIds)) . ')',
                $resParams
            );
            ps_query(
                'DELETE FROM resource_custom_access WHERE resource IN (' . ps_param_insert(count($fixtureResourceIds)) . ')',
                $resParams
            );
        }
        $quarantineCollectionId = (int) ($fixtures['quarantine_collection_id'] ?? 0);
        if ($quarantineCollectionId > 0) {
            if (!empty($fixtures['quarantine_collection_created'])) {
                hmcc_review_test_delete_collections(array($quarantineCollectionId));
            } else {
                $linkedResource = (int) ($fixtures['quarantine_linked_resource'] ?? 0);
                if ($linkedResource > 0) {
                    ps_query(
                        'DELETE FROM collection_resource WHERE collection = ? AND resource = ?',
                        array('i', $quarantineCollectionId, 'i', $linkedResource)
                    );
                }
            }
        }
        hmcc_review_test_delete_resources($fixtures['resources'] ?? array());
        foreach (($fixtures['preview_files'] ?? array()) as $previewFile) {
            if (is_string($previewFile) && is_file($previewFile)) {
                @unlink($previewFile);
            }
        }
        // Remove disposable person field + its nodes.
        if ((int) ($fixtures['field'] ?? 0) > 0) {
            hmcc_review_test_delete_action_field((int) $fixtures['field'], $fixtures['label_baseline'] ?? $labelBaseline);
        }
        hmcc_review_test_delete_users_groups($fixtures['users'] ?? array(), $fixtures['groups'] ?? array());
        hmcc_review_test_remove_new_nodes_keywords(
            (int) ($baselines['node_max'] ?? 0),
            (int) ($baselines['keyword_max'] ?? 0)
        );
        // Delete only plugin rows created by this test (id > baseline, R17).
        ps_query(
            'DELETE FROM hmcc_face_cluster_member WHERE cluster_id > ? OR observation_id > ?',
            array('i', (int) $extraBaselines['hmcc_face_cluster'], 'i', (int) $extraBaselines['hmcc_face_observation'])
        );
        ps_query('DELETE FROM hmcc_face_cluster WHERE id > ?', array('i', (int) $extraBaselines['hmcc_face_cluster']));
        ps_query('DELETE FROM hmcc_face_observation WHERE id > ?', array('i', (int) $extraBaselines['hmcc_face_observation']));
        ps_query('DELETE FROM hmcc_person WHERE id > ?', array('i', (int) $extraBaselines['hmcc_person']));
        ps_query('DELETE FROM hmcc_audit WHERE id > ?', array('i', (int) $extraBaselines['hmcc_audit']));
        ps_query('DELETE FROM hmcc_job WHERE id > ?', array('i', (int) $extraBaselines['hmcc_job']));
        require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Review/Events.php';
        // Ensure text field 29 resource nodes created by test for deleted resources are gone;
        // remove new nodes/keywords already covers text-field nodes > baseline.
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
        $GLOBALS['get_collection_cache'] = array();
        clear_query_cache('schema');
        clear_query_cache('plugins');
        setup_user(get_user(1));
    }
}
