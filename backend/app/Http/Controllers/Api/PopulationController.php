<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Api\Concerns\ValidatesPostgisGeometry;
use App\Http\Controllers\Controller;
use App\Models\Population;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PopulationController extends Controller
{
    use IntegratesMasterRegion, ValidatesPostgisGeometry, RecordsSectorAuditLog;

    public function geojson(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'tahun' => ['sometimes', 'integer', 'min:1', 'max:32767'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = Population::query()
            ->withMasterRegions()
            ->when($validated['tahun'] ?? null, fn ($query, $value) => $query->where('tahun', $value));

        $this->applyRegionFilters($query, $validated);
        $this->applyBboxFilter($query, 'area', $validated['bbox'] ?? null);

        $populations = $query
            ->orderByDesc('tahun')
            ->orderBy('kecamatan')
            ->limit(5000)
            ->get();

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $populations->map(fn (Population $population) => [
                'type' => 'Feature',
                'id' => $population->id,
                'geometry' => $population->area?->toGeoJsonArray(),
                'properties' => array_merge([
                    'id' => $population->id,
                    'wilayah' => $population->wilayah,
                    'kecamatan' => $population->kecamatan,
                    'jumlah_penduduk' => $population->jumlah_penduduk,
                    'total_penduduk' => $population->jumlah_penduduk,
                    'laki_laki' => $population->laki_laki,
                    'perempuan' => $population->perempuan,
                    'luas_km2' => $population->luas_km2 !== null ? (float) $population->luas_km2 : null,
                    'kepadatan' => $population->kepadatan,
                    'tahun' => $population->tahun,
                ], $this->regionResponseData($population)),
            ])->values(),
        ]);
    }

    public function index(Request $request)
    {
        $validated = $request->validate(array_merge([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'tahun' => ['sometimes', 'integer', 'min:1', 'max:32767'],
            'kecamatan' => ['sometimes', 'string', 'max:255'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = Population::query()
            ->withMasterRegions()
            ->when($validated['tahun'] ?? null, fn ($query, $value) => $query->where('tahun', $value))
            ->when($validated['kecamatan'] ?? null, function ($query, $value) {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
                $query->where('kecamatan', 'ilike', '%' . $escaped . '%');
            });

        $this->applyRegionFilters($query, $validated);
        $this->applyBboxFilter($query, 'area', $validated['bbox'] ?? null);

        $populations = $query
            ->orderByDesc('tahun')
            ->orderBy('kecamatan')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Data kependudukan berhasil diambil.',
            'data' => $populations->getCollection()
                ->map(fn (Population $population) => $this->populationData($population))
                ->values(),
            'meta' => [
                'current_page' => $populations->currentPage(),
                'per_page' => $populations->perPage(),
                'total' => $populations->total(),
                'last_page' => $populations->lastPage(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);
        $validated['area'] = $this->parseMultiPolygonWithSrid($validated['area'], 'area');

        $population = DB::transaction(function () use ($request, $validated): Population {
            $population = Population::query()->create($validated);

            $this->recordSectorAuditLog(
                $request,
                'kependudukan',
                'create',
                $population,
                before: null,
                after: $this->snapshotSectorAttributes($population),
                changedFields: array_keys($validated),
            );

            return $population;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kependudukan berhasil ditambahkan.',
            'data' => $this->populationData($population->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])),
        ], 201);
    }

    public function show(Population $population)
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Data kependudukan berhasil diambil.',
            'data' => $this->populationData($population->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])),
        ]);
    }

    public function update(Request $request, Population $population)
    {
        $validated = $request->validate($this->rules(required: false));
        $validated = $this->mergeResolvedRegionColumns($validated, $population);

        if (array_key_exists('area', $validated)) {
            $validated['area'] = $this->parseMultiPolygonWithSrid($validated['area'], 'area');
        }

        $updated = DB::transaction(function () use ($request, $population, $validated): Population {
            $before = $this->snapshotSectorAttributes($population);
            $population->update($validated);
            $fresh = $population->refresh();

            $this->recordSectorAuditLog(
                $request,
                'kependudukan',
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
            'message' => 'Data kependudukan berhasil diperbarui.',
            'data' => $this->populationData($updated),
        ]);
    }

    public function destroy(Request $request, Population $population)
    {
        DB::transaction(function () use ($request, $population): void {
            $before = $this->snapshotSectorAttributes($population);
            $population->delete();

            $this->recordSectorAuditLog(
                $request,
                'kependudukan',
                'delete',
                $population,
                before: $before,
                after: null,
                changedFields: array_keys($before),
            );
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kependudukan berhasil dihapus.',
            'data' => null,
        ]);
    }

    private function rules(bool $required = true): array
    {
        $presence = $required ? ['required'] : ['sometimes', 'required'];
        $optional = ['sometimes', 'nullable'];

        return array_merge(
            [
                'kecamatan' => [...$presence, 'string', 'max:255'],
                'jumlah_penduduk' => [...$presence, 'integer', 'min:0'],
                'tahun' => [...$presence, 'integer', 'min:1', 'max:32767'],
                'wilayah' => [...$optional, 'string', 'max:255'],
                'laki_laki' => [...$optional, 'integer', 'min:0'],
                'perempuan' => [...$optional, 'integer', 'min:0'],
                'luas_km2' => [...$optional, 'numeric', 'min:0.01'],
                'kepadatan' => [...$optional, 'integer', 'min:0'],
            ],
            $this->regionWriteRules(),
            $this->multiPolygonGeometryRules(
                'area',
                $presence,
                'Geometri harus berupa MultiPolygon valid dan tidak boleh kosong.',
            ),
        );
    }

    private function populationData(Population $population): array
    {
        $luasKm2 = $population->luas_km2 !== null
            ? (float) $population->luas_km2
            : null;

        return array_merge([
            'id' => $population->id,
            'wilayah' => $population->wilayah,
            'kecamatan' => $population->kecamatan,
            'jumlah_penduduk' => $population->jumlah_penduduk,
            'total_penduduk' => $population->jumlah_penduduk,
            'laki_laki' => $population->laki_laki,
            'perempuan' => $population->perempuan,
            'luas_km2' => $luasKm2,
            'kepadatan' => $population->kepadatan,
            'tahun' => $population->tahun,
            'area' => $population->area?->toGeoJsonArray(),
            'created_at' => $population->created_at,
            'updated_at' => $population->updated_at,
        ], $this->regionResponseData($population));
    }
}
