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
from sklearn.metrics import (
    confusion_matrix,
    f1_score,
    precision_score,
    recall_score,
    roc_auc_score,
)
from sklearn.model_selection import StratifiedKFold, cross_val_score, train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import LabelEncoder, StandardScaler
from sklearn.utils.class_weight import compute_sample_weight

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
from security import assert_no_pii_dataframe


router = APIRouter(tags=["Kesehatan"])

BASE_DIR, _ARTIFACT_ROOT = resolve_artifact_paths(Path(__file__).resolve().parents[1])
ARTIFACT_DIR = _ARTIFACT_ROOT / "kesehatan"
MODEL_PATH = ARTIFACT_DIR / "xgboost_health_risk.joblib"
METADATA_PATH = ARTIFACT_DIR / "metadata_health_risk.json"

CLUSTER_ARTIFACT_DIR = _ARTIFACT_ROOT / "kesehatan_cluster"
CLUSTER_MODEL_PATH = CLUSTER_ARTIFACT_DIR / "kmeans_health_cluster.joblib"
CLUSTER_METADATA_PATH = CLUSTER_ARTIFACT_DIR / "metadata_health_cluster.json"

ALLOWED_HEALTH_FEATURES = [
    "jumlah_kasus_penyakit",
    "jumlah_faskes",
    "jumlah_rumah_sakit",
    "jumlah_tenaga_medis",
    "rasio_tenaga_medis_per_1000",
    "rasio_faskes_per_10000",
    "indeks_sanitasi",
    "cakupan_kia",
    "jumlah_penduduk",
]
TARGET_COLUMN = "kategori_risiko"


class KesehatanRequest(BaseModel):
    jumlah_penduduk: int
    jumlah_faskes: int
    rasio_dokter_per_1000: float


class HealthTrainingRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    rows: list[dict]
    dataset_checksum: str | None = None
    features: list[str] | None = None
    n_estimators: int = Field(default=100, ge=10, le=500)
    max_depth: int = Field(default=4, ge=2, le=10)
    learning_rate: float = Field(default=0.1, gt=0.0, le=0.5)
    test_size: float = Field(default=0.2, ge=0.15, le=0.4)
    balance_classes: bool = True


class HealthClassifyRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    rows: list[dict] = Field(min_length=1)


class HealthVersionClassifyRequest(HealthClassifyRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


def _import_xgboost():
    try:
        from xgboost import XGBClassifier  # type: ignore
        return XGBClassifier
    except ImportError:
        return None


@router.post("/predict-risk")
def predict_health_risk(data: KesehatanRequest):
    return JSONResponse(
        status_code=501,
        content={
            "status": "error",
            "code": "MODEL_NOT_AVAILABLE",
            "message": "Model prediksi risiko kesehatan belum tersedia.",
            "data": None,
        },
    )


@router.post("/train-risk")
def train_health_risk(data: HealthTrainingRequest):
    job_uuid = validate_job_uuid(data.job_uuid)
    XGBClassifier = _import_xgboost()
    if XGBClassifier is None:
        return JSONResponse(
            status_code=501,
            content={
                "status": "error",
                "code": "DEPENDENCY_NOT_AVAILABLE",
                "message": "Dependensi xgboost belum terpasang di ML Service.",
                "data": None,
            },
        )

    if not data.rows:
        raise HTTPException(status_code=422, detail="Dataset training kesehatan tidak boleh kosong.")

    df = pd.DataFrame(data.rows)
    if TARGET_COLUMN not in df.columns:
        raise HTTPException(
            status_code=422,
            detail=(
                "Kolom target 'kategori_risiko' tidak tersedia. "
                "Training klasifikasi dihentikan sampai dataset memiliki label risiko yang valid."
            ),
        )

    df[TARGET_COLUMN] = clean_categorical_series(df[TARGET_COLUMN])
    if (df[TARGET_COLUMN] == "").any():
        raise HTTPException(
            status_code=422,
            detail="Kolom target 'kategori_risiko' mengandung nilai kosong. Lengkapi label target terlebih dahulu.",
        )

    if data.features is not None:
        invalid_features = [col for col in data.features if col not in ALLOWED_HEALTH_FEATURES or col == TARGET_COLUMN]
        if invalid_features:
            raise HTTPException(
                status_code=422,
                detail=f"Fitur kesehatan tidak diizinkan: {', '.join(invalid_features)}.",
            )

    if len(df) < 12:
        raise HTTPException(
            status_code=422,
            detail="Training klasifikasi risiko kesehatan membutuhkan minimal 12 observasi berlabel.",
        )

    selected_features, _, _, excluded_incomplete = select_complete_features(
        df,
        numeric_candidates=ALLOWED_HEALTH_FEATURES,
        categorical_candidates=[],
        explicit_features=list(data.features) if data.features is not None else None,
        blocked_features={TARGET_COLUMN},
    )

    X = df[selected_features].to_numpy(dtype=float)
    if not np.isfinite(X).all():
        raise HTTPException(status_code=422, detail="Fitur kesehatan mengandung nilai non-finite.")

    label_encoder = LabelEncoder()
    y = label_encoder.fit_transform(df[TARGET_COLUMN].to_numpy())
    class_names = [str(item) for item in label_encoder.classes_.tolist()]
    if len(class_names) < 2:
        raise HTTPException(
            status_code=422,
            detail="Klasifikasi membutuhkan minimal 2 kategori risiko yang berbeda pada target.",
        )

    class_counts = np.bincount(y)
    min_class_count = int(class_counts.min())
    if min_class_count < 2:
        raise HTTPException(
            status_code=422,
            detail="Setiap kategori risiko harus memiliki minimal 2 observasi untuk stratified train/test split.",
        )

    n_classes = len(class_names)
    test_count = max(n_classes, int(round(len(df) * data.test_size)))
    if len(df) - test_count < n_classes:
        test_count = n_classes

    X_train, X_test, y_train, y_test = train_test_split(
        X,
        y,
        test_size=test_count,
        random_state=42,
        stratify=y,
    )

    objective = "binary:logistic" if n_classes == 2 else "multi:softprob"
    eval_metric = "logloss" if n_classes == 2 else "mlogloss"

    clf = XGBClassifier(
        n_estimators=data.n_estimators,
        max_depth=data.max_depth,
        learning_rate=data.learning_rate,
        objective=objective,
        eval_metric=eval_metric,
        random_state=42,
        n_jobs=1,
    )

    sample_weight = (
        compute_sample_weight("balanced", y_train)
        if data.balance_classes
        else None
    )
    clf.fit(X_train, y_train, sample_weight=sample_weight)

    y_pred = clf.predict(X_test)
    y_prob = clf.predict_proba(X_test)

    precision = float(precision_score(y_test, y_pred, average="weighted", zero_division=0))
    recall = float(recall_score(y_test, y_pred, average="weighted", zero_division=0))
    f1 = float(f1_score(y_test, y_pred, average="weighted", zero_division=0))
    cm = confusion_matrix(y_test, y_pred, labels=list(range(n_classes))).tolist()

    roc_auc = None
    roc_auc_note = None
    try:
        if len(np.unique(y_test)) == n_classes:
            if n_classes == 2:
                roc_auc = round(float(roc_auc_score(y_test, y_prob[:, 1])), 4)
            else:
                roc_auc = round(
                    float(roc_auc_score(y_test, y_prob, multi_class="ovr", average="weighted")),
                    4,
                )
        else:
            roc_auc_note = "ROC-AUC tidak dihitung karena data uji tidak mencakup semua kelas."
    except Exception as exc:
        roc_auc_note = f"ROC-AUC tidak tersedia: {exc}"

    cv_f1 = None
    if min_class_count >= 3 and len(df) >= 15:
        n_splits = min(5, min_class_count)
        cv = StratifiedKFold(n_splits=n_splits, shuffle=True, random_state=42)
        cv_scores = cross_val_score(clf, X, y, cv=cv, scoring="f1_weighted")
        cv_f1 = round(float(np.mean(cv_scores)), 4)

    importances = clf.feature_importances_.tolist()
    feature_importance = sorted(
        [
            {"feature": feat, "importance": round(float(score), 6)}
            for feat, score in zip(selected_features, importances)
        ],
        key=lambda item: item["importance"],
        reverse=True,
    )

    metrics = {
        "precision": round(precision, 4),
        "recall": round(recall, 4),
        "f1_score": round(f1, 4),
        "roc_auc": roc_auc,
        "roc_auc_note": roc_auc_note,
        "stratified_cv_f1": cv_f1,
        "confusion_matrix": cm,
        "class_labels": class_names,
        "class_distribution": {
            label: int(count) for label, count in zip(class_names, class_counts.tolist())
        },
        "feature_importance": feature_importance,
        "train_samples": int(len(X_train)),
        "test_samples": int(len(X_test)),
        "excluded_incomplete_features": excluded_incomplete,
    }
    parameters = {
        "n_estimators": data.n_estimators,
        "max_depth": data.max_depth,
        "learning_rate": data.learning_rate,
        "test_size": data.test_size,
        "balance_classes": data.balance_classes,
        "features": selected_features,
    }
    metadata = {
        "model_version": job_uuid,
        "sector": "kesehatan",
        "target": "health_risk_classification",
        "task_type": "classification",
        "algorithm": "XGBoost",
        "features": selected_features,
        "class_labels": class_names,
        "parameters": parameters,
        "metrics": metrics,
        "active": False,
        "limitation": (
            "Klasifikasi risiko kesehatan bersifat agregat wilayah berdasarkan indikator historis, "
            "bukan diagnosis individu atau keputusan klinis."
        ),
        "trained_at_utc": datetime.now(timezone.utc).isoformat(),
    }

    bundle = {
        "model": clf,
        "label_encoder": label_encoder,
        "features": selected_features,
    }
    saved = save_candidate_bundle(ARTIFACT_DIR, BASE_DIR, job_uuid, bundle, metadata)

    return {
        "status": "success",
        "data": {
            **saved,
            "framework": "xgboost",
            "parameters": parameters,
            "metrics": metrics,
        },
    }


def _run_health_classification(bundle: object, metadata: dict, data: HealthClassifyRequest) -> dict:
    if not isinstance(bundle, dict) or "model" not in bundle or "label_encoder" not in bundle:
        raise HTTPException(status_code=503, detail="Format artifact model kesehatan tidak valid.")

    clf = bundle["model"]
    label_encoder = bundle["label_encoder"]
    features_list: list[str] = list(bundle.get("features") or metadata.get("features") or [])

    df = pd.DataFrame(data.rows)
    missing = [col for col in features_list if col not in df.columns]
    if missing:
        raise HTTPException(
            status_code=422,
            detail=f"Input prediksi kesehatan kekurangan kolom wajib: {', '.join(missing)}.",
        )

    X_df = pd.DataFrame({col: coerce_strict_numeric_series(df[col]) for col in features_list})
    if X_df.isnull().any().any():
        raise HTTPException(status_code=422, detail="Seluruh fitur input kesehatan harus berupa angka valid tanpa nilai kosong atau non-finite.")
    X = X_df.to_numpy(dtype=float)

    preds = clf.predict(X)
    probs = clf.predict_proba(X)
    labels = label_encoder.inverse_transform(preds)
    class_names = [str(c) for c in label_encoder.classes_.tolist()]

    importances = getattr(clf, "feature_importances_", None)
    top_factors = (
        sorted(
            [
                {"feature": feat, "importance": round(float(score), 6)}
                for feat, score in zip(features_list, importances.tolist())
            ],
            key=lambda item: item["importance"],
            reverse=True,
        )[:5]
        if importances is not None
        else []
    )

    results = []
    for idx, row in enumerate(data.rows):
        prob_map = {
            class_name: round(float(probs[idx, c_idx]), 4)
            for c_idx, class_name in enumerate(class_names)
        }
        results.append({
            "kode_wilayah": str(row.get("kode_wilayah") or ""),
            "nama_wilayah": str(row.get("nama_wilayah") or ""),
            "risk_category": str(labels[idx]),
            "confidence": round(float(np.max(probs[idx])), 4),
            "class_probabilities": prob_map,
            "contributing_factors": top_factors,
        })

    return {
        "status": "success",
        "data": {
            "sector": "kesehatan",
            "target": "health_risk_classification",
            "task_type": "classification",
            "algorithm": "XGBoost",
            "predictions": results,
            "model": {
                "version": str(metadata.get("model_version") or ""),
                "metrics": metadata.get("metrics"),
            },
            "limitation": metadata.get("limitation"),
        },
    }


@router.post("/classify-risk")
def classify_health_risk(data: HealthClassifyRequest):
    bundle, metadata = load_active_bundle(
        MODEL_PATH,
        METADATA_PATH,
        "Model klasifikasi risiko kesehatan belum aktif.",
    )
    return _run_health_classification(bundle, metadata, data)


@router.post("/classify-risk-by-version")
def classify_health_risk_by_version(data: HealthVersionClassifyRequest):
    bundle, metadata = load_version_bundle(
        ARTIFACT_DIR,
        MODEL_PATH,
        METADATA_PATH,
        data.candidate_id,
        "Versi model klasifikasi kesehatan pada job tidak tersedia.",
    )
    return _run_health_classification(bundle, metadata, data)


@router.post("/activate-risk")
def activate_health_model(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="kesehatan",
            expected_target="health_risk_classification",
        ),
    }


@router.post("/rollback-risk")
def rollback_health_model(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kesehatan",
            expected_target="health_risk_classification",
        ),
    }


@router.post("/deactivate-risk")
def deactivate_health_model(data: DeactivateRequestBody | None = None):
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


@router.post("/verify-risk")
def verify_health_model(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kesehatan",
            expected_target="health_risk_classification",
        ),
    }


# ============================================================
# PIPELINE UTAMA BARU: K-MEANS CLUSTERING KESEHATAN (AGREGAT WILAYAH)
# ============================================================

class HealthClusterTrainingRequest(UnifiedTrainingContractMixin):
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


class HealthClusterPredictRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    rows: list[dict] = Field(min_length=1)


class HealthVersionClusterPredictRequest(HealthClusterPredictRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


def _build_health_kmeans_pipeline(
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
def train_health_clusters(data: HealthClusterTrainingRequest):
    t_start = time.monotonic()
    job_uuid = validate_job_uuid(data.job_uuid)
    validate_unified_training_contract(
        data,
        expected_sector="kesehatan",
        expected_target="health_region_cluster",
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
        raise ml_http_error(422, "INSUFFICIENT_DATA", "Dataset training clustering kesehatan tidak boleh kosong.")

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "REQUESTED", {"sector": "kesehatan", "target": "health_region_cluster"})
    record_job_stage(job_uuid, "VALIDATING", {"sector": "kesehatan", "target": "health_region_cluster"})

    prep = prepare_training_frame(
        data.rows,
        numeric_candidates=ALLOWED_HEALTH_FEATURES,
        categorical_candidates=[],
        explicit_features=list(data.features) if data.features is not None else None,
        min_features=2,
        context="training clustering kesehatan",
    )
    df = prep.dataframe
    numeric_features = prep.numeric_features
    excluded_incomplete = prep.excluded_incomplete_features

    min_required = max(4, data.n_clusters + 2)
    if len(df) < min_required:
        raise ml_http_error(
            422,
            "INSUFFICIENT_DATA",
            f"Training K-Means kesehatan membutuhkan minimal {min_required} observasi wilayah agregat untuk {data.n_clusters} cluster.",
        )

    def _pipeline_factory(n_clusters: int = data.n_clusters, random_state: int = data.random_state) -> Pipeline:
        return _build_health_kmeans_pipeline(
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
        label_prefix="Kelompok Indikator Kesehatan",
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
    has_rate = any("rasio_" in feat or "per_10rb" in feat or "persen_" in feat for feat in numeric_features)
    metrics["denominator_verification"] = {
        "has_normalized_rate_features": has_rate,
        "selected_features": numeric_features,
        "note": (
            "Dataset memuat rasio berbasis penyebut penduduk/kapasitas."
            if has_rate
            else "Fitur berupa hitungan agregat absolut fasilitas/tenaga kesehatan; interpretasi antarwilayah perlu mempertimbangkan ukuran penduduk."
        ),
    }
    metrics["privacy_summary"] = {
        "pii_present": False,
        "granularity": "agregat_wilayah",
        "note": "Zero PII: hanya memanfaatkan agregat fasilitas/tenaga kesehatan wilayah tanpa NIK, nama pasien, maupun nomor rekam medis.",
    }
    metrics["scientific_note"] = (
        "Segmentasi kapasitas layanan kesehatan berbasis agregat wilayah (non-ordinal), bukan klasifikasi klinis individu."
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
            "sector": "kesehatan",
            "target": "health_region_cluster",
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
                "Hasil K-Means merepresentasikan pengelompokan statistik indikator kesehatan agregat wilayah; "
                "bukan diagnosis medis individu maupun status penyakit klinis."
            ),
            "trained_at_utc": datetime.now(timezone.utc).isoformat(),
        },
        data,
        "health_region_cluster",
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


def _run_health_cluster_inference(pipeline: object, metadata: dict, data: HealthClusterPredictRequest) -> dict:
    verify_bundle_metadata(metadata, "kesehatan", "health_region_cluster", "K-Means")
    if not isinstance(pipeline, Pipeline) or "kmeans" not in pipeline.named_steps:
        raise HTTPException(status_code=503, detail="Artifact model clustering kesehatan tidak valid.")

    features_list: list[str] = list(metadata.get("features") or [])
    X_df = prepare_inference_frame(
        data.rows,
        feature_schema=features_list,
        numeric_features=features_list,
        categorical_features=[],
        enforce_pii_check=True,
        context="clustering kesehatan",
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
            "Klaster Kesehatan",
        )
        results.append({
            "kode_wilayah": str(row.get("kode_wilayah") or ""),
            "nama_wilayah": str(row.get("nama_wilayah") or row.get("wilayah") or ""),
            "cluster_id": cid,
            "cluster_name": cluster_name,
            "interpretation_label": interpretation_label,
            "centroid_distance": round(dist, 6),
        })

    return {
        "status": "success",
        "data": {
            "sector": "kesehatan",
            "target": "health_region_cluster",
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
def cluster_health(data: HealthClusterPredictRequest):
    pipeline, metadata = load_active_bundle(
        CLUSTER_MODEL_PATH,
        CLUSTER_METADATA_PATH,
        "Model clustering K-Means kesehatan belum aktif.",
        expected_sector="kesehatan",
        expected_target="health_region_cluster",
        expected_algorithm="K-Means",
        allow_fixture_provenance=False,
    )
    return _run_health_cluster_inference(pipeline, metadata, data)


@router.post("/cluster-by-version")
def cluster_health_by_version(data: HealthVersionClusterPredictRequest):
    pipeline, metadata = load_version_bundle(
        CLUSTER_ARTIFACT_DIR,
        CLUSTER_MODEL_PATH,
        CLUSTER_METADATA_PATH,
        data.candidate_id,
        "Versi model clustering kesehatan pada job tidak tersedia.",
        expected_sector="kesehatan",
        expected_target="health_region_cluster",
        expected_algorithm="K-Means",
    )
    return _run_health_cluster_inference(pipeline, metadata, data)


@router.post("/activate-clusters")
def activate_health_clusters(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            CLUSTER_ARTIFACT_DIR,
            CLUSTER_MODEL_PATH,
            CLUSTER_METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="kesehatan",
            expected_target="health_region_cluster",
        ),
    }


@router.post("/rollback-clusters")
def rollback_health_clusters(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            CLUSTER_ARTIFACT_DIR,
            CLUSTER_MODEL_PATH,
            CLUSTER_METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kesehatan",
            expected_target="health_region_cluster",
        ),
    }


@router.post("/deactivate-clusters")
def deactivate_health_clusters(data: DeactivateRequestBody | None = None):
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
def verify_health_clusters(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            CLUSTER_ARTIFACT_DIR,
            CLUSTER_MODEL_PATH,
            CLUSTER_METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kesehatan",
            expected_target="health_region_cluster",
        ),
    }
