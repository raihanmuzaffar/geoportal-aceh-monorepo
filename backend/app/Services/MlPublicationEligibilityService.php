<?php

namespace App\Services;

use App\Models\DatasetVersion;
use App\Models\MlModelVersion;
use App\Models\MlPublication;

class MlPublicationEligibilityService
{
    /**
     * @var array<string, array{sector: string, algorithm: string}>
     */
    public const CANONICAL_TARGETS = [
        'population_cluster' => ['sector' => 'kependudukan', 'algorithm' => 'K-Means'],
        'population_forecast' => ['sector' => 'kependudukan', 'algorithm' => 'SARIMAX'],
        'education_indicator_rf' => ['sector' => 'pendidikan', 'algorithm' => 'Random Forest'],
        'agriculture_region_cluster' => ['sector' => 'pertanian', 'algorithm' => 'K-Means'],
        'health_region_cluster' => ['sector' => 'kesehatan', 'algorithm' => 'K-Means'],
        'disaster_risk_classification' => ['sector' => 'kebencanaan', 'algorithm' => 'Random Forest Classifier'],
    ];

    /**
     * @var array<int, string>
     */
    private const SUPPORTED_PIPELINE_VERSIONS = ['2.0.0', '2.0.0-bps-2024', '2.1.0'];

    /**
     * @var array<int, string>
     */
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
        'warga_terdampak',
    ];

    public function __construct(
        private readonly MlModelExecutionPolicy $executionPolicy,
        private readonly MlPipelineRegistry $registry,
        private readonly GeoJsonPublicationValidator $geoValidator,
    ) {}

    /**
     * Run complete 15+ point Publication Eligibility Gate without auto-publishing anything.
     *
     * @param  array<string, mixed>|null  $geoJson
     * @return array<string, mixed>
     */
    public function evaluate(MlPublication $publication, ?array $geoJson = null): array
    {
        $publication->loadMissing([
            'sector',
            'target',
            'model',
            'modelVersion.model',
            'modelVersion.sector',
            'modelVersion.target',
            'modelVersion.datasetVersion.dataset',
            'modelVersion.trainingJob',
            'dataset',
            'datasetVersion.dataset',
            'trainingJob',
            'predictionJob',
        ]);

        $version = $publication->modelVersion;
        $target = $publication->target;
        $sector = $publication->sector;
        $dsVersion = $publication->datasetVersion;
        $dataset = $publication->dataset ?? $dsVersion?->dataset;
        $trainingJob = $publication->trainingJob ?? $version?->trainingJob;
        $predictionJob = $publication->predictionJob;

        $targetSlug = (string) ($publication->target_slug ?: $target?->slug ?: '');
        $sectorSlug = (string) ($publication->sector_slug ?: $sector?->slug ?: '');
        $pipeline = ($sectorSlug !== '' && $targetSlug !== '') ? $this->registry->get($sectorSlug, $targetSlug) : null;

        $checks = [];

        // 1. Canonical target & non-deprecated check
        $canonicalOk = array_key_exists($targetSlug, self::CANONICAL_TARGETS)
            && $target !== null
            && strtolower((string) $target->status) !== 'deprecated'
            && empty($target->metadata['deprecated'])
            && empty($pipeline['legacy']);
        $checks[] = $this->checkItem(
            'canonical_target',
            'Model version berasal dari enam target kanonik non-deprecated',
            $canonicalOk,
            $canonicalOk ? "Target '{$targetSlug}' terdaftar sebagai target kanonik aktif." : "Target '{$targetSlug}' bersifat deprecated/legacy atau tidak kanonik.",
            'PUBLICATION_TARGET_DEPRECATED_OR_INVALID'
        );

        // 2. Model version active status check
        $modelActiveOk = $version instanceof MlModelVersion
            && $version->status === MlModelVersion::STATUS_ACTIVE
            && $version->is_active === true;
        $checks[] = $this->checkItem(
            'model_version_active',
            'Model version berstatus active dan is_active === true',
            $modelActiveOk,
            $modelActiveOk
                ? "Versi model '{$version->version}' aktif."
                : "Versi model '" . ($version?->version ?? 'tidak ada') . "' berstatus '" . ($version?->status ?? 'null') . "' dan tidak boleh menjadi sumber publikasi.",
            'PUBLICATION_MODEL_NOT_ACTIVE'
        );

        // 3. MlModelExecutionPolicy check
        $policyOk = false;
        $policyDetail = 'Model version gagal memenuhi MlModelExecutionPolicy.';
        if ($version instanceof MlModelVersion) {
            try {
                $this->executionPolicy->assertExecutableForPrediction(
                    $version,
                    $sector?->id !== null ? (int) $sector->id : null,
                    $target?->id !== null ? (int) $target->id : null,
                    $target?->task_type,
                );
                $policyOk = true;
                $policyDetail = 'Model version lulus seluruh pemeriksaan MlModelExecutionPolicy.';
            } catch (\RuntimeException $exception) {
                $policyOk = false;
                $policyDetail = $exception->getMessage();
            }
        }
        $checks[] = $this->checkItem(
            'execution_policy_passed',
            'Model lolos MlModelExecutionPolicy',
            $policyOk,
            $policyDetail,
            'PUBLICATION_EXECUTION_POLICY_FAILED'
        );

        // 4. Artifact checksum & path integrity check
        $versionChecksum = (string) ($version?->checksum ?? '');
        $recordedChecksum = (string) ($version?->provenance['artifact_checksum'] ?? ($trainingJob?->result['artifact_checksum'] ?? ''));
        $checksumOk = $version instanceof MlModelVersion
            && (bool) preg_match('/^[a-fA-F0-9]{64}$/', $versionChecksum)
            && trim((string) $version->artifact_path) !== ''
            && ($recordedChecksum === '' || hash_equals(strtolower($versionChecksum), strtolower($recordedChecksum)));
        $checks[] = $this->checkItem(
            'artifact_checksum_valid',
            'Checksum SHA-256 artefak model valid dan konsisten',
            $checksumOk,
            $checksumOk ? 'Checksum 64-hex artefak valid dan selaras dengan provenance.' : 'Checksum artefak tidak valid atau tidak konsisten.',
            'PUBLICATION_CHECKSUM_INVALID'
        );

        // 5. Dataset & dataset version valid
        $dsStatus = strtolower((string) ($dsVersion?->status ?? ''));
        $datasetParentStatus = strtolower((string) ($dataset?->status ?? ''));
        $latestValidationStatus = $dsVersion !== null
            ? strtolower((string) ($dsVersion->validations()->latest('id')->value('status') ?? ''))
            : '';
        $qualityOverallStatus = strtoupper((string) ($dsVersion?->metadata['data_quality_report']['overall_status'] ?? ''));
        $datasetValid = $dsVersion !== null
            && $dataset !== null
            && $dataset->deleted_at === null
            && in_array($dsStatus, ['validated', 'approved', 'imported'], true)
            && ! in_array($datasetParentStatus, ['invalid', 'failed', 'needs_review'], true)
            && $latestValidationStatus !== 'failed'
            && $qualityOverallStatus !== 'FAIL';
        $checks[] = $this->checkItem(
            'dataset_valid',
            'Dataset dan dataset version masih valid',
            $datasetValid,
            $datasetValid
                ? "Dataset version #{$dsVersion->id} valid ({$dsVersion->status})."
                : ($qualityOverallStatus === 'FAIL'
                    ? 'Kualitas data sumber pada pemeriksaan 8-dimensi berstatus FAIL sehingga publikasi ditolak.'
                    : 'Dataset atau dataset version belum tervalidasi, dihapus, atau tidak valid.'),
            'PUBLICATION_DATASET_INVALID'
        );

        // 6. Dataset not rejected, invalid, or superseded
        $dsApprovalStatus = strtolower((string) ($dsVersion?->metadata['approval_status'] ?? ''));
        $dsGovStatus = strtoupper((string) ($dsVersion?->metadata['governance_status'] ?? ''));
        $datasetNotBlocked = $dsVersion !== null
            && $dataset !== null
            && ! in_array($dsStatus, ['rejected', 'invalid', 'superseded'], true)
            && ! in_array($datasetParentStatus, ['rejected', 'invalid', 'superseded'], true)
            && ! in_array($dsGovStatus, ['REJECTED', 'INVALID', 'SUPERSEDED'], true)
            && $dsApprovalStatus !== 'rejected';
        $checks[] = $this->checkItem(
            'dataset_not_blocked',
            'Dataset bukan rejected, invalid, atau superseded',
            $datasetNotBlocked,
            $datasetNotBlocked ? 'Status tata kelola dataset bersih.' : 'Dataset berstatus rejected, invalid, atau superseded sehingga publikasi ditolak.',
            'PUBLICATION_DATASET_REJECTED_OR_SUPERSEDED'
        );

        // 7. Zero PII detection (dataset metadata + output scan)
        $dsPiiDetected = (bool) ($dsVersion?->metadata['data_quality_report']['pii_detection']['detected'] ?? false);
        $piiClean = ! $dsPiiDetected;
        $piiDetail = $dsPiiDetected
            ? 'Dataset version memiliki flag pii_detection.detected = true.'
            : 'Dataset dan payload publik bebas PII.';
        if ($piiClean) {
            try {
                $this->geoValidator->assertNoPii([
                    'title' => $publication->title,
                    'summary' => $publication->summary,
                    'evaluation_summary' => $publication->evaluation_summary,
                    'public_payload' => $publication->public_payload,
                ], 'publication');
            } catch (\RuntimeException $exception) {
                $piiClean = false;
                $piiDetail = $exception->getMessage();
            }
        }
        $checks[] = $this->checkItem(
            'no_pii',
            'Bebas PII dan informasi identifikasi personal',
            $piiClean,
            $piiDetail,
            'PUBLICATION_PII_DETECTED'
        );

        // 8. Output provenance traceability, source verification, and non-fixture enforcement
        $dsMeta = is_array($dsVersion?->metadata) ? $dsVersion->metadata : [];
        $dsProv = is_array($dsMeta['provenance'] ?? null)
            ? $dsMeta['provenance']
            : (is_array($dsMeta['dataset_contract']['provenance'] ?? null) ? $dsMeta['dataset_contract']['provenance'] : []);
        $classification = null;
        if ($dsVersion instanceof DatasetVersion && $dataset instanceof \App\Models\Dataset) {
            $classification = app(DatasetGovernanceService::class)->resolveDatasetClassification(
                $dataset,
                $dsVersion,
                [],
                is_array($dsMeta['dataset_contract'] ?? null) ? $dsMeta['dataset_contract'] : [],
                $dsProv,
            );
        } else {
            $classification = (string) ($version?->provenance['dataset_classification'] ?? 'UNKNOWN');
        }
        $isFixtureOrSim = in_array(strtoupper((string) $classification), ['TEST_FIXTURE', 'SIMULATED'], true);
        $sourceVerifiedFlag = $dsMeta['dataset_contract']['source_verified'] ?? true;
        $officialProvenanceOk = $classification !== 'OFFICIAL'
            || ($dsProv === [] || ($dsProv['is_official_provenance_complete'] ?? true) === true);

        $provenanceChainOk = $version !== null
            && $dsVersion !== null
            && ($version->dataset_version_id === null || (int) $version->dataset_version_id === (int) $dsVersion->id)
            && ($trainingJob === null || (int) $trainingJob->candidate_model_version_id === (int) $version->id)
            && ($predictionJob === null || (int) $predictionJob->model_version_id === (int) $version->id);

        $provenanceOk = $provenanceChainOk && ! $isFixtureOrSim && ($sourceVerifiedFlag !== false) && $officialProvenanceOk;
        $provenanceDetail = match (true) {
            ! $provenanceChainOk => 'Relasi provenance antar dataset, training, model, dan hasil prediksi tidak konsisten.',
            $isFixtureOrSim => "Dataset bertipe {$classification} (data uji/simulasi) dilarang dipublikasikan sebagai wawasan publik resmi.",
            $sourceVerifiedFlag === false => 'Sumber dataset berstatus belum terverifikasi sehingga tidak layak untuk publikasi resmi.',
            ! $officialProvenanceOk => 'Dataset bertipe OFFICIAL belum memiliki kelengkapan field provenance wajib.',
            default => 'Rantai provenance dataset version, sumber resmi, model version, dan job terverifikasi.',
        };
        $provenanceErrorCode = $isFixtureOrSim ? 'PUBLICATION_FIXTURE_OR_SIMULATED_FORBIDDEN' : 'PUBLICATION_PROVENANCE_BROKEN';

        $checks[] = $this->checkItem(
            'provenance_verified',
            'Provenance dataset -> training -> model -> output dan status sumber resmi terverifikasi',
            $provenanceOk,
            $provenanceDetail,
            $provenanceErrorCode
        );

        // 9. Sector & target alignment
        $expectedSector = self::CANONICAL_TARGETS[$targetSlug]['sector'] ?? null;
        $alignmentOk = $expectedSector !== null
            && $sectorSlug === $expectedSector
            && $sector !== null
            && $sector->slug === $sectorSlug
            && $target !== null
            && (int) $target->sector_id === (int) $sector->id
            && $version !== null
            && ($version->sector_id === null || (int) $version->sector_id === (int) $sector->id)
            && ($version->target_id === null || (int) $version->target_id === (int) $target->id);
        $checks[] = $this->checkItem(
            'sector_target_aligned',
            'Sektor dan target publikasi konsisten di seluruh relasi',
            $alignmentOk,
            $alignmentOk ? "Sektor '{$sectorSlug}' dan target '{$targetSlug}' selaras." : 'Ketidakcocokan sektor/target pada metadata atau relasi model.',
            'PUBLICATION_SECTOR_TARGET_MISMATCH'
        );

        // 10. Pipeline version compatibility
        $pipelineVersion = (string) ($publication->pipeline_version ?: ($version?->pipeline_version ?? ''));
        $pipelineOk = $pipelineVersion !== ''
            && (in_array($pipelineVersion, self::SUPPORTED_PIPELINE_VERSIONS, true)
                || ($pipeline !== null && $pipelineVersion === (string) ($pipeline['pipeline_version'] ?? '')));
        $checks[] = $this->checkItem(
            'pipeline_version_compatible',
            'Pipeline version kompatibel dengan registry kanonik',
            $pipelineOk,
            $pipelineOk ? "Pipeline version '{$pipelineVersion}' kompatibel." : "Pipeline version '{$pipelineVersion}' tidak kompatibel atau kosong.",
            'PUBLICATION_PIPELINE_INCOMPATIBLE'
        );

        // 11. Data period & source present
        $periodOk = trim((string) $publication->data_period) !== '' && trim((string) $publication->data_source) !== '';
        $checks[] = $this->checkItem(
            'period_and_source_present',
            'Periode data dan sumber resmi tercantum',
            $periodOk,
            $periodOk ? "Periode '{$publication->data_period}' dari '{$publication->data_source}'." : 'Periode data atau sumber data belum diisi.',
            'PUBLICATION_PERIOD_OR_SOURCE_MISSING'
        );

        // 12. Analysis timestamp present
        $analyzedOk = $publication->analyzed_at !== null && $publication->analyzed_at->lessThanOrEqualTo(now()->addDay());
        $checks[] = $this->checkItem(
            'analysis_timestamp_present',
            'Waktu analisis (analyzed_at) tercatat valid',
            $analyzedOk,
            $analyzedOk ? 'Waktu analisis tercatat valid.' : 'Waktu analisis belum tercatat atau tidak valid.',
            'PUBLICATION_TIMESTAMP_MISSING'
        );

        // 13. Zero unresolved critical/blocking warnings
        $rawWarnings = array_merge(
            is_array($trainingJob?->result['warnings'] ?? null) ? $trainingJob->result['warnings'] : [],
            is_array($publication->evaluation_summary['critical_warnings'] ?? null) ? $publication->evaluation_summary['critical_warnings'] : [],
        );
        $blockingWarnings = [];
        foreach ($rawWarnings as $warning) {
            if (is_array($warning)
                && in_array(strtolower((string) ($warning['severity'] ?? '')), ['critical', 'blocking', 'fatal'], true)
                && ! (bool) ($warning['resolved'] ?? false)) {
                $blockingWarnings[] = (string) ($warning['message'] ?? $warning['code'] ?? 'Critical warning');
            } elseif (is_string($warning) && (str_contains(strtoupper($warning), 'CRITICAL') || str_contains(strtoupper($warning), 'BLOCKED'))) {
                $blockingWarnings[] = $warning;
            }
        }
        $warningsOk = $blockingWarnings === [];
        $checks[] = $this->checkItem(
            'no_critical_warnings',
            'Tidak ada critical atau blocking warning yang belum diselesaikan',
            $warningsOk,
            $warningsOk ? 'Tidak ada critical warning aktif.' : implode('; ', $blockingWarnings),
            'PUBLICATION_CRITICAL_WARNING'
        );

        // 14. Geospatial RFC 7946 validation if has_geojson === true or GeoJSON passed
        $geoOk = true;
        $geoDetail = 'Publikasi non-spasial tidak menyertakan layer GeoJSON.';
        if ($publication->has_geojson || $geoJson !== null) {
            if ($geoJson === null) {
                $geoOk = false;
                $geoDetail = 'has_geojson aktif tetapi payload GeoJSON tidak tersedia atau gagal dimuat.';
            } else {
                $geoRes = $this->geoValidator->validateFeatureCollection($geoJson);
                $geoOk = $geoRes['valid'];
                $geoDetail = $geoOk
                    ? "GeoJSON valid ({$geoRes['feature_count']} features, bebas PII, koordinat RFC 7946)."
                    : implode('; ', $geoRes['errors']);
            }
        }
        $checks[] = $this->checkItem(
            'geospatial_validation',
            'Validasi GeoJSON (RFC 7946, CRS WGS84, bebas PII)',
            $geoOk,
            $geoDetail,
            'PUBLICATION_GEOJSON_INVALID'
        );

        // 15. Methodology & limitations documentation present
        $docsOk = trim((string) $publication->methodology) !== '' && trim((string) $publication->limitations) !== '';
        $checks[] = $this->checkItem(
            'methodology_and_limitations',
            'Dokumentasi metodologi, interpretasi, dan keterbatasan tersedia',
            $docsOk,
            $docsOk ? 'Metodologi dan keterbatasan analisis terisi lengkap.' : 'Metodologi atau catatan keterbatasan publikasi wajib diisi.',
            'PUBLICATION_DOCUMENTATION_MISSING'
        );

        // 16. Target-specific algorithm & governance checks
        [$specificOk, $specificDetail] = $this->evaluateTargetSpecificRules($targetSlug, $publication, $version);
        $checks[] = $this->checkItem(
            'target_specific_requirements',
            'Persyaratan khusus target/algoritma terpenuhi',
            $specificOk,
            $specificDetail,
            'PUBLICATION_TARGET_REQUIREMENT_FAILED'
        );

        $failed = array_values(array_filter($checks, static fn (array $c): bool => ! $c['passed']));

        return [
            'passed' => $failed === [],
            'total_checks' => count($checks),
            'passed_checks' => count($checks) - count($failed),
            'failed_checks' => count($failed),
            'primary_error_code' => $failed[0]['error_code'] ?? null,
            'blocking_reasons' => array_map(
                static fn (array $c): array => [
                    'key' => $c['key'],
                    'code' => $c['error_code'],
                    'message' => $c['detail'],
                ],
                $failed,
            ),
            'checks' => $checks,
            'evaluated_target' => $targetSlug,
            'algorithm' => $publication->algorithm,
            'provenance_summary' => [
                'dataset_classification' => $classification,
                'is_fixture_or_simulated' => $isFixtureOrSim,
                'is_official_provenance_complete' => $officialProvenanceOk,
                'source_catalog_key' => $dsProv['source_catalog_key'] ?? ($dsMeta['source_catalog_key'] ?? null),
                'data_quality_status' => $qualityOverallStatus !== '' ? $qualityOverallStatus : ($latestValidationStatus ?: 'not_validated'),
            ],
            'assessed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function evaluateTargetSpecificRules(
        string $targetSlug,
        MlPublication $publication,
        ?MlModelVersion $version,
    ): array {
        $eval = is_array($publication->evaluation_summary) ? $publication->evaluation_summary : [];
        $metrics = is_array($version?->metrics ?? null) ? array_merge($version->metrics, $eval) : $eval;
        $payload = is_array($publication->public_payload) ? $publication->public_payload : [];
        $notesText = strtolower(trim((string) $publication->methodology . ' ' . (string) $publication->limitations . ' ' . (string) ($eval['cluster_interpretation'] ?? '')));

        if (in_array($targetSlug, ['population_cluster', 'agriculture_region_cluster', 'health_region_cluster'], true)) {
            $centroids = $eval['centroids'] ?? $payload['centroids'] ?? $payload['cluster_profiles'] ?? null;
            $clusterCount = $eval['cluster_count'] ?? (is_array($centroids) ? count($centroids) : ($metrics['n_clusters'] ?? null));
            $hasMetrics = is_numeric($metrics['silhouette_score'] ?? null)
                && (is_numeric($metrics['davies_bouldin_index'] ?? null) || is_numeric($metrics['inertia'] ?? null));
            $hasInterpretation = trim((string) ($eval['cluster_interpretation'] ?? '')) !== ''
                || (is_array($payload['cluster_profiles'] ?? null) && $payload['cluster_profiles'] !== []);
            $hasNonRiskDisclaimer = str_contains($notesText, 'bukan') && (str_contains($notesText, 'risiko') || str_contains($notesText, 'peringkat'));

            if (! is_numeric($clusterCount) || (int) $clusterCount < 2) {
                return [false, 'Publikasi K-Means wajib mencantumkan informasi jumlah cluster minimal 2.'];
            }
            if (! is_array($centroids) || $centroids === []) {
                return [false, 'Publikasi K-Means wajib menyertakan ringkasan centroid atau karakteristik cluster.'];
            }
            if (! $hasInterpretation) {
                return [false, 'Publikasi K-Means wajib menyertakan interpretasi tiap cluster.'];
            }
            if (! $hasMetrics) {
                return [false, 'Publikasi K-Means wajib menyertakan evaluation metrics (silhouette_score dan davies_bouldin_index atau inertia).'];
            }
            if (! $hasNonRiskDisclaimer) {
                return [false, 'Publikasi K-Means wajib menjelaskan bahwa label cluster bukan tingkat risiko atau peringkat otomatis.'];
            }

            return [true, 'Seluruh syarat publikasi K-Means (jumlah cluster, centroid/profil, interpretasi, metrik, disclaimer non-risiko) terpenuhi.'];
        }

        if ($targetSlug === 'population_forecast') {
            $histPeriod = $eval['historical_period'] ?? $payload['historical_period'] ?? null;
            $forecastPeriod = $eval['forecast_period'] ?? $payload['forecast_period'] ?? null;
            $hasMetrics = is_numeric($metrics['mae'] ?? null) && is_numeric($metrics['rmse'] ?? null);
            $hasResiduals = is_array($metrics['residual_diagnostics'] ?? null) && $metrics['residual_diagnostics'] !== [];

            if (trim((string) $histPeriod) === '' || trim((string) $forecastPeriod) === '') {
                return [false, 'Publikasi SARIMAX wajib mencantumkan historical_period dan forecast_period.'];
            }
            if (! $hasMetrics || ! $hasResiduals) {
                return [false, 'Publikasi SARIMAX wajib menyertakan evaluasi temporal (mae, rmse) dan residual_diagnostics.'];
            }

            return [true, 'Seluruh syarat publikasi SARIMAX (periode historis, periode prediksi, evaluasi temporal, diagnostik residual, keterbatasan) terpenuhi.'];
        }

        if ($targetSlug === 'education_indicator_rf') {
            $targetCol = $eval['target_column'] ?? $eval['predicted_indicator'] ?? ($version?->parameters['target_column'] ?? null);
            $importance = $metrics['feature_importance'] ?? $metrics['feature_importances'] ?? null;
            $hasReg = is_numeric($metrics['mae'] ?? null) && is_numeric($metrics['rmse'] ?? null) && is_numeric($metrics['r2'] ?? null);
            $hasCls = is_numeric($metrics['accuracy'] ?? null) && (is_numeric($metrics['f1_score'] ?? null) || is_numeric($metrics['macro_f1'] ?? null));
            $noLeakage = ($metrics['leakage_detected'] ?? false) !== true && ($version?->parameters['exclude_derived_leakage'] ?? true) !== false;

            if (trim((string) $targetCol) === '') {
                return [false, 'Publikasi Random Forest Pendidikan wajib mencantumkan indikator/label yang diprediksi.'];
            }
            if (! $hasReg && ! $hasCls) {
                return [false, 'Publikasi Random Forest Pendidikan wajib mencantumkan metrik evaluasi regresi atau klasifikasi.'];
            }
            if (! is_array($importance) || $importance === []) {
                return [false, 'Publikasi Random Forest Pendidikan wajib menyertakan feature_importance.'];
            }
            if (! $noLeakage) {
                return [false, 'Publikasi Random Forest Pendidikan gagal pemeriksaan data leakage.'];
            }

            return [true, 'Seluruh syarat publikasi Random Forest Pendidikan (target, metrik, feature importance, anti-leakage) terpenuhi.'];
        }

        if ($targetSlug === 'disaster_risk_classification') {
            $labelSource = $eval['label_source'] ?? $payload['label_source'] ?? null;
            $importance = $metrics['feature_importance'] ?? $metrics['feature_importances'] ?? null;
            $hasCls = is_numeric($metrics['accuracy'] ?? null)
                && (is_numeric($metrics['f1_score'] ?? null) || is_numeric($metrics['macro_f1'] ?? null))
                && is_array($metrics['confusion_matrix'] ?? null)
                && $metrics['confusion_matrix'] !== [];
            $featuresUsed = is_array($version?->parameters['features'] ?? null)
                ? array_map('strtolower', $version->parameters['features'])
                : [];
            $leakCols = array_intersect($featuresUsed, self::POST_EVENT_LEAKAGE_FEATURES);
            $antiLeakageOk = $leakCols === []
                && ($metrics['leakage_detected'] ?? false) !== true
                && ($version?->parameters['exclude_post_event_leakage'] ?? true) !== false;
            $hasOfficialWarning = str_contains($notesText, 'bukan') && str_contains($notesText, 'peringatan resmi');

            if (trim((string) $labelSource) === '') {
                return [false, 'Publikasi klasifikasi kebencanaan wajib menyertakan sumber label risiko resmi.'];
            }
            if (! $hasCls || ! is_array($importance) || $importance === []) {
                return [false, 'Publikasi klasifikasi kebencanaan wajib menyertakan metrik klasifikasi (accuracy, f1, confusion_matrix) dan feature_importance.'];
            }
            if (! $antiLeakageOk) {
                return [false, 'Publikasi kebencanaan ditolak karena gagal pemeriksaan anti-post-event leakage.'];
            }
            if (! $hasOfficialWarning) {
                return [false, 'Publikasi kebencanaan wajib mencantumkan peringatan bahwa hasil model bukan peringatan resmi bencana.'];
            }

            return [true, 'Seluruh syarat publikasi Random Forest Classifier Kebencanaan terpenuhi.'];
        }

        return [false, 'Target publikasi tidak memiliki aturan verifikasi kanonik.'];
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
