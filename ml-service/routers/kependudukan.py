from functools import lru_cache
from pathlib import Path
import json
import hashlib
import os
import re
import time
import uuid
import shutil
from datetime import datetime, timezone
from typing import Literal

import joblib
import numpy as np
import pandas as pd

from fastapi import APIRouter, HTTPException
from fastapi.responses import JSONResponse
from pydantic import BaseModel, ConfigDict, Field
from sklearn.pipeline import Pipeline
from sklearn.cluster import KMeans
from sklearn.compose import ColumnTransformer
from sklearn.preprocessing import FunctionTransformer, StandardScaler
from sklearn.metrics import (
    silhouette_score,
    davies_bouldin_score,
    calinski_harabasz_score,
    mean_absolute_error,
    mean_squared_error,
)

from core.errors import ml_http_error
from core.evaluation import evaluate_forecasting_metrics
from core.preprocessing import detect_pii_in_dataframe, validate_input_rows
from routers._artifact_utils import (
    CandidateActivateBody,
    DeactivateRequestBody,
    RollbackRequestBody,
    UnifiedTrainingContractMixin,
    VerifyArtifactBody,
    activate_candidate_bundle,
    apply_training_contract_metadata,
    build_unified_training_response,
    clean_categorical_series,
    coerce_strict_numeric_series,
    collect_dependency_versions,
    deactivate_active_bundle,
    evaluate_kmeans_clustering,
    evaluate_kmeans_k_candidates,
    find_idempotent_candidate_response,
    load_active_bundle,
    load_version_bundle,
    neutralize_cluster_profile,
    resolve_artifact_paths,
    rollback_active_bundle,
    save_candidate_bundle,
    validate_job_uuid,
    validate_version_id,
    validate_unified_training_contract,
    verify_and_load_joblib_bundle,
    verify_artifact_bundle,
    verify_bundle_metadata,
)
from routers.training_control import ensure_not_cancelled, record_job_stage


router = APIRouter(tags=["Kependudukan"])

# ============================================================
# KONFIGURASI
# ============================================================

APP_DIR = Path(__file__).resolve().parents[1]
BASE_DIR, _ARTIFACT_ROOT = resolve_artifact_paths(APP_DIR)
ARTIFACT_DIR = _ARTIFACT_ROOT / "kependudukan"

MODEL_PATH = ARTIFACT_DIR / "kmeans_kependudukan_bps_2024.joblib"
METADATA_PATH = ARTIFACT_DIR / "metadata_bps_2024.json"

EXPECTED_FEATURES = [
    "jumlah_penduduk",
    "kepadatan_penduduk_per_km2",
    "laju_pertumbuhan_penduduk_persen",
]


# ============================================================
# REQUEST SCHEMA
# ============================================================

class KependudukanRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    jumlah_penduduk: float = Field(
        gt=0,
        description="Jumlah penduduk dalam jiwa",
        examples=[265019],
    )

    kepadatan_penduduk_per_km2: float = Field(
        gt=0,
        description="Kepadatan penduduk dalam jiwa per km persegi",
        examples=[4319],
    )

    laju_pertumbuhan_penduduk_persen: float = Field(
        gt=-100,
        description="Laju pertumbuhan penduduk dalam persen",
        examples=[1.16],
    )


# ============================================================
# LOAD MODEL
# ============================================================

@lru_cache(maxsize=1)
def load_model():
    pipeline, metadata, _ = verify_and_load_joblib_bundle(
        MODEL_PATH,
        METADATA_PATH,
        allowed_dir=ARTIFACT_DIR,
        allow_fixture_provenance=False,
        missing_status=503,
        missing_detail="Artifact model BPS kependudukan 2024 belum tersedia.",
        load_error_detail="Gagal memuat artifact model kependudukan.",
    )

    if metadata.get("deactivated") is True or metadata.get("active") is False:
        raise ml_http_error(
            503,
            "MODEL_NOT_ACTIVE",
            "Model kependudukan sedang dinonaktifkan dan tidak dapat melayani inferensi.",
        )

    meta_sector = str(metadata.get("sector") or "").strip().lower()
    meta_target = str(metadata.get("target") or "").strip().lower()
    if meta_sector and meta_sector != "kependudukan":
        raise ml_http_error(
            503,
            "TARGET_SECTOR_MISMATCH",
            "Artefak model aktif tidak cocok dengan sektor kependudukan.",
        )
    if meta_target and meta_target != "population_cluster":
        raise ml_http_error(
            503,
            "TARGET_SECTOR_MISMATCH",
            "Artefak model aktif tidak cocok dengan target population_cluster.",
        )

    if not isinstance(pipeline, Pipeline):
        raise HTTPException(
            status_code=503,
            detail="Format artifact bukan Scikit-learn Pipeline.",
        )

    if list(pipeline.named_steps.keys()) != [
        "transform",
        "scaler",
        "kmeans",
    ]:
        raise HTTPException(
            status_code=503,
            detail="Struktur preprocessing Pipeline tidak sesuai.",
        )

    if metadata.get("features") != EXPECTED_FEATURES:
        raise HTTPException(
            status_code=503,
            detail="Daftar fitur model tidak sesuai.",
        )

    preprocessing = metadata.get("preprocessing", {})

    if preprocessing.get("log1p_features") != EXPECTED_FEATURES[:2]:
        raise HTTPException(
            status_code=503,
            detail="Konfigurasi transformasi log1p tidak sesuai.",
        )

    if not preprocessing.get("standard_scaler"):
        raise HTTPException(
            status_code=503,
            detail="StandardScaler tidak tercatat pada metadata.",
        )

    model = pipeline.named_steps["kmeans"]

    if model.n_clusters != metadata.get("jumlah_cluster"):
        raise HTTPException(
            status_code=503,
            detail="Jumlah cluster model dan metadata tidak sesuai.",
        )

    if model.n_clusters < 2 or model.n_clusters > 6:
        raise HTTPException(
            status_code=503,
            detail="Jumlah cluster model kependudukan harus berada di rentang 2 hingga 6.",
        )

    return pipeline, metadata


# ============================================================
# CLUSTERING ENDPOINT
# ============================================================

@router.post("/cluster")
def cluster_population(data: KependudukanRequest):
    pipeline, metadata = load_model()

    try:
        features = np.array(
            [[
                data.jumlah_penduduk,
                data.kepadatan_penduduk_per_km2,
                data.laju_pertumbuhan_penduduk_persen,
            ]],
            dtype=float,
        )

        if not np.isfinite(features).all():
            raise HTTPException(
                status_code=422,
                detail="Seluruh fitur harus berupa angka yang valid.",
            )

        # Preprocessing dan prediksi dilakukan oleh Pipeline.
        cluster_id = int(pipeline.predict(features)[0])

        # Transformasi fitur menggunakan tahap preprocessing
        # yang sama dengan proses training.
        transformed = pipeline[:-1].transform(features)

        model = pipeline.named_steps["kmeans"]
        centroid = model.cluster_centers_[cluster_id]

        distance = float(
            np.linalg.norm(transformed[0] - centroid)
        )

        profiles = metadata.get("cluster_profiles") or metadata.get("metrics", {}).get("cluster_profiles") or []

        profile = next(
            (
                item
                for item in profiles
                if item.get("cluster_id") == cluster_id
            ),
            None,
        )

        evaluation = metadata.get("evaluation") or metadata.get("metrics") or {}
        cluster_name, interpretation_label, cluster_profile = neutralize_cluster_profile(
            profile if isinstance(profile, dict) else None,
            cluster_id,
            "Klaster Kependudukan",
        )

        return {
            "status": "success",
            "data": {
                "cluster_id": cluster_id,
                "cluster_name": cluster_name,
                "interpretation_label": interpretation_label,
                "centroid_distance": round(distance, 6),
                "cluster_profile": cluster_profile,
                "input": {
                    "jumlah_penduduk": data.jumlah_penduduk,
                    "kepadatan_penduduk_per_km2": (
                        data.kepadatan_penduduk_per_km2
                    ),
                    "laju_pertumbuhan_penduduk_persen": (
                        data.laju_pertumbuhan_penduduk_persen
                    ),
                },
                "model": {
                    "name": metadata.get("model", "KMeans"),
                    "version": metadata.get("model_version"),
                    "source": metadata.get("source"),
                    "tahun_data": metadata.get("tahun_data"),
                    "jumlah_wilayah": metadata.get("jumlah_wilayah"),
                    "n_clusters": model.n_clusters,
                    "features": metadata["features"],
                    "preprocessing": metadata.get("preprocessing", {}),
                    "evaluation": {
                        "silhouette_score": evaluation.get(
                            "silhouette_score"
                        ),
                        "davies_bouldin_index": evaluation.get(
                            "davies_bouldin_index"
                        ),
                        "calinski_harabasz_score": evaluation.get(
                            "calinski_harabasz_score"
                        ),
                        "mean_ari": (
                            evaluation.get("mean_ari")
                            if evaluation.get("mean_ari") is not None
                            else evaluation.get("stability", {}).get("mean_ari")
                        ),
                    },
                },
            },
        }

    except HTTPException:
        raise

    except Exception:
        raise ml_http_error(
            500,
            "INFERENCE_FAILED",
            "Terjadi kesalahan saat melakukan clustering kependudukan.",
        )


@router.post("/cluster-all")
def cluster_all_population():
    pipeline, metadata = load_model()

    raw_path = (
        APP_DIR
        / "data"
        / "raw"
        / "kependudukan"
        / "bps-kependudukan-2024.csv"
    )

    if not raw_path.is_file():
        raise HTTPException(
            status_code=503,
            detail="Dataset sumber kependudukan BPS 2024 belum tersedia.",
        )

    try:
        import pandas as pd

        data = pd.read_csv(raw_path)
        required = {
            "kode_wilayah",
            "nama_wilayah",
            "jumlah_penduduk",
            "kepadatan_penduduk_per_km2",
            "laju_pertumbuhan_penduduk_persen",
        }

        if not required.issubset(data.columns):
            raise HTTPException(
                status_code=503,
                detail="Format dataset kependudukan BPS tidak sesuai.",
            )

        features = data[
            [
                "jumlah_penduduk",
                "kepadatan_penduduk_per_km2",
                "laju_pertumbuhan_penduduk_persen",
            ]
        ].to_numpy(dtype=float)

        cluster_ids = pipeline.predict(features).astype(int)

        rows = []
        for index, row in data.iterrows():
            rows.append({
                "kode_wilayah": str(row["kode_wilayah"]),
                "nama_wilayah": str(row["nama_wilayah"]),
                "tahun": 2024,
                "jumlah_penduduk": int(row["jumlah_penduduk"]),
                "kepadatan_penduduk_per_km2": float(
                    row["kepadatan_penduduk_per_km2"]
                ),
                "laju_pertumbuhan_penduduk_persen": float(
                    row["laju_pertumbuhan_penduduk_persen"]
                ),
                "cluster_id": int(cluster_ids[index]),
            })

        return {
            "status": "success",
            "data": {
                "tahun": 2024,
                "jumlah_wilayah": len(rows),
                "jumlah_cluster": metadata["jumlah_cluster"],
                "model": metadata,
                "rows": rows,
            },
        }

    except HTTPException:
        raise
    except Exception:
        raise HTTPException(
            status_code=500,
            detail="Gagal melakukan clustering seluruh wilayah kependudukan.",
        )


class KependudukanTrainingRequest(UnifiedTrainingContractMixin):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    tahun: int = Field(default=2024, ge=1900, le=2100)
    rows: list[dict]
    dataset_checksum: str | None = None
    n_clusters: int = Field(default=3, ge=2, le=6)
    init: Literal["k-means++", "random"] = "k-means++"
    n_init: int = Field(default=50, ge=10, le=100)
    max_iter: int = Field(default=300, ge=100, le=1000)
    random_state: int = Field(default=42, ge=0, le=999999)
    use_standard_scaler: Literal[True] = True
    evaluate_k_candidates: bool = False


class KependudukanVersionRequest(KependudukanRequest):
    model_config = ConfigDict(extra="forbid")
    candidate_id: str


def load_population_model_version(candidate_id: str) -> tuple[Pipeline, dict]:
    safe_id = validate_version_id(candidate_id)
    candidate_dir = (ARTIFACT_DIR / "candidates").resolve()
    candidate_model = (candidate_dir / f"{safe_id}.joblib").resolve()
    candidate_metadata = (candidate_dir / f"{safe_id}.json").resolve()

    if not candidate_model.is_relative_to(candidate_dir) or not candidate_metadata.is_relative_to(candidate_dir):
        raise HTTPException(status_code=422, detail="Format candidate_id tidak valid.")

    if candidate_model.is_file() and candidate_metadata.is_file():
        pipeline, metadata, _ = verify_and_load_joblib_bundle(
            candidate_model,
            candidate_metadata,
            allowed_dir=candidate_dir,
            missing_status=404,
            missing_detail="Versi model kependudukan pada job tidak tersedia.",
            load_error_detail="Gagal memuat artifact model kependudukan versi job.",
        )
        if metadata.get("rejected") is True:
            raise HTTPException(status_code=422, detail="Versi artefak kependudukan telah ditolak (rejected).")
        if metadata.get("deactivated") is True:
            raise HTTPException(status_code=422, detail="Versi artefak kependudukan telah dinonaktifkan.")
        if metadata.get("sector") or metadata.get("target"):
            verify_bundle_metadata(metadata, "kependudukan", "population_cluster")

        if not isinstance(pipeline, Pipeline):
            raise HTTPException(status_code=503, detail="Format artifact candidate tidak valid.")

        return pipeline, metadata

    pipeline, metadata = load_model()
    active_version = str(metadata.get("model_version") or "")
    if active_version != safe_id:
        raise HTTPException(
            status_code=404,
            detail="Versi model kependudukan pada job tidak tersedia.",
        )
    return pipeline, metadata


@router.post("/cluster-by-version")
def cluster_population_by_version(data: KependudukanVersionRequest):
    pipeline, metadata = load_population_model_version(data.candidate_id)

    try:
        features = np.array(
            [[
                data.jumlah_penduduk,
                data.kepadatan_penduduk_per_km2,
                data.laju_pertumbuhan_penduduk_persen,
            ]],
            dtype=float,
        )
        if not np.isfinite(features).all():
            raise HTTPException(status_code=422, detail="Seluruh fitur harus berupa angka yang valid.")

        cluster_id = int(pipeline.predict(features)[0])
        transformed = pipeline[:-1].transform(features)
        model = pipeline.named_steps["kmeans"]
        distance = float(
            np.linalg.norm(transformed[0] - model.cluster_centers_[cluster_id])
        )
        profiles = metadata.get("cluster_profiles") or metadata.get("metrics", {}).get("cluster_profiles") or []
        profile = next(
            (
                item
                for item in profiles
                if isinstance(item, dict) and item.get("cluster_id") == cluster_id
            ),
            None,
        )
        cluster_name, interpretation_label, cluster_profile = neutralize_cluster_profile(
            profile,
            cluster_id,
            "Klaster Kependudukan",
        )

        return {
            "status": "success",
            "data": {
                "cluster_id": cluster_id,
                "cluster_name": cluster_name,
                "interpretation_label": interpretation_label,
                "cluster_profile": cluster_profile,
                "centroid_distance": round(distance, 6),
                "model": {
                    "version": str(metadata.get("model_version") or data.candidate_id),
                },
            },
        }
    except HTTPException:
        raise
    except Exception:
        raise ml_http_error(
            500,
            "INFERENCE_FAILED",
            "Terjadi kesalahan saat clustering kependudukan versi job.",
        )


@router.post("/train")
def train_population_model(data: KependudukanTrainingRequest):
    t_start = time.monotonic()
    safe_uuid = validate_job_uuid(data.job_uuid)
    validate_unified_training_contract(
        data,
        expected_sector="kependudukan",
        expected_target="population_cluster",
        expected_algorithm="K-Means",
        expected_task_type="clustering",
    )
    replayed = find_idempotent_candidate_response(
        ARTIFACT_DIR,
        BASE_DIR,
        safe_uuid,
        data,
        framework="scikit-learn",
    )
    if replayed is not None:
        return replayed

    ensure_not_cancelled(safe_uuid)
    record_job_stage(safe_uuid, "REQUESTED", {"sector": "kependudukan", "target": "population_cluster"})
    record_job_stage(safe_uuid, "VALIDATING", {"sector": "kependudukan", "target": "population_cluster"})

    dataframe = validate_input_rows(data.rows, context="training kependudukan")
    pii_report = detect_pii_in_dataframe(dataframe)
    rows_received = int(len(dataframe))
    required = {
        "kode_wilayah",
        "nama_wilayah",
        *EXPECTED_FEATURES,
    }

    missing = sorted(required.difference(dataframe.columns))
    if missing:
        record_job_stage(safe_uuid, "FAILED", {"error_code": "INVALID_TRAINING_SCHEMA"})
        raise HTTPException(
            status_code=422,
            detail={
                "code": "INVALID_TRAINING_SCHEMA",
                "missing_columns": missing,
            },
        )

    if len(dataframe) < 3:
        record_job_stage(safe_uuid, "FAILED", {"error_code": "INSUFFICIENT_OBSERVATIONS"})
        raise HTTPException(
            status_code=422,
            detail="Training K-Means membutuhkan minimal 3 wilayah.",
        )

    for text_col in ("kode_wilayah", "nama_wilayah"):
        cleaned_text = clean_categorical_series(dataframe[text_col])
        if (cleaned_text == "").any():
            record_job_stage(safe_uuid, "FAILED", {"error_code": "MISSING_REGION_IDENTIFIER"})
            raise HTTPException(
                status_code=422,
                detail=f"Kolom wajib '{text_col}' tidak boleh kosong.",
            )
        dataframe[text_col] = cleaned_text

    duplicate_codes = dataframe[dataframe["kode_wilayah"].duplicated()]["kode_wilayah"].tolist()
    if duplicate_codes:
        record_job_stage(safe_uuid, "FAILED", {"error_code": "DUPLICATE_REGION_CODE"})
        raise HTTPException(
            status_code=422,
            detail=f"Terdapat duplikasi kode_wilayah pada dataset kependudukan: {', '.join(duplicate_codes[:5])}.",
        )

    features = pd.DataFrame({
        col: coerce_strict_numeric_series(dataframe[col])
        for col in EXPECTED_FEATURES
    })

    if features.isnull().any().any():
        record_job_stage(safe_uuid, "FAILED", {"error_code": "MISSING_OR_NON_NUMERIC_FEATURES"})
        raise HTTPException(
            status_code=422,
            detail="Fitur training harus berupa angka tanpa nilai kosong.",
        )

    feature_array = features.to_numpy(dtype=float)
    if not np.isfinite(feature_array).all():
        record_job_stage(safe_uuid, "FAILED", {"error_code": "NON_FINITE_FEATURES"})
        raise HTTPException(
            status_code=422,
            detail="Fitur training mengandung nilai non-finite.",
        )

    for col in EXPECTED_FEATURES:
        dataframe[col] = features[col].astype(float)

    if len(feature_array) <= data.n_clusters:
        record_job_stage(safe_uuid, "FAILED", {"error_code": "INVALID_CLUSTER_CONFIGURATION"})
        raise HTTPException(
            status_code=422,
            detail=f"Jumlah wilayah ({len(feature_array)}) harus lebih besar dari n_clusters ({data.n_clusters}).",
        )

    if (features["jumlah_penduduk"] <= 0).any() or (features["kepadatan_penduduk_per_km2"] <= 0).any():
        record_job_stage(safe_uuid, "FAILED", {"error_code": "NON_POSITIVE_POPULATION_OR_DENSITY"})
        raise HTTPException(
            status_code=422,
            detail="Nilai jumlah_penduduk dan kepadatan_penduduk_per_km2 harus lebih dari nol.",
        )

    ensure_not_cancelled(safe_uuid)
    record_job_stage(safe_uuid, "PREPROCESSING")

    def _build_pop_pipeline(
        n_clusters: int = data.n_clusters,
        random_state: int = data.random_state,
    ) -> Pipeline:
        transform = ColumnTransformer(
            transformers=[
                (
                    "log_population_density",
                    FunctionTransformer(
                        np.log1p,
                        feature_names_out="one-to-one",
                    ),
                    [0, 1],
                ),
                (
                    "growth",
                    "passthrough",
                    [2],
                ),
            ],
            remainder="drop",
            verbose_feature_names_out=False,
        )
        return Pipeline([
            ("transform", transform),
            ("scaler", StandardScaler()),
            (
                "kmeans",
                KMeans(
                    n_clusters=n_clusters,
                    init=data.init,
                    n_init=data.n_init,
                    max_iter=data.max_iter,
                    random_state=random_state,
                ),
            ),
        ])

    ensure_not_cancelled(safe_uuid)
    record_job_stage(safe_uuid, "TRAINING", {"n_clusters": data.n_clusters})
    pipeline = _build_pop_pipeline(n_clusters=data.n_clusters, random_state=data.random_state)
    labels = pipeline.fit_predict(feature_array)
    transformed = pipeline[:-1].transform(feature_array)

    ensure_not_cancelled(safe_uuid)
    record_job_stage(safe_uuid, "EVALUATING")

    ds_class = getattr(data, "dataset_classification", None)
    if not ds_class and isinstance(getattr(data, "target_schema", None), dict):
        ds_class = data.target_schema.get("dataset_classification")

    kmeans_step = pipeline.named_steps["kmeans"]
    inertia = float(kmeans_step.inertia_)
    metrics = evaluate_kmeans_clustering(
        dataframe=dataframe,
        selected_features=EXPECTED_FEATURES,
        transformed=transformed,
        labels=labels,
        inertia=inertia,
        pipeline_factory=_build_pop_pipeline,
        feature_array=feature_array,
        n_clusters=data.n_clusters,
        label_prefix="Kepadatan & Pertumbuhan",
        cluster_centers_standardized=kmeans_step.cluster_centers_,
        dataset_classification=ds_class,
    )

    candidate_k_evals: list[dict] = []
    if data.evaluate_k_candidates:
        max_k = min(6, len(feature_array) - 1)
        if max_k >= 2:
            candidate_k_evals = evaluate_kmeans_k_candidates(
                pipeline_factory=_build_pop_pipeline,
                feature_array=feature_array,
                k_range=range(2, max_k + 1),
                cancel_check=lambda: ensure_not_cancelled(safe_uuid),
            )
    metrics["candidate_k_evaluations"] = candidate_k_evals
    metrics["regency_coverage"] = {
        "observed_regions": int(len(dataframe)),
        "expected_aceh_regions": None,
        "complete_23_regencies": None,
        "coverage_note": (
            "Kelengkapan 23 kabupaten/kota Aceh tidak dapat disimpulkan hanya dari jumlah baris; "
            "verifikasi memerlukan daftar kode wilayah resmi."
        ),
    }
    metrics["scientific_note"] = (
        "Segmentasi eksploratif berbasis centroid terstandarisasi dan skala asli; nomor cluster tidak bersifat ordinal dan memerlukan interpretasi substantif."
    )

    ensure_not_cancelled(safe_uuid)
    duration_ms = round((time.monotonic() - t_start) * 1000.0, 2)
    metrics["training_duration_ms"] = duration_ms

    trained_params = {
        "n_clusters": data.n_clusters,
        "init": data.init,
        "n_init": data.n_init,
        "max_iter": data.max_iter,
        "random_state": data.random_state,
        "use_standard_scaler": True,
        "evaluate_k_candidates": data.evaluate_k_candidates,
    }

    metadata = apply_training_contract_metadata(
        {
            "model_version": safe_uuid,
            "sector": "kependudukan",
            "target": "population_cluster",
            "task_type": "clustering",
            "algorithm": "K-Means",
            "tahun_data": data.tahun,
            "dataset_checksum": data.dataset_checksum,
            "jumlah_wilayah": len(dataframe),
            "jumlah_cluster": data.n_clusters,
            "features": EXPECTED_FEATURES,
            "excluded_non_features": ["kode_wilayah", "nama_wilayah"],
            "preprocessing": {
                "log1p_features": EXPECTED_FEATURES[:2],
                "standard_scaler": True,
                "missing_value_policy": "strict_reject_missing_no_imputation",
                "feature_ordering": EXPECTED_FEATURES,
            },
            "preprocessing_report": {
                "rows_received": rows_received,
                "rows_accepted": int(len(dataframe)),
                "rows_rejected": 0,
                "rejection_reasons": [],
                "silent_row_drops": False,
                "zero_imputation_applied": False,
                "missing_value_policy": "strict_reject_missing_no_imputation",
                "feature_ordering": EXPECTED_FEATURES,
                "pii_check": pii_report,
            },
            "parameters": trained_params,
            "metrics": metrics,
            "cluster_profiles": metrics["cluster_profiles"],
            "centroids_original": metrics["centroids_original"],
            "centroids_standardized": metrics["centroids_standardized"],
            "dependency_versions": collect_dependency_versions(),
            "trained_at_utc": datetime.now(timezone.utc).isoformat(),
            "training_duration_ms": duration_ms,
            "active": False,
        },
        data,
        "population_cluster",
        execution_duration_ms=duration_ms,
        diagnostics={
            "regency_coverage": metrics.get("regency_coverage"),
            "candidate_k_evaluations": metrics.get("candidate_k_evaluations"),
            "metric_notes": metrics.get("metric_notes"),
        },
    )
    saved = save_candidate_bundle(
        ARTIFACT_DIR,
        BASE_DIR,
        safe_uuid,
        pipeline,
        metadata,
    )
    ensure_not_cancelled(safe_uuid)
    record_job_stage(safe_uuid, "CANDIDATE", {"candidate_id": saved["candidate_id"]})
    record_job_stage(
        safe_uuid,
        "COMPLETED",
        {
            "completed_at_utc": datetime.now(timezone.utc).isoformat(),
            "candidate_id": saved["candidate_id"],
            "checksum": saved["checksum"],
            "duration_ms": duration_ms,
        },
    )

    return build_unified_training_response(
        saved,
        metadata,
        data,
        framework="scikit-learn",
        parameters=trained_params,
        metrics=metrics,
        diagnostics=metadata.get("diagnostics"),
        execution_duration_ms=duration_ms,
    )


@router.post("/activate")
def activate_population_model(data: CandidateActivateBody):
    result = activate_candidate_bundle(
        ARTIFACT_DIR,
        MODEL_PATH,
        METADATA_PATH,
        BASE_DIR,
        data.candidate_id,
        expected_checksum=data.expected_checksum,
        expected_sector="kependudukan",
        expected_target="population_cluster",
    )
    load_model.cache_clear()
    return {
        "status": "success",
        "data": result,
    }


@router.post("/rollback")
def rollback_population_model(data: RollbackRequestBody | None = None):
    result = rollback_active_bundle(
        ARTIFACT_DIR,
        MODEL_PATH,
        METADATA_PATH,
        BASE_DIR,
        target_version=data.target_version if data else None,
        expected_checksum=data.expected_checksum if data else None,
        expected_sector="kependudukan",
        expected_target="population_cluster",
    )
    load_model.cache_clear()
    return {
        "status": "success",
        "data": result,
    }


@router.post("/deactivate")
def deactivate_population_model(data: DeactivateRequestBody | None = None):
    result = deactivate_active_bundle(
        ARTIFACT_DIR,
        MODEL_PATH,
        METADATA_PATH,
        BASE_DIR,
        reason=data.reason if data else None,
    )
    load_model.cache_clear()
    return {
        "status": "success",
        "data": result,
    }


@router.post("/verify")
def verify_population_model(data: VerifyArtifactBody | None = None):
    result = verify_artifact_bundle(
        ARTIFACT_DIR,
        MODEL_PATH,
        METADATA_PATH,
        BASE_DIR,
        candidate_id=data.candidate_id if data else None,
        expected_checksum=data.expected_checksum if data else None,
        expected_sector="kependudukan",
        expected_target="population_cluster",
    )
    return {
        "status": "success",
        "data": result,
    }


# ============================================================
# PIPELINE TAMBAHAN: FORECASTING JUMLAH PENDUDUK (SARIMAX)
# ============================================================

FORECAST_ARTIFACT_DIR = _ARTIFACT_ROOT / "kependudukan_forecast"
FORECAST_MODEL_PATH = FORECAST_ARTIFACT_DIR / "sarimax_kependudukan.joblib"
FORECAST_METADATA_PATH = FORECAST_ARTIFACT_DIR / "metadata_sarimax.json"

ALLOWED_EXOG_COLUMNS = [
    "jumlah_kelahiran",
    "jumlah_kematian",
    "migrasi_masuk",
    "migrasi_keluar",
    "kepadatan_penduduk_per_km2",
    "laju_pertumbuhan_penduduk_persen",
]


class ForecastTrainingRequest(UnifiedTrainingContractMixin):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    rows: list[dict]
    dataset_checksum: str | None = None
    order: tuple[int, int, int] = (1, 1, 1)
    seasonal_order: tuple[int, int, int, int] = (0, 0, 0, 0)
    trend: Literal["n", "c", "t", "ct"] = "c"
    frequency: Literal["A", "AS", "YS", "Y", "YE"] = "YS"
    forecast_horizon: int = Field(default=3, ge=1, le=10)
    exog_columns: list[str] = Field(default_factory=list)
    kode_wilayah: str | None = None
    test_size: float | None = Field(default=None, ge=0.15, le=0.4)
    validation_method: Literal["time_split", "walk_forward"] = "time_split"


class ForecastPredictRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    kode_wilayah: str | None = None
    horizon: int = Field(default=3, ge=1, le=10)
    future_exog: list[dict] | None = None


class ForecastVersionPredictRequest(ForecastPredictRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


def _import_sarimax():
    try:
        from statsmodels.tsa.statespace.sarimax import SARIMAX  # type: ignore
        return SARIMAX
    except ImportError:
        return None


def _compute_mape(actual: np.ndarray, predicted: np.ndarray) -> tuple[float | None, str | None]:
    non_zero_mask = actual != 0
    if not np.any(non_zero_mask):
        return None, "MAPE tidak dapat dihitung karena seluruh nilai aktual bernilai nol."
    excluded = int(len(actual) - int(np.sum(non_zero_mask)))
    mape = float(
        np.mean(np.abs((actual[non_zero_mask] - predicted[non_zero_mask]) / actual[non_zero_mask])) * 100.0
    )
    note = f"{excluded} periode dengan nilai aktual nol dikecualikan dari MAPE." if excluded > 0 else None
    return round(mape, 4), note


def _prepare_forecast_series(
    rows: list[dict],
    exog_columns: list[str],
    kode_wilayah_filter: str | None = None,
) -> dict[str, pd.DataFrame]:
    if not rows:
        raise HTTPException(status_code=422, detail="Dataset forecasting tidak boleh kosong.")

    df = validate_input_rows(rows, context="forecasting kependudukan")
    detect_pii_in_dataframe(df)
    if "tahun" not in df.columns or "jumlah_penduduk" not in df.columns:
        raise ml_http_error(
            422,
            "FEATURE_SCHEMA_MISMATCH",
            "Dataset forecasting wajib memiliki kolom tahun dan jumlah_penduduk.",
        )

    invalid_exog = [col for col in exog_columns if col not in ALLOWED_EXOG_COLUMNS]
    if invalid_exog:
        raise HTTPException(
            status_code=422,
            detail=f"Kolom eksogen tidak diizinkan: {', '.join(invalid_exog)}.",
        )

    missing_exog = [col for col in exog_columns if col not in df.columns]
    if missing_exog:
        raise HTTPException(
            status_code=422,
            detail=f"Kolom eksogen tidak ditemukan pada dataset: {', '.join(missing_exog)}.",
        )

    df["tahun"] = coerce_strict_numeric_series(df["tahun"])
    df["jumlah_penduduk"] = coerce_strict_numeric_series(df["jumlah_penduduk"])
    for col in exog_columns:
        df[col] = coerce_strict_numeric_series(df[col])

    if df["tahun"].isnull().any() or df["jumlah_penduduk"].isnull().any():
        raise HTTPException(
            status_code=422,
            detail="Kolom tahun dan jumlah_penduduk harus berupa angka yang valid.",
        )

    if exog_columns and df[exog_columns].isnull().any().any():
        raise HTTPException(
            status_code=422,
            detail="Seluruh kolom eksogen terpilih harus bernilai numerik lengkap tanpa nilai kosong.",
        )

    if (df["tahun"] <= 0).any() or (df["tahun"] % 1 != 0).any():
        raise HTTPException(
            status_code=422,
            detail="Kolom tahun harus berupa bilangan bulat positif.",
        )

    if (df["jumlah_penduduk"] <= 0).any():
        raise HTTPException(
            status_code=422,
            detail="Nilai jumlah_penduduk harus lebih dari nol.",
        )

    df["tahun"] = df["tahun"].astype(int)
    if "kode_wilayah" not in df.columns:
        df["kode_wilayah"] = "1100"
    if "nama_wilayah" not in df.columns:
        df["nama_wilayah"] = "Provinsi Aceh"

    if kode_wilayah_filter:
        df = df[df["kode_wilayah"].astype(str) == str(kode_wilayah_filter)]
        if df.empty:
            raise HTTPException(
                status_code=422,
                detail=f"Tidak ada baris observasi untuk kode_wilayah {kode_wilayah_filter}.",
            )

    grouped: dict[str, pd.DataFrame] = {}
    for kode, sub in df.groupby(df["kode_wilayah"].astype(str)):
        if sub["tahun"].duplicated().any():
            raise HTTPException(
                status_code=422,
                detail=f"Terdapat tahun duplikat pada seri historis wilayah {kode}.",
            )
        ordered = sub.sort_values("tahun").reset_index(drop=True)
        if len(ordered) < 6:
            raise HTTPException(
                status_code=422,
                detail=(
                    f"Jumlah observasi wilayah {kode} hanya {len(ordered)} tahun. "
                    "Forecasting SARIMAX membutuhkan minimal 6 observasi historis terurut."
                ),
            )
        years_arr = ordered["tahun"].to_numpy(dtype=int)
        year_diffs = np.diff(years_arr)
        if np.any(year_diffs != 1):
            missing_years: list[int] = []
            for idx_diff, diff_val in enumerate(year_diffs):
                if diff_val > 1:
                    missing_years.extend(range(int(years_arr[idx_diff]) + 1, int(years_arr[idx_diff + 1])))
            raise HTTPException(
                status_code=422,
                detail=(
                    f"Seri historis wilayah {kode} tidak berurutan (missing_year: {missing_years[:5]}). "
                    "Forecasting SARIMAX wajib memiliki interval tahun berurutan tanpa celah."
                ),
            )
        grouped[kode] = ordered

    return grouped


def _validate_sarimax_orders(
    order: tuple[int, int, int],
    seasonal_order: tuple[int, int, int, int],
) -> None:
    if any(v < 0 or v > 3 for v in order):
        raise HTTPException(status_code=422, detail="Parameter SARIMAX order harus berada di rentang 0..3.")
    p, d, q, s = seasonal_order
    if any(v < 0 or v > 2 for v in (p, d, q)) or s < 0 or s > 12:
        raise HTTPException(status_code=422, detail="Parameter seasonal_order SARIMAX tidak valid.")


@router.post("/train-forecast")
def train_population_forecast(data: ForecastTrainingRequest):
    t_start = time.monotonic()
    job_uuid = validate_job_uuid(data.job_uuid)
    validate_unified_training_contract(
        data,
        expected_sector="kependudukan",
        expected_target="population_forecast",
        expected_algorithm="SARIMAX",
        expected_task_type="forecasting",
    )
    replayed = find_idempotent_candidate_response(
        FORECAST_ARTIFACT_DIR,
        BASE_DIR,
        job_uuid,
        data,
        framework="statsmodels",
    )
    if replayed is not None:
        return replayed

    _validate_sarimax_orders(data.order, data.seasonal_order)

    SARIMAX = _import_sarimax()
    if SARIMAX is None:
        return JSONResponse(
            status_code=501,
            content={
                "status": "error",
                "code": "DEPENDENCY_NOT_AVAILABLE",
                "message": "Dependensi statsmodels belum terpasang di ML Service untuk training SARIMAX.",
                "data": None,
            },
        )

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "REQUESTED", {"sector": "kependudukan", "target": "population_forecast"})
    record_job_stage(job_uuid, "VALIDATING", {"sector": "kependudukan", "target": "population_forecast"})
    record_job_stage(job_uuid, "PREPROCESSING")
    try:
        series_map = _prepare_forecast_series(data.rows, data.exog_columns, data.kode_wilayah)
    except HTTPException:
        record_job_stage(job_uuid, "FAILED", {"error_code": "INVALID_FORECAST_SERIES"})
        raise

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "TRAINING", {"series_count": len(series_map)})

    series_bundles: dict[str, dict] = {}
    all_actual: list[float] = []
    all_pred: list[float] = []
    all_naive_pred: list[float] = []
    all_drift_pred: list[float] = []
    total_train_obs = 0
    total_test_obs = 0
    per_region_metrics: list[dict] = []
    comparison_series: list[dict] = []
    forecast_warnings: list[str] = []
    aic_values: list[float] = []
    adf_pvalues: list[float] = []
    stationary_region_count = 0
    all_years: list[int] = []
    sample_forecasts: list[dict] = []

    try:
        from statsmodels.tsa.stattools import adfuller  # type: ignore
        from statsmodels.stats.diagnostic import acorr_ljungbox  # type: ignore
    except Exception:
        adfuller = None
        acorr_ljungbox = None

    for kode, ordered in series_map.items():
        ensure_not_cancelled(job_uuid)
        y = ordered["jumlah_penduduk"].to_numpy(dtype=float)
        years = ordered["tahun"].to_numpy(dtype=int)
        all_years.extend(years.tolist())
        nama_wilayah = str(ordered["nama_wilayah"].iloc[-1])
        exog = ordered[data.exog_columns].to_numpy(dtype=float) if data.exog_columns else None

        if np.any(y[:-1] > 0):
            yoy_ratios = y[1:] / np.maximum(y[:-1], 1.0)
            if np.any((yoy_ratios > 1.5) | (yoy_ratios < 0.5)):
                forecast_warnings.append(
                    f"Wilayah {kode} menunjukkan lonjakan populasi tahunan ekstrem (>50%); periksa konsistensi satuan/baseline sensus."
                )

        default_test_len = max(2, min(3, len(y) // 4))
        test_len = (
            max(2, min(len(y) - 4, int(round(len(y) * float(data.test_size)))))
            if data.test_size is not None
            else default_test_len
        )
        train_len = len(y) - test_len
        if train_len < 4:
            raise HTTPException(
                status_code=422,
                detail=f"Data latih wilayah {kode} tidak mencukupi untuk evaluasi holdout.",
            )

        y_train, y_test = y[:train_len], y[train_len:]
        exog_train = exog[:train_len] if exog is not None else None
        exog_test = exog[train_len:] if exog is not None else None

        try:
            if data.validation_method == "walk_forward":
                wf_preds: list[float] = []
                for step_idx in range(test_len):
                    split_idx = train_len + step_idx
                    wf_exog_train = exog[:split_idx] if exog is not None else None
                    wf_exog_next = exog[split_idx : split_idx + 1] if exog is not None else None
                    wf_fit = SARIMAX(
                        y[:split_idx],
                        exog=wf_exog_train,
                        order=data.order,
                        seasonal_order=data.seasonal_order,
                        trend=data.trend,
                        enforce_stationarity=False,
                        enforce_invertibility=False,
                    ).fit(disp=False)
                    wf_preds.append(float(wf_fit.forecast(steps=1, exog=wf_exog_next)[0]))
                y_pred = np.asarray(wf_preds, dtype=float)
            else:
                eval_fit = SARIMAX(
                    y_train,
                    exog=exog_train,
                    order=data.order,
                    seasonal_order=data.seasonal_order,
                    trend=data.trend,
                    enforce_stationarity=False,
                    enforce_invertibility=False,
                ).fit(disp=False)
                y_pred = np.asarray(eval_fit.forecast(steps=test_len, exog=exog_test), dtype=float)

            full_fit = SARIMAX(
                y,
                exog=exog,
                order=data.order,
                seasonal_order=data.seasonal_order,
                trend=data.trend,
                enforce_stationarity=False,
                enforce_invertibility=False,
            ).fit(disp=False)
        except Exception:
            record_job_stage(job_uuid, "FAILED", {"error_code": "TRAINING_FAILED"})
            raise ml_http_error(
                422,
                "TRAINING_FAILED",
                f"Model SARIMAX gagal konvergen pada wilayah {kode}; periksa order, panjang deret, dan konsistensi data.",
            )

        mae = float(mean_absolute_error(y_test, y_pred))
        rmse = float(np.sqrt(mean_squared_error(y_test, y_pred)))
        mape, mape_note = _compute_mape(y_test, y_pred)

        # Baselines on identical holdout: last-value persistence + linear drift
        naive_pred = np.repeat(float(y_train[-1]), test_len)
        slope = float((y_train[-1] - y_train[0]) / max(1, len(y_train) - 1)) if len(y_train) >= 2 else 0.0
        drift_pred = np.asarray([float(y_train[-1]) + slope * (idx + 1) for idx in range(test_len)], dtype=float)
        naive_mae = float(mean_absolute_error(y_test, naive_pred))
        naive_rmse = float(np.sqrt(mean_squared_error(y_test, naive_pred)))
        drift_mae = float(mean_absolute_error(y_test, drift_pred))
        drift_rmse = float(np.sqrt(mean_squared_error(y_test, drift_pred)))
        residuals = np.asarray(full_fit.resid, dtype=float)
        finite_resid = residuals[np.isfinite(residuals)]

        stationarity_info: dict[str, object]
        if adfuller is not None and len(y) >= 8 and float(np.std(y)) > 0:
            try:
                adf_stat, adf_p, _, _, _, _ = adfuller(y, autolag="AIC", result_object=False)
                is_stat = bool(adf_p < 0.05)
                if is_stat:
                    stationary_region_count += 1
                stationarity_info = {
                    "test": "ADF",
                    "statistic": round(float(adf_stat), 4),
                    "p_value": round(float(adf_p), 4),
                    "stationary_at_05": is_stat,
                }
            except Exception:
                stationarity_info = {"test": "ADF", "note": "Uji stasioneritas ADF tidak dapat dihitung pada seri ini."}
        else:
            stationarity_info = {"test": "ADF", "note": "Uji ADF membutuhkan minimal 8 observasi dengan variasi non-nol."}

        autocorr_info: dict[str, object] = {}
        if len(finite_resid) >= 3 and float(np.std(finite_resid[:-1])) > 0 and float(np.std(finite_resid[1:])) > 0:
            lag1 = float(np.corrcoef(finite_resid[:-1], finite_resid[1:])[0, 1])
            autocorr_info["lag1_autocorrelation"] = round(lag1, 4) if np.isfinite(lag1) else None
        if acorr_ljungbox is not None and len(finite_resid) >= 6:
            try:
                lb = acorr_ljungbox(finite_resid, lags=[min(2, len(finite_resid) - 1)], return_df=True)
                autocorr_info["ljung_box_pvalue"] = round(float(lb["lb_pvalue"].iloc[-1]), 4)
            except Exception:
                pass

        all_actual.extend(y_test.tolist())
        all_pred.extend(y_pred.tolist())
        all_naive_pred.extend(naive_pred.tolist())
        all_drift_pred.extend(drift_pred.tolist())
        total_train_obs += int(train_len)
        total_test_obs += int(test_len)

        region_points = [
            {
                "tahun": int(years[train_len + idx]),
                "aktual": round(float(y_test[idx]), 2),
                "prediksi": round(float(y_pred[idx]), 2),
            }
            for idx in range(test_len)
        ]
        comparison_series.append({
            "kode_wilayah": kode,
            "nama_wilayah": nama_wilayah,
            "historical": [
                {"tahun": int(years[i]), "aktual": round(float(y[i]), 2)}
                for i in range(len(y))
            ],
            "holdout_comparison": region_points,
        })
        per_region_metrics.append({
            "kode_wilayah": kode,
            "nama_wilayah": nama_wilayah,
            "observations": int(len(y)),
            "train_observations": int(train_len),
            "test_observations": int(test_len),
            "validation_method": data.validation_method,
            "mae": round(mae, 4),
            "rmse": round(rmse, 4),
            "mape": mape,
            "mape_note": mape_note,
            "naive_baseline_mae": round(naive_mae, 4),
            "naive_baseline_rmse": round(naive_rmse, 4),
            "drift_baseline_mae": round(drift_mae, 4),
            "drift_baseline_rmse": round(drift_rmse, 4),
            "residual_mean": round(float(np.mean(finite_resid)), 4) if len(finite_resid) > 0 else None,
            "residual_std": round(float(np.std(finite_resid)), 4) if len(finite_resid) > 0 else None,
            "residual_abs_max": round(float(np.max(np.abs(finite_resid))), 4) if len(finite_resid) > 0 else None,
            "stationarity_test": stationarity_info,
            "autocorrelation_diagnostics": autocorr_info,
        })
        series_bundles[kode] = {
            "kode_wilayah": kode,
            "nama_wilayah": nama_wilayah,
            "last_year": int(years[-1]),
            "historical": [
                {"tahun": int(years[i]), "jumlah_penduduk": float(y[i])}
                for i in range(len(y))
            ],
            "last_exog": ordered[data.exog_columns].iloc[-1].to_dict() if data.exog_columns else {},
            "fitted_model": full_fit,
        }

        aic_raw = getattr(full_fit, "aic", None)
        if aic_raw is not None and np.isfinite(float(aic_raw)):
            aic_values.append(float(aic_raw))
        if isinstance(stationarity_info.get("p_value"), (int, float)):
            adf_pvalues.append(float(stationarity_info["p_value"]))

        if len(sample_forecasts) < 15:
            try:
                region_forecast_points = _forecast_region_points(
                    series_bundles[kode],
                    exog_columns=data.exog_columns,
                    horizon=data.forecast_horizon,
                )
                for pt in region_forecast_points:
                    if len(sample_forecasts) >= 15:
                        break
                    sample_forecasts.append({
                        "kode_wilayah": kode,
                        "nama_wilayah": nama_wilayah,
                        **pt,
                    })
            except HTTPException:
                pass

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "EVALUATING")

    ds_class = getattr(data, "dataset_classification", None)
    if not ds_class and isinstance(getattr(data, "target_schema", None), dict):
        ds_class = data.target_schema.get("dataset_classification")

    actual_arr = np.asarray(all_actual, dtype=float)
    pred_arr = np.asarray(all_pred, dtype=float)
    naive_arr = np.asarray(all_naive_pred, dtype=float)
    drift_arr = np.asarray(all_drift_pred, dtype=float)
    eval_summary = evaluate_forecasting_metrics(
        actual=actual_arr,
        predicted=pred_arr,
        naive_predicted=naive_arr,
        drift_predicted=drift_arr,
        validation_method=data.validation_method,
        train_samples=total_train_obs,
        test_samples=total_test_obs,
        frequency=data.frequency,
        target_unit="jiwa",
        dataset_classification=ds_class,
    )
    agg_mae = eval_summary["mae"]
    agg_rmse = eval_summary["rmse"]
    agg_mape = eval_summary["mape"]
    agg_mape_note = eval_summary["mape_note"]
    baseline_comparison = eval_summary["baseline_comparison"]
    min_series_obs = min((int(r["observations"]) for r in per_region_metrics), default=0)
    if min_series_obs < 10:
        forecast_warnings.append(
            f"Panjang deret historis minimum ({min_series_obs} tahun) masih pendek (< 10 tahun); ketidakpastian model tinggi dan perlu dibandingkan ketat terhadap baseline."
        )
    residual_diagnostics_summary = {
        "series_evaluated": len(per_region_metrics),
        "stationary_series_at_05": stationary_region_count,
        "min_series_observations": min_series_obs,
        "short_series_warning": min_series_obs < 10,
    }
    ci_valid = all(
        pt["batas_bawah_95"] <= pt["prediksi_penduduk"] <= pt["batas_atas_95"]
        for pt in sample_forecasts
    ) if sample_forecasts else True
    duration_ms = round((time.monotonic() - t_start) * 1000.0, 2)

    try:
        import statsmodels  # type: ignore
        statsmodels_version = str(getattr(statsmodels, "__version__", "unknown"))
    except ImportError:
        statsmodels_version = "stub-test"

    metrics = {
        "mae": agg_mae,
        "rmse": agg_rmse,
        "mape": agg_mape,
        "mape_note": agg_mape_note,
        "mape_denominator_count": eval_summary["mape_denominator_count"],
        "aic": round(float(np.mean(aic_values)), 4) if aic_values else None,
        "adf_pvalue": round(float(np.mean(adf_pvalues)), 4) if adf_pvalues else None,
        "train_samples": total_train_obs,
        "test_samples": total_test_obs,
        "held_out_metrics": eval_summary["held_out_metrics"],
        "evaluation_split": eval_summary["evaluation_split"],
        "evaluation_metadata": eval_summary["evaluation_metadata"],
        "baseline_comparison": baseline_comparison,
        "residual_diagnostics_summary": residual_diagnostics_summary,
        "period_range": {
            "start_year": int(min(all_years)) if all_years else None,
            "end_year": int(max(all_years)) if all_years else None,
        },
        "forecast_horizon": int(data.forecast_horizon),
        "frequency": data.frequency,
        "series_count": len(series_bundles),
        "validation_method": data.validation_method,
        "per_region": per_region_metrics,
        "residual_diagnostics": [
            {
                "kode_wilayah": r["kode_wilayah"],
                "residual_mean": r.get("residual_mean"),
                "residual_std": r.get("residual_std"),
                "residual_abs_max": r.get("residual_abs_max"),
                "stationarity_test": r.get("stationarity_test"),
                "autocorrelation_diagnostics": r.get("autocorrelation_diagnostics"),
            }
            for r in per_region_metrics
        ],
        "actual_vs_predicted": comparison_series[:10],
        "sample_forecasts": sample_forecasts,
        "confidence_interval_alpha": 0.05,
        "ci_valid": ci_valid,
        "training_duration_ms": duration_ms,
    }
    parameters = {
        "order": list(data.order),
        "seasonal_order": list(data.seasonal_order),
        "trend": data.trend,
        "frequency": data.frequency,
        "forecast_horizon": data.forecast_horizon,
        "validation_method": data.validation_method,
        "exog_columns": data.exog_columns,
    }
    metadata = apply_training_contract_metadata(
        {
            "model_version": job_uuid,
            "sector": "kependudukan",
            "target": "population_forecast",
            "task_type": "forecasting",
            "algorithm": "SARIMAX",
            "features": ["tahun", "jumlah_penduduk", *data.exog_columns],
            "parameters": parameters,
            "exog_columns": data.exog_columns,
            "frequency": data.frequency,
            "period_range": metrics["period_range"],
            "training_period": metrics["period_range"],
            "preprocessing": {
                "chronological_sort": True,
                "missing_period_check": "strict_contiguous_years",
                "duplicate_period_rejection": True,
                "missing_value_policy": "strict_reject_missing_no_imputation",
                "exog_columns": data.exog_columns,
            },
            "preprocessing_report": {
                "rows_received": int(len(data.rows)),
                "rows_accepted": int(sum(len(s) for s in series_map.values())),
                "rows_rejected": 0,
                "rejection_reasons": [],
                "silent_row_drops": False,
                "zero_imputation_applied": False,
                "missing_value_policy": "strict_reject_missing_no_imputation",
                "frequency": data.frequency,
                "training_period": metrics["period_range"],
                "series_count": len(series_bundles),
            },
            "region_codes": sorted(series_bundles.keys()),
            "metrics": metrics,
            "dependency_versions": collect_dependency_versions({"statsmodels": statsmodels_version}),
            "active": False,
            "trained_at_utc": datetime.now(timezone.utc).isoformat(),
        },
        data,
        "population_forecast",
        execution_duration_ms=duration_ms,
        diagnostics={
            "residual_diagnostics": metrics["residual_diagnostics"],
            "confidence_interval": "95% (alpha=0.05)",
            "ci_valid": ci_valid,
            "validation_method": data.validation_method,
            "sarimax_trend": data.trend,
            "sarimax_frequency": data.frequency,
        },
        warnings=forecast_warnings,
    )

    ensure_not_cancelled(job_uuid)
    saved = save_candidate_bundle(
        FORECAST_ARTIFACT_DIR,
        BASE_DIR,
        job_uuid,
        series_bundles,
        metadata,
    )
    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "CANDIDATE", {"candidate_id": saved["candidate_id"]})
    record_job_stage(
        job_uuid,
        "COMPLETED",
        {
            "artifact_checksum": saved.get("checksum"),
            "artifact_path": saved.get("artifact_path"),
            "completed_at_utc": datetime.now(timezone.utc).isoformat(),
        },
    )

    return build_unified_training_response(
        saved,
        metadata,
        data,
        framework="statsmodels",
        parameters=parameters,
        metrics=metrics,
        diagnostics=metadata.get("diagnostics"),
        warnings=forecast_warnings,
        execution_duration_ms=duration_ms,
    )


def _forecast_region_points(
    entry: dict,
    *,
    exog_columns: list[str],
    horizon: int,
    future_exog: list[dict] | None = None,
) -> list[dict]:
    fitted = entry["fitted_model"]
    exog_future = None
    if exog_columns:
        if future_exog and len(future_exog) >= horizon:
            exog_df = pd.DataFrame(future_exog[:horizon])
            if any(col not in exog_df.columns for col in exog_columns):
                raise HTTPException(
                    status_code=422,
                    detail=f"future_exog wajib memuat kolom: {', '.join(exog_columns)}.",
                )
            coerced_exog = pd.DataFrame({
                col: coerce_strict_numeric_series(exog_df[col])
                for col in exog_columns
            })
            if coerced_exog.isnull().any().any():
                raise HTTPException(
                    status_code=422,
                    detail="Nilai future_exog harus berupa angka valid tanpa nilai kosong atau non-finite.",
                )
            exog_future = coerced_exog.to_numpy(dtype=float)
        else:
            last_vals = [float(entry["last_exog"][col]) for col in exog_columns]
            exog_future = np.tile(last_vals, (horizon, 1))
            if not np.isfinite(exog_future).all():
                raise HTTPException(
                    status_code=422,
                    detail="Nilai eksogen historis terakhir mengandung nilai non-finite.",
                )

    pred_result = fitted.get_forecast(steps=horizon, exog=exog_future)
    mean_vals = np.asarray(pred_result.predicted_mean, dtype=float)
    conf_int = np.asarray(pred_result.conf_int(alpha=0.05), dtype=float)
    if not np.isfinite(mean_vals).all() or not np.isfinite(conf_int).all():
        raise HTTPException(
            status_code=422,
            detail="Hasil forecast SARIMAX menghasilkan nilai non-finite.",
        )
    last_year = int(entry["last_year"])

    return [
        {
            "tahun": last_year + idx + 1,
            "prediksi_penduduk": round(max(0.0, float(mean_vals[idx])), 2),
            "batas_bawah_95": round(max(0.0, float(conf_int[idx, 0])), 2),
            "batas_atas_95": round(max(0.0, float(conf_int[idx, 1])), 2),
        }
        for idx in range(horizon)
    ]


def _run_forecast_inference(
    series_bundles: dict,
    metadata: dict,
    data: ForecastPredictRequest,
) -> dict:
    if not isinstance(series_bundles, dict) or not series_bundles:
        raise HTTPException(status_code=503, detail="Artifact model forecast kependudukan tidak valid.")

    target_codes = (
        [data.kode_wilayah]
        if data.kode_wilayah
        else sorted(series_bundles.keys())
    )
    exog_columns: list[str] = list(metadata.get("exog_columns") or [])
    forecasts: list[dict] = []

    for kode in target_codes:
        entry = series_bundles.get(kode)
        if not entry:
            raise HTTPException(
                status_code=404,
                detail=f"Model forecast tidak memiliki seri historis untuk wilayah {kode}.",
            )

        points = _forecast_region_points(
            entry,
            exog_columns=exog_columns,
            horizon=data.horizon,
            future_exog=data.future_exog,
        )

        forecasts.append({
            "kode_wilayah": kode,
            "nama_wilayah": entry["nama_wilayah"],
            "historical": entry["historical"],
            "forecast": points,
        })

    return {
        "status": "success",
        "data": {
            "sector": "kependudukan",
            "target": "population_forecast",
            "task_type": "forecasting",
            "algorithm": "SARIMAX",
            "horizon": data.horizon,
            "forecasts": forecasts,
            "model": {
                "version": str(metadata.get("model_version") or ""),
                "metrics": metadata.get("metrics"),
            },
        },
    }


@router.post("/forecast")
def forecast_population(data: ForecastPredictRequest):
    bundle, metadata = load_active_bundle(
        FORECAST_MODEL_PATH,
        FORECAST_METADATA_PATH,
        "Model forecasting kependudukan belum aktif.",
        expected_sector="kependudukan",
        expected_target="population_forecast",
        expected_algorithm="SARIMAX",
        allow_fixture_provenance=False,
    )
    return _run_forecast_inference(bundle, metadata, data)


@router.post("/forecast-by-version")
def forecast_population_by_version(data: ForecastVersionPredictRequest):
    bundle, metadata = load_version_bundle(
        FORECAST_ARTIFACT_DIR,
        FORECAST_MODEL_PATH,
        FORECAST_METADATA_PATH,
        data.candidate_id,
        "Versi model forecast kependudukan pada job tidak tersedia.",
        expected_sector="kependudukan",
        expected_target="population_forecast",
        expected_algorithm="SARIMAX",
    )
    return _run_forecast_inference(bundle, metadata, data)


@router.post("/activate-forecast")
def activate_population_forecast(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            FORECAST_ARTIFACT_DIR,
            FORECAST_MODEL_PATH,
            FORECAST_METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="kependudukan",
            expected_target="population_forecast",
        ),
    }


@router.post("/rollback-forecast")
def rollback_population_forecast(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            FORECAST_ARTIFACT_DIR,
            FORECAST_MODEL_PATH,
            FORECAST_METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kependudukan",
            expected_target="population_forecast",
        ),
    }


@router.post("/deactivate-forecast")
def deactivate_population_forecast(data: DeactivateRequestBody | None = None):
    return {
        "status": "success",
        "data": deactivate_active_bundle(
            FORECAST_ARTIFACT_DIR,
            FORECAST_MODEL_PATH,
            FORECAST_METADATA_PATH,
            BASE_DIR,
            reason=data.reason if data else None,
        ),
    }


@router.post("/verify-forecast")
def verify_population_forecast(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            FORECAST_ARTIFACT_DIR,
            FORECAST_MODEL_PATH,
            FORECAST_METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kependudukan",
            expected_target="population_forecast",
        ),
    }
