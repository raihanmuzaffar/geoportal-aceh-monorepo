from functools import lru_cache
from pathlib import Path
import json
import hashlib
import uuid
import shutil
from datetime import datetime, timezone

import joblib
import numpy as np
import pandas as pd

from fastapi import APIRouter, HTTPException
from pydantic import BaseModel, ConfigDict, Field
from sklearn.pipeline import Pipeline
from sklearn.cluster import KMeans
from sklearn.compose import ColumnTransformer
from sklearn.preprocessing import FunctionTransformer, StandardScaler
from sklearn.metrics import silhouette_score, davies_bouldin_score, calinski_harabasz_score


router = APIRouter(tags=["Kependudukan"])

# ============================================================
# KONFIGURASI
# ============================================================

BASE_DIR = Path(__file__).resolve().parents[1]
ARTIFACT_DIR = BASE_DIR / "artifacts" / "kependudukan"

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
    if not MODEL_PATH.is_file() or not METADATA_PATH.is_file():
        raise HTTPException(
            status_code=503,
            detail="Artifact model BPS kependudukan 2024 belum tersedia.",
        )

    try:
        pipeline = joblib.load(MODEL_PATH)

        with METADATA_PATH.open("r", encoding="utf-8") as file:
            metadata = json.load(file)

    except Exception:
        raise HTTPException(
            status_code=503,
            detail="Gagal memuat artifact model kependudukan.",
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

    if model.n_clusters != 3:
        raise HTTPException(
            status_code=503,
            detail="Model kependudukan harus memiliki tiga cluster.",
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

        profiles = metadata.get("cluster_profiles", [])

        profile = next(
            (
                item
                for item in profiles
                if item.get("cluster_id") == cluster_id
            ),
            None,
        )

        evaluation = metadata.get("evaluation", {})

        return {
            "status": "success",
            "data": {
                "cluster_id": cluster_id,
                "cluster_name": f"Kelompok {cluster_id + 1}",
                "centroid_distance": round(distance, 6),
                "cluster_profile": profile,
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
                        "mean_ari": evaluation.get(
                            "stability", {}
                        ).get("mean_ari"),
                    },
                },
            },
        }

    except HTTPException:
        raise

    except Exception:
        raise HTTPException(
            status_code=500,
            detail="Terjadi kesalahan saat melakukan clustering kependudukan.",
        )


@router.post("/cluster-all")
def cluster_all_population():
    pipeline, metadata = load_model()

    raw_path = (
        BASE_DIR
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


class KependudukanTrainingRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    tahun: int = Field(ge=1)
    rows: list[dict]


class KependudukanVersionRequest(KependudukanRequest):
    model_config = ConfigDict(extra="forbid")
    candidate_id: str


def load_population_model_version(candidate_id: str) -> tuple[Pipeline, dict]:
    candidate_model = ARTIFACT_DIR / "candidates" / f"{candidate_id}.joblib"
    candidate_metadata = ARTIFACT_DIR / "candidates" / f"{candidate_id}.json"

    if candidate_model.is_file() and candidate_metadata.is_file():
        try:
            pipeline = joblib.load(candidate_model)
            metadata = json.loads(candidate_metadata.read_text(encoding="utf-8"))
        except Exception:
            raise HTTPException(
                status_code=503,
                detail="Gagal memuat artifact model kependudukan versi job.",
            )

        if not isinstance(pipeline, Pipeline):
            raise HTTPException(status_code=503, detail="Format artifact candidate tidak valid.")

        return pipeline, metadata

    pipeline, metadata = load_model()
    active_version = str(metadata.get("model_version") or "")
    if active_version != candidate_id:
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
            detail="Terjadi kesalahan saat clustering kependudukan versi job.",
        )


@router.post("/train")
def train_population_model(data: KependudukanTrainingRequest):
    try:
        uuid.UUID(data.job_uuid)
    except ValueError:
        raise HTTPException(
            status_code=422,
            detail="job_uuid harus berupa UUID yang valid.",
        )

    dataframe = pd.DataFrame(data.rows)
    required = {
        "kode_wilayah",
        "nama_wilayah",
        *EXPECTED_FEATURES,
    }

    missing = sorted(required.difference(dataframe.columns))
    if missing:
        raise HTTPException(
            status_code=422,
            detail={
                "code": "INVALID_TRAINING_SCHEMA",
                "missing_columns": missing,
            },
        )

    if len(dataframe) < 3:
        raise HTTPException(
            status_code=422,
            detail="Training K-Means membutuhkan minimal 3 wilayah.",
        )

    features = dataframe[
        EXPECTED_FEATURES
    ].apply(pd.to_numeric, errors="coerce")

    if features.isnull().any().any():
        raise HTTPException(
            status_code=422,
            detail="Fitur training harus berupa angka.",
        )

    feature_array = features.to_numpy(dtype=float)
    if not np.isfinite(feature_array).all():
        raise HTTPException(
            status_code=422,
            detail="Fitur training mengandung nilai non-finite.",
        )

    if len(feature_array) <= 3:
        raise HTTPException(
            status_code=422,
            detail="Jumlah wilayah harus lebih besar dari jumlah cluster.",
        )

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

    pipeline = Pipeline([
        ("transform", transform),
        ("scaler", StandardScaler()),
        (
            "kmeans",
            KMeans(
                n_clusters=3,
                random_state=42,
                n_init=50,
            ),
        ),
    ])

    labels = pipeline.fit_predict(feature_array)
    transformed = pipeline[:-1].transform(feature_array)
    metrics = {
        "silhouette_score": float(silhouette_score(transformed, labels)),
        "davies_bouldin_index": float(davies_bouldin_score(transformed, labels)),
        "calinski_harabasz_score": float(
            calinski_harabasz_score(transformed, labels)
        ),
    }

    candidate_dir = ARTIFACT_DIR / "candidates"
    candidate_dir.mkdir(parents=True, exist_ok=True)
    artifact_path = candidate_dir / f"{data.job_uuid}.joblib"
    temp_path = candidate_dir / f"{data.job_uuid}.joblib.tmp"

    joblib.dump(pipeline, temp_path)
    temp_path.replace(artifact_path)

    checksum = hashlib.sha256(
        artifact_path.read_bytes()
    ).hexdigest()

    metadata_path = candidate_dir / f"{data.job_uuid}.json"
    metadata_path.write_text(
        json.dumps({
            "model_version": data.job_uuid,
            "sector": "kependudukan",
            "target": "population_cluster",
            "task_type": "clustering",
            "tahun_data": data.tahun,
            "jumlah_wilayah": len(dataframe),
            "jumlah_cluster": 3,
            "features": EXPECTED_FEATURES,
            "preprocessing": {
                "log1p_features": EXPECTED_FEATURES[:2],
                "standard_scaler": True,
            },
            "metrics": metrics,
            "active": False,
        }, ensure_ascii=False, indent=2),
        encoding="utf-8",
    )

    return {
        "status": "success",
        "data": {
            "candidate_id": data.job_uuid,
            "artifact_path": (
                str(artifact_path.relative_to(BASE_DIR))
                if artifact_path.is_relative_to(BASE_DIR)
                else str(artifact_path)
            ),
            "metadata_path": (
                str(metadata_path.relative_to(BASE_DIR))
                if metadata_path.is_relative_to(BASE_DIR)
                else str(metadata_path)
            ),
            "checksum": checksum,
            "framework": "scikit-learn",
            "parameters": {
                "n_clusters": 3,
                "random_state": 42,
                "n_init": 50,
            },
            "metrics": metrics,
        },
    }


class KependudukanActivationRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


@router.post("/activate")
def activate_population_model(data: KependudukanActivationRequest):
    try:
        uuid.UUID(data.candidate_id)
    except ValueError:
        raise HTTPException(status_code=422, detail="candidate_id harus UUID.")

    candidate_dir = ARTIFACT_DIR / "candidates"
    candidate_model = candidate_dir / f"{data.candidate_id}.joblib"
    candidate_metadata = candidate_dir / f"{data.candidate_id}.json"

    if not candidate_model.is_file() or not candidate_metadata.is_file():
        raise HTTPException(
            status_code=404,
            detail="Candidate model atau metadata tidak ditemukan.",
        )

    backup_dir = ARTIFACT_DIR / "backups"
    backup_dir.mkdir(parents=True, exist_ok=True)

    if MODEL_PATH.is_file() and METADATA_PATH.is_file():
        backup_id = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
        backup_path = backup_dir / backup_id
        backup_path.mkdir(parents=True, exist_ok=True)
        shutil.copy2(MODEL_PATH, backup_path / "model.joblib")
        shutil.copy2(METADATA_PATH, backup_path / "metadata.json")

    ARTIFACT_DIR.mkdir(parents=True, exist_ok=True)
    shutil.copy2(candidate_model, MODEL_PATH)
    shutil.copy2(candidate_metadata, METADATA_PATH)

    load_model.cache_clear()

    return {
        "status": "success",
        "data": {
            "candidate_id": data.candidate_id,
            "active_model": str(MODEL_PATH.relative_to(BASE_DIR)),
            "active_metadata": str(METADATA_PATH.relative_to(BASE_DIR)),
        },
    }


@router.post("/rollback")
def rollback_population_model():
    backup_dir = ARTIFACT_DIR / "backups"

    if not backup_dir.is_dir():
        raise HTTPException(
            status_code=404,
            detail="Tidak ada backup model untuk rollback.",
        )

    backups = sorted(
        (
            path
            for path in backup_dir.iterdir()
            if path.is_dir()
        ),
        key=lambda path: path.name,
        reverse=True,
    )

    if not backups:
        raise HTTPException(
            status_code=404,
            detail="Tidak ada backup model untuk rollback.",
        )

    backup = backups[0]
    backup_model = backup / "model.joblib"
    backup_metadata = backup / "metadata.json"

    if not backup_model.is_file() or not backup_metadata.is_file():
        raise HTTPException(
            status_code=503,
            detail="Backup model tidak lengkap.",
        )

    shutil.copy2(backup_model, MODEL_PATH)
    shutil.copy2(backup_metadata, METADATA_PATH)
    shutil.rmtree(backup)
    load_model.cache_clear()

    return {
        "status": "success",
        "data": {
            "active_model": str(MODEL_PATH.relative_to(BASE_DIR)),
            "active_metadata": str(METADATA_PATH.relative_to(BASE_DIR)),
        },
    }
