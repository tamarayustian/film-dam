"""Pure face-embedding math, quality gates and conservative clustering.

Embeddings are 512-dimensional float32 vectors stored as 2048-byte little-endian
blobs (unit-normalised when encoded). This module has no I/O or database code.

Clustering policy
-----------------
* Quality gate: ``det_score >= min_det_score`` and bbox width/height must both
  be at least ``min_bbox_px`` pixels (bbox format ``[x1, y1, x2, y2]``); an
  invalid/missing/zero embedding is also rejected.
* Observations already assigned to ``confirmed`` or ``ignored`` clusters are
  protected: they are never re-clustered or modified. Confirmed clusters are
  used only to derive person centroids for advisory ``suggested_person_id``.
* Candidate clusters use deterministic **complete-linkage** agglomerative
  clustering with cosine distance ``1 - threshold``: every pair inside a
  cluster must have cosine similarity >= ``threshold``. This prevents the
  single-linkage chaining that mixes distinct identities (A-B and B-C similar
  but A-C dissimilar never merge into one cluster).
* Only candidate clusters with at least 2 faces are returned; singletons and
  noise are hidden from the People suggestions. Output order and keys are
  deterministic and independent of input order (observations sorted by id).
"""
from __future__ import annotations

import hashlib
import json
import math
from typing import Any, Iterable, Mapping, Sequence

import numpy as np

EMBEDDING_DIM = 512
EMBEDDING_BYTES = EMBEDDING_DIM * 4


def _as_float_array(values: Any, *, label: str = "embedding") -> np.ndarray:
    if isinstance(values, (bytes, bytearray, memoryview, str)) or values is None:
        raise ValueError(f"{label} must be a numeric sequence")
    try:
        arr = np.asarray(values, dtype=np.float64)
    except (TypeError, ValueError) as exc:
        raise ValueError(f"{label} is not numeric") from exc
    if arr.ndim != 1 or arr.size == 0:
        raise ValueError(f"{label} must be a non-empty 1-D vector")
    if not np.all(np.isfinite(arr)):
        raise ValueError(f"{label} contains non-finite values")
    norm = float(np.linalg.norm(arr))
    if not math.isfinite(norm) or norm <= 0.0:
        raise ValueError(f"{label} has zero or invalid norm")
    return (arr / norm).astype(np.float32)


def normalize_embedding(values: Any) -> np.ndarray:
    """Return a unit-normalised float32 embedding (raises ValueError if invalid)."""
    return _as_float_array(values, label="embedding")


def embedding_blob(values: Any, *, dim: int | None = EMBEDDING_DIM) -> bytes:
    """Encode a normalised float32 embedding as little-endian bytes (2048 B for 512-d)."""
    arr = normalize_embedding(values)
    if dim is not None and arr.size != int(dim):
        raise ValueError(f"embedding must have {int(dim)} dimensions, got {arr.size}")
    return arr.astype("<f4").tobytes()


def decode_embedding(blob: Any, *, dim: int | None = EMBEDDING_DIM) -> np.ndarray:
    """Decode a stored float32 embedding blob into a normalised float32 vector."""
    if isinstance(blob, memoryview):
        blob = blob.tobytes()
    elif isinstance(blob, bytearray):
        blob = bytes(blob)
    elif isinstance(blob, str):
        blob = blob.encode("latin1")
    if not isinstance(blob, (bytes, bytearray)):
        raise ValueError("embedding blob must be bytes")
    if not blob:
        raise ValueError("embedding blob is empty")
    if dim is not None and len(blob) != int(dim) * 4:
        raise ValueError(
            f"embedding blob must be {int(dim) * 4} bytes, got {len(blob)}"
        )
    if len(blob) % 4 != 0:
        raise ValueError("embedding blob length is not a multiple of 4 bytes")
    arr = np.frombuffer(blob, dtype="<f4")
    if arr.size == 0 or not np.all(np.isfinite(arr)):
        raise ValueError("embedding blob contains invalid values")
    return normalize_embedding(arr)


def cosine_similarity(a: Any, b: Any) -> float:
    """Cosine similarity clamped to [-1, 1]; invalid/zero/mismatched -> 0.0."""
    try:
        va = np.asarray(a, dtype=np.float64).reshape(-1)
        vb = np.asarray(b, dtype=np.float64).reshape(-1)
    except (TypeError, ValueError):
        return 0.0
    if va.size == 0 or vb.size == 0 or va.size != vb.size:
        return 0.0
    if not (np.all(np.isfinite(va)) and np.all(np.isfinite(vb))):
        return 0.0
    na = float(np.linalg.norm(va))
    nb = float(np.linalg.norm(vb))
    if na <= 0.0 or nb <= 0.0 or not math.isfinite(na) or not math.isfinite(nb):
        return 0.0
    value = float(np.dot(va, vb) / (na * nb))
    if not math.isfinite(value):
        return 0.0
    return float(max(-1.0, min(1.0, value)))


def _parse_bbox(value: Any) -> tuple[float, float, float, float] | None:
    if isinstance(value, str):
        try:
            value = json.loads(value)
        except (TypeError, ValueError):
            return None
    if isinstance(value, Mapping):
        keys = ("x1", "y1", "x2", "y2")
        if all(k in value for k in keys):
            value = [value[k] for k in keys]
        else:
            return None
    if isinstance(value, np.ndarray):
        value = value.tolist()
    if not isinstance(value, (list, tuple)) or len(value) != 4:
        return None
    coords: list[float] = []
    for raw in value:
        if isinstance(raw, bool):
            return None
        try:
            coord = float(raw)
        except (TypeError, ValueError):
            return None
        if not math.isfinite(coord):
            return None
        coords.append(coord)
    return (coords[0], coords[1], coords[2], coords[3])


def bbox_dimensions(bbox: Any) -> tuple[float, float] | None:
    """Return (width, height) for a valid ``[x1,y1,x2,y2]`` bbox, else None."""
    parsed = _parse_bbox(bbox)
    if parsed is None:
        return None
    x1, y1, x2, y2 = parsed
    width = x2 - x1
    height = y2 - y1
    if width <= 0.0 or height <= 0.0:
        return None
    return (width, height)


def _obs_bbox(obs: Mapping[str, Any]) -> Any:
    if obs.get("bbox") is not None:
        return obs.get("bbox")
    return obs.get("bbox_json")


def _obs_score(obs: Mapping[str, Any]) -> float | None:
    raw = obs.get("det_score")
    if raw is None or isinstance(raw, bool):
        return None
    try:
        value = float(raw)
    except (TypeError, ValueError):
        return None
    if not math.isfinite(value):
        return None
    return value


def _obs_embedding(obs: Mapping[str, Any]) -> np.ndarray | None:
    if obs.get("embedding") is not None:
        raw = obs.get("embedding")
        if isinstance(raw, (bytes, bytearray, memoryview)):
            try:
                return decode_embedding(raw)
            except ValueError:
                return None
        try:
            return normalize_embedding(raw)
        except ValueError:
            return None
    if obs.get("embedding_blob") is not None:
        try:
            return decode_embedding(obs.get("embedding_blob"))
        except ValueError:
            return None
    return None


def passes_quality(
    observation: Mapping[str, Any],
    *,
    min_det_score: float = 0.65,
    min_bbox_px: int = 48,
) -> bool:
    """Quality gate for a single face observation."""
    score = _obs_score(observation)
    if score is None or score < float(min_det_score):
        return False
    dims = bbox_dimensions(_obs_bbox(observation))
    if dims is None:
        return False
    width, height = dims
    if width < float(min_bbox_px) or height < float(min_bbox_px):
        return False
    return _obs_embedding(observation) is not None


def _observation_id(obs: Mapping[str, Any]) -> int | None:
    raw = obs.get("id")
    if raw is None:
        raw = obs.get("observation_id")
    if raw is None or isinstance(raw, bool):
        return None
    try:
        return int(raw)
    except (TypeError, ValueError):
        return None


def _cluster_member_ids(cluster: Mapping[str, Any]) -> list[int]:
    raw = cluster.get("members")
    if raw is None:
        raw = cluster.get("observation_ids") or []
    ids: set[int] = set()
    for entry in raw or []:
        if isinstance(entry, Mapping):
            value = entry.get("observation_id", entry.get("id"))
        else:
            value = entry
        if value is None or isinstance(value, bool):
            continue
        try:
            ids.add(int(value))
        except (TypeError, ValueError):
            continue
    return sorted(ids)


def _normalize_mean(vectors: Sequence[np.ndarray]) -> np.ndarray | None:
    if not vectors:
        return None
    mean = np.mean(np.stack([np.asarray(v, dtype=np.float64) for v in vectors]), axis=0)
    norm = float(np.linalg.norm(mean))
    if not math.isfinite(norm) or norm <= 0.0:
        return None
    return (mean / norm).astype(np.float64)


def _cluster_key(observation_ids: Sequence[int]) -> str:
    joined = ",".join(str(int(x)) for x in sorted(observation_ids))
    digest = hashlib.sha256(joined.encode("utf-8")).hexdigest()[:16]
    return f"face-{digest}"


def cluster_embeddings(
    observations: list[dict] | Iterable[dict],
    *,
    threshold: float = 0.62,
    min_det_score: float = 0.65,
    min_bbox_px: int = 48,
    existing_clusters: list[dict] | None = None,
) -> dict[str, Any]:
    """Quality-gated, deterministic complete-linkage candidate clustering.

    ``observations`` are dicts with ``id`` (required), optional ``resource_id``,
    an embedding under ``embedding`` or ``embedding_blob``, ``det_score`` and a
    bbox under ``bbox`` or ``bbox_json``. ``existing_clusters`` entries carry
    ``status``, optional ``person_id`` and ``members``/``observation_ids``;
    confirmed/ignored members are protected and confirmed clusters provide
    person centroids for advisory ``suggested_person_id`` only.
    """
    threshold = float(threshold)
    if not math.isfinite(threshold) or threshold < 0.0 or threshold > 1.0:
        raise ValueError("threshold must be within [0, 1]")
    min_det_score = float(min_det_score)
    min_bbox_px = float(min_bbox_px)
    existing_clusters = list(existing_clusters or [])

    protected_confirmed: set[int] = set()
    protected_ignored: set[int] = set()
    confirmed_person_members: dict[int, set[int]] = {}
    for cluster in existing_clusters:
        if not isinstance(cluster, Mapping):
            continue
        status = str(cluster.get("status") or "candidate")
        member_ids = set(_cluster_member_ids(cluster))
        if status == "confirmed":
            protected_confirmed.update(member_ids)
            raw_pid = cluster.get("person_id")
            if raw_pid is not None and not isinstance(raw_pid, bool):
                try:
                    pid = int(raw_pid)
                except (TypeError, ValueError):
                    pid = None
                if pid is not None:
                    confirmed_person_members.setdefault(pid, set()).update(member_ids)
        elif status == "ignored":
            protected_ignored.update(member_ids)

    # Canonical observation map sorted by id; duplicate ids keep the first in
    # canonical order so output is deterministic regardless of input order.
    by_id: dict[int, Mapping[str, Any]] = {}
    for obs in sorted(
        (o for o in (observations or []) if isinstance(o, Mapping)),
        key=lambda o: (_observation_id(o) is None, _observation_id(o) or 0),
    ):
        oid = _observation_id(obs)
        if oid is None or oid in by_id:
            continue
        by_id[oid] = obs

    valid_vectors: dict[int, np.ndarray] = {}
    for oid, obs in by_id.items():
        vec = _obs_embedding(obs)
        if vec is not None:
            valid_vectors[oid] = vec.astype(np.float64)

    skipped_quality = 0
    skipped_confirmed = 0
    skipped_ignored = 0
    eligible: list[dict[str, Any]] = []
    expected_dim: int | None = None

    for oid in sorted(by_id):
        obs = by_id[oid]
        if oid in protected_confirmed:
            skipped_confirmed += 1
            continue
        if oid in protected_ignored:
            skipped_ignored += 1
            continue
        if not passes_quality(
            obs, min_det_score=min_det_score, min_bbox_px=min_bbox_px
        ):
            skipped_quality += 1
            continue
        vec = valid_vectors.get(oid)
        if vec is None:
            skipped_quality += 1
            continue
        if expected_dim is None:
            expected_dim = int(vec.size)
        elif int(vec.size) != expected_dim:
            skipped_quality += 1
            continue
        raw_resource = obs.get("resource_id")
        try:
            resource_id = int(raw_resource) if raw_resource is not None else None
        except (TypeError, ValueError):
            resource_id = None
        eligible.append(
            {
                "id": oid,
                "resource_id": resource_id,
                "vector": vec,
            }
        )

    clusters: list[dict[str, Any]] = []
    confirmed_centroids: dict[int, np.ndarray] = {}
    for pid in sorted(confirmed_person_members):
        vectors = [
            valid_vectors[mid]
            for mid in sorted(confirmed_person_members[pid])
            if mid in valid_vectors
            and (expected_dim is None or valid_vectors[mid].size == expected_dim)
        ]
        centroid = _normalize_mean(vectors)
        if centroid is not None:
            confirmed_centroids[pid] = centroid

    if len(eligible) >= 2:
        ids = [item["id"] for item in eligible]
        matrix = np.stack([item["vector"] for item in eligible]).astype(np.float64)
        # Guard against any norm drift from float32 storage.
        norms = np.linalg.norm(matrix, axis=1, keepdims=True)
        matrix = matrix / np.maximum(norms, 1e-12)
        similarity = np.clip(matrix @ matrix.T, -1.0, 1.0)
        distance = np.clip(1.0 - similarity, 0.0, 2.0)
        np.fill_diagonal(distance, 0.0)

        from sklearn.cluster import AgglomerativeClustering

        model = AgglomerativeClustering(
            n_clusters=None,
            metric="precomputed",
            linkage="complete",
            distance_threshold=(1.0 - threshold) + 1e-12,
        )
        labels = model.fit_predict(distance)
        grouped: dict[int, list[int]] = {}
        for index, label in enumerate(labels):
            grouped.setdefault(int(label), []).append(index)

        groups: list[list[int]] = []
        for indices in grouped.values():
            if len(indices) < 2:
                continue
            member_ids = sorted(ids[i] for i in indices)
            groups.append([ids.index(mid) for mid in member_ids])
        groups.sort(key=lambda g: tuple(ids[i] for i in g))

        for indices in groups:
            member_ids = sorted(ids[i] for i in indices)
            member_count = len(member_ids)
            scores: dict[int, float] = {}
            reference_id: int | None = None
            reference_mean = -math.inf
            for i in indices:
                best = -1.0
                mean_sum = 0.0
                count = 0
                for j in indices:
                    if i == j:
                        continue
                    value = float(similarity[i, j])
                    if value > best:
                        best = value
                    mean_sum += value
                    count += 1
                score = round(float(max(-1.0, min(1.0, best))), 4)
                scores[ids[i]] = score
                mean_value = mean_sum / count if count else -1.0
                if (
                    reference_id is None
                    or mean_value > reference_mean + 1e-12
                    or (
                        abs(mean_value - reference_mean) <= 1e-12
                        and ids[i] < reference_id
                    )
                ):
                    reference_id = ids[i]
                    reference_mean = mean_value

            suggested_person_id: int | None = None
            if confirmed_centroids:
                candidate_vectors = [matrix[i] for i in indices]
                candidate_centroid = _normalize_mean(candidate_vectors)
                best_person: int | None = None
                best_score = -math.inf
                for pid in sorted(confirmed_centroids):
                    person_centroid = confirmed_centroids[pid]
                    score = -1.0
                    if candidate_centroid is not None:
                        score = max(
                            score,
                            float(np.dot(candidate_centroid, person_centroid)),
                        )
                    for vec in candidate_vectors:
                        score = max(score, float(np.dot(vec, person_centroid)))
                    if score > best_score + 1e-12:
                        best_score = score
                        best_person = pid
                if best_person is not None and best_score >= threshold - 1e-9:
                    suggested_person_id = int(best_person)

            resource_by_id = {item["id"]: item["resource_id"] for item in eligible}
            members = [
                {
                    "observation_id": oid,
                    "resource_id": resource_by_id.get(oid),
                    "similarity_score": scores[oid],
                    "is_reference": oid == reference_id,
                }
                for oid in member_ids
            ]
            clusters.append(
                {
                    "key": _cluster_key(member_ids),
                    "observation_ids": member_ids,
                    "members": members,
                    "suggested_person_id": suggested_person_id,
                }
            )

    clusters.sort(key=lambda c: tuple(c["observation_ids"]))
    return {
        "clusters": clusters,
        "candidates": len(clusters),
        "suggested": sum(
            1 for c in clusters if c.get("suggested_person_id") is not None
        ),
        "eligible": len(eligible),
        "observations": len(by_id),
        "skipped_quality": skipped_quality,
        "skipped_confirmed": skipped_confirmed,
        "skipped_ignored": skipped_ignored,
    }
