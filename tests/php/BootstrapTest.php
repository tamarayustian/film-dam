<?php
/**
 * Schema/bootstrap smoke test.
 *
 * Asserts the hmcc_workspace plugin YAML loads with the expected title and
 * that all 14 hmcc_* tables plus the ten action-label seed rows exist.
 * Read-only: performs no demo DB mutations.
 */
function test_bootstrap()
{
    // 1. Plugin YAML loads with the expected title.
    $yaml = get_plugin_yaml('hmcc_workspace');
    test_assert($yaml !== false, 'plugin yaml not found for hmcc_workspace');
    if ($yaml !== false) {
        test_assert(
            isset($yaml['title']) && $yaml['title'] === 'HMCC Workspace',
            'plugin title mismatch: expected "HMCC Workspace", got '
                . var_export($yaml['title'] ?? null, true)
        );
    }

    // 2. All 14 hmcc_* tables exist (spec §5.1-5.7).
    $expected = array(
        'hmcc_event',
        'hmcc_batch',
        'hmcc_item',
        'hmcc_duplicate_run',
        'hmcc_duplicate_group',
        'hmcc_duplicate_member',
        'hmcc_action_label',
        'hmcc_action_suggestion',
        'hmcc_person',
        'hmcc_face_observation',
        'hmcc_face_cluster',
        'hmcc_face_cluster_member',
        'hmcc_job',
        'hmcc_audit',
    );

    $rows = ps_query("SHOW TABLES LIKE 'hmcc\\_%'", array(), '', -1, false);
    $found = array();
    foreach ($rows as $row) {
        $found[] = reset($row);
    }
    $missing = array_diff($expected, $found);
    test_assert(count($missing) === 0, 'missing tables: ' . implode(', ', $missing));

    // 3. Ten action-label seed rows (only when the table exists, so a missing
    //    schema fails cleanly above rather than erroring here).
    if (count($missing) === 0) {
        $count = (int) ps_value("SELECT COUNT(*) AS `value` FROM hmcc_action_label", array(), 0);
        test_assert($count === 10, 'expected 10 hmcc_action_label seed rows, found ' . $count);
    }
}
