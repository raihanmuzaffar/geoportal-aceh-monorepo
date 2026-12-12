<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DatasetAcquisition;
use App\Models\User;
use App\Services\GovernanceException;
use App\Services\OfficialDataSourceCatalogService;
use App\Services\OfficialDatasetAcquisitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class OfficialDataSourceController extends Controller
{
    public function __construct(
        private readonly OfficialDataSourceCatalogService $catalogService,
        private readonly OfficialDatasetAcquisitionService $acquisitionService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'verification_status' => ['sometimes', 'nullable', 'string', Rule::in(OfficialDataSourceCatalogService::VERIFICATION_STATUSES)],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Katalog sumber data resmi berhasil diambil.',
            'data' => [
                'sources' => $this->catalogService->list($validated),
                'summary' => $this->catalogService->summary(),
                'verification_statuses' => OfficialDataSourceCatalogService::VERIFICATION_STATUSES,
                'dataset_classifications' => config('official_data_sources.dataset_classifications', []),
            ],
        ]);
    }

    public function show(string $sourceKey): JsonResponse
    {
        $source = $this->catalogService->find($sourceKey);
        if (! $source) {
            return response()->json([
                'status' => 'error',
                'code' => 'OFFICIAL_SOURCE_NOT_FOUND',
                'message' => 'Sumber data resmi tidak ditemukan dalam katalog.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Detail sumber data resmi berhasil diambil.',
            'data' => $source,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateCatalogInput($request, isCreate: true);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $saved = $this->catalogService->createOrUpdate($validated, $actor, $request);

            return response()->json([
                'status' => 'success',
                'message' => 'Sumber data resmi berhasil didaftarkan/diperbarui pada katalog.',
                'data' => $saved,
            ], 201);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        }
    }

    public function update(Request $request, string $sourceKey): JsonResponse
    {
        $validated = $this->validateCatalogInput($request, isCreate: false);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $saved = $this->catalogService->createOrUpdate($validated, $actor, $request, explicitKey: $sourceKey);

            return response()->json([
                'status' => 'success',
                'message' => 'Metadata dan status verifikasi sumber resmi berhasil diperbarui.',
                'data' => $saved,
            ]);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        }
    }

    public function acquire(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_key' => ['required', 'string', 'max:120'],
            'download_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'period_year' => ['sometimes', 'nullable', 'integer', 'min:1990', 'max:2100'],
            'dataset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->acquisitionService->acquireFromAllowlistedUrl($validated, $actor, $request);

            return response()->json([
                'status' => 'success',
                'message' => 'Dataset resmi berhasil diakuisisi dengan checksum SHA-256 dan provenance terikat.',
                'data' => $result,
            ], 201);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        } catch (\RuntimeException $exception) {
            $code = (int) $exception->getCode();
            $status = ($code >= 400 && $code < 600) ? $code : 422;

            return response()->json([
                'status' => 'error',
                'code' => 'ACQUISITION_FAILED',
                'message' => $exception->getMessage(),
                'data' => null,
            ], $status);
        }
    }

    public function acquisitions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'status' => ['sometimes', 'nullable', 'string', 'in:acquired,failed'],
        ]);

        if (! Schema::hasTable('dataset_acquisitions')) {
            return response()->json([
                'status' => 'success',
                'message' => 'Riwayat akuisisi dataset resmi berhasil diambil.',
                'data' => [],
            ]);
        }

        $query = DatasetAcquisition::query()
            ->with(['dataset:id,title,category,status', 'datasetVersion:id,dataset_id,version_number,status,checksum'])
            ->latest('id');

        if (! empty($validated['sector'])) {
            $query->where('sector', $validated['sector']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Riwayat akuisisi dataset resmi berhasil diambil.',
            'data' => $query->limit(50)->get(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCatalogInput(Request $request, bool $isCreate): array
    {
        $req = $isCreate ? 'required' : 'sometimes';

        return $request->validate([
            'source_key' => [$isCreate ? 'required' : 'sometimes', 'string', 'regex:/^[a-z0-9_.-]+$/', 'max:120'],
            'sector' => [$req, 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'target_slugs' => ['sometimes', 'array'],
            'target_slugs.*' => ['string', 'max:100'],
            'agency_name' => [$req, 'string', 'max:255'],
            'dataset_name' => [$req, 'string', 'max:255'],
            'official_url' => [$req, 'url', 'max:1000'],
            'download_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'api_metadata_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'source_type' => ['sometimes', 'string', 'max:60'],
            'available_indicators' => ['sometimes', 'array'],
            'administrative_level' => ['sometimes', 'string', 'max:80'],
            'geographic_coverage' => ['sometimes', 'nullable', 'string', 'max:255'],
            'data_period' => ['sometimes', 'nullable', 'string', 'max:120'],
            'available_formats' => ['sometimes', 'array'],
            'available_formats.*' => ['string', 'max:40'],
            'publication_date' => ['sometimes', 'nullable', 'string', 'max:60'],
            'license_info' => ['sometimes', 'nullable', 'string', 'max:255'],
            'acquisition_method' => ['sometimes', 'string', 'max:80'],
            'verification_status' => [$req, 'string', Rule::in(OfficialDataSourceCatalogService::VERIFICATION_STATUSES)],
            'access_limitations' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'provenance_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ]);
    }

    private function governanceErrorResponse(GovernanceException $exception): JsonResponse
    {
        $code = (int) $exception->getCode();
        $httpStatus = ($code >= 400 && $code < 600) ? $code : 422;

        return response()->json([
            'status' => 'error',
            'code' => $exception->errorCode,
            'message' => $exception->getMessage(),
            'data' => $exception->extra,
        ], $httpStatus);
    }
}
