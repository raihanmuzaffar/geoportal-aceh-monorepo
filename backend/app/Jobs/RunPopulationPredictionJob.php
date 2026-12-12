<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMlJobLifecycle;
use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Services\MlModelExecutionPolicy;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunPopulationPredictionJob implements ShouldQueue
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

    public function handle(MlService $mlService, ?MlModelExecutionPolicy $policy = null): void
    {
        $job = MlPredictionJob::query()->findOrFail($this->predictionJobId);
        $executionPolicy = $policy ?? app(MlModelExecutionPolicy::class);

        $job->update([
            'status' => 'running',
            'attempt' => $this->attempts(),
            'progress' => 10,
            'started_at' => $job->started_at ?? now(),
        ]);

        try {
            $modelVersion = $executionPolicy->assertExecutableForPrediction(
                modelVersion: $job->modelVersion()->first(),
                expectedSectorId: $job->sector_id !== null ? (int) $job->sector_id : null,
                expectedTargetId: $job->target_id !== null ? (int) $job->target_id : null,
                failureMessage: 'Prediction kependudukan membutuhkan versi model yang valid dan sesuai dengan sektor serta target pada job.',
            );

            $payload = $job->payload ?? [];
            $rows = is_array($payload['rows'] ?? null)
                ? $payload['rows']
                : [];

            if ($rows === []) {
                throw new \RuntimeException(
                    'Prediction kependudukan membutuhkan daftar wilayah atau payload baris.',
                    422,
                );
            }

            $predictions = [];

            foreach ($rows as $index => $row) {
                $result = $mlService->clusterPopulation([
                    'jumlah_penduduk' => (float) $row['jumlah_penduduk'],
                    'kepadatan_penduduk_per_km2' => (float) $row['kepadatan_penduduk_per_km2'],
                    'laju_pertumbuhan_penduduk_persen' => (float) $row['laju_pertumbuhan_penduduk_persen'],
                ], $modelVersion->version);

                $predictions[] = [
                    'prediction_job_id' => $job->id,
                    'model_version_id' => $job->model_version_id,
                    'dataset_version_id' => $job->dataset_version_id,
                    'sector_id' => $job->sector_id,
                    'target_id' => $job->target_id,
                    'task_type' => $job->task_type,
                    'region_code' => (string) ($row['kode_wilayah'] ?? ''),
                    'region_name' => (string) ($row['nama_wilayah'] ?? ''),
                    'period' => $job->period,
                    'prediction_type' => 'kependudukan_cluster',
                    'output' => [
                        'cluster_id' => (int) $result['data']['cluster_id'],
                        'cluster_name' => $result['data']['cluster_name'] ?? null,
                        'interpretation_label' => $result['data']['interpretation_label'] ?? ($result['data']['cluster_name'] ?? null),
                        'centroid_distance' => $result['data']['centroid_distance'] ?? null,
                    ],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $job->update([
                    'progress' => min(
                        90,
                        10 + (int) round((($index + 1) / max(count($rows), 1)) * 80),
                    ),
                ]);
            }

            DB::transaction(function () use ($job, $predictions): void {
                MlPrediction::query()
                    ->where('prediction_job_id', $job->id)
                    ->delete();

                foreach ($predictions as $prediction) {
                    unset(
                        $prediction['created_at'],
                        $prediction['updated_at'],
                    );

                    MlPrediction::query()->create($prediction);
                }

                $job->update([
                    'status' => 'completed',
                    'progress' => 100,
                    'result' => [
                        'rows_processed' => count($predictions),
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
