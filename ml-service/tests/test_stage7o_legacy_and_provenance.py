from __future__ import annotations

import os
from pathlib import Path
import sys
import uuid

from fastapi import HTTPException
from fastapi.testclient import TestClient
import joblib
import pytest

ML_SERVICE_ROOT = Path(__file__).resolve().parents[1]
if str(ML_SERVICE_ROOT) not in sys.path:
    sys.path.insert(0, str(ML_SERVICE_ROOT))

from main import app  # noqa: E402
from routers import kependudukan, training_control  # noqa: E402
from routers._artifact_utils import (  # noqa: E402
    LEGACY_TARGETS,
    artifact_provenance_classification,
    compute_file_sha256,
    is_fixture_artifact,
    load_active_bundle,
)

HEADERS = {"X-ML-API-Key": os.environ["ML_SERVICE_API_KEY"]}


@pytest.fixture()
def isolated_population_dirs(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    pop_dir = tmp_path / "kependudukan"
    jobs_dir = tmp_path / ".runtime_jobs"
    pop_dir.mkdir(parents=True, exist_ok=True)
    jobs_dir.mkdir(parents=True, exist_ok=True)

    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", pop_dir)
    monkeypatch.setattr(kependudukan, "MODEL_PATH", pop_dir / "kmeans_kependudukan.joblib")
    monkeypatch.setattr(kependudukan, "METADATA_PATH", pop_dir / "metadata.json")
    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", jobs_dir)
    return tmp_path


def _population_rows() -> list[dict]:
    return [
        {
            "kode_wilayah": f"11{idx:02d}",
            "nama_wilayah": f"Wilayah {idx}",
            "tahun": 2024,
            "jumlah_penduduk": 95000 + idx * 14000,
            "kepadatan_penduduk_per_km2": 32.5 + idx * 18.4,
            "laju_pertumbuhan_penduduk_persen": round(0.45 + (idx % 6) * 0.28, 2),
        }
        for idx in range(1, 13)
    ]


def _population_training_payload(job_uuid: str, classification: str | None = None) -> dict:
    payload = {
        "job_uuid": job_uuid,
        "training_job_id": 9001,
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
        "rows": _population_rows(),
    }
    if classification is not None:
        payload["dataset_classification"] = classification
    return payload


def test_legacy_targets_are_deprecated_by_default(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("ML_ALLOW_LEGACY_TARGETS", "0")
    client = TestClient(app)

    legacy_cases = [
        ("/api/ml/pendidikan/train-students", {"job_uuid": str(uuid.uuid4()), "rows": []}),
        ("/api/ml/pendidikan/activate-students", {"candidate_id": "v1"}),
        ("/api/ml/pendidikan/cluster-students", {"rows": []}),
        ("/api/ml/pertanian/train-productivity", {"job_uuid": str(uuid.uuid4()), "rows": []}),
        ("/api/ml/pertanian/predict-productivity", {"rows": []}),
        ("/api/ml/kesehatan/train-risk", {"job_uuid": str(uuid.uuid4()), "rows": []}),
        ("/api/ml/kesehatan/classify-risk", {"rows": []}),
        ("/api/ml/kebencanaan/train-hotspots", {"job_uuid": str(uuid.uuid4()), "rows": []}),
        ("/api/ml/kebencanaan/predict-disaster", {"rows": []}),
    ]
    for path, payload in legacy_cases:
        response = client.post(path, json=payload, headers=HEADERS)
        assert response.status_code == 410, (path, response.text)
        assert response.json()["code"] == "LEGACY_TARGET_DEPRECATED", path

    assert LEGACY_TARGETS == {
        "student_distribution_cluster",
        "agricultural_productivity",
        "health_risk_classification",
        "disaster_hotspot_clustering",
    }


def test_canonical_targets_are_not_blocked_by_legacy_guard(
    isolated_population_dirs: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setenv("ML_ALLOW_LEGACY_TARGETS", "0")
    client = TestClient(app)
    job_uuid = str(uuid.uuid4())

    response = client.post(
        "/api/ml/kependudukan/train",
        headers=HEADERS,
        json=_population_training_payload(job_uuid),
    )
    assert response.status_code == 200, response.text
    assert response.json()["data"]["status"] == "COMPLETED"


def test_explicit_fixture_candidate_cannot_be_activated(
    isolated_population_dirs: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setenv("ML_ALLOW_LEGACY_TARGETS", "0")
    client = TestClient(app)
    job_uuid = str(uuid.uuid4())

    trained = client.post(
        "/api/ml/kependudukan/train",
        headers=HEADERS,
        json=_population_training_payload(job_uuid, classification="TEST_FIXTURE"),
    )
    assert trained.status_code == 200, trained.text
    metadata = trained.json()["data"]["artifact_metadata"]
    assert is_fixture_artifact(metadata) is True

    activated = client.post(
        "/api/ml/kependudukan/activate",
        headers=HEADERS,
        json={"candidate_id": job_uuid},
    )
    assert activated.status_code == 422, activated.text
    assert activated.json()["detail"]["code"] == "FIXTURE_ARTIFACT_NOT_ALLOWED"


@pytest.mark.parametrize(
    "metadata,expected",
    [
        ({"dataset_classification": "TEST_FIXTURE"}, True),
        ({"dataset_provenance": {"dataset_classification": "simulated"}}, True),
        ({"dataset_classification": "OFFICIAL"}, False),
        ({}, False),
    ],
)
def test_provenance_detection(metadata: dict, expected: bool) -> None:
    assert is_fixture_artifact(metadata) is expected
    if expected:
        assert artifact_provenance_classification(metadata) in {"TEST_FIXTURE", "SIMULATED"}


def test_active_inference_rejects_explicit_fixture_artifact(tmp_path: Path) -> None:
    model_path = tmp_path / "active.joblib"
    metadata_path = tmp_path / "active.json"
    joblib.dump({"ok": True}, model_path)
    checksum = compute_file_sha256(model_path)
    metadata_path.write_text(
        (
            '{"model_version": "fixture-v1", "active": true, "sector": "kependudukan",'
            ' "target": "population_cluster", "checksum": "' + checksum + '",'
            ' "dataset_classification": "SIMULATED"}'
        ),
        encoding="utf-8",
    )

    with pytest.raises(HTTPException) as excinfo:
        load_active_bundle(
            model_path,
            metadata_path,
            "tidak tersedia",
            allow_fixture_provenance=False,
        )
    assert excinfo.value.status_code == 422
    assert excinfo.value.detail["code"] == "FIXTURE_ARTIFACT_NOT_ALLOWED"

    bundle, metadata = load_active_bundle(model_path, metadata_path, "tidak tersedia")
    assert bundle == {"ok": True}
    assert metadata["model_version"] == "fixture-v1"
