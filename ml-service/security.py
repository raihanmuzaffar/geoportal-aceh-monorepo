import json
import os
import re
import secrets
from typing import Any

from fastapi import HTTPException, Request, Security
from fastapi.security import APIKeyHeader


api_key_header = APIKeyHeader(
    name="X-ML-API-Key",
    auto_error=False,
)

FORBIDDEN_PII_KEYS = {
    "nik",
    "nik_encrypted",
    "nik_hmac",
    "nomor_kk",
    "no_kk",
    "nomor_kk_encrypted",
    "nomor_kk_hmac",
    "nama",
    "nama_lengkap",
    "nama_petani",
    "nama_pasien",
    "owner_name",
    "tempat_lahir",
    "tanggal_lahir",
    "alamat",
    "alamat_ktp",
    "alamat_domisili",
    "telepon",
    "no_hp",
    "email",
    "diagnosis",
    "diagnosa",
    "diagnosis_individu",
    "diagnosis_awal",
    "diagnosis_utama",
    "patient_diagnosis",
    "pasien_id",
    "id_pasien",
    "kode_pasien",
    "nik_pasien",
    "pasien_nama",
    "identitas_pasien",
    "identitas_individu",
    "patient_identity",
    "patient_id",
    "patient_identifier",
    "patient_name",
    "no_rm",
    "no_rekam_medis",
    "nomor_rekam_medis",
    "no_rekam_medis_pasien",
    "rekam_medis",
    "rekam_medik",
    "medical_record_number",
    "medical_record_no",
    "catatan_medis",
    "no_bpjs",
    "nomor_bpjs",
    "bpjs_id",
    "kode_icd",
    "icd10",
    "no_ktp",
    "nomor_ktp",
    "catatan_terbatas",
    "dokumen_pendukung_ref",
    "alasan_encrypted",
}

FORBIDDEN_PII_SUBSTRINGS = (
    "rekammedis",
    "rekammedik",
    "namapasien",
    "pasiennama",
    "idpasien",
    "kodepasien",
    "nikpasien",
    "identitaspasien",
    "identitasindividu",
    "patientid",
    "patientidentity",
    "nobpjs",
    "bpjsid",
    "noktp",
    "diagnosis",
    "diagnosa",
)


def _is_forbidden_pii_key(key: str) -> bool:
    """Return True if a key/column matches any disallowed direct identifier or individual medical field."""
    normalized_key = re.sub(r"[^a-z0-9]", "", key.lower())
    normalized_forbidden = {re.sub(r"[^a-z0-9]", "", item) for item in FORBIDDEN_PII_KEYS}
    return normalized_key in normalized_forbidden or any(
        token in normalized_key for token in FORBIDDEN_PII_SUBSTRINGS
    )


def assert_no_pii_keys(payload: Any) -> None:
    """Reject any request payload containing disallowed personal/patient PII fields."""
    stack: list[Any] = [payload]
    while stack:
        current = stack.pop()
        if isinstance(current, dict):
            for key, value in current.items():
                if isinstance(key, str) and _is_forbidden_pii_key(key):
                    raise HTTPException(
                        status_code=422,
                        detail={
                            "status": "error",
                            "code": "PII_NOT_ALLOWED",
                            "canonical_code": "PII_DETECTED",
                            "message": f"Field PII '{key}' dilarang dikirim ke ML Service.",
                            "data": None,
                        },
                    )
                if isinstance(value, (dict, list)):
                    stack.append(value)
        elif isinstance(current, list):
            for item in current:
                if isinstance(item, (dict, list)):
                    stack.append(item)


async def reject_pii_payload(request: Request) -> None:
    if request.method not in {"POST", "PUT", "PATCH"}:
        return
    try:
        body = await request.json()
    except (json.JSONDecodeError, UnicodeDecodeError):
        return
    assert_no_pii_keys(body)


def assert_no_pii_dataframe(dataframe: Any) -> None:
    """Reject DataFrame payloads containing PII columns or 16-digit NIK cell values."""
    nik_pattern = re.compile(r"(?<!\d)\d{16}(?!\d)")

    for column in getattr(dataframe, "columns", []):
        col_name = str(column)
        if _is_forbidden_pii_key(col_name):
            raise HTTPException(
                status_code=422,
                detail={
                    "status": "error",
                    "code": "PII_NOT_ALLOWED",
                    "canonical_code": "PII_DETECTED",
                    "message": f"Kolom PII '{col_name}' dilarang pada dataset kesehatan agregat.",
                    "data": None,
                },
            )

        series = dataframe[column]
        for val in series.dropna().tolist():
            if isinstance(val, str) and nik_pattern.search(val.strip()):
                raise HTTPException(
                    status_code=422,
                    detail={
                        "status": "error",
                        "code": "PII_NOT_ALLOWED",
                        "canonical_code": "PII_DETECTED",
                        "message": f"Nilai terdeteksi menyerupai NIK/identitas individu pada kolom '{col_name}'.",
                        "data": None,
                    },
                )


def require_ml_api_key(
    api_key: str | None = Security(api_key_header),
) -> None:
    expected_key = os.getenv("ML_SERVICE_API_KEY", "")

    if not expected_key:
        raise HTTPException(
            status_code=503,
            detail={
                "status": "error",
                "code": "ML_AUTH_NOT_CONFIGURED",
                "canonical_code": "UPSTREAM_UNAVAILABLE",
                "message": "Autentikasi ML Service belum dikonfigurasi.",
                "data": None,
            },
        )

    if not api_key or not secrets.compare_digest(api_key, expected_key):
        raise HTTPException(
            status_code=401,
            detail={
                "status": "error",
                "code": "INVALID_ML_API_KEY",
                "canonical_code": "AUTHENTICATION_FAILED",
                "message": "API key tidak valid atau tidak tersedia.",
                "data": None,
            },
        )
