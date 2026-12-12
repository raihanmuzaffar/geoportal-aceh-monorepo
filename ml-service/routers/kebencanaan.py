from collections import deque
from datetime import datetime, timezone
from pathlib import Path
import time
from typing import Any, Literal

from fastapi import APIRouter, HTTPException
from fastapi.responses import JSONResponse
import numpy as np
import pandas as pd
from pydantic import BaseModel, ConfigDict, Field
from sklearn.compose import ColumnTransformer
from sklearn.ensemble import RandomForestClassifier
from sklearn.metrics import (
    accuracy_score,
    classification_report,
    confusion_matrix,
    f1_score,
    precision_score,
    recall_score,
    roc_auc_score,
    silhouette_score,
)
from sklearn.model_selection import GroupShuffleSplit, train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import LabelEncoder, OneHotEncoder

from core.errors import ml_http_error
from core.evaluation import FEATURE_IMPORTANCE_LIMITATION, evaluate_classification_metrics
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
    compute_multiclass_brier_score,
    deactivate_active_bundle,
    load_active_bundle,
    load_version_bundle,
    resolve_artifact_paths,
    rollback_active_bundle,
    save_candidate_bundle,
    select_complete_features,
    find_idempotent_candidate_response,
    validate_job_uuid,
    validate_unified_training_contract,
    verify_artifact_bundle,
    verify_bundle_metadata,
)
from routers.training_control import ensure_not_cancelled, record_job_stage


router = APIRouter()

BASE_DIR, _ARTIFACT_ROOT = resolve_artifact_paths(Path(__file__).resolve().parents[1])
ARTIFACT_DIR = _ARTIFACT_ROOT / "kebencanaan"
MODEL_PATH = ARTIFACT_DIR / "stdbscan_disaster_hotspots.joblib"
METADATA_PATH = ARTIFACT_DIR / "metadata_disaster_hotspots.json"

RF_ARTIFACT_DIR = _ARTIFACT_ROOT / "kebencanaan_rf"
RF_MODEL_PATH = RF_ARTIFACT_DIR / "rf_disaster_risk.joblib"
RF_METADATA_PATH = RF_ARTIFACT_DIR / "metadata_disaster_risk.json"

EARTH_RADIUS_KM = 6371.0088
MAX_HOTSPOT_ROWS = 5000

DISASTER_ALLOWED_TARGETS = {"kategori_risiko", "tingkat_risiko", "risk_level"}
POST_EVENT_LEAKAGE_COLUMNS = {
    "korban_jiwa",
    "korban_meninggal",
    "korban_luka",
    "korban_mengungsi",
    "pengungsi",
    "warga_terdampak",
    "kerusakan_rumah",
    "rumah_rusak",
    "kerusakan_fasilitas",
    "kerugian_material",
    "kerugian_rp",
    "nilai_kerusakan",
    "dampak_kejadian",
    "damage_idr",
}
RF_DISASTER_NUMERIC_CANDIDATES = [
    "latitude",
    "longitude",
    "elevasi_m",
    "kemiringan_lereng_deg",
    "curah_hujan_mm",
    "jarak_sungai_km",
    "frekuensi_historis",
    "bulan",
]
RF_DISASTER_CATEGORICAL_CANDIDATES = [
    "jenis_bencana",
    "musim",
]


class KebencanaanRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    disaster_type: Literal["Banjir", "Gempa", "Longsor"]
    latitude: float = Field(ge=-90, le=90)
    longitude: float = Field(ge=-180, le=180)
    rainfall_mm: float | None = Field(default=None, ge=0)
    elevation_m: float | None = None
    slope_deg: float | None = Field(default=None, ge=0, le=90)
    features: dict[str, Any] | None = None


class DisasterHotspotTrainingRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    rows: list[dict] = Field(max_length=MAX_HOTSPOT_ROWS)
    dataset_checksum: str | None = None
    eps_spatial_km: float = Field(default=15.0, ge=0.5, le=200.0)
    eps_temporal_days: float = Field(default=30.0, ge=1.0, le=365.0)
    min_samples: int = Field(default=3, ge=2, le=50)


class DisasterHotspotClusterRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    rows: list[dict] = Field(min_length=1, max_length=MAX_HOTSPOT_ROWS)


class DisasterHotspotVersionClusterRequest(DisasterHotspotClusterRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


@router.post("/predict-disaster")
def predict_disaster(data: KebencanaanRequest):
    """
    Endpoint kontrak prediksi kebencanaan.

    Model prediksi probabilistik belum tersedia. Endpoint sengaja mengembalikan
    HTTP 501 agar sistem tidak menyajikan prediksi kepastian bencana.
    """
    return JSONResponse(
        status_code=501,
        content={
            "status": "error",
            "code": "MODEL_NOT_AVAILABLE",
            "message": "Model prediksi kebencanaan belum tersedia.",
            "data": None,
        },
    )


def _haversine_matrix_km(coords_rad: np.ndarray) -> np.ndarray:
    lat = coords_rad[:, 0:1]
    lon = coords_rad[:, 1:2]
    dlat = lat - lat.T
    dlon = lon - lon.T
    a = np.sin(dlat / 2.0) ** 2 + np.cos(lat) * np.cos(lat.T) * np.sin(dlon / 2.0) ** 2
    a = np.clip(a, 0.0, 1.0)
    return 2.0 * EARTH_RADIUS_KM * np.arcsin(np.sqrt(a))


def _haversine_point_to_many_km(point_rad: np.ndarray, target_rad: np.ndarray) -> np.ndarray:
    dlat = target_rad[:, 0] - point_rad[0]
    dlon = target_rad[:, 1] - point_rad[1]
    a = (
        np.sin(dlat / 2.0) ** 2
        + np.cos(point_rad[0]) * np.cos(target_rad[:, 0]) * np.sin(dlon / 2.0) ** 2
    )
    a = np.clip(a, 0.0, 1.0)
    return 2.0 * EARTH_RADIUS_KM * np.arcsin(np.sqrt(a))


def _run_st_dbscan(
    coords_deg: np.ndarray,
    timestamps_days: np.ndarray,
    eps_spatial_km: float,
    eps_temporal_days: float,
    min_samples: int,
) -> np.ndarray:
    n = len(coords_deg)
    if n > MAX_HOTSPOT_ROWS:
        raise HTTPException(
            status_code=422,
            detail=f"Jumlah baris melebihi batas maksimum {MAX_HOTSPOT_ROWS} untuk ST-DBSCAN.",
        )
    coords_rad = np.radians(coords_deg)
    spatial_dist = _haversine_matrix_km(coords_rad)
    temporal_dist = np.abs(timestamps_days[:, None] - timestamps_days[None, :])
    adjacency = (spatial_dist <= eps_spatial_km) & (temporal_dist <= eps_temporal_days)

    labels = np.full(n, -1, dtype=int)
    visited = np.zeros(n, dtype=bool)
    cluster_id = 0

    for idx in range(n):
        if visited[idx]:
            continue
        visited[idx] = True
        neighbors = np.where(adjacency[idx])[0].tolist()
        if len(neighbors) < min_samples:
            labels[idx] = -1
            continue

        labels[idx] = cluster_id
        queue = deque(neighbors)
        while queue:
            current = queue.popleft()
            if not visited[current]:
                visited[current] = True
                current_neighbors = np.where(adjacency[current])[0].tolist()
                if len(current_neighbors) >= min_samples:
                    for nxt in current_neighbors:
                        if nxt not in queue:
                            queue.append(nxt)
            if labels[current] == -1:
                labels[current] = cluster_id
        cluster_id += 1

    return labels


def _parse_disaster_rows(rows: list[dict]) -> pd.DataFrame:
    if not rows:
        raise HTTPException(status_code=422, detail="Dataset kejadian kebencanaan tidak boleh kosong.")

    df = pd.DataFrame(rows)
    required = ["latitude", "longitude", "tanggal_kejadian", "jenis_bencana"]
    missing = [col for col in required if col not in df.columns]
    if missing:
        raise HTTPException(
            status_code=422,
            detail=f"Dataset kebencanaan wajib memiliki kolom: {', '.join(missing)}.",
        )

    df["latitude"] = coerce_strict_numeric_series(df["latitude"])
    df["longitude"] = coerce_strict_numeric_series(df["longitude"])
    if df["latitude"].isnull().any() or df["longitude"].isnull().any():
        raise HTTPException(status_code=422, detail="Kolom latitude dan longitude harus berupa angka valid tanpa nilai kosong atau non-finite.")

    if ((df["latitude"] < -90) | (df["latitude"] > 90)).any() or ((df["longitude"] < -180) | (df["longitude"] > 180)).any():
        raise HTTPException(status_code=422, detail="Koordinat berada di luar rentang WGS84 (-90..90, -180..180).")

    parsed_dates = pd.to_datetime(df["tanggal_kejadian"], errors="coerce", utc=True)
    if parsed_dates.isnull().any():
        raise HTTPException(
            status_code=422,
            detail="Kolom tanggal_kejadian mengandung format tanggal yang tidak valid.",
        )

    df["jenis_bencana"] = clean_categorical_series(df["jenis_bencana"])
    if (df["jenis_bencana"] == "").any():
        raise HTTPException(status_code=422, detail="Kolom jenis_bencana tidak boleh kosong.")

    df["parsed_timestamp"] = parsed_dates
    df["timestamp_days"] = parsed_dates.astype("int64") / 1e9 / 86400.0
    return df


@router.post("/train-hotspots")
def train_disaster_hotspots(data: DisasterHotspotTrainingRequest):
    job_uuid = validate_job_uuid(data.job_uuid)
    df = _parse_disaster_rows(data.rows)

    if len(df) < max(5, data.min_samples):
        raise HTTPException(
            status_code=422,
            detail=(
                f"Training ST-DBSCAN membutuhkan minimal {max(5, data.min_samples)} kejadian berkoordinat dan bertanggal."
            ),
        )

    coords = df[["latitude", "longitude"]].to_numpy(dtype=float)
    timestamps_days = df["timestamp_days"].to_numpy(dtype=float)
    labels = _run_st_dbscan(
        coords,
        timestamps_days,
        data.eps_spatial_km,
        data.eps_temporal_days,
        data.min_samples,
    )

    df["cluster_id"] = labels
    non_noise = df[df["cluster_id"] >= 0]
    unique_clusters = sorted(non_noise["cluster_id"].unique().tolist())
    cluster_count = len(unique_clusters)
    noise_count = int((df["cluster_id"] == -1).sum())
    total_events = int(len(df))
    noise_ratio = round(noise_count / max(total_events, 1), 4)

    spatial_silhouette = None
    silhouette_note = None
    if cluster_count >= 2 and len(non_noise) > cluster_count:
        non_noise_rad = np.radians(non_noise[["latitude", "longitude"]].to_numpy(dtype=float))
        dist_matrix = _haversine_matrix_km(non_noise_rad)
        spatial_silhouette = round(
            float(silhouette_score(dist_matrix, non_noise["cluster_id"].to_numpy(), metric="precomputed")),
            4,
        )
    else:
        silhouette_note = "Silhouette spasial tidak dihitung karena jumlah cluster non-noise kurang dari 2."

    cluster_profiles = []
    cluster_distribution = {}
    for cid in unique_clusters:
        sub = non_noise[non_noise["cluster_id"] == cid]
        dominant_type = str(sub["jenis_bencana"].mode().iloc[0])
        cluster_distribution[f"cluster_{int(cid)}"] = int(len(sub))
        cluster_profiles.append({
            "cluster_id": int(cid),
            "event_count": int(len(sub)),
            "centroid_latitude": round(float(sub["latitude"].mean()), 6),
            "centroid_longitude": round(float(sub["longitude"].mean()), 6),
            "dominant_disaster_type": dominant_type,
            "start_date": sub["parsed_timestamp"].min().isoformat(),
            "end_date": sub["parsed_timestamp"].max().isoformat(),
        })

    metrics = {
        "cluster_count": cluster_count,
        "noise_count": noise_count,
        "total_events": total_events,
        "noise_ratio": noise_ratio,
        "spatial_silhouette_score": spatial_silhouette,
        "silhouette_note": silhouette_note,
        "cluster_distribution": cluster_distribution,
        "cluster_profiles": cluster_profiles,
        "temporal_span_days": round(float(timestamps_days.max() - timestamps_days.min()), 2),
    }
    parameters = {
        "eps_spatial_km": data.eps_spatial_km,
        "eps_temporal_days": data.eps_temporal_days,
        "min_samples": data.min_samples,
        "coordinate_system": "EPSG:4326",
    }
    metadata = {
        "model_version": job_uuid,
        "sector": "kebencanaan",
        "target": "disaster_hotspot_clustering",
        "task_type": "spatio_temporal_clustering",
        "algorithm": "ST-DBSCAN",
        "parameters": parameters,
        "metrics": metrics,
        "active": False,
        "limitation": (
            "Hasil ST-DBSCAN merepresentasikan konsentrasi kejadian bencana historis dalam ruang dan waktu, "
            "bukan probabilitas atau kepastian kejadian bencana masa depan."
        ),
        "trained_at_utc": datetime.now(timezone.utc).isoformat(),
    }

    bundle = {
        "eps_spatial_km": data.eps_spatial_km,
        "eps_temporal_days": data.eps_temporal_days,
        "min_samples": data.min_samples,
        "core_coords_rad": np.radians(non_noise[["latitude", "longitude"]].to_numpy(dtype=float)),
        "core_timestamps_days": non_noise["timestamp_days"].to_numpy(dtype=float),
        "core_labels": non_noise["cluster_id"].to_numpy(dtype=int),
        "cluster_profiles": cluster_profiles,
    }
    saved = save_candidate_bundle(ARTIFACT_DIR, BASE_DIR, job_uuid, bundle, metadata)

    return {
        "status": "success",
        "data": {
            **saved,
            "framework": "numpy+scipy+scikit-learn",
            "parameters": parameters,
            "metrics": metrics,
        },
    }


def _run_hotspot_assignment(bundle: object, metadata: dict, data: DisasterHotspotClusterRequest) -> dict:
    if not isinstance(bundle, dict) or "eps_spatial_km" not in bundle:
        raise HTTPException(status_code=503, detail="Artifact model ST-DBSCAN kebencanaan tidak valid.")

    df = _parse_disaster_rows(data.rows)
    core_coords_rad: np.ndarray = bundle["core_coords_rad"]
    core_timestamps_days: np.ndarray = bundle["core_timestamps_days"]
    core_labels: np.ndarray = bundle["core_labels"]
    eps_spatial_km = float(bundle["eps_spatial_km"])
    eps_temporal_days = float(bundle["eps_temporal_days"])

    assignments = []
    for idx, row in df.iterrows():
        pt_rad = np.radians(np.array([float(row["latitude"]), float(row["longitude"])], dtype=float))
        pt_day = float(row["timestamp_days"])

        assigned_cluster = -1
        nearest_km = None
        if len(core_labels) > 0:
            sp_dist = _haversine_point_to_many_km(pt_rad, core_coords_rad)
            tm_dist = np.abs(core_timestamps_days - pt_day)
            matches = np.where((sp_dist <= eps_spatial_km) & (tm_dist <= eps_temporal_days))[0]
            if len(matches) > 0:
                best_idx = int(matches[np.argmin(sp_dist[matches])])
                assigned_cluster = int(core_labels[best_idx])
                nearest_km = round(float(sp_dist[best_idx]), 3)
            else:
                nearest_km = round(float(sp_dist.min()), 3)

        assignments.append({
            "kode_wilayah": str(row.get("kode_wilayah") or ""),
            "nama_wilayah": str(row.get("nama_wilayah") or row.get("wilayah") or ""),
            "jenis_bencana": str(row["jenis_bencana"]),
            "latitude": float(row["latitude"]),
            "longitude": float(row["longitude"]),
            "tanggal_kejadian": row["parsed_timestamp"].isoformat(),
            "cluster_id": assigned_cluster,
            "is_noise": assigned_cluster == -1,
            "hotspot_label": f"Hotspot historis #{assigned_cluster + 1}" if assigned_cluster >= 0 else "Noise / kejadian terisolasi",
            "nearest_cluster_point_km": nearest_km,
        })

    return {
        "status": "success",
        "data": {
            "sector": "kebencanaan",
            "target": "disaster_hotspot_clustering",
            "task_type": "spatio_temporal_clustering",
            "algorithm": "ST-DBSCAN",
            "hotspots": assignments,
            "cluster_profiles": bundle.get("cluster_profiles", []),
            "model": {
                "version": str(metadata.get("model_version") or ""),
                "metrics": metadata.get("metrics"),
            },
            "limitation": metadata.get("limitation"),
        },
    }


@router.post("/cluster-hotspots")
def cluster_disaster_hotspots(data: DisasterHotspotClusterRequest):
    bundle, metadata = load_active_bundle(
        MODEL_PATH,
        METADATA_PATH,
        "Model ST-DBSCAN kebencanaan belum aktif.",
    )
    return _run_hotspot_assignment(bundle, metadata, data)


@router.post("/cluster-hotspots-by-version")
def cluster_disaster_hotspots_by_version(data: DisasterHotspotVersionClusterRequest):
    bundle, metadata = load_version_bundle(
        ARTIFACT_DIR,
        MODEL_PATH,
        METADATA_PATH,
        data.candidate_id,
        "Versi model ST-DBSCAN kebencanaan pada job tidak tersedia.",
    )
    return _run_hotspot_assignment(bundle, metadata, data)


@router.post("/activate-hotspots")
def activate_disaster_model(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="kebencanaan",
            expected_target="disaster_hotspot_clustering",
        ),
    }


@router.post("/rollback-hotspots")
def rollback_disaster_model(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kebencanaan",
            expected_target="disaster_hotspot_clustering",
        ),
    }


@router.post("/deactivate-hotspots")
def deactivate_disaster_model(data: DeactivateRequestBody | None = None):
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


@router.post("/verify-hotspots")
def verify_disaster_model(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            ARTIFACT_DIR,
            MODEL_PATH,
            METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kebencanaan",
            expected_target="disaster_hotspot_clustering",
        ),
    }


# ============================================================
# PIPELINE UTAMA BARU: RANDOM FOREST CLASSIFIER KEBENCANAAN
# ============================================================

class DisasterRiskTrainingRequest(UnifiedTrainingContractMixin):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    rows: list[dict]
    dataset_checksum: str | None = None
    target_column: str = "kategori_risiko"
    features: list[str] | None = None
    n_estimators: int = Field(default=150, ge=10, le=500)
    max_depth: int | None = Field(default=10, ge=2, le=30)
    min_samples_split: int = Field(default=2, ge=2, le=20)
    min_samples_leaf: int = Field(default=1, ge=1, le=20)
    random_state: int = Field(default=42, ge=0, le=999999)
    test_size: float = Field(default=0.2, ge=0.15, le=0.4)
    balance_classes: bool = True
    exclude_post_event_leakage: Literal[True] = True
    split_strategy: Literal["auto", "stratified", "region", "time"] = "auto"


class DisasterRiskClassifyRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    rows: list[dict] = Field(min_length=1)


class DisasterVersionRiskClassifyRequest(DisasterRiskClassifyRequest):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


def _derive_month_if_needed(df: pd.DataFrame) -> pd.DataFrame:
    if "bulan" not in df.columns and "tanggal_kejadian" in df.columns:
        parsed_dates = pd.to_datetime(df["tanggal_kejadian"], errors="coerce", utc=True)
        if not parsed_dates.isnull().any():
            df = df.copy()
            df["bulan"] = parsed_dates.dt.month.astype(int)
    return df


@router.post("/train-risk")
def train_disaster_risk_classifier(data: DisasterRiskTrainingRequest):
    t_start = time.monotonic()
    job_uuid = validate_job_uuid(data.job_uuid)
    validate_unified_training_contract(
        data,
        expected_sector="kebencanaan",
        expected_target="disaster_risk_classification",
        expected_algorithm="RandomForestClassifier",
        expected_task_type="classification",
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

    if data.target_column not in DISASTER_ALLOWED_TARGETS:
        raise ml_http_error(
            422,
            "INVALID_LABEL",
            f"Target klasifikasi kebencanaan harus salah satu dari: {', '.join(sorted(DISASTER_ALLOWED_TARGETS))}.",
        )
    if not data.rows:
        raise ml_http_error(422, "INSUFFICIENT_DATA", "Dataset training kebencanaan tidak boleh kosong.")

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "REQUESTED", {"sector": "kebencanaan", "target": "disaster_risk_classification"})
    record_job_stage(job_uuid, "VALIDATING", {"sector": "kebencanaan", "target": "disaster_risk_classification"})

    raw_df = _derive_month_if_needed(pd.DataFrame(data.rows))
    if data.target_column not in raw_df.columns:
        raise ml_http_error(
            422,
            "INVALID_LABEL",
            f"Kolom label '{data.target_column}' tidak ditemukan pada dataset kebencanaan. "
            "Label risiko historis tidak boleh disintesis secara otomatis.",
        )

    leakage_blocked = {data.target_column}
    if data.exclude_post_event_leakage:
        leakage_blocked |= POST_EVENT_LEAKAGE_COLUMNS

    prep = prepare_training_frame(
        raw_df.to_dict(orient="records"),
        numeric_candidates=RF_DISASTER_NUMERIC_CANDIDATES,
        categorical_candidates=RF_DISASTER_CATEGORICAL_CANDIDATES,
        explicit_features=list(data.features) if data.features is not None else None,
        target_column=data.target_column,
        blocked_features=leakage_blocked,
        required_columns=[data.target_column],
        min_features=2,
        context="training kebencanaan",
    )
    df = prep.dataframe
    selected_features = prep.selected_features
    numeric_features = prep.numeric_features
    categorical_features = prep.categorical_features
    excluded_incomplete = prep.excluded_incomplete_features

    df[data.target_column] = clean_categorical_series(df[data.target_column])
    if (df[data.target_column] == "").any():
        raise ml_http_error(422, "INVALID_LABEL", f"Kolom label '{data.target_column}' mengandung nilai kosong.")

    if len(df) < 10:
        raise ml_http_error(
            422,
            "INSUFFICIENT_DATA",
            "Training Random Forest Classifier kebencanaan membutuhkan minimal 10 observasi historis berlabel.",
        )

    class_counts = df[data.target_column].value_counts()
    if len(class_counts) < 2:
        raise ml_http_error(422, "INVALID_LABEL", "Klasifikasi kebencanaan membutuhkan minimal 2 kelas risiko yang berbeda.")
    if int(class_counts.min()) < 2:
        raise ml_http_error(422, "INSUFFICIENT_DATA", "Setiap kelas risiko kebencanaan membutuhkan minimal 2 observasi untuk validasi split.")

    if "latitude" in numeric_features and "longitude" in numeric_features:
        if ((df["latitude"] < -90) | (df["latitude"] > 90) | (df["longitude"] < -180) | (df["longitude"] > 180)).any():
            raise ml_http_error(422, "FEATURE_SCHEMA_MISMATCH", "Koordinat berada di luar rentang WGS84 (-90..90, -180..180).")

    # Prefer chronological evaluation when explicitly requested or when auto-detected.
    used_split = "stratified_split"
    train_df = None
    test_df = None
    has_dates = "tanggal_kejadian" in df.columns
    if data.split_strategy == "time" and not has_dates:
        raise HTTPException(
            status_code=422,
            detail="Temporal split membutuhkan kolom tanggal_kejadian yang valid.",
        )
    if data.split_strategy in {"auto", "time"} and has_dates:
        event_dates = pd.to_datetime(df["tanggal_kejadian"], errors="coerce", utc=True)
        unique_dates = sorted(event_dates.dropna().unique())
        if event_dates.isna().any():
            if data.split_strategy == "time":
                raise HTTPException(status_code=422, detail="Temporal split tidak dapat memakai tanggal_kejadian yang kosong atau tidak valid.")
        elif len(unique_dates) < 3:
            if data.split_strategy == "time":
                raise HTTPException(status_code=422, detail="Temporal split membutuhkan sedikitnya tiga periode kejadian berbeda.")
        else:
            test_period_count = max(1, int(np.ceil(len(unique_dates) * data.test_size)))
            cutoff = unique_dates[-test_period_count]
            temporal_train = df.loc[event_dates < cutoff].copy()
            temporal_test = df.loc[event_dates >= cutoff].copy()
            if (
                not temporal_train.empty
                and not temporal_test.empty
                and temporal_train[data.target_column].nunique() == len(class_counts)
            ):
                train_df, test_df = temporal_train, temporal_test
                used_split = "chronological_time_split"
            elif data.split_strategy == "time":
                raise HTTPException(
                    status_code=422,
                    detail="Temporal split tidak mempertahankan seluruh kelas risiko pada data training.",
                )
    if (
        train_df is None
        and data.split_strategy in {"auto", "region"}
        and "kode_wilayah" in df.columns
        and df["kode_wilayah"].astype(str).nunique() >= 5
    ):
        gss = GroupShuffleSplit(n_splits=1, test_size=data.test_size, random_state=data.random_state)
        tr_idx, te_idx = next(gss.split(df, groups=df["kode_wilayah"].astype(str)))
        c_train, c_test = df.iloc[tr_idx].copy(), df.iloc[te_idx].copy()
        if c_train[data.target_column].nunique() == len(class_counts) and len(c_test) >= len(class_counts):
            train_df, test_df = c_train, c_test
            used_split = "region_group_split"
        elif data.split_strategy == "region":
            raise HTTPException(
                status_code=422,
                detail="Region split tidak dapat mempertahankan seluruh kelas risiko pada data training.",
            )
    elif data.split_strategy == "region" and train_df is None:
        raise HTTPException(
            status_code=422,
            detail="Region split membutuhkan kolom kode_wilayah dengan sedikitnya lima wilayah.",
        )

    if train_df is None and data.split_strategy in {"auto", "stratified"}:
        n_classes = len(class_counts)
        test_count = max(n_classes, int(round(len(df) * data.test_size)))
        train_df, test_df = train_test_split(
            df,
            test_size=test_count,
            random_state=data.random_state,
            stratify=df[data.target_column],
        )
        used_split = "stratified_split"
    if train_df is None or test_df is None:
        raise HTTPException(status_code=422, detail="Strategi validasi tidak menghasilkan train/test split yang layak.")

    le = LabelEncoder()
    y_train = le.fit_transform(train_df[data.target_column].to_numpy())
    y_test = le.transform(test_df[data.target_column].to_numpy())
    class_labels = [str(c) for c in le.classes_.tolist()]
    n_classes = len(class_labels)

    preprocessor = build_tabular_preprocessor(numeric_features, categorical_features, scale_numeric=False)

    pipeline = Pipeline([
        ("preprocessor", preprocessor),
        ("rf", RandomForestClassifier(
            n_estimators=data.n_estimators,
            max_depth=data.max_depth,
            min_samples_split=data.min_samples_split,
            min_samples_leaf=data.min_samples_leaf,
            class_weight="balanced" if data.balance_classes else None,
            random_state=data.random_state,
            n_jobs=1,
        )),
    ])

    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "PREPROCESSING", {"split_strategy": used_split})
    record_job_stage(job_uuid, "TRAINING", {"split_strategy": used_split})

    pipeline.fit(train_df[selected_features], y_train)
    ensure_not_cancelled(job_uuid)
    record_job_stage(job_uuid, "EVALUATING")
    y_train_pred = pipeline.predict(train_df[selected_features])
    y_pred = pipeline.predict(test_df[selected_features])
    y_prob = pipeline.predict_proba(test_df[selected_features])

    ds_class = getattr(data, "dataset_classification", None)
    if not ds_class and isinstance(getattr(data, "target_schema", None), dict):
        ds_class = data.target_schema.get("dataset_classification")

    class_dist = {str(k): int(v) for k, v in class_counts.items()}
    eval_metrics = evaluate_classification_metrics(
        y_train=y_train,
        y_train_pred=y_train_pred,
        y_test=y_test,
        y_test_pred=y_pred,
        class_labels=class_labels,
        full_class_distribution=class_dist,
        split_strategy=used_split,
        y_prob=y_prob,
        dataset_classification=ds_class,
    )

    roc_auc = None
    roc_auc_note = None
    try:
        if len(np.unique(y_test)) == n_classes:
            if n_classes == 2:
                roc_auc = round(float(roc_auc_score(y_test, y_prob[:, 1])), 4)
            else:
                roc_auc = round(float(roc_auc_score(y_test, y_prob, multi_class="ovr", average="weighted")), 4)
        else:
            roc_auc_note = "ROC-AUC tidak dihitung karena subset uji tidak mencakup seluruh kelas."
    except Exception:
        roc_auc_note = "ROC-AUC tidak tersedia untuk distribusi kelas uji saat ini."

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
        "roc_auc": roc_auc,
        "roc_auc_note": roc_auc_note,
        "leakage_assessment": {
            "exclude_post_event_leakage_enabled": bool(data.exclude_post_event_leakage),
            "excluded_features": excluded_incomplete,
            "blocked_columns_excluded": prep.report["leakage_check"]["blocked_columns_excluded"],
            "status": "PASS" if data.exclude_post_event_leakage else "FAIL",
            "note": "Fitur dampak pasca-kejadian (korban, pengungsi, rumah rusak, kerugian) dikecualikan dari prediktor risiko pra-kejadian.",
        },
        "label_provenance": {
            "target_column": data.target_column,
            "dataset_classification": ds_class,
            "is_fixture_or_simulated": ds_class in {"TEST_FIXTURE", "SIMULATED"},
            "note": (
                "Label berasal dari fixture pengujian dan bukan risiko resmi BPBA/InaRISK."
                if ds_class in {"TEST_FIXTURE", "SIMULATED"}
                else "Label risiko merujuk kolom target tervalidasi pada dataset pelatihan."
            ),
        },
        "feature_importance": feature_importance[:15],
        "feature_importance_limitation": FEATURE_IMPORTANCE_LIMITATION,
        "split_strategy": used_split,
        "train_samples": int(len(train_df)),
        "test_samples": int(len(test_df)),
        "excluded_incomplete_features": excluded_incomplete,
    }
    duration_ms = round((time.monotonic() - t_start) * 1000.0, 2)
    metrics["training_duration_ms"] = duration_ms

    parameters = {
        "target_column": data.target_column,
        "features": selected_features,
        "n_estimators": data.n_estimators,
        "max_depth": data.max_depth,
        "min_samples_split": data.min_samples_split,
        "min_samples_leaf": data.min_samples_leaf,
        "random_state": data.random_state,
        "test_size": data.test_size,
        "balance_classes": data.balance_classes,
        "exclude_post_event_leakage": data.exclude_post_event_leakage,
        "split_strategy": used_split,
    }
    metadata = apply_training_contract_metadata(
        {
            "model_version": job_uuid,
            "sector": "kebencanaan",
            "target": "disaster_risk_classification",
            "task_type": "classification",
            "algorithm": "RandomForestClassifier",
            "target_column": data.target_column,
            "features": selected_features,
            "numeric_features": numeric_features,
            "categorical_features": categorical_features,
            "class_labels": class_labels,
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
                "Estimasi klasifikasi tingkat risiko kebencanaan berbasis data dan fitur historis; "
                "bukan informasi peringatan dini resmi (BPBA/BMKG/BNPB) dan bukan prediksi kepastian bencana."
            ),
            "trained_at_utc": datetime.now(timezone.utc).isoformat(),
        },
        data,
        "disaster_risk_classification",
        execution_duration_ms=duration_ms,
        diagnostics={
            "split_strategy": used_split,
            "class_distribution": {str(k): int(v) for k, v in class_counts.items()},
            "train_samples": int(len(train_df)),
            "test_samples": int(len(test_df)),
            "excluded_incomplete_features": excluded_incomplete,
            "preprocessing_report": prep.report,
        },
    )

    ensure_not_cancelled(job_uuid)
    bundle = {"pipeline": pipeline, "label_encoder": le}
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


def _run_disaster_risk_classification(bundle: object, metadata: dict, data: DisasterRiskClassifyRequest) -> dict:
    verify_bundle_metadata(metadata, "kebencanaan", "disaster_risk_classification", "RandomForestClassifier")
    if not isinstance(bundle, dict) or not isinstance(bundle.get("pipeline"), Pipeline) or bundle.get("label_encoder") is None:
        raise HTTPException(status_code=503, detail="Artifact model Random Forest Classifier kebencanaan tidak valid.")

    pipeline: Pipeline = bundle["pipeline"]
    le: LabelEncoder = bundle["label_encoder"]
    features_list: list[str] = list(metadata.get("features") or [])
    numeric_features: list[str] = list(metadata.get("numeric_features") or [])
    categorical_features: list[str] = list(metadata.get("categorical_features") or [])

    df_aligned = prepare_inference_frame(
        data.rows,
        feature_schema=features_list,
        numeric_features=numeric_features,
        categorical_features=categorical_features,
        enforce_pii_check=True,
        derive_month_from_date=True,
        context="klasifikasi kebencanaan",
    )

    preds = pipeline.predict(df_aligned)
    probs = pipeline.predict_proba(df_aligned)
    labels = le.inverse_transform(preds)
    class_names = [str(c) for c in le.classes_.tolist()]
    top_factors = list((metadata.get("metrics") or {}).get("feature_importance") or [])[:5]

    results = []
    for idx, row in enumerate(data.rows):
        prob_row = probs[idx]
        prob_sum = float(np.sum(prob_row))
        confidence = float(np.max(prob_row))
        if not np.isfinite(prob_sum) or abs(prob_sum - 1.0) > 1e-3 or not (0.0 <= confidence <= 1.0):
            raise ml_http_error(
                500,
                "INFERENCE_FAILED",
                "Distribusi probabilitas prediksi kebencanaan tidak valid.",
            )
        results.append({
            "kode_wilayah": str(row.get("kode_wilayah") or ""),
            "nama_wilayah": str(row.get("nama_wilayah") or row.get("wilayah") or ""),
            "jenis_bencana": row.get("jenis_bencana"),
            "risk_category": str(labels[idx]),
            "confidence": round(confidence, 4),
            "class_probabilities": {
                name: round(float(prob_row[c_idx]), 4)
                for c_idx, name in enumerate(class_names)
            },
            "contributing_factors": top_factors,
            "not_official_warning": True,
        })

    return {
        "status": "success",
        "data": {
            "sector": "kebencanaan",
            "target": "disaster_risk_classification",
            "task_type": "classification",
            "algorithm": "RandomForestClassifier",
            "predictions": results,
            "prediction_validation": {
                "probabilities_normalized": True,
                "confidence_bounded_0_1": True,
                "rows_validated": len(results),
            },
            "official_warning_disclaimer": (
                "Prediksi ini merupakan estimasi analitik berbasis model historis dan BUKAN informasi peringatan dini resmi BPBA/BMKG/BNPB."
            ),
            "model": {
                "version": str(metadata.get("model_version") or ""),
                "metrics": metadata.get("metrics"),
            },
            "limitation": metadata.get("limitation"),
        },
    }


@router.post("/classify-risk")
def classify_disaster_risk(data: DisasterRiskClassifyRequest):
    bundle, metadata = load_active_bundle(
        RF_MODEL_PATH,
        RF_METADATA_PATH,
        "Model klasifikasi Random Forest kebencanaan belum aktif.",
        expected_sector="kebencanaan",
        expected_target="disaster_risk_classification",
        expected_algorithm="RandomForestClassifier",
        allow_fixture_provenance=False,
    )
    return _run_disaster_risk_classification(bundle, metadata, data)


@router.post("/classify-risk-by-version")
def classify_disaster_risk_by_version(data: DisasterVersionRiskClassifyRequest):
    bundle, metadata = load_version_bundle(
        RF_ARTIFACT_DIR,
        RF_MODEL_PATH,
        RF_METADATA_PATH,
        data.candidate_id,
        "Versi model Random Forest kebencanaan pada job tidak tersedia.",
        expected_sector="kebencanaan",
        expected_target="disaster_risk_classification",
        expected_algorithm="RandomForestClassifier",
    )
    return _run_disaster_risk_classification(bundle, metadata, data)


@router.post("/activate-risk")
def activate_disaster_risk(data: CandidateActivateBody):
    return {
        "status": "success",
        "data": activate_candidate_bundle(
            RF_ARTIFACT_DIR,
            RF_MODEL_PATH,
            RF_METADATA_PATH,
            BASE_DIR,
            data.candidate_id,
            expected_checksum=data.expected_checksum,
            expected_sector="kebencanaan",
            expected_target="disaster_risk_classification",
        ),
    }


@router.post("/rollback-risk")
def rollback_disaster_risk(data: RollbackRequestBody | None = None):
    return {
        "status": "success",
        "data": rollback_active_bundle(
            RF_ARTIFACT_DIR,
            RF_MODEL_PATH,
            RF_METADATA_PATH,
            BASE_DIR,
            target_version=data.target_version if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kebencanaan",
            expected_target="disaster_risk_classification",
        ),
    }


@router.post("/deactivate-risk")
def deactivate_disaster_risk(data: DeactivateRequestBody | None = None):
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


@router.post("/verify-risk")
def verify_disaster_risk(data: VerifyArtifactBody | None = None):
    return {
        "status": "success",
        "data": verify_artifact_bundle(
            RF_ARTIFACT_DIR,
            RF_MODEL_PATH,
            RF_METADATA_PATH,
            BASE_DIR,
            candidate_id=data.candidate_id if data else None,
            expected_checksum=data.expected_checksum if data else None,
            expected_sector="kebencanaan",
            expected_target="disaster_risk_classification",
        ),
    }
