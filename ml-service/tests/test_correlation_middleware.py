import re

from fastapi.testclient import TestClient

from main import app


def test_correlation_id_is_echoed_for_internal_tracing() -> None:
    correlation_id = "d48ecac4-60cb-41aa-b678-b1c4786eaf29"

    response = TestClient(app).get(
        "/health",
        headers={"X-Correlation-ID": correlation_id},
    )

    assert response.status_code == 200
    assert response.headers["X-Correlation-ID"] == correlation_id


def test_invalid_correlation_id_is_replaced_with_safe_uuid() -> None:
    response = TestClient(app).get(
        "/health",
        headers={"X-Correlation-ID": "invalid/correlation"},
    )

    assert response.status_code == 200
    assert re.fullmatch(
        r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}",
        response.headers["X-Correlation-ID"],
    )
