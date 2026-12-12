<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMlJobLifecycle;
use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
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

class RunEducationPredictionJob implements ShouldQueue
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
        $sector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $target = MlTarget::query()
            ->where('sector_id', $sector->id)
            ->where('slug', 'student_distribution_cluster')
            ->firstOrFail();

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
            $modelVersion = $executionPolicy->assertExecutableForPrediction(
                modelVersion: $job->modelVersion()->first(),
                expectedSectorId: (int) $sector->id,
                expectedTargetId: (int) $target->id,
                expectedTaskType: (string) $target->task_type,
                failureMessage: 'Prediction pendidikan membutuhkan versi model yang valid dan cocok dengan sektor, target, dan task pada job.',
            );

            $payload = $job->payload ?? [];
            $rows = is_array($payload['rows'] ?? null)
                ? $payload['rows']
                : [];

            if ($rows === []) {
                throw new \RuntimeException(
                    'Prediction pendidikan membutuhkan daftar wilayah dan jumlah murid.',
                    422,
                );
            }

            $predictions = [];

            foreach ($rows as $index => $row) {
                $kodeWilayah = trim((string) ($row['kode_wilayah'] ?? ''));
                $namaWilayah = trim((string) ($row['nama_wilayah'] ?? ''));
                if ($kodeWilayah === '' || $namaWilayah === '') {
                    throw new \RuntimeException(
                        "Baris {$index} pada prediction pendidikan tidak memiliki kode_wilayah atau nama_wilayah yang valid.",
                        422,
                    );
                }

                $clusterPayload = [
                    'kode_wilayah' => $kodeWilayah,
                    'nama_wilayah' => $namaWilayah,
                    'jumlah_murid_sd' => (float) $row['jumlah_murid_sd'],
                    'jumlah_murid_smp' => (float) $row['jumlah_murid_smp'],
                    'jumlah_murid_sma' => (float) $row['jumlah_murid_sma'],
                ];
                foreach (['jumlah_sekolah_sd', 'jumlah_sekolah_smp', 'jumlah_sekolah_sma', 'jumlah_guru', 'rasio_murid_guru'] as $optionalField) {
                    if (isset($row[$optionalField]) && is_numeric($row[$optionalField])) {
                        $clusterPayload[$optionalField] = (float) $row[$optionalField];
                    }
                }

                $result = $mlService->clusterEducation($clusterPayload, $modelVersion->version);

                $predictions[] = [
                    'prediction_job_id' => $job->id,
                    'dataset_version_id' => $job->dataset_version_id,
                    'sector_id' => $sector->id,
                    'target_id' => $target->id,
                    'task_type' => $target->task_type,
                    'model_version_id' => $job->model_version_id,
                    'region_code' => $kodeWilayah,
                    'region_name' => $namaWilayah,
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
