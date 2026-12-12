import hashlib
import json
from pathlib import Path
import uuid

import pytest
from fastapi.testclient import TestClient

from main import app
from routers import kebencanaan, kependudukan, kesehatan, pendidikan, pertanian
from routers._artifact_utils import neutralize_cluster_profile

TEST_API_KEY = "test-ml-api-key"
HEADERS = {"X-ML-API-Key": TEST_API_KEY}
BASE_DIR = Path(__file__).resolve().parents[1]
FIXTURE_METADATA = {
    "label": "TEST_FIXTURE_NOT_OFFICIAL_DATA",
    "purpose": "Pipeline and contract tests only; values do not represent Aceh statistics.",
    "publication_allowed": False,
}


@pytest.fixture
def client():
    return TestClient(app)


def _load_population_fixture_rows() -> tuple[list[dict], str]:
    rows = [
        {
            "kode_wilayah": f"TEST-{index + 1:03d}",
            "nama_wilayah": f"TEST FIXTURE AREA {index + 1:03d}",
            "jumlah_penduduk": 1000 + index * 137,
            "kepadatan_penduduk_per_km2": 18 + index * 7.5,
            "laju_pertumbuhan_penduduk_persen": 0.4 + (index % 6) * 0.18,
        }
        for index in range(23)
    ]
    fixture_bytes = json.dumps(
        {"metadata": FIXTURE_METADATA, "rows": rows},
        sort_keys=True,
        separators=(",", ":"),
    ).encode("utf-8")
    checksum = hashlib.sha256(fixture_bytes).hexdigest()
    return rows, checksum


def _fixture_checksum(rows: list[dict]) -> str:
    fixture_bytes = json.dumps(
        {"metadata": FIXTURE_METADATA, "rows": rows},
        sort_keys=True,
        separators=(",", ":"),
    ).encode("utf-8")
    return hashlib.sha256(fixture_bytes).hexdigest()


def _label_fixture_rows(rows: list[dict], *, single_region: bool = False) -> list[dict]:
    for index, row in enumerate(rows):
        if "kode_wilayah" in row:
            fixture_id = 1 if single_region else (index % 6) + 1
            row["kode_wilayah"] = f"TEST-{fixture_id:03d}"
            row["nama_wilayah"] = f"TEST FIXTURE AREA {fixture_id:03d}"
    return rows


def test_cluster_profile_labels_are_neutral_and_centroid_based():
    legacy_profile = {
        "cluster_name": "Klaster Kesejahteraan Tinggi",
        "interpretation_label": "Tingkat risiko rendah",
        "standardized_centroid": {
            "feature_a": -0.25,
            "feature_b": 1.4,
        },
    }

    cluster_name, interpretation_label, profile = neutralize_cluster_profile(
        legacy_profile,
        1,
        "Klaster Uji",
    )

    assert cluster_name == "Klaster Uji (Klaster 2)"
    assert interpretation_label == "Centroid paling berbeda pada feature_b"
    assert profile["cluster_name"] == cluster_name
    assert profile["interpretation_label"] == interpretation_label
    assert "bukan peringkat kesejahteraan atau risiko" in profile["interpretation_note"]


def test_training_center_auth_pii_path_and_config_guards(client, monkeypatch):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    # Missing API key rejected
    assert client.post("/api/ml/training/cancel/" + str(uuid.uuid4())).status_code in (401, 403)
    assert client.get("/api/ml/training/status/" + str(uuid.uuid4())).status_code in (401, 403)

    rows, checksum = _load_population_fixture_rows()

    # Arbitrary path field forbidden by strict Pydantic model
    res_path = client.post(
        "/api/ml/kependudukan/train",
        json={
            "job_uuid": str(uuid.uuid4()),
            "tahun": 2024,
            "rows": rows,
            "file_path": "/etc/passwd",
        },
        headers=HEADERS,
    )
    assert res_path.status_code == 422

    # PII pattern rejected by security dependency
    pii_rows = [dict(r, nik="1101010101010001") for r in rows[:6]]
    res_pii = client.post(
        "/api/ml/kependudukan/train",
        json={"job_uuid": str(uuid.uuid4()), "tahun": 2024, "rows": pii_rows},
        headers=HEADERS,
    )
    assert res_pii.status_code == 422
    assert res_pii.json()["detail"]["code"] == "PII_NOT_ALLOWED"

    # Disabling StandardScaler forbidden
    res_scaler = client.post(
        "/api/ml/kependudukan/train",
        json={
            "job_uuid": str(uuid.uuid4()),
            "tahun": 2024,
            "rows": rows,
            "use_standard_scaler": False,
        },
        headers=HEADERS,
    )
    assert res_scaler.status_code == 422

    # Out-of-bounds K-Means clusters rejected
    res_bad_k = client.post(
        "/api/ml/kependudukan/train",
        json={
            "job_uuid": str(uuid.uuid4()),
            "tahun": 2024,
            "rows": rows[:4],
            "n_clusters": 5,
        },
        headers=HEADERS,
    )
    assert res_bad_k.status_code == 422

    # Duplicate kode_wilayah rejected cleanly
    dup_rows = rows[:4] + [rows[0]]
    res_dup = client.post(
        "/api/ml/kependudukan/train",
        json={
            "job_uuid": str(uuid.uuid4()),
            "tahun": 2024,
            "rows": dup_rows,
            "dataset_checksum": checksum,
        },
        headers=HEADERS,
    )
    assert res_dup.status_code == 422


def test_corrupt_training_state_is_not_overwritten_or_treated_as_not_cancelled(
    client,
    monkeypatch,
    tmp_path,
):
    from fastapi import HTTPException
    from routers import training_control

    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", tmp_path)
    job_uuid = str(uuid.uuid4())
    state_path = tmp_path / f"{job_uuid}.json"
    corrupt_state = "{invalid-json"
    state_path.write_text(corrupt_state, encoding="utf-8")

    with pytest.raises(HTTPException) as error:
        training_control.is_job_cancelled(job_uuid)
    assert error.value.status_code == 503

    status_response = client.get(
        f"/api/ml/training/status/{job_uuid}",
        headers=HEADERS,
    )
    cancel_response = client.post(
        f"/api/ml/training/cancel/{job_uuid}",
        headers=HEADERS,
    )

    assert status_response.status_code == 503
    assert status_response.json()["detail"]["code"] == "TRAINING_STATUS_UNAVAILABLE"
    assert cancel_response.status_code == 503
    assert cancel_response.json()["detail"]["code"] == "TRAINING_STATUS_UNAVAILABLE"
    assert state_path.read_text(encoding="utf-8") == corrupt_state


@pytest.mark.parametrize(
    ("field", "value"),
    [
        ("sector", "pendidikan"),
        ("target_code", "population_forecast"),
        ("algorithm", "RandomForestClassifier"),
        ("pipeline_version", "9.9.9"),
        ("dataset_checksum", "invalid"),
    ],
)
def test_population_training_rejects_inconsistent_unified_contract(
    client,
    monkeypatch,
    field,
    value,
):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    rows, _ = _load_population_fixture_rows()
    payload = {
        "job_uuid": str(uuid.uuid4()),
        "sector": "kependudukan",
        "target_code": "population_cluster",
        "task_type": "clustering",
        "dataset_id": 1,
        "dataset_version_id": 2,
        "dataset_checksum": "a" * 64,
        "pipeline_version": "2.1.0",
        "algorithm": "K-Means",
        "feature_schema": ["jumlah_penduduk", "kepadatan_penduduk_per_km2"],
        "training_job_id": 3,
        "request_id": "test-contract-request",
        "rows": rows,
    }
    payload[field] = value

    response = client.post(
        "/api/ml/kependudukan/train",
        json=payload,
        headers=HEADERS,
    )

    assert response.status_code == 422
    assert response.json()["detail"]["code"] == "INVALID_TRAINING_CONTRACT"


def test_population_fixture_kmeans_training_and_cooperative_cancellation(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    rows, checksum = _load_population_fixture_rows()
    assert len(rows) == 23

    artifact_dir = tmp_path / "population"
    artifact_dir.mkdir()
    runtime_dir = tmp_path / "runtime"
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    from routers import training_control

    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", runtime_dir)
    job_uuid = str(uuid.uuid4())
    candidate_joblib = artifact_dir / "candidates" / f"{job_uuid}.joblib"
    candidate_json = artifact_dir / "candidates" / f"{job_uuid}.json"
    runtime_json = runtime_dir / f"{job_uuid}.json"

    try:
        res = client.post(
            "/api/ml/kependudukan/train",
            json={
                "job_uuid": job_uuid,
                "tahun": 2024,
                "dataset_checksum": checksum,
                "n_clusters": 4,
                "init": "k-means++",
                "n_init": 25,
                "max_iter": 300,
                "random_state": 42,
                "use_standard_scaler": True,
                "evaluate_k_candidates": True,
                "rows": rows,
            },
            headers=HEADERS,
        )
        assert res.status_code == 200
        data = res.json()["data"]

        assert data["candidate_id"] == job_uuid
        assert data["parameters"]["n_clusters"] == 4
        assert data["parameters"]["n_init"] == 25
        assert data["parameters"]["use_standard_scaler"] is True
        assert data["dependency_versions"]["python"]
        assert data["training_duration_ms"] >= 0

        # Artifact exists on controlled path and SHA-256 matches reported checksum
        assert candidate_joblib.is_file()
        assert candidate_json.is_file()
        assert hashlib.sha256(candidate_joblib.read_bytes()).hexdigest() == data["checksum"]

        metrics = data["metrics"]
        assert metrics["regency_coverage"]["complete_23_regencies"] is None
        assert metrics["regency_coverage"]["expected_aceh_regions"] is None
        assert len(metrics["assignments"]) == 23
        assert len(metrics["centroids_original"]) == 4
        assert len(metrics["centroids_standardized"]) == 4
        assert len(metrics["candidate_k_evaluations"]) == 5  # K=2..6
        assert "silhouette_score" in metrics
        assert "davies_bouldin_index" in metrics

        status_res = client.get(f"/api/ml/training/status/{job_uuid}", headers=HEADERS)
        assert status_res.status_code == 200
        assert status_res.json()["data"]["stage"] == "COMPLETED"
    finally:
        candidate_joblib.unlink(missing_ok=True)
        candidate_json.unlink(missing_ok=True)
        runtime_json.unlink(missing_ok=True)

    # Cooperative cancellation prevents candidate artifact creation
    cancel_uuid = str(uuid.uuid4())
    cancel_joblib = artifact_dir / "candidates" / f"{cancel_uuid}.joblib"
    cancel_runtime = runtime_dir / f"{cancel_uuid}.json"
    try:
        cancel_res = client.post(f"/api/ml/training/cancel/{cancel_uuid}", headers=HEADERS)
        assert cancel_res.status_code == 200
        assert cancel_res.json()["data"]["cancel_requested"] is True

        aborted = client.post(
            "/api/ml/kependudukan/train",
            json={"job_uuid": cancel_uuid, "tahun": 2024, "rows": rows},
            headers=HEADERS,
        )
        assert aborted.status_code == 422
        assert aborted.json()["detail"]["code"] == "TRAINING_CANCELLED"
        assert not cancel_joblib.exists()
    finally:
        cancel_joblib.unlink(missing_ok=True)
        cancel_runtime.unlink(missing_ok=True)


def test_candidate_integrity_tampering_and_reproducibility_guards(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    rows, checksum = _load_population_fixture_rows()
    artifact_dir = tmp_path / "population"
    artifact_dir.mkdir()
    runtime_dir = tmp_path / "runtime"
    from routers import training_control

    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", runtime_dir)

    uuid_a = str(uuid.uuid4())
    uuid_b = str(uuid.uuid4())
    files_to_clean = [
        artifact_dir / "candidates" / f"{uuid_a}.joblib",
        artifact_dir / "candidates" / f"{uuid_a}.json",
        runtime_dir / f"{uuid_a}.json",
        artifact_dir / "candidates" / f"{uuid_b}.joblib",
        artifact_dir / "candidates" / f"{uuid_b}.json",
        runtime_dir / f"{uuid_b}.json",
    ]
    try:
        payload_common = {
            "tahun": 2024,
            "rows": rows,
            "dataset_checksum": checksum,
            "n_clusters": 3,
            "init": "k-means++",
            "n_init": 50,
            "max_iter": 300,
            "random_state": 42,
            "use_standard_scaler": True,
            "evaluate_k_candidates": False,
        }
        r_a = client.post("/api/ml/kependudukan/train", json={"job_uuid": uuid_a, **payload_common}, headers=HEADERS)
        r_b = client.post("/api/ml/kependudukan/train", json={"job_uuid": uuid_b, **payload_common}, headers=HEADERS)
        assert r_a.status_code == 200
        assert r_b.status_code == 200

        m_a = r_a.json()["data"]["metrics"]
        m_b = r_b.json()["data"]["metrics"]
        assert m_a["silhouette_score"] == m_b["silhouette_score"]
        assert m_a["davies_bouldin_index"] == m_b["davies_bouldin_index"]
        assert m_a["inertia"] == m_b["inertia"]
        assert m_a["cluster_sizes"] == m_b["cluster_sizes"]
        assert m_a["mean_ari"] == 1.0

        # Valid candidate-by-version inference works
        infer_ok = client.post(
            "/api/ml/kependudukan/cluster-by-version",
            json={
                "candidate_id": uuid_a,
                "jumlah_penduduk": 265019,
                "kepadatan_penduduk_per_km2": 4319,
                "laju_pertumbuhan_penduduk_persen": 1.16,
            },
            headers=HEADERS,
        )
        assert infer_ok.status_code == 200
        assert isinstance(infer_ok.json()["data"]["cluster_id"], int)

        # Incomplete schema rejected (422)
        infer_bad = client.post(
            "/api/ml/kependudukan/cluster-by-version",
            json={"candidate_id": uuid_a, "jumlah_penduduk": 265019},
            headers=HEADERS,
        )
        assert infer_bad.status_code == 422

        # Tampered artifact bytes must fail SHA-256 verification BEFORE unpickling
        joblib_a = files_to_clean[0]
        joblib_a.write_bytes(b"corrupted-or-tampered-pickle-payload")
        infer_tampered = client.post(
            "/api/ml/kependudukan/cluster-by-version",
            json={
                "candidate_id": uuid_a,
                "jumlah_penduduk": 265019,
                "kepadatan_penduduk_per_km2": 4319,
                "laju_pertumbuhan_penduduk_persen": 1.16,
            },
            headers=HEADERS,
        )
        assert infer_tampered.status_code == 503
        assert "Checksum" in infer_tampered.json()["detail"]
    finally:
        for path in files_to_clean:
            path.unlink(missing_ok=True)


def test_pipeline_registry_endpoint_exposes_all_six_canonical_targets(client, monkeypatch):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    unauth = client.get("/api/ml/pipelines")
    assert unauth.status_code in (401, 403)

    res = client.get("/api/ml/pipelines", headers=HEADERS)
    assert res.status_code == 200
    payload = res.json()["data"]
    expected_targets = {
        "population_cluster": "K-Means",
        "population_forecast": "SARIMAX",
        "education_indicator_rf": "RandomForestRegressor",
        "agriculture_region_cluster": "K-Means",
        "health_region_cluster": "K-Means",
        "disaster_risk_classification": "RandomForestClassifier",
    }
    assert set(expected_targets.keys()).issubset(set(payload.keys()))
    for code, algo in expected_targets.items():
        spec = payload[code]
        assert spec["default_algorithm"] == algo
        assert algo in spec["algorithms"]
        assert spec["pipeline_version"] == "2.1.0"
        assert "feature_schema" in spec
        assert "target_schema" in spec
        assert spec["train_path"].startswith("/api/ml/")


def test_education_task_type_uses_requested_task_and_target_values(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "education_rf"
    artifact_dir.mkdir()
    monkeypatch.setattr(pendidikan, "RF_ARTIFACT_DIR", artifact_dir)

    def education_rows(target_column: str, values: list[float]) -> list[dict]:
        return [
            {
                "jumlah_sekolah_sd": 20 + index,
                "jumlah_sekolah_smp": 10 + index,
                "jumlah_sekolah_sma": 5 + index,
                "jumlah_sekolah": 35 + index,
                "jumlah_guru": 110 + index * 3,
                "persen_ruang_baik": 60 + index * 2,
                "tahun": 2020 + index % 4,
                "jenjang": "SD" if index % 2 == 0 else "SMP",
                target_column: values[index],
            }
            for index in range(len(values))
        ]

    cases = [
        ("rasio_murid_guru", "classification", [1, 2] * 5, "classification", "RandomForestClassifier"),
        ("kategori_distribusi_sekolah", "regression", [1.2 + index * 0.1 for index in range(10)], "regression", "RandomForestRegressor"),
    ]
    for target_column, task_mode, target_values, expected_task, expected_algorithm in cases:
        response = client.post(
            "/api/ml/pendidikan/train-rf",
            json={
                "job_uuid": str(uuid.uuid4()),
                "target_column": target_column,
                "task_mode": task_mode,
                "features": ["jumlah_sekolah", "jumlah_guru", "persen_ruang_baik", "tahun", "jenjang"],
                "n_estimators": 10,
                "rows": education_rows(target_column, target_values),
            },
            headers=HEADERS,
        )

        assert response.status_code == 200, response.text
        metadata = response.json()["data"]["artifact_metadata"]
        assert metadata["task_type"] == expected_task
        assert metadata["algorithm"] == expected_algorithm


def test_unified_training_contract_and_sarimax_full_pipeline(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    assert kependudukan._import_sarimax() is not None, "Run this integration test in the ML runtime with statsmodels installed."
    assert FIXTURE_METADATA["label"] == "TEST_FIXTURE_NOT_OFFICIAL_DATA"
    rows_pop, checksum_pop = _load_population_fixture_rows()

    population_dir = tmp_path / "population_cluster"
    population_dir.mkdir()
    runtime_dir = tmp_path / "runtime_jobs"
    from routers import training_control

    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", population_dir)
    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", runtime_dir)

    forecast_dir = tmp_path / "kependudukan_forecast"
    forecast_dir.mkdir()
    monkeypatch.setattr(kependudukan, "FORECAST_ARTIFACT_DIR", forecast_dir)
    monkeypatch.setattr(kependudukan, "FORECAST_MODEL_PATH", forecast_dir / "sarimax_kependudukan.joblib")
    monkeypatch.setattr(kependudukan, "FORECAST_METADATA_PATH", forecast_dir / "metadata_sarimax.json")

    edu_dir = tmp_path / "pendidikan_rf"
    edu_dir.mkdir()
    monkeypatch.setattr(pendidikan, "RF_ARTIFACT_DIR", edu_dir)
    monkeypatch.setattr(pendidikan, "RF_MODEL_PATH", edu_dir / "active_rf.joblib")
    monkeypatch.setattr(pendidikan, "RF_METADATA_PATH", edu_dir / "active_rf.json")

    agri_dir = tmp_path / "pertanian_cluster"
    agri_dir.mkdir()
    monkeypatch.setattr(pertanian, "CLUSTER_ARTIFACT_DIR", agri_dir)
    monkeypatch.setattr(pertanian, "CLUSTER_MODEL_PATH", agri_dir / "active.joblib")
    monkeypatch.setattr(pertanian, "CLUSTER_METADATA_PATH", agri_dir / "active.json")

    health_dir = tmp_path / "kesehatan_cluster"
    health_dir.mkdir()
    monkeypatch.setattr(kesehatan, "CLUSTER_ARTIFACT_DIR", health_dir)
    monkeypatch.setattr(kesehatan, "CLUSTER_MODEL_PATH", health_dir / "active.joblib")
    monkeypatch.setattr(kesehatan, "CLUSTER_METADATA_PATH", health_dir / "active.json")

    dis_dir = tmp_path / "kebencanaan_rf"
    dis_dir.mkdir()
    monkeypatch.setattr(kebencanaan, "RF_ARTIFACT_DIR", dis_dir)
    monkeypatch.setattr(kebencanaan, "RF_MODEL_PATH", dis_dir / "active_rf.joblib")
    monkeypatch.setattr(kebencanaan, "RF_METADATA_PATH", dis_dir / "active_rf.json")

    pop_uuid = str(uuid.uuid4())
    forecast_uuid = str(uuid.uuid4())
    edu_uuid = str(uuid.uuid4())
    agri_uuid = str(uuid.uuid4())
    health_uuid = str(uuid.uuid4())
    dis_uuid = str(uuid.uuid4())

    cleanup_paths = [
        population_dir / "candidates" / f"{pop_uuid}.joblib",
        population_dir / "candidates" / f"{pop_uuid}.json",
        *[runtime_dir / f"{u}.json" for u in (pop_uuid, forecast_uuid, edu_uuid, agri_uuid, health_uuid, dis_uuid)],
    ]

    def _envelope(uid: str, target_code: str, ds_id: int, checksum: str, hyper: dict):
        sectors = {
            "population_cluster": "kependudukan",
            "population_forecast": "kependudukan",
            "education_indicator_rf": "pendidikan",
            "agriculture_region_cluster": "pertanian",
            "health_region_cluster": "kesehatan",
            "disaster_risk_classification": "kebencanaan",
        }
        task_types = {
            "population_cluster": "clustering",
            "population_forecast": "forecasting",
            "education_indicator_rf": "classification_or_regression",
            "agriculture_region_cluster": "clustering",
            "health_region_cluster": "clustering",
            "disaster_risk_classification": "classification",
        }
        algorithms = {
            "population_cluster": "K-Means",
            "population_forecast": "SARIMAX",
            "education_indicator_rf": "RandomForestRegressor",
            "agriculture_region_cluster": "K-Means",
            "health_region_cluster": "K-Means",
            "disaster_risk_classification": "RandomForestClassifier",
        }
        return {
            "job_uuid": uid,
            "training_job_id": uid,
            "sector": sectors[target_code],
            "target_code": target_code,
            "task_type": task_types[target_code],
            "pipeline_version": "2.1.0",
            "algorithm": algorithms[target_code],
            "dataset_id": ds_id,
            "dataset_version_id": ds_id * 10,
            "dataset_checksum": checksum,
            "hyperparameters": hyper,
            "feature_schema": {"required": []},
            "target_schema": {"target": target_code},
            "random_seed": 42,
            "requested_by": 1,
            "request_id": f"req-{uid[:8]}",
        }

    # All rows below are synthetic TEST_FIXTURE_NOT_OFFICIAL_DATA inputs, used only
    # to exercise target pipelines and never presented as official sector statistics.
    sarimax_rows = [
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "tahun": 2016 + i, "jumlah_penduduk": 240000 + i * 3200 + (i % 2) * 300}
        for i in range(9)
    ]
    edu_rows = [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "tahun": 2023, "jenjang": "SD", "jumlah_sekolah": 110, "persen_ruang_baik": 72.5, "rasio_murid_guru": 12.7},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "tahun": 2023, "jenjang": "SD", "jumlah_sekolah": 125, "persen_ruang_baik": 68.0, "rasio_murid_guru": 15.5},
        {"kode_wilayah": "1103", "nama_wilayah": "Aceh Selatan", "tahun": 2023, "jenjang": "SMP", "jumlah_sekolah": 48, "persen_ruang_baik": 74.0, "rasio_murid_guru": 14.1},
        {"kode_wilayah": "1106", "nama_wilayah": "Aceh Besar", "tahun": 2023, "jenjang": "SMP", "jumlah_sekolah": 65, "persen_ruang_baik": 79.0, "rasio_murid_guru": 14.5},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "tahun": 2023, "jenjang": "SMA", "jumlah_sekolah": 30, "persen_ruang_baik": 86.0, "rasio_murid_guru": 12.5},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "tahun": 2023, "jenjang": "SD", "jumlah_sekolah": 320, "persen_ruang_baik": 70.0, "rasio_murid_guru": 18.1},
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "tahun": 2024, "jenjang": "SD", "jumlah_sekolah": 112, "persen_ruang_baik": 74.0, "rasio_murid_guru": 12.5},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "tahun": 2024, "jenjang": "SMA", "jumlah_sekolah": 31, "persen_ruang_baik": 87.2, "rasio_murid_guru": 12.5},
    ]
    agri_rows = [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "luas_panen_ha": 4200, "produksi_ton": 18900, "produktivitas": 4.5},
        {"kode_wilayah": "1103", "nama_wilayah": "Aceh Selatan", "luas_panen_ha": 8100, "produksi_ton": 38880, "produktivitas": 4.8},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "luas_panen_ha": 19500, "produksi_ton": 107250, "produktivitas": 5.5},
        {"kode_wilayah": "1111", "nama_wilayah": "Bireuen", "luas_panen_ha": 14200, "produksi_ton": 73840, "produktivitas": 5.2},
        {"kode_wilayah": "1107", "nama_wilayah": "Pidie", "luas_panen_ha": 16400, "produksi_ton": 88560, "produktivitas": 5.4},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "luas_panen_ha": 3500, "produksi_ton": 14700, "produktivitas": 4.2},
    ]
    health_rows = [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "jumlah_faskes": 12, "jumlah_tenaga_medis": 240, "indeks_sanitasi": 71.0},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "jumlah_faskes": 14, "jumlah_tenaga_medis": 280, "indeks_sanitasi": 74.0},
        {"kode_wilayah": "1106", "nama_wilayah": "Aceh Besar", "jumlah_faskes": 35, "jumlah_tenaga_medis": 760, "indeks_sanitasi": 83.0},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "jumlah_faskes": 42, "jumlah_tenaga_medis": 950, "indeks_sanitasi": 78.0},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "jumlah_faskes": 48, "jumlah_tenaga_medis": 1450, "indeks_sanitasi": 92.0},
        {"kode_wilayah": "1174", "nama_wilayah": "Lhokseumawe", "jumlah_faskes": 24, "jumlah_tenaga_medis": 620, "indeks_sanitasi": 88.0},
    ]
    disaster_rows = [
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "latitude": 5.55, "longitude": 95.32, "elevasi_m": 8, "curah_hujan_mm": 240, "frekuensi_historis": 9, "jenis_bencana": "Banjir", "tanggal_kejadian": "2024-01-10", "kategori_risiko": "Tinggi"},
        {"kode_wilayah": "1106", "nama_wilayah": "Aceh Besar", "latitude": 5.45, "longitude": 95.40, "elevasi_m": 35, "curah_hujan_mm": 210, "frekuensi_historis": 7, "jenis_bencana": "Banjir", "tanggal_kejadian": "2024-01-12", "kategori_risiko": "Tinggi"},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "latitude": 5.12, "longitude": 97.14, "elevasi_m": 12, "curah_hujan_mm": 265, "frekuensi_historis": 11, "jenis_bencana": "Banjir", "tanggal_kejadian": "2024-11-04", "kategori_risiko": "Tinggi"},
        {"kode_wilayah": "1103", "nama_wilayah": "Aceh Selatan", "latitude": 3.25, "longitude": 97.18, "elevasi_m": 180, "curah_hujan_mm": 190, "frekuensi_historis": 6, "jenis_bencana": "Longsor", "tanggal_kejadian": "2024-10-15", "kategori_risiko": "Tinggi"},
        {"kode_wilayah": "1104", "nama_wilayah": "Aceh Tenggara", "latitude": 3.49, "longitude": 97.81, "elevasi_m": 320, "curah_hujan_mm": 150, "frekuensi_historis": 4, "jenis_bencana": "Longsor", "tanggal_kejadian": "2024-04-20", "kategori_risiko": "Sedang"},
        {"kode_wilayah": "1111", "nama_wilayah": "Bireuen", "latitude": 5.20, "longitude": 96.70, "elevasi_m": 25, "curah_hujan_mm": 140, "frekuensi_historis": 3, "jenis_bencana": "Banjir", "tanggal_kejadian": "2024-05-03", "kategori_risiko": "Sedang"},
        {"kode_wilayah": "1116", "nama_wilayah": "Aceh Tamiang", "latitude": 4.28, "longitude": 98.05, "elevasi_m": 22, "curah_hujan_mm": 160, "frekuensi_historis": 4, "jenis_bencana": "Banjir", "tanggal_kejadian": "2024-06-14", "kategori_risiko": "Sedang"},
        {"kode_wilayah": "1107", "nama_wilayah": "Pidie", "latitude": 5.38, "longitude": 95.95, "elevasi_m": 45, "curah_hujan_mm": 125, "frekuensi_historis": 3, "jenis_bencana": "Banjir", "tanggal_kejadian": "2024-03-01", "kategori_risiko": "Sedang"},
        {"kode_wilayah": "1172", "nama_wilayah": "Sabang", "latitude": 5.89, "longitude": 95.32, "elevasi_m": 95, "curah_hujan_mm": 75, "frekuensi_historis": 1, "jenis_bencana": "Gempa", "tanggal_kejadian": "2024-07-18", "kategori_risiko": "Rendah"},
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "latitude": 2.61, "longitude": 96.08, "elevasi_m": 80, "curah_hujan_mm": 85, "frekuensi_historis": 1, "jenis_bencana": "Gempa", "tanggal_kejadian": "2024-08-22", "kategori_risiko": "Rendah"},
        {"kode_wilayah": "1173", "nama_wilayah": "Langsa", "latitude": 4.46, "longitude": 97.96, "elevasi_m": 15, "curah_hujan_mm": 90, "frekuensi_historis": 1, "jenis_bencana": "Banjir", "tanggal_kejadian": "2024-09-02", "kategori_risiko": "Rendah"},
        {"kode_wilayah": "1117", "nama_wilayah": "Bener Meriah", "latitude": 4.75, "longitude": 96.86, "elevasi_m": 1200, "curah_hujan_mm": 80, "frekuensi_historis": 2, "jenis_bencana": "Gempa", "tanggal_kejadian": "2024-02-19", "kategori_risiko": "Rendah"},
    ]
    sarimax_rows = _label_fixture_rows(sarimax_rows, single_region=True)
    edu_rows = _label_fixture_rows(edu_rows)
    agri_rows = _label_fixture_rows(agri_rows)
    health_rows = _label_fixture_rows(health_rows)
    disaster_rows = _label_fixture_rows(disaster_rows)
    fixture_checksums = {
        "population_forecast": _fixture_checksum(sarimax_rows),
        "education_indicator_rf": _fixture_checksum(edu_rows),
        "agriculture_region_cluster": _fixture_checksum(agri_rows),
        "health_region_cluster": _fixture_checksum(health_rows),
        "disaster_risk_classification": _fixture_checksum(disaster_rows),
    }

    try:
        calls = [
            (
                "/api/ml/kependudukan/train",
                "population_cluster",
                {
                    **_envelope(pop_uuid, "population_cluster", 1, checksum_pop, {"n_clusters": 3}),
                    "tahun": 2024,
                    "rows": rows_pop,
                    "n_clusters": 3,
                    "evaluate_k_candidates": False,
                },
            ),
            (
                "/api/ml/kependudukan/train-forecast",
                "population_forecast",
                {
                    **_envelope(forecast_uuid, "population_forecast", 2, fixture_checksums["population_forecast"], {"trend": "ct", "frequency": "YS", "validation_method": "walk_forward"}),
                    "rows": sarimax_rows,
                    "order": [1, 1, 0],
                    "seasonal_order": [0, 0, 0, 0],
                    "forecast_horizon": 2,
                    "trend": "ct",
                    "frequency": "YS",
                    "validation_method": "walk_forward",
                },
            ),
            (
                "/api/ml/pendidikan/train-rf",
                "education_indicator_rf",
                {
                    **_envelope(edu_uuid, "education_indicator_rf", 3, fixture_checksums["education_indicator_rf"], {"n_estimators": 30}),
                    "target_column": "rasio_murid_guru",
                    "features": ["jumlah_sekolah", "persen_ruang_baik", "tahun", "jenjang"],
                    "n_estimators": 30,
                    "rows": edu_rows,
                },
            ),
            (
                "/api/ml/pertanian/train-clusters",
                "agriculture_region_cluster",
                {
                    **_envelope(agri_uuid, "agriculture_region_cluster", 4, fixture_checksums["agriculture_region_cluster"], {"n_clusters": 3, "init": "random", "n_init": 15, "max_iter": 150, "random_state": 77}),
                    "rows": agri_rows,
                    "n_clusters": 3,
                    "init": "random",
                    "n_init": 15,
                    "max_iter": 150,
                    "random_state": 77,
                    "evaluate_k_candidates": False,
                },
            ),
            (
                "/api/ml/kesehatan/train-clusters",
                "health_region_cluster",
                {
                    **_envelope(health_uuid, "health_region_cluster", 5, fixture_checksums["health_region_cluster"], {"n_clusters": 3, "init": "random", "n_init": 15, "max_iter": 150, "random_state": 77}),
                    "rows": health_rows,
                    "n_clusters": 3,
                    "init": "random",
                    "n_init": 15,
                    "max_iter": 150,
                    "random_state": 77,
                    "evaluate_k_candidates": False,
                },
            ),
            (
                "/api/ml/kebencanaan/train-risk",
                "disaster_risk_classification",
                {
                    **_envelope(dis_uuid, "disaster_risk_classification", 6, fixture_checksums["disaster_risk_classification"], {"n_estimators": 40}),
                    "n_estimators": 40,
                    "rows": disaster_rows,
                },
            ),
        ]

        for endpoint, target_code, req_body in calls:
            resp = client.post(endpoint, json=req_body, headers=HEADERS)
            assert resp.status_code == 200, f"{endpoint} failed: {resp.text}"
            body = resp.json()["data"]
            assert body["target_code"] == target_code
            assert body["pipeline_version"] == "2.1.0"
            assert body["status"] == "COMPLETED"
            assert body["training_job_id"] == req_body["training_job_id"]
            assert isinstance(body["artifact_checksum"], str) and len(body["artifact_checksum"]) == 64
            assert isinstance(body["artifact_metadata"], dict)
            assert isinstance(body["diagnostics"], dict)
            assert isinstance(body["warnings"], list)
            assert body["execution_duration"] >= 0
            assert body["dataset_provenance"]["dataset_id"] == req_body["dataset_id"]
            assert body["dataset_provenance"]["dataset_version_id"] == req_body["dataset_version_id"]
            assert body["dataset_provenance"]["dataset_checksum"] == req_body["dataset_checksum"]
            assert "scikit_learn" in body["library_versions"]

            if target_code == "population_forecast":
                assert body["diagnostics"]["validation_method"] == "walk_forward"
                assert body["diagnostics"]["sarimax_trend"] == "ct"
                assert body["diagnostics"]["sarimax_frequency"] == "YS"
                assert len(body["diagnostics"]["residual_diagnostics"]) == 1
                assert "stationarity_test" in body["diagnostics"]["residual_diagnostics"][0]
                assert "autocorrelation_diagnostics" in body["diagnostics"]["residual_diagnostics"][0]
            if target_code in ("agriculture_region_cluster", "health_region_cluster"):
                assert body["artifact_metadata"]["hyperparameters"]["random_state"] == 77
                assert body["artifact_metadata"]["hyperparameters"]["n_init"] == 15
                assert body["artifact_metadata"]["hyperparameters"]["init"] == "random"
            if target_code == "disaster_risk_classification":
                assert body["metrics"]["split_strategy"] == "chronological_time_split"
            if target_code in (
                "population_cluster",
                "agriculture_region_cluster",
                "health_region_cluster",
            ):
                for profile in body["metrics"]["cluster_profiles"]:
                    assert "Tinggi" not in profile["cluster_name"]
                    assert "Rendah" not in profile["cluster_name"]
                    assert profile["interpretation_label"].startswith("Centroid paling berbeda pada ")
                    assert "bukan peringkat kesejahteraan atau risiko" in profile["interpretation_note"]

            replay = client.post(endpoint, json=req_body, headers=HEADERS)
            assert replay.status_code == 200
            assert replay.json()["data"]["idempotent_replay"] is True
            assert replay.json()["data"]["checksum"] == body["checksum"]

        conflicting_payload = dict(calls[0][2], n_clusters=4)
        conflict = client.post(calls[0][0], json=conflicting_payload, headers=HEADERS)
        assert conflict.status_code == 409

        # Strict schema guard: unknown field still rejected with 422 on canonical unified schemas
        unknown_field_res = client.post(
            "/api/ml/kependudukan/train-forecast",
            json={
                "job_uuid": str(uuid.uuid4()),
                "rows": sarimax_rows,
                "unexpected_param": "blocked",
            },
            headers=HEADERS,
        )
        assert unknown_field_res.status_code == 422
    finally:
        for path in cleanup_paths:
            path.unlink(missing_ok=True)


def test_artifact_loader_security_missing_checksum_metadata_mismatch_and_path_traversal(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    rows, checksum = _load_population_fixture_rows()
    artifact_dir = tmp_path / "population"
    artifact_dir.mkdir()
    runtime_dir = tmp_path / "runtime"
    from routers import training_control

    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", runtime_dir)
    uid = str(uuid.uuid4())
    cand_dir = artifact_dir / "candidates"
    joblib_path = cand_dir / f"{uid}.joblib"
    json_path = cand_dir / f"{uid}.json"
    runtime_path = runtime_dir / f"{uid}.json"

    try:
        res = client.post(
            "/api/ml/kependudukan/train",
            json={"job_uuid": uid, "tahun": 2024, "rows": rows, "dataset_checksum": checksum, "n_clusters": 3, "evaluate_k_candidates": False},
            headers=HEADERS,
        )
        assert res.status_code == 200
        original_meta = json.loads(json_path.read_text(encoding="utf-8"))

        # 1. Missing checksum in metadata must fail BEFORE unpickling
        no_checksum_meta = {k: v for k, v in original_meta.items() if k != "checksum"}
        json_path.write_text(json.dumps(no_checksum_meta), encoding="utf-8")
        missing_cs = client.post(
            "/api/ml/kependudukan/cluster-by-version",
            json={"candidate_id": uid, "jumlah_penduduk": 265019, "kepadatan_penduduk_per_km2": 4319, "laju_pertumbuhan_penduduk_persen": 1.16},
            headers=HEADERS,
        )
        assert missing_cs.status_code == 503
        assert "Checksum" in missing_cs.json()["detail"]

        # 2. Metadata sector/target mismatch must fail 422 INCOMPATIBLE_MODEL BEFORE unpickling
        wrong_target_meta = {**original_meta, "target": "wrong_target", "sector": "wrong_sector"}
        json_path.write_text(json.dumps(wrong_target_meta), encoding="utf-8")
        mismatch = client.post(
            "/api/ml/kependudukan/cluster-by-version",
            json={"candidate_id": uid, "jumlah_penduduk": 265019, "kepadatan_penduduk_per_km2": 4319, "laju_pertumbuhan_penduduk_persen": 1.16},
            headers=HEADERS,
        )
        assert mismatch.status_code == 422
        assert mismatch.json()["detail"]["code"] == "INCOMPATIBLE_MODEL"

        # 3. Path traversal candidate_id rejected cleanly
        traversal = client.post(
            "/api/ml/kependudukan/cluster-by-version",
            json={"candidate_id": "../../etc/passwd", "jumlah_penduduk": 265019, "kepadatan_penduduk_per_km2": 4319, "laju_pertumbuhan_penduduk_persen": 1.16},
            headers=HEADERS,
        )
        assert traversal.status_code == 422
    finally:
        joblib_path.unlink(missing_ok=True)
        json_path.unlink(missing_ok=True)
        runtime_path.unlink(missing_ok=True)


def test_negative_pipeline_guards_sarimax_gap_short_series_and_rf_schema(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    assert kependudukan._import_sarimax() is not None, "Run this integration test in the ML runtime with statsmodels installed."
    forecast_dir = tmp_path / "kependudukan_forecast"
    forecast_dir.mkdir()
    monkeypatch.setattr(kependudukan, "FORECAST_ARTIFACT_DIR", forecast_dir)
    monkeypatch.setattr(kependudukan, "FORECAST_MODEL_PATH", forecast_dir / "sarimax_kependudukan.joblib")
    monkeypatch.setattr(kependudukan, "FORECAST_METADATA_PATH", forecast_dir / "metadata_sarimax.json")

    edu_dir = tmp_path / "pendidikan_rf"
    edu_dir.mkdir()
    monkeypatch.setattr(pendidikan, "RF_ARTIFACT_DIR", edu_dir)

    dis_dir = tmp_path / "kebencanaan_rf"
    dis_dir.mkdir()
    monkeypatch.setattr(kebencanaan, "RF_ARTIFACT_DIR", dis_dir)
    runtime_dir = tmp_path / "runtime"
    from routers import training_control

    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", runtime_dir)

    uid_short = str(uuid.uuid4())
    uid_gap = str(uuid.uuid4())
    uid_rf = str(uuid.uuid4())
    uid_dis = str(uuid.uuid4())
    runtime_files = [runtime_dir / f"{u}.json" for u in (uid_short, uid_gap, uid_rf, uid_dis)]

    try:
        # 1. SARIMAX < 6 observations rejected
        short_rows = [
            {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "tahun": 2020 + i, "jumlah_penduduk": 250000 + i * 2000}
            for i in range(4)
        ]
        res_short = client.post(
            "/api/ml/kependudukan/train-forecast",
            json={"job_uuid": uid_short, "rows": short_rows},
            headers=HEADERS,
        )
        assert res_short.status_code == 422
        assert "minimal 6 observasi" in res_short.text

        # 2. SARIMAX missing year gap rejected
        gap_rows = [
            {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "tahun": y, "jumlah_penduduk": 250000 + idx * 2500}
            for idx, y in enumerate([2018, 2019, 2021, 2022, 2023, 2024])
        ]
        res_gap = client.post(
            "/api/ml/kependudukan/train-forecast",
            json={"job_uuid": uid_gap, "rows": gap_rows},
            headers=HEADERS,
        )
        assert res_gap.status_code == 422
        assert "missing_year" in res_gap.text

        # 3. SARIMAX invalid trend/frequency rejected by schema
        bad_trend = client.post(
            "/api/ml/kependudukan/train-forecast",
            json={"job_uuid": str(uuid.uuid4()), "rows": gap_rows, "trend": "invalid"},
            headers=HEADERS,
        )
        assert bad_trend.status_code == 422

        # 4. Education RF missing target column rejected
        res_rf = client.post(
            "/api/ml/pendidikan/train-rf",
            json={
                "job_uuid": uid_rf,
                "target_column": "kolom_tidak_ada",
                "rows": [{"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "tahun": 2024, "jumlah_sekolah": 100} for _ in range(8)],
            },
            headers=HEADERS,
        )
        assert res_rf.status_code == 422

        # 5. Disaster RF missing risk target label rejected
        res_dis = client.post(
            "/api/ml/kebencanaan/train-risk",
            json={
                "job_uuid": uid_dis,
                "target_column": "kategori_risiko",
                "rows": [{"kode_wilayah": "1171", "latitude": 5.55, "longitude": 95.32, "curah_hujan_mm": 200} for _ in range(10)],
            },
            headers=HEADERS,
        )
        assert res_dis.status_code == 422
    finally:
        for p in runtime_files:
            p.unlink(missing_ok=True)


def test_artifact_governance_blocks_rejected_mismatched_and_preserves_rollback_artifacts(tmp_path):
    import hashlib
    import joblib
    from fastapi import HTTPException
    from sklearn.cluster import KMeans
    from routers._artifact_utils import (
        activate_candidate_bundle,
        rollback_active_bundle,
        verify_and_load_joblib_bundle,
    )

    artifact_dir = tmp_path / "pop_artifacts"
    candidates_dir = artifact_dir / "candidates"
    candidates_dir.mkdir(parents=True, exist_ok=True)
    active_model_path = artifact_dir / "active_model.joblib"
    active_meta_path = artifact_dir / "active_meta.json"

    def write_candidate(version: str, sector: str, target: str, rejected: bool = False) -> tuple[Path, Path, str]:
        model_obj = KMeans(n_clusters=2, n_init=10, random_state=42).fit([[1.0, 2.0], [5.0, 6.0], [1.2, 1.8], [5.2, 6.2]])
        m_path = candidates_dir / f"{version}.joblib"
        j_path = candidates_dir / f"{version}.json"
        joblib.dump({"pipeline": model_obj}, m_path)
        sha = hashlib.sha256(m_path.read_bytes()).hexdigest()
        meta = {
            "model_version": version,
            "sector": sector,
            "target": target,
            "algorithm": "K-Means",
            "pipeline_version": "2.1.0",
            "checksum": sha,
            "rejected": rejected,
        }
        j_path.write_text(json.dumps(meta, indent=2), encoding="utf-8")
        return m_path, j_path, sha

    _, _, sha_v1 = write_candidate("v1-cand", "kependudukan", "population_cluster", rejected=False)
    _, _, sha_v2 = write_candidate("v2-cand", "kependudukan", "population_cluster", rejected=False)
    m_rej, j_rej, sha_rej = write_candidate("v-rej", "kependudukan", "population_cluster", rejected=True)
    _, _, sha_wrong = write_candidate("v-wrong", "kebencanaan", "disaster_risk_classification", rejected=False)

    # 1. Rejected artifact must be blocked BEFORE joblib deserialization
    with pytest.raises(HTTPException) as exc_rej:
        verify_and_load_joblib_bundle(
            m_rej,
            j_rej,
            expected_checksum=sha_rej,
            expected_sector="kependudukan",
            expected_target="population_cluster",
        )
    assert exc_rej.value.status_code == 422

    with pytest.raises(HTTPException) as exc_act_rej:
        activate_candidate_bundle(
            artifact_dir,
            active_model_path,
            active_meta_path,
            tmp_path,
            "v-rej",
            expected_checksum=sha_rej,
            expected_sector="kependudukan",
            expected_target="population_cluster",
        )
    assert exc_act_rej.value.status_code == 422

    # 2. Cross-target/cross-sector candidate cannot be activated onto wrong target
    with pytest.raises(HTTPException) as exc_wrong:
        activate_candidate_bundle(
            artifact_dir,
            active_model_path,
            active_meta_path,
            tmp_path,
            "v-wrong",
            expected_checksum=sha_wrong,
            expected_sector="kependudukan",
            expected_target="population_cluster",
        )
    assert exc_wrong.value.status_code == 422

    # 3. Activate v1 -> activate v2 -> explicit rollback to v1 preserves replaced v2 candidate & backup
    res_v1 = activate_candidate_bundle(
        artifact_dir,
        active_model_path,
        active_meta_path,
        tmp_path,
        "v1-cand",
        expected_checksum=sha_v1,
        expected_sector="kependudukan",
        expected_target="population_cluster",
    )
    assert res_v1["active_version"] == "v1-cand"

    res_v2 = activate_candidate_bundle(
        artifact_dir,
        active_model_path,
        active_meta_path,
        tmp_path,
        "v2-cand",
        expected_checksum=sha_v2,
        expected_sector="kependudukan",
        expected_target="population_cluster",
    )
    assert res_v2["active_version"] == "v2-cand"

    backups_before = list((artifact_dir / "backups").iterdir())
    assert len(backups_before) >= 1

    res_rb = rollback_active_bundle(
        artifact_dir,
        active_model_path,
        active_meta_path,
        tmp_path,
        target_version="v1-cand",
        expected_checksum=sha_v1,
        expected_sector="kependudukan",
        expected_target="population_cluster",
    )
    assert res_rb["active_version"] == "v1-cand"
    assert res_rb["checksum"] == sha_v1
    assert (candidates_dir / "v1-cand.joblib").is_file()
    assert (candidates_dir / "v2-cand.joblib").is_file()
    assert len(list((artifact_dir / "backups").iterdir())) >= len(backups_before)
