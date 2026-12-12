<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MlPublication;
use App\Models\User;
use App\Services\GovernanceException;
use App\Services\MlPublicationGovernanceService;
use App\Services\PublicPublicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PublicationGovernanceController extends Controller
{
    public function __construct(
        private readonly MlPublicationGovernanceService $governanceService,
        private readonly PublicPublicationService $publicService,
    ) {}

    /**
     * Internal read-only/governance monitoring listing across publication statuses (`INTERNAL_ONLY`, `SUPPRESSED`, etc.).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'in:kependudukan,pendidikan,pertanian,kesehatan,kebencanaan'],
            'target' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', 'in:APPROVED_PENDING_PUBLICATION,PUBLISHED,INTERNAL_ONLY,SUPPRESSED,NOT_PUBLISHABLE'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        /** @var User $viewer */
        $viewer = $request->user();
        $perPage = (int) ($validated['per_page'] ?? 15);
        if (! Schema::hasTable('ml_publications')) {
            return response()->json([
                'status' => 'success',
                'message' => 'Daftar tata kelola publikasi ML berhasil diambil.',
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'last_page' => 1,
                ],
            ]);
        }

        $isPrivileged = in_array($viewer->role, ['admin', 'admin_ml'], true);

        $query = MlPublication::query()
            ->with([
                'target:id,slug,name,task_type',
                'modelVersion:id,version,status,is_active',
                'creator:id,role',
                'submitter:id,role',
                'approver:id,role',
                'publisher:id,role',
            ])
            ->when(! $isPrivileged, static function ($q): void {
                // Operator & analis may only see monitoring statuses without suppressed/rejected diagnostics
                $q->whereIn('publication_status', [MlPublication::STATUS_PUBLISHED, MlPublication::STATUS_INTERNAL_ONLY]);
            })
            ->when(! empty($validated['sector']), fn ($q) => $q->where('sector_slug', $validated['sector']))
            ->when(! empty($validated['target']), fn ($q) => $q->where('target_slug', $validated['target']))
            ->when(! empty($validated['status']), fn ($q) => $q->where('publication_status', $validated['status']))
            ->latest('id');

        $paginator = $query->paginate($perPage);
        $items = collect($paginator->items())
            ->map(fn (MlPublication $pub): array => $this->publicService->toInternalDto($pub, $viewer, includeEligibilityAndApprovals: false))
            ->values()
            ->all();

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar tata kelola publikasi ML berhasil diambil.',
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, MlPublication $publication): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $isPrivileged = in_array($viewer->role, ['admin', 'admin_ml'], true);

        if (! $isPrivileged && ! in_array($publication->publication_status, [
            MlPublication::STATUS_PUBLISHED,
            MlPublication::STATUS_INTERNAL_ONLY,
        ], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Publikasi internal pada status ini hanya dapat diakses oleh pengelola berwenang.',
                'data' => null,
            ], 403);
        }

        $publication->load([
            'target:id,slug,name,task_type',
            'modelVersion:id,version,status,is_active',
            'creator:id,role',
            'submitter:id,role',
            'approver:id,role',
            'publisher:id,role',
            'approvals.requester:id,role',
            'approvals.decider:id,role',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Detail tata kelola publikasi ML berhasil diambil.',
            'data' => $this->publicService->toInternalDto($publication, $viewer, includeEligibilityAndApprovals: $isPrivileged),
        ]);
    }

    public function eligibility(MlPublication $publication): JsonResponse
    {
        $result = $this->governanceService->previewEligibility($publication);

        return response()->json([
            'status' => 'success',
            'message' => $result['passed']
                ? 'Publikasi memenuhi seluruh syarat Publication Eligibility Gate.'
                : 'Publikasi belum memenuhi seluruh syarat Publication Eligibility Gate.',
            'data' => [
                'publication_id' => $result['publication']->id,
                'publication_status' => $result['publication']->publication_status,
                'passed' => $result['passed'],
                'report' => $result['report'],
            ],
        ]);
    }

    public function evaluateEligibility(Request $request, MlPublication $publication): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $result = $this->governanceService->evaluateEligibility($publication, $actor, $request);

        return response()->json([
            'status' => 'success',
            'message' => $result['passed']
                ? 'Publikasi memenuhi seluruh syarat Publication Eligibility Gate dan status telah diperbarui.'
                : 'Publikasi belum memenuhi seluruh syarat Publication Eligibility Gate; status telah diperbarui.',
            'data' => [
                'publication_id' => $result['publication']->id,
                'publication_status' => $result['publication']->publication_status,
                'passed' => $result['passed'],
                'report' => $result['report'],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'model_version_id' => ['required', 'integer', 'exists:ml_model_versions,id'],
            'dataset_version_id' => ['sometimes', 'nullable', 'integer', 'exists:dataset_versions,id'],
            'training_job_id' => ['sometimes', 'nullable', 'integer', 'exists:ml_training_jobs,id'],
            'prediction_job_id' => ['sometimes', 'nullable', 'integer', 'exists:ml_prediction_jobs,id'],
            'sector_slug' => ['sometimes', 'nullable', 'string', 'max:50'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'publication_scope' => ['sometimes', 'string', 'in:public_all,home_only,analytics_only,webgis_only,internal_only'],
            'title' => ['required', 'string', 'max:255'],
            'summary' => ['required', 'string', 'max:5000'],
            'data_period' => ['required', 'string', 'max:60'],
            'data_source' => ['required', 'string', 'max:255'],
            'algorithm' => ['sometimes', 'nullable', 'string', 'max:80'],
            'pipeline_version' => ['sometimes', 'nullable', 'string', 'max:30'],
            'methodology' => ['required', 'string', 'max:8000'],
            'limitations' => ['required', 'string', 'max:5000'],
            'spatial_coverage' => ['sometimes', 'nullable', 'string', 'max:150'],
            'has_geojson' => ['sometimes', 'boolean'],
            'geojson' => ['sometimes', 'nullable', 'array'],
            'evaluation_summary' => ['sometimes', 'nullable', 'array'],
            'public_payload' => ['sometimes', 'nullable', 'array'],
            'analyzed_at' => ['sometimes', 'nullable', 'date'],
            'allow_not_publishable_draft' => ['sometimes', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $publication = $this->governanceService->createPublication($actor, $validated, $request);

            return response()->json([
                'status' => 'success',
                'message' => 'Kandidat publikasi berhasil dicatat dalam status internal governance (belum dirilis ke publik).',
                'data' => $this->publicService->toInternalDto($publication, $actor, includeEligibilityAndApprovals: true),
            ], 201);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        }
    }

    public function submit(Request $request, MlPublication $publication): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $approval = $this->governanceService->submitForPublication(
                $publication,
                $actor,
                $validated['reason'] ?? null,
                $request,
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Pengajuan persetujuan publikasi tercatat dan menunggu reviewer terpisah.',
                'data' => [
                    'approval_id' => $approval->id,
                    'status' => $approval->status,
                    'publication_status' => $approval->publication->publication_status,
                ],
            ], 202);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        }
    }

    public function approve(Request $request, MlPublication $publication): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->governanceService->approvePublication(
                $publication,
                $actor,
                $validated['reason'] ?? null,
                $request,
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Publikasi disetujui secara internal (APPROVED_PENDING_PUBLICATION) dan siap diterbitkan eksplisit.',
                'data' => $this->publicService->toInternalDto($updated, $actor, includeEligibilityAndApprovals: true),
            ]);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        }
    }

    public function publish(Request $request, MlPublication $publication): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'scope' => ['sometimes', 'nullable', 'string', 'in:public_all,home_only,analytics_only,webgis_only'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->governanceService->publishPublication(
                $publication,
                $actor,
                $validated['reason'] ?? null,
                $validated['scope'] ?? null,
                $request,
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Publikasi berhasil dirilis secara resmi dengan status PUBLISHED.',
                'data' => $this->publicService->toInternalDto($updated, $actor, includeEligibilityAndApprovals: true),
            ]);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        }
    }

    public function markInternalOnly(Request $request, MlPublication $publication): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->governanceService->markInternalOnly(
            $publication,
            $actor,
            $validated['reason'],
            $request,
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Publikasi ditetapkan sebagai INTERNAL_ONLY dan disembunyikan dari publik.',
            'data' => $this->publicService->toInternalDto($updated, $actor, includeEligibilityAndApprovals: true),
        ]);
    }

    public function suppress(Request $request, MlPublication $publication): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->governanceService->suppressPublication(
            $publication,
            $actor,
            $validated['reason'],
            $request,
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Publikasi dinonaktifkan sementara/permanen (SUPPRESSED).',
            'data' => $this->publicService->toInternalDto($updated, $actor, includeEligibilityAndApprovals: true),
        ]);
    }

    public function reject(Request $request, MlPublication $publication): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->governanceService->rejectPublication(
                $publication,
                $actor,
                $validated['reason'],
                $request,
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Pengajuan publikasi ditolak dengan alasan tercatat dalam audit log.',
                'data' => $this->publicService->toInternalDto($updated, $actor, includeEligibilityAndApprovals: true),
            ]);
        } catch (GovernanceException $exception) {
            return $this->governanceErrorResponse($exception);
        }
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
