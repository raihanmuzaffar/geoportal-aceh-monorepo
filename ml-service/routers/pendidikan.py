from pathlib import Path
import hashlib
import json
import shutil
import uuid
from datetime import datetime, timezone

import joblib
import numpy as np
import pandas as pd

from fastapi import APIRouter, HTTPException
from fastapi.responses import JSONResponse
from pydantic import BaseModel, ConfigDict, Field
from sklearn.cluster import KMeans
from sklearn.metrics import (
    calinski_harabasz_score,
    davies_bouldin_score,
    silhouette_score,
)
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler


router = APIRouter(tags=["Pendidikan"])

BASE_DIR = Path(__file__).resolve().parents[1]
ARTIFACT_DIR = BASE_DIR / "artifacts" / "pendidikan"
MODEL_PATH = ARTIFACT_DIR / "kmeans_student_distribution.joblib"
METADATA_PATH = ARTIFACT_DIR / "metadata_student_distribution.json"
FEATURES = [
    "jumlah_murid_sd",
    "jumlah_murid_smp",
    "jumlah_murid_sma",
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


class StudentTrainingRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    job_uuid: str
    tahun: int = Field(ge=1)
    rows: list[StudentClusterRequest]


class StudentActivationRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    candidate_id: str


class StudentVersionClusterRequest(StudentClusterRequest):
    model_config = ConfigDict(extra="forbid")
    candidate_id: str


def build_pipeline() -> Pipeline:
    return Pipeline([
        ("scaler", StandardScaler()),
        ("kmeans", KMeans(
            n_clusters=3,
            random_state=42,
            n_init=50,
        )),
    ])


def load_active_model() -> tuple[Pipeline, dict]:
    if not MODEL_PATH.is_file() or not METADATA_PATH.is_file():
        raise HTTPException(
            status_code=503,
            detail="Artifact model distribusi murid pendidikan belum tersedia.",
        )

    try:
        pipeline = joblib.load(MODEL_PATH)
        metadata = json.loads(METADATA_PATH.read_text(encoding="utf-8"))
    except Exception:
        raise HTTPException(
            status_code=503,
            detail="Gagal memuat artifact model pendidikan.",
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

    if metadata.get("features") != FEATURES:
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
    candidate_model = ARTIFACT_DIR / "candidates" / f"{candidate_id}.joblib"
    candidate_metadata = ARTIFACT_DIR / "candidates" / f"{candidate_id}.json"

    if candidate_model.is_file() and candidate_metadata.is_file():
        try:
            pipeline = joblib.load(candidate_model)
            metadata = json.loads(candidate_metadata.read_text(encoding="utf-8"))
        except Exception:
            raise HTTPException(
                status_code=503,
                detail="Gagal memuat artifact model pendidikan versi job.",
            )

        if not isinstance(pipeline, Pipeline):
            raise HTTPException(status_code=503, detail="Format artifact candidate tidak valid.")

        if metadata.get("active") is True:
            metadata = dict(metadata)
        return pipeline, metadata

    pipeline, metadata = load_active_model()
    active_version = str(metadata.get("model_version") or "")
    if active_version != candidate_id:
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


@router.post("/cluster-students")
def cluster_students(data: StudentClusterRequest):
    pipeline, metadata = load_active_model()

    try:
        features = np.array(
            [[
                data.jumlah_murid_sd,
                data.jumlah_murid_smp,
                data.jumlah_murid_sma,
            ]],
            dtype=float,
        )

        if not np.isfinite(features).all():
            raise HTTPException(
                status_code=422,
                detail="Fitur jumlah murid harus berupa angka yang valid.",
            )

        cluster_id = int(pipeline.predict(features)[0])
        transformed = pipeline[:-1].transform(features)
        model = pipeline.named_steps["kmeans"]
        centroid = model.cluster_centers_[cluster_id]
        distance = float(np.linalg.norm(transformed[0] - centroid))

        return {
            "status": "success",
            "data": {
                "sector": "pendidikan",
                "target": "student_distribution_cluster",
                "task_type": "clustering",
                "cluster_id": cluster_id,
                "cluster_name": f"Kelompok {cluster_id + 1}",
                "centroid_distance": round(distance, 6),
                "input": {
                    "kode_wilayah": data.kode_wilayah,
                    "nama_wilayah": data.nama_wilayah,
                    "jumlah_murid_sd": data.jumlah_murid_sd,
                    "jumlah_murid_smp": data.jumlah_murid_smp,
                    "jumlah_murid_sma": data.jumlah_murid_sma,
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
        features = np.array(
            [[
                data.jumlah_murid_sd,
                data.jumlah_murid_smp,
                data.jumlah_murid_sma,
            ]],
            dtype=float,
        )
        if not np.isfinite(features).all():
            raise HTTPException(
                status_code=422,
                detail="Fitur jumlah murid harus berupa angka yang valid.",
            )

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

    if len(data.rows) <= 3:
        raise HTTPException(
            status_code=422,
            detail="Training membutuhkan lebih dari tiga wilayah.",
        )

    dataframe = pd.DataFrame([
        {
            "kode_wilayah": row.kode_wilayah,
            "nama_wilayah": row.nama_wilayah,
            **{
                feature: getattr(row, feature)
                for feature in FEATURES
            },
        }
        for row in data.rows
    ])

    features = dataframe[FEATURES].apply(pd.to_numeric, errors="coerce")
    if features.isnull().any().any():
        raise HTTPException(
            status_code=422,
            detail="Fitur jumlah murid harus berupa angka.",
        )

    feature_array = features.to_numpy(dtype=float)
    if not np.isfinite(feature_array).all():
        raise HTTPException(
            status_code=422,
            detail="Fitur jumlah murid mengandung nilai non-finite.",
        )

    pipeline = build_pipeline()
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

    checksum = hashlib.sha256(artifact_path.read_bytes()).hexdigest()
    metadata_path = candidate_dir / f"{data.job_uuid}.json"
    metadata = {
        "model_version": data.job_uuid,
        "sector": "pendidikan",
        "target": "student_distribution_cluster",
        "task_type": "clustering",
        "tahun_data": data.tahun,
        "jumlah_wilayah": len(dataframe),
        "jumlah_cluster": 3,
        "features": FEATURES,
        "metrics": metrics,
        "active": False,
        "limitation": (
            "Cluster menunjukan pola distribusi jumlah murid, "
            "bukan kualitas pendidikan atau tingkat kepatuhan."
        ),
        "trained_at_utc": datetime.now(timezone.utc).isoformat(),
    }
    metadata_path.write_text(
        json.dumps(metadata, ensure_ascii=False, indent=2),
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


@router.post("/activate-students")
def activate_student_cluster(data: StudentActivationRequest):
    candidate_dir = ARTIFACT_DIR / "candidates"
    candidate_model = candidate_dir / f"{data.candidate_id}.joblib"
    candidate_metadata = candidate_dir / f"{data.candidate_id}.json"

    if not candidate_model.is_file() or not candidate_metadata.is_file():
        raise HTTPException(
            status_code=404,
            detail="Candidate model pendidikan tidak ditemukan.",
        )

    backup_dir = ARTIFACT_DIR / "backups"
    backup_dir.mkdir(parents=True, exist_ok=True)

    if MODEL_PATH.is_file() and METADATA_PATH.is_file():
        backup_id = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
        backup_path = backup_dir / backup_id
        backup_path.mkdir(parents=True, exist_ok=True)
        shutil.copy2(MODEL_PATH, backup_path / "model.joblib")
        shutil.copy2(METADATA_PATH, backup_path / "metadata.json")

    active_metadata = json.loads(
        candidate_metadata.read_text(encoding="utf-8")
    )
    active_metadata["active"] = True
    active_metadata_path = candidate_dir / f"{data.candidate_id}.active.json"
    active_metadata_path.write_text(
        json.dumps(active_metadata, ensure_ascii=False, indent=2),
        encoding="utf-8",
    )

    shutil.copy2(candidate_model, MODEL_PATH)
    shutil.copy2(active_metadata_path, METADATA_PATH)

    return {
        "status": "success",
        "data": {
            "candidate_id": data.candidate_id,
            "active_model": str(MODEL_PATH.relative_to(BASE_DIR)),
            "active_metadata": str(METADATA_PATH.relative_to(BASE_DIR)),
        },
    }


@router.post("/rollback-students")
def rollback_student_cluster():
    backup_dir = ARTIFACT_DIR / "backups"
    if not backup_dir.is_dir():
        raise HTTPException(status_code=404, detail="Tidak ada backup pendidikan.")

    backups = sorted(
        (path for path in backup_dir.iterdir() if path.is_dir()),
        key=lambda path: path.name,
        reverse=True,
    )
    if not backups:
        raise HTTPException(status_code=404, detail="Tidak ada backup pendidikan.")

    backup = backups[0]
    backup_model = backup / "model.joblib"
    backup_metadata = backup / "metadata.json"
    if not backup_model.is_file() or not backup_metadata.is_file():
        raise HTTPException(status_code=503, detail="Backup model pendidikan tidak lengkap.")

    restored_metadata = json.loads(
        backup_metadata.read_text(encoding="utf-8")
    )
    restored_metadata["active"] = True
    restored_metadata_path = backup / "metadata.active.json"
    restored_metadata_path.write_text(
        json.dumps(restored_metadata, ensure_ascii=False, indent=2),
        encoding="utf-8",
    )

    shutil.copy2(backup_model, MODEL_PATH)
    shutil.copy2(restored_metadata_path, METADATA_PATH)
    shutil.rmtree(backup)

    return {
        "status": "success",
        "data": {
            "active_model": str(MODEL_PATH.relative_to(BASE_DIR)),
            "active_metadata": str(METADATA_PATH.relative_to(BASE_DIR)),
        },
    }
