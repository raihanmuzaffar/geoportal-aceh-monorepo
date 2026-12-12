<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MlServiceException;
use App\Http\Controllers\Controller;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\User;
use App\Services\GovernanceException;
use App\Services\MlModelGovernanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MlModelController extends Controller
{
    public function __construct(
        private readonly MlModelGovernanceService $governance,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'string'],
            'target' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MlModel::query()->with([
            'sectorRef:id,slug,name',
            'targetRef:id,slug,name,task_type,algorithms,status',
            'versions' => fn ($q) => $q->with([
                'datasetVersion.dataset',
                'trainingJob',
                'supersededByVersion:id,version,status',
                'approvals.requester:id,name,role',
                'approvals.decider:id,name,role',
                'evaluatedByUser:id,name,role',
                'approvedByUser:id,name,role',
                'rejectedByUser:id,name,role',
                'activatedByUser:id,name,role',
                'deactivatedByUser:id,name,role',
                'createdByUser:id,name,role',
            ])->latest('id'),
        ]);
        if (isset($validated['sector'])) {
            $query->where('sector', $validated['sector']);
        }
        if (isset($validated['target'])) {
            $query->where('target', $validated['target']);
        }
        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $models = $query->latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Registry model berhasil diambil.',
            'data' => $models->items(),
            'meta' => [
                'current_page' => $models->currentPage(),
                'per_page' => $models->perPage(),
                'total' => $models->total(),
                'last_page' => $models->lastPage(),
            ],
        ]);
    }

    public function show(MlModel $model): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Detail model berhasil diambil.',
            'data' => $model->load([
                'sectorRef:id,slug,name',
                'targetRef:id,slug,name,task_type,algorithms,status',
                'versions' => fn ($q) => $q->with([
                    'datasetVersion.dataset',
                    'trainingJob',
                    'trainingJobs',
                    'supersededByVersion:id,version,status',
                    'approvals.requester:id,name,role',
                    'approvals.decider:id,name,role',
                    'evaluatedByUser:id,name,role',
                    'approvedByUser:id,name,role',
                    'rejectedByUser:id,name,role',
                    'activatedByUser:id,name,role',
                    'deactivatedByUser:id,name,role',
                    'createdByUser:id,name,role',
                ])->latest('id'),
            ]),
        ]);
    }

    public function versions(MlModel $model): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Versi model berhasil diambil.',
            'data' => $model->versions()
                ->with([
                    'datasetVersion.dataset',
                    'trainingJob',
                    'supersededByVersion:id,version,status',
                    'approvals.requester:id,name,role',
                    'approvals.decider:id,name,role',
                    'evaluatedByUser:id,name,role',
                    'approvedByUser:id,name,role',
                    'rejectedByUser:id,name,role',
                    'activatedByUser:id,name,role',
                    'deactivatedByUser:id,name,role',
                    'createdByUser:id,name,role',
                ])
                ->latest('id')
                ->get(),
        ]);
    }

    public function approvals(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string'],
            'action' => ['sometimes', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MlModelApproval::query()
            ->with([
                'modelVersion.model',
                'requester:id,name,role',
                'decider:id,name,role',
            ]);

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (isset($validated['action'])) {
            $query->where('action', $validated['action']);
        }

        $approvals = $query->latest('id')->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Approval model berhasil diambil.',
            'data' => $approvals->items(),
            'meta' => [
                'current_page' => $approvals->currentPage(),
                'per_page' => $approvals->perPage(),
                'total' => $approvals->total(),
                'last_page' => $approvals->lastPage(),
            ],
        ]);
    }

    public function evaluateVersion(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'verify_artifact_live' => ['sometimes', 'boolean'],
        ]);

        try {
            $actor = $this->requireActor($request);
            $result = $this->governance->evaluateCandidate(
                $version,
                $actor,
                $request,
                (bool) ($validated['verify_artifact_live'] ?? false),
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        if (! $result['passed']) {
            return response()->json([
                'status' => 'error',
                'code' => (string) ($result['report']['primary_error_code'] ?? 'EVALUATION_GATE_FAILED'),
                'message' => $result['report']['blocking_reasons'][0]['message'] ?? 'Evaluation gate belum terpenuhi.',
                'data' => [
                    'version' => $result['version'],
                    'evaluation_report' => $result['report'],
                ],
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Evaluation gate 14 poin lolos dan versi model berstatus evaluated.',
            'data' => [
                'version' => $result['version'],
                'evaluation_report' => $result['report'],
            ],
        ]);
    }

    public function approveCandidate(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $approved = $this->governance->approveCandidate(
                $version,
                $this->requireActor($request),
                $validated['reason'] ?? null,
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Kandidat model telah disetujui dan siap untuk aktivasi eksplisit.',
            'data' => $approved,
        ]);
    }

    public function rejectCandidate(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $rejected = $this->governance->rejectCandidate(
                $version,
                $this->requireActor($request),
                $validated['reason'],
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Kandidat model telah ditolak.',
            'data' => $rejected,
        ]);
    }

    public function requestActivation(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $approval = $this->governance->requestActivation(
                $version,
                $this->requireActor($request),
                $validated['reason'] ?? null,
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan aktivasi model menunggu persetujuan.',
            'data' => $approval,
        ], 202);
    }

    public function executeActivation(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $activated = $this->governance->executeApprovedActivation(
                $version,
                $this->requireActor($request),
                $validated['reason'] ?? null,
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Versi model approved telah diaktifkan secara eksplisit.',
            'data' => $activated,
        ]);
    }

    public function approveActivation(MlModelApproval $approval, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $resolved = $this->governance->approveApproval(
                $approval,
                $this->requireActor($request),
                $validated['reason'] ?? null,
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        $msg = $resolved->action === MlModelApproval::ACTION_ROLLBACK
            ? 'Rollback model telah disetujui dan dijalankan secara atomik.'
            : 'Model candidate telah diaktifkan.';

        return response()->json([
            'status' => 'success',
            'message' => $msg,
            'data' => $resolved,
        ]);
    }

    public function rejectActivation(MlModelApproval $approval, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $rejected = $this->governance->rejectApproval(
                $approval,
                $this->requireActor($request),
                $validated['reason'],
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => $rejected->action === MlModelApproval::ACTION_ROLLBACK
                ? 'Permintaan rollback model ditolak.'
                : 'Permintaan aktivasi model ditolak.',
            'data' => $rejected,
        ]);
    }

    public function deactivateVersion(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $deactivated = $this->governance->deactivateVersion(
                $version,
                $this->requireActor($request),
                $validated['reason'],
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Model aktif telah dinonaktifkan.',
            'data' => $deactivated,
        ]);
    }

    public function retireVersion(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $retired = $this->governance->retireVersion(
                $version,
                $this->requireActor($request),
                $validated['reason'],
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Versi model telah dipensiunkan (retired).',
            'data' => $retired,
        ]);
    }

    public function verifyVersionArtifact(MlModelVersion $version, Request $request): JsonResponse
    {
        try {
            $verification = $this->governance->verifyArtifact(
                $version,
                $this->requireActor($request),
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        } catch (\RuntimeException $exception) {
            $status = in_array($exception->getCode(), [404, 422, 501, 502, 503], true)
                ? (int) $exception->getCode()
                : 502;

            return response()->json([
                'status' => 'error',
                'code' => $exception instanceof MlServiceException
                    ? $exception->apiCode()
                    : 'ARTIFACT_INVALID',
                'message' => $exception instanceof MlServiceException
                    ? $exception->getMessage()
                    : 'Artifact verification failed.',
                'data' => null,
            ], $status);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Integritas artefak model terverifikasi.',
            'data' => $verification,
        ]);
    }

    public function rollback(MlModel $model, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'model_version_id' => ['sometimes', 'nullable', 'integer'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $approval = $this->governance->requestRollback(
                $model,
                $this->requireActor($request),
                $validated['reason'],
                isset($validated['model_version_id']) ? (int) $validated['model_version_id'] : null,
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan rollback model diajukan dan menunggu persetujuan governance.',
            'data' => $approval,
        ], 202);
    }

    public function requestVersionRollback(MlModelVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $approval = $this->governance->requestRollback(
                $version->model()->firstOrFail(),
                $this->requireActor($request),
                $validated['reason'],
                $version->id,
                $request,
            );
        } catch (GovernanceException|\DomainException $exception) {
            return $this->governanceErrorResponse($exception);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan rollback ke versi historis menunggu persetujuan governance.',
            'data' => $approval,
        ], 202);
    }

    private function requireActor(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new GovernanceException('UNAUTHENTICATED', 'Pengguna terautentikasi wajib tersedia.', 401);
        }

        return $user;
    }

    private function governanceErrorResponse(GovernanceException|\DomainException $exception): JsonResponse
    {
        $status = in_array($exception->getCode(), [401, 403, 404, 422, 501, 502, 503], true)
            ? (int) $exception->getCode()
            : 422;

        if ($exception instanceof GovernanceException) {
            return response()->json([
                'status' => 'error',
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'data' => $exception->extra !== [] ? $exception->extra : null,
            ], $status);
        }

        return response()->json([
            'status' => 'error',
            'code' => 'GOVERNANCE_RULE_VIOLATION',
            'message' => $exception->getMessage(),
            'data' => null,
        ], $status);
    }
}
