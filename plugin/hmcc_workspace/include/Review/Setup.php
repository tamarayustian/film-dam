<?php
/**
 * HMCC Review setup: workspace/collection mapping and action taxonomy seed.
 *
 * Collections are modeled with ResourceSpace core collections:
 *   <workspace>
 *     Library        visible to library viewers
 *     _Review         private, FILM reviewers/leads/admins only
 *     _Quarantine    private, FILM leads/admins only
 *
 * Field/collection IDs are persisted in the plugin config (spec §5.8).
 */

namespace Hmcc\Review;

use Hmcc\Api;
use Hmcc\Auth;
use Hmcc\Library;

require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';

class Setup
{
    public const WORKSPACE_DEFAULT_NAME = 'HMCC FILM Library';
    public const LIBRARY_COLLECTION = 'Library';
    public const REVIEW_COLLECTION = '_Review';
    public const QUARANTINE_COLLECTION = '_Quarantine';

    /**
     * Ensure the workspace has Library/_Review/_Quarantine collections with
     * the required ACLs, verify configured fields, seed action-label nodes and
     * persist collection IDs into plugin config. Idempotent.
     *
     * @return array{library_id:int,review_id:int,quarantine_id:int}
     */
    public static function ensureStructure(int $workspaceId): array
    {
        self::requireSetupAccess();

        // Validate fields before creating anything so a misconfigured setup
        // never leaves partial collections behind.
        $personField = Library::configInt('hmcc_person_field', 0);
        self::assertPersonField($personField);
        $actionField = Library::configInt('hmcc_action_field', 0);
        self::assertActionField($actionField);

        $workspace = self::resolveWorkspace($workspaceId);
        $workspaceId = (int) $workspace['ref'];
        $ownerId = (int) ($workspace['user'] ?? 0);
        if ($ownerId <= 0) {
            $ownerId = (int) ($GLOBALS['userref'] ?? 0);
        }

        $libraryId = self::findOrCreateChild($workspaceId, self::LIBRARY_COLLECTION, $ownerId, 0);
        $reviewId = self::findOrCreateChild($workspaceId, self::REVIEW_COLLECTION, $ownerId, 1);
        $quarantineId = self::findOrCreateChild($workspaceId, self::QUARANTINE_COLLECTION, $ownerId, 1);

        // Workspace itself is readable by all internal groups; it holds no
        // resources directly. Library is shared with all library viewers.
        // Hidden collections get exact role-group ACLs so general viewers
        // never inherit access.
        self::setGroupAccess($workspaceId, self::allGroupIds());
        self::setGroupAccess($libraryId, self::allGroupIds());
        self::setExactGroupAccess($reviewId, self::reviewerGroupIds());
        self::setExactGroupAccess($quarantineId, self::leadGroupIds());

        self::ensureActionLabelNodes($actionField);

        // Persist config while preserving unrelated plugin settings.
        $stored = function_exists('get_plugin_config') ? get_plugin_config('hmcc_workspace') : null;
        $config = is_array($stored) ? $stored : array();
        $config['hmcc_library_workspace_id'] = $workspaceId;
        $config['hmcc_library_collection_id'] = $libraryId;
        $config['hmcc_staging_collection_id'] = $reviewId;
        $config['hmcc_quarantine_collection_id'] = $quarantineId;
        set_plugin_config('hmcc_workspace', $config);

        foreach (array(
            'hmcc_library_workspace_id',
            'hmcc_library_collection_id',
            'hmcc_staging_collection_id',
            'hmcc_quarantine_collection_id',
        ) as $key) {
            $GLOBALS[$key] = (int) $config[$key];
        }

        $GLOBALS['get_collection_cache'] = array();
        clear_query_cache('schema');
        clear_query_cache('plugins');

        return array(
            'library_id' => $libraryId,
            'review_id' => $reviewId,
            'quarantine_id' => $quarantineId,
        );
    }

    public static function requireSetupAccess(): void
    {
        if (!Auth::isAuthenticated()) {
            Api::error('unauthenticated', 'Authentication required', 401);
        }
        if (!Auth::can('hmcc_manage_events')) {
            Api::error('forbidden', 'You do not have permission to perform this action', 403);
        }
    }

    private static function assertPersonField(int $field): void
    {
        $info = $field > 0 ? get_resource_type_field($field) : false;
        if (!is_array($info)) {
            Api::error('person_field_unavailable', 'Configured person field does not exist', 400);
        }
        $type = (int) ($info['type'] ?? -1);
        $textTypes = $GLOBALS['TEXT_FIELD_TYPES'] ?? array(
            FIELD_TYPE_TEXT_BOX_SINGLE_LINE,
            FIELD_TYPE_TEXT_BOX_MULTI_LINE,
            FIELD_TYPE_TEXT_BOX_LARGE_MULTI_LINE,
            FIELD_TYPE_TEXT_BOX_FORMATTED_AND_TINYMCE,
        );
        $listTypes = $GLOBALS['FIXED_LIST_FIELD_TYPES'] ?? array(
            FIELD_TYPE_CHECK_BOX_LIST,
            FIELD_TYPE_DROP_DOWN_LIST,
            FIELD_TYPE_CATEGORY_TREE,
            FIELD_TYPE_DYNAMIC_KEYWORDS_LIST,
            FIELD_TYPE_RADIO_BUTTONS,
        );
        if (!in_array($type, array_map('intval', $textTypes), true)
            && !in_array($type, array_map('intval', $listTypes), true)
        ) {
            Api::error('person_field_unavailable', 'Configured person field type is not supported', 400);
        }
    }

    private static function assertActionField(int $field): void
    {
        if ($field <= 0) {
            Api::error('action_field_unavailable', 'Action field is not configured (hmcc_action_field)', 400);
        }
        $info = get_resource_type_field($field);
        if (!is_array($info)) {
            Api::error('action_field_unavailable', 'Configured action field does not exist', 400);
        }
        if ((int) ($info['type'] ?? -1) !== FIELD_TYPE_DYNAMIC_KEYWORDS_LIST) {
            Api::error('action_field_unavailable', 'Action field must be a Dynamic Keywords List field', 400);
        }
    }

    private static function resolveWorkspace(int $workspaceId): array
    {
        if ($workspaceId > 0) {
            $workspace = get_collection($workspaceId, true);
            if (!is_array($workspace)) {
                Api::error('workspace_not_found', 'Library workspace not found', 404);
            }
            return $workspace;
        }

        $configured = Library::configInt('hmcc_library_workspace_id', 0);
        if ($configured > 0) {
            $workspace = get_collection($configured, true);
            if (is_array($workspace)) {
                return $workspace;
            }
        }

        $rows = ps_query(
            'SELECT ref FROM collection WHERE name = ? AND (parent IS NULL OR parent = 0) ORDER BY ref ASC LIMIT 1',
            array('s', self::WORKSPACE_DEFAULT_NAME)
        );
        if (count($rows) > 0) {
            $workspace = get_collection((int) $rows[0]['ref'], true);
            if (is_array($workspace)) {
                return $workspace;
            }
        }

        $owner = (int) ($GLOBALS['userref'] ?? 0);
        $created = (int) create_collection(
            $owner,
            self::WORKSPACE_DEFAULT_NAME,
            0,
            0,
            0,
            false,
            array('type' => COLLECTION_TYPE_STANDARD)
        );
        if ($created <= 0) {
            Api::error('setup_failed', 'Could not create the library workspace collection', 500);
        }
        $workspace = get_collection($created, true);
        if (!is_array($workspace)) {
            Api::error('setup_failed', 'Could not load the created library workspace collection', 500);
        }
        return $workspace;
    }

    private static function findOrCreateChild(int $workspaceId, string $name, int $ownerId, int $allowChanges): int
    {
        $rows = ps_query(
            'SELECT ref FROM collection WHERE parent = ? AND name = ? AND type = ? ORDER BY ref ASC',
            array('i', $workspaceId, 's', $name, 'i', COLLECTION_TYPE_STANDARD)
        );
        if (count($rows) > 1) {
            Api::error(
                'duplicate_collection',
                "Multiple '$name' collections exist under this workspace; resolve the duplicates first",
                409
            );
        }
        if (count($rows) === 1) {
            return (int) $rows[0]['ref'];
        }
        $ref = (int) create_collection(
            $ownerId,
            $name,
            $allowChanges,
            0,
            0,
            false,
            array(
                'parent' => $workspaceId,
                'type' => COLLECTION_TYPE_STANDARD,
            )
        );
        if ($ref <= 0) {
            Api::error('setup_failed', "Could not create collection '$name'", 500);
        }
        return $ref;
    }

    /**
     * @return list<int>
     */
    public static function allGroupIds(): array
    {
        return array_map(
            'intval',
            ps_array('SELECT ref AS value FROM usergroup ORDER BY ref', array())
        );
    }

    /**
     * System/admin groups implicitly hold all plugin capabilities. Auth::can()
     * defines the admin exemption strictly via checkperm('a'); groups that
     * only have 'v' (view all resources) are viewers of the library, not FILM
     * reviewers/leads, and must not receive hidden collection/resource access.
     *
     * @return list<int>
     */
    public static function adminGroupIds(): array
    {
        return self::groupsWithAnyPermission(array('a'));
    }

    /**
     * Groups allowed into _Review (FILM reviewers, leads and admins).
     *
     * @return list<int>
     */
    public static function reviewerGroupIds(): array
    {
        return array_values(array_unique(array_merge(
            self::groupsWithAnyPermission(array('hmcc_review', 'hmcc_manage_events')),
            self::adminGroupIds()
        )));
    }

    /**
     * Groups allowed into _Quarantine (FILM leads and admins).
     *
     * @return list<int>
     */
    public static function leadGroupIds(): array
    {
        return array_values(array_unique(array_merge(
            self::groupsWithAnyPermission(array('hmcc_manage_events', 'hmcc_job_admin')),
            self::adminGroupIds()
        )));
    }

    /**
     * @param list<string> $permissions
     * @return list<int>
     */
    private static function groupsWithAnyPermission(array $permissions): array
    {
        $rows = ps_query('SELECT ref, permissions FROM usergroup ORDER BY ref', array());
        $ids = array();
        foreach ($rows as $row) {
            $tokens = array_map('trim', explode(',', (string) ($row['permissions'] ?? '')));
            if (count(array_intersect($permissions, $tokens)) > 0) {
                $ids[] = (int) $row['ref'];
            }
        }
        return array_values(array_unique($ids));
    }

    private static function setGroupAccess(int $collectionId, array $groupIds): void
    {
        foreach (array_values(array_unique(array_map('intval', $groupIds))) as $groupId) {
            if ($groupId <= 0) {
                continue;
            }
            ps_query(
                'INSERT IGNORE INTO usergroup_collection (usergroup, collection, request_feedback) VALUES (?, ?, 0)',
                array('i', $groupId, 'i', $collectionId)
            );
        }
        $GLOBALS['get_collection_cache'] = array();
        clear_query_cache('collection_access');
    }

    private static function setExactGroupAccess(int $collectionId, array $groupIds): void
    {
        $allowed = array_values(array_unique(array_filter(array_map('intval', $groupIds))));
        ps_query('DELETE FROM usergroup_collection WHERE collection = ?', array('i', $collectionId));
        self::setGroupAccess($collectionId, $allowed);

        // Remove direct user shares for users outside the allowed groups so a
        // stale share cannot expose hidden collections to general viewers.
        $rows = ps_query(
            'SELECT uc.user, u.usergroup
               FROM user_collection uc
          LEFT JOIN user u ON u.ref = uc.user
              WHERE uc.collection = ?',
            array('i', $collectionId)
        );
        foreach ($rows as $row) {
            $userGroupId = (int) ($row['usergroup'] ?? 0);
            if (!in_array($userGroupId, $allowed, true)) {
                ps_query(
                    'DELETE FROM user_collection WHERE collection = ? AND user = ?',
                    array('i', $collectionId, 'i', (int) $row['user'])
                );
            }
        }
    }

    /**
     * Ensure each action-label taxonomy row points at a node in the configured
     * Dynamic Keywords List field.
     */
    private static function ensureActionLabelNodes(int $field): void
    {
        $labels = ps_query('SELECT label, node_ref FROM hmcc_action_label ORDER BY label', array());
        foreach ($labels as $row) {
            $label = (string) $row['label'];
            $nodeRef = $row['node_ref'] === null ? 0 : (int) $row['node_ref'];
            if ($nodeRef > 0) {
                $valid = (int) ps_value(
                    'SELECT COUNT(*) AS `value` FROM node WHERE ref = ? AND resource_type_field = ?',
                    array('i', $nodeRef, 'i', $field),
                    0
                );
                if ($valid > 0) {
                    continue;
                }
            }
            $nodeRef = (int) get_node_id($label, $field);
            if ($nodeRef <= 0) {
                $nodeRef = (int) set_node(null, $field, $label, null, null);
            }
            if ($nodeRef <= 0) {
                Api::error('action_field_unavailable', "Could not create action taxonomy node for '$label'", 500);
            }
            ps_query(
                'UPDATE hmcc_action_label SET node_ref = ? WHERE label = ?',
                array('i', $nodeRef, 's', $label)
            );
        }
        clear_query_cache('schema');
    }
}
