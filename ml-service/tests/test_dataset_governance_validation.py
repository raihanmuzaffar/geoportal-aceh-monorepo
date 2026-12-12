import pytest
from fastapi.testclient import TestClient

from main import app
from routers._region_utils import normalize_region_code

TEST_API_KEY = "test-ml-api-key"
HEADERS = {"X-ML-API-Key": TEST_API_KEY}


@pytest.fixture
def client():
    return TestClient(app)


def test_region_normalizer_preserves_strings_and_prevents_bps_kemendagri_collision():
    bps_simeulue = normalize_region_code("1101", region_name="Kabupaten Simeulue")
    assert bps_simeulue["valid"] is True
    assert bps_simeulue["scheme"] == "bps"
    assert bps_simeulue["normalized_code"] == "1101"

    kem_selatan = normalize_region_code("11.01", region_name="Kabupaten Aceh Selatan")
    assert kem_selatan["valid"] is True
    assert kem_selatan["scheme"] == "kemendagri"
    assert kem_selatan["normalized_code"] == "1103"

    # Naive dot-stripping collision (1101 with Aceh Selatan name) must fail
    collision = normalize_region_code("1101", region_name="Kabupaten Aceh Selatan")
    assert collision["valid"] is False
    assert collision["name_mismatch"] is True

    # Excel truncated 11.1 -> 11.10 (Aceh Singkil -> BPS 1102)
    truncated = normalize_region_code("11.1", region_name="Kabupaten Aceh Singkil")
    assert truncated["valid"] is True
    assert truncated["excel_truncated"] is True
    assert truncated["kemendagri_code"] == "11.10"
    assert truncated["normalized_code"] == "1102"

    assert normalize_region_code("9999")["valid"] is False


def test_fastapi_dataset_validation_contracts_and_quality_report(client, monkeypatch):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    # 1. Compatibility contract endpoint
    compat = client.get("/api/ml/datasets/compatibility/pertanian/agriculture_region_cluster", headers=HEADERS)
    assert compat.status_code == 200
    assert compat.json()["data"]["min_complete_numeric"] == 2

    # 2. Empty CSV rejected
    empty_res = client.post(
        "/api/ml/datasets/validate",
        json={"sector": "kependudukan", "csv_content": ""},
        headers=HEADERS,
    )
    assert empty_res.status_code == 422

    # 3. Valid kependudukan CSV with source metadata -> VALID + checksum + outlier check
    valid_csv = (
        "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
        "1101,Simeulue,98633,48,1.56\n"
        "1102,Aceh Singkil,135684,62,1.81\n"
        "1108,Aceh Besar,428254,144,1.39\n"
        "1171,Banda Aceh,265019,4319,1.16\n"
        "1174,Lhokseumawe,200403,1107,1.54\n"
    )
    res_valid = client.post(
        "/api/ml/datasets/validate",
        json={
            "sector": "kependudukan",
            "target_slug": "population_cluster",
            "csv_content": valid_csv,
            "source_organization": "BPS Provinsi Aceh",
        },
        headers=HEADERS,
    )
    assert res_valid.status_code == 200
    body = res_valid.json()["data"]
    assert body["dataset_status"] == "VALID"
    assert body["trainable"] is True
    assert len(body["checksum_sha256"]) == 64
    assert body["data_quality_report"]["total_rows"] == 5
    assert body["data_quality_report"]["outliers"]["kepadatan_penduduk_per_km2"]["count"] == 1  # Banda Aceh reported, never altered

    # Raw CSV endpoint + missing source_organization -> NEEDS_REVIEW
    raw_csv_res = client.post(
        "/api/ml/datasets/validate-csv?sector=kependudukan&target_slug=population_cluster",
        content=valid_csv.encode("utf-8"),
        headers=HEADERS,
    )
    assert raw_csv_res.status_code == 200
    assert raw_csv_res.json()["data"]["dataset_status"] == "NEEDS_REVIEW"
    assert raw_csv_res.json()["data"]["trainable"] is False

    # 4. Duplicate rows + PII value pattern detected without exposing raw value
    pii_dup_csv = (
        "kode_wilayah,nama_wilayah,catatan_kode,jumlah_faskes,jumlah_tenaga_medis\n"
        "1101,Simeulue,1101010101010001,10,200\n"
        "1101,Simeulue,1101010101010001,10,200\n"
        "1102,Aceh Singkil,ok,12,250\n"
        "1103,Aceh Selatan,ok,14,300\n"
        "1106,Aceh Tengah,ok,16,320\n"
        "1171,Banda Aceh,ok,40,1200\n"
    )
    res_pii = client.post(
        "/api/ml/datasets/validate",
        json={
            "sector": "kesehatan",
            "target_slug": "health_region_cluster",
            "csv_content": pii_dup_csv,
            "source_organization": "Dinkes Aceh",
        },
        headers=HEADERS,
    )
    assert res_pii.status_code == 200
    pii_data = res_pii.json()["data"]
    assert pii_data["dataset_status"] == "INVALID"
    assert pii_data["trainable"] is False
    assert pii_data["data_quality_report"]["duplicate_rows"] == 1
    assert pii_data["data_quality_report"]["pii_detection"]["detected"] is True
    assert "catatan_kode" in pii_data["data_quality_report"]["pii_detection"]["flagged_columns"]

    # 5. Single-feature agriculture clustering + missing source -> INVALID
    agri_csv = (
        "kode_wilayah,nama_wilayah,produksi_padi\n"
        "1101,Simeulue,20200\n"
        "1102,Aceh Singkil,18000\n"
        "1103,Aceh Selatan,42000\n"
        "1108,Aceh Besar,82000\n"
        "1111,Aceh Utara,140000\n"
        "1110,Bireuen,95000\n"
    )
    res_agri = client.post(
        "/api/ml/datasets/validate",
        json={"sector": "pertanian", "target_slug": "agriculture_region_cluster", "csv_content": agri_csv},
        headers=HEADERS,
    )
    assert res_agri.status_code == 200
    assert res_agri.json()["data"]["dataset_status"] == "INVALID"
    assert any(a["type"] == "insufficient_complete_numeric_features" for a in res_agri.json()["data"]["anomalies"])

    # 6. SARIMAX period gap check
    sarimax_gap_csv = (
        "kode_wilayah,nama_wilayah,tahun,jumlah_penduduk\n"
        "1101,Simeulue,2018,90000\n"
        "1101,Simeulue,2019,91000\n"
        "1101,Simeulue,2021,93000\n"
        "1101,Simeulue,2022,94000\n"
        "1101,Simeulue,2023,95000\n"
        "1101,Simeulue,2024,96000\n"
    )
    res_gap = client.post(
        "/api/ml/datasets/validate",
        json={
            "sector": "kependudukan",
            "target_slug": "population_forecast",
            "csv_content": sarimax_gap_csv,
            "source_organization": "BPS Provinsi Aceh",
        },
        headers=HEADERS,
    )
    assert res_gap.status_code == 200
    assert res_gap.json()["data"]["dataset_status"] == "INVALID"
    assert res_gap.json()["data"]["eligibility_status"] == "INSUFFICIENT_DATA"
    assert any(a["type"] == "period_gaps" for a in res_gap.json()["data"]["anomalies"])


def test_dictionaries_and_curated_eligibility_matrix(client, monkeypatch):
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    res = client.get("/api/ml/datasets/dictionaries", headers=HEADERS)
    assert res.status_code == 200
    payload = res.json()["data"]
    assert payload["eligibility_statuses"] == [
        "READY_FOR_REVIEW",
        "APPROVED_FOR_TRAINING",
        "NEEDS_REVIEW",
        "INSUFFICIENT_DATA",
        "NO_DATA",
        "INVALID",
        "BLOCKED",
    ]
    targets = {item["target_slug"]: item for item in payload["targets"]}
    assert set(targets.keys()) == {
        "population_cluster",
        "population_forecast",
        "education_indicator_rf",
        "agriculture_region_cluster",
        "health_region_cluster",
        "disaster_risk_classification",
    }

    expected_curated_status = {
        "population_cluster": "READY_FOR_REVIEW",
        "population_forecast": "INSUFFICIENT_DATA",
        "education_indicator_rf": "NEEDS_REVIEW",
        "agriculture_region_cluster": "INSUFFICIENT_DATA",
        "health_region_cluster": "NEEDS_REVIEW",
        "disaster_risk_classification": "NO_DATA",
    }
    required_feature_keys = {
        "feature_name",
        "sector",
        "definition",
        "unit",
        "dtype",
        "source",
        "period",
        "geographic_level",
        "transform_formula",
        "missing_value_policy",
        "validation_bounds",
        "verification_status",
    }
    for slug, status in expected_curated_status.items():
        entry = targets[slug]
        assert entry["target_dictionary"]["eligibility_status"] == status
        assert len(entry["feature_dictionary"]) >= 2
        for feat in entry["feature_dictionary"]:
            assert required_feature_keys.issubset(set(feat.keys()))

    compat = client.get(
        "/api/ml/datasets/compatibility/kependudukan/population_cluster",
        headers=HEADERS,
    )
    assert compat.status_code == 200
    assert compat.json()["data"]["curated_eligibility"] == "READY_FOR_REVIEW"
    assert len(compat.json()["data"]["feature_dictionary"]) == 3

    # Verify PII validation returns BLOCKED eligibility_status
    pii_res = client.post(
        "/api/ml/datasets/validate",
        json={
            "sector": "kependudukan",
            "target_slug": "population_cluster",
            "csv_content": (
                "kode_wilayah,nama_wilayah,nik_kepala,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
                "1101,Simeulue,1101010101010001,98633,48,1.56\n"
                "1102,Aceh Singkil,1102010101010002,135684,62,1.81\n"
                "1171,Banda Aceh,1171010101010003,265111,4319,1.16\n"
                "1174,Lhokseumawe,1174010101010004,200422,1107,1.54\n"
            ),
            "source_organization": "Disdukcapil",
        },
        headers=HEADERS,
    )
    assert pii_res.status_code == 200
    assert pii_res.json()["data"]["eligibility_status"] == "BLOCKED"
