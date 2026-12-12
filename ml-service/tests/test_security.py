import pytest
from fastapi.testclient import TestClient

from main import app


TEST_API_KEY = "test-ml-api-key"


ROUTES = [
    (
        "/api/ml/kependudukan/cluster",
        {
            "jumlah_penduduk": 200403,
            "kepadatan_penduduk_per_km2": 1107,
            "laju_pertumbuhan_penduduk_persen": 1.54,
        },
        200,
    ),
    (
        "/api/ml/kependudukan/cluster-all",
        {},
        200,
    ),
    (
        "/api/ml/kependudukan/train",
        {
            "job_uuid": "11111111-1111-4111-8111-111111111111",
            "tahun": 2024,
            "rows": [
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
            ],
        },
        200,
    ),
    (
        "/api/ml/pendidikan/train-students",
        {
            "job_uuid": "33333333-3333-4333-8333-333333333333",
            "tahun": 2024,
            "rows": [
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
            ],
        },
        200,
    ),
    (
        "/api/ml/pendidikan/cluster-students",
        {
            "kode_wilayah": "1101",
            "nama_wilayah": "Kabupaten Simeulue",
            "jumlah_murid_sd": 9563,
            "jumlah_murid_smp": 3995,
            "jumlah_murid_sma": 3808,
        },
        200,
    ),
    (
        "/api/ml/kesehatan/predict-risk",
        {
            "jumlah_penduduk": 200000,
            "jumlah_faskes": 20,
            "rasio_dokter_per_1000": 1.5,
        },
        501,
    ),
    (
        "/api/ml/pendidikan/predict-dropout",
        {
            "rasio_guru_siswa": 20,
            "jumlah_ruang_kelas": 100,
            "anggaran_sekolah": 100000000,
        },
        501,
    ),
    (
        "/api/ml/pertanian/recommend-crop",
        {
            "curah_hujan_mm": 120,
            "suhu_rata_rata": 28,
            "ph_tanah": 6.5,
        },
        501,
    ),
    (
        "/api/ml/kebencanaan/predict-disaster",
        {
            "disaster_type": "Banjir",
            "latitude": 4.6,
            "longitude": 96.8,
            "rainfall_mm": 120,
            "elevation_m": 50,
            "slope_deg": 5,
        },
        501,
    ),
]


@pytest.fixture
def client():
    return TestClient(app)


@pytest.mark.parametrize(
    "path,payload,expected_status",
    ROUTES,
)
def test_ml_endpoint_rejects_missing_api_key(
    client,
    monkeypatch,
    path,
    payload,
    expected_status,
):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    response = client.post(path, json=payload)

    assert response.status_code == 401
    assert response.json()["detail"]["code"] == "INVALID_ML_API_KEY"


@pytest.mark.parametrize(
    "path,payload,expected_status",
    ROUTES,
)
def test_ml_endpoint_rejects_invalid_api_key(
    client,
    monkeypatch,
    path,
    payload,
    expected_status,
):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    response = client.post(
        path,
        json=payload,
        headers={"X-ML-API-Key": "wrong-api-key"},
    )

    assert response.status_code == 401
    assert response.json()["detail"]["code"] == "INVALID_ML_API_KEY"


@pytest.mark.parametrize(
    "path,payload,expected_status",
    ROUTES,
)
def test_ml_endpoint_rejects_unconfigured_api_key(
    client,
    monkeypatch,
    path,
    payload,
    expected_status,
):
    monkeypatch.delenv("ML_SERVICE_API_KEY", raising=False)

    response = client.post(path, json=payload)

    assert response.status_code == 503
    assert response.json()["detail"]["code"] == "ML_AUTH_NOT_CONFIGURED"


@pytest.mark.parametrize(
    "path,payload,expected_status",
    ROUTES,
)
def test_ml_endpoint_accepts_valid_api_key(
    client,
    monkeypatch,
    tmp_path,
    path,
    payload,
    expected_status,
):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    if path.endswith("/pendidikan/train-students"):
        from routers import pendidikan

        artifact_dir = tmp_path / "pendidikan"
        artifact_dir.mkdir()
        monkeypatch.setattr(pendidikan, "ARTIFACT_DIR", artifact_dir)
        monkeypatch.setattr(
            pendidikan,
            "MODEL_PATH",
            artifact_dir / "kmeans_student_distribution.joblib",
        )
        monkeypatch.setattr(
            pendidikan,
            "METADATA_PATH",
            artifact_dir / "metadata_student_distribution.json",
        )

    if path.endswith("/kependudukan/train"):
        from routers import kependudukan

        artifact_dir = tmp_path / "kependudukan"
        artifact_dir.mkdir()
        monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", artifact_dir)

    response = client.post(
        path,
        json=payload,
        headers={"X-ML-API-Key": TEST_API_KEY},
    )

    assert response.status_code == expected_status

    if expected_status == 501:
        assert response.json()["code"] == "MODEL_NOT_AVAILABLE"


@pytest.mark.parametrize("path", ["/", "/health"])
def test_public_health_endpoints_do_not_require_api_key(
    client,
    monkeypatch,
    path,
):
    monkeypatch.delenv("ML_SERVICE_API_KEY", raising=False)

    response = client.get(path)

    assert response.status_code == 200
    assert response.json()["status"] == "success"


def test_readiness_reports_available_population_model(
    client,
    monkeypatch,
):
    import main

    monkeypatch.setattr(
        main.kependudukan,
        "load_model",
        lambda: (object(), {}),
    )

    response = client.get("/ready")

    assert response.status_code == 200
    assert response.json()["status"] == "degraded"
    assert response.json()["models"]["kependudukan"] == "available"
    assert response.json()["models"]["kesehatan"] == "unavailable"


def test_readiness_reports_no_available_models(
    client,
    monkeypatch,
):
    import main

    def unavailable_model():
        raise RuntimeError("Model unavailable")

    monkeypatch.setattr(
        main.kependudukan,
        "load_model",
        unavailable_model,
    )
    monkeypatch.setattr(
        main.pendidikan,
        "load_active_model",
        unavailable_model,
    )
    monkeypatch.setattr(
        main,
        "_check_bundle_ready",
        lambda *args, **kwargs: ("unavailable", "Test artifact unavailable."),
    )

    response = client.get("/ready")

    assert response.status_code == 200
    assert response.json()["status"] == "degraded"
    assert all(
        status == "unavailable"
        for status in response.json()["models"].values()
    )
    assert response.json()["capabilities"]["service_available"] is True
    assert response.json()["capabilities"]["training_available"] is True
    assert response.json()["capabilities"]["inference_available"] is False
    population = response.json()["target_capabilities"]["population_cluster"]
    assert population["inference_reason_code"] == "ACTIVE_MODEL_LOAD_FAILED"
    assert "RuntimeError" in population["inference_reason"]
    assert "Model unavailable" not in population["inference_reason"]


def test_readiness_reports_target_training_and_inference_separately(
    client,
    monkeypatch,
):
    import main

    monkeypatch.setattr(main.kependudukan, "load_model", lambda: (object(), {}))
    response = client.get("/ready")

    assert response.status_code == 200
    payload = response.json()
    assert payload["target_capabilities"]["population_cluster"]["training"] is True
    assert payload["target_capabilities"]["population_cluster"]["inference"] is True
    assert isinstance(
        payload["target_capabilities"]["population_forecast"]["training_reasons"],
        list,
    )
    assert payload["capabilities"]["service_available"] is True


def test_health_training_rejects_patient_record_identifiers(
    client,
    monkeypatch,
):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    for field in ("no_rm", "medical-record-number", "patient_id"):
        response = client.post(
            "/api/ml/kesehatan/train-clusters",
            json={
                "job_uuid": "22222222-2222-4222-8222-222222222222",
                "rows": [
                    {
                        field: "fixture-value",
                        "jumlah_faskes": 12,
                        "jumlah_tenaga_medis": 240,
                    }
                ],
            },
            headers={"X-ML-API-Key": TEST_API_KEY},
        )
        assert response.status_code == 422
        assert response.json()["detail"]["code"] == "PII_NOT_ALLOWED"


def test_readiness_does_not_require_api_key(
    client,
    monkeypatch,
):
    import main

    monkeypatch.delenv("ML_SERVICE_API_KEY", raising=False)
    monkeypatch.setattr(
        main.kependudukan,
        "load_model",
        lambda: (object(), {}),
    )

    response = client.get("/ready")

    assert response.status_code == 200
    assert "models" in response.json()
