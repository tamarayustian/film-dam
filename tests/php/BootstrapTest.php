<?php
/**
 * Schema/bootstrap smoke test.
 *
 * Asserts the hmcc_workspace plugin YAML loads with the expected title, that
 * all 14 hmcc_* tables plus the ten action-label seed rows exist, and that the
 * spec §5 UNIQUE keys and NOT NULL constraints are enforced in the running DB.
 * Read-only: performs no demo DB mutations.
 */
function test_bootstrap()
{
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Schema.php';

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

    if (count($missing) > 0) {
        // Nothing further is meaningful without the tables.
        return;
    }

    // 3. Ten action-label seed rows.
    $count = (int) ps_value("SELECT COUNT(*) AS `value` FROM hmcc_action_label", array(), 0);
    test_assert($count === 10, 'expected 10 hmcc_action_label seed rows, found ' . $count);

    // 4. Spec §5 unique keys exist and are enforced (Non_unique = 0).
    foreach (hmcc_unique_constraints() as $table => $indexes) {
        foreach ($indexes as $name => $columns) {
            $r = ps_query(
                "SELECT NON_UNIQUE FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?
                 LIMIT 1",
                array('s', $table, 's', $name)
            );
            test_assert(
                count($r) > 0 && (int) $r[0]['NON_UNIQUE'] === 0,
                "unique key $table.$name (" . implode(',', $columns) . ") not enforced"
            );
        }
    }

    // 5. Required (NOT NULL) columns are enforced.
    foreach (hmcc_not_null_constraints() as $table => $columns) {
        foreach ($columns as $column) {
            $r = ps_query(
                "SELECT IS_NULLABLE FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?",
                array('s', $table, 's', $column)
            );
            test_assert(
                count($r) > 0 && strtoupper($r[0]['IS_NULLABLE']) === 'NO',
                "column $table.$column should be NOT NULL"
            );
        }
    }
}
