<?php

namespace App\Jobs;

use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunEducationPredictionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 300;

    public function __construct(
        private readonly int $predictionJobId,
    ) {}

    public function handle(MlService $mlService): void
    {
        $job = MlPredictionJob::query()->findOrFail($this->predictionJobId);
        $sector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $target = MlTarget::query()
            ->where('sector_id', $sector->id)
            ->where('slug', 'student_distribution_cluster')
            ->firstOrFail();
        $modelVersion = $job->modelVersion()->first();

        if (! $modelVersion
            || ! $modelVersion->is_active
            || (int) $modelVersion->sector_id !== (int) $sector->id
            || (int) $modelVersion->target_id !== (int) $target->id
            || $modelVersion->task_type !== $target->task_type) {
            throw new \RuntimeException(
                'Prediction pendidikan membutuhkan model aktif yang cocok dengan sektor, target, dan task.',
            );
        }

        $job->update([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'status' => 'running',
            'attempt' => $this->attempts(),
            'progress' => 10,
            'started_at' => $job->started_at ?? now(),
        ]);

        try {
            $payload = $job->payload ?? [];
            $rows = is_array($payload['rows'] ?? null)
                ? $payload['rows']
                : [];

            if ($rows === []) {
                throw new \RuntimeException(
                    'Prediction pendidikan membutuhkan daftar wilayah dan jumlah murid.',
                );
            }

            $predictions = [];

            foreach ($rows as $index => $row) {
                $result = $mlService->clusterEducation([
                    'kode_wilayah' => (string) $row['kode_wilayah'],
                    'nama_wilayah' => (string) $row['nama_wilayah'],
                    'jumlah_murid_sd' => (float) $row['jumlah_murid_sd'],
                    'jumlah_murid_smp' => (float) $row['jumlah_murid_smp'],
                    'jumlah_murid_sma' => (float) $row['jumlah_murid_sma'],
                ], $modelVersion->version);

                $predictions[] = [
                    'prediction_job_id' => $job->id,
                    'dataset_version_id' => $job->dataset_version_id,
                    'sector_id' => $sector->id,
                    'target_id' => $target->id,
                    'task_type' => $target->task_type,
                    'model_version_id' => $job->model_version_id,
                    'region_code' => (string) $row['kode_wilayah'],
                    'region_name' => (string) $row['nama_wilayah'],
                    'period' => $job->period,
                    'prediction_type' => 'student_distribution_cluster',
                    'output' => [
                        'cluster_id' => (int) $result['data']['cluster_id'],
                        'cluster_name' => $result['data']['cluster_name'],
                        'centroid_distance' => $result['data']['centroid_distance'],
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
                    'result' => ['rows_processed' => count($predictions)],
                    'completed_at' => now(),
                    'error_message' => null,
                ]);
            });
        } catch (Throwable $exception) {
            $job->update([
                'status' => 'failed',
                'error_message' => $exception->getMessage(),
                'completed_at' => now(),
            ]);

            throw $exception;
        }
    }
}
