import csv
import hashlib
import json

import pytest
from fastapi.testclient import TestClient

from consolidation.reconcile_datasets import RAW_DIR, run_all
from main import app
from routers._region_utils import ACEH_REGENCIES

TEST_API_KEY = "test-ml-api-key"
HEADERS = {"X-ML-API-Key": TEST_API_KEY}


@pytest.fixture
def client():
    return TestClient(app)


def test_consolidation_reconciliation_outputs_and_contracts(client, monkeypatch, tmp_path):
    if not (RAW_DIR / "kependudukan" / "bps-kependudukan-2024.csv").is_file():
        pytest.skip("Official raw datasets are excluded on fresh clones; covered by synthetic fresh-clone test.")
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)

    manifest = run_all(out_dir=tmp_path)
    assert manifest["raw_root_mutated"] is False

    # 1. Kependudukan cluster 2024: 23 regions, integer jiwa, verified checksum, VALID in validator
    pop_csv = tmp_path / "kependudukan" / "kependudukan_cluster_2024.csv"
    assert pop_csv.is_file()
    rows = list(csv.DictReader(pop_csv.open("r", encoding="utf-8")))
    assert len(rows) == 23
    assert rows[0]["kode_wilayah"] == "1101"
    assert rows[0]["jumlah_penduduk"] == "98633"

    expected_sha = hashlib.sha256(pop_csv.read_bytes()).hexdigest()
    assert manifest["targets"]["kependudukan_cluster"]["checksum"] == expected_sha

    res_pop = client.post(
        "/api/ml/datasets/validate",
        json={
            "sector": "kependudukan",
            "target_slug": "population_cluster",
            "csv_content": pop_csv.read_text(encoding="utf-8"),
            "source_organization": "BPS Provinsi Aceh",
            "source_verified": True,
        },
        headers=HEADERS,
    )
    assert res_pop.status_code == 200
    assert res_pop.json()["data"]["dataset_status"] == "VALID"
    assert res_pop.json()["data"]["trainable"] is True

    # 2. Population forecast (SARIMAX) does NOT interpolate or emit fake training CSV
    sarimax_audit = json.loads((tmp_path / "kependudukan" / "population_forecast_reconciliation_audit.json").read_text(encoding="utf-8"))
    assert sarimax_audit["readiness_status"] == "INSUFFICIENT_DATA"
    assert sarimax_audit["stale_2023_regions_count"] > 0
    assert len(sarimax_audit["malformed_density_spaces"]) >= 1
    assert sarimax_audit["scale_10x_growth_count"] > 0
    assert not (tmp_path / "kependudukan" / "population_forecast_reconciled.csv").exists()

    # 3. Pendidikan quarantines 70 truncated student records instead of guessing trailing zeros
    quar_csv = tmp_path / "pendidikan" / "pendidikan_quarantined_murid_truncated.csv"
    quar_rows = list(csv.DictReader(quar_csv.open("r", encoding="utf-8")))
    assert len(quar_rows) == 70
    assert any(r["raw_kemendagri_code"] == "11.1" and r["bps_kode_wilayah"] == "1102" for r in quar_rows)
    edu_meta = json.loads((tmp_path / "pendidikan" / "pendidikan_reconciled_2019_2024.metadata.json").read_text(encoding="utf-8"))
    assert edu_meta["source_verified"] is False
    assert edu_meta["readiness_status"] == "NEEDS_REVIEW"

    # 4. Pertanian stays INVALID / INSUFFICIENT_DATA with 1 numeric feature, no dummy features
    agri_csv = tmp_path / "pertanian" / "pertanian_produksi_padi_2018_2024.csv"
    res_agri = client.post(
        "/api/ml/datasets/validate",
        json={
            "sector": "pertanian",
            "target_slug": "agriculture_region_cluster",
            "csv_content": agri_csv.read_text(encoding="utf-8"),
            "source_organization": "BPS Aceh",
            "source_verified": False,
        },
        headers=HEADERS,
    )
    assert res_agri.status_code == 200
    assert res_agri.json()["data"]["dataset_status"] == "INVALID"
    assert any(a["type"] == "insufficient_complete_numeric_features" for a in res_agri.json()["data"]["anomalies"])

    # 5. Kesehatan reconciles all 138 rows (23 regions x 6 years including 1112 typo), stays NEEDS_REVIEW while unverified
    health_csv = tmp_path / "kesehatan" / "kesehatan_rs_nakes_2018_2023.csv"
    health_rows = list(csv.DictReader(health_csv.open("r", encoding="utf-8")))
    assert len(health_rows) == 138
    assert len({r["kode_wilayah"] for r in health_rows}) == 23
    res_health = client.post(
        "/api/ml/datasets/validate",
        json={
            "sector": "kesehatan",
            "target_slug": "health_region_cluster",
            "csv_content": health_csv.read_text(encoding="utf-8"),
            "source_organization": "BPS / Dinkes Aceh",
            "source_verified": False,
        },
        headers=HEADERS,
    )
    assert res_health.status_code == 200
    h_data = res_health.json()["data"]
    assert h_data["dataset_status"] == "NEEDS_REVIEW"
    assert h_data["trainable"] is False
    assert h_data["data_quality_report"]["source_metadata_completeness"]["source_verified"] is False

    # 6. Kebencanaan stays NO_DATA with zero synthetic dataset
    dis_status = json.loads((tmp_path / "kebencanaan" / "kebencanaan_readiness_status.json").read_text(encoding="utf-8"))
    assert dis_status["readiness_status"] == "NO_DATA"
    assert not (tmp_path / "kebencanaan" / "disaster_risk_training.csv").exists()


def test_consolidation_reconciliation_synthetic_fresh_clone(client, monkeypatch, tmp_path):
    """Ensures reconciliation pipeline remains testable on fresh GitHub clones without data/raw."""
    monkeypatch.setenv("ML_SERVICE_API_KEY", TEST_API_KEY)
    raw_root = tmp_path / "synthetic_raw"
    out_root = tmp_path / "consolidated_out"

    for sector in ("kependudukan", "pendidikan", "pertanian", "kesehatan"):
        (raw_root / sector).mkdir(parents=True, exist_ok=True)

    # Minimal synthetic raw inputs covering all 23 Aceh regions
    regencies = sorted(ACEH_REGENCIES.items())
    with (raw_root / "kependudukan" / "bps-kependudukan-2024.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.writer(f)
        w.writerow(["kode_wilayah", "nama_wilayah", "jumlah_penduduk", "kepadatan_penduduk_per_km2", "laju_pertumbuhan_penduduk_persen"])
        for idx, (code, meta) in enumerate(regencies):
            w.writerow([code, meta["name"], 90000 + idx * 5000, 40.5 + idx * 3.0, 1.1])
    (raw_root / "kependudukan" / "bps-kependudukan-2024.metadata.json").write_text(
        json.dumps({"indikator": {"population": "synthetic_fixture"}}), encoding="utf-8"
    )
    for fname, col, val_fn in [
        ("jumlah-penduduk.csv", "jumlah_penduduk", lambda yr: "95.0" if yr in (2020, 2023) else f"{90 + (yr - 2019)}"),
        ("kepadatan-penduduk.csv", "kepadatan_penduduk_per_km^2", lambda yr: "42 5" if yr == 2021 else "45.2"),
        ("laju-pertumbuhan.csv", "laju_pertumbuhan_penduduk_pertahun", lambda yr: "14,2" if yr == 2022 else "1,2"),
    ]:
        with (raw_root / "kependudukan" / fname).open("w", encoding="utf-8", newline="") as f:
            w = csv.writer(f)
            w.writerow(["bps_kode_provinsi", "bps_nama_provinsi", "bps_kode_kabupaten", "bps_nama_kabupaten", "tahun", col])
            for code, meta in regencies:
                for yr in (2020, 2021, 2022, 2023):
                    w.writerow(["11", "Aceh", code, meta["name"], str(yr), val_fn(yr)])

    for fname in ("jumlah-murid-sekolah-dasar-sd.csv", "jumlah-murid-sekolah-menengah-pertama-smp.csv", "jumlah-murid-sekolah-menengah-atas-sma.csv"):
        with (raw_root / "pendidikan" / fname).open("w", encoding="utf-8", newline="") as f:
            w = csv.writer(f, delimiter=";")
            w.writerow(["kemendagri_kode_kabupaten_kota", "kemendagri_nama_kabupaten_kota", "tahun", "semester", "jumlah_siswa"])
            for idx, (code, meta) in enumerate(regencies):
                val = "12.5" if idx == 0 else str(4000 + idx * 100)
                w.writerow([meta["kemendagri"], meta["name"], "2024", "Ganjil", val])

    with (raw_root / "pendidikan" / "jumlah-guru-sekolah-dasar-sd-berdasarkan-jenis-kelamin.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.writer(f, delimiter=";")
        w.writerow(["kemendagri_kode_kabupaten_ kota", "kemendagri_nama_kabupaten_ kota", "tahun", "semester", "jumlah_guru_sd"])
        for idx, (_, meta) in enumerate(regencies):
            w.writerow([meta["kemendagri"], meta["name"], "2024", "Ganjil", str(300 + idx * 10)])
    for fname, col in [
        ("jumlah-guru-sekolah-menengah-pertama-smp.csv", "jumlah_guru_smp"),
        ("jumlah-guru-sekolah-menengah-atas-sma.csv", "jumlah_guru_sma"),
        ("jumlah-guru-sekolah-menengah-kejuruan-smk.csv", "jumlah_guru_smk"),
        ("jumlah-sekolah-dasar-sd-berdasarkan-status-sekolah.csv", "jumlah_sekolah"),
        ("jumlah-sekolah-menengah-pertama-smp.csv", "smp"),
    ]:
        with (raw_root / "pendidikan" / fname).open("w", encoding="utf-8", newline="") as f:
            w = csv.writer(f, delimiter=";")
            w.writerow(["kemendagri_kode_kabupaten_kota", "kemendagri_nama_kabupaten_kota", "tahun", "semester", col])
            for idx, (_, meta) in enumerate(regencies):
                w.writerow([meta["kemendagri"], meta["name"], "2024", "Ganjil", str(40 + idx * 2)])

    with (raw_root / "pertanian" / "produksi-padi-1.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.writer(f)
        w.writerow(["bps_kode_kabupaten_kota", "bps_nama_kabupaten_kota", "tahun", "produksi_padi"])
        for idx, (code, meta) in enumerate(regencies):
            w.writerow([code, meta["name"], "2024", str(12000 + idx * 500)])

    with (raw_root / "kesehatan" / "jumlah-rumah-sakit.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.writer(f, delimiter=";")
        w.writerow(["bps_kode_kabupaten", "bps_nama_kabupaten", "tahun", "rumah_sakit_umum"])
        for code, meta in regencies:
            for yr in range(2018, 2024):
                w.writerow([code, meta["name"], str(yr), "2"])

    with (raw_root / "kesehatan" / "jumlah-tenaga-kesehatan.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.writer(f, delimiter=";")
        w.writerow(["bps_kode_kabupaten", "bps_nama_kabupaten", "tahun", "tenaga_kesehatan", "jumlah_tenaga_kesehatan"])
        for code, meta in regencies:
            for yr in range(2018, 2024):
                w.writerow([code, meta["name"], str(yr), "perawat", "120"])

    manifest = run_all(raw_dir=raw_root, out_dir=out_root)
    assert manifest["raw_root_mutated"] is False
    assert manifest["targets"]["kependudukan_cluster"]["rows"] == 23
    assert manifest["targets"]["health_region_cluster"]["rows"] == 138
    assert manifest["targets"]["disaster_risk_classification"]["status"] == "NO_DATA"
