<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MlSector;
use Illuminate\Http\JsonResponse;

class MlCatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $sectors = MlSector::query()
            ->with('targets')
            ->orderBy('id')
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Katalog sektor dan target ML berhasil diambil.',
            'data' => $sectors,
        ]);
    }

    public function show(string $sector): JsonResponse
    {
        $item = MlSector::query()
            ->with('targets')
            ->where('slug', $sector)
            ->first();

        if (! $item) {
            return response()->json([
                'status' => 'error',
                'code' => 'SECTOR_NOT_FOUND',
                'message' => 'Sektor ML tidak ditemukan.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Detail sektor ML berhasil diambil.',
            'data' => $item,
        ]);
    }
}
