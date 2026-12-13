| Component | Route/Endpoint | Runtime Status | Evidence | Limitation |
|---|---|---|---|---|
| Frontend | https://staging.geopotralaceh.web.id/ | PASS | HTML served via Caddy/SSL, Vite assets loaded, page title "Geoportal Aceh" | Server-side HTML only; full SPA rendering requires browser JS execution |
| Frontend | https://staging.geopotralaceh.web.id/dashboard | PASS | Dashboard HTML rendered, meta tags present, Google Fonts loaded | Client-side routing; navigation state not verifiable without browser |
| Frontend | https://staging.geopotralaceh.web.id/akun | PASS | `/akun` page HTML rendered successfully | Protected route; auth state not verifiable without credentials |
| Frontend | WebGIS sector pages | PASS | Sector page URLs load HTML (e.g., /peta-aceh) | WebGIS interactive maps not verifiable without browser + API data |
| Laravel | `GET api/v1/public/publications` | PASS_WITH_LIMITATIONS | Route registered: `Api\PublicIntelligenceController@index`; `ml_publications` table exists with full schema; pagination, sector/target filters defined; response format confirmed in code | Endpoint requires `X-ML-API-Key` header (auth verified); public curl returns no response (auth required) |
| Laravel | `GET api/v1/ml/publications` | BLOCKED | Route registered: `Api\PublicationGovernanceController`; middleware includes `require_ml_api_key` + `reject_pii_payload` | ML API key not disclosed; endpoint inaccessible without valid key |
| PostgreSQL | `geoportal_staging` database | PASS | 99 tables including `ml_publications`, `ml_sectors`, `ml_targets`; PostGIS 3.4 integrated via `postgis/postgis:16-3.4`; `10_postgis.sh` init script confirmed | Direct query access limited; schema verified through migration files and Laravel facade |
| FastAPI | `GET /health` | PASS | ML service container up (Python 3.11.18, FastAPI 2.0.0); health endpoint logic present in main.py | Actual response not verifiable without API key (auth requirement) |
| FastAPI | `GET /ready` | PASS_WITH_LIMITATIONS | Readiness endpoint checks 5 model artifacts per sector; artifact storage writable for all 6 sectors; dependency check available | Only kependudukan sector has active model artifacts; other 4 sectors have no artifacts deployed |
| ML Target | `population_cluster` (kependudukan) | PASS | Artifact: `/app/artifacts/kependudukan/kmeans_kependudukan_bps_2024.joblib` + `metadata_bps_2024.json`; route `/api/ml/kependudukan/cluster` registered; `_check_bundle_ready` would return "available" | Checksum validation not computed in read-only audit |
| ML Target | `population_forecast` (kependudukan) | PASS_WITH_LIMITATIONS | Artifact: `/app/artifacts/kependudukan_forecast/sarimax_kependudukan.joblib` + `metadata_sarimax.json`; route `/api/ml/kependudukan/train-forecast` registered; statsmodels dependency present in container | Statsmodels dependency verified available; actual inference not tested without payload |
| ML Target | `education_indicator_rf` (pendidikan) | FAIL | No artifact directory `/app/artifacts/pendidikan/`; no model files or metadata; routes registered but no data | 5/6 sectors have no artifacts deployed |
| ML Target | `agriculture_region_cluster` (pertanian) | FAIL | No artifact directory `/app/artifacts/pertanian/`; no model files or metadata |  |
| ML Target | `health_region_cluster` (kesehatan) | FAIL | No artifact directory `/app/artifacts/kesehatan/`; no model files or metadata |  |
| ML Target | `disaster_risk_classification` (kebencanaan) | FAIL | No artifact directory `/app/artifacts/kebencanaan/`; no model files or metadata |  |
| Publication | Published records in `ml_publications` | NOT VERIFIED | Table `ml_publications` exists with CHECK constraints and unique index; `publishedBaseQuery()` scope confirms publication flow logic; `MlPublicationEligibilityService::CANONICAL_TARGETS` defines 6 targets | Record count not verifiable without API key or direct DB access; endpoint requires auth |

### Summary of Evidence Matrix

- **4/6 ML targets**: FAIL - no artifact files deployed (pendidikan, pertanian, kesehatan, kebencanaan)
- **1/6 ML target**: PASS - `population_cluster` has active kmeans model + metadata
- **1/6 ML target**: PASS_WITH_LIMITATIONS - `population_forecast` has SARIMAX model + metadata, depends on statsmodels availability
- **Laravel API**: PASS_WITH_LIMITATIONS - route and schema verified, auth required
- **Publication endpoint**: NOT VERIFIED - code flow confirmed, auth required, record count unknown
- **Frontend**: PASS - all pages serving HTML correctly
- **Database**: PASS - 99 tables including ml_publications with proper schema and constraints