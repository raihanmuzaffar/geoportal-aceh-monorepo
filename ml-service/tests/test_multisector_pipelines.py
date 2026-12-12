import pytest
from fastapi.testclient import TestClient

from main import app
from routers import kebencanaan, kependudukan, kesehatan, pendidikan, pertanian


TEST_API_KEY = "test-ml-api-key"


def _agri_rows():
    rows = []
    years = [2021, 2022, 2023, 2024]
    for y_idx, yr in enumerate(years):
        for r_idx, (kode, wil, lp, rain, temp) in enumerate([
            ("1101", "Simeulue", 4200, 2100, 26.8),
            ("1103", "Aceh Selatan", 8100, 2400, 27.1),
            ("1108", "Aceh Utara", 19500, 1850, 27.9),
            ("1111", "Bireuen", 14200, 1950, 27.5),
        ]):
            prod = round(4.5 + 0.1 * y_idx + 0.2 * r_idx, 2)
            rows.append({
                "kode_wilayah": kode,
                "nama_wilayah": wil,
                "tahun": yr,
                "komoditas": "Padi",
                "jenis_lahan": "Sawah Irigasi",
                "luas_panen_ha": lp + y_idx * 100,
                "curah_hujan_mm": rain,
                "suhu_c": temp,
                "produktivitas": prod,
                "produksi_ton": round((lp + y_idx * 100) * prod, 2),
            })
    return rows


def _disaster_rows():
    return [
        # Cluster 0: Banda Aceh / Aceh Besar Jan 2024
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "latitude": 5.5483, "longitude": 95.3238, "tanggal_kejadian": "2024-01-05", "jenis_bencana": "Banjir"},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "latitude": 5.5520, "longitude": 95.3310, "tanggal_kejadian": "2024-01-08", "jenis_bencana": "Banjir"},
        {"kode_wilayah": "1106", "nama_wilayah": "Aceh Besar", "latitude": 5.5120, "longitude": 95.3610, "tanggal_kejadian": "2024-01-10", "jenis_bencana": "Banjir"},
        # Cluster 1: Lhokseumawe / Aceh Utara Jul 2024
        {"kode_wilayah": "1174", "nama_wilayah": "Lhokseumawe", "latitude": 5.1801, "longitude": 97.1507, "tanggal_kejadian": "2024-07-01", "jenis_bencana": "Banjir"},
        {"kode_wilayah": "1174", "nama_wilayah": "Lhokseumawe", "latitude": 5.1890, "longitude": 97.1420, "tanggal_kejadian": "2024-07-04", "jenis_bencana": "Banjir"},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "latitude": 5.1620, "longitude": 97.1750, "tanggal_kejadian": "2024-07-09", "jenis_bencana": "Longsor"},
        # Noise event far in space and time
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "latitude": 2.3450, "longitude": 97.8120, "tanggal_kejadian": "2024-12-20", "jenis_bencana": "Gempa"},
    ]


@pytest.fixture
def client():
    return TestClient(app)


def test_education_extended_kmeans_parameters_and_profiles(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "pendidikan"
    artifact_dir.mkdir()
    monkeypatch.setattr(pendidikan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(pendidikan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(pendidikan, "METADATA_PATH", artifact_dir / "active.json")
    headers = {"X-ML-API-Key": TEST_API_KEY}

    rows = [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "jumlah_murid_sd": 9563, "jumlah_murid_smp": 3995, "jumlah_murid_sma": 3808, "jumlah_guru": 1100},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "jumlah_murid_sd": 17005, "jumlah_murid_smp": 7063, "jumlah_murid_sma": 3756, "jumlah_guru": 1500},
        {"kode_wilayah": "1103", "nama_wilayah": "Aceh Selatan", "jumlah_murid_sd": 19998, "jumlah_murid_smp": 9038, "jumlah_murid_sma": 683, "jumlah_guru": 1900},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "jumlah_murid_sd": 25017, "jumlah_murid_smp": 11413, "jumlah_murid_sma": 11599, "jumlah_guru": 2800},
    ]

    job_uuid = "12121212-1212-4121-8121-121212121212"
    train_res = client.post(
        "/api/ml/pendidikan/train-students",
        json={
            "job_uuid": job_uuid,
            "tahun": 2024,
            "n_clusters": 2,
            "features": ["jumlah_murid_sd", "jumlah_murid_smp", "jumlah_murid_sma", "jumlah_guru"],
            "rows": rows,
        },
        headers=headers,
    )
    assert train_res.status_code == 200
    data = train_res.json()["data"]
    assert data["parameters"]["n_clusters"] == 2
    assert "cluster_distribution" in data["metrics"]
    assert len(data["metrics"]["cluster_profiles"]) == 2

    pred_res = client.post(
        "/api/ml/pendidikan/cluster-students-by-version",
        json={
            "candidate_id": job_uuid,
            "kode_wilayah": "1171",
            "nama_wilayah": "Banda Aceh",
            "jumlah_murid_sd": 25017,
            "jumlah_murid_smp": 11413,
            "jumlah_murid_sma": 11599,
            "jumlah_guru": 2800,
        },
        headers=headers,
    )
    assert pred_res.status_code == 200
    assert pred_res.json()["data"]["model"]["version"] == job_uuid


def test_pertanian_random_forest_prevents_leakage_trains_activates_and_rolls_back(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "pertanian"
    artifact_dir.mkdir()
    monkeypatch.setattr(pertanian, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(pertanian, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(pertanian, "METADATA_PATH", artifact_dir / "active.json")
    headers = {"X-ML-API-Key": TEST_API_KEY}

    # Explicit leakage feature must be rejected
    leak_res = client.post(
        "/api/ml/pertanian/train-productivity",
        json={
            "job_uuid": "13131313-1313-4131-8131-131313131313",
            "target_column": "produktivitas",
            "features": ["luas_panen_ha", "produksi_ton"],
            "rows": _agri_rows(),
        },
        headers=headers,
    )
    assert leak_res.status_code == 422

    v1_uuid = "14141414-1414-4141-8141-141414141414"
    v2_uuid = "15151515-1515-4151-8151-151515151515"

    train1 = client.post(
        "/api/ml/pertanian/train-productivity",
        json={"job_uuid": v1_uuid, "n_estimators": 20, "max_depth": 5, "rows": _agri_rows()},
        headers=headers,
    )
    assert train1.status_code == 200
    metrics = train1.json()["data"]["metrics"]
    assert "mae" in metrics and "rmse" in metrics and "r2" in metrics
    assert "time_based_split" in metrics["split_strategy"]
    assert all(f["feature"] != "produksi_ton" for f in metrics["feature_importance"])

    assert client.post(
        "/api/ml/pertanian/activate-productivity",
        json={"candidate_id": v1_uuid},
        headers=headers,
    ).status_code == 200

    train2 = client.post(
        "/api/ml/pertanian/train-productivity",
        json={"job_uuid": v2_uuid, "n_estimators": 30, "rows": _agri_rows()},
        headers=headers,
    )
    assert train2.status_code == 200
    assert client.post(
        "/api/ml/pertanian/activate-productivity",
        json={"candidate_id": v2_uuid},
        headers=headers,
    ).status_code == 200

    # Predict using specific version v1 even after v2 became active
    pred_v1 = client.post(
        "/api/ml/pertanian/predict-productivity-by-version",
        json={
            "candidate_id": v1_uuid,
            "rows": [{
                "kode_wilayah": "1108",
                "nama_wilayah": "Aceh Utara",
                "tahun": 2025,
                "komoditas": "Padi",
                "jenis_lahan": "Sawah Irigasi",
                "luas_panen_ha": 20000,
                "curah_hujan_mm": 1900,
                "suhu_c": 27.6,
            }],
        },
        headers=headers,
    )
    assert pred_v1.status_code == 200
    assert pred_v1.json()["data"]["model"]["version"] == v1_uuid
    assert pred_v1.json()["data"]["predictions"][0]["unit"] == "ton/ha"

    # Rollback works
    assert client.post("/api/ml/pertanian/rollback-productivity", headers=headers).status_code == 200


def test_kebencanaan_stdbscan_trains_clusters_validates_and_keeps_legacy_501(client, monkeypatch, tmp_path):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    artifact_dir = tmp_path / "kebencanaan"
    artifact_dir.mkdir()
    monkeypatch.setattr(kebencanaan, "ARTIFACT_DIR", artifact_dir)
    monkeypatch.setattr(kebencanaan, "MODEL_PATH", artifact_dir / "active.joblib")
    monkeypatch.setattr(kebencanaan, "METADATA_PATH", artifact_dir / "active.json")
    headers = {"X-ML-API-Key": TEST_API_KEY}

    # Invalid coordinates rejected
    bad_coord = client.post(
        "/api/ml/kebencanaan/train-hotspots",
        json={
            "job_uuid": "16161616-1616-4161-8161-161616161616",
            "rows": _disaster_rows() + [{"latitude": 120.0, "longitude": 95.3, "tanggal_kejadian": "2024-02-01", "jenis_bencana": "Banjir"}],
        },
        headers=headers,
    )
    assert bad_coord.status_code == 422

    # Invalid date rejected
    bad_date = client.post(
        "/api/ml/kebencanaan/train-hotspots",
        json={
            "job_uuid": "17171717-1717-4171-8171-171717171717",
            "rows": _disaster_rows() + [{"latitude": 5.5, "longitude": 95.3, "tanggal_kejadian": "not-a-date", "jenis_bencana": "Banjir"}],
        },
        headers=headers,
    )
    assert bad_date.status_code == 422

    job_uuid = "18181818-1818-4181-8181-181818181818"
    train = client.post(
        "/api/ml/kebencanaan/train-hotspots",
        json={
            "job_uuid": job_uuid,
            "eps_spatial_km": 20.0,
            "eps_temporal_days": 15.0,
            "min_samples": 3,
            "rows": _disaster_rows(),
        },
        headers=headers,
    )
    assert train.status_code == 200
    metrics = train.json()["data"]["metrics"]
    assert metrics["cluster_count"] == 2
    assert metrics["noise_count"] == 1
    assert metrics["total_events"] == 7

    assign = client.post(
        "/api/ml/kebencanaan/cluster-hotspots-by-version",
        json={
            "candidate_id": job_uuid,
            "rows": [
                {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "latitude": 5.55, "longitude": 95.33, "tanggal_kejadian": "2024-01-07", "jenis_bencana": "Banjir"},
                {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "latitude": 2.34, "longitude": 97.81, "tanggal_kejadian": "2024-12-21", "jenis_bencana": "Gempa"},
            ],
        },
        headers=headers,
    )
    assert assign.status_code == 200
    hotspots = assign.json()["data"]["hotspots"]
    assert hotspots[0]["is_noise"] is False
    assert hotspots[1]["is_noise"] is True

    # Legacy probabilistic prediction stays 501
    legacy = client.post(
        "/api/ml/kebencanaan/predict-disaster",
        json={"disaster_type": "Banjir", "latitude": 5.5, "longitude": 95.3},
        headers=headers,
    )
    assert legacy.status_code == 501


def test_kependudukan_forecast_and_kesehatan_validation_guards(client, monkeypatch):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    headers = {"X-ML-API-Key": TEST_API_KEY}

    # SARIMAX validation: insufficient observations (< 6) or duplicate year
    sarimax_installed = kependudukan._import_sarimax() is not None
    short_res = client.post(
        "/api/ml/kependudukan/train-forecast",
        json={
            "job_uuid": "19191919-1919-4191-8191-191919191919",
            "rows": [
                {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "tahun": 2022, "jumlah_penduduk": 95000},
                {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "tahun": 2023, "jumlah_penduduk": 96500},
            ],
        },
        headers=headers,
    )
    assert short_res.status_code == (422 if sarimax_installed else 501)

    # MAPE zero actual handling helper
    mape_val, note = kependudukan._compute_mape(
        kependudukan.np.array([0.0, 100.0]),
        kependudukan.np.array([5.0, 110.0]),
    )
    assert mape_val == 10.0
    assert note is not None

    # Kesehatan XGBoost validation: missing target label rejected
    xgb_installed = kesehatan._import_xgboost() is not None
    health_res = client.post(
        "/api/ml/kesehatan/train-risk",
        json={
            "job_uuid": "20202020-2020-4202-8202-202020202020",
            "rows": [{"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "jumlah_faskes": 2}],
        },
        headers=headers,
    )
    assert health_res.status_code == (422 if xgb_installed else 501)
