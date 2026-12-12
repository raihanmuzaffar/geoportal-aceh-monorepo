#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="${1:-$ROOT/.env.qa}"
COMPOSE_FILE="$ROOT/docker-compose.qa.yml"

fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }

read_env() {
    awk -v key="$1" '
        $0 ~ "^[[:space:]]*" key "=" {
            sub(/^[^=]*=/, "", $0)
            sub(/[[:space:]]*$/, "", $0)
            print
            exit
        }
    ' "$ENV_FILE" | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"
}

[ -f "$ENV_FILE" ] || fail "environment file missing: $ENV_FILE (copy .env.qa.example)"
[ -f "$COMPOSE_FILE" ] || fail "compose file missing: $COMPOSE_FILE"

# Normalize relative ENV_FILE to ./path or absolute path for Compose bind mount
case "$ENV_FILE" in
    /*|./*|../*) RESOLVED_ENV_FILE="$ENV_FILE" ;;
    *) RESOLVED_ENV_FILE="./$ENV_FILE" ;;
esac

[ "$(read_env APP_ENV)" = "qa" ] || fail "APP_ENV must be exactly qa"
[ "$(read_env APP_DEBUG)" = "false" ] || fail "APP_DEBUG must be false in QA to prevent stack trace leaks"
[ "$(read_env DB_CONNECTION)" = "pgsql" ] || fail "DB_CONNECTION must be pgsql"
[ "$(read_env DB_HOST)" = "db" ] || fail "DB_HOST must target isolated Compose service 'db'"
[ "$(read_env DB_DATABASE)" = "geoportal_qa" ] || fail "DB_DATABASE must be exactly geoportal_qa (never geoportal)"
[ "$(read_env DB_USERNAME)" = "geoportal_qa" ] || fail "DB_USERNAME must be exactly geoportal_qa"

for key in APP_KEY DB_PASSWORD ML_SERVICE_API_KEY; do
    value="$(read_env "$key")"
    [ -n "$value" ] || fail "$key is empty"
    case "$value" in
        CHANGE_ME*|secret|password|geoportal*) fail "$key still uses an unsafe placeholder or default" ;;
    esac
done

roles=(ADMIN ADMIN_ML OPERATOR ANALIS USER)
if [ "$(read_env ML_ENFORCE_MAKER_CHECKER)" = "true" ] || [ -n "$(read_env QA_ADMIN_ML_REVIEWER_EMAIL)" ]; then
    roles+=(ADMIN_ML_REVIEWER)
fi

for role in "${roles[@]}"; do
    name_val="$(read_env "QA_${role}_NAME")"
    email_val="$(read_env "QA_${role}_EMAIL")"
    pass_key="QA_${role}_PASSWORD"
    pass_val="$(read_env "$pass_key")"
    [ -n "$name_val" ] || fail "QA_${role}_NAME is empty"
    [ -n "$email_val" ] || fail "QA_${role}_EMAIL is empty"
    [ "${#pass_val}" -ge 12 ] || fail "$pass_key must be at least 12 characters"
    case "$pass_val" in
        CHANGE_ME*|secret|password|123456*) fail "$pass_key still uses an unsafe placeholder" ;;
    esac
done

for port_key in QA_HTTP_PORT QA_FRONTEND_PORT; do
    p="$(read_env "$port_key")"
    case "$p" in
        ""|80|443|8000|8001|8088|5173|5432|6379)
            fail "$port_key ($p) must not be empty or reuse an active main/demo port"
            ;;
    esac
done

[ "$(read_env QA_HTTP_PORT)" != "$(read_env QA_FRONTEND_PORT)" ] || fail "QA_HTTP_PORT and QA_FRONTEND_PORT must differ"

export QA_ENV_FILE="$RESOLVED_ENV_FILE"

docker compose \
    --project-name geoportal-aceh-qa \
    --env-file "$RESOLVED_ENV_FILE" \
    -f "$COMPOSE_FILE" \
    config --quiet

printf 'preflight OK: QA configuration valid; no containers were started or changed.\n'
