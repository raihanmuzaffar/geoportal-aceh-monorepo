#!/bin/sh
set -eu

: "${DB_HOST:?DB_HOST is required}"
: "${DB_PORT:=5432}"
: "${DB_DATABASE:?DB_DATABASE is required}"
: "${DB_USERNAME:?DB_USERNAME is required}"
: "${DB_PASSWORD:?DB_PASSWORD is required}"

DB_WAIT_TIMEOUT="${DB_WAIT_TIMEOUT:-120}"
elapsed=0

until php -r '
try {
    new PDO(
        sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_DATABASE")),
        getenv("DB_USERNAME"),
        getenv("DB_PASSWORD"),
        [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    exit(0);
} catch (Throwable $e) {
    exit(1);
}
' 2>/dev/null; do
    if [ "$elapsed" -ge "$DB_WAIT_TIMEOUT" ]; then
        echo "Database ${DB_HOST}:${DB_PORT}/${DB_DATABASE} not reachable after ${DB_WAIT_TIMEOUT}s" >&2
        exit 1
    fi
    sleep 3
    elapsed=$((elapsed + 3))
done

exec "$@"
