# Staging — Dokploy v0.31.12 / Docker Swarm / GHCR

Compose file: `docker-compose.dokploy.yml`
Compose Type in Dokploy: **Stack** (`docker stack deploy`). `build:` is not supported in Stack mode.
Domain: attach in Dokploy UI to service `nginx`, container port `80`.
Network: `dokploy-network` must already exist (external). Verify its name before deploy.
Volumes are stack-scoped; Docker prefixes the stack name (`<stack>_gpa_stg_*`).
Registry: GHCR images are private by default; configure registry auth on the Swarm node and verify
the deploy path passes `--with-registry-auth`.

## Required Dokploy environment (names only)

| Variable | Notes |
|---|---|
| `REGISTRY` | `ghcr.io/raihanmuzaffar` |
| `IMAGE_TAG` | Immutable commit SHA produced by the workflow |
| `APP_KEY` | Generate once; never commit |
| `APP_URL` | `https://<staging-host>` |
| `DB_PORT` | `5432` |
| `DB_USERNAME` | Staging role, not the main DB role |
| `DB_PASSWORD` | Staging-only secret |
| `REDIS_PORT` | `6379` |
| `ML_SERVICE_API_KEY` | Same value in app/queue and ml-service |
| `CORS_ALLOWED_ORIGINS` | `https://<staging-host>` |
| `SANCTUM_STATEFUL_DOMAINS` | `<staging-host>` |
| `TRUSTED_PROXIES` | Traefik network CIDR; never `*` |
| `ADMIN_NAME` / `ADMIN_EMAIL` / `ADMIN_PASSWORD` | Seed account, strong password |
| `ADMIN_ML_NAME` / `ADMIN_ML_EMAIL` / `ADMIN_ML_PASSWORD` | Seed account, strong password |

Fixed in compose (non-secret): `APP_ENV=production`, `APP_DEBUG=false`, `DB_DATABASE=geoportal_staging`,
`DB_READ_ONLY=false`, `SESSION_SECURE_COOKIE=true`, `DB_QUEUE_RETRY_AFTER=780`.

Optional: `BPS_API_KEY` for `ml-service` only if BPS integration is enabled.

## Manual steps (not automated here)

1. Push to `staging-deploy`; CI builds and pushes three GHCR images tagged with the commit SHA.
2. In Dokploy, create a Stack service pointing at this compose file and set the environment above.
3. Set `IMAGE_TAG` to the pushed commit SHA.
4. Deploy once; verify `docker network inspect dokploy-network` and registry auth.
5. Run migrations/seeds manually in the app container as `www-data` (never automatically):
   `docker exec -u www-data <app-container> php artisan migrate --force`,
   `docker exec -u www-data <app-container> php artisan db:seed --force`,
   `docker exec -u www-data <app-container> php artisan db:seed --class=BpsAcehRegionSeeder --force`.
   The queue healthcheck needs the `jobs` table, so it may restart until migrations finish.
6. Verify `SELECT current_database()` returns `geoportal_staging` and `postgis_version()` works.

## Known limitations

- ML artifacts volume starts empty; `/ready` will report missing targets. No training/activation is automatic.
- Public storage uploads are not exposed through Nginx. The frontend has no `/storage` references.
  If needed later, add a dedicated uploads volume with an init/chown step; do not bind-mount source.
- Redis is internal-only and has no password in this stack; it is not reachable outside the overlay network.
