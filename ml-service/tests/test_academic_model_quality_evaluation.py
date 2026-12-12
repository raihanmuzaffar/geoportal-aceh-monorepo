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

os.environ.setdefault("ML_SERVICE_API_KEY", "test-academic-eval-key")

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
ACEH_SAMPLE = [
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
    ("1171", "Kota Banda Aceh"),
    ("1172", "Kota Sabang"),
    ("1173", "Kota Langsa"),
    ("1174", "Kota Lhokseumawe"),
]


@pytest.fixture()
def isolated_academic_dirs(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    dirs = {
        "pop": tmp_path / "kependudukan",
        "pop_f": tmp_path / "kependudukan_forecast",
        "edu_rf": tmp_path / "pendidikan_rf",
        "agri": tmp_path / "pertanian_cluster",
        "health": tmp_path / "kesehatan_cluster",
        "dis_rf": tmp_path / "kebencanaan_rf",
        "jobs": tmp_path / ".runtime_jobs",
    }
    for folder in dirs.values():
        folder.mkdir(parents=True, exist_ok=True)

    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", dirs["pop"])
    monkeypatch.setattr(kependudukan, "MODEL_PATH", dirs["pop"] / "kmeans_kependudukan.joblib")
    monkeypatch.setattr(kependudukan, "METADATA_PATH", dirs["pop"] / "metadata.json")
    monkeypatch.setattr(kependudukan, "FORECAST_ARTIFACT_DIR", dirs["pop_f"])
    monkeypatch.setattr(kependudukan, "FORECAST_MODEL_PATH", dirs["pop_f"] / "sarimax_population.joblib")
    monkeypatch.setattr(kependudukan, "FORECAST_METADATA_PATH", dirs["pop_f"] / "metadata_sarimax.json")

    monkeypatch.setattr(pendidikan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(pendidikan, "RF_ARTIFACT_DIR", dirs["edu_rf"])
    monkeypatch.setattr(pendidikan, "RF_MODEL_PATH", dirs["edu_rf"] / "rf_education.joblib")
    monkeypatch.setattr(pendidikan, "RF_METADATA_PATH", dirs["edu_rf"] / "metadata_rf.json")

    monkeypatch.setattr(pertanian, "BASE_DIR", tmp_path)
    monkeypatch.setattr(pertanian, "CLUSTER_ARTIFACT_DIR", dirs["agri"])
    monkeypatch.setattr(pertanian, "CLUSTER_MODEL_PATH", dirs["agri"] / "kmeans_agriculture.joblib")
    monkeypatch.setattr(pertanian, "CLUSTER_METADATA_PATH", dirs["agri"] / "metadata_agriculture.json")

    monkeypatch.setattr(kesehatan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kesehatan, "CLUSTER_ARTIFACT_DIR", dirs["health"])
    monkeypatch.setattr(kesehatan, "CLUSTER_MODEL_PATH", dirs["health"] / "kmeans_health.joblib")
    monkeypatch.setattr(kesehatan, "CLUSTER_METADATA_PATH", dirs["health"] / "metadata_health.json")

    monkeypatch.setattr(kebencanaan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kebencanaan, "RF_ARTIFACT_DIR", dirs["dis_rf"])
    monkeypatch.setattr(kebencanaan, "RF_MODEL_PATH", dirs["dis_rf"] / "rf_disaster_risk.joblib")
    monkeypatch.setattr(kebencanaan, "RF_METADATA_PATH", dirs["dis_rf"] / "metadata_disaster_risk.json")

    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", dirs["jobs"])
    return tmp_path


def test_kmeans_targets_emit_outlier_stability_and_domain_diagnostics(isolated_academic_dirs: Path) -> None:
    client = TestClient(app)

    pop_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "jumlah_penduduk": 55000 + idx * 12000 + (850000 if idx == len(ACEH_SAMPLE) - 1 else 0),
            "kepadatan_penduduk_per_km2": 35.0 + idx * 15.5 + (4200.0 if idx == len(ACEH_SAMPLE) - 1 else 0.0),
            "laju_pertumbuhan_penduduk_persen": 0.8 + (idx % 4) * 0.35,
        }
        for idx, (code, name) in enumerate(ACEH_SAMPLE)
    ]
    pop_job = str(uuid.uuid4())
    pop_res = client.post(
        "/api/ml/kependudukan/train",
        headers=HEADERS,
        json={
            "job_uuid": pop_job,
            "sector": "kependudukan",
            "target_code": "population_cluster",
            "task_type": "clustering",
            "dataset_id": 1,
            "dataset_version_id": 1,
            "dataset_checksum": "a" * 64,
            "pipeline_version": "2.1.0",
            "algorithm": "K-Means",
            "feature_schema": [
                "jumlah_penduduk",
                "kepadatan_penduduk_per_km2",
                "laju_pertumbuhan_penduduk_persen",
            ],
            "training_job_id": 101,
            "request_id": pop_job,
            "dataset_classification": "TEST_FIXTURE",
            "rows": pop_rows,
            "n_clusters": 3,
            "random_state": 42,
        },
    )
    assert pop_res.status_code == 200
    pop_data = pop_res.json()["data"]
    assert pop_data["dataset_provenance"]["dataset_classification"] == "TEST_FIXTURE"
    assert "outlier_diagnostics" in pop_data["metrics"]
    assert "stability_summary" in pop_data["metrics"]
    assert pop_data["metrics"]["scaling_applied"] is True
    assert "non-ordinal" in pop_data["metrics"]["non_ordinal_note"].lower()

    agri_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "luas_panen_ha": 4000.0 + idx * 950.0,
            "produksi_ton": 18000.0 + idx * 4200.0,
            "produktivitas_ton_per_ha": 4.2 + (idx % 5) * 0.25,
        }
        for idx, (code, name) in enumerate(ACEH_SAMPLE)
    ]
    agri_job = str(uuid.uuid4())
    agri_res = client.post(
        "/api/ml/pertanian/train-clusters",
        headers=HEADERS,
        json={
            "job_uuid": agri_job,
            "sector": "pertanian",
            "target_code": "agriculture_region_cluster",
            "task_type": "clustering",
            "dataset_id": 2,
            "dataset_version_id": 2,
            "dataset_checksum": "b" * 64,
            "pipeline_version": "2.1.0",
            "algorithm": "K-Means",
            "feature_schema": ["luas_panen_ha", "produksi_ton", "produktivitas_ton_per_ha"],
            "training_job_id": 102,
            "request_id": agri_job,
            "rows": agri_rows,
            "n_clusters": 3,
        },
    )
    assert agri_res.status_code == 200
    agri_metrics = agri_res.json()["data"]["metrics"]
    assert "unit_comparability_note" in agri_metrics
    assert "outlier_diagnostics" in agri_metrics

    health_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "jumlah_rumah_sakit": 1 + (idx % 4),
            "jumlah_puskesmas": 8 + (idx % 12),
            "jumlah_tenaga_medis": 35 + idx * 9,
        }
        for idx, (code, name) in enumerate(ACEH_SAMPLE)
    ]
    health_job = str(uuid.uuid4())
    health_res = client.post(
        "/api/ml/kesehatan/train-clusters",
        headers=HEADERS,
        json={
            "job_uuid": health_job,
            "sector": "kesehatan",
            "target_code": "health_region_cluster",
            "task_type": "clustering",
            "dataset_id": 3,
            "dataset_version_id": 3,
            "dataset_checksum": "c" * 64,
            "pipeline_version": "2.1.0",
            "algorithm": "K-Means",
            "feature_schema": ["jumlah_rumah_sakit", "jumlah_puskesmas", "jumlah_tenaga_medis"],
            "training_job_id": 103,
            "request_id": health_job,
            "rows": health_rows,
            "n_clusters": 3,
        },
    )
    assert health_res.status_code == 200
    health_metrics = health_res.json()["data"]["metrics"]
    assert health_metrics["privacy_summary"]["pii_present"] is False
    assert "denominator_verification" in health_metrics


def test_population_forecast_sarimax_computes_naive_and_drift_baselines(isolated_academic_dirs: Path) -> None:
    client = TestClient(app)
    rows = []
    for yr in range(2016, 2025):
        for code, name, base in [("1101", "Kabupaten Simeulue", 90000), ("1171", "Kota Banda Aceh", 240000)]:
            rows.append({
                "kode_wilayah": code,
                "nama_wilayah": name,
                "tahun": yr,
                "jumlah_penduduk": base + (yr - 2016) * 2400,
            })

    forecast_job = str(uuid.uuid4())
    res = client.post(
        "/api/ml/kependudukan/train-forecast",
        headers=HEADERS,
        json={
            "job_uuid": forecast_job,
            "sector": "kependudukan",
            "target_code": "population_forecast",
            "task_type": "forecasting",
            "dataset_id": 4,
            "dataset_version_id": 4,
            "dataset_checksum": "d" * 64,
            "pipeline_version": "2.1.0",
            "algorithm": "SARIMAX",
            "feature_schema": ["tahun", "jumlah_penduduk"],
            "training_job_id": 104,
            "request_id": forecast_job,
            "rows": rows,
            "order": [1, 1, 0],
            "forecast_horizon": 2,
        },
    )
    assert res.status_code == 200
    metrics = res.json()["data"]["metrics"]
    assert isinstance(metrics["train_samples"], int) and metrics["train_samples"] > 0
    assert isinstance(metrics["test_samples"], int) and metrics["test_samples"] > 0
    assert "naive_last_value" in metrics["baseline_comparison"]
    assert "drift_linear" in metrics["baseline_comparison"]
    assert isinstance(metrics["baseline_comparison"]["beats_naive_mae"], bool)
    assert metrics["residual_diagnostics_summary"]["short_series_warning"] is True


def test_education_rf_and_disaster_rf_emit_baselines_macro_metrics_and_overfitting(isolated_academic_dirs: Path) -> None:
    client = TestClient(app)

    edu_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": yr,
            "jumlah_sekolah": 120 + idx * 10 + (yr - 2022) * 3,
            "jumlah_guru": 950 + idx * 75,
            "jumlah_siswa": 15000 + idx * 1400,
            "persen_ruang_baik": 72.0 + (idx % 5) * 4.0,
            "kategori_kondisi_pendidikan": ["Tinggi", "Sedang", "Rendah"][idx % 3],
        }
        for yr in (2022, 2023, 2024)
        for idx, (code, name) in enumerate(ACEH_SAMPLE[:12])
    ]

    cls_job = str(uuid.uuid4())
    cls_res = client.post(
        "/api/ml/pendidikan/train-rf",
        headers=HEADERS,
        json={
            "job_uuid": cls_job,
            "sector": "pendidikan",
            "target_code": "education_indicator_rf",
            "task_type": "classification_or_regression",
            "dataset_id": 5,
            "dataset_version_id": 5,
            "dataset_checksum": "e" * 64,
            "pipeline_version": "2.1.0",
            "algorithm": "RandomForestClassifier",
            "feature_schema": ["jumlah_sekolah", "jumlah_guru", "jumlah_siswa", "persen_ruang_baik"],
            "training_job_id": 105,
            "request_id": cls_job,
            "rows": edu_rows,
            "target_column": "kategori_kondisi_pendidikan",
            "task_mode": "classification",
            "random_state": 42,
        },
    )
    assert cls_res.status_code == 200
    cls_metrics = cls_res.json()["data"]["metrics"]
    assert "macro_precision" in cls_metrics
    assert "macro_recall" in cls_metrics
    assert "macro_f1" in cls_metrics
    assert "per_class_metrics" in cls_metrics
    assert cls_metrics["baseline_comparison"]["baseline_type"] == "majority_class"
    assert "overfitting_check" in cls_metrics
    assert cls_metrics["leakage_assessment"]["status"] == "PASS"

    dis_rows = [
        {
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2019 + (r_idx % 5),
            "jenis_bencana": ["Banjir", "Longsor", "Gempa"][r_idx % 3],
            "frekuensi_historis": 2 + (r_idx % 7),
            "curah_hujan_mm": 140.0 + (r_idx * 17) % 180,
            "indeks_kerentanan": round(0.25 + ((r_idx * 13) % 70) / 100.0, 2),
            "kategori_risiko": "Tinggi" if (r_idx % 4 == 0) else ("Sedang" if (r_idx % 2 == 0) else "Rendah"),
        }
        for r_idx in range(36)
        for code, name in [ACEH_SAMPLE[r_idx % len(ACEH_SAMPLE)]]
    ]
    dis_job = str(uuid.uuid4())
    dis_res = client.post(
        "/api/ml/kebencanaan/train-risk",
        headers=HEADERS,
        json={
            "job_uuid": dis_job,
            "sector": "kebencanaan",
            "target_code": "disaster_risk_classification",
            "task_type": "classification",
            "dataset_id": 6,
            "dataset_version_id": 6,
            "dataset_checksum": "f" * 64,
            "pipeline_version": "2.1.0",
            "algorithm": "RandomForestClassifier",
            "feature_schema": [
                "tahun",
                "jenis_bencana",
                "frekuensi_historis",
                "curah_hujan_mm",
                "indeks_kerentanan",
            ],
            "training_job_id": 106,
            "request_id": dis_job,
            "target_schema": {
                "target_column": "kategori_risiko",
                "dataset_classification": "TEST_FIXTURE",
            },
            "rows": dis_rows,
            "target_column": "kategori_risiko",
            "random_state": 42,
        },
    )
    assert dis_res.status_code == 200
    dis_metrics = dis_res.json()["data"]["metrics"]
    assert "macro_precision" in dis_metrics
    assert "macro_recall" in dis_metrics
    assert "per_class_metrics" in dis_metrics
    assert "class_imbalance_analysis" in dis_metrics
    assert dis_metrics["baseline_comparison"]["baseline_type"] == "majority_class"
    assert dis_metrics["overfitting_check"]["train_accuracy"] >= 0.0
    assert dis_metrics["leakage_assessment"]["status"] == "PASS"
    assert dis_metrics["label_provenance"]["is_fixture_or_simulated"] is True
