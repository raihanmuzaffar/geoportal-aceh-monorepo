<?php

namespace App\Jobs\Concerns;

use App\Exceptions\MlServiceException;
use App\Jobs\RunEducationTrainingJob;
use App\Jobs\RunPopulationTrainingJob;
use App\Jobs\RunSectorTrainingJob;
use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Services\DatasetGovernanceService;
use App\Services\DatasetValidationService;
use App\Services\MlPipelineRegistry;
use DateTimeInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Shared retry, permanent failure classification, and terminal state handling for ML queue jobs.
 */
trait HandlesMlJobLifecycle
{
    public bool $failOnTimeout = true;

    protected function trainingQueueMiddleware(int $trainingJobId): array
    {
        return [
            (new WithoutOverlapping("ml-training-job:{$trainingJobId}"))
                ->shared()
                ->expireAfter(max(60, (int) $this->timeout + 120))
                ->dontRelease(),
        ];
    }

    protected function claimTrainingJob(MlTrainingJob $job): bool
    {
        $attempt = max(1, (int) $this->attempts());
        $claimed = DB::transaction(function () use ($job, $attempt): bool {
            $lockedJob = MlTrainingJob::query()
                ->lockForUpdate()
                ->find($job->id);
            if (! $lockedJob) {
                return false;
            }

            $status = strtolower((string) $lockedJob->status);
            $recoveringAfterWorkerLoss = in_array($status, ['validating', 'running', 'evaluating'], true)
                && $attempt > (int) $lockedJob->attempt;
            if (! in_array($status, ['queued', 'retrying', 'cancel_requested'], true) && ! $recoveringAfterWorkerLoss) {
                return false;
            }

            if ($status !== 'cancel_requested') {
                $lockedJob->update(['status' => 'validating']);
            }
            $lockedJob->update([
                'attempt' => $attempt,
                'started_at' => $lockedJob->started_at ?? now(),
            ]);

            return true;
        });

        if ($claimed) {
            $job->refresh();
        }

        return $claimed;
    }

    /**
     * Backoff delays in seconds between retryable attempts.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return $this instanceof RunSectorTrainingJob
            || $this instanceof RunPopulationTrainingJob
            || $this instanceof RunEducationTrainingJob
            ? [15, 45]
            : [10, 30];
    }

    /**
     * Deadline after which transient job retries stop.
     */
    public function retryUntil(): DateTimeInterface
    {
        $minutes = $this instanceof RunSectorTrainingJob
            || $this instanceof RunPopulationTrainingJob
            || $this instanceof RunEducationTrainingJob
            ? 25
            : 15;

        return now()->addMinutes($minutes);
    }

    /**
     * Distinguish non-retryable schema/validation/domain errors from transient network/5xx faults.
     */
    protected function isPermanentFailure(Throwable $exception): bool
    {
        if ($exception instanceof MlServiceException) {
            return ! $exception->retryable;
        }

        if (
            $exception instanceof ValidationException
            || $exception instanceof InvalidArgumentException
            || $exception instanceof ModelNotFoundException
        ) {
            return true;
        }

        if ($exception instanceof RuntimeException) {
            $code = (int) $exception->getCode();

            return in_array($code, [400, 404, 422, 501], true);
        }

        return false;
    }

    protected function trainingRequestTimeout(int $workerTimeout): int
    {
        $configuredTimeout = max(1, (int) config('services.ml.training_timeout', 600));

        return min($configuredTimeout, max(1, $workerTimeout - 60));
    }

    protected function verifyTrainingJobScope(
        MlTrainingJob $job,
        MlTrainingRequest $request,
        DatasetVersion $version,
        MlSector $sector,
        MlTarget $target,
    ): void {
        $version->loadMissing('dataset');
        $requestModel = $request->model()->first();
        $versionMetadata = is_array($version->metadata) ? $version->metadata : [];
        $datasetMetadata = is_array($version->dataset?->metadata) ? $version->dataset->metadata : [];
        $metadataTarget = $versionMetadata['target_slug']
            ?? $datasetMetadata['target_slug']
            ?? null;
        $targetIdentityMissing = $version->target_id === null
            && (! is_string($metadataTarget) || trim($metadataTarget) === '')
            && app(MlPipelineRegistry::class)->defaultTargetForSector($sector->slug) !== $target->slug;

        if (! $version->dataset
            || ! in_array($request->status, ['approved', 'running'], true)
            || (int) $request->dataset_version_id !== (int) $version->id
            || (int) $job->training_request_id !== (int) $request->id
            || $requestModel === null
        ) {
            throw new MlServiceException(
                category: 'INVALID_REQUEST',
                retryable: false,
                httpStatus: 422,
                message: 'Training request tidak memiliki identitas job dan dataset version yang valid.',
            );
        }

        $sectorMismatch = $version->dataset->category !== $sector->slug
            || ($version->dataset->sector_id !== null && (int) $version->dataset->sector_id !== (int) $sector->id)
            || ($version->sector_id !== null && (int) $version->sector_id !== (int) $sector->id)
            || (int) $target->sector_id !== (int) $sector->id
            || (int) $job->sector_id !== (int) $sector->id
            || (int) $request->sector_id !== (int) $sector->id
            || (int) $requestModel->sector_id !== (int) $sector->id;
        if ($sectorMismatch) {
            throw new MlServiceException(
                category: 'SECTOR_MISMATCH',
                retryable: false,
                httpStatus: 422,
                message: 'Sektor pada training job, model, dan dataset tidak cocok.',
            );
        }

        if (! app(MlPipelineRegistry::class)->getTrainingPipeline($sector->slug, $target->slug)) {
            throw new MlServiceException(
                category: 'TARGET_DEPRECATED',
                retryable: false,
                httpStatus: 422,
                message: 'Target training tidak aktif atau telah deprecated.',
            );
        }

        $targetMismatch = (int) $job->target_id !== (int) $target->id
            || (int) $request->target_id !== (int) $target->id
            || $job->task_type !== $target->task_type
            || $request->task_type !== $target->task_type
            || ($version->target_id !== null && (int) $version->target_id !== (int) $target->id)
            || $targetIdentityMissing
            || (is_string($metadataTarget) && $metadataTarget !== '' && $metadataTarget !== $target->slug)
            || (int) $requestModel->target_id !== (int) $target->id;
        if ($targetMismatch) {
            throw new MlServiceException(
                category: 'TARGET_MISMATCH',
                retryable: false,
                httpStatus: 422,
                message: 'Target pada training job, model, dan dataset tidak cocok.',
            );
        }
    }

    protected function handleTrainingFailure(
        MlTrainingJob $job,
        Throwable $exception,
    ): void {
        $fresh = $job->fresh();
        if ($fresh && $fresh->isCancelRequested()) {
            $this->finalizeTrainingCancelled($fresh);

            return;
        }

        $request = $job->trainingRequest;
        $maxTries = max(1, (int) ($this->tries ?? 1));
        $permanent = $this->isPermanentFailure($exception);
        $exhausted = $this->attempts() >= $maxTries;

        if ($permanent || $exhausted) {
            $this->finalizeTrainingFailure($job, $exception);

            if ($permanent && $this->job !== null) {
                $this->fail($exception);

                return;
            }

            throw $exception;
        }

        $payload = is_array($job->payload) ? $job->payload : [];
        $payload['stage'] = 'RETRYING';

        $job->update([
            'status' => 'retrying',
            'attempt' => $this->attempts(),
            'payload' => $payload,
            'error_message' => $exception->getMessage(),
            'completed_at' => null,
        ]);

        if ($request && $request->status !== 'failed') {
            $request->update(['status' => 'running']);
        }

        throw $exception;
    }

    protected function appendTrainingLogEntry(
        array $payload,
        string $stage,
        string $level,
        string $message,
    ): array {
        $logs = is_array($payload['logs'] ?? null) ? $payload['logs'] : [];
        $sanitized = preg_replace('/\/(?:var|home|tmp|srv|opt|etc)\/[^\s"\']+/i', '[path]', $message) ?? $message;
        $logs[] = [
            'timestamp' => now()->toIso8601String(),
            'stage' => strtoupper($stage),
            'level' => $level,
            'message' => mb_substr(trim($sanitized), 0, 500),
        ];
        if (count($logs) > 60) {
            $logs = array_slice($logs, -60);
        }
        $payload['logs'] = array_values($logs);

        return $payload;
    }

    protected function advanceTrainingStage(
        MlTrainingJob $job,
        string $stage,
        string $status,
        int $progress,
        array $extraPayload = [],
        ?string $logMessage = null,
    ): void {
        $payload = is_array($job->payload) ? $job->payload : [];
        $payload = array_merge($payload, $extraPayload, ['stage' => $stage]);
        $defaultMessages = [
            MlTrainingJob::STAGE_VALIDATING => 'Memverifikasi integritas checksum dataset dan kelayakan governance.',
            MlTrainingJob::STAGE_PREPROCESSING => 'Menjalankan normalisasi tipe data, kode wilayah, dan pemeriksaan missing/leakage fitur.',
            MlTrainingJob::STAGE_RUNNING => 'Mengirim dataset ternormalisasi ke ML Service FastAPI untuk pelatihan model.',
            MlTrainingJob::STAGE_EVALUATING => 'Mencatat hasil evaluasi metrik dan mendaftarkan kandidat model ke registry.',
            MlTrainingJob::STAGE_COMPLETED => 'Training model selesai dan kandidat model berhasil dibuat.',
        ];
        $payload = $this->appendTrainingLogEntry(
            $payload,
            $stage,
            'info',
            $logMessage ?? ($defaultMessages[$stage] ?? "Memasuki tahap {$stage}."),
        );

        $job->update([
            'status' => $status,
            'progress' => max(0, min(100, $progress)),
            'payload' => $payload,
        ]);
    }

    protected function abortIfTrainingCancelled(MlTrainingJob $job): bool
    {
        $fresh = $job->fresh(['trainingRequest']);
        if (! $fresh) {
            return true;
        }

        if ($fresh->isCancelRequested()) {
            $this->finalizeTrainingCancelled($fresh);

            return true;
        }

        return false;
    }

    protected function finalizeTrainingCancelled(MlTrainingJob $job): void
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        $payload['stage'] = MlTrainingJob::STAGE_CANCELLED;
        $payload['cancelled_at'] = $payload['cancelled_at'] ?? now()->toIso8601String();
        $payload = $this->appendTrainingLogEntry(
            $payload,
            MlTrainingJob::STAGE_CANCELLED,
            'warning',
            'Training job dibatalkan dan dihentikan dengan aman.',
        );

        $job->update([
            'status' => 'cancelled',
            'progress' => (int) ($job->progress ?? 0),
            'payload' => $payload,
            'completed_at' => $job->completed_at ?? now(),
        ]);

        $request = $job->trainingRequest;
        if ($request && ! in_array($request->status, ['completed', 'failed', 'rejected'], true)) {
            $request->update([
                'status' => 'cancelled',
                'decided_at' => $request->decided_at ?? now(),
            ]);
        }

        $alreadyLogged = AuditLog::query()
            ->where('action', 'training.cancelled')
            ->where('auditable_type', MlTrainingJob::class)
            ->where('auditable_id', $job->id)
            ->exists();

        if (! $alreadyLogged) {
            AuditLog::query()->create([
                'actor_id' => $payload['cancelled_by'] ?? $request?->requested_by,
                'action' => 'training.cancelled',
                'auditable_type' => MlTrainingJob::class,
                'auditable_id' => $job->id,
                'changes' => [
                    'status' => 'cancelled',
                    'job_uuid' => $job->job_uuid,
                ],
            ]);
        }
    }

    protected function verifyDatasetBeforeTraining(
        DatasetVersion $version,
        DatasetGovernanceService $governance,
        DatasetValidationService $validationService,
    ): string {
        $eligibility = $governance->evaluateTrainingEligibility($version);
        if (! $eligibility['eligible']) {
            throw new RuntimeException((string) $eligibility['reason'], 422);
        }

        return $validationService->verifyVersionIntegrity($version);
    }

    protected function handlePredictionFailure(
        MlPredictionJob $job,
        Throwable $exception,
    ): void {
        $maxTries = max(1, (int) ($this->tries ?? 1));
        $permanent = $this->isPermanentFailure($exception);
        $exhausted = $this->attempts() >= $maxTries;

        if ($permanent || $exhausted) {
            $this->finalizePredictionFailure($job, $exception);

            if ($permanent && $this->job !== null) {
                $this->fail($exception);

                return;
            }

            throw $exception;
        }

        $job->update([
            'status' => 'retrying',
            'attempt' => $this->attempts(),
            'error_message' => $exception->getMessage(),
            'completed_at' => null,
        ]);

        throw $exception;
    }

    protected function finalizeTrainingFailure(
        MlTrainingJob $job,
        Throwable $exception,
    ): void {
        $request = $job->trainingRequest;
        $payload = is_array($job->payload) ? $job->payload : [];
        $payload['stage'] = MlTrainingJob::STAGE_FAILED;
        $payload['error_code'] = $exception instanceof MlServiceException
            ? $exception->category
            : match ((int) $exception->getCode()) {
                422 => 'INVALID_REQUEST',
                404 => 'MODEL_NOT_AVAILABLE',
                501 => 'MODEL_NOT_AVAILABLE',
                default => 'TRAINING_FAILED',
            };
        $payload = $this->appendTrainingLogEntry(
            $payload,
            MlTrainingJob::STAGE_FAILED,
            'error',
            $exception->getMessage(),
        );

        $job->update([
            'status' => 'failed',
            'attempt' => max((int) $job->attempt, $this->attempts()),
            'progress' => 100,
            'payload' => $payload,
            'error_message' => $exception->getMessage(),
            'completed_at' => $job->completed_at ?? now(),
        ]);

        if ($request) {
            $request->update([
                'status' => 'failed',
                'decided_at' => $request->decided_at ?? now(),
            ]);
        }

        $alreadyLogged = AuditLog::query()
            ->where('action', 'training.failed')
            ->where('auditable_type', MlTrainingJob::class)
            ->where('auditable_id', $job->id)
            ->exists();

        if (! $alreadyLogged) {
            AuditLog::query()->create([
                'actor_id' => $request?->requested_by,
                'action' => 'training.failed',
                'auditable_type' => MlTrainingJob::class,
                'auditable_id' => $job->id,
                'changes' => [
                    'status' => 'failed',
                    'attempt' => max((int) $job->attempt, $this->attempts()),
                    'error' => $exception->getMessage(),
                ],
            ]);
        }
    }

    protected function finalizePredictionFailure(
        MlPredictionJob $job,
        Throwable $exception,
    ): void {
        $job->update([
            'status' => 'failed',
            'attempt' => max((int) $job->attempt, $this->attempts()),
            'progress' => 100,
            'error_message' => $exception->getMessage(),
            'completed_at' => $job->completed_at ?? now(),
        ]);

        $alreadyLogged = AuditLog::query()
            ->where('action', 'prediction.failed')
            ->where('auditable_type', MlPredictionJob::class)
            ->where('auditable_id', $job->id)
            ->exists();

        if (! $alreadyLogged) {
            AuditLog::query()->create([
                'actor_id' => $job->requested_by,
                'action' => 'prediction.failed',
                'auditable_type' => MlPredictionJob::class,
                'auditable_id' => $job->id,
                'changes' => [
                    'status' => 'failed',
                    'attempt' => max((int) $job->attempt, $this->attempts()),
                    'error' => $exception->getMessage(),
                ],
            ]);
        }
    }
}
