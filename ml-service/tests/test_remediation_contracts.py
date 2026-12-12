import json
from pathlib import Path

from fastapi.testclient import TestClient

from main import app
from routers import kebencanaan, kependudukan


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


def test_kebencanaan_hotspot_rejects_excessive_rows(monkeypatch):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    oversized_rows = [
        {
            "latitude": 5.55,
            "longitude": 95.32,
            "tanggal_kejadian": "2026-01-01",
            "jenis_bencana": "Banjir",
        }
        for _ in range(5001)
    ]

    res = client.post(
        "/api/ml/kebencanaan/train-hotspots",
        json={
            "job_uuid": "11111111-1111-4111-8111-111111111111",
            "eps_spatial_km": 15.0,
            "eps_temporal_days": 14,
            "min_samples": 5,
            "rows": oversized_rows,
        },
        headers=headers,
    )
    assert res.status_code == 422


def test_population_activate_and_rollback_preserve_active_flag_and_version(monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "kependudukan"
    artifact_dir.mkdir(parents=True, exist_ok=True)
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kependudukan, "MODEL_PATH", artifact_dir / "model.joblib")
    monkeypatch.setattr(kependudukan, "METADATA_PATH", artifact_dir / "metadata.json")
    kependudukan.load_model.cache_clear()

    client = TestClient(app)
    headers = {"X-ML-API-Key": TEST_API_KEY}
    v1_uuid = "11111111-1111-4111-8111-111111111111"
    v2_uuid = "22222222-2222-4222-8222-222222222222"

    assert client.post(
        "/api/ml/kependudukan/train",
        json={"job_uuid": v1_uuid, "tahun": 2024, "rows": _population_rows()},
        headers=headers,
    ).status_code == 200
    act_v1 = client.post(
        "/api/ml/kependudukan/activate",
        json={"candidate_id": v1_uuid},
        headers=headers,
    )
    assert act_v1.status_code == 200
    assert act_v1.json()["data"]["active_version"] == v1_uuid
    meta_v1 = json.loads(Path(artifact_dir / "metadata.json").read_text(encoding="utf-8"))
    assert meta_v1.get("active") is True

    assert client.post(
        "/api/ml/kependudukan/train",
        json={"job_uuid": v2_uuid, "tahun": 2025, "rows": _population_rows()},
        headers=headers,
    ).status_code == 200
    assert client.post(
        "/api/ml/kependudukan/activate",
        json={"candidate_id": v2_uuid},
        headers=headers,
    ).status_code == 200

    rb = client.post("/api/ml/kependudukan/rollback", json={}, headers=headers)
    assert rb.status_code == 200
    assert rb.json()["data"]["active_version"] == v1_uuid
    assert "active_model" in rb.json()["data"]
    meta_rb = json.loads(Path(artifact_dir / "metadata.json").read_text(encoding="utf-8"))
    assert meta_rb.get("active") is True


def test_max_hotspot_rows_constant_is_enforced():
    assert getattr(kebencanaan, "MAX_HOTSPOT_ROWS", 0) == 5000
