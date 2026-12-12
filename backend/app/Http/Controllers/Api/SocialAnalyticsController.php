<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Controller;
use App\Services\SocialAggregationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Provides privacy-preserved demographic, housing, asset, and social assistance aggregations
 * with K = 5 small-cell suppression and zero-PII ML readiness reporting.
 */
class SocialAnalyticsController extends Controller
{
    use IntegratesMasterRegion;

    public function __construct(
        private readonly SocialAggregationService $aggregationService,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate($this->regionFilterRules());

        if (! $this->aggregationService->isSocialSchemaReady()) {
            $missing = $this->aggregationService->missingSocialProtectionTables();

            return response()->json([
                'status' => 'MIGRATION_REQUIRED',
                'code' => 'SCHEMA_NOT_READY',
                'message' => 'Tabel proteksi sosial belum tersedia. Beberapa fitur tidak akan berfungsi hingga migrasi diterapkan.',
                'missing_resources' => $missing,
            ], 503);
        }

        $data = $this->aggregationService->aggregateSummary($request->user(), $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Statistik agregasi sosial dan kependudukan teranonimasi berhasil dihitung.',
            'data' => $data,
        ]);
    }

    public function mlReadiness(Request $request): JsonResponse
    {
        $validated = $request->validate($this->regionFilterRules());

        if (! $this->aggregationService->isSocialSchemaReady()) {
            $missing = $this->aggregationService->missingSocialProtectionTables();

            return response()->json([
                'status' => 'MIGRATION_REQUIRED',
                'code' => 'SCHEMA_NOT_READY',
                'message' => 'Tabel proteksi sosial belum tersedia. Beberapa fitur tidak akan berfungsi hingga migrasi diterapkan.',
                'missing_resources' => $missing,
            ], 503);
        }

        $data = $this->aggregationService->buildAnonymousMlContribution($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Kesiapan kontribusi agregat bebas PII untuk pipeline ML berhasil dievaluasi.',
            'data' => $data,
        ]);
    }
}
