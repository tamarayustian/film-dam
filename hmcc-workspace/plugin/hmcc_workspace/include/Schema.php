<?php
/**
 * HMCC Workspace schema constraint installer.
 *
 * ResourceSpace's CheckDBStruct() creates tables and plain (non-unique)
 * indexes, but it never emits UNIQUE or NOT NULL clauses. This module applies
 * the spec §5 unique keys and required-column NOT NULL constraints after
 * CheckDBStruct(), idempotently, so the running database carries the intended
 * data-integrity guarantees. No ResourceSpace core files are modified.
 */

/**
 * Spec §5 unique keys: table => [index name => [columns...]].
 */
function hmcc_unique_constraints(): array
{
    return array(
        'hmcc_event' => array(
            'uq_event_date_slug' => array('event_date', 'event_slug'),
            'uq_event_date_name' => array('event_date', 'display_name'),
        ),
        'hmcc_batch' => array(
            'uq_event_card' => array('event_id', 'card_label'),
        ),
        'hmcc_item' => array(
            'uq_resource_id' => array('resource_id'),
            'uq_batch_filename_size' => array('batch_id', 'original_filename', 'file_size'),
            'uq_event_sequence' => array('event_id', 'final_sequence'),
        ),
        'hmcc_action_suggestion' => array(
            'uq_suggestion' => array('resource_id', 'label', 'provider', 'model', 'prompt_version'),
        ),
        'hmcc_person' => array(
            'uq_node_ref' => array('node_ref'),
        ),
        'hmcc_face_observation' => array(
            // UNIQUE(source, source_ref) only ever constrains photo faces
            // (source=resource_face, source_ref=resource_face.ref). Sampled
            // video frames store source_ref=NULL, and NULLs are allowed to
            // repeat under a UNIQUE key, which is exactly the intended
            // semantics described in spec §5.6.
            'uq_source_ref' => array('source', 'source_ref'),
        ),
        'hmcc_face_cluster_member' => array(
            'uq_observation' => array('observation_id'),
        ),
        'hmcc_job' => array(
            'uq_dedupe_key' => array('dedupe_key'),
        ),
    );
}

/**
 * Spec §5 required (NOT NULL) columns: table => [columns...].
 *
 * Excludes primary-key and auto_increment columns, which the DB already
 * marks NOT NULL.
 */
function hmcc_not_null_constraints(): array
{
    return array(
        'hmcc_event' => array('event_date', 'display_name', 'event_slug', 'library_workspace_id', 'timezone', 'status', 'reopen_count'),
        'hmcc_batch' => array('event_id', 'card_label', 'clock_offset_seconds', 'status'),
        'hmcc_item' => array('resource_id', 'event_id', 'batch_id', 'original_filename', 'file_sha256', 'analysis_state', 'review_state', 'deferred'),
        'hmcc_duplicate_run' => array('event_id'),
        'hmcc_duplicate_group' => array('event_id', 'run_id'),
        'hmcc_action_suggestion' => array('resource_id', 'label', 'provider', 'prompt_version', 'status', 'node_owned'),
        'hmcc_person' => array('status'),
        'hmcc_face_observation' => array('resource_id', 'source', 'embedding_blob'),
        'hmcc_face_cluster' => array('status'),
        'hmcc_face_cluster_member' => array('resource_id', 'is_reference'),
        'hmcc_job' => array('type', 'status', 'priority', 'attempts', 'max_attempts', 'rerun_requested'),
        'hmcc_audit' => array('action', 'object_type', 'object_id'),
    );
}

/**
 * Apply all spec §5 unique keys and NOT NULL constraints (idempotent).
 * Call after CheckDBStruct() has created tables/indexes/seed rows.
 */
function hmcc_apply_schema_constraints(): void
{
    foreach (hmcc_unique_constraints() as $table => $indexes) {
        foreach ($indexes as $name => $columns) {
            hmcc_ensure_unique_index($table, $name, $columns);
        }
    }
    foreach (hmcc_not_null_constraints() as $table => $columns) {
        foreach ($columns as $column) {
            hmcc_ensure_not_null($table, $column);
        }
    }
    hmcc_ensure_event_quarantine_deadline();
    hmcc_ensure_action_suggestion_node_owned();
    hmcc_ensure_job_rerun_requested();
}

/**
 * Ensure hmcc_event.quarantine_deadline exists (CheckDBStruct adds it for new
 * and existing installs; this is an idempotent backstop) and backfill it for
 * events finalized before the column existed. The event-level deadline keeps
 * the irreversible purge boundary even after rejected item rows are purged.
 */
function hmcc_ensure_event_quarantine_deadline(): void
{
    $rows = ps_query(
        "SELECT COLUMN_TYPE
           FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'hmcc_event' AND column_name = 'quarantine_deadline'
          LIMIT 1",
        array(),
        '',
        -1,
        false
    );
    if (count($rows) === 0) {
        ps_query('ALTER TABLE `hmcc_event` ADD COLUMN `quarantine_deadline` DATETIME NULL', array(), '', -1, false);
    }
    ps_query(
        "UPDATE hmcc_event e
            SET e.quarantine_deadline = (
                SELECT MIN(i.purge_after)
                  FROM hmcc_item i
                  JOIN hmcc_batch b ON b.id = i.batch_id
                 WHERE i.event_id = e.id
                   AND i.review_state = 'reject'
                   AND i.purge_after IS NOT NULL
                   AND b.status <> 'void'
            )
          WHERE e.quarantine_deadline IS NULL
            AND EXISTS (
                SELECT 1
                  FROM hmcc_item i
                  JOIN hmcc_batch b ON b.id = i.batch_id
                 WHERE i.event_id = e.id
                   AND i.review_state = 'reject'
                   AND i.purge_after IS NOT NULL
                   AND b.status <> 'void'
            )",
        array(),
        '',
        -1,
        false
    );
}

/**
 * Ensure hmcc_action_suggestion.node_owned exists as NOT NULL DEFAULT 0
 * (idempotent backstop for existing installs; CheckDBStruct also adds it from
 * dbstruct when missing). Owners are human-approved suggestions that actually
 * added the shared core node, so rejecting/resetting suggestions never removes
 * manual pre-existing tags.
 */
function hmcc_ensure_action_suggestion_node_owned(): void
{
    $rows = ps_query(
        "SELECT IS_NULLABLE, COLUMN_DEFAULT
           FROM information_schema.columns
          WHERE table_schema = DATABASE()
            AND table_name = 'hmcc_action_suggestion'
            AND column_name = 'node_owned'
          LIMIT 1",
        array(),
        '',
        -1,
        false
    );
    if (count($rows) === 0) {
        ps_query(
            "ALTER TABLE `hmcc_action_suggestion`
                ADD COLUMN `node_owned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `analysis_run`",
            array(),
            '',
            -1,
            false
        );
        return;
    }
    $nullable = strtoupper((string) ($rows[0]['IS_NULLABLE'] ?? '')) === 'YES';
    $default = (string) ($rows[0]['COLUMN_DEFAULT'] ?? '');
    if ($nullable || $default !== '0') {
        if ($nullable) {
            ps_query(
                'UPDATE hmcc_action_suggestion SET node_owned = 0 WHERE node_owned IS NULL',
                array(),
                '',
                -1,
                false
            );
        }
        ps_query(
            'ALTER TABLE `hmcc_action_suggestion`
                MODIFY COLUMN `node_owned` TINYINT(1) NOT NULL DEFAULT 0',
            array(),
            '',
            -1,
            false
        );
    }
}

/**
 * Ensure hmcc_job.rerun_requested exists as TINYINT(1) NOT NULL DEFAULT 0
 * (idempotent backstop for existing installs; CheckDBStruct also adds it from
 * dbstruct when missing). Enqueue while a dedupe job is running sets 1 so the
 * worker knows to run again after finishing; terminal requeues reset 0.
 */
function hmcc_ensure_job_rerun_requested(): void
{
    $rows = ps_query(
        "SELECT IS_NULLABLE, COLUMN_DEFAULT
           FROM information_schema.columns
          WHERE table_schema = DATABASE()
            AND table_name = 'hmcc_job'
            AND column_name = 'rerun_requested'
          LIMIT 1",
        array(),
        '',
        -1,
        false
    );
    if (count($rows) === 0) {
        ps_query(
            "ALTER TABLE `hmcc_job`
                ADD COLUMN `rerun_requested` TINYINT(1) NOT NULL DEFAULT 0 AFTER `finished_at`",
            array(),
            '',
            -1,
            false
        );
        return;
    }
    $nullable = strtoupper((string) ($rows[0]['IS_NULLABLE'] ?? '')) === 'YES';
    $default = (string) ($rows[0]['COLUMN_DEFAULT'] ?? '');
    if ($nullable || $default !== '0') {
        if ($nullable) {
            ps_query(
                'UPDATE hmcc_job SET rerun_requested = 0 WHERE rerun_requested IS NULL',
                array(),
                '',
                -1,
                false
            );
        }
        ps_query(
            'ALTER TABLE `hmcc_job`
                MODIFY COLUMN `rerun_requested` TINYINT(1) NOT NULL DEFAULT 0',
            array(),
            '',
            -1,
            false
        );
    }
}

function hmcc_ensure_unique_index(string $table, string $name, array $columns): void
{
    $rows = ps_query(
        "SELECT NON_UNIQUE FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?
         LIMIT 1",
        array('s', $table, 's', $name),
        '',
        -1,
        false
    );
    if (count($rows) > 0 && (int) $rows[0]['NON_UNIQUE'] === 0) {
        return; // Already a unique index.
    }
    if (count($rows) > 0) {
        // CheckDBStruct created a non-unique index with this name; drop it
        // before re-adding as UNIQUE.
        ps_query("ALTER TABLE `$table` DROP INDEX `$name`", array(), '', -1, false);
    }
    $cols = implode(',', array_map(static fn($c) => "`$c`", $columns));
    ps_query("ALTER TABLE `$table` ADD UNIQUE KEY `$name` ($cols)", array(), '', -1, false);
}

function hmcc_ensure_not_null(string $table, string $column): void
{
    $rows = ps_query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
         FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?",
        array('s', $table, 's', $column),
        '',
        -1,
        false
    );
    if (count($rows) === 0 || strtoupper($rows[0]['IS_NULLABLE']) === 'NO') {
        return; // Column missing, or already NOT NULL.
    }

    $sql = "ALTER TABLE `$table` MODIFY COLUMN `$column` "
        . $rows[0]['COLUMN_TYPE'] . ' NOT NULL'
        . hmcc_default_clause($rows[0]['COLUMN_DEFAULT']);
    ps_query($sql, array(), '', -1, false);
}

/**
 * Render a " DEFAULT ..." clause from an information_schema COLUMN_DEFAULT.
 *
 * MariaDB returns string/enum defaults already single-quoted; MySQL 8 returns
 * them bare. Normalise both so the value is re-applied verbatim without
 * dropping the default during MODIFY.
 */
function hmcc_default_clause($default): string
{
    if ($default === null || $default === '') {
        return '';
    }
    $d = trim((string) $default);
    if (strtoupper($d) === 'NULL') {
        return ''; // information_schema reports "no default" as the literal 'NULL'.
    }
    $already_quoted = strlen($d) >= 2 && $d[0] === "'" && substr($d, -1) === "'";
    if ($already_quoted
        || is_numeric($d)
        || strtoupper($d) === 'CURRENT_TIMESTAMP'
    ) {
        return " DEFAULT $d";
    }
    return " DEFAULT '" . str_replace("'", "''", $d) . "'";
}
