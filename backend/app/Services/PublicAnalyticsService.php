<?php

namespace App\Services;

use App\Models\MlPublication;
use App\Models\Regency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PublicAnalyticsService
{
    private const ANNUAL_TABLES = [
        'kependudukan' => 'population_annual_metrics',
        'pendidikan' => 'education_annual_metrics',
        'pertanian' => 'agriculture_annual_metrics',
        'kesehatan' => 'health_annual_metrics',
        'kebencanaan' => 'disaster_annual_metrics',
    ];

    public function __construct(
        private readonly PublicPublicationService $publicationService,
    ) {}

    /**
     * Complete public analytics overview across 5 sectors and strictly PUBLISHED ML outputs.
     *
     * @param  array{sector?: string, tahun?: int, period?: string, regency_code?: string}  $filters
     * @return array<string, mixed>
     */
    public function getOverview(array $filters = []): array
    {
        $sectorFilter = isset($filters['sector']) && $filters['sector'] !== '' ? (string) $filters['sector'] : null;
        $yearFilter = isset($filters['tahun']) ? (int) $filters['tahun'] : null;
        $regencyCode = isset($filters['regency_code']) && $filters['regency_code'] !== '' ? trim((string) $filters['regency_code']) : null;
        $publicationSchemaReady = Schema::hasTable('ml_publications');

        $sectors = [];
        foreach (PublicPublicationService::SECTORS as $slug => $label) {
            if ($sectorFilter !== null && $sectorFilter !== $slug) {
                continue;
            }
            $sectors[] = $this->buildSectorSnapshot($slug, $label, $yearFilter, $regencyCode);
        }

        $published = $publicationSchemaReady
            ? $this->publicationService
                ->publishedBaseQuery(MlPublication::SCOPE_ANALYTICS_ONLY)
                ->when($sectorFilter !== null, fn ($q) => $q->where('sector_slug', $sectorFilter))
                ->when(! empty($filters['period']), fn ($q) => $q->where('data_period', (string) $filters['period']))
                ->orderByDesc('published_at')
                ->limit(24)
                ->get()
                ->map(fn (MlPublication $pub): array => $this->publicationService->toPublicSummaryDto($pub, includePayload: true))
                ->values()
                ->all()
            : [];

        $availableRegions = Schema::hasTable('regencies')
            ? Regency::query()
                ->select(['kode_kabupaten_kota', 'nama_kabupaten_kota', 'tipe_wilayah'])
                ->orderBy('kode_kabupaten_kota')
                ->get()
                ->map(static fn (Regency $r): array => [
                    'code' => $r->kode_kabupaten_kota,
                    'name' => $r->nama_kabupaten_kota,
                    'type' => $r->tipe_wilayah,
                ])->all()
            : [];

        return [
            'filters' => [
                'sector' => $sectorFilter,
                'tahun' => $yearFilter,
                'period' => $filters['period'] ?? null,
                'regency_code' => $regencyCode,
            ],
            'available_regions' => $availableRegions,
            'available_years' => $this->collectAvailableYears(),
            'sectors' => $sectors,
            'published_analyses' => $this->partitionAnalysesByType($published),
            'publications_count' => count($published),
            'publication_schema_ready' => $publicationSchemaReady,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Detailed sector summary & analytics combining historical DB data and strictly PUBLISHED ML results.
     *
     * @param  array{tahun?: int, period?: string, regency_code?: string, target?: string}  $filters
     * @return array<string, mixed>
     */
    public function getSectorAnalytics(string $sectorSlug, array $filters = []): array
    {
        $label = PublicPublicationService::SECTORS[$sectorSlug] ?? $sectorSlug;
        $yearFilter = isset($filters['tahun']) ? (int) $filters['tahun'] : null;
        $regencyCode = isset($filters['regency_code']) && $filters['regency_code'] !== '' ? trim((string) $filters['regency_code']) : null;
        $targetFilter = isset($filters['target']) && $filters['target'] !== '' ? (string) $filters['target'] : null;
        $publicationSchemaReady = Schema::hasTable('ml_publications');

        $snapshot = $this->buildSectorSnapshot($sectorSlug, $label, $yearFilter, $regencyCode);
        $historicalSeries = $this->buildHistoricalSeries($sectorSlug, $yearFilter, $regencyCode);
        $regionalComparison = $this->buildRegionalComparison($sectorSlug, $yearFilter, $regencyCode);

        $published = $publicationSchemaReady
            ? $this->publicationService
                ->publishedBaseQuery(MlPublication::SCOPE_ANALYTICS_ONLY)
                ->where('sector_slug', $sectorSlug)
                ->when($targetFilter !== null, fn ($q) => $q->where('target_slug', $targetFilter))
                ->when(! empty($filters['period']), fn ($q) => $q->where('data_period', (string) $filters['period']))
                ->orderByDesc('published_at')
                ->get()
                ->map(fn (MlPublication $pub): array => $this->publicationService->toPublicSummaryDto($pub, includePayload: true))
                ->values()
                ->all()
            : [];

        // Filter regional prediction rows by regency_code if requested and payload contains regional rows
        if ($regencyCode !== null) {
            $published = array_map(static function (array $item) use ($regencyCode): array {
                $rows = $item['public_payload']['rows'] ?? null;
                if (is_array($rows)) {
                    $item['public_payload']['rows'] = array_values(array_filter(
                        $rows,
                        static fn (mixed $r): bool => is_array($r) && (
                            (string) ($r['kode_wilayah'] ?? $r['region_code'] ?? '') === $regencyCode
                        )
                    ));
                }

                return $item;
            }, $published);
        }

        $partitioned = $this->partitionAnalysesByType($published);

        return [
            'sector' => $sectorSlug,
            'sector_name' => $label,
            'filters' => [
                'tahun' => $yearFilter,
                'period' => $filters['period'] ?? null,
                'regency_code' => $regencyCode,
                'target' => $targetFilter,
            ],
            'summary' => $snapshot,
            'publication_schema_ready' => $publicationSchemaReady,
            'historical_statistics' => [
                'has_data' => $historicalSeries !== [] || $regionalComparison !== [],
                'series' => $historicalSeries,
                'regional_comparison' => $regionalComparison,
                'unit' => $this->sectorPrimaryUnit($sectorSlug),
                'source_note' => 'Agregat statistik historis PostgreSQL tanpa data pribadi.',
            ],
            'ml_analyses' => $partitioned,
            'published_publications' => $published,
            'publications_count' => count($published),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSectorSnapshot(string $slug, string $label, ?int $year, ?string $regencyCode): array
    {
        $regencyId = ($regencyCode !== null && Schema::hasTable('regencies'))
            ? DB::table('regencies')->where('kode_kabupaten_kota', $regencyCode)->value('id')
            : null;

        $hasPubTable = Schema::hasTable('ml_publications');
        $sourceSchemaReady = $this->sectorSourceSchemaReady($slug);
        $publishedCount = $hasPubTable
            ? $this->publicationService
                ->publishedBaseQuery()
                ->where('sector_slug', $slug)
                ->count()
            : 0;

        $latestPub = $hasPubTable
            ? $this->publicationService
                ->publishedBaseQuery()
                ->where('sector_slug', $slug)
                ->orderByDesc('published_at')
                ->first()
            : null;

        $metrics = $this->queryRawSectorCounts($slug, $year, $regencyId ? (int) $regencyId : null, $regencyCode);

        return [
            'sector' => $slug,
            'name' => $label,
            'records_count' => $metrics['records_count'],
            'metrics' => $metrics['details'],
            'unit' => $this->sectorPrimaryUnit($slug),
            'source_schema_ready' => $sourceSchemaReady,
            'publication_schema_ready' => $hasPubTable,
            'published_publications_count' => $publishedCount,
            'has_published_analysis' => $publishedCount > 0,
            'latest_publication' => $latestPub ? [
                'publication_uuid' => $latestPub->publication_uuid,
                'title' => $latestPub->title,
                'target' => $latestPub->target_slug,
                'algorithm' => $latestPub->algorithm,
                'data_period' => $latestPub->data_period,
                'published_at' => $latestPub->published_at?->toIso8601String(),
            ] : null,
            'status_label' => ! $sourceSchemaReady
                ? 'Skema data sektoral belum siap'
                : (! $hasPubTable
                    ? 'Skema publikasi belum siap'
                    : ($publishedCount > 0
                        ? "{$publishedCount} analisis dipublikasikan"
                        : ($metrics['records_count'] > 0
                            ? 'Data sektoral tersedia; analisis ML belum dipublikasikan'
                            : 'Belum ada data dan analisis yang dipublikasikan'))),
        ];
    }

    private function sectorSourceSchemaReady(string $sectorSlug): bool
    {
        $tables = match ($sectorSlug) {
            'kependudukan' => ['populations'],
            'pendidikan' => ['schools'],
            'pertanian' => ['agricultural_lands'],
            'kesehatan' => ['health_facilities'],
            'kebencanaan' => ['disaster_incidents', 'disaster_zones'],
            default => [],
        };

        return $tables !== [] && collect($tables)->every(static fn (string $table): bool => Schema::hasTable($table));
    }

    /**
     * @return array{records_count: int, details: array<string, mixed>}
     */
    private function queryRawSectorCounts(string $slug, ?int $year, ?int $regencyId, ?string $regencyCode): array
    {
        if ($slug === 'kependudukan') {
            $count = 0;
            $totalPop = null;
            if (Schema::hasTable('populations')) {
                $q = DB::table('populations');
                if ($year !== null) {
                    $q->where('tahun', $year);
                }
                if ($regencyId !== null && Schema::hasColumn('populations', 'regency_id')) {
                    $q->where('regency_id', $regencyId);
                }
                $count = (clone $q)->count();
                $latestYr = (clone $q)->max('tahun');
                if ($count > 0 && $latestYr !== null) {
                    $totalPop = (int) (clone $q)->where('tahun', $latestYr)->sum('jumlah_penduduk');
                }
            }

            return [
                'records_count' => $count,
                'details' => [
                    'total_penduduk' => $totalPop,
                    'annual_metrics_count' => $this->countAnnualTable('kependudukan', $year, $regencyCode),
                ],
            ];
        }

        if ($slug === 'pendidikan') {
            $count = 0;
            if (Schema::hasTable('schools')) {
                $q = DB::table('schools');
                if ($regencyId !== null && Schema::hasColumn('schools', 'regency_id')) {
                    $q->where('regency_id', $regencyId);
                }
                $count = $q->count();
            }

            return [
                'records_count' => $count,
                'details' => [
                    'schools_count' => $count,
                    'annual_metrics_count' => $this->countAnnualTable('pendidikan', $year, $regencyCode),
                ],
            ];
        }

        if ($slug === 'kesehatan') {
            $count = 0;
            if (Schema::hasTable('health_facilities')) {
                $q = DB::table('health_facilities');
                if ($regencyId !== null && Schema::hasColumn('health_facilities', 'regency_id')) {
                    $q->where('regency_id', $regencyId);
                }
                $count = $q->count();
            }

            return [
                'records_count' => $count,
                'details' => [
                    'facilities_count' => $count,
                    'annual_metrics_count' => $this->countAnnualTable('kesehatan', $year, $regencyCode),
                ],
            ];
        }

        if ($slug === 'pertanian') {
            $count = 0;
            $area = 0.0;
            if (Schema::hasTable('agricultural_lands')) {
                $q = DB::table('agricultural_lands');
                if ($regencyId !== null && Schema::hasColumn('agricultural_lands', 'regency_id')) {
                    $q->where('regency_id', $regencyId);
                }
                $count = (clone $q)->count();
                $area = $count > 0 ? round((float) (clone $q)->sum('area_size'), 2) : 0.0;
            }

            return [
                'records_count' => $count,
                'details' => [
                    'lands_count' => $count,
                    'total_area_ha' => $area,
                    'annual_metrics_count' => $this->countAnnualTable('pertanian', $year, $regencyCode),
                ],
            ];
        }

        if ($slug === 'kebencanaan') {
            $incCount = 0;
            $zoneCount = 0;
            if (Schema::hasTable('disaster_incidents')) {
                $q = DB::table('disaster_incidents');
                if ($year !== null) {
                    $q->whereBetween('occurred_at', [sprintf('%04d-01-01 00:00:00', $year), sprintf('%04d-12-31 23:59:59', $year)]);
                }
                if ($regencyId !== null && Schema::hasColumn('disaster_incidents', 'regency_id')) {
                    $q->where('regency_id', $regencyId);
                }
                $incCount = $q->count();
            }
            if (Schema::hasTable('disaster_zones')) {
                $q = DB::table('disaster_zones');
                if ($regencyId !== null && Schema::hasColumn('disaster_zones', 'regency_id')) {
                    $q->where('regency_id', $regencyId);
                }
                $zoneCount = $q->count();
            }

            return [
                'records_count' => $incCount + $zoneCount,
                'details' => [
                    'incidents_count' => $incCount,
                    'zones_count' => $zoneCount,
                    'annual_metrics_count' => $this->countAnnualTable('kebencanaan', $year, $regencyCode),
                ],
            ];
        }

        return ['records_count' => 0, 'details' => []];
    }

    private function countAnnualTable(string $sectorSlug, ?int $year, ?string $regencyCode): int
    {
        $table = self::ANNUAL_TABLES[$sectorSlug] ?? null;
        if (! $table || ! Schema::hasTable($table)) {
            return 0;
        }

        $q = DB::table($table);
        if ($year !== null && Schema::hasColumn($table, 'tahun')) {
            $q->where('tahun', $year);
        }
        if ($regencyCode !== null && Schema::hasColumn($table, 'kode_wilayah')) {
            $q->where('kode_wilayah', $regencyCode);
        }

        return $q->count();
    }

    /**
     * @return array<int, array{period: string|int, value: float|int, count: int}>
     */
    private function buildHistoricalSeries(string $sectorSlug, ?int $year, ?string $regencyCode): array
    {
        if ($sectorSlug === 'kependudukan' && Schema::hasTable('populations')) {
            $q = DB::table('populations')
                ->selectRaw('tahun as period, COALESCE(SUM(jumlah_penduduk), 0) as value, COUNT(*) as count')
                ->when($year !== null, fn ($sub) => $sub->where('tahun', $year))
                ->when($regencyCode !== null && Schema::hasColumn('populations', 'regency_id'), function ($sub) use ($regencyCode): void {
                    $rid = Schema::hasTable('regencies') ? DB::table('regencies')->where('kode_kabupaten_kota', $regencyCode)->value('id') : null;
                    if ($rid) {
                        $sub->where('regency_id', $rid);
                    }
                })
                ->groupBy('tahun')
                ->orderBy('tahun')
                ->get();

            return $q->map(static fn ($row): array => [
                'period' => (int) $row->period,
                'value' => (int) $row->value,
                'count' => (int) $row->count,
            ])->all();
        }

        if ($sectorSlug === 'kebencanaan' && Schema::hasTable('disaster_incidents')) {
            $isPg = DB::connection()->getDriverName() === 'pgsql';
            $yearExpr = $isPg ? 'EXTRACT(YEAR FROM occurred_at)::int' : "strftime('%Y', occurred_at)";
            $q = DB::table('disaster_incidents')
                ->selectRaw("{$yearExpr} as period, COUNT(*) as value, COUNT(*) as count")
                ->whereNotNull('occurred_at')
                ->when($year !== null, fn ($sub) => $sub->whereBetween('occurred_at', [sprintf('%04d-01-01 00:00:00', $year), sprintf('%04d-12-31 23:59:59', $year)]))
                ->groupByRaw($yearExpr)
                ->orderByRaw($yearExpr)
                ->get();

            return $q->map(static fn ($row): array => [
                'period' => (string) $row->period,
                'value' => (int) $row->value,
                'count' => (int) $row->count,
            ])->all();
        }

        $annualTable = self::ANNUAL_TABLES[$sectorSlug] ?? null;
        if ($annualTable && Schema::hasTable($annualTable) && Schema::hasColumn($annualTable, 'tahun')) {
            $q = DB::table($annualTable)
                ->selectRaw('tahun as period, COUNT(*) as value, COUNT(*) as count')
                ->when($year !== null, fn ($sub) => $sub->where('tahun', $year))
                ->when($regencyCode !== null && Schema::hasColumn($annualTable, 'kode_wilayah'), fn ($sub) => $sub->where('kode_wilayah', $regencyCode))
                ->groupBy('tahun')
                ->orderBy('tahun')
                ->get();

            return $q->map(static fn ($row): array => [
                'period' => (int) $row->period,
                'value' => (int) $row->value,
                'count' => (int) $row->count,
            ])->all();
        }

        return [];
    }

    /**
     * @return array<int, array{region: string, value: float|int, unit: string}>
     */
    private function buildRegionalComparison(string $sectorSlug, ?int $year, ?string $regencyCode): array
    {
        if ($sectorSlug === 'kependudukan' && Schema::hasTable('populations')) {
            $q = DB::table('populations')
                ->selectRaw('wilayah as region, COALESCE(SUM(jumlah_penduduk), 0) as value')
                ->when($year !== null, fn ($sub) => $sub->where('tahun', $year))
                ->when($regencyCode !== null && Schema::hasTable('regencies'), function ($sub) use ($regencyCode): void {
                    $rid = DB::table('regencies')->where('kode_kabupaten_kota', $regencyCode)->value('id');
                    if ($rid && Schema::hasColumn('populations', 'regency_id')) {
                        $sub->where('regency_id', $rid);
                    }
                })
                ->groupBy('wilayah')
                ->orderByDesc('value')
                ->limit(15)
                ->get();

            return $q->map(static fn ($r): array => [
                'region' => (string) $r->region,
                'value' => (int) $r->value,
                'unit' => 'jiwa',
            ])->all();
        }

        if ($sectorSlug === 'pendidikan' && Schema::hasTable('schools') && Schema::hasTable('regencies') && Schema::hasColumn('schools', 'regency_id')) {
            return DB::table('schools')
                ->join('regencies', 'regencies.id', '=', 'schools.regency_id')
                ->when($regencyCode !== null, fn ($sub) => $sub->where('regencies.kode_kabupaten_kota', $regencyCode))
                ->selectRaw('regencies.nama_kabupaten_kota as region, COUNT(*) as value')
                ->groupBy('regencies.nama_kabupaten_kota')
                ->orderByDesc('value')
                ->limit(15)
                ->get()
                ->map(static fn ($r): array => [
                    'region' => (string) $r->region,
                    'value' => (int) $r->value,
                    'unit' => 'sekolah',
                ])->all();
        }

        if ($sectorSlug === 'kesehatan' && Schema::hasTable('health_facilities') && Schema::hasTable('regencies') && Schema::hasColumn('health_facilities', 'regency_id')) {
            return DB::table('health_facilities')
                ->join('regencies', 'regencies.id', '=', 'health_facilities.regency_id')
                ->when($regencyCode !== null, fn ($sub) => $sub->where('regencies.kode_kabupaten_kota', $regencyCode))
                ->selectRaw('regencies.nama_kabupaten_kota as region, COUNT(*) as value')
                ->groupBy('regencies.nama_kabupaten_kota')
                ->orderByDesc('value')
                ->limit(15)
                ->get()
                ->map(static fn ($r): array => [
                    'region' => (string) $r->region,
                    'value' => (int) $r->value,
                    'unit' => 'faskes',
                ])->all();
        }

        if ($sectorSlug === 'pertanian' && Schema::hasTable('agricultural_lands')) {
            return DB::table('agricultural_lands')
                ->selectRaw('commodity as region, COALESCE(SUM(area_size), 0) as value')
                ->groupBy('commodity')
                ->orderByDesc('value')
                ->limit(12)
                ->get()
                ->map(static fn ($r): array => [
                    'region' => (string) $r->region,
                    'value' => round((float) $r->value, 2),
                    'unit' => 'hektar',
                ])->all();
        }

        if ($sectorSlug === 'kebencanaan' && Schema::hasTable('disaster_incidents')) {
            return DB::table('disaster_incidents')
                ->when($year !== null, fn ($sub) => $sub->whereBetween('occurred_at', [sprintf('%04d-01-01 00:00:00', $year), sprintf('%04d-12-31 23:59:59', $year)]))
                ->selectRaw('regency as region, COUNT(*) as value')
                ->whereNotNull('regency')
                ->groupBy('regency')
                ->orderByDesc('value')
                ->limit(15)
                ->get()
                ->map(static fn ($r): array => [
                    'region' => (string) $r->region,
                    'value' => (int) $r->value,
                    'unit' => 'kejadian',
                ])->all();
        }

        return [];
    }

    /**
     * Separate published outputs explicitly by epistemic/model nature: clustering vs forecast vs classification.
     *
     * @param  array<int, array<string, mixed>>  $publications
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function partitionAnalysesByType(array $publications): array
    {
        $out = [
            'clustering' => [],
            'forecast' => [],
            'classification_and_regression' => [],
        ];

        foreach ($publications as $item) {
            $taskType = strtolower((string) ($item['task_type'] ?? ''));
            $target = strtolower((string) ($item['target'] ?? ''));
            if ($taskType === 'forecasting' || $target === 'population_forecast') {
                $out['forecast'][] = $item;
            } elseif ($taskType === 'clustering' || str_contains($target, 'cluster')) {
                $out['clustering'][] = $item;
            } else {
                $out['classification_and_regression'][] = $item;
            }
        }

        return $out;
    }

    /**
     * @return array<int, int>
     */
    private function collectAvailableYears(): array
    {
        $years = [];
        if (Schema::hasTable('populations')) {
            foreach (DB::table('populations')->distinct('tahun')->pluck('tahun') as $y) {
                if (is_numeric($y)) {
                    $years[] = (int) $y;
                }
            }
        }
        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    private function sectorPrimaryUnit(string $sectorSlug): string
    {
        return match ($sectorSlug) {
            'kependudukan' => 'jiwa',
            'pendidikan' => 'satuan pendidikan',
            'kesehatan' => 'fasilitas kesehatan',
            'pertanian' => 'hektar / unit lahan',
            'kebencanaan' => 'kejadian / zona',
            default => 'unit',
        };
    }
}
