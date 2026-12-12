from __future__ import annotations

import os
from pathlib import Path
import sys
import uuid

from fastapi.testclient import TestClient
import pytest

ML_SERVICE_ROOT = Path(__file__).resolve().parents[1]
if str(ML_SERVICE_ROOT) not in sys.path:
    sys.path.insert(0, str(ML_SERVICE_ROOT))

os.environ.setdefault("ML_SERVICE_API_KEY", "test-six-target-ml-key")

from main import app  # noqa: E402
from routers import (  # noqa: E402
    kebencanaan,
    kependudukan,
    kesehatan,
    pendidikan,
    pertanian,
    training_control,
)

HEADERS = {"X-ML-API-Key": os.environ["ML_SERVICE_API_KEY"]}
FIXTURE_LABEL = "TEST_FIXTURE_NOT_OFFICIAL_DATA"

ACEH_REGIONS = [
    ("1101", "Kabupaten Simeulue"),
    ("1102", "Kabupaten Aceh Singkil"),
    ("1103", "Kabupaten Aceh Selatan"),
    ("1104", "Kabupaten Aceh Tenggara"),
    ("1105", "Kabupaten Aceh Timur"),
    ("1106", "Kabupaten Aceh Tengah"),
    ("1107", "Kabupaten Aceh Barat"),
    ("1108", "Kabupaten Aceh Besar"),
    ("1109", "Kabupaten Pidie"),
    ("1110", "Kabupaten Bireuen"),
    ("1111", "Kabupaten Aceh Utara"),
    ("1112", "Kabupaten Aceh Barat Daya"),
    ("1113", "Kabupaten Gayo Lues"),
    ("1114", "Kabupaten Aceh Tamiang"),
    ("1115", "Kabupaten Nagan Raya"),
    ("1116", "Kabupaten Aceh Jaya"),
    ("1117", "Kabupaten Bener Meriah"),
    ("1118", "Kabupaten Pidie Jaya"),
    ("1171", "Kota Banda Aceh"),
    ("1172", "Kota Sabang"),
    ("1173", "Kota Langsa"),
    ("1174", "Kota Lhokseumawe"),
    ("1175", "Kota Subulussalam"),
]


@pytest.fixture()
def isolated_ml_dirs(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    """Isolate every sector artifact directory and runtime job directory inside tmp_path."""
    pop_dir = tmp_path / "kependudukan"
    pop_forecast_dir = tmp_path / "kependudukan_forecast"
    edu_rf_dir = tmp_path / "pendidikan_rf"
    agri_dir = tmp_path / "pertanian_cluster"
    health_dir = tmp_path / "kesehatan_cluster"
    disaster_rf_dir = tmp_path / "kebencanaan_rf"
    jobs_dir = tmp_path / ".runtime_jobs"
    for folder in (
        pop_dir,
        pop_forecast_dir,
        edu_rf_dir,
        agri_dir,
        health_dir,
        disaster_rf_dir,
        jobs_dir,
    ):
        folder.mkdir(parents=True, exist_ok=True)

    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", pop_dir)
    monkeypatch.setattr(kependudukan, "MODEL_PATH", pop_dir / "kmeans_kependudukan.joblib")
    monkeypatch.setattr(kependudukan, "METADATA_PATH", pop_dir / "metadata.json")
    monkeypatch.setattr(kependudukan, "FORECAST_ARTIFACT_DIR", pop_forecast_dir)
    monkeypatch.setattr(kependudukan, "FORECAST_MODEL_PATH", pop_forecast_dir / "sarimax_population.joblib")
    monkeypatch.setattr(kependudukan, "FORECAST_METADATA_PATH", pop_forecast_dir / "metadata_sarimax.json")

    monkeypatch.setattr(pendidikan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(pendidikan, "RF_ARTIFACT_DIR", edu_rf_dir)
    monkeypatch.setattr(pendidikan, "RF_MODEL_PATH", edu_rf_dir / "rf_education.joblib")
    monkeypatch.setattr(pendidikan, "RF_METADATA_PATH", edu_rf_dir / "metadata_rf.json")

    monkeypatch.setattr(pertanian, "BASE_DIR", tmp_path)
    monkeypatch.setattr(pertanian, "CLUSTER_ARTIFACT_DIR", agri_dir)
    monkeypatch.setattr(pertanian, "CLUSTER_MODEL_PATH", agri_dir / "kmeans_agriculture.joblib")
    monkeypatch.setattr(pertanian, "CLUSTER_METADATA_PATH", agri_dir / "metadata_agriculture.json")

    monkeypatch.setattr(kesehatan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kesehatan, "CLUSTER_ARTIFACT_DIR", health_dir)
    monkeypatch.setattr(kesehatan, "CLUSTER_MODEL_PATH", health_dir / "kmeans_health.joblib")
    monkeypatch.setattr(kesehatan, "CLUSTER_METADATA_PATH", health_dir / "metadata_health.json")

    monkeypatch.setattr(kebencanaan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kebencanaan, "RF_ARTIFACT_DIR", disaster_rf_dir)
    monkeypatch.setattr(kebencanaan, "RF_MODEL_PATH", disaster_rf_dir / "rf_disaster_risk.joblib")
    monkeypatch.setattr(kebencanaan, "RF_METADATA_PATH", disaster_rf_dir / "metadata_disaster_risk.json")

    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", jobs_dir)
    return tmp_path


def _assert_unified_contract(
    data: dict,
    *,
    sector: str,
    target: str,
    algorithm: str,
    task_type: str,
) -> None:
    assert data["sector"] == sector
    assert data["target"] == target
    assert data["target_code"] == target
    assert data["algorithm"] == algorithm
    assert data["task_type"] == task_type
    assert data["status"] == "COMPLETED"
    assert isinstance(data["candidate_id"], str) and data["candidate_id"]
    assert isinstance(data["checksum"], str) and len(data["checksum"]) == 64
    assert data["artifact_checksum"] == data["checksum"]
    assert isinstance(data["metrics"], dict) and data["metrics"]
    assert isinstance(data["artifact_metadata"], dict)
    assert isinstance(data["warnings"], list)
    assert data["errors"] == []


def test_readiness_and_pipelines_report_all_six_canonical_targets(isolated_ml_dirs: Path) -> None:
    client = TestClient(app)

    health = client.get("/health")
    assert health.status_code == 200

    ready = client.get("/ready")
    assert ready.status_code in (200, 503)
    body = ready.json()
    assert body["capabilities"]["training_available"] is True
    assert body["capabilities"]["all_targets_training_available"] is True
    assert body["capabilities"]["dependencies"]["openpyxl"] is True
    assert body["capabilities"]["dependencies"]["statsmodels"] is True
    assert body["capabilities"]["dependencies"]["sklearn"] is True

    canonical_targets = {
        "population_cluster",
        "population_forecast",
        "education_indicator_rf",
        "agriculture_region_cluster",
        "health_region_cluster",
        "disaster_risk_classification",
    }
    assert set(body["target_capabilities"].keys()) == canonical_targets
    for target_slug in canonical_targets:
        assert body["target_capabilities"][target_slug]["training"] is True
        assert body["target_capabilities"][target_slug]["dependency_available"] is True

    pipelines = client.get("/api/ml/pipelines", headers=HEADERS)
    assert pipelines.status_code == 200
    assert set(pipelines.json()["data"].keys()) == canonical_targets


def test_population_cluster_train_contract_and_version_inference(isolated_ml_dirs: Path) -> None:
    client = TestClient(app)
    job_uuid = str(uuid.uuid4())
    rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "jumlah_penduduk": 95000 + idx * 14000,
            "kepadatan_penduduk_per_km2": 32.5 + idx * 18.4,
            "laju_pertumbuhan_penduduk_persen": round(0.45 + (idx % 6) * 0.28, 2),
        }
        for idx, (code, name) in enumerate(ACEH_REGIONS[:18])
    ]

    res = client.post(
        "/api/ml/kependudukan/train",
        headers=HEADERS,
        json={
            "job_uuid": job_uuid,
            "training_job_id": 101,
            "sector": "kependudukan",
            "target_code": "population_cluster",
            "task_type": "clustering",
            "algorithm": "K-Means",
            "dataset_id": 1,
            "dataset_version_id": 1,
            "dataset_checksum": "a" * 64,
            "pipeline_version": "2.1.0",
            "feature_schema": [
                "jumlah_penduduk",
                "kepadatan_penduduk_per_km2",
                "laju_pertumbuhan_penduduk_persen",
            ],
            "request_id": job_uuid,
            "n_clusters": 3,
            "use_standard_scaler": True,
            "evaluate_k_candidates": True,
            "rows": rows,
        },
    )
    assert res.status_code == 200, res.text
    data = res.json()["data"]
    _assert_unified_contract(
        data,
        sector="kependudukan",
        target="population_cluster",
        algorithm="K-Means",
        task_type="clustering",
    )
    assert data["metrics"]["silhouette_score"] is not None
    assert data["metrics"]["davies_bouldin_index"] is not None
    assert data["metrics"]["inertia"] > 0
    assert len(data["metrics"]["centroids_original"]) == 3

    pred = client.post(
        "/api/ml/kependudukan/cluster-by-version",
        headers=HEADERS,
        json={
            "candidate_id": job_uuid,
            "jumlah_penduduk": 210000,
            "kepadatan_penduduk_per_km2": 180.0,
            "laju_pertumbuhan_penduduk_persen": 1.35,
        },
    )
    assert pred.status_code == 200, pred.text
    assert 0 <= pred.json()["data"]["cluster_id"] < 3


def test_population_forecast_sarimax_validation_training_and_inference(isolated_ml_dirs: Path) -> None:
    client = TestClient(app)

    # Gap year must fail with 422
    gap_rows = [
        {"kode_wilayah": "1171", "nama_wilayah": "Kota Banda Aceh", "tahun": yr, "jumlah_penduduk": 250000 + yr * 20}
        for yr in (2018, 2019, 2021, 2022, 2023, 2024)
    ]
    gap_res = client.post(
        "/api/ml/kependudukan/train-forecast",
        headers=HEADERS,
        json={"job_uuid": str(uuid.uuid4()), "forecast_horizon": 2, "rows": gap_rows},
    )
    assert gap_res.status_code == 422

    # Valid multi-region contiguous historical series
    rows = []
    for base_pop, (code, name) in zip((240000, 185000), ACEH_REGIONS[-2:]):
        for step, yr in enumerate(range(2016, 2025)):
            rows.append({
                "kode_wilayah": code,
                "nama_wilayah": name,
                "tahun": yr,
                "jumlah_penduduk": base_pop + step * 3400 + (step % 3) * 450,
            })

    job_uuid = str(uuid.uuid4())
    train_res = client.post(
        "/api/ml/kependudukan/train-forecast",
        headers=HEADERS,
        json={
            "job_uuid": job_uuid,
            "training_job_id": 102,
            "sector": "kependudukan",
            "target_code": "population_forecast",
            "task_type": "forecasting",
            "algorithm": "SARIMAX",
            "dataset_id": 2,
            "dataset_version_id": 2,
            "dataset_checksum": "b" * 64,
            "pipeline_version": "2.1.0",
            "feature_schema": ["tahun", "jumlah_penduduk"],
            "request_id": job_uuid,
            "forecast_horizon": 2,
            "order": [1, 1, 0],
            "seasonal_order": [0, 0, 0, 0],
            "rows": rows,
        },
    )
    assert train_res.status_code == 200, train_res.text
    data = train_res.json()["data"]
    _assert_unified_contract(
        data,
        sector="kependudukan",
        target="population_forecast",
        algorithm="SARIMAX",
        task_type="forecasting",
    )
    assert data["metrics"]["mae"] is not None
    assert data["metrics"]["rmse"] is not None
    assert data["artifact_metadata"]["period_range"] == {"start_year": 2016, "end_year": 2024}
    assert data["artifact_metadata"]["preprocessing"]["chronological_sort"] is True

    fc_res = client.post(
        "/api/ml/kependudukan/forecast-by-version",
        headers=HEADERS,
        json={"candidate_id": job_uuid, "horizon": 2, "kode_wilayah": "1174"},
    )
    assert fc_res.status_code == 200, fc_res.text
    assert len(fc_res.json()["data"]["forecasts"][0]["forecast"]) == 2


def test_education_rf_supports_both_classification_and_regression_with_leakage_guard(isolated_ml_dirs: Path) -> None:
    client = TestClient(app)

    # 1. Regression target with derived leakage exclusion
    reg_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2023 + (idx % 2),
            "jumlah_sekolah_sd": 60 + idx * 7,
            "jumlah_guru": 420 + idx * 35,
            "persen_ruang_baik": round(70.0 + (idx % 8) * 3.1, 2),
            "angka_partisipasi_murni": round(88.0 + (idx % 5) * 1.8, 2),
            "total_murid": 9000 + idx * 600,
            "rasio_murid_guru": round(13.5 + (idx % 7) * 1.4, 2),
        }
        for idx, (code, name) in enumerate(ACEH_REGIONS[:16])
    ]
    reg_uuid = str(uuid.uuid4())
    reg_res = client.post(
        "/api/ml/pendidikan/train-rf",
        headers=HEADERS,
        json={
            "job_uuid": reg_uuid,
            "training_job_id": 103,
            "sector": "pendidikan",
            "target_code": "education_indicator_rf",
            "task_type": "classification_or_regression",
            "algorithm": "RandomForestRegressor",
            "dataset_id": 3,
            "dataset_version_id": 3,
            "dataset_checksum": "c" * 64,
            "pipeline_version": "2.1.0",
            "feature_schema": ["jumlah_sekolah_sd", "jumlah_guru", "persen_ruang_baik", "angka_partisipasi_murni"],
            "target_schema": {"target_column": "rasio_murid_guru", "task_type": "regression"},
            "request_id": reg_uuid,
            "target_column": "rasio_murid_guru",
            "task_mode": "auto",
            "exclude_derived_leakage": True,
            "n_estimators": 30,
            "rows": reg_rows,
        },
    )
    assert reg_res.status_code == 200, reg_res.text
    reg_data = reg_res.json()["data"]
    _assert_unified_contract(
        reg_data,
        sector="pendidikan",
        target="education_indicator_rf",
        algorithm="RandomForestRegressor",
        task_type="regression",
    )
    reg_features = reg_data["artifact_metadata"].get("feature_columns") or reg_data["artifact_metadata"]["features"]
    assert "total_murid" not in reg_features
    assert "r2" in reg_data["metrics"]

    # 2. Classification target with actual categorical column (and temporal minority edge case safe fallback)
    cls_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "jumlah_sekolah_sd": 50 + idx * 8,
            "jumlah_guru": 350 + idx * 30,
            "persen_ruang_baik": round(62.0 + (idx % 9) * 3.5, 2),
            "angka_partisipasi_murni": round(82.0 + (idx % 6) * 2.1, 2),
            "kategori_kondisi_pendidikan": ("baik", "sedang", "perlu_perhatian")[idx % 3],
        }
        for idx, (code, name) in enumerate(ACEH_REGIONS[:15])
    ]
    cls_uuid = str(uuid.uuid4())
    cls_res = client.post(
        "/api/ml/pendidikan/train-rf",
        headers=HEADERS,
        json={
            "job_uuid": cls_uuid,
            "training_job_id": 104,
            "sector": "pendidikan",
            "target_code": "education_indicator_rf",
            "task_type": "classification_or_regression",
            "algorithm": "RandomForestClassifier",
            "dataset_id": 4,
            "dataset_version_id": 4,
            "dataset_checksum": "d" * 64,
            "pipeline_version": "2.1.0",
            "feature_schema": ["jumlah_sekolah_sd", "jumlah_guru", "persen_ruang_baik", "angka_partisipasi_murni"],
            "target_schema": {"target_column": "kategori_kondisi_pendidikan", "task_type": "classification"},
            "request_id": cls_uuid,
            "target_column": "kategori_kondisi_pendidikan",
            "task_mode": "classification",
            "n_estimators": 30,
            "rows": cls_rows,
        },
    )
    assert cls_res.status_code == 200, cls_res.text
    cls_data = cls_res.json()["data"]
    _assert_unified_contract(
        cls_data,
        sector="pendidikan",
        target="education_indicator_rf",
        algorithm="RandomForestClassifier",
        task_type="classification",
    )
    assert "confusion_matrix" in cls_data["metrics"]
    assert "accuracy" in cls_data["metrics"]

    pred_reg = client.post(
        "/api/ml/pendidikan/predict-rf-by-version",
        headers=HEADERS,
        json={"candidate_id": reg_uuid, "rows": [reg_rows[0]]},
    )
    assert pred_reg.status_code == 200, pred_reg.text
    assert isinstance(pred_reg.json()["data"]["predictions"][0]["predicted_value"], float)

    pred_cls = client.post(
        "/api/ml/pendidikan/predict-rf-by-version",
        headers=HEADERS,
        json={"candidate_id": cls_uuid, "rows": [cls_rows[0]]},
    )
    assert pred_cls.status_code == 200, pred_cls.text
    assert pred_cls.json()["data"]["predictions"][0]["predicted_category"] in {"baik", "sedang", "perlu_perhatian"}


def test_agriculture_clustering_contract_and_version_inference(isolated_ml_dirs: Path) -> None:
    client = TestClient(app)

    agri_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "luas_panen_ha": 4200.0 + idx * 850.0,
            "produksi_ton": 18500.0 + idx * 4200.0,
            "produktivitas": round(4.2 + (idx % 5) * 0.35, 2),
        }
        for idx, (code, name) in enumerate(ACEH_REGIONS[:15])
    ]
    agri_uuid = str(uuid.uuid4())
    agri_res = client.post(
        "/api/ml/pertanian/train-clusters",
        headers=HEADERS,
        json={
            "job_uuid": agri_uuid,
            "training_job_id": 105,
            "sector": "pertanian",
            "target_code": "agriculture_region_cluster",
            "task_type": "clustering",
            "algorithm": "K-Means",
            "dataset_id": 5,
            "dataset_version_id": 5,
            "dataset_checksum": "e" * 64,
            "pipeline_version": "2.1.0",
            "feature_schema": ["luas_panen_ha", "produksi_ton", "produktivitas"],
            "request_id": agri_uuid,
            "n_clusters": 3,
            "rows": agri_rows,
        },
    )
    assert agri_res.status_code == 200, agri_res.text
    _assert_unified_contract(
        agri_res.json()["data"],
        sector="pertanian",
        target="agriculture_region_cluster",
        algorithm="K-Means",
        task_type="clustering",
    )
    agri_pred = client.post(
        "/api/ml/pertanian/cluster-by-version",
        headers=HEADERS,
        json={"candidate_id": agri_uuid, "rows": agri_rows[:2]},
    )
    assert agri_pred.status_code == 200
    assert len(agri_pred.json()["data"]["predictions"]) == 2


def test_health_clustering_contract_pii_block_and_version_inference(isolated_ml_dirs: Path) -> None:
    client = TestClient(app)

    # Health PII value and PII header rejection
    pii_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "identitas_pasien": f"P-{idx}",
            "jumlah_faskes": 14 + idx * 2,
            "jumlah_tenaga_medis": 210 + idx * 45,
        }
        for idx, (code, name) in enumerate(ACEH_REGIONS[:10])
    ]
    assert client.post(
        "/api/ml/kesehatan/train-clusters",
        headers=HEADERS,
        json={"job_uuid": str(uuid.uuid4()), "rows": pii_rows},
    ).status_code == 422

    health_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "jumlah_faskes": 14 + idx * 3,
            "jumlah_tenaga_medis": 210 + idx * 55,
            "rasio_tempat_tidur_per_1000": round(0.85 + idx * 0.12, 2),
        }
        for idx, (code, name) in enumerate(ACEH_REGIONS[:15])
    ]
    health_uuid = str(uuid.uuid4())
    health_res = client.post(
        "/api/ml/kesehatan/train-clusters",
        headers=HEADERS,
        json={
            "job_uuid": health_uuid,
            "training_job_id": 106,
            "sector": "kesehatan",
            "target_code": "health_region_cluster",
            "task_type": "clustering",
            "algorithm": "K-Means",
            "dataset_id": 6,
            "dataset_version_id": 6,
            "dataset_checksum": "f" * 64,
            "pipeline_version": "2.1.0",
            "feature_schema": ["jumlah_faskes", "jumlah_tenaga_medis", "rasio_tempat_tidur_per_1000"],
            "request_id": health_uuid,
            "n_clusters": 3,
            "rows": health_rows,
        },
    )
    assert health_res.status_code == 200, health_res.text
    _assert_unified_contract(
        health_res.json()["data"],
        sector="kesehatan",
        target="health_region_cluster",
        algorithm="K-Means",
        task_type="clustering",
    )
    health_pred = client.post(
        "/api/ml/kesehatan/cluster-by-version",
        headers=HEADERS,
        json={"candidate_id": health_uuid, "rows": health_rows[:2]},
    )
    assert health_pred.status_code == 200
    assert len(health_pred.json()["data"]["predictions"]) == 2


def test_disaster_rf_excludes_post_event_leakage_and_enforces_idempotency(isolated_ml_dirs: Path) -> None:
    client = TestClient(app)
    labels = ["rendah", "sedang", "tinggi"]
    rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2020 + (idx % 5),
            "bulan": (idx % 12) + 1,
            "elevasi_m": 15.0 + idx * 24.0,
            "kemiringan_lereng_deg": round(3.0 + idx * 1.4, 2),
            "curah_hujan_mm": 180.0 + idx * 18.0,
            "korban_jiwa": idx * 2,
            "pengungsi": idx * 30,
            "kerugian_rp": idx * 5000000,
            "kategori_risiko": labels[idx % 3],
        }
        for idx, (code, name) in enumerate(ACEH_REGIONS[:18])
    ]

    job_uuid = str(uuid.uuid4())
    payload = {
        "job_uuid": job_uuid,
        "training_job_id": 107,
        "sector": "kebencanaan",
        "target_code": "disaster_risk_classification",
        "task_type": "classification",
        "algorithm": "RandomForestClassifier",
        "dataset_id": 7,
        "dataset_version_id": 7,
        "dataset_checksum": "1" * 64,
        "pipeline_version": "2.1.0",
        "feature_schema": ["bulan", "elevasi_m", "kemiringan_lereng_deg", "curah_hujan_mm"],
        "target_schema": {"target_column": "kategori_risiko", "task_type": "classification"},
        "request_id": job_uuid,
        "target_column": "kategori_risiko",
        "n_estimators": 30,
        "exclude_post_event_leakage": True,
        "rows": rows,
    }
    first = client.post("/api/ml/kebencanaan/train-risk", headers=HEADERS, json=payload)
    assert first.status_code == 200, first.text
    first_data = first.json()["data"]
    _assert_unified_contract(
        first_data,
        sector="kebencanaan",
        target="disaster_risk_classification",
        algorithm="RandomForestClassifier",
        task_type="classification",
    )
    feature_cols = first_data["artifact_metadata"].get("feature_columns") or first_data["artifact_metadata"]["features"]
    assert "korban_jiwa" not in feature_cols
    assert "pengungsi" not in feature_cols
    assert "kerugian_rp" not in feature_cols
    assert "feature_importance" in first_data["metrics"]

    # Idempotent replay with same job_uuid + checksum returns identical candidate checksum
    replay = client.post("/api/ml/kebencanaan/train-risk", headers=HEADERS, json=payload)
    assert replay.status_code == 200
    assert replay.json()["data"]["checksum"] == first_data["checksum"]

    # Conflicting checksum with same job_uuid must be rejected (409)
    conflict = client.post(
        "/api/ml/kebencanaan/train-risk",
        headers=HEADERS,
        json={**payload, "dataset_checksum": "2" * 64},
    )
    assert conflict.status_code == 409

    pred = client.post(
        "/api/ml/kebencanaan/classify-risk-by-version",
        headers=HEADERS,
        json={"candidate_id": job_uuid, "rows": rows[:2]},
    )
    assert pred.status_code == 200
    assert len(pred.json()["data"]["predictions"]) == 2
