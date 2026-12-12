<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MlSector;
use App\Services\MlReadinessService;
use App\Services\SchemaReadinessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MlCatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $includeDeprecated = $request->boolean('include_deprecated', false);

        $sectors = MlSector::query()
            ->with(['targets' => static function ($query) use ($includeDeprecated): void {
                if (! $includeDeprecated) {
                    $query->where('status', '!=', 'deprecated');
                }
                $query->orderBy('id');
            }])
            ->orderBy('id')
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Katalog sektor dan target ML berhasil diambil.',
            'data' => $sectors,
        ]);
    }

    public function show(Request $request, string $sector): JsonResponse
    {
        $includeDeprecated = $request->boolean('include_deprecated', false);

        $item = MlSector::query()
            ->with(['targets' => static function ($query) use ($includeDeprecated): void {
                if (! $includeDeprecated) {
                    $query->where('status', '!=', 'deprecated');
                }
                $query->orderBy('id');
            }])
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

    public function readiness(Request $request, MlReadinessService $readinessService): JsonResponse
    {
        $includeDeprecated = $request->boolean('include_deprecated', false);

        return response()->json([
            'status' => 'success',
            'message' => 'Status kesiapan ML per target berhasil diambil.',
            'data' => $readinessService->evaluateAllTargets($includeDeprecated),
        ]);
    }

    public function schemaReadiness(SchemaReadinessService $service): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Status kesiapan skema database berhasil diambil.',
            'data' => $service->evaluate(),
        ]);
    }
}
