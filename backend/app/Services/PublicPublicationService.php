<?php

namespace App\Services;

use App\Models\MlModelVersion;
use App\Models\MlPublication;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PublicPublicationService
{
    public const SECTORS = [
        'kependudukan' => 'Kependudukan',
        'pendidikan' => 'Pendidikan',
        'pertanian' => 'Pertanian',
        'kesehatan' => 'Kesehatan',
        'kebencanaan' => 'Kebencanaan',
    ];

    public function __construct(
        private readonly GeoJsonPublicationValidator $geoValidator,
        private readonly MlPublicationGovernanceService $governanceService,
    ) {}

    /**
     * Base query strictly returning safe, active-provenance PUBLISHED publications.
     */
    public function publishedBaseQuery(?string $requiredScope = null): Builder
    {
        if (! Schema::hasTable('ml_publications')) {
            return MlPublication::query()->whereRaw('1 = 0');
        }

        $query = MlPublication::query()
            ->published()
            ->with([
                'sector:id,slug,name',
                'target:id,slug,name,task_type,unit,status',
                'modelVersion:id,ml_model_id,version,framework,algorithm,pipeline_version,status,is_active,metrics',
                'datasetVersion:id,dataset_id,version_number,status,row_count',
                'datasetVersion.dataset:id,title,source,period_year,status,deleted_at',
            ])
            ->whereIn('target_slug', array_keys(MlPublicationEligibilityService::CANONICAL_TARGETS))
            ->whereHas('target', static function (Builder $q): void {
                $q->where('status', '!=', 'deprecated');
            })
            ->whereHas('modelVersion', static function (Builder $q): void {
                $q->whereNotIn('status', [
                    MlModelVersion::STATUS_CANDIDATE,
                    MlModelVersion::STATUS_EVALUATED,
                    MlModelVersion::STATUS_APPROVED,
                    MlModelVersion::STATUS_REJECTED,
                    MlModelVersion::STATUS_DRAFT,
                    MlModelVersion::STATUS_TRAINING,
                    MlModelVersion::STATUS_FAILED,
                ]);
            })
            ->whereHas('datasetVersion', static function (Builder $q): void {
                $q->whereNotIn('status', ['rejected', 'invalid', 'superseded']);
            })
            ->whereHas('dataset', static function (Builder $q): void {
                $q->whereNull('deleted_at')
                    ->whereNotIn('status', ['rejected', 'invalid', 'superseded']);
            });

        if ($requiredScope !== null) {
            $query->whereIn('publication_scope', [MlPublication::SCOPE_PUBLIC_ALL, $requiredScope]);
        }

        return $query;
    }

    /**
     * Paginated list of strictly PUBLISHED items for public consumers.
     *
     * @param  array{sector?: string, target?: string, period?: string, per_page?: int, page?: int}  $filters
     * @return array{items: array<int, array<string, mixed>>, meta: array{current_page: int, per_page: int, total: int, last_page: int, publication_schema_ready: bool}}
     */
    public function listPublicPublications(array $filters = []): array
    {
        if (! Schema::hasTable('ml_publications')) {
            return [
                'items' => [],
                'meta' => [
                    'current_page' => 1,
                    'per_page' => 12,
                    'total' => 0,
                    'last_page' => 1,
                    'publication_schema_ready' => false,
                ],
            ];
        }

        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 12)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $query = $this->publishedBaseQuery()
            ->when(! empty($filters['sector']), fn (Builder $q) => $q->where('sector_slug', $filters['sector']))
            ->when(! empty($filters['target']), fn (Builder $q) => $q->where('target_slug', $filters['target']))
            ->when(! empty($filters['period']), fn (Builder $q) => $q->where('data_period', $filters['period']))
            ->orderByDesc('published_at')
            ->orderByDesc('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => collect($paginator->items())
                ->map(fn (MlPublication $pub): array => $this->toPublicSummaryDto($pub))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'publication_schema_ready' => true,
            ],
        ];
    }

    /**
     * Strictly PUBLISHED public dataset catalog (never leaks internal, fixture, simulated, unapproved, or PII datasets).
     *
     * @param  array{search?: ?string, sector?: ?string, tahun?: ?int, status?: ?string, per_page?: int, page?: int}  $filters
     * @return array{items: array<int, array<string, mixed>>, meta: array{current_page: int, per_page: int, total: int, last_page: int, publication_schema_ready: bool}}
     */
    public function listPublicDatasets(array $filters = []): array
    {
        if (! Schema::hasTable('ml_publications') || ! Schema::hasTable('datasets')) {
            return [
                'items' => [],
                'meta' => [
                    'current_page' => 1,
                    'per_page' => 12,
                    'total' => 0,
                    'last_page' => 1,
                    'publication_schema_ready' => Schema::hasTable('ml_publications'),
                ],
            ];
        }

        $publications = $this->publishedBaseQuery()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();

        $byDatasetId = [];
        foreach ($publications as $pub) {
            $dataset = $pub->dataset ?? $pub->datasetVersion?->dataset;
            $dsVersion = $pub->datasetVersion;
            if (! $dataset || $dataset->deleted_at !== null || ! $dsVersion) {
                continue;
            }
            $dsMeta = is_array($dsVersion->metadata) ? $dsVersion->metadata : [];
            $classification = strtoupper((string) (
                $dsMeta['provenance']['dataset_classification']
                ?? $dsMeta['dataset_contract']['dataset_classification']
                ?? ''
            ));
            if (in_array($classification, ['TEST_FIXTURE', 'SIMULATED'], true)) {
                continue;
            }
            if ((bool) ($dsMeta['data_quality_report']['pii_detection']['detected'] ?? false)) {
                continue;
            }

            if (! isset($byDatasetId[$dataset->id])) {
                $byDatasetId[$dataset->id] = $this->toPublicDatasetDto($pub, $dataset, $dsVersion);
            }
        }

        $items = array_values($byDatasetId);
        if (! empty($filters['sector'])) {
            $sec = strtolower(trim((string) $filters['sector']));
            $items = array_values(array_filter($items, static fn (array $row): bool => $row['sector'] === $sec));
        }
        if (! empty($filters['tahun'])) {
            $yr = (int) $filters['tahun'];
            $items = array_values(array_filter($items, static fn (array $row): bool => (int) ($row['period_year'] ?? 0) === $yr));
        }
        if (! empty($filters['search'])) {
            $needle = strtolower(trim((string) $filters['search']));
            $items = array_values(array_filter($items, static function (array $row) use ($needle): bool {
                $haystack = strtolower(implode(' ', [
                    (string) ($row['title'] ?? ''),
                    (string) ($row['source'] ?? ''),
                    (string) ($row['sector_name'] ?? ''),
                    (string) ($row['region_scope'] ?? ''),
                    (string) ($row['summary'] ?? ''),
                ]));

                return str_contains($haystack, $needle);
            }));
        }

        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 12)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = count($items);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $sliced = array_slice($items, $offset, $perPage);

        return [
            'items' => $sliced,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'publication_schema_ready' => true,
            ],
        ];
    }

    public function findPublicDataset(string $identifier): ?array
    {
        $res = $this->listPublicDatasets(['per_page' => 50, 'page' => 1]);
        foreach ($res['items'] as $item) {
            if ((string) $item['id'] === $identifier || (string) $item['slug'] === $identifier || (string) $item['publication_uuid'] === $identifier) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublicDatasetDto(MlPublication $pub, \App\Models\Dataset $dataset, \App\Models\DatasetVersion $dsVersion): array
    {
        $dsMeta = is_array($dsVersion->metadata) ? $dsVersion->metadata : [];
        $prov = is_array($dsMeta['provenance'] ?? null) ? $dsMeta['provenance'] : [];
        $contract = is_array($dsMeta['dataset_contract'] ?? null) ? $dsMeta['dataset_contract'] : [];

        return [
            'id' => $dataset->id,
            'slug' => "dataset-{$dataset->id}",
            'publication_uuid' => $pub->publication_uuid,
            'title' => $dataset->title,
            'summary' => $pub->summary,
            'sector' => $dataset->category,
            'sector_name' => self::SECTORS[$dataset->category] ?? $dataset->category,
            'period_year' => $dataset->period_year,
            'data_period' => $pub->data_period,
            'region_scope' => $dataset->region_scope ?: ($pub->spatial_coverage ?: 'Provinsi Aceh'),
            'source' => $prov['source_agency'] ?? $dataset->source ?? $pub->data_source,
            'license' => $prov['license_info'] ?? ($contract['license_basis'] ?? null),
            'format' => strtoupper((string) ($dsVersion->format ?: $dataset->format ?: 'CSV')),
            'row_count' => $dsVersion->row_count,
            'version_number' => $dsVersion->version_number,
            'publication_status' => MlPublication::STATUS_PUBLISHED,
            'updated_at' => ($pub->published_at ?? $dsVersion->updated_at)?->toIso8601String(),
            'download_allowed' => false,
            'limitations' => $pub->limitations,
        ];
    }

    /**
     * Fetch a single PUBLISHED publication by numeric ID or UUID. Returns null if non-PUBLISHED or missing.
     */
    public function findPublicPublication(string $identifier): ?array
    {
        if (! Schema::hasTable('ml_publications')) {
            return null;
        }

        $query = $this->publishedBaseQuery();
        if (ctype_digit($identifier)) {
            $query->where('id', (int) $identifier);
        } elseif (Str::isUuid($identifier)) {
            $query->where('publication_uuid', $identifier);
        } else {
            return null;
        }

        $pub = $query->first();

        return $pub ? $this->toPublicSummaryDto($pub, includePayload: true) : null;
    }

    /**
     * Strictly allowlisted DTO for public consumers (never leaks internal paths, full checksums, reasons, or PII).
     *
     * @return array<string, mixed>
     */
    public function toPublicSummaryDto(MlPublication $pub, bool $includePayload = false): array
    {
        $eval = $this->sanitizePublicEvaluationSummary($pub->evaluation_summary);
        $payload = $includePayload
            ? $this->sanitizePublicPayload($pub->public_payload)
            : $this->extractHighlightsOnly($pub->public_payload);

        return [
            'id' => $pub->id,
            'publication_uuid' => $pub->publication_uuid,
            'sector' => $pub->sector_slug,
            'sector_name' => self::SECTORS[$pub->sector_slug] ?? ($pub->sector?->name ?? $pub->sector_slug),
            'target' => $pub->target_slug,
            'target_name' => $pub->target?->name ?? $pub->target_slug,
            'task_type' => $pub->target?->task_type,
            'publication_status' => MlPublication::STATUS_PUBLISHED,
            'publication_scope' => $pub->publication_scope,
            'title' => $pub->title,
            'summary' => $pub->summary,
            'data_period' => $pub->data_period,
            'data_source' => $pub->data_source,
            'algorithm' => $pub->algorithm,
            'pipeline_version' => $pub->pipeline_version,
            'methodology' => $pub->methodology,
            'limitations' => $pub->limitations,
            'spatial_coverage' => $pub->spatial_coverage,
            'has_geojson' => (bool) $pub->has_geojson,
            'geojson_feature_count' => (int) $pub->geojson_feature_count,
            'analyzed_at' => $pub->analyzed_at?->toIso8601String(),
            'published_at' => $pub->published_at?->toIso8601String(),
            'model_version' => [
                'version' => $pub->modelVersion?->version,
                'framework' => $pub->modelVersion?->framework,
            ],
            'dataset' => [
                'title' => $pub->datasetVersion?->dataset?->title,
                'version_number' => $pub->datasetVersion?->version_number,
                'row_count' => $pub->datasetVersion?->row_count,
            ],
            'evaluation_summary' => $eval,
            'public_payload' => $payload,
        ];
    }

    /**
     * Internal view DTO scoped strictly to the authorized role (`admin_ml` / `admin` vs `operator` / `analis`).
     *
     * @return array<string, mixed>
     */
    public function toInternalDto(MlPublication $pub, User $viewer, bool $includeEligibilityAndApprovals = false): array
    {
        $isPrivileged = in_array($viewer->role, ['admin', 'admin_ml'], true);
        $isAdminMl = $viewer->role === 'admin_ml';

        $base = [
            'id' => $pub->id,
            'publication_uuid' => $pub->publication_uuid,
            'sector' => $pub->sector_slug,
            'sector_name' => self::SECTORS[$pub->sector_slug] ?? $pub->sector_slug,
            'target' => $pub->target_slug,
            'target_name' => $pub->target?->name ?? $pub->target_slug,
            'publication_status' => $pub->publication_status,
            'publication_scope' => $pub->publication_scope,
            'is_latest_for_target' => (bool) $pub->is_latest_for_target,
            'title' => $pub->title,
            'summary' => $pub->summary,
            'data_period' => $pub->data_period,
            'data_source' => $pub->data_source,
            'algorithm' => $pub->algorithm,
            'pipeline_version' => $pub->pipeline_version,
            'methodology' => $pub->methodology,
            'limitations' => $pub->limitations,
            'spatial_coverage' => $pub->spatial_coverage,
            'has_geojson' => (bool) $pub->has_geojson,
            'geojson_feature_count' => (int) $pub->geojson_feature_count,
            'model_version_id' => $pub->model_version_id,
            'model_version' => $pub->modelVersion?->version,
            'model_status' => $pub->modelVersion?->status,
            'dataset_version_id' => $pub->dataset_version_id,
            'evaluation_summary' => $pub->evaluation_summary,
            'analyzed_at' => $pub->analyzed_at?->toIso8601String(),
            'submitted_at' => $pub->submitted_at?->toIso8601String(),
            'approved_at' => $pub->approved_at?->toIso8601String(),
            'published_at' => $pub->published_at?->toIso8601String(),
            'suppressed_at' => $pub->suppressed_at?->toIso8601String(),
        ];

        if ($isPrivileged) {
            $base['suppression_reason'] = $pub->suppression_reason;
            $base['created_by_role'] = $pub->creator?->role;
            $base['submitted_by_role'] = $pub->submitter?->role;
            $base['approved_by_role'] = $pub->approver?->role;
            $base['published_by_role'] = $pub->publisher?->role;

            if ($isAdminMl) {
                $base['created_by'] = $pub->created_by;
                $base['submitted_by'] = $pub->submitted_by;
                $base['approved_by'] = $pub->approved_by;
                $base['published_by'] = $pub->published_by;
            }

            if ($includeEligibilityAndApprovals) {
                $base['eligibility_report'] = $pub->eligibility_report;
                $base['approvals'] = $pub->approvals->map(static fn ($a): array => [
                    'id' => $a->id,
                    'action' => $a->action,
                    'status' => $a->status,
                    'reason' => $a->reason,
                    'requested_role' => $a->requester?->role,
                    'decided_role' => $a->decider?->role,
                    'requested_at' => $a->requested_at?->toIso8601String(),
                    'decided_at' => $a->decided_at?->toIso8601String(),
                ])->values()->all();
            }
        }

        return $base;
    }

    /**
     * Public GeoJSON catalog combining the 6 PostGIS infrastructure layers + published ML layers.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPublicGisLayers(): array
    {
        $layers = [
            [
                'id' => 'base-populations',
                'layer_type' => 'base_spatial',
                'sector' => 'kependudukan',
                'title' => 'Sebaran & Kepadatan Penduduk',
                'endpoint' => '/api/public/geojson/populations',
                'features_count' => Schema::hasTable('populations') ? DB::table('populations')->whereNotNull('area')->count() : 0,
                'source' => 'PostgreSQL/PostGIS (populations)',
            ],
            [
                'id' => 'base-schools',
                'layer_type' => 'base_spatial',
                'sector' => 'pendidikan',
                'title' => 'Lokasi Satuan Pendidikan',
                'endpoint' => '/api/public/geojson/schools',
                'features_count' => Schema::hasTable('schools') ? DB::table('schools')->whereNotNull('location')->count() : 0,
                'source' => 'PostgreSQL/PostGIS (schools)',
            ],
            [
                'id' => 'base-facilities',
                'layer_type' => 'base_spatial',
                'sector' => 'kesehatan',
                'title' => 'Fasilitas Kesehatan Aceh',
                'endpoint' => '/api/public/geojson/facilities',
                'features_count' => Schema::hasTable('health_facilities') ? DB::table('health_facilities')->whereNotNull('location')->count() : 0,
                'source' => 'PostgreSQL/PostGIS (health_facilities)',
            ],
            [
                'id' => 'base-lands',
                'layer_type' => 'base_spatial',
                'sector' => 'pertanian',
                'title' => 'Poligon Lahan Pertanian (Tanpa PII)',
                'endpoint' => '/api/public/geojson/lands',
                'features_count' => Schema::hasTable('agricultural_lands') ? DB::table('agricultural_lands')->whereNotNull('location')->count() : 0,
                'source' => 'PostgreSQL/PostGIS (agricultural_lands)',
            ],
            [
                'id' => 'base-incidents',
                'layer_type' => 'base_spatial',
                'sector' => 'kebencanaan',
                'title' => 'Titik Kejadian Bencana',
                'endpoint' => '/api/public/geojson/incidents',
                'features_count' => Schema::hasTable('disaster_incidents') ? DB::table('disaster_incidents')->whereNotNull('location')->count() : 0,
                'source' => 'PostgreSQL/PostGIS (disaster_incidents)',
            ],
            [
                'id' => 'base-zones',
                'layer_type' => 'base_spatial',
                'sector' => 'kebencanaan',
                'title' => 'Zona Kerawanan Bencana',
                'endpoint' => '/api/public/geojson/zones',
                'features_count' => Schema::hasTable('disaster_zones') ? DB::table('disaster_zones')->whereNotNull('boundary')->count() : 0,
                'source' => 'PostgreSQL/PostGIS (disaster_zones)',
            ],
        ];

        $publishedSpatial = Schema::hasTable('ml_publications')
            ? $this->publishedBaseQuery(MlPublication::SCOPE_WEBGIS_ONLY)
                ->where('has_geojson', true)
                ->orderByDesc('published_at')
                ->get()
            : collect();

        foreach ($publishedSpatial as $pub) {
            $layers[] = [
                'id' => $pub->publication_uuid,
                'layer_type' => 'published_ml_analysis',
                'publication_uuid' => $pub->publication_uuid,
                'sector' => $pub->sector_slug,
                'sector_name' => self::SECTORS[$pub->sector_slug] ?? $pub->sector_slug,
                'target' => $pub->target_slug,
                'algorithm' => $pub->algorithm,
                'title' => $pub->title,
                'data_period' => $pub->data_period,
                'data_source' => $pub->data_source,
                'methodology' => $pub->methodology,
                'limitations' => $pub->limitations,
                'published_at' => $pub->published_at?->toIso8601String(),
                'endpoint' => "/api/v1/public/gis/layers/{$pub->publication_uuid}/geojson",
                'features_count' => (int) $pub->geojson_feature_count,
                'source' => $pub->data_source,
            ];
        }

        return $layers;
    }

    /**
     * Resolve and re-validate GeoJSON for a strictly PUBLISHED ML layer.
     *
     * @return array<string, mixed>|null
     */
    public function getPublishedLayerGeoJson(string $layerIdentifier): ?array
    {
        if (! Schema::hasTable('ml_publications')) {
            return null;
        }

        $query = $this->publishedBaseQuery(MlPublication::SCOPE_WEBGIS_ONLY)
            ->where('has_geojson', true);

        if (ctype_digit($layerIdentifier)) {
            $query->where('id', (int) $layerIdentifier);
        } elseif (Str::isUuid($layerIdentifier)) {
            $query->where('publication_uuid', $layerIdentifier);
        } else {
            $query->where('target_slug', $layerIdentifier)->orderByDesc('published_at');
        }

        $pub = $query->first();
        if (! $pub) {
            return null;
        }

        $geo = $this->governanceService->loadStoredGeoJson($pub);
        if (! is_array($geo)) {
            return null;
        }

        $check = $this->geoValidator->validateFeatureCollection($geo);
        if (! $check['valid']) {
            return null;
        }

        // Strip any forbidden properties defensively before public emission
        $geo['metadata'] = [
            'publication_uuid' => $pub->publication_uuid,
            'sector' => $pub->sector_slug,
            'target' => $pub->target_slug,
            'title' => $pub->title,
            'algorithm' => $pub->algorithm,
            'data_period' => $pub->data_period,
            'data_source' => $pub->data_source,
            'limitations' => $pub->limitations,
            'published_at' => $pub->published_at?->toIso8601String(),
            'feature_count' => $check['feature_count'],
        ];

        return $geo;
    }

    /**
     * Safe public evaluation metrics allowlist.
     *
     * @param  array<string, mixed>|null  $summary
     * @return array<string, mixed>
     */
    private function sanitizePublicEvaluationSummary(?array $summary): array
    {
        if (! is_array($summary) || $summary === []) {
            return [];
        }

        $allowed = [
            'silhouette_score',
            'davies_bouldin_index',
            'calinski_harabasz_score',
            'inertia',
            'cluster_count',
            'centroids',
            'cluster_sizes',
            'cluster_interpretation',
            'mae',
            'rmse',
            'mape',
            'r2',
            'accuracy',
            'precision',
            'recall',
            'f1_score',
            'macro_f1',
            'confusion_matrix',
            'feature_importance',
            'feature_importances',
            'target_column',
            'predicted_indicator',
            'label_source',
            'historical_period',
            'forecast_period',
            'residual_diagnostics',
        ];

        $out = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $summary)) {
                $out[$key] = $summary[$key];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function sanitizePublicPayload(?array $payload): ?array
    {
        if (! is_array($payload) || $payload === []) {
            return null;
        }

        $forbidden = [
            'email',
            'nik',
            'nomor_kk',
            'owner_name',
            'nama_petani',
            'ip_address',
            'artifact_path',
            'requested_by',
            'approved_by',
            'suppressed_by',
            'rejection_reason',
            'suppression_reason',
        ];

        return $this->stripForbiddenKeysRecursively($payload, $forbidden);
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<int, string>  $forbidden
     * @return array<mixed>
     */
    private function stripForbiddenKeysRecursively(array $data, array $forbidden): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $forbidden, true)) {
                continue;
            }
            $clean[$key] = is_array($value)
                ? $this->stripForbiddenKeysRecursively($value, $forbidden)
                : $value;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function extractHighlightsOnly(?array $payload): ?array
    {
        if (! is_array($payload) || $payload === []) {
            return null;
        }

        $subset = [];
        foreach (['highlights', 'cluster_profiles', 'historical_period', 'forecast_period', 'label_source', 'region_count'] as $key) {
            if (array_key_exists($key, $payload)) {
                $subset[$key] = $payload[$key];
            }
        }

        return $subset !== [] ? $subset : null;
    }
}
