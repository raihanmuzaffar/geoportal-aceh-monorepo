import hashlib
import json
from pathlib import Path

from fastapi.testclient import TestClient
import pytest
from threadpoolctl import threadpool_limits

from main import app
from routers import _artifact_utils, kebencanaan, kependudukan, pendidikan, pertanian


TEST_API_KEY = "test-ml-api-key"


def _edu_rows():
    return [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "jumlah_murid_sd": 9563, "jumlah_murid_smp": 3995, "jumlah_murid_sma": 3808},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "jumlah_murid_sd": 17005, "jumlah_murid_smp": 7063, "jumlah_murid_sma": 3756},
        {"kode_wilayah": "1103", "nama_wilayah": "Aceh Selatan", "jumlah_murid_sd": 19998, "jumlah_murid_smp": 9038, "jumlah_murid_sma": 1683},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "jumlah_murid_sd": 25017, "jumlah_murid_smp": 11413, "jumlah_murid_sma": 11599},
    ]


def _agri_rows_with_optional_empty():
    rows = []
    years = [2021, 2022, 2023, 2024]
    for y_idx, yr in enumerate(years):
        for r_idx, (kode, wil, lp, temp) in enumerate([
            ("1101", "Simeulue", 4200, 26.8),
            ("1103", "Aceh Selatan", 8100, 27.1),
            ("1108", "Aceh Utara", 19500, 27.9),
            ("1111", "Bireuen", 14200, 27.5),
        ]):
            rows.append({
                "kode_wilayah": kode,
                "nama_wilayah": wil,
                "tahun": yr,
                "komoditas": "Padi",
                "luas_panen_ha": lp + y_idx * 100,
                "suhu_c": temp,
                # curah_hujan_mm has partial empty values on rows 0 & 5
                "curah_hujan_mm": None if (y_idx == 0 and r_idx == 0) else 2000 + y_idx * 50,
                "produktivitas": round(4.5 + 0.1 * y_idx + 0.2 * r_idx, 2),
            })
    return rows


def test_c2_optional_empty_columns_excluded_when_auto_and_rejected_when_explicit(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "pertanian"
    artifact_dir.mkdir()
    monkeypatch.setattr(pertanian, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(pertanian, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(pertanian, "METADATA_PATH", artifact_dir / "active.json")
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    rows = _agri_rows_with_optional_empty()

    # Auto feature selection skips incomplete optional 'curah_hujan_mm' cleanly and records provenance
    auto_res = client.post(
        "/api/ml/pertanian/train-productivity",
        json={"job_uuid": "aaaaaaaa-1111-4111-8111-111111111111", "n_estimators": 15, "rows": rows},
        headers=headers,
    )
    assert auto_res.status_code == 200
    data = auto_res.json()["data"]
    assert "curah_hujan_mm" not in data["parameters"]["features"]
    excluded = data["metrics"]["excluded_incomplete_features"]
    assert len(excluded) == 1 and excluded[0]["column"] == "curah_hujan_mm"

    # Explicit incomplete feature must fail cleanly with 422
    explicit_res = client.post(
        "/api/ml/pertanian/train-productivity",
        json={
            "job_uuid": "aaaaaaaa-2222-4222-8222-222222222222",
            "features": ["luas_panen_ha", "curah_hujan_mm"],
            "rows": rows,
        },
        headers=headers,
    )
    assert explicit_res.status_code == 422

    # Inference with NaN/null/Inf/bool must fail 422 cleanly (training/inference parity)
    for bad_val in [None, "nan", "inf", True]:
        pred_bad = client.post(
            "/api/ml/pertanian/predict-productivity-by-version",
            json={
                "candidate_id": "aaaaaaaa-1111-4111-8111-111111111111",
                "rows": [{
                    "kode_wilayah": "1101",
                    "nama_wilayah": "Simeulue",
                    "tahun": 2025,
                    "komoditas": "Padi",
                    "luas_panen_ha": bad_val,
                    "suhu_c": 27.0,
                }],
            },
            headers=headers,
        )
        assert pred_bad.status_code == 422


def test_c3_and_c5_pendidikan_atomic_checksum_verified_repeatable_rollback(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "pendidikan"
    artifact_dir.mkdir()
    monkeypatch.setattr(pendidikan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(pendidikan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(pendidikan, "METADATA_PATH", artifact_dir / "active.json")
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    v1 = "11111111-aaaa-4111-8111-111111111111"
    v2 = "22222222-bbbb-4222-8222-222222222222"
    v3 = "33333333-cccc-4333-8333-333333333333"

    # C3: Deterministic retraining with exact same rows & random_state produces identical SHA256
    # Call endpoint handler directly inside threadpool_limits(1) because TestClient runs sync routes on an anyio worker thread.
    with threadpool_limits(limits=1):
        r1 = pendidikan.train_student_cluster(pendidikan.StudentTrainingRequest(job_uuid=v1, tahun=2024, n_clusters=2, rows=_edu_rows()))
        r2 = pendidikan.train_student_cluster(pendidikan.StudentTrainingRequest(job_uuid=v2, tahun=2024, n_clusters=2, rows=_edu_rows()))
        r3 = pendidikan.train_student_cluster(pendidikan.StudentTrainingRequest(job_uuid=v3, tahun=2025, n_clusters=3, rows=_edu_rows()))
    assert r1["status"] == "success" and r2["status"] == "success" and r3["status"] == "success"
    assert r1["data"]["checksum"] == r2["data"]["checksum"]

    c1_sha = r1["data"]["checksum"]
    c2_sha = r2["data"]["checksum"]
    c3_sha = r3["data"]["checksum"]

    # Checksum mismatch during activation must abort cleanly before overwriting active bundle
    bad_act = client.post(
        "/api/ml/pendidikan/activate-students",
        json={"candidate_id": v1, "expected_checksum": "0" * 64},
        headers=headers,
    )
    assert bad_act.status_code == 422
    assert not (artifact_dir / "active.joblib").exists()

    # Activate V1 -> V2 -> V3 sequentially
    assert client.post("/api/ml/pendidikan/activate-students", json={"candidate_id": v1, "expected_checksum": c1_sha}, headers=headers).status_code == 200
    assert client.post("/api/ml/pendidikan/activate-students", json={"candidate_id": v2, "expected_checksum": c2_sha}, headers=headers).status_code == 200
    assert client.post("/api/ml/pendidikan/activate-students", json={"candidate_id": v3, "expected_checksum": c3_sha}, headers=headers).status_code == 200

    # No leftover .active.json or .tmp files in candidates/
    leftovers = list((artifact_dir / "candidates").glob("*.active.json")) + list(artifact_dir.rglob("*.tmp"))
    assert leftovers == []

    # Stepwise multi-step rollback: V3 -> V2 -> V1
    rb1 = client.post("/api/ml/pendidikan/rollback-students", headers=headers)
    assert rb1.status_code == 200
    assert rb1.json()["data"]["active_version"] == v2

    rb2 = client.post("/api/ml/pendidikan/rollback-students", headers=headers)
    assert rb2.status_code == 200
    assert rb2.json()["data"]["active_version"] == v1

    # Repeated idempotent rollback when V1 is already earliest active must succeed idempotently (no 404!)
    rb3 = client.post("/api/ml/pendidikan/rollback-students", headers=headers)
    assert rb3.status_code == 200
    assert rb3.json()["data"]["active_version"] == v1
    assert rb3.json()["data"]["already_active"] is True

    # Historical candidate V3 must still exist on disk & be inspectable
    assert (artifact_dir / "candidates" / f"{v3}.joblib").is_file()

    # Explicit target rollback (V1 -> V3 -> V1)
    assert client.post("/api/ml/pendidikan/rollback-students", json={"target_version": v3, "expected_checksum": c3_sha}, headers=headers).json()["data"]["active_version"] == v3
    assert json.loads((artifact_dir / "active.json").read_text(encoding="utf-8"))["model_version"] == v3


def test_c5_mid_process_activation_failure_preserves_active_bundle_and_cleans_temp(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "kebencanaan"
    artifact_dir.mkdir()
    monkeypatch.setattr(kebencanaan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kebencanaan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(kebencanaan, "METADATA_PATH", artifact_dir / "active.json")
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    rows = [
        {"latitude": 5.5 + i * 0.01, "longitude": 95.3 + i * 0.01, "tanggal_kejadian": f"2025-01-{10 + i:02d}", "jenis_bencana": "Banjir"}
        for i in range(6)
    ]
    v1 = "44444444-1111-4111-8111-111111111111"
    v2 = "55555555-2222-4222-8222-222222222222"
    client.post("/api/ml/kebencanaan/train-hotspots", json={"job_uuid": v1, "min_samples": 3, "rows": rows}, headers=headers)
    client.post("/api/ml/kebencanaan/train-hotspots", json={"job_uuid": v2, "min_samples": 3, "rows": rows}, headers=headers)
    assert client.post("/api/ml/kebencanaan/activate-hotspots", json={"candidate_id": v1}, headers=headers).status_code == 200

    v1_sha_before = hashlib.sha256((artifact_dir / "active.joblib").read_bytes()).hexdigest()

    # Corrupt candidate V2 binary on disk -> activation must detect checksum mismatch BEFORE replacing V1
    c2_path = artifact_dir / "candidates" / f"{v2}.joblib"
    c2_path.write_bytes(b"corrupted-bytes-tampered")
    corrupt_res = client.post("/api/ml/kebencanaan/activate-hotspots", json={"candidate_id": v2}, headers=headers)
    assert corrupt_res.status_code == 503
    assert json.loads((artifact_dir / "active.json").read_text(encoding="utf-8"))["model_version"] == v1
    assert hashlib.sha256((artifact_dir / "active.joblib").read_bytes()).hexdigest() == v1_sha_before
    assert list(artifact_dir.rglob("*.tmp")) == []


def test_c2_pertanian_optional_incomplete_tahun_does_not_crash_time_split(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "pertanian"
    artifact_dir.mkdir()
    monkeypatch.setattr(pertanian, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(pertanian, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(pertanian, "METADATA_PATH", artifact_dir / "active.json")
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    rows = _agri_rows_with_optional_empty()
    # Set one row's optional 'tahun' to None and remove curah_hujan_mm
    for idx, row in enumerate(rows):
        row.pop("curah_hujan_mm", None)
        if idx == 0:
            row["tahun"] = None

    res = client.post(
        "/api/ml/pertanian/train-productivity",
        json={"job_uuid": "77777777-4444-4444-8444-444444444444", "n_estimators": 15, "rows": rows},
        headers=headers,
    )
    assert res.status_code == 200
    data = res.json()["data"]
    assert "tahun" not in data["parameters"]["features"]
    assert data["metrics"]["split_strategy"] == "random_split"
    assert any(item["column"] == "tahun" for item in data["metrics"]["excluded_incomplete_features"])


def test_c5_first_activation_failure_leaves_no_orphan_model_file(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "kebencanaan"
    artifact_dir.mkdir()
    monkeypatch.setattr(kebencanaan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kebencanaan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(kebencanaan, "METADATA_PATH", artifact_dir / "active.json")
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    rows = [
        {"latitude": 5.5 + i * 0.01, "longitude": 95.3 + i * 0.01, "tanggal_kejadian": f"2025-01-{10 + i:02d}", "jenis_bencana": "Banjir"}
        for i in range(6)
    ]
    v1 = "88888888-5555-4555-8555-555555555555"
    client.post("/api/ml/kebencanaan/train-hotspots", json={"job_uuid": v1, "min_samples": 3, "rows": rows}, headers=headers)

    real_replace = _artifact_utils.os.replace

    def fail_meta(src, dst):
        if str(dst).endswith("active.json"):
            raise OSError("Simulated metadata write failure on first activation")
        return real_replace(src, dst)

    monkeypatch.setattr(_artifact_utils.os, "replace", fail_meta)
    with pytest.raises(OSError):
        _artifact_utils.activate_candidate_bundle(
            artifact_dir,
            artifact_dir / "active.joblib",
            artifact_dir / "active.json",
            tmp_path,
            v1,
        )

    assert not (artifact_dir / "active.joblib").exists()
    assert not (artifact_dir / "active.json").exists()
    assert list(artifact_dir.rglob("*.tmp")) == []

    # Simulate OS error midway through metadata replace on another candidate -> V1 remains restored cleanly
    v3 = "66666666-3333-4333-8333-333333333333"
    client.post("/api/ml/kebencanaan/train-hotspots", json={"job_uuid": v3, "min_samples": 3, "rows": rows}, headers=headers)
    real_replace = _artifact_utils.os.replace
    calls = {"count": 0}

    def flaky_replace(src, dst):
        calls["count"] += 1
        if str(dst).endswith("active.json"):
            raise OSError("Simulated disk failure during metadata swap")
        return real_replace(src, dst)

    monkeypatch.setattr(_artifact_utils.os, "replace", flaky_replace)
    with pytest.raises(OSError):
        _artifact_utils.activate_candidate_bundle(
            artifact_dir,
            artifact_dir / "active.joblib",
            artifact_dir / "active.json",
            tmp_path,
            v3,
        )

    assert json.loads((artifact_dir / "active.json").read_text(encoding="utf-8"))["model_version"] == v1
    assert hashlib.sha256((artifact_dir / "active.joblib").read_bytes()).hexdigest() == v1_sha_before
    assert list(artifact_dir.rglob("*.tmp")) == []


def test_c2_pertanian_optional_incomplete_tahun_does_not_crash_time_split(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "pertanian"
    artifact_dir.mkdir()
    monkeypatch.setattr(pertanian, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(pertanian, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(pertanian, "METADATA_PATH", artifact_dir / "active.json")
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    rows = _agri_rows_with_optional_empty()
    # Set one row's optional 'tahun' to None and remove curah_hujan_mm
    for idx, row in enumerate(rows):
        row.pop("curah_hujan_mm", None)
        if idx == 0:
            row["tahun"] = None

    res = client.post(
        "/api/ml/pertanian/train-productivity",
        json={"job_uuid": "77777777-4444-4444-8444-444444444444", "n_estimators": 15, "rows": rows},
        headers=headers,
    )
    assert res.status_code == 200
    data = res.json()["data"]
    assert "tahun" not in data["parameters"]["features"]
    assert data["metrics"]["split_strategy"] == "random_split"
    assert any(item["column"] == "tahun" for item in data["metrics"]["excluded_incomplete_features"])


def test_c5_first_activation_failure_leaves_no_orphan_model_file(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "kebencanaan"
    artifact_dir.mkdir()
    monkeypatch.setattr(kebencanaan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kebencanaan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(kebencanaan, "METADATA_PATH", artifact_dir / "active.json")
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    rows = [
        {"latitude": 5.5 + i * 0.01, "longitude": 95.3 + i * 0.01, "tanggal_kejadian": f"2025-01-{10 + i:02d}", "jenis_bencana": "Banjir"}
        for i in range(6)
    ]
    v1 = "88888888-5555-4555-8555-555555555555"
    client.post("/api/ml/kebencanaan/train-hotspots", json={"job_uuid": v1, "min_samples": 3, "rows": rows}, headers=headers)

    real_replace = _artifact_utils.os.replace

    def fail_meta(src, dst):
        if str(dst).endswith("active.json"):
            raise OSError("Simulated metadata write failure on first activation")
        return real_replace(src, dst)

    monkeypatch.setattr(_artifact_utils.os, "replace", fail_meta)
    with pytest.raises(OSError):
        _artifact_utils.activate_candidate_bundle(
            artifact_dir,
            artifact_dir / "active.joblib",
            artifact_dir / "active.json",
            tmp_path,
            v1,
        )

    assert not (artifact_dir / "active.joblib").exists()
    assert not (artifact_dir / "active.json").exists()
    assert list(artifact_dir.rglob("*.tmp")) == []
