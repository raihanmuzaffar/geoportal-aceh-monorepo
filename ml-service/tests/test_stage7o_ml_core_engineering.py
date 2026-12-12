"""Stage 7O-ML-A comprehensive isolated test suite for ML Core (without official datasets).

All test data in this file is explicitly tagged ``TEST_FIXTURE`` or ``SIMULATED`` and written
exclusively to pytest ``tmp_path`` directories. Production artifacts and registries are never touched.
"""

from __future__ import annotations

import json
import os
from pathlib import Path
import sys
import uuid

from fastapi import HTTPException
from fastapi.testclient import TestClient
import joblib
import numpy as np
import pytest

ML_SERVICE_ROOT = Path(__file__).resolve().parents[1]
if str(ML_SERVICE_ROOT) not in sys.path:
    sys.path.insert(0, str(ML_SERVICE_ROOT))

from core.errors import CANONICAL_ERROR_CODES, sanitize_error_message  # noqa: E402
from core.evaluation import (  # noqa: E402
    FEATURE_IMPORTANCE_LIMITATION,
    compute_mape_safe,
)
from core.preprocessing import (  # noqa: E402
    build_tabular_preprocessor,
    prepare_inference_frame,
    prepare_training_frame,
)
from main import app  # noqa: E402
from routers import (  # noqa: E402
    kebencanaan,
    kependudukan,
    kesehatan,
    pendidikan,
    pertanian,
    training_control,
)
from routers._artifact_utils import (  # noqa: E402
    CANONICAL_PIPELINE_REGISTRY,
    LEGACY_TARGETS,
    compute_file_sha256,
    verify_and_load_joblib_bundle,
)

HEADERS = {"X-ML-API-Key": os.environ["ML_SERVICE_API_KEY"]}


@pytest.fixture()
def isolated_env(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    """Redirect every artifact directory and runtime job directory to tmp_path."""
    monkeypatch.setenv("ML_ALLOW_LEGACY_TARGETS", "0")
    dirs = {
        "pop": tmp_path / "kependudukan",
        "forecast": tmp_path / "kependudukan_forecast",
        "edu": tmp_path / "pendidikan_rf",
        "agri": tmp_path / "pertanian_cluster",
        "health": tmp_path / "kesehatan_cluster",
        "disaster": tmp_path / "kebencanaan_rf",
        "jobs": tmp_path / ".runtime_jobs",
    }
    for folder in dirs.values():
        folder.mkdir(parents=True, exist_ok=True)

    monkeypatch.setattr(kependudukan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kependudukan, "ARTIFACT_DIR", dirs["pop"])
    monkeypatch.setattr(kependudukan, "MODEL_PATH", dirs["pop"] / "kmeans_kependudukan.joblib")
    monkeypatch.setattr(kependudukan, "METADATA_PATH", dirs["pop"] / "metadata.json")
    kependudukan.load_model.cache_clear()

    monkeypatch.setattr(kependudukan, "FORECAST_ARTIFACT_DIR", dirs["forecast"])
    monkeypatch.setattr(kependudukan, "FORECAST_MODEL_PATH", dirs["forecast"] / "sarimax.joblib")
    monkeypatch.setattr(kependudukan, "FORECAST_METADATA_PATH", dirs["forecast"] / "metadata.json")

    monkeypatch.setattr(pendidikan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(pendidikan, "RF_ARTIFACT_DIR", dirs["edu"])
    monkeypatch.setattr(pendidikan, "RF_MODEL_PATH", dirs["edu"] / "rf_edu.joblib")
    monkeypatch.setattr(pendidikan, "RF_METADATA_PATH", dirs["edu"] / "metadata.json")

    monkeypatch.setattr(pertanian, "BASE_DIR", tmp_path)
    monkeypatch.setattr(pertanian, "CLUSTER_ARTIFACT_DIR", dirs["agri"])
    monkeypatch.setattr(pertanian, "CLUSTER_MODEL_PATH", dirs["agri"] / "kmeans_agri.joblib")
    monkeypatch.setattr(pertanian, "CLUSTER_METADATA_PATH", dirs["agri"] / "metadata.json")

    monkeypatch.setattr(kesehatan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kesehatan, "CLUSTER_ARTIFACT_DIR", dirs["health"])
    monkeypatch.setattr(kesehatan, "CLUSTER_MODEL_PATH", dirs["health"] / "kmeans_health.joblib")
    monkeypatch.setattr(kesehatan, "CLUSTER_METADATA_PATH", dirs["health"] / "metadata.json")

    monkeypatch.setattr(kebencanaan, "BASE_DIR", tmp_path)
    monkeypatch.setattr(kebencanaan, "RF_ARTIFACT_DIR", dirs["disaster"])
    monkeypatch.setattr(kebencanaan, "RF_MODEL_PATH", dirs["disaster"] / "rf_disaster.joblib")
    monkeypatch.setattr(kebencanaan, "RF_METADATA_PATH", dirs["disaster"] / "metadata.json")

    monkeypatch.setattr(training_control, "RUNTIME_JOBS_DIR", dirs["jobs"])
    yield tmp_path
    kependudukan.load_model.cache_clear()


def _pop_rows(n: int = 12) -> list[dict]:
    return [
        {
            "kode_wilayah": f"11{idx:02d}",
            "nama_wilayah": f"FIXTURE Wilayah {idx}",
            "tahun": 2024,
            "jumlah_penduduk": 90000 + idx * 17500,
            "kepadatan_penduduk_per_km2": 28.0 + idx * 24.5,
            "laju_pertumbuhan_penduduk_persen": round(0.5 + (idx % 5) * 0.35, 2),
        }
        for idx in range(1, n + 1)
    ]


def _forecast_rows(years: list[int] | None = None) -> list[dict]:
    yrs = years or list(range(2015, 2025))
    return [
        {
            "kode_wilayah": "1171",
            "nama_wilayah": "FIXTURE Wilayah Forecast",
            "tahun": yr,
            "jumlah_penduduk": 220000 + idx * 3200 + (idx % 3) * 350,
        }
        for idx, yr in enumerate(yrs)
    ]


def _edu_rows(n: int = 18) -> list[dict]:
    labels = ("rendah", "sedang", "tinggi")
    return [
        {
            "kode_wilayah": f"11{(idx % 9) + 1:02d}",
            "nama_wilayah": f"FIXTURE Edu {idx}",
            "tahun": 2022 + (idx % 3),
            "jumlah_sekolah_sd": 45 + idx * 5,
            "jumlah_sekolah": 80 + idx * 7,
            "jumlah_guru": 320 + idx * 22,
            "persen_ruang_baik": round(58.0 + (idx % 7) * 4.5, 2),
            "jenjang": "SD" if idx % 2 == 0 else "SMP",
            "rasio_murid_guru": round(12.0 + (idx % 6) * 1.8, 2),
            "kategori_kondisi_pendidikan": labels[idx % 3],
        }
        for idx in range(n)
    ]


def _agri_rows(n: int = 12) -> list[dict]:
    return [
        {
            "kode_wilayah": f"11{idx:02d}",
            "nama_wilayah": f"FIXTURE Agri {idx}",
            "luas_tanam_ha": 1200.0 + idx * 450.0,
            "luas_panen_ha": 1100.0 + idx * 410.0,
            "produksi_ton": 5200.0 + idx * 1950.0,
            "produktivitas": round(4.4 + (idx % 5) * 0.35, 2),
        }
        for idx in range(1, n + 1)
    ]


def _health_rows(n: int = 12) -> list[dict]:
    return [
        {
            "kode_wilayah": f"11{idx:02d}",
            "nama_wilayah": f"FIXTURE Health {idx}",
            "jumlah_faskes": 8 + idx * 3,
            "jumlah_tenaga_medis": 95 + idx * 34,
            "rasio_tenaga_medis_per_1000": round(0.8 + idx * 0.14, 2),
            "indeks_sanitasi": round(62.0 + (idx % 6) * 4.2, 2),
        }
        for idx in range(1, n + 1)
    ]


def _disaster_rows(n: int = 18) -> list[dict]:
    classes = ("rendah", "sedang", "tinggi")
    return [
        {
            "kode_wilayah": f"11{(idx % 6) + 1:02d}",
            "nama_wilayah": f"FIXTURE Disaster {idx}",
            "latitude": round(4.2 + (idx % 6) * 0.25, 4),
            "longitude": round(95.4 + (idx % 5) * 0.3, 4),
            "elevasi_m": 15.0 + (idx % 5) * 85.0,
            "kemiringan_lereng_deg": round(2.5 + (idx % 6) * 5.0, 2),
            "curah_hujan_mm": 110.0 + (idx % 3) * 115.0,
            "jarak_sungai_km": round(0.3 + (idx % 5) * 1.4, 2),
            "frekuensi_historis": 1 + (idx % 4),
            "bulan": 1 + (idx % 12),
            "jenis_bencana": "Banjir" if idx % 2 == 0 else "Longsor",
            "musim": "Hujan" if idx % 2 == 0 else "Kemarau",
            "kategori_risiko": classes[idx % 3],
        }
        for idx in range(n)
    ]


def _contract_envelope(
    *,
    job_uuid: str,
    sector: str,
    target: str,
    task_type: str,
    algorithm: str,
    feature_schema: list[str],
    classification: str = "TEST_FIXTURE",
) -> dict:
    return {
        "job_uuid": job_uuid,
        "training_job_id": 7701,
        "sector": sector,
        "target_code": target,
        "task_type": task_type,
        "algorithm": algorithm,
        "dataset_id": 701,
        "dataset_version_id": 702,
        "dataset_checksum": "f" * 64,
        "pipeline_version": "2.1.0",
        "feature_schema": feature_schema,
        "request_id": job_uuid,
        "dataset_classification": classification,
    }


# ============================================================
# B. PREPROCESSING PIPELINE UNIT TESTS
# ============================================================

def test_preprocessing_training_vs_inference_ordering_scaling_and_missing_policy() -> None:
    rows = _edu_rows(12)
    prep = prepare_training_frame(
        rows,
        numeric_candidates=["jumlah_sekolah", "jumlah_guru", "persen_ruang_baik"],
        categorical_candidates=["jenjang"],
        explicit_features=["persen_ruang_baik", "jumlah_guru", "jenjang"],
        target_column="rasio_murid_guru",
        min_features=2,
    )
    assert prep.selected_features == ["persen_ruang_baik", "jumlah_guru", "jenjang"]
    assert prep.report["rows_received"] == 12
    assert prep.report["rows_accepted"] == 12
    assert prep.report["rows_rejected"] == 0
    assert prep.report["silent_row_drops"] is False
    assert prep.report["zero_imputation_applied"] is False
    assert prep.report["missing_value_policy"] == "strict_reject_missing_no_imputation"

    ct = build_tabular_preprocessor(prep.numeric_features, prep.categorical_features, scale_numeric=True)
    X_train_transformed = ct.fit_transform(prep.dataframe[prep.selected_features])
    assert X_train_transformed.shape[0] == 12

    # Shuffled column order in inference payload MUST align to exact training order and match transform
    shuffled_row = {
        "jenjang": rows[0]["jenjang"],
        "jumlah_guru": rows[0]["jumlah_guru"],
        "persen_ruang_baik": rows[0]["persen_ruang_baik"],
        "extra_ignored": "ok",
    }
    inf_df = prepare_inference_frame(
        [shuffled_row],
        feature_schema=prep.selected_features,
        numeric_features=prep.numeric_features,
        categorical_features=prep.categorical_features,
    )
    assert list(inf_df.columns) == ["persen_ruang_baik", "jumlah_guru", "jenjang"]
    X_inf_transformed = ct.transform(inf_df)
    assert np.allclose(X_inf_transformed[0], X_train_transformed[0])

    # Unknown categorical value at inference does not crash or refit encoder
    unknown_cat_df = prepare_inference_frame(
        [{"persen_ruang_baik": 70.0, "jumlah_guru": 400, "jenjang": "SMK_BARU"}],
        feature_schema=prep.selected_features,
        numeric_features=prep.numeric_features,
        categorical_features=prep.categorical_features,
    )
    assert ct.transform(unknown_cat_df).shape[1] == X_train_transformed.shape[1]

    # Missing value in explicit feature MUST be rejected without silent drop or zero fill
    bad_rows = [dict(r) for r in rows]
    bad_rows[0]["jumlah_guru"] = None
    with pytest.raises(HTTPException) as exc_missing:
        prepare_training_frame(
            bad_rows,
            numeric_candidates=["jumlah_sekolah", "jumlah_guru"],
            categorical_candidates=[],
            explicit_features=["jumlah_sekolah", "jumlah_guru"],
            min_features=2,
        )
    assert exc_missing.value.status_code == 422
    assert exc_missing.value.detail["canonical_code"] == "FEATURE_SCHEMA_MISMATCH"


def test_preprocessing_detects_pii_and_data_leakage() -> None:
    rows = _health_rows(10)
    # 1. PII column name (no_rekam_medis)
    pii_col_rows = [dict(r, no_rekam_medis=f"RM-{i}") for i, r in enumerate(rows)]
    with pytest.raises(HTTPException) as exc_pii_col:
        prepare_training_frame(
            pii_col_rows,
            numeric_candidates=["jumlah_faskes", "jumlah_tenaga_medis"],
            categorical_candidates=[],
            min_features=2,
        )
    assert exc_pii_col.value.status_code == 422
    assert exc_pii_col.value.detail["canonical_code"] == "PII_DETECTED"

    # 2. PII cell value (16-digit NIK disguised in nama_wilayah)
    pii_nik_rows = [dict(r, nama_wilayah="1171011234567890") for r in rows]
    with pytest.raises(HTTPException) as exc_nik:
        prepare_training_frame(
            pii_nik_rows,
            numeric_candidates=["jumlah_faskes", "jumlah_tenaga_medis"],
            categorical_candidates=[],
            min_features=2,
        )
    assert exc_nik.value.status_code == 422
    assert exc_nik.value.detail["canonical_code"] == "PII_DETECTED"

    # 3. PII cell value (email)
    pii_email_rows = [dict(r, catatan="pasien@contoh.id") for r in rows]
    with pytest.raises(HTTPException) as exc_email:
        prepare_training_frame(
            pii_email_rows,
            numeric_candidates=["jumlah_faskes", "jumlah_tenaga_medis"],
            categorical_candidates=[],
            min_features=2,
        )
    assert exc_email.value.status_code == 422
    assert exc_email.value.detail["canonical_code"] == "PII_DETECTED"

    # 4. Data leakage: explicit post-event feature blocked
    disaster = [dict(r, korban_jiwa=idx * 2) for idx, r in enumerate(_disaster_rows(12))]
    with pytest.raises(HTTPException) as exc_leak:
        prepare_training_frame(
            disaster,
            numeric_candidates=["latitude", "longitude", "curah_hujan_mm"],
            categorical_candidates=["jenis_bencana"],
            explicit_features=["latitude", "korban_jiwa"],
            target_column="kategori_risiko",
            blocked_features={"korban_jiwa"},
            min_features=2,
        )
    assert exc_leak.value.status_code == 422
    assert exc_leak.value.detail["code"] == "DATA_LEAKAGE_DETECTED"


def test_error_sanitization_strips_paths_and_secrets() -> None:
    raw = "Failed at /home/raihan/secret/file.py with api_key=supersecret123\nTraceback..."
    sanitized = sanitize_error_message(raw)
    assert "/home/raihan" not in sanitized
    assert "supersecret123" not in sanitized
    assert "Traceback" not in sanitized
    assert "MODEL_NOT_AVAILABLE" in CANONICAL_ERROR_CODES
    assert "DATA_LEAKAGE_DETECTED" in CANONICAL_ERROR_CODES


# ============================================================
# A, C, D, E, F. END-TO-END ISOLATED FIXTURE TESTS FOR ALL 6 TARGETS
# ============================================================

def test_all_six_targets_stage_lifecycle_metrics_metadata_and_fixture_isolation(isolated_env: Path) -> None:
    client = TestClient(app)
    expected_stages = [
        "REQUESTED",
        "VALIDATING",
        "PREPROCESSING",
        "TRAINING",
        "EVALUATING",
        "CANDIDATE",
        "COMPLETED",
    ]

    # 1. population_cluster (K-Means)
    uid_pop = str(uuid.uuid4())
    res_pop = client.post(
        "/api/ml/kependudukan/train",
        headers=HEADERS,
        json={
            **_contract_envelope(
                job_uuid=uid_pop,
                sector="kependudukan",
                target="population_cluster",
                task_type="clustering",
                algorithm="K-Means",
                feature_schema=["jumlah_penduduk", "kepadatan_penduduk_per_km2", "laju_pertumbuhan_penduduk_persen"],
            ),
            "n_clusters": 3,
            "evaluate_k_candidates": True,
            "rows": _pop_rows(12),
        },
    )
    assert res_pop.status_code == 200, res_pop.text
    pop_data = res_pop.json()["data"]
    assert pop_data["metrics"]["cluster_size_imbalance"]["max_cluster_size"] >= 1
    assert pop_data["metrics"]["centroid_stability"]["mean_ari"] is not None
    assert pop_data["metrics"]["evaluation_metadata"]["is_fixture_evaluation"] is True
    assert pop_data["artifact_metadata"]["provenance_classification"] == "TEST_FIXTURE"
    assert pop_data["artifact_metadata"]["artifact_sha256"] == pop_data["checksum"]
    assert pop_data["artifact_metadata"]["validation_status"] == "TEST_FIXTURE_ONLY"
    assert pop_data["artifact_metadata"]["preprocessing_report"]["rows_accepted"] == 12
    status_pop = client.get(f"/api/ml/training/status/{uid_pop}", headers=HEADERS).json()["data"]
    assert [s["stage"] for s in status_pop["stage_history"]] == expected_stages

    # 2. population_forecast (SARIMAX walk-forward)
    uid_fc = str(uuid.uuid4())
    res_fc = client.post(
        "/api/ml/kependudukan/train-forecast",
        headers=HEADERS,
        json={
            **_contract_envelope(
                job_uuid=uid_fc,
                sector="kependudukan",
                target="population_forecast",
                task_type="forecasting",
                algorithm="SARIMAX",
                feature_schema=["tahun", "jumlah_penduduk"],
                classification="SIMULATED",
            ),
            "order": [1, 1, 0],
            "seasonal_order": [0, 0, 0, 0],
            "validation_method": "walk_forward",
            "forecast_horizon": 2,
            "rows": _forecast_rows(),
        },
    )
    assert res_fc.status_code == 200, res_fc.text
    fc_data = res_fc.json()["data"]
    assert fc_data["metrics"]["evaluation_split"]["random_split_used"] is False
    assert fc_data["metrics"]["evaluation_metadata"]["is_fixture_evaluation"] is True
    assert fc_data["metrics"]["ci_valid"] is True
    assert fc_data["artifact_metadata"]["frequency"] == "YS"
    assert fc_data["artifact_metadata"]["training_period"] == {"start_year": 2015, "end_year": 2024}
    assert fc_data["artifact_metadata"]["provenance_classification"] == "SIMULATED"

    # 3a. education_indicator_rf (Regression)
    uid_edu_reg = str(uuid.uuid4())
    res_edu_reg = client.post(
        "/api/ml/pendidikan/train-rf",
        headers=HEADERS,
        json={
            **_contract_envelope(
                job_uuid=uid_edu_reg,
                sector="pendidikan",
                target="education_indicator_rf",
                task_type="classification_or_regression",
                algorithm="RandomForestRegressor",
                feature_schema=["jumlah_sekolah", "jumlah_guru", "persen_ruang_baik", "jenjang"],
            ),
            "target_column": "rasio_murid_guru",
            "task_mode": "regression",
            "features": ["jumlah_sekolah", "jumlah_guru", "persen_ruang_baik", "jenjang"],
            "n_estimators": 25,
            "rows": _edu_rows(18),
        },
    )
    assert res_edu_reg.status_code == 200, res_edu_reg.text
    edu_reg_metrics = res_edu_reg.json()["data"]["metrics"]
    assert edu_reg_metrics["training_metrics"]["mae"] is not None
    assert edu_reg_metrics["held_out_metrics"]["r2"] is not None
    assert edu_reg_metrics["feature_importance_limitation"] == FEATURE_IMPORTANCE_LIMITATION

    # 3b. education_indicator_rf (Classification)
    uid_edu_cls = str(uuid.uuid4())
    res_edu_cls = client.post(
        "/api/ml/pendidikan/train-rf",
        headers=HEADERS,
        json={
            **_contract_envelope(
                job_uuid=uid_edu_cls,
                sector="pendidikan",
                target="education_indicator_rf",
                task_type="classification_or_regression",
                algorithm="RandomForestClassifier",
                feature_schema=["jumlah_sekolah", "jumlah_guru", "persen_ruang_baik", "jenjang"],
            ),
            "target_column": "kategori_kondisi_pendidikan",
            "task_mode": "classification",
            "features": ["jumlah_sekolah", "jumlah_guru", "persen_ruang_baik", "jenjang"],
            "n_estimators": 25,
            "rows": _edu_rows(18),
        },
    )
    assert res_edu_cls.status_code == 200, res_edu_cls.text
    edu_cls_metrics = res_edu_cls.json()["data"]["metrics"]
    assert edu_cls_metrics["macro_f1"] is not None
    assert edu_cls_metrics["confusion_matrix"]
    assert edu_cls_metrics["training_metrics"]["accuracy"] is not None

    # 4. agriculture_region_cluster (K-Means)
    uid_agri = str(uuid.uuid4())
    res_agri = client.post(
        "/api/ml/pertanian/train-clusters",
        headers=HEADERS,
        json={
            **_contract_envelope(
                job_uuid=uid_agri,
                sector="pertanian",
                target="agriculture_region_cluster",
                task_type="clustering",
                algorithm="K-Means",
                feature_schema=["luas_tanam_ha", "luas_panen_ha", "produksi_ton", "produktivitas"],
            ),
            "n_clusters": 3,
            "evaluate_k_candidates": True,
            "rows": _agri_rows(12),
        },
    )
    assert res_agri.status_code == 200, res_agri.text
    assert "lengkap dan dapat dibandingkan" in res_agri.json()["data"]["metrics"]["unit_comparability_note"]
    assert res_agri.json()["data"]["metrics"]["cluster_size_imbalance"]["imbalance_ratio"] is not None

    # 5. health_region_cluster (K-Means aggregate-only)
    uid_health = str(uuid.uuid4())
    res_health = client.post(
        "/api/ml/kesehatan/train-clusters",
        headers=HEADERS,
        json={
            **_contract_envelope(
                job_uuid=uid_health,
                sector="kesehatan",
                target="health_region_cluster",
                task_type="clustering",
                algorithm="K-Means",
                feature_schema=["jumlah_faskes", "jumlah_tenaga_medis", "rasio_tenaga_medis_per_1000"],
            ),
            "n_clusters": 3,
            "rows": _health_rows(12),
        },
    )
    assert res_health.status_code == 200, res_health.text
    assert res_health.json()["data"]["metrics"]["privacy_summary"]["pii_present"] is False

    # 6. disaster_risk_classification (RandomForestClassifier)
    uid_dis = str(uuid.uuid4())
    res_dis = client.post(
        "/api/ml/kebencanaan/train-risk",
        headers=HEADERS,
        json={
            **_contract_envelope(
                job_uuid=uid_dis,
                sector="kebencanaan",
                target="disaster_risk_classification",
                task_type="classification",
                algorithm="RandomForestClassifier",
                feature_schema=["latitude", "longitude", "curah_hujan_mm", "elevasi_m", "jenis_bencana"],
            ),
            "target_column": "kategori_risiko",
            "features": ["latitude", "longitude", "curah_hujan_mm", "elevasi_m", "jenis_bencana"],
            "n_estimators": 25,
            "rows": _disaster_rows(18),
        },
    )
    assert res_dis.status_code == 200, res_dis.text
    dis_metrics = res_dis.json()["data"]["metrics"]
    assert dis_metrics["feature_importance_limitation"] == FEATURE_IMPORTANCE_LIMITATION
    assert dis_metrics["label_provenance"]["is_fixture_or_simulated"] is True

    # Verify version inference on disaster model includes warning disclaimer and probability validation
    inf_dis = client.post(
        "/api/ml/kebencanaan/classify-risk-by-version",
        headers=HEADERS,
        json={"candidate_id": uid_dis, "rows": [_disaster_rows(1)[0]]},
    )
    assert inf_dis.status_code == 200, inf_dis.text
    inf_dis_data = inf_dis.json()["data"]
    assert inf_dis_data["prediction_validation"]["probabilities_normalized"] is True
    assert inf_dis_data["predictions"][0]["not_official_warning"] is True
    assert "BUKAN informasi peringatan dini resmi" in inf_dis_data["official_warning_disclaimer"]

    # NONE of the 6 TEST_FIXTURE / SIMULATED candidates may be activated!
    activation_checks = [
        ("/api/ml/kependudukan/activate", uid_pop),
        ("/api/ml/kependudukan/activate-forecast", uid_fc),
        ("/api/ml/pendidikan/activate-rf", uid_edu_reg),
        ("/api/ml/pertanian/activate-clusters", uid_agri),
        ("/api/ml/kesehatan/activate-clusters", uid_health),
        ("/api/ml/kebencanaan/activate-risk", uid_dis),
    ]
    for path, cand_id in activation_checks:
        act = client.post(path, headers=HEADERS, json={"candidate_id": cand_id})
        assert act.status_code == 422, (path, act.text)
        assert act.json()["detail"]["code"] == "FIXTURE_ARTIFACT_NOT_ALLOWED"
        assert act.json()["detail"]["canonical_code"] == "MODEL_GOVERNANCE_BLOCKED"

    # Active inference MUST return explicit unavailable error (NO dummy prediction fallback!)
    active_infer_checks = [
        ("/api/ml/kependudukan/cluster", {"jumlah_penduduk": 100000, "kepadatan_penduduk_per_km2": 50, "laju_pertumbuhan_penduduk_persen": 1.1}, 503),
        ("/api/ml/kependudukan/forecast", {"horizon": 2}, 501),
        ("/api/ml/pendidikan/predict-rf", {"rows": [_edu_rows(1)[0]]}, 501),
        ("/api/ml/pertanian/cluster", {"rows": [_agri_rows(1)[0]]}, 501),
        ("/api/ml/kesehatan/cluster", {"rows": [_health_rows(1)[0]]}, 501),
        ("/api/ml/kebencanaan/classify-risk", {"rows": [_disaster_rows(1)[0]]}, 501),
    ]
    for path, payload, expected_status in active_infer_checks:
        resp = client.post(path, headers=HEADERS, json=payload)
        assert resp.status_code == expected_status, (path, resp.status_code, resp.text)
        assert resp.json()["detail"]["code"] == "MODEL_NOT_AVAILABLE"


def test_negative_cases_temporal_gap_leakage_target_isolation_and_retired_artifacts(isolated_env: Path) -> None:
    client = TestClient(app)

    # 1. SARIMAX temporal gap rejected
    gap_rows = _forecast_rows([2016, 2017, 2018, 2020, 2021, 2022, 2023])
    res_gap = client.post(
        "/api/ml/kependudukan/train-forecast",
        headers=HEADERS,
        json={"job_uuid": str(uuid.uuid4()), "rows": gap_rows},
    )
    assert res_gap.status_code == 422
    assert "missing_year" in res_gap.text

    # 2. SARIMAX insufficient observations rejected
    short_rows = _forecast_rows([2021, 2022, 2023, 2024])
    res_short = client.post(
        "/api/ml/kependudukan/train-forecast",
        headers=HEADERS,
        json={"job_uuid": str(uuid.uuid4()), "rows": short_rows},
    )
    assert res_short.status_code == 422

    # 3. Disaster post-event leakage rejected with DATA_LEAKAGE_DETECTED
    leaked_rows = [dict(r, korban_jiwa=idx * 3) for idx, r in enumerate(_disaster_rows(14))]
    res_leak = client.post(
        "/api/ml/kebencanaan/train-risk",
        headers=HEADERS,
        json={
            "job_uuid": str(uuid.uuid4()),
            "target_column": "kategori_risiko",
            "features": ["latitude", "longitude", "korban_jiwa"],
            "rows": leaked_rows,
        },
    )
    assert res_leak.status_code == 422
    assert res_leak.json()["detail"]["code"] == "DATA_LEAKAGE_DETECTED"

    # 4. Education RF auto-mode does NOT guess classification when numeric target has invalid string
    bad_edu_rows = _edu_rows(12)
    bad_edu_rows[0]["rasio_murid_guru"] = "invalid_text"
    res_bad_label = client.post(
        "/api/ml/pendidikan/train-rf",
        headers=HEADERS,
        json={
            "job_uuid": str(uuid.uuid4()),
            "target_column": "rasio_murid_guru",
            "task_mode": "auto",
            "rows": bad_edu_rows,
        },
    )
    assert res_bad_label.status_code == 422
    assert res_bad_label.json()["detail"]["code"] == "INVALID_LABEL"

    # 5. Cross-target artifact placed inside agriculture directory MUST be rejected
    bad_art_dir = isolated_env / "pertanian_cluster" / "candidates"
    bad_art_dir.mkdir(parents=True, exist_ok=True)
    m_path = bad_art_dir / "cross-target-1.joblib"
    j_path = bad_art_dir / "cross-target-1.json"
    joblib.dump({"dummy": True}, m_path)
    sha = compute_file_sha256(m_path)
    j_path.write_text(
        json.dumps({
            "model_version": "cross-target-1",
            "sector": "kesehatan",
            "target": "health_region_cluster",
            "algorithm": "K-Means",
            "pipeline_version": "2.1.0",
            "checksum": sha,
            "artifact_sha256": sha,
        }),
        encoding="utf-8",
    )
    cross_res = client.post(
        "/api/ml/pertanian/cluster-by-version",
        headers=HEADERS,
        json={"candidate_id": "cross-target-1", "rows": [_agri_rows(1)[0]]},
    )
    assert cross_res.status_code == 422
    assert cross_res.json()["detail"]["canonical_code"] == "TARGET_SECTOR_MISMATCH"

    # 6. Retired artifact rejected by loader before deserialization
    ret_m = isolated_env / "retired.joblib"
    ret_j = isolated_env / "retired.json"
    joblib.dump({"dummy": True}, ret_m)
    ret_sha = compute_file_sha256(ret_m)
    ret_j.write_text(
        json.dumps({
            "model_version": "retired-v1",
            "sector": "pertanian",
            "target": "agriculture_region_cluster",
            "algorithm": "K-Means",
            "pipeline_version": "2.1.0",
            "checksum": ret_sha,
            "retired": True,
        }),
        encoding="utf-8",
    )
    with pytest.raises(HTTPException) as exc_ret:
        verify_and_load_joblib_bundle(
            ret_m,
            ret_j,
            expected_sector="pertanian",
            expected_target="agriculture_region_cluster",
        )
    assert exc_ret.value.status_code == 422
    assert exc_ret.value.detail["canonical_code"] == "MODEL_GOVERNANCE_BLOCKED"

    # 7. Legacy target artifact rejected by loader when legacy targets are disabled
    leg_m = isolated_env / "legacy.joblib"
    leg_j = isolated_env / "legacy.json"
    joblib.dump({"dummy": True}, leg_m)
    leg_sha = compute_file_sha256(leg_m)
    leg_j.write_text(
        json.dumps({
            "model_version": "legacy-v1",
            "sector": "pendidikan",
            "target": "student_distribution_cluster",
            "algorithm": "K-Means",
            "checksum": leg_sha,
        }),
        encoding="utf-8",
    )
    with pytest.raises(HTTPException) as exc_leg:
        verify_and_load_joblib_bundle(leg_m, leg_j)
    assert exc_leg.value.status_code == 410
    assert exc_leg.value.detail["code"] == "LEGACY_TARGET_DEPRECATED"


def test_mape_zero_actual_protection_and_canonical_registry_completeness() -> None:
    zero_case = compute_mape_safe(np.array([0.0, 0.0]), np.array([10.0, 20.0]))
    assert zero_case["mape"] is None
    assert zero_case["denominator_count"] == 0
    assert zero_case["excluded_zero_count"] == 2

    mixed_case = compute_mape_safe(np.array([0.0, 100.0, 200.0]), np.array([5.0, 110.0, 180.0]))
    assert mixed_case["mape"] == 10.0
    assert mixed_case["denominator_count"] == 2
    assert mixed_case["excluded_zero_count"] == 1

    assert set(CANONICAL_PIPELINE_REGISTRY.keys()) == {
        "population_cluster",
        "population_forecast",
        "education_indicator_rf",
        "agriculture_region_cluster",
        "health_region_cluster",
        "disaster_risk_classification",
    }
    assert LEGACY_TARGETS == {
        "student_distribution_cluster",
        "agricultural_productivity",
        "health_risk_classification",
        "disaster_hotspot_clustering",
    }
