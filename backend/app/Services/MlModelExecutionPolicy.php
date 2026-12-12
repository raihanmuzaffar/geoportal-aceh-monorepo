<?php

namespace App\Services;

use App\Models\MlModelVersion;

class MlModelExecutionPolicy
{
    /**
     * Allowed lifecycle statuses for normal inference execution.
     *
     * Candidate, evaluated, approved, rejected, superseded, retired, draft,
     * training, and failed versions are strictly blocked.
     *
     * @var array<int, string>
     */
    private const EXECUTABLE_STATUSES = [
        MlModelVersion::STATUS_ACTIVE,
    ];

    public function assertExecutableForPrediction(
        ?MlModelVersion $modelVersion,
        ?int $expectedSectorId = null,
        ?int $expectedTargetId = null,
        ?string $expectedTaskType = null,
        string $failureMessage = 'Prediction job membutuhkan versi model berstatus active yang valid dan sesuai sektor/target.',
    ): MlModelVersion {
        if (! $modelVersion
            || trim((string) $modelVersion->version) === ''
            || ! is_string($modelVersion->checksum)
            || ! preg_match('/^[a-fA-F0-9]{64}$/', $modelVersion->checksum)
            || ! in_array((string) $modelVersion->status, self::EXECUTABLE_STATUSES, true)
            || ! $modelVersion->is_active) {
            throw new \RuntimeException($failureMessage, 422);
        }

        if ($expectedSectorId !== null
            && (int) $modelVersion->sector_id !== $expectedSectorId) {
            throw new \RuntimeException($failureMessage, 422);
        }

        if ($expectedTargetId !== null
            && (int) $modelVersion->target_id !== $expectedTargetId) {
            throw new \RuntimeException($failureMessage, 422);
        }

        if ($expectedTaskType !== null && $modelVersion->task_type !== null) {
            $compatible = $modelVersion->task_type === $expectedTaskType
                || (
                    $expectedTaskType === 'classification_or_regression'
                    && in_array($modelVersion->task_type, ['classification', 'regression'], true)
                );

            if (! $compatible) {
                throw new \RuntimeException($failureMessage, 422);
            }
        }

        $provenance = is_array($modelVersion->provenance) ? $modelVersion->provenance : [];
        $provenanceClass = strtoupper((string) (
            $provenance['dataset_classification']
            ?? $provenance['dataset_provenance']['dataset_classification']
            ?? ''
        ));
        if (in_array($provenanceClass, ['TEST_FIXTURE', 'SIMULATED'], true)) {
            throw new \RuntimeException('Model dari dataset TEST_FIXTURE atau SIMULATED tidak diizinkan untuk inferensi operasional.', 422);
        }

        if ($modelVersion->dataset_version_id !== null) {
            $dsVersion = $modelVersion->datasetVersion()->with('dataset')->first();
            $piiFlag = (bool) ($dsVersion?->metadata['data_quality_report']['pii_detection']['detected'] ?? false);
            $dsStatus = strtolower((string) ($dsVersion?->status ?? ''));
            $dsClass = strtoupper((string) (
                $dsVersion?->metadata['provenance']['dataset_classification']
                ?? $dsVersion?->metadata['dataset_contract']['dataset_classification']
                ?? ''
            ));
            if (in_array($dsClass, ['TEST_FIXTURE', 'SIMULATED'], true)) {
                throw new \RuntimeException('Model terkait dataset TEST_FIXTURE atau SIMULATED tidak diizinkan untuk inferensi operasional.', 422);
            }
            if (! $dsVersion || ! $dsVersion->dataset || $piiFlag || in_array($dsStatus, ['rejected', 'invalid'], true)) {
                throw new \RuntimeException('Model terkait dataset yang ditolak, tidak valid, atau mengandung PII sehingga tidak boleh dijalankan.', 422);
            }
        }

        return $modelVersion;
    }
}
