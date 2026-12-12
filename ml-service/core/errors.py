"""Canonical ML Core error contract and response sanitization."""

from __future__ import annotations

import re
from typing import Any

from fastapi import HTTPException

CANONICAL_ERROR_CODES: frozenset[str] = frozenset({
    "DATASET_NOT_FOUND",
    "DATASET_VERSION_MISMATCH",
    "DATASET_CHECKSUM_MISMATCH",
    "DATASET_NOT_VALIDATED",
    "DATASET_NOT_TRAINING_READY",
    "FEATURE_SCHEMA_MISMATCH",
    "TARGET_SECTOR_MISMATCH",
    "TARGET_NOT_SUPPORTED",
    "LEGACY_TARGET_DEPRECATED",
    "INSUFFICIENT_DATA",
    "INVALID_LABEL",
    "DATA_LEAKAGE_DETECTED",
    "PII_DETECTED",
    "TRAINING_FAILED",
    "EVALUATION_FAILED",
    "ARTIFACT_INVALID",
    "ARTIFACT_CHECKSUM_MISMATCH",
    "MODEL_NOT_AVAILABLE",
    "MODEL_NOT_ACTIVE",
    "MODEL_GOVERNANCE_BLOCKED",
    "INFERENCE_FAILED",
    "AUTHENTICATION_FAILED",
    "INTERNAL_ERROR",
    "UPSTREAM_TIMEOUT",
    "UPSTREAM_UNAVAILABLE",
})

_PATH_PATTERN = re.compile(r"(?:/(?:home|var|tmp|srv|opt|etc|usr|root|app)[^\s\"',;)]*)")
_SECRET_PATTERN = re.compile(r"(?i)(api[_-]?key|secret|token|password)\s*[:=]\s*[^\s\"',;)]+")


def sanitize_error_message(message: str, fallback: str = "Terjadi kesalahan pada proses ML.") -> str:
    """Strip filesystem paths, secrets, and multiline stack traces from user-facing messages."""
    if not isinstance(message, str) or not message.strip():
        return fallback
    first_line = message.strip().splitlines()[0]
    cleaned = _PATH_PATTERN.sub("[redacted-path]", first_line)
    cleaned = _SECRET_PATTERN.sub(r"\1=[redacted]", cleaned)
    return cleaned[:400]


def ml_http_error(
    status_code: int,
    code: str,
    message: str,
    *,
    canonical_code: str | None = None,
    errors: list[str] | None = None,
    extra: dict[str, Any] | None = None,
) -> HTTPException:
    """Build a consistent, sanitized FastAPI HTTPException payload."""
    detail: dict[str, Any] = {
        "status": "error",
        "code": code,
        "canonical_code": canonical_code or code,
        "message": sanitize_error_message(message),
        "data": None,
    }
    if errors is not None:
        detail["errors"] = [sanitize_error_message(item) for item in errors]
    if extra:
        detail.update(extra)
    return HTTPException(status_code=status_code, detail=detail)
