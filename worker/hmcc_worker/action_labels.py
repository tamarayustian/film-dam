"""Fixed action taxonomy for local Ollama action suggestions (spec §5.5/§6.8).

Exactly ten labels are accepted in release 1. Labels are case-normalised and
unknown labels are rejected; no free-form tags ever become taxonomy rows.
"""
from __future__ import annotations

ACTION_LABELS: tuple[str, ...] = (
    "smiling",
    "praying",
    "laughing",
    "communion",
    "running",
    "preaching",
    "baptism",
    "worship",
    "talking",
    "chatting",
)

ACTION_LABEL_SET: frozenset[str] = frozenset(ACTION_LABELS)


def canonical_action_label(label: object, *, strict: bool = True) -> str | None:
    """Return the canonical lowercase label, or raise/None when unknown."""
    if not isinstance(label, str):
        if strict:
            raise ValueError(f"action label must be a string, got {type(label).__name__}")
        return None
    normalized = label.strip().lower()
    if normalized not in ACTION_LABEL_SET:
        if strict:
            raise ValueError(f"unknown action label: {label!r}")
        return None
    return normalized


def is_action_label(label: object) -> bool:
    """True when *label* is one of the fixed ten labels (case-normalised)."""
    return canonical_action_label(label, strict=False) is not None
