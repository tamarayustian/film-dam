<?php
/**
 * HMCC human action-tag review service (Task 13).
 *
 * Every read and mutation requires an authenticated session holding
 * hmcc_action_review (admin 'a' is implicit via Auth::can) and the actor
 * userId must match the session actor.
 *
 * Boundaries:
 *  - The taxonomy is fixed to the ten seeded hmcc_action_label labels; API
 *    input can never introduce arbitrary labels.
 *  - The configured hmcc_action_field must exist and be a node-backed Dynamic
 *    Keywords List field. Invalid/unconfigured fields fail with 400 before
 *    any write.
 *  - Suggestions only change status on explicit human decisions
 *    (approved/rejected/pending). No auto-approval exists here.
 *  - Core ResourceSpace writes happen ONLY on an explicit decision:
 *      approve -> ensure taxonomy node in the configured field and add it to
 *                 the resource via add_resource_nodes().
 *      reject/pending from a previously approved suggestion -> remove the
 *                 label node via delete_resource_nodes() only when no other
 *                 approved suggestion remains for the same resource+label.
 *                 Manual-only tags are never removed by rejecting/resetting a
 *                 suggestion that was not approved.
 *  - Reads filter resources through Library::readableResourceIds() /
 *    assertReadable() so hidden _Review/_Quarantine, archived, restricted or
 *    ACL-denied assets never leak through lists or asset detail.
 *  - Every decision appends an hmcc_audit row with before/after status, node
 *    and action-tag state inside the same transaction.
 */
namespace Hmcc\Actions;

use Hmcc\Api;
use Hmcc\Library;
use Hmcc\Review\Events;

require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';
require_once dirname(__DIR__) . '/Review/Events.php';

class ActionService
{
    /** Fixed action taxonomy (spec §6.8 / R4). */
    public const FIXED_LABELS = array(
        'smiling',
        'praying',
        'laughing',
        'communion',
        'running',
        'preaching',
        'baptism',
        'worship',
        'talking',
        'chatting',
    );

    public const DEFAULT_PER_PAGE = 24;
    public const MAX_PER_PAGE = 100;

    /**
     * Pending review queue with resource preview/event info, filters,
     * deterministic confidence order and readable-only privacy filtering.
     *
     * @return array{items:list<array>,total:int,page:int,per_page:int,total_pages:int}
     */
    public static function listPending(array $filters, int $page, int $perPage, int $userId): array
    {
        self::requireReviewer($userId);
        $field = self::requireActionField();

        if ($page < 1) {
            Api::error('invalid_page', 'page must be a positive integer', 400);
        }
        if ($perPage < 1) {
            Api::error('invalid_per_page', 'per_page must be a positive integer', 400);
        }
        $perPage = min($perPage, self::MAX_PER_PAGE);

        $eventId = self::optionalPositiveFilter($filters, 'event_id', 'invalid_event_id');
        $collectionId = self::optionalPositiveFilter($filters, 'collection_id', 'invalid_collection_id');
        $resourceId = self::optionalPositiveFilter($filters, 'resource_id', 'invalid_resource_id');

        $taxonomy = self::fixedTaxonomyLabels();
        $label = null;
        if (array_key_exists('label', $filters) && $filters['label'] !== null && $filters['label'] !== '') {
            if (!is_scalar($filters['label']) || is_bool($filters['label'])) {
                Api::error('invalid_label', 'label must be one of the fixed action labels', 400);
            }
            $normalized = strtolower(trim((string) $filters['label']));
            if ($normalized === '' || !in_array($normalized, self::FIXED_LABELS, true) || !isset($taxonomy[$normalized])) {
                Api::error('invalid_label', 'label must be one of the fixed action labels', 400);
            }
            $label = $normalized;
        }

        $minConfidence = self::optionalConfidenceFilter(
            array_key_exists('min_confidence', $filters) ? $filters['min_confidence'] : null,
            'min_confidence'
        );
        if ($minConfidence === null && array_key_exists('confidence_min', $filters)) {
            $minConfidence = self::optionalConfidenceFilter($filters['confidence_min'], 'confidence_min');
        }
        $maxConfidence = self::optionalConfidenceFilter(
            array_key_exists('max_confidence', $filters) ? $filters['max_confidence'] : null,
            'max_confidence'
        );
        if ($minConfidence !== null && $maxConfidence !== null && $minConfidence > $maxConfidence) {
            Api::error('invalid_confidence', 'min_confidence must not exceed max_confidence', 400);
        }

        $sql = "SELECT s.id, s.resource_id, s.label, s.confidence, s.provider, s.model,
                       s.prompt_version, s.frame_time_seconds, s.evidence_note, s.analysis_run,
                       s.status, s.reviewed_by, s.reviewed_at, s.created_at
                  FROM hmcc_action_suggestion s
                  JOIN resource r ON r.ref = s.resource_id
                 WHERE s.status = 'pending'";
        $params = array();

        if ($resourceId !== null) {
            $sql .= ' AND s.resource_id = ?';
            $params[] = 'i';
            $params[] = $resourceId;
        }
        if ($eventId !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM hmcc_item i WHERE i.resource_id = s.resource_id AND i.event_id = ?)';
            $params[] = 'i';
            $params[] = $eventId;
        }
        if ($collectionId !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM collection_resource cr WHERE cr.resource = s.resource_id AND cr.collection = ?)';
            $params[] = 'i';
            $params[] = $collectionId;
        }
        if ($label !== null) {
            $sql .= ' AND s.label = ?';
            $params[] = 's';
            $params[] = $label;
        }
        if ($minConfidence !== null) {
            $sql .= ' AND s.confidence IS NOT NULL AND s.confidence >= ?';
            $params[] = 'd';
            $params[] = $minConfidence;
        }
        if ($maxConfidence !== null) {
            $sql .= ' AND s.confidence IS NOT NULL AND s.confidence <= ?';
            $params[] = 'd';
            $params[] = $maxConfidence;
        }
        // Deterministic order: highest confidence first, newest next, id tie-break.
        $sql .= ' ORDER BY (s.confidence IS NULL) ASC, s.confidence DESC, s.created_at DESC, s.id DESC';

        $rows = count($params) > 0 ? ps_query($sql, $params) : ps_query($sql, array());

        // Drop rows whose label is outside the fixed taxonomy (defense in depth),
        // then filter resources through Library readability before counting.
        $fixed = array_fill_keys(self::FIXED_LABELS, true);
        $rows = array_values(array_filter($rows, static function ($row) use ($fixed, $taxonomy): bool {
            $rowLabel = (string) ($row['label'] ?? '');
            return isset($fixed[$rowLabel]) && isset($taxonomy[$rowLabel]);
        }));

        $resourceIds = array();
        foreach ($rows as $row) {
            $resourceIds[(int) $row['resource_id']] = (int) $row['resource_id'];
        }
        $readableIds = count($resourceIds) > 0
            ? Library::readableResourceIds(array_values($resourceIds))
            : array();
        $readableSet = array_fill_keys($readableIds, true);
        $visible = array_values(array_filter($rows, static function ($row) use ($readableSet): bool {
            return isset($readableSet[(int) $row['resource_id']]);
        }));

        $total = count($visible);
        $offset = ($page - 1) * $perPage;
        $pageRows = array_slice($visible, $offset, $perPage);
        $pageResourceIds = array_values(array_unique(array_map('intval', array_column($pageRows, 'resource_id'))));
        $summaries = self::resourceSummaries($pageResourceIds);
        $events = self::eventInfo($pageResourceIds);

        $items = array();
        foreach ($pageRows as $row) {
            $rid = (int) $row['resource_id'];
            $items[] = self::presentSuggestion(
                $row,
                $summaries[$rid] ?? array(),
                $events[$rid] ?? array('event_id' => null, 'event_name' => null)
            );
        }

        return array(
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => (int) ceil($total / $perPage),
        );
    }

    /**
     * All suggestions (pending/approved/rejected) for one readable asset plus
     * the asset's current action-field tags.
     */
    public static function listForAsset(int $resourceId, int $userId): array
    {
        self::requireReviewer($userId);
        $field = self::requireActionField();
        Library::assertReadable($resourceId);

        $rows = ps_query(
            'SELECT id, resource_id, label, confidence, provider, model, prompt_version,
                    frame_time_seconds, evidence_note, analysis_run, status, reviewed_by,
                    reviewed_at, created_at
               FROM hmcc_action_suggestion
              WHERE resource_id = ?
              ORDER BY label ASC, id ASC',
            array('i', $resourceId)
        );

        $taxonomy = self::fixedTaxonomyLabels();
        $suggestions = array();
        foreach ($rows as $row) {
            $label = (string) ($row['label'] ?? '');
            if (!in_array($label, self::FIXED_LABELS, true) || !isset($taxonomy[$label])) {
                continue;
            }
            $suggestions[] = self::presentSuggestion($row);
        }

        $summaries = self::resourceSummaries(array($resourceId));
        $events = self::eventInfo(array($resourceId));
        $event = $events[$resourceId] ?? array('event_id' => null, 'event_name' => null);
        $summary = $summaries[$resourceId] ?? array(
            'ref' => $resourceId,
            'title' => '',
            'media_type' => 'other',
            'preview_url' => '',
            'thumb_url' => '',
            'native_url' => '',
        );
        $summary['event_id'] = $event['event_id'];
        $summary['event_name'] = $event['event_name'];

        $actions = self::currentActionTags($resourceId, $field);

        return array(
            'resource_id' => $resourceId,
            'resource' => $summary,
            'actions' => $actions,
            'suggestions' => $suggestions,
        );
    }

    /**
     * Record an explicit human decision (approved|rejected|pending) for one
     * suggestion. Uses row locks + a transaction and audits before/after
     * status, node and action-tag state.
     */
    public static function decide(int $suggestionId, string $decision, int $userId): array
    {
        self::requireReviewer($userId);
        $field = self::requireActionField();

        $decision = strtolower(trim($decision));
        if (!in_array($decision, array('pending', 'approved', 'rejected'), true)) {
            Api::error('invalid_decision', 'decision must be pending, approved or rejected', 400);
        }

        $result = self::runInTransaction(function () use ($suggestionId, $decision, $userId, $field): array {
            $rows = ps_query(
                'SELECT * FROM hmcc_action_suggestion WHERE id = ? FOR UPDATE',
                array('i', $suggestionId)
            );
            if (count($rows) === 0) {
                Api::error('not_found', 'Action suggestion not found', 404);
            }
            $row = $rows[0];
            $resourceId = (int) $row['resource_id'];
            $label = (string) $row['label'];
            $previousStatus = (string) $row['status'];

            $resourceRows = ps_query('SELECT ref FROM resource WHERE ref = ? FOR UPDATE', array('i', $resourceId));
            if (count($resourceRows) === 0) {
                Api::error('not_found', 'Resource not found', 404);
            }
            // Enforce resource ACL/hidden checks before any write.
            Library::assertReadable($resourceId);

            $taxonomyRow = ps_query(
                'SELECT label, node_ref FROM hmcc_action_label WHERE label = ? FOR UPDATE',
                array('s', $label)
            );
            $fixedSet = array_fill_keys(self::FIXED_LABELS, true);
            if (!isset($fixedSet[$label]) || count($taxonomyRow) === 0) {
                Api::error('unknown_action_label', "Unknown action label '$label'", 400);
            }

            $actionsBefore = self::currentActionTags($resourceId, $field);
            $previousOwned = ((int) ($row['node_owned'] ?? 0)) === 1 ? 1 : 0;
            $nodeOwnedAfter = 0;
            $ownershipTransferredTo = null;
            $beforeNodePresent = null;
            $nodeRef = 0;
            $nodeAdded = false;
            $nodeRemoved = false;
            $nodeKept = false;
            $otherApprovedCount = 0;

            if ($decision === 'approved') {
                $nodeRef = self::ensureLabelNode($field, $label, true);
                $beforeNodePresent = self::resourceHasNode($resourceId, $field, $nodeRef);
                if (!$beforeNodePresent) {
                    $added = add_resource_nodes($resourceId, array($nodeRef), false, true);
                    if (!$added) {
                        Api::error('update_failed', 'Could not add the action tag to the resource', 500);
                    }
                    $nodeAdded = true;
                    // This approval created the node on the resource, so it owns it.
                    $nodeOwnedAfter = 1;
                } else {
                    // Node already existed (manual tag or another approval): never
                    // claim ownership for a fresh approval. Re-approving the same
                    // already-approved suggestion preserves its existing ownership.
                    $nodeOwnedAfter = $previousStatus === 'approved' ? $previousOwned : 0;
                    $nodeKept = true;
                }
                ps_query(
                    "UPDATE hmcc_action_suggestion
                        SET status = 'approved', node_owned = ?, reviewed_by = ?, reviewed_at = NOW()
                      WHERE id = ?",
                    array('i', $nodeOwnedAfter, 'i', $userId, 'i', $suggestionId)
                );
            } else {
                $existingNode = self::resolveExistingLabelNode($field, $label);
                $nodeRef = $existingNode;
                $beforeNodePresent = $existingNode > 0
                    ? self::resourceHasNode($resourceId, $field, $existingNode)
                    : false;
                if ($previousStatus === 'approved') {
                    $otherRows = ps_query(
                        "SELECT id, node_owned FROM hmcc_action_suggestion
                          WHERE resource_id = ? AND label = ? AND status = 'approved' AND id <> ?
                          ORDER BY id ASC
                          FOR UPDATE",
                        array('i', $resourceId, 's', $label, 'i', $suggestionId)
                    );
                    $otherApprovedCount = count($otherRows);
                    if ($otherApprovedCount > 0) {
                        if ($beforeNodePresent) {
                            $nodeKept = true;
                        }
                        // If the leaving approval owned a suggestion-created node,
                        // transfer ownership to a deterministic remaining approval
                        // so the eventual last rejection can still remove it.
                        if ($previousOwned === 1 && $beforeNodePresent) {
                            $remainingOwner = null;
                            foreach ($otherRows as $otherRow) {
                                if ((int) ($otherRow['node_owned'] ?? 0) === 1) {
                                    $remainingOwner = (int) $otherRow['id'];
                                    break;
                                }
                            }
                            if ($remainingOwner === null && count($otherRows) > 0) {
                                $remainingOwner = (int) $otherRows[0]['id'];
                                ps_query(
                                    'UPDATE hmcc_action_suggestion SET node_owned = 1 WHERE id = ?',
                                    array('i', $remainingOwner)
                                );
                                $ownershipTransferredTo = $remainingOwner;
                            }
                        }
                    } else {
                        // No approved suggestions remain. Remove the node only when
                        // a suggestion owned it; manual/pre-existing tags stay.
                        if ($previousOwned === 1 && $beforeNodePresent && $existingNode > 0) {
                            delete_resource_nodes($resourceId, array($existingNode), true);
                            $nodeRemoved = true;
                        } elseif ($beforeNodePresent) {
                            $nodeKept = true;
                        }
                    }
                } elseif ($beforeNodePresent) {
                    // Rejecting/resetting a non-approved suggestion never removes an
                    // existing node (manual or approved by something else).
                    $nodeKept = true;
                }
                // Leaving approved state always clears this suggestion's ownership
                // (transferred above when another approval remains).
                $nodeOwnedAfter = 0;
                if ($decision === 'pending') {
                    // Undo: clear reviewer/ownership fields; audit retains prior reviewer.
                    ps_query(
                        "UPDATE hmcc_action_suggestion
                            SET status = 'pending', node_owned = 0, reviewed_by = NULL, reviewed_at = NULL
                          WHERE id = ?",
                        array('i', $suggestionId)
                    );
                } else {
                    ps_query(
                        "UPDATE hmcc_action_suggestion
                            SET status = 'rejected', node_owned = 0, reviewed_by = ?, reviewed_at = NOW()
                          WHERE id = ?",
                        array('i', $userId, 'i', $suggestionId)
                    );
                }
            }

            self::refreshResource($resourceId);
            $actionsAfter = self::currentActionTags($resourceId, $field);
            $afterNodePresent = $nodeRef > 0
                ? self::resourceHasNode($resourceId, $field, $nodeRef)
                : null;
            $updatedRows = ps_query('SELECT * FROM hmcc_action_suggestion WHERE id = ?', array('i', $suggestionId));
            $updated = $updatedRows[0] ?? $row;

            // Find the resource's event (if any) for audit linkage.
            $eventId = null;
            $itemRows = ps_query(
                'SELECT event_id FROM hmcc_item WHERE resource_id = ? ORDER BY id ASC LIMIT 1',
                array('i', $resourceId)
            );
            if (count($itemRows) > 0 && $itemRows[0]['event_id'] !== null) {
                $eventId = (int) $itemRows[0]['event_id'];
            }

            $details = array(
                'decision' => $decision,
                'suggestion_id' => $suggestionId,
                'resource_id' => $resourceId,
                'label' => $label,
                'previous_status' => $previousStatus,
                'new_status' => $decision,
                'before' => array(
                    'status' => $previousStatus,
                    'node_ref' => $nodeRef > 0 ? $nodeRef : null,
                    'node_present' => $beforeNodePresent,
                    'actions' => $actionsBefore,
                ),
                'after' => array(
                    'status' => $decision,
                    'node_ref' => $nodeRef > 0 ? $nodeRef : null,
                    'node_present' => $afterNodePresent,
                    'actions' => $actionsAfter,
                ),
                'node_ref' => $nodeRef > 0 ? $nodeRef : null,
                'node_added' => $nodeAdded,
                'node_removed' => $nodeRemoved,
                'node_kept' => $nodeKept,
                'node_owned_before' => $previousOwned,
                'node_owned_after' => $nodeOwnedAfter,
                'ownership_transferred_to' => $ownershipTransferredTo,
                'other_approved_remaining' => $otherApprovedCount,
                'reviewed_by' => $decision === 'pending' ? null : $userId,
            );
            $auditId = self::appendAudit($userId, $eventId, $suggestionId, $details);

            return array(
                'id' => $suggestionId,
                'suggestion_id' => $suggestionId,
                'resource_id' => $resourceId,
                'label' => $label,
                'status' => $decision,
                'previous_status' => $previousStatus,
                'decision' => $decision,
                'confidence' => $updated['confidence'] === null ? null : (float) $updated['confidence'],
                'provider' => (string) ($updated['provider'] ?? 'ollama'),
                'model' => ($updated['model'] ?? null) === null ? null : (string) $updated['model'],
                'prompt_version' => (string) ($updated['prompt_version'] ?? 'v1'),
                'frame_time_seconds' => ($updated['frame_time_seconds'] ?? null) === null
                    ? null
                    : (float) $updated['frame_time_seconds'],
                'evidence_note' => ($updated['evidence_note'] ?? null) === null
                    ? null
                    : (string) $updated['evidence_note'],
                'analysis_run' => ($updated['analysis_run'] ?? null) === null
                    ? null
                    : (string) $updated['analysis_run'],
                'reviewed_by' => $updated['reviewed_by'] === null ? null : (int) $updated['reviewed_by'],
                'reviewed_at' => $updated['reviewed_at'] ?? null,
                'created_at' => $updated['created_at'] ?? null,
                'node_ref' => $nodeRef > 0 ? $nodeRef : null,
                'node_added' => $nodeAdded,
                'node_removed' => $nodeRemoved,
                'node_kept' => $nodeKept,
                'node_owned_before' => $previousOwned,
                'node_owned' => $nodeOwnedAfter,
                'ownership_transferred_to' => $ownershipTransferredTo,
                'actions' => $actionsAfter,
                'audit_id' => $auditId,
            );
        });

        // Refresh per-request caches after commit so live search sees new nodes.
        self::refreshResource((int) $result['resource_id']);
        clear_query_cache('schema');
        return $result;
    }

    // ---------------------------------------------------------------------
    // Internal helpers
    // ---------------------------------------------------------------------

    private static function requireReviewer(int $userId): void
    {
        Events::requireActor($userId, 'hmcc_action_review');
    }

    private static function requireActionField(): int
    {
        $field = Library::configInt('hmcc_action_field', 0);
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
        return $field;
    }

    /**
     * Labels that are both in the fixed ten-label taxonomy and seeded in
     * hmcc_action_label.
     *
     * @return array<string,true>
     */
    private static function fixedTaxonomyLabels(): array
    {
        $rows = ps_query('SELECT label FROM hmcc_action_label ORDER BY label', array());
        $map = array();
        foreach ($rows as $row) {
            $label = (string) ($row['label'] ?? '');
            if (in_array($label, self::FIXED_LABELS, true)) {
                $map[$label] = true;
            }
        }
        return $map;
    }

    private static function optionalPositiveFilter(array $filters, string $key, string $code): ?int
    {
        if (!array_key_exists($key, $filters) || $filters[$key] === null || $filters[$key] === '') {
            return null;
        }
        if (is_int($filters[$key]) && $filters[$key] > 0) {
            return $filters[$key];
        }
        if (is_string($filters[$key]) && preg_match('/^[0-9]+$/', trim($filters[$key]))) {
            $parsed = (int) trim($filters[$key]);
            if ($parsed > 0) {
                return $parsed;
            }
        }
        Api::error($code, str_replace('_', ' ', $code) . ' must be a positive integer', 400);
    }

    private static function optionalConfidenceFilter($value, string $key): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value) || !is_numeric($value)) {
            Api::error('invalid_confidence', 'Confidence filters must be numbers between 0 and 1', 400);
        }
        $float = (float) $value;
        if (!is_finite($float) || $float < 0.0 || $float > 1.0) {
            Api::error('invalid_confidence', 'Confidence filters must be numbers between 0 and 1', 400);
        }
        return $float;
    }

    private static function nodeBelongsToField(int $nodeId, int $field): bool
    {
        if ($nodeId <= 0 || $field <= 0) {
            return false;
        }
        return (int) ps_value(
            'SELECT COUNT(*) AS `value` FROM node WHERE ref = ? AND resource_type_field = ?',
            array('i', $nodeId, 'i', $field),
            0
        ) > 0;
    }

    /**
     * Resolve (and optionally create) the taxonomy node for a fixed label in
     * the configured field, healing hmcc_action_label.node_ref when missing or
     * pointing outside the field.
     */
    private static function ensureLabelNode(int $field, string $label, bool $create): int
    {
        if (!in_array($label, self::FIXED_LABELS, true)) {
            Api::error('unknown_action_label', "Unknown action label '$label'", 400);
        }
        $rows = ps_query('SELECT node_ref FROM hmcc_action_label WHERE label = ?', array('s', $label));
        if (count($rows) === 0) {
            Api::error('unknown_action_label', "Unknown action label '$label'", 400);
        }
        $nodeRef = $rows[0]['node_ref'] === null ? 0 : (int) $rows[0]['node_ref'];
        if ($nodeRef > 0 && self::nodeBelongsToField($nodeRef, $field)) {
            return $nodeRef;
        }

        $existing = (int) get_node_id($label, $field);
        if ($existing > 0 && self::nodeBelongsToField($existing, $field)) {
            ps_query(
                'UPDATE hmcc_action_label SET node_ref = ? WHERE label = ?',
                array('i', $existing, 's', $label)
            );
            clear_query_cache('schema');
            return $existing;
        }
        if (!$create) {
            if ($nodeRef > 0) {
                // Stale node_ref outside the configured field: clear it.
                ps_query('UPDATE hmcc_action_label SET node_ref = NULL WHERE label = ?', array('s', $label));
                clear_query_cache('schema');
            }
            return 0;
        }

        $created = (int) set_node(null, $field, $label, null, null);
        if ($created <= 0 || !self::nodeBelongsToField($created, $field)) {
            Api::error('action_field_unavailable', "Could not create action taxonomy node for '$label'", 500);
        }
        ps_query(
            'UPDATE hmcc_action_label SET node_ref = ? WHERE label = ?',
            array('i', $created, 's', $label)
        );
        clear_query_cache('schema');
        return $created;
    }

    private static function resolveExistingLabelNode(int $field, string $label): int
    {
        return self::ensureLabelNode($field, $label, false);
    }

    private static function resourceHasNode(int $resourceId, int $field, int $nodeId): bool
    {
        $nodes = get_resource_nodes($resourceId, $field, false);
        $ids = array_values(array_unique(array_map('intval', is_array($nodes) ? $nodes : array())));
        return in_array($nodeId, $ids, true);
    }

    /**
     * Current fixed action labels assigned to a resource in the configured
     * field (manual or approved tags both live on the same core node set).
     *
     * @return list<string>
     */
    private static function currentActionTags(int $resourceId, int $field): array
    {
        $nodes = get_resource_nodes($resourceId, $field, false);
        $nodeIds = array_values(array_unique(array_map('intval', is_array($nodes) ? $nodes : array())));
        if (empty($nodeIds)) {
            return array();
        }
        $rows = ps_query('SELECT label, node_ref FROM hmcc_action_label ORDER BY label', array());
        $labelsByNode = array();
        foreach ($rows as $row) {
            $label = (string) ($row['label'] ?? '');
            if (!in_array($label, self::FIXED_LABELS, true)) {
                continue;
            }
            $nodeRef = $row['node_ref'] === null ? 0 : (int) $row['node_ref'];
            if ($nodeRef > 0 && self::nodeBelongsToField($nodeRef, $field)) {
                $labelsByNode[$nodeRef] = $label;
            } else {
                $fallback = (int) get_node_id($label, $field);
                if ($fallback > 0) {
                    $labelsByNode[$fallback] = $label;
                }
            }
        }
        $tags = array();
        foreach ($nodeIds as $nodeId) {
            if (isset($labelsByNode[$nodeId])) {
                $tags[$labelsByNode[$nodeId]] = $labelsByNode[$nodeId];
            }
        }
        $tags = array_values($tags);
        sort($tags, SORT_STRING);
        return $tags;
    }

    private static function presentSuggestion(array $row, array $summary = array(), array $event = array()): array
    {
        $id = (int) $row['id'];
        $item = array(
            'id' => $id,
            'suggestion_id' => $id,
            'resource_id' => (int) $row['resource_id'],
            'label' => (string) $row['label'],
            'status' => (string) $row['status'],
            'confidence' => $row['confidence'] === null ? null : (float) $row['confidence'],
            'provider' => (string) ($row['provider'] ?? 'ollama'),
            'model' => ($row['model'] ?? null) === null ? null : (string) $row['model'],
            'prompt_version' => (string) ($row['prompt_version'] ?? 'v1'),
            'frame_time_seconds' => ($row['frame_time_seconds'] ?? null) === null
                ? null
                : (float) $row['frame_time_seconds'],
            'evidence_note' => ($row['evidence_note'] ?? null) === null
                ? null
                : (string) $row['evidence_note'],
            'analysis_run' => ($row['analysis_run'] ?? null) === null
                ? null
                : (string) $row['analysis_run'],
            'reviewed_by' => ($row['reviewed_by'] ?? null) === null ? null : (int) $row['reviewed_by'],
            'reviewed_at' => $row['reviewed_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        );
        if (!empty($summary)) {
            $item['title'] = $summary['title'] ?? '';
            $item['media_type'] = $summary['media_type'] ?? 'other';
            $item['preview_url'] = $summary['preview_url'] ?? '';
            $item['thumb_url'] = $summary['thumb_url'] ?? '';
            $item['native_url'] = $summary['native_url'] ?? '';
        }
        if (!empty($event)) {
            $item['event_id'] = $event['event_id'] ?? null;
            $item['event_name'] = $event['event_name'] ?? null;
        }
        return $item;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private static function resourceSummaries(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return array();
        }
        $resourceData = get_resource_data_batch($ids);
        $fieldData = get_resource_field_data_batch($ids, true, false);
        $titleField = Library::configInt('hmcc_view_title_field', 0);
        $result = array();
        foreach ($ids as $id) {
            $data = $resourceData[$id] ?? null;
            if (!is_array($data)) {
                continue;
            }
            $mediaType = self::mediaType($data);
            $result[$id] = array(
                'ref' => $id,
                'title' => self::fieldValue($fieldData[$id] ?? array(), $titleField),
                'media_type' => $mediaType,
                'preview_url' => self::previewUrl($id, $data, $mediaType),
                'thumb_url' => self::thumbUrl($id, $data),
                'native_url' => self::nativeUrl($id),
            );
        }
        return $result;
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

    private static function nativeUrl(int $ref): string
    {
        $base = rtrim((string) ($GLOBALS['baseurl'] ?? ''), '/');
        return $base . '/pages/view.php?ref=' . $ref;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{event_id:?int,event_name:?string}>
     */
    private static function eventInfo(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return array();
        }
        $rows = ps_query(
            'SELECT i.resource_id, i.event_id, e.display_name
               FROM hmcc_item i
          LEFT JOIN hmcc_event e ON e.id = i.event_id
              WHERE i.resource_id IN (' . ps_param_insert(count($ids)) . ')',
            ps_param_fill($ids, 'i')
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

    private static function refreshResource(int $resourceId): void
    {
        if ($resourceId <= 0) {
            return;
        }
        unset($GLOBALS['get_resource_data_cache'][$resourceId]);
        unset($GLOBALS['resource_access_cache'][$resourceId]);
        clear_query_cache('schema');
    }

    private static function appendAudit(int $userId, ?int $eventId, int $suggestionId, array $details): int
    {
        $eventSql = $eventId === null ? 'NULL' : (string) (int) $eventId;
        ps_query(
            "INSERT INTO hmcc_audit (actor_user_id, action, object_type, object_id, event_id, details_json, created_at)
             VALUES (?, ?, ?, ?, $eventSql, ?, NOW())",
            array(
                'i', $userId,
                's', 'actions.decide',
                's', 'action_suggestion',
                'i', $suggestionId,
                's', json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            )
        );
        return (int) sql_insert_id();
    }

    /**
     * Run callback in a DB transaction (same pattern as ActionRun/People).
     */
    private static function runInTransaction(callable $callback)
    {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        $previousFlag = $GLOBALS['sql_transaction_in_progress'] ?? null;
        $previousUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['use_error_exception'] = true;

        if ($useCoreTransactions) {
            if (!db_begin_transaction('hmcc_action_decide')) {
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
                if (!db_end_transaction('hmcc_action_decide')) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction('hmcc_action_decide');
                } else {
                    ps_query('ROLLBACK', array(), '', -1, false, 0);
                }
            } catch (\Throwable $ignore) {
                // Preserve original failure.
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
            } elseif ($previousFlag !== null) {
                $GLOBALS['sql_transaction_in_progress'] = $previousFlag;
            }
        }
    }
}
