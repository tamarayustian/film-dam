"""Strict prompt builder and response parser for local Ollama action tagging.

Prompts ask the local vision model for strict JSON only (no prose/markdown)
using the fixed ten-label taxonomy. Responses are treated as untrusted text:
malformed JSON, unknown labels, missing/extra fields or wrong value types
raise ``ActionParseError`` so the queue retries rather than inventing tags.
No tool execution or free-form tags are supported.
"""
from __future__ import annotations

import json
import math
from typing import Any

from .action_labels import ACTION_LABELS, canonical_action_label

PROMPT_VERSIONS: tuple[str, ...] = ("v1",)
DEFAULT_PROMPT_VERSION = "v1"
MAX_EVIDENCE_CHARS = 500

__all__ = [
    "ActionParseError",
    "DEFAULT_PROMPT_VERSION",
    "MAX_EVIDENCE_CHARS",
    "PROMPT_VERSIONS",
    "build_action_prompt",
    "parse_action_response",
]


class ActionParseError(ValueError):
    """Model output is not valid JSON or violates the fixed schema/taxonomy."""


def build_action_prompt(prompt_version: str = DEFAULT_PROMPT_VERSION) -> str:
    """Build the strict JSON instruction prompt for *prompt_version*."""
    if not isinstance(prompt_version, str) or prompt_version not in PROMPT_VERSIONS:
        raise ValueError(
            f"unknown action prompt version: {prompt_version!r} "
            f"(supported: {', '.join(PROMPT_VERSIONS)})"
        )
    labels_block = "\n".join(f"- {label}" for label in ACTION_LABELS)
    return (
        "You are an action-tagging assistant for church event media.\n"
        "Look at the provided image and identify only actions that are clearly visible.\n"
        "Use ONLY the following fixed lowercase labels; never invent free-form tags:\n"
        f"{labels_block}\n"
        "Return STRICT JSON only (no markdown fences, no prose) matching this exact schema:\n"
        '{"labels":[{"label":"<one of the fixed labels>","confidence":<number 0.0-1.0>,'
        '"evidence":"<short visual evidence>"}]}\n'
        "Rules:\n"
        "- Use only exact labels from the fixed list above; unknown labels are rejected.\n"
        "- confidence must be a number between 0 and 1.\n"
        "- evidence must be a short description of visible evidence in the image.\n"
        '- Return {"labels":[]} when none of the labels apply.\n'
        "- Do not include any extra fields or text outside the JSON object.\n"
    )


def _reject_constant(value: str) -> Any:
    raise ActionParseError(f"non-finite JSON number is not allowed: {value}")


def parse_action_response(text: str) -> list[dict[str, Any]]:
    """Strictly parse a model response into label dicts.

    Accepts only a JSON object with exactly the ``labels`` key whose value is
    a list of objects with required ``label``/``confidence`` and optional
    ``evidence`` (string or null). Confidence is clamped to [0, 1].
    Duplicate labels merge deterministically by keeping the highest confidence
    (first occurrence wins ties); output order follows first occurrence.
    An empty ``labels`` list is valid and returns ``[]``.
    """
    if not isinstance(text, str) or not text.strip():
        raise ActionParseError("action response must be a non-empty JSON string")
    try:
        decoded = json.loads(text, parse_constant=_reject_constant)
    except ActionParseError:
        raise
    except (TypeError, ValueError) as exc:
        raise ActionParseError(f"action response is not valid JSON: {exc}") from exc

    if not isinstance(decoded, dict):
        raise ActionParseError("action response must be a JSON object")
    if set(decoded.keys()) != {"labels"}:
        raise ActionParseError(
            "action response must contain exactly the 'labels' field"
        )
    raw_labels = decoded.get("labels")
    if not isinstance(raw_labels, list):
        raise ActionParseError("'labels' must be a JSON list")

    merged: dict[str, dict[str, Any]] = {}
    for index, item in enumerate(raw_labels):
        if not isinstance(item, dict):
            raise ActionParseError(f"labels[{index}] must be an object")
        allowed = {"label", "confidence", "evidence"}
        extra = set(item.keys()) - allowed
        if extra:
            raise ActionParseError(
                f"labels[{index}] has unexpected field(s): {', '.join(sorted(extra))}"
            )
        if "label" not in item or "confidence" not in item:
            raise ActionParseError(
                f"labels[{index}] requires 'label' and 'confidence'"
            )
        raw_label = item.get("label")
        if not isinstance(raw_label, str):
            raise ActionParseError(f"labels[{index}].label must be a string")
        try:
            label = canonical_action_label(raw_label, strict=True)
        except ValueError as exc:
            raise ActionParseError(
                f"labels[{index}].label is not in the fixed taxonomy: {raw_label!r}"
            ) from exc
        assert label is not None

        confidence = item.get("confidence")
        if isinstance(confidence, bool) or not isinstance(confidence, (int, float)):
            raise ActionParseError(
                f"labels[{index}].confidence must be a number"
            )
        confidence_f = float(confidence)
        if not math.isfinite(confidence_f):
            raise ActionParseError(
                f"labels[{index}].confidence must be finite"
            )
        confidence_f = min(1.0, max(0.0, confidence_f))

        evidence_raw = item.get("evidence")
        if evidence_raw is None:
            evidence = None
        elif not isinstance(evidence_raw, str):
            raise ActionParseError(
                f"labels[{index}].evidence must be a string or null"
            )
        else:
            evidence = evidence_raw.strip() or None
            if evidence is not None and len(evidence) > MAX_EVIDENCE_CHARS:
                evidence = evidence[:MAX_EVIDENCE_CHARS].rstrip()

        current = merged.get(label)
        if current is None:
            merged[label] = {
                "label": label,
                "confidence": confidence_f,
                "evidence": evidence,
            }
        elif confidence_f > current["confidence"]:
            current["confidence"] = confidence_f
            current["evidence"] = evidence
    return list(merged.values())
