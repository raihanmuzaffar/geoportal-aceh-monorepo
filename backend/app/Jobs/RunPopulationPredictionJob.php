<?php

namespace App\Jobs;

use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunPopulationPredictionJob implements ShouldQueue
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
        $modelVersion = $job->modelVersion()->first();

        if (! $modelVersion
            || ! $modelVersion->is_active
            || ($modelVersion->sector_id !== null
                && (int) $modelVersion->sector_id !== (int) ($job->sector_id ?? 0))) {
            throw new \RuntimeException(
                'Prediction kependudukan membutuhkan model aktif yang cocok dengan sektor.',
            );
        }

        $job->update([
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
                    'Prediction kependudukan membutuhkan daftar wilayah atau payload baris.',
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
            $job->update([
                'status' => 'failed',
                'error_message' => $exception->getMessage(),
                'completed_at' => now(),
            ]);

            throw $exception;
        }
    }
}
