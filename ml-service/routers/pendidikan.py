from pathlib import Path
import hashlib
import json
import re
import shutil
import time
import uuid
from datetime import datetime, timezone
from typing import Literal

import joblib
import numpy as np
import pandas as pd

from fastapi import APIRouter, HTTPException
from fastapi.responses import JSONResponse
from pydantic import BaseModel, ConfigDict, Field
from sklearn.cluster import KMeans
from sklearn.compose import ColumnTransformer
from sklearn.ensemble import RandomForestClassifier, RandomForestRegressor
from sklearn.metrics import (
    accuracy_score,
    calinski_harabasz_score,
    classification_report,
    confusion_matrix,
    davies_bouldin_score,
    f1_score,
    mean_absolute_error,
    mean_squared_error,
    precision_score,
    r2_score,
    recall_score,
    silhouette_score,
)
from sklearn.model_selection import GroupShuffleSplit, train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import LabelEncoder, OneHotEncoder, StandardScaler

from core.errors import ml_http_error
from core.evaluation import (
    FEATURE_IMPORTANCE_LIMITATION,
    evaluate_classification_metrics,
    evaluate_regression_metrics,
)
from core.preprocessing import (
    build_tabular_preprocessor,
    prepare_inference_frame,
    prepare_training_frame,
)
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
    load_active_bundle,
    load_version_bundle,
    resolve_artifact_paths,
    rollback_active_bundle,
    save_candidate_bundle,
    find_idempotent_candidate_response,
    select_complete_features,
    validate_job_uuid,
    validate_version_id,
    validate_unified_training_contract,
    verify_and_load_joblib_bundle,
    verify_artifact_bundle,
    verify_bundle_metadata,
)
from routers.training_control import ensure_not_cancelled, record_job_stage


router = APIRouter(tags=["Pendidikan"])

BASE_DIR, _ARTIFACT_ROOT = resolve_artifact_paths(Path(__file__).resolve().parents[1])
ARTIFACT_DIR = _ARTIFACT_ROOT / "pendidikan"
MODEL_PATH = ARTIFACT_DIR / "kmeans_student_distribution.joblib"
METADATA_PATH = ARTIFACT_DIR / "metadata_student_distribution.json"

RF_ARTIFACT_DIR = _ARTIFACT_ROOT / "pendidikan_rf"
RF_MODEL_PATH = RF_ARTIFACT_DIR / "rf_education_indicator.joblib"
RF_METADATA_PATH = RF_ARTIFACT_DIR / "metadata_education_indicator.json"

RF_ALLOWED_NUMERIC_TARGETS = {"rasio_murid_guru", "rata_rata_lama_sekolah"}
RF_ALLOWED_CATEGORICAL_TARGETS = {"kategori_kondisi_pendidikan", "kategori_distribusi_sekolah"}
RF_NUMERIC_FEATURE_CANDIDATES = [
    "jumlah_sekolah_sd",
    "jumlah_sekolah_smp",
    "jumlah_sekolah_sma",
    "jumlah_sekolah",
    "jumlah_murid_sd",
    "jumlah_murid_smp",
    "jumlah_murid_sma",
    "jumlah_guru",
    "rasio_murid_guru",
    "persen_ruang_baik",
    "rata_rata_lama_sekolah",
    "tahun",
]
RF_CATEGORICAL_FEATURE_CANDIDATES = ["jenjang"]
FEATURES = [
    "jumlah_murid_sd",
    "jumlah_murid_smp",
    "jumlah_murid_sma",
]
ALLOWED_EDUCATION_FEATURES = [
    "jumlah_murid_sd",
    "jumlah_murid_smp",
    "jumlah_murid_sma",
    "jumlah_sekolah_sd",
    "jumlah_sekolah_smp",
    "jumlah_sekolah_sma",
    "jumlah_guru",
    "rasio_murid_guru",
]


class PendidikanRequest(BaseModel):
    rasio_guru_siswa: float
    jumlah_ruang_kelas: int
    anggaran_sekolah: float


class StudentClusterRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    kode_wilayah: str = Field(min_length=4, max_length=4)
    nama_wilayah: str = Field(min_length=1)
    jumlah_murid_sd: float = Field(gt=0)
    jumlah_murid_smp: float = Field(gt=0)
    jumlah_murid_sma: float = Field(gt=0)
    jumlah_sekolah_sd: float | None = Field(default=None, ge=0)
    jumlah_sekolah_smp: float | None = Field(default=None, ge=0)
    jumlah_sekolah_sma: float | None = Field(default=None, ge=0)
    jumlah_guru: float | None = Field(default=None, gt=0)
    rasio_murid_guru: float | None = Field(default=None, gt=0)


class StudentTrainingRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    tahun: int = Field(ge=1)
    rows: list[StudentClusterRequest]
    dataset_checksum: str | None = None
    n_clusters: int = Field(default=3, ge=2, le=6)
    features: list[str] | None = None


class StudentActivationRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


class StudentVersionClusterRequest(StudentClusterRequest):
    model_config = ConfigDict(extra="forbid")
    candidate_id: str


def build_pipeline(n_clusters: int = 3) -> Pipeline:
    return Pipeline([
        ("scaler", StandardScaler()),
        ("kmeans", KMeans(
            n_clusters=n_clusters,
            random_state=42,
            n_init=50,
        )),
    ])


def load_active_model() -> tuple[Pipeline, dict]:
    pipeline, metadata, _ = verify_and_load_joblib_bundle(
        MODEL_PATH,
        METADATA_PATH,
        allowed_dir=ARTIFACT_DIR,
        expected_sector="pendidikan",
        expected_target="student_distribution_cluster",
        missing_status=503,
        missing_detail="Artifact model distribusi murid pendidikan belum tersedia.",
        load_error_detail="Gagal memuat artifact model pendidikan.",
    )

    if not isinstance(pipeline, Pipeline):
        raise HTTPException(
            status_code=503,
            detail="Format artifact pendidikan bukan Scikit-learn Pipeline.",
        )

    if list(pipeline.named_steps.keys()) != ["scaler", "kmeans"]:
        raise HTTPException(
            status_code=503,
            detail="Struktur pipeline pendidikan tidak sesuai.",
        )

    if metadata.get("sector") != "pendidikan":
        raise HTTPException(
            status_code=503,
            detail="Artifact pendidikan tidak memiliki sektor yang sesuai.",
        )

    if metadata.get("target") != "student_distribution_cluster":
        raise HTTPException(
            status_code=503,
            detail="Artifact pendidikan tidak memiliki target distribusi murid.",
        )

    model_features = metadata.get("features")
    if (
        not isinstance(model_features, list)
        or not model_features
        or any(feat not in ALLOWED_EDUCATION_FEATURES for feat in model_features)
    ):
        raise HTTPException(
            status_code=503,
            detail="Daftar fitur artifact pendidikan tidak sesuai.",
        )

    if metadata.get("active") is not True:
        raise HTTPException(
            status_code=503,
            detail="Artifact pendidikan belum ditandai aktif.",
        )

    return pipeline, metadata


def load_education_model_version(candidate_id: str) -> tuple[Pipeline, dict]:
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
            expected_sector="pendidikan",
            expected_target="student_distribution_cluster",
            missing_status=404,
            missing_detail="Versi model pendidikan pada job tidak tersedia.",
            load_error_detail="Gagal memuat artifact model pendidikan versi job.",
        )

        if not isinstance(pipeline, Pipeline):
            raise HTTPException(status_code=503, detail="Format artifact candidate tidak valid.")

        if metadata.get("active") is True:
            metadata = dict(metadata)
        return pipeline, metadata

    pipeline, metadata = load_active_model()
    active_version = str(metadata.get("model_version") or "")
    if active_version != safe_id:
        raise HTTPException(
            status_code=404,
            detail="Versi model pendidikan pada job tidak tersedia.",
        )
    return pipeline, metadata


@router.post("/predict-dropout")
def predict_dropout(data: PendidikanRequest):
    return JSONResponse(
        status_code=501,
        content={
            "status": "error",
            "code": "MODEL_NOT_AVAILABLE",
            "message": "Model prediksi risiko pendidikan belum tersedia.",
            "data": None,
        },
    )


def _extract_feature_vector(data: StudentClusterRequest, model_features: list[str]) -> np.ndarray:
    values = []
    for feat in model_features:
        val = getattr(data, feat, None)
        if val is None:
            raise HTTPException(
                status_code=422,
                detail=f"Fitur {feat} wajib diisi untuk model pendidikan ini.",
            )
        values.append(float(val))
    arr = np.array([values], dtype=float)
    if not np.isfinite(arr).all():
        raise HTTPException(
            status_code=422,
            detail="Fitur pendidikan harus berupa angka yang valid.",
        )
    return arr


@router.post("/cluster-students")
def cluster_students(data: StudentClusterRequest):
    pipeline, metadata = load_active_model()

    try:
        model_features = list(metadata.get("features") or FEATURES)
        features = _extract_feature_vector(data, model_features)

        cluster_id = int(pipeline.predict(features)[0])
        transformed = pipeline[:-1].transform(features)
        model = pipeline.named_steps["kmeans"]
        centroid = model.cluster_centers_[cluster_id]
        distance = float(np.linalg.norm(transformed[0] - centroid))

        profiles = metadata.get("metrics", {}).get("cluster_profiles", [])
        cluster_profile = next(
            (p for p in profiles if int(p.get("cluster_id", -1)) == cluster_id),
            None,
        )

        return {
            "status": "success",
            "data": {
                "sector": "pendidikan",
                "target": "student_distribution_cluster",
                "task_type": "clustering",
                "cluster_id": cluster_id,
                "cluster_name": f"Kelompok {cluster_id + 1}",
                "centroid_distance": round(distance, 6),
                "cluster_profile": cluster_profile,
                "input": {
                    "kode_wilayah": data.kode_wilayah,
                    "nama_wilayah": data.nama_wilayah,
                    **{feat: getattr(data, feat) for feat in model_features},
                },
                "model": metadata,
            },
        }
    except HTTPException:
        raise
    except Exception:
        raise HTTPException(
            status_code=500,
            detail="Terjadi kesalahan saat clustering distribusi murid.",
        )


@router.post("/cluster-students-by-version")
def cluster_students_by_version(data: StudentVersionClusterRequest):
    pipeline, metadata = load_education_model_version(data.candidate_id)

    try:
        model_features = list(metadata.get("features") or FEATURES)
        features = _extract_feature_vector(data, model_features)

        cluster_id = int(pipeline.predict(features)[0])
        transformed = pipeline[:-1].transform(features)
        model = pipeline.named_steps["kmeans"]
        distance = float(
            np.linalg.norm(transformed[0] - model.cluster_centers_[cluster_id])
        )

        return {
            "status": "success",
            "data": {
                "cluster_id": cluster_id,
                "cluster_name": f"Kelompok {cluster_id + 1}",
                "centroid_distance": round(distance, 6),
                "model": {
                    "version": str(metadata.get("model_version") or data.candidate_id),
                },
            },
        }
    except HTTPException:
        raise
    except Exception:
        raise HTTPException(
            status_code=500,
            detail="Terjadi kesalahan saat clustering pendidikan versi job.",
        )


@router.post("/train-students")
def train_student_cluster(data: StudentTrainingRequest):
    try:
        uuid.UUID(data.job_uuid)
    except ValueError:
        raise HTTPException(status_code=422, detail="job_uuid harus UUID.")

    selected_features = list(data.features) if data.features else list(FEATURES)
    invalid_features = [f for f in selected_features if f not in ALLOWED_EDUCATION_FEATURES]
    if invalid_features or not selected_features:
        raise HTTPException(
            status_code=422,
            detail=f"Daftar fitur pendidikan tidak valid: {', '.join(invalid_features)}.",
        )

    if len(data.rows) <= data.n_clusters:
        raise HTTPException(
            status_code=422,
            detail=f"Training membutuhkan lebih dari {data.n_clusters} wilayah untuk {data.n_clusters} cluster.",
        )

    rows_dicts = []
    for row in data.rows:
        item = {
            "kode_wilayah": row.kode_wilayah,
            "nama_wilayah": row.nama_wilayah,
        }
        for feature in selected_features:
            val = getattr(row, feature, None)
            if val is None:
                raise HTTPException(
                    status_code=422,
                    detail=f"Kolom {feature} tidak boleh kosong untuk training dengan fitur terpilih.",
                )
            item[feature] = val
        rows_dicts.append(item)

    dataframe = pd.DataFrame(rows_dicts)

    feature_cols = {}
    for feat in selected_features:
        col_series = coerce_strict_numeric_series(dataframe[feat])
        if col_series.isnull().any():
            raise HTTPException(
                status_code=422,
                detail=f"Fitur pendidikan '{feat}' harus berupa angka valid tanpa nilai kosong atau non-finite.",
            )
        feature_cols[feat] = col_series
    features = pd.DataFrame(feature_cols)

    feature_array = features.to_numpy(dtype=float)
    if not np.isfinite(feature_array).all():
        raise HTTPException(
            status_code=422,
            detail="Fitur pendidikan mengandung nilai non-finite.",
        )

    pipeline = build_pipeline(n_clusters=data.n_clusters)
    labels = pipeline.fit_predict(feature_array)
    transformed = pipeline[:-1].transform(feature_array)

    dataframe["cluster_id"] = labels.astype(int)
    cluster_distribution = {
        str(int(cid)): int(count)
        for cid, count in dataframe["cluster_id"].value_counts().sort_index().items()
    }
    cluster_profiles = []
    for cid in sorted(dataframe["cluster_id"].unique().tolist()):
        sub = dataframe[dataframe["cluster_id"] == cid]
        cluster_profiles.append({
            "cluster_id": int(cid),
            "cluster_name": f"Kelompok {int(cid) + 1}",
            "count": int(len(sub)),
            "wilayah": sub["nama_wilayah"].tolist(),
            "mean_features": {
                feat: round(float(sub[feat].mean()), 2)
                for feat in selected_features
            },
        })

    metrics = {
        "silhouette_score": float(silhouette_score(transformed, labels)),
        "davies_bouldin_index": float(davies_bouldin_score(transformed, labels)),
        "calinski_harabasz_score": float(
            calinski_harabasz_score(transformed, labels)
        ),
        "cluster_distribution": cluster_distribution,
        "cluster_profiles": cluster_profiles,
    }

    metadata = {
        "model_version": data.job_uuid,
        "sector": "pendidikan",
        "target": "student_distribution_cluster",
        "task_type": "clustering",
        "tahun_data": data.tahun,
        "jumlah_wilayah": len(dataframe),
        "jumlah_cluster": data.n_clusters,
        "features": selected_features,
        "metrics": metrics,
        "active": False,
        "limitation": (
            "Cluster menunjukan pola distribusi pendidikan antarwilayah, "
            "bukan kualitas pendidikan atau tingkat kepatuhan."
        ),
        "trained_at_utc": datetime.now(timezone.utc).isoformat(),
    }
    saved = save_candidate_bundle(
        ARTIFACT_DIR,
        BASE_DIR,
        validate_job_uuid(data.job_uuid),
        pipeline,
        metadata,
    )

    return {
        "status": "success",
        "data": {
            **saved,
            "framework": "scikit-learn",
            "parameters": {
                "n_clusters": data.n_clusters,
                "features": selected_features,
                "random_state": 42,
                "n_init": 50,
            },
            "metrics": metrics,
        },
    }


@router.post("/activate-students")
def activate_student_cluster(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="pendidikan",
            expected_target="student_distribution_cluster",
        ),
    }


@router.post("/rollback-students")
def rollback_student_cluster(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pendidikan",
            expected_target="student_distribution_cluster",
        ),
    }


@router.post("/deactivate-students")
def deactivate_student_cluster(data: DeactivateRequestBody | None = None):
    return {
        "status": "success",
        "data": deactivate_active_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            reason=data.reason if data else None,
        ),
    }


@router.post("/verify-students")
def verify_student_cluster(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pendidikan",
            expected_target="student_distribution_cluster",
        ),
    }


# ============================================================
# PIPELINE UTAMA BARU: RANDOM FOREST PENDIDIKAN (SUPERVISED)
# ============================================================

class EducationRfTrainingRequest(UnifiedTrainingContractMixin):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    rows: list[dict]
    dataset_checksum: str | None = None
    target_column: str = "rasio_murid_guru"
    task_mode: Literal["auto", "regression", "classification"] = "auto"
    features: list[str] | None = None
    n_estimators: int = Field(default=150, ge=10, le=500)
    max_depth: int | None = Field(default=10, ge=2, le=30)
    min_samples_split: int = Field(default=2, ge=2, le=20)
    min_samples_leaf: int = Field(default=1, ge=1, le=20)
    random_state: int = Field(default=42, ge=0, le=999999)
    test_size: float = Field(default=0.2, ge=0.15, le=0.4)
    balance_classes: bool = True
    exclude_derived_leakage: Literal[True] = True


class EducationRfPredictRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    rows: list[dict] = Field(min_length=1)


class EducationVersionRfPredictRequest(EducationRfPredictRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


@router.post("/train-rf")
def train_education_rf(data: EducationRfTrainingRequest):
    t_start = time.monotonic()
    job_uuid = validate_job_uuid(data.job_uuid)
    allowed_targets = RF_ALLOWED_NUMERIC_TARGETS | RF_ALLOWED_CATEGORICAL_TARGETS
    if data.target_column not in allowed_targets:
        raise ml_http_error(
            422,
            "INVALID_LABEL",
            f"Target Random Forest pendidikan harus salah satu dari: {', '.join(sorted(allowed_targets))}.",
        )
    if not data.rows:
        raise ml_http_error(422, "INSUFFICIENT_DATA", "Dataset training pendidikan tidak boleh kosong.")

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "REQUESTED", {"sector": "pendidikan", "target": "education_indicator_rf"})
    record_job_stage(job_uuid, "VALIDATING", {"sector": "pendidikan", "target": "education_indicator_rf"})

    is_categorical_target = data.target_column in RF_ALLOWED_CATEGORICAL_TARGETS
    if data.task_mode == "classification":
        resolved_task = "classification"
    elif data.task_mode == "regression":
        resolved_task = "regression"
    else:
        resolved_task = "classification" if is_categorical_target else "regression"

    expected_algorithm = (
        "RandomForestClassifier"
        if resolved_task == "classification"
        else "RandomForestRegressor"
    )
    validate_unified_training_contract(
        data,
        expected_sector="pendidikan",
        expected_target="education_indicator_rf",
        expected_algorithm={"RandomForestClassifier", "RandomForestRegressor"},
        expected_task_type="classification_or_regression",
    )
    if data.algorithm is not None and data.algorithm != expected_algorithm:
        raise ml_http_error(
            422,
            "INVALID_TRAINING_CONTRACT",
            f"Target pendidikan dengan task {resolved_task} harus menggunakan {expected_algorithm}.",
            canonical_code="TARGET_SECTOR_MISMATCH",
        )
    replayed = find_idempotent_candidate_response(
        RF_ARTIFACT_DIR,
        BASE_DIR,
        job_uuid,
        data,
        framework="scikit-learn",
    )
    if replayed is not None:
        return replayed

    leakage_blocked = {data.target_column}
    if data.target_column == "rasio_murid_guru" and data.exclude_derived_leakage:
        leakage_blocked.update({"total_murid", "rasio_guru_murid", "rasio_siswa_guru"})
    elif data.target_column in RF_ALLOWED_CATEGORICAL_TARGETS and data.exclude_derived_leakage:
        leakage_blocked.update({"skor_kondisi_pendidikan", "label_pendidikan", "indeks_kondisi_pendidikan"})

    prep = prepare_training_frame(
        data.rows,
        numeric_candidates=RF_NUMERIC_FEATURE_CANDIDATES,
        categorical_candidates=RF_CATEGORICAL_FEATURE_CANDIDATES,
        explicit_features=list(data.features) if data.features is not None else None,
        target_column=data.target_column,
        blocked_features=leakage_blocked,
        required_columns=[data.target_column],
        min_features=2,
        context="training pendidikan",
    )
    df = prep.dataframe
    selected_features = prep.selected_features
    numeric_features = prep.numeric_features
    categorical_features = prep.categorical_features
    excluded_incomplete = prep.excluded_incomplete_features

    if resolved_task == "classification":
        if len(df) < 10:
            raise ml_http_error(
                422,
                "INSUFFICIENT_DATA",
                "Training RandomForestClassifier pendidikan membutuhkan minimal 10 observasi berlabel.",
            )
        cleaned_target = clean_categorical_series(df[data.target_column])
        if (cleaned_target == "").any():
            raise ml_http_error(422, "INVALID_LABEL", f"Kolom target '{data.target_column}' mengandung nilai kosong.")
        df[data.target_column] = cleaned_target
        if df[data.target_column].nunique() < 2:
            raise ml_http_error(422, "INVALID_LABEL", "Klasifikasi pendidikan membutuhkan minimal 2 kelas target yang berbeda.")
        class_counts = df[data.target_column].value_counts()
        if int(class_counts.min()) < 2:
            raise ml_http_error(422, "INSUFFICIENT_DATA", "Setiap kelas target pendidikan minimal memiliki 2 observasi.")
    else:
        if len(df) < 8:
            raise ml_http_error(
                422,
                "INSUFFICIENT_DATA",
                "Training RandomForestRegressor pendidikan membutuhkan minimal 8 observasi.",
            )
        parsed_target = coerce_strict_numeric_series(df[data.target_column])
        if parsed_target.isnull().any() or (parsed_target <= 0).any():
            raise ml_http_error(
                422,
                "INVALID_LABEL",
                f"Kolom target numerik '{data.target_column}' harus berupa angka > 0 tanpa nilai kosong.",
            )
        df[data.target_column] = parsed_target.to_numpy(dtype=float)

    # Validation split: prefer regional group holdout or time holdout when available
    split_strategy = "random_split"
    if "tahun" in df.columns:
        parsed_tahun = coerce_strict_numeric_series(df["tahun"])
        if not parsed_tahun.isnull().any() and (parsed_tahun % 1 == 0).all() and parsed_tahun.nunique() >= 2:
            sorted_years = sorted(parsed_tahun.astype(int).unique().tolist())
            holdout_year = sorted_years[-1]
            t_mask = parsed_tahun.astype(int) < holdout_year
            v_mask = parsed_tahun.astype(int) == holdout_year
            if int(t_mask.sum()) >= 6 and int(v_mask.sum()) >= 2:
                expected_class_count = int(df[data.target_column].nunique())
                if resolved_task == "regression" or (
                    df.loc[t_mask, data.target_column].nunique() == expected_class_count
                    and df.loc[t_mask, data.target_column].nunique() >= 2
                ):
                    train_df = df[t_mask].copy()
                    test_df = df[v_mask].copy()
                    split_strategy = f"time_based_split(holdout_year={holdout_year})"
                else:
                    train_df = test_df = None
            else:
                train_df = test_df = None
        else:
            train_df = test_df = None
    else:
        train_df = test_df = None

    if train_df is None and "kode_wilayah" in df.columns and df["kode_wilayah"].astype(str).nunique() >= 5:
        gss = GroupShuffleSplit(n_splits=1, test_size=data.test_size, random_state=data.random_state)
        tr_idx, te_idx = next(gss.split(df, groups=df["kode_wilayah"].astype(str)))
        cand_train = df.iloc[tr_idx].copy()
        cand_test = df.iloc[te_idx].copy()
        expected_class_count = int(df[data.target_column].nunique())
        if len(cand_test) >= 2 and (
            resolved_task == "regression"
            or (
                cand_train[data.target_column].nunique() == expected_class_count
                and cand_train[data.target_column].nunique() >= 2
            )
        ):
            train_df = cand_train
            test_df = cand_test
            split_strategy = "region_group_split"

    if train_df is None:
        if resolved_task == "classification":
            n_classes = int(df[data.target_column].nunique())
            test_cnt = max(n_classes, int(round(len(df) * data.test_size)))
            train_df, test_df = train_test_split(
                df,
                test_size=test_cnt,
                random_state=data.random_state,
                stratify=df[data.target_column],
            )
            split_strategy = "stratified_split"
        else:
            train_df, test_df = train_test_split(df, test_size=data.test_size, random_state=data.random_state)
            split_strategy = "random_split"

    preprocessor = build_tabular_preprocessor(numeric_features, categorical_features, scale_numeric=False)
    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "PREPROCESSING", {"task_type": resolved_task, "split_strategy": split_strategy})
    record_job_stage(job_uuid, "TRAINING", {"task_type": resolved_task, "split_strategy": split_strategy})

    ds_class = getattr(data, "dataset_classification", None)
    if not ds_class and isinstance(getattr(data, "target_schema", None), dict):
        ds_class = data.target_schema.get("dataset_classification")

    if resolved_task == "classification":
        le = LabelEncoder()
        y_train = le.fit_transform(train_df[data.target_column].to_numpy())
        y_test = le.transform(test_df[data.target_column].to_numpy())
        estimator = RandomForestClassifier(
            n_estimators=data.n_estimators,
            max_depth=data.max_depth,
            min_samples_split=data.min_samples_split,
            min_samples_leaf=data.min_samples_leaf,
            class_weight="balanced" if data.balance_classes else None,
            random_state=data.random_state,
            n_jobs=1,
        )
        pipeline = Pipeline([("preprocessor", preprocessor), ("rf", estimator)])
        pipeline.fit(train_df[selected_features], y_train)
        y_train_pred = pipeline.predict(train_df[selected_features])
        y_pred = pipeline.predict(test_df[selected_features])
        y_prob = pipeline.predict_proba(test_df[selected_features])
        class_labels = [str(c) for c in le.classes_.tolist()]
        class_dist = {str(k): int(v) for k, v in df[data.target_column].value_counts().items()}

        eval_metrics = evaluate_classification_metrics(
            y_train=y_train,
            y_train_pred=y_train_pred,
            y_test=y_test,
            y_test_pred=y_pred,
            class_labels=class_labels,
            full_class_distribution=class_dist,
            split_strategy=split_strategy,
            y_prob=y_prob,
            dataset_classification=ds_class,
        )
        diagnostic_note = None
        if eval_metrics["accuracy"] == 0.0:
            diagnostic_note = (
                "Akurasi uji 0.0 terjadi karena seluruh sampel uji pada holdout gagal dicocokkan; "
                "hal ini lazim pada dataset uji sintetis kecil atau distribusi kelas uji tidak mencukupi dan memerlukan inspeksi split/data resmi."
            )
        eval_metrics["leakage_assessment"] = {
            "exclude_derived_leakage_enabled": bool(data.exclude_derived_leakage),
            "excluded_features": excluded_incomplete,
            "blocked_columns_excluded": prep.report["leakage_check"]["blocked_columns_excluded"],
            "status": "PASS" if data.exclude_derived_leakage else "WARNING",
            "note": "Fitur turunan langsung atau komposit dari variabel target dipisahkan sebelum pelatihan RF.",
        }
        eval_metrics["diagnostic_note"] = diagnostic_note
        algo_name = "RandomForestClassifier"
        bundle: object = {"pipeline": pipeline, "label_encoder": le}
    else:
        y_train = train_df[data.target_column].to_numpy(dtype=float)
        y_test = test_df[data.target_column].to_numpy(dtype=float)
        estimator = RandomForestRegressor(
            n_estimators=data.n_estimators,
            max_depth=data.max_depth,
            min_samples_split=data.min_samples_split,
            min_samples_leaf=data.min_samples_leaf,
            random_state=data.random_state,
            n_jobs=1,
        )
        pipeline = Pipeline([("preprocessor", preprocessor), ("rf", estimator)])
        pipeline.fit(train_df[selected_features], y_train)
        y_train_pred = pipeline.predict(train_df[selected_features])
        y_pred = pipeline.predict(test_df[selected_features])

        eval_metrics = evaluate_regression_metrics(
            y_train=y_train,
            y_train_pred=y_train_pred,
            y_test=y_test,
            y_test_pred=y_pred,
            split_strategy=split_strategy,
            target_unit="tahun" if data.target_column == "rata_rata_lama_sekolah" else "rasio",
            dataset_classification=ds_class,
        )
        eval_metrics["leakage_assessment"] = {
            "exclude_derived_leakage_enabled": bool(data.exclude_derived_leakage),
            "excluded_features": excluded_incomplete,
            "blocked_columns_excluded": prep.report["leakage_check"]["blocked_columns_excluded"],
            "status": "PASS" if data.exclude_derived_leakage else "WARNING",
            "note": "Kolom target & komponen pembentuk target dipisahkan sebelum pelatihan regresi.",
        }
        eval_metrics["actual_vs_predicted"] = [
            {
                "wilayah": str(test_df.iloc[i].get("nama_wilayah") or test_df.iloc[i].get("kode_wilayah") or f"Observasi {i + 1}"),
                "aktual": round(float(y_test[i]), 4),
                "prediksi": round(float(y_pred[i]), 4),
            }
            for i in range(min(25, len(y_test)))
        ]
        algo_name = "RandomForestRegressor"
        bundle = {"pipeline": pipeline, "label_encoder": None}

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "EVALUATING", {"task_type": resolved_task})

    transformed_names = list(pipeline.named_steps["preprocessor"].get_feature_names_out())
    importances = pipeline.named_steps["rf"].feature_importances_.tolist()
    feature_importance = sorted(
        [
            {"feature": name.split("__", 1)[-1], "importance": round(float(score), 6)}
            for name, score in zip(transformed_names, importances)
        ],
        key=lambda item: item["importance"],
        reverse=True,
    )

    metrics = {
        **eval_metrics,
        "split_strategy": split_strategy,
        "train_samples": int(len(train_df)),
        "test_samples": int(len(test_df)),
        "feature_importance": feature_importance[:15],
        "feature_importance_limitation": FEATURE_IMPORTANCE_LIMITATION,
        "excluded_incomplete_features": excluded_incomplete,
    }
    duration_ms = round((time.monotonic() - t_start) * 1000.0, 2)
    metrics["training_duration_ms"] = duration_ms

    parameters = {
        "target_column": data.target_column,
        "task_mode": resolved_task,
        "features": selected_features,
        "n_estimators": data.n_estimators,
        "max_depth": data.max_depth,
        "min_samples_split": data.min_samples_split,
        "min_samples_leaf": data.min_samples_leaf,
        "random_state": data.random_state,
        "test_size": data.test_size,
        "balance_classes": data.balance_classes,
        "exclude_derived_leakage": data.exclude_derived_leakage,
    }
    metadata = apply_training_contract_metadata(
        {
            "model_version": job_uuid,
            "sector": "pendidikan",
            "target": "education_indicator_rf",
            "task_type": resolved_task,
            "algorithm": algo_name,
            "target_column": data.target_column,
            "features": selected_features,
            "numeric_features": numeric_features,
            "categorical_features": categorical_features,
            "preprocessing": {
                "numeric_features": numeric_features,
                "categorical_features": categorical_features,
                "missing_value_policy": "strict_reject_missing_no_imputation",
                "feature_ordering": selected_features,
            },
            "preprocessing_report": prep.report,
            "parameters": parameters,
            "metrics": metrics,
            "dependency_versions": collect_dependency_versions(),
            "active": False,
            "limitation": (
                f"Model Random Forest memprediksi indikator terukur '{data.target_column}' dari fitur dataset resmi; "
                "tidak mengklaim pengukuran mutu pembelajaran di luar fitur tersebut."
            ),
            "trained_at_utc": datetime.now(timezone.utc).isoformat(),
        },
        data,
        "education_indicator_rf",
        execution_duration_ms=duration_ms,
        diagnostics={
            "split_strategy": split_strategy,
            "train_samples": int(len(train_df)),
            "test_samples": int(len(test_df)),
            "excluded_incomplete_features": excluded_incomplete,
            "preprocessing_report": prep.report,
        },
    )

    ensure_not_cancelled(job_uuid)
    saved = save_candidate_bundle(RF_ARTIFACT_DIR, BASE_DIR, job_uuid, bundle, metadata)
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
        framework="scikit-learn",
        parameters=parameters,
        metrics=metrics,
        diagnostics=metadata.get("diagnostics"),
        execution_duration_ms=duration_ms,
    )


def _run_education_rf_prediction(bundle: object, metadata: dict, data: EducationRfPredictRequest) -> dict:
    verify_bundle_metadata(metadata, "pendidikan", "education_indicator_rf")
    if not isinstance(bundle, dict) or not isinstance(bundle.get("pipeline"), Pipeline):
        raise HTTPException(status_code=503, detail="Artifact model Random Forest pendidikan tidak valid.")

    pipeline: Pipeline = bundle["pipeline"]
    le: LabelEncoder | None = bundle.get("label_encoder")
    features_list: list[str] = list(metadata.get("features") or [])
    numeric_features: list[str] = list(metadata.get("numeric_features") or [])
    categorical_features: list[str] = list(metadata.get("categorical_features") or [])

    df_aligned = prepare_inference_frame(
        data.rows,
        feature_schema=features_list,
        numeric_features=numeric_features,
        categorical_features=categorical_features,
        enforce_pii_check=True,
        context="prediksi pendidikan",
    )

    preds = pipeline.predict(df_aligned)
    task_type = str(metadata.get("task_type") or "regression")
    target_column = str(metadata.get("target_column") or "rasio_murid_guru")
    results = []

    if task_type == "classification" and le is not None:
        probs = pipeline.predict_proba(df_aligned)
        labels = le.inverse_transform(preds)
        class_names = [str(c) for c in le.classes_.tolist()]
        for idx, row in enumerate(data.rows):
            results.append({
                "kode_wilayah": str(row.get("kode_wilayah") or ""),
                "nama_wilayah": str(row.get("nama_wilayah") or row.get("wilayah") or ""),
                "target_column": target_column,
                "predicted_category": str(labels[idx]),
                "confidence": round(float(np.max(probs[idx])), 4),
                "class_probabilities": {
                    name: round(float(probs[idx, c_idx]), 4)
                    for c_idx, name in enumerate(class_names)
                },
            })
    else:
        for idx, row in enumerate(data.rows):
            results.append({
                "kode_wilayah": str(row.get("kode_wilayah") or ""),
                "nama_wilayah": str(row.get("nama_wilayah") or row.get("wilayah") or ""),
                "target_column": target_column,
                "predicted_value": round(float(preds[idx]), 4),
                "unit": "tahun" if target_column == "rata_rata_lama_sekolah" else "rasio",
            })

    return {
        "status": "success",
        "data": {
            "sector": "pendidikan",
            "target": "education_indicator_rf",
            "task_type": task_type,
            "algorithm": str(metadata.get("algorithm") or "RandomForest"),
            "predictions": results,
            "model": {
                "version": str(metadata.get("model_version") or ""),
                "metrics": metadata.get("metrics"),
            },
            "limitation": metadata.get("limitation"),
        },
    }


@router.post("/predict-rf")
def predict_education_rf(data: EducationRfPredictRequest):
    bundle, metadata = load_active_bundle(
        RF_MODEL_PATH,
        RF_METADATA_PATH,
        "Model Random Forest pendidikan belum aktif.",
        expected_sector="pendidikan",
        expected_target="education_indicator_rf",
        allow_fixture_provenance=False,
    )
    return _run_education_rf_prediction(bundle, metadata, data)


@router.post("/predict-rf-by-version")
def predict_education_rf_by_version(data: EducationVersionRfPredictRequest):
    bundle, metadata = load_version_bundle(
        RF_ARTIFACT_DIR,
        RF_MODEL_PATH,
        RF_METADATA_PATH,
        data.candidate_id,
        "Versi model Random Forest pendidikan pada job tidak tersedia.",
        expected_sector="pendidikan",
        expected_target="education_indicator_rf",
    )
    return _run_education_rf_prediction(bundle, metadata, data)


@router.post("/activate-rf")
def activate_education_rf(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            RF_ARTIFACT_DIR,
            RF_MODEL_PATH,
            RF_METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="pendidikan",
            expected_target="education_indicator_rf",
        ),
    }


@router.post("/rollback-rf")
def rollback_education_rf(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            RF_ARTIFACT_DIR,
            RF_MODEL_PATH,
            RF_METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pendidikan",
            expected_target="education_indicator_rf",
        ),
    }


@router.post("/deactivate-rf")
def deactivate_education_rf(data: DeactivateRequestBody | None = None):
    return {
        "status": "success",
        "data": deactivate_active_bundle(
            RF_ARTIFACT_DIR,
            RF_MODEL_PATH,
            RF_METADATA_PATH,
            BASE_DIR,
            reason=data.reason if data else None,
        ),
    }


@router.post("/verify-rf")
def verify_education_rf(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            RF_ARTIFACT_DIR,
            RF_MODEL_PATH,
            RF_METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pendidikan",
            expected_target="education_indicator_rf",
        ),
    }
