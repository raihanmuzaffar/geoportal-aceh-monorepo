from fastapi import APIRouter
from fastapi.responses import JSONResponse
from pydantic import BaseModel


router = APIRouter(tags=["Pertanian"])


class PertanianRequest(BaseModel):
    curah_hujan_mm: float
    suhu_rata_rata: float
    ph_tanah: float


@router.post("/recommend-crop")
def recommend_crop(data: PertanianRequest):
    return JSONResponse(
        status_code=501,
        content={
            "status": "error",
            "code": "MODEL_NOT_AVAILABLE",
            "message": "Model rekomendasi tanaman belum tersedia.",
            "data": None,
        },
    )
