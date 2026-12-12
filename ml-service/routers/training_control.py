from datetime import datetime, timezone
import json
import os
from pathlib import Path
import threading
import uuid
from fastapi import APIRouter, HTTPException

from routers._artifact_utils import (
    CANONICAL_PIPELINE_REGISTRY,
    resolve_artifact_paths,
    validate_job_uuid,
)

router = APIRouter(tags=["Training Control"])

BASE_DIR, _ARTIFACT_ROOT = resolve_artifact_paths(Path(__file__).resolve().parents[1])
RUNTIME_JOBS_DIR = _ARTIFACT_ROOT / ".runtime_jobs"
_LOCK = threading.Lock()


def _job_state_path(job_uuid: str) -> Path:
    safe_uuid = validate_job_uuid(job_uuid)
    resolved_dir = RUNTIME_JOBS_DIR.resolve()
    target = (resolved_dir / f"{safe_uuid}.json").resolve()
    if not target.is_relative_to(resolved_dir):
        raise HTTPException(status_code=422, detail="Referensi job_uuid tidak valid.")
    return target


def _read_job_state(path: Path) -> dict | None:
    try:
        state = json.loads(path.read_text(encoding="utf-8"))
    except FileNotFoundError:
        return None
    except (OSError, UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise HTTPException(
            status_code=503,
            detail={
                "code": "TRAINING_STATUS_UNAVAILABLE",
                "message": "Status runtime training job tidak dapat dibaca.",
            },
        ) from exc

    if not isinstance(state, dict):
        raise HTTPException(
            status_code=503,
            detail={
                "code": "TRAINING_STATUS_UNAVAILABLE",
                "message": "Format status runtime training job tidak valid.",
            },
        )

    return state


def record_job_stage(
    job_uuid: str,
    stage: str,
    extra: dict | None = None,
) -> dict:
    path = _job_state_path(job_uuid)
    with _LOCK:
        path.parent.mkdir(parents=True, exist_ok=True)
        existing = _read_job_state(path) or {}

        now_iso = datetime.now(timezone.utc).isoformat()
        history = list(existing.get("stage_history") or [])
        if not history or history[-1].get("stage") != stage:
            entry = {"stage": stage, "timestamp_utc": now_iso}
            if extra and extra.get("error_code"):
                entry["error_code"] = str(extra["error_code"])
            history.append(entry)
        state = {
            **existing,
            "job_uuid": validate_job_uuid(job_uuid),
            "stage": stage,
            "stage_history": history,
            "updated_at_utc": now_iso,
            "started_at_utc": existing.get("started_at_utc") or now_iso,
        }
        if extra:
            state.update(extra)

        tmp_path = path.parent / f".{path.name}.{uuid.uuid4().hex}.tmp"
        try:
            tmp_path.write_text(json.dumps(state, ensure_ascii=False, indent=2), encoding="utf-8")
            os.replace(tmp_path, path)
        finally:
            tmp_path.unlink(missing_ok=True)
        return state


def is_job_cancelled(job_uuid: str) -> bool:
    state = _read_job_state(_job_state_path(job_uuid))
    return bool(state and state.get("cancel_requested") is True)


def ensure_not_cancelled(job_uuid: str) -> None:
    if is_job_cancelled(job_uuid):
        record_job_stage(job_uuid, "CANCELLED", {"completed_at_utc": datetime.now(timezone.utc).isoformat()})
        raise HTTPException(
            status_code=422,
            detail={
                "code": "TRAINING_CANCELLED",
                "message": "Proses training dibatalkan secara kooperatif sesuai permintaan Admin ML.",
            },
        )


@router.post("/cancel/{job_uuid}")
def cancel_training_job(job_uuid: str):
    state = record_job_stage(
        job_uuid,
        "CANCEL_REQUESTED",
        {
            "cancel_requested": True,
            "cancel_requested_at_utc": datetime.now(timezone.utc).isoformat(),
        },
    )
    return {
        "status": "success",
        "data": state,
    }


@router.get("/status/{job_uuid}")
def get_training_job_status(job_uuid: str):
    path = _job_state_path(job_uuid)
    state = _read_job_state(path)
    if state is None:
        raise HTTPException(
            status_code=404,
            detail="Status runtime training job tidak ditemukan di ML Service.",
        )
    return {
        "status": "success",
        "data": state,
    }


@router.get("/pipelines")
def list_canonical_pipelines():
    return {
        "status": "success",
        "data": CANONICAL_PIPELINE_REGISTRY,
    }
