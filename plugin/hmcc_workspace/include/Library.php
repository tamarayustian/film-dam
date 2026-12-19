<?php
/**
 * Permission-aware Library read/edit operations for the HMCC Workspace plugin.
 *
 * Listing uses ResourceSpace's permission-aware do_search(); access decisions
 * use core get_resource_access()/get_edit_access(); writes use core update_field
 * and node helpers. Hidden _Review/_Quarantine collections never surface
 * through this library API.
 */

namespace Hmcc;

require_once __DIR__ . '/../hooks/all.php';

class Library
{
    public const DEFAULT_PER_PAGE = 48;

    /** @var list<array{sql:string,params:array}>|null */
    private static ?array $searchPipelineFilters = null;

    /**
     * Resolve an integer plugin setting, preferring stored plugin config over
     * config.php defaults loaded into globals.
     */
    public static function configInt(string $key, int $default = 0): int
    {
        $stored = function_exists('get_plugin_config') ? get_plugin_config('hmcc_workspace') : null;
        if (is_array($stored) && array_key_exists($key, $stored) && is_numeric($stored[$key])) {
            return (int) $stored[$key];
        }
        if (isset($GLOBALS[$key]) && is_numeric($GLOBALS[$key])) {
            return (int) $GLOBALS[$key];
        }
        return $default;
    }

    /**
     * Search the library with ResourceSpace ACL enforcement.
     *
     * @param array{q?:string,event_id?:int|string,person?:string,action?:string,media_type?:string,sort?:string} $filters
     * @return array{items:list<array>,total:int,page:int,per_page:int}
     */
    public static function search(array $filters, int $page = 1, int $perPage = self::DEFAULT_PER_PAGE, string $order = 'date_desc'): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $empty = array('items' => array(), 'total' => 0, 'page' => $page, 'per_page' => $perPage);

        $q = isset($filters['q']) && is_scalar($filters['q']) ? trim((string) $filters['q']) : '';
        $mediaType = isset($filters['media_type']) && is_scalar($filters['media_type'])
            ? strtolower(trim((string) $filters['media_type']))
            : '';
        $sortKey = isset($filters['sort']) && is_scalar($filters['sort']) && trim((string) $filters['sort']) !== ''
            ? trim((string) $filters['sort'])
            : $order;

        $restypes = '';
        if ($mediaType !== '') {
            $mapped = self::restypesForMediaType($mediaType);
            if ($mapped === null) {
                return $empty;
            }
            $restypes = $mapped;
        }

        $tokens = array();
        $sqlFilters = array();

        $actionFilter = isset($filters['action']) && is_scalar($filters['action'])
            ? trim((string) $filters['action'])
            : '';
        if ($actionFilter !== '') {
            $actionField = self::configInt('hmcc_action_field', 0);
            $labels = self::actionLabels();
            $actionMap = $actionField > 0 ? self::actionNodeMap($actionField) : array();
            if (!isset($labels[$actionFilter]) || !isset($actionMap[$actionFilter])) {
                return $empty;
            }
            $tokens[] = '@@' . $actionMap[$actionFilter];
        }

        $personFilter = isset($filters['person']) && is_scalar($filters['person'])
            ? trim((string) $filters['person'])
            : '';
        if ($personFilter !== '') {
            $personField = self::configInt('hmcc_person_field', 0);
            $personMode = self::personFieldMode($personField);
            if ($personMode === 'text') {
                $sqlFilters[] = array(
                    'sql' => 'EXISTS (SELECT 1 FROM resource_node hmcc_person_rn INNER JOIN node hmcc_person_n ON hmcc_person_n.ref = hmcc_person_rn.node WHERE hmcc_person_rn.resource = r.ref AND hmcc_person_n.resource_type_field = ? AND (hmcc_person_n.name = ? OR FIND_IN_SET(?, REPLACE(hmcc_person_n.name, \', \', \',\')) > 0))',
                    'params' => array('i', $personField, 's', $personFilter, 's', $personFilter),
                );
            } elseif ($personMode === 'nodes') {
                $nodeId = (int) get_node_id($personFilter, $personField);
                if ($nodeId <= 0) {
                    return $empty;
                }
                $tokens[] = '@@' . $nodeId;
            } else {
                return $empty;
            }
        }

        $searchParts = array($q);
        foreach ($tokens as $token) {
            $searchParts[] = $token;
        }
        $searchString = trim(implode(' ', array_filter($searchParts, static fn($part) => $part !== '')));

        if (isset($filters['event_id']) && $filters['event_id'] !== '' && $filters['event_id'] !== null) {
            $eventId = is_numeric($filters['event_id']) ? (int) $filters['event_id'] : 0;
            if ($eventId <= 0) {
                return $empty;
            }
            $eventFilter = self::eventSearchCondition($eventId);
            if ($eventFilter === null) {
                return $empty;
            }
            $sqlFilters[] = $eventFilter;
        }

        $hiddenFilter = self::hiddenSearchCondition();
        if ($hiddenFilter !== null) {
            array_unshift($sqlFilters, $hiddenFilter);
        }

        $sortMap = array(
            'date_desc' => array('date', 'desc'),
            'date_asc' => array('date', 'asc'),
            'title_asc' => array('title', 'asc'),
            'title_desc' => array('title', 'desc'),
            'relevance' => array('relevance', 'desc'),
        );
        list($orderBy, $sortDir) = $sortMap[$sortKey] ?? $sortMap['date_desc'];

        $offset = ($page - 1) * $perPage;
        self::$searchPipelineFilters = $sqlFilters;
        try {
            $result = do_search(
                search: $searchString,
                restypes: $restypes,
                order_by: $orderBy,
                archive: '0',
                fetchrows: array($offset, $perPage),
                sort: $sortDir,
                stats_logging: false,
                return_refs_only: true
            );
        } finally {
            self::$searchPipelineFilters = null;
        }

        $rows = is_array($result) && isset($result['data']) && is_array($result['data'])
            ? $result['data']
            : array();
        $refs = array();
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['ref'])) {
                $refs[] = (int) $row['ref'];
            } elseif (is_numeric($row)) {
                $refs[] = (int) $row;
            }
        }

        $total = (int) ($result['total'] ?? 0);
        $pageRefs = array_slice($refs, 0, $perPage);
        if (empty($pageRefs)) {
            return array('items' => array(), 'total' => $total, 'page' => $page, 'per_page' => $perPage);
        }

        return array(
            'items' => self::buildItems($pageRefs),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        );
    }

    /**
     * Apply library-scoped SQL predicates inside core do_search().
     *
     * @param mixed $sqlFilter PreparedStatementQuery built by search_filter()
     */
    public static function applySearchPipelineFilters($sqlFilter): void
    {
        if (self::$searchPipelineFilters === null || !($sqlFilter instanceof \PreparedStatementQuery)) {
            return;
        }
        foreach (self::$searchPipelineFilters as $filter) {
            if (!is_array($filter) || ($filter['sql'] ?? '') === '') {
                continue;
            }
            if ($sqlFilter->sql !== '') {
                $sqlFilter->sql .= ' AND ';
            }
            $sqlFilter->sql .= $filter['sql'];
            $sqlFilter->parameters = array_merge($sqlFilter->parameters, $filter['params'] ?? array());
        }
    }

    /**
     * Return one readable asset with metadata, tag chips, URLs and editability.
     *
     * @throws ApiException 404 when missing, 403 when not readable/hidden.
     */
    public static function asset(int $ref): array
    {
        $resourceData = self::assertReadable($ref);

        $titleField = self::configInt('hmcc_view_title_field', 0);
        $actionField = self::configInt('hmcc_action_field', 0);
        $personField = self::configInt('hmcc_person_field', 0);

        $fieldData = get_resource_field_data_batch(array($ref), true, false);
        $fields = $fieldData[$ref] ?? array();

        $personMode = self::personFieldMode($personField);
        $nodeFields = array_values(array_filter(
            array($actionField, $personMode === 'nodes' ? $personField : 0),
            static fn($field) => $field > 0
        ));
        $nodes = !empty($nodeFields)
            ? get_resource_nodes_batch(array($ref), $nodeFields, false)
            : array();
        $resourceNodes = $nodes[$ref] ?? array();
        $nodeNames = self::nodeNames($nodes);
        $actionLabelByNode = $actionField > 0 ? self::actionLabelsByNode($actionField) : array();

        $mediaType = self::mediaType($resourceData);
        $events = self::eventInfo(array($ref));
        $eventName = isset($events[$ref]['event_name']) ? $events[$ref]['event_name'] : null;

        $canEdit = (bool) get_edit_access($ref);

        $faceObservations = array();
        $peopleServiceFile = __DIR__ . '/People/PeopleService.php';
        if (is_file($peopleServiceFile)) {
            require_once $peopleServiceFile;
            $faceObservations = \Hmcc\People\PeopleService::faceObservationsForAsset($ref);
        }

        return array(
            'ref' => $ref,
            'title' => self::fieldValue($fields, $titleField),
            'description' => self::fieldValue($fields, 18),
            'media_type' => $mediaType,
            'preview_url' => self::previewUrl($ref, $resourceData, $mediaType),
            'download_url' => self::downloadUrl($ref, $resourceData),
            'native_url' => self::nativeUrl($ref),
            'people' => self::peopleForResource($personField, $personMode, $resourceNodes, $nodeNames, $fields),
            'actions' => self::actionNamesForField($resourceNodes, $actionField, $nodeNames, $actionLabelByNode),
            'face_observations' => $faceObservations,
            'event_name' => $eventName,
            'can_edit' => $canEdit,
            'editable_fields' => $canEdit ? self::editableFields() : array(),
        );
    }

    /**
     * Apply validated manual metadata edits and return the refreshed asset.
     *
     * @param array{title?:string,actions?:list<string>,people?:list<string>} $patch
     */
    public static function updateMeta(int $ref, array $patch): array
    {
        self::assertReadable($ref);
        if (!get_edit_access($ref)) {
            Api::error('forbidden', 'You do not have permission to edit this resource', 403);
        }

        $allowed = array('title', 'actions', 'people');
        foreach (array_keys($patch) as $key) {
            if (!in_array($key, $allowed, true)) {
                Api::error('unsupported_field', "Field '$key' cannot be edited", 400);
            }
        }

        // Validate everything before writing anything, so a rejected field
        // never leaves a partially updated asset behind.
        $newTitle = null;
        $titleField = 0;
        if (array_key_exists('title', $patch) && $patch['title'] !== null) {
            if (!is_string($patch['title'])) {
                Api::error('invalid_title', 'Title must be a string', 400);
            }
            $newTitle = trim($patch['title']);
            if ($newTitle === '') {
                Api::error('invalid_title', 'Title must not be empty', 400);
            }
            $titleField = self::configInt('hmcc_view_title_field', 0);
            if ($titleField <= 0 || !self::fieldExists($titleField)) {
                Api::error('title_field_unavailable', 'Title field is not configured', 400);
            }
        }

        $actionNodeIds = null;
        $actionField = 0;
        if (array_key_exists('actions', $patch) && $patch['actions'] !== null) {
            $actionField = self::configInt('hmcc_action_field', 0);
            if ($actionField <= 0 || !self::fieldExists($actionField)) {
                Api::error('action_field_unavailable', 'Action field is not configured', 400);
            }
            $actionInfo = get_resource_type_field($actionField);
            if (!is_array($actionInfo) || !self::isFixedListFieldType((int) ($actionInfo['type'] ?? -1))) {
                Api::error('action_field_unavailable', 'Action field is not a fixed list field', 400);
            }
            $actionNodeIds = self::resolveActionNodes($patch['actions'], self::actionNodeMap($actionField));
        }

        $personNodeIds = null;
        $personNames = null;
        $personMode = null;
        $personField = 0;
        if (array_key_exists('people', $patch) && $patch['people'] !== null) {
            $personField = self::configInt('hmcc_person_field', 0);
            if ($personField <= 0 || !self::fieldExists($personField)) {
                Api::error('person_field_unavailable', 'Person field is not configured', 400);
            }
            $personMode = self::personFieldMode($personField);
            if ($personMode === null) {
                Api::error('person_field_unavailable', 'Person field type is not supported', 400);
            }
            if ($personMode === 'text') {
                $personNames = self::resolvePersonNames($patch['people']);
            } else {
                $personNodeIds = self::resolvePersonNodes($patch['people']);
            }
        }

        $actorUserId = (int) ($GLOBALS['userref'] ?? 0);

        self::runInTransaction('hmcc_library_update_meta', function () use (
            $ref,
            $newTitle,
            $titleField,
            $actionNodeIds,
            $actionField,
            $personNodeIds,
            $personNames,
            $personMode,
            $personField,
            $actorUserId
        ): void {
            // Lock suggestions before the resource (same order as
            // ActionService::decide: suggestion -> resource -> label) so
            // ownership sync cannot deadlock with a concurrent suggestion
            // approval/rejection.
            if ($actionNodeIds !== null) {
                ps_query(
                    'SELECT id, label, node_owned FROM hmcc_action_suggestion
                      WHERE resource_id = ? ORDER BY id ASC FOR UPDATE',
                    array('i', $ref)
                );
            }
            $resourceRows = ps_query('SELECT ref FROM resource WHERE ref = ? FOR UPDATE', array('i', $ref));
            if (count($resourceRows) === 0) {
                Api::error('not_found', 'Resource not found', 404);
            }
            self::clearResourceCache($ref);

            $fieldsBefore = get_resource_field_data_batch(array($ref), true, false)[$ref] ?? array();
            $titleBefore = $titleField > 0 ? self::fieldValue($fieldsBefore, $titleField) : '';
            $peopleBefore = self::snapshotPeopleState($ref, $personField, $personMode, $fieldsBefore);
            $actionsBefore = $actionNodeIds !== null
                ? self::snapshotActionState($ref, $actionField)
                : array('labels' => array(), 'nodes' => array(), 'label_nodes' => array());

            if ($newTitle !== null) {
                $errors = array();
                $saved = update_field($ref, $titleField, $newTitle, $errors);
                if (!$saved) {
                    self::clearResourceCache($ref);
                    Api::error('invalid_title', self::firstError($errors, 'Title could not be saved'), 400);
                }
            }

            if ($actionNodeIds !== null) {
                self::applyNodeSet($ref, $actionField, $actionNodeIds, true);
            }
            if ($personMode === 'text' && $personNames !== null) {
                self::applyTextPeople($ref, $personField, $personNames);
            } elseif ($personNodeIds !== null) {
                self::applyNodeSet($ref, $personField, $personNodeIds, false);
            }
            self::clearResourceCache($ref);

            $fieldsAfter = get_resource_field_data_batch(array($ref), true, false)[$ref] ?? array();
            $titleAfter = $titleField > 0 ? self::fieldValue($fieldsAfter, $titleField) : '';
            $peopleAfter = self::snapshotPeopleState($ref, $personField, $personMode, $fieldsAfter);
            $actionsAfter = $actionNodeIds !== null
                ? self::snapshotActionState($ref, $actionField)
                : array('labels' => array(), 'nodes' => array(), 'label_nodes' => array());

            $clearedOwnershipLabels = array();
            if ($actionNodeIds !== null) {
                $clearedOwnershipLabels = self::changedActionLabels(
                    $actionsBefore['label_nodes'],
                    $actionsAfter['label_nodes']
                );
                if (!empty($clearedOwnershipLabels)) {
                    // Manual add/remove changes membership for these labels, so
                    // any approved suggestion ownership for them is cleared:
                    // a later reject/reset must never remove the manual tag.
                    ps_query(
                        'UPDATE hmcc_action_suggestion SET node_owned = 0
                          WHERE resource_id = ? AND label IN (' . ps_param_insert(count($clearedOwnershipLabels)) . ')',
                        array_merge(array('i', $ref), ps_param_fill($clearedOwnershipLabels, 's'))
                    );
                }
            }

            $changedFields = array();
            if ($newTitle !== null && $titleBefore !== $titleAfter) {
                $changedFields[] = 'title';
            }
            if ($personMode !== null && $personField > 0
                && ($peopleBefore['names'] !== $peopleAfter['names']
                    || $peopleBefore['nodes'] !== $peopleAfter['nodes'])
            ) {
                $changedFields[] = 'people';
            }
            if ($actionNodeIds !== null && ($actionsBefore['nodes'] !== $actionsAfter['nodes']
                || $actionsBefore['labels'] !== $actionsAfter['labels'])
            ) {
                $changedFields[] = 'actions';
            }
            if (!empty($changedFields)) {
                $details = array(
                    'resource_id' => $ref,
                    'source' => 'manual',
                    'changed_fields' => $changedFields,
                );
                if (in_array('title', $changedFields, true)) {
                    $details['title'] = array('before' => $titleBefore, 'after' => $titleAfter);
                }
                if (in_array('people', $changedFields, true)) {
                    $details['people'] = array(
                        'before' => $peopleBefore['names'],
                        'after' => $peopleAfter['names'],
                        'before_nodes' => $peopleBefore['nodes'],
                        'after_nodes' => $peopleAfter['nodes'],
                    );
                }
                if (in_array('actions', $changedFields, true)) {
                    $details['actions'] = array(
                        'before' => $actionsBefore['labels'],
                        'after' => $actionsAfter['labels'],
                        'before_nodes' => $actionsBefore['nodes'],
                        'after_nodes' => $actionsAfter['nodes'],
                        'source' => 'manual',
                        'ownership_cleared_labels' => $clearedOwnershipLabels,
                    );
                }
                self::appendManualMetadataAudit($actorUserId, $ref, $details);
            }
        });

        self::clearResourceCache($ref);
        clear_query_cache('schema');
        return self::asset($ref);
    }

    /**
     * Validate readability and throw 404/403 API errors.
     */
    public static function assertReadable(int $ref): array
    {
        if ($ref <= 0) {
            Api::error('not_found', 'Resource not found', 404);
        }
        $resourceData = get_resource_data($ref, true);
        if (!is_array($resourceData) || empty($resourceData)) {
            Api::error('not_found', 'Resource not found', 404);
        }
        if (!self::isResourceReadable($ref)) {
            Api::error('forbidden', 'You do not have access to this resource', 403);
        }
        return $resourceData;
    }

    /**
     * Shared readability check for People/library endpoints: resource must
     * exist, be active (not archived), not live in a hidden collection
     * (_Review/_Quarantine or configured hidden collections) and pass core
     * get_resource_access().
     */
    public static function isResourceReadable(int $ref): bool
    {
        if ($ref <= 0) {
            return false;
        }
        return in_array($ref, self::readableResourceIds(array($ref)), true);
    }

    /**
     * Batch-filter resource IDs through the same readability/hidden checks.
     *
     * @param array<int|string> $resourceIds
     * @return list<int> readable IDs in input order
     */
    public static function readableResourceIds(array $resourceIds): array
    {
        $ids = array();
        foreach ($resourceIds as $rawId) {
            $id = (int) $rawId;
            if ($id > 0 && !isset($ids[$id])) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        if (empty($ids)) {
            return array();
        }

        $resourceData = get_resource_data_batch($ids);
        $candidates = array();
        foreach ($ids as $id) {
            $data = $resourceData[$id] ?? null;
            if (!is_array($data) || empty($data)) {
                continue;
            }
            if ((int) ($data['archive'] ?? 0) !== 0) {
                continue;
            }
            $candidates[] = $id;
        }
        if (empty($candidates)) {
            return array();
        }

        $hidden = array();
        $hiddenCollections = self::hiddenCollectionIds();
        if (!empty($hiddenCollections)) {
            $params = array_merge(ps_param_fill($candidates, 'i'), ps_param_fill($hiddenCollections, 'i'));
            $hiddenRows = ps_query(
                'SELECT DISTINCT resource FROM collection_resource WHERE resource IN ('
                    . ps_param_insert(count($candidates)) . ') AND collection IN ('
                    . ps_param_insert(count($hiddenCollections)) . ')',
                $params
            );
            foreach ($hiddenRows as $hiddenRow) {
                $hidden[(int) $hiddenRow['resource']] = true;
            }
        }

        $readable = array();
        foreach ($candidates as $id) {
            if (isset($hidden[$id])) {
                continue;
            }
            $access = (int) get_resource_access($id);
            if (self::isAccessDenied($access)) {
                continue;
            }
            $readable[] = $id;
        }
        return $readable;
    }

    private static function isAccessDenied(int $access): bool
    {
        return !in_array(
            $access,
            array(RESOURCE_ACCESS_FULL, RESOURCE_ACCESS_RESTRICTED, RESOURCE_ACCESS_CUSTOM_GROUP),
            true
        );
    }

    /**
     * Build search result items for a page of permission-filtered refs.
     */
    private static function buildItems(array $refs): array
    {
        $titleField = self::configInt('hmcc_view_title_field', 0);
        $actionField = self::configInt('hmcc_action_field', 0);
        $personField = self::configInt('hmcc_person_field', 0);

        $resourceData = get_resource_data_batch($refs);
        $fieldData = get_resource_field_data_batch($refs, true, false);
        $personMode = self::personFieldMode($personField);
        $nodeFields = array_values(array_filter(
            array($actionField, $personMode === 'nodes' ? $personField : 0),
            static fn($field) => $field > 0
        ));
        $nodes = !empty($nodeFields) ? get_resource_nodes_batch($refs, $nodeFields, false) : array();
        $nodeNames = self::nodeNames($nodes);
        $actionLabelByNode = $actionField > 0 ? self::actionLabelsByNode($actionField) : array();
        $events = self::eventInfo($refs);

        $items = array();
        foreach ($refs as $ref) {
            $data = $resourceData[$ref] ?? null;
            if (!is_array($data)) {
                continue;
            }
            // Defence in depth: never surface a resource the caller cannot read.
            $access = (int) get_resource_access($ref);
            if (self::isAccessDenied($access)) {
                continue;
            }

            $mediaType = self::mediaType($data);
            $resourceNodes = $nodes[$ref] ?? array();
            $items[] = array(
                'ref' => $ref,
                'title' => self::fieldValue($fieldData[$ref] ?? array(), $titleField),
                'thumb_url' => self::thumbUrl($ref, $data),
                'preview_url' => self::previewUrl($ref, $data, $mediaType),
                'media_type' => $mediaType,
                'event_id' => isset($events[$ref]['event_id']) ? $events[$ref]['event_id'] : null,
                'people' => self::peopleForResource($personField, $personMode, $resourceNodes, $nodeNames, $fieldData[$ref] ?? array()),
                'actions' => self::actionNamesForField($resourceNodes, $actionField, $nodeNames, $actionLabelByNode),
                'can_edit' => (bool) get_edit_access($ref),
            );
        }
        return $items;
    }

    private static function restypesForMediaType(string $mediaType): ?string
    {
        $map = array(
            'image' => array(1),
            'document' => array(2),
            'video' => array(3),
            'audio' => array(4),
        );
        if (isset($map[$mediaType])) {
            return implode(',', $map[$mediaType]);
        }
        if ($mediaType === 'other') {
            $types = array();
            foreach (get_resource_types() as $type) {
                $typeRef = is_array($type) ? (int) ($type['ref'] ?? 0) : (int) $type;
                if ($typeRef > 0 && !in_array($typeRef, array(1, 2, 3, 4), true)) {
                    $types[] = $typeRef;
                }
            }
            return empty($types) ? null : implode(',', $types);
        }
        return null;
    }

    private static function mediaType(array $resourceData): string
    {
        $typeId = (int) ($resourceData['resource_type'] ?? 0);
        $byType = array(1 => 'image', 2 => 'document', 3 => 'video', 4 => 'audio');
        if (isset($byType[$typeId])) {
            return $byType[$typeId];
        }
        $extension = strtolower((string) ($resourceData['file_extension'] ?? ''));
        if (in_array($extension, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'tif', 'tiff', 'bmp', 'heic', 'heif'), true)) {
            return 'image';
        }
        if (in_array($extension, array('mp4', 'mov', 'm4v', 'avi', 'mkv', 'webm', 'mpg', 'mpeg', 'wmv', 'flv'), true)) {
            return 'video';
        }
        if (in_array($extension, array('mp3', 'wav', 'aac', 'flac', 'ogg', 'm4a', 'wma'), true)) {
            return 'audio';
        }
        if (in_array($extension, array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf'), true)) {
            return 'document';
        }
        return 'other';
    }

    private static function thumbUrl(int $ref, array $resourceData): string
    {
        $ext = trim((string) ($resourceData['preview_extension'] ?? '')) ?: 'jpg';
        return (string) get_resource_path(
            $ref,
            false,
            'thm',
            false,
            $ext,
            true,
            1,
            false,
            $resourceData['file_modified'] ?? ''
        );
    }

    private static function previewUrl(int $ref, array $resourceData, string $mediaType): string
    {
        if ($mediaType === 'video') {
            $ext = trim((string) ($GLOBALS['ffmpeg_preview_extension'] ?? '')) ?: 'mp4';
            return (string) get_resource_path(
                $ref,
                false,
                'pre',
                false,
                $ext,
                true,
                1,
                false,
                $resourceData['file_modified'] ?? ''
            );
        }
        $ext = trim((string) ($resourceData['preview_extension'] ?? '')) ?: 'jpg';
        return (string) get_resource_path(
            $ref,
            false,
            'scr',
            false,
            $ext,
            true,
            1,
            false,
            $resourceData['file_modified'] ?? ''
        );
    }

    private static function downloadUrl(int $ref, array $resourceData): string
    {
        $ext = trim((string) ($resourceData['file_extension'] ?? '')) ?: 'jpg';
        return (string) get_resource_path(
            $ref,
            false,
            '',
            false,
            $ext,
            true,
            1,
            false,
            $resourceData['file_modified'] ?? ''
        );
    }

    private static function nativeUrl(int $ref): string
    {
        $base = rtrim((string) ($GLOBALS['baseurl'] ?? ''), '/');
        return $base . '/pages/view.php?ref=' . $ref;
    }

    private static function fieldValue(array $fields, int $fieldRef): string
    {
        if ($fieldRef <= 0) {
            return '';
        }
        foreach ($fields as $field) {
            $ref = (int) ($field['resource_type_field'] ?? $field['ref'] ?? 0);
            if ($ref === $fieldRef) {
                return (string) ($field['value'] ?? '');
            }
        }
        return '';
    }

    /**
     * Resolve node ids to their names in one query.
     *
     * @param array<int, array<int, array<int,int>>> $nodes resource => field => node ids
     * @return array<int,string>
     */
    private static function nodeNames(array $nodes): array
    {
        $ids = array();
        foreach ($nodes as $fields) {
            if (!is_array($fields)) {
                continue;
            }
            foreach ($fields as $nodeIds) {
                if (!is_array($nodeIds)) {
                    continue;
                }
                foreach ($nodeIds as $nodeId) {
                    $ids[] = (int) $nodeId;
                }
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if (empty($ids)) {
            return array();
        }
        $rows = ps_query(
            'SELECT ref, name FROM node WHERE ref IN (' . ps_param_insert(count($ids)) . ')',
            ps_param_fill($ids, 'i')
        );
        $names = array();
        foreach ($rows as $row) {
            $names[(int) $row['ref']] = (string) $row['name'];
        }
        return $names;
    }

    private static function namesForField(array $resourceNodes, int $field, array $nodeNames): array
    {
        if ($field <= 0 || empty($resourceNodes[$field])) {
            return array();
        }
        $names = array();
        foreach ($resourceNodes[$field] as $nodeId) {
            $nodeId = (int) $nodeId;
            if (isset($nodeNames[$nodeId]) && $nodeNames[$nodeId] !== '') {
                $names[$nodeNames[$nodeId]] = $nodeNames[$nodeId];
            }
        }
        $names = array_values($names);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * @return array<int, array{event_id:?int,event_name:?string}>
     */
    private static function eventInfo(array $refs): array
    {
        $refs = array_values(array_unique(array_filter(array_map('intval', $refs))));
        if (empty($refs)) {
            return array();
        }
        $rows = ps_query(
            'SELECT i.resource_id, i.event_id, e.display_name
               FROM hmcc_item i
          LEFT JOIN hmcc_event e ON e.id = i.event_id
              WHERE i.resource_id IN (' . ps_param_insert(count($refs)) . ')',
            ps_param_fill($refs, 'i')
        );
        $info = array();
        foreach ($rows as $row) {
            $info[(int) $row['resource_id']] = array(
                'event_id' => ($row['event_id'] ?? null) === null ? null : (int) $row['event_id'],
                'event_name' => ($row['display_name'] ?? null) === null ? null : (string) $row['display_name'],
            );
        }
        return $info;
    }

    /**
     * Bounded SQL predicate selecting resources linked to an event.
     *
     * @return array{sql:string,params:array}|null
     */
    private static function eventSearchCondition(int $eventId): ?array
    {
        $itemCount = (int) ps_value(
            'SELECT COUNT(*) AS value FROM hmcc_item WHERE event_id = ?',
            array('i', $eventId),
            0
        );
        if ($itemCount > 0) {
            return array(
                'sql' => 'EXISTS (SELECT 1 FROM hmcc_item hmcc_event_i WHERE hmcc_event_i.resource_id = r.ref AND hmcc_event_i.event_id = ?)',
                'params' => array('i', $eventId),
            );
        }
        $event = ps_query(
            'SELECT final_collection_id FROM hmcc_event WHERE id = ?',
            array('i', $eventId)
        );
        $collectionId = isset($event[0]['final_collection_id'])
            ? (int) $event[0]['final_collection_id']
            : 0;
        if ($collectionId <= 0) {
            return null;
        }
        return array(
            'sql' => 'EXISTS (SELECT 1 FROM collection_resource hmcc_event_cr WHERE hmcc_event_cr.resource = r.ref AND hmcc_event_cr.collection = ?)',
            'params' => array('i', $collectionId),
        );
    }

    /**
     * Bounded SQL predicate excluding resources in hidden collections.
     *
     * @return array{sql:string,params:array}|null
     */
    private static function hiddenSearchCondition(): ?array
    {
        $collections = self::hiddenCollectionIds();
        if (empty($collections)) {
            return null;
        }
        return array(
            'sql' => 'NOT EXISTS (SELECT 1 FROM collection_resource hmcc_hidden_cr WHERE hmcc_hidden_cr.resource = r.ref AND hmcc_hidden_cr.collection IN ('
                . ps_param_insert(count($collections)) . '))',
            'params' => ps_param_fill($collections, 'i'),
        );
    }

    /**
     * @return list<int>
     */
    private static function hiddenCollectionIds(): array
    {
        $ids = array();
        foreach (array(
            'hmcc_staging_collection_id',
            'hmcc_review_collection_id',
            'hmcc_quarantine_collection_id',
        ) as $key) {
            $id = self::configInt($key, 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $rows = ps_query(
            "SELECT ref FROM collection WHERE name IN ('_Review', '_Quarantine')",
            array()
        );
        foreach ($rows as $row) {
            $id = (int) $row['ref'];
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    private static function isHiddenResource(int $ref): bool
    {
        $collections = self::hiddenCollectionIds();
        if (empty($collections)) {
            return false;
        }
        $params = array_merge(array('i', $ref), ps_param_fill($collections, 'i'));
        $rows = ps_query(
            'SELECT resource FROM collection_resource WHERE resource = ? AND collection IN ('
                . ps_param_insert(count($collections)) . ') LIMIT 1',
            $params
        );
        return count($rows) > 0;
    }

    /**
     * @return array<string,true>
     */
    private static function actionLabels(): array
    {
        $rows = ps_query('SELECT label FROM hmcc_action_label', array());
        $labels = array();
        foreach ($rows as $row) {
            $labels[(string) $row['label']] = true;
        }
        return $labels;
    }

    /**
     * Map taxonomy labels to nodes in the configured action field.
     *
     * A set node_ref is authoritative when it exists in the configured field;
     * an invalid set node_ref leaves the label unavailable (no fallback).
     * Unset node_ref falls back to an exact node-name lookup.
     *
     * @return array<string,int>
     */
    private static function actionNodeMap(int $field): array
    {
        if ($field <= 0 || !self::fieldExists($field)) {
            return array();
        }
        $rows = ps_query('SELECT label, node_ref FROM hmcc_action_label', array());
        $map = array();
        foreach ($rows as $row) {
            $label = (string) ($row['label'] ?? '');
            if ($label === '') {
                continue;
            }
            if ($row['node_ref'] !== null) {
                $nodeRef = (int) $row['node_ref'];
                if ($nodeRef <= 0) {
                    continue;
                }
                $valid = (int) ps_value(
                    'SELECT COUNT(*) AS value FROM node WHERE ref = ? AND resource_type_field = ?',
                    array('i', $nodeRef, 'i', $field),
                    0
                );
                if ($valid > 0) {
                    $map[$label] = $nodeRef;
                }
            } else {
                $nodeId = (int) get_node_id($label, $field);
                if ($nodeId > 0) {
                    $map[$label] = $nodeId;
                }
            }
        }
        return $map;
    }

    /**
     * @return array<int,string>
     */
    private static function actionLabelsByNode(int $field): array
    {
        $byNode = array();
        foreach (self::actionNodeMap($field) as $label => $nodeId) {
            $byNode[$nodeId] = $label;
        }
        return $byNode;
    }

    private static function actionNamesForField(
        array $resourceNodes,
        int $field,
        array $nodeNames,
        array $labelByNode
    ): array {
        if ($field <= 0 || empty($resourceNodes[$field])) {
            return array();
        }
        $names = array();
        foreach ($resourceNodes[$field] as $nodeId) {
            $nodeId = (int) $nodeId;
            if (isset($labelByNode[$nodeId]) && $labelByNode[$nodeId] !== '') {
                $names[$labelByNode[$nodeId]] = $labelByNode[$nodeId];
            } elseif (isset($nodeNames[$nodeId]) && $nodeNames[$nodeId] !== '') {
                $names[$nodeNames[$nodeId]] = $nodeNames[$nodeId];
            }
        }
        $names = array_values($names);
        sort($names, SORT_STRING);
        return $names;
    }

    private static function fieldExists(int $field): bool
    {
        return $field > 0 && is_array(get_resource_type_field($field));
    }

    private static function fieldType(int $field): ?int
    {
        if ($field <= 0) {
            return null;
        }
        $info = get_resource_type_field($field);
        if (!is_array($info) || !isset($info['type'])) {
            return null;
        }
        return (int) $info['type'];
    }

    private static function isFixedListFieldType(int $type): bool
    {
        $types = $GLOBALS['FIXED_LIST_FIELD_TYPES'] ?? array(
            FIELD_TYPE_CHECK_BOX_LIST,
            FIELD_TYPE_DROP_DOWN_LIST,
            FIELD_TYPE_CATEGORY_TREE,
            FIELD_TYPE_DYNAMIC_KEYWORDS_LIST,
            FIELD_TYPE_RADIO_BUTTONS,
        );
        return in_array($type, $types, true);
    }

    private static function isTextFieldType(int $type): bool
    {
        $types = $GLOBALS['TEXT_FIELD_TYPES'] ?? array(
            FIELD_TYPE_TEXT_BOX_SINGLE_LINE,
            FIELD_TYPE_TEXT_BOX_MULTI_LINE,
            FIELD_TYPE_TEXT_BOX_LARGE_MULTI_LINE,
            FIELD_TYPE_TEXT_BOX_FORMATTED_AND_TINYMCE,
        );
        return in_array($type, $types, true);
    }

    /**
     * Determine how the configured person field stores values.
     *
     * @return 'text'|'nodes'|null
     */
    public static function personFieldMode(int $field): ?string
    {
        $type = self::fieldType($field);
        if ($type === null) {
            return null;
        }
        if (self::isFixedListFieldType($type)) {
            return 'nodes';
        }
        if (self::isTextFieldType($type)) {
            return 'text';
        }
        return null;
    }

    /**
     * @return list<string>
     */
    private static function peopleForResource(
        int $field,
        ?string $mode,
        array $resourceNodes,
        array $nodeNames,
        array $fields
    ): array {
        if ($field <= 0) {
            return array();
        }
        if ($mode === 'text') {
            return self::splitPersonNames(self::fieldValue($fields, $field));
        }
        if ($mode === 'nodes') {
            return self::namesForField($resourceNodes, $field, $nodeNames);
        }
        return array();
    }

    /**
     * @return list<string>
     */
    private static function splitPersonNames(string $value): array
    {
        $names = array();
        foreach (explode(',', $value) as $part) {
            $name = trim($part);
            if ($name !== '') {
                $names[$name] = $name;
            }
        }
        $names = array_values($names);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * @return list<string>
     */
    private static function editableFields(): array
    {
        $editable = array();
        $titleField = self::configInt('hmcc_view_title_field', 0);
        if (self::fieldExists($titleField)) {
            $editable[] = 'title';
        }
        $actionField = self::configInt('hmcc_action_field', 0);
        if (self::fieldExists($actionField)) {
            $info = get_resource_type_field($actionField);
            if (self::isFixedListFieldType((int) ($info['type'] ?? -1))) {
                $editable[] = 'actions';
            }
        }
        $personField = self::configInt('hmcc_person_field', 0);
        if (self::personFieldMode($personField) !== null) {
            $editable[] = 'people';
        }
        return $editable;
    }

    /**
     * @param array<string,int> $nodeMap
     * @return list<int>
     */
    private static function resolveActionNodes($values, array $nodeMap): array
    {
        if (!is_array($values)) {
            Api::error('invalid_actions', 'Actions must be a list of labels', 400);
        }
        $labels = self::stringList($values, 'invalid_actions');
        $taxonomy = self::actionLabels();
        $nodeIds = array();
        foreach ($labels as $label) {
            if (!isset($taxonomy[$label])) {
                Api::error('unknown_action_label', "Unknown action label '$label'", 400);
            }
            if (!isset($nodeMap[$label])) {
                Api::error(
                    'action_label_unavailable',
                    "Action label '$label' is not available in the configured field",
                    400
                );
            }
            $nodeIds[$nodeMap[$label]] = $nodeMap[$label];
        }
        return array_values($nodeIds);
    }

    /**
     * @return list<string>
     */
    private static function resolvePersonNames($values): array
    {
        if (!is_array($values)) {
            Api::error('invalid_people', 'People must be a list of names', 400);
        }
        $names = array();
        foreach ($values as $value) {
            if (!is_string($value)) {
                Api::error('invalid_people', 'People must be a list of names', 400);
            }
            $name = trim($value);
            if ($name === '') {
                Api::error('invalid_people', 'Person names must not be empty', 400);
            }
            if (str_contains($name, ',')) {
                Api::error('invalid_people', 'Person names must not contain commas', 400);
            }
            $names[$name] = $name;
        }
        $names = array_values($names);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * @return list<int>
     */
    private static function resolvePersonNodes($values): array
    {
        if (!is_array($values)) {
            Api::error('invalid_people', 'People must be a list of names', 400);
        }
        $names = self::stringList($values, 'invalid_people');
        $field = self::configInt('hmcc_person_field', 0);
        $nodeIds = array();
        foreach ($names as $name) {
            $nodeId = (int) get_node_id($name, $field);
            if ($nodeId <= 0) {
                Api::error('unknown_person', "Unknown person '$name'", 400);
            }
            $nodeIds[$nodeId] = $nodeId;
        }
        return array_values($nodeIds);
    }

    /**
     * Store comma-separated people names in a text field via core update_field.
     *
     * @param list<string> $names
     */
    private static function applyTextPeople(int $ref, int $field, array $names): void
    {
        $fieldData = get_resource_field_data_batch(array($ref), true, false);
        $current = self::splitPersonNames(self::fieldValue($fieldData[$ref] ?? array(), $field));
        $wanted = $names;
        sort($current, SORT_STRING);
        sort($wanted, SORT_STRING);
        if ($current === $wanted) {
            return;
        }
        if (empty($wanted)) {
            $currentNodes = get_resource_nodes($ref, $field, false);
            if (!empty($currentNodes)) {
                $nodeIds = array_values(array_unique(array_map('intval', $currentNodes)));
                delete_resource_nodes($ref, $nodeIds);
            }
            return;
        }
        $errors = array();
        $saved = update_field($ref, $field, implode(', ', $wanted), $errors);
        if (!$saved) {
            Api::error('update_failed', self::firstError($errors, 'Could not update people'), 400);
        }
    }

    /**
     * @return list<string>
     */
    private static function stringList(array $values, string $errorCode): array
    {
        $list = array();
        foreach ($values as $value) {
            if (!is_string($value)) {
                Api::error($errorCode, 'Values must be strings', 400);
            }
            $trimmed = trim($value);
            $list[$trimmed] = $trimmed;
        }
        return array_values($list);
    }

    /**
     * Replace the resource's nodes for a field with an already validated set.
     *
     * @param list<int> $nodeIds
     */
    private static function applyNodeSet(int $ref, int $field, array $nodeIds, bool $fixedList): void
    {
        $current = get_resource_nodes($ref, $field, false);
        $currentIds = array_values(array_unique(array_map('intval', is_array($current) ? $current : array())));
        $wanted = array_values(array_unique(array_map('intval', $nodeIds)));
        sort($currentIds);
        sort($wanted);
        if ($currentIds === $wanted) {
            return;
        }

        // Apply the exact node set explicitly. Core update_field with node
        // IDs (nodevalues=true) in ResourceSpace 11 does not remove deselected
        // fixed-list nodes, so manual action removal must diff/remove/add here.
        $toRemove = array_values(array_diff($currentIds, $wanted));
        $toAdd = array_values(array_diff($wanted, $currentIds));
        if (!empty($toRemove)) {
            delete_resource_nodes($ref, $toRemove);
        }
        if (!empty($toAdd)) {
            $added = add_resource_nodes($ref, $toAdd, true, true);
            if (!$added) {
                Api::error('update_failed', 'Could not update the field values', 400);
            }
        }
    }

    private static function firstError(array $errors, string $fallback): string
    {
        foreach ($errors as $error) {
            if (is_string($error) && trim($error) !== '') {
                return $error;
            }
        }
        return $fallback;
    }

    /**
     * Snapshot people names/nodes for audit and change detection.
     *
     * @return array{names:list<string>,nodes:list<int>}
     */
    private static function snapshotPeopleState(int $ref, int $field, ?string $mode, array $fields): array
    {
        if ($field <= 0 || $mode === null) {
            return array('names' => array(), 'nodes' => array());
        }
        if ($mode === 'text') {
            return array('names' => self::splitPersonNames(self::fieldValue($fields, $field)), 'nodes' => array());
        }
        $nodeIds = get_resource_nodes($ref, $field, false);
        $nodes = array_values(array_unique(array_map('intval', is_array($nodeIds) ? $nodeIds : array())));
        sort($nodes, SORT_NUMERIC);
        $namesById = !empty($nodes)
            ? self::nodeNames(array(array($field => $nodes)))
            : array();
        $names = array();
        foreach ($nodes as $nodeId) {
            if (isset($namesById[$nodeId]) && $namesById[$nodeId] !== '') {
                $names[$namesById[$nodeId]] = $namesById[$nodeId];
            }
        }
        $names = array_values($names);
        sort($names, SORT_STRING);
        return array('names' => $names, 'nodes' => $nodes);
    }

    /**
     * Snapshot configured action labels/nodes for audit and ownership sync.
     *
     * @return array{labels:list<string>,nodes:list<int>,label_nodes:array<string,int>}
     */
    private static function snapshotActionState(int $ref, int $field): array
    {
        if ($field <= 0) {
            return array('labels' => array(), 'nodes' => array(), 'label_nodes' => array());
        }
        $nodeIds = get_resource_nodes($ref, $field, false);
        $nodes = array_values(array_unique(array_map('intval', is_array($nodeIds) ? $nodeIds : array())));
        sort($nodes, SORT_NUMERIC);
        $labelNodes = array();
        foreach (self::actionNodeMap($field) as $label => $nodeId) {
            if (in_array($nodeId, $nodes, true)) {
                $labelNodes[$label] = $nodeId;
            }
        }
        ksort($labelNodes, SORT_STRING);
        $labels = array_keys($labelNodes);
        sort($labels, SORT_STRING);
        return array('labels' => $labels, 'nodes' => $nodes, 'label_nodes' => $labelNodes);
    }

    /**
     * Labels whose action-field membership changed between two snapshots.
     *
     * @param array<string,int> $before
     * @param array<string,int> $after
     * @return list<string>
     */
    private static function changedActionLabels(array $before, array $after): array
    {
        $labels = array_unique(array_merge(array_keys($before), array_keys($after)));
        $changed = array();
        foreach ($labels as $label) {
            $hadBefore = isset($before[$label]);
            $hasAfter = isset($after[$label]);
            if ($hadBefore !== $hasAfter) {
                $changed[] = (string) $label;
            }
        }
        sort($changed, SORT_STRING);
        return array_values($changed);
    }

    private static function appendManualMetadataAudit(int $actorUserId, int $ref, array $details): int
    {
        $eventId = null;
        $itemRows = ps_query(
            'SELECT event_id FROM hmcc_item WHERE resource_id = ? ORDER BY id ASC LIMIT 1',
            array('i', $ref)
        );
        if (count($itemRows) > 0 && ($itemRows[0]['event_id'] ?? null) !== null) {
            $eventId = (int) $itemRows[0]['event_id'];
        }
        $eventSql = $eventId === null ? 'NULL' : (string) $eventId;
        ps_query(
            "INSERT INTO hmcc_audit (actor_user_id, action, object_type, object_id, event_id, details_json, created_at)
             VALUES (?, 'item.manual_metadata', 'resource', ?, $eventSql, ?, NOW())",
            array(
                'i', $actorUserId,
                'i', $ref,
                's', json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            )
        );
        return (int) sql_insert_id();
    }

    /**
     * Run $callback in a DB transaction (same pattern as the other services).
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    private static function runInTransaction(string $name, callable $callback)
    {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        $previousFlag = $GLOBALS['sql_transaction_in_progress'] ?? null;
        $previousUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['use_error_exception'] = true;

        if ($useCoreTransactions) {
            if (!db_begin_transaction($name)) {
                $GLOBALS['use_error_exception'] = $previousUseError;
                Api::error('transaction_failed', 'Could not start a database transaction', 500);
            }
        } else {
            $GLOBALS['sql_transaction_in_progress'] = true;
            ps_query('START TRANSACTION', array(), '', -1, false, 0);
        }

        try {
            $result = $callback();
            if ($useCoreTransactions) {
                if (!db_end_transaction($name)) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction($name);
                } else {
                    ps_query('ROLLBACK', array(), '', -1, false, 0);
                }
            } catch (\Throwable $ignore) {
                // Preserve the original failure.
            }
            throw $e;
        } finally {
            $GLOBALS['use_error_exception'] = $previousUseError;
            if (!$useCoreTransactions) {
                if ($previousFlag === null) {
                    unset($GLOBALS['sql_transaction_in_progress']);
                } else {
                    $GLOBALS['sql_transaction_in_progress'] = $previousFlag;
                }
            }
        }
    }

    private static function clearResourceCache(int $ref): void
    {
        unset($GLOBALS['get_resource_data_cache'][$ref]);
        unset($GLOBALS['resource_access_cache'][$ref]);
    }
}
