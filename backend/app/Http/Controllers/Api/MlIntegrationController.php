<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class MlIntegrationController extends Controller
{
    public function __construct(
        private readonly MlService $mlService
    ) {}

    private function mlBaseUrl(): string
    {
        return rtrim((string) config('services.ml_service.url', env('ML_SERVICE_URL', 'http://ml-service:8001')), '/');
    }

    public function bmkgForecast(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'adm4' => ['sometimes', 'string', 'max:20'],
        ]);

        $adm4 = $validated['adm4'] ?? '11.71.01.2001';

        try {
            $response = Http::timeout(10)->get($this->mlBaseUrl() . '/api/ml/kebencanaan/bmkg/prakiraan-cuaca', [
                'adm4' => $adm4,
            ]);

            if ($response->failed()) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'BMKG_FORECAST_ERROR',
                    'message' => $response->json('detail') ?? 'Gagal mengambil prakiraan cuaca BMKG.',
                    'data' => null,
                ], $response->status() >= 400 ? $response->status() : 502);
            }

            return response()->json($response->json());
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'ML_SERVICE_UNREACHABLE',
                'message' => 'Layanan cuaca BMKG tidak dapat dijangkau: ' . $e->getMessage(),
                'data' => null,
            ], 502);
        }
    }

    public function bmkgEarlyWarning(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lang' => ['sometimes', Rule::in(['id', 'en'])],
            'wilayah' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        try {
            $response = Http::timeout(10)->get($this->mlBaseUrl() . '/api/ml/kebencanaan/bmkg/peringatan-dini', [
                'lang' => $validated['lang'] ?? 'id',
                'wilayah' => $validated['wilayah'] ?? 'Aceh',
            ]);

            if ($response->failed()) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'BMKG_NOWCAST_ERROR',
                    'message' => $response->json('detail') ?? 'Gagal mengambil peringatan dini cuaca BMKG.',
                    'data' => null,
                ], $response->status() >= 400 ? $response->status() : 502);
            }

            return response()->json($response->json());
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'ML_SERVICE_UNREACHABLE',
                'message' => 'Layanan peringatan dini BMKG tidak dapat dijangkau: ' . $e->getMessage(),
                'data' => null,
            ], 502);
        }
    }

    public function bmkgCapDetail(Request $request, string $capCode): JsonResponse
    {
        $validated = $request->validate([
            'lang' => ['sometimes', Rule::in(['id', 'en'])],
        ]);

        try {
            $response = Http::timeout(10)->get($this->mlBaseUrl() . '/api/ml/kebencanaan/bmkg/peringatan-dini/' . urlencode($capCode), [
                'lang' => $validated['lang'] ?? 'id',
            ]);

            if ($response->failed()) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'BMKG_CAP_ERROR',
                    'message' => $response->json('detail') ?? 'Detail peringatan dini CAP BMKG tidak ditemukan.',
                    'data' => null,
                ], $response->status() >= 400 ? $response->status() : 502);
            }

            return response()->json($response->json());
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'ML_SERVICE_UNREACHABLE',
                'message' => 'Layanan CAP BMKG tidak dapat dijangkau: ' . $e->getMessage(),
                'data' => null,
            ], 502);
        }
    }

    public function predictDisaster(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'disaster_type' => [
                'required',
                'string',
                Rule::in(['Banjir', 'Gempa', 'Longsor']),
            ],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'adm4_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'rainfall_mm' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'elevation_m' => ['sometimes', 'nullable', 'numeric'],
            'slope_deg' => ['sometimes', 'nullable', 'numeric', 'between:0,90'],
            'features' => ['sometimes', 'nullable', 'array'],
        ]);

        try {
            $prediction = $this->mlService->predictDisaster($validated);

            return response()->json([
                'status' => 'success',
                'message' => 'Disaster assessment request processed.',
                'data' => $prediction['data'],
            ]);
        } catch (RuntimeException $e) {
            $statusCode = in_array($e->getCode(), [501, 502], true)
                ? $e->getCode()
                : 502;

            return response()->json([
                'status' => 'error',
                'code' => $statusCode === 501
                    ? 'MODEL_NOT_AVAILABLE'
                    : 'ML_SERVICE_ERROR',
                'message' => $e->getMessage(),
                'data' => null,
            ], $statusCode);
        }
    }
}