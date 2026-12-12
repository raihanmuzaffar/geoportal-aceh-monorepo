<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Services\DatasetGovernanceService;
use App\Services\DatasetValidationService;
use App\Services\MlPipelineRegistry;
use App\Services\MlReadinessService;
use App\Services\MlService;
use App\Services\MlTrainingDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MlTrainingController extends Controller
{
    public function __construct(
        private readonly MlPipelineRegistry $registry,
        private readonly ?DatasetGovernanceService $governanceService = null,
        private readonly ?DatasetValidationService $validationService = null,
        private readonly ?MlService $mlService = null,
    ) {}

    private function governance(): DatasetGovernanceService
    {
        return $this->governanceService ?? new DatasetGovernanceService;
    }

    private function validation(): DatasetValidationService
    {
        return $this->validationService ?? app(DatasetValidationService::class);
    }

    private function ml(): MlService
    {
        return $this->mlService ?? app(MlService::class);
    }

    private function lockTrainingAdmission(): void
    {
        MlSector::query()
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    private function activeTrainingJobCount(): int
    {
        return MlTrainingJob::query()
            ->whereIn('status', ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested'])
            ->count();
    }

    public function overview(MlReadinessService $readinessService): JsonResponse
    {
        $readiness = $readinessService->evaluateAllTargets();
        $canonicalSlugs = [
            'population_cluster',
            'population_forecast',
            'education_indicator_rf',
            'agriculture_region_cluster',
            'health_region_cluster',
            'disaster_risk_classification',
        ];
        $canonicalReadiness = array_values(array_filter(
            $readiness,
            static fn (array $item): bool => in_array($item['target'] ?? '', $canonicalSlugs, true),
        ));

        $eligibleCount = count(array_filter(
            $canonicalReadiness,
            static fn (array $item): bool => ($item['eligibility_status'] ?? '') === DatasetGovernanceService::ELIGIBILITY_APPROVED_FOR_TRAINING,
        ));
        $needsReviewCount = count(array_filter(
            $canonicalReadiness,
            static fn (array $item): bool => in_array(
                $item['eligibility_status'] ?? '',
                [
                    DatasetGovernanceService::ELIGIBILITY_NEEDS_REVIEW,
                    DatasetGovernanceService::ELIGIBILITY_READY_FOR_REVIEW,
                ],
                true,
            ),
        ));
        $insufficientOrMissingCount = count(array_filter(
            $canonicalReadiness,
            static fn (array $item): bool => in_array(
                $item['eligibility_status'] ?? '',
                [
                    DatasetGovernanceService::ELIGIBILITY_INSUFFICIENT_DATA,
                    DatasetGovernanceService::ELIGIBILITY_NO_DATA,
                    DatasetGovernanceService::ELIGIBILITY_INVALID,
                    DatasetGovernanceService::ELIGIBILITY_BLOCKED,
                ],
                true,
            ),
        ));

        // Read-only detection of stale jobs without mutating database state on GET
        $staleSeconds = max(60, (int) config('services.ml.training_timeout', 600) + 120);
        $staleJobIds = MlTrainingJob::query()
            ->whereIn('status', ['running', 'validating', 'evaluating', 'retrying'])
            ->where('started_at', '<', now()->subSeconds($staleSeconds))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $activeStatuses = ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested'];

        return response()->json([
            'status' => 'success',
            'message' => 'Ringkasan ML Training Center berhasil diambil.',
            'data' => [
                'targets_total' => count($canonicalReadiness),
                'targets_eligible' => $eligibleCount,
                'targets_needs_review' => $needsReviewCount,
                'targets_insufficient_or_missing' => $insufficientOrMissingCount,
                'jobs_active' => MlTrainingJob::query()->whereIn('status', $activeStatuses)->count(),
                'jobs_completed' => MlTrainingJob::query()->where('status', 'completed')->count(),
                'jobs_failed' => MlTrainingJob::query()->where('status', 'failed')->count(),
                'jobs_cancelled' => MlTrainingJob::query()->where('status', 'cancelled')->count(),
                'stale_jobs_count' => count($staleJobIds),
                'stale_job_ids' => $staleJobIds,
                'models_pending_approval' => MlModelApproval::query()->where('status', 'pending')->count(),
                'models_active' => MlModelVersion::query()->where('is_active', true)->count(),
                'max_concurrent_jobs' => (int) config('services.ml.max_concurrent_training_jobs', 2),
                'max_dataset_bytes' => (int) config('services.ml.max_training_dataset_bytes', 26214400),
                'enforce_maker_checker' => (bool) config('services.ml.enforce_maker_checker', true),
                'catalog' => $canonicalReadiness,
            ],
        ]);
    }

    public function recoverStaleJobs(Request $request): JsonResponse
    {
        $staleSeconds = max(60, (int) config('services.ml.training_timeout', 600) + 120);
        $cutoff = now()->subSeconds($staleSeconds);
        $recoveredJobIds = [];

        DB::transaction(function () use ($cutoff, &$recoveredJobIds): void {
            $staleJobs = MlTrainingJob::query()
                ->whereIn('status', ['running', 'validating', 'evaluating', 'retrying'])
                ->where('started_at', '<', $cutoff)
                ->lockForUpdate()
                ->get();

            foreach ($staleJobs as $staleJob) {
                $payload = is_array($staleJob->payload) ? $staleJob->payload : [];
                $payload['stage'] = MlTrainingJob::STAGE_FAILED;
                $payload['error_code'] = 'WORKER_TIMEOUT_OR_INTERRUPTED';

                $staleJob->update([
                    'status' => 'failed',
                    'payload' => $payload,
                    'error_message' => 'Training job terputus atau melewati batas waktu eksekusi worker.',
                    'completed_at' => now(),
                ]);

                if ($staleJob->trainingRequest && ! in_array($staleJob->trainingRequest->status, ['completed', 'rejected', 'cancelled', 'failed'], true)) {
                    $staleJob->trainingRequest->update([
                        'status' => 'failed',
                        'decided_at' => $staleJob->trainingRequest->decided_at ?? now(),
                    ]);
                }

                $recoveredJobIds[] = (int) $staleJob->id;
            }
        });

        if ($recoveredJobIds !== []) {
            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => 'training.stale_jobs_recovered',
                'auditable_type' => MlTrainingJob::class,
                'auditable_id' => $recoveredJobIds[0],
                'changes' => [
                    'recovered_job_ids' => $recoveredJobIds,
                    'recovered_count' => count($recoveredJobIds),
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => count($recoveredJobIds) > 0
                ? 'Pemulihan training job yang terputus selesai dijalankan.'
                : 'Tidak ada training job terputus yang perlu dipulihkan.',
            'data' => [
                'recovered_count' => count($recoveredJobIds),
                'recovered_job_ids' => $recoveredJobIds,
            ],
        ]);
    }

    public function eligibleDatasets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'max:50'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $governance = $this->governance();
        $sectorFilter = isset($validated['sector']) ? trim((string) $validated['sector']) : null;
        $targetFilter = isset($validated['target_slug']) ? trim((string) $validated['target_slug']) : null;

        $versions = DatasetVersion::query()
            ->with(['dataset', 'validations', 'target'])
            ->whereIn('status', ['approved', 'imported'])
            ->latest('id')
            ->get()
            ->filter(function (DatasetVersion $version) use ($governance, $sectorFilter, $targetFilter): bool {
                if (! $version->dataset) {
                    return false;
                }
                if ($sectorFilter && $version->dataset->category !== $sectorFilter) {
                    return false;
                }
                $resolvedTarget = $version->target?->slug
                    ?? ($version->metadata['target_slug'] ?? $version->dataset->metadata['target_slug'] ?? null)
                    ?? $this->registry->defaultTargetForSector($version->dataset->category);
                if ($targetFilter && $resolvedTarget !== $targetFilter) {
                    return false;
                }

                return $governance->evaluateTrainingEligibility($version)['eligible'];
            })
            ->map(function (DatasetVersion $version): array {
                $latestValidation = $version->validations->sortByDesc('id')->first();
                $contract = is_array($version->metadata['dataset_contract'] ?? null)
                    ? $version->metadata['dataset_contract']
                    : [];

                return [
                    'id' => $version->id,
                    'dataset_id' => $version->dataset_id,
                    'dataset_title' => $version->dataset->title,
                    'sector' => $version->dataset->category,
                    'target_slug' => $version->target?->slug
                        ?? ($version->metadata['target_slug'] ?? $version->dataset->metadata['target_slug'] ?? null),
                    'version_number' => $version->version_number,
                    'checksum' => $version->checksum,
                    'row_count' => $latestValidation?->checked_rows ?? $version->row_count,
                    'size_bytes' => $version->size_bytes,
                    'period_year' => $version->dataset->period_year,
                    'source_organization' => $contract['source_organization'] ?? $version->dataset->source,
                    'source_verified' => (bool) ($contract['source_verified'] ?? true),
                    'governance_status' => DatasetGovernanceService::STATUS_APPROVED,
                    'eligibility_status' => DatasetGovernanceService::ELIGIBILITY_APPROVED_FOR_TRAINING,
                    'approved_at' => $version->metadata['approved_at'] ?? null,
                    'created_at' => $version->created_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar dataset eligible untuk training berhasil diambil.',
            'data' => $versions,
        ]);
    }

    public function jobs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'max:40'],
            'sector' => ['sometimes', 'nullable', 'string', 'max:50'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MlTrainingJob::query()->with([
            'trainingRequest.model',
            'trainingRequest.datasetVersion.dataset',
            'candidateModelVersion',
            'sector',
            'target',
        ]);

        if (! empty($validated['status'])) {
            $query->where('status', strtolower((string) $validated['status']));
        }
        if (! empty($validated['sector'])) {
            $sectorSlug = strtolower(trim((string) $validated['sector']));
            $query->whereHas('sector', fn ($q) => $q->where('slug', $sectorSlug));
        }
        if (! empty($validated['target_slug'])) {
            $targetSlug = (string) $validated['target_slug'];
            $query->whereHas('target', fn ($q) => $q->where('slug', $targetSlug));
        }

        $jobs = $query->latest('id')->paginate($validated['per_page'] ?? 20);

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar training job berhasil diambil.',
            'data' => $jobs->items(),
            'meta' => [
                'current_page' => $jobs->currentPage(),
                'per_page' => $jobs->perPage(),
                'total' => $jobs->total(),
                'last_page' => $jobs->lastPage(),
            ],
        ]);
    }

    public function cancelJob(MlTrainingJob $job, Request $request): JsonResponse
    {
        if (! $job->isCancellable()) {
            return response()->json([
                'status' => 'error',
                'code' => 'JOB_NOT_CANCELLABLE',
                'message' => "Training job berstatus '{$job->lifecycle_status}' tidak dapat dibatalkan.",
                'data' => null,
            ], 422);
        }

        $payload = is_array($job->payload) ? $job->payload : [];
        $payload['cancel_requested'] = true;
        $payload['cancelled_by'] = $request->user()?->id;
        $payload['cancelled_at'] = now()->toIso8601String();

        $rawStatus = strtolower((string) $job->status);
        $immediateCancel = in_array($rawStatus, ['queued', 'validating'], true);

        DB::transaction(function () use ($job, $payload, $immediateCancel, $request): void {
            if ($immediateCancel) {
                $payload['stage'] = MlTrainingJob::STAGE_CANCELLED;
                $job->update([
                    'status' => 'cancelled',
                    'payload' => $payload,
                    'completed_at' => now(),
                ]);
                if ($job->trainingRequest && ! in_array($job->trainingRequest->status, ['completed', 'failed', 'rejected'], true)) {
                    $job->trainingRequest->update([
                        'status' => 'cancelled',
                        'decided_at' => $job->trainingRequest->decided_at ?? now(),
                    ]);
                }
            } else {
                $payload['stage'] = MlTrainingJob::STAGE_CANCEL_REQUESTED;
                $job->update([
                    'status' => 'cancel_requested',
                    'payload' => $payload,
                ]);
            }

            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => $immediateCancel ? 'training.cancel' : 'training.cancel_request',
                'auditable_type' => MlTrainingJob::class,
                'auditable_id' => $job->id,
                'changes' => [
                    'job_uuid' => $job->job_uuid,
                    'previous_status' => $job->getOriginal('status'),
                    'new_status' => $immediateCancel ? 'cancelled' : 'cancel_requested',
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        if (! $immediateCancel) {
            try {
                $this->ml()->cancelTraining($job->job_uuid);
            } catch (Throwable) {
                // Cooperative DB cancellation flag stays recorded even if worker finishes/disconnects.
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => $immediateCancel
                ? 'Training job berhasil dibatalkan sebelum eksekusi.'
                : 'Permintaan pembatalan kooperatif telah dikirim ke worker training.',
            'data' => $job->fresh(['trainingRequest', 'candidateModelVersion', 'sector', 'target']),
        ]);
    }

    public function retryJob(
        MlTrainingJob $job,
        Request $request,
        MlTrainingDispatchService $dispatchService,
    ): JsonResponse {
        if (! $job->isRetryable()) {
            return response()->json([
                'status' => 'error',
                'code' => 'JOB_NOT_RETRYABLE',
                'message' => "Training job berstatus '{$job->lifecycle_status}' tidak dapat dijalankan ulang; hanya job failed atau cancelled yang valid.",
                'data' => null,
            ], 422);
        }

        $trainingRequest = $job->trainingRequest()->with(['datasetVersion.dataset', 'datasetVersion.validations'])->first();
        $version = $trainingRequest?->datasetVersion;
        if (! $trainingRequest || ! $version) {
            return response()->json([
                'status' => 'error',
                'code' => 'TRAINING_REQUEST_NOT_FOUND',
                'message' => 'Training request atau dataset version asal tidak ditemukan.',
                'data' => null,
            ], 404);
        }

        $sector = MlSector::query()->find($trainingRequest->sector_id);
        $target = MlTarget::query()->find($trainingRequest->target_id);
        if (! $sector || ! $target || ! $this->registry->getTrainingPipeline($sector->slug, $target->slug)) {
            return response()->json([
                'status' => 'error',
                'code' => 'VALIDATION_ERROR',
                'message' => 'Target training tidak aktif atau telah deprecated.',
                'data' => null,
            ], 422);
        }

        $eligibility = $this->governance()->evaluateTrainingEligibility($version);
        if (! $eligibility['eligible']) {
            return response()->json([
                'status' => 'error',
                'code' => $eligibility['code'],
                'message' => $eligibility['reason'],
                'data' => null,
            ], 422);
        }

        try {
            $verifiedChecksum = $this->validation()->verifyVersionIntegrity($version);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_CHECKSUM_MISMATCH',
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        $idempotencyKey = $this->normalizeIdempotencyKey($request);
        $retryFingerprint = hash('sha256', json_encode([
            'job_id' => $job->id,
            'training_request_id' => $trainingRequest->id,
            'dataset_checksum' => $verifiedChecksum,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $retryResult = DB::transaction(function () use ($job, $trainingRequest, $request, $verifiedChecksum, $idempotencyKey, $retryFingerprint): array {
            $this->lockTrainingAdmission();

            if ($idempotencyKey !== null) {
                $priorAudit = AuditLog::query()
                    ->where('actor_id', $request->user()?->id)
                    ->where('action', 'training.retry')
                    ->where('changes->idempotency_key', $idempotencyKey)
                    ->latest('id')
                    ->first();
                if ($priorAudit) {
                    $priorFingerprint = (string) ($priorAudit->changes['idempotency_fingerprint'] ?? '');
                    if ($priorFingerprint !== '' && ! hash_equals($priorFingerprint, $retryFingerprint)) {
                        return [
                            'error' => 'IDEMPOTENCY_KEY_CONFLICT',
                            'http_status' => 409,
                            'message' => 'Idempotency-Key sudah pernah digunakan untuk job retry yang berbeda.',
                        ];
                    }

                    $existingRetryJob = MlTrainingJob::query()
                        ->with(['trainingRequest.model', 'trainingRequest.datasetVersion.dataset', 'candidateModelVersion', 'sector', 'target'])
                        ->find($priorAudit->auditable_id);
                    if ($existingRetryJob) {
                        return [
                            'idempotent_replay' => true,
                            'job' => $existingRetryJob,
                            'request' => $existingRetryJob->trainingRequest ?? $trainingRequest,
                        ];
                    }
                }
            }

            $lockedSourceJob = MlTrainingJob::query()
                ->lockForUpdate()
                ->findOrFail($job->id);
            if (! $lockedSourceJob->isRetryable()) {
                return [
                    'error' => 'JOB_NOT_RETRYABLE',
                    'http_status' => 422,
                    'message' => 'Training job sudah tidak berada pada status yang dapat dicoba ulang.',
                ];
            }

            $lockedRequest = MlTrainingRequest::query()
                ->lockForUpdate()
                ->findOrFail($trainingRequest->id);
            if (in_array($lockedRequest->status, ['approved', 'running', 'completed'], true)) {
                return [
                    'error' => 'DUPLICATE_TRAINING_IN_FLIGHT',
                    'http_status' => 422,
                    'message' => 'Training request ini sudah memiliki eksekusi yang aktif atau selesai.',
                ];
            }

            $maxConcurrent = max(1, (int) config('services.ml.max_concurrent_training_jobs', 2));
            if ($this->activeTrainingJobCount() >= $maxConcurrent) {
                return [
                    'error' => 'TRAINING_CONCURRENCY_LIMIT_REACHED',
                    'http_status' => 429,
                    'message' => "Batas antrean job aktif bersamaan ({$maxConcurrent}) sedang penuh.",
                ];
            }

            $lockedRequest->update([
                'status' => 'approved',
                'decided_at' => now(),
                'decided_by' => $request->user()?->id,
            ]);

            $createdJob = MlTrainingJob::query()->create([
                'job_uuid' => (string) Str::uuid(),
                'training_request_id' => $lockedRequest->id,
                'status' => 'queued',
                'queue_name' => 'training',
                'progress' => 0,
                'attempt' => 0,
                'payload' => [
                    'stage' => MlTrainingJob::STAGE_QUEUED,
                    'retry_of_job_id' => $lockedSourceJob->id,
                    'retry_of_job_uuid' => $lockedSourceJob->job_uuid,
                    'dataset_version_id' => $lockedRequest->dataset_version_id,
                    'dataset_checksum' => $verifiedChecksum,
                    'parameters' => $lockedRequest->parameters,
                    'requested_by' => $request->user()?->id ?? $lockedRequest->requested_by,
                    'queue_dispatch' => [
                        'state' => 'pending',
                        'attempts' => 0,
                        'created_at' => now()->toIso8601String(),
                    ],
                    'logs' => [[
                        'timestamp' => now()->toIso8601String(),
                        'stage' => MlTrainingJob::STAGE_QUEUED,
                        'level' => 'info',
                        'message' => "Retry job dijadwalkan ulang dari job #{$lockedSourceJob->id} ({$lockedSourceJob->status}).",
                    ]],
                ],
                'sector_id' => $lockedRequest->sector_id,
                'target_id' => $lockedRequest->target_id,
                'task_type' => $lockedRequest->task_type,
            ]);

            $retryAuditChanges = [
                'retry_of_job_id' => $lockedSourceJob->id,
                'new_job_uuid' => $createdJob->job_uuid,
                'dataset_checksum' => $verifiedChecksum,
            ];
            if ($idempotencyKey !== null) {
                $retryAuditChanges['idempotency_key'] = $idempotencyKey;
                $retryAuditChanges['idempotency_fingerprint'] = $retryFingerprint;
            }

            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => 'training.retry',
                'auditable_type' => MlTrainingJob::class,
                'auditable_id' => $createdJob->id,
                'changes' => $retryAuditChanges,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return ['job' => $createdJob, 'request' => $lockedRequest];
        });
        if (isset($retryResult['error'])) {
            return response()->json([
                'status' => 'error',
                'code' => $retryResult['error'],
                'message' => $retryResult['message'],
                'data' => null,
            ], $retryResult['http_status']);
        }

        if (! empty($retryResult['idempotent_replay'])) {
            return response()->json([
                'status' => 'success',
                'idempotent_replay' => true,
                'message' => 'Permintaan retry job diproses secara idempoten tanpa membuat job ganda.',
                'data' => $retryResult['job'],
            ], 200);
        }

        $retryJob = $retryResult['job'];
        $trainingRequest = $retryResult['request'];

        try {
            $dispatchService->dispatch((int) $retryJob->id);
        } catch (Throwable) {
            return response()->json([
                'status' => 'error',
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'Retry job tersimpan, tetapi queue belum mengonfirmasi pengiriman. Jalankan perintah pemulihan queue ML.',
                'data' => [
                    'training_job_id' => $retryJob->id,
                    'queue_dispatch_status' => 'pending',
                ],
            ], 503);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Training job #{$job->id} berhasil dijadwalkan ulang sebagai job #{$retryJob->id}.",
            'data' => $retryJob->fresh(['trainingRequest.model', 'trainingRequest.datasetVersion.dataset', 'candidateModelVersion', 'sector', 'target']),
        ], 201);
    }

    public function compareExperiments(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_slug' => ['required', 'string', 'max:100'],
            'version_ids' => ['sometimes', 'array', 'max:10'],
            'version_ids.*' => ['integer', 'exists:ml_model_versions,id'],
        ]);

        $targetSlug = (string) $validated['target_slug'];
        $targetRecord = MlTarget::query()->where('slug', $targetSlug)->first();
        if (! $targetRecord) {
            return response()->json([
                'status' => 'error',
                'code' => 'TARGET_NOT_FOUND',
                'message' => 'Target ML untuk perbandingan eksperimen tidak ditemukan.',
                'data' => null,
            ], 404);
        }

        $versionIds = $validated['version_ids'] ?? [];
        if ($versionIds !== []) {
            $selectedVersions = MlModelVersion::query()
                ->with(['model', 'datasetVersion.dataset', 'trainingJobs'])
                ->whereIn('id', $versionIds)
                ->latest('id')
                ->get();

            $incompatible = $selectedVersions->contains(function (MlModelVersion $v) use ($targetRecord, $targetSlug): bool {
                $vTargetSlug = $v->target?->slug ?? $v->model?->target;

                return ((int) $v->target_id !== (int) $targetRecord->id) && $vTargetSlug !== $targetSlug;
            });

            if ($incompatible) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'INCOMPATIBLE_EXPERIMENT_COMPARISON',
                    'message' => 'Perbandingan hanya diizinkan untuk eksperimen pada target ML yang sama.',
                    'data' => null,
                ], 422);
            }
        } else {
            $selectedVersions = MlModelVersion::query()
                ->with(['model', 'datasetVersion.dataset', 'trainingJobs'])
                ->where(function ($q) use ($targetRecord, $targetSlug): void {
                    $q->where('target_id', $targetRecord->id)
                        ->orWhereHas('model', fn ($mq) => $mq->where('target', $targetSlug));
                })
                ->latest('id')
                ->limit(10)
                ->get();
        }

        $datasetChecksums = $selectedVersions
            ->map(fn ($v) => $v->datasetVersion?->checksum ?? ($v->parameters['dataset_checksum'] ?? null))
            ->filter()
            ->unique()
            ->values();

        $experiments = $selectedVersions->map(function (MlModelVersion $v): array {
            $job = $v->trainingJobs->sortByDesc('id')->first();
            $prov = is_array($v->provenance) ? $v->provenance : [];
            $dsMeta = is_array($v->datasetVersion?->metadata) ? $v->datasetVersion->metadata : [];
            $dsClassification = $prov['dataset_classification']
                ?? $dsMeta['provenance']['dataset_classification']
                ?? $dsMeta['dataset_contract']['dataset_classification']
                ?? null;
            $evalReport = is_array($v->evaluation_report) ? $v->evaluation_report : [];
            $academicReport = is_array($evalReport['academic_evaluation_report'] ?? null)
                ? $evalReport['academic_evaluation_report']
                : null;
            $metrics = is_array($v->metrics) ? $v->metrics : [];

            return [
                'model_version_id' => $v->id,
                'model_id' => $v->ml_model_id,
                'version' => $v->version,
                'status' => $v->status,
                'is_active' => (bool) $v->is_active,
                'algorithm' => $v->algorithm,
                'task_type' => $v->task_type,
                'framework' => $v->framework,
                'artifact_checksum' => $v->checksum,
                'artifact_path' => $v->artifact_path,
                'dataset_version_id' => $v->dataset_version_id,
                'dataset_title' => $v->datasetVersion?->dataset?->title,
                'dataset_checksum' => $v->datasetVersion?->checksum ?? ($v->parameters['dataset_checksum'] ?? null),
                'dataset_classification' => $dsClassification,
                'source_agency' => $prov['dataset_provenance']['source_agency'] ?? $prov['dataset_source'] ?? $v->datasetVersion?->dataset?->source,
                'parameters' => $v->parameters ?? [],
                'metrics' => $metrics,
                'baseline_comparison' => $metrics['baseline_comparison'] ?? ($academicReport['baseline_comparison'] ?? null),
                'overfitting_check' => $metrics['overfitting_check'] ?? ($academicReport['diagnostics']['overfitting_check'] ?? null),
                'stability_summary' => $metrics['stability_summary'] ?? null,
                'evaluation_status' => $v->evaluation_status,
                'academic_evaluation_report' => $academicReport,
                'ineligibility_reasons' => $academicReport['eligibility']['ineligibility_reasons'] ?? [],
                'duration_seconds' => $job?->duration_seconds,
                'training_job_uuid' => $job?->job_uuid,
                'created_at' => $v->created_at?->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'message' => 'Data perbandingan eksperimen berhasil diambil.',
            'data' => [
                'target_slug' => $targetSlug,
                'target_name' => $targetRecord->name,
                'task_type' => $targetRecord->task_type,
                'dataset_comparable' => $datasetChecksums->count() <= 1,
                'distinct_dataset_checksums' => $datasetChecksums,
                'comparison_note' => $datasetChecksums->count() > 1
                    ? 'Versi model berasal dari checksum dataset berbeda; pastikan perbandingan metrik memperhatikan perbedaan cakupan data.'
                    : 'Seluruh eksperimen memakai target dan skema fitur yang sebanding.',
                'cross_task_policy' => 'Evaluasi dibandingkan hanya pada target dan task type yang sama; metrik lintas algoritma tidak dicampur menjadi satu skor universal.',
                'experiments' => $experiments,
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MlTrainingRequest::query()->with([
            'model',
            'datasetVersion.dataset',
            'jobs.candidateModelVersion',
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

    public function store(Request $request, MlTrainingDispatchService $dispatchService): JsonResponse
    {
        $validated = $request->validate([
            'dataset_version_id' => ['required', 'integer', 'exists:dataset_versions,id'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'algorithm' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'parameters' => ['sometimes', 'nullable', 'array'],
            'auto_approve' => ['sometimes', 'boolean'],
        ]);

        $version = DatasetVersion::query()->with('dataset')->findOrFail(
            $validated['dataset_version_id'],
        );

        $category = $version->dataset->category;
        $sector = MlSector::query()->where('slug', $category)->first();

        $targetSlug = $validated['target_slug']
            ?? ($version->target_id ? MlTarget::query()->whereKey($version->target_id)->value('slug') : null)
            ?? ($version->metadata['target_slug'] ?? $version->dataset->metadata['target_slug'] ?? null)
            ?? $this->registry->defaultTargetForSector($category);

        if (! $sector || ! $targetSlug) {
            return response()->json([
                'status' => 'error',
                'code' => 'TRAINING_NOT_SUPPORTED',
                'message' => 'Training sektor ini belum didukung.',
                'data' => null,
            ], 422);
        }

        $target = MlTarget::query()
            ->where('sector_id', $sector->id)
            ->where('slug', $targetSlug)
            ->first();

        $pipeline = $this->registry->getTrainingPipeline($category, $targetSlug);
        if (! $target || ! $pipeline) {
            return response()->json([
                'status' => 'error',
                'code' => 'VALIDATION_ERROR',
                'message' => 'Target ML untuk sektor dan dataset ini tidak ditemukan, tidak aktif, atau telah deprecated.',
                'data' => null,
            ], 422);
        }

        if ($version->target_id && (int) $version->target_id !== (int) $target->id) {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_TARGET_MISMATCH',
                'message' => 'Dataset version ini terdaftar untuk target pipeline yang berbeda.',
                'data' => null,
            ], 422);
        }

        $eligibility = $this->governance()->evaluateTrainingEligibility($version);
        if (! $eligibility['eligible']) {
            return response()->json([
                'status' => 'error',
                'code' => $eligibility['code'],
                'message' => $eligibility['reason'],
                'data' => null,
            ], 422);
        }

        $latestValidation = $version->validations()->latest()->first();
        if ((int) $latestValidation->checked_rows < (int) ($pipeline['min_rows'] ?? 1)) {
            return response()->json([
                'status' => 'error',
                'code' => 'INSUFFICIENT_OBSERVATIONS',
                'message' => "Jumlah observasi ({$latestValidation->checked_rows}) kurang dari batas minimum {$pipeline['min_rows']} baris.",
                'data' => null,
            ], 422);
        }

        try {
            $verifiedChecksum = $this->validation()->verifyVersionIntegrity($version);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_CHECKSUM_MISMATCH',
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        $config = $this->registry->validateTrainingConfig(
            $category,
            $targetSlug,
            $validated['algorithm'] ?? null,
            $validated['parameters'] ?? [],
        );

        $storedParams = $config['parameters'];
        $storedParams['algorithm'] = $config['algorithm'];

        $idempotencyKey = $this->normalizeIdempotencyKey($request);
        $canonicalFingerprintParams = $storedParams;
        ksort($canonicalFingerprintParams);
        $requestFingerprint = hash('sha256', json_encode([
            'dataset_version_id' => $version->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'algorithm' => $config['algorithm'],
            'parameters' => $canonicalFingerprintParams,
            'reason' => $request->input('reason'),
            'auto_approve' => (bool) ($validated['auto_approve'] ?? false),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $submission = DB::transaction(function () use (
            $sector,
            $target,
            $category,
            $pipeline,
            $version,
            $request,
            $storedParams,
            $verifiedChecksum,
            $config,
            $idempotencyKey,
            $requestFingerprint,
        ): array {
            $this->lockTrainingAdmission();

            if ($idempotencyKey !== null) {
                $priorAudit = AuditLog::query()
                    ->where('actor_id', $request->user()?->id)
                    ->where('action', 'training.request')
                    ->where('changes->idempotency_key', $idempotencyKey)
                    ->latest('id')
                    ->first();
                if ($priorAudit) {
                    $priorFingerprint = (string) ($priorAudit->changes['idempotency_fingerprint'] ?? '');
                    if ($priorFingerprint !== '' && ! hash_equals($priorFingerprint, $requestFingerprint)) {
                        return [
                            'conflict' => 'Idempotency-Key sudah pernah digunakan untuk konfigurasi training yang berbeda.',
                        ];
                    }

                    $existingRequest = MlTrainingRequest::query()
                        ->with(['model', 'datasetVersion', 'jobs.candidateModelVersion'])
                        ->find($priorAudit->auditable_id);
                    if ($existingRequest) {
                        return ['idempotent_replay' => $existingRequest];
                    }
                }
            }

            $model = MlModel::query()->firstOrCreate(
                [
                    'sector_id' => $sector->id,
                    'target_id' => $target->id,
                    'task_type' => $target->task_type,
                    'name' => $pipeline['model_name'],
                ],
                [
                    'sector' => $category,
                    'target' => $target->slug,
                    'status' => 'registered',
                    'metadata' => [
                        'algorithms' => $pipeline['algorithms'],
                        'data_requirements' => $target->data_requirements,
                        'features' => $target->data_requirements,
                    ],
                ],
            );

            $canonicalNewParams = $storedParams;
            ksort($canonicalNewParams);
            $inFlightMatch = MlTrainingRequest::query()
                ->where('ml_model_id', $model->id)
                ->where('dataset_version_id', $version->id)
                ->whereIn('status', ['pending', 'approved', 'running'])
                ->get()
                ->first(function (MlTrainingRequest $existing) use ($canonicalNewParams): bool {
                    $existingParams = is_array($existing->parameters) ? $existing->parameters : [];
                    ksort($existingParams);

                    return $existingParams === $canonicalNewParams;
                });

            if ($inFlightMatch) {
                return ['duplicate' => $inFlightMatch];
            }

            $trainingRequest = MlTrainingRequest::query()->create([
                'ml_model_id' => $model->id,
                'dataset_version_id' => $version->id,
                'requested_by' => $request->user()?->id,
                'status' => 'pending',
                'reason' => $request->input('reason'),
                'parameters' => $storedParams,
                'sector_id' => $sector->id,
                'target_id' => $target->id,
                'task_type' => $target->task_type,
            ]);

            $auditChanges = [
                'status' => 'pending',
                'sector' => $category,
                'target' => $target->slug,
                'algorithm' => $config['algorithm'],
                'dataset_version_id' => $trainingRequest->dataset_version_id,
                'dataset_checksum' => $verifiedChecksum,
            ];
            if ($idempotencyKey !== null) {
                $auditChanges['idempotency_key'] = $idempotencyKey;
                $auditChanges['idempotency_fingerprint'] = $requestFingerprint;
            }

            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => 'training.request',
                'auditable_type' => MlTrainingRequest::class,
                'auditable_id' => $trainingRequest->id,
                'changes' => $auditChanges,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return ['request' => $trainingRequest];
        });

        if (isset($submission['conflict'])) {
            return response()->json([
                'status' => 'error',
                'code' => 'IDEMPOTENCY_KEY_CONFLICT',
                'message' => $submission['conflict'],
                'data' => null,
            ], 409);
        }
        if (isset($submission['idempotent_replay'])) {
            return response()->json([
                'status' => 'success',
                'idempotent_replay' => true,
                'message' => 'Permintaan training diproses secara idempoten tanpa membuat job ganda.',
                'data' => $submission['idempotent_replay'],
            ], 200);
        }
        if (isset($submission['duplicate'])) {
            $inFlightMatch = $submission['duplicate'];

            return response()->json([
                'status' => 'error',
                'code' => 'DUPLICATE_TRAINING_IN_FLIGHT',
                'message' => 'Permintaan training dengan dataset dan parameter yang sama masih dalam antrean atau sedang diproses.',
                'data' => $inFlightMatch,
            ], 422);
        }
        $trainingRequest = $submission['request'];

        $autoApprove = (bool) ($validated['auto_approve'] ?? false);
        if ($autoApprove && ! config('services.ml.enforce_maker_checker', true)) {
            return $this->dispatchTrainingRequest($trainingRequest, $request, $version, 202, $dispatchService);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Training request dibuat dan menunggu persetujuan.',
            'data' => $trainingRequest->load('model', 'datasetVersion'),
        ], 202);
    }

    public function approve(
        MlTrainingRequest $trainingRequest,
        Request $request,
        MlTrainingDispatchService $dispatchService,
    ): JsonResponse {
        if ($trainingRequest->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'code' => 'TRAINING_REQUEST_NOT_PENDING',
                'message' => 'Training request tidak dalam status pending.',
                'data' => null,
            ], 422);
        }

        if (
            config('services.ml.enforce_maker_checker', true)
            && (int) $trainingRequest->requested_by === (int) $request->user()?->id
        ) {
            return response()->json([
                'status' => 'error',
                'code' => 'MAKER_CHECKER_CONFLICT',
                'message' => 'Pembuat training request tidak dapat menyetujui permintaannya sendiri saat maker-checker aktif.',
                'data' => null,
            ], 422);
        }

        $version = $trainingRequest->datasetVersion()->with('dataset', 'validations')->first();
        if (! $version) {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_VERSION_NOT_FOUND',
                'message' => 'Dataset version terkait tidak ditemukan.',
                'data' => null,
            ], 422);
        }

        $eligibility = $this->governance()->evaluateTrainingEligibility($version);
        if (! $eligibility['eligible']) {
            return response()->json([
                'status' => 'error',
                'code' => $eligibility['code'],
                'message' => $eligibility['reason'],
                'data' => null,
            ], 422);
        }

        return $this->dispatchTrainingRequest($trainingRequest, $request, $version, 200, $dispatchService);
    }

    private function dispatchTrainingRequest(
        MlTrainingRequest $trainingRequest,
        Request $request,
        DatasetVersion $version,
        int $statusCode,
        MlTrainingDispatchService $dispatchService,
    ): JsonResponse {
        $sector = MlSector::query()->find($trainingRequest->sector_id);
        $target = MlTarget::query()->find($trainingRequest->target_id);
        if (! $sector || ! $target || ! $this->registry->getTrainingPipeline($sector->slug, $target->slug)) {
            return response()->json([
                'status' => 'error',
                'code' => 'VALIDATION_ERROR',
                'message' => 'Target training tidak aktif atau telah deprecated.',
                'data' => null,
            ], 422);
        }

        try {
            $verifiedChecksum = $this->validation()->verifyVersionIntegrity($version);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_CHECKSUM_MISMATCH',
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        $dispatch = DB::transaction(function () use ($trainingRequest, $request, $verifiedChecksum): array {
            $this->lockTrainingAdmission();
            $lockedRequest = MlTrainingRequest::query()
                ->lockForUpdate()
                ->findOrFail($trainingRequest->id);
            if ($lockedRequest->status !== 'pending') {
                return [
                    'error' => 'TRAINING_REQUEST_NOT_PENDING',
                    'http_status' => 422,
                    'message' => 'Training request sudah diproses oleh request lain.',
                ];
            }

            $maxConcurrent = max(1, (int) config('services.ml.max_concurrent_training_jobs', 2));
            if ($this->activeTrainingJobCount() >= $maxConcurrent) {
                return [
                    'error' => 'TRAINING_CONCURRENCY_LIMIT_REACHED',
                    'http_status' => 429,
                    'message' => "Batas antrean job aktif bersamaan ({$maxConcurrent}) sedang penuh. Tunggu hingga ada job selesai atau batalkan job tertunda.",
                ];
            }

            $lockedRequest->update([
                'status' => 'approved',
                'decided_at' => now(),
                'decided_by' => $request->user()?->id,
            ]);

            $createdJob = MlTrainingJob::query()->create([
                'job_uuid' => (string) Str::uuid(),
                'training_request_id' => $lockedRequest->id,
                'status' => 'queued',
                'queue_name' => 'training',
                'progress' => 0,
                'attempt' => 0,
                'payload' => [
                    'stage' => MlTrainingJob::STAGE_QUEUED,
                    'dataset_version_id' => $lockedRequest->dataset_version_id,
                    'dataset_checksum' => $verifiedChecksum,
                    'parameters' => $lockedRequest->parameters,
                    'requested_by' => $lockedRequest->requested_by,
                    'queue_dispatch' => [
                        'state' => 'pending',
                        'attempts' => 0,
                        'created_at' => now()->toIso8601String(),
                    ],
                    'logs' => [[
                        'timestamp' => now()->toIso8601String(),
                        'stage' => MlTrainingJob::STAGE_QUEUED,
                        'level' => 'info',
                        'message' => 'Training job siap dikirim ke queue worker.',
                    ]],
                ],
                'sector_id' => $lockedRequest->sector_id,
                'target_id' => $lockedRequest->target_id,
                'task_type' => $lockedRequest->task_type,
            ]);

            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'action' => 'training.approve',
                'auditable_type' => MlTrainingRequest::class,
                'auditable_id' => $lockedRequest->id,
                'changes' => [
                    'status' => 'approved',
                    'training_job_id' => $createdJob->id,
                    'job_uuid' => $createdJob->job_uuid,
                    'dataset_checksum' => $verifiedChecksum,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return ['job' => $createdJob, 'request' => $lockedRequest];
        });
        if (isset($dispatch['error'])) {
            return response()->json([
                'status' => 'error',
                'code' => $dispatch['error'],
                'message' => $dispatch['message'],
                'data' => null,
            ], $dispatch['http_status']);
        }

        $job = $dispatch['job'];
        $trainingRequest = $dispatch['request'];

        try {
            $dispatchService->dispatch((int) $job->id);
        } catch (Throwable) {
            Log::warning('ML training request was approved but queue dispatch is pending recovery.', [
                'training_request_id' => $trainingRequest->id,
                'training_job_id' => $job->id,
            ]);

            return response()->json([
                'status' => 'error',
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'Training request tersimpan, tetapi queue belum mengonfirmasi pengiriman. Jalankan perintah pemulihan queue ML.',
                'data' => [
                    'training_request_id' => $trainingRequest->id,
                    'training_job_id' => $job->id,
                    'queue_dispatch_status' => 'pending',
                ],
            ], 503);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Training request disetujui dan job telah dibuat.',
            'data' => $trainingRequest->load('jobs.candidateModelVersion'),
        ], $statusCode);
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
            'data' => $job->load([
                'trainingRequest.model',
                'trainingRequest.datasetVersion.dataset',
                'candidateModelVersion',
                'sector',
                'target',
            ]),
        ]);
    }

    private function normalizeIdempotencyKey(Request $request): ?string
    {
        $raw = trim((string) ($request->header('Idempotency-Key') ?? ''));
        if ($raw === '') {
            return null;
        }
        if (strlen($raw) > 128 || preg_match('/[\r\n\0]/', $raw) === 1) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Header Idempotency-Key tidak valid.'],
            ]);
        }

        return $raw;
    }
}
