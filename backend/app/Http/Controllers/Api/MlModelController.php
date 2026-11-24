<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Services\MlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MlModelController extends Controller
{
    public function __construct(
        private readonly MlService $mlService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MlModel::query()->with('versions');
        if (isset($validated['sector'])) {
            $query->where('sector', $validated['sector']);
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
            'data' => $model->load('versions'),
        ]);
    }

    public function versions(MlModel $model): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Versi model berhasil diambil.',
            'data' => $model->versions()->latest()->get(),
        ]);
    }

    public function approvals(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = \App\Models\MlModelApproval::query()
            ->with('modelVersion.model');

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $approvals = $query->latest()->paginate($validated['per_page'] ?? 15);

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

    public function requestActivation(MlModelVersion $version, Request $request): JsonResponse
    {
        if (! in_array($version->status, ['candidate', 'retired'], true)) {
            return response()->json([
                'status' => 'error',
                'code' => 'MODEL_NOT_CANDIDATE',
                'message' => 'Hanya model candidate yang dapat diminta aktivasi.',
                'data' => null,
            ], 422);
        }

        $approval = MlModelApproval::query()->create([
            'model_version_id' => $version->id,
            'requested_by' => $request->user()?->id,
            'action' => 'activate',
            'status' => 'pending',
            'snapshot' => [
                'metrics' => $version->metrics,
                'parameters' => $version->parameters,
                'checksum' => $version->checksum,
                'artifact_path' => $version->artifact_path,
            ],
        ]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'model.activation_request',
            'auditable_type' => MlModelApproval::class,
            'auditable_id' => $approval->id,
            'changes' => [
                'status' => 'pending',
                'model_version_id' => $version->id,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan aktivasi model menunggu persetujuan.',
            'data' => $approval,
        ], 202);
    }

    public function approveActivation(MlModelApproval $approval, Request $request): JsonResponse
    {
        if ($approval->action !== 'activate'
            || $approval->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'code' => 'APPROVAL_NOT_PENDING',
                'message' => 'Approval aktivasi tidak dalam status pending.',
                'data' => null,
            ], 422);
        }

        $version = $approval->modelVersion()->firstOrFail();

        $model = $version->model()->firstOrFail();
        $sectorSlug = $model->sector
            ?? \App\Models\MlSector::query()->whereKey($model->sector_id)->value('slug');

        try {
            if ($sectorSlug === 'pendidikan') {
                $this->mlService->activateEducationModel($version->version);
            } else {
                $this->mlService->activatePopulationModel($version->version);
            }
        } catch (\RuntimeException $exception) {
            $status = in_array($exception->getCode(), [404, 502], true)
                ? $exception->getCode()
                : 502;

            return response()->json([
                'status' => 'error',
                'code' => 'ML_ACTIVATION_FAILED',
                'message' => $exception->getMessage(),
                'data' => null,
            ], $status);
        }

        DB::transaction(function () use ($approval, $request): void {
            $version = $approval->modelVersion()->firstOrFail();
            $modelId = $version->ml_model_id;

            MlModelVersion::query()
                ->where('ml_model_id', $modelId)
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                    'status' => 'retired',
                    'retired_at' => now(),
                ]);

            $version->update([
                'is_active' => true,
                'status' => 'active',
                'activated_by' => $request->user()?->id,
                'activated_at' => now(),
            ]);

            $approval->update([
                'status' => 'approved',
                'decided_by' => $request->user()?->id,
                'decided_at' => now(),
            ]);

            MlModel::query()->whereKey($modelId)->update([
                'status' => 'active',
            ]);

            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => 'model.activate',
                'auditable_type' => MlModelVersion::class,
                'auditable_id' => $version->id,
                'changes' => [
                    'status' => 'active',
                    'approval_id' => $approval->id,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Model candidate telah diaktifkan.',
            'data' => $approval->refresh()->load('modelVersion'),
        ]);
    }

    public function rejectActivation(MlModelApproval $approval, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        if ($approval->action !== 'activate'
            || $approval->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'code' => 'APPROVAL_NOT_PENDING',
                'message' => 'Approval aktivasi tidak dalam status pending.',
                'data' => null,
            ], 422);
        }

        DB::transaction(function () use ($approval, $validated, $request): void {
            $approval->update([
                'status' => 'rejected',
                'reason' => $validated['reason'],
                'decided_by' => $request->user()?->id,
                'decided_at' => now(),
            ]);

            $approval->modelVersion()->update([
                'status' => 'rejected',
            ]);

            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => 'model.activation_reject',
                'auditable_type' => MlModelApproval::class,
                'auditable_id' => $approval->id,
                'changes' => [
                    'status' => 'rejected',
                    'reason' => $validated['reason'],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan aktivasi model ditolak.',
            'data' => $approval->refresh(),
        ]);
    }

    public function rollback(MlModel $model, Request $request): JsonResponse
    {
        $sectorSlug = $model->sector
            ?? \App\Models\MlSector::query()->whereKey($model->sector_id)->value('slug');

        $current = $model->versions()->where('is_active', true)->latest('id')->first();
        $previous = $current
            ? $model->versions()
                ->whereKeyNot($current->id)
                ->whereIn('status', ['active', 'retired'])
                ->latest('id')
                ->first()
            : null;

        if (! $current || ! $previous) {
            return response()->json([
                'status' => 'error',
                'code' => 'ROLLBACK_NOT_AVAILABLE',
                'message' => 'Tidak ada versi model sebelumnya untuk rollback.',
                'data' => null,
            ], 422);
        }

        try {
            if ($sectorSlug === 'pendidikan') {
                $this->mlService->rollbackEducationModel();
            } else {
                $this->mlService->rollbackPopulationModel();
            }
        } catch (\RuntimeException $exception) {
            $status = in_array($exception->getCode(), [404, 502], true)
                ? $exception->getCode()
                : 502;

            return response()->json([
                'status' => 'error',
                'code' => 'ML_ROLLBACK_FAILED',
                'message' => $exception->getMessage(),
                'data' => null,
            ], $status);
        }

        $rolledBack = DB::transaction(function () use ($model, $request): ?MlModelVersion {
            $current = $model->versions()->where('is_active', true)->latest('id')->first();
            if (! $current) {
                return null;
            }

            $previous = $model->versions()
                ->whereKeyNot($current->id)
                ->whereIn('status', ['active', 'retired', 'candidate'])
                ->latest('id')
                ->first();

            if (! $previous) {
                return null;
            }

            $current->update([
                'is_active' => false,
                'status' => 'retired',
                'retired_at' => now(),
            ]);

            $previous->update([
                'is_active' => true,
                'status' => 'active',
                'activated_by' => $request->user()?->id,
                'activated_at' => now(),
            ]);

            $approval = MlModelApproval::query()->create([
                'model_version_id' => $previous->id,
                'requested_by' => $request->user()?->id,
                'decided_by' => $request->user()?->id,
                'action' => 'rollback',
                'status' => 'approved',
                'snapshot' => [
                    'from_version_id' => $current->id,
                    'to_version_id' => $previous->id,
                ],
                'requested_at' => now(),
                'decided_at' => now(),
            ]);

            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => 'model.rollback',
                'auditable_type' => MlModel::class,
                'auditable_id' => $model->id,
                'changes' => [
                    'approval_id' => $approval->id,
                    'from_version_id' => $current->id,
                    'to_version_id' => $previous->id,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $previous;
        });

        if (! $rolledBack) {
            return response()->json([
                'status' => 'error',
                'code' => 'ROLLBACK_NOT_AVAILABLE',
                'message' => 'Tidak ada versi model sebelumnya untuk rollback.',
                'data' => null,
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Rollback model berhasil.',
            'data' => $rolledBack,
        ]);
    }
}
