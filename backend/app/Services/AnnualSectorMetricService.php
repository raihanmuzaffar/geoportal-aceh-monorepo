<?php

namespace App\Services;

use App\Models\AgricultureAnnualMetric;
use App\Models\DisasterAnnualMetric;
use App\Models\EducationAnnualMetric;
use App\Models\HealthAnnualMetric;
use App\Models\PopulationAnnualMetric;
use App\Models\Regency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Typed domain service handling validation, explicit grain uniqueness, region sync,
 * and ML readiness checks for annual sectoral metric tables.
 */
class AnnualSectorMetricService
{
    /**
     * @return array<string, class-string<Model>>
     */
    private const SECTOR_MODELS = [
        'kependudukan' => PopulationAnnualMetric::class,
        'pendidikan' => EducationAnnualMetric::class,
        'kesehatan' => HealthAnnualMetric::class,
        'pertanian' => AgricultureAnnualMetric::class,
        'kebencanaan' => DisasterAnnualMetric::class,
    ];

    public function __construct(
        private readonly RegionHierarchyService $regionHierarchy,
        private readonly SchemaAwarenessService $schemaAwareness,
    ) {}

    public function isTableReady(string $sector): bool
    {
        return $this->schemaAwareness->isAnnualMetricTableReady($sector);
    }

    /**
     * @return array<int, string>
     */
    public function missingAnnualMetricResources(): array
    {
        return (array) ($this->schemaAwareness->checkAnnualMetricTables()['missing'] ?? []);
    }

    /**
     * @return class-string<Model>
     */
    public function resolveModelClass(string $sector): string
    {
        $slug = strtolower(trim($sector));
        if (! isset(self::SECTOR_MODELS[$slug])) {
            throw ValidationException::withMessages([
                'sector' => ['Sektor metrik tahunan harus kependudukan, pendidikan, kesehatan, pertanian, atau kebencanaan.'],
            ]);
        }

        return self::SECTOR_MODELS[$slug];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationRules(string $sector, bool $required = true): array
    {
        $slug = strtolower(trim($sector));
        $presence = $required ? ['required'] : ['sometimes', 'required'];

        $common = [
            'province_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'district_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'district_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'village_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'village_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'tahun' => [...$presence, 'integer', 'min:1945', 'max:2100'],
            'sumber_data' => [...$presence, 'string', 'max:180'],
            'dataset_version_id' => ['sometimes', 'nullable', 'integer', 'exists:dataset_versions,id'],
            'is_verified' => ['sometimes', 'boolean'],
        ];

        $specific = match ($slug) {
            'kependudukan' => [
                'jumlah_penduduk' => [...$presence, 'integer', 'min:1'],
                'kepadatan_penduduk_per_km2' => ['sometimes', 'nullable', 'numeric', 'min:0.01'],
                'laju_pertumbuhan_penduduk_persen' => ['sometimes', 'nullable', 'numeric', 'between:-50,50'],
                'jumlah_kelahiran' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'jumlah_kematian' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'migrasi_masuk' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'migrasi_keluar' => ['sometimes', 'nullable', 'integer', 'min:0'],
            ],
            'pendidikan' => [
                'jenjang_id' => ['sometimes', 'nullable', 'integer', 'exists:jenjang_pendidikan,id'],
                'jumlah_murid_sd' => [...$presence, 'integer', 'min:1'],
                'jumlah_murid_smp' => [...$presence, 'integer', 'min:1'],
                'jumlah_murid_sma' => [...$presence, 'integer', 'min:1'],
                'jumlah_sekolah_sd' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'jumlah_sekolah_smp' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'jumlah_sekolah_sma' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'jumlah_guru' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'rasio_murid_guru' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            ],
            'kesehatan' => [
                'jumlah_kasus_penyakit' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'jumlah_faskes' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'jumlah_tenaga_medis' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'rasio_tenaga_medis_per_1000' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'indeks_sanitasi' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
                'cakupan_kia' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
                'jumlah_penduduk' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'kategori_risiko' => ['sometimes', 'nullable', Rule::in(['Rendah', 'Sedang', 'Tinggi'])],
            ],
            'pertanian' => [
                'komoditas' => [...$presence, 'string', 'max:120'],
                'musim_tanam' => ['sometimes', 'nullable', 'string', 'max:60'],
                'luas_tanam_ha' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'luas_panen_ha' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'luas_ha' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'produksi_ton' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'produktivitas' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'curah_hujan_mm' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'suhu_c' => ['sometimes', 'nullable', 'numeric', 'between:-10,60'],
            ],
            'kebencanaan' => [
                'jenis_bencana' => [...$presence, 'string', 'max:100'],
                'jumlah_kejadian' => [...$presence, 'integer', 'min:0'],
                'kejadian_terverifikasi' => ['sometimes', 'integer', 'min:0'],
                'warga_terdampak' => ['sometimes', 'integer', 'min:0'],
                'korban_jiwa' => ['sometimes', 'integer', 'min:0'],
                'pengungsi' => ['sometimes', 'integer', 'min:0'],
                'kategori_risiko' => ['sometimes', 'nullable', Rule::in(['Rendah', 'Sedang', 'Tinggi'])],
                'sumber_label' => ['sometimes', 'nullable', 'string', 'max:180'],
                'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
                'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            ],
            default => [],
        };

        return array_merge($common, $specific);
    }

    /**
     * Prepare validated payload with canonical region FKs, canonical kode_wilayah,
     * domain integrity rules, and deterministic grain_key uniqueness check.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function preparePayload(string $sector, array $validated, ?Model $existing = null): array
    {
        $slug = strtolower(trim($sector));
        $modelClass = $this->resolveModelClass($slug);

        // Merge existing region IDs when updating without changing location.
        $regionInput = [
            'province_id' => $validated['province_id'] ?? null,
            'province_code' => $validated['province_code'] ?? null,
            'regency_id' => array_key_exists('regency_id', $validated) ? $validated['regency_id'] : $existing?->getAttribute('regency_id'),
            'regency_code' => $validated['regency_code'] ?? null,
            'district_id' => array_key_exists('district_id', $validated) ? $validated['district_id'] : $existing?->getAttribute('district_id'),
            'district_code' => $validated['district_code'] ?? null,
            'village_id' => array_key_exists('village_id', $validated) ? $validated['village_id'] : $existing?->getAttribute('village_id'),
            'village_code' => $validated['village_code'] ?? null,
        ];

        // If user sent *_code on update, let resolveAndValidateForWrite prefer explicit codes cleanly.
        foreach (['regency', 'district', 'village'] as $level) {
            if (! empty($validated["{$level}_code"])) {
                $regionInput["{$level}_id"] = null;
            }
        }

        $resolved = $this->regionHierarchy->resolveAndValidateForWrite($regionInput);
        if ($resolved['regency_id'] === null) {
            throw ValidationException::withMessages([
                'regency_id' => ['Metrik tahunan wajib merujuk minimal ke kabupaten/kota resmi pada master wilayah.'],
            ]);
        }

        $kodeWilayah = $resolved['village']?->kode_kelurahan_desa
            ?? $resolved['district']?->kode_kecamatan
            ?? $resolved['regency']?->kode_kabupaten_kota;

        $cleaned = $validated;
        foreach (['province_id', 'province_code', 'regency_code', 'district_code', 'village_code'] as $helperKey) {
            unset($cleaned[$helperKey]);
        }

        $cleaned['regency_id'] = $resolved['regency_id'];
        $cleaned['district_id'] = $resolved['district_id'];
        $cleaned['village_id'] = $resolved['village_id'];
        $cleaned['kode_wilayah'] = $kodeWilayah;

        $effectiveState = array_merge($existing ? $existing->toArray() : [], $cleaned);
        $this->assertSectorDomainRules($slug, $effectiveState);

        $grainKey = $this->computeGrainKey($slug, $kodeWilayah, $effectiveState);
        $cleaned['grain_key'] = $grainKey;

        $duplicate = $modelClass::query()
            ->where('grain_key', $grainKey)
            ->when($existing !== null, fn (Builder $q) => $q->where('id', '!=', $existing->getKey()))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'tahun' => ["Metrik tahunan untuk grain ({$grainKey}) sudah terdaftar; perbarui data yang ada daripada menduplikasi observasi."],
            ]);
        }

        return $cleaned;
    }

    /**
     * Evaluate anonymized ML feature readiness strictly from stored annual metrics without executing training.
     *
     * @return array<string, mixed>
     */
    public function evaluateMlReadiness(string $sector): array
    {
        if (! $this->schemaAwareness->isAnnualMetricTableReady($sector)) {
            $missing = $this->schemaAwareness->checkAnnualMetricTables()['missing'];

            return $this->schemaAwareness->getSchemaNotReadyResponse($missing, 'annual_metrics');
        }

        $slug = strtolower(trim($sector));
        $modelClass = $this->resolveModelClass($slug);

        $verified = fn (): Builder => $modelClass::query()->where('is_verified', true);

        $totalRows = $modelClass::query()->count();
        $verifiedRows = $verified()->count();
        $verifiedDistinctRegions = $verified()->distinct('regency_id')->count('regency_id');
        $verifiedYears = $verified()->distinct('tahun')->orderBy('tahun')->pluck('tahun')->map(fn ($y) => (int) $y)->all();
        $distinctRegions = $modelClass::query()->distinct('regency_id')->count('regency_id');
        $years = $modelClass::query()->distinct('tahun')->orderBy('tahun')->pluck('tahun')->map(fn ($y) => (int) $y)->all();

        $notes = [];
        $blockedReasons = [];
        $featureSummary = [];
        $readyForTargets = [];

        if ($slug === 'kependudukan') {
            $maxSeriesPerRegency = $verified()
                ->selectRaw('regency_id, COUNT(DISTINCT tahun) AS yr_cnt')
                ->groupBy('regency_id')
                ->pluck('yr_cnt')
                ->max() ?? 0;

            $featureSummary = [
                'verified_regions' => $verifiedDistinctRegions,
                'max_years_per_regency' => (int) $maxSeriesPerRegency,
            ];

            $readyForTargets = [
                'population_cluster' => $verifiedDistinctRegions >= 4,
                'population_forecast' => ((int) $maxSeriesPerRegency) >= 6,
            ];
            if (! $readyForTargets['population_cluster']) {
                $blockedReasons['population_cluster'][] = 'population_cluster membutuhkan minimal 4 kabupaten/kota terverifikasi pada periode yang sama.';
            }
            if (! $readyForTargets['population_forecast']) {
                $blockedReasons['population_forecast'][] = 'population_forecast (SARIMAX) membutuhkan minimal 6 observasi tahunan terverifikasi dan berurutan per wilayah.';
            }
        } elseif ($slug === 'pendidikan') {
            $labelColumn = 'rasio_murid_guru';
            $labelCount = $verified()->whereNotNull($labelColumn)->count();
            $featureColumns = [
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
                'jumlah_guru',
                'jumlah_sekolah_sd',
                'jumlah_sekolah_smp',
                'jumlah_sekolah_sma',
            ];
            $availableFeatures = [];
            foreach ($featureColumns as $column) {
                $count = $verified()->whereNotNull($column)->count();
                if ($count >= 8) {
                    $availableFeatures[] = $column;
                }
            }

            $featureSummary = [
                'label_column' => $labelColumn,
                'verified_label_rows' => $labelCount,
                'available_features' => $availableFeatures,
            ];

            $readyForTargets = [
                'education_indicator_rf' => $labelCount >= 8 && count($availableFeatures) >= 2,
            ];
            if ($labelCount < 8) {
                $blockedReasons['education_indicator_rf'][] = 'Random Forest membutuhkan label target eksplisit ('.$labelColumn.') pada minimal 8 baris terverifikasi.';
            }
            if (count($availableFeatures) < 2) {
                $blockedReasons['education_indicator_rf'][] = 'Random Forest membutuhkan minimal 2 fitur numerik lengkap; fitur tersedia: '.count($availableFeatures).'.';
            }
        } elseif ($slug === 'kesehatan') {
            $withMultiFeatures = $verified()
                ->whereNotNull('jumlah_faskes')
                ->whereNotNull('jumlah_tenaga_medis')
                ->count();

            $featureSummary = [
                'verified_rows_with_two_features' => $withMultiFeatures,
            ];

            $readyForTargets = [
                'health_region_cluster' => $withMultiFeatures >= 6,
            ];
            if (! $readyForTargets['health_region_cluster']) {
                $blockedReasons['health_region_cluster'][] = 'health_region_cluster (K-Means) membutuhkan minimal 6 observasi terverifikasi dengan minimal 2 indikator layanan kesehatan lengkap.';
            }
        } elseif ($slug === 'pertanian') {
            $withClusterFeatures = $verified()
                ->whereNotNull('luas_panen_ha')
                ->where(function (Builder $q): void {
                    $q->whereNotNull('produksi_ton')->orWhereNotNull('produktivitas');
                })
                ->count();

            $featureSummary = [
                'verified_rows_with_two_features' => $withClusterFeatures,
            ];

            $readyForTargets = [
                'agriculture_region_cluster' => $withClusterFeatures >= 6,
            ];
            if (! $readyForTargets['agriculture_region_cluster']) {
                $blockedReasons['agriculture_region_cluster'][] = 'agriculture_region_cluster (K-Means) membutuhkan minimal 6 observasi terverifikasi dengan minimal 2 fitur numerik lengkap (luas_panen_ha dan produksi_ton/produktivitas).';
            }
        } else {
            $labelColumns = ['kategori_risiko', 'tingkat_risiko', 'risk_level', 'label_risiko'];
            $labelColumn = null;
            foreach ($labelColumns as $candidate) {
                if (Schema::hasColumn('disaster_annual_metrics', $candidate)) {
                    $labelColumn = $candidate;
                    break;
                }
            }

            $distinctDisasterTypes = $verified()->distinct('jenis_bencana')->count('jenis_bencana');
            $hasLabelSourceColumn = Schema::hasColumn('disaster_annual_metrics', 'sumber_label');
            $labelQuery = $labelColumn ? $verified()->whereNotNull($labelColumn) : null;
            if ($labelQuery !== null && $hasLabelSourceColumn) {
                $labelQuery->whereNotNull('sumber_label');
            }
            $labelCount = $labelQuery?->count() ?? 0;
            $distinctRiskClasses = $labelQuery !== null
                ? $labelQuery->distinct($labelColumn)->count($labelColumn)
                : 0;
            $hasCoordinateColumns = Schema::hasColumn('disaster_annual_metrics', 'latitude')
                && Schema::hasColumn('disaster_annual_metrics', 'longitude');
            $coordinateRows = $hasCoordinateColumns
                ? $verified()->whereNotNull('latitude')->whereNotNull('longitude')->count()
                : 0;
            $hasPreEventCoordinates = $hasCoordinateColumns && $coordinateRows >= 10;

            $featureSummary = [
                'verified_rows' => $verifiedRows,
                'verified_distinct_regencies' => $verifiedDistinctRegions,
                'verified_distinct_disaster_types' => $distinctDisasterTypes,
                'label_column' => $labelColumn,
                'label_source_column' => $hasLabelSourceColumn ? 'sumber_label' : null,
                'verified_label_rows' => $labelCount,
                'distinct_risk_classes' => $distinctRiskClasses,
                'verified_coordinate_rows' => $coordinateRows,
                'has_pre_event_coordinates' => $hasPreEventCoordinates,
            ];

            $readyForTargets = [
                'disaster_risk_classification' => $labelColumn !== null
                    && $labelCount >= 10
                    && $distinctRiskClasses >= 2
                    && $verifiedRows >= 10
                    && $distinctDisasterTypes >= 2
                    && $hasPreEventCoordinates,
            ];

            if ($labelColumn === null) {
                $blockedReasons['disaster_risk_classification'][] = 'disaster_annual_metrics belum memiliki kolom label risiko historis resmi, sehingga klasifikasi Random Forest wajib diblokir.';
            } elseif ($labelCount < 10) {
                $blockedReasons['disaster_risk_classification'][] = 'Klasifikasi risiko membutuhkan minimal 10 label historis resmi terverifikasi beserta sumber label yang tercatat.';
            }
            if ($labelColumn !== null && $distinctRiskClasses < 2) {
                $blockedReasons['disaster_risk_classification'][] = 'Klasifikasi membutuhkan minimal 2 kelas risiko historis yang berbeda.';
            }
            if (! $hasPreEventCoordinates) {
                $blockedReasons['disaster_risk_classification'][] = 'Fitur pra-kejadian (latitude/longitude) belum mencakup minimal 10 baris terverifikasi; atribut pasca-kejadian tidak boleh dipakai sebagai fitur.';
            }
            if ($distinctDisasterTypes < 2) {
                $blockedReasons['disaster_risk_classification'][] = 'Klasifikasi membutuhkan minimal 2 jenis bencana berbeda.';
            }
        }

        return [
            'sector' => $slug,
            'total_rows' => $totalRows,
            'verified_rows' => $verifiedRows,
            'unverified_rows' => max(0, $totalRows - $verifiedRows),
            'distinct_regencies' => $distinctRegions,
            'verified_distinct_regencies' => $verifiedDistinctRegions,
            'years' => $years,
            'verified_years' => $verifiedYears,
            'target_readiness' => $readyForTargets,
            'blocked_reasons' => $blockedReasons,
            'feature_summary' => $featureSummary,
            'notes' => $notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function assertSectorDomainRules(string $sector, array $state): void
    {
        if ($sector === 'kesehatan') {
            $hasAnyFeature = false;
            foreach ([
                'jumlah_kasus_penyakit',
                'jumlah_faskes',
                'jumlah_tenaga_medis',
                'rasio_tenaga_medis_per_1000',
                'indeks_sanitasi',
                'cakupan_kia',
                'jumlah_penduduk',
            ] as $col) {
                if (isset($state[$col]) && $state[$col] !== '' && $state[$col] !== null) {
                    $hasAnyFeature = true;
                    break;
                }
            }
            if (! $hasAnyFeature) {
                throw ValidationException::withMessages([
                    'jumlah_faskes' => ['Minimal satu indikator numerik kesehatan wajib diisi agar metrik valid untuk analitik.'],
                ]);
            }
        } elseif ($sector === 'pertanian') {
            $hasTarget = (isset($state['produktivitas']) && $state['produktivitas'] !== null)
                || (isset($state['produksi_ton']) && $state['produksi_ton'] !== null);
            $hasArea = (isset($state['luas_panen_ha']) && $state['luas_panen_ha'] !== null)
                || (isset($state['luas_tanam_ha']) && $state['luas_tanam_ha'] !== null)
                || (isset($state['luas_ha']) && $state['luas_ha'] !== null);

            if (! $hasTarget && ! $hasArea) {
                throw ValidationException::withMessages([
                    'produktivitas' => ['Minimal isi target (produktivitas/produksi_ton) atau luas lahan pertanian tahunan.'],
                ]);
            }
        } elseif ($sector === 'kebencanaan') {
            $total = (int) ($state['jumlah_kejadian'] ?? 0);
            $verified = (int) ($state['kejadian_terverifikasi'] ?? 0);
            if ($verified > $total) {
                throw ValidationException::withMessages([
                    'kejadian_terverifikasi' => ['Jumlah kejadian terverifikasi tidak boleh melebihi total jumlah kejadian.'],
                ]);
            }

            $label = $state['kategori_risiko'] ?? null;
            $labelSource = trim((string) ($state['sumber_label'] ?? ''));
            if ($label !== null && $label !== '' && $labelSource === '') {
                throw ValidationException::withMessages([
                    'sumber_label' => ['Label risiko historis wajib disertai sumber label resmi agar tidak dianggap label buatan model.'],
                ]);
            }

            $hasLat = isset($state['latitude']) && $state['latitude'] !== null && $state['latitude'] !== '';
            $hasLon = isset($state['longitude']) && $state['longitude'] !== null && $state['longitude'] !== '';
            if ($hasLat !== $hasLon) {
                throw ValidationException::withMessages([
                    'latitude' => ['Koordinat pra-kejadian harus memuat latitude dan longitude secara berpasangan.'],
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function computeGrainKey(string $sector, string $kodeWilayah, array $state): string
    {
        $tahun = (int) $state['tahun'];

        return match ($sector) {
            'pendidikan' => ! empty($state['jenjang_id'])
                ? sprintf('%s:%d:j%d', $kodeWilayah, $tahun, (int) $state['jenjang_id'])
                : sprintf('%s:%d', $kodeWilayah, $tahun),
            'pertanian' => sprintf(
                '%s:%d:%s:%s',
                $kodeWilayah,
                $tahun,
                strtolower(trim((string) $state['komoditas'])),
                strtolower(trim((string) ($state['musim_tanam'] ?? 'tahunan'))) ?: 'tahunan',
            ),
            'kebencanaan' => sprintf(
                '%s:%d:%s',
                $kodeWilayah,
                $tahun,
                strtolower(trim((string) $state['jenis_bencana'])),
            ),
            default => sprintf('%s:%d', $kodeWilayah, $tahun),
        };
    }

    public function buildRegencyCodeLookup(int $regencyId): ?string
    {
        return Regency::query()->whereKey($regencyId)->value('kode_kabupaten_kota');
    }
}
