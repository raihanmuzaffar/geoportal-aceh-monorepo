<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMlJobLifecycle;
use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Services\DatasetGovernanceService;
use App\Services\DatasetValidationService;
use App\Services\MlModelGovernanceService;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunEducationTrainingJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, HandlesMlJobLifecycle, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    public int $uniqueFor = 720;

    public function __construct(
        private readonly int $trainingJobId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->trainingJobId;
    }

    public function middleware(): array
    {
        return $this->trainingQueueMiddleware($this->trainingJobId);
    }

    public function handle(
        MlService $mlService,
        DatasetValidationService $validationService,
        DatasetGovernanceService $governanceService,
    ): void {
        $job = MlTrainingJob::query()
            ->with('trainingRequest.datasetVersion.dataset')
            ->findOrFail($this->trainingJobId);
        if (! $this->claimTrainingJob($job)) {
            return;
        }
        $request = $job->trainingRequest;
        if (! $request) {
            $this->handleTrainingFailure($job, new \RuntimeException('Training request untuk job ini tidak ditemukan.', 422));

            return;
        }
        $version = $request->datasetVersion;
        if (! $version) {
            $this->handleTrainingFailure($job, new \RuntimeException('Dataset version untuk training request tidak ditemukan.', 422));

            return;
        }
        $sector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $target = MlTarget::query()
            ->where('sector_id', $sector->id)
            ->where('slug', 'student_distribution_cluster')
            ->firstOrFail();

        if ($this->abortIfTrainingCancelled($job)) {
            return;
        }

        try {
            $this->verifyTrainingJobScope($job, $request, $version, $sector, $target);
        } catch (Throwable $exception) {
            $this->handleTrainingFailure($job, $exception);

            return;
        }

        $job->update([
            'status' => 'running',
            'attempt' => $this->attempts(),
            'progress' => 10,
            'started_at' => $job->started_at ?? now(),
        ]);
        $this->advanceTrainingStage($job, MlTrainingJob::STAGE_VALIDATING, 'running', 20);
        $request->update(['status' => 'running']);

        try {
            $verifiedChecksum = $this->verifyDatasetBeforeTraining(
                $version,
                $governanceService,
                $validationService,
            );
            $readResult = $validationService->normalizeRowsForVersion($version, 'student_distribution_cluster');
            if ($readResult['rows'] === []) {
                throw new \RuntimeException('Dataset training pendidikan tidak memiliki baris data.', 422);
            }
            $this->advanceTrainingStage(
                $job,
                MlTrainingJob::STAGE_PREPROCESSING,
                'running',
                35,
                ['preprocessing_summary' => ['rows_normalized' => count($readResult['rows']), 'target_slug' => 'student_distribution_cluster']],
            );
            $requestParams = is_array($request->parameters) ? $request->parameters : [];
            $selectedFeatures = is_array($requestParams['features'] ?? null)
                ? $requestParams['features']
                : ['jumlah_murid_sd', 'jumlah_murid_smp', 'jumlah_murid_sma'];

            $payload = [
                'job_uuid' => $job->job_uuid,
                'tahun' => (int) ($version->dataset->period_year ?? 2024),
                'rows' => array_map(
                    function (array $row, int|string $idx) use ($selectedFeatures) {
                        $item = [
                            'kode_wilayah' => (string) ($row['kode_wilayah'] ?? ''),
                            'nama_wilayah' => (string) ($row['nama_wilayah'] ?? ''),
                            'jumlah_murid_sd' => (float) $row['jumlah_murid_sd'],
                            'jumlah_murid_smp' => (float) $row['jumlah_murid_smp'],
                            'jumlah_murid_sma' => (float) $row['jumlah_murid_sma'],
                        ];
                        foreach ($selectedFeatures as $feature) {
                            if (! array_key_exists($feature, $item)) {
                                if (! array_key_exists($feature, $row) || $row[$feature] === null || ! is_numeric($row[$feature])) {
                                    throw new \RuntimeException(
                                        "Kolom fitur pendidikan '{$feature}' kosong atau tidak valid pada baris ".((int) $idx + 2).'.',
                                        422,
                                    );
                                }
                                $item[$feature] = (float) $row[$feature];
                            }
                        }

                        return $item;
                    },
                    $readResult['rows'],
                    array_keys($readResult['rows']),
                ),
            ];
            if (isset($requestParams['n_clusters'])) {
                $payload['n_clusters'] = (int) $requestParams['n_clusters'];
            }
            if (isset($requestParams['features'])) {
                $payload['features'] = $selectedFeatures;
            }

            $this->advanceTrainingStage($job, MlTrainingJob::STAGE_RUNNING, 'running', 50);
            $trainingResult = $mlService->trainEducation(
                $payload,
                $this->trainingRequestTimeout($this->timeout),
            );
            $data = $trainingResult['data'];
            $this->advanceTrainingStage($job, MlTrainingJob::STAGE_EVALUATING, 'running', 85);

            DB::transaction(function () use (
                $job,
                $request,
                $data,
                $version,
                $sector,
                $target,
                $verifiedChecksum,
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

                $governance = app(MlModelGovernanceService::class);
                $provenance = $governance->buildProvenanceSnapshot(
                    $version,
                    $request,
                    $job,
                    $verifiedChecksum,
                    $data,
                    '2.0.0-legacy',
                    'K-Means',
                );

                $candidateAttributes = [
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
                ];
                if (MlModelGovernanceService::hasModelVersionColumn('training_job_id')) {
                    $candidateAttributes['training_job_id'] = $job->id;
                }
                if (MlModelGovernanceService::hasModelVersionColumn('pipeline_version')) {
                    $candidateAttributes['pipeline_version'] = '2.0.0-legacy';
                }
                if (MlModelGovernanceService::hasModelVersionColumn('algorithm')) {
                    $candidateAttributes['algorithm'] = 'K-Means';
                }
                if (MlModelGovernanceService::hasModelVersionColumn('provenance')) {
                    $candidateAttributes['provenance'] = $provenance;
                }

                $candidate = MlModelVersion::query()->create($candidateAttributes);

                AuditLog::query()->create([
                    'actor_id' => $request->requested_by,
                    'action' => 'model.candidate_created',
                    'auditable_type' => MlModelVersion::class,
                    'auditable_id' => $candidate->id,
                    'changes' => [
                        'new_state' => 'candidate',
                        'training_job_id' => $job->id,
                        'dataset_version_id' => $version->id,
                        'artifact_checksum' => $data['checksum'],
                        'pipeline_version' => '2.0.0-legacy',
                        'algorithm' => 'K-Means',
                    ],
                ]);

                $freshJob = $job->fresh();
                $payloadState = is_array($freshJob?->payload) ? $freshJob->payload : (is_array($job->payload) ? $job->payload : []);
                $payloadState['stage'] = MlTrainingJob::STAGE_COMPLETED;
                $payloadState = $this->appendTrainingLogEntry(
                    $payloadState,
                    MlTrainingJob::STAGE_COMPLETED,
                    'info',
                    "Training selesai. Kandidat model #{$candidate->id} ({$candidate->version}) siap dievaluasi.",
                );

                $job->update([
                    'candidate_model_version_id' => $candidate->id,
                    'status' => 'completed',
                    'progress' => 100,
                    'payload' => $payloadState,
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
            $this->handleTrainingFailure($job, $exception);
        }
    }

    public function failed(Throwable $exception): void
    {
        $job = MlTrainingJob::query()->with('trainingRequest')->find($this->trainingJobId);
        if ($job) {
            $this->finalizeTrainingFailure($job, $exception);
        }
    }
}
