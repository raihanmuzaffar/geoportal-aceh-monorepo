"""Reusable, deterministic preprocessing pipeline for training and inference."""

from __future__ import annotations

from dataclasses import dataclass, field
import re
from typing import Any

from fastapi import HTTPException
import numpy as np
import pandas as pd
from sklearn.compose import ColumnTransformer
from sklearn.preprocessing import OneHotEncoder, StandardScaler

from core.errors import ml_http_error
from security import assert_no_pii_dataframe

_MISSING_TEXT_TOKENS = {
    "",
    "nan",
    "none",
    "null",
    "na",
    "n/a",
    "inf",
    "-inf",
    "+inf",
    "infinity",
    "-infinity",
}
_EMAIL_PATTERN = re.compile(r"[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}")
_PHONE_PATTERN = re.compile(r"(?<!\d)(?:\+62|62|0)8\d{8,12}(?!\d)")


@dataclass
class PreprocessingResult:
    dataframe: pd.DataFrame
    selected_features: list[str]
    numeric_features: list[str]
    categorical_features: list[str]
    excluded_incomplete_features: list[dict[str, Any]]
    report: dict[str, Any] = field(default_factory=dict)


def coerce_strict_numeric_series(series: pd.Series) -> pd.Series:
    """Convert numeric series strictly: reject booleans, missing tokens, and non-finite numbers as NaN."""
    def _clean(val: object) -> object:
        if val is None or isinstance(val, bool):
            return np.nan
        if isinstance(val, str):
            trimmed = val.strip()
            if trimmed.lower() in _MISSING_TEXT_TOKENS:
                return np.nan
            return trimmed
        return val

    cleaned = series.map(_clean)
    numeric = pd.to_numeric(cleaned, errors="coerce")
    return numeric.where(np.isfinite(numeric), np.nan)


def clean_categorical_series(series: pd.Series) -> pd.Series:
    """Normalize text categories while keeping missing values explicitly detectable as empty string."""
    def _clean_cat(val: object) -> str:
        if val is None or (isinstance(val, float) and np.isnan(val)):
            return ""
        text = str(val).strip()
        if text.lower() in _MISSING_TEXT_TOKENS:
            return ""
        return text

    return series.map(_clean_cat)


def validate_input_rows(rows: list[Any], *, context: str = "dataset") -> pd.DataFrame:
    """Stage 1: Validate raw row input structure before constructing a DataFrame."""
    if not isinstance(rows, list) or len(rows) == 0:
        raise ml_http_error(
            422,
            "INSUFFICIENT_DATA",
            f"Input {context} tidak boleh kosong.",
        )

    for idx, row in enumerate(rows):
        if not isinstance(row, dict) or not row:
            raise ml_http_error(
                422,
                "FEATURE_SCHEMA_MISMATCH",
                f"Baris ke-{idx + 1} pada {context} harus berupa objek kolom fitur yang tidak kosong.",
            )
        for col, val in row.items():
            if isinstance(val, (dict, list, tuple, set)):
                raise ml_http_error(
                    422,
                    "FEATURE_SCHEMA_MISMATCH",
                    f"Kolom '{col}' pada baris ke-{idx + 1} harus berupa nilai skalar.",
                )

    return pd.DataFrame(rows)


def validate_dataset_schema(
    df: pd.DataFrame,
    required_columns: list[str] | set[str],
    *,
    code: str = "FEATURE_SCHEMA_MISMATCH",
) -> None:
    """Stage 2: Validate required columns are present on the dataset."""
    missing = sorted(set(required_columns).difference(df.columns))
    if missing:
        raise ml_http_error(
            422,
            code,
            f"Kolom wajib tidak ditemukan pada dataset: {', '.join(missing)}.",
            canonical_code="FEATURE_SCHEMA_MISMATCH",
            extra={"missing_columns": missing},
        )


def detect_pii_in_dataframe(df: pd.DataFrame, *, strict_contact_scan: bool = True) -> dict[str, Any]:
    """Stage 4: Detect direct personal/patient identifiers in column names and cell values."""
    try:
        assert_no_pii_dataframe(df)
    except HTTPException as exc:
        detail = exc.detail if isinstance(exc.detail, dict) else {"message": str(exc.detail)}
        raise ml_http_error(
            422,
            str(detail.get("code") or "PII_NOT_ALLOWED"),
            str(detail.get("message") or "Data PII terdeteksi dan ditolak."),
            canonical_code="PII_DETECTED",
        ) from exc

    if strict_contact_scan:
        for column in df.columns:
            col_name = str(column)
            series = df[column]
            if not (pd.api.types.is_object_dtype(series) or pd.api.types.is_string_dtype(series)):
                continue
            for val in series.dropna().tolist():
                if not isinstance(val, str):
                    continue
                trimmed = val.strip()
                if _EMAIL_PATTERN.search(trimmed) or _PHONE_PATTERN.search(trimmed):
                    raise ml_http_error(
                        422,
                        "PII_NOT_ALLOWED",
                        f"Nilai menyerupai kontak personal (email/telepon) terdeteksi pada kolom '{col_name}'.",
                        canonical_code="PII_DETECTED",
                    )

    return {
        "passed": True,
        "pii_detected": False,
        "columns_checked": len(df.columns),
    }


def detect_data_leakage(
    df: pd.DataFrame,
    selected_features: list[str],
    *,
    target_column: str | None = None,
    blocked_columns: set[str] | None = None,
    explicit_features: list[str] | None = None,
) -> dict[str, Any]:
    """Stage 5: Detect explicit target leakage, derived/post-event columns, and exact target-copy features."""
    blocked = set(blocked_columns or set())
    if target_column:
        blocked.add(target_column)

    if explicit_features is not None:
        explicit_leaked = [col for col in explicit_features if col in blocked]
        if explicit_leaked:
            raise ml_http_error(
                422,
                "DATA_LEAKAGE_DETECTED",
                f"Fitur berikut dilarang karena mengandung data leakage terhadap target: {', '.join(explicit_leaked)}.",
                extra={"leaked_columns": explicit_leaked},
            )

    selected_leaked = [col for col in selected_features if col in blocked]
    if selected_leaked:
        raise ml_http_error(
            422,
            "DATA_LEAKAGE_DETECTED",
            f"Fitur terpilih mengandung kolom leakage terlarang: {', '.join(selected_leaked)}.",
            extra={"leaked_columns": selected_leaked},
        )

    exact_copy_columns: list[str] = []
    if target_column and target_column in df.columns and len(df) >= 8:
        target_num = coerce_strict_numeric_series(df[target_column])
        target_is_num = not target_num.isnull().any() and float(target_num.std()) > 0.0
        target_cat = clean_categorical_series(df[target_column])
        for col in selected_features:
            if col not in df.columns:
                continue
            if target_is_num:
                feat_num = coerce_strict_numeric_series(df[col])
                if not feat_num.isnull().any() and np.allclose(
                    feat_num.to_numpy(dtype=float),
                    target_num.to_numpy(dtype=float),
                    rtol=1e-9,
                    atol=1e-9,
                ):
                    exact_copy_columns.append(col)
            else:
                feat_cat = clean_categorical_series(df[col])
                if (feat_cat == target_cat).all() and target_cat.nunique() >= 2:
                    exact_copy_columns.append(col)

    if exact_copy_columns:
        raise ml_http_error(
            422,
            "DATA_LEAKAGE_DETECTED",
            f"Fitur identik dengan kolom target terdeteksi sebagai data leakage: {', '.join(exact_copy_columns)}.",
            extra={"leaked_columns": exact_copy_columns},
        )

    present_blocked_in_dataset = sorted(col for col in blocked if col in df.columns and col != target_column)
    return {
        "passed": True,
        "leakage_detected": False,
        "blocked_columns_excluded": present_blocked_in_dataset,
    }


def analyze_missing_values(
    df: pd.DataFrame,
    numeric_columns: list[str],
    categorical_columns: list[str],
) -> dict[str, Any]:
    """Stage 6: Inspect missing and non-finite values without silent imputation or silent row dropping."""
    per_column: dict[str, dict[str, Any]] = {}
    total_rows = int(len(df))
    rows_with_missing = np.zeros(total_rows, dtype=bool)

    for col in numeric_columns:
        if col not in df.columns:
            continue
        parsed = coerce_strict_numeric_series(df[col])
        miss_mask = parsed.isnull().to_numpy()
        miss_count = int(miss_mask.sum())
        rows_with_missing |= miss_mask
        per_column[col] = {
            "dtype": "numeric",
            "missing_count": miss_count,
            "missing_rate": round(miss_count / max(total_rows, 1), 4),
        }

    for col in categorical_columns:
        if col not in df.columns:
            continue
        cleaned = clean_categorical_series(df[col])
        miss_mask = (cleaned == "").to_numpy()
        miss_count = int(miss_mask.sum())
        rows_with_missing |= miss_mask
        per_column[col] = {
            "dtype": "categorical",
            "missing_count": miss_count,
            "missing_rate": round(miss_count / max(total_rows, 1), 4),
        }

    return {
        "policy": "strict_reject_missing_no_imputation",
        "rows_total": total_rows,
        "rows_with_any_missing": int(rows_with_missing.sum()),
        "columns": per_column,
    }


def build_tabular_preprocessor(
    numeric_features: list[str],
    categorical_features: list[str],
    *,
    scale_numeric: bool = False,
) -> ColumnTransformer:
    """Stages 8-9: Build deterministic sklearn ColumnTransformer preserving feature ordering."""
    transformers: list[tuple[str, Any, list[str]]] = []
    if numeric_features:
        transformers.append(
            ("num", StandardScaler() if scale_numeric else "passthrough", list(numeric_features))
        )
    if categorical_features:
        transformers.append(
            (
                "cat",
                OneHotEncoder(handle_unknown="ignore", sparse_output=False),
                list(categorical_features),
            )
        )
    if not transformers:
        raise ml_http_error(
            422,
            "INSUFFICIENT_DATA",
            "Tidak ada fitur valid untuk membangun preprocessing pipeline.",
        )
    return ColumnTransformer(transformers=transformers, remainder="drop")


def prepare_training_frame(
    rows: list[dict[str, Any]],
    *,
    numeric_candidates: list[str],
    categorical_candidates: list[str],
    explicit_features: list[str] | None = None,
    target_column: str | None = None,
    blocked_features: set[str] | None = None,
    required_columns: list[str] | None = None,
    min_features: int = 1,
    context: str = "training",
) -> PreprocessingResult:
    """Run full preprocessing stages 1-11 for training without silent row drops or zero imputation."""
    df = validate_input_rows(rows, context=context)
    rows_received = int(len(df))

    if required_columns:
        validate_dataset_schema(df, required_columns)

    pii_report = detect_pii_in_dataframe(df)

    blocked = set(blocked_features or set())
    if target_column:
        blocked.add(target_column)

    # Check leakage on explicit feature list BEFORE checking unknown feature allowlist.
    if explicit_features is not None:
        detect_data_leakage(
            df,
            [],
            target_column=target_column,
            blocked_columns=blocked,
            explicit_features=explicit_features,
        )

    all_candidates = [col for col in [*numeric_candidates, *categorical_candidates] if col not in blocked]

    if explicit_features is not None:
        invalid = [col for col in explicit_features if col not in all_candidates]
        if invalid:
            raise ml_http_error(
                422,
                "FEATURE_SCHEMA_MISMATCH",
                f"Fitur tidak diizinkan oleh skema target: {', '.join(invalid)}.",
                extra={"invalid_features": invalid},
            )
        missing_cols = [col for col in explicit_features if col not in df.columns]
        if missing_cols:
            raise ml_http_error(
                422,
                "FEATURE_SCHEMA_MISMATCH",
                f"Kolom fitur tidak ditemukan pada dataset: {', '.join(missing_cols)}.",
                extra={"missing_columns": missing_cols},
            )
        # Preserve exact caller order while deduplicating deterministically.
        selected = list(dict.fromkeys(explicit_features))
        excluded_incomplete: list[dict[str, Any]] = []
    else:
        selected = []
        excluded_incomplete = []
        for col in all_candidates:
            if col not in df.columns:
                continue
            if col in numeric_candidates:
                parsed = coerce_strict_numeric_series(df[col])
                null_count = int(parsed.isnull().sum())
            else:
                cleaned = clean_categorical_series(df[col])
                null_count = int((cleaned == "").sum())
            if null_count > 0:
                excluded_incomplete.append({
                    "column": col,
                    "missing_count": null_count,
                    "reason": "Kolom opsional memiliki nilai kosong/NaN atau non-finite sehingga dikecualikan tanpa imputasi nol.",
                })
            else:
                selected.append(col)

        if not selected:
            raise ml_http_error(
                422,
                "INSUFFICIENT_DATA",
                "Tidak ada kolom fitur yang lengkap tanpa nilai kosong (NaN) atau non-finite untuk training.",
            )

    selected_numeric = [col for col in selected if col in numeric_candidates]
    selected_categorical = [col for col in selected if col in categorical_candidates]

    missing_summary = analyze_missing_values(df, selected_numeric, selected_categorical)
    for col in selected_numeric:
        parsed = coerce_strict_numeric_series(df[col])
        if parsed.isnull().any():
            raise ml_http_error(
                422,
                "FEATURE_SCHEMA_MISMATCH",
                f"Kolom fitur numerik '{col}' mengandung nilai kosong (NaN), non-numerik, atau tidak berhingga.",
                extra={"column": col, "missing_count": int(parsed.isnull().sum())},
            )
        df[col] = parsed.to_numpy(dtype=float)

    for col in selected_categorical:
        cleaned = clean_categorical_series(df[col])
        if (cleaned == "").any():
            raise ml_http_error(
                422,
                "FEATURE_SCHEMA_MISMATCH",
                f"Kolom kategorikal '{col}' mengandung nilai kosong.",
                extra={"column": col, "missing_count": int((cleaned == "").sum())},
            )
        df[col] = cleaned

    if len(selected) < min_features:
        raise ml_http_error(
            422,
            "INSUFFICIENT_DATA",
            f"Training membutuhkan minimal {min_features} fitur lengkap; hanya {len(selected)} fitur yang valid.",
        )

    leakage_report = detect_data_leakage(
        df,
        selected,
        target_column=target_column,
        blocked_columns=blocked,
        explicit_features=explicit_features,
    )

    report = {
        "rows_received": rows_received,
        "rows_accepted": int(len(df)),
        "rows_rejected": 0,
        "rejection_reasons": [],
        "silent_row_drops": False,
        "zero_imputation_applied": False,
        "missing_value_policy": "strict_reject_missing_no_imputation",
        "missing_summary": missing_summary,
        "feature_ordering": list(selected),
        "numeric_features": list(selected_numeric),
        "categorical_features": list(selected_categorical),
        "excluded_incomplete_features": excluded_incomplete,
        "pii_check": pii_report,
        "leakage_check": leakage_report,
    }

    return PreprocessingResult(
        dataframe=df,
        selected_features=selected,
        numeric_features=selected_numeric,
        categorical_features=selected_categorical,
        excluded_incomplete_features=excluded_incomplete,
        report=report,
    )


def prepare_inference_frame(
    rows: list[dict[str, Any]],
    *,
    feature_schema: list[str],
    numeric_features: list[str] | None = None,
    categorical_features: list[str] | None = None,
    enforce_pii_check: bool = True,
    derive_month_from_date: bool = False,
    context: str = "inferensi",
) -> pd.DataFrame:
    """Stage 12: Validate, normalize, and align inference rows strictly to training feature order."""
    if not feature_schema:
        raise ml_http_error(
            503,
            "ARTIFACT_INVALID",
            "Metadata artifact tidak memiliki feature_schema yang valid.",
        )

    df = validate_input_rows(rows, context=context)

    if derive_month_from_date and "bulan" not in df.columns and "tanggal_kejadian" in df.columns:
        parsed_dates = pd.to_datetime(df["tanggal_kejadian"], errors="coerce", utc=True)
        if not parsed_dates.isnull().any():
            df = df.copy()
            df["bulan"] = parsed_dates.dt.month.astype(int)

    if enforce_pii_check:
        detect_pii_in_dataframe(df)

    missing = [col for col in feature_schema if col not in df.columns]
    if missing:
        raise ml_http_error(
            422,
            "FEATURE_SCHEMA_MISMATCH",
            f"Input {context} kekurangan kolom fitur wajib: {', '.join(missing)}.",
            extra={"missing_columns": missing, "expected_features": list(feature_schema)},
        )

    cat_set = set(categorical_features or [])
    num_list = (
        list(numeric_features)
        if numeric_features is not None
        else [col for col in feature_schema if col not in cat_set]
    )
    cat_list = [col for col in feature_schema if col in cat_set]

    aligned: dict[str, Any] = {}
    for col in feature_schema:
        if col in num_list:
            parsed = coerce_strict_numeric_series(df[col])
            if parsed.isnull().any():
                raise ml_http_error(
                    422,
                    "FEATURE_SCHEMA_MISMATCH",
                    f"Kolom numerik '{col}' pada input {context} harus berupa angka valid tanpa nilai kosong atau non-finite.",
                    extra={"column": col},
                )
            aligned[col] = parsed.to_numpy(dtype=float)
        elif col in cat_list:
            cleaned = clean_categorical_series(df[col])
            if (cleaned == "").any():
                raise ml_http_error(
                    422,
                    "FEATURE_SCHEMA_MISMATCH",
                    f"Kolom kategorikal '{col}' pada input {context} tidak boleh kosong.",
                    extra={"column": col},
                )
            aligned[col] = cleaned.to_numpy()
        else:
            aligned[col] = df[col].to_numpy()

    return pd.DataFrame(aligned, columns=list(feature_schema))
