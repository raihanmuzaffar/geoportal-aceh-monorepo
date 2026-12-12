<?php

namespace App\Services;

use App\Models\MlPublication;
use App\Models\MlSector;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PublicHomeSummaryService
{
    public const CACHE_VERSION_KEY = 'public.home_summary.version';

    public const CACHE_TTL_SECONDS = 60;

    private const SECTORS = [
        'kependudukan',
        'kesehatan',
        'pendidikan',
        'pertanian',
        'kebencanaan',
    ];

    public function __construct(
        private readonly ?MlService $mlService = null,
        private readonly ?RegionHierarchyService $regionHierarchyService = null,
        private readonly ?PublicPublicationService $publicationService = null,
    ) {}

    public static function resolveSafeCacheStoreName(): string
    {
        $defaultStore = (string) config('cache.default', 'file');
        $driver = (string) config("cache.stores.{$defaultStore}.driver", $defaultStore);

        if ($driver === 'database') {
            return 'file';
        }

        return $defaultStore;
    }

    public static function invalidateCache(): void
    {
        try {
            $safeStore = Cache::store(self::resolveSafeCacheStoreName());
            $current = (int) $safeStore->get(self::CACHE_VERSION_KEY, 1);
            $safeStore->put(self::CACHE_VERSION_KEY, $current + 1, 86400);
        } catch (Throwable) {
            // Cache store unavailable; live queries remain accurate.
        }
    }

    /**
     * @param  array{tahun?: int, wilayah?: string, sektor?: string, province_code?: ?string, regency_code?: ?string, district_code?: ?string, village_code?: ?string}  $filters
     */
    public function getSummary(array $filters = []): array
    {
        $normalizedFilters = [
            'tahun' => isset($filters['tahun']) ? (int) $filters['tahun'] : null,
            'wilayah' => isset($filters['wilayah']) && trim((string) $filters['wilayah']) !== ''
                ? trim((string) $filters['wilayah'])
                : null,
            'sektor' => isset($filters['sektor']) && trim((string) $filters['sektor']) !== ''
                ? trim((string) $filters['sektor'])
                : null,
            'province_code' => isset($filters['province_code']) && trim((string) $filters['province_code']) !== ''
                ? trim((string) $filters['province_code'])
                : null,
            'regency_code' => isset($filters['regency_code']) && trim((string) $filters['regency_code']) !== ''
                ? trim((string) $filters['regency_code'])
                : null,
            'district_code' => isset($filters['district_code']) && trim((string) $filters['district_code']) !== ''
                ? trim((string) $filters['district_code'])
                : null,
            'village_code' => isset($filters['village_code']) && trim((string) $filters['village_code']) !== ''
                ? trim((string) $filters['village_code'])
                : null,
        ];

        try {
            $cacheStore = Cache::store(self::resolveSafeCacheStoreName());
            $version = (int) $cacheStore->get(self::CACHE_VERSION_KEY, 1);
            $cacheKey = sprintf(
                'public.home_summary.v%d.%s',
                $version,
                md5(json_encode($normalizedFilters, JSON_THROW_ON_ERROR)),
            );

            return $cacheStore->remember(
                $cacheKey,
                self::CACHE_TTL_SECONDS,
                fn () => $this->buildSummary($normalizedFilters),
            );
        } catch (Throwable) {
            return $this->buildSummary($normalizedFilters);
        }
    }

    /**
     * @param  array{tahun: ?int, wilayah: ?string, sektor: ?string}  $filters
     */
    private function buildSummary(array $filters): array
    {
        $regionScope = $this->resolveRegionScope($filters);

        $sectors = [
            'kependudukan' => $this->kependudukanSummary($filters, $regionScope),
            'kesehatan' => $this->kesehatanSummary($filters, $regionScope),
            'pendidikan' => $this->pendidikanSummary($regionScope),
            'pertanian' => $this->pertanianSummary($regionScope),
            'kebencanaan' => $this->kebencanaanSummary($filters, $regionScope),
        ];

        $mlOverview = $this->buildMlOverview($filters, $sectors);

        $timestamps = array_values(array_filter([
            $sectors['kependudukan']['updated_at'],
            $sectors['kesehatan']['updated_at'],
            $sectors['pendidikan']['updated_at'],
            $sectors['pertanian']['updated_at'],
            $sectors['kebencanaan']['updated_at'],
            $mlOverview['latest_updated_at'],
        ]));

        usort($timestamps, fn (string $a, string $b) => strcmp($b, $a));
        $latestUpdatedAt = $timestamps[0] ?? null;

        $geojsonLayers = [
            'populations' => [
                'sector' => 'kependudukan',
                'endpoint' => '/api/public/geojson/populations',
                'features_count' => $sectors['kependudukan']['geojson_features_count'],
                'updated_at' => $sectors['kependudukan']['updated_at'],
            ],
            'facilities' => [
                'sector' => 'kesehatan',
                'endpoint' => '/api/public/geojson/facilities',
                'features_count' => $sectors['kesehatan']['geojson_features_count'],
                'updated_at' => $sectors['kesehatan']['updated_at'],
            ],
            'schools' => [
                'sector' => 'pendidikan',
                'endpoint' => '/api/public/geojson/schools',
                'features_count' => $sectors['pendidikan']['geojson_features_count'],
                'updated_at' => $sectors['pendidikan']['updated_at'],
            ],
            'lands' => [
                'sector' => 'pertanian',
                'endpoint' => '/api/public/geojson/lands',
                'features_count' => $sectors['pertanian']['geojson_features_count'],
                'updated_at' => $sectors['pertanian']['updated_at'],
            ],
            'incidents' => [
                'sector' => 'kebencanaan',
                'endpoint' => '/api/public/geojson/incidents',
                'features_count' => $sectors['kebencanaan']['incidents_geojson_count'],
                'updated_at' => $sectors['kebencanaan']['incidents_updated_at'],
            ],
            'zones' => [
                'sector' => 'kebencanaan',
                'endpoint' => '/api/public/geojson/zones',
                'features_count' => $sectors['kebencanaan']['zones_geojson_count'],
                'updated_at' => $sectors['kebencanaan']['zones_updated_at'],
            ],
        ];

        $spatialTotal = array_sum(array_column($geojsonLayers, 'features_count'));
        $activeLayers = count(array_filter($geojsonLayers, fn (array $layer) => $layer['features_count'] > 0));
        $sectorRecords =
            $sectors['kependudukan']['records_count']
            + $sectors['kesehatan']['records_count']
            + $sectors['pendidikan']['records_count']
            + $sectors['pertanian']['records_count']
            + $sectors['kebencanaan']['incidents_count']
            + $sectors['kebencanaan']['zones_count'];

        return [
            'generated_at' => now()->toIso8601String(),
            'latest_updated_at' => $latestUpdatedAt,
            'filters' => $filters,
            'totals' => [
                'sector_records' => $sectorRecords,
                'spatial_features' => $spatialTotal,
                'total_layers' => count($geojsonLayers),
                'active_layers_with_data' => $activeLayers,
                'available_years' => $this->availableYears(),
            ],
            'sectors' => $sectors,
            'geojson_layers' => $geojsonLayers,
            'ml' => $mlOverview,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{regency_ids: ?array<int, int>, district_id: ?int, village_id: ?int, matched: bool}  $regionScope
     */
    private function kependudukanSummary(array $filters, array $regionScope): array
    {
        $base = [
            'records_count' => 0,
            'total_penduduk' => null,
            'latest_year' => null,
            'distinct_wilayah_count' => 0,
            'cluster_results_count' => 0,
            'cluster_results_latest_year' => null,
            'geojson_features_count' => 0,
            'updated_at' => null,
        ];

        if (Schema::hasTable('populations')) {
            $query = DB::table('populations');
            $this->applyRegionScopeToTable($query, 'populations', $regionScope);
            if ($filters['wilayah'] !== null) {
                $query->where('wilayah', $this->likeOperator(), '%'.$this->escapeLike($filters['wilayah']).'%');
            }
            if ($filters['tahun'] !== null) {
                $query->where('tahun', $filters['tahun']);
            }

            $count = (clone $query)->count();
            $latestYear = (clone $query)->max('tahun');
            $totalPenduduk = null;
            if ($count > 0 && $latestYear !== null) {
                $totalPenduduk = (int) (clone $query)->where('tahun', $latestYear)->sum('jumlah_penduduk');
            }

            $base['records_count'] = $count;
            $base['latest_year'] = $latestYear !== null ? (int) $latestYear : null;
            $base['total_penduduk'] = $totalPenduduk;
            $base['distinct_wilayah_count'] = (clone $query)->distinct('wilayah')->count('wilayah');
            $base['geojson_features_count'] = (clone $query)->whereNotNull('area')->count();
            $base['updated_at'] = $this->formatTimestamp((clone $query)->max('updated_at'));
        }

        if (Schema::hasTable('population_cluster_results')) {
            $clusterQuery = DB::table('population_cluster_results');
            if ($filters['tahun'] !== null) {
                $clusterQuery->where('tahun', $filters['tahun']);
            }
            if ($filters['wilayah'] !== null) {
                $clusterQuery->where('nama_wilayah', $this->likeOperator(), '%'.$this->escapeLike($filters['wilayah']).'%');
            }
            $base['cluster_results_count'] = (clone $clusterQuery)->count();
            $clusterLatestYear = (clone $clusterQuery)->max('tahun');
            $base['cluster_results_latest_year'] = $clusterLatestYear !== null ? (int) $clusterLatestYear : null;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{regency_ids: ?array<int, int>, district_id: ?int, village_id: ?int, matched: bool}  $regionScope
     */
    private function kesehatanSummary(array $filters, array $regionScope): array
    {
        $byType = ['RS' => 0, 'Puskesmas' => 0, 'Klinik' => 0];
        if (! Schema::hasTable('health_facilities')) {
            return [
                'records_count' => 0,
                'by_type' => $byType,
                'geojson_features_count' => 0,
                'updated_at' => null,
            ];
        }

        $query = DB::table('health_facilities');
        $this->applyRegionScopeToTable($query, 'health_facilities', $regionScope);
        if ($filters['wilayah'] !== null) {
            $query->where('address', $this->likeOperator(), '%'.$this->escapeLike($filters['wilayah']).'%');
        }

        $countsByType = (clone $query)
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        foreach ($countsByType as $type => $total) {
            if (array_key_exists((string) $type, $byType)) {
                $byType[(string) $type] = (int) $total;
            }
        }

        return [
            'records_count' => (clone $query)->count(),
            'by_type' => $byType,
            'geojson_features_count' => (clone $query)->whereNotNull('location')->count(),
            'updated_at' => $this->formatTimestamp((clone $query)->max('updated_at')),
        ];
    }

    private function pendidikanSummary(array $regionScope): array
    {
        if (! Schema::hasTable('schools')) {
            return [
                'records_count' => 0,
                'negeri_count' => 0,
                'swasta_count' => 0,
                'geojson_features_count' => 0,
                'updated_at' => null,
            ];
        }

        $query = DB::table('schools');
        $this->applyRegionScopeToTable($query, 'schools', $regionScope);

        return [
            'records_count' => (clone $query)->count(),
            'negeri_count' => (clone $query)->where('status', 'Negeri')->count(),
            'swasta_count' => (clone $query)->where('status', 'Swasta')->count(),
            'geojson_features_count' => (clone $query)->whereNotNull('location')->count(),
            'updated_at' => $this->formatTimestamp((clone $query)->max('updated_at')),
        ];
    }

    private function pertanianSummary(array $regionScope): array
    {
        if (! Schema::hasTable('agricultural_lands')) {
            return [
                'records_count' => 0,
                'total_area_ha' => 0.0,
                'commodities_count' => 0,
                'geojson_features_count' => 0,
                'updated_at' => null,
            ];
        }

        $query = DB::table('agricultural_lands');
        $this->applyRegionScopeToTable($query, 'agricultural_lands', $regionScope);
        $count = (clone $query)->count();

        return [
            'records_count' => $count,
            'total_area_ha' => $count > 0 ? round((float) (clone $query)->sum('area_size'), 2) : 0.0,
            'commodities_count' => (clone $query)->distinct('commodity')->count('commodity'),
            'geojson_features_count' => (clone $query)->whereNotNull('location')->count(),
            'updated_at' => $this->formatTimestamp((clone $query)->max('updated_at')),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{regency_ids: ?array<int, int>, district_id: ?int, village_id: ?int, matched: bool}  $regionScope
     */
    private function kebencanaanSummary(array $filters, array $regionScope): array
    {
        $incidentsCount = 0;
        $verifiedCount = 0;
        $affectedTotal = 0;
        $incidentsGeoCount = 0;
        $incidentsUpdated = null;

        if (Schema::hasTable('disaster_incidents')) {
            $incQuery = DB::table('disaster_incidents');
            $this->applyRegionScopeToTable($incQuery, 'disaster_incidents', $regionScope);
            if ($filters['wilayah'] !== null) {
                $incQuery->where('regency', $this->likeOperator(), '%'.$this->escapeLike($filters['wilayah']).'%');
            }
            if ($filters['tahun'] !== null) {
                $incQuery->whereBetween('occurred_at', [
                    sprintf('%04d-01-01 00:00:00', $filters['tahun']),
                    sprintf('%04d-12-31 23:59:59', $filters['tahun']),
                ]);
            }

            $incidentsCount = (clone $incQuery)->count();
            $verifiedCount = (clone $incQuery)->where('verification_status', 'verified')->count();
            $affectedTotal = $incidentsCount > 0 ? (int) (clone $incQuery)->sum('affected_people') : 0;
            $incidentsGeoCount = (clone $incQuery)->whereNotNull('location')->count();
            $incidentsUpdated = $this->formatTimestamp((clone $incQuery)->max('updated_at'));
        }

        $zonesCount = 0;
        $mlZonesCount = 0;
        $zonesGeoCount = 0;
        $zonesUpdated = null;

        if (Schema::hasTable('disaster_zones')) {
            $zoneQuery = DB::table('disaster_zones');
            $this->applyRegionScopeToTable($zoneQuery, 'disaster_zones', $regionScope);
            if ($filters['wilayah'] !== null) {
                $zoneQuery->where('regency', $this->likeOperator(), '%'.$this->escapeLike($filters['wilayah']).'%');
            }

            $zonesCount = (clone $zoneQuery)->count();
            $mlZonesCount = (clone $zoneQuery)->where('is_ml_prediction', true)->count();
            $zonesGeoCount = (clone $zoneQuery)->whereNotNull('boundary')->count();
            $zonesUpdated = $this->formatTimestamp((clone $zoneQuery)->max('updated_at'));
        }

        $timestamps = array_values(array_filter([$incidentsUpdated, $zonesUpdated]));
        usort($timestamps, fn (string $a, string $b) => strcmp($b, $a));

        return [
            'incidents_count' => $incidentsCount,
            'verified_incidents_count' => $verifiedCount,
            'zones_count' => $zonesCount,
            'ml_zones_count' => $mlZonesCount,
            'affected_people_total' => $affectedTotal,
            'incidents_geojson_count' => $incidentsGeoCount,
            'zones_geojson_count' => $zonesGeoCount,
            'geojson_features_count' => $incidentsGeoCount + $zonesGeoCount,
            'incidents_updated_at' => $incidentsUpdated,
            'zones_updated_at' => $zonesUpdated,
            'updated_at' => $timestamps[0] ?? null,
        ];
    }

    /**
     * @param  array{tahun: ?int, wilayah: ?string, sektor: ?string}  $filters
     * @param  array<string, array<string, mixed>>  $sectors
     */
    private function buildMlOverview(array $filters, array $sectors): array
    {
        $mlService = $this->mlService ?? new MlService;
        $serviceStatus = $mlService->readinessStatus();

        $catalogSectors = [];
        $targetsCount = 0;
        if (Schema::hasTable('ml_sectors') && Schema::hasTable('ml_targets')) {
            $loadedSectors = MlSector::query()
                ->with(['targets' => static fn ($q) => $q->where('status', '!=', 'deprecated')])
                ->orderBy('id')
                ->get();
            foreach ($loadedSectors as $sector) {
                $targetsCount += $sector->targets->count();
                $catalogSectors[$sector->slug] = [
                    'slug' => $sector->slug,
                    'name' => $sector->name,
                    'description' => $sector->description,
                    'catalog_status' => $sector->status,
                    'targets' => $sector->targets->map(fn ($target) => [
                        'slug' => $target->slug,
                        'name' => $target->name,
                        'task_type' => $target->task_type,
                        'unit' => $target->unit,
                        'status' => $target->status,
                    ])->values()->all(),
                ];
            }
        }

        $analysesBySector = [];
        $publishedCountTotal = 0;
        $latestMlTimestamp = null;
        $latestPublications = [];

        $targetSlugs = $filters['sektor'] !== null && in_array($filters['sektor'], self::SECTORS, true)
            ? [$filters['sektor']]
            : self::SECTORS;

        $pubService = $this->publicationService ?? app(PublicPublicationService::class);
        $hasPublicationsTable = Schema::hasTable('ml_publications');

        $publishedRecords = $hasPublicationsTable
            ? $pubService->publishedBaseQuery(MlPublication::SCOPE_HOME_ONLY)
                ->when($filters['sektor'] !== null, fn ($q) => $q->where('sector_slug', $filters['sektor']))
                ->when($filters['tahun'] !== null, fn ($q) => $q->where('data_period', 'like', '%'.$filters['tahun'].'%'))
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->get()
            : collect();

        $latestPublications = $publishedRecords
            ->take(6)
            ->map(static fn (MlPublication $pub): array => $pubService->toPublicSummaryDto($pub))
            ->values()
            ->all();

        $publishedCountTotal = $publishedRecords->count();

        foreach ($targetSlugs as $sectorSlug) {
            /** @var MlPublication|null $publishedForSector */
            $publishedForSector = $publishedRecords->first(
                static fn (MlPublication $pub): bool => $pub->sector_slug === $sectorSlug,
            );

            $sectorCounts = $sectors[$sectorSlug] ?? [];
            $hasRawRecords = match ($sectorSlug) {
                'kebencanaan' => (($sectorCounts['incidents_count'] ?? 0) + ($sectorCounts['zones_count'] ?? 0)) > 0,
                default => ($sectorCounts['records_count'] ?? 0) > 0,
            };

            if (! $publishedForSector) {
                $analysesBySector[$sectorSlug] = [
                    'sector' => $sectorSlug,
                    'catalog' => $catalogSectors[$sectorSlug] ?? null,
                    'has_active_model' => false,
                    'has_valid_result' => false,
                    'has_published_result' => false,
                    'status' => $hasRawRecords ? 'raw_data' : 'unavailable',
                    'status_label' => ! $hasPublicationsTable
                        ? 'Skema publikasi belum siap'
                        : ($hasRawRecords
                            ? 'Data tersimpan; hasil analisis belum dipublikasikan'
                            : 'Belum ada hasil analisis yang dipublikasikan'),
                    'model' => null,
                    'latest_result' => null,
                    'publication' => null,
                ];

                continue;
            }

            $pubDto = $pubService->toPublicSummaryDto($publishedForSector);
            $publishedAt = $publishedForSector->published_at?->toIso8601String();
            if ($publishedAt !== null && ($latestMlTimestamp === null || strcmp($publishedAt, $latestMlTimestamp) > 0)) {
                $latestMlTimestamp = $publishedAt;
            }

            $analysesBySector[$sectorSlug] = [
                'sector' => $sectorSlug,
                'catalog' => $catalogSectors[$sectorSlug] ?? null,
                'has_active_model' => true,
                'has_valid_result' => true,
                'has_published_result' => true,
                'status' => 'available',
                'status_label' => 'Dipublikasikan secara resmi',
                'model' => [
                    'name' => $publishedForSector->title,
                    'target' => $publishedForSector->target_slug,
                    'target_name' => $publishedForSector->target?->name ?? $publishedForSector->target_slug,
                    'task_type' => $publishedForSector->target?->task_type,
                    'version' => $publishedForSector->modelVersion?->version,
                    'framework' => $publishedForSector->modelVersion?->framework,
                    'algorithm' => $publishedForSector->algorithm,
                    'status' => MlPublication::STATUS_PUBLISHED,
                    'is_active' => true,
                    'trained_at' => $publishedForSector->analyzed_at?->toIso8601String(),
                    'activated_at' => $publishedAt,
                    'metrics' => $pubDto['evaluation_summary'],
                ],
                'latest_result' => [
                    'publication_uuid' => $publishedForSector->publication_uuid,
                    'period' => $publishedForSector->data_period,
                    'completed_at' => $publishedAt,
                    'predictions_count' => (int) ($publishedForSector->geojson_feature_count ?: ($publishedForSector->public_payload['region_count'] ?? 0)),
                    'summary' => $pubDto['evaluation_summary'],
                ],
                'publication' => $pubDto,
            ];
        }

        return [
            'service_status' => $serviceStatus,
            'catalog_seeded' => count($catalogSectors) > 0,
            'catalog_sectors_count' => count($catalogSectors),
            'catalog_targets_count' => $targetsCount,
            'active_models_count' => $publishedCountTotal,
            'published_publications_count' => $publishedCountTotal,
            'latest_publications' => $latestPublications,
            'latest_updated_at' => $latestMlTimestamp,
            'publication_schema_ready' => $hasPublicationsTable,
            'sectors' => $analysesBySector,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function availableYears(): array
    {
        $years = [];

        if (Schema::hasTable('populations')) {
            foreach (DB::table('populations')->distinct('tahun')->pluck('tahun') as $y) {
                if (is_numeric($y)) {
                    $years[] = (int) $y;
                }
            }
        }

        if (Schema::hasTable('population_cluster_results')) {
            foreach (DB::table('population_cluster_results')->distinct('tahun')->pluck('tahun') as $y) {
                if (is_numeric($y)) {
                    $years[] = (int) $y;
                }
            }
        }

        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    private function formatTimestamp(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $raw)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private function likeOperator(): string
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{active: bool, regency_ids: ?array<int, int>, district_id: ?int, village_id: ?int}
     */
    private function resolveRegionScope(array $filters): array
    {
        $hasCode = ($filters['province_code'] ?? null) !== null
            || ($filters['regency_code'] ?? null) !== null
            || ($filters['district_code'] ?? null) !== null
            || ($filters['village_code'] ?? null) !== null;

        if (! $hasCode || ! Schema::hasTable('provinces') || ! Schema::hasTable('regencies')) {
            return [
                'active' => false,
                'regency_ids' => null,
                'district_id' => null,
                'village_id' => null,
            ];
        }

        $hierarchy = $this->regionHierarchyService ?? app(RegionHierarchyService::class);
        $resolved = $hierarchy->resolveAndValidateForWrite([
            'province_code' => $filters['province_code'] ?? null,
            'regency_code' => $filters['regency_code'] ?? null,
            'district_code' => $filters['district_code'] ?? null,
            'village_code' => $filters['village_code'] ?? null,
        ]);

        if ($resolved['village_id'] !== null) {
            return [
                'active' => true,
                'regency_ids' => null,
                'district_id' => null,
                'village_id' => $resolved['village_id'],
            ];
        }

        if ($resolved['district_id'] !== null) {
            return [
                'active' => true,
                'regency_ids' => null,
                'district_id' => $resolved['district_id'],
                'village_id' => null,
            ];
        }

        if ($resolved['regency_id'] !== null) {
            return [
                'active' => true,
                'regency_ids' => [$resolved['regency_id']],
                'district_id' => null,
                'village_id' => null,
            ];
        }

        if ($resolved['province'] !== null) {
            $regencyIds = DB::table('regencies')
                ->where('province_id', $resolved['province']->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            return [
                'active' => true,
                'regency_ids' => $regencyIds,
                'district_id' => null,
                'village_id' => null,
            ];
        }

        return [
            'active' => false,
            'regency_ids' => null,
            'district_id' => null,
            'village_id' => null,
        ];
    }

    /**
     * @param  array{active: bool, regency_ids: ?array<int, int>, district_id: ?int, village_id: ?int}  $regionScope
     */
    private function applyRegionScopeToTable($query, string $table, array $regionScope): void
    {
        if (! $regionScope['active'] || ! Schema::hasColumn($table, 'regency_id')) {
            return;
        }

        if ($regionScope['village_id'] !== null) {
            $query->where('village_id', $regionScope['village_id']);
        } elseif ($regionScope['district_id'] !== null) {
            $query->where('district_id', $regionScope['district_id']);
        } elseif (is_array($regionScope['regency_ids'])) {
            if ($regionScope['regency_ids'] === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('regency_id', $regionScope['regency_ids']);
            }
        }
    }
}
