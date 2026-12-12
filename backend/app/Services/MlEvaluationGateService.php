<?php

namespace App\Services;

use App\Models\DatasetVersion;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;

class MlEvaluationGateService
{
    private const SUPPORTED_PIPELINE_VERSIONS = ['2.0.0', '2.0.0-bps-2024', '2.1.0'];

    private const POST_EVENT_LEAKAGE_FEATURES = [
        'korban_jiwa',
        'korban_meninggal',
        'korban_luka',
        'korban_mengungsi',
        'pengungsi',
        'kerusakan_rumah',
        'rumah_rusak',
        'kerugian_material',
        'kerugian_rp',
        'nilai_kerusakan',
    ];

    public function __construct(
        private readonly MlPipelineRegistry $registry,
    ) {}

    /**
     * Evaluate all 14 governance & statistical gate preconditions for a model version.
     *
     * @param  array<string, mixed>|null  $artifactVerification
     * @return array<string, mixed>
     */
    public function assess(
        MlModelVersion $version,
        ?array $artifactVerification = null,
        bool $requireTrainingJob = false,
    ): array {
        $version->loadMissing(['model', 'datasetVersion.dataset', 'trainingJob', 'trainingJobs', 'sector', 'target']);

        $model = $version->model;
        $dsVersion = $version->datasetVersion;
        $dataset = $dsVersion?->dataset;

        $sectorSlug = $version->sector?->slug
            ?? $model?->sector
            ?? ($model?->sector_id ? MlSector::query()->whereKey($model->sector_id)->value('slug') : null);
        $targetSlug = $version->target?->slug
            ?? $model?->target
            ?? ($version->target_id || $model?->target_id
                ? MlTarget::query()->whereKey($version->target_id ?? $model->target_id)->value('slug')
                : null);

        $pipeline = ($sectorSlug && $targetSlug) ? $this->registry->get($sectorSlug, $targetSlug) : null;
        $resolvedTargetSlug = $targetSlug ?? ($sectorSlug ? $this->registry->defaultTargetForSector($sectorSlug) : null);
        if (! $pipeline && $sectorSlug && $resolvedTargetSlug) {
            $pipeline = $this->registry->get($sectorSlug, $resolvedTargetSlug);
        }

        $trainingJob = $version->trainingJob ?? $version->trainingJobs()->latest('id')->first();
        $provenance = is_array($version->provenance) ? $version->provenance : [];
        $metrics = is_array($version->metrics) ? $version->metrics : [];
        $parameters = is_array($version->parameters) ? $version->parameters : [];

        $checks = [];

        // 1. Training job selesai
        $jobOk = $trainingJob instanceof MlTrainingJob
            ? (strtoupper((string) $trainingJob->status) === MlTrainingJob::STAGE_COMPLETED
                && ($trainingJob->candidate_model_version_id === null || (int) $trainingJob->candidate_model_version_id === (int) $version->id))
            : (! $requireTrainingJob && $version->training_job_id === null);
        $checks[] = $this->checkItem(
            'training_job_completed',
            'Training job selesai',
            $jobOk,
            $trainingJob
                ? ($jobOk ? "Job #{$trainingJob->id} berstatus completed." : "Status training job '{$trainingJob->status}' belum completed atau tidak cocok.")
                : ($jobOk ? 'Versi terdaftar langsung dengan metrik & provenance terlampir.' : 'Referensi training job belum tersedia atau tidak ditemukan.'),
            'EVALUATION_TRAINING_INCOMPLETE'
        );

        // 2. Dataset masih valid
        $dsStatus = strtolower((string) ($dsVersion?->status ?? ''));
        $datasetParentStatus = strtolower((string) ($dataset?->status ?? ''));
        $latestValidationStatus = $dsVersion !== null
            ? strtolower((string) ($dsVersion->validations()->latest('id')->value('status') ?? ''))
            : '';
        $datasetValid = $dsVersion !== null
            && $dataset !== null
            && $dataset->deleted_at === null
            && ! in_array($dsStatus, ['draft', 'uploaded', 'uploading', 'validating', 'invalid', 'failed', 'needs_review'], true)
            && ! in_array($datasetParentStatus, ['invalid', 'failed', 'needs_review'], true)
            && $latestValidationStatus !== 'failed';
        $checks[] = $this->checkItem(
            'dataset_valid',
            'Dataset masih valid',
            $datasetValid,
            $datasetValid ? "Dataset version #{$dsVersion->id} aktif & valid." : 'Referensi dataset version tidak ditemukan, belum tervalidasi, atau berstatus tidak valid.',
            'DATASET_PROVENANCE_MISSING'
        );

        // 3. Dataset version tidak superseded atau ditolak
        $datasetApprovalStatus = strtolower((string) ($dsVersion?->metadata['approval_status'] ?? ''));
        $datasetGovStatus = strtoupper((string) ($dsVersion?->metadata['governance_status'] ?? ''));
        $sourceVerifyStatus = strtolower((string) ($dsVersion?->metadata['source_verification']['status'] ?? ''));
        $datasetNotSupersededOrRejected = $dsVersion !== null
            && $dataset !== null
            && ! in_array($dsStatus, ['superseded', 'rejected'], true)
            && ! in_array($datasetParentStatus, ['superseded', 'rejected'], true)
            && ! in_array($datasetGovStatus, ['SUPERSEDED', 'REJECTED'], true)
            && $datasetApprovalStatus !== 'rejected'
            && $sourceVerifyStatus !== 'rejected';
        $checks[] = $this->checkItem(
            'dataset_not_superseded_or_rejected',
            'Dataset version tidak superseded atau ditolak',
            $datasetNotSupersededOrRejected,
            $datasetNotSupersededOrRejected
                ? 'Dataset tidak superseded dan tidak ditolak.'
                : 'Dataset atau dataset version telah berstatus superseded atau rejected.',
            'DATASET_GOVERNANCE_BLOCKED'
        );

        // 4. Dataset checksum cocok
        $dsChecksum = (string) ($dsVersion?->checksum ?? '');
        $recordedDsChecksum = (string) ($provenance['dataset_checksum'] ?? ($trainingJob?->result['dataset_checksum'] ?? ''));
        $jobDsChecksum = (string) ($trainingJob?->result['dataset_checksum'] ?? '');
        $paramDsChecksum = (string) ($parameters['dataset_checksum'] ?? '');
        $provVersionMatch = ! array_key_exists('dataset_version_id', $provenance)
            || $provenance['dataset_version_id'] === null
            || (int) $provenance['dataset_version_id'] === (int) $version->dataset_version_id;
        $provDatasetMatch = ! array_key_exists('dataset_id', $provenance)
            || $provenance['dataset_id'] === null
            || ($dataset !== null && (int) $provenance['dataset_id'] === (int) $dataset->id);
        $datasetChecksumOk = (bool) preg_match('/^[a-fA-F0-9]{64}$/', $dsChecksum)
            && $provVersionMatch
            && $provDatasetMatch
            && ($recordedDsChecksum === '' || hash_equals(strtolower($dsChecksum), strtolower($recordedDsChecksum)))
            && ($jobDsChecksum === '' || hash_equals(strtolower($dsChecksum), strtolower($jobDsChecksum)))
            && ($paramDsChecksum === '' || hash_equals(strtolower($dsChecksum), strtolower($paramDsChecksum)));
        $checks[] = $this->checkItem(
            'dataset_checksum_matches',
            'Dataset checksum cocok',
            $datasetChecksumOk,
            $datasetChecksumOk ? 'SHA-256 dataset terverifikasi cocok.' : 'Checksum SHA-256 atau provenance dataset tidak cocok dengan catatan training.',
            'DATASET_CHECKSUM_MISMATCH'
        );

        // 5. Artifact tersedia
        $artifactAvailable = is_string($version->artifact_path)
            && trim($version->artifact_path) !== ''
            && is_string($version->version)
            && trim($version->version) !== ''
            && ($artifactVerification === null || (($artifactVerification['available'] ?? true) === true && ($artifactVerification['rejected'] ?? false) !== true));
        $checks[] = $this->checkItem(
            'artifact_available',
            'Artifact model tersedia',
            $artifactAvailable,
            $artifactAvailable ? "Artifact '{$version->artifact_path}' tercatat." : 'Path atau file artefak model tidak tersedia.',
            'ARTIFACT_MISSING'
        );

        // 6. Artifact checksum cocok
        $artifactChecksum = (string) ($version->checksum ?? '');
        $recordedArtChecksum = (string) ($provenance['artifact_checksum'] ?? ($trainingJob?->result['artifact_checksum'] ?? ''));
        $jobArtChecksum = (string) ($trainingJob?->result['artifact_checksum'] ?? ($trainingJob?->result['checksum'] ?? ''));
        $diskChecksum = is_array($artifactVerification) ? (string) ($artifactVerification['checksum'] ?? '') : '';
        $artifactChecksumOk = (bool) preg_match('/^[a-fA-F0-9]{64}$/', $artifactChecksum)
            && ($recordedArtChecksum === '' || hash_equals(strtolower($artifactChecksum), strtolower($recordedArtChecksum)))
            && ($jobArtChecksum === '' || hash_equals(strtolower($artifactChecksum), strtolower($jobArtChecksum)))
            && ($diskChecksum === '' || hash_equals(strtolower($artifactChecksum), strtolower($diskChecksum)));
        $checks[] = $this->checkItem(
            'artifact_checksum_matches',
            'Artifact checksum cocok',
            $artifactChecksumOk,
            $artifactChecksumOk ? 'SHA-256 artefak model 64 karakter hex valid dan cocok.' : 'Checksum artefak model tidak valid atau tidak cocok dengan metadata/disk.',
            'PRECONDITION_CHECKSUM_INVALID'
        );

        // 7. Artifact metadata cocok
        $artMeta = is_array($artifactVerification['metadata'] ?? null)
            ? $artifactVerification['metadata']
            : (is_array($trainingJob?->result['artifact_metadata'] ?? null) ? $trainingJob->result['artifact_metadata'] : []);
        $metaSectorOk = empty($artMeta['sector']) || $artMeta['sector'] === $sectorSlug;
        $metaTargetOk = empty($artMeta['target']) || $artMeta['target'] === $resolvedTargetSlug;
        $metaVersionOk = empty($artMeta['model_version']) || $artMeta['model_version'] === $version->version;
        $metaNotRejected = empty($artMeta['rejected']);
        $declaredAlgo = is_string($artMeta['algorithm'] ?? null) && trim($artMeta['algorithm']) !== ''
            ? $artMeta['algorithm']
            : $version->algorithm;
        $algorithmCompatible = $this->isAlgorithmCompatible($declaredAlgo, $pipeline);
        $artifactMetaOk = $metaSectorOk && $metaTargetOk && $metaVersionOk && $metaNotRejected && $algorithmCompatible
            && (($artifactVerification['compatible'] ?? true) === true);
        $checks[] = $this->checkItem(
            'artifact_metadata_matches',
            'Artifact metadata cocok',
            $artifactMetaOk,
            $artifactMetaOk ? 'Metadata sektor, target, algoritma, dan versi artefak selaras.' : 'Metadata artefak tidak selaras dengan model version pada registry.',
            'ARTIFACT_METADATA_MISMATCH'
        );

        // 8. Target dan sektor cocok
        $targetSectorOk = $model !== null
            && $pipeline !== null
            && ($version->sector_id === null || $model->sector_id === null || (int) $version->sector_id === (int) $model->sector_id)
            && ($version->target_id === null || $model->target_id === null || (int) $version->target_id === (int) $model->target_id)
            && ($dsVersion === null || $dsVersion->sector_id === null || $version->sector_id === null || (int) $dsVersion->sector_id === (int) $version->sector_id)
            && ($dsVersion === null || $dsVersion->target_id === null || $version->target_id === null || (int) $dsVersion->target_id === (int) $version->target_id);
        $checks[] = $this->checkItem(
            'target_and_sector_match',
            'Target dan sektor cocok',
            $targetSectorOk,
            $targetSectorOk ? "Sektor '{$sectorSlug}' dan target '{$resolvedTargetSlug}' cocok di seluruh relasi." : 'Sektor atau target antara model, versi, atau dataset tidak cocok.',
            'SECTOR_TARGET_MISMATCH'
        );

        // 9. Pipeline version kompatibel
        $pipelineVersion = (string) ($version->pipeline_version
            ?? ($provenance['pipeline_version'] ?? ($trainingJob?->result['pipeline_version'] ?? ($pipeline['pipeline_version'] ?? '2.1.0'))));
        $supportedVersions = self::SUPPORTED_PIPELINE_VERSIONS;
        if (! empty($pipeline['legacy'])) {
            $supportedVersions[] = '2.0.0-legacy';
        }
        $pipelineCompatible = $pipeline !== null && (
            in_array($pipelineVersion, $supportedVersions, true)
            || (! empty($pipeline['pipeline_version']) && $pipelineVersion === (string) $pipeline['pipeline_version'])
        );
        $checks[] = $this->checkItem(
            'pipeline_version_compatible',
            'Pipeline version kompatibel',
            $pipelineCompatible,
            $pipelineCompatible ? "Pipeline version '{$pipelineVersion}' kompatibel." : "Pipeline version '{$pipelineVersion}' tidak kompatibel dengan target '{$resolvedTargetSlug}'.",
            'PIPELINE_VERSION_INCOMPATIBLE'
        );

        // 10. Feature schema cocok
        $provFeatures = $provenance['feature_schema'] ?? null;
        $paramFeatures = $parameters['features'] ?? null;
        $hasExplicitFeatures = (is_array($provFeatures) && $provFeatures !== [])
            || (is_array($paramFeatures) && $paramFeatures !== []);
        $featureList = (is_array($provFeatures) && $provFeatures !== [])
            ? $provFeatures
            : ((is_array($paramFeatures) && $paramFeatures !== []) ? $paramFeatures : ($pipeline['feature_schema'] ?? []));
        $allValidFeatureStrings = is_array($featureList) && array_reduce(
            $featureList,
            static fn (bool $carry, mixed $item): bool => $carry && is_string($item) && trim($item) !== '',
            true
        );
        $expectedSchema = array_map('strtolower', is_array($pipeline['feature_schema'] ?? null) ? $pipeline['feature_schema'] : []);
        $lowerFeatureList = is_array($featureList) ? array_map(static fn (mixed $f): string => strtolower(trim((string) $f)), $featureList) : [];
        $schemaMismatchFlag = (bool) ($provenance['schema_mismatch'] ?? ($metrics['schema_mismatch'] ?? false));
        $rawDatasetColumns = null;
        if (is_array($dsVersion?->metadata['columns'] ?? null)) {
            $rawDatasetColumns = $dsVersion->metadata['columns'];
        } elseif (is_array($dsVersion?->metadata['column_schema'] ?? null)) {
            $rawDatasetColumns = array_values(array_filter(array_map(
                static fn (mixed $col): string => is_array($col) ? (string) ($col['name'] ?? '') : (is_string($col) ? $col : ''),
                $dsVersion->metadata['column_schema'],
            )));
        } elseif (is_array($dsVersion?->schema_definition ?? null)) {
            $rawDatasetColumns = array_keys($dsVersion->schema_definition);
        }
        $datasetColumns = array_map('strtolower', $rawDatasetColumns ?? []);
        if (
            $resolvedTargetSlug === 'disaster_risk_classification'
            && in_array('tanggal_kejadian', $datasetColumns, true)
            && ! in_array('bulan', $datasetColumns, true)
        ) {
            $datasetColumns[] = 'bulan';
        }
        $datasetSchemaOk = true;
        if ($hasExplicitFeatures && $datasetColumns !== [] && empty($pipeline['legacy']) && $trainingJob !== null) {
            $matchingCols = array_intersect($lowerFeatureList, $datasetColumns);
            $datasetSchemaOk = count($matchingCols) >= count($lowerFeatureList);
        }
        $artFeatureCols = $artMeta['feature_columns'] ?? null;
        $artFeatureOk = ! is_array($artFeatureCols) || $artFeatureCols === [] || $featureList === []
            || count(array_intersect(array_map('strtolower', $artFeatureCols), $lowerFeatureList)) > 0;
        $minFeatureCountOk = true;
        if ($hasExplicitFeatures && empty($pipeline['legacy'])) {
            $minRequired = $resolvedTargetSlug === 'population_forecast' ? 1 : 2;
            if (count($lowerFeatureList) < $minRequired) {
                $minFeatureCountOk = false;
            }
            if ($expectedSchema !== [] && count(array_intersect($lowerFeatureList, $expectedSchema)) === 0) {
                $minFeatureCountOk = false;
            }
        }
        $featureSchemaOk = is_array($featureList)
            && $allValidFeatureStrings
            && ! $schemaMismatchFlag
            && $datasetSchemaOk
            && $artFeatureOk
            && $minFeatureCountOk
            && ($featureList !== [] || ! empty($pipeline['legacy']));
        $checks[] = $this->checkItem(
            'feature_schema_compatible',
            'Feature schema cocok',
            $featureSchemaOk,
            $featureSchemaOk ? 'Skema fitur terdefinisi dan sesuai target.' : 'Feature schema model kosong, tidak lengkap, atau tidak kompatibel dengan target/dataset.',
            'FEATURE_SCHEMA_INVALID'
        );

        // 11. Evaluation metrics tersedia
        $metricsPresent = $metrics !== [];
        $checks[] = $this->checkItem(
            'evaluation_metrics_present',
            'Evaluation metrics tersedia',
            $metricsPresent,
            $metricsPresent ? 'Metrik evaluasi tersedia pada versi model.' : 'Versi model belum memiliki hasil evaluasi metrik yang sah.',
            'EVALUATION_MISSING'
        );

        // 12. Evaluation sesuai task type (Target- & Algorithm-Specific Policy)
        [$taskEvalOk, $taskEvalDetail] = $this->evaluateAlgorithmSpecificMetrics(
            $resolvedTargetSlug ?? '',
            (string) ($version->task_type ?? ($pipeline['task_type'] ?? '')),
            (string) ($version->algorithm ?? ($pipeline['default_algorithm'] ?? '')),
            $metrics,
            $parameters,
            $featureList,
            $trainingJob !== null
        );
        $checks[] = $this->checkItem(
            'evaluation_matches_task_type',
            'Evaluation sesuai algoritma & task type',
            $taskEvalOk,
            $taskEvalDetail,
            'EVALUATION_GATE_FAILED'
        );

        // 13. Tidak ada pelanggaran data governance
        $piiDetected = (bool) ($dsVersion?->metadata['data_quality_report']['pii_detection']['detected'] ?? false);
        $leakageFound = $this->detectLeakageColumns(is_array($featureList) ? $featureList : []);
        $governanceClean = ! $piiDetected && $leakageFound === [];
        $checks[] = $this->checkItem(
            'data_governance_clean',
            'Bebas pelanggaran data governance & PII',
            $governanceClean,
            $governanceClean
                ? 'Dataset bebas PII dan tidak menggunakan kolom leakage terlarang.'
                : ($piiDetected ? 'Dataset terdeteksi mengandung PII.' : 'Terdeteksi fitur leakage terlarang: '.implode(', ', $leakageFound)),
            'DATASET_GOVERNANCE_BLOCKED'
        );

        // 14. Tidak ada unresolved critical warning
        $rawWarnings = $trainingJob?->result['warnings'] ?? ($metrics['critical_warnings'] ?? ($provenance['critical_warnings'] ?? []));
        $criticalWarnings = [];
        if (is_array($rawWarnings)) {
            foreach ($rawWarnings as $warning) {
                if (is_array($warning) && in_array(strtolower((string) ($warning['severity'] ?? '')), ['critical', 'blocking', 'fatal'], true)) {
                    if (! (bool) ($warning['resolved'] ?? false)) {
                        $criticalWarnings[] = (string) ($warning['message'] ?? $warning['code'] ?? 'Critical warning');
                    }
                } elseif (is_string($warning) && (str_contains(strtoupper($warning), 'CRITICAL') || str_contains(strtoupper($warning), 'BLOCKED'))) {
                    $criticalWarnings[] = $warning;
                }
            }
        }
        $warningsOk = $criticalWarnings === [];
        $checks[] = $this->checkItem(
            'no_unresolved_critical_warnings',
            'Tidak ada unresolved critical warning',
            $warningsOk,
            $warningsOk ? 'Tidak ada critical warning yang belum terselesaikan.' : implode('; ', $criticalWarnings),
            'EVALUATION_CRITICAL_WARNING'
        );

        $failedChecks = array_values(array_filter($checks, static fn (array $c): bool => ! $c['passed']));
        $passed = $failedChecks === [];

        $primaryErrorCode = $failedChecks[0]['error_code'] ?? null;
        $academicReport = $this->buildAcademicEvaluationReport(
            $version,
            $dsVersion,
            $trainingJob,
            $resolvedTargetSlug ?? '',
            (string) ($version->task_type ?? ($pipeline['task_type'] ?? '')),
            (string) ($version->algorithm ?? ($pipeline['default_algorithm'] ?? '')),
            $metrics,
            $parameters,
            $checks,
            $passed,
        );

        return [
            'passed' => $passed,
            'total_checks' => count($checks),
            'passed_checks' => count($checks) - count($failedChecks),
            'failed_checks' => count($failedChecks),
            'primary_error_code' => $primaryErrorCode,
            'blocking_reasons' => array_map(
                static fn (array $c): array => [
                    'key' => $c['key'],
                    'code' => $c['error_code'],
                    'message' => $c['detail'],
                ],
                $failedChecks
            ),
            'checks' => $checks,
            'evaluated_target' => $resolvedTargetSlug,
            'evaluated_algorithm' => $version->algorithm ?? ($pipeline['default_algorithm'] ?? null),
            'academic_evaluation_report' => $academicReport,
            'assessed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Build structured academic evaluation summary with baseline comparison, overfitting/residual/outlier diagnostics,
     * dataset classification provenance, and objective publication eligibility reasons.
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $parameters
     * @param  array<int, array<string, mixed>>  $checks
     * @return array<string, mixed>
     */
    private function buildAcademicEvaluationReport(
        MlModelVersion $version,
        ?DatasetVersion $dsVersion,
        ?MlTrainingJob $trainingJob,
        string $targetSlug,
        string $taskType,
        string $algorithm,
        array $metrics,
        array $parameters,
        array $checks,
        bool $gatePassed,
    ): array {
        $vProv = is_array($version->provenance) ? $version->provenance : [];
        $dsMeta = is_array($dsVersion?->metadata) ? $dsVersion->metadata : [];
        $dsProv = is_array($vProv['dataset_provenance'] ?? null)
            ? $vProv['dataset_provenance']
            : (is_array($dsMeta['provenance'] ?? null) ? $dsMeta['provenance'] : []);
        $datasetClassification = (string) (
            $vProv['dataset_classification']
            ?? $dsProv['dataset_classification']
            ?? $dsMeta['dataset_contract']['dataset_classification']
            ?? 'INTERNAL_AGGREGATE'
        );
        $isFixtureOrSim = in_array(strtoupper($datasetClassification), ['TEST_FIXTURE', 'SIMULATED'], true);

        $dqr = is_array($dsMeta['data_quality_report'] ?? null) ? $dsMeta['data_quality_report'] : [];
        $dimStatuses = [];
        if (is_array($dqr['dimensions'] ?? null)) {
            foreach ($dqr['dimensions'] as $dimKey => $dimVal) {
                if (is_array($dimVal)) {
                    $dimStatuses[$dimKey] = $dimVal['status'] ?? 'NOT_ASSESSED';
                }
            }
        }

        $baselineComparison = is_array($metrics['baseline_comparison'] ?? null)
            ? $metrics['baseline_comparison']
            : (str_contains(strtolower($taskType), 'cluster')
                ? [
                    'baseline_type' => 'unsupervised_multi_k_and_seed_stability',
                    'stability_summary' => $metrics['stability_summary'] ?? null,
                    'candidate_k_count' => is_array($metrics['candidate_k_evaluations'] ?? null) ? count($metrics['candidate_k_evaluations']) : 0,
                    'summary' => 'Clustering tanpa ground-truth; dievaluasi lewat perbandingan kandidat k dan stabilitas ARI multi-seed.',
                ]
                : null);

        $ineligibilityReasons = [];
        foreach ($checks as $chk) {
            if (! ($chk['passed'] ?? false)) {
                $ineligibilityReasons[] = (string) ($chk['detail'] ?? $chk['key'] ?? 'Evaluation check failed.');
            }
        }
        if ($isFixtureOrSim) {
            $ineligibilityReasons[] = "Dataset berasal dari {$datasetClassification} sehingga model tidak layak dipublikasikan sebagai wawasan resmi Aceh.";
        }
        if (strtoupper((string) ($dqr['overall_status'] ?? '')) === 'FAIL') {
            $ineligibilityReasons[] = 'Kualitas data sumber berstatus FAIL pada pemeriksaan 8-dimensi.';
        }
        if (is_array($baselineComparison)) {
            if (array_key_exists('beats_naive_mae', $baselineComparison) && $baselineComparison['beats_naive_mae'] === false) {
                $ineligibilityReasons[] = 'Kinerja forecast SARIMAX belum mengungguli baseline naif (naive persistence MAE).';
            }
            if (array_key_exists('beats_baseline_accuracy', $baselineComparison)
                && array_key_exists('beats_baseline_macro_f1', $baselineComparison)
                && $baselineComparison['beats_baseline_accuracy'] === false
                && $baselineComparison['beats_baseline_macro_f1'] === false) {
                $ineligibilityReasons[] = 'Model klasifikasi belum melampaui majority-class baseline pada accuracy maupun macro-F1.';
            }
            if (array_key_exists('beats_mean_baseline_mae', $baselineComparison) && $baselineComparison['beats_mean_baseline_mae'] === false) {
                $ineligibilityReasons[] = 'Model regresi belum melampaui mean baseline MAE.';
            }
        }

        $eligibleForOfficialPublication = $gatePassed
            && ! $isFixtureOrSim
            && strtoupper((string) ($dqr['overall_status'] ?? 'PASS')) !== 'FAIL'
            && ($datasetClassification !== 'OFFICIAL' || ($dsProv['is_official_provenance_complete'] ?? true));
        $eligibleForActivation = $gatePassed && ! $isFixtureOrSim;

        return [
            'target_slug' => $targetSlug,
            'task_type' => $taskType,
            'algorithm' => $algorithm,
            'model_version_id' => $version->id,
            'version' => $version->version,
            'artifact_checksum' => $version->checksum,
            'dataset_provenance' => [
                'dataset_id' => $dsVersion?->dataset_id ?? $vProv['dataset_id'] ?? null,
                'dataset_version_id' => $dsVersion?->id ?? $version->dataset_version_id,
                'dataset_checksum' => $dsVersion?->checksum ?? $vProv['dataset_checksum'] ?? null,
                'dataset_classification' => $datasetClassification,
                'source_catalog_key' => $dsProv['source_catalog_key'] ?? $vProv['source_catalog_key'] ?? null,
                'source_agency' => $dsProv['source_agency'] ?? $vProv['dataset_source'] ?? $dsVersion?->dataset?->source,
                'source_dataset_name' => $dsProv['source_dataset_name'] ?? $dsVersion?->dataset?->title,
                'source_url' => $dsProv['source_url'] ?? null,
                'source_license' => $dsProv['source_license'] ?? null,
                'reference_period' => $dsProv['reference_period'] ?? ($dsVersion?->dataset?->period_year !== null ? (string) $dsVersion->dataset->period_year : null),
                'is_fixture_or_simulated' => $isFixtureOrSim,
                'is_official_provenance_complete' => (bool) ($dsProv['is_official_provenance_complete'] ?? false),
            ],
            'data_quality_summary' => [
                'overall_status' => $dqr['overall_status'] ?? ($dsVersion?->status === 'approved' ? 'PASS' : 'NOT_ASSESSED'),
                'dimension_statuses' => $dimStatuses,
                'total_rows' => $dqr['total_rows'] ?? $dsVersion?->row_count,
                'valid_rows' => $dqr['valid_rows'] ?? null,
                'invalid_rows' => $dqr['invalid_rows'] ?? null,
            ],
            'training_validation_strategy' => [
                'split_strategy' => $metrics['split_strategy'] ?? ($parameters['validation_method'] ?? ($metrics['validation_method'] ?? null)),
                'train_samples' => $metrics['train_samples'] ?? null,
                'test_samples' => $metrics['test_samples'] ?? ($metrics['sample_count'] ?? null),
                'random_seed' => $parameters['random_state'] ?? null,
                'training_job_id' => $trainingJob?->id,
            ],
            'baseline_comparison' => $baselineComparison,
            'diagnostics' => [
                'overfitting_check' => $metrics['overfitting_check'] ?? null,
                'residual_diagnostics' => $metrics['residual_diagnostics_summary'] ?? ($metrics['residual_analysis'] ?? ($metrics['residual_diagnostics'] ?? null)),
                'outlier_diagnostics' => $metrics['outlier_diagnostics'] ?? null,
                'stability_summary' => $metrics['stability_summary'] ?? null,
                'class_imbalance_analysis' => $metrics['class_imbalance_analysis'] ?? null,
                'per_class_metrics' => $metrics['per_class_metrics'] ?? null,
                'leakage_assessment' => $metrics['leakage_assessment'] ?? null,
                'privacy_summary' => $metrics['privacy_summary'] ?? null,
                'unit_comparability_note' => $metrics['unit_comparability_note'] ?? null,
                'denominator_verification' => $metrics['denominator_verification'] ?? null,
                'label_provenance' => $metrics['label_provenance'] ?? null,
                'diagnostic_note' => $metrics['diagnostic_note'] ?? ($metrics['scientific_note'] ?? null),
            ],
            'eligibility' => [
                'gate_passed' => $gatePassed,
                'eligible_for_activation' => $eligibleForActivation,
                'eligible_for_official_publication' => $eligibleForOfficialPublication,
                'ineligibility_reasons' => array_values(array_unique($ineligibilityReasons)),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $parameters
     * @return array{0: bool, 1: string}
     */
    private function evaluateAlgorithmSpecificMetrics(
        string $targetSlug,
        string $taskType,
        string $algorithm,
        array $metrics,
        array $parameters,
        mixed $featureList,
        bool $hasTrainingJob = false,
    ): array {
        if ($metrics === []) {
            return [false, 'Metrik evaluasi tidak boleh kosong.'];
        }

        // SARIMAX forecasting evaluation
        if ($targetSlug === 'population_forecast' || $taskType === 'forecasting' || strtoupper($algorithm) === 'SARIMAX') {
            $hasErrors = is_numeric($metrics['mae'] ?? null)
                && is_finite((float) $metrics['mae'])
                && is_numeric($metrics['rmse'] ?? null)
                && is_finite((float) $metrics['rmse']);
            if (! $hasErrors) {
                return [false, 'Evaluasi SARIMAX wajib menyertakan metrik kesalahan holdout/backtesting mae dan rmse yang valid.'];
            }
            if ((float) $metrics['mae'] < 0 || (float) $metrics['rmse'] < 0) {
                return [false, 'Nilai MAE/RMSE SARIMAX tidak boleh bernilai negatif.'];
            }
            if (is_numeric($metrics['mape'] ?? null) && (float) $metrics['mape'] < 0) {
                return [false, 'Nilai MAPE SARIMAX tidak boleh bernilai negatif.'];
            }
            if (($metrics['ci_valid'] ?? $metrics['confidence_interval_valid'] ?? true) === false) {
                return [false, 'Confidence interval SARIMAX tidak valid untuk horizon peramalan.'];
            }
            if (($metrics['residual_diagnostics']['is_white_noise'] ?? true) === false
                || strtolower((string) ($metrics['residual_diagnostics']['status'] ?? '')) === 'failed') {
                return [false, 'Diagnostik residual SARIMAX gagal memenuhi asumsi kestasioneran / white noise.'];
            }
            if ($hasTrainingJob) {
                $hasTemporalValidation = isset($metrics['validation_method'])
                    || isset($metrics['backtesting'])
                    || isset($metrics['holdout'])
                    || isset($metrics['holdout_rows'])
                    || isset($metrics['test_rows'])
                    || isset($metrics['mape']);
                if (! $hasTemporalValidation) {
                    return [false, 'Evaluasi SARIMAX hasil training wajib menyertakan bukti temporal holdout atau backtesting.'];
                }
            }

            return [true, 'Evaluasi SARIMAX (MAE, RMSE, holdout/backtesting, diagnostik residual, dan CI check) memenuhi syarat task type forecasting.'];
        }

        // Random Forest / Classification / Regression
        $normalizedTask = strtolower($taskType);
        $hasRegression = is_numeric($metrics['mae'] ?? null)
            && is_finite((float) $metrics['mae'])
            && (float) $metrics['mae'] >= 0
            && is_numeric($metrics['rmse'] ?? null)
            && is_finite((float) $metrics['rmse'])
            && (float) $metrics['rmse'] >= 0
            && array_key_exists('r2', $metrics)
            && is_numeric($metrics['r2'])
            && is_finite((float) $metrics['r2']);
        $hasClassification = is_numeric($metrics['accuracy'] ?? null)
            && is_finite((float) $metrics['accuracy'])
            && (float) $metrics['accuracy'] >= 0.0
            && (float) $metrics['accuracy'] <= 1.0
            && (is_numeric($metrics['f1_score'] ?? null) || is_numeric($metrics['macro_f1'] ?? null))
            && is_array($metrics['confusion_matrix'] ?? null)
            && $metrics['confusion_matrix'] !== [];

        if (($metrics['leakage_detected'] ?? false) === true) {
            return [false, 'Evaluasi Random Forest mendeteksi kebocoran fitur target/pasca-kejadian.'];
        }

        if ($targetSlug === 'disaster_risk_classification' || ($normalizedTask === 'classification' && $targetSlug !== 'education_indicator_rf')) {
            if (! $hasClassification) {
                return [false, 'Evaluasi klasifikasi wajib menyertakan accuracy, f1_score/macro_f1, dan confusion_matrix yang lengkap.'];
            }
            if ($targetSlug === 'disaster_risk_classification' && (($parameters['exclude_post_event_leakage'] ?? true) === false)) {
                return [false, 'Klasifikasi risiko kebencanaan wajib mengaktifkan exclude_post_event_leakage.'];
            }
            if ($hasTrainingJob && $targetSlug === 'disaster_risk_classification') {
                $importance = $metrics['feature_importance'] ?? ($metrics['feature_importances'] ?? null);
                if (! is_array($importance) || $importance === []) {
                    return [false, 'Evaluasi Random Forest Classifier kebencanaan wajib menyertakan feature_importance.'];
                }
            }

            return [true, 'Evaluasi Random Forest Classifier (accuracy, F1, confusion_matrix, feature importance, anti-leakage) valid.'];
        }

        if ($targetSlug === 'education_indicator_rf' || $normalizedTask === 'classification_or_regression' || $normalizedTask === 'regression') {
            if ($normalizedTask === 'classification' && ! $hasClassification) {
                return [false, 'Evaluasi Random Forest Classifier pendidikan wajib menyertakan accuracy, f1_score/macro_f1, dan confusion_matrix.'];
            }
            if ($normalizedTask === 'regression' && ! $hasRegression) {
                return [false, 'Evaluasi Random Forest Regressor pendidikan wajib menyertakan mae, rmse, dan r2.'];
            }
            if (! $hasRegression && ! $hasClassification) {
                return [false, 'Evaluasi Random Forest wajib menyertakan metrik regresi (mae, rmse, r2) atau klasifikasi (accuracy, f1_score, confusion_matrix).'];
            }
            if ($targetSlug === 'education_indicator_rf' && (($parameters['exclude_derived_leakage'] ?? true) === false)) {
                return [false, 'Model indikator pendidikan wajib mengaktifkan exclude_derived_leakage.'];
            }
            if ($hasTrainingJob && $targetSlug === 'education_indicator_rf') {
                $importance = $metrics['feature_importance'] ?? ($metrics['feature_importances'] ?? null);
                if (! is_array($importance) || $importance === []) {
                    return [false, 'Evaluasi Random Forest indikator pendidikan wajib menyertakan feature_importance.'];
                }
            }

            return [true, 'Evaluasi Random Forest (metrik task-specific, CV/anti-leakage, & feature importance) valid.'];
        }

        // K-Means & ST-DBSCAN clustering
        if ($normalizedTask === 'spatio_temporal_clustering' || str_contains(strtoupper($algorithm), 'DBSCAN')) {
            $hasClusterStats = array_key_exists('cluster_count', $metrics) && is_numeric($metrics['cluster_count']);

            return [$hasClusterStats, $hasClusterStats ? 'Evaluasi ST-DBSCAN valid.' : 'Evaluasi clustering spasio-temporal tidak lengkap.'];
        }

        // K-Means clustering policy (target-specific cluster quality, no arbitrary single threshold)
        $hasSil = is_numeric($metrics['silhouette_score'] ?? null) && is_finite((float) $metrics['silhouette_score']);
        $hasDbiOrInertia = (is_numeric($metrics['davies_bouldin_index'] ?? null) && is_finite((float) $metrics['davies_bouldin_index']) && (float) $metrics['davies_bouldin_index'] >= 0)
            || (is_numeric($metrics['inertia'] ?? null) && is_finite((float) $metrics['inertia']) && (float) $metrics['inertia'] >= 0);
        if (! $hasSil || ! $hasDbiOrInertia) {
            return [false, 'Evaluasi K-Means wajib menyertakan silhouette_score dan davies_bouldin_index atau inertia yang valid.'];
        }
        if ((float) $metrics['silhouette_score'] < -1.0 || (float) $metrics['silhouette_score'] > 1.0) {
            return [false, 'Nilai silhouette_score K-Means berada di luar rentang valid (-1..1).'];
        }
        if (is_numeric($metrics['calinski_harabasz_score'] ?? null) && (float) $metrics['calinski_harabasz_score'] < 0) {
            return [false, 'Nilai calinski_harabasz_score K-Means tidak boleh negatif.'];
        }
        if (($metrics['reproducible'] ?? true) === false) {
            return [false, 'Uji reproducibility K-Means gagal pada seed acuan.'];
        }
        $clusterSizes = $metrics['cluster_sizes'] ?? ($metrics['cluster_distribution'] ?? null);
        if (is_array($clusterSizes)) {
            $nonEmptyClusters = array_filter($clusterSizes, static fn (mixed $v): bool => is_numeric($v) && (int) $v > 0);
            if (count($nonEmptyClusters) < 2) {
                return [false, 'Distribusi K-Means menghasilkan kurang dari 2 klaster aktif.'];
            }
        }

        return [true, 'Evaluasi K-Means (Silhouette, Davies-Bouldin/Calinski-Harabasz/Inertia, distribusi klaster, dan reproducibility) valid.'];
    }

    /**
     * @param  array<string, mixed>|null  $pipeline
     */
    private function isAlgorithmCompatible(?string $algorithm, ?array $pipeline): bool
    {
        if (! is_string($algorithm) || trim($algorithm) === '' || $pipeline === null) {
            return true;
        }

        $normalize = static fn (string $name): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower($name));
        $candidate = $normalize($algorithm);
        $allowed = array_map($normalize, is_array($pipeline['algorithms'] ?? null) ? $pipeline['algorithms'] : []);

        if ($allowed === []) {
            return true;
        }
        if (in_array($candidate, $allowed, true)) {
            return true;
        }
        if ($candidate === 'randomforest' && (in_array('randomforestregressor', $allowed, true) || in_array('randomforestclassifier', $allowed, true))) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $features
     * @return array<int, string>
     */
    private function detectLeakageColumns(array $features): array
    {
        $found = [];
        foreach ($features as $feature) {
            if (is_string($feature) && in_array(strtolower(trim($feature)), self::POST_EVENT_LEAKAGE_FEATURES, true)) {
                $found[] = $feature;
            }
        }

        return $found;
    }

    /**
     * @return array{key: string, label: string, passed: bool, detail: string, error_code: string}
     */
    private function checkItem(string $key, string $label, bool $passed, string $detail, string $errorCode): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'passed' => $passed,
            'detail' => $detail,
            'error_code' => $errorCode,
        ];
    }
}
