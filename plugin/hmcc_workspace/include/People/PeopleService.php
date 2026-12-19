<?php
/**
 * HMCC People / face grouping service (human-approved writes only).
 *
 * Reads require an authenticated session with hmcc_people_manage. Every
 * mutation also requires the authenticated session to match the actor userId,
 * validates state and IDs, and writes an append-only hmcc_audit row with
 * before/after names, nodes, observations and resource lists.
 *
 * Core ResourceSpace writes happen ONLY on explicit human actions:
 *  - confirm/assign cluster: hmcc_person + field node via set_node, add the
 *    node to the cluster's resources via add_resource_nodes (or comma-separated
 *    text-field update when the configured field is text), update
 *    resource_face.node for source='resource_face' observations with a
 *    non-null source_ref, mark the cluster confirmed.
 *  - merge: move node/name assignments to target, remove source node links,
 *    remap resource_face.node, reassign confirmed clusters and suggested
 *    references, retire source as merged.
 *  - split: move selected observations to a new candidate cluster; only a
 *    confirmed source cluster removes the old person's node/name from resources
 *    that lose all of that person's confirmed faces, and clears moved
 *    resource_face.node values.
 *  - rename: update hmcc_person + core node name (node mode) or resource text
 *    field values (text mode).
 *  - ignore: candidate cluster status only, no core writes.
 *
 * Never calls faces_tag.php / official auto propagation, never modifies other
 * candidate clusters, never auto-confirms and never names pending clusters.
 * Demo default field 29 is a text field; both node-backed Dynamic Keywords
 * List and text-field fallback modes are supported. Core field metadata is
 * never modified.
 */

namespace Hmcc\People;

use Hmcc\Api;
use Hmcc\Auth;
use Hmcc\Library;
use Hmcc\Review\Events;

require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';
require_once dirname(__DIR__) . '/Review/Events.php';

class PeopleService
{
    // ---------------------------------------------------------------------
    // Public API: reads
    // ---------------------------------------------------------------------

    /**
     * Active confirmed people with counts, cover crop URL and node ref.
     *
     * @return list<array>
     */
    public static function listPeople(): array
    {
        self::requireManagerRead();

        $rows = ps_query(
            "SELECT p.*
               FROM hmcc_person p
              WHERE p.status = 'active'
              ORDER BY LOWER(p.display_name) ASC, p.id ASC",
            array()
        );

        // Counts/covers only include resources readable by the current user
        // (hidden _Review/_Quarantine, archived or ACL-denied resources are
        // excluded before aggregation).
        $memberRows = ps_query(
            "SELECT c.person_id, m.observation_id, m.resource_id, m.is_reference
               FROM hmcc_face_cluster c
               JOIN hmcc_face_cluster_member m ON m.cluster_id = c.id
              WHERE c.status = 'confirmed' AND c.person_id IS NOT NULL
              ORDER BY c.person_id ASC, m.is_reference DESC, m.observation_id ASC",
            array()
        );
        $candidateResourceIds = array();
        foreach ($memberRows as $memberRow) {
            $candidateResourceIds[(int) $memberRow['resource_id']] = (int) $memberRow['resource_id'];
        }
        $readableResourceIds = Library::readableResourceIds(array_values($candidateResourceIds));
        $readableSet = array_fill_keys($readableResourceIds, true);

        $faceCounts = array();
        $resourceSets = array();
        $coverByPerson = array();
        foreach ($memberRows as $memberRow) {
            $pid = (int) $memberRow['person_id'];
            $obsId = (int) $memberRow['observation_id'];
            $resourceId = (int) $memberRow['resource_id'];
            if (!isset($readableSet[$resourceId])) {
                continue;
            }
            $faceCounts[$pid][$obsId] = true;
            $resourceSets[$pid][$resourceId] = true;
            if (!isset($coverByPerson[$pid])) {
                $coverByPerson[$pid] = $obsId;
            }
        }

        $people = array();
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $faceCount = isset($faceCounts[$id]) ? count($faceCounts[$id]) : 0;
            $assetCount = isset($resourceSets[$id]) ? count($resourceSets[$id]) : 0;
            $coverObs = $coverByPerson[$id] ?? null;
            $coverUrl = $coverObs !== null ? self::faceCropUrl($coverObs) : null;
            $people[] = array(
                'id' => $id,
                'display_name' => (string) $row['display_name'],
                'name' => (string) $row['display_name'],
                'node_ref' => $row['node_ref'] === null ? null : (int) $row['node_ref'],
                'status' => (string) $row['status'],
                'face_count' => $faceCount,
                'observation_count' => $faceCount,
                'asset_count' => $assetCount,
                'resource_count' => $assetCount,
                'cover_observation_id' => $coverObs,
                'cover_url' => $coverUrl,
                'crop_url' => $coverUrl,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            );
        }
        return $people;
    }

    /**
     * Candidate clusters with member observation summaries, resources and
     * counts. Ignored and confirmed clusters are excluded. Suggested person
     * is an advisory hint only; pending clusters remain unnamed.
     *
     * @return list<array>
     */
    public static function listSuggestions(): array
    {
        self::requireManagerRead();

        $clusterRows = ps_query(
            "SELECT c.*,
                    p.display_name AS suggested_person_name
               FROM hmcc_face_cluster c
          LEFT JOIN hmcc_person p
                 ON p.id = c.suggested_person_id AND p.status = 'active'
              WHERE c.status = 'candidate'
                AND EXISTS (
                    SELECT 1 FROM hmcc_face_cluster_member cm WHERE cm.cluster_id = c.id
                )
              ORDER BY c.id ASC",
            array()
        );
        if (count($clusterRows) === 0) {
            return array();
        }

        $clusterIds = array_map(static fn($row) => (int) $row['id'], $clusterRows);
        $memberRows = ps_query(
            'SELECT m.cluster_id, m.observation_id, m.resource_id, m.similarity_score, m.is_reference,
                    o.source, o.source_ref, o.frame_time_seconds, o.bbox_json, o.det_score
               FROM hmcc_face_cluster_member m
               JOIN hmcc_face_observation o ON o.id = m.observation_id
              WHERE m.cluster_id IN (' . ps_param_insert(count($clusterIds)) . ')
              ORDER BY m.cluster_id ASC, m.observation_id ASC',
            ps_param_fill($clusterIds, 'i')
        );

        $resourceIds = array();
        foreach ($memberRows as $memberRow) {
            $resourceIds[(int) $memberRow['resource_id']] = (int) $memberRow['resource_id'];
        }
        $readableIds = Library::readableResourceIds(array_values($resourceIds));
        $readableSet = array_fill_keys($readableIds, true);
        $resourceInfo = self::resourceSummaries($readableIds);

        $membersByCluster = array();
        $resourcesByCluster = array();
        foreach ($memberRows as $memberRow) {
            $clusterId = (int) $memberRow['cluster_id'];
            $obsId = (int) $memberRow['observation_id'];
            $resourceId = (int) $memberRow['resource_id'];
            // Never surface members/metadata from unreadable, archived or
            // hidden (_Review/_Quarantine) resources through People APIs.
            if (!isset($readableSet[$resourceId])) {
                continue;
            }
            $info = $resourceInfo[$resourceId] ?? array('title' => '', 'thumb_url' => '', 'media_type' => '');
            $membersByCluster[$clusterId][] = array(
                'id' => $obsId,
                'observation_id' => $obsId,
                'resource_id' => $resourceId,
                'resource_title' => $info['title'],
                'resource_thumb_url' => $info['thumb_url'],
                'media_type' => $info['media_type'],
                'source' => (string) $memberRow['source'],
                'source_ref' => $memberRow['source_ref'] === null ? null : (int) $memberRow['source_ref'],
                'frame_time_seconds' => $memberRow['frame_time_seconds'] === null
                    ? null
                    : (float) $memberRow['frame_time_seconds'],
                'bbox' => self::decodeBbox($memberRow['bbox_json'] ?? null),
                'det_score' => $memberRow['det_score'] === null ? null : (float) $memberRow['det_score'],
                'crop_url' => self::faceCropUrl($obsId),
                'similarity_score' => $memberRow['similarity_score'] === null
                    ? null
                    : (float) $memberRow['similarity_score'],
                'is_reference' => (int) $memberRow['is_reference'] === 1,
                'cluster_id' => $clusterId,
                'cluster_status' => 'candidate',
                'person_id' => null,
                'person_name' => null,
            );
            $resourcesByCluster[$clusterId][$resourceId] = $resourceId;
        }

        $suggestions = array();
        foreach ($clusterRows as $clusterRow) {
            $clusterId = (int) $clusterRow['id'];
            $members = $membersByCluster[$clusterId] ?? array();
            if (count($members) === 0) {
                // Cluster is composed entirely of unreadable/hidden resources.
                continue;
            }
            $resourceList = array_values($resourcesByCluster[$clusterId] ?? array());
            sort($resourceList, SORT_NUMERIC);
            $coverObs = null;
            foreach ($members as $member) {
                if ($member['is_reference']) {
                    $coverObs = $member['id'];
                    break;
                }
            }
            if ($coverObs === null && count($members) > 0) {
                $coverObs = $members[0]['id'];
            }
            $faceCount = count($members);
            $assetCount = count($resourceList);
            $suggestions[] = array(
                'id' => $clusterId,
                'cluster_id' => $clusterId,
                'run_id' => $clusterRow['run_id'] === null ? null : (int) $clusterRow['run_id'],
                'status' => 'candidate',
                'suggested_person_id' => $clusterRow['suggested_person_id'] === null
                    ? null
                    : (int) $clusterRow['suggested_person_id'],
                'suggested_person_name' => $clusterRow['suggested_person_name'] === null
                    ? null
                    : (string) $clusterRow['suggested_person_name'],
                'face_count' => $faceCount,
                'observation_count' => $faceCount,
                'asset_count' => $assetCount,
                'resource_count' => $assetCount,
                'resources' => $resourceList,
                'cover_observation_id' => $coverObs,
                'cover_url' => $coverObs !== null ? self::faceCropUrl($coverObs) : null,
                'members' => $members,
            );
        }
        return $suggestions;
    }

    // ---------------------------------------------------------------------
    // Public API: human-approved mutations
    // ---------------------------------------------------------------------

    /**
     * Confirm a candidate cluster as a new person (existingPersonId null) or
     * assign it to an existing active person. Idempotent when repeated with
     * the same confirmed person; conflicting targets return 409.
     */
    public static function confirmCluster(int $clusterId, string $displayName, ?int $existingPersonId, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_people_manage');

        $field = self::personField();
        $mode = self::requirePersonFieldMode($field);
        if ($existingPersonId !== null && $existingPersonId <= 0) {
            Api::error('invalid_existing_person_id', 'existing_person_id must be a positive integer', 400);
        }

        $preCluster = self::findCluster($clusterId);
        if ($preCluster === null) {
            Api::error('not_found', 'Cluster not found', 404);
        }
        $preStatus = (string) ($preCluster['status'] ?? '');
        $prePersonId = $preCluster['person_id'] === null ? null : (int) $preCluster['person_id'];

        return self::runInTransaction(function () use (
            $clusterId,
            $displayName,
            $existingPersonId,
            $userId,
            $field,
            $mode,
            $preCluster,
            $preStatus,
            $prePersonId
        ): array {
            // Lock persons before clusters (deterministic order with merge,
            // split and rename). New-person creation locks all active people
            // so concurrent confirms cannot create duplicate active names.
            $lockedPerson = null;
            if ($preStatus === 'confirmed') {
                if ($prePersonId !== null && $prePersonId > 0) {
                    $lockedPerson = self::lockPerson($prePersonId, false);
                }
            } elseif ($existingPersonId !== null) {
                $lockedPerson = self::lockPerson($existingPersonId, false);
            } else {
                self::lockAllActivePeople();
            }
            $cluster = self::lockCluster($clusterId);

            // Revalidate the pre-read cluster state after acquiring locks.
            $lockedStatus = (string) ($cluster['status'] ?? '');
            $lockedPersonId = $cluster['person_id'] === null ? null : (int) $cluster['person_id'];
            if ($preStatus !== $lockedStatus || $prePersonId !== $lockedPersonId) {
                Api::error('conflict', 'Cluster changed concurrently; refresh and try again', 409);
            }

            // Existing confirmed cluster: idempotent for the same person,
            // conflict for anything else.
            if ($cluster['status'] === 'confirmed') {
                $confirmedPersonId = (int) ($cluster['person_id'] ?? 0);
                if ($existingPersonId !== null && $existingPersonId !== $confirmedPersonId) {
                    Api::error('cluster_already_confirmed', 'Cluster is already confirmed to a different person', 409);
                }
                if ($existingPersonId === null) {
                    $name = self::normalizeName($displayName, $mode);
                    $person = $confirmedPersonId > 0
                        ? ($lockedPerson !== null && (int) $lockedPerson['id'] === $confirmedPersonId
                            ? $lockedPerson
                            : self::lockPerson($confirmedPersonId, false))
                        : null;
                    if ($person === null || $name !== (string) $person['display_name']) {
                        Api::error('cluster_already_confirmed', 'Cluster is already confirmed to a different person', 409);
                    }
                }
                return self::confirmationResult($cluster, true);
            }
            if ($cluster['status'] !== 'candidate') {
                Api::error('cluster_ignored', 'An ignored cluster cannot be confirmed', 409);
            }

            if ($existingPersonId !== null) {
                $person = $lockedPerson !== null && (int) $lockedPerson['id'] === $existingPersonId
                    ? $lockedPerson
                    : self::lockPerson($existingPersonId, false);
                if ($person === null) {
                    Api::error('person_not_found', 'Person not found', 404);
                }
                if ($person['status'] !== 'active') {
                    Api::error('person_not_active', 'Person is not active', 409);
                }
                $provided = trim($displayName);
                if ($provided !== '') {
                    $normalizedProvided = self::normalizeName($provided, $mode);
                    $existingName = (string) $person['display_name'];
                    if ($normalizedProvided !== $existingName) {
                        Api::error(
                            'person_name_mismatch',
                            'display_name does not match the selected existing person',
                            400
                        );
                    }
                }
                $personId = (int) $person['id'];
                $personName = (string) $person['display_name'];
                $nodeRef = $mode === 'nodes' ? self::ensureNodeForPerson($field, $person) : null;
                $person = self::lockPerson($personId, false);
                if ($person === null) {
                    Api::error('person_not_found', 'Person not found', 404);
                }
                $auditAction = 'people.assign_cluster';
            } else {
                $personName = self::normalizeName($displayName, $mode);
                $duplicate = ps_query(
                    "SELECT id FROM hmcc_person
                      WHERE status = 'active' AND LOWER(display_name) = LOWER(?) FOR UPDATE",
                    array('s', $personName)
                );
                if (count($duplicate) > 0) {
                    Api::error('duplicate_person', 'An active person with this name already exists', 409);
                }
                $nodeRef = null;
                $createdBy = $userId;
                if ($mode === 'nodes') {
                    $nodeRef = self::resolveNewPersonNode($field, $personName);
                    ps_query(
                        'INSERT INTO hmcc_person (node_ref, display_name, status, created_by, created_at, updated_at)
                         VALUES (?, ?, ?, ?, NOW(), NOW())',
                        array('i', $nodeRef, 's', $personName, 's', 'active', 'i', $createdBy)
                    );
                } else {
                    ps_query(
                        'INSERT INTO hmcc_person (node_ref, display_name, status, created_by, created_at, updated_at)
                         VALUES (NULL, ?, ?, ?, NOW(), NOW())',
                        array('s', $personName, 's', 'active', 'i', $createdBy)
                    );
                }
                $personId = (int) sql_insert_id();
                if ($personId <= 0) {
                    Api::error('create_failed', 'Could not create the person record', 500);
                }
                $person = self::findPerson($personId);
                if ($person === null) {
                    Api::error('create_failed', 'Could not load the created person record', 500);
                }
                $auditAction = 'people.confirm_cluster';
            }

            $writeback = self::writePersonToCluster($cluster, $person, $field, $mode, $nodeRef, $userId, $auditAction);
            $freshCluster = self::lockCluster($clusterId);
            self::refreshResources($writeback['resources']);

            return array_merge(self::confirmationResult($freshCluster, false), array(
                'resources' => $writeback['resources'],
                'observation_ids' => $writeback['observation_ids'],
                'node_ref' => $nodeRef,
                'field_mode' => $mode,
            ));
        });
    }

    /**
     * Assign a candidate cluster to an existing active person.
     */
    public static function assignToPerson(int $clusterId, int $personId, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_people_manage');
        if ($personId <= 0) {
            Api::error('invalid_person_id', 'person_id must be a positive integer', 400);
        }

        return self::confirmCluster($clusterId, '', $personId, $userId);
    }

    /**
     * Merge source active person into target active person; source is retired
     * (status=merged, merged_into_id=target). Resources/faces are never
     * deleted; stale source node links and resource_face.node references move
     * to the target node.
     */
    public static function mergePeople(int $sourcePersonId, int $targetPersonId, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_people_manage');
        if ($sourcePersonId <= 0 || $targetPersonId <= 0) {
            Api::error('invalid_person_id', 'Person IDs must be positive integers', 400);
        }
        if ($sourcePersonId === $targetPersonId) {
            Api::error('invalid_merge', 'Cannot merge a person into themselves', 400);
        }
        $field = self::personField();
        $mode = self::requirePersonFieldMode($field);

        return self::runInTransaction(function () use ($sourcePersonId, $targetPersonId, $userId, $field, $mode): array {
            // Deterministic person locking order (ascending id) before clusters.
            $personRows = ps_query(
                'SELECT * FROM hmcc_person WHERE id IN (?, ?) ORDER BY id ASC FOR UPDATE',
                array('i', $sourcePersonId, 'i', $targetPersonId)
            );
            $personsById = array();
            foreach ($personRows as $personRow) {
                $personsById[(int) $personRow['id']] = $personRow;
            }
            $source = $personsById[$sourcePersonId] ?? null;
            if ($source === null) {
                Api::error('person_not_found', 'Source person not found', 404);
            }
            $target = $personsById[$targetPersonId] ?? null;
            if ($target === null) {
                Api::error('person_not_found', 'Target person not found', 404);
            }
            if ($source['status'] !== 'active' || $target['status'] !== 'active') {
                Api::error('person_not_active', 'Both people must be active to merge', 409);
            }
            // Lock clusters whose ownership/suggestion links will be moved.
            ps_query(
                'SELECT id FROM hmcc_face_cluster
                  WHERE person_id = ? OR suggested_person_id = ?
                  ORDER BY id ASC FOR UPDATE',
                array('i', $sourcePersonId, 'i', $sourcePersonId)
            );

            $sourceName = (string) $source['display_name'];
            $targetName = (string) $target['display_name'];
            $sourceNode = $source['node_ref'] === null ? 0 : (int) $source['node_ref'];
            $targetNode = $target['node_ref'] === null ? 0 : (int) $target['node_ref'];
            if ($mode === 'nodes') {
                $target = self::lockPerson($targetPersonId) ?? $target;
                $targetNode = self::ensureNodeForPerson($field, $target);
                $target = self::lockPerson($targetPersonId) ?? $target;
                if ($sourceNode > 0 && $sourceNode === $targetNode) {
                    Api::error('duplicate_person', 'Source and target already share a node', 409);
                }
            }

            $resources = self::personResourceIds($source, $field, $mode);
            $facesUpdated = 0;
            $clearedResources = array();

            if ($mode === 'nodes') {
                foreach ($resources as $resourceId) {
                    if ($targetNode > 0 && !self::resourceHasNode($resourceId, $field, $targetNode)) {
                        $ok = add_resource_nodes($resourceId, array($targetNode), false, true);
                        if (!$ok) {
                            Api::error('update_failed', 'Could not add the target person node to resource ' . $resourceId, 400);
                        }
                    }
                    if ($sourceNode > 0 && $sourceNode !== $targetNode
                        && self::resourceHasNode($resourceId, $field, $sourceNode)) {
                        delete_resource_nodes($resourceId, array($sourceNode), true);
                        $clearedResources[] = $resourceId;
                    }
                }
                if ($sourceNode > 0 && $targetNode > 0 && $sourceNode !== $targetNode) {
                    $facesUpdated = (int) ps_value(
                        'SELECT COUNT(*) AS `value` FROM resource_face WHERE node = ?',
                        array('i', $sourceNode),
                        0
                    );
                    ps_query(
                        'UPDATE resource_face SET node = ? WHERE node = ?',
                        array('i', $targetNode, 'i', $sourceNode)
                    );
                }
            } else {
                foreach ($resources as $resourceId) {
                    $current = self::splitNames(self::fieldTextValue($resourceId, $field));
                    if (!in_array($sourceName, $current, true)) {
                        continue;
                    }
                    $next = array_values(array_filter(
                        $current,
                        static fn($name) => $name !== $sourceName
                    ));
                    if ($targetName !== '' && !in_array($targetName, $next, true)) {
                        $next[] = $targetName;
                    }
                    if (self::textWriteNames($resourceId, $field, $next)) {
                        $clearedResources[] = $resourceId;
                    }
                }
            }

            $clustersMoved = (int) ps_value(
                'SELECT COUNT(*) AS `value` FROM hmcc_face_cluster WHERE person_id = ?',
                array('i', $sourcePersonId),
                0
            );
            ps_query(
                'UPDATE hmcc_face_cluster SET person_id = ?, updated_at = NOW() WHERE person_id = ?',
                array('i', $targetPersonId, 'i', $sourcePersonId)
            );
            $suggestionsRemapped = (int) ps_value(
                'SELECT COUNT(*) AS `value` FROM hmcc_face_cluster WHERE suggested_person_id = ?',
                array('i', $sourcePersonId),
                0
            );
            ps_query(
                'UPDATE hmcc_face_cluster SET suggested_person_id = ?, updated_at = NOW() WHERE suggested_person_id = ?',
                array('i', $targetPersonId, 'i', $sourcePersonId)
            );
            ps_query(
                "UPDATE hmcc_person
                    SET status = 'merged', merged_into_id = ?, updated_at = NOW()
                  WHERE id = ?",
                array('i', $targetPersonId, 'i', $sourcePersonId)
            );

            self::audit(
                $userId,
                'people.merge',
                'person',
                $sourcePersonId,
                array(
                    'source_person_id' => $sourcePersonId,
                    'target_person_id' => $targetPersonId,
                    'before' => array(
                        'source' => array(
                            'id' => $sourcePersonId,
                            'name' => $sourceName,
                            'node_ref' => $sourceNode > 0 ? $sourceNode : null,
                            'status' => 'active',
                        ),
                        'target' => array(
                            'id' => $targetPersonId,
                            'name' => $targetName,
                            'node_ref' => $targetNode > 0 ? $targetNode : null,
                            'status' => 'active',
                        ),
                    ),
                    'after' => array(
                        'source' => array(
                            'id' => $sourcePersonId,
                            'name' => $sourceName,
                            'node_ref' => $sourceNode > 0 ? $sourceNode : null,
                            'status' => 'merged',
                            'merged_into_id' => $targetPersonId,
                        ),
                        'target' => array(
                            'id' => $targetPersonId,
                            'name' => $targetName,
                            'node_ref' => $targetNode > 0 ? $targetNode : null,
                            'status' => 'active',
                        ),
                    ),
                    'source_name' => $sourceName,
                    'target_name' => $targetName,
                    'resources' => $resources,
                    'resources_changed' => array_values(array_unique($clearedResources)),
                    'faces_updated' => $facesUpdated,
                    'clusters_moved' => $clustersMoved,
                    'suggestions_remapped' => $suggestionsRemapped,
                )
            );

            self::refreshResources($resources);
            $freshSource = self::findPerson($sourcePersonId);
            $freshTarget = self::findPerson($targetPersonId);
            return array(
                'source_person' => self::presentPerson($freshSource),
                'target_person' => self::presentPerson($freshTarget),
                'source_person_id' => $sourcePersonId,
                'target_person_id' => $targetPersonId,
                'node_ref' => $mode === 'nodes' ? $targetNode : null,
                'resources' => $resources,
                'faces_updated' => $facesUpdated,
                'clusters_moved' => $clustersMoved,
                'suggestions_remapped' => $suggestionsRemapped,
                'field_mode' => $mode,
            );
        });
    }

    /**
     * Move selected member observations from a cluster to a new candidate
     * cluster. If the source cluster was confirmed, the old person node/name
     * is removed from resources that lose ALL that person's confirmed faces,
     * moved resource_face.node values are cleared, and affected resources are
     * reindexed. Splitting a candidate cluster makes no core changes.
     */
    public static function splitFaces(int $clusterId, array $observationIds, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_people_manage');

        $normalizedIds = array();
        foreach ($observationIds as $rawId) {
            if (is_bool($rawId) || !is_numeric($rawId) || (int) $rawId <= 0 || (int) $rawId != $rawId) {
                Api::error('invalid_observations', 'observation_ids must be positive integers', 400);
            }
            $normalizedIds[(int) $rawId] = (int) $rawId;
        }
        $normalizedIds = array_values($normalizedIds);
        sort($normalizedIds, SORT_NUMERIC);
        if (count($normalizedIds) === 0) {
            Api::error('invalid_observations', 'Select at least one face to split', 400);
        }

        $field = self::personField();
        $mode = self::requirePersonFieldMode($field);

        $preCluster = self::findCluster($clusterId);
        if ($preCluster === null) {
            Api::error('not_found', 'Cluster not found', 404);
        }
        $preStatus = (string) ($preCluster['status'] ?? '');
        $prePersonId = $preCluster['person_id'] === null ? null : (int) $preCluster['person_id'];

        return self::runInTransaction(function () use ($clusterId, $normalizedIds, $userId, $field, $mode, $preCluster, $preStatus, $prePersonId): array {
            // Lock person before cluster/members for deterministic ordering.
            $lockedOldPerson = null;
            if ($preStatus === 'confirmed' && $prePersonId !== null && $prePersonId > 0) {
                $lockedOldPerson = self::lockPerson($prePersonId, false);
            }
            $cluster = self::lockCluster($clusterId);
            $lockedStatus = (string) ($cluster['status'] ?? '');
            $lockedPersonId = $cluster['person_id'] === null ? null : (int) $cluster['person_id'];
            if ($preStatus !== $lockedStatus || $prePersonId !== $lockedPersonId) {
                Api::error('conflict', 'Cluster changed concurrently; refresh and try again', 409);
            }
            if ($cluster['status'] === 'ignored') {
                Api::error('cluster_ignored', 'Ignored clusters cannot be split', 409);
            }
            if (!in_array($cluster['status'], array('candidate', 'confirmed'), true)) {
                Api::error('invalid_state', 'Cluster cannot be split in its current state', 409);
            }

            $memberRows = ps_query(
                'SELECT m.cluster_id, m.observation_id, m.resource_id, m.similarity_score, m.is_reference,
                        o.source, o.source_ref
                   FROM hmcc_face_cluster_member m
                   JOIN hmcc_face_observation o ON o.id = m.observation_id
                  WHERE m.cluster_id = ?
                  ORDER BY m.observation_id ASC
                  FOR UPDATE',
                array('i', $clusterId)
            );
            $membersById = array();
            foreach ($memberRows as $memberRow) {
                $membersById[(int) $memberRow['observation_id']] = $memberRow;
            }
            foreach ($normalizedIds as $obsId) {
                if (!isset($membersById[$obsId])) {
                    Api::error('observation_not_found', 'Observation ' . $obsId . ' is not a member of this cluster', 404);
                }
            }

            $isConfirmed = $cluster['status'] === 'confirmed';
            $oldPerson = null;
            if ($isConfirmed) {
                $oldPersonId = (int) ($cluster['person_id'] ?? 0);
                $oldPerson = ($lockedOldPerson !== null && (int) $lockedOldPerson['id'] === $oldPersonId)
                    ? $lockedOldPerson
                    : ($oldPersonId > 0 ? self::lockPerson($oldPersonId, false) : null);
                if ($oldPerson === null) {
                    Api::error('person_not_found', 'Confirmed cluster person was not found', 409);
                }
            }

            $selected = array();
            foreach ($normalizedIds as $obsId) {
                $selected[] = $membersById[$obsId];
            }

            // Delete selected member rows from the old cluster first so the
            // UNIQUE(observation_id) constraint allows moving them.
            ps_query(
                'DELETE FROM hmcc_face_cluster_member
                  WHERE cluster_id = ? AND observation_id IN (' . ps_param_insert(count($normalizedIds)) . ')',
                array_merge(array('i', $clusterId), ps_param_fill($normalizedIds, 'i'))
            );
            $remaining = (int) ps_value(
                'SELECT COUNT(*) AS `value` FROM hmcc_face_cluster_member WHERE cluster_id = ?',
                array('i', $clusterId),
                0
            );
            if (!$isConfirmed && $remaining === 0) {
                ps_query('DELETE FROM hmcc_face_cluster WHERE id = ?', array('i', $clusterId));
            }

            $runId = $cluster['run_id'] === null ? null : (int) $cluster['run_id'];
            $suggestedId = null;
            if ($isConfirmed) {
                $suggestedId = (int) $cluster['person_id'];
            } elseif ($cluster['suggested_person_id'] !== null) {
                $suggestedId = (int) $cluster['suggested_person_id'];
            }
            $runSql = $runId === null ? 'NULL' : (string) $runId;
            $suggestedSql = $suggestedId === null ? 'NULL' : (string) $suggestedId;
            ps_query(
                "INSERT INTO hmcc_face_cluster
                    (run_id, status, suggested_person_id, person_id, created_by, created_at, updated_at)
                 VALUES ($runSql, 'candidate', $suggestedSql, NULL, ?, NOW(), NOW())",
                array('i', $userId)
            );
            $newClusterId = (int) sql_insert_id();
            if ($newClusterId <= 0) {
                Api::error('create_failed', 'Could not create the split cluster', 500);
            }
            foreach ($selected as $memberRow) {
                if ($memberRow['similarity_score'] === null) {
                    ps_query(
                        'INSERT INTO hmcc_face_cluster_member
                            (cluster_id, observation_id, resource_id, similarity_score, is_reference)
                         VALUES (?, ?, ?, NULL, ?)',
                        array(
                            'i', $newClusterId,
                            'i', (int) $memberRow['observation_id'],
                            'i', (int) $memberRow['resource_id'],
                            'i', (int) $memberRow['is_reference'],
                        )
                    );
                } else {
                    ps_query(
                        'INSERT INTO hmcc_face_cluster_member
                            (cluster_id, observation_id, resource_id, similarity_score, is_reference)
                         VALUES (?, ?, ?, ?, ?)',
                        array(
                            'i', $newClusterId,
                            'i', (int) $memberRow['observation_id'],
                            'i', (int) $memberRow['resource_id'],
                            'd', (float) $memberRow['similarity_score'],
                            'i', (int) $memberRow['is_reference'],
                        )
                    );
                }
            }

            $affectedResources = array();
            foreach ($selected as $memberRow) {
                $affectedResources[(int) $memberRow['resource_id']] = (int) $memberRow['resource_id'];
            }
            $affectedResources = array_values($affectedResources);
            sort($affectedResources, SORT_NUMERIC);
            $clearedResources = array();
            $facesCleared = 0;

            if ($isConfirmed && $oldPerson !== null) {
                // Clear resource_face.node for moved official photo faces.
                foreach ($selected as $memberRow) {
                    if ($memberRow['source'] === 'resource_face' && $memberRow['source_ref'] !== null) {
                        ps_query(
                            'UPDATE resource_face SET node = NULL WHERE ref = ? AND resource = ?',
                            array('i', (int) $memberRow['source_ref'], 'i', (int) $memberRow['resource_id'])
                        );
                        $facesCleared++;
                    }
                }
                // Remove old person node/name only when the resource has no
                // remaining confirmed observation of that person.
                foreach ($affectedResources as $resourceId) {
                    $remainingForPerson = (int) ps_value(
                        "SELECT COUNT(*) AS `value`
                           FROM hmcc_face_cluster_member m
                           JOIN hmcc_face_cluster c ON c.id = m.cluster_id
                          WHERE c.status = 'confirmed'
                            AND c.person_id = ?
                            AND m.resource_id = ?",
                        array('i', (int) $oldPerson['id'], 'i', $resourceId),
                        0
                    );
                    if ($remainingForPerson > 0) {
                        continue;
                    }
                    if ($mode === 'nodes') {
                        $oldNode = $oldPerson['node_ref'] === null ? 0 : (int) $oldPerson['node_ref'];
                        if ($oldNode > 0 && self::resourceHasNode($resourceId, $field, $oldNode)) {
                            delete_resource_nodes($resourceId, array($oldNode), true);
                            $clearedResources[] = $resourceId;
                        }
                    } else {
                        if (self::textRemoveName($resourceId, $field, (string) $oldPerson['display_name'])) {
                            $clearedResources[] = $resourceId;
                        }
                    }
                }
            }

            self::audit(
                $userId,
                'people.split_faces',
                'cluster',
                $clusterId,
                array(
                    'cluster_id' => $clusterId,
                    'new_cluster_id' => $newClusterId,
                    'observation_ids' => $normalizedIds,
                    'resources' => $affectedResources,
                    'resources_cleared' => array_values(array_unique($clearedResources)),
                    'faces_cleared' => $facesCleared,
                    'before' => array(
                        'cluster_id' => $clusterId,
                        'status' => (string) $cluster['status'],
                        'person_id' => $cluster['person_id'] === null ? null : (int) $cluster['person_id'],
                        'person_name' => $oldPerson !== null ? (string) $oldPerson['display_name'] : null,
                        'node_ref' => $oldPerson !== null && $oldPerson['node_ref'] !== null
                            ? (int) $oldPerson['node_ref']
                            : null,
                        'member_count' => count($membersById),
                    ),
                    'after' => array(
                        'cluster_id' => $clusterId,
                        'status' => $isConfirmed ? 'confirmed' : ($remaining === 0 ? 'deleted' : 'candidate'),
                        'remaining_member_count' => $remaining,
                        'new_cluster' => array(
                            'id' => $newClusterId,
                            'status' => 'candidate',
                            'person_id' => null,
                            'suggested_person_id' => $suggestedId,
                            'member_ids' => $normalizedIds,
                        ),
                    ),
                )
            );

            self::refreshResources($affectedResources);
            $newClusterRow = self::requireClusterRow($newClusterId);
            $oldClusterRow = self::findCluster($clusterId);
            return array(
                'cluster' => self::presentCluster($newClusterRow),
                'new_cluster_id' => $newClusterId,
                'original_cluster' => $oldClusterRow === null ? null : self::presentCluster($oldClusterRow),
                'observation_ids' => $normalizedIds,
                'person' => $oldPerson !== null && $isConfirmed ? self::presentPerson($oldPerson) : null,
                'resources' => $affectedResources,
                'resources_cleared' => array_values(array_unique($clearedResources)),
                'faces_cleared' => $facesCleared,
                'field_mode' => $mode,
            );
        });
    }

    /**
     * Rename an active person: update hmcc_person, core node name (node mode)
     * or resource text field values (text mode), and audit old/new names.
     */
    public static function renamePerson(int $personId, string $displayName, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_people_manage');
        if ($personId <= 0) {
            Api::error('invalid_person_id', 'person_id must be a positive integer', 400);
        }
        $field = self::personField();
        $mode = self::requirePersonFieldMode($field);

        return self::runInTransaction(function () use ($personId, $displayName, $userId, $field, $mode): array {
            // Serialize active-person mutations in ascending id order; this
            // also prevents concurrent renames creating duplicate active names.
            $activeRows = ps_query(
                "SELECT * FROM hmcc_person WHERE status = 'active' ORDER BY id ASC FOR UPDATE",
                array()
            );
            $person = null;
            foreach ($activeRows as $activeRow) {
                if ((int) $activeRow['id'] === $personId) {
                    $person = $activeRow;
                    break;
                }
            }
            if ($person === null) {
                $rawPerson = self::lockPerson($personId, false);
                if ($rawPerson === null) {
                    Api::error('person_not_found', 'Person not found', 404);
                }
                Api::error('person_not_active', 'Only active people can be renamed', 409);
            }
            $newName = self::normalizeName($displayName, $mode);
            $oldName = (string) $person['display_name'];
            if ($newName === $oldName) {
                return array(
                    'person' => self::presentPerson($person),
                    'resources' => self::personResourceIds($person, $field, $mode),
                    'node_ref' => $person['node_ref'] === null ? null : (int) $person['node_ref'],
                    'changed' => false,
                    'field_mode' => $mode,
                );
            }

            $duplicate = ps_query(
                "SELECT id FROM hmcc_person
                  WHERE status = 'active' AND id <> ? AND LOWER(display_name) = LOWER(?)
                  FOR UPDATE",
                array('i', $personId, 's', $newName)
            );
            if (count($duplicate) > 0) {
                Api::error('duplicate_person', 'An active person with this name already exists', 409);
            }

            $resources = self::personResourceIds($person, $field, $mode);
            $nodeRef = $person['node_ref'] === null ? 0 : (int) $person['node_ref'];
            if ($mode === 'nodes') {
                if ($nodeRef <= 0) {
                    $nodeRef = self::ensureNodeForPerson($field, $person);
                }
                $existingNode = (int) get_node_id($newName, $field);
                if ($existingNode > 0 && $existingNode !== $nodeRef) {
                    Api::error('duplicate_person', 'A person field node with this name already exists', 409);
                }
                $updated = set_node($nodeRef, $field, $newName, null, null);
                if ((int) $updated !== $nodeRef) {
                    Api::error('duplicate_person', 'Could not rename the person field node', 409);
                }
                clear_query_cache('schema');
            } else {
                foreach ($resources as $resourceId) {
                    $current = self::splitNames(self::fieldTextValue($resourceId, $field));
                    $touched = false;
                    foreach ($current as $index => $name) {
                        if ($name === $oldName) {
                            $current[$index] = $newName;
                            $touched = true;
                        }
                    }
                    if ($touched) {
                        self::textWriteNames($resourceId, $field, $current);
                    }
                }
            }

            ps_query(
                'UPDATE hmcc_person SET display_name = ?, updated_at = NOW() WHERE id = ?',
                array('s', $newName, 'i', $personId)
            );
            self::audit(
                $userId,
                'people.rename',
                'person',
                $personId,
                array(
                    'person_id' => $personId,
                    'old_name' => $oldName,
                    'new_name' => $newName,
                    'before' => array(
                        'name' => $oldName,
                        'node_ref' => $nodeRef > 0 ? $nodeRef : null,
                    ),
                    'after' => array(
                        'name' => $newName,
                        'node_ref' => $nodeRef > 0 ? $nodeRef : null,
                    ),
                    'resources' => $resources,
                )
            );
            self::refreshResources($resources);
            $fresh = self::findPerson($personId);
            return array(
                'person' => self::presentPerson($fresh),
                'person_id' => $personId,
                'display_name' => $newName,
                'old_name' => $oldName,
                'node_ref' => $mode === 'nodes' ? $nodeRef : null,
                'resources' => $resources,
                'changed' => true,
                'field_mode' => $mode,
            );
        });
    }

    /**
     * Ignore a candidate cluster without writing any name/node. Idempotent.
     */
    public static function ignoreCluster(int $clusterId, int $userId): array
    {
        Events::requireActor($userId, 'hmcc_people_manage');

        return self::runInTransaction(function () use ($clusterId, $userId): array {
            $cluster = self::lockCluster($clusterId);
            if ($cluster['status'] === 'ignored') {
                return array(
                    'cluster' => self::presentCluster($cluster),
                    'cluster_id' => $clusterId,
                    'status' => 'ignored',
                    'already_ignored' => true,
                );
            }
            if ($cluster['status'] !== 'candidate') {
                Api::error('cluster_confirmed', 'Confirmed clusters cannot be ignored', 409);
            }
            $memberRows = ps_query(
                'SELECT observation_id, resource_id FROM hmcc_face_cluster_member
                  WHERE cluster_id = ? ORDER BY observation_id ASC FOR UPDATE',
                array('i', $clusterId)
            );
            $memberIds = array();
            $resourceSet = array();
            foreach ($memberRows as $memberRow) {
                $memberIds[] = (int) $memberRow['observation_id'];
                $resourceSet[(int) $memberRow['resource_id']] = (int) $memberRow['resource_id'];
            }
            $resources = array_values($resourceSet);
            sort($resources, SORT_NUMERIC);
            ps_query(
                "UPDATE hmcc_face_cluster SET status = 'ignored', updated_at = NOW()
                  WHERE id = ? AND status = 'candidate'",
                array('i', $clusterId)
            );
            if (sql_affected_rows() !== 1) {
                Api::error('conflict', 'Cluster changed concurrently; refresh and try again', 409);
            }
            self::audit(
                $userId,
                'people.ignore_cluster',
                'cluster',
                $clusterId,
                array(
                    'cluster_id' => $clusterId,
                    'before' => array('status' => 'candidate'),
                    'after' => array('status' => 'ignored'),
                    'observation_ids' => $memberIds,
                    'resources' => $resources,
                    'core_writes' => false,
                )
            );
            $fresh = self::requireClusterRow($clusterId);
            return array(
                'cluster' => self::presentCluster($fresh),
                'cluster_id' => $clusterId,
                'status' => 'ignored',
                'already_ignored' => false,
            );
        });
    }

    // ---------------------------------------------------------------------
    // Public API: face crop + asset face strip
    // ---------------------------------------------------------------------

    /**
     * Asset face strip summaries for one readable resource. Pending cluster
     * names are never exposed; person_id/person_name only appear for
     * confirmed clusters. Crop URLs point at pages/face_crop.php.
     *
     * @return list<array>
     */
    public static function faceObservationsForAsset(int $resourceId): array
    {
        if ($resourceId <= 0) {
            return array();
        }
        if (!Library::isResourceReadable($resourceId)) {
            return array();
        }
        $rows = ps_query(
            "SELECT o.id, o.resource_id, o.source, o.source_ref, o.frame_time_seconds,
                    o.bbox_json, o.det_score,
                    m.cluster_id, c.status AS cluster_status,
                    c.person_id AS cluster_person_id,
                    p.display_name AS person_name, p.status AS person_status
               FROM hmcc_face_observation o
          LEFT JOIN hmcc_face_cluster_member m ON m.observation_id = o.id
          LEFT JOIN hmcc_face_cluster c ON c.id = m.cluster_id
          LEFT JOIN hmcc_person p ON p.id = c.person_id
              WHERE o.resource_id = ?
              ORDER BY o.id ASC",
            array('i', $resourceId)
        );
        $faces = array();
        foreach ($rows as $row) {
            $clusterStatus = $row['cluster_status'] === null ? null : (string) $row['cluster_status'];
            $confirmed = $clusterStatus === 'confirmed'
                && $row['cluster_person_id'] !== null
                && $row['person_status'] === 'active';
            $obsId = (int) $row['id'];
            $faces[] = array(
                'id' => $obsId,
                'resource_id' => (int) $row['resource_id'],
                'source' => (string) $row['source'],
                'source_ref' => $row['source_ref'] === null ? null : (int) $row['source_ref'],
                'frame_time_seconds' => $row['frame_time_seconds'] === null
                    ? null
                    : (float) $row['frame_time_seconds'],
                'bbox' => self::decodeBbox($row['bbox_json'] ?? null),
                'det_score' => $row['det_score'] === null ? null : (float) $row['det_score'],
                'crop_url' => self::faceCropUrl($obsId),
                'cluster_id' => $row['cluster_id'] === null ? null : (int) $row['cluster_id'],
                'cluster_status' => $clusterStatus,
                'status' => $clusterStatus,
                'pending_suggestion' => $clusterStatus === 'candidate',
                'person_id' => $confirmed ? (int) $row['cluster_person_id'] : null,
                'person_name' => $confirmed ? (string) $row['person_name'] : null,
            );
        }
        return $faces;
    }

    /**
     * Crop an observation's bbox from the ResourceSpace preview using GD.
     * Returns JPEG bytes plus metadata (no filesystem paths).
     *
     * @return array{observation_id:int,resource_id:int,mime:string,width:int,height:int,bytes:string,data_url:string}
     */
    public static function faceCrop(int $observationId): array
    {
        // Same contract as Library::asset: any authenticated session that can
        // read the observation's resource may fetch its crop (hidden
        // _Review/_Quarantine or ACL-denied resources still fail 403).
        Events::requireAuthenticated();
        if ($observationId <= 0) {
            Api::error('invalid_observation_id', 'observation_id must be a positive integer', 400);
        }
        $rows = ps_query(
            'SELECT id, resource_id, source, source_ref, frame_time_seconds, bbox_json, det_score
               FROM hmcc_face_observation WHERE id = ?',
            array('i', $observationId)
        );
        if (count($rows) === 0) {
            Api::error('not_found', 'Face observation not found', 404);
        }
        $obs = $rows[0];
        $resourceId = (int) $obs['resource_id'];
        // Enforces resource existence, hidden collection and resource ACL.
        Library::assertReadable($resourceId);

        $bbox = self::decodeBbox($obs['bbox_json'] ?? null);
        if ($bbox === null || count($bbox) !== 4) {
            Api::error('invalid_bbox', 'Face observation has no valid bounding box', 400);
        }

        $path = get_resource_path($resourceId, true, 'scr', false, 'jpg');
        if (!is_file($path)) {
            $resourceData = get_resource_data($resourceId, true);
            $ext = strtolower((string) ($resourceData['file_extension'] ?? ''));
            if (in_array($ext, array('jpg', 'jpeg'), true)) {
                $path = get_resource_path($resourceId, true, '', false, (string) $resourceData['file_extension']);
            }
        }
        if (!is_file($path)) {
            $path = get_resource_path($resourceId, true, 'pre', false, 'jpg');
        }
        if (!is_file($path)) {
            Api::error('crop_unavailable', 'Preview image is not available for cropping', 404);
        }

        $contents = @file_get_contents($path);
        $image = is_string($contents) && $contents !== '' ? @imagecreatefromstring($contents) : false;
        if ($image === false) {
            Api::error('crop_unavailable', 'Preview image could not be decoded', 404);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($image);
            Api::error('crop_unavailable', 'Preview image has no dimensions', 404);
        }

        // Clamp the stored observation bbox against the actual preview size.
        $x1 = (float) $bbox[0];
        $y1 = (float) $bbox[1];
        $x2 = (float) $bbox[2];
        $y2 = (float) $bbox[3];
        $x1 = max(0.0, min($x1, (float) $width));
        $y1 = max(0.0, min($y1, (float) $height));
        $x2 = max(0.0, min($x2, (float) $width));
        $y2 = max(0.0, min($y2, (float) $height));
        if ($x2 <= $x1 || $y2 <= $y1) {
            imagedestroy($image);
            Api::error('invalid_bbox', 'Face bounding box does not overlap the preview image', 400);
        }
        $srcX = (int) floor($x1);
        $srcY = (int) floor($y1);
        $cropW = max(1, (int) ceil($x2 - $x1));
        $cropH = max(1, (int) ceil($y2 - $y1));
        if ($srcX + $cropW > $width) {
            $cropW = max(1, $width - $srcX);
        }
        if ($srcY + $cropH > $height) {
            $cropH = max(1, $height - $srcY);
        }
        $cropped = imagecrop($image, array(
            'x' => $srcX,
            'y' => $srcY,
            'width' => $cropW,
            'height' => $cropH,
        ));
        imagedestroy($image);
        if ($cropped === false) {
            Api::error('crop_failed', 'Could not crop the face region', 500);
        }
        $outW = imagesx($cropped);
        $outH = imagesy($cropped);
        ob_start();
        imagejpeg($cropped, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($cropped);
        if ($bytes === '') {
            Api::error('crop_failed', 'Could not encode the face crop', 500);
        }
        return array(
            'observation_id' => $observationId,
            'resource_id' => $resourceId,
            'mime' => 'image/jpeg',
            'width' => $outW,
            'height' => $outH,
            'bytes' => $bytes,
            'data_url' => 'data:image/jpeg;base64,' . base64_encode($bytes),
        );
    }

    /**
     * Relative plugin URL for the authenticated face crop endpoint.
     */
    public static function faceCropUrl(int $observationId): string
    {
        $base = rtrim((string) ($GLOBALS['baseurl_short'] ?? ''), '/');
        return $base . '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=' . $observationId;
    }

    // ---------------------------------------------------------------------
    // Internal helpers
    // ---------------------------------------------------------------------

    private static function requireManagerRead(): void
    {
        Events::requireAuthenticated();
        if (!Auth::can('hmcc_people_manage')) {
            Api::error('forbidden', 'You do not have permission to perform this action', 403);
        }
    }

    private static function personField(): int
    {
        $field = Library::configInt('hmcc_person_field', 0);
        if ($field <= 0) {
            Api::error('person_field_unavailable', 'Person field is not configured', 400);
        }
        return $field;
    }

    private static function requirePersonFieldMode(int $field): string
    {
        $mode = Library::personFieldMode($field);
        if ($mode === null) {
            Api::error('person_field_unavailable', 'Configured person field is missing or unsupported', 400);
        }
        return $mode;
    }

    private static function normalizeName(string $name, string $mode): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name);
        $name = is_string($name) ? preg_replace('/\s+/u', ' ', trim($name)) : '';
        $name = is_string($name) ? trim($name) : '';
        if ($name === '') {
            Api::error('invalid_name', 'Person name must not be empty', 400);
        }
        if (mb_strlen($name, 'UTF-8') > 200) {
            Api::error('invalid_name', 'Person name must be 200 characters or fewer', 400);
        }
        if ($mode === 'text' && str_contains($name, ',')) {
            Api::error('invalid_name', 'Person names cannot contain commas', 400);
        }
        return $name;
    }

    private static function requireClusterRow(int $clusterId): array
    {
        if ($clusterId <= 0) {
            Api::error('not_found', 'Cluster not found', 404);
        }
        $cluster = self::findCluster($clusterId);
        if ($cluster === null) {
            Api::error('not_found', 'Cluster not found', 404);
        }
        return $cluster;
    }

    private static function lockCluster(int $clusterId): array
    {
        if ($clusterId <= 0) {
            Api::error('not_found', 'Cluster not found', 404);
        }
        $rows = ps_query('SELECT * FROM hmcc_face_cluster WHERE id = ? FOR UPDATE', array('i', $clusterId));
        if (count($rows) === 0) {
            Api::error('not_found', 'Cluster not found', 404);
        }
        return $rows[0];
    }

    private static function lockPerson(int $personId, bool $requireExists = true): ?array
    {
        if ($personId <= 0) {
            if ($requireExists) {
                Api::error('person_not_found', 'Person not found', 404);
            }
            return null;
        }
        $rows = ps_query('SELECT * FROM hmcc_person WHERE id = ? FOR UPDATE', array('i', $personId));
        if (count($rows) === 0) {
            if ($requireExists) {
                Api::error('person_not_found', 'Person not found', 404);
            }
            return null;
        }
        return $rows[0];
    }

    /**
     * Lock all active people rows in ascending id order, serializing new-person
     * creation/rename duplicate checks deterministically.
     */
    private static function lockAllActivePeople(): void
    {
        ps_query(
            "SELECT * FROM hmcc_person WHERE status = 'active' ORDER BY id ASC FOR UPDATE",
            array()
        );
    }

    private static function findCluster(int $clusterId): ?array
    {
        $rows = ps_query('SELECT * FROM hmcc_face_cluster WHERE id = ?', array('i', $clusterId));
        return count($rows) > 0 ? $rows[0] : null;
    }

    private static function findPerson(int $personId): ?array
    {
        if ($personId <= 0) {
            return null;
        }
        $rows = ps_query('SELECT * FROM hmcc_person WHERE id = ?', array('i', $personId));
        return count($rows) > 0 ? $rows[0] : null;
    }

    private static function presentPerson(?array $person): ?array
    {
        if ($person === null) {
            return null;
        }
        return array(
            'id' => (int) $person['id'],
            'display_name' => (string) $person['display_name'],
            'node_ref' => $person['node_ref'] === null ? null : (int) $person['node_ref'],
            'status' => (string) $person['status'],
            'merged_into_id' => $person['merged_into_id'] === null ? null : (int) $person['merged_into_id'],
            'created_by' => $person['created_by'] === null ? null : (int) $person['created_by'],
            'created_at' => $person['created_at'],
            'updated_at' => $person['updated_at'],
        );
    }

    private static function presentCluster(?array $cluster): ?array
    {
        if ($cluster === null) {
            return null;
        }
        return array(
            'id' => (int) $cluster['id'],
            'run_id' => $cluster['run_id'] === null ? null : (int) $cluster['run_id'],
            'status' => (string) $cluster['status'],
            'suggested_person_id' => $cluster['suggested_person_id'] === null ? null : (int) $cluster['suggested_person_id'],
            'person_id' => $cluster['person_id'] === null ? null : (int) $cluster['person_id'],
            'created_by' => $cluster['created_by'] === null ? null : (int) $cluster['created_by'],
            'confirmed_by' => $cluster['confirmed_by'] === null ? null : (int) $cluster['confirmed_by'],
            'confirmed_at' => $cluster['confirmed_at'],
            'created_at' => $cluster['created_at'],
            'updated_at' => $cluster['updated_at'],
        );
    }

    private static function confirmationResult(array $cluster, bool $alreadyConfirmed): array
    {
        $person = $cluster['person_id'] === null ? null : self::findPerson((int) $cluster['person_id']);
        $nodeRef = $person !== null && $person['node_ref'] !== null ? (int) $person['node_ref'] : null;
        $resourceIds = array();
        $observationIds = array();
        $memberRows = ps_query(
            'SELECT resource_id, observation_id FROM hmcc_face_cluster_member
              WHERE cluster_id = ? ORDER BY observation_id ASC FOR UPDATE',
            array('i', (int) $cluster['id'])
        );
        foreach ($memberRows as $memberRow) {
            $resourceIds[(int) $memberRow['resource_id']] = true;
            $observationIds[] = (int) $memberRow['observation_id'];
        }
        $resourceIds = array_keys($resourceIds);
        sort($resourceIds, SORT_NUMERIC);
        sort($observationIds, SORT_NUMERIC);
        return array(
            'person' => self::presentPerson($person),
            'cluster' => self::presentCluster($cluster),
            'person_id' => $person !== null ? (int) $person['id'] : null,
            'node_ref' => $nodeRef,
            'resources' => $resourceIds,
            'observation_ids' => $observationIds,
            'already_confirmed' => $alreadyConfirmed,
            'field_mode' => Library::personFieldMode(Library::configInt('hmcc_person_field', 0)),
        );
    }

    private static function resolveNewPersonNode(int $field, string $name, int $ignorePersonId = 0): int
    {
        $existing = (int) get_node_id($name, $field);
        if ($existing > 0) {
            $owners = ps_query(
                'SELECT id, status FROM hmcc_person WHERE node_ref = ? FOR UPDATE',
                array('i', $existing)
            );
            if (count($owners) > 0) {
                $owner = $owners[0];
                if ((int) $owner['id'] !== $ignorePersonId) {
                    if ($owner['status'] === 'active') {
                        Api::error('duplicate_person', 'An active person already uses this person field node', 409);
                    }
                    // Release the unique node_ref from a merged/inactive person.
                    ps_query(
                        'UPDATE hmcc_person SET node_ref = NULL WHERE id = ?',
                        array('i', (int) $owner['id'])
                    );
                }
            }
            return $existing;
        }
        $nodeId = (int) set_node(null, $field, $name, null, null);
        if ($nodeId <= 0) {
            Api::error('node_create_failed', 'Could not create the person field node', 500);
        }
        clear_query_cache('schema');
        return $nodeId;
    }

    private static function ensureNodeForPerson(int $field, array $person): int
    {
        $personId = (int) $person['id'];
        $nodeRef = $person['node_ref'] === null ? 0 : (int) $person['node_ref'];
        if ($nodeRef > 0) {
            $node = array();
            if (get_node($nodeRef, $node, false) && isset($node['resource_type_field'])
                && (int) $node['resource_type_field'] === $field) {
                return $nodeRef;
            }
            // Repair stale node_ref: free it before creating/reusing a node.
            ps_query('UPDATE hmcc_person SET node_ref = NULL WHERE id = ?', array('i', $personId));
        }
        $resolved = self::resolveNewPersonNode($field, (string) $person['display_name'], $personId);
        ps_query(
            'UPDATE hmcc_person SET node_ref = ?, updated_at = NOW() WHERE id = ?',
            array('i', $resolved, 'i', $personId)
        );
        return $resolved;
    }

    /**
     * Apply confirmed person name/node to every resource in a cluster and
     * mark the cluster confirmed. Must be called inside a transaction.
     */
    private static function writePersonToCluster(
        array $cluster,
        array $person,
        int $field,
        string $mode,
        ?int $nodeRef,
        int $userId,
        string $auditAction
    ): array {
        $clusterId = (int) $cluster['id'];
        $personId = (int) $person['id'];
        $personName = (string) $person['display_name'];

        $memberRows = ps_query(
            'SELECT m.observation_id, m.resource_id, o.source, o.source_ref
               FROM hmcc_face_cluster_member m
               JOIN hmcc_face_observation o ON o.id = m.observation_id
              WHERE m.cluster_id = ?
              ORDER BY m.observation_id ASC
              FOR UPDATE',
            array('i', $clusterId)
        );
        $resources = array();
        $observationIds = array();
        foreach ($memberRows as $memberRow) {
            $resources[(int) $memberRow['resource_id']] = (int) $memberRow['resource_id'];
            $observationIds[] = (int) $memberRow['observation_id'];
        }
        $resources = array_values($resources);
        sort($resources, SORT_NUMERIC);

        $beforeName = null;
        $beforeNode = null;
        if ($cluster['status'] === 'confirmed' && $cluster['person_id'] !== null) {
            $oldPerson = self::findPerson((int) $cluster['person_id']);
            if ($oldPerson !== null) {
                $beforeName = (string) $oldPerson['display_name'];
                $beforeNode = $oldPerson['node_ref'] === null ? null : (int) $oldPerson['node_ref'];
            }
        }

        foreach ($resources as $resourceId) {
            if ($mode === 'nodes') {
                if ($nodeRef === null || $nodeRef <= 0) {
                    Api::error('node_missing', 'Person field node is not available', 500);
                }
                if (!self::resourceHasNode($resourceId, $field, $nodeRef)) {
                    $ok = add_resource_nodes($resourceId, array($nodeRef), false, true);
                    if (!$ok) {
                        Api::error('update_failed', 'Could not add the person node to resource ' . $resourceId, 400);
                    }
                }
            } else {
                self::textAddName($resourceId, $field, $personName);
            }
        }

        if ($mode === 'nodes' && $nodeRef !== null && $nodeRef > 0) {
            foreach ($memberRows as $memberRow) {
                if ($memberRow['source'] === 'resource_face' && $memberRow['source_ref'] !== null) {
                    ps_query(
                        'UPDATE resource_face SET node = ? WHERE ref = ? AND resource = ?',
                        array('i', $nodeRef, 'i', (int) $memberRow['source_ref'], 'i', (int) $memberRow['resource_id'])
                    );
                }
            }
        }

        ps_query(
            "UPDATE hmcc_face_cluster
                SET status = 'confirmed', person_id = ?, confirmed_by = ?, confirmed_at = NOW(), updated_at = NOW()
              WHERE id = ?",
            array('i', $personId, 'i', $userId, 'i', $clusterId)
        );

        self::audit(
            $userId,
            $auditAction,
            'cluster',
            $clusterId,
            array(
                'cluster_id' => $clusterId,
                'person_id' => $personId,
                'before' => array(
                    'status' => (string) $cluster['status'],
                    'name' => $beforeName,
                    'node_ref' => $beforeNode,
                    'person_id' => $cluster['person_id'] === null ? null : (int) $cluster['person_id'],
                ),
                'after' => array(
                    'status' => 'confirmed',
                    'name' => $personName,
                    'node_ref' => $nodeRef,
                    'person_id' => $personId,
                ),
                'observation_ids' => $observationIds,
                'resources' => $resources,
                'resource_count' => count($resources),
                'field_mode' => $mode,
            )
        );

        return array(
            'resources' => $resources,
            'observation_ids' => $observationIds,
        );
    }

    private static function resourceHasNode(int $resourceId, int $field, int $nodeId): bool
    {
        $nodes = get_resource_nodes($resourceId, $field, false);
        return in_array($nodeId, array_values(array_unique(array_map('intval', is_array($nodes) ? $nodes : array()))), true);
    }

    private static function splitNames(string $value): array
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

    private static function fieldTextValue(int $resourceId, int $field): string
    {
        $data = get_resource_field_data_batch(array($resourceId), true, false);
        $fields = $data[$resourceId] ?? array();
        foreach ($fields as $fieldData) {
            $ref = (int) ($fieldData['resource_type_field'] ?? $fieldData['ref'] ?? 0);
            if ($ref === $field) {
                return (string) ($fieldData['value'] ?? '');
            }
        }
        return '';
    }

    private static function textWriteNames(int $resourceId, int $field, array $names): bool
    {
        $normalized = array();
        foreach ($names as $name) {
            $trimmed = trim((string) $name);
            if ($trimmed !== '') {
                $normalized[$trimmed] = $trimmed;
            }
        }
        $normalized = array_values($normalized);
        sort($normalized, SORT_STRING);
        $current = self::splitNames(self::fieldTextValue($resourceId, $field));
        if ($current === $normalized) {
            return false;
        }
        if (count($normalized) === 0) {
            $nodes = get_resource_nodes($resourceId, $field, false);
            $nodeIds = array_values(array_unique(array_map('intval', is_array($nodes) ? $nodes : array())));
            if (!empty($nodeIds)) {
                delete_resource_nodes($resourceId, $nodeIds, true);
            }
            return true;
        }
        $errors = array();
        $saved = update_field($resourceId, $field, implode(', ', $normalized), $errors, true, false);
        if (!$saved) {
            $message = 'Could not update the person field';
            foreach ($errors as $error) {
                if (is_string($error) && trim($error) !== '') {
                    $message = $error;
                    break;
                }
            }
            Api::error('update_failed', $message, 400);
        }
        return true;
    }

    private static function textAddName(int $resourceId, int $field, string $name): bool
    {
        $names = self::splitNames(self::fieldTextValue($resourceId, $field));
        if (in_array($name, $names, true)) {
            return false;
        }
        $names[] = $name;
        return self::textWriteNames($resourceId, $field, $names);
    }

    private static function textRemoveName(int $resourceId, int $field, string $name): bool
    {
        $names = self::splitNames(self::fieldTextValue($resourceId, $field));
        if (!in_array($name, $names, true)) {
            return false;
        }
        $next = array_values(array_filter($names, static fn($entry) => $entry !== $name));
        self::textWriteNames($resourceId, $field, $next);
        return true;
    }

    private static function textFieldResourcesWithName(int $field, string $name): array
    {
        $rows = ps_query(
            "SELECT DISTINCT rn.resource AS resource_id
               FROM resource_node rn
               JOIN node n ON n.ref = rn.node
               JOIN resource r ON r.ref = rn.resource
              WHERE n.resource_type_field = ?
                AND COALESCE(r.archive, 0) = 0
                AND (n.name = ? OR FIND_IN_SET(?, REPLACE(n.name, ', ', ',')) > 0)
              ORDER BY rn.resource ASC",
            array('i', $field, 's', $name, 's', $name)
        );
        return array_map('intval', array_column($rows, 'resource_id'));
    }

    private static function personResourceIds(array $person, int $field, string $mode): array
    {
        $ids = array();
        if ($mode === 'nodes') {
            $nodeRef = $person['node_ref'] === null ? 0 : (int) $person['node_ref'];
            if ($nodeRef > 0) {
                $ids = array_map(
                    'intval',
                    ps_array(
                        'SELECT DISTINCT rn.resource AS value
                           FROM resource_node rn
                           JOIN resource r ON r.ref = rn.resource
                          WHERE rn.node = ? AND COALESCE(r.archive, 0) = 0
                          ORDER BY rn.resource ASC',
                        array('i', $nodeRef)
                    )
                );
            }
        } else {
            $ids = self::textFieldResourcesWithName($field, (string) $person['display_name']);
        }
        $clusterIds = array_map(
            'intval',
            ps_array(
                "SELECT DISTINCT m.resource_id AS value
                   FROM hmcc_face_cluster_member m
                   JOIN hmcc_face_cluster c ON c.id = m.cluster_id
                   JOIN resource r ON r.ref = m.resource_id
                  WHERE c.status = 'confirmed' AND c.person_id = ? AND COALESCE(r.archive, 0) = 0
                  ORDER BY m.resource_id ASC",
                array('i', (int) $person['id'])
            )
        );
        foreach ($clusterIds as $id) {
            $ids[] = $id;
        }
        $ids = array_values(array_unique(array_filter($ids, static fn($id) => $id > 0)));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private static function resourceSummaries(array $resourceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $resourceIds))));
        if (empty($ids)) {
            return array();
        }
        $resourceData = get_resource_data_batch($ids);
        $titleField = Library::configInt('hmcc_view_title_field', 0);
        $fieldData = get_resource_field_data_batch($ids, true, false);
        $result = array();
        foreach ($ids as $id) {
            $data = $resourceData[$id] ?? null;
            if (!is_array($data)) {
                continue;
            }
            $title = '';
            foreach (($fieldData[$id] ?? array()) as $field) {
                $ref = (int) ($field['resource_type_field'] ?? $field['ref'] ?? 0);
                if ($ref === $titleField) {
                    $title = (string) ($field['value'] ?? '');
                    break;
                }
            }
            $ext = trim((string) ($data['preview_extension'] ?? '')) ?: 'jpg';
            $thumb = (string) get_resource_path(
                $id,
                false,
                'thm',
                false,
                $ext,
                true,
                1,
                false,
                $data['file_modified'] ?? ''
            );
            $fileExt = strtolower((string) ($data['file_extension'] ?? ''));
            $mediaType = in_array($fileExt, array('mp4', 'mov', 'm4v', 'avi', 'mkv', 'webm'), true) ? 'video' : 'image';
            $result[$id] = array(
                'title' => $title,
                'thumb_url' => $thumb,
                'media_type' => $mediaType,
            );
        }
        return $result;
    }

    private static function decodeBbox($raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($decoded) || count($decoded) !== 4) {
            return null;
        }
        $coords = array();
        foreach ($decoded as $value) {
            if (is_bool($value) || !is_numeric($value)) {
                return null;
            }
            $float = (float) $value;
            if (!is_finite($float)) {
                return null;
            }
            $coords[] = $float;
        }
        return $coords;
    }

    private static function audit(int $actorUserId, string $action, string $objectType, int $objectId, array $details): int
    {
        ps_query(
            'INSERT INTO hmcc_audit (actor_user_id, action, object_type, object_id, event_id, details_json, created_at)
             VALUES (?, ?, ?, ?, NULL, ?, NOW())',
            array(
                'i', $actorUserId,
                's', $action,
                's', $objectType,
                'i', $objectId,
                's', json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            )
        );
        return (int) sql_insert_id();
    }

    private static function refreshResources(array $resourceIds): void
    {
        foreach (array_unique(array_map('intval', $resourceIds)) as $ref) {
            if ($ref <= 0) {
                continue;
            }
            unset($GLOBALS['get_resource_data_cache'][$ref]);
            unset($GLOBALS['resource_access_cache'][$ref]);
        }
        clear_query_cache('schema');
    }

    private static function runInTransaction(callable $callback)
    {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        $previousFlag = $GLOBALS['sql_transaction_in_progress'] ?? null;
        $previousUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['use_error_exception'] = true;

        if ($useCoreTransactions) {
            if (!db_begin_transaction('hmcc_people')) {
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
                if (!db_end_transaction('hmcc_people')) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction('hmcc_people');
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
}
