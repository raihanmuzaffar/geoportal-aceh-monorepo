<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Api\Concerns\ValidatesPostgisGeometry;
use App\Http\Controllers\Controller;
use App\Models\DisasterZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DisasterZoneController extends Controller
{
    use IntegratesMasterRegion, ValidatesPostgisGeometry, RecordsSectorAuditLog;
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'disaster_type' => ['sometimes', 'string', 'max:100'],
            'regency' => ['sometimes', 'string', 'max:150'],
            'district' => ['sometimes', 'string', 'max:150'],
            'susceptibility_level' => [
                'sometimes',
                'in:Sangat Rendah,Rendah,Sedang,Tinggi,Sangat Tinggi',
            ],
            'is_ml_prediction' => ['sometimes', 'boolean'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated);
        if ($request->user() === null) {
            $query->where('is_ml_prediction', false);
        }
        $this->applyBboxFilter($query, 'boundary', $validated['bbox'] ?? null);

        $zones = $query
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Data zona kerawanan berhasil diambil.',
            'data' => $zones->getCollection()
                ->map(fn (DisasterZone $zone) => $this->zoneData($zone))
                ->values(),
            'meta' => [
                'current_page' => $zones->currentPage(),
                'per_page' => $zones->perPage(),
                'total' => $zones->total(),
                'last_page' => $zones->lastPage(),
            ],
        ]);
    }

    public function geojson(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'disaster_type' => ['sometimes', 'string', 'max:100'],
            'regency' => ['sometimes', 'string', 'max:150'],
            'district' => ['sometimes', 'string', 'max:150'],
            'susceptibility_level' => [
                'sometimes',
                'in:Sangat Rendah,Rendah,Sedang,Tinggi,Sangat Tinggi',
            ],
            'is_ml_prediction' => ['sometimes', 'boolean'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated);
        if ($request->user() === null) {
            $query->where('is_ml_prediction', false);
        }
        $this->applyBboxFilter($query, 'boundary', $validated['bbox'] ?? null);

        $zones = $query
            ->orderByDesc('created_at')
            ->limit(5000)
            ->get();

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $zones->map(fn (DisasterZone $zone) => [
                'type' => 'Feature',
                'id' => $zone->id,
                'geometry' => $zone->boundary?->toGeoJsonArray(),
                'properties' => $this->zoneProperties($zone),
            ])->values(),
        ]);
    }

    public function show(DisasterZone $zone): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Detail zona kerawanan berhasil diambil.',
            'data' => $this->zoneData($zone),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);

        $validated['boundary'] = $this->parseMultiPolygonWithSrid(
            $validated['boundary'],
            'boundary',
        );

        // CRUD publik hanya menerima zona manual, bukan hasil prediksi ML.
        $validated['is_ml_prediction'] = false;
        $validated['ml_metadata'] = null;
        $validated['prediction_date'] = null;

        $zone = DB::transaction(function () use ($request, $validated): DisasterZone {
            $zone = DisasterZone::query()->create($validated);

            $this->recordSectorAuditLog(
                $request,
                'kebencanaan',
                'create',
                $zone,
                before: null,
                after: $this->snapshotSectorAttributes($zone),
                changedFields: array_keys($validated),
            );

            return $zone;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Zona kerawanan berhasil ditambahkan.',
            'data' => $this->zoneData($zone),
        ], 201);
    }

    public function update(Request $request, DisasterZone $zone): JsonResponse
    {
        if ($blocked = $this->guardImmutableMlZone($zone)) {
            return $blocked;
        }

        $validated = $request->validate($this->rules(required: false));
        $validated = $this->mergeResolvedRegionColumns($validated, $zone);

        if (array_key_exists('boundary', $validated)) {
            $validated['boundary'] = $this->parseMultiPolygonWithSrid(
                $validated['boundary'],
                'boundary',
            );
        }

        $updated = DB::transaction(function () use ($request, $zone, $validated): DisasterZone {
            $before = $this->snapshotSectorAttributes($zone);
            $zone->update($validated);
            $fresh = $zone->refresh();

            $this->recordSectorAuditLog(
                $request,
                'kebencanaan',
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
            'message' => 'Zona kerawanan berhasil diperbarui.',
            'data' => $this->zoneData($updated),
        ]);
    }

    public function destroy(Request $request, DisasterZone $zone): JsonResponse
    {
        if ($blocked = $this->guardImmutableMlZone($zone)) {
            return $blocked;
        }

        DB::transaction(function () use ($request, $zone): void {
            $before = $this->snapshotSectorAttributes($zone);
            $zone->delete();

            $this->recordSectorAuditLog(
                $request,
                'kebencanaan',
                'delete',
                $zone,
                before: $before,
                after: null,
                changedFields: array_keys($before),
            );
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Zona kerawanan berhasil dihapus.',
            'data' => null,
        ]);
    }

    private function guardImmutableMlZone(DisasterZone $zone): ?JsonResponse
    {
        if (! $zone->is_ml_prediction) {
            return null;
        }

        return response()->json([
            'status' => 'error',
            'code' => 'ML_PREDICTION_ZONE_IMMUTABLE',
            'message' => 'Zona kerawanan hasil prediksi ML tidak dapat dimodifikasi atau dihapus melalui endpoint CRUD manual.',
            'data' => null,
        ], 422);
    }

    private function filteredQuery(array $filters)
    {
        $query = DisasterZone::query()
            ->withMasterRegions()
            ->when(
                $filters['disaster_type'] ?? null,
                fn ($query, $value) => $query->where('disaster_type', $value)
            )
            ->when(
                $filters['regency'] ?? null,
                fn ($query, $value) => $query->where('regency', $value)
            )
            ->when(
                $filters['district'] ?? null,
                fn ($query, $value) => $query->where('district', $value)
            )
            ->when(
                $filters['susceptibility_level'] ?? null,
                fn ($query, $value) => $query->where('susceptibility_level', $value)
            )
            ->when(
                array_key_exists('is_ml_prediction', $filters),
                fn ($query) => $query->where(
                    'is_ml_prediction',
                    filter_var($filters['is_ml_prediction'], FILTER_VALIDATE_BOOLEAN)
                )
            );

        return $this->applyRegionFilters($query, $filters);
    }

    private function rules(bool $required = true): array
    {
        $presence = $required
            ? ['required']
            : ['sometimes', 'required'];

        return array_merge(
            [
                'zone_name' => [...$presence, 'string', 'max:255'],
                'disaster_type' => [...$presence, 'string', 'max:100'],
                'susceptibility_level' => [
                    ...$presence,
                    'in:Sangat Rendah,Rendah,Sedang,Tinggi,Sangat Tinggi',
                ],
                'regency' => [...$presence, 'string', 'max:150'],
                'district' => ['sometimes', 'nullable', 'string', 'max:150'],
                'area_ha' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'data_source' => [...$presence, 'string', 'max:255'],
                'source_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
                // Field prediksi hanya boleh diisi oleh proses internal ML.
                'is_ml_prediction' => ['prohibited'],
                'ml_metadata' => ['prohibited'],
                'prediction_date' => ['prohibited'],
            ],
            $this->regionWriteRules(),
            $this->multiPolygonGeometryRules(
                'boundary',
                $presence,
                'Batas wilayah harus berupa GeoJSON MultiPolygon yang valid dan tidak boleh kosong.',
            ),
        );
    }

    private function zoneProperties(DisasterZone $zone): array
    {
        return array_merge([
            'id' => $zone->id,
            'zone_name' => $zone->zone_name,
            'disaster_type' => $zone->disaster_type,
            'susceptibility_level' => $zone->susceptibility_level,
            'regency' => $zone->regency,
            'district' => $zone->district,
            'area_ha' => $zone->area_ha,
            'data_source' => $zone->data_source,
            'source_reference' => $zone->source_reference,
            'is_ml_prediction' => $zone->is_ml_prediction,
            'ml_metadata' => $zone->ml_metadata,
            'prediction_date' => $zone->prediction_date?->toIso8601String(),
        ], $this->regionResponseData($zone));
    }

    private function zoneData(DisasterZone $zone): array
    {
        return [
            'id' => $zone->id,
            ...$this->zoneProperties($zone),
            'boundary' => $zone->boundary?->toGeoJsonArray(),
            'created_at' => $zone->created_at,
            'updated_at' => $zone->updated_at,
        ];
    }
}
