# ResourceSpace AI Faces plugin — test findings

**Date:** 2026-12-17
**Scope:** ResourceSpace 10.6 local demo (`resourcespace-demo/`), official `faces` plugin and `rs-faces:10.6` sidecar.
**Data tested:** 334 active resources (330 JPG, 4 MP4); 1,908 detected faces across 295 resources.
**Demo status after tests:** restored to the pre-test state (1,908 detected faces, 0 named faces, field 29 empty, `!face1` returns 20 resources).

## Short version

The official plugin provides **face detection, 512-dimension embeddings, similarity search (`!face<ref>`), manual naming of a detected face, and name propagation (`faces_tag.php`)**.

It does **not** provide **automatic face grouping, a People browse view, merge/split tools, or a review/confidence queue**. Nothing is named until a person manually names at least one face in field 29 (`Named person(s)`).

Seeding one face and re-running propagation with the demo defaults can produce useful matches on the first pass, but repeated passes chain through auto-named faces and cause wrong tags.

## What the plugin code does

- `faces_detect()` sends the resource preview to `/extract_faces`, stores each face above `$faces_confidence_threshold` (0.7) in `resource_face`, and marks `faces_processed = 1`, after which detection for that resource is skipped.
- `api_faces_set_node($resource, $face, $node)` is the manual naming path. It checks edit access, adds the field-29 node to the resource, and stores the node on the `resource_face` row.
- `faces_tag($resource)` only looks at faces with `node IS NULL` or `node = 0`. For each such face it calls `/find_similar_faces` with `$faces_tag_threshold` (default 0.5) and `k = 200`, counts the node values returned among matching faces, picks the most common node, adds that node to the resource, and sets `resource_face.node` to it.
- `scripts/faces_tag.php` runs `faces_tag()` on all resources that still have untagged faces. HookFacesAllCron only runs `faces_detect_missing()`; propagation is not scheduled by the plugin.
- The faces sidecar has only `POST /extract_faces` and `POST /find_similar_faces`. It caches vectors and `node` values in memory and reloads only when the cache is missing, unused for more than one hour, or `MAX(ref)` increases. A newly named face is not visible to similarity lookups until a cache reload.

## Name propagation tests

A single seed face was named using a temporary field-29 node, then `scripts/faces_tag.php` was run. The faces sidecar was restarted between passes to force its cache to reload. The demo database was restored between the two seeds and after testing.

| Seed | First pass after restart | After 3 passes with cache reloads |
| --- | --- | --- |
| Woman in white top (face 692) | 28 resources tagged; all 28 visually matched the seed | 45 resources tagged; 43 looked like the same woman, 2 were visibly different women (~96% correct) |
| Side-profile man (face 694) | 25 resources tagged; all 25 visually matched the seed | 46 resources tagged; 34 matched the seeded man, 12 were visibly other people (~74% correct) |

For the second seed, the 12 wrong matches came from three unrelated identities, including a young man from a different event. The wrong matches entered through blurry/low-resolution faces in group photos and then acted as new seeds on later passes.

### Observed problems

1. **Stale cache after naming:** the first `faces_tag.php` run after naming the seed tagged only the seed (1 face / 1 resource). Propagation silently did nothing until the sidecar was restarted or its cache expired.
2. **Transitive drift:** propagation is not limited to faces directly similar to the original seed. Once auto-tagged faces are reloaded into the cache, they become seeds themselves and pull in further identities.
3. **No confidence or review state:** the plugin does not store an identity-match score or present candidate matches for approval. It writes the chosen name directly.
4. **No merge/split workflow:** there is no UI for grouping people or correcting many faces at once.
5. **Small/unclear faces:** low-resolution faces in wide group photos were a recurring source of false matches.

## Offline clustering check

The stored embeddings were also clustered offline to see whether automatic People groups would be viable without new tooling.

- Top-1 nearest-neighbour cosine similarity percentiles (1/5/10/25/50/75/90/95/99): 0.267 / 0.357 / 0.413 / 0.569 / 0.707 / 0.823 / 0.890 / 0.914 / 0.944.
- DBSCAN (`min_samples=2`, cosine distance): at `eps=0.3` (cosine >= 0.70) → 286 clusters, 995 faces in clusters, 913 noise; at `eps=0.4` (cosine >= 0.60) → 277 clusters, 1,343 faces in clusters, 565 noise; at `eps=0.5` (cosine >= 0.50) → 261 clusters, 1,572 faces in clusters, 336 noise; at `eps=0.6` (cosine >= 0.40) → 218 clusters with a 151-face chain.
- Visual inspection of contact sheets showed that even the top clusters contain mixed identities at lower thresholds. For example, the 43-face cluster at cosine >= 0.60 contained 29 faces of the seeded man and 14 faces from three other identities. The 52-face component at cosine >= 0.50 for the woman contained 48 matching faces and 4 different faces.

Clustering is therefore plausible as a **candidate-group generator**, but not as an untouched automatic naming system. It needs threshold/identity-size tuning plus a human confirm/merge/split step.

## Workflow implications

- **Manual seeding + propagation with review:** works today with no new code, but is not zero-touch and needs care to avoid repeated chaining.
- **Companion grouping helper:** read existing embeddings, build candidate people groups, let a human confirm/merge/split and name them, then write approved names back. This would be new code and needs testing, but avoids relying on transitive automatic propagation.
- **Production licensing:** the sidecar uses InsightFace `buffalo_l`, which is non-commercial licensed. ResourceSpace's commercial support/hosting contract covers use with ResourceSpace according to Montala's documentation, or a commercial InsightFace license is needed separately. This remains unresolved for production and should be reviewed before launch.

## Reproducing the checks

Contact sheets and analysis scripts from the test were kept outside the repo in `/private/var/folders/8f/tcnmxxds0713ffvjdw7s1m1c0000gp/T/opencode/rs-face-tests/` (temporary local files, not project assets).
