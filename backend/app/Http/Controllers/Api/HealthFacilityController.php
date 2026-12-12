<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Api\Concerns\ValidatesPostgisGeometry;
use App\Http\Controllers\Controller;
use App\Models\HealthFacility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class HealthFacilityController extends Controller
{
    use IntegratesMasterRegion, ValidatesPostgisGeometry, RecordsSectorAuditLog;

    private const FACILITY_TYPES = ['RS', 'Puskesmas', 'Klinik'];

    public function geojson(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'type' => ['sometimes', 'string', Rule::in(self::FACILITY_TYPES)],
            'status_aktif' => ['sometimes', 'boolean'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = HealthFacility::query()
            ->withMasterRegions()
            ->when($validated['type'] ?? null, fn ($query, $value) => $query->where('type', $value))
            ->when(
                array_key_exists('status_aktif', $validated),
                fn ($query) => $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN)),
            );

        $this->applyRegionFilters($query, $validated);
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $facilities = $query
            ->orderBy('name')
            ->limit(5000)
            ->get();

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $facilities->map(fn (HealthFacility $facility) => [
                'type' => 'Feature',
                'id' => $facility->id,
                'geometry' => $facility->location?->toGeoJsonArray(),
                'properties' => array_merge([
                    'id' => $facility->id,
                    'name' => $facility->name,
                    'type' => $facility->type,
                    'address' => $facility->address,
                    'status_aktif' => (bool) ($facility->status_aktif ?? true),
                ], $this->regionResponseData($facility)),
            ])->values(),
        ]);
    }

    public function index(Request $request)
    {
        $validated = $request->validate(array_merge([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'type' => ['sometimes', 'string', Rule::in(self::FACILITY_TYPES)],
            'status_aktif' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'string', 'max:150'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = HealthFacility::query()
            ->withMasterRegions()
            ->withCount('services')
            ->when($validated['type'] ?? null, fn ($query, $value) => $query->where('type', $value))
            ->when(
                array_key_exists('status_aktif', $validated),
                fn ($query) => $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN)),
            )
            ->when($validated['search'] ?? null, function ($query, $value) {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
                $query->where(function ($sub) use ($escaped) {
                    $sub->where('name', 'ilike', '%' . $escaped . '%')
                        ->orWhere('address', 'ilike', '%' . $escaped . '%');
                });
            });

        $this->applyRegionFilters($query, $validated);
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $facilities = $query
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Data fasilitas kesehatan berhasil diambil.',
            'data' => $facilities->getCollection()
                ->map(fn (HealthFacility $facility) => $this->facilityData($facility))
                ->values(),
            'meta' => [
                'current_page' => $facilities->currentPage(),
                'per_page' => $facilities->perPage(),
                'total' => $facilities->total(),
                'last_page' => $facilities->lastPage(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);
        $validated['location'] = $this->parsePointWithSrid($validated['location']);

        $facility = DB::transaction(function () use ($request, $validated): HealthFacility {
            $facility = HealthFacility::query()->create($validated);

            $this->recordSectorAuditLog(
                $request,
                'kesehatan',
                'create',
                $facility,
                before: null,
                after: $this->snapshotSectorAttributes($facility),
                changedFields: array_keys($validated),
            );

            return $facility;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Fasilitas kesehatan berhasil ditambahkan.',
            'data' => $this->facilityData($facility->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])),
        ], 201);
    }

    public function show(HealthFacility $facility)
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Data fasilitas kesehatan berhasil diambil.',
            'data' => $this->facilityData($facility->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])),
        ]);
    }

    public function update(Request $request, HealthFacility $facility)
    {
        $validated = $request->validate($this->rules(required: false));
        $validated = $this->mergeResolvedRegionColumns($validated, $facility);

        if (array_key_exists('location', $validated)) {
            $validated['location'] = $this->parsePointWithSrid($validated['location']);
        }

        $updated = DB::transaction(function () use ($request, $facility, $validated): HealthFacility {
            $before = $this->snapshotSectorAttributes($facility);
            $facility->update($validated);
            $fresh = $facility->refresh();

            $this->recordSectorAuditLog(
                $request,
                'kesehatan',
                'update',
                $fresh,
                before: $before,
                after: $this->snapshotSectorAttributes($fresh),
                changedFields: array_keys($validated),
            );

            return $fresh;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Fasilitas kesehatan berhasil diperbarui.',
            'data' => $this->facilityData($updated),
        ]);
    }

    public function destroy(Request $request, HealthFacility $facility)
    {
        if ($facility->services()->exists()) {
            return response()->json([
                'status' => 'error',
                'code' => 'FACILITY_HAS_SERVICES',
                'message' => 'Fasilitas kesehatan tidak dapat dihapus karena masih memiliki layanan kesehatan terdaftar.',
            ], 409);
        }

        DB::transaction(function () use ($request, $facility): void {
            $before = $this->snapshotSectorAttributes($facility);
            $facility->delete();

            $this->recordSectorAuditLog(
                $request,
                'kesehatan',
                'delete',
                $facility,
                before: $before,
                after: null,
                changedFields: array_keys($before),
            );
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Fasilitas kesehatan berhasil dihapus.',
            'data' => null,
        ]);
    }

    private function rules(bool $required = true): array
    {
        $presence = $required ? ['required'] : ['sometimes', 'required'];

        return array_merge(
            [
                'name' => [...$presence, 'string', 'max:255'],
                'type' => [...$presence, 'string', Rule::in(self::FACILITY_TYPES)],
                'address' => [...$presence, 'string'],
                'status_aktif' => ['sometimes', 'boolean'],
            ],
            $this->regionWriteRules(),
            $this->pointGeometryRules(
                'location',
                $presence,
                'Lokasi harus berupa GeoJSON Point yang valid dan tidak boleh kosong.',
            ),
        );
    }

    private function facilityData(HealthFacility $facility): array
    {
        return array_merge([
            'id' => $facility->id,
            'name' => $facility->name,
            'type' => $facility->type,
            'address' => $facility->address,
            'status_aktif' => (bool) ($facility->status_aktif ?? true),
            'services_count' => $facility->services_count ?? null,
            'location' => $facility->location?->toGeoJsonArray(),
            'created_at' => $facility->created_at,
            'updated_at' => $facility->updated_at,
        ], $this->regionResponseData($facility));
    }
}
