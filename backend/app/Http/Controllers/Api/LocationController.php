<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Location;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $locations = Location::latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Data lokasi berhasil diambil.',
            'data' => $locations->items(),
            'meta' => [
                'current_page' => $locations->currentPage(),
                'per_page' => $locations->perPage(),
                'total' => $locations->total(),
                'last_page' => $locations->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $point = Point::makeGeodetic(
            (float) $validated['latitude'],
            (float) $validated['longitude']
        );

        $location = Location::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'location' => $point,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Data lokasi berhasil ditambahkan.',
            'data' => $location,
        ], 201);
    }

    public function show(Location $location): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Detail lokasi berhasil diambil.',
            'data' => $location,
        ]);
    }

    public function update(Request $request, Location $location): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'latitude' => ['required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['required_with:latitude', 'numeric', 'between:-180,180'],
        ]);

        $payload = [];

        if (array_key_exists('name', $validated)) {
            $payload['name'] = $validated['name'];
        }

        if (array_key_exists('description', $validated)) {
            $payload['description'] = $validated['description'];
        }

        if (isset($validated['latitude'], $validated['longitude'])) {
            $payload['location'] = Point::makeGeodetic(
                (float) $validated['latitude'],
                (float) $validated['longitude']
            );
        }

        $location->update($payload);

        return response()->json([
            'status' => 'success',
            'message' => 'Data lokasi berhasil diperbarui.',
            'data' => $location->fresh(),
        ]);
    }

    public function destroy(Location $location): JsonResponse
    {
        $location->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Data lokasi berhasil dihapus.',
            'data' => null,
        ]);
    }
}