<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Http\Resources\HouseOccupancyResource;
use App\Http\Resources\HouseResource;
use App\Models\Family;
use App\Models\House;
use App\Models\HouseOccupancy;
use App\Services\OperatorScopeService;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HouseController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    private const MAX_EXPORT_ROWS = 1000;

    private const OWNERSHIP_STATUSES = ['Milik Sendiri', 'Kontrak/Sewa', 'Bebas Sewa', 'Dinas', 'Lainnya'];

    private const CONDITIONS = ['Layak Huni', 'Rusak Ringan', 'Rusak Sedang', 'Rusak Berat'];

    private const BUILDING_TYPES = ['Permanen', 'Semi Permanen', 'Non Permanen'];

    public function __construct(
        private readonly OperatorScopeService $scopeService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());

        $validated = $request->validate(array_merge([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'kondisi_bangunan' => ['sometimes', 'nullable', Rule::in(self::CONDITIONS)],
            'status_kepemilikan' => ['sometimes', 'nullable', Rule::in(self::OWNERSHIP_STATUSES)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = House::query()
            ->withMasterRegions()
            ->withCount('activeOccupancies')
            ->orderByDesc('id');

        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        if (! empty($validated['kondisi_bangunan'])) {
            $query->where('kondisi_bangunan', $validated['kondisi_bangunan']);
        }
        if (! empty($validated['status_kepemilikan'])) {
            $query->where('status_kepemilikan', $validated['status_kepemilikan']);
        }
        if (! empty($validated['search'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $validated['search']));
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped): void {
                $q->where('kode_rumah', $op, "%{$escaped}%")
                    ->orWhere('jenis_bangunan', $op, "%{$escaped}%")
                    ->orWhere('sumber_data', $op, "%{$escaped}%");
            });
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar rumah berhasil diambil.',
            'data' => $paginator->getCollection()
                ->map(fn (House $house) => (new HouseResource($house, false))->resolve($request))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, House $house): JsonResponse
    {
        $this->scopeService->assertRegionInScope(
            $request->user(),
            $house->regency_id,
            $house->district_id,
            $house->village_id,
        );

        $house->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'occupancies' => fn ($q) => $q->with('family:id,kode_keluarga,status_keluarga')->orderByDesc('started_at'),
        ])->loadCount('activeOccupancies');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail rumah berhasil diambil.',
            'data' => (new HouseResource($house, false))->resolve($request),
        ]);
    }

    public function sensitiveDetail(Request $request, House $house): JsonResponse
    {
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $house->regency_id,
                $house->district_id,
                $house->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'rumah', $e->getMessage(), $house->id);
            throw $e;
        }

        $this->recordResidentAuditLog(
            $request,
            'rumah',
            'read_sensitive',
            $house,
            null,
            ['kode_rumah' => $house->kode_rumah, 'fields_scope' => 'address_and_coordinates'],
            ['read_sensitive'],
        );

        $house->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'occupancies' => fn ($q) => $q->with('family:id,kode_keluarga,status_keluarga')->orderByDesc('started_at'),
        ])->loadCount('activeOccupancies');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail sensitif rumah berhasil diambil.',
            'data' => (new HouseResource($house, true))->resolve($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);

        if (empty($validated['regency_id'])) {
            throw ValidationException::withMessages(['regency_id' => ['Rumah wajib merujuk minimal ke kabupaten/kota resmi.']]);
        }

        $this->scopeService->assertRegionInScope(
            $request->user(),
            (int) $validated['regency_id'],
            $validated['district_id'] ?? null,
            $validated['village_id'] ?? null,
        );

        $attributes = $this->mapWritableAttributes($validated, null, $request);

        $house = DB::transaction(function () use ($request, $attributes): House {
            $created = House::query()->create($attributes);
            $this->recordResidentAuditLog(
                $request,
                'rumah',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($attributes),
            );

            return $created;
        });

        $house->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])->loadCount('activeOccupancies');

        return response()->json([
            'status' => 'success',
            'message' => 'Data rumah berhasil disimpan.',
            'data' => (new HouseResource($house, true))->resolve($request),
        ], 201);
    }

    public function update(Request $request, House $house): JsonResponse
    {
        $this->scopeService->assertRegionInScope($request->user(), $house->regency_id, $house->district_id, $house->village_id);

        $validated = $request->validate($this->rules($house));
        $validated = $this->mergeResolvedRegionColumns($validated, $house);

        $targetRegency = $validated['regency_id'] ?? $house->regency_id;
        $targetDistrict = array_key_exists('district_id', $validated) ? $validated['district_id'] : $house->district_id;
        $targetVillage = array_key_exists('village_id', $validated) ? $validated['village_id'] : $house->village_id;
        if ($targetRegency === null) {
            throw ValidationException::withMessages(['regency_id' => ['Kabupaten/kota rumah wajib terisi.']]);
        }

        $this->scopeService->assertRegionInScope($request->user(), (int) $targetRegency, $targetDistrict, $targetVillage);

        $attributes = $this->mapWritableAttributes($validated, $house, $request);

        DB::transaction(function () use ($request, $house, $attributes): void {
            $before = $this->snapshotSectorAttributes($house);
            $house->update($attributes);
            $this->recordResidentAuditLog(
                $request,
                'rumah',
                'update',
                $house,
                $before,
                $this->snapshotSectorAttributes($house->fresh()),
                array_keys($attributes),
            );
        });

        $house->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])->loadCount('activeOccupancies');

        return response()->json([
            'status' => 'success',
            'message' => 'Data rumah berhasil diperbarui.',
            'data' => (new HouseResource($house, true))->resolve($request),
        ]);
    }

    /**
     * Assign or move a family into this house, ending any previous active occupancy without deleting history.
     */
    public function moveFamily(Request $request, House $house): JsonResponse
    {
        $this->scopeService->assertRegionInScope($request->user(), $house->regency_id, $house->district_id, $house->village_id);

        $validated = $request->validate([
            'keluarga_id' => ['required', 'integer', 'exists:keluarga,id'],
            'started_at' => ['required', 'date', 'before_or_equal:today'],
            'catatan_kepindahan' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $family = Family::query()->findOrFail((int) $validated['keluarga_id']);
        $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);

        $activePrev = HouseOccupancy::query()
            ->where('keluarga_id', $family->id)
            ->where('status_hunian', 'aktif')
            ->whereNull('ended_at')
            ->first();

        if ($activePrev) {
            if ((int) $activePrev->rumah_id === (int) $house->id) {
                throw ValidationException::withMessages([
                    'keluarga_id' => ['Keluarga tersebut sudah menghuni rumah ini secara aktif.'],
                ]);
            }
            if ($validated['started_at'] < $activePrev->started_at->format('Y-m-d')) {
                throw ValidationException::withMessages([
                    'started_at' => ['Tanggal pindah tidak boleh mendahului tanggal mulai hunian sebelumnya.'],
                ]);
            }
        }

        $occupancy = DB::transaction(function () use ($request, $activePrev, $family, $house, $validated): HouseOccupancy {
            if ($activePrev) {
                $before = $this->snapshotSectorAttributes($activePrev);
                $activePrev->update([
                    'status_hunian' => 'berakhir',
                    'ended_at' => $validated['started_at'],
                    'catatan_kepindahan' => $validated['catatan_kepindahan'] ?? 'Pindah ke rumah baru',
                ]);
                $this->recordResidentAuditLog(
                    $request,
                    'rumah',
                    'occupancy_end',
                    $activePrev,
                    $before,
                    $this->snapshotSectorAttributes($activePrev->fresh()),
                    ['status_hunian', 'ended_at'],
                );
            }

            $created = HouseOccupancy::query()->create([
                'keluarga_id' => $family->id,
                'rumah_id' => $house->id,
                'status_hunian' => 'aktif',
                'started_at' => $validated['started_at'],
                'catatan_kepindahan' => $validated['catatan_kepindahan'] ?? null,
                'created_by' => $request->user()?->id,
            ]);

            $this->recordResidentAuditLog(
                $request,
                'rumah',
                'occupancy_start',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                ['keluarga_id', 'rumah_id', 'started_at'],
            );

            return $created;
        });

        $occupancy->load(['family:id,kode_keluarga,status_keluarga', 'house:id,kode_rumah,kondisi_bangunan']);

        return response()->json([
            'status' => 'success',
            'message' => 'Riwayat hunian keluarga pada rumah berhasil diperbarui.',
            'data' => (new HouseOccupancyResource($occupancy))->resolve($request),
        ], 201);
    }

    public function destroy(Request $request, House $house): JsonResponse
    {
        if (HouseOccupancy::query()->where('rumah_id', $house->id)->where('status_hunian', 'aktif')->whereNull('ended_at')->exists()) {
            return response()->json([
                'status' => 'error',
                'code' => 'HOUSE_HAS_ACTIVE_OCCUPANCY',
                'message' => 'Rumah masih berpenghuni aktif. Pindahkan hunian keluarga terlebih dahulu.',
            ], 409);
        }

        DB::transaction(function () use ($request, $house): void {
            $before = $this->snapshotSectorAttributes($house);
            $this->recordResidentAuditLog($request, 'rumah', 'delete', $house, $before, null, ['deleted_at']);
            $house->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data rumah berhasil dihapus secara lunak.',
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());
        $validated = $request->validate($this->regionFilterRules());

        $query = House::query()->withMasterRegions()->orderBy('kode_rumah');
        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        $rows = $query->limit(self::MAX_EXPORT_ROWS)->get();

        $anchor = $rows->first() ?? new House(['id' => 0]);
        $this->recordResidentAuditLog(
            $request,
            'rumah',
            'export',
            $anchor,
            null,
            ['exported_count' => $rows->count(), 'pii_included' => false, 'limit' => self::MAX_EXPORT_ROWS],
            ['export'],
        );

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            // Ekspor anonim: tanpa alamat rinci & tanpa koordinat presisi rumah.
            fputcsv($out, [
                'kode_rumah',
                'status_kepemilikan',
                'kondisi_bangunan',
                'jenis_bangunan',
                'jumlah_lantai',
                'sumber_air_layak',
                'sanitasi_layak',
                'kode_kabupaten_kota',
                'nama_kabupaten_kota',
                'kode_kecamatan',
                'nama_kecamatan',
            ]);
            foreach ($rows as $house) {
                $region = $house->toRegionMetadata();
                fputcsv($out, [
                    $this->sanitizeCsvCell($house->kode_rumah),
                    $this->sanitizeCsvCell($house->status_kepemilikan),
                    $this->sanitizeCsvCell($house->kondisi_bangunan),
                    $this->sanitizeCsvCell($house->jenis_bangunan),
                    $house->jumlah_lantai ?? '',
                    $house->sumber_air_layak === null ? '' : ($house->sumber_air_layak ? 'ya' : 'tidak'),
                    $house->sanitasi_layak === null ? '' : ($house->sanitasi_layak ? 'ya' : 'tidak'),
                    $this->sanitizeCsvCell($region['regency']['kode_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['regency']['nama_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['district']['kode_kecamatan'] ?? ''),
                    $this->sanitizeCsvCell($region['district']['nama_kecamatan'] ?? ''),
                ]);
            }
            fclose($out);
        }, 'rekap-rumah-teranonimasi.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?House $existing = null): array
    {
        $presence = $existing === null ? ['required'] : ['sometimes', 'required'];

        return array_merge([
            'kode_rumah' => [
                ...$presence,
                'string',
                'max:40',
                Rule::unique('rumah', 'kode_rumah')->ignore($existing?->id),
            ],
            'alamat_lengkap' => [...$presence, 'string', 'max:500'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'status_kepemilikan' => [...$presence, Rule::in(self::OWNERSHIP_STATUSES)],
            'kondisi_bangunan' => [...$presence, Rule::in(self::CONDITIONS)],
            'jenis_bangunan' => [...$presence, Rule::in(self::BUILDING_TYPES)],
            'jumlah_lantai' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'sumber_air_layak' => ['sometimes', 'nullable', 'boolean'],
            'sanitasi_layak' => ['sometimes', 'nullable', 'boolean'],
            'luas_bangunan_m2' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100000'],
            'tanggal_pendataan' => [...$presence, 'date', 'before_or_equal:today'],
            'sumber_data' => [...$presence, 'string', 'max:180'],
        ], $this->regionWriteRules());
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function mapWritableAttributes(array $validated, ?House $existing, Request $request): array
    {
        $attributes = [];
        $direct = [
            'kode_rumah',
            'province_id',
            'regency_id',
            'district_id',
            'village_id',
            'status_kepemilikan',
            'kondisi_bangunan',
            'jenis_bangunan',
            'jumlah_lantai',
            'sumber_air_layak',
            'sanitasi_layak',
            'luas_bangunan_m2',
            'tanggal_pendataan',
            'sumber_data',
        ];
        foreach ($direct as $f) {
            if (array_key_exists($f, $validated)) {
                $attributes[$f] = $validated[$f];
            }
        }

        if (array_key_exists('alamat_lengkap', $validated)) {
            $attributes['alamat_encrypted'] = $validated['alamat_lengkap'];
        }

        if (array_key_exists('latitude', $validated) || array_key_exists('longitude', $validated)) {
            $lat = $validated['latitude'] ?? null;
            $lng = $validated['longitude'] ?? null;
            if ($lat === null || $lng === null) {
                $attributes['latitude'] = null;
                $attributes['longitude'] = null;
                if (DB::connection()->getDriverName() === 'pgsql') {
                    $attributes['location'] = null;
                }
            } else {
                $attributes['latitude'] = round((float) $lat, 7);
                $attributes['longitude'] = round((float) $lng, 7);
                if (DB::connection()->getDriverName() === 'pgsql') {
                    $attributes['location'] = Point::makeGeodetic((float) $lat, (float) $lng);
                }
            }
        }

        if ($existing === null) {
            $attributes['created_by'] = $request->user()?->id;
        }
        $attributes['updated_by'] = $request->user()?->id;

        return $attributes;
    }

    private function sanitizeCsvCell(?string $value): string
    {
        $raw = (string) ($value ?? '');
        if ($raw !== '' && in_array($raw[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $raw;
        }

        return $raw;
    }
}
