from fastapi import APIRouter
from fastapi.responses import JSONResponse
from pydantic import BaseModel


router = APIRouter(tags=["Kesehatan"])


class KesehatanRequest(BaseModel):
    jumlah_penduduk: int
    jumlah_faskes: int
    rasio_dokter_per_1000: float


@router.post("/predict-risk")
def predict_health_risk(data: KesehatanRequest):
    return JSONResponse(
        status_code=501,
        content={
            "status": "error",
            "code": "MODEL_NOT_AVAILABLE",
            "message": "Model prediksi risiko kesehatan belum tersedia.",
            "data": None,
        },
    )
