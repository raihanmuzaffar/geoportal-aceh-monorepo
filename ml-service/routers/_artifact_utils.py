from datetime import datetime, timezone
import hashlib
import json
import logging
import os
from pathlib import Path
import re
import shutil
import uuid

from fastapi import HTTPException
import joblib
import numpy as np
import pandas as pd
from pydantic import BaseModel, ConfigDict

from core.errors import ml_http_error, sanitize_error_message
from core.evaluation import evaluate_clustering_metrics as _core_evaluate_clustering_metrics
from core.preprocessing import (
    clean_categorical_series as _core_clean_categorical_series,
    coerce_strict_numeric_series as _core_coerce_strict_numeric_series,
)


SAFE_VERSION_PATTERN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$")
SHA256_PATTERN = re.compile(r"^[a-fA-F0-9]{64}$")
LEGACY_BASELINE_CHECKSUMS = {
    "2.0.0-bps-2024": "ddc37181ae73fe9b9e153ccbf8fb10a4d39be7ed9ba202be3038088fe3385684",
    "4b2cce0c-25dd-42e8-a5dd-96e4ef9eba4e": "1b25db7c35a8d21fe31e037b0070b9495f2225b9d578b606c69afe45fd037eaf",
}

LEGACY_TARGETS = frozenset({
    "student_distribution_cluster",
    "agricultural_productivity",
    "health_risk_classification",
    "disaster_hotspot_clustering",
})
FIXTURE_PROVENANCE_CLASSIFICATIONS = frozenset({"TEST_FIXTURE", "SIMULATED"})


def legacy_targets_allowed() -> bool:
    """Legacy targets stay deprecated unless an isolated test harness explicitly opts in."""
    return os.getenv("ML_ALLOW_LEGACY_TARGETS", "0").strip().lower() in {"1", "true", "yes"}


def reject_legacy_target(target_code: str) -> None:
    if target_code not in LEGACY_TARGETS or legacy_targets_allowed():
        return
    raise HTTPException(
        status_code=410,
        detail={
            "status": "error",
            "code": "LEGACY_TARGET_DEPRECATED",
            "message": (
                f"Target legacy '{target_code}' telah deprecated dan tidak boleh digunakan untuk "
                "training, aktivasi, rollback, atau inferensi."
            ),
            "data": None,
        },
    )


def artifact_provenance_classification(metadata: dict) -> str | None:
    """Return the declared dataset provenance class, supporting both flat and nested metadata."""
    value = metadata.get("dataset_classification")
    if not value:
        provenance = metadata.get("dataset_provenance")
        if isinstance(provenance, dict):
            value = provenance.get("dataset_classification") or provenance.get("classification")
    if not value:
        return None
    return str(value).strip().upper()


def is_fixture_artifact(metadata: dict) -> bool:
    return artifact_provenance_classification(metadata) in FIXTURE_PROVENANCE_CLASSIFICATIONS


def assert_not_fixture_artifact(metadata: dict, *, operation: str) -> None:
    if not is_fixture_artifact(metadata):
        return
    raise ml_http_error(
        422,
        "FIXTURE_ARTIFACT_NOT_ALLOWED",
        f"Artifact dengan provenance TEST_FIXTURE/SIMULATED tidak boleh digunakan untuk {operation} resmi.",
        canonical_code="MODEL_GOVERNANCE_BLOCKED",
    )
_MISSING_TEXT_TOKENS = {"", "nan", "none", "null", "na", "n/a", "inf", "-inf", "+inf", "infinity", "-infinity"}
_SECURITY_LOGGER = logging.getLogger("geoportal.ml.security")


class UnifiedTrainingContractMixin(BaseModel):
    """Standardized Laravel -> FastAPI training orchestration metadata fields."""

    model_config = ConfigDict(extra="forbid")

    sector: str | None = None
    target_code: str | None = None
    task_type: str | None = None
    dataset_id: int | None = None
    dataset_version_id: int | None = None
    pipeline_version: str | None = None
    algorithm: str | None = None
    hyperparameters: dict | None = None
    feature_schema: list[str] | dict | None = None
    target_schema: str | dict | None = None
    random_seed: int | None = None
    requested_by: int | str | None = None
    training_job_id: int | str | None = None
    request_id: str | None = None
    dataset_classification: str | None = None
    dataset_provenance: dict | None = None


CANONICAL_PIPELINE_REGISTRY: dict[str, dict] = {
    "population_cluster": {
        "target_code": "population_cluster",
        "sector": "kependudukan",
        "algorithms": ["K-Means"],
        "default_algorithm": "K-Means",
        "pipeline_version": "2.1.0",
        "train_path": "/api/ml/kependudukan/train",
        "predict_path": "/api/ml/kependudukan/cluster",
        "predict_version_path": "/api/ml/kependudukan/cluster-by-version",
        "parameter_schema": {
            "n_clusters": {"type": "int", "min": 2, "max": 6, "default": 3},
            "init": {"type": "enum", "values": ["k-means++", "random"], "default": "k-means++"},
            "n_init": {"type": "int", "min": 10, "max": 100, "default": 50},
            "max_iter": {"type": "int", "min": 100, "max": 1000, "default": 300},
            "random_state": {"type": "int", "min": 0, "max": 999999, "default": 42},
            "use_standard_scaler": {"type": "bool", "required_value": True},
            "evaluate_k_candidates": {"type": "bool", "default": False},
        },
        "feature_schema": [
            "jumlah_penduduk",
            "kepadatan_penduduk_per_km2",
            "laju_pertumbuhan_penduduk_persen",
        ],
        "target_schema": None,
        "evaluation_contract": [
            "inertia",
            "silhouette_score",
            "davies_bouldin_index",
            "calinski_harabasz_score",
            "mean_ari",
            "cluster_sizes",
            "centroids_original",
            "centroids_standardized",
        ],
    },
    "population_forecast": {
        "target_code": "population_forecast",
        "sector": "kependudukan",
        "algorithms": ["SARIMAX"],
        "default_algorithm": "SARIMAX",
        "pipeline_version": "2.1.0",
        "train_path": "/api/ml/kependudukan/train-forecast",
        "predict_path": "/api/ml/kependudukan/forecast",
        "predict_version_path": "/api/ml/kependudukan/forecast-by-version",
        "parameter_schema": {
            "order": {"type": "int_tuple[3]", "min": 0, "max": 3, "default": [1, 1, 1]},
            "seasonal_order": {"type": "int_tuple[4]", "default": [0, 0, 0, 0]},
            "trend": {"type": "enum", "values": ["n", "c", "t", "ct"], "default": "c"},
            "frequency": {"type": "enum", "values": ["A", "AS", "YS", "Y", "YE"], "default": "YS"},
            "forecast_horizon": {"type": "int", "min": 1, "max": 10, "default": 3},
            "validation_method": {"type": "enum", "values": ["time_split", "walk_forward"], "default": "time_split"},
            "exog_columns": {"type": "string_array"},
            "kode_wilayah": {"type": "region_code_4_or_null"},
            "test_size": {"type": "float", "min": 0.15, "max": 0.4},
        },
        "feature_schema": ["tahun", "jumlah_penduduk"],
        "target_schema": {"column": "jumlah_penduduk", "unit": "jiwa"},
        "evaluation_contract": ["mae", "rmse", "mape", "residual_diagnostics", "stationarity_test", "autocorrelation_diagnostics"],
    },
    "education_indicator_rf": {
        "target_code": "education_indicator_rf",
        "sector": "pendidikan",
        "algorithms": ["RandomForestRegressor", "RandomForestClassifier"],
        "default_algorithm": "RandomForestRegressor",
        "pipeline_version": "2.1.0",
        "train_path": "/api/ml/pendidikan/train-rf",
        "predict_path": "/api/ml/pendidikan/predict-rf",
        "predict_version_path": "/api/ml/pendidikan/predict-rf-by-version",
        "parameter_schema": {
            "target_column": {"type": "enum", "values": ["rasio_murid_guru", "rata_rata_lama_sekolah", "kategori_kondisi_pendidikan", "kategori_distribusi_sekolah"]},
            "task_mode": {"type": "enum", "values": ["auto", "regression", "classification"]},
            "n_estimators": {"type": "int", "min": 10, "max": 500, "default": 150},
            "max_depth": {"type": "int_or_null", "min": 2, "max": 30, "default": 10},
            "min_samples_split": {"type": "int", "min": 2, "max": 20, "default": 2},
            "min_samples_leaf": {"type": "int", "min": 1, "max": 20, "default": 1},
            "random_state": {"type": "int", "min": 0, "max": 999999, "default": 42},
            "test_size": {"type": "float", "min": 0.15, "max": 0.4, "default": 0.2},
            "balance_classes": {"type": "bool", "default": True},
            "exclude_derived_leakage": {"type": "bool", "required_value": True},
        },
        "feature_schema": ["jumlah_sekolah_sd", "jumlah_sekolah_smp", "jumlah_sekolah_sma", "jumlah_sekolah", "jumlah_murid_sd", "jumlah_murid_smp", "jumlah_murid_sma", "jumlah_guru", "persen_ruang_baik", "tahun", "jenjang"],
        "target_schema": {"allowed_columns": ["rasio_murid_guru", "rata_rata_lama_sekolah", "kategori_kondisi_pendidikan", "kategori_distribusi_sekolah"]},
        "evaluation_contract": ["mae", "rmse", "r2", "accuracy", "f1_weighted", "confusion_matrix", "feature_importance"],
    },
    "agriculture_region_cluster": {
        "target_code": "agriculture_region_cluster",
        "sector": "pertanian",
        "algorithms": ["K-Means"],
        "default_algorithm": "K-Means",
        "pipeline_version": "2.1.0",
        "train_path": "/api/ml/pertanian/train-clusters",
        "predict_path": "/api/ml/pertanian/cluster",
        "predict_version_path": "/api/ml/pertanian/cluster-by-version",
        "parameter_schema": {
            "n_clusters": {"type": "int", "min": 2, "max": 6, "default": 3},
            "init": {"type": "enum", "values": ["k-means++", "random"], "default": "k-means++"},
            "n_init": {"type": "int", "min": 10, "max": 100, "default": 50},
            "max_iter": {"type": "int", "min": 100, "max": 1000, "default": 300},
            "random_state": {"type": "int", "min": 0, "max": 999999, "default": 42},
            "use_standard_scaler": {"type": "bool", "required_value": True},
            "evaluate_k_candidates": {"type": "bool", "default": False},
        },
        "feature_schema": ["luas_tanam_ha", "luas_panen_ha", "luas_ha", "produksi_ton", "produksi_padi", "produktivitas", "curah_hujan_mm", "suhu_c"],
        "target_schema": None,
        "evaluation_contract": ["inertia", "silhouette_score", "davies_bouldin_index", "calinski_harabasz_score", "mean_ari", "centroids_original", "centroids_standardized"],
    },
    "health_region_cluster": {
        "target_code": "health_region_cluster",
        "sector": "kesehatan",
        "algorithms": ["K-Means"],
        "default_algorithm": "K-Means",
        "pipeline_version": "2.1.0",
        "train_path": "/api/ml/kesehatan/train-clusters",
        "predict_path": "/api/ml/kesehatan/cluster",
        "predict_version_path": "/api/ml/kesehatan/cluster-by-version",
        "parameter_schema": {
            "n_clusters": {"type": "int", "min": 2, "max": 6, "default": 3},
            "init": {"type": "enum", "values": ["k-means++", "random"], "default": "k-means++"},
            "n_init": {"type": "int", "min": 10, "max": 100, "default": 50},
            "max_iter": {"type": "int", "min": 100, "max": 1000, "default": 300},
            "random_state": {"type": "int", "min": 0, "max": 999999, "default": 42},
            "use_standard_scaler": {"type": "bool", "required_value": True},
            "evaluate_k_candidates": {"type": "bool", "default": False},
        },
        "feature_schema": ["jumlah_kasus_penyakit", "jumlah_faskes", "jumlah_rumah_sakit", "jumlah_tenaga_medis", "rasio_tenaga_medis_per_1000", "rasio_faskes_per_10000", "indeks_sanitasi", "cakupan_kia", "jumlah_penduduk"],
        "target_schema": None,
        "evaluation_contract": ["inertia", "silhouette_score", "davies_bouldin_index", "calinski_harabasz_score", "mean_ari", "centroids_original", "centroids_standardized"],
    },
    "disaster_risk_classification": {
        "target_code": "disaster_risk_classification",
        "sector": "kebencanaan",
        "algorithms": ["RandomForestClassifier"],
        "default_algorithm": "RandomForestClassifier",
        "pipeline_version": "2.1.0",
        "train_path": "/api/ml/kebencanaan/train-risk",
        "predict_path": "/api/ml/kebencanaan/classify-risk",
        "predict_version_path": "/api/ml/kebencanaan/classify-risk-by-version",
        "parameter_schema": {
            "target_column": {"type": "enum", "values": ["kategori_risiko", "tingkat_risiko", "risk_level"]},
            "n_estimators": {"type": "int", "min": 10, "max": 500, "default": 150},
            "max_depth": {"type": "int_or_null", "min": 2, "max": 30, "default": 10},
            "min_samples_split": {"type": "int", "min": 2, "max": 20, "default": 2},
            "min_samples_leaf": {"type": "int", "min": 1, "max": 20, "default": 1},
            "random_state": {"type": "int", "min": 0, "max": 999999, "default": 42},
            "test_size": {"type": "float", "min": 0.15, "max": 0.4, "default": 0.2},
            "balance_classes": {"type": "bool", "default": True},
            "exclude_post_event_leakage": {"type": "bool", "required_value": True},
            "split_strategy": {"type": "enum", "values": ["auto", "stratified", "region", "time"], "default": "auto"},
        },
        "feature_schema": ["latitude", "longitude", "elevasi_m", "kemiringan_lereng_deg", "curah_hujan_mm", "jarak_sungai_km", "frekuensi_historis", "bulan", "jenis_bencana", "musim"],
        "target_schema": {"allowed_columns": ["kategori_risiko", "tingkat_risiko", "risk_level"]},
        "evaluation_contract": ["accuracy", "precision_weighted", "recall_weighted", "f1_weighted", "confusion_matrix", "roc_auc_ovr", "brier_score_multiclass", "feature_importance"],
    },
}


class CandidateActivateBody(BaseModel):
    model_config = ConfigDict(extra="allow")

    candidate_id: str
    expected_checksum: str | None = None


class RollbackRequestBody(BaseModel):
    model_config = ConfigDict(extra="allow")

    target_version: str | None = None
    expected_checksum: str | None = None


class DeactivateRequestBody(BaseModel):
    model_config = ConfigDict(extra="allow")

    reason: str | None = None


class VerifyArtifactBody(BaseModel):
    model_config = ConfigDict(extra="allow")

    candidate_id: str | None = None
    expected_checksum: str | None = None


def validate_version_id(candidate_id: str) -> str:
    value = candidate_id.strip()
    if not value or ".." in value or not SAFE_VERSION_PATTERN.match(value):
        raise HTTPException(
            status_code=422,
            detail="Format candidate_id tidak valid.",
        )
    return value


def validate_job_uuid(job_uuid: str) -> str:
    try:
        parsed = uuid.UUID(job_uuid)
    except ValueError:
        raise HTTPException(
            status_code=422,
            detail="job_uuid harus berupa UUID yang valid.",
        )
    return str(parsed)


def validate_unified_training_contract(
    req: object,
    *,
    expected_sector: str,
    expected_target: str,
    expected_algorithm: str | set[str],
    expected_task_type: str | None = None,
) -> None:
    """Validate the Laravel orchestration envelope while keeping legacy callers compatible."""
    def get_value(name: str) -> object:
        return getattr(req, name, None)
    contract_fields = (
        "sector",
        "target_code",
        "task_type",
        "dataset_id",
        "dataset_version_id",
        "pipeline_version",
        "algorithm",
        "feature_schema",
        "training_job_id",
        "request_id",
    )
    if not any(get_value(name) is not None for name in contract_fields):
        return

    errors: list[str] = []
    spec = CANONICAL_PIPELINE_REGISTRY.get(expected_target)
    if spec is None:
        raise HTTPException(status_code=422, detail="Target pipeline tidak termasuk allowlist.")

    required_fields = (
        "sector",
        "target_code",
        "task_type",
        "dataset_id",
        "dataset_version_id",
        "dataset_checksum",
        "pipeline_version",
        "algorithm",
        "feature_schema",
        "training_job_id",
        "request_id",
    )
    for name in required_fields:
        value = get_value(name)
        if value is None or value == "" or value == []:
            errors.append(f"{name} wajib diisi.")

    if get_value("sector") != expected_sector:
        errors.append("sector tidak cocok dengan route training.")
    if get_value("target_code") != expected_target:
        errors.append("target_code tidak cocok dengan route training.")
    if get_value("pipeline_version") != spec["pipeline_version"]:
        errors.append("pipeline_version tidak cocok dengan registry.")
    if expected_task_type and get_value("task_type") != expected_task_type:
        errors.append("task_type tidak cocok dengan kontrak target.")

    allowed_algorithms = (
        {expected_algorithm}
        if isinstance(expected_algorithm, str)
        else expected_algorithm
    )
    if get_value("algorithm") not in allowed_algorithms:
        errors.append("algorithm tidak diizinkan untuk target ini.")

    checksum = get_value("dataset_checksum")
    if not isinstance(checksum, str) or not SHA256_PATTERN.fullmatch(checksum):
        errors.append("dataset_checksum harus berupa SHA-256 64 karakter.")
    for name in ("dataset_id", "dataset_version_id"):
        value = get_value(name)
        if isinstance(value, bool) or not isinstance(value, int) or value < 1:
            errors.append(f"{name} harus berupa integer positif.")

    schema = get_value("feature_schema")
    if not isinstance(schema, (list, dict)) or not schema:
        errors.append("feature_schema harus berisi skema fitur.")
    training_job_id = get_value("training_job_id")
    if isinstance(training_job_id, bool) or not isinstance(training_job_id, (int, str)):
        errors.append("training_job_id tidak valid.")
    if not isinstance(get_value("request_id"), str):
        errors.append("request_id tidak valid.")

    if errors:
        canonical = "INVALID_TRAINING_CONTRACT"
        joined = " ".join(errors).lower()
        if "sector" in joined or "target_code" in joined:
            canonical = "TARGET_SECTOR_MISMATCH"
        elif "dataset_checksum" in joined:
            canonical = "DATASET_CHECKSUM_MISMATCH"
        elif "feature_schema" in joined:
            canonical = "FEATURE_SCHEMA_MISMATCH"
        raise HTTPException(
            status_code=422,
            detail={
                "status": "error",
                "code": "INVALID_TRAINING_CONTRACT",
                "canonical_code": canonical,
                "message": "Kontrak training Laravel tidak valid.",
                "errors": errors,
                "data": None,
            },
        )


def training_request_fingerprint(req: object) -> str:
    if isinstance(req, BaseModel):
        payload = req.model_dump(mode="json")
    elif isinstance(req, dict):
        payload = req
    else:
        raise TypeError("Training request must be a Pydantic model or dictionary.")

    encoded = json.dumps(
        payload,
        sort_keys=True,
        separators=(",", ":"),
        ensure_ascii=False,
        allow_nan=False,
    ).encode("utf-8")
    return hashlib.sha256(encoded).hexdigest()


def resolve_artifact_paths(app_dir: Path) -> tuple[Path, Path]:
    """Return (storage_reference_base, artifacts_root), honoring optional ML_ARTIFACT_ROOT for isolated test runs."""
    override = os.getenv("ML_ARTIFACT_ROOT", "").strip()
    if override:
        art_root = Path(override).resolve()
        return art_root.parent, art_root
    default_base = app_dir.resolve()
    return default_base, (default_base / "artifacts").resolve()


def format_artifact_ref(path: Path, base_dir: Path) -> str:
    return (
        str(path.relative_to(base_dir))
        if path.is_relative_to(base_dir)
        else str(path)
    )


def compute_file_sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(65536), b""):
            digest.update(chunk)
    return digest.hexdigest()


def coerce_strict_numeric_series(series: pd.Series) -> pd.Series:
    """Convert numeric series strictly: reject booleans, missing strings, and non-finite numbers as NaN."""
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
    """Normalize text categories while keeping missing values explicitly detectable."""
    def _clean_cat(val: object) -> str:
        if val is None or (isinstance(val, float) and np.isnan(val)):
            return ""
        text = str(val).strip()
        if text.lower() in _MISSING_TEXT_TOKENS:
            return ""
        return text

    return series.map(_clean_cat)


def select_complete_features(
    df: pd.DataFrame,
    numeric_candidates: list[str],
    categorical_candidates: list[str],
    explicit_features: list[str] | None,
    blocked_features: set[str] | None = None,
) -> tuple[list[str], list[str], list[str], list[dict]]:
    """
    Validate or auto-select training features without arbitrary zero/mean imputation.
    Explicit incomplete features trigger 422; auto-selected optional features with missing/NaN values are skipped with provenance.
    """
    blocked = blocked_features or set()
    all_candidates = [col for col in [*numeric_candidates, *categorical_candidates] if col not in blocked]

    if explicit_features is not None:
        invalid = [col for col in explicit_features if col not in all_candidates]
        if invalid:
            raise HTTPException(
                status_code=422,
                detail=f"Fitur tidak diizinkan atau mengandung data leakage: {', '.join(invalid)}.",
            )
        missing_cols = [col for col in explicit_features if col not in df.columns]
        if missing_cols:
            raise HTTPException(
                status_code=422,
                detail=f"Kolom fitur tidak ditemukan pada dataset: {', '.join(missing_cols)}.",
            )
        selected = list(explicit_features)
        excluded_incomplete: list[dict] = []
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
                    "reason": "Kolom opsional memiliki nilai kosong/NaN atau non-finite sehingga dikecualikan.",
                })
            else:
                selected.append(col)

        if not selected:
            raise HTTPException(
                status_code=422,
                detail="Tidak ada kolom fitur yang lengkap tanpa nilai kosong (NaN) atau non-finite untuk training.",
            )

    selected_numeric = [col for col in selected if col in numeric_candidates]
    selected_categorical = [col for col in selected if col in categorical_candidates]

    for col in selected_numeric:
        parsed = coerce_strict_numeric_series(df[col])
        if parsed.isnull().any():
            raise HTTPException(
                status_code=422,
                detail=f"Kolom fitur numerik '{col}' mengandung nilai kosong (NaN), non-numerik, atau tidak berhingga.",
            )
        df[col] = parsed.to_numpy(dtype=float)

    for col in selected_categorical:
        cleaned = clean_categorical_series(df[col])
        if (cleaned == "").any():
            raise HTTPException(
                status_code=422,
                detail=f"Kolom kategorikal '{col}' mengandung nilai kosong.",
            )
        df[col] = cleaned

    return selected, selected_numeric, selected_categorical, excluded_incomplete


def _atomic_copy(src: Path, dst: Path) -> None:
    dst.parent.mkdir(parents=True, exist_ok=True)
    tmp_path = dst.parent / f".{dst.name}.{uuid.uuid4().hex}.tmp"
    try:
        shutil.copy2(src, tmp_path)
        os.replace(tmp_path, dst)
    except Exception:
        tmp_path.unlink(missing_ok=True)
        raise


def _atomic_write_text(dst: Path, content: str) -> None:
    dst.parent.mkdir(parents=True, exist_ok=True)
    tmp_path = dst.parent / f".{dst.name}.{uuid.uuid4().hex}.tmp"
    try:
        tmp_path.write_text(content, encoding="utf-8")
        os.replace(tmp_path, dst)
    except Exception:
        tmp_path.unlink(missing_ok=True)
        raise


def _atomic_replace_bundle_pair(
    artifact_dir: Path,
    src_model: Path,
    model_path: Path,
    metadata_path: Path,
    metadata_dict: dict,
    verified_checksum: str,
) -> None:
    artifact_dir.mkdir(parents=True, exist_ok=True)
    tmp_model = artifact_dir / f".{model_path.name}.{uuid.uuid4().hex}.tmp"
    tmp_meta = artifact_dir / f".{metadata_path.name}.{uuid.uuid4().hex}.tmp"
    fallback_model = artifact_dir / f".{model_path.name}.{uuid.uuid4().hex}.prev.tmp"
    had_prev_model = model_path.is_file()

    try:
        shutil.copy2(src_model, tmp_model)
        if compute_file_sha256(tmp_model) != verified_checksum:
            raise HTTPException(
                status_code=503,
                detail="Verifikasi checksum staging model gagal sebelum penggantian atomik.",
            )

        meta_copy = dict(metadata_dict)
        meta_copy["active"] = True
        meta_copy["deactivated"] = False
        meta_copy.pop("deactivation_reason", None)
        meta_copy.pop("deactivated_at_utc", None)
        meta_copy["checksum"] = verified_checksum
        tmp_meta.write_text(json.dumps(meta_copy, ensure_ascii=False, indent=2), encoding="utf-8")

        if had_prev_model:
            shutil.copy2(model_path, fallback_model)

        os.replace(tmp_model, model_path)
        try:
            os.replace(tmp_meta, metadata_path)
        except Exception:
            if had_prev_model and fallback_model.is_file():
                os.replace(fallback_model, model_path)
            elif not had_prev_model:
                model_path.unlink(missing_ok=True)
            raise
    finally:
        tmp_model.unlink(missing_ok=True)
        tmp_meta.unlink(missing_ok=True)
        fallback_model.unlink(missing_ok=True)


def validate_artifact_metadata_schema(
    metadata: dict,
    *,
    is_legacy_baseline: bool = False,
) -> None:
    """Validate required metadata fields before artifact deserialization."""
    if not isinstance(metadata, dict):
        raise ml_http_error(503, "ARTIFACT_INVALID", "Metadata artefak model tidak valid.")

    metadata_target = str(metadata.get("target_code") or metadata.get("target") or "").strip()
    if metadata_target:
        reject_legacy_target(metadata_target)

    if metadata.get("rejected") is True or str(metadata.get("status") or "").lower() == "rejected":
        _SECURITY_LOGGER.warning(
            "Blocked deserialization of rejected artifact.",
            extra={"model_version": metadata.get("model_version"), "sector": metadata.get("sector")},
        )
        raise ml_http_error(
            422,
            "REJECTED_ARTIFACT",
            "Artefak model yang berstatus ditolak (rejected) tidak dapat dimuat atau diaktifkan.",
            canonical_code="MODEL_GOVERNANCE_BLOCKED",
        )

    if metadata.get("retired") is True or str(metadata.get("status") or "").lower() == "retired":
        _SECURITY_LOGGER.warning(
            "Blocked deserialization of retired artifact.",
            extra={"model_version": metadata.get("model_version"), "sector": metadata.get("sector")},
        )
        raise ml_http_error(
            422,
            "MODEL_NOT_ACTIVE",
            "Artefak model berstatus retired tidak dapat dimuat untuk inferensi.",
            canonical_code="MODEL_GOVERNANCE_BLOCKED",
        )

    if is_legacy_baseline:
        return

    if not str(metadata.get("model_version") or "").strip():
        raise ml_http_error(
            503,
            "ARTIFACT_INVALID",
            "Metadata artefak model tidak lengkap (model_version kosong).",
        )

    pipeline_ver = str(metadata.get("pipeline_version") or "")
    if pipeline_ver.startswith("2.1"):
        missing_meta = [
            key
            for key in ("sector", "algorithm")
            if not str(metadata.get(key) or "").strip()
        ]
        if not metadata_target:
            missing_meta.append("target")
        if missing_meta:
            raise ml_http_error(
                503,
                "ARTIFACT_INVALID",
                f"Metadata artefak model tidak lengkap: {', '.join(missing_meta)}.",
                extra={"missing_metadata_fields": missing_meta},
            )
        if "feature_schema" in metadata and metadata["feature_schema"] is not None:
            if not isinstance(metadata["feature_schema"], (list, dict)) or len(metadata["feature_schema"]) == 0:
                raise ml_http_error(
                    503,
                    "ARTIFACT_INVALID",
                    "Metadata feature_schema artefak model tidak boleh kosong.",
                )


def verify_and_load_joblib_bundle(
    model_path: Path,
    metadata_path: Path,
    *,
    allowed_dir: Path | None = None,
    expected_checksum: str | None = None,
    expected_sector: str | None = None,
    expected_target: str | None = None,
    expected_algorithm: str | None = None,
    expected_pipeline_version: str | None = None,
    allow_fixture_provenance: bool = True,
    missing_status: int = 503,
    missing_detail: str = "Artifact atau metadata model tidak ditemukan.",
    load_error_detail: str = "Gagal memuat artifact model.",
) -> tuple[object, dict, str]:
    resolved_model = model_path.resolve()
    resolved_meta = metadata_path.resolve()
    if allowed_dir is not None:
        resolved_allowed = allowed_dir.resolve()
        if not resolved_model.is_relative_to(resolved_allowed) or not resolved_meta.is_relative_to(resolved_allowed):
            _SECURITY_LOGGER.warning("Blocked artifact path traversal attempt.")
            raise ml_http_error(422, "ARTIFACT_INVALID", "Format jalur artefak model tidak valid.")

    if not resolved_model.is_file() or not resolved_meta.is_file():
        raise ml_http_error(missing_status, "MODEL_NOT_AVAILABLE", missing_detail)

    try:
        metadata = json.loads(resolved_meta.read_text(encoding="utf-8"))
    except Exception:
        _SECURITY_LOGGER.warning("Rejected unreadable artifact metadata file.", extra={"file": resolved_meta.name})
        raise ml_http_error(503, "ARTIFACT_INVALID", "Metadata artefak model tidak dapat dibaca.")

    if not isinstance(metadata, dict):
        raise ml_http_error(503, "ARTIFACT_INVALID", "Metadata artefak model tidak valid.")

    if not allow_fixture_provenance:
        assert_not_fixture_artifact(metadata, operation="inferensi")

    model_version_hint = str(metadata.get("model_version") or "").strip()
    is_legacy_without_sector_meta = (
        model_version_hint in LEGACY_BASELINE_CHECKSUMS
        and metadata.get("sector") is None
        and metadata.get("target") is None
    )
    validate_artifact_metadata_schema(metadata, is_legacy_baseline=is_legacy_without_sector_meta)

    if expected_sector and expected_target and not is_legacy_without_sector_meta:
        verify_bundle_metadata(
            metadata,
            expected_sector=expected_sector,
            expected_target=expected_target,
            expected_algorithm=expected_algorithm,
        )

    if expected_pipeline_version and metadata.get("pipeline_version"):
        if str(metadata.get("pipeline_version")) != expected_pipeline_version:
            raise ml_http_error(
                422,
                "INCOMPATIBLE_MODEL",
                "Versi pipeline artefak model tidak kompatibel.",
                canonical_code="ARTIFACT_INVALID",
            )

    actual_checksum = compute_file_sha256(resolved_model)
    stored_checksum = metadata.get("checksum")
    stored_sha256_alias = metadata.get("artifact_sha256")
    model_version = str(metadata.get("model_version") or "").strip()

    if isinstance(stored_checksum, str) and stored_checksum.strip() != "":
        normalized_stored = stored_checksum.strip()
        alias_mismatch = (
            isinstance(stored_sha256_alias, str)
            and stored_sha256_alias.strip() != ""
            and stored_sha256_alias.strip().lower() != normalized_stored.lower()
        )
        if not SHA256_PATTERN.match(normalized_stored) or actual_checksum != normalized_stored.lower() or alias_mismatch:
            _SECURITY_LOGGER.warning(
                "Blocked artifact deserialization due to SHA-256 mismatch.",
                extra={"model_version": model_version, "sector": metadata.get("sector")},
            )
            raise HTTPException(
                status_code=503,
                detail="ARTIFACT_CHECKSUM_MISMATCH: Checksum artefak model tidak cocok dengan metadata.",
            )
    else:
        legacy_pinned = LEGACY_BASELINE_CHECKSUMS.get(model_version)
        if not legacy_pinned or actual_checksum != legacy_pinned:
            _SECURITY_LOGGER.warning(
                "Blocked artifact deserialization due to missing SHA-256 checksum metadata.",
                extra={"model_version": model_version, "sector": metadata.get("sector")},
            )
            raise HTTPException(
                status_code=503,
                detail="ARTIFACT_CHECKSUM_MISMATCH: Checksum SHA-256 pada metadata artefak model wajib tersedia sebelum deserialisasi.",
            )

    if expected_checksum:
        if not SHA256_PATTERN.match(expected_checksum.strip()) or actual_checksum != expected_checksum.strip().lower():
            _SECURITY_LOGGER.warning(
                "Blocked artifact due to expected registry checksum mismatch.",
                extra={"model_version": model_version, "sector": metadata.get("sector")},
            )
            raise HTTPException(
                status_code=422,
                detail="ARTIFACT_CHECKSUM_MISMATCH: Checksum artefak model tidak cocok dengan checksum terdaftar.",
            )

    try:
        bundle = joblib.load(resolved_model)
    except Exception:
        raise ml_http_error(503, "ARTIFACT_INVALID", load_error_detail)

    return bundle, metadata, actual_checksum


def _validate_candidate_files(
    candidate_model: Path,
    candidate_metadata: Path,
    expected_checksum: str | None = None,
    expected_sector: str | None = None,
    expected_target: str | None = None,
) -> tuple[dict, str]:
    _, metadata, actual_checksum = verify_and_load_joblib_bundle(
        candidate_model,
        candidate_metadata,
        expected_checksum=expected_checksum,
        expected_sector=expected_sector,
        expected_target=expected_target,
        missing_status=404,
        missing_detail="Candidate model atau metadata tidak ditemukan.",
        load_error_detail="Artefak model gagal dimuat saat validasi prasyarat aktivasi.",
    )
    return metadata, actual_checksum


def archive_active_version_if_needed(
    artifact_dir: Path,
    model_path: Path,
    metadata_path: Path,
) -> str | None:
    if not model_path.is_file() or not metadata_path.is_file():
        return None
    try:
        current_metadata = json.loads(metadata_path.read_text(encoding="utf-8"))
    except Exception:
        return None
    if not isinstance(current_metadata, dict):
        return None
    active_version = str(current_metadata.get("model_version") or "").strip()
    if not active_version or ".." in active_version or not SAFE_VERSION_PATTERN.match(active_version):
        return None
    candidate_dir = artifact_dir / "candidates"
    candidate_dir.mkdir(parents=True, exist_ok=True)
    archived_model = candidate_dir / f"{active_version}.joblib"
    archived_metadata = candidate_dir / f"{active_version}.json"
    if not archived_model.is_file():
        _atomic_copy(model_path, archived_model)
    if not archived_metadata.is_file():
        archived_meta = dict(current_metadata)
        archived_meta.setdefault("checksum", compute_file_sha256(archived_model))
        _atomic_write_text(archived_metadata, json.dumps(archived_meta, ensure_ascii=False, indent=2))
    return active_version


def _record_backup_snapshot(
    artifact_dir: Path,
    model_path: Path,
    metadata_path: Path,
) -> Path | None:
    if not model_path.is_file() or not metadata_path.is_file():
        return None
    backup_dir = artifact_dir / "backups"
    backup_dir.mkdir(parents=True, exist_ok=True)
    backup_id = f"{datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S_%fZ')}_{uuid.uuid4().hex[:8]}"
    backup_path = backup_dir / backup_id
    backup_path.mkdir(parents=True, exist_ok=True)
    try:
        meta = json.loads(metadata_path.read_text(encoding="utf-8"))
        if isinstance(meta, dict):
            meta["checksum"] = meta.get("checksum") or compute_file_sha256(model_path)
            _atomic_write_text(backup_path / "metadata.json", json.dumps(meta, ensure_ascii=False, indent=2))
        else:
            _atomic_copy(metadata_path, backup_path / "metadata.json")
    except Exception:
        _atomic_copy(metadata_path, backup_path / "metadata.json")
    _atomic_copy(model_path, backup_path / "model.joblib")
    return backup_path


def _read_rollback_state(artifact_dir: Path) -> dict:
    state_path = artifact_dir / "rollback_state.json"
    if not state_path.is_file():
        return {}
    try:
        data = json.loads(state_path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def _write_rollback_state(artifact_dir: Path, state: dict) -> None:
    _atomic_write_text(
        artifact_dir / "rollback_state.json",
        json.dumps(state, ensure_ascii=False, indent=2),
    )


def save_candidate_bundle(
    artifact_dir: Path,
    base_dir: Path,
    job_uuid: str,
    bundle: object,
    metadata: dict,
) -> dict:
    candidate_dir = artifact_dir / "candidates"
    candidate_dir.mkdir(parents=True, exist_ok=True)
    artifact_path = candidate_dir / f"{job_uuid}.joblib"
    metadata_path = candidate_dir / f"{job_uuid}.json"
    temp_path = candidate_dir / f".{job_uuid}.{uuid.uuid4().hex}.joblib.tmp"
    temp_metadata_path = candidate_dir / f".{job_uuid}.{uuid.uuid4().hex}.json.tmp"
    model_linked = False

    try:
        joblib.dump(bundle, temp_path)
        checksum = compute_file_sha256(temp_path)
        meta_with_checksum = dict(metadata)
        meta_with_checksum["checksum"] = checksum
        meta_with_checksum["artifact_sha256"] = checksum
        temp_metadata_path.write_text(
            json.dumps(meta_with_checksum, ensure_ascii=False, indent=2),
            encoding="utf-8",
        )

        try:
            os.link(temp_path, artifact_path)
            model_linked = True
            os.link(temp_metadata_path, metadata_path)
        except FileExistsError:
            if model_linked:
                artifact_path.unlink(missing_ok=True)
            raise HTTPException(
                status_code=409,
                detail={
                    "status": "error",
                    "code": "CANDIDATE_ALREADY_EXISTS",
                    "message": "Candidate dengan job_uuid ini sudah ada; gunakan retry idempotency atau job UUID baru.",
                    "data": None,
                },
            )
        except Exception:
            if model_linked:
                artifact_path.unlink(missing_ok=True)
            raise
    except Exception:
        temp_path.unlink(missing_ok=True)
        temp_metadata_path.unlink(missing_ok=True)
        raise
    finally:
        temp_path.unlink(missing_ok=True)
        temp_metadata_path.unlink(missing_ok=True)

    return {
        "candidate_id": job_uuid,
        "artifact_path": format_artifact_ref(artifact_path, base_dir),
        "metadata_path": format_artifact_ref(metadata_path, base_dir),
        "checksum": checksum,
    }


def load_active_bundle(
    model_path: Path,
    metadata_path: Path,
    unavailable_detail: str,
    *,
    expected_sector: str | None = None,
    expected_target: str | None = None,
    expected_algorithm: str | None = None,
    allow_fixture_provenance: bool = True,
) -> tuple[object, dict]:
    bundle, metadata, _ = verify_and_load_joblib_bundle(
        model_path,
        metadata_path,
        expected_sector=expected_sector,
        expected_target=expected_target,
        expected_algorithm=expected_algorithm,
        allow_fixture_provenance=allow_fixture_provenance,
        missing_status=501,
        missing_detail=unavailable_detail,
        load_error_detail="Gagal memuat artifact model aktif.",
    )
    if metadata.get("deactivated") is True or metadata.get("active") is False:
        raise ml_http_error(501, "MODEL_NOT_ACTIVE", unavailable_detail, canonical_code="MODEL_NOT_ACTIVE")
    return bundle, metadata


def load_version_bundle(
    artifact_dir: Path,
    model_path: Path,
    metadata_path: Path,
    candidate_id: str,
    missing_detail: str,
    *,
    expected_sector: str | None = None,
    expected_target: str | None = None,
    expected_algorithm: str | None = None,
    allow_fixture_provenance: bool = True,
) -> tuple[object, dict]:
    safe_id = validate_version_id(candidate_id)
    candidate_dir = (artifact_dir / "candidates").resolve()
    candidate_model = (candidate_dir / f"{safe_id}.joblib").resolve()
    candidate_metadata = (candidate_dir / f"{safe_id}.json").resolve()

    if (
        not candidate_model.is_relative_to(candidate_dir)
        or not candidate_metadata.is_relative_to(candidate_dir)
    ):
        raise ml_http_error(422, "ARTIFACT_INVALID", "Format candidate_id tidak valid.")

    if candidate_model.is_file() and candidate_metadata.is_file():
        bundle, metadata, _ = verify_and_load_joblib_bundle(
            candidate_model,
            candidate_metadata,
            allowed_dir=candidate_dir,
            expected_sector=expected_sector,
            expected_target=expected_target,
            expected_algorithm=expected_algorithm,
            allow_fixture_provenance=allow_fixture_provenance,
            missing_status=404,
            missing_detail=missing_detail,
            load_error_detail="Gagal memuat artifact model versi job.",
        )
        if metadata.get("rejected") is True:
            raise ml_http_error(
                422,
                "REJECTED_ARTIFACT",
                "Versi artefak telah ditolak (rejected) dan tidak boleh dijalankan.",
                canonical_code="MODEL_GOVERNANCE_BLOCKED",
            )
        if metadata.get("deactivated") is True:
            raise ml_http_error(
                422,
                "MODEL_NOT_ACTIVE",
                "Versi artefak telah dinonaktifkan dan membutuhkan rollback governance.",
                canonical_code="MODEL_NOT_ACTIVE",
            )
        return bundle, metadata

    bundle, metadata = load_active_bundle(
        model_path,
        metadata_path,
        missing_detail,
        expected_sector=expected_sector,
        expected_target=expected_target,
        expected_algorithm=expected_algorithm,
        allow_fixture_provenance=allow_fixture_provenance,
    )
    active_version = str(metadata.get("model_version") or "")
    if active_version != safe_id:
        raise ml_http_error(404, "MODEL_NOT_AVAILABLE", missing_detail)
    return bundle, metadata


def activate_candidate_bundle(
    artifact_dir: Path,
    model_path: Path,
    metadata_path: Path,
    base_dir: Path,
    candidate_id: str,
    expected_checksum: str | None = None,
    expected_sector: str | None = None,
    expected_target: str | None = None,
) -> dict:
    safe_id = validate_version_id(candidate_id)
    candidate_dir = (artifact_dir / "candidates").resolve()
    candidate_model = (candidate_dir / f"{safe_id}.joblib").resolve()
    candidate_metadata = (candidate_dir / f"{safe_id}.json").resolve()

    if (
        not candidate_model.is_relative_to(candidate_dir)
        or not candidate_metadata.is_relative_to(candidate_dir)
    ):
        raise HTTPException(status_code=422, detail="Format candidate_id tidak valid.")

    active_metadata, verified_checksum = _validate_candidate_files(
        candidate_model,
        candidate_metadata,
        expected_checksum=expected_checksum,
        expected_sector=expected_sector,
        expected_target=expected_target,
    )
    assert_not_fixture_artifact(active_metadata, operation="aktivasi")

    current_active_version = archive_active_version_if_needed(artifact_dir, model_path, metadata_path)
    if current_active_version != safe_id:
        _record_backup_snapshot(artifact_dir, model_path, metadata_path)

    _atomic_replace_bundle_pair(
        artifact_dir,
        candidate_model,
        model_path,
        metadata_path,
        active_metadata,
        verified_checksum,
    )

    return {
        "candidate_id": safe_id,
        "active_version": active_metadata.get("model_version") or safe_id,
        "checksum": verified_checksum,
        "active_model": format_artifact_ref(model_path, base_dir),
        "active_metadata": format_artifact_ref(metadata_path, base_dir),
    }


def deactivate_active_bundle(
    artifact_dir: Path,
    model_path: Path,
    metadata_path: Path,
    base_dir: Path,
    reason: str | None = None,
) -> dict:
    if not model_path.is_file() or not metadata_path.is_file():
        raise HTTPException(status_code=404, detail="Tidak ada artefak model aktif untuk dinonaktifkan.")

    try:
        active_metadata = json.loads(metadata_path.read_text(encoding="utf-8"))
    except Exception:
        active_metadata = {}
    if not isinstance(active_metadata, dict):
        active_metadata = {}

    deactivated_version = archive_active_version_if_needed(artifact_dir, model_path, metadata_path)
    _record_backup_snapshot(artifact_dir, model_path, metadata_path)

    if deactivated_version:
        cand_meta_path = (artifact_dir / "candidates" / f"{deactivated_version}.json").resolve()
        if cand_meta_path.is_file():
            try:
                cmeta = json.loads(cand_meta_path.read_text(encoding="utf-8"))
                if isinstance(cmeta, dict):
                    cmeta["active"] = False
                    cmeta["deactivated"] = True
                    cmeta["deactivated_at_utc"] = datetime.now(timezone.utc).isoformat()
                    if reason:
                        cmeta["deactivation_reason"] = reason
                    tmp_cmeta = cand_meta_path.parent / f".{cand_meta_path.name}.{uuid.uuid4().hex}.tmp"
                    tmp_cmeta.write_text(json.dumps(cmeta, ensure_ascii=False, indent=2), encoding="utf-8")
                    os.replace(tmp_cmeta, cand_meta_path)
            except Exception:
                pass

    model_path.unlink(missing_ok=True)
    inactive_meta = {
        **active_metadata,
        "active": False,
        "deactivated": True,
        "deactivated_at_utc": datetime.now(timezone.utc).isoformat(),
    }
    if reason:
        inactive_meta["deactivation_reason"] = reason

    tmp_meta = metadata_path.parent / f".{metadata_path.name}.{uuid.uuid4().hex}.tmp"
    tmp_meta.write_text(json.dumps(inactive_meta, ensure_ascii=False, indent=2), encoding="utf-8")
    os.replace(tmp_meta, metadata_path)

    return {
        "deactivated": True,
        "deactivated_version": deactivated_version or active_metadata.get("model_version"),
        "active_model": None,
        "active_metadata": format_artifact_ref(metadata_path, base_dir),
    }


def verify_artifact_bundle(
    artifact_dir: Path,
    model_path: Path,
    metadata_path: Path,
    base_dir: Path,
    candidate_id: str | None = None,
    expected_checksum: str | None = None,
    expected_sector: str | None = None,
    expected_target: str | None = None,
) -> dict:
    if candidate_id is not None and candidate_id.strip() != "":
        safe_id = validate_version_id(candidate_id)
        candidate_dir = (artifact_dir / "candidates").resolve()
        cand_model = (candidate_dir / f"{safe_id}.joblib").resolve()
        cand_meta = (candidate_dir / f"{safe_id}.json").resolve()
        if not cand_model.is_relative_to(candidate_dir) or not cand_meta.is_relative_to(candidate_dir):
            raise HTTPException(status_code=422, detail="Format candidate_id tidak valid.")
        target_model, target_meta, allowed_dir = cand_model, cand_meta, candidate_dir
        if not cand_model.is_file() and model_path.is_file() and metadata_path.is_file():
            try:
                active_meta = json.loads(metadata_path.read_text(encoding="utf-8"))
            except (OSError, json.JSONDecodeError) as exc:
                raise ml_http_error(
                    503,
                    "ARTIFACT_INVALID",
                    "Metadata artefak aktif rusak atau tidak dapat dibaca.",
                ) from exc
            if isinstance(active_meta, dict) and str(active_meta.get("model_version") or "") == safe_id:
                target_model, target_meta, allowed_dir = model_path, metadata_path, artifact_dir.resolve()
    else:
        target_model, target_meta, allowed_dir = model_path, metadata_path, artifact_dir.resolve()

    _, metadata, actual_sha = verify_and_load_joblib_bundle(
        target_model,
        target_meta,
        allowed_dir=allowed_dir,
        expected_checksum=expected_checksum,
        expected_sector=expected_sector,
        expected_target=expected_target,
        missing_status=404,
        missing_detail="Artefak model yang diminta tidak ditemukan.",
        load_error_detail="Gagal memverifikasi deserialisasi artefak model.",
    )

    return {
        "available": True,
        "rejected": False,
        "checksum_valid": True,
        "compatible": True,
        "checksum": actual_sha,
        "model_version": metadata.get("model_version"),
        "artifact_path": format_artifact_ref(target_model, base_dir),
        "metadata": metadata,
    }


def _find_target_bundle_for_rollback(
    artifact_dir: Path,
    target_version: str,
) -> tuple[Path, Path, Path | None]:
    safe_target = validate_version_id(target_version)
    candidate_dir = (artifact_dir / "candidates").resolve()
    candidate_model = (candidate_dir / f"{safe_target}.joblib").resolve()
    candidate_metadata = (candidate_dir / f"{safe_target}.json").resolve()
    if candidate_model.is_file() and candidate_metadata.is_file():
        return candidate_model, candidate_metadata, None

    backup_dir = artifact_dir / "backups"
    if backup_dir.is_dir():
        backups = sorted(
            (p for p in backup_dir.iterdir() if p.is_dir()),
            key=lambda p: p.name,
            reverse=True,
        )
        for backup in backups:
            b_model = backup / "model.joblib"
            b_meta = backup / "metadata.json"
            if not b_model.is_file() or not b_meta.is_file():
                continue
            try:
                parsed = json.loads(b_meta.read_text(encoding="utf-8"))
            except Exception:
                continue
            if str(parsed.get("model_version") or "") == safe_target:
                return b_model, b_meta, backup

    raise HTTPException(
        status_code=404,
        detail=f"Artefak model versi '{safe_target}' untuk rollback tidak ditemukan.",
    )


def rollback_active_bundle(
    artifact_dir: Path,
    model_path: Path,
    metadata_path: Path,
    base_dir: Path,
    target_version: str | None = None,
    expected_checksum: str | None = None,
    expected_sector: str | None = None,
    expected_target: str | None = None,
) -> dict:
    current_active_version = archive_active_version_if_needed(artifact_dir, model_path, metadata_path)

    if target_version is not None and target_version.strip() != "":
        safe_target = validate_version_id(target_version)
        if current_active_version == safe_target and model_path.is_file() and metadata_path.is_file():
            current_sha = compute_file_sha256(model_path)
            if expected_checksum and current_sha != expected_checksum:
                raise HTTPException(
                    status_code=422,
                    detail="Checksum artefak aktif saat ini tidak cocok dengan checksum rollback.",
                )
            return {
                "active_version": safe_target,
                "checksum": current_sha,
                "already_active": True,
                "active_model": format_artifact_ref(model_path, base_dir),
                "active_metadata": format_artifact_ref(metadata_path, base_dir),
            }

        src_model, src_meta, _consumed_backup = _find_target_bundle_for_rollback(artifact_dir, safe_target)
        restored_metadata, verified_checksum = _validate_candidate_files(
            src_model,
            src_meta,
            expected_checksum=expected_checksum,
            expected_sector=expected_sector,
            expected_target=expected_target,
        )
        assert_not_fixture_artifact(restored_metadata, operation="rollback")
        _atomic_replace_bundle_pair(
            artifact_dir,
            src_model,
            model_path,
            metadata_path,
            restored_metadata,
            verified_checksum,
        )
        # Preserve replaced/historical backup & candidate artifacts on explicit version rollback.

        _write_rollback_state(artifact_dir, {
            "last_rollback_from": current_active_version,
            "last_rollback_to": restored_metadata.get("model_version") or safe_target,
            "checksum": verified_checksum,
            "rolled_back_at": datetime.now(timezone.utc).isoformat(),
        })
        return {
            "active_version": restored_metadata.get("model_version") or safe_target,
            "checksum": verified_checksum,
            "already_active": False,
            "active_model": format_artifact_ref(model_path, base_dir),
            "active_metadata": format_artifact_ref(metadata_path, base_dir),
        }

    backup_dir = artifact_dir / "backups"
    backups = (
        sorted(
            (path for path in backup_dir.iterdir() if path.is_dir()),
            key=lambda path: path.name,
            reverse=True,
        )
        if backup_dir.is_dir()
        else []
    )

    if not backups:
        state = _read_rollback_state(artifact_dir)
        last_to = state.get("last_rollback_to")
        if last_to and current_active_version == last_to and model_path.is_file():
            return {
                "active_version": last_to,
                "checksum": compute_file_sha256(model_path),
                "already_active": True,
                "active_model": format_artifact_ref(model_path, base_dir),
                "active_metadata": format_artifact_ref(metadata_path, base_dir),
            }
        raise HTTPException(status_code=404, detail="Tidak ada backup model untuk rollback.")

    chosen_backup: Path | None = None
    for candidate_backup in backups:
        b_meta = candidate_backup / "metadata.json"
        if not b_meta.is_file():
            continue
        try:
            meta_obj = json.loads(b_meta.read_text(encoding="utf-8"))
        except Exception:
            continue
        b_version = str(meta_obj.get("model_version") or "").strip()
        if current_active_version and b_version == current_active_version:
            continue
        chosen_backup = candidate_backup
        break

    if chosen_backup is None:
        chosen_backup = backups[0]

    backup_model = chosen_backup / "model.joblib"
    backup_metadata = chosen_backup / "metadata.json"
    restored_metadata, verified_checksum = _validate_candidate_files(
        backup_model,
        backup_metadata,
        expected_checksum=expected_checksum,
        expected_sector=expected_sector,
        expected_target=expected_target,
    )
    assert_not_fixture_artifact(restored_metadata, operation="rollback")

    _atomic_replace_bundle_pair(
        artifact_dir,
        backup_model,
        model_path,
        metadata_path,
        restored_metadata,
        verified_checksum,
    )

    restored_version = restored_metadata.get("model_version")
    shutil.rmtree(chosen_backup, ignore_errors=True)
    if restored_version:
        for dup in list(backups):
            if dup == chosen_backup or not dup.is_dir():
                continue
            try:
                dup_meta = json.loads((dup / "metadata.json").read_text(encoding="utf-8"))
                if dup_meta.get("model_version") == restored_version:
                    shutil.rmtree(dup, ignore_errors=True)
            except Exception:
                continue

    _write_rollback_state(artifact_dir, {
        "last_rollback_from": current_active_version,
        "last_rollback_to": restored_version,
        "checksum": verified_checksum,
        "rolled_back_at": datetime.now(timezone.utc).isoformat(),
    })

    return {
        "active_version": restored_version,
        "checksum": verified_checksum,
        "already_active": False,
        "active_model": format_artifact_ref(model_path, base_dir),
        "active_metadata": format_artifact_ref(metadata_path, base_dir),
    }


def collect_dependency_versions(extra: dict[str, str] | None = None) -> dict[str, str]:
    """Capture ML runtime dependency versions into candidate artifact metadata for reproducibility."""
    import platform
    import sklearn

    versions = {
        "python": platform.python_version(),
        "scikit_learn": str(getattr(sklearn, "__version__", "unknown")),
        "pandas": str(getattr(pd, "__version__", "unknown")),
        "numpy": str(getattr(np, "__version__", "unknown")),
        "joblib": str(getattr(joblib, "__version__", "unknown")),
    }
    if extra:
        versions.update(extra)
    return versions


def verify_bundle_metadata(
    metadata: dict,
    expected_sector: str,
    expected_target: str,
    expected_algorithm: str | None = None,
) -> None:
    meta_target = metadata.get("target_code") or metadata.get("target")
    if metadata.get("sector") != expected_sector or meta_target != expected_target:
        raise ml_http_error(
            422,
            "INCOMPATIBLE_MODEL",
            f"Artefak model tidak kompatibel dengan sektor '{expected_sector}' dan target '{expected_target}'.",
            canonical_code="TARGET_SECTOR_MISMATCH",
        )
    if expected_algorithm and metadata.get("algorithm") and metadata.get("algorithm") != expected_algorithm:
        raise ml_http_error(
            422,
            "INCOMPATIBLE_MODEL",
            f"Algoritma model '{metadata.get('algorithm')}' tidak kompatibel dengan '{expected_algorithm}'.",
            canonical_code="ARTIFACT_INVALID",
        )


def neutralize_cluster_profile(
    profile: dict | None,
    cluster_id: int,
    label_prefix: str,
) -> tuple[str, str, dict | None]:
    cluster_name = f"{label_prefix} (Klaster {cluster_id + 1})"
    if not isinstance(profile, dict):
        return cluster_name, "Lihat nilai centroid tiap fitur", None

    standardized_centroid = profile.get("standardized_centroid")
    dominant_feature = None
    if isinstance(standardized_centroid, dict):
        numeric_values = {
            str(feature): float(value)
            for feature, value in standardized_centroid.items()
            if isinstance(value, (int, float)) and np.isfinite(value)
        }
        if numeric_values:
            dominant_feature = max(
                numeric_values,
                key=lambda feature: abs(numeric_values[feature]),
            )

    interpretation_label = (
        f"Centroid paling berbeda pada {dominant_feature}"
        if dominant_feature
        else "Lihat nilai centroid tiap fitur"
    )
    normalized_profile = {
        **profile,
        "cluster_name": cluster_name,
        "interpretation_label": interpretation_label,
        "interpretation_note": (
            "Nomor cluster hanya identitas kelompok, bukan peringkat kesejahteraan atau risiko. "
            "Interpretasi mengacu pada nilai centroid tiap fitur."
        ),
    }
    return cluster_name, interpretation_label, normalized_profile


def evaluate_kmeans_clustering(
    dataframe: pd.DataFrame,
    selected_features: list[str],
    transformed: np.ndarray,
    labels: np.ndarray,
    inertia: float,
    pipeline_factory,
    feature_array: np.ndarray,
    n_clusters: int,
    label_prefix: str = "Kategori",
    cluster_centers_standardized: np.ndarray | None = None,
    dataset_classification: str | None = None,
) -> dict:
    """Compute standardized K-Means evaluation metrics, dual-scale centroids, assignments, and stability."""
    return _core_evaluate_clustering_metrics(
        dataframe=dataframe,
        selected_features=selected_features,
        transformed=transformed,
        labels=labels,
        inertia=inertia,
        pipeline_factory=pipeline_factory,
        feature_array=feature_array,
        n_clusters=n_clusters,
        label_prefix=label_prefix,
        cluster_centers_standardized=cluster_centers_standardized,
        dataset_classification=dataset_classification,
    )


def evaluate_kmeans_k_candidates(
    pipeline_factory,
    feature_array: np.ndarray,
    k_range: range,
    cancel_check=None,
) -> list[dict]:
    """Evaluate candidate K values (e.g. 2..6) without auto-selecting production model from a single metric."""
    from sklearn.metrics import (
        calinski_harabasz_score,
        davies_bouldin_score,
        silhouette_score,
    )

    results: list[dict] = []
    n_samples = len(feature_array)
    for k in k_range:
        if cancel_check is not None:
            cancel_check()
        if k < 2 or k >= n_samples:
            results.append({
                "k": int(k),
                "valid": False,
                "inertia": None,
                "silhouette_score": None,
                "davies_bouldin_index": None,
                "calinski_harabasz_score": None,
                "note": f"K={k} membutuhkan jumlah sampel > {k} (tersedia {n_samples}).",
            })
            continue

        candidate_pipe = pipeline_factory(n_clusters=k)
        cand_labels = candidate_pipe.fit_predict(feature_array)
        unique_k = len(set(cand_labels.tolist()))
        if unique_k < 2:
            results.append({
                "k": int(k),
                "valid": False,
                "inertia": round(float(candidate_pipe.named_steps["kmeans"].inertia_), 4),
                "silhouette_score": None,
                "davies_bouldin_index": None,
                "calinski_harabasz_score": None,
                "note": "Hanya membentuk < 2 klaster unik.",
            })
            continue

        cand_transformed = candidate_pipe[:-1].transform(feature_array)
        results.append({
            "k": int(k),
            "valid": True,
            "inertia": round(float(candidate_pipe.named_steps["kmeans"].inertia_), 4),
            "silhouette_score": round(float(silhouette_score(cand_transformed, cand_labels)), 4),
            "davies_bouldin_index": round(float(davies_bouldin_score(cand_transformed, cand_labels)), 4),
            "calinski_harabasz_score": round(float(calinski_harabasz_score(cand_transformed, cand_labels)), 4),
            "note": None,
        })
    return results


def compute_multiclass_brier_score(y_true: np.ndarray, y_prob: np.ndarray, n_classes: int) -> float | None:
    """Compute multiclass/binary Brier score calibration metric without external calibration dependencies."""
    if len(y_true) == 0 or y_prob.shape[1] != n_classes:
        return None
    one_hot = np.eye(n_classes, dtype=float)[y_true]
    brier = float(np.mean(np.sum((y_prob - one_hot) ** 2, axis=1)))
    return round(brier, 4)


def apply_training_contract_metadata(
    metadata: dict,
    req: object,
    target_code: str,
    *,
    execution_duration_ms: float | None = None,
    diagnostics: dict | None = None,
    warnings: list[str] | None = None,
) -> dict:
    """Stamp standardized 7C training & artifact provenance fields onto candidate metadata."""
    spec = CANONICAL_PIPELINE_REGISTRY.get(target_code, {})
    pipeline_version = getattr(req, "pipeline_version", None) or spec.get("pipeline_version") or "2.1.0"
    seed = getattr(req, "random_seed", None)
    if seed is None:
        seed = getattr(req, "random_state", None)

    enriched = dict(metadata)
    resolved_target = getattr(req, "target_code", None) or target_code
    resolved_sector = getattr(req, "sector", None) or enriched.get("sector") or spec.get("sector")
    enriched["target_code"] = resolved_target
    enriched["target_id"] = resolved_target
    enriched["sector"] = resolved_sector
    enriched["sector_id"] = resolved_sector
    enriched["pipeline_version"] = str(pipeline_version)
    enriched["dataset_id"] = getattr(req, "dataset_id", None)
    enriched["dataset_version_id"] = getattr(req, "dataset_version_id", None)
    enriched["dataset_checksum"] = getattr(req, "dataset_checksum", None) or enriched.get("dataset_checksum")
    enriched["training_job_id"] = getattr(req, "training_job_id", None) or enriched.get("model_version")
    enriched["requested_by"] = getattr(req, "requested_by", None)
    actual_features = enriched.get("features")
    resolved_request_id = getattr(req, "request_id", None) or getattr(req, "job_uuid", None)
    enriched["request_id"] = getattr(req, "request_id", None)
    enriched["correlation_id"] = resolved_request_id
    enriched["feature_schema"] = (
        actual_features
        if isinstance(actual_features, list) and len(actual_features) > 0
        else getattr(req, "feature_schema", None)
    )
    target_schema_val = getattr(req, "target_schema", None)
    if target_schema_val is not None:
        enriched["target_schema"] = target_schema_val
    elif enriched.get("target_column"):
        enriched["target_schema"] = {"target_column": enriched.get("target_column"), "task_type": enriched.get("task_type")}

    ds_class = getattr(req, "dataset_classification", None)
    ds_prov = getattr(req, "dataset_provenance", None)
    if isinstance(target_schema_val, dict):
        ds_class = ds_class or target_schema_val.get("dataset_classification")
        ds_prov = ds_prov or target_schema_val.get("provenance")
    if ds_class:
        enriched["dataset_classification"] = ds_class
    enriched["provenance_classification"] = str(ds_class).strip().upper() if ds_class else None
    if isinstance(ds_prov, dict):
        enriched["dataset_provenance"] = ds_prov
    enriched["hyperparameters"] = getattr(req, "hyperparameters", None) or enriched.get("parameters")
    enriched["training_configuration"] = dict(enriched.get("parameters") or enriched.get("hyperparameters") or {})
    enriched["training_timestamp"] = enriched.get("trained_at_utc") or datetime.now(timezone.utc).isoformat()
    metrics_dict = enriched.get("metrics") if isinstance(enriched.get("metrics"), dict) else {}
    enriched["evaluation_metrics"] = metrics_dict
    if "evaluation_split" not in enriched:
        if isinstance(metrics_dict.get("evaluation_split"), dict):
            enriched["evaluation_split"] = metrics_dict["evaluation_split"]
        else:
            enriched["evaluation_split"] = {
                "split_strategy": metrics_dict.get("split_strategy") or metrics_dict.get("validation_method"),
                "train_samples": metrics_dict.get("train_samples") or enriched.get("jumlah_wilayah"),
                "test_samples": metrics_dict.get("test_samples") or 0,
            }
    enriched["request_fingerprint"] = training_request_fingerprint(req)
    enriched["random_seed"] = seed
    enriched["reproducibility"] = {
        "random_seed": seed,
        "deterministic_pipeline": seed is not None,
    }
    enriched["validation_status"] = (
        "TEST_FIXTURE_ONLY"
        if str(ds_class or "").strip().upper() in FIXTURE_PROVENANCE_CLASSIFICATIONS
        else "CANDIDATE_PENDING_GOVERNANCE"
    )
    if diagnostics is not None:
        enriched["diagnostics"] = diagnostics
    enriched["warnings"] = list(warnings or enriched.get("warnings") or [])
    if execution_duration_ms is not None:
        enriched["training_duration_ms"] = round(float(execution_duration_ms), 2)
    return enriched


def build_unified_training_response(
    saved: dict,
    metadata: dict,
    req: object,
    *,
    framework: str,
    parameters: dict,
    metrics: dict,
    diagnostics: dict | None = None,
    warnings: list[str] | None = None,
    execution_duration_ms: float | None = None,
) -> dict:
    """Build backward-compatible training response carrying full 7C-1 unified contract envelope."""
    resolved_warnings = list(warnings or metadata.get("warnings") or [])
    resolved_diag = diagnostics if diagnostics is not None else (metadata.get("diagnostics") or {})
    meta_copy = {**metadata, "checksum": saved["checksum"], "artifact_sha256": saved["checksum"]}
    duration_val = (
        round(float(execution_duration_ms), 2)
        if execution_duration_ms is not None
        else metadata.get("training_duration_ms")
    )

    return {
        "status": "success",
        "data": {
            **saved,
            "sector": metadata.get("sector"),
            "target": metadata.get("target") or metadata.get("target_code"),
            "algorithm": metadata.get("algorithm") or framework,
            "task_type": metadata.get("task_type"),
            "framework": framework,
            "parameters": parameters,
            "metrics": metrics,
            "training_job_id": metadata.get("training_job_id") or saved["candidate_id"],
            "target_code": metadata.get("target_code") or metadata.get("target"),
            "pipeline_version": metadata.get("pipeline_version"),
            "status": "COMPLETED",
            "diagnostics": resolved_diag,
            "artifact_checksum": saved["checksum"],
            "artifact_metadata": meta_copy,
            "dataset_provenance": {
                "dataset_id": metadata.get("dataset_id"),
                "dataset_version_id": metadata.get("dataset_version_id"),
                "dataset_checksum": metadata.get("dataset_checksum"),
                "dataset_classification": metadata.get("dataset_classification"),
                **(
                    metadata.get("dataset_provenance")
                    if isinstance(metadata.get("dataset_provenance"), dict)
                    else {}
                ),
            },
            "library_versions": metadata.get("dependency_versions"),
            "dependency_versions": metadata.get("dependency_versions"),
            "execution_duration": duration_val,
            "training_duration_ms": duration_val,
            "warnings": resolved_warnings,
            "errors": [],
        },
    }


def find_idempotent_candidate_response(
    artifact_dir: Path,
    base_dir: Path,
    job_uuid: str,
    req: object,
    *,
    framework: str,
) -> dict | None:
    """Return a verified identical candidate or reject a conflicting reuse of its job UUID."""
    safe_uuid = validate_job_uuid(job_uuid)
    candidate_dir = (artifact_dir / "candidates").resolve()
    artifact_path = (candidate_dir / f"{safe_uuid}.joblib").resolve()
    metadata_path = (candidate_dir / f"{safe_uuid}.json").resolve()
    if not artifact_path.exists() and not metadata_path.exists():
        return None
    if not artifact_path.is_file() or not metadata_path.is_file():
        raise HTTPException(
            status_code=409,
            detail="Candidate training parsial ditemukan; job_uuid tidak boleh digunakan ulang.",
        )

    try:
        metadata = json.loads(metadata_path.read_text(encoding="utf-8"))
        if not isinstance(metadata, dict):
            raise ValueError("Invalid candidate metadata.")
        if metadata.get("rejected") is True:
            raise HTTPException(status_code=409, detail="Candidate yang ditolak tidak dapat dipakai untuk retry.")
        actual_checksum = compute_file_sha256(artifact_path)
        stored_checksum = str(metadata.get("checksum") or "").lower()
        if not stored_checksum or actual_checksum != stored_checksum:
            raise HTTPException(status_code=503, detail="Checksum candidate yang tersimpan tidak cocok.")
    except HTTPException:
        raise
    except Exception:
        raise HTTPException(status_code=503, detail="Metadata candidate yang tersimpan tidak dapat diverifikasi.")

    req_dataset_checksum = getattr(req, "dataset_checksum", None)
    meta_dataset_checksum = metadata.get("dataset_checksum")
    if req_dataset_checksum and str(req_dataset_checksum) != str(meta_dataset_checksum or ""):
        raise HTTPException(
            status_code=409,
            detail="Konflik idempotency: job_uuid yang sama sudah pernah dilatih dengan checksum dataset berbeda.",
        )
    if metadata.get("request_fingerprint") != training_request_fingerprint(req):
        raise HTTPException(
            status_code=409,
            detail="Konflik idempotency: job_uuid yang sama digunakan dengan payload training berbeda.",
        )

    saved = {
        "candidate_id": safe_uuid,
        "artifact_path": format_artifact_ref(artifact_path, base_dir),
        "metadata_path": format_artifact_ref(metadata_path, base_dir),
        "checksum": actual_checksum,
    }
    response = build_unified_training_response(
        saved,
        metadata,
        req,
        framework=framework,
        parameters=dict(metadata.get("parameters") or {}),
        metrics=dict(metadata.get("metrics") or {}),
        diagnostics=metadata.get("diagnostics"),
        warnings=list(metadata.get("warnings") or []),
        execution_duration_ms=metadata.get("training_duration_ms"),
    )
    response["data"]["idempotent_replay"] = True
    return response

