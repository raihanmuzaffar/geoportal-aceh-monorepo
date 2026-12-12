<?php

namespace App\Services;

use App\Models\Dataset;
use App\Models\DatasetAcquisition;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class MlReadinessService
{
    public const STATUS_READY = 'READY';

    public const STATUS_DEGRADED = 'DEGRADED';

    public const STATUS_INSUFFICIENT_DATA = 'INSUFFICIENT_DATA';

    public const STATUS_NO_DATA = 'NO_DATA';

    public const STATUS_MODEL_NOT_AVAILABLE = 'MODEL_NOT_AVAILABLE';

    public const STATUS_MODEL_INACTIVE = 'MODEL_INACTIVE';

    public const STATUS_INVALID_DATA = 'INVALID_DATA';

    public const STATUS_INCOMPATIBLE_MODEL = 'INCOMPATIBLE_MODEL';

    public function __construct(
        private readonly MlPipelineRegistry $registry,
        private readonly ?DatasetGovernanceService $governanceService = null,
        private readonly ?MlModelExecutionPolicy $executionPolicy = null,
        private readonly ?AnnualSectorMetricService $annualMetrics = null,
    ) {}

    private function governance(): DatasetGovernanceService
    {
        return $this->governanceService ?? new DatasetGovernanceService;
    }

    private function executionPolicy(): MlModelExecutionPolicy
    {
        return $this->executionPolicy ?? new MlModelExecutionPolicy;
    }

    /**
     * Evaluate training, inference, and deployment readiness per target strictly from DB governance
     * and FastAPI readiness without auto-promoting raw disk artifacts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function evaluateAllTargets(bool $includeDeprecated = true): array
    {
        $fastApiReadiness = $this->fetchFastApiReadiness();
        $fastapiTargets = $fastApiReadiness['targets'];
        $fastapiTargetCapabilities = $fastApiReadiness['target_capabilities'];
        $sectors = MlSector::query()->with('targets')->orderBy('id')->get();
        $datasets = Dataset::query()->with(['versions.validations'])->get();
        $models = MlModel::query()->with(['versions' => fn ($q) => $q->latest('id')])->get();
        $pendingApprovals = MlModelApproval::query()
            ->where('status', 'pending')
            ->with('modelVersion')
            ->get();
        $acquisitionsByVersion = Schema::hasTable('dataset_acquisitions')
            ? DatasetAcquisition::query()->latest('id')->get()->keyBy('dataset_version_id')
            : collect();
        $annualBySector = collect();

        $results = [];

        foreach ($sectors as $sector) {
            foreach ($sector->targets as $target) {
                $pipeline = $this->registry->get($sector->slug, $target->slug);
                $isDeprecated = strtolower((string) $target->status) === 'deprecated'
                    || ! empty($pipeline['legacy'])
                    || ! empty($target->metadata['deprecated']);
                if (! $includeDeprecated && $isDeprecated) {
                    continue;
                }
                $sectorDatasets = $datasets->where('category', $sector->slug);
                $matchingVersions = $sectorDatasets->flatMap(function (Dataset $dataset) use ($target, $sector) {
                    return $dataset->versions->filter(function (DatasetVersion $v) use ($dataset, $target, $sector) {
                        $vTarget = $v->target_id ? null : ($v->metadata['target_slug'] ?? $dataset->metadata['target_slug'] ?? null);
                        if ($v->target_id) {
                            return (int) $v->target_id === (int) $target->id;
                        }
                        if (is_string($vTarget) && $vTarget !== '') {
                            return $vTarget === $target->slug;
                        }

                        return $this->registry->defaultTargetForSector($sector->slug) === $target->slug;
                    });
                });

                $governance = $this->governance();
                $validatedVersions = $matchingVersions->filter(function (DatasetVersion $v): bool {
                    $latest = $v->validations->sortByDesc('id')->first();

                    return $v->status === 'validated'
                        || $v->status === 'approved'
                        || $v->status === 'imported'
                        || ($latest !== null && $latest->status === 'passed');
                });
                $approvedVersions = $matchingVersions->filter(
                    fn (DatasetVersion $v): bool => $governance->evaluateTrainingEligibility($v)['eligible'],
                );
                $failedVersions = $matchingVersions->filter(function (DatasetVersion $v): bool {
                    $latest = $v->validations->sortByDesc('id')->first();

                    return $latest !== null && $latest->status === 'failed';
                });

                $minRows = (int) ($pipeline['min_rows'] ?? 1);
                $maxValidRows = $approvedVersions->map(function (DatasetVersion $v): int {
                    $latest = $v->validations->sortByDesc('id')->first();

                    return (int) ($latest?->checked_rows ?? $v->row_count ?? 0);
                })->max() ?? 0;

                // 1. Training Readiness (requires validated + quality-passed + APPROVED + sourced dataset)
                $trainingReasons = [];
                $trainingReady = false;
                if ($matchingVersions->isEmpty()) {
                    $trainingStatus = self::STATUS_NO_DATA;
                    $trainingReasons[] = 'Belum ada dataset yang diunggah untuk target ini.';
                } elseif ($approvedVersions->isEmpty()) {
                    if ($failedVersions->isNotEmpty() && $validatedVersions->isEmpty()) {
                        $trainingStatus = self::STATUS_INVALID_DATA;
                        $trainingReasons[] = 'Dataset tersedia tetapi gagal validasi skema/kualitas atau kekurangan kolom fitur/label.';
                    } elseif ($validatedVersions->isNotEmpty()) {
                        $trainingStatus = DatasetGovernanceService::STATUS_NEEDS_REVIEW;
                        $trainingReasons[] = 'Dataset lolos validasi teknis, menunggu persetujuan (APPROVED) Admin ML dan kelengkapan sumber resmi.';
                    } else {
                        $trainingStatus = self::STATUS_INSUFFICIENT_DATA;
                        $trainingReasons[] = 'Dataset belum divalidasi.';
                    }
                } elseif ($maxValidRows < $minRows) {
                    $trainingStatus = self::STATUS_INSUFFICIENT_DATA;
                    $trainingReasons[] = "Jumlah observasi tervalidasi ({$maxValidRows}) di bawah batas minimum {$minRows} baris.";
                } else {
                    $trainingStatus = self::STATUS_READY;
                    $trainingReady = true;
                }

                $fastApiCap = $fastapiTargetCapabilities[$target->slug] ?? null;
                $runtimeTrainingCap = is_array($fastApiCap) ? ($fastApiCap['training'] ?? null) : null;
                $runtimeDependencyAvailable = is_array($fastApiCap) ? ($fastApiCap['dependency_available'] ?? null) : null;
                $runtimeTrainingReasons = is_array($fastApiCap['training_reasons'] ?? null)
                    ? array_values(array_filter($fastApiCap['training_reasons'], 'is_string'))
                    : [];
                if ($trainingReady && $runtimeTrainingCap === false) {
                    $trainingReady = false;
                    $trainingStatus = self::STATUS_DEGRADED;
                    $trainingReasons = array_values(array_unique(array_merge(
                        $trainingReasons,
                        $runtimeTrainingReasons !== []
                            ? $runtimeTrainingReasons
                            : ['Runtime ML Service melaporkan endpoint atau dependency training target ini belum siap.'],
                    )));
                }

                // 2. Registry & Model State
                $modelRecord = $models->first(
                    fn (MlModel $m) => $m->sector === $sector->slug && $m->target === $target->slug,
                );
                $versions = $modelRecord?->versions ?? collect();
                $activeVersion = $versions->first(
                    fn (MlModelVersion $v): bool => $v->is_active && $v->status === MlModelVersion::STATUS_ACTIVE,
                );
                $candidateVersion = $versions->firstWhere('status', 'candidate');
                $hasPendingApproval = $modelRecord
                    ? $pendingApprovals->contains(fn (MlModelApproval $a) => (int) $a->modelVersion?->ml_model_id === (int) $modelRecord->id)
                    : false;

                $fastapiTargetState = $fastapiTargets[$target->slug] ?? 'unavailable';
                $runtimeInferenceReason = is_array($fastApiCap) && is_string($fastApiCap['inference_reason'] ?? null)
                    ? $fastApiCap['inference_reason']
                    : null;

                // Check model compatibility (checksum + task/target match + MlModelExecutionPolicy)
                $modelCompatible = true;
                $policyError = null;
                if ($activeVersion) {
                    $metaTarget = $activeVersion->target_id ? (int) $activeVersion->target_id === (int) $target->id : true;
                    $hasChecksum = is_string($activeVersion->checksum) && strlen($activeVersion->checksum) === 64;
                    $hasArtifact = is_string($activeVersion->artifact_path) && trim($activeVersion->artifact_path) !== '';
                    try {
                        $this->executionPolicy()->assertExecutableForPrediction(
                            $activeVersion,
                            (int) $sector->id,
                            (int) $target->id,
                            (string) $target->task_type,
                        );
                        $policyPassed = true;
                    } catch (\RuntimeException $exception) {
                        $policyPassed = false;
                        $policyError = $exception->getMessage();
                    }
                    $modelCompatible = $metaTarget && $hasChecksum && $hasArtifact && $policyPassed;
                }

                // 3. Inference Readiness
                $inferenceReasons = [];
                $inferenceReady = false;
                if (! $activeVersion) {
                    if ($candidateVersion || $hasPendingApproval) {
                        $inferenceStatus = self::STATUS_MODEL_INACTIVE;
                        $inferenceReasons[] = 'Model kandidat sudah terlatih tetapi belum diaktifkan di governance registry.';
                    } elseif ($fastapiTargetState === 'available') {
                        $inferenceStatus = self::STATUS_DEGRADED;
                        $inferenceReasons[] = 'Artefak disk ML Service tersedia tetapi belum melewati aktivasi governance DB.';
                    } else {
                        $inferenceStatus = self::STATUS_MODEL_NOT_AVAILABLE;
                        $inferenceReasons[] = 'Belum ada versi model aktif untuk inferensi target ini.';
                    }
                } elseif (! $modelCompatible) {
                    $inferenceStatus = self::STATUS_INCOMPATIBLE_MODEL;
                    $inferenceReasons[] = $policyError ?: 'Metadata, checksum SHA-256, atau target versi model aktif tidak valid/tidak kompatibel.';
                } elseif ($fastapiTargetState !== 'available') {
                    $inferenceStatus = self::STATUS_DEGRADED;
                    $inferenceReasons[] = $runtimeInferenceReason
                        ?: 'Model aktif tercatat di DB, namun runtime ML Service belum melaporkan target ini available.';
                } else {
                    $inferenceStatus = self::STATUS_READY;
                    $inferenceReady = true;
                }

                // 4. Overall Per-Target Status
                if ($inferenceReady && $trainingReady) {
                    $overallStatus = self::STATUS_READY;
                } elseif ($inferenceStatus === self::STATUS_INCOMPATIBLE_MODEL) {
                    $overallStatus = self::STATUS_INCOMPATIBLE_MODEL;
                } elseif ($trainingStatus === self::STATUS_INVALID_DATA && ! $activeVersion) {
                    $overallStatus = self::STATUS_INVALID_DATA;
                } elseif ($inferenceStatus === self::STATUS_DEGRADED || ($inferenceReady && ! $trainingReady)) {
                    $overallStatus = self::STATUS_DEGRADED;
                } elseif ($inferenceStatus === self::STATUS_MODEL_INACTIVE) {
                    $overallStatus = self::STATUS_MODEL_INACTIVE;
                } elseif ($trainingStatus === self::STATUS_NO_DATA) {
                    $overallStatus = self::STATUS_NO_DATA;
                } elseif ($trainingStatus === self::STATUS_INSUFFICIENT_DATA || $trainingStatus === DatasetGovernanceService::STATUS_NEEDS_REVIEW) {
                    $overallStatus = self::STATUS_INSUFFICIENT_DATA;
                } else {
                    $overallStatus = self::STATUS_MODEL_NOT_AVAILABLE;
                }

                $reasons = array_values(array_unique(array_merge($trainingReasons, $inferenceReasons)));
                $eligibilityStatus = $governance->resolveTargetEligibilityStatus(
                    $matchingVersions,
                    $validatedVersions,
                    $approvedVersions,
                    $failedVersions,
                    $maxValidRows,
                    $minRows,
                );

                $latestVersion = $matchingVersions->sortByDesc('id')->first();
                /** @var DatasetValidationResult|null $latestValidation */
                $latestValidation = $latestVersion?->validations->sortByDesc('id')->first();
                $latestAcquisition = $latestVersion ? $acquisitionsByVersion->get($latestVersion->id) : null;
                $annual = $annualBySector->get($sector->slug);
                if ($annual === null && $this->annualMetrics !== null) {
                    $annual = $this->annualMetrics->evaluateMlReadiness($sector->slug);
                    $annualBySector->put($sector->slug, $annual);
                }
                $annualFeatureSummary = is_array($annual['feature_summary'] ?? null) ? $annual['feature_summary'] : [];
                $annualBlockedReasons = is_array($annual['blocked_reasons'][$target->slug] ?? null)
                    ? array_values($annual['blocked_reasons'][$target->slug])
                    : [];
                // Missing annual-metric tables must surface as an explicit schema state, never as null/zero data.
                $annualTargetReadiness = ($annual['status'] ?? null) === 'MIGRATION_REQUIRED'
                    ? [
                        'ready' => false,
                        'status' => 'MIGRATION_REQUIRED',
                        'blocked_reasons' => [(string) ($annual['message'] ?? 'Tabel metrik tahunan sektor belum tersedia.')],
                    ]
                    : ($annual['target_readiness'][$target->slug] ?? null);
                $datasetStatus = match (true) {
                    $latestVersion === null => 'NO_DATA',
                    $latestValidation?->status === 'failed' => 'DATA_VALIDATION_FAILED',
                    in_array($latestVersion->status, ['approved', 'imported'], true) => 'DATASET_APPROVED',
                    $latestValidation?->status === 'passed', $latestVersion->status === 'validated' => 'DATA_VALIDATED',
                    default => 'DATASET_ACQUIRED',
                };
                $completionStatus = match (true) {
                    $inferenceReady => 'INFERENCE_READY',
                    $activeVersion !== null => 'MODEL_ACTIVE',
                    $candidateVersion !== null, $hasPendingApproval => 'MODEL_CANDIDATE',
                    $trainingReady => 'TRAINING_READY',
                    $datasetStatus === 'DATA_VALIDATION_FAILED' => 'DATA_VALIDATION_FAILED',
                    $datasetStatus === 'DATA_VALIDATED', $datasetStatus === 'DATASET_APPROVED' => 'DATA_VALIDATED',
                    $datasetStatus === 'DATASET_ACQUIRED' => 'DATASET_ACQUIRED',
                    default => 'DATASET_PENDING',
                };
                $latestContract = is_array($latestVersion?->metadata['dataset_contract'] ?? null)
                    ? $latestVersion->metadata['dataset_contract']
                    : [];
                $latestProvenance = is_array($latestContract['provenance'] ?? null)
                    ? $latestContract['provenance']
                    : (is_array($latestVersion?->metadata['provenance'] ?? null) ? $latestVersion->metadata['provenance'] : []);
                $algorithms = $target->algorithms ?? ($pipeline['algorithms'] ?? []);
                $algorithm = is_array($algorithms) && $algorithms !== []
                    ? (string) reset($algorithms)
                    : (string) ($target->task_type ?? 'belum_ditetapkan');
                $labelStatus = in_array($sector->slug, ['pendidikan', 'kebencanaan'], true)
                    ? [
                        'required' => true,
                        'column' => $annualFeatureSummary['label_column'] ?? null,
                        'verified_label_rows' => (int) ($annualFeatureSummary['verified_label_rows'] ?? 0),
                        'available' => (int) ($annualFeatureSummary['verified_label_rows'] ?? 0) > 0,
                    ]
                    : null;

                $results[] = [
                    'sector' => $sector->slug,
                    'sector_name' => $sector->name,
                    'target' => $target->slug,
                    'target_name' => $target->name,
                    'task_type' => $target->task_type,
                    'algorithm' => $algorithm,
                    'completion_status' => $completionStatus,
                    'implementation_ready' => $pipeline !== [] && $runtimeTrainingCap !== false,
                    'dataset_status' => $datasetStatus,
                    'dataset_version' => $latestVersion ? [
                        'id' => (int) $latestVersion->id,
                        'version_number' => (int) $latestVersion->version_number,
                        'checksum' => (string) $latestVersion->checksum,
                        'row_count' => (int) $latestVersion->row_count,
                        'status' => (string) $latestVersion->status,
                        'created_at' => $latestVersion->created_at?->toIso8601String(),
                    ] : null,
                    'source_information' => ($latestAcquisition || $latestProvenance !== []) ? [
                        'source_key' => $latestAcquisition?->source_key
                            ?? ($latestProvenance['source_catalog_key'] ?? null),
                        'source_url' => $latestAcquisition?->source_url
                            ?? ($latestProvenance['source_url'] ?? null),
                        'agency' => $latestProvenance['source_organization'] ?? null,
                        'dataset_name' => $latestProvenance['source_dataset_name'] ?? null,
                        'classification' => $latestAcquisition?->dataset_classification
                            ?? ($latestProvenance['dataset_classification'] ?? null),
                        'acquired_at' => $latestAcquisition?->accessed_at?->toIso8601String(),
                        'provenance_complete' => ($latestProvenance['source_organization'] ?? null) !== null
                            && ($latestProvenance['source_dataset_name'] ?? null) !== null,
                    ] : null,
                    'quality_status' => $latestValidation?->status
                        ? strtoupper((string) $latestValidation->status)
                        : strtoupper((string) ($latestVersion?->metadata['data_quality_report']['overall_status'] ?? 'NOT_ASSESSED')),
                    'geographic_coverage' => [
                        'distinct_regencies' => (int) ($annual['distinct_regencies'] ?? 0),
                        'verified_distinct_regencies' => (int) ($annual['verified_distinct_regencies'] ?? 0),
                    ],
                    'temporal_coverage' => [
                        'years' => array_values($annual['years'] ?? []),
                        'verified_years' => array_values($annual['verified_years'] ?? []),
                    ],
                    'feature_summary' => $annualFeatureSummary,
                    'label_status' => $labelStatus,
                    'blocked_reasons' => $annualBlockedReasons,
                    'next_requirements' => $annualBlockedReasons,
                    'annual_metric_readiness' => $annualTargetReadiness,
                    'is_deprecated' => $isDeprecated,
                    'pipeline_version' => $activeVersion?->pipeline_version ?? ($pipeline['pipeline_version'] ?? '2.1.0'),
                    'algorithms' => $target->algorithms ?? ($pipeline['algorithms'] ?? []),
                    'status' => $overallStatus,
                    'eligibility_status' => $eligibilityStatus,
                    'training_readiness' => [
                        'ready' => $trainingReady,
                        'status' => $trainingStatus,
                        'eligibility_status' => $eligibilityStatus,
                        'reasons' => $trainingReasons,
                        'min_rows_required' => $minRows,
                        'validated_rows_max' => $maxValidRows,
                        'runtime_training_available' => $runtimeTrainingCap,
                        'runtime_dependency_available' => $runtimeDependencyAvailable,
                    ],
                    'inference_readiness' => [
                        'ready' => $inferenceReady,
                        'status' => $inferenceStatus,
                        'reasons' => $inferenceReasons,
                        'fastapi_status' => $fastapiTargetState,
                        'runtime_reason' => $runtimeInferenceReason,
                    ],
                    'deployment_readiness' => [
                        'ready' => $inferenceReady && $modelCompatible,
                        'has_active_db_model' => $activeVersion !== null,
                        'checksum_verified' => $activeVersion !== null && $modelCompatible,
                        'pending_approval' => $hasPendingApproval,
                        'candidate_versions_count' => $versions->where('status', 'candidate')->count(),
                        'evaluated_versions_count' => $versions->where('status', 'evaluated')->count(),
                        'approved_versions_count' => $versions->where('status', 'approved')->count(),
                    ],
                    'datasets' => [
                        'total_datasets' => $sectorDatasets->count(),
                        'matching_versions' => $matchingVersions->count(),
                        'validated_versions' => $validatedVersions->count(),
                        'approved_versions' => $approvedVersions->count(),
                    ],
                    'active_model' => $activeVersion ? [
                        'version' => $activeVersion->version,
                        'algorithm' => $activeVersion->algorithm,
                        'pipeline_version' => $activeVersion->pipeline_version,
                        'framework' => $activeVersion->framework,
                        'checksum' => $activeVersion->checksum,
                        'checksum_prefix' => substr((string) $activeVersion->checksum, 0, 12),
                        'evaluation_status' => $activeVersion->evaluation_status,
                        'policy_verified' => $modelCompatible,
                        'activated_at' => $activeVersion->activated_at?->toIso8601String(),
                        'metrics' => $activeVersion->metrics,
                    ] : null,
                    'reasons' => $reasons,
                    'data_requirements' => $target->data_requirements ?? [],
                    'target_dictionary' => $governance->targetDictionary($target->slug),
                    'feature_dictionary' => $governance->featureDictionary($target->slug),
                ];
            }
        }

        return $results;
    }

    /**
     * @return array<string, string>
     */
    /**
     * Query FastAPI /ready once to capture per-target availability and capability flags.
     *
     * @return array{
     *   targets: array<string, string>,
     *   target_capabilities: array<string, array<string, mixed>>,
     *   capabilities: array<string, mixed>
     * }
     */
    private function fetchFastApiReadiness(): array
    {
        $empty = [
            'targets' => [],
            'target_capabilities' => [],
            'capabilities' => [],
        ];

        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        if ($baseUrl === '') {
            return $empty;
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(2)
                ->timeout(2)
                ->get($baseUrl.'/ready');
            $body = $response->json();

            if (is_array($body)) {
                $targets = [];
                if (is_array($body['targets'] ?? null)) {
                    foreach ($body['targets'] as $k => $v) {
                        if (is_string($k) && is_string($v)) {
                            $targets[$k] = $v;
                        }
                    }
                }

                $targetCapabilities = [];
                if (is_array($body['target_capabilities'] ?? null)) {
                    foreach ($body['target_capabilities'] as $k => $v) {
                        if (is_string($k) && is_array($v)) {
                            $targetCapabilities[$k] = $v;
                        }
                    }
                }

                $capabilities = is_array($body['capabilities'] ?? null)
                    ? $body['capabilities']
                    : [];

                return [
                    'targets' => $targets,
                    'target_capabilities' => $targetCapabilities,
                    'capabilities' => $capabilities,
                ];
            }
        } catch (\Throwable) {
            // FastAPI unreachable; return empty so readiness flags DEGRADED/unavailable honestly.
        }

        return $empty;
    }
}
