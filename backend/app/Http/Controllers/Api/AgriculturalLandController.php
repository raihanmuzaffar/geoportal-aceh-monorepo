<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Api\Concerns\ValidatesPostgisGeometry;
use App\Http\Controllers\Controller;
use App\Models\AgriculturalLand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AgriculturalLandController extends Controller
{
    use IntegratesMasterRegion, ValidatesPostgisGeometry, RecordsSectorAuditLog;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'commodity' => ['sometimes', 'string', 'max:255'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated);
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $lands = $query
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 10);

        return response()->json([
            'status' => 'success',
            'message' => 'Agricultural lands retrieved successfully',
            'data' => $lands->getCollection()
                ->map(fn (AgriculturalLand $land) => $this->landData($land))
                ->values(),
            'meta' => [
                'current_page' => $lands->currentPage(),
                'last_page' => $lands->lastPage(),
                'per_page' => $lands->perPage(),
                'total' => $lands->total(),
            ],
        ]);
    }

    public function geojson(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'commodity' => ['sometimes', 'string', 'max:255'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated);
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $lands = $query
            ->orderByDesc('id')
            ->limit(5000)
            ->get();

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $lands->map(fn (AgriculturalLand $land) => [
                'type' => 'Feature',
                'id' => $land->id,
                'geometry' => $land->location?->toGeoJsonArray(),
                'properties' => array_merge([
                    'id' => $land->id,
                    'commodity' => $land->commodity,
                    'area_size' => (float) $land->area_size,
                ], $this->regionResponseData($land)),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);
        $validated['location'] = $this->parseMultiPolygonWithSrid($validated['location']);

        $land = DB::transaction(function () use ($request, $validated): AgriculturalLand {
            $land = AgriculturalLand::query()->create($validated);

            $this->recordSectorAuditLog(
                $request,
                'pertanian',
                'create',
                $land,
                before: null,
                after: $this->snapshotSectorAttributes($land),
                changedFields: array_keys($validated),
            );

            return $land;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Agricultural land created successfully',
            'data' => $this->landData($land->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])),
        ], 201);
    }

    public function show(AgriculturalLand $land): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Agricultural land retrieved successfully',
            'data' => $this->landData($land->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])),
        ]);
    }

    public function update(Request $request, AgriculturalLand $land): JsonResponse
    {
        $validated = $request->validate($this->rules(required: false));
        $validated = $this->mergeResolvedRegionColumns($validated, $land);

        if (array_key_exists('location', $validated)) {
            $validated['location'] = $this->parseMultiPolygonWithSrid($validated['location']);
        }

        $updated = DB::transaction(function () use ($request, $land, $validated): AgriculturalLand {
            $before = $this->snapshotSectorAttributes($land);
            $land->update($validated);
            $fresh = $land->refresh();

            $this->recordSectorAuditLog(
                $request,
                'pertanian',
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
            'message' => 'Agricultural land updated successfully',
            'data' => $this->landData($updated),
        ]);
    }

    public function destroy(Request $request, AgriculturalLand $land)
    {
        DB::transaction(function () use ($request, $land): void {
            $before = $this->snapshotSectorAttributes($land);
            $land->delete();

            $this->recordSectorAuditLog(
                $request,
                'pertanian',
                'delete',
                $land,
                before: $before,
                after: null,
                changedFields: array_keys($before),
            );
        });

        return response()->noContent();
    }

    private function filteredQuery(array $filters)
    {
        $query = AgriculturalLand::query()
            ->withMasterRegions()
            ->when(
                $filters['commodity'] ?? null,
                function ($query, $value) {
                    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
                    $query->where('commodity', 'ilike', '%' . $escaped . '%');
                }
            );

        return $this->applyRegionFilters($query, $filters);
    }

    private function rules(bool $required = true): array
    {
        $presence = $required ? ['required'] : ['sometimes', 'required'];

        return array_merge(
            [
                'farmer_id' => ['sometimes', 'nullable', 'integer', 'exists:data_petani,id'],
                'owner_name' => $required ? ['required_without:farmer_id', 'nullable', 'string', 'max:255'] : ['sometimes', 'nullable', 'string', 'max:255'],
                'commodity' => [...$presence, 'string', 'max:255'],
                'area_size' => [...$presence, 'numeric', 'gt:0'],
            ],
            $this->regionWriteRules(),
            $this->multiPolygonGeometryRules(
                'location',
                $presence,
                'Lokasi lahan pertanian harus berupa GeoJSON MultiPolygon valid dan tidak boleh kosong.',
            ),
        );
    }

    private function landData(AgriculturalLand $land): array
    {
        return array_merge([
            'id' => $land->id,
            'farmer_id' => $land->farmer_id,
            'commodity' => $land->commodity,
            'area_size' => (float) $land->area_size,
            'location' => $land->location?->toGeoJsonArray(),
            'created_at' => $land->created_at,
            'updated_at' => $land->updated_at,
        ], $this->regionResponseData($land));
    }
}
