<?php

namespace App\Services;

use App\Models\AssistanceDisbursement;
use App\Models\Family;
use App\Models\FamilyAsset;
use App\Models\House;
use App\Models\Individual;
use App\Models\SocialAssistanceRecipient;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Produces strictly anonymous demographic, housing, asset, and social assistance aggregations
 * with small-cell suppression (threshold K = 5) and zero-PII boundary assertions before ML exposure.
 */
class SocialAggregationService
{
    public const SUPPRESSION_THRESHOLD = 5;

    protected readonly SchemaAwarenessService $schemaAwareness;

    public function __construct(
        private readonly OperatorScopeService $scopeService,
        private readonly RegionHierarchyService $regionHierarchy,
        private readonly SensitiveDataCipher $cipher,
    ) {
        $this->schemaAwareness = new SchemaAwarenessService;
    }

    public function isSocialSchemaReady(): bool
    {
        return $this->schemaAwareness->isSocialProtectionReady();
    }

    /**
     * @return array<int, string>
     */
    public function missingSocialProtectionTables(): array
    {
        return (array) ($this->schemaAwareness->checkSocialProtectionTables()['missing'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $regionFilters
     * @return array<string, mixed>
     */
    public function aggregateSummary(?User $actor, array $regionFilters = []): array
    {
        $this->regionHierarchy->assertValidFilterHierarchy($regionFilters);

        $indQuery = Individual::query()->where('status_aktif', true);
        $famQuery = Family::query()->where('status_keluarga', 'aktif');
        $houseQuery = House::query();
        $recipientQuery = SocialAssistanceRecipient::query();

        if ($actor && $actor->role === 'operator') {
            $this->scopeService->assertHasActiveOperatorScope($actor);
            $this->scopeService->applyQueryRegionScope($indQuery, $actor);
            $this->scopeService->applyQueryRegionScope($famQuery, $actor);
            $this->scopeService->applyQueryRegionScope($houseQuery, $actor);
            $this->scopeService->applyQueryRegionScope($recipientQuery, $actor);
        }

        $this->regionHierarchy->applySectorRegionFilter($indQuery, $regionFilters);
        $this->regionHierarchy->applySectorRegionFilter($famQuery, $regionFilters);
        $this->regionHierarchy->applySectorRegionFilter($houseQuery, $regionFilters);
        $this->regionHierarchy->applySectorRegionFilter($recipientQuery, $regionFilters);

        $currentYear = (int) date('Y');
        $indCount = (clone $indQuery)->count();
        $maleCount = (clone $indQuery)->where('jenis_kelamin', 'L')->count();
        $femaleCount = (clone $indQuery)->where('jenis_kelamin', 'P')->count();
        $youthCount = (clone $indQuery)->whereNotNull('tahun_lahir')->where('tahun_lahir', '>', $currentYear - 18)->count();
        $workingCount = (clone $indQuery)->whereNotNull('tahun_lahir')->whereBetween('tahun_lahir', [$currentYear - 59, $currentYear - 18])->count();
        $elderlyCount = (clone $indQuery)->whereNotNull('tahun_lahir')->where('tahun_lahir', '<', $currentYear - 59)->count();

        $famCount = (clone $famQuery)->count();
        $houseCount = (clone $houseQuery)->count();
        $livableCount = (clone $houseQuery)->where('kondisi_bangunan', 'Layak Huni')->count();
        $cleanWaterCount = (clone $houseQuery)->where('sumber_air_layak', true)->count();
        $sanitationCount = (clone $houseQuery)->where('sanitasi_layak', true)->count();
        $sanitationBothCount = (clone $houseQuery)->where('sumber_air_layak', true)->where('sanitasi_layak', true)->count();

        $familyIds = (clone $famQuery)->pluck('id');
        $assetRows = $familyIds->isEmpty()
            ? collect()
            : FamilyAsset::query()
                ->whereIn('keluarga_id', $familyIds)
                ->where('status_aktif', true)
                ->selectRaw('kategori, COUNT(*) AS cnt')
                ->groupBy('kategori')
                ->orderBy('kategori')
                ->get();
        $rawAssetCounts = [];
        $assetTotal = 0;
        foreach ($assetRows as $row) {
            $c = (int) $row->cnt;
            $assetTotal += $c;
            $rawAssetCounts[(string) $row->kategori] = $c;
        }
        $suppressedAssetCounts = $this->suppressPartition($rawAssetCounts);
        $assetByCategory = [];
        foreach ($suppressedAssetCounts as $kat => $metric) {
            $assetByCategory[] = array_merge(['kategori' => $kat], $metric);
        }

        $recTotal = (clone $recipientQuery)->count();
        $rawRecStatusCounts = (clone $recipientQuery)
            ->selectRaw('status_verifikasi, COUNT(*) AS cnt')
            ->groupBy('status_verifikasi')
            ->orderBy('status_verifikasi')
            ->pluck('cnt', 'status_verifikasi')
            ->map(fn ($v) => (int) $v)
            ->all();
        $suppressedRecStatusCounts = $this->suppressPartition($rawRecStatusCounts);
        $recByStatus = [];
        foreach ($suppressedRecStatusCounts as $statusKey => $metric) {
            $recByStatus[] = array_merge(['status_verifikasi' => $statusKey], $metric);
        }

        $recIds = (clone $recipientQuery)->pluck('id');
        $disbursedCount = $recIds->isEmpty()
            ? 0
            : AssistanceDisbursement::query()
                ->whereIn('bantuan_sosial_id', $recIds)
                ->where('status_penyaluran', 'disalurkan')
                ->count();

        // Regional breakdown across regencies with primary & complementary suppression
        $regionalRows = $this->buildRegionalRows($indQuery, $famQuery, $houseQuery, $recipientQuery);

        $genderMetrics = $this->suppressPartition([
            'laki_laki' => $maleCount,
            'perempuan' => $femaleCount,
        ]);
        $ageMetrics = $this->suppressPartition([
            'usia_dibawah_18' => $youthCount,
            'usia_18_59' => $workingCount,
            'usia_60_plus' => $elderlyCount,
        ]);

        $sanitationIndex = $this->safeSanitationPercent($houseCount, $sanitationBothCount);

        $result = [
            'suppression_threshold' => self::SUPPRESSION_THRESHOLD,
            'privacy_notice' => 'Kelompok dengan 1 hingga '.(self::SUPPRESSION_THRESHOLD - 1).' entitas serta sel komplementernya disupresi untuk mencegah identifikasi ulang penduduk.',
            'demography' => [
                'total_individu' => $this->suppressCount($indCount),
                'laki_laki' => $genderMetrics['laki_laki'],
                'perempuan' => $genderMetrics['perempuan'],
                'usia_dibawah_18' => $ageMetrics['usia_dibawah_18'],
                'usia_18_59' => $ageMetrics['usia_18_59'],
                'usia_60_plus' => $ageMetrics['usia_60_plus'],
            ],
            'families_and_housing' => [
                'total_keluarga_aktif' => $this->suppressCount($famCount),
                'total_rumah' => $this->suppressCount($houseCount),
                'rumah_layak_huni' => $this->suppressCount($livableCount),
                'sumber_air_layak' => $this->suppressCount($cleanWaterCount),
                'sanitasi_layak' => $this->suppressCount($sanitationCount),
                'indeks_sanitasi_persen' => $sanitationIndex,
            ],
            'assets' => [
                'total_aset_aktif' => $this->suppressCount($assetTotal),
                'by_kategori' => $assetByCategory,
                'catatan' => 'Agregasi kategori tidak memuat nilai individu atau identifikasi keluarga dan tidak digunakan otomatis untuk keputusan kelayakan bansos.',
            ],
            'social_assistance' => [
                'total_penerima_terdaftar' => $this->suppressCount($recTotal),
                'penyaluran_terealisasi' => $this->suppressCount($disbursedCount),
                'by_status_verifikasi' => $recByStatus,
            ],
            'regional_breakdown' => $regionalRows,
        ];

        $this->cipher->assertNoPiiKeys($result);

        return $result;
    }

    /**
     * Build anonymized regional indicators aligned with existing 6 ML targets without any PII or automated training.
     *
     * @param  array<string, mixed>  $regionFilters
     * @return array<string, mixed>
     */
    public function buildAnonymousMlContribution(array $regionFilters = []): array
    {
        $summary = $this->aggregateSummary(null, $regionFilters);

        $eligibleRegions = collect($summary['regional_breakdown'])
            ->filter(fn (array $row) => ! ($row['individu']['suppressed'] ?? true))
            ->values();

        $mlRows = $eligibleRegions->map(function (array $row): array {
            $houseCount = $row['rumah']['count'] ?? 0;
            $sanitationIdx = null;
            if (is_int($houseCount) && $houseCount >= self::SUPPRESSION_THRESHOLD) {
                $sanitationIdx = $row['indeks_sanitasi_persen'];
            }

            return [
                'kode_kabupaten_kota' => $row['kode_kabupaten_kota'],
                'nama_kabupaten_kota' => $row['nama_kabupaten_kota'],
                'jumlah_penduduk_agregat' => $row['individu']['count'],
                'jumlah_keluarga_agregat' => $row['keluarga']['count'],
                'jumlah_rumah_terdata' => $row['rumah']['count'],
                'indeks_sanitasi' => $sanitationIdx,
            ];
        })->all();

        $payload = [
            'suppression_threshold' => self::SUPPRESSION_THRESHOLD,
            'pii_stripped' => true,
            'auto_training_enabled' => false,
            'auto_assistance_eligibility' => false,
            'total_regencies_eligible' => count($mlRows),
            'total_regencies_suppressed' => count($summary['regional_breakdown']) - count($mlRows),
            'target_contributions' => [
                'population_cluster' => [
                    'ready_rows' => count($mlRows),
                    'note' => 'Menyediakan agregat jumlah_penduduk wilayah yang lolos ambang privasi K >= 5 (belum menggantikan fitur kepadatan & laju pertumbuhan tahunan).',
                ],
                'population_forecast' => [
                    'ready_rows' => count($mlRows),
                    'note' => 'Menyediakan snapshot populasi lintas wilayah; tetap memerlukan minimal 6 observasi tahunan historis per wilayah untuk pelatihan SARIMAX.',
                ],
                'health_region_cluster' => [
                    'ready_rows' => collect($mlRows)->whereNotNull('indeks_sanitasi')->count(),
                    'note' => 'Menyediakan indikator indeks_sanitasi agregat dari data rumah layak air/sanitasi yang lolos suppression tanpa PII pasien.',
                ],
                'education_indicator_rf' => [
                    'ready_rows' => count($mlRows),
                    'note' => 'Menyediakan konteks demografis wilayah teragregat untuk pemodelan Random Forest pendidikan; tidak mengirim identitas murid.',
                ],
                'agriculture_region_cluster' => [
                    'ready_rows' => 0,
                    'note' => 'Dipasok oleh agriculture_annual_metrics dan dataset lahan/produksi/iklim teragregat; aset lahan keluarga tidak dikirim individual ke ML.',
                ],
                'disaster_risk_classification' => [
                    'ready_rows' => 0,
                    'note' => 'Dipasok oleh fitur geografis & historis disaster_incidents berlabel risiko tanpa kolom leakage dampak pasca-kejadian; koordinat rumah tidak pernah dikirim ke ML.',
                ],
            ],
            'anonymous_regional_features' => $mlRows,
        ];

        $this->cipher->assertNoPiiKeys($payload);

        return $payload;
    }

    /**
     * @return array{count: int|null, suppressed: bool}
     */
    private function suppressCount(int $count): array
    {
        if ($count > 0 && $count < self::SUPPRESSION_THRESHOLD) {
            return ['count' => null, 'suppressed' => true];
        }

        return ['count' => $count, 'suppressed' => false];
    }

    /**
     * Apply primary suppression (1 <= N < K) plus secondary complementary suppression
     * when exactly one bucket in a partition is hidden so totals cannot reconstruct it.
     *
     * @param  array<string, int>  $counts
     * @return array<string, array{count: int|null, suppressed: bool}>
     */
    private function suppressPartition(array $counts): array
    {
        $metrics = [];
        $primarySuppressedKeys = [];
        $visiblePositive = [];

        foreach ($counts as $key => $count) {
            $metric = $this->suppressCount((int) $count);
            $metrics[$key] = $metric;
            if ($metric['suppressed']) {
                $primarySuppressedKeys[] = $key;
            } elseif ($count >= self::SUPPRESSION_THRESHOLD) {
                $visiblePositive[$key] = (int) $count;
            }
        }

        if (count($primarySuppressedKeys) === 1 && count($visiblePositive) >= 1) {
            asort($visiblePositive);
            $secondaryKey = array_key_first($visiblePositive);
            if ($secondaryKey !== null) {
                $metrics[$secondaryKey] = ['count' => null, 'suppressed' => true];
            }
        }

        return $metrics;
    }

    private function safeSanitationPercent(int $houseCount, int $sanitationBothCount): ?float
    {
        if ($houseCount < self::SUPPRESSION_THRESHOLD) {
            return null;
        }
        if ($sanitationBothCount > 0 && $sanitationBothCount < self::SUPPRESSION_THRESHOLD) {
            return null;
        }
        $nonCompliant = $houseCount - $sanitationBothCount;
        if ($nonCompliant > 0 && $nonCompliant < self::SUPPRESSION_THRESHOLD) {
            return null;
        }

        return round(($sanitationBothCount / $houseCount) * 100, 2);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildRegionalRows(
        Builder $indQuery,
        Builder $famQuery,
        Builder $houseQuery,
        Builder $recipientQuery,
    ): array {
        $indByReg = (clone $indQuery)->whereNotNull('regency_id')->selectRaw('regency_id, COUNT(*) AS cnt')->groupBy('regency_id')->pluck('cnt', 'regency_id');
        $famByReg = (clone $famQuery)->whereNotNull('regency_id')->selectRaw('regency_id, COUNT(*) AS cnt')->groupBy('regency_id')->pluck('cnt', 'regency_id');
        $houseByReg = (clone $houseQuery)->whereNotNull('regency_id')->selectRaw('regency_id, COUNT(*) AS cnt')->groupBy('regency_id')->pluck('cnt', 'regency_id');
        $sanByReg = (clone $houseQuery)
            ->whereNotNull('regency_id')
            ->where('sumber_air_layak', true)
            ->where('sanitasi_layak', true)
            ->selectRaw('regency_id, COUNT(*) AS cnt')
            ->groupBy('regency_id')
            ->pluck('cnt', 'regency_id');
        $recByReg = (clone $recipientQuery)->whereNotNull('regency_id')->selectRaw('regency_id, COUNT(*) AS cnt')->groupBy('regency_id')->pluck('cnt', 'regency_id');

        $regencyIds = $indByReg->keys()
            ->merge($famByReg->keys())
            ->merge($houseByReg->keys())
            ->merge($recByReg->keys())
            ->unique()
            ->values();

        if ($regencyIds->isEmpty()) {
            return [];
        }

        $regencies = DB::table('regencies')
            ->whereIn('id', $regencyIds)
            ->orderBy('kode_kabupaten_kota')
            ->get(['id', 'kode_kabupaten_kota', 'nama_kabupaten_kota']);

        return $regencies->map(function ($reg) use ($indByReg, $famByReg, $houseByReg, $sanByReg, $recByReg): array {
            $houseCount = (int) ($houseByReg[$reg->id] ?? 0);
            $sanBoth = (int) ($sanByReg[$reg->id] ?? 0);
            $sanIdx = $this->safeSanitationPercent($houseCount, $sanBoth);

            return [
                'regency_id' => (int) $reg->id,
                'kode_kabupaten_kota' => $reg->kode_kabupaten_kota,
                'nama_kabupaten_kota' => $reg->nama_kabupaten_kota,
                'individu' => $this->suppressCount((int) ($indByReg[$reg->id] ?? 0)),
                'keluarga' => $this->suppressCount((int) ($famByReg[$reg->id] ?? 0)),
                'rumah' => $this->suppressCount($houseCount),
                'penerima_bantuan' => $this->suppressCount((int) ($recByReg[$reg->id] ?? 0)),
                'indeks_sanitasi_persen' => $sanIdx,
            ];
        })->values()->all();
    }
}
