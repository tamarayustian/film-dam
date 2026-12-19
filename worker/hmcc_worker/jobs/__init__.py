"""Job handlers and registry for the HMCC worker."""
from __future__ import annotations

from . import (
    analyze_item,
    cluster_faces,
    detect_faces_item,
    group_duplicates,
    suggest_actions,
)

# Job types owned by the Python worker (spec §8.1). All implemented handlers
# are registered here; Task 12 adds local Ollama action suggestions.
PYTHON_JOB_TYPES: tuple[str, ...] = (
    "analyze_item",
    "group_duplicates",
    "detect_faces_item",
    "cluster_faces",
    "suggest_actions",
)

JOB_HANDLERS = {
    "analyze_item": analyze_item.process,
    "group_duplicates": group_duplicates.process,
    "detect_faces_item": detect_faces_item.process,
    "cluster_faces": cluster_faces.process,
    "suggest_actions": suggest_actions.process,
}
