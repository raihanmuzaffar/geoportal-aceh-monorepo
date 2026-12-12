import pytest
from fastapi.testclient import TestClient

from main import app
from routers import kebencanaan, kependudukan, kesehatan, pendidikan, pertanian


TEST_API_KEY = "test-ml-api-key"
HEADERS = {"X-ML-API-Key": TEST_API_KEY}
FIXTURE_METADATA = {
    "label": "TEST_FIXTURE_NOT_OFFICIAL_DATA",
    "purpose": "Temporary synthetic inputs for pipeline tests only.",
    "publication_allowed": False,
}


@pytest.fixture
def client():
    return TestClient(app)


def _edu_regression_rows():
    return [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "tahun": 2023, "jenjang": "SD", "jumlah_sekolah": 110, "jumlah_murid_sd": 9500, "jumlah_guru": 750, "persen_ruang_baik": 72.5, "rasio_murid_guru": 12.7},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "tahun": 2023, "jenjang": "SD", "jumlah_sekolah": 125, "jumlah_murid_sd": 17000, "jumlah_guru": 1100, "persen_ruang_baik": 68.0, "rasio_murid_guru": 15.5},
        {"kode_wilayah": "1103", "nama_wilayah": "Aceh Selatan", "tahun": 2023, "jenjang": "SMP", "jumlah_sekolah": 48, "jumlah_murid_smp": 9000, "jumlah_guru": 640, "persen_ruang_baik": 74.0, "rasio_murid_guru": 14.1},
        {"kode_wilayah": "1106", "nama_wilayah": "Aceh Besar", "tahun": 2023, "jenjang": "SMP", "jumlah_sekolah": 65, "jumlah_murid_smp": 14200, "jumlah_guru": 980, "persen_ruang_baik": 79.0, "rasio_murid_guru": 14.5},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "tahun": 2023, "jenjang": "SMA", "jumlah_sekolah": 30, "jumlah_murid_sma": 11500, "jumlah_guru": 920, "persen_ruang_baik": 86.0, "rasio_murid_guru": 12.5},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "tahun": 2023, "jenjang": "SD", "jumlah_sekolah": 320, "jumlah_murid_sd": 58000, "jumlah_guru": 3200, "persen_ruang_baik": 70.0, "rasio_murid_guru": 18.1},
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "tahun": 2024, "jenjang": "SD", "jumlah_sekolah": 112, "jumlah_murid_sd": 9600, "jumlah_guru": 770, "persen_ruang_baik": 74.0, "rasio_murid_guru": 12.5},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "tahun": 2024, "jenjang": "SD", "jumlah_sekolah": 126, "jumlah_murid_sd": 17200, "jumlah_guru": 1110, "persen_ruang_baik": 69.5, "rasio_murid_guru": 15.5},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "tahun": 2024, "jenjang": "SMA", "jumlah_sekolah": 31, "jumlah_murid_sma": 11800, "jumlah_guru": 945, "persen_ruang_baik": 87.2, "rasio_murid_guru": 12.5},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "tahun": 2024, "jenjang": "SD", "jumlah_sekolah": 322, "jumlah_murid_sd": 58400, "jumlah_guru": 3250, "persen_ruang_baik": 71.0, "rasio_murid_guru": 18.0},
    ]


def _edu_classification_rows():
    rows = _edu_regression_rows()
    for idx, row in enumerate(rows):
        row["kategori_kondisi_pendidikan"] = "Memadai" if row["persen_ruang_baik"] >= 73.0 else "Perlu Penguatan"
    return rows


def _disaster_rf_rows():
    return [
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


def test_pendidikan_random_forest_regression_and_classification_lifecycle(client, monkeypatch, tmp_path):
    assert FIXTURE_METADATA["publication_allowed"] is False
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    rf_dir = tmp_path / "pendidikan_rf"
    rf_dir.mkdir()
    monkeypatch.setattr(pendidikan, "RF_ARTIFACT_DIR", rf_dir)
    monkeypatch.setattr(pendidikan, "RF_MODEL_PATH", rf_dir / "active_rf.joblib")
    monkeypatch.setattr(pendidikan, "RF_METADATA_PATH", rf_dir / "active_rf.json")

    # Active inference fails cleanly with 501 before any RF model is activated
    unavail = client.post("/api/ml/pendidikan/predict-rf", json={"rows": [_edu_regression_rows()[0]]}, headers=HEADERS)
    assert unavail.status_code == 501

    job_reg = "10101010-1010-4010-8010-101010101010"
    res_reg = client.post(
        "/api/ml/pendidikan/train-rf",
        json={
            "job_uuid": job_reg,
            "target_column": "rasio_murid_guru",
            "features": ["jumlah_sekolah", "persen_ruang_baik", "tahun", "jenjang"],
            "n_estimators": 40,
            "rows": _edu_regression_rows(),
        },
        headers=HEADERS,
    )
    assert res_reg.status_code == 200
    reg_data = res_reg.json()["data"]
    assert "mae" in reg_data["metrics"]
    assert "rmse" in reg_data["metrics"]
    assert "r2" in reg_data["metrics"]
    assert len(reg_data["metrics"]["feature_importance"]) > 0

    # Regression task mismatch must fail cleanly
    mismatch = client.post(
        "/api/ml/pendidikan/train-rf",
        json={
            "job_uuid": "10101010-1010-4010-8010-101010101011",
            "target_column": "kategori_kondisi_pendidikan",
            "task_mode": "regression",
            "features": ["persen_ruang_baik", "tahun", "jenjang"],
            "rows": _edu_classification_rows(),
        },
        headers=HEADERS,
    )
    assert mismatch.status_code == 422

    # Classification training + activation + inference + rollback
    job_cls = "20202020-2020-4020-8020-202020202020"
    res_cls = client.post(
        "/api/ml/pendidikan/train-rf",
        json={
            "job_uuid": job_cls,
            "target_column": "kategori_kondisi_pendidikan",
            "features": ["persen_ruang_baik", "tahun", "jenjang"],
            "n_estimators": 40,
            "rows": _edu_classification_rows(),
        },
        headers=HEADERS,
    )
    assert res_cls.status_code == 200
    cls_data = res_cls.json()["data"]
    assert "accuracy" in cls_data["metrics"]
    assert "f1_score" in cls_data["metrics"]
    assert "confusion_matrix" in cls_data["metrics"]

    act = client.post(
        "/api/ml/pendidikan/activate-rf",
        json={"candidate_id": job_cls, "expected_checksum": cls_data["checksum"]},
        headers=HEADERS,
    )
    assert act.status_code == 200

    pred = client.post(
        "/api/ml/pendidikan/predict-rf",
        json={"rows": [{"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "persen_ruang_baik": 86.0, "tahun": 2024, "jenjang": "SMA"}]},
        headers=HEADERS,
    )
    assert pred.status_code == 200
    assert pred.json()["data"]["algorithm"] == "RandomForestClassifier"
    assert pred.json()["data"]["predictions"][0]["predicted_category"] in {"Memadai", "Perlu Penguatan"}

    # Activate regression candidate then rollback to classification version
    client.post(
        "/api/ml/pendidikan/activate-rf",
        json={"candidate_id": job_reg, "expected_checksum": reg_data["checksum"]},
        headers=HEADERS,
    )
    rb = client.post(
        "/api/ml/pendidikan/rollback-rf",
        json={"target_version": job_cls, "expected_checksum": cls_data["checksum"]},
        headers=HEADERS,
    )
    assert rb.status_code == 200
    assert rb.json()["data"]["active_version"] == job_cls


def test_pertanian_kmeans_clustering_and_insufficient_features_guard(client, monkeypatch, tmp_path):
    assert FIXTURE_METADATA["publication_allowed"] is False
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    cluster_dir = tmp_path / "pertanian_cluster"
    cluster_dir.mkdir()
    monkeypatch.setattr(pertanian, "CLUSTER_ARTIFACT_DIR", cluster_dir)
    monkeypatch.setattr(pertanian, "CLUSTER_MODEL_PATH", cluster_dir / "active.joblib")
    monkeypatch.setattr(pertanian, "CLUSTER_METADATA_PATH", cluster_dir / "active.json")

    # Dataset with only 1 numeric feature must fail with INSUFFICIENT_DATA
    single_feature = [
        {"kode_wilayah": f"110{i}", "nama_wilayah": f"Wil {i}", "produksi_padi": 1000 + i * 50}
        for i in range(1, 8)
    ]
    bad = client.post(
        "/api/ml/pertanian/train-clusters",
        json={"job_uuid": "30303030-3030-4030-8030-303030303030", "rows": single_feature, "n_clusters": 2},
        headers=HEADERS,
    )
    assert bad.status_code == 422
    assert "INSUFFICIENT_DATA" in str(bad.json())

    rows = [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "luas_panen_ha": 4200, "produksi_ton": 18900, "produktivitas": 4.5},
        {"kode_wilayah": "1103", "nama_wilayah": "Aceh Selatan", "luas_panen_ha": 8100, "produksi_ton": 38880, "produktivitas": 4.8},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "luas_panen_ha": 19500, "produksi_ton": 107250, "produktivitas": 5.5},
        {"kode_wilayah": "1111", "nama_wilayah": "Bireuen", "luas_panen_ha": 14200, "produksi_ton": 73840, "produktivitas": 5.2},
        {"kode_wilayah": "1107", "nama_wilayah": "Pidie", "luas_panen_ha": 16400, "produksi_ton": 88560, "produktivitas": 5.4},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "luas_panen_ha": 3500, "produksi_ton": 14700, "produktivitas": 4.2},
    ]
    job_id = "31313131-3131-4131-8131-313131313131"
    res = client.post(
        "/api/ml/pertanian/train-clusters",
        json={"job_uuid": job_id, "rows": rows, "n_clusters": 3},
        headers=HEADERS,
    )
    assert res.status_code == 200
    metrics = res.json()["data"]["metrics"]
    assert "inertia" in metrics
    assert "silhouette_score" in metrics
    assert "davies_bouldin_index" in metrics
    assert "mean_ari" in metrics
    assert metrics["cluster_profiles"][0]["interpretation_label"].startswith("Centroid paling berbeda pada ")

    client.post(
        "/api/ml/pertanian/activate-clusters",
        json={"candidate_id": job_id, "expected_checksum": res.json()["data"]["checksum"]},
        headers=HEADERS,
    )
    pred = client.post("/api/ml/pertanian/cluster", json={"rows": [rows[0]]}, headers=HEADERS)
    assert pred.status_code == 200
    assert pred.json()["data"]["target"] == "agriculture_region_cluster"
    assert pred.json()["data"]["algorithm"] == "K-Means"


def test_kesehatan_kmeans_and_pii_rejection(client, monkeypatch, tmp_path):
    assert FIXTURE_METADATA["publication_allowed"] is False
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    cluster_dir = tmp_path / "kesehatan_cluster"
    cluster_dir.mkdir()
    monkeypatch.setattr(kesehatan, "CLUSTER_ARTIFACT_DIR", cluster_dir)
    monkeypatch.setattr(kesehatan, "CLUSTER_MODEL_PATH", cluster_dir / "active.joblib")
    monkeypatch.setattr(kesehatan, "CLUSTER_METADATA_PATH", cluster_dir / "active.json")

    pii_attempt = client.post(
        "/api/ml/kesehatan/train-clusters",
        json={
            "job_uuid": "40404040-4040-4040-8040-404040404040",
            "rows": [{"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "nik": "1171010101010001", "jumlah_faskes": 10, "jumlah_tenaga_medis": 200}],
        },
        headers=HEADERS,
    )
    assert pii_attempt.status_code == 422
    assert pii_attempt.json()["detail"]["code"] == "PII_NOT_ALLOWED"

    rows = [
        {"kode_wilayah": "1101", "nama_wilayah": "Simeulue", "jumlah_faskes": 12, "jumlah_tenaga_medis": 240, "indeks_sanitasi": 71.0},
        {"kode_wilayah": "1102", "nama_wilayah": "Aceh Singkil", "jumlah_faskes": 14, "jumlah_tenaga_medis": 280, "indeks_sanitasi": 74.0},
        {"kode_wilayah": "1106", "nama_wilayah": "Aceh Besar", "jumlah_faskes": 35, "jumlah_tenaga_medis": 760, "indeks_sanitasi": 83.0},
        {"kode_wilayah": "1108", "nama_wilayah": "Aceh Utara", "jumlah_faskes": 42, "jumlah_tenaga_medis": 950, "indeks_sanitasi": 78.0},
        {"kode_wilayah": "1171", "nama_wilayah": "Banda Aceh", "jumlah_faskes": 48, "jumlah_tenaga_medis": 1450, "indeks_sanitasi": 92.0},
        {"kode_wilayah": "1174", "nama_wilayah": "Lhokseumawe", "jumlah_faskes": 24, "jumlah_tenaga_medis": 620, "indeks_sanitasi": 88.0},
    ]
    job_id = "41414141-4141-4141-8141-414141414141"
    res = client.post(
        "/api/ml/kesehatan/train-clusters",
        json={"job_uuid": job_id, "rows": rows, "n_clusters": 3},
        headers=HEADERS,
    )
    assert res.status_code == 200
    assert res.json()["data"]["metrics"]["inertia"] >= 0
    assert "cluster_sizes" in res.json()["data"]["metrics"]

    client.post(
        "/api/ml/kesehatan/activate-clusters",
        json={"candidate_id": job_id, "expected_checksum": res.json()["data"]["checksum"]},
        headers=HEADERS,
    )
    pred = client.post("/api/ml/kesehatan/cluster", json={"rows": [rows[-1]]}, headers=HEADERS)
    assert pred.status_code == 200
    assert pred.json()["data"]["target"] == "health_region_cluster"


def test_kebencanaan_random_forest_classifier_and_leakage_guard(client, monkeypatch, tmp_path):
    assert FIXTURE_METADATA["publication_allowed"] is False
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    rf_dir = tmp_path / "kebencanaan_rf"
    rf_dir.mkdir()
    monkeypatch.setattr(kebencanaan, "RF_ARTIFACT_DIR", rf_dir)
    monkeypatch.setattr(kebencanaan, "RF_MODEL_PATH", rf_dir / "active_rf.joblib")
    monkeypatch.setattr(kebencanaan, "RF_METADATA_PATH", rf_dir / "active_rf.json")

    # Post-event leakage feature must be rejected
    leak = client.post(
        "/api/ml/kebencanaan/train-risk",
        json={
            "job_uuid": "50505050-5050-4050-8050-505050505050",
            "features": ["latitude", "longitude", "korban_jiwa"],
            "rows": _disaster_rf_rows(),
        },
        headers=HEADERS,
    )
    assert leak.status_code == 422

    job_id = "51515151-5151-4151-8151-515151515151"
    res = client.post(
        "/api/ml/kebencanaan/train-risk",
        json={
            "job_uuid": job_id,
            "n_estimators": 50,
            "rows": _disaster_rf_rows(),
        },
        headers=HEADERS,
    )
    assert res.status_code == 200
    m = res.json()["data"]["metrics"]
    assert "accuracy" in m
    assert "precision" in m
    assert "recall" in m
    assert "f1_score" in m
    assert "brier_score" in m
    assert "confusion_matrix" in m
    assert len(m["feature_importance"]) > 0

    client.post(
        "/api/ml/kebencanaan/activate-risk",
        json={"candidate_id": job_id, "expected_checksum": res.json()["data"]["checksum"]},
        headers=HEADERS,
    )
    pred = client.post(
        "/api/ml/kebencanaan/classify-risk",
        json={"rows": [_disaster_rf_rows()[0]]},
        headers=HEADERS,
    )
    assert pred.status_code == 200
    body = pred.json()["data"]
    assert body["algorithm"] == "RandomForestClassifier"
    assert body["predictions"][0]["risk_category"] in {"Rendah", "Sedang", "Tinggi"}
    assert "bukan prediksi kepastian" in body["limitation"]
