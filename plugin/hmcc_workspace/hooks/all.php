<?php
/**
 * HMCC Workspace global hook file.
 *
 * Applies HMCC library-scoped filters (hidden collections, event/person
 * predicates) inside ResourceSpace's permission-aware search query so results
 * stay bounded and are never filtered by an unbounded full scan.
 *
 * css/style.css is auto-loaded by ResourceSpace on legacy pages.
 */

function HookHmcc_workspaceAllSearch_pipeline_setup($search, $select, $sql_join, $sql_filter, $sql)
{
    if (!class_exists('Hmcc\\Library', false)) {
        require_once __DIR__ . '/../include/Library.php';
    }
    \Hmcc\Library::applySearchPipelineFilters($sql_filter);
}
