<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Models\AgriculturalLand;
use App\Models\Farmer;
use App\Services\OperatorScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Manages protected farmer records (data_petani) with strict RBAC, encryption at rest,
 * redacted audit logging, and anonymized aggregation/export endpoints.
 */
class FarmerController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    private const MAX_EXPORT_ROWS = 1000;

    public function __construct(
        private readonly OperatorScopeService $scopeService,
    ) {}

    private function applyScopedOperatorFilter(Builder $query, Request $request): void
    {
        $user = $request->user();
        if ($user && $user->role === 'operator') {
            $this->scopeService->assertHasActiveOperatorScope($user);
            $this->scopeService->applyQueryRegionScope($query, $user);
        }
    }

    private function assertScopedOperatorRegion(Request $request, ?int $regencyId, ?int $districtId = null, ?int $villageId = null): void
    {
        $user = $request->user();
        if ($user && $user->role === 'operator') {
            $this->scopeService->assertHasActiveOperatorScope($user);
            $this->scopeService->assertRegionInScope($user, $regencyId, $districtId, $villageId);
        }
    }

    /**
     * @param  array<int, int>  $landIds
     */
    private function assertScopedOperatorLands(Request $request, array $landIds): void
    {
        $user = $request->user();
        if (! $user || $user->role !== 'operator' || $landIds === []) {
            return;
        }

        $this->scopeService->assertHasActiveOperatorScope($user);
        $lands = AgriculturalLand::query()
            ->whereIn('id', $landIds)
            ->get(['id', 'regency_id', 'district_id', 'village_id']);

        foreach ($lands as $land) {
            $this->scopeService->assertRegionInScope($user, $land->regency_id, $land->district_id, $land->village_id);
        }
    }

    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate($this->regionFilterRules());

        $baseQuery = Farmer::query()->withMasterRegions();
        $this->applyRegionFilters($baseQuery, $validated);

        $totalPetani = (clone $baseQuery)->count();
        $aktifCount = (clone $baseQuery)->where('status', 'aktif')->count();
        $nonaktifCount = (clone $baseQuery)->where('status', 'nonaktif')->count();

        $farmerIds = (clone $baseQuery)->pluck('id');
        $landAgg = $farmerIds->isEmpty()
            ? (object) ['lands_count' => 0, 'total_area_ha' => 0]
            : DB::table('agricultural_lands')
                ->whereIn('farmer_id', $farmerIds)
                ->selectRaw('COUNT(*) AS lands_count, COALESCE(SUM(area_size), 0) AS total_area_ha')
                ->first();

        $byGroup = (clone $baseQuery)
            ->selectRaw("COALESCE(NULLIF(TRIM(kelompok_tani), ''), 'Mandiri / Belum Dikelompokkan') AS kelompok_tani, COUNT(*) AS farmers_count")
            ->groupByRaw("COALESCE(NULLIF(TRIM(kelompok_tani), ''), 'Mandiri / Belum Dikelompokkan')")
            ->orderByDesc('farmers_count')
            ->limit(25)
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Agregasi anonim data petani berhasil diambil.',
            'data' => [
                'total_petani' => $totalPetani,
                'aktif_count' => $aktifCount,
                'nonaktif_count' => $nonaktifCount,
                'unmapped_region_count' => (clone $baseQuery)->whereNull('regency_id')->count(),
                'linked_lands_count' => (int) ($landAgg->lands_count ?? 0),
                'total_luas_lahan_ha' => round((float) ($landAgg->total_area_ha ?? 0), 4),
                'by_kelompok_tani' => $byGroup,
            ],
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $validated = $request->validate($this->regionFilterRules());

        $query = Farmer::query()
            ->withMasterRegions()
            ->withCount('agriculturalLands')
            ->withSum('agriculturalLands', 'area_size')
            ->orderBy('kode_petani');
        $this->applyRegionFilters($query, $validated);
        $this->applyScopedOperatorFilter($query, $request);
        $farmers = $query->limit(self::MAX_EXPORT_ROWS)->get();

        // Audit export secara agregat tanpa menyimpan PII.
        $anchor = $farmers->first() ?? new Farmer(['id' => 0]);
        $this->recordSectorAuditLog(
            $request,
            'pertanian',
            'farmer_export_anonymized',
            $anchor,
            null,
            ['exported_count' => $farmers->count(), 'pii_included' => false],
            ['export'],
        );

        return response()->streamDownload(function () use ($farmers): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            // Ekspor hanya berisi kolom non-PII (tanpa nama_petani).
            fputcsv($out, [
                'kode_petani',
                'kelompok_tani',
                'status',
                'kode_kabupaten_kota',
                'nama_kabupaten_kota',
                'kode_kecamatan',
                'nama_kecamatan',
                'jumlah_lahan',
                'total_luas_ha',
            ]);
            foreach ($farmers as $farmer) {
                $region = $farmer->toRegionMetadata();
                fputcsv($out, [
                    $this->sanitizeCsvValue($farmer->kode_petani),
                    $this->sanitizeCsvValue($farmer->kelompok_tani ?? '-'),
                    $this->sanitizeCsvValue($farmer->status),
                    $this->sanitizeCsvValue($region['regency']['kode_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvValue($region['regency']['nama_kabupaten_kota'] ?? 'Belum terpetakan'),
                    $this->sanitizeCsvValue($region['district']['kode_kecamatan'] ?? ''),
                    $this->sanitizeCsvValue($region['district']['nama_kecamatan'] ?? ''),
                    (int) ($farmer->agricultural_lands_count ?? 0),
                    round((float) ($farmer->agricultural_lands_sum_area_size ?? 0), 4),
                ]);
            }
            fclose($out);
        }, 'rekap-petani-teranonimasi.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status' => ['sometimes', 'nullable', Rule::in(['aktif', 'nonaktif'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = Farmer::query()
            ->withMasterRegions()
            ->withCount('agriculturalLands')
            ->withSum('agriculturalLands', 'area_size')
            ->orderByDesc('id');

        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped): void {
                $q->where('kode_petani', $op, "%{$escaped}%")
                    ->orWhere('kelompok_tani', $op, "%{$escaped}%");
            });
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $this->applyRegionFilters($query, $validated);
        $this->applyScopedOperatorFilter($query, $request);

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Data petani berhasil diambil.',
            'data' => $paginator->getCollection()->map(fn (Farmer $farmer) => $this->farmerData($farmer))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, Farmer $farmer): JsonResponse
    {
        $this->assertScopedOperatorRegion($request, $farmer->regency_id, $farmer->district_id, $farmer->village_id);

        $farmer->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'agriculturalLands:id,farmer_id,commodity,area_size',
        ])
            ->loadCount('agriculturalLands')
            ->loadSum('agriculturalLands', 'area_size');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail data petani berhasil diambil.',
            'data' => $this->farmerData($farmer, includeLands: true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $landIds = $this->extractLandIds($validated);
        unset($validated['agricultural_land_id'], $validated['agricultural_land_ids']);

        $validated = $this->mergeResolvedRegionColumns($validated);
        $this->assertScopedOperatorRegion($request, $validated['regency_id'] ?? null, $validated['district_id'] ?? null, $validated['village_id'] ?? null);
        if ($landIds !== null && $landIds !== []) {
            $this->assertScopedOperatorLands($request, $landIds);
        }
        $validated['status'] = $validated['status'] ?? 'aktif';

        $farmer = DB::transaction(function () use ($request, $validated, $landIds): Farmer {
            $created = Farmer::query()->create($validated);

            if ($landIds !== null && $landIds !== []) {
                AgriculturalLand::query()
                    ->whereIn('id', $landIds)
                    ->update(['farmer_id' => $created->id]);
            }

            $this->recordSectorAuditLog(
                $request,
                'pertanian',
                'farmer_create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($validated),
            );

            return $created;
        });

        $farmer->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'agriculturalLands:id,farmer_id,commodity,area_size'])
            ->loadCount('agriculturalLands')
            ->loadSum('agriculturalLands', 'area_size');

        return response()->json([
            'status' => 'success',
            'message' => 'Data petani berhasil ditambahkan.',
            'data' => $this->farmerData($farmer, includeLands: true),
        ], 201);
    }

    public function update(Request $request, Farmer $farmer): JsonResponse
    {
        $this->assertScopedOperatorRegion($request, $farmer->regency_id, $farmer->district_id, $farmer->village_id);

        $validated = $request->validate($this->rules($farmer));
        $landIds = $this->extractLandIds($validated);
        unset($validated['agricultural_land_id'], $validated['agricultural_land_ids']);

        $validated = $this->mergeResolvedRegionColumns($validated, $farmer);
        $this->assertScopedOperatorRegion($request, $validated['regency_id'] ?? $farmer->regency_id, $validated['district_id'] ?? $farmer->district_id, $validated['village_id'] ?? $farmer->village_id);
        if ($landIds !== null && $landIds !== []) {
            $this->assertScopedOperatorLands($request, $landIds);
        }

        $updated = DB::transaction(function () use ($request, $farmer, $validated, $landIds): Farmer {
            $before = $this->snapshotSectorAttributes($farmer);
            $farmer->fill($validated)->save();

            if ($landIds !== null) {
                AgriculturalLand::query()
                    ->where('farmer_id', $farmer->id)
                    ->whereNotIn('id', $landIds)
                    ->update(['farmer_id' => null]);

                if ($landIds !== []) {
                    AgriculturalLand::query()
                        ->whereIn('id', $landIds)
                        ->update(['farmer_id' => $farmer->id]);
                }
            }

            $fresh = $farmer->refresh();
            $this->recordSectorAuditLog(
                $request,
                'pertanian',
                'farmer_update',
                $fresh,
                $before,
                $this->snapshotSectorAttributes($fresh),
                array_keys($validated),
            );

            return $fresh;
        });

        $updated->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'agriculturalLands:id,farmer_id,commodity,area_size'])
            ->loadCount('agriculturalLands')
            ->loadSum('agriculturalLands', 'area_size');

        return response()->json([
            'status' => 'success',
            'message' => 'Data petani berhasil diperbarui.',
            'data' => $this->farmerData($updated, includeLands: true),
        ]);
    }

    public function destroy(Request $request, Farmer $farmer): JsonResponse
    {
        DB::transaction(function () use ($request, $farmer): void {
            $before = $this->snapshotSectorAttributes($farmer);
            AgriculturalLand::query()->where('farmer_id', $farmer->id)->update(['farmer_id' => null]);
            $this->recordSectorAuditLog($request, 'pertanian', 'farmer_delete', $farmer, $before, null, ['id']);
            $farmer->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data petani berhasil dihapus.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?Farmer $existing = null): array
    {
        $presence = $existing === null ? ['required'] : ['sometimes', 'required'];

        return array_merge([
            'kode_petani' => [
                ...$presence,
                'string',
                'max:40',
                Rule::unique('data_petani', 'kode_petani')->ignore($existing?->id),
            ],
            'nama_petani' => [...$presence, 'string', 'max:180'],
            'kelompok_tani' => ['sometimes', 'nullable', 'string', 'max:160'],
            'status' => ['sometimes', Rule::in(['aktif', 'nonaktif'])],
            'catatan_terbatas' => ['sometimes', 'nullable', 'string', 'max:500'],
            'agricultural_land_id' => ['sometimes', 'nullable', 'integer', 'exists:agricultural_lands,id'],
            'agricultural_land_ids' => ['sometimes', 'nullable', 'array'],
            'agricultural_land_ids.*' => ['integer', 'exists:agricultural_lands,id'],
        ], $this->regionWriteRules());
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<int, int>|null
     */
    private function extractLandIds(array $validated): ?array
    {
        if (array_key_exists('agricultural_land_ids', $validated)) {
            $ids = is_array($validated['agricultural_land_ids']) ? $validated['agricultural_land_ids'] : [];

            return array_values(array_unique(array_map('intval', $ids)));
        }
        if (array_key_exists('agricultural_land_id', $validated)) {
            return $validated['agricultural_land_id'] !== null
                ? [(int) $validated['agricultural_land_id']]
                : [];
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function farmerData(Farmer $farmer, bool $includeLands = false): array
    {
        $payload = array_merge([
            'id' => $farmer->id,
            'kode_petani' => $farmer->kode_petani,
            'nama_petani' => $farmer->nama_petani,
            'kelompok_tani' => $farmer->kelompok_tani,
            'status' => $farmer->status,
            'catatan_terbatas' => $farmer->catatan_terbatas,
            'lands_count' => (int) ($farmer->agricultural_lands_count ?? 0),
            'total_luas_lahan_ha' => round((float) ($farmer->agricultural_lands_sum_area_size ?? 0), 4),
            'is_region_mapped' => $farmer->regency_id !== null,
            'created_at' => $farmer->created_at,
            'updated_at' => $farmer->updated_at,
        ], $this->regionResponseData($farmer));

        if ($includeLands) {
            $payload['agricultural_lands'] = $farmer->agriculturalLands
                ->map(fn (AgriculturalLand $land) => [
                    'id' => $land->id,
                    'commodity' => $land->commodity,
                    'area_size' => (float) $land->area_size,
                ])
                ->values();
        }

        return $payload;
    }

    private function sanitizeCsvValue(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }

        return $str;
    }
}
