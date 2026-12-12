<?php

namespace App\Services;

use App\Jobs\RunEducationTrainingJob;
use App\Jobs\RunPopulationTrainingJob;
use App\Jobs\RunSectorTrainingJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MlTrainingDispatchService
{
    public function __construct(
        private readonly MlPipelineRegistry $registry,
    ) {}

    public function dispatch(int $trainingJobId): bool
    {
        $claim = DB::transaction(function () use ($trainingJobId): ?array {
            $job = MlTrainingJob::query()->lockForUpdate()->findOrFail($trainingJobId);
            if (strtolower((string) $job->status) !== 'queued') {
                return null;
            }

            $payload = is_array($job->payload) ? $job->payload : [];
            $dispatchState = is_array($payload['queue_dispatch'] ?? null)
                ? $payload['queue_dispatch']
                : [];
            if (($dispatchState['state'] ?? null) === 'dispatched') {
                return null;
            }

            if (
                ($dispatchState['state'] ?? null) === 'dispatching'
                && ($dispatchState['lease_until'] ?? null) !== null
                && now()->lt(Carbon::parse($dispatchState['lease_until']))
            ) {
                return null;
            }

            $request = $job->trainingRequest;
            $sector = $request ? MlSector::query()->find($request->sector_id) : null;
            $target = $request ? MlTarget::query()->find($request->target_id) : null;
            if (! $request || ! $sector || ! $target) {
                throw new RuntimeException('Training job identity is incomplete; dispatch was not attempted.');
            }

            $pipeline = $this->registry->getTrainingPipeline($sector->slug, $target->slug);
            if (! $pipeline) {
                throw new RuntimeException('Training target is unavailable or deprecated; dispatch was not attempted.');
            }

            $token = (string) Str::uuid();
            $payload['queue_dispatch'] = [
                'state' => 'dispatching',
                'token' => $token,
                'attempts' => (int) ($dispatchState['attempts'] ?? 0) + 1,
                'last_attempt_at' => now()->toIso8601String(),
                'lease_until' => now()->addSeconds(900)->toIso8601String(),
            ];
            $job->forceFill([
                'payload' => $payload,
                'error_message' => null,
            ])->save();

            return [
                'token' => $token,
                'sector' => $sector->slug,
                'target' => $target->slug,
            ];
        });

        if ($claim === null) {
            return false;
        }

        try {
            $jobId = $trainingJobId;
            if ($claim['sector'] === 'pendidikan' && $claim['target'] === 'student_distribution_cluster') {
                $pendingDispatch = RunEducationTrainingJob::dispatch($jobId)->onQueue('training');
            } elseif ($claim['sector'] === 'kependudukan' && $claim['target'] === 'population_cluster') {
                $pendingDispatch = RunPopulationTrainingJob::dispatch($jobId)->onQueue('training');
            } else {
                $pendingDispatch = RunSectorTrainingJob::dispatch($jobId)->onQueue('training');
            }
            unset($pendingDispatch);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($trainingJobId, $claim): void {
                $job = MlTrainingJob::query()->lockForUpdate()->find($trainingJobId);
                if (! $job) {
                    return;
                }
                if (strtolower((string) $job->status) !== 'queued') {
                    return;
                }

                $payload = is_array($job->payload) ? $job->payload : [];
                if (($payload['queue_dispatch']['token'] ?? null) !== $claim['token']) {
                    return;
                }

                $dispatchState = $payload['queue_dispatch'];
                $payload['queue_dispatch'] = [
                    'state' => 'pending',
                    'attempts' => (int) ($dispatchState['attempts'] ?? 1),
                    'last_attempt_at' => $dispatchState['last_attempt_at'] ?? now()->toIso8601String(),
                    'last_error_code' => 'QUEUE_DISPATCH_FAILED',
                ];
                $job->forceFill([
                    'payload' => $payload,
                    'error_message' => 'Queue delivery is pending recovery.',
                ])->save();
            });

            Log::warning('ML training queue dispatch failed; job remains recoverable.', [
                'training_job_id' => $trainingJobId,
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        }

        DB::transaction(function () use ($trainingJobId, $claim): void {
            $job = MlTrainingJob::query()->lockForUpdate()->find($trainingJobId);
            if (! $job) {
                return;
            }

            $payload = is_array($job->payload) ? $job->payload : [];
            if (($payload['queue_dispatch']['token'] ?? null) !== $claim['token']) {
                return;
            }

            $dispatchState = $payload['queue_dispatch'];
            $payload['queue_dispatch'] = [
                'state' => 'dispatched',
                'attempts' => (int) ($dispatchState['attempts'] ?? 1),
                'last_attempt_at' => $dispatchState['last_attempt_at'] ?? now()->toIso8601String(),
                'dispatched_at' => now()->toIso8601String(),
            ];
            $job->forceFill([
                'payload' => $payload,
            ])->save();
        });

        return true;
    }
}
