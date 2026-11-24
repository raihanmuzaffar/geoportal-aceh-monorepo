<?php

namespace App\Jobs;

use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Services\DatasetValidationService;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunEducationTrainingJob implements ShouldQueue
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
        $job = MlTrainingJob::query()
            ->with('trainingRequest.datasetVersion.dataset')
            ->findOrFail($this->trainingJobId);
        $request = $job->trainingRequest;
        $version = $request->datasetVersion;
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
        $request->update([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'status' => 'running',
        ]);

        try {
            $readResult = $validationService->readRows($version);
            $payload = [
                'job_uuid' => $job->job_uuid,
                'tahun' => (int) ($version->dataset->period_year ?? 2024),
                'rows' => array_map(
                    fn (array $row) => [
                        'kode_wilayah' => (string) $row['kode_wilayah'],
                        'nama_wilayah' => (string) $row['nama_wilayah'],
                        'jumlah_murid_sd' => (float) $row['jumlah_murid_sd'],
                        'jumlah_murid_smp' => (float) $row['jumlah_murid_smp'],
                        'jumlah_murid_sma' => (float) $row['jumlah_murid_sma'],
                    ],
                    $readResult['rows'],
                ),
            ];

            $trainingResult = $mlService->trainEducation($payload);
            $data = $trainingResult['data'];

            DB::transaction(function () use (
                $job,
                $request,
                $data,
                $version,
                $sector,
                $target,
            ): void {
                $model = MlModel::query()->firstOrCreate(
                    [
                        'sector_id' => $sector->id,
                        'target_id' => $target->id,
                        'task_type' => $target->task_type,
                        'name' => 'KMeans Distribusi Murid Pendidikan',
                    ],
                    [
                        'sector' => 'pendidikan',
                        'target' => 'student_distribution_cluster',
                        'status' => 'registered',
                        'metadata' => [
                            'features' => [
                                'jumlah_murid_sd',
                                'jumlah_murid_smp',
                                'jumlah_murid_sma',
                            ],
                        ],
                    ],
                );

                $candidate = MlModelVersion::query()->create([
                    'ml_model_id' => $model->id,
                    'dataset_version_id' => $version->id,
                    'sector_id' => $sector->id,
                    'target_id' => $target->id,
                    'task_type' => $target->task_type,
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
