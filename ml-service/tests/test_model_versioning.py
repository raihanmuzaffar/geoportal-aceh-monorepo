import json
import pytest
from fastapi.testclient import TestClient

from main import app
from routers import kependudukan, pendidikan


TEST_API_KEY = "test-ml-api-key"


def _population_rows():
    return [
        {
            "kode_wilayah": "1101",
            "nama_wilayah": "Simeulue",
            "jumlah_penduduk": 98633,
            "kepadatan_penduduk_per_km2": 48,
            "laju_pertumbuhan_penduduk_persen": 1.56,
        },
        {
            "kode_wilayah": "1102",
            "nama_wilayah": "Aceh Singkil",
            "jumlah_penduduk": 135684,
            "kepadatan_penduduk_per_km2": 62,
            "laju_pertumbuhan_penduduk_persen": 1.81,
        },
        {
            "kode_wilayah": "1171",
            "nama_wilayah": "Banda Aceh",
            "jumlah_penduduk": 265019,
            "kepadatan_penduduk_per_km2": 4319,
            "laju_pertumbuhan_penduduk_persen": 1.16,
        },
        {
            "kode_wilayah": "1174",
            "nama_wilayah": "Lhokseumawe",
            "jumlah_penduduk": 200403,
            "kepadatan_penduduk_per_km2": 1107,
            "laju_pertumbuhan_penduduk_persen": 1.54,
        },
    ]


def _education_rows():
    return [
        {
            "kode_wilayah": "1101",
            "nama_wilayah": "Kabupaten Simeulue",
            "jumlah_murid_sd": 9563,
            "jumlah_murid_smp": 3995,
            "jumlah_murid_sma": 3808,
        },
        {
            "kode_wilayah": "1102",
            "nama_wilayah": "Kabupaten Aceh Singkil",
            "jumlah_murid_sd": 17005,
            "jumlah_murid_smp": 7063,
            "jumlah_murid_sma": 3756,
        },
        {
            "kode_wilayah": "1103",
            "nama_wilayah": "Kabupaten Aceh Selatan",
            "jumlah_murid_sd": 19998,
            "jumlah_murid_smp": 9038,
            "jumlah_murid_sma": 683,
        },
        {
            "kode_wilayah": "1171",
            "nama_wilayah": "Kota Banda Aceh",
            "jumlah_murid_sd": 25017,
            "jumlah_murid_smp": 11413,
            "jumlah_murid_sma": 11599,
        },
    ]


@pytest.fixture
def client():
    return TestClient(app)


def test_population_cluster_by_version_keeps_old_version_after_new_activation(
    client,
    monkeypatch,
    tmp_path,
):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "kependudukan"
    artifact_dir.mkdir()
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kependudukan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(kependudukan, "METADATA_PATH", artifact_dir / "active.json")
    kependudukan.load_model.cache_clear()

    headers = {"X-ML-API-Key": TEST_API_KEY}
    v1_uuid = "11111111-1111-4111-8111-111111111111"
    v2_uuid = "22222222-2222-4222-8222-222222222222"

    r1 = client.post(
        "/api/ml/kependudukan/train",
        json={"job_uuid": v1_uuid, "tahun": 2024, "rows": _population_rows()},
        headers=headers,
    )
    assert r1.status_code == 200

    act1 = client.post(
        "/api/ml/kependudukan/activate",
        json={"candidate_id": v1_uuid},
        headers=headers,
    )
    assert act1.status_code == 200

    # Train and activate v2 with slightly different values
    rows_v2 = _population_rows()
    rows_v2[0]["jumlah_penduduk"] = 500000
    r2 = client.post(
        "/api/ml/kependudukan/train",
        json={"job_uuid": v2_uuid, "tahun": 2025, "rows": rows_v2},
        headers=headers,
    )
    assert r2.status_code == 200

    act2 = client.post(
        "/api/ml/kependudukan/activate",
        json={"candidate_id": v2_uuid},
        headers=headers,
    )
    assert act2.status_code == 200

    # Active global model is now v2, yet job targeting v1 still runs on v1
    pred_v1 = client.post(
        "/api/ml/kependudukan/cluster-by-version",
        json={
            "candidate_id": v1_uuid,
            "jumlah_penduduk": 200403,
            "kepadatan_penduduk_per_km2": 1107,
            "laju_pertumbuhan_penduduk_persen": 1.54,
        },
        headers=headers,
    )
    assert pred_v1.status_code == 200
    prediction = pred_v1.json()["data"]
    assert prediction["model"]["version"] == v1_uuid
    assert prediction["cluster_name"].startswith("Klaster Kependudukan")
    assert "Tinggi" not in prediction["cluster_name"]
    assert prediction["interpretation_label"].startswith("Centroid paling berbeda pada ")
    assert "bukan peringkat kesejahteraan atau risiko" in prediction["cluster_profile"]["interpretation_note"]

    # Non-existent version returns 404 instead of falling back to v2
    missing = client.post(
        "/api/ml/kependudukan/cluster-by-version",
        json={
            "candidate_id": "99999999-9999-4999-8999-999999999999",
            "jumlah_penduduk": 200403,
            "kepadatan_penduduk_per_km2": 1107,
            "laju_pertumbuhan_penduduk_persen": 1.54,
        },
        headers=headers,
    )
    assert missing.status_code == 404


def test_education_cluster_by_version_preserves_initial_active_after_activation(
    client,
    monkeypatch,
    tmp_path,
):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "pendidikan"
    artifact_dir.mkdir()
    monkeypatch.setattr(pendidikan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(pendidikan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(pendidikan, "METADATA_PATH", artifact_dir / "active.json")

    headers = {"X-ML-API-Key": TEST_API_KEY}
    v1_uuid = "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"
    v2_uuid = "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb"

    assert client.post(
        "/api/ml/pendidikan/train-students",
        json={"job_uuid": v1_uuid, "tahun": 2024, "rows": _education_rows()},
        headers=headers,
    ).status_code == 200
    assert client.post(
        "/api/ml/pendidikan/activate-students",
        json={"candidate_id": v1_uuid},
        headers=headers,
    ).status_code == 200

    # Remove v1 from candidates to verify archive_active_version_if_needed preserves active version
    (artifact_dir / "candidates" / f"{v1_uuid}.joblib").unlink()
    (artifact_dir / "candidates" / f"{v1_uuid}.json").unlink()

    assert client.post(
        "/api/ml/pendidikan/train-students",
        json={"job_uuid": v2_uuid, "tahun": 2025, "rows": _education_rows()},
        headers=headers,
    ).status_code == 200
    assert client.post(
        "/api/ml/pendidikan/activate-students",
        json={"candidate_id": v2_uuid},
        headers=headers,
    ).status_code == 200

    pred_v1 = client.post(
        "/api/ml/pendidikan/cluster-students-by-version",
        json={
            "candidate_id": v1_uuid,
            "kode_wilayah": "1101",
            "nama_wilayah": "Kabupaten Simeulue",
            "jumlah_murid_sd": 9563,
            "jumlah_murid_smp": 3995,
            "jumlah_murid_sma": 3808,
        },
        headers=headers,
    )
    assert pred_v1.status_code == 200
    assert pred_v1.json()["data"]["model"]["version"] == v1_uuid


@pytest.mark.parametrize("bad_id", ["../secret", "foo/bar", "..", "   "])
def test_version_endpoints_reject_path_traversal(client, monkeypatch, bad_id):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    pop_res = client.post(
        "/api/ml/kependudukan/cluster-by-version",
        json={
            "candidate_id": bad_id,
            "jumlah_penduduk": 200403,
            "kepadatan_penduduk_per_km2": 1107,
            "laju_pertumbuhan_penduduk_persen": 1.54,
        },
        headers=headers,
    )
    assert pop_res.status_code == 422

    edu_res = client.post(
        "/api/ml/pendidikan/cluster-students-by-version",
        json={
            "candidate_id": bad_id,
            "kode_wilayah": "1101",
            "nama_wilayah": "Kabupaten Simeulue",
            "jumlah_murid_sd": 9563,
            "jumlah_murid_smp": 3995,
            "jumlah_murid_sma": 3808,
        },
        headers=headers,
    )
    assert edu_res.status_code == 422


def test_training_rejects_empty_or_too_few_rows(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", tmp_path / "kependudukan")
    monkeypatch.setattr(pendidikan, "ARTIFACT_DIR", tmp_path / "pendidikan")
    headers = {"X-ML-API-Key": TEST_API_KEY}

    pop_empty = client.post(
        "/api/ml/kependudukan/train",
        json={"job_uuid": "11111111-1111-4111-8111-111111111111", "tahun": 2024, "rows": []},
        headers=headers,
    )
    assert pop_empty.status_code == 422

    edu_few = client.post(
        "/api/ml/pendidikan/train-students",
        json={
            "job_uuid": "33333333-3333-4333-8333-333333333333",
            "tahun": 2024,
            "rows": _education_rows()[:2],
        },
        headers=headers,
    )
    assert edu_few.status_code == 422
