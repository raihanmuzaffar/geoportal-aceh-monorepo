from datetime import datetime, timezone
from pathlib import Path
import time
from typing import Literal

from fastapi import APIRouter, HTTPException
from fastapi.responses import JSONResponse
import numpy as np
import pandas as pd
from pydantic import BaseModel, ConfigDict, Field
from sklearn.cluster import KMeans
from sklearn.compose import ColumnTransformer
from sklearn.ensemble import RandomForestRegressor
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.model_selection import train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder, StandardScaler

from core.errors import ml_http_error
from core.preprocessing import prepare_inference_frame, prepare_training_frame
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
    select_complete_features,
    validate_job_uuid,
    validate_unified_training_contract,
    verify_artifact_bundle,
    verify_bundle_metadata,
)
from routers.training_control import ensure_not_cancelled, record_job_stage


router = APIRouter(tags=["Pertanian"])

BASE_DIR, _ARTIFACT_ROOT = resolve_artifact_paths(Path(__file__).resolve().parents[1])
ARTIFACT_DIR = _ARTIFACT_ROOT / "pertanian"
MODEL_PATH = ARTIFACT_DIR / "rf_agricultural_productivity.joblib"
METADATA_PATH = ARTIFACT_DIR / "metadata_agricultural_productivity.json"

CLUSTER_ARTIFACT_DIR = _ARTIFACT_ROOT / "pertanian_cluster"
CLUSTER_MODEL_PATH = CLUSTER_ARTIFACT_DIR / "kmeans_agricultural_cluster.joblib"
CLUSTER_METADATA_PATH = CLUSTER_ARTIFACT_DIR / "metadata_agricultural_cluster.json"

CLUSTER_NUMERIC_FEATURE_CANDIDATES = [
    "luas_tanam_ha",
    "luas_panen_ha",
    "luas_ha",
    "produksi_ton",
    "produksi_padi",
    "produktivitas",
    "curah_hujan_mm",
    "suhu_c",
]

ALLOWED_TARGETS = ["produktivitas", "produksi_ton"]
NUMERIC_FEATURE_CANDIDATES = [
    "luas_tanam_ha",
    "luas_panen_ha",
    "luas_ha",
    "produksi_ton",
    "curah_hujan_mm",
    "suhu_c",
    "tahun",
]
CATEGORICAL_FEATURE_CANDIDATES = [
    "komoditas",
    "jenis_lahan",
    "musim_tanam",
]


class PertanianRequest(BaseModel):
    curah_hujan_mm: float
    suhu_rata_rata: float
    ph_tanah: float


class AgricultureTrainingRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    rows: list[dict]
    dataset_checksum: str | None = None
    target_column: str = "produktivitas"
    features: list[str] | None = None
    n_estimators: int = Field(default=150, ge=10, le=500)
    max_depth: int | None = Field(default=10, ge=2, le=30)
    min_samples_split: int = Field(default=2, ge=2, le=20)
    test_size: float = Field(default=0.2, ge=0.15, le=0.4)
    exclude_derived_leakage: bool = True


class AgriculturePredictRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    rows: list[dict] = Field(min_length=1)


class AgricultureVersionPredictRequest(AgriculturePredictRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


@router.post("/recommend-crop")
def recommend_crop(data: PertanianRequest):
    return JSONResponse(
        status_code=501,
        content={
            "status": "error",
            "code": "MODEL_NOT_AVAILABLE",
            "message": "Model rekomendasi tanaman belum tersedia.",
            "data": None,
        },
    )


@router.post("/train-productivity")
def train_agriculture_productivity(data: AgricultureTrainingRequest):
    job_uuid = validate_job_uuid(data.job_uuid)
    if data.target_column not in ALLOWED_TARGETS:
        raise HTTPException(
            status_code=422,
            detail=f"Target prediksi pertanian harus salah satu dari: {', '.join(ALLOWED_TARGETS)}.",
        )

    if not data.rows:
        raise HTTPException(status_code=422, detail="Dataset training pertanian tidak boleh kosong.")

    df = pd.DataFrame(data.rows)
    if data.target_column not in df.columns:
        raise HTTPException(
            status_code=422,
            detail=f"Kolom target '{data.target_column}' tidak ditemukan pada dataset.",
        )

    df[data.target_column] = coerce_strict_numeric_series(df[data.target_column])
    if df[data.target_column].isnull().any():
        raise HTTPException(
            status_code=422,
            detail=f"Kolom target '{data.target_column}' harus berupa angka valid tanpa nilai kosong.",
        )
    if (df[data.target_column] <= 0).any():
        raise HTTPException(
            status_code=422,
            detail=f"Nilai target '{data.target_column}' harus lebih dari nol.",
        )

    all_allowed = NUMERIC_FEATURE_CANDIDATES + CATEGORICAL_FEATURE_CANDIDATES
    leakage_blocked = {data.target_column}
    if data.target_column == "produktivitas" and data.exclude_derived_leakage:
        leakage_blocked.add("produksi_ton")

    if data.features is not None:
        invalid = [col for col in data.features if col not in all_allowed]
        if invalid:
            raise HTTPException(
                status_code=422,
                detail=f"Fitur pertanian tidak diizinkan: {', '.join(invalid)}.",
            )
        leaked = [col for col in data.features if col in leakage_blocked]
        if leaked:
            raise HTTPException(
                status_code=422,
                detail=f"Kolom berikut dilarang sebagai fitur karena data leakage: {', '.join(leaked)}.",
            )

    if len(df) < 10:
        raise HTTPException(
            status_code=422,
            detail="Training Random Forest Regression pertanian membutuhkan minimal 10 observasi.",
        )

    selected_features, numeric_features, categorical_features, excluded_incomplete = select_complete_features(
        df,
        numeric_candidates=NUMERIC_FEATURE_CANDIDATES,
        categorical_candidates=CATEGORICAL_FEATURE_CANDIDATES,
        explicit_features=list(data.features) if data.features is not None else None,
        blocked_features=leakage_blocked,
    )

    # Time-based split when multiple years are present, complete, and yield valid train/test sizes
    split_strategy = "random_split"
    if "tahun" in df.columns:
        parsed_tahun = coerce_strict_numeric_series(df["tahun"])
        if (
            not parsed_tahun.isnull().any()
            and (parsed_tahun % 1 == 0).all()
            and parsed_tahun.nunique() >= 2
        ):
            df["tahun"] = parsed_tahun.astype(int)
            sorted_years = sorted(df["tahun"].unique().tolist())
            holdout_year = sorted_years[-1]
            train_mask = df["tahun"] < holdout_year
            test_mask = df["tahun"] == holdout_year
            if int(train_mask.sum()) >= 6 and int(test_mask.sum()) >= 2:
                train_df = df[train_mask].copy()
                test_df = df[test_mask].copy()
                split_strategy = f"time_based_split(holdout_year={int(holdout_year)})"
            else:
                train_df, test_df = train_test_split(df, test_size=data.test_size, random_state=42)
        else:
            train_df, test_df = train_test_split(df, test_size=data.test_size, random_state=42)
    else:
        train_df, test_df = train_test_split(df, test_size=data.test_size, random_state=42)

    transformers = []
    if numeric_features:
        transformers.append(("num", "passthrough", numeric_features))
    if categorical_features:
        transformers.append((
            "cat",
            OneHotEncoder(handle_unknown="ignore", sparse_output=False),
            categorical_features,
        ))

    preprocessor = ColumnTransformer(transformers=transformers, remainder="drop")
    regressor = RandomForestRegressor(
        n_estimators=data.n_estimators,
        max_depth=data.max_depth,
        min_samples_split=data.min_samples_split,
        random_state=42,
        n_jobs=1,
    )
    pipeline = Pipeline([
        ("preprocessor", preprocessor),
        ("rf", regressor),
    ])

    X_train = train_df[selected_features]
    y_train = train_df[data.target_column].to_numpy(dtype=float)
    X_test = test_df[selected_features]
    y_test = test_df[data.target_column].to_numpy(dtype=float)

    pipeline.fit(X_train, y_train)
    y_pred = pipeline.predict(X_test)

    mae = round(float(mean_absolute_error(y_test, y_pred)), 4)
    rmse = round(float(np.sqrt(mean_squared_error(y_test, y_pred))), 4)
    r2 = round(float(r2_score(y_test, y_pred)), 4) if len(y_test) >= 2 else None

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

    actual_vs_predicted = [
        {
            "wilayah": str(test_df.iloc[i].get("nama_wilayah") or test_df.iloc[i].get("wilayah") or f"Observasi {i + 1}"),
            "tahun": (
                int(test_df.iloc[i]["tahun"])
                if "tahun" in test_df.columns
                and pd.notna(test_df.iloc[i]["tahun"])
                and isinstance(test_df.iloc[i]["tahun"], (int, float, np.integer, np.floating))
                and np.isfinite(float(test_df.iloc[i]["tahun"]))
                else None
            ),
            "komoditas": str(test_df.iloc[i]["komoditas"]) if "komoditas" in test_df.columns else None,
            "aktual": round(float(y_test[i]), 4),
            "prediksi": round(float(y_pred[i]), 4),
        }
        for i in range(min(25, len(y_test)))
    ]

    metrics = {
        "mae": mae,
        "rmse": rmse,
        "r2": r2,
        "split_strategy": split_strategy,
        "train_samples": int(len(train_df)),
        "test_samples": int(len(test_df)),
        "feature_importance": feature_importance[:15],
        "actual_vs_predicted": actual_vs_predicted,
        "excluded_incomplete_features": excluded_incomplete,
    }
    parameters = {
        "target_column": data.target_column,
        "features": selected_features,
        "n_estimators": data.n_estimators,
        "max_depth": data.max_depth,
        "min_samples_split": data.min_samples_split,
        "exclude_derived_leakage": data.exclude_derived_leakage,
    }
    metadata = {
        "model_version": job_uuid,
        "sector": "pertanian",
        "target": "agricultural_productivity",
        "task_type": "regression",
        "algorithm": "RandomForestRegressor",
        "target_column": data.target_column,
        "features": selected_features,
        "numeric_features": numeric_features,
        "categorical_features": categorical_features,
        "parameters": parameters,
        "metrics": metrics,
        "active": False,
        "limitation": (
            "Prediksi produktivitas bergantung pada kelengkapan data historis agronomi dan cuaca pada dataset latih."
        ),
        "trained_at_utc": datetime.now(timezone.utc).isoformat(),
    }

    saved = save_candidate_bundle(ARTIFACT_DIR, BASE_DIR, job_uuid, pipeline, metadata)

    return {
        "status": "success",
        "data": {
            **saved,
            "framework": "scikit-learn",
            "parameters": parameters,
            "metrics": metrics,
        },
    }


def _run_agriculture_prediction(pipeline: object, metadata: dict, data: AgriculturePredictRequest) -> dict:
    if not isinstance(pipeline, Pipeline):
        raise HTTPException(status_code=503, detail="Artifact model pertanian bukan Scikit-learn Pipeline.")

    features_list: list[str] = list(metadata.get("features") or [])
    numeric_features: list[str] = list(metadata.get("numeric_features") or [])
    categorical_features: list[str] = list(metadata.get("categorical_features") or [])

    df = pd.DataFrame(data.rows)
    missing = [col for col in features_list if col not in df.columns]
    if missing:
        raise HTTPException(
            status_code=422,
            detail=f"Input prediksi pertanian kekurangan kolom wajib: {', '.join(missing)}.",
        )

    for col in numeric_features:
        df[col] = coerce_strict_numeric_series(df[col])
        if df[col].isnull().any():
            raise HTTPException(status_code=422, detail=f"Kolom input '{col}' harus berupa angka valid tanpa nilai kosong atau non-finite.")
    for col in categorical_features:
        df[col] = clean_categorical_series(df[col])
        if (df[col] == "").any():
            raise HTTPException(status_code=422, detail=f"Kolom input '{col}' tidak boleh kosong.")

    preds = pipeline.predict(df[features_list])
    target_column = str(metadata.get("target_column") or "produktivitas")
    unit = "ton/ha" if target_column == "produktivitas" else "ton"

    results = []
    for idx, row in enumerate(data.rows):
        results.append({
            "kode_wilayah": str(row.get("kode_wilayah") or ""),
            "nama_wilayah": str(row.get("nama_wilayah") or row.get("wilayah") or ""),
            "komoditas": row.get("komoditas"),
            "target_column": target_column,
            "predicted_value": round(float(preds[idx]), 4),
            "unit": unit,
        })

    return {
        "status": "success",
        "data": {
            "sector": "pertanian",
            "target": "agricultural_productivity",
            "task_type": "regression",
            "algorithm": "RandomForestRegressor",
            "predictions": results,
            "model": {
                "version": str(metadata.get("model_version") or ""),
                "metrics": metadata.get("metrics"),
            },
        },
    }


@router.post("/predict-productivity")
def predict_agriculture_productivity(data: AgriculturePredictRequest):
    pipeline, metadata = load_active_bundle(
        MODEL_PATH,
        METADATA_PATH,
        "Model prediksi produktivitas pertanian belum aktif.",
    )
    return _run_agriculture_prediction(pipeline, metadata, data)


@router.post("/predict-productivity-by-version")
def predict_agriculture_productivity_by_version(data: AgricultureVersionPredictRequest):
    pipeline, metadata = load_version_bundle(
        ARTIFACT_DIR,
        MODEL_PATH,
        METADATA_PATH,
        data.candidate_id,
        "Versi model pertanian pada job tidak tersedia.",
    )
    return _run_agriculture_prediction(pipeline, metadata, data)


@router.post("/activate-productivity")
def activate_agriculture_model(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="pertanian",
            expected_target="agricultural_productivity",
        ),
    }


@router.post("/rollback-productivity")
def rollback_agriculture_model(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pertanian",
            expected_target="agricultural_productivity",
        ),
    }


@router.post("/deactivate-productivity")
def deactivate_agriculture_model(data: DeactivateRequestBody | None = None):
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


@router.post("/verify-productivity")
def verify_agriculture_model(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pertanian",
            expected_target="agricultural_productivity",
        ),
    }


# ============================================================
# PIPELINE UTAMA BARU: K-MEANS CLUSTERING PERTANIAN
# ============================================================

class AgricultureClusterTrainingRequest(UnifiedTrainingContractMixin):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    rows: list[dict]
    dataset_checksum: str | None = None
    n_clusters: int = Field(default=3, ge=2, le=6)
    init: Literal["k-means++", "random"] = "k-means++"
    n_init: int = Field(default=50, ge=10, le=100)
    max_iter: int = Field(default=300, ge=100, le=1000)
    random_state: int = Field(default=42, ge=0, le=999999)
    use_standard_scaler: Literal[True] = True
    evaluate_k_candidates: bool = False
    features: list[str] | None = None
    tahun: int | None = Field(default=None, ge=1945, le=2100)


class AgricultureClusterPredictRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    rows: list[dict] = Field(min_length=1)


class AgricultureVersionClusterPredictRequest(AgricultureClusterPredictRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


def _build_agri_kmeans_pipeline(
    n_clusters: int = 3,
    random_state: int = 42,
    init: str = "k-means++",
    n_init: int = 50,
    max_iter: int = 300,
) -> Pipeline:
    return Pipeline([
        ("scaler", StandardScaler()),
        ("kmeans", KMeans(n_clusters=n_clusters, init=init, n_init=n_init, max_iter=max_iter, random_state=random_state)),
    ])


@router.post("/train-clusters")
def train_agriculture_clusters(data: AgricultureClusterTrainingRequest):
    t_start = time.monotonic()
    job_uuid = validate_job_uuid(data.job_uuid)
    validate_unified_training_contract(
        data,
        expected_sector="pertanian",
        expected_target="agriculture_region_cluster",
        expected_algorithm="K-Means",
        expected_task_type="clustering",
    )
    replayed = find_idempotent_candidate_response(
        CLUSTER_ARTIFACT_DIR,
        BASE_DIR,
        job_uuid,
        data,
        framework="scikit-learn",
    )
    if replayed is not None:
        return replayed

    if not data.rows:
        raise ml_http_error(422, "INSUFFICIENT_DATA", "Dataset training clustering pertanian tidak boleh kosong.")

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "REQUESTED", {"sector": "pertanian", "target": "agriculture_region_cluster"})
    record_job_stage(job_uuid, "VALIDATING", {"sector": "pertanian", "target": "agriculture_region_cluster"})

    prep = prepare_training_frame(
        data.rows,
        numeric_candidates=CLUSTER_NUMERIC_FEATURE_CANDIDATES,
        categorical_candidates=[],
        explicit_features=list(data.features) if data.features is not None else None,
        min_features=2,
        context="training clustering pertanian",
    )
    df = prep.dataframe
    numeric_features = prep.numeric_features
    excluded_incomplete = prep.excluded_incomplete_features

    min_required = max(4, data.n_clusters + 2)
    if len(df) < min_required:
        raise ml_http_error(
            422,
            "INSUFFICIENT_DATA",
            f"Training K-Means pertanian membutuhkan minimal {min_required} observasi wilayah/komoditas untuk {data.n_clusters} cluster.",
        )

    def _pipeline_factory(n_clusters: int = data.n_clusters, random_state: int = data.random_state) -> Pipeline:
        return _build_agri_kmeans_pipeline(
            n_clusters=n_clusters,
            random_state=random_state,
            init=data.init if data.init in ("k-means++", "random") else "k-means++",
            n_init=data.n_init,
            max_iter=data.max_iter,
        )

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "PREPROCESSING", {"n_clusters": data.n_clusters, "sample_count": int(len(df))})
    record_job_stage(job_uuid, "TRAINING", {"n_clusters": data.n_clusters, "sample_count": int(len(df))})

    feature_array = df[numeric_features].to_numpy(dtype=float)
    pipeline = _pipeline_factory(n_clusters=data.n_clusters, random_state=data.random_state)
    labels = pipeline.fit_predict(feature_array)
    transformed = pipeline[:-1].transform(feature_array)
    kmeans_step = pipeline.named_steps["kmeans"]
    inertia = float(kmeans_step.inertia_)

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "EVALUATING")

    ds_class = getattr(data, "dataset_classification", None)
    if not ds_class and isinstance(getattr(data, "target_schema", None), dict):
        ds_class = data.target_schema.get("dataset_classification")

    metrics = evaluate_kmeans_clustering(
        dataframe=df,
        selected_features=numeric_features,
        transformed=transformed,
        labels=labels,
        inertia=inertia,
        pipeline_factory=_pipeline_factory,
        feature_array=feature_array,
        n_clusters=data.n_clusters,
        label_prefix="Klaster Pertanian",
        cluster_centers_standardized=kmeans_step.cluster_centers_,
        dataset_classification=ds_class,
    )
    candidate_k_evals: list[dict] = []
    if data.evaluate_k_candidates:
        max_k = min(6, len(feature_array) - 1)
        if max_k >= 2:
            candidate_k_evals = evaluate_kmeans_k_candidates(
                pipeline_factory=_pipeline_factory,
                feature_array=feature_array,
                k_range=range(2, max_k + 1),
                cancel_check=lambda: ensure_not_cancelled(job_uuid),
            )
    metrics["candidate_k_evaluations"] = candidate_k_evals
    metrics["excluded_incomplete_features"] = excluded_incomplete
    metrics["sample_count"] = int(len(df))
    has_area = any(col in numeric_features for col in ("luas_tanam_ha", "luas_panen_ha", "luas_ha"))
    has_prod = any(col in numeric_features for col in ("produksi_ton", "produksi_padi"))
    has_yield = "produktivitas" in numeric_features
    metrics["unit_comparability_note"] = (
        "Fitur terstandarisasi mencakup skala produksi/luas yang lengkap dan dapat dibandingkan."
        if (has_area and (has_prod or has_yield))
        else "Periksa komparabilitas satuan indikator pertanian apabila hanya sebagian dimensi produksi/luas yang tersedia."
    )
    metrics["scientific_note"] = (
        "Klaster wilayah pertanian bersifat non-ordinal berdasarkan centroid fitur terstandarisasi; tidak mengklaim kelas produktivitas kausal."
    )
    duration_ms = round((time.monotonic() - t_start) * 1000.0, 2)
    metrics["training_duration_ms"] = duration_ms

    parameters = {
        "n_clusters": data.n_clusters,
        "init": data.init if data.init in ("k-means++", "random") else "k-means++",
        "n_init": data.n_init,
        "max_iter": data.max_iter,
        "random_state": data.random_state,
        "use_standard_scaler": True,
        "evaluate_k_candidates": data.evaluate_k_candidates,
        "features": numeric_features,
    }
    metadata = apply_training_contract_metadata(
        {
            "model_version": job_uuid,
            "sector": "pertanian",
            "target": "agriculture_region_cluster",
            "task_type": "clustering",
            "algorithm": "K-Means",
            "tahun_data": data.tahun,
            "jumlah_wilayah": int(len(df)),
            "jumlah_cluster": data.n_clusters,
            "features": numeric_features,
            "preprocessing": {
                "standard_scaler": True,
                "missing_value_policy": "strict_reject_missing_no_imputation",
                "feature_ordering": numeric_features,
            },
            "preprocessing_report": prep.report,
            "parameters": parameters,
            "metrics": metrics,
            "dependency_versions": collect_dependency_versions(),
            "active": False,
            "limitation": (
                "Hasil K-Means merepresentasikan pengelompokan indikator usaha tani berbasis fitur tersedia, "
                "bukan prediksi angka produktivitas atau hasil panen."
            ),
            "trained_at_utc": datetime.now(timezone.utc).isoformat(),
        },
        data,
        "agriculture_region_cluster",
        execution_duration_ms=duration_ms,
        diagnostics={
            "excluded_incomplete_features": excluded_incomplete,
            "candidate_k_evaluations": candidate_k_evals,
            "preprocessing_report": prep.report,
        },
    )

    ensure_not_cancelled(job_uuid)
    saved = save_candidate_bundle(CLUSTER_ARTIFACT_DIR, BASE_DIR, job_uuid, pipeline, metadata)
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


def _run_agriculture_cluster_inference(pipeline: object, metadata: dict, data: AgricultureClusterPredictRequest) -> dict:
    verify_bundle_metadata(metadata, "pertanian", "agriculture_region_cluster", "K-Means")
    if not isinstance(pipeline, Pipeline) or "kmeans" not in pipeline.named_steps:
        raise HTTPException(status_code=503, detail="Artifact model clustering pertanian tidak valid.")

    features_list: list[str] = list(metadata.get("features") or [])
    X_df = prepare_inference_frame(
        data.rows,
        feature_schema=features_list,
        numeric_features=features_list,
        categorical_features=[],
        enforce_pii_check=True,
        context="clustering pertanian",
    )

    X = X_df.to_numpy(dtype=float)
    labels = pipeline.predict(X)
    transformed = pipeline[:-1].transform(X)
    centers = pipeline.named_steps["kmeans"].cluster_centers_
    profiles = metadata.get("metrics", {}).get("cluster_profiles", [])

    results = []
    for idx, row in enumerate(data.rows):
        cid = int(labels[idx])
        dist = float(np.linalg.norm(transformed[idx] - centers[cid]))
        profile = next((p for p in profiles if int(p.get("cluster_id", -1)) == cid), None)
        cluster_name, interpretation_label, _ = neutralize_cluster_profile(
            profile,
            cid,
            "Klaster Pertanian",
        )
        results.append({
            "kode_wilayah": str(row.get("kode_wilayah") or ""),
            "nama_wilayah": str(row.get("nama_wilayah") or row.get("wilayah") or ""),
            "komoditas": row.get("komoditas"),
            "cluster_id": cid,
            "cluster_name": cluster_name,
            "interpretation_label": interpretation_label,
            "centroid_distance": round(dist, 6),
        })

    return {
        "status": "success",
        "data": {
            "sector": "pertanian",
            "target": "agriculture_region_cluster",
            "task_type": "clustering",
            "algorithm": "K-Means",
            "predictions": results,
            "model": {
                "version": str(metadata.get("model_version") or ""),
                "metrics": metadata.get("metrics"),
            },
            "limitation": metadata.get("limitation"),
        },
    }


@router.post("/cluster")
def cluster_agriculture(data: AgricultureClusterPredictRequest):
    pipeline, metadata = load_active_bundle(
        CLUSTER_MODEL_PATH,
        CLUSTER_METADATA_PATH,
        "Model clustering K-Means pertanian belum aktif.",
        expected_sector="pertanian",
        expected_target="agriculture_region_cluster",
        expected_algorithm="K-Means",
        allow_fixture_provenance=False,
    )
    return _run_agriculture_cluster_inference(pipeline, metadata, data)


@router.post("/cluster-by-version")
def cluster_agriculture_by_version(data: AgricultureVersionClusterPredictRequest):
    pipeline, metadata = load_version_bundle(
        CLUSTER_ARTIFACT_DIR,
        CLUSTER_MODEL_PATH,
        CLUSTER_METADATA_PATH,
        data.candidate_id,
        "Versi model clustering pertanian pada job tidak tersedia.",
        expected_sector="pertanian",
        expected_target="agriculture_region_cluster",
        expected_algorithm="K-Means",
    )
    return _run_agriculture_cluster_inference(pipeline, metadata, data)


@router.post("/activate-clusters")
def activate_agriculture_clusters(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            CLUSTER_ARTIFACT_DIR,
            CLUSTER_MODEL_PATH,
            CLUSTER_METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="pertanian",
            expected_target="agriculture_region_cluster",
        ),
    }


@router.post("/rollback-clusters")
def rollback_agriculture_clusters(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            CLUSTER_ARTIFACT_DIR,
            CLUSTER_MODEL_PATH,
            CLUSTER_METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pertanian",
            expected_target="agriculture_region_cluster",
        ),
    }


@router.post("/deactivate-clusters")
def deactivate_agriculture_clusters(data: DeactivateRequestBody | None = None):
    return {
        "status": "success",
        "data": deactivate_active_bundle(
            CLUSTER_ARTIFACT_DIR,
            CLUSTER_MODEL_PATH,
            CLUSTER_METADATA_PATH,
            BASE_DIR,
            reason=data.reason if data else None,
        ),
    }


@router.post("/verify-clusters")
def verify_agriculture_clusters(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            CLUSTER_ARTIFACT_DIR,
            CLUSTER_MODEL_PATH,
            CLUSTER_METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="pertanian",
            expected_target="agriculture_region_cluster",
        ),
    }
