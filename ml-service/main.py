import hashlib
import importlib.util
import json
import logging
import os
import re
import time
import uuid
from fastapi import Depends, FastAPI, Request
from fastapi.responses import JSONResponse, Response
from starlette.middleware.base import RequestResponseEndpoint

from routers import (
    datasets,
    kependudukan,
    kesehatan,
    pendidikan,
    pertanian,
    kebencanaan,
    training_control,
)
from routers._artifact_utils import CANONICAL_PIPELINE_REGISTRY, legacy_targets_allowed
from security import reject_pii_payload, require_ml_api_key


app = FastAPI(
    title="Geoportal Aceh ML Service",
    description=(
        "Layanan Machine Learning untuk analisis spasial "
        "dan prediksi data Geoportal Aceh"
    ),
    version="2.0.0",
)

_API_LOGGER = logging.getLogger("geoportal.ml.api")
_CORRELATION_ID_PATTERN = re.compile(r"^[A-Za-z0-9._:-]{1,128}$")

# Deprecated legacy targets stay reachable only through an explicit harness opt-in.
LEGACY_ROUTE_TARGETS = {
    "/api/ml/pendidikan/predict-dropout": "student_distribution_cluster",
    "/api/ml/pendidikan/cluster-students": "student_distribution_cluster",
    "/api/ml/pendidikan/cluster-students-by-version": "student_distribution_cluster",
    "/api/ml/pendidikan/train-students": "student_distribution_cluster",
    "/api/ml/pendidikan/activate-students": "student_distribution_cluster",
    "/api/ml/pendidikan/rollback-students": "student_distribution_cluster",
    "/api/ml/pendidikan/deactivate-students": "student_distribution_cluster",
    "/api/ml/pendidikan/verify-students": "student_distribution_cluster",
    "/api/ml/pertanian/recommend-crop": "agricultural_productivity",
    "/api/ml/pertanian/train-productivity": "agricultural_productivity",
    "/api/ml/pertanian/predict-productivity": "agricultural_productivity",
    "/api/ml/pertanian/predict-productivity-by-version": "agricultural_productivity",
    "/api/ml/pertanian/activate-productivity": "agricultural_productivity",
    "/api/ml/pertanian/rollback-productivity": "agricultural_productivity",
    "/api/ml/pertanian/deactivate-productivity": "agricultural_productivity",
    "/api/ml/pertanian/verify-productivity": "agricultural_productivity",
    "/api/ml/kesehatan/predict-risk": "health_risk_classification",
    "/api/ml/kesehatan/train-risk": "health_risk_classification",
    "/api/ml/kesehatan/classify-risk": "health_risk_classification",
    "/api/ml/kesehatan/classify-risk-by-version": "health_risk_classification",
    "/api/ml/kesehatan/activate-risk": "health_risk_classification",
    "/api/ml/kesehatan/rollback-risk": "health_risk_classification",
    "/api/ml/kesehatan/deactivate-risk": "health_risk_classification",
    "/api/ml/kesehatan/verify-risk": "health_risk_classification",
    "/api/ml/kebencanaan/predict-disaster": "disaster_hotspot_clustering",
    "/api/ml/kebencanaan/train-hotspots": "disaster_hotspot_clustering",
    "/api/ml/kebencanaan/cluster-hotspots": "disaster_hotspot_clustering",
    "/api/ml/kebencanaan/cluster-hotspots-by-version": "disaster_hotspot_clustering",
    "/api/ml/kebencanaan/activate-hotspots": "disaster_hotspot_clustering",
    "/api/ml/kebencanaan/rollback-hotspots": "disaster_hotspot_clustering",
    "/api/ml/kebencanaan/deactivate-hotspots": "disaster_hotspot_clustering",
    "/api/ml/kebencanaan/verify-hotspots": "disaster_hotspot_clustering",
}


@app.middleware("http")
async def reject_deprecated_legacy_targets(
    request: Request,
    call_next: RequestResponseEndpoint,
) -> Response:
    target_code = LEGACY_ROUTE_TARGETS.get(request.url.path.rstrip("/"))
    if target_code and not legacy_targets_allowed():
        return JSONResponse(
            status_code=410,
            content={
                "status": "error",
                "code": "LEGACY_TARGET_DEPRECATED",
                "message": (
                    f"Target legacy '{target_code}' telah deprecated dan tidak boleh digunakan untuk "
                    "training, aktivasi, rollback, atau inferensi."
                ),
                "data": None,
            },
        )
    return await call_next(request)


@app.middleware("http")
async def correlate_ml_requests(
    request: Request,
    call_next: RequestResponseEndpoint,
) -> Response:
    supplied_id = request.headers.get("X-Request-Id") or request.headers.get("X-Correlation-ID") or ""
    correlation_id = supplied_id if _CORRELATION_ID_PATTERN.fullmatch(supplied_id) else str(uuid.uuid4())
    request.state.request_id = correlation_id
    request.state.correlation_id = correlation_id
    started_at = time.perf_counter()

    try:
        response = await call_next(request)
    except Exception:
        _API_LOGGER.error(
            "ML API request failed.",
            extra={
                "correlation_id": correlation_id,
                "method": request.method,
                "path": request.url.path,
                "error_code": "INTERNAL_ERROR",
            },
        )
        raise

    response.headers["X-Correlation-ID"] = correlation_id
    response.headers["X-Request-Id"] = correlation_id
    _API_LOGGER.info(
        "ML API request completed.",
        extra={
            "correlation_id": correlation_id,
            "method": request.method,
            "path": request.url.path,
            "status_code": response.status_code,
            "duration_ms": round((time.perf_counter() - started_at) * 1000, 2),
        },
    )

    return response


# Seluruh endpoint ML dilindungi API key internal dan pemeriksaan anti-PII.
ML_DEPENDENCIES = [Depends(require_ml_api_key), Depends(reject_pii_payload)]

app.include_router(
    kependudukan.router,
    prefix="/api/ml/kependudukan",
    tags=["Kependudukan"],
    dependencies=ML_DEPENDENCIES,
)
app.include_router(
    kesehatan.router,
    prefix="/api/ml/kesehatan",
    tags=["Kesehatan"],
    dependencies=ML_DEPENDENCIES,
)
app.include_router(
    pendidikan.router,
    prefix="/api/ml/pendidikan",
    tags=["Pendidikan"],
    dependencies=ML_DEPENDENCIES,
)
app.include_router(
    pertanian.router,
    prefix="/api/ml/pertanian",
    tags=["Pertanian"],
    dependencies=ML_DEPENDENCIES,
)
app.include_router(
    kebencanaan.router,
    prefix="/api/ml/kebencanaan",
    tags=["Kebencanaan"],
    dependencies=ML_DEPENDENCIES,
)
app.include_router(
    datasets.router,
    prefix="/api/ml/datasets",
    tags=["Dataset Validation"],
    dependencies=[Depends(require_ml_api_key)],
)
app.include_router(
    training_control.router,
    prefix="/api/ml/training",
    tags=["Training Control"],
    dependencies=[Depends(require_ml_api_key)],
)


@app.get("/")
def root():
    return {
        "status": "success",
        "message": "Geoportal ML Service is running!",
    }


@app.get("/api/ml/pipelines", dependencies=[Depends(require_ml_api_key)], tags=["Pipeline Registry"])
def list_pipelines():
    return training_control.list_canonical_pipelines()


@app.get("/health")
def health():
    return {
        "status": "success",
        "service": "geoportal-ml",
        "message": "ML Service is running.",
    }


def _check_bundle_ready(
    model_path,
    metadata_path,
    *,
    expected_sector: str,
    expected_target: str,
) -> tuple[str, str | None]:
    try:
        if not model_path.is_file() or not metadata_path.is_file():
            return "unavailable", "Active model artifact atau metadata tidak ditemukan."

        meta = json.loads(metadata_path.read_text(encoding="utf-8"))
        if not isinstance(meta, dict):
            return "unavailable", "Metadata active model tidak valid."
        if meta.get("rejected") is True:
            return "unavailable", "Active model artifact berstatus rejected."
        if meta.get("deactivated") is True:
            return "unavailable", "Active model artifact telah dinonaktifkan."
        if meta.get("active") is not True:
            return "unavailable", "Artifact tidak ditandai sebagai active."
        if meta.get("sector") != expected_sector:
            return "unavailable", "Metadata sector tidak cocok dengan target."
        metadata_target = meta.get("target_code") or meta.get("target")
        if metadata_target != expected_target:
            return "unavailable", "Metadata target tidak cocok dengan target yang diminta."

        expected_checksum = meta.get("checksum")
        if not isinstance(expected_checksum, str) or len(expected_checksum) != 64:
            return "unavailable", "Metadata artifact tidak memiliki checksum SHA-256."
        digest = hashlib.sha256()
        with model_path.open("rb") as artifact:
            for chunk in iter(lambda: artifact.read(65536), b""):
                digest.update(chunk)
        if digest.hexdigest() != expected_checksum.lower():
            return "unavailable", "Checksum artifact tidak cocok dengan metadata."
    except (OSError, json.JSONDecodeError):
        return "unavailable", "Artifact atau metadata tidak dapat dibaca."

    return "available", None


def _artifact_storage_writable(path) -> bool:
    directory = path
    while not directory.exists() and directory != directory.parent:
        directory = directory.parent
    return directory.is_dir() and os.access(directory, os.W_OK | os.X_OK)


def _collect_registered_paths(routes, prefix: str = "") -> set[str]:
    paths: set[str] = set()
    for route in routes:
        route_path = getattr(route, "path", None)
        if isinstance(route_path, str):
            paths.add(f"{prefix}{route_path}" if prefix else route_path)

        nested_routes = getattr(route, "routes", None)
        if nested_routes:
            nested_prefix = (
                f"{prefix}{route_path}"
                if isinstance(route_path, str) and route_path != "/"
                else prefix
            )
            paths.update(_collect_registered_paths(nested_routes, nested_prefix))

        original_router = getattr(route, "original_router", None)
        if original_router is not None:
            include_context = getattr(route, "include_context", None)
            router_prefix = getattr(include_context, "prefix", "") or ""
            paths.update(
                _collect_registered_paths(
                    getattr(original_router, "routes", []),
                    f"{prefix}{router_prefix}",
                )
            )
    return paths


def _training_capability(target_code: str, registered_paths: set[str]) -> dict:
    pipeline = CANONICAL_PIPELINE_REGISTRY[target_code]
    reasons = []
    train_path = pipeline["train_path"]
    if train_path not in registered_paths:
        reasons.append("Route training tidak terdaftar.")

    required_modules = ["sklearn", "pandas", "numpy", "joblib"]
    if target_code == "population_forecast":
        required_modules.append("statsmodels")
    dependencies = {
        module_name: importlib.util.find_spec(module_name) is not None
        for module_name in required_modules
    }
    for module_name, available in dependencies.items():
        if not available:
            reasons.append(f"Dependency {module_name} tidak tersedia.")

    artifact_directory = {
        "population_cluster": kependudukan.ARTIFACT_DIR,
        "population_forecast": kependudukan.FORECAST_ARTIFACT_DIR,
        "education_indicator_rf": pendidikan.RF_ARTIFACT_DIR,
        "agriculture_region_cluster": pertanian.CLUSTER_ARTIFACT_DIR,
        "health_region_cluster": kesehatan.CLUSTER_ARTIFACT_DIR,
        "disaster_risk_classification": kebencanaan.RF_ARTIFACT_DIR,
    }[target_code]
    if not _artifact_storage_writable(artifact_directory):
        reasons.append("Penyimpanan artifact tidak dapat ditulisi.")

    return {
        "available": not reasons,
        "dependency_available": all(dependencies.values()),
        "dependencies": dependencies,
        "reasons": reasons,
        "route": train_path,
        "algorithm": pipeline["algorithms"],
    }


@app.get("/ready")
def readiness():
    """Check availability of the reconstructed active ML model artifacts per sector and target."""
    models = {
        "kependudukan": "unavailable",
        "kesehatan": "unavailable",
        "pendidikan": "unavailable",
        "pertanian": "unavailable",
        "kebencanaan": "unavailable",
    }

    population_model_load_error = None
    try:
        kependudukan.load_model()
        models["kependudukan"] = "available"
    except Exception as exc:
        population_model_load_error = type(exc).__name__

    target_checks = {
        "population_forecast": _check_bundle_ready(
            kependudukan.FORECAST_MODEL_PATH,
            kependudukan.FORECAST_METADATA_PATH,
            expected_sector="kependudukan",
            expected_target="population_forecast",
        ),
        "education_indicator_rf": _check_bundle_ready(
            pendidikan.RF_MODEL_PATH,
            pendidikan.RF_METADATA_PATH,
            expected_sector="pendidikan",
            expected_target="education_indicator_rf",
        ),
        "agriculture_region_cluster": _check_bundle_ready(
            pertanian.CLUSTER_MODEL_PATH,
            pertanian.CLUSTER_METADATA_PATH,
            expected_sector="pertanian",
            expected_target="agriculture_region_cluster",
        ),
        "health_region_cluster": _check_bundle_ready(
            kesehatan.CLUSTER_MODEL_PATH,
            kesehatan.CLUSTER_METADATA_PATH,
            expected_sector="kesehatan",
            expected_target="health_region_cluster",
        ),
        "disaster_risk_classification": _check_bundle_ready(
            kebencanaan.RF_MODEL_PATH,
            kebencanaan.RF_METADATA_PATH,
            expected_sector="kebencanaan",
            expected_target="disaster_risk_classification",
        ),
    }
    models["pendidikan"] = target_checks["education_indicator_rf"][0]
    models["pertanian"] = target_checks["agriculture_region_cluster"][0]
    models["kesehatan"] = target_checks["health_region_cluster"][0]
    models["kebencanaan"] = target_checks["disaster_risk_classification"][0]

    legacy_edu = "unavailable"
    legacy_edu_load_error = None
    if legacy_targets_allowed():
        try:
            pendidikan.load_active_model()
            legacy_edu = "available"
        except Exception as exc:
            legacy_edu_load_error = type(exc).__name__

    targets = {
        "population_cluster": models["kependudukan"],
        **{target_code: check[0] for target_code, check in target_checks.items()},
    }
    registered_paths = _collect_registered_paths(app.routes)
    target_capabilities = {}
    for target_code, inference_status in targets.items():
        training = _training_capability(target_code, registered_paths)
        if inference_status == "available":
            inference_reason = None
            inference_reason_code = None
        elif target_code == "population_cluster" and population_model_load_error:
            inference_reason = (
                "Model aktif kependudukan tidak dapat dimuat "
                f"({population_model_load_error})."
            )
            inference_reason_code = "ACTIVE_MODEL_LOAD_FAILED"
        elif target_code == "population_cluster":
            inference_reason = "Model aktif kependudukan belum dapat dimuat."
            inference_reason_code = "MODEL_NOT_AVAILABLE"
        else:
            inference_reason = target_checks[target_code][1]
            inference_reason_code = "MODEL_NOT_AVAILABLE"

        target_capabilities[target_code] = {
            "training": training["available"],
            "dependency_available": training["dependency_available"],
            "dependencies": training["dependencies"],
            "training_reasons": training["reasons"],
            "training_route": training["route"],
            "algorithms": training["algorithm"],
            "inference": inference_status == "available",
            "inference_reason": inference_reason,
            "inference_reason_code": inference_reason_code,
        }

    artifact_storage_available = all(
        _artifact_storage_writable(path)
        for path in (
            kependudukan.ARTIFACT_DIR,
            kependudukan.FORECAST_ARTIFACT_DIR,
            pendidikan.RF_ARTIFACT_DIR,
            pertanian.CLUSTER_ARTIFACT_DIR,
            kesehatan.CLUSTER_ARTIFACT_DIR,
            kebencanaan.RF_ARTIFACT_DIR,
        )
    )
    runtime_dependencies = {
        module_name: importlib.util.find_spec(module_name) is not None
        for module_name in (
            "fastapi",
            "uvicorn",
            "pandas",
            "numpy",
            "sklearn",
            "scipy",
            "statsmodels",
            "joblib",
            "openpyxl",
        )
    }
    inference_available = any(
        capability["inference"]
        for capability in target_capabilities.values()
    )
    training_available = any(
        capability["training"]
        for capability in target_capabilities.values()
    )
    all_training_available = all(
        capability["training"]
        for capability in target_capabilities.values()
    )
    all_inference_available = all(
        capability["inference"]
        for capability in target_capabilities.values()
    )
    if not inference_available and not training_available:
        status = "unavailable"
        status_code = 503
    elif not all_inference_available or not all_training_available or not artifact_storage_available:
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
            "targets": targets,
            "capabilities": {
                "service_available": True,
                "training_available": training_available,
                "all_targets_training_available": all_training_available,
                "inference_available": inference_available,
                "all_targets_inference_available": all_inference_available,
                "artifact_storage_available": artifact_storage_available,
                "dependencies": runtime_dependencies,
            },
            "target_capabilities": target_capabilities,
            "legacy_targets": {
                "student_distribution_cluster": "deprecated" if not legacy_targets_allowed() else legacy_edu,
                "agricultural_productivity": "deprecated",
                "health_risk_classification": "deprecated",
                "disaster_hotspot_clustering": "deprecated",
            },
            "legacy_target_load_warning": (
                f"Legacy education artifact check failed ({legacy_edu_load_error})."
                if legacy_edu_load_error
                else None
            ),
        },
    )
