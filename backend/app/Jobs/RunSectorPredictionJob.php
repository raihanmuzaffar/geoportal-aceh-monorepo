<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMlJobLifecycle;
use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Services\MlModelExecutionPolicy;
use App\Services\MlPipelineRegistry;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunSectorPredictionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, HandlesMlJobLifecycle;

    public int $tries = 3;
    public int $timeout = 300;

    public function __construct(
        private readonly int $predictionJobId,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('ml-prediction-job-'.$this->predictionJobId))->releaseAfter(15)->expireAfter(360)];
    }

    public function handle(
        MlService $mlService,
        MlPipelineRegistry $registry,
        ?MlModelExecutionPolicy $policy = null,
    ): void {
        $job = MlPredictionJob::query()->findOrFail($this->predictionJobId);
        $executionPolicy = $policy ?? app(MlModelExecutionPolicy::class);

        $job->update([
            'status' => 'running',
            'attempt' => $this->attempts(),
            'progress' => 10,
            'started_at' => $job->started_at ?? now(),
        ]);

        try {
            $sector = MlSector::query()->findOrFail($job->sector_id);
            $target = MlTarget::query()->findOrFail($job->target_id);
            $modelVersion = $executionPolicy->assertExecutableForPrediction(
                modelVersion: $job->modelVersion()->first(),
                expectedSectorId: (int) $sector->id,
                expectedTargetId: (int) $target->id,
                failureMessage: 'Prediction job membutuhkan versi model yang valid dan cocok dengan sektor serta target job.',
            );

            $payload = is_array($job->payload) ? $job->payload : [];
            if ($target->slug !== 'population_forecast') {
                $rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
                if ($rows === []) {
                    throw new \RuntimeException('Payload rows prediction job tidak boleh kosong.', 422);
                }
            }

            $result = $mlService->predictByTarget(
                $sector->slug,
                $target->slug,
                $payload,
                $modelVersion->version,
            );

            $mlData = is_array($result['data'] ?? null) ? $result['data'] : [];
            $toPersist = $registry->buildPredictionsFromResponse($job, $target->slug, $mlData);

            DB::transaction(function () use ($job, $toPersist, $mlData): void {
                MlPrediction::query()
                    ->where('prediction_job_id', $job->id)
                    ->delete();

                foreach ($toPersist as $row) {
                    MlPrediction::query()->create($row);
                }

                $job->update([
                    'status' => 'completed',
                    'progress' => 100,
                    'result' => [
                        'rows_processed' => count($toPersist),
                        'summary' => $mlData,
                    ],
                    'completed_at' => now(),
                    'error_message' => null,
                ]);
            });
        } catch (Throwable $exception) {
            $this->handlePredictionFailure($job, $exception);
        }
    }

    public function failed(Throwable $exception): void
    {
        $job = MlPredictionJob::query()->find($this->predictionJobId);
        if ($job) {
            $this->finalizePredictionFailure($job, $exception);
        }
    }
}
