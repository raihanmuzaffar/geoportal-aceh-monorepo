<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PublicAnalyticsService;
use App\Services\PublicPublicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicIntelligenceController extends Controller
{
    public function __construct(
        private readonly PublicPublicationService $publicationService,
        private readonly PublicAnalyticsService $analyticsService,
    ) {}

    public function datasets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'tahun' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'status' => ['sometimes', 'nullable', 'string', 'in:PUBLISHED'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $res = $this->publicationService->listPublicDatasets($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Katalog dataset publik terverifikasi berhasil diambil.',
            'data' => $res['items'],
            'meta' => $res['meta'],
        ]);
    }

    public function datasetDetail(string $id): JsonResponse
    {
        $item = $this->publicationService->findPublicDataset($id);
        if ($item === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'RESOURCE_NOT_FOUND',
                'message' => 'Dataset publik tidak ditemukan atau belum dipublikasikan.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Detail dataset publik berhasil diambil.',
            'data' => $item,
        ]);
    }

    public function publications(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'target' => ['sometimes', 'nullable', 'string', 'max:100'],
            'period' => ['sometimes', 'nullable', 'string', 'max:60'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $res = $this->publicationService->listPublicPublications($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar hasil analisis terpublikasi berhasil diambil.',
            'data' => $res['items'],
            'meta' => $res['meta'],
        ]);
    }

    public function publicationDetail(string $id): JsonResponse
    {
        $item = $this->publicationService->findPublicPublication($id);
        if ($item === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'PUBLICATION_NOT_AVAILABLE',
                'message' => 'Publikasi tidak ditemukan atau tidak tersedia untuk publik.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Detail publikasi berhasil diambil.',
            'data' => $item,
        ]);
    }

    public function sectorSummary(Request $request, string $sector): JsonResponse
    {
        if (! array_key_exists($sector, PublicPublicationService::SECTORS)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sektor tidak dikenali.',
                'data' => null,
            ], 404);
        }

        $validated = $request->validate([
            'tahun' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'period' => ['sometimes', 'nullable', 'string', 'max:60'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'target' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Ringkasan sektor {$sector} berhasil diambil.",
            'data' => $this->analyticsService->getSectorAnalytics($sector, $validated),
        ]);
    }

    public function analyticsOverview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'tahun' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'period' => ['sometimes', 'nullable', 'string', 'max:60'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Ringkasan analitik publik lintas sektor berhasil diambil.',
            'data' => $this->analyticsService->getOverview($validated),
        ]);
    }

    public function sectorAnalytics(Request $request, string $sector): JsonResponse
    {
        return $this->sectorSummary($request, $sector);
    }

    public function gisLayers(): JsonResponse
    {
        $layers = $this->publicationService->listPublicGisLayers();

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar layer WebGIS publik berhasil diambil.',
            'data' => $layers,
        ]);
    }

    public function gisLayerMeta(string $layer): JsonResponse
    {
        $layers = $this->publicationService->listPublicGisLayers();
        $found = null;
        foreach ($layers as $item) {
            if (($item['id'] ?? null) === $layer || ($item['target'] ?? null) === $layer) {
                $found = $item;
                break;
            }
        }

        if ($found === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'GIS_LAYER_NOT_AVAILABLE',
                'message' => 'Layer WebGIS tidak ditemukan atau belum dipublikasikan.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Metadata layer WebGIS berhasil diambil.',
            'data' => $found,
        ]);
    }

    public function gisLayerGeoJson(string $layer): JsonResponse
    {
        $geo = $this->publicationService->getPublishedLayerGeoJson($layer);
        if ($geo === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'GIS_LAYER_NOT_AVAILABLE',
                'message' => 'GeoJSON analisis tidak tersedia atau belum memiliki status publikasi PUBLISHED.',
                'data' => null,
            ], 404);
        }

        return response()->json($geo);
    }
}
