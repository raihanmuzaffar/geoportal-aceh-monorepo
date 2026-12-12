<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminMlMonitoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminMlMonitoringController extends Controller
{
    public function __construct(
        private readonly AdminMlMonitoringService $monitoringService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'target' => ['sometimes', 'nullable', 'string', 'max:80'],
            'status' => ['sometimes', 'nullable', 'string', 'max:50'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        /** @var User $viewer */
        $viewer = $request->user();

        return response()->json([
            'status' => 'success',
            'message' => 'Ringkasan monitoring ML lintas sektor berhasil diambil.',
            'data' => $this->monitoringService->getMonitoringOverview($viewer, $validated),
        ]);
    }

    public function trainingJobs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'target' => ['sometimes', 'nullable', 'string', 'max:80'],
            'status' => ['sometimes', 'nullable', 'string', 'max:50'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        /** @var User $viewer */
        $viewer = $request->user();
        $result = $this->monitoringService->getPaginatedTrainingActivity($viewer, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Riwayat aktivitas training ML berhasil diambil.',
            'data' => $result['items'],
            'meta' => $result['meta'],
        ]);
    }
}
