#!/bin/sh
set -eu

QUEUE_WAIT_TIMEOUT="${QUEUE_WAIT_TIMEOUT:-300}"
case "$QUEUE_WAIT_TIMEOUT" in
    ''|*[!0-9]*)
        echo "QUEUE_WAIT_TIMEOUT must be a positive integer" >&2
        exit 1
        ;;
esac

case "$QUEUE_WAIT_TIMEOUT" in
    *[1-9]*)
        ;;
    *)
        echo "QUEUE_WAIT_TIMEOUT must be a positive integer" >&2
        exit 1
        ;;
esac

start_ts=$(date +%s)

until php -r '
try {
    $pdo = new PDO(
        sprintf("pgsql:host=%s;port=%s;dbname=%s;connect_timeout=3", getenv("DB_HOST"), getenv("DB_PORT") ?: "5432", getenv("DB_DATABASE")),
        getenv("DB_USERNAME"),
        getenv("DB_PASSWORD"),
        [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $exists = $pdo->query("SELECT to_regclass('\''public.jobs'\'') IS NOT NULL")->fetchColumn();
    exit($exists ? 0 : 1);
} catch (Throwable $e) {
    exit(1);
}
' 2>/dev/null; do
    now_ts=$(date +%s)
    if [ $((now_ts - start_ts)) -ge "$QUEUE_WAIT_TIMEOUT" ]; then
        echo "Queue table 'jobs' not available after ${QUEUE_WAIT_TIMEOUT}s" >&2
        exit 1
    fi
    sleep 3
done

exec php artisan queue:work database --queue=predictions,training,default --sleep=3 --tries=3 --timeout=600
