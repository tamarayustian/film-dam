"""Job handlers and registry for the HMCC worker."""
from __future__ import annotations

from . import analyze_item, group_duplicates

# Job types owned by the Python worker (spec §8.1). Only implemented handlers
# are registered; later tasks add faces and actions.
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
}
