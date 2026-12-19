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

/**
 * Lightweight legacy-page brand polish only. The modern SPA shell renders
 * its own <head> and does not include the legacy ResourceSpace header, so
 * this hook never affects pages/index.php.
 */
function HookHmcc_workspaceAllAdditionalheaderjs()
{
    echo '<meta name="theme-color" content="#00558c">' . "\n";
}

/**
 * Allow the core upload_file() permission check only while our Uploader has
 * already verified hmcc_review capability and batch assignment.
 */
function HookHmcc_workspaceAllUpload_file_permission_check_override()
{
    if (!class_exists('Hmcc\\Review\\Uploader', false)) {
        return false;
    }
    return \Hmcc\Review\Uploader::isInternalUpload();
}

/**
 * Allow core delete_resource() to permanently clean up a failed staging
 * resource created by our uploader (internal failure cleanup only).
 */
function HookHmcc_workspaceAllCheck_single_delete()
{
    $uploaderDelete = class_exists('Hmcc\\Review\\Uploader', false) && \Hmcc\Review\Uploader::isInternalDelete();
    $quarantineDelete = class_exists('Hmcc\\Review\\Quarantine', false) && \Hmcc\Review\Quarantine::isInternalDelete();
    return $uploaderDelete || $quarantineDelete;
}

/**
 * Keep ResourceSpace core delete_resource() errors catchable during internal
 * staging cleanup, even if an earlier core call cleared use_error_exception.
 */
function HookHmcc_workspaceAllBeforedeleteresourcefromdb($ref)
{
    if (class_exists('Hmcc\\Review\\Uploader', false) && \Hmcc\Review\Uploader::isInternalDelete()) {
        $GLOBALS['use_error_exception'] = true;
        return;
    }
    if (class_exists('Hmcc\\Review\\Quarantine', false) && \Hmcc\Review\Quarantine::isInternalDelete()) {
        $GLOBALS['use_error_exception'] = true;
    }
}
