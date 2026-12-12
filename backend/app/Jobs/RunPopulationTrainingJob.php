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
use App\Services\MlPipelineRegistry;
use App\Services\MlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunPopulationTrainingJob implements ShouldBeUnique, ShouldQueue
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
        ?MlPipelineRegistry $registry = null,
    ): void {
        $pipelineRegistry = $registry ?? app(MlPipelineRegistry::class);
        $job = MlTrainingJob::query()->with('trainingRequest.datasetVersion.dataset')->findOrFail(
            $this->trainingJobId,
        );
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

        $sector = MlSector::query()->where('slug', 'kependudukan')->first();
        $target = $sector
            ? MlTarget::query()
                ->where('sector_id', $sector->id)
                ->where('slug', 'population_cluster')
                ->first()
            : null;
        if (! $sector || ! $target) {
            $this->handleTrainingFailure(
                $job,
                new \RuntimeException('Target population_cluster tidak terdaftar pada registry Laravel.', 422),
            );

            return;
        }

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
            'progress' => 15,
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
            $readResult = $validationService->normalizeRowsForVersion($version, 'population_cluster');
            if ($readResult['rows'] === []) {
                throw new \RuntimeException('Dataset training kependudukan tidak memiliki baris data.', 422);
            }

            $this->advanceTrainingStage(
                $job,
                MlTrainingJob::STAGE_PREPROCESSING,
                'running',
                32,
                [
                    'dataset_checksum' => $verifiedChecksum,
                    'preprocessing_summary' => [
                        'rows_normalized' => count($readResult['rows']),
                        'columns' => count($readResult['headers'] ?? []),
                        'target_slug' => 'population_cluster',
                    ],
                ],
                'Normalisasi '.count($readResult['rows']).' baris dataset population_cluster selesai.',
            );

            if ($this->abortIfTrainingCancelled($job)) {
                return;
            }

            $target->setRelation('sector', $sector);
            $payload = $pipelineRegistry->buildTrainingPayload(
                $job,
                $request,
                $target,
                $version,
                $verifiedChecksum,
                $readResult['rows'],
                ['tahun' => (int) ($version->dataset->period_year ?? 2024)],
            );

            $this->advanceTrainingStage($job, MlTrainingJob::STAGE_RUNNING, 'running', 45, [
                'dataset_checksum' => $verifiedChecksum,
            ]);

            $trainingResult = $mlService->trainPopulation(
                $payload,
                $this->trainingRequestTimeout($this->timeout),
            );
            $data = $mlService->verifyTrainingCandidate(
                $trainingResult,
                'kependudukan',
                'population_cluster',
                $job,
                $version,
                $verifiedChecksum,
            );

            if ($this->abortIfTrainingCancelled($job)) {
                return;
            }

            $this->advanceTrainingStage($job, MlTrainingJob::STAGE_EVALUATING, 'running', 85);

            DB::transaction(function () use ($job, $request, $data, $verifiedChecksum, $version, $pipelineRegistry, $sector, $target): void {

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

                $storedParams = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];
                $storedParams['dataset_checksum'] = $verifiedChecksum;

                $governance = app(MlModelGovernanceService::class);
                $pipelineVersion = (string) ($data['pipeline_version'] ?? MlPipelineRegistry::PIPELINE_VERSION);
                $algorithmName = (string) ($data['artifact_metadata']['algorithm'] ?? 'K-Means');
                $provenance = $governance->buildProvenanceSnapshot(
                    $version,
                    $request,
                    $job,
                    $verifiedChecksum,
                    $data,
                    $pipelineVersion,
                    $algorithmName,
                );

                $candidateAttributes = [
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
                    'parameters' => $storedParams,
                    'metrics' => $data['metrics'],
                    'status' => 'candidate',
                    'is_active' => false,
                    'created_by' => $request->requested_by,
                ];
                if (MlModelGovernanceService::hasModelVersionColumn('training_job_id')) {
                    $candidateAttributes['training_job_id'] = $job->id;
                }
                if (MlModelGovernanceService::hasModelVersionColumn('pipeline_version')) {
                    $candidateAttributes['pipeline_version'] = $pipelineVersion;
                }
                if (MlModelGovernanceService::hasModelVersionColumn('algorithm')) {
                    $candidateAttributes['algorithm'] = $algorithmName;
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
                        'pipeline_version' => $pipelineVersion,
                        'algorithm' => $algorithmName,
                    ],
                ]);

                $freshJob = $job->fresh();
                $payloadState = is_array($freshJob?->payload) ? $freshJob->payload : (is_array($job->payload) ? $job->payload : []);
                $payloadState['stage'] = MlTrainingJob::STAGE_COMPLETED;
                $payloadState['dataset_checksum'] = $verifiedChecksum;
                $payloadState['artifact_checksum'] = $data['checksum'];
                $payloadState = $this->appendTrainingLogEntry(
                    $payloadState,
                    MlTrainingJob::STAGE_COMPLETED,
                    'info',
                    "Training selesai. Kandidat model #{$candidate->id} ({$candidate->version}) siap dievaluasi.",
                );

                $resultPayload = $target
                    ? $pipelineRegistry->normalizeTrainingResult($data, $job, $target, $version, $verifiedChecksum)
                    : array_merge($data, ['dataset_checksum' => $verifiedChecksum]);

                $job->update([
                    'candidate_model_version_id' => $candidate->id,
                    'status' => 'completed',
                    'progress' => 100,
                    'payload' => $payloadState,
                    'result' => $resultPayload,
                    'completed_at' => now(),
                    'error_message' => null,
                ]);

                $request->update([
                    'status' => 'completed',
                    'decided_at' => now(),
                ]);

                AuditLog::query()->create([
                    'actor_id' => $request->requested_by,
                    'action' => 'training.completed',
                    'auditable_type' => MlTrainingJob::class,
                    'auditable_id' => $job->id,
                    'changes' => [
                        'job_uuid' => $job->job_uuid,
                        'candidate_model_version_id' => $candidate->id,
                        'artifact_checksum' => $data['checksum'],
                        'dataset_checksum' => $verifiedChecksum,
                    ],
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
