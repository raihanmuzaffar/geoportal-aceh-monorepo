<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DisasterEvacuationFeature;
use Clickbar\Magellan\Data\Geometries\LineString;
use Clickbar\Magellan\Data\Geometries\Point;
use Clickbar\Magellan\IO\Generator\Geojson\GeojsonGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DisasterEvacuationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DisasterEvacuationFeature::query();

        if ($request->filled('disaster_type')) {
            $query->where('disaster_type', $request->string('disaster_type'));
        }

        if ($request->filled('feature_type')) {
            $query->where('feature_type', $request->string('feature_type'));
        }

        $items = $query->latest()->get()->map(fn (DisasterEvacuationFeature $item) => $this->formatItem($item));

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function geojson(Request $request): JsonResponse
    {
        $query = DisasterEvacuationFeature::query();

        if ($request->filled('disaster_type')) {
            $query->where('disaster_type', $request->string('disaster_type'));
        }

        if ($request->filled('feature_type')) {
            $query->where('feature_type', $request->string('feature_type'));
        }

        $generator = new GeojsonGenerator();
        $features = $query->get()->map(function (DisasterEvacuationFeature $item) use ($generator) {
            return [
                'type' => 'Feature',
                'id' => $item->id,
                'geometry' => $item->geometry ? json_decode($generator->generate($item->geometry), true) : null,
                'properties' => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'disaster_type' => $item->disaster_type,
                    'feature_type' => $item->feature_type,
                    'capacity' => $item->capacity,
                    'status' => $item->status,
                    'created_at' => $item->created_at?->toISOString(),
                ],
            ];
        })->values();

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    public function show(DisasterEvacuationFeature $feature): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->formatItem($feature),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePayload($request);
        $geometry = $this->buildGeometry($validated['feature_type'], $validated['geometry']);

        $feature = DisasterEvacuationFeature::create([
            'name' => $validated['name'],
            'disaster_type' => $validated['disaster_type'],
            'feature_type' => $validated['feature_type'],
            'capacity' => $validated['capacity'] ?? null,
            'status' => $validated['status'] ?? 'aktif',
            'geometry' => $geometry,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Fitur evakuasi berhasil ditambahkan.',
            'data' => $this->formatItem($feature),
        ], 201);
    }

    public function update(Request $request, DisasterEvacuationFeature $feature): JsonResponse
    {
        $validated = $this->validatePayload($request, true);

        $updateData = collect($validated)->except('geometry')->toArray();

        if (isset($validated['geometry'])) {
            $featureType = $validated['feature_type'] ?? $feature->feature_type;
            $updateData['geometry'] = $this->buildGeometry($featureType, $validated['geometry']);
        }

        $feature->update($updateData);

        return response()->json([
            'status' => 'success',
            'message' => 'Fitur evakuasi berhasil diperbarui.',
            'data' => $this->formatItem($feature->fresh()),
        ]);
    }

    public function destroy(DisasterEvacuationFeature $feature): JsonResponse
    {
        $feature->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Fitur evakuasi berhasil dihapus.',
        ]);
    }

    private function validatePayload(Request $request, bool $isUpdate = false): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:255'],
            'disaster_type' => [$req, Rule::in(['Banjir', 'Gempa', 'Longsor'])],
            'feature_type' => [$req, Rule::in(['posko_pengungsian', 'jalur_evakuasi'])],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'status' => ['sometimes', 'string', 'max:50'],
            'geometry' => [$req, 'array'],
            'geometry.type' => ['required_with:geometry', Rule::in(['Point', 'LineString'])],
            'geometry.coordinates' => ['required_with:geometry', 'array'],
        ]);
    }

    private function buildGeometry(string $featureType, array $geo): Point|LineString
    {
        if ($featureType === 'posko_pengungsian') {
            [$lng, $lat] = $geo['coordinates'];
            return Point::makeGeodetic((float) $lat, (float) $lng);
        }

        $points = array_map(
            fn (array $coord) => Point::makeGeodetic((float) $coord[1], (float) $coord[0]),
            $geo['coordinates']
        );

        return LineString::make($points);
    }

    private function formatItem(DisasterEvacuationFeature $item): array
    {
        $generator = new GeojsonGenerator();

        return [
            'id' => $item->id,
            'name' => $item->name,
            'disaster_type' => $item->disaster_type,
            'feature_type' => $item->feature_type,
            'capacity' => $item->capacity,
            'status' => $item->status,
            'geometry' => $item->geometry ? json_decode($generator->generate($item->geometry), true) : null,
            'created_at' => $item->created_at?->toISOString(),
            'updated_at' => $item->updated_at?->toISOString(),
        ];
    }
}