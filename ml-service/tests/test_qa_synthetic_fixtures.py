"""Stage 7R.9 automated verification for synthetic QA fixtures, six canonical targets,
TEST_FIXTURE non-promotion markers, and HTTP 410 blocking on all four legacy targets.
"""

from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path
import sys
import uuid

from fastapi.testclient import TestClient
import pytest

ML_SERVICE_ROOT = Path(__file__).resolve().parents[1]
REPO_ROOT = ML_SERVICE_ROOT.parent
SYNTHETIC_DIR = REPO_ROOT / "qa" / "datasets" / "synthetic"

if str(ML_SERVICE_ROOT) not in sys.path:
    sys.path.insert(0, str(ML_SERVICE_ROOT))

os.environ.setdefault("ML_SERVICE_API_KEY", "test-qa-stage7r9-key")

from main import app  # noqa: E402
from routers._artifact_utils import is_fixture_artifact  # noqa: E402
from routers import (  # noqa: E402
    kebencanaan,
    kependudukan,
    kesehatan,
    pendidikan,
    pertanian,
    training_control,
)

TEST_API_KEY = "test-qa-stage7r9-key"
HEADERS = {"X-ML-API-Key": TEST_API_KEY}


@pytest.fixture()
def isolated_qa_artifact_dirs(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    monkeypatch.setenv("ML_SERVICE_API_KEY", "test-qa-stage7r9-key")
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


def test_qa_synthetic_manifest_integrity_and_dataset_validation(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    manifest = json.loads((SYNTHETIC_DIR / "manifest.json").read_text(encoding="utf-8"))
    assert manifest["dataset_classification"] == "TEST_FIXTURE"
    assert manifest["official_data"] is False
    assert manifest["publication_allowed"] is False
    assert manifest["seed"] == 20261212
    assert len(manifest["files"]) == 12

    for fname, meta in manifest["files"].items():
        fpath = SYNTHETIC_DIR / fname
        assert fpath.is_file(), f"missing fixture {fname}"
        actual_sha = hashlib.sha256(fpath.read_bytes()).hexdigest()
        assert actual_sha == meta["sha256"], f"checksum mismatch for {fname}"

    client = TestClient(app)
    for target, sector in [
        ("population_cluster", "kependudukan"),
        ("population_forecast", "kependudukan"),
        ("education_indicator_rf", "pendidikan"),
        ("agriculture_region_cluster", "pertanian"),
        ("health_region_cluster", "kesehatan"),
        ("disaster_risk_classification", "kebencanaan"),
    ]:
        csv_text = (SYNTHETIC_DIR / f"{target}.csv").read_text(encoding="utf-8")
        res = client.post(
            "/api/ml/datasets/validate",
            headers=HEADERS,
            json={
                "sector": sector,
                "target_slug": target,
                "csv_content": csv_text,
                "source_organization": "QA Synthetic Fixture Generator",
                "source_verified": True,
            },
        )
        assert res.status_code == 200, f"{target} validation HTTP {res.status_code}: {res.text}"
        body = res.json()["data"]
        assert body["dataset_status"] == "VALID", f"{target} unexpected status {body}"
        assert body["trainable"] is True
        assert body["data_quality_report"]["pii_detection"]["detected"] is False


def test_qa_synthetic_fixtures_train_all_six_canonical_targets_isolated(
    isolated_qa_artifact_dirs: Path,
) -> None:
    client = TestClient(app)

    specs = [
        (
            "population_cluster",
            "kependudukan",
            "/api/ml/kependudukan/train",
            "clustering",
            "K-Means",
            ["jumlah_penduduk", "kepadatan_penduduk_per_km2", "laju_pertumbuhan_penduduk_persen"],
            {"n_clusters": 3, "random_state": 42},
        ),
        (
            "population_forecast",
            "kependudukan",
            "/api/ml/kependudukan/train-forecast",
            "forecasting",
            "SARIMAX",
            ["tahun", "jumlah_penduduk"],
            {"order": [1, 1, 0], "forecast_horizon": 2},
        ),
        (
            "education_indicator_rf",
            "pendidikan",
            "/api/ml/pendidikan/train-rf",
            "classification_or_regression",
            "RandomForestClassifier",
            ["jumlah_sekolah", "jumlah_guru", "jumlah_murid_sd", "persen_ruang_baik"],
            {
                "target_column": "kategori_kondisi_pendidikan",
                "task_mode": "classification",
                "random_state": 42,
            },
        ),
        (
            "agriculture_region_cluster",
            "pertanian",
            "/api/ml/pertanian/train-clusters",
            "clustering",
            "K-Means",
            ["luas_panen_ha", "produksi_ton", "produktivitas"],
            {"n_clusters": 3, "random_state": 42},
        ),
        (
            "health_region_cluster",
            "kesehatan",
            "/api/ml/kesehatan/train-clusters",
            "clustering",
            "K-Means",
            ["jumlah_rumah_sakit", "jumlah_faskes", "jumlah_tenaga_medis", "indeks_sanitasi"],
            {"n_clusters": 3, "random_state": 42},
        ),
        (
            "disaster_risk_classification",
            "kebencanaan",
            "/api/ml/kebencanaan/train-risk",
            "classification",
            "RandomForestClassifier",
            [
                "jenis_bencana",
                "elevasi_m",
                "kemiringan_lereng_deg",
                "curah_hujan_mm",
                "jarak_sungai_km",
                "frekuensi_historis",
            ],
            {
                "target_column": "kategori_risiko",
                "target_schema": {
                    "target_column": "kategori_risiko",
                    "dataset_classification": "TEST_FIXTURE",
                },
                "random_state": 42,
            },
        ),
    ]

    for idx, (target, sector, endpoint, task_type, algo, features, extra) in enumerate(specs, start=1):
        fixture = json.loads((SYNTHETIC_DIR / f"{target}.json").read_text(encoding="utf-8"))
        assert fixture["dataset_classification"] == "TEST_FIXTURE"
        job_id = str(uuid.uuid4())
        payload = {
            "job_uuid": job_id,
            "sector": sector,
            "target_code": target,
            "task_type": task_type,
            "dataset_id": idx,
            "dataset_version_id": idx,
            "dataset_checksum": hashlib.sha256(
                (SYNTHETIC_DIR / f"{target}.csv").read_bytes()
            ).hexdigest(),
            "pipeline_version": "2.1.0",
            "algorithm": algo,
            "feature_schema": features,
            "training_job_id": 900 + idx,
            "request_id": job_id,
            "dataset_classification": "TEST_FIXTURE",
            "rows": fixture["rows"],
            **extra,
        }
        res = client.post(endpoint, headers=HEADERS, json=payload)
        assert res.status_code == 200, f"{target} train failed ({res.status_code}): {res.text}"
        data = res.json()["data"]
        assert data["dataset_provenance"]["dataset_classification"] == "TEST_FIXTURE"
        assert data["metrics"]["evaluation_metadata"]["is_fixture_evaluation"] is True
        assert data["artifact_metadata"]["validation_status"] == "TEST_FIXTURE_ONLY"
        assert is_fixture_artifact(data["artifact_metadata"]) is True


def test_four_legacy_targets_remain_rejected_with_http_410(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    monkeypatch.delenv("ML_ALLOW_LEGACY_TARGETS", raising=False)
    client = TestClient(app)
    legacy_endpoints = [
        ("student_distribution_cluster", "/api/ml/pendidikan/train-students"),
        ("agricultural_productivity", "/api/ml/pertanian/train-productivity"),
        ("health_risk_classification", "/api/ml/kesehatan/train-risk"),
        ("disaster_hotspot_clustering", "/api/ml/kebencanaan/train-hotspots"),
    ]
    for legacy_target, path in legacy_endpoints:
        res = client.post(path, headers=HEADERS, json={})
        assert res.status_code == 410, f"expected 410 for {legacy_target} ({path}), got {res.status_code}"
        body = res.json()
        assert body["code"] == "LEGACY_TARGET_DEPRECATED"
        assert legacy_target in body["message"]
