import csv
import hashlib
import io
import math
import re
from statistics import mean
from typing import Any, Optional

from fastapi import APIRouter, HTTPException, Request
from pydantic import BaseModel

from routers._region_utils import normalize_region_code
from security import FORBIDDEN_PII_KEYS

router = APIRouter()

CANONICAL_CONTRACTS: dict[str, dict[str, Any]] = {
    "kependudukan:population_cluster": {
        "sector": "kependudukan",
        "target": "population_cluster",
        "algorithm": "K-Means",
        "required_columns": [
            "kode_wilayah",
            "nama_wilayah",
            "jumlah_penduduk",
            "kepadatan_penduduk_per_km2",
            "laju_pertumbuhan_penduduk_persen",
        ],
        "numeric_columns": [
            "jumlah_penduduk",
            "kepadatan_penduduk_per_km2",
            "laju_pertumbuhan_penduduk_persen",
        ],
        "non_negative_columns": ["jumlah_penduduk", "kepadatan_penduduk_per_km2"],
        "region_column": "kode_wilayah",
        "name_column": "nama_wilayah",
        "min_rows": 4,
        "min_complete_numeric": 3,
    },
    "kependudukan:population_forecast": {
        "sector": "kependudukan",
        "target": "population_forecast",
        "algorithm": "SARIMAX",
        "required_columns": ["kode_wilayah", "nama_wilayah", "tahun", "jumlah_penduduk"],
        "numeric_columns": [
            "tahun",
            "jumlah_penduduk",
            "jumlah_kelahiran",
            "jumlah_kematian",
            "migrasi_masuk",
            "migrasi_keluar",
            "kepadatan_penduduk_per_km2",
            "laju_pertumbuhan_penduduk_persen",
        ],
        "non_negative_columns": ["tahun", "jumlah_penduduk"],
        "region_column": "kode_wilayah",
        "name_column": "nama_wilayah",
        "year_column": "tahun",
        "min_rows": 6,
        "min_consecutive_years": 6,
    },
    "pendidikan:education_indicator_rf": {
        "sector": "pendidikan",
        "target": "education_indicator_rf",
        "algorithm": "RandomForestRegressor / RandomForestClassifier",
        "required_columns": ["kode_wilayah", "nama_wilayah"],
        "target_any_of": [
            "rasio_murid_guru",
            "rata_rata_lama_sekolah",
            "kategori_kondisi_pendidikan",
            "kategori_distribusi_sekolah",
        ],
        "at_least_one_column": [
            "jumlah_murid_sd",
            "jumlah_murid_smp",
            "jumlah_murid_sma",
            "jumlah_sekolah_sd",
            "jumlah_sekolah_smp",
            "jumlah_sekolah_sma",
            "jumlah_sekolah",
            "jumlah_guru",
            "persen_ruang_baik",
        ],
        "numeric_columns": [
            "jumlah_murid_sd",
            "jumlah_murid_smp",
            "jumlah_murid_sma",
            "jumlah_sekolah_sd",
            "jumlah_sekolah_smp",
            "jumlah_sekolah_sma",
            "jumlah_sekolah",
            "jumlah_guru",
            "rasio_murid_guru",
            "persen_ruang_baik",
            "rata_rata_lama_sekolah",
            "tahun",
        ],
        "non_negative_columns": [
            "jumlah_murid_sd",
            "jumlah_murid_smp",
            "jumlah_murid_sma",
            "jumlah_sekolah",
            "jumlah_guru",
            "persen_ruang_baik",
            "rasio_murid_guru",
            "rata_rata_lama_sekolah",
        ],
        "region_column": "kode_wilayah",
        "name_column": "nama_wilayah",
        "min_rows": 8,
    },
    "pertanian:agriculture_region_cluster": {
        "sector": "pertanian",
        "target": "agriculture_region_cluster",
        "algorithm": "K-Means Clustering",
        "required_columns": ["kode_wilayah", "nama_wilayah"],
        "numeric_columns": [
            "luas_tanam_ha",
            "luas_panen_ha",
            "luas_ha",
            "produksi_ton",
            "produksi_padi",
            "produktivitas",
            "curah_hujan_mm",
            "suhu_c",
            "tahun",
        ],
        "non_negative_columns": [
            "luas_tanam_ha",
            "luas_panen_ha",
            "luas_ha",
            "produksi_ton",
            "produksi_padi",
            "produktivitas",
            "curah_hujan_mm",
        ],
        "region_column": "kode_wilayah",
        "name_column": "nama_wilayah",
        "min_rows": 6,
        "min_complete_numeric": 2,
    },
    "kesehatan:health_region_cluster": {
        "sector": "kesehatan",
        "target": "health_region_cluster",
        "algorithm": "K-Means",
        "required_columns": ["kode_wilayah", "nama_wilayah"],
        "at_least_one_column": [
            "jumlah_kasus_penyakit",
            "jumlah_faskes",
            "jumlah_rumah_sakit",
            "jumlah_tenaga_medis",
            "rasio_tenaga_medis_per_1000",
            "rasio_faskes_per_10000",
            "indeks_sanitasi",
            "cakupan_kia",
            "jumlah_penduduk",
        ],
        "numeric_columns": [
            "jumlah_kasus_penyakit",
            "jumlah_faskes",
            "jumlah_rumah_sakit",
            "jumlah_tenaga_medis",
            "rasio_tenaga_medis_per_1000",
            "rasio_faskes_per_10000",
            "indeks_sanitasi",
            "cakupan_kia",
            "jumlah_penduduk",
            "tahun",
        ],
        "non_negative_columns": [
            "jumlah_kasus_penyakit",
            "jumlah_faskes",
            "jumlah_rumah_sakit",
            "jumlah_tenaga_medis",
            "rasio_tenaga_medis_per_1000",
            "rasio_faskes_per_10000",
            "indeks_sanitasi",
            "cakupan_kia",
            "jumlah_penduduk",
        ],
        "region_column": "kode_wilayah",
        "name_column": "nama_wilayah",
        "min_rows": 6,
        "min_complete_numeric": 2,
    },
    "kebencanaan:disaster_risk_classification": {
        "sector": "kebencanaan",
        "target": "disaster_risk_classification",
        "algorithm": "RandomForestClassifier",
        "required_columns": ["latitude", "longitude", "jenis_bencana"],
        "target_any_of": ["kategori_risiko", "tingkat_risiko", "risk_level"],
        "numeric_columns": [
            "latitude",
            "longitude",
            "elevasi_m",
            "kemiringan_lereng_deg",
            "curah_hujan_mm",
            "jarak_sungai_km",
            "frekuensi_historis",
            "bulan",
        ],
        "non_negative_columns": [
            "kemiringan_lereng_deg",
            "curah_hujan_mm",
            "jarak_sungai_km",
            "frekuensi_historis",
            "bulan",
        ],
        "forbidden_leakage_columns": [
            "korban_jiwa",
            "pengungsi",
            "warga_terdampak",
            "kerugian_rp",
        ],
        "region_column": "kode_wilayah",
        "name_column": "nama_wilayah",
        "min_rows": 10,
    },
}

DEFAULT_TARGET_BY_SECTOR = {
    "kependudukan": "population_cluster",
    "pendidikan": "education_indicator_rf",
    "pertanian": "agriculture_region_cluster",
    "kesehatan": "health_region_cluster",
    "kebencanaan": "disaster_risk_classification",
}

TRAINING_ELIGIBILITY_STATUSES = (
    "READY_FOR_REVIEW",
    "APPROVED_FOR_TRAINING",
    "NEEDS_REVIEW",
    "INSUFFICIENT_DATA",
    "NO_DATA",
    "INVALID",
    "BLOCKED",
)

FEATURE_DICTIONARY: dict[str, list[dict[str, Any]]] = {
    "population_cluster": [
        {
            "feature_name": "jumlah_penduduk",
            "sector": "kependudukan",
            "definition": "Jumlah total penduduk proyeksi tahunan pada wilayah kabupaten/kota Aceh.",
            "unit": "jiwa",
            "dtype": "int64 / float64",
            "source": "BPS Provinsi Aceh (WebAPI var_id 573 & DDA 2024)",
            "period": "2024",
            "geographic_level": "regency",
            "transform_formula": "x_ribu * 1000 apabila unit asal ribuan; terverifikasi langsung dalam jiwa terhadap BPS var_id 573",
            "missing_value_policy": "strict_reject_missing_no_imputation",
            "validation_bounds": {"min": 1000, "max": 5000000},
            "verification_status": "verified",
        },
        {
            "feature_name": "kepadatan_penduduk_per_km2",
            "sector": "kependudukan",
            "definition": "Rasio jumlah penduduk terhadap luas wilayah administratif kabupaten/kota.",
            "unit": "jiwa/km2",
            "dtype": "float64",
            "source": "BPS Provinsi Aceh (WebAPI var_id 55 & DDA 2024)",
            "period": "2024",
            "geographic_level": "regency",
            "transform_formula": "langsung dalam jiwa/km2 tanpa pembulatan ulang",
            "missing_value_policy": "strict_reject_missing_no_imputation",
            "validation_bounds": {"min": 1, "max": 50000},
            "verification_status": "verified",
        },
        {
            "feature_name": "laju_pertumbuhan_penduduk_persen",
            "sector": "kependudukan",
            "definition": "Laju pertumbuhan penduduk tahunan kabupaten/kota dalam satuan persen.",
            "unit": "persen",
            "dtype": "float64",
            "source": "BPS Provinsi Aceh (WebAPI var_id 600 & DDA 2024)",
            "period": "2024",
            "geographic_level": "regency",
            "transform_formula": "nilai persentase desimal; deteksi dan tolak anomali skala 10x",
            "missing_value_policy": "strict_reject_missing_no_imputation",
            "validation_bounds": {"min": -10.0, "max": 20.0},
            "verification_status": "verified",
        },
    ],
    "population_forecast": [
        {
            "feature_name": "jumlah_penduduk",
            "sector": "kependudukan",
            "definition": "Deret waktu jumlah penduduk tahunan per kabupaten/kota Aceh.",
            "unit": "jiwa (anomali satuan ribu pada 2020-2024)",
            "dtype": "float64",
            "source": "BPS Provinsi Aceh (historis 2018-2024 belum terekonsiliasi)",
            "period": "2018-2024",
            "geographic_level": "regency",
            "transform_formula": "wajib standarisasi ke jiwa penuh dan koreksi break SP2010 vs SP2020 sebelum training",
            "missing_value_policy": "strict_reject_if_unit_or_year_break_unresolved",
            "validation_bounds": {"min": 1000, "max": 5000000},
            "verification_status": "insufficient_data",
        },
        {
            "feature_name": "kepadatan_penduduk_per_km2",
            "sector": "kependudukan",
            "definition": "Kepadatan penduduk tahunan per kabupaten/kota.",
            "unit": "jiwa/km2",
            "dtype": "float64",
            "source": "BPS Provinsi Aceh (mengandung duplikasi 2020=2023 dan outlier format 2020)",
            "period": "2018-2024",
            "geographic_level": "regency",
            "transform_formula": "parsing ribuan wajib tervalidasi terhadap jumlah_penduduk / luas_km2",
            "missing_value_policy": "strict_reject_on_year_duplication",
            "validation_bounds": {"min": 1, "max": 50000},
            "verification_status": "insufficient_data",
        },
        {
            "feature_name": "laju_pertumbuhan_penduduk_persen",
            "sector": "kependudukan",
            "definition": "Laju pertumbuhan penduduk tahunan kabupaten/kota.",
            "unit": "persen",
            "dtype": "float64",
            "source": "BPS Provinsi Aceh (anomali koma desimal hilang pada sebagian arsip 2023-2024)",
            "period": "2018-2024",
            "geographic_level": "regency",
            "transform_formula": "persentase pertumbuhan tahunan dengan konsistensi tanda dan magnitudo",
            "missing_value_policy": "strict_reject_on_scale_anomaly",
            "validation_bounds": {"min": -10.0, "max": 20.0},
            "verification_status": "insufficient_data",
        },
    ],
    "education_indicator_rf": [
        {
            "feature_name": "jumlah_sekolah_sd",
            "sector": "pendidikan",
            "definition": "Jumlah sekolah dasar per kabupaten/kota Aceh.",
            "unit": "unit sekolah",
            "dtype": "int64",
            "source": "BPS Provinsi Aceh / Kemendikdasmen Dapodik",
            "period": "2018-2024 (kecuali 2023)",
            "geographic_level": "regency",
            "transform_formula": "agregat negeri + swasta; tanpa imputasi dummy",
            "missing_value_policy": "exclude_incomplete_row_no_zero_fill",
            "validation_bounds": {"min": 0, "max": 5000},
            "verification_status": "verified",
        },
        {
            "feature_name": "jumlah_guru_sd",
            "sector": "pendidikan",
            "definition": "Jumlah guru sekolah dasar per kabupaten/kota Aceh.",
            "unit": "orang",
            "dtype": "int64",
            "source": "BPS Provinsi Aceh / Kemendikdasmen Dapodik",
            "period": "2018-2024 (kecuali 2023)",
            "geographic_level": "regency",
            "transform_formula": "jumlah guru aktif pada jenjang SD",
            "missing_value_policy": "exclude_incomplete_row_no_zero_fill",
            "validation_bounds": {"min": 0, "max": 50000},
            "verification_status": "verified",
        },
        {
            "feature_name": "jumlah_murid_sd",
            "sector": "pendidikan",
            "definition": "Jumlah peserta didik sekolah dasar (15 baris terpotong digit dikarantina).",
            "unit": "orang",
            "dtype": "float64",
            "source": "BPS Provinsi Aceh (sebagian sel terpotong di PDF 2018-2024)",
            "period": "2018-2024 (kecuali 2023)",
            "geographic_level": "regency",
            "transform_formula": "dibiarkan NULL apabila terpotong (< jumlah_guru * 2) agar tidak mencemari fitur",
            "missing_value_policy": "quarantine_truncated_do_not_guess",
            "validation_bounds": {"min": 100, "max": 500000},
            "verification_status": "needs_review",
        },
        {
            "feature_name": "rasio_murid_guru_sd_smp_sma",
            "sector": "pendidikan",
            "definition": "Rasio total murid terhadap total guru pada jenjang SD+SMP+SMA yang lengkap.",
            "unit": "rasio (murid/guru)",
            "dtype": "float64",
            "source": "Turunan tervalidasi dari kolom murid dan guru lengkap",
            "period": "2018-2024",
            "geographic_level": "regency",
            "transform_formula": "sum(murid_sd,smp,sma) / sum(guru_sd,smp,sma) bila semua jenjang valid",
            "missing_value_policy": "null_if_any_component_quarantined",
            "validation_bounds": {"min": 1.0, "max": 100.0},
            "verification_status": "needs_review",
        },
    ],
    "agriculture_region_cluster": [
        {
            "feature_name": "produksi_ton",
            "sector": "pertanian",
            "definition": "Total produksi komoditas perkebunan rakyat per kabupaten/kota Aceh.",
            "unit": "ton",
            "dtype": "float64",
            "source": "BPS Provinsi Aceh Statistik Perkebunan 2018-2024",
            "period": "2018-2024",
            "geographic_level": "regency",
            "transform_formula": "agregat tahunan ton per kabupaten/kota",
            "missing_value_policy": "strict_reject_missing_no_imputation",
            "validation_bounds": {"min": 0, "max": 5000000},
            "verification_status": "verified",
        },
        {
            "feature_name": "luas_panen_ha",
            "sector": "pertanian",
            "definition": "Luas panen komoditas atau tanaman pangan per kabupaten/kota (belum tersedia multi-komoditas).",
            "unit": "hektar",
            "dtype": "float64",
            "source": "BPS KSA / Dinas Pertanian & Perkebunan Aceh (belum lengkap)",
            "period": "belum lengkap",
            "geographic_level": "regency",
            "transform_formula": "dibutuhkan minimal >= 2 fitur numerik lengkap untuk K-Means multivariat",
            "missing_value_policy": "strict_require_minimum_two_numeric_features",
            "validation_bounds": {"min": 0, "max": 2000000},
            "verification_status": "insufficient_data",
        },
    ],
    "health_region_cluster": [
        {
            "feature_name": "jumlah_faskes",
            "sector": "kesehatan",
            "definition": "Jumlah rumah sakit umum/khusus dan fasilitas kesehatan per kabupaten/kota Aceh.",
            "unit": "unit faskes",
            "dtype": "int64",
            "source": "BPS Provinsi Aceh / Dinas Kesehatan Aceh",
            "period": "2018-2023",
            "geographic_level": "regency",
            "transform_formula": "total faskes RS dan puskesmas terverifikasi",
            "missing_value_policy": "exclude_incomplete_row_no_zero_fill",
            "validation_bounds": {"min": 0, "max": 500},
            "verification_status": "verified",
        },
        {
            "feature_name": "jumlah_puskesmas",
            "sector": "kesehatan",
            "definition": "Jumlah puskesmas per kabupaten/kota Aceh.",
            "unit": "unit puskesmas",
            "dtype": "int64",
            "source": "BPS Provinsi Aceh / Profil Kesehatan Aceh",
            "period": "2018-2023",
            "geographic_level": "regency",
            "transform_formula": "agregat rawat inap + non rawat inap",
            "missing_value_policy": "exclude_incomplete_row_no_zero_fill",
            "validation_bounds": {"min": 0, "max": 200},
            "verification_status": "verified",
        },
        {
            "feature_name": "jumlah_tenaga_medis",
            "sector": "kesehatan",
            "definition": "Total tenaga kesehatan (dokter spesialis, dokter umum, perawat, bidan, farmasi, ahli gizi).",
            "unit": "orang",
            "dtype": "int64",
            "source": "BPS Provinsi Aceh (terpengaruh perubahan taksonomi KKI 2022-2023 pada kolom dokter umum)",
            "period": "2018-2023",
            "geographic_level": "regency",
            "transform_formula": "penjumlahan kategori tenaga kesehatan yang terdokumentasi per periode",
            "missing_value_policy": "preserve_null_on_taxonomy_shift",
            "validation_bounds": {"min": 0, "max": 50000},
            "verification_status": "needs_review",
        },
    ],
    "disaster_risk_classification": [
        {
            "feature_name": "latitude",
            "sector": "kebencanaan",
            "definition": "Koordinat lintang titik kejadian bencana Aceh (WGS84).",
            "unit": "derajat desimal (WGS84)",
            "dtype": "float64",
            "source": "BPBA Aceh / DIBI BNPB (belum diakuisisi)",
            "period": "belum tersedia",
            "geographic_level": "event_point",
            "transform_formula": "validasi batas geografis Aceh (-0.5..6.5 LU)",
            "missing_value_policy": "strict_reject_missing_coordinates",
            "validation_bounds": {"min": -0.5, "max": 6.5},
            "verification_status": "no_data",
        },
        {
            "feature_name": "longitude",
            "sector": "kebencanaan",
            "definition": "Koordinat bujur titik kejadian bencana Aceh (WGS84).",
            "unit": "derajat desimal (WGS84)",
            "dtype": "float64",
            "source": "BPBA Aceh / DIBI BNPB (belum diakuisisi)",
            "period": "belum tersedia",
            "geographic_level": "event_point",
            "transform_formula": "validasi batas geografis Aceh (94.0..99.5 BT)",
            "missing_value_policy": "strict_reject_missing_coordinates",
            "validation_bounds": {"min": 94.0, "max": 99.5},
            "verification_status": "no_data",
        },
        {
            "feature_name": "jenis_bencana",
            "sector": "kebencanaan",
            "definition": "Klasifikasi jenis bencana hidrometeorologi/geologi sebelum kejadian.",
            "unit": "kategori",
            "dtype": "string",
            "source": "BPBA Aceh / DIBI BNPB (belum diakuisisi)",
            "period": "belum tersedia",
            "geographic_level": "event_point",
            "transform_formula": "one-hot encoding terarah di pipeline; blokir fitur dampak pasca-kejadian",
            "missing_value_policy": "strict_reject_missing",
            "validation_bounds": None,
            "verification_status": "no_data",
        },
    ],
}

TARGET_DICTIONARY: dict[str, dict[str, Any]] = {
    "population_cluster": {
        "target_slug": "population_cluster",
        "sector": "kependudukan",
        "algorithm": "K-Means",
        "definition": "Segmentasi profil kependudukan 23 kabupaten/kota Aceh berdasarkan jumlah, kepadatan, dan laju pertumbuhan penduduk.",
        "target_type": "unsupervised_cluster",
        "unit": "cluster_id & profil risiko kepadatan",
        "label_source": "Pembentukan klaster K-Means pada fitur terstandarisasi (tanpa label supervisi)",
        "calculation_methodology": "StandardScaler + KMeans(n_clusters=3..6) dengan evaluasi silhouette_score dan davies_bouldin_score",
        "period": "2024",
        "validation_criteria": "Minimal 4 baris lengkap tanpa missing pada 3 fitur numerik serta sumber resmi terverifikasi",
        "eligibility_status": "READY_FOR_REVIEW",
        "curated_summary": "23 baris kabupaten/kota Aceh lengkap tahun 2024, terverifikasi BPS WebAPI (573/55/600), siap review/approval.",
    },
    "population_forecast": {
        "target_slug": "population_forecast",
        "sector": "kependudukan",
        "algorithm": "SARIMAX",
        "definition": "Proyeksi deret waktu jumlah penduduk tahunan per kabupaten/kota Aceh.",
        "target_type": "time_series_forecast",
        "unit": "jiwa",
        "label_source": "Seri historis jumlah_penduduk tahunan BPS Aceh",
        "calculation_methodology": "SARIMAX univariat/eksogen per kode_wilayah dengan uji walk-forward RMSE/MAE/MAPE",
        "period": "2018-2024 (belum terstandarisasi)",
        "validation_criteria": "Minimal 6 tahun berurutan tanpa celah, tanpa duplikasi tahun, dan satuan jiwa seragam",
        "eligibility_status": "INSUFFICIENT_DATA",
        "curated_summary": "Diblokir karena duplikasi 2020=2023, pergeseran basis SP2010 vs SP2020, perbedaan satuan ribu vs jiwa, dan anomali skala 10x laju pertumbuhan.",
    },
    "education_indicator_rf": {
        "target_slug": "education_indicator_rf",
        "sector": "pendidikan",
        "algorithm": "RandomForestRegressor / RandomForestClassifier",
        "definition": "Indikator kinerja rasio murid-guru dan kondisi layanan pendidikan kabupaten/kota.",
        "target_type": "supervised_regression_or_classification",
        "unit": "rasio (murid/guru) atau kategori kondisi",
        "label_source": "Kolom target kanonik terhitung atau terlabel resmi pada dataset pendidikan",
        "calculation_methodology": "RandomForest dengan cross-validation 5-fold dan penghapusan baris label NULL",
        "period": "2018-2024 (kecuali 2023)",
        "validation_criteria": "Kolom target terisi penuh, tanpa digit terpotong hasil ekstraksi PDF, dan minimum observasi terpenuhi",
        "eligibility_status": "NEEDS_REVIEW",
        "curated_summary": "70 nilai murid terpotong di 253 baris dikarantina menjadi NULL (63 rasio kosong); menunggu pemulihan angka resmi Dapodik/BPS.",
    },
    "agriculture_region_cluster": {
        "target_slug": "agriculture_region_cluster",
        "sector": "pertanian",
        "algorithm": "K-Means",
        "definition": "Klasterisasi produktivitas dan kapasitas pertanian/perkebunan kabupaten/kota Aceh.",
        "target_type": "unsupervised_cluster",
        "unit": "cluster_id",
        "label_source": "Pembentukan klaster K-Means pada >= 2 fitur numerik lengkap",
        "calculation_methodology": "StandardScaler + KMeans pada fitur produksi dan luas panen/tanam tanpa zero-filling",
        "period": "2018-2024 (hanya 1 fitur numerik)",
        "validation_criteria": "Minimal 2 fitur numerik lengkap dan >= 6 baris kabupaten/kota",
        "eligibility_status": "INSUFFICIENT_DATA",
        "curated_summary": "Hanya memiliki 1 fitur numerik lengkap (produksi_ton); luas_panen_ha/luas_tanam_ha belum terakuisisi sehingga gagal kontrak multivariat.",
    },
    "health_region_cluster": {
        "target_slug": "health_region_cluster",
        "sector": "kesehatan",
        "algorithm": "K-Means",
        "definition": "Klasterisasi profil fasilitas dan tenaga kesehatan kabupaten/kota Aceh.",
        "target_type": "unsupervised_cluster",
        "unit": "cluster_id",
        "label_source": "Pembentukan klaster K-Means pada indikator faskes dan tenaga medis",
        "calculation_methodology": "StandardScaler + KMeans pada data periode konsisten tanpa pengisian nol palsu",
        "period": "2018-2023",
        "validation_criteria": "Skema konsisten antar tahun tanpa patahan taksonomi tenaga medis",
        "eligibility_status": "NEEDS_REVIEW",
        "curated_summary": "46 baris periode 2022-2023 kehilangan nakes_dokter_umum akibat pergeseran taksonomi KKI/BPS; memerlukan konfirmasi/harmonisasi Dinkes Aceh.",
    },
    "disaster_risk_classification": {
        "target_slug": "disaster_risk_classification",
        "sector": "kebencanaan",
        "algorithm": "RandomForestClassifier",
        "definition": "Klasifikasi tingkat risiko bencana berbasis koordinat spasial dan faktor pra-kejadian.",
        "target_type": "supervised_classification",
        "unit": "kategori_risiko (rendah/sedang/tinggi)",
        "label_source": "Label resmi kelas risiko BPBA/DIBI BNPB (>= 2 kelas, >= 2 observasi/kelas)",
        "calculation_methodology": "RandomForestClassifier tervalidasi dengan pemblokiran kolom dampak pasca-kejadian",
        "period": "belum tersedia",
        "validation_criteria": "Minimal 10 kejadian berkoordinat WGS84 valid dalam batas Aceh, >= 2 kelas label, dan nol kolom leakage",
        "eligibility_status": "NO_DATA",
        "curated_summary": "Belum ada file historis kejadian bencana yang diakuisisi dan tervalidasi untuk wilayah Aceh.",
    },
}


def _compute_eligibility_status(dataset_status: str, anomalies: list[dict[str, Any]]) -> str:
    anomaly_types = {str(a.get("type", "")) for a in anomalies}
    if "pii_not_allowed" in anomaly_types:
        return "BLOCKED"
    if dataset_status == "VALID":
        return "READY_FOR_REVIEW"
    if dataset_status == "NEEDS_REVIEW":
        return "NEEDS_REVIEW"
    if anomaly_types.intersection({"insufficient_observations", "period_gaps", "insufficient_complete_numeric_features"}):
        return "INSUFFICIENT_DATA"
    return "INVALID"


NIK_KK_PATTERN = re.compile(r"^\d{16}$")


class DatasetValidateRequest(BaseModel):
    sector: str
    target_slug: Optional[str] = None
    rows: Optional[list[dict[str, Any]]] = None
    csv_content: Optional[str] = None
    scheme_hint: Optional[str] = None
    source_organization: Optional[str] = None
    source_reference: Optional[str] = None
    source_verified: Optional[bool] = None
    license_basis: Optional[str] = None
    unit_definitions: Optional[dict[str, str]] = None


def _normalize_header(h: str) -> str:
    cleaned = h.lstrip("\ufeff").strip().lower().replace(" ", "_").replace("-", "_")
    return re.sub(r"[^a-z0-9_]", "", cleaned)


def _parse_numeric(val: Any) -> Optional[float]:
    if val is None or isinstance(val, bool):
        return None
    if isinstance(val, (int, float)):
        return float(val) if math.isfinite(float(val)) else None
    s = str(val).strip()
    if not s:
        return None
    if re.match(r"^[+-]?\d{1,3}(?:\.\d{3})+,\d+$", s):
        s = s.replace(".", "").replace(",", ".")
    elif re.match(r"^[+-]?\d{1,3}(?:,\d{3})+\.\d+$", s):
        s = s.replace(",", "")
    elif re.match(r"^[+-]?\d+,\d+$", s):
        s = s.replace(",", ".")
    try:
        v = float(s)
        return v if math.isfinite(v) else None
    except ValueError:
        return None


def _quantile(sorted_vals: list[float], q: float) -> float:
    n = len(sorted_vals)
    if n == 0:
        return 0.0
    pos = (n - 1) * q
    lo = int(math.floor(pos))
    hi = min(n - 1, lo + 1)
    frac = pos - lo
    return sorted_vals[lo] + frac * (sorted_vals[hi] - sorted_vals[lo])


def _parse_csv_text(text: str) -> tuple[list[str], list[dict[str, Any]]]:
    stripped = text.strip()
    if not stripped:
        raise HTTPException(
            status_code=422,
            detail={"code": "EMPTY_DATASET", "message": "File CSV kosong atau tidak memiliki isi."},
        )
    first_line = stripped.splitlines()[0]
    delimiter = ";" if first_line.count(";") > first_line.count(",") else ","
    reader = csv.reader(io.StringIO(stripped), delimiter=delimiter)
    raw_headers = next(reader, None)
    if not raw_headers:
        raise HTTPException(
            status_code=422,
            detail={"code": "INVALID_CSV", "message": "Header CSV tidak ditemukan."},
        )
    headers = [_normalize_header(h) for h in raw_headers]
    if any(h == "" for h in headers):
        raise HTTPException(
            status_code=422,
            detail={"code": "INVALID_CSV", "message": "Terdapat nama kolom CSV yang kosong atau tidak valid."},
        )
    rows: list[dict[str, Any]] = []
    for raw_row in reader:
        if all(str(c).strip() == "" for c in raw_row):
            continue
        if len(raw_row) > len(headers):
            raise HTTPException(
                status_code=422,
                detail={"code": "INVALID_CSV", "message": "Struktur baris CSV memiliki jumlah kolom melebihi header."},
            )
        row_dict = {headers[i]: (raw_row[i] if i < len(raw_row) else None) for i in range(len(headers))}
        rows.append(row_dict)
    return headers, rows


def _evaluate_dataset(
    sector: str,
    target_slug: str,
    headers: list[str],
    rows: list[dict[str, Any]],
    checksum: str,
    scheme_hint: Optional[str],
    source_organization: Optional[str],
    license_basis: Optional[str],
    source_verified: Optional[bool] = None,
    source_reference: Optional[str] = None,
    unit_definitions: Optional[dict[str, str]] = None,
) -> dict[str, Any]:
    if target_slug in {
        "student_distribution_cluster",
        "agricultural_productivity",
        "health_risk_classification",
        "disaster_hotspot_clustering",
    }:
        raise HTTPException(
            status_code=410,
            detail={
                "status": "error",
                "code": "LEGACY_TARGET_DEPRECATED",
                "canonical_code": "LEGACY_TARGET_DEPRECATED",
                "message": f"Target legacy '{target_slug}' telah deprecated dan tidak menerima validasi dataset operasional.",
                "data": None,
            },
        )
    key = f"{sector}:{target_slug}"
    contract = CANONICAL_CONTRACTS.get(key)
    if not contract:
        raise HTTPException(
            status_code=422,
            detail={
                "status": "error",
                "code": "UNKNOWN_TARGET",
                "canonical_code": "TARGET_NOT_SUPPORTED",
                "message": f"Kombinasi sektor/target '{key}' tidak terdaftar.",
                "data": None,
            },
        )

    anomalies: list[dict[str, Any]] = []
    warnings: list[str] = []

    duplicate_headers = [h for h in set(headers) if headers.count(h) > 1]
    if duplicate_headers:
        anomalies.append({"type": "duplicate_headers", "columns": sorted(duplicate_headers)})

    # PII detection (headers + 16-digit NIK/KK string scan without exposing values)
    pii_headers = sorted(h for h in headers if h in FORBIDDEN_PII_KEYS)
    pii_value_columns: set[str] = set()
    for col in headers:
        if col in ("kode_wilayah", "kode_kabupaten", "kode_kecamatan", "kode_kelurahan_desa"):
            continue
        for r in rows:
            val = str(r.get(col) or "").strip()
            if val and NIK_KK_PATTERN.match(val):
                pii_value_columns.add(col)
                break
    pii_detected = bool(pii_headers or pii_value_columns)
    if pii_detected:
        anomalies.append({
            "type": "pii_not_allowed",
            "message": "Dataset terindikasi mengandung kolom atau pola nilai PII (NIK/KK).",
            "columns": sorted(set(pii_headers) | pii_value_columns),
        })

    required_cols = contract.get("required_columns", [])
    missing_cols = [c for c in required_cols if c not in headers]
    if missing_cols:
        anomalies.append({"type": "missing_columns", "columns": missing_cols})

    target_any_of = contract.get("target_any_of", [])
    if target_any_of and not any(c in headers for c in target_any_of):
        anomalies.append({
            "type": "missing_target_column",
            "message": "Kolom target supervised learning tidak ditemukan.",
            "columns": target_any_of,
        })

    at_least_one = contract.get("at_least_one_column", [])
    if at_least_one and not any(c in headers for c in at_least_one):
        anomalies.append({
            "type": "missing_feature_columns",
            "message": "Minimal satu kolom fitur numerik harus tersedia.",
            "columns": at_least_one,
        })

    leakage_cols = [c for c in contract.get("forbidden_leakage_columns", []) if c in headers]
    if leakage_cols:
        warnings.append(f"Kolom pascakejadian terdeteksi ({', '.join(leakage_cols)}) dan dilarang masuk sebagai fitur training.")

    seen_rows: set[str] = set()
    duplicate_rows = 0
    invalid_row_count = 0
    valid_row_count = 0
    missing_per_col: dict[str, int] = {h: 0 for h in headers}
    numeric_values: dict[str, list[float]] = {c: [] for c in contract.get("numeric_columns", []) if c in headers}
    invalid_numeric_counts: dict[str, int] = {c: 0 for c in numeric_values}
    invalid_region_codes: list[dict[str, Any]] = []
    region_years: dict[str, set[int]] = {}
    region_col = contract.get("region_column")
    name_col = contract.get("name_column")
    year_col = contract.get("year_column")
    non_neg_cols = set(contract.get("non_negative_columns", []))

    for idx, row in enumerate(rows):
        row_invalid = False
        canonical_row = tuple((h, str(row.get(h) or "").strip()) for h in headers)
        row_sig = repr(canonical_row)
        if row_sig in seen_rows:
            duplicate_rows += 1
            row_invalid = True
        else:
            seen_rows.add(row_sig)

        for h in headers:
            raw_v = row.get(h)
            s_val = "" if raw_v is None else str(raw_v).strip()
            if s_val == "":
                missing_per_col[h] += 1
                if h in required_cols or h in target_any_of:
                    row_invalid = True
                continue

            if h in numeric_values:
                num = _parse_numeric(raw_v)
                if num is None or (h in non_neg_cols and num < 0):
                    invalid_numeric_counts[h] += 1
                    row_invalid = True
                else:
                    numeric_values[h].append(num)

        if region_col and region_col in headers:
            reg_raw = row.get(region_col)
            reg_name = str(row.get(name_col) or "").strip() if name_col and name_col in headers else None
            norm_res = normalize_region_code(reg_raw, scheme_hint=scheme_hint, region_name=reg_name or None)
            if not norm_res["valid"]:
                invalid_region_codes.append({
                    "row": idx + 2,
                    "raw_code": str(reg_raw or ""),
                    "reason": norm_res["reason"],
                })
                row_invalid = True
            elif norm_res.get("excel_truncated"):
                warnings.append(f"Kode Kemendagri '{reg_raw}' terdeteksi terpotong angka nol akhir (seharusnya {norm_res.get('kemendagri_code')}).")

            if year_col and year_col in headers:
                y_num = _parse_numeric(row.get(year_col))
                if y_num is not None and norm_res.get("normalized_code"):
                    y_int = int(round(y_num))
                    reg_key = str(norm_res["normalized_code"])
                    region_years.setdefault(reg_key, set()).add(y_int)

        if row_invalid:
            invalid_row_count += 1
        else:
            valid_row_count += 1

    if duplicate_rows > 0:
        anomalies.append({"type": "duplicate_rows", "count": duplicate_rows})
    if invalid_region_codes:
        anomalies.append({
            "type": "invalid_region_codes",
            "count": len(invalid_region_codes),
            "examples": invalid_region_codes[:10],
        })

    # Period gap & consecutive series check
    period_gaps: list[dict[str, Any]] = []
    min_consec = contract.get("min_consecutive_years", 0)
    if year_col and year_col in headers and region_years:
        for reg_key, yrs in sorted(region_years.items()):
            sorted_yrs = sorted(yrs)
            missing_yrs = [y for y in range(sorted_yrs[0], sorted_yrs[-1] + 1) if y not in yrs]
            if missing_yrs or (min_consec > 0 and len(sorted_yrs) < min_consec):
                period_gaps.append({
                    "region": reg_key,
                    "observed_years": len(sorted_yrs),
                    "missing_years": missing_yrs,
                    "meets_minimum": len(sorted_yrs) >= min_consec and len(missing_yrs) == 0,
                })
        if min_consec > 0 and period_gaps:
            anomalies.append({
                "type": "period_gaps",
                "message": f"Deret waktu wilayah memerlukan minimal {min_consec} tahun berurutan tanpa celah.",
                "details": period_gaps[:10],
            })

    # Complete numeric features check (strict >= min_complete_numeric without dummy fill)
    min_complete_num = contract.get("min_complete_numeric", 0)
    complete_numeric_features = [
        col for col, vals in numeric_values.items()
        if col != "tahun" and missing_per_col.get(col, 0) == 0 and invalid_numeric_counts.get(col, 0) == 0 and len(vals) == len(rows) and len(rows) > 0
    ]
    if min_complete_num > 0 and len(rows) > 0 and len(complete_numeric_features) < min_complete_num:
        anomalies.append({
            "type": "insufficient_complete_numeric_features",
            "message": f"Minimal {min_complete_num} fitur numerik lengkap diperlukan (tersedia {len(complete_numeric_features)}).",
            "columns": complete_numeric_features,
        })

    if len(rows) == 0:
        anomalies.append({"type": "empty_dataset", "message": "Dataset tidak memiliki baris data."})
    elif len(rows) < contract.get("min_rows", 1):
        anomalies.append({
            "type": "insufficient_observations",
            "message": f"Jumlah observasi ({len(rows)}) kurang dari minimum ({contract['min_rows']}).",
        })

    # Numeric ranges & non-mutating IQR outlier summary
    numeric_ranges: dict[str, dict[str, float]] = {}
    outliers: dict[str, dict[str, Any]] = {}
    for col, vals in numeric_values.items():
        if not vals:
            continue
        sv = sorted(vals)
        q1 = _quantile(sv, 0.25)
        q3 = _quantile(sv, 0.75)
        iqr = q3 - q1
        lo_bound = q1 - 1.5 * iqr
        hi_bound = q3 + 1.5 * iqr
        out_count = sum(1 for v in sv if v < lo_bound or v > hi_bound) if iqr > 0 else 0
        numeric_ranges[col] = {
            "min": round(sv[0], 4),
            "max": round(sv[-1], 4),
            "mean": round(mean(sv), 4),
        }
        if out_count > 0:
            outliers[col] = {"count": out_count, "lower_fence": round(lo_bound, 4), "upper_fence": round(hi_bound, 4)}

    source_complete = bool(source_organization and source_organization.strip())
    verified_flag = bool(source_complete and (source_verified is not False))
    if not source_complete:
        warnings.append("Metadata sumber instansi (source_organization) belum diisi; dataset belum memenuhi kelayakan produksi.")
    elif source_verified is False:
        warnings.append("Sumber dataset ditandai belum terverifikasi penuh dan memerlukan peninjauan governance.")

    has_blocking_anomaly = any(
        a["type"] in {
            "empty_dataset",
            "duplicate_headers",
            "pii_not_allowed",
            "missing_columns",
            "missing_target_column",
            "missing_feature_columns",
            "insufficient_complete_numeric_features",
            "insufficient_observations",
            "invalid_region_codes",
            "period_gaps",
        }
        for a in anomalies
    ) or invalid_row_count > 0

    if has_blocking_anomaly:
        dataset_status = "INVALID"
    elif not verified_flag or warnings:
        dataset_status = "NEEDS_REVIEW"
    else:
        dataset_status = "VALID"

    schema_compatible = dataset_status != "INVALID"

    feature_completeness = {
        h: round(((len(rows) - missing_per_col[h]) / len(rows)) * 100.0, 2) if rows else 0.0
        for h in headers
    }

    eligibility_status = _compute_eligibility_status(dataset_status, anomalies)

    return {
        "sector": sector,
        "target": target_slug,
        "algorithm": contract["algorithm"],
        "checksum_sha256": checksum,
        "dataset_status": dataset_status,
        "eligibility_status": eligibility_status,
        "schema_compatible": schema_compatible,
        "trainable": dataset_status == "VALID",
        "data_quality_report": {
            "total_rows": len(rows),
            "valid_rows": valid_row_count,
            "invalid_rows": invalid_row_count,
            "duplicate_rows": duplicate_rows,
            "missing_values_per_column": missing_per_col,
            "numeric_ranges": numeric_ranges,
            "outliers": outliers,
            "invalid_region_codes": invalid_region_codes[:20],
            "period_gaps": period_gaps[:20],
            "feature_completeness": feature_completeness,
            "pii_detection": {
                "detected": pii_detected,
                "flagged_columns": sorted(set(pii_headers) | pii_value_columns),
            },
            "schema_compatibility": {
                "compatible": schema_compatible,
                "complete_numeric_features": complete_numeric_features,
            },
            "source_metadata_completeness": {
                "source_organization_present": source_complete,
                "source_verified": verified_flag,
                "source_reference_present": bool(source_reference and source_reference.strip()),
                "license_basis_present": bool(license_basis and license_basis.strip()),
                "unit_definitions_count": len(unit_definitions or {}),
            },
        },
        "anomalies": anomalies,
        "warnings": list(dict.fromkeys(warnings)),
    }


@router.get("/dictionaries")
def get_dataset_dictionaries(
    sector: Optional[str] = None,
    target_slug: Optional[str] = None,
) -> dict[str, Any]:
    targets = []
    for key, contract in CANONICAL_CONTRACTS.items():
        sec, tgt = contract["sector"], contract["target"]
        if sector and sec != sector.strip().lower():
            continue
        if target_slug and tgt != target_slug.strip():
            continue
        targets.append({
            "sector": sec,
            "target_slug": tgt,
            "contract": contract,
            "target_dictionary": TARGET_DICTIONARY.get(tgt),
            "feature_dictionary": FEATURE_DICTIONARY.get(tgt, []),
        })
    return {
        "status": "success",
        "data": {
            "eligibility_statuses": list(TRAINING_ELIGIBILITY_STATUSES),
            "targets": targets,
        },
    }


@router.get("/compatibility/{sector}/{target_slug}")
def get_target_compatibility(sector: str, target_slug: str) -> dict[str, Any]:
    if target_slug in {
        "student_distribution_cluster",
        "agricultural_productivity",
        "health_risk_classification",
        "disaster_hotspot_clustering",
    }:
        raise HTTPException(
            status_code=410,
            detail={
                "status": "error",
                "code": "LEGACY_TARGET_DEPRECATED",
                "canonical_code": "LEGACY_TARGET_DEPRECATED",
                "message": f"Target legacy '{target_slug}' telah deprecated.",
                "data": None,
            },
        )
    contract = CANONICAL_CONTRACTS.get(f"{sector}:{target_slug}")
    if not contract:
        raise HTTPException(
            status_code=404,
            detail={
                "status": "error",
                "code": "TARGET_NOT_FOUND",
                "canonical_code": "TARGET_NOT_SUPPORTED",
                "message": "Kontrak dataset target tidak ditemukan.",
                "data": None,
            },
        )
    return {
        "status": "success",
        "data": {
            **contract,
            "target_dictionary": TARGET_DICTIONARY.get(target_slug),
            "feature_dictionary": FEATURE_DICTIONARY.get(target_slug, []),
            "curated_eligibility": (TARGET_DICTIONARY.get(target_slug) or {}).get("eligibility_status", "NO_DATA"),
        },
    }


@router.post("/validate")
async def validate_dataset(
    payload: Optional[DatasetValidateRequest] = None,
) -> dict[str, Any]:
    if payload is None:
        raise HTTPException(status_code=422, detail={"code": "EMPTY_PAYLOAD", "message": "Payload validasi wajib diisi."})

    sector = payload.sector.strip().lower()
    target_slug = (payload.target_slug or DEFAULT_TARGET_BY_SECTOR.get(sector) or "").strip()

    if payload.csv_content is not None:
        raw_bytes = payload.csv_content.encode("utf-8")
        checksum = hashlib.sha256(raw_bytes).hexdigest()
        headers, rows = _parse_csv_text(payload.csv_content)
    elif payload.rows is not None:
        if len(payload.rows) == 0:
            raise HTTPException(status_code=422, detail={"code": "EMPTY_DATASET", "message": "Daftar baris dataset kosong."})
        headers = [_normalize_header(str(k)) for k in payload.rows[0].keys()]
        rows = [{_normalize_header(str(k)): v for k, v in r.items()} for r in payload.rows]
        checksum = hashlib.sha256(repr(rows).encode("utf-8")).hexdigest()
    else:
        raise HTTPException(status_code=422, detail={"code": "MISSING_DATASET_INPUT", "message": "Sertakan csv_content atau rows untuk validasi."})

    result = _evaluate_dataset(
        sector=sector,
        target_slug=target_slug,
        headers=headers,
        rows=rows,
        checksum=checksum,
        scheme_hint=payload.scheme_hint,
        source_organization=payload.source_organization,
        license_basis=payload.license_basis,
        source_verified=payload.source_verified,
        source_reference=payload.source_reference,
        unit_definitions=payload.unit_definitions,
    )
    return {"status": "success", "data": result}


@router.post("/validate-csv")
async def validate_raw_csv(
    request: Request,
    sector: str,
    target_slug: Optional[str] = None,
    scheme_hint: Optional[str] = None,
    source_organization: Optional[str] = None,
    license_basis: Optional[str] = None,
) -> dict[str, Any]:
    raw_bytes = await request.body()
    if not raw_bytes:
        raise HTTPException(status_code=422, detail={"code": "EMPTY_DATASET", "message": "File CSV yang diunggah kosong."})
    checksum = hashlib.sha256(raw_bytes).hexdigest()
    text = raw_bytes.decode("utf-8", errors="replace")
    headers, rows = _parse_csv_text(text)

    sec = sector.strip().lower()
    tgt = (target_slug or DEFAULT_TARGET_BY_SECTOR.get(sec) or "").strip()
    result = _evaluate_dataset(
        sector=sec,
        target_slug=tgt,
        headers=headers,
        rows=rows,
        checksum=checksum,
        scheme_hint=scheme_hint,
        source_organization=source_organization,
        license_basis=license_basis,
    )
    return {"status": "success", "data": result}
