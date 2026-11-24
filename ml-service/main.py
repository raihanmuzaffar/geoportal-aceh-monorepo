from fastapi import Depends, FastAPI
from fastapi.responses import JSONResponse

from routers import (
    kependudukan,
    kesehatan,
    pendidikan,
    pertanian,
    kebencanaan,
)
from security import require_ml_api_key


app = FastAPI(
    title="Geoportal Aceh ML Service",
    description=(
        "Layanan Machine Learning untuk analisis spasial "
        "dan prediksi data Geoportal Aceh"
    ),
    version="1.0.0",
)


# Seluruh endpoint ML dilindungi API key internal.
app.include_router(
    kependudukan.router,
    prefix="/api/ml/kependudukan",
    tags=["Kependudukan"],
    dependencies=[Depends(require_ml_api_key)],
)
app.include_router(
    kesehatan.router,
    prefix="/api/ml/kesehatan",
    tags=["Kesehatan"],
    dependencies=[Depends(require_ml_api_key)],
)
app.include_router(
    pendidikan.router,
    prefix="/api/ml/pendidikan",
    tags=["Pendidikan"],
    dependencies=[Depends(require_ml_api_key)],
)
app.include_router(
    pertanian.router,
    prefix="/api/ml/pertanian",
    tags=["Pertanian"],
    dependencies=[Depends(require_ml_api_key)],
)
app.include_router(
    kebencanaan.router,
    prefix="/api/ml/kebencanaan",
    tags=["Kebencanaan"],
    dependencies=[Depends(require_ml_api_key)],
)


@app.get("/")
def root():
    return {
        "status": "success",
        "message": "Geoportal ML Service is running!",
    }


@app.get("/health")
def health():
    return {
        "status": "success",
        "service": "geoportal-ml",
        "message": "ML Service is running.",
    }


@app.get("/ready")
def readiness():
    """Check availability of the ML model artifacts."""
    models = {
        "kependudukan": "unavailable",
        "kesehatan": "unavailable",
        "pendidikan": "unavailable",
        "pertanian": "unavailable",
        "kebencanaan": "unavailable",
    }

    try:
        kependudukan.load_model()
        models["kependudukan"] = "available"
    except Exception:
        pass

    try:
        pendidikan.load_active_model()
        models["pendidikan"] = "available"
    except Exception:
        pass

    available = sum(
        status == "available"
        for status in models.values()
    )

    if available == 0:
        status = "unavailable"
        status_code = 503
    elif available < len(models):
        status = "degraded"
        status_code = 200
    else:
        status = "ready"
        status_code = 200

    return JSONResponse(
        status_code=status_code,
        content={
            "status": status,
            "service": "geoportal-ml",
            "models": models,
        },
    )
