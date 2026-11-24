import os
import secrets

from fastapi import HTTPException, Security
from fastapi.security import APIKeyHeader


api_key_header = APIKeyHeader(
    name="X-ML-API-Key",
    auto_error=False,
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
                "message": "API key tidak valid atau tidak tersedia.",
                "data": None,
            },
        )
