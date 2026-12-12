<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PublicHomeSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicHomeSummaryController extends Controller
{
    public function __invoke(Request $request, PublicHomeSummaryService $service): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['sometimes', 'integer', 'min:1900', 'max:2100'],
            'wilayah' => ['sometimes', 'string', 'max:100'],
            'sektor' => ['sometimes', 'string', 'in:kependudukan,kesehatan,pendidikan,pertanian,kebencanaan'],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'district_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'village_code' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Ringkasan publik Geoportal Aceh berhasil diambil.',
            'data' => $service->getSummary($validated),
        ]);
    }
}
