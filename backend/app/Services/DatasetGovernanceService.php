<?php

namespace App\Services;

use App\Models\Dataset;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlTarget;

/**
 * Shared Dataset Contract, Lifecycle Status Mapping, and Training Eligibility Engine.
 */
class DatasetGovernanceService
{
    public const STATUS_UPLOADED = 'UPLOADED';
    public const STATUS_VALIDATING = 'VALIDATING';
    public const STATUS_VALID = 'VALID';
    public const STATUS_INVALID = 'INVALID';
    public const STATUS_NEEDS_REVIEW = 'NEEDS_REVIEW';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_SUPERSEDED = 'SUPERSEDED';

    public const ELIGIBILITY_READY_FOR_REVIEW = 'READY_FOR_REVIEW';
    public const ELIGIBILITY_APPROVED_FOR_TRAINING = 'APPROVED_FOR_TRAINING';
    public const ELIGIBILITY_NEEDS_REVIEW = 'NEEDS_REVIEW';
    public const ELIGIBILITY_INSUFFICIENT_DATA = 'INSUFFICIENT_DATA';
    public const ELIGIBILITY_NO_DATA = 'NO_DATA';
    public const ELIGIBILITY_INVALID = 'INVALID';
    public const ELIGIBILITY_BLOCKED = 'BLOCKED';

    public const CLASS_OFFICIAL = 'OFFICIAL';
    public const CLASS_PUBLIC_SECONDARY = 'PUBLIC_SECONDARY';
    public const CLASS_INTERNAL_AGGREGATE = 'INTERNAL_AGGREGATE';
    public const CLASS_TEST_FIXTURE = 'TEST_FIXTURE';
    public const CLASS_SIMULATED = 'SIMULATED';

    /** @var array<int, string> */
    public const CLASSIFICATIONS = [
        self::CLASS_OFFICIAL,
        self::CLASS_PUBLIC_SECONDARY,
        self::CLASS_INTERNAL_AGGREGATE,
        self::CLASS_TEST_FIXTURE,
        self::CLASS_SIMULATED,
    ];

    /** @var array<int, string> */
    public const OFFICIAL_REQUIRED_PROVENANCE_FIELDS = [
        'source_agency',
        'source_dataset_name',
        'source_url',
        'source_license',
        'geographic_coverage',
        'administrative_level',
        'reference_period',
        'file_checksum_sha256',
    ];

    public static function mapLifecycleStatus(
        string $versionStatus,
        ?string $validationStatus = null,
        ?string $explicitApprovalStatus = null,
    ): string {
        $normalized = strtolower(trim($versionStatus));
        $explicit = $explicitApprovalStatus ? strtoupper(trim($explicitApprovalStatus)) : null;

        if ($normalized === 'superseded' || $explicit === self::STATUS_SUPERSEDED) {
            return self::STATUS_SUPERSEDED;
        }
        if ($normalized === 'rejected' || $explicit === self::STATUS_REJECTED) {
            return self::STATUS_REJECTED;
        }
        if (in_array($normalized, ['approved', 'imported'], true) || $explicit === self::STATUS_APPROVED) {
            return self::STATUS_APPROVED;
        }
        if ($normalized === 'validating') {
            return self::STATUS_VALIDATING;
        }
        if ($normalized === 'invalid' || $validationStatus === 'failed') {
            return $normalized === 'needs_review' ? self::STATUS_NEEDS_REVIEW : self::STATUS_INVALID;
        }
        if ($normalized === 'needs_review') {
            return self::STATUS_NEEDS_REVIEW;
        }
        if ($normalized === 'validated' || $validationStatus === 'passed') {
            return self::STATUS_VALID;
        }

        return self::STATUS_UPLOADED;
    }

    /**
     * Build a standardized governance Dataset Contract without storing raw PII.
     *
     * @param  array<string, mixed>  $contractInput
     * @param  array<string, mixed>|null  $validationResult
     * @return array<string, mixed>
     */
    public function buildContract(
        Dataset $dataset,
        DatasetVersion $version,
        array $contractInput = [],
        ?array $validationResult = null,
    ): array {
        $existing = is_array($version->metadata['dataset_contract'] ?? null)
            ? $version->metadata['dataset_contract']
            : [];
        $targetSlug = $version->metadata['target_slug']
            ?? $dataset->metadata['target_slug']
            ?? ($version->target_id ? MlTarget::query()->whereKey($version->target_id)->value('slug') : null);
        $targetRecord = $targetSlug ? MlTarget::query()->where('slug', $targetSlug)->first() : null;

        $sourceOrg = trim((string) ($contractInput['source_organization']
            ?? $existing['source_organization']
            ?? $dataset->source
            ?? ''));
        $sourceRef = trim((string) ($contractInput['source_reference']
            ?? $existing['source_reference']
            ?? ''));
        $sourceVerified = array_key_exists('source_verified', $contractInput)
            ? (bool) $contractInput['source_verified']
            : ($existing['source_verified'] ?? ($sourceOrg !== '' && ! str_contains(strtolower($sourceOrg), 'unverified')));

        $periodStart = $contractInput['period_start'] ?? $existing['period_start'] ?? $dataset->period_year;
        $periodEnd = $contractInput['period_end'] ?? $existing['period_end'] ?? $dataset->period_year;
        $geoLevel = $contractInput['geographic_level'] ?? $existing['geographic_level'] ?? ($dataset->region_scope ? 'regency' : null);
        $scheme = $contractInput['region_code_scheme']
            ?? ($validationResult['data_quality_report']['region_code_summary']['scheme_detected'] ?? null)
            ?? $existing['region_code_scheme']
            ?? 'bps';

        $approvalStatus = self::mapLifecycleStatus(
            (string) $version->status,
            $validationResult['status'] ?? null,
            $contractInput['approval_status'] ?? ($existing['approval_status'] ?? null),
        );

        $schemaCols = $validationResult['column_schema'] ?? ($version->metadata['column_schema'] ?? $existing['column_schema'] ?? []);
        $featureList = array_values(array_map(
            fn (array $col) => (string) ($col['name'] ?? ''),
            array_filter($schemaCols, fn ($c) => is_array($c) && ! empty($c['name'])),
        ));

        $provenance = $this->buildProvenanceRecord(
            $dataset,
            $version,
            array_merge($contractInput, [
                'target_slug' => $targetSlug,
                'source_organization' => $sourceOrg,
                'source_reference' => $sourceRef,
                'source_verified' => $sourceVerified,
                'approval_status' => $approvalStatus,
                'column_schema' => $schemaCols,
            ]),
            $validationResult,
        );

        return [
            'dataset_name' => $dataset->title,
            'sector' => $dataset->category,
            'target' => $targetSlug,
            'source_organization' => $sourceOrg !== '' ? $sourceOrg : null,
            'source_reference' => $sourceRef !== '' ? $sourceRef : null,
            'source_verified' => $sourceOrg !== '' ? $sourceVerified : false,
            'source_catalog_key' => $provenance['source_catalog_key'] ?? null,
            'dataset_classification' => $provenance['dataset_classification'],
            'provenance' => $provenance,
            'period_start' => $periodStart !== null ? (int) $periodStart : null,
            'period_end' => $periodEnd !== null ? (int) $periodEnd : null,
            'geographic_level' => $geoLevel,
            'region_code_scheme' => $scheme,
            'row_count' => $validationResult['checked_rows'] ?? $version->row_count ?? ($existing['row_count'] ?? null),
            'column_schema' => $schemaCols,
            'feature_list' => $featureList !== [] ? $featureList : ($existing['feature_list'] ?? []),
            'target_definition' => [
                'target_slug' => $targetSlug,
                'task_type' => $targetRecord?->task_type ?? $version->task_type ?? $dataset->task_type,
                'algorithms' => $targetRecord?->algorithms ?? [],
            ],
            'missing_value_policy' => $contractInput['missing_value_policy']
                ?? $existing['missing_value_policy']
                ?? 'strict_reject_required_exclude_incomplete_optional_never_zero_fill',
            'data_quality_report' => $validationResult['data_quality_report']
                ?? ($existing['data_quality_report'] ?? null),
            'pii_scan_result' => $validationResult['data_quality_report']['pii_detection']
                ?? ($existing['pii_scan_result'] ?? null),
            'license_basis' => $provenance['source_license'],
            'checksum' => $version->checksum,
            'uploaded_by' => $dataset->uploaded_by,
            'validation_timestamp' => isset($validationResult['finished_at'])
                ? (string) $validationResult['finished_at']
                : ($existing['validation_timestamp'] ?? null),
            'approval_status' => $approvalStatus,
        ];
    }

    /**
     * Build complete 21-field Dataset Provenance Governance record for immutable versioning and training trace.
     *
     * @param  array<string, mixed>  $contractInput
     * @param  array<string, mixed>|null  $validationResult
     * @return array<string, mixed>
     */
    public function buildProvenanceRecord(
        Dataset $dataset,
        DatasetVersion $version,
        array $contractInput = [],
        ?array $validationResult = null,
    ): array {
        $vMeta = is_array($version->metadata) ? $version->metadata : [];
        $existingProv = is_array($vMeta['provenance'] ?? null)
            ? $vMeta['provenance']
            : (is_array($vMeta['dataset_contract']['provenance'] ?? null) ? $vMeta['dataset_contract']['provenance'] : []);
        $existingContract = is_array($vMeta['dataset_contract'] ?? null) ? $vMeta['dataset_contract'] : [];

        $sourceAgency = $this->firstNonEmptyString([
            $contractInput['source_agency'] ?? null,
            $contractInput['source_organization'] ?? null,
            $existingProv['source_agency'] ?? null,
            $existingContract['source_organization'] ?? null,
            $dataset->source,
        ]);
        $sourceDatasetName = $this->firstNonEmptyString([
            $contractInput['source_dataset_name'] ?? null,
            $existingProv['source_dataset_name'] ?? null,
            $dataset->title,
        ]);
        $sourceUrl = $this->firstNonEmptyString([
            $contractInput['source_url'] ?? null,
            $existingProv['source_url'] ?? null,
        ]);
        $sourcePubDate = $this->firstNonEmptyString([
            $contractInput['source_publication_date'] ?? null,
            $existingProv['source_publication_date'] ?? null,
        ]);
        $sourceAccessedAt = $this->firstNonEmptyString([
            $contractInput['source_accessed_at'] ?? null,
            $existingProv['source_accessed_at'] ?? null,
            $version->created_at?->toIso8601String(),
        ]);
        $sourceLicense = $this->firstNonEmptyString([
            $contractInput['source_license'] ?? null,
            $contractInput['license_basis'] ?? null,
            $existingProv['source_license'] ?? null,
            $existingContract['license_basis'] ?? null,
        ]);
        $sourceDocRef = $this->firstNonEmptyString([
            $contractInput['source_document_reference'] ?? null,
            $contractInput['source_reference'] ?? null,
            $existingProv['source_document_reference'] ?? null,
            $existingContract['source_reference'] ?? null,
        ]);
        $dataOwner = $this->firstNonEmptyString([
            $contractInput['data_owner'] ?? null,
            $existingProv['data_owner'] ?? null,
            $sourceAgency,
        ]);
        $geoCoverage = $this->firstNonEmptyString([
            $contractInput['geographic_coverage'] ?? null,
            $existingProv['geographic_coverage'] ?? null,
            $dataset->region_scope,
        ]);
        $adminLevel = $this->firstNonEmptyString([
            $contractInput['administrative_level'] ?? null,
            $contractInput['geographic_level'] ?? null,
            $existingProv['administrative_level'] ?? null,
            $existingContract['geographic_level'] ?? null,
            'kabupaten_kota',
        ]);
        $referencePeriod = $this->firstNonEmptyString([
            $contractInput['reference_period'] ?? null,
            $existingProv['reference_period'] ?? null,
            $dataset->period_year !== null ? (string) $dataset->period_year : null,
        ]);
        $indicatorDefs = $contractInput['indicator_definitions']
            ?? $existingProv['indicator_definitions']
            ?? $contractInput['unit_definitions']
            ?? [];
        if (! is_array($indicatorDefs)) {
            $indicatorDefs = [];
        }

        $columnSchema = $validationResult['column_schema']
            ?? ($contractInput['column_schema'] ?? ($vMeta['column_schema'] ?? ($existingProv['column_schema'] ?? [])));
        $classification = $this->resolveDatasetClassification(
            $dataset,
            $version,
            $contractInput,
            $existingContract,
            $existingProv,
        );

        $acquisitionMethod = $this->firstNonEmptyString([
            $contractInput['acquisition_method'] ?? null,
            $existingProv['acquisition_method'] ?? null,
            $classification === self::CLASS_TEST_FIXTURE ? 'test_fixture'
                : ($classification === self::CLASS_SIMULATED ? 'simulated_fixture' : 'manual_upload'),
        ]);

        $verificationStatus = $this->firstNonEmptyString([
            $contractInput['verification_status'] ?? null,
            $existingProv['verification_status'] ?? null,
            in_array($classification, [self::CLASS_TEST_FIXTURE, self::CLASS_SIMULATED], true)
                ? $classification
                : (($contractInput['source_verified'] ?? $existingContract['source_verified'] ?? false)
                    ? 'METADATA_VERIFIED'
                    : 'DISCOVERED'),
        ]);

        $latestVal = $version->validations()->latest('id')->first();
        $validationStatus = $validationResult['data_quality_report']['overall_status']
            ?? $validationResult['status']
            ?? ($latestVal?->status)
            ?? ($vMeta['data_quality_report']['overall_status'] ?? null)
            ?? ($existingProv['validation_status'] ?? 'not_validated');

        $record = [
            'source_catalog_key' => $contractInput['source_catalog_key']
                ?? $existingProv['source_catalog_key']
                ?? ($vMeta['source_catalog_key'] ?? ($dataset->metadata['source_catalog_key'] ?? null)),
            'source_agency' => $sourceAgency,
            'source_dataset_name' => $sourceDatasetName,
            'source_url' => $sourceUrl,
            'source_download_url' => $contractInput['source_download_url'] ?? ($existingProv['source_download_url'] ?? null),
            'source_publication_date' => $sourcePubDate,
            'source_accessed_at' => $sourceAccessedAt,
            'source_license' => $sourceLicense,
            'source_document_reference' => $sourceDocRef,
            'data_owner' => $dataOwner,
            'geographic_coverage' => $geoCoverage,
            'administrative_level' => $adminLevel,
            'reference_period' => $referencePeriod,
            'indicator_definitions' => $indicatorDefs,
            'original_filename' => $version->original_name ?? $dataset->original_name,
            'file_format' => strtolower((string) ($version->format ?? $dataset->format)),
            'file_checksum_sha256' => $version->checksum ?? $dataset->checksum,
            'record_count' => $validationResult['checked_rows'] ?? $version->row_count ?? ($existingProv['record_count'] ?? null),
            'column_schema' => $columnSchema,
            'acquisition_method' => $acquisitionMethod,
            'verification_status' => $verificationStatus,
            'validation_status' => $validationStatus,
            'dataset_classification' => $classification,
        ];

        $missingOfficial = $this->findMissingOfficialProvenanceFields($record);
        $record['provenance_missing_fields'] = $missingOfficial;
        $record['is_official_provenance_complete'] = $classification === self::CLASS_OFFICIAL && $missingOfficial === [];
        $record['simulation_warning'] = $classification === self::CLASS_SIMULATED
            ? 'Dataset ini bertipe SIMULATED dan hanya boleh dipakai untuk pengujian internal.'
            : ($classification === self::CLASS_TEST_FIXTURE
                ? 'Dataset ini bertipe TEST_FIXTURE dan bukan data statistik resmi Aceh.'
                : null);

        return $record;
    }

    /**
     * Resolve dataset classification strictly, preventing fixture/simulated data from posing as OFFICIAL.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existingContract
     * @param  array<string, mixed>  $existingProv
     */
    public function resolveDatasetClassification(
        Dataset $dataset,
        DatasetVersion $version,
        array $input = [],
        array $existingContract = [],
        array $existingProv = [],
    ): string {
        $textSignals = implode(' ', array_filter([
            (string) ($dataset->title ?? ''),
            (string) ($dataset->source ?? ''),
            (string) ($version->original_name ?? ''),
            (string) ($input['source_agency'] ?? ''),
            (string) ($input['source_organization'] ?? ''),
            (string) ($input['source_reference'] ?? ''),
            (string) ($input['source_document_reference'] ?? ''),
            (string) ($input['source_dataset_name'] ?? ''),
            (string) ($existingProv['source_document_reference'] ?? ''),
            (string) ($existingContract['source_organization'] ?? ''),
        ]));
        $lower = strtolower($textSignals);

        if (
            str_contains($lower, 'test_fixture_not_official_data')
            || str_contains($lower, 'format_example_not_official_data')
            || str_contains($lower, 'test_fixture')
            || str_contains($lower, 'dummy')
            || preg_match('/\b(fixture|mock)\b/', $lower) === 1
        ) {
            return self::CLASS_TEST_FIXTURE;
        }

        if (
            str_contains($lower, 'simulated')
            || str_contains($lower, 'simulasi')
            || str_contains($lower, 'synthetic')
        ) {
            return self::CLASS_SIMULATED;
        }

        $requested = strtoupper(trim((string) (
            $input['dataset_classification']
            ?? $existingProv['dataset_classification']
            ?? $existingContract['dataset_classification']
            ?? ($dataset->metadata['dataset_classification'] ?? '')
        )));

        if (in_array($requested, self::CLASSIFICATIONS, true)) {
            return $requested;
        }

        $catalogKey = trim((string) (
            $input['source_catalog_key']
            ?? $existingProv['source_catalog_key']
            ?? ($dataset->metadata['source_catalog_key'] ?? '')
        ));
        if ($catalogKey !== '' && ($input['source_url'] ?? $existingProv['source_url'] ?? '') !== '') {
            return self::CLASS_OFFICIAL;
        }

        $sourceOrg = trim((string) ($input['source_agency'] ?? $input['source_organization'] ?? $dataset->source ?? ''));
        if ($sourceOrg !== '') {
            return self::CLASS_PUBLIC_SECONDARY;
        }

        return self::CLASS_INTERNAL_AGGREGATE;
    }

    /**
     * Block illegal classification upgrades (e.g. TEST_FIXTURE/SIMULATED -> OFFICIAL, or incomplete OFFICIAL).
     *
     * @param  array<string, mixed>  $input
     */
    public function assertClassificationTransitionAllowed(
        Dataset $dataset,
        DatasetVersion $version,
        ?string $requestedClassification,
        array $input = [],
    ): void {
        if ($requestedClassification === null || trim($requestedClassification) === '') {
            return;
        }

        $requested = strtoupper(trim($requestedClassification));
        if (! in_array($requested, self::CLASSIFICATIONS, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'dataset_classification' => ['Klasifikasi dataset tidak dikenal.'],
            ]);
        }

        $detected = $this->resolveDatasetClassification(
            $dataset,
            $version,
            array_diff_key($input, ['dataset_classification' => true]),
            is_array($version->metadata['dataset_contract'] ?? null) ? $version->metadata['dataset_contract'] : [],
            is_array($version->metadata['provenance'] ?? null) ? $version->metadata['provenance'] : [],
        );

        if (in_array($detected, [self::CLASS_TEST_FIXTURE, self::CLASS_SIMULATED], true) && $requested === self::CLASS_OFFICIAL) {
            throw new GovernanceException(
                'FIXTURE_CANNOT_BECOME_OFFICIAL',
                'Dataset TEST_FIXTURE atau SIMULATED tidak dapat dipromosikan menjadi OFFICIAL melalui perubahan status manual.',
                422,
            );
        }

        if ($requested === self::CLASS_OFFICIAL) {
            $probe = $this->buildProvenanceRecord($dataset, $version, array_merge($input, [
                'dataset_classification' => self::CLASS_OFFICIAL,
            ]));
            $missing = $this->findMissingOfficialProvenanceFields($probe);
            if ($missing !== []) {
                throw new GovernanceException(
                    'OFFICIAL_PROVENANCE_INCOMPLETE',
                    'Dataset OFFICIAL wajib memiliki provenance lengkap. Field belum terisi: ' . implode(', ', $missing),
                    422,
                    ['missing_fields' => $missing],
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $provenance
     * @return array<int, string>
     */
    public function findMissingOfficialProvenanceFields(array $provenance): array
    {
        $missing = [];
        foreach (self::OFFICIAL_REQUIRED_PROVENANCE_FIELDS as $field) {
            $val = $provenance[$field] ?? null;
            if (! is_string($val) || trim($val) === '') {
                $missing[] = $field;
            }
        }

        $sourceUrl = (string) ($provenance['source_url'] ?? '');
        if ($sourceUrl !== '' && ! filter_var($sourceUrl, FILTER_VALIDATE_URL)) {
            $missing[] = 'source_url_valid';
        }

        return array_values(array_unique($missing));
    }

    /**
     * @param  array<int, mixed>  $candidates
     */
    private function firstNonEmptyString(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * Evaluate whether a dataset version is strictly eligible for ML training.
     * Invalid, unapproved, rejected, superseded, PII-containing, or unsourced datasets are blocked.
     *
     * @return array{eligible: bool, code: ?string, reason: ?string, governance_status: string}
     */
    public function evaluateTrainingEligibility(DatasetVersion $version): array
    {
        $version->loadMissing(['dataset', 'validations']);
        /** @var DatasetValidationResult|null $latestValidation */
        $latestValidation = $version->validations->sortByDesc('id')->first();
        $contract = is_array($version->metadata['dataset_contract'] ?? null)
            ? $version->metadata['dataset_contract']
            : [];

        $govStatus = self::mapLifecycleStatus(
            (string) $version->status,
            $latestValidation?->status,
            is_string($contract['approval_status'] ?? null) ? $contract['approval_status'] : null,
        );

        if (! $latestValidation || $latestValidation->status !== 'passed') {
            return [
                'eligible' => false,
                'code' => 'DATASET_NOT_VALIDATED',
                'reason' => 'Dataset belum lolos validasi skema dan kualitas data, sehingga tidak dapat digunakan untuk training.',
                'governance_status' => $govStatus,
            ];
        }

        $piiDetected = (bool) ($version->metadata['data_quality_report']['pii_detection']['detected']
            ?? $contract['pii_scan_result']['detected']
            ?? false);
        if ($piiDetected) {
            return [
                'eligible' => false,
                'code' => 'PII_NOT_ALLOWED',
                'reason' => 'Dataset mengandung kolom atau pola identitas pribadi (PII) dan dilarang masuk ke training ML.',
                'governance_status' => self::STATUS_INVALID,
            ];
        }

        if ($govStatus === self::STATUS_REJECTED || strtolower((string) $version->status) === 'rejected') {
            return [
                'eligible' => false,
                'code' => 'DATASET_REJECTED',
                'reason' => 'Versi dataset ini telah ditolak pada proses review governance dan tidak dapat digunakan untuk training.',
                'governance_status' => self::STATUS_REJECTED,
            ];
        }

        if ($govStatus === self::STATUS_SUPERSEDED || strtolower((string) $version->status) === 'superseded') {
            return [
                'eligible' => false,
                'code' => 'DATASET_SUPERSEDED',
                'reason' => 'Versi dataset ini telah digantikan (superseded) oleh versi yang lebih baru.',
                'governance_status' => self::STATUS_SUPERSEDED,
            ];
        }

        if (! in_array(strtolower((string) $version->status), ['approved', 'imported'], true)) {
            return [
                'eligible' => false,
                'code' => 'DATASET_NOT_APPROVED',
                'reason' => 'Dataset lolos validasi teknis tetapi belum disetujui (APPROVED) oleh Admin ML.',
                'governance_status' => $govStatus,
            ];
        }

        $sourceOrg = trim((string) ($contract['source_organization'] ?? $version->dataset->source ?? ''));
        $sourceVerified = $contract['source_verified'] ?? ($sourceOrg !== '');
        if ($sourceOrg === '' || $sourceVerified === false) {
            return [
                'eligible' => false,
                'code' => 'DATASET_SOURCE_UNVERIFIED',
                'reason' => 'Dataset tidak memiliki metadata sumber resmi yang terverifikasi dan tidak dapat digunakan untuk training produksi.',
                'governance_status' => self::STATUS_NEEDS_REVIEW,
            ];
        }

        return [
            'eligible' => true,
            'code' => null,
            'reason' => null,
            'governance_status' => self::STATUS_APPROVED,
        ];
    }

    /**
     * Map target versions into one canonical Training Eligibility Matrix status.
     *
     * @param  \Illuminate\Support\Collection<int, DatasetVersion>  $matchingVersions
     * @param  \Illuminate\Support\Collection<int, DatasetVersion>  $validatedVersions
     * @param  \Illuminate\Support\Collection<int, DatasetVersion>  $approvedVersions
     * @param  \Illuminate\Support\Collection<int, DatasetVersion>  $failedVersions
     */
    public function resolveTargetEligibilityStatus(
        $matchingVersions,
        $validatedVersions,
        $approvedVersions,
        $failedVersions,
        int $maxValidRows,
        int $minRows,
    ): string {
        if ($approvedVersions->isNotEmpty() && $maxValidRows >= $minRows) {
            return self::ELIGIBILITY_APPROVED_FOR_TRAINING;
        }

        if ($matchingVersions->isEmpty()) {
            return self::ELIGIBILITY_NO_DATA;
        }

        $hasPiiBlock = $matchingVersions->contains(function (DatasetVersion $v): bool {
            $latest = $v->validations->sortByDesc('id')->first();

            return (bool) ($v->metadata['data_quality_report']['pii_detection']['detected']
                ?? $latest?->details_json['data_quality_report']['pii_detection']['detected']
                ?? false);
        });
        if ($hasPiiBlock && $validatedVersions->isEmpty()) {
            return self::ELIGIBILITY_BLOCKED;
        }

        if ($validatedVersions->isNotEmpty()) {
            $hasVerifiedReviewCandidate = $validatedVersions->contains(function (DatasetVersion $v): bool {
                $contract = is_array($v->metadata['dataset_contract'] ?? null) ? $v->metadata['dataset_contract'] : [];
                $sourceOrg = trim((string) ($contract['source_organization'] ?? $v->dataset?->source ?? ''));
                $sourceVerified = $contract['source_verified'] ?? ($sourceOrg !== '');
                $latest = $v->validations->sortByDesc('id')->first();

                return strtolower((string) $v->status) !== 'needs_review'
                    && $latest?->status === 'passed'
                    && $sourceOrg !== ''
                    && $sourceVerified !== false;
            });

            return $hasVerifiedReviewCandidate ? self::ELIGIBILITY_READY_FOR_REVIEW : self::ELIGIBILITY_NEEDS_REVIEW;
        }

        if ($failedVersions->isNotEmpty()) {
            $isInsufficient = $failedVersions->contains(function (DatasetVersion $v): bool {
                $latest = $v->validations->sortByDesc('id')->first();
                $anomalies = $latest?->details_json['anomalies'] ?? [];
                foreach ($anomalies as $anomaly) {
                    if (in_array((string) ($anomaly['type'] ?? ''), [
                        'insufficient_observations',
                        'period_gaps',
                        'insufficient_complete_numeric_features',
                    ], true)) {
                        return true;
                    }
                }

                return false;
            });

            return $isInsufficient ? self::ELIGIBILITY_INSUFFICIENT_DATA : self::ELIGIBILITY_INVALID;
        }

        return self::ELIGIBILITY_INSUFFICIENT_DATA;
    }

    /**
     * Canonical feature dictionary per target aligned with FastAPI /api/ml/datasets/dictionaries.
     *
     * @return array<int, array<string, mixed>>
     */
    public function featureDictionary(string $targetSlug): array
    {
        return match ($targetSlug) {
            'population_cluster' => [
                [
                    'feature_name' => 'jumlah_penduduk',
                    'sector' => 'kependudukan',
                    'definition' => 'Jumlah total penduduk proyeksi tahunan pada wilayah kabupaten/kota Aceh.',
                    'unit' => 'jiwa',
                    'dtype' => 'int64 / float64',
                    'source' => 'BPS Provinsi Aceh (WebAPI var_id 573 & DDA 2024)',
                    'period' => '2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'x_ribu * 1000 apabila unit asal ribuan; terverifikasi langsung dalam jiwa terhadap BPS var_id 573',
                    'missing_value_policy' => 'strict_reject_missing_no_imputation',
                    'validation_bounds' => ['min' => 1000, 'max' => 5000000],
                    'verification_status' => 'verified',
                ],
                [
                    'feature_name' => 'kepadatan_penduduk_per_km2',
                    'sector' => 'kependudukan',
                    'definition' => 'Rasio jumlah penduduk terhadap luas wilayah administratif kabupaten/kota.',
                    'unit' => 'jiwa/km2',
                    'dtype' => 'float64',
                    'source' => 'BPS Provinsi Aceh (WebAPI var_id 55 & DDA 2024)',
                    'period' => '2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'langsung dalam jiwa/km2 tanpa pembulatan ulang',
                    'missing_value_policy' => 'strict_reject_missing_no_imputation',
                    'validation_bounds' => ['min' => 1, 'max' => 50000],
                    'verification_status' => 'verified',
                ],
                [
                    'feature_name' => 'laju_pertumbuhan_penduduk_persen',
                    'sector' => 'kependudukan',
                    'definition' => 'Laju pertumbuhan penduduk tahunan kabupaten/kota dalam satuan persen.',
                    'unit' => 'persen',
                    'dtype' => 'float64',
                    'source' => 'BPS Provinsi Aceh (WebAPI var_id 600 & DDA 2024)',
                    'period' => '2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'nilai persentase desimal; deteksi dan tolak anomali skala 10x',
                    'missing_value_policy' => 'strict_reject_missing_no_imputation',
                    'validation_bounds' => ['min' => -10.0, 'max' => 20.0],
                    'verification_status' => 'verified',
                ],
            ],
            'population_forecast' => [
                [
                    'feature_name' => 'jumlah_penduduk',
                    'sector' => 'kependudukan',
                    'definition' => 'Deret waktu jumlah penduduk tahunan per kabupaten/kota Aceh.',
                    'unit' => 'jiwa (anomali satuan ribu pada 2020-2024)',
                    'dtype' => 'float64',
                    'source' => 'BPS Provinsi Aceh (historis 2018-2024 belum terekonsiliasi)',
                    'period' => '2018-2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'wajib standarisasi ke jiwa penuh dan koreksi break SP2010 vs SP2020 sebelum training',
                    'missing_value_policy' => 'strict_reject_if_unit_or_year_break_unresolved',
                    'validation_bounds' => ['min' => 1000, 'max' => 5000000],
                    'verification_status' => 'insufficient_data',
                ],
                [
                    'feature_name' => 'kepadatan_penduduk_per_km2',
                    'sector' => 'kependudukan',
                    'definition' => 'Kepadatan penduduk tahunan per kabupaten/kota.',
                    'unit' => 'jiwa/km2',
                    'dtype' => 'float64',
                    'source' => 'BPS Provinsi Aceh (mengandung duplikasi 2020=2023 dan outlier format 2020)',
                    'period' => '2018-2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'parsing ribuan wajib tervalidasi terhadap jumlah_penduduk / luas_km2',
                    'missing_value_policy' => 'strict_reject_on_year_duplication',
                    'validation_bounds' => ['min' => 1, 'max' => 50000],
                    'verification_status' => 'insufficient_data',
                ],
                [
                    'feature_name' => 'laju_pertumbuhan_penduduk_persen',
                    'sector' => 'kependudukan',
                    'definition' => 'Laju pertumbuhan penduduk tahunan kabupaten/kota.',
                    'unit' => 'persen',
                    'dtype' => 'float64',
                    'source' => 'BPS Provinsi Aceh (anomali koma desimal hilang pada sebagian arsip 2023-2024)',
                    'period' => '2018-2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'persentase pertumbuhan tahunan dengan konsistensi tanda dan magnitudo',
                    'missing_value_policy' => 'strict_reject_on_scale_anomaly',
                    'validation_bounds' => ['min' => -10.0, 'max' => 20.0],
                    'verification_status' => 'insufficient_data',
                ],
            ],
            'education_indicator_rf' => [
                [
                    'feature_name' => 'jumlah_sekolah_sd',
                    'sector' => 'pendidikan',
                    'definition' => 'Jumlah sekolah dasar per kabupaten/kota Aceh.',
                    'unit' => 'unit sekolah',
                    'dtype' => 'int64',
                    'source' => 'BPS Provinsi Aceh / Kemendikdasmen Dapodik',
                    'period' => '2018-2024 (kecuali 2023)',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'agregat negeri + swasta; tanpa imputasi dummy',
                    'missing_value_policy' => 'exclude_incomplete_row_no_zero_fill',
                    'validation_bounds' => ['min' => 0, 'max' => 5000],
                    'verification_status' => 'verified',
                ],
                [
                    'feature_name' => 'jumlah_murid_sd',
                    'sector' => 'pendidikan',
                    'definition' => 'Jumlah peserta didik sekolah dasar (15 baris terpotong digit dikarantina).',
                    'unit' => 'orang',
                    'dtype' => 'float64',
                    'source' => 'BPS Provinsi Aceh (sebagian sel terpotong di PDF 2018-2024)',
                    'period' => '2018-2024 (kecuali 2023)',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'dibiarkan NULL apabila terpotong (< jumlah_guru * 2) agar tidak mencemari fitur',
                    'missing_value_policy' => 'quarantine_truncated_do_not_guess',
                    'validation_bounds' => ['min' => 100, 'max' => 500000],
                    'verification_status' => 'needs_review',
                ],
                [
                    'feature_name' => 'rasio_murid_guru_sd_smp_sma',
                    'sector' => 'pendidikan',
                    'definition' => 'Rasio total murid terhadap total guru pada jenjang SD+SMP+SMA yang lengkap.',
                    'unit' => 'rasio (murid/guru)',
                    'dtype' => 'float64',
                    'source' => 'Turunan tervalidasi dari kolom murid dan guru lengkap',
                    'period' => '2018-2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'sum(murid_sd,smp,sma) / sum(guru_sd,smp,sma) bila semua jenjang valid',
                    'missing_value_policy' => 'null_if_any_component_quarantined',
                    'validation_bounds' => ['min' => 1.0, 'max' => 100.0],
                    'verification_status' => 'needs_review',
                ],
            ],
            'agriculture_region_cluster' => [
                [
                    'feature_name' => 'produksi_ton',
                    'sector' => 'pertanian',
                    'definition' => 'Total produksi komoditas perkebunan rakyat per kabupaten/kota Aceh.',
                    'unit' => 'ton',
                    'dtype' => 'float64',
                    'source' => 'BPS Provinsi Aceh Statistik Perkebunan 2018-2024',
                    'period' => '2018-2024',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'agregat tahunan ton per kabupaten/kota',
                    'missing_value_policy' => 'strict_reject_missing_no_imputation',
                    'validation_bounds' => ['min' => 0, 'max' => 5000000],
                    'verification_status' => 'verified',
                ],
                [
                    'feature_name' => 'luas_panen_ha',
                    'sector' => 'pertanian',
                    'definition' => 'Luas panen komoditas atau tanaman pangan per kabupaten/kota (belum tersedia multi-komoditas).',
                    'unit' => 'hektar',
                    'dtype' => 'float64',
                    'source' => 'BPS KSA / Dinas Pertanian & Perkebunan Aceh (belum lengkap)',
                    'period' => 'belum lengkap',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'dibutuhkan minimal >= 2 fitur numerik lengkap untuk K-Means multivariat',
                    'missing_value_policy' => 'strict_require_minimum_two_numeric_features',
                    'validation_bounds' => ['min' => 0, 'max' => 2000000],
                    'verification_status' => 'insufficient_data',
                ],
            ],
            'health_region_cluster' => [
                [
                    'feature_name' => 'jumlah_faskes',
                    'sector' => 'kesehatan',
                    'definition' => 'Jumlah rumah sakit umum/khusus dan fasilitas kesehatan per kabupaten/kota Aceh.',
                    'unit' => 'unit faskes',
                    'dtype' => 'int64',
                    'source' => 'BPS Provinsi Aceh / Dinas Kesehatan Aceh',
                    'period' => '2018-2023',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'total faskes RS dan puskesmas terverifikasi',
                    'missing_value_policy' => 'exclude_incomplete_row_no_zero_fill',
                    'validation_bounds' => ['min' => 0, 'max' => 500],
                    'verification_status' => 'verified',
                ],
                [
                    'feature_name' => 'jumlah_puskesmas',
                    'sector' => 'kesehatan',
                    'definition' => 'Jumlah puskesmas per kabupaten/kota Aceh.',
                    'unit' => 'unit puskesmas',
                    'dtype' => 'int64',
                    'source' => 'BPS Provinsi Aceh / Profil Kesehatan Aceh',
                    'period' => '2018-2023',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'agregat rawat inap + non rawat inap',
                    'missing_value_policy' => 'exclude_incomplete_row_no_zero_fill',
                    'validation_bounds' => ['min' => 0, 'max' => 200],
                    'verification_status' => 'verified',
                ],
                [
                    'feature_name' => 'jumlah_tenaga_medis',
                    'sector' => 'kesehatan',
                    'definition' => 'Total tenaga kesehatan (terpengaruh perubahan taksonomi KKI 2022-2023 pada dokter umum).',
                    'unit' => 'orang',
                    'dtype' => 'int64',
                    'source' => 'BPS Provinsi Aceh / Profil Kesehatan Aceh',
                    'period' => '2018-2023',
                    'geographic_level' => 'regency',
                    'transform_formula' => 'penjumlahan kategori tenaga kesehatan yang terdokumentasi per periode',
                    'missing_value_policy' => 'preserve_null_on_taxonomy_shift',
                    'validation_bounds' => ['min' => 0, 'max' => 50000],
                    'verification_status' => 'needs_review',
                ],
            ],
            'disaster_risk_classification' => [
                [
                    'feature_name' => 'latitude',
                    'sector' => 'kebencanaan',
                    'definition' => 'Koordinat lintang titik kejadian bencana Aceh (WGS84).',
                    'unit' => 'derajat desimal (WGS84)',
                    'dtype' => 'float64',
                    'source' => 'BPBA Aceh / DIBI BNPB (belum diakuisisi)',
                    'period' => 'belum tersedia',
                    'geographic_level' => 'event_point',
                    'transform_formula' => 'validasi batas geografis Aceh (-0.5..6.5 LU)',
                    'missing_value_policy' => 'strict_reject_missing_coordinates',
                    'validation_bounds' => ['min' => -0.5, 'max' => 6.5],
                    'verification_status' => 'no_data',
                ],
                [
                    'feature_name' => 'longitude',
                    'sector' => 'kebencanaan',
                    'definition' => 'Koordinat bujur titik kejadian bencana Aceh (WGS84).',
                    'unit' => 'derajat desimal (WGS84)',
                    'dtype' => 'float64',
                    'source' => 'BPBA Aceh / DIBI BNPB (belum diakuisisi)',
                    'period' => 'belum tersedia',
                    'geographic_level' => 'event_point',
                    'transform_formula' => 'validasi batas geografis Aceh (94.0..99.5 BT)',
                    'missing_value_policy' => 'strict_reject_missing_coordinates',
                    'validation_bounds' => ['min' => 94.0, 'max' => 99.5],
                    'verification_status' => 'no_data',
                ],
                [
                    'feature_name' => 'jenis_bencana',
                    'sector' => 'kebencanaan',
                    'definition' => 'Klasifikasi jenis bencana sebelum kejadian; fitur dampak pasca-kejadian diblokir.',
                    'unit' => 'kategori',
                    'dtype' => 'string',
                    'source' => 'BPBA Aceh / DIBI BNPB (belum diakuisisi)',
                    'period' => 'belum tersedia',
                    'geographic_level' => 'event_point',
                    'transform_formula' => 'one-hot encoding terarah di pipeline; blokir fitur dampak pasca-kejadian',
                    'missing_value_policy' => 'strict_reject_missing',
                    'validation_bounds' => null,
                    'verification_status' => 'no_data',
                ],
            ],
            default => [],
        };
    }

    /**
     * Canonical target dictionary metadata per target slug.
     *
     * @return array<string, mixed>|null
     */
    public function targetDictionary(string $targetSlug): ?array
    {
        return match ($targetSlug) {
            'population_cluster' => [
                'target_slug' => 'population_cluster',
                'sector' => 'kependudukan',
                'algorithm' => 'K-Means',
                'definition' => 'Segmentasi profil kependudukan 23 kabupaten/kota Aceh berdasarkan jumlah, kepadatan, dan laju pertumbuhan penduduk.',
                'target_type' => 'unsupervised_cluster',
                'unit' => 'cluster_id & profil risiko kepadatan',
                'label_source' => 'Pembentukan klaster K-Means pada fitur terstandarisasi (tanpa label supervisi)',
                'calculation_methodology' => 'StandardScaler + KMeans(n_clusters=3..6) dengan evaluasi silhouette_score dan davies_bouldin_score',
                'period' => '2024',
                'validation_criteria' => 'Minimal 4 baris lengkap tanpa missing pada 3 fitur numerik serta sumber resmi terverifikasi',
                'baseline_curation_status' => self::ELIGIBILITY_READY_FOR_REVIEW,
            ],
            'population_forecast' => [
                'target_slug' => 'population_forecast',
                'sector' => 'kependudukan',
                'algorithm' => 'SARIMAX',
                'definition' => 'Proyeksi deret waktu jumlah penduduk tahunan per kabupaten/kota Aceh.',
                'target_type' => 'time_series_forecast',
                'unit' => 'jiwa',
                'label_source' => 'Seri historis jumlah_penduduk tahunan BPS Aceh',
                'calculation_methodology' => 'SARIMAX univariat/eksogen per kode_wilayah dengan uji walk-forward RMSE/MAE/MAPE',
                'period' => '2018-2024 (belum terstandarisasi)',
                'validation_criteria' => 'Minimal 6 tahun berurutan tanpa celah, tanpa duplikasi tahun, dan satuan jiwa seragam',
                'baseline_curation_status' => self::ELIGIBILITY_INSUFFICIENT_DATA,
            ],
            'education_indicator_rf' => [
                'target_slug' => 'education_indicator_rf',
                'sector' => 'pendidikan',
                'algorithm' => 'RandomForestRegressor / RandomForestClassifier',
                'definition' => 'Indikator kinerja rasio murid-guru dan kondisi layanan pendidikan kabupaten/kota.',
                'target_type' => 'supervised_regression_or_classification',
                'unit' => 'rasio (murid/guru) atau kategori kondisi',
                'label_source' => 'Kolom target kanonik terhitung atau terlabel resmi pada dataset pendidikan',
                'calculation_methodology' => 'RandomForest dengan cross-validation 5-fold dan penghapusan baris label NULL',
                'period' => '2018-2024 (kecuali 2023)',
                'validation_criteria' => 'Kolom target terisi penuh, tanpa digit terpotong hasil ekstraksi PDF, dan minimum observasi terpenuhi',
                'baseline_curation_status' => self::ELIGIBILITY_NEEDS_REVIEW,
            ],
            'agriculture_region_cluster' => [
                'target_slug' => 'agriculture_region_cluster',
                'sector' => 'pertanian',
                'algorithm' => 'K-Means',
                'definition' => 'Klasterisasi produktivitas dan kapasitas pertanian/perkebunan kabupaten/kota Aceh.',
                'target_type' => 'unsupervised_cluster',
                'unit' => 'cluster_id',
                'label_source' => 'Pembentukan klaster K-Means pada >= 2 fitur numerik lengkap',
                'calculation_methodology' => 'StandardScaler + KMeans pada fitur produksi dan luas panen/tanam tanpa zero-filling',
                'period' => '2018-2024 (hanya 1 fitur numerik)',
                'validation_criteria' => 'Minimal 2 fitur numerik lengkap dan >= 6 baris kabupaten/kota',
                'baseline_curation_status' => self::ELIGIBILITY_INSUFFICIENT_DATA,
            ],
            'health_region_cluster' => [
                'target_slug' => 'health_region_cluster',
                'sector' => 'kesehatan',
                'algorithm' => 'K-Means',
                'definition' => 'Klasterisasi profil fasilitas dan tenaga kesehatan kabupaten/kota Aceh.',
                'target_type' => 'unsupervised_cluster',
                'unit' => 'cluster_id',
                'label_source' => 'Pembentukan klaster K-Means pada indikator faskes dan tenaga medis',
                'calculation_methodology' => 'StandardScaler + KMeans pada data periode konsisten tanpa pengisian nol palsu',
                'period' => '2018-2023',
                'validation_criteria' => 'Skema konsisten antar tahun tanpa patahan taksonomi tenaga medis',
                'baseline_curation_status' => self::ELIGIBILITY_NEEDS_REVIEW,
            ],
            'disaster_risk_classification' => [
                'target_slug' => 'disaster_risk_classification',
                'sector' => 'kebencanaan',
                'algorithm' => 'RandomForestClassifier',
                'definition' => 'Klasifikasi tingkat risiko bencana berbasis koordinat spasial dan faktor pra-kejadian.',
                'target_type' => 'supervised_classification',
                'unit' => 'kategori_risiko (rendah/sedang/tinggi)',
                'label_source' => 'Label resmi kelas risiko BPBA/DIBI BNPB (>= 2 kelas, >= 2 observasi/kelas)',
                'calculation_methodology' => 'RandomForestClassifier tervalidasi dengan pemblokiran kolom dampak pasca-kejadian',
                'period' => 'belum tersedia',
                'validation_criteria' => 'Minimal 10 kejadian berkoordinat WGS84 valid dalam batas Aceh, >= 2 kelas label, dan nol kolom leakage',
                'baseline_curation_status' => self::ELIGIBILITY_NO_DATA,
            ],
            default => null,
        };
    }
}
