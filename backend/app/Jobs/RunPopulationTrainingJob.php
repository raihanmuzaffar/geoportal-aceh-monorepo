<?php

namespace App\Jobs;

use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlTrainingJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Services\DatasetValidationService;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunPopulationTrainingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 600;

    public function __construct(
        private readonly int $trainingJobId,
    ) {}

    public function handle(
        MlService $mlService,
        DatasetValidationService $validationService,
    ): void {
        $job = MlTrainingJob::query()->with('trainingRequest.datasetVersion.dataset')->findOrFail(
            $this->trainingJobId,
        );
        $request = $job->trainingRequest;
        $version = $request->datasetVersion;

        $job->update([
            'status' => 'running',
            'attempt' => $this->attempts(),
            'progress' => 10,
            'started_at' => $job->started_at ?? now(),
        ]);
        $request->update(['status' => 'running']);

        try {
            $readResult = $validationService->readRows($version);
            $payload = [
                'job_uuid' => $job->job_uuid,
                'tahun' => (int) ($version->dataset->period_year ?? 2024),
                'rows' => $readResult['rows'],
            ];

            $trainingResult = $mlService->trainPopulation($payload);
            $data = $trainingResult['data'];

            DB::transaction(function () use ($job, $request, $data): void {
                $sector = MlSector::query()->where('slug', 'kependudukan')->first();
                $target = $sector
                    ? MlTarget::query()
                        ->where('sector_id', $sector->id)
                        ->where('slug', 'population_cluster')
                        ->first()
                    : null;

                $model = MlModel::query()->firstOrCreate(
                    [
                        'sector_id' => $sector?->id,
                        'target_id' => $target?->id,
                        'task_type' => $target?->task_type,
                        'name' => 'KMeans Kependudukan',
                    ],
                    [
                        'sector' => 'kependudukan',
                        'target' => 'population_cluster',
                        'status' => 'registered',
                        'metadata' => [
                            'features' => [
                                'jumlah_penduduk',
                                'kepadatan_penduduk_per_km2',
                                'laju_pertumbuhan_penduduk_persen',
                            ],
                        ],
                    ],
                );

                $candidate = MlModelVersion::query()->create([
                    'ml_model_id' => $model->id,
                    'dataset_version_id' => $request->dataset_version_id,
                    'sector_id' => $sector?->id,
                    'target_id' => $target?->id,
                    'task_type' => $target?->task_type,
                    'version' => $data['candidate_id'],
                    'disk' => 'private',
                    'artifact_path' => $data['artifact_path'],
                    'checksum' => $data['checksum'],
                    'framework' => $data['framework'],
                    'parameters' => $data['parameters'],
                    'metrics' => $data['metrics'],
                    'status' => 'candidate',
                    'is_active' => false,
                    'created_by' => $request->requested_by,
                ]);

                $job->update([
                    'candidate_model_version_id' => $candidate->id,
                    'status' => 'completed',
                    'progress' => 100,
                    'result' => $data,
                    'completed_at' => now(),
                    'error_message' => null,
                ]);

                $request->update([
                    'status' => 'completed',
                    'decided_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            $job->update([
                'status' => 'failed',
                'progress' => 100,
                'error_message' => $exception->getMessage(),
                'completed_at' => now(),
            ]);
            $request->update([
                'status' => 'failed',
                'decided_at' => now(),
            ]);

            throw $exception;
        }
    }
}
