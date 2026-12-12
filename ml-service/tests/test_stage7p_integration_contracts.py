"""Stage 7P FastAPI contract, correlation ID, canonical error, and safety regression tests."""

from __future__ import annotations

import json
import os
from pathlib import Path

from fastapi.testclient import TestClient

from core.errors import CANONICAL_ERROR_CODES
from main import app
from routers._artifact_utils import verify_artifact_bundle


client = TestClient(app)


def _auth_headers() -> dict[str, str]:
    return {"X-ML-API-Key": os.environ["ML_SERVICE_API_KEY"]}


def test_canonical_error_codes_complete_25_codes():
    assert len(CANONICAL_ERROR_CODES) >= 25
    assert "AUTHENTICATION_FAILED" in CANONICAL_ERROR_CODES
    assert "INTERNAL_ERROR" in CANONICAL_ERROR_CODES
    assert "LEGACY_TARGET_DEPRECATED" in CANONICAL_ERROR_CODES
    assert "PII_DETECTED" in CANONICAL_ERROR_CODES
    assert "MODEL_NOT_AVAILABLE" in CANONICAL_ERROR_CODES


def test_request_id_and_correlation_id_echoed_on_health_and_errors():
    res = client.get("/health", headers={"X-Request-Id": "stage7p-req-123"})
    assert res.status_code == 200
    assert res.headers.get("X-Request-Id") == "stage7p-req-123"
    assert res.headers.get("X-Correlation-ID") == "stage7p-req-123"

    auth_err = client.get(
        "/api/ml/pipelines",
        headers={"X-Request-Id": "stage7p-auth-456", "X-ML-API-Key": "wrong-key"},
    )
    assert auth_err.status_code == 401
    assert auth_err.headers.get("X-Request-Id") == "stage7p-auth-456"
    assert auth_err.json()["detail"]["canonical_code"] == "AUTHENTICATION_FAILED"


def test_security_pii_payload_emits_canonical_pii_detected_code():
    res = client.post(
        "/api/ml/kependudukan/cluster",
        headers=_auth_headers(),
        json={
            "jumlah_penduduk": 250000,
            "kepadatan_penduduk_per_km2": 3200,
            "laju_pertumbuhan_penduduk_persen": 1.4,
            "nik": "1171012345678901",
        },
    )
    assert res.status_code == 422
    assert res.json()["detail"]["code"] == "PII_NOT_ALLOWED"
    assert res.json()["detail"]["canonical_code"] == "PII_DETECTED"


def test_datasets_router_returns_410_for_all_four_deprecated_legacy_targets():
    legacy_pairs = [
        ("pendidikan", "student_distribution_cluster"),
        ("pertanian", "agricultural_productivity"),
        ("kesehatan", "health_risk_classification"),
        ("kebencanaan", "disaster_hotspot_clustering"),
    ]
    for sector, target_slug in legacy_pairs:
        comp = client.get(f"/api/ml/datasets/compatibility/{sector}/{target_slug}", headers=_auth_headers())
        assert comp.status_code == 410
        assert comp.json()["detail"]["code"] == "LEGACY_TARGET_DEPRECATED"

        val = client.post(
            "/api/ml/datasets/validate",
            headers=_auth_headers(),
            json={"sector": sector, "target_slug": target_slug, "rows": [{"kode_wilayah": "1101"}]},
        )
        assert val.status_code == 410
        assert val.json()["detail"]["code"] == "LEGACY_TARGET_DEPRECATED"


def test_ready_has_no_spurious_legacy_warning_when_legacy_disabled(monkeypatch):
    monkeypatch.setenv("ML_ALLOW_LEGACY_TARGETS", "0")
    res = client.get("/ready")
    assert res.status_code == 200
    body = res.json()
    assert body.get("legacy_target_load_warning") is None


def test_verify_artifact_bundle_handles_corrupted_json_cleanly(tmp_path: Path):
    art_dir = tmp_path / "kesehatan_cluster"
    (art_dir / "candidates").mkdir(parents=True)
    model_path = art_dir / "active.joblib"
    meta_path = art_dir / "active.json"
    model_path.write_bytes(b"fake-bytes")
    meta_path.write_text("{corrupt-json", encoding="utf-8")

    try:
        verify_artifact_bundle(
            artifact_dir=art_dir,
            model_path=model_path,
            metadata_path=meta_path,
            base_dir=tmp_path,
            candidate_id="v-missing",
            expected_sector="kesehatan",
            expected_target="health_region_cluster",
        )
        assert False, "Expected HTTPException 503 ARTIFACT_INVALID"
    except Exception as exc:
        assert getattr(exc, "status_code", None) == 503
        assert exc.detail["code"] == "ARTIFACT_INVALID"
