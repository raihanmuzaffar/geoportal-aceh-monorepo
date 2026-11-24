<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RunPopulationTrainingJob;
use App\Jobs\RunEducationTrainingJob;
use App\Models\MlModel;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\AuditLog;
use App\Models\MlSector;
use App\Models\MlTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MlTrainingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MlTrainingRequest::query()->with([
            'model',
            'datasetVersion',
            'jobs',
        ]);

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $requests = $query->latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Training request berhasil diambil.',
            'data' => $requests->items(),
            'meta' => [
                'current_page' => $requests->currentPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
                'last_page' => $requests->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'dataset_version_id' => ['required', 'integer', 'exists:dataset_versions,id'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'parameters' => ['sometimes', 'nullable', 'array'],
        ]);

        $version = \App\Models\DatasetVersion::query()->findOrFail(
            $validated['dataset_version_id'],
        );

        $category = $version->dataset->category;
        $sector = MlSector::query()->where('slug', $category)->first();
        $target = null;

        if (! $sector || ! in_array($category, ['kependudukan', 'pendidikan'], true)) {
            return response()->json([
                'status' => 'error',
                'code' => 'TRAINING_NOT_SUPPORTED',
                'message' => 'Training sektor ini belum didukung.',
                'data' => null,
            ], 422);
        }

        $targetSlug = $category === 'kependudukan'
            ? 'population_cluster'
            : 'student_distribution_cluster';
        $target = MlTarget::query()
            ->where('sector_id', $sector->id)
            ->where('slug', $targetSlug)
            ->first();

        if (! $target || $target->status !== 'ready') {
            return response()->json([
                'status' => 'error',
                'code' => 'TARGET_NOT_READY',
                'message' => 'Target ML belum siap untuk training.',
                'data' => null,
            ], 422);
        }

        $latestValidation = $version->validations()->latest()->first();
        if (! $latestValidation || $latestValidation->status !== 'passed') {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_NOT_VALIDATED',
                'message' => 'Dataset belum lolos validasi.',
                'data' => null,
            ], 422);
        }

        $modelName = $category === 'kependudukan'
            ? 'KMeans Kependudukan'
            : 'KMeans Distribusi Murid Pendidikan';
        $modelTarget = $target->slug;

        $model = MlModel::query()->firstOrCreate(
            [
                'sector_id' => $sector->id,
                'target_id' => $target->id,
                'task_type' => $target->task_type,
                'name' => $modelName,
            ],
            [
                'sector' => $category,
                'target' => $modelTarget,
                'status' => 'registered',
                'metadata' => [
                    'data_requirements' => $target->data_requirements,
                    'features' => $target->data_requirements,
                ],
            ],
        );

        $trainingRequest = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $version->id,
            'requested_by' => $request->user()?->id,
            'status' => 'pending',
            'reason' => $validated['reason'] ?? null,
            'parameters' => $validated['parameters'] ?? null,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'training.request',
            'auditable_type' => MlTrainingRequest::class,
            'auditable_id' => $trainingRequest->id,
            'changes' => [
                'status' => 'pending',
                'dataset_version_id' => $trainingRequest->dataset_version_id,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Training request dibuat dan menunggu persetujuan.',
            'data' => $trainingRequest,
        ], 202);
    }

    public function approve(MlTrainingRequest $trainingRequest, Request $request): JsonResponse
    {
        if ($trainingRequest->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'code' => 'TRAINING_REQUEST_NOT_PENDING',
                'message' => 'Training request tidak dalam status pending.',
                'data' => null,
            ], 422);
        }

        $trainingRequest->update([
            'status' => 'approved',
            'decided_at' => now(),
            'decided_by' => $request->user()?->id,
        ]);

        $job = MlTrainingJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'training_request_id' => $trainingRequest->id,
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 0,
            'payload' => [
                'dataset_version_id' => $trainingRequest->dataset_version_id,
                'parameters' => $trainingRequest->parameters,
            ],
            'sector_id' => $trainingRequest->sector_id,
            'target_id' => $trainingRequest->target_id,
            'task_type' => $trainingRequest->task_type,
        ]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'training.approve',
            'auditable_type' => MlTrainingRequest::class,
            'auditable_id' => $trainingRequest->id,
            'changes' => [
                'status' => 'approved',
                'training_job_id' => $job->id,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        if ($trainingRequest->sector_id
            && $trainingRequest->sector_id === MlSector::query()->where('slug', 'pendidikan')->value('id')) {
            RunEducationTrainingJob::dispatch($job->id)->onQueue('training');
        } else {
            RunPopulationTrainingJob::dispatch($job->id)->onQueue('training');
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Training request disetujui dan job telah dibuat.',
            'data' => $trainingRequest->load('jobs'),
        ]);
    }

    public function reject(MlTrainingRequest $trainingRequest, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        if ($trainingRequest->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'code' => 'TRAINING_REQUEST_NOT_PENDING',
                'message' => 'Training request tidak dalam status pending.',
                'data' => null,
            ], 422);
        }

        $trainingRequest->update([
            'status' => 'rejected',
            'reason' => $validated['reason'],
            'decided_at' => now(),
            'decided_by' => $request->user()?->id,
        ]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'training.reject',
            'auditable_type' => MlTrainingRequest::class,
            'auditable_id' => $trainingRequest->id,
            'changes' => [
                'status' => 'rejected',
                'reason' => $validated['reason'],
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Training request ditolak.',
            'data' => $trainingRequest,
        ]);
    }

    public function job(MlTrainingJob $job): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Status training job berhasil diambil.',
            'data' => $job->load('trainingRequest', 'candidateModelVersion'),
        ]);
    }
}
