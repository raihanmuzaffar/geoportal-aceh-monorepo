#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="${1:-$ROOT/.env.qa}"
COMPOSE_FILE="$ROOT/docker-compose.qa.yml"
CONFIG_JSON="$(mktemp)"
trap 'rm -f "$CONFIG_JSON"' EXIT

[ -f "$ENV_FILE" ] || { printf 'FAIL: environment file missing: %s\n' "$ENV_FILE" >&2; exit 1; }

case "$ENV_FILE" in
    /*|./*|../*) RESOLVED_ENV_FILE="$ENV_FILE" ;;
    *) RESOLVED_ENV_FILE="./$ENV_FILE" ;;
esac

export QA_ENV_FILE="$RESOLVED_ENV_FILE"

docker compose \
    --project-name geoportal-aceh-qa \
    --env-file "$RESOLVED_ENV_FILE" \
    -f "$COMPOSE_FILE" \
    config --format json > "$CONFIG_JSON"

python3 - "$CONFIG_JSON" "$RESOLVED_ENV_FILE" <<'PY'
import json
import sys

config_path, env_path = sys.argv[1], sys.argv[2]
config = json.load(open(config_path, encoding="utf-8"))
services = config["services"]


def read_env(key):
    prefix = key + "="
    for line in open(env_path, encoding="utf-8"):
        line = line.strip()
        if line.startswith(prefix):
            return line.split("=", 1)[1].strip().strip('"').strip("'")
    return ""


assert config.get("name") == "geoportal-aceh-qa", "compose project name must be geoportal-aceh-qa"
assert read_env("DB_DATABASE") == "geoportal_qa", "DB_DATABASE must be geoportal_qa"
assert read_env("DB_USERNAME") == "geoportal_qa", "DB_USERNAME must be geoportal_qa"
assert read_env("DB_HOST") == "db", "DB_HOST must be isolated Compose service 'db'"
assert read_env("APP_ENV") == "qa", "APP_ENV must be qa"

# Ensure no fixed container_name collides with main geoportal-* containers
for svc_name, svc in services.items():
    cname = svc.get("container_name") or ""
    assert not cname.startswith("geoportal-") or cname.startswith("geoportal-aceh-qa"), (
        f"{svc_name} defines conflicting container_name {cname!r}"
    )

# Data and internal ML services must never publish host ports
for service in ("db", "redis", "ml-service", "app", "queue"):
    assert not services[service].get("ports"), f"{service} must not publish host ports"

# Web surfaces must bind strictly to loopback on non-main ports
FORBIDDEN_PORTS = {"80", "443", "8000", "8001", "8088", "5173", "5432", "6379"}
for service in ("nginx", "frontend"):
    ports = services[service].get("ports") or []
    assert len(ports) == 1, f"{service} must publish exactly one loopback port"
    for port in ports:
        assert port.get("host_ip") == "127.0.0.1", f"{service} must bind to 127.0.0.1"
        assert str(port.get("published")) not in FORBIDDEN_PORTS, (
            f"{service} reuses a main/demo stack port: {port.get('published')}"
        )

# Verify app & queue isolate storage, bootstrap/cache, and Laravel env loading
for php_svc in ("app", "queue"):
    svc_env = services[php_svc].get("environment") or {}
    assert svc_env.get("LARAVEL_LOAD_ENV_PATH") == "/etc/geoportal-qa", (
        f"{php_svc} must set LARAVEL_LOAD_ENV_PATH=/etc/geoportal-qa"
    )
    assert svc_env.get("LARAVEL_LOAD_ENV_FILE") == ".env.qa", (
        f"{php_svc} must set LARAVEL_LOAD_ENV_FILE=.env.qa"
    )
    targets = {v.get("target") for v in (services[php_svc].get("volumes") or []) if isinstance(v, dict)}
    for required_target in ("/etc/geoportal-qa/.env.qa", "/var/www/html/storage", "/var/www/html/bootstrap/cache"):
        assert required_target in targets, f"{php_svc} missing isolated mount for {required_target}"

# Verify ml-service mounts source read-only and isolates /app/artifacts
ml_vols = {v.get("target"): v for v in (services["ml-service"].get("volumes") or []) if isinstance(v, dict)}
assert ml_vols.get("/app", {}).get("read_only") is True, "ml-service /app source mount must be read_only"
assert "/app/artifacts" in ml_vols, "ml-service must isolate /app/artifacts in a QA volume"

# Verify all named volumes are non-external and project-scoped to geoportal-aceh-qa_
expected_volumes = {
    "qa_postgres_data",
    "qa_redis_data",
    "qa_backend_storage",
    "qa_bootstrap_cache",
    "qa_ml_artifacts",
    "qa_frontend_node_modules",
}
actual_volumes = set((config.get("volumes") or {}).keys())
assert expected_volumes.issubset(actual_volumes), f"missing QA volumes: {expected_volumes - actual_volumes}"
for name, volume in (config.get("volumes") or {}).items():
    assert not volume.get("external"), f"volume {name} must not be external"
    assert str(volume.get("name", "")).startswith("geoportal-aceh-qa_"), (
        f"volume {name} is not project-scoped"
    )

network = (config.get("networks") or {}).get("qa-net") or {}
assert network.get("name") == "geoportal-aceh-qa-net", "QA network must be geoportal-aceh-qa-net"

print("isolation OK: project, env shadowing, storage/cache/artifact volumes, loopback ports, and network are QA-scoped.")
PY
