<?php

namespace App\Services;

use App\Exceptions\MlServiceException;
use App\Models\DatasetVersion;
use App\Models\MlTrainingJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class MlService
{
    public function __construct(
        private readonly ?MlPipelineRegistry $registry = null,
    ) {}

    private function registry(): MlPipelineRegistry
    {
        return $this->registry ?? new MlPipelineRegistry;
    }

    public function trainByTarget(
        string $sectorSlug,
        string $targetSlug,
        array $payload,
        ?int $timeout = null,
    ): array {
        $pipeline = $this->registry()->getTrainingPipeline($sectorSlug, $targetSlug);
        if (! $pipeline) {
            throw new RuntimeException('Pipeline training tidak terdaftar.', 422);
        }

        return $this->sendMlRequest(
            path: $pipeline['train_path'],
            payload: $payload,
            timeout: $timeout ?? (int) config('services.ml.training_timeout', 600),
            failureMessage: 'ML Service gagal memproses permintaan pipeline.',
            invalidContractMessage: 'ML Service mengembalikan kontrak respons yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function predictByTarget(
        string $sectorSlug,
        string $targetSlug,
        array $payload,
        ?string $candidateId = null,
    ): array {
        $pipeline = $this->registry()->get($sectorSlug, $targetSlug);
        if (! $pipeline) {
            throw new RuntimeException('Pipeline prediksi tidak terdaftar.', 422);
        }
        if (! empty($pipeline['legacy']) && ! $this->registry()->getTrainingPipeline($sectorSlug, $targetSlug)) {
            throw new MlServiceException(
                category: 'LEGACY_TARGET_DEPRECATED',
                retryable: false,
                httpStatus: 410,
                message: "Target legacy '{$targetSlug}' telah deprecated dan tidak boleh digunakan untuk inferensi.",
            );
        }

        if ($candidateId !== null && trim($candidateId) === '') {
            throw new RuntimeException('Versi model pada job tidak valid.', 422);
        }

        $path = $candidateId
            ? $pipeline['predict_version_path']
            : $pipeline['predict_path'];
        $body = $candidateId
            ? [...$payload, 'candidate_id' => $candidateId]
            : $payload;

        return $this->sendMlRequest(
            path: $path,
            payload: $body,
            failureMessage: 'ML Service gagal memproses permintaan pipeline.',
            invalidContractMessage: 'ML Service mengembalikan kontrak respons yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function activateByTarget(
        string $sectorSlug,
        string $targetSlug,
        string $candidateId,
        ?string $expectedChecksum = null,
    ): array {
        $pipeline = $this->registry()->getTrainingPipeline($sectorSlug, $targetSlug);
        if (! $pipeline) {
            throw new RuntimeException('Pipeline aktivasi model tidak terdaftar.', 422);
        }

        $payload = ['candidate_id' => $candidateId];
        if ($expectedChecksum !== null && $expectedChecksum !== '') {
            $payload['expected_checksum'] = $expectedChecksum;
        }

        return $this->sendMlRequest(
            path: $pipeline['activate_path'],
            payload: $payload,
            failureMessage: 'ML Service gagal memproses permintaan pipeline.',
            invalidContractMessage: 'ML Service mengembalikan kontrak respons yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function rollbackByTarget(
        string $sectorSlug,
        string $targetSlug,
        ?string $targetVersion = null,
        ?string $expectedChecksum = null,
    ): array {
        $pipeline = $this->registry()->getTrainingPipeline($sectorSlug, $targetSlug);
        if (! $pipeline) {
            throw new RuntimeException('Pipeline rollback model tidak terdaftar.', 422);
        }

        $payload = [];
        if ($targetVersion !== null && $targetVersion !== '') {
            $payload['target_version'] = $targetVersion;
        }
        if ($expectedChecksum !== null && $expectedChecksum !== '') {
            $payload['expected_checksum'] = $expectedChecksum;
        }

        return $this->sendMlRequest(
            path: $pipeline['rollback_path'],
            payload: $payload,
            failureMessage: 'ML Service gagal memproses permintaan pipeline.',
            invalidContractMessage: 'ML Service mengembalikan kontrak respons yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function deactivateByTarget(
        string $sectorSlug,
        string $targetSlug,
        ?string $reason = null,
    ): array {
        $pipeline = $this->registry()->get($sectorSlug, $targetSlug);
        if (! $pipeline || empty($pipeline['deactivate_path'])) {
            throw new RuntimeException('Pipeline deaktivasi model tidak terdaftar.', 422);
        }

        $payload = [];
        if ($reason !== null && trim($reason) !== '') {
            $payload['reason'] = trim($reason);
        }

        return $this->sendMlRequest(
            path: $pipeline['deactivate_path'],
            payload: $payload,
            failureMessage: 'ML Service gagal menonaktifkan model aktif.',
            invalidContractMessage: 'ML Service mengembalikan kontrak respons yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function verifyArtifactByTarget(
        string $sectorSlug,
        string $targetSlug,
        ?string $candidateId = null,
        ?string $expectedChecksum = null,
    ): array {
        $pipeline = $this->registry()->get($sectorSlug, $targetSlug);
        if (! $pipeline || empty($pipeline['verify_path'])) {
            throw new RuntimeException('Pipeline verifikasi artefak model tidak terdaftar.', 422);
        }

        $payload = [];
        if ($candidateId !== null && trim($candidateId) !== '') {
            $payload['candidate_id'] = trim($candidateId);
        }
        if ($expectedChecksum !== null && trim($expectedChecksum) !== '') {
            $payload['expected_checksum'] = trim($expectedChecksum);
        }

        return $this->sendMlRequest(
            path: $pipeline['verify_path'],
            payload: $payload,
            failureMessage: 'ML Service gagal memverifikasi integritas artefak model.',
            invalidContractMessage: 'ML Service mengembalikan kontrak respons yang tidak valid.',
            allowedStatuses: [404, 422, 501, 503],
            extractBodyDetail: true,
        );
    }

    /**
     * Verify the training response contract and load the persisted artifact before Laravel registers a candidate.
     *
     * @param  array<string, mixed>  $trainingResult
     * @return array<string, mixed>
     */
    public function verifyTrainingCandidate(
        array $trainingResult,
        string $sectorSlug,
        string $targetSlug,
        MlTrainingJob $job,
        DatasetVersion $version,
        string $verifiedDatasetChecksum,
    ): array {
        $pipeline = $this->registry()->get($sectorSlug, $targetSlug);
        $data = $trainingResult['data'] ?? null;
        if (! $pipeline || ! is_array($data)) {
            throw new RuntimeException('ML Service mengembalikan hasil training tanpa kontrak data yang valid.');
        }

        $metadata = $data['artifact_metadata'] ?? null;
        $checksum = $data['checksum'] ?? null;
        $datasetProvenance = $data['dataset_provenance'] ?? null;
        if (! is_array($metadata)
            || ! is_array($datasetProvenance)
            || ! is_string($checksum)
            || ! preg_match('/^[a-f0-9]{64}$/i', $checksum)
            || ! hash_equals($checksum, (string) ($data['artifact_checksum'] ?? ''))
            || ($data['candidate_id'] ?? null) !== $job->job_uuid
            || ($data['status'] ?? null) !== 'COMPLETED'
            || ($data['sector'] ?? null) !== $sectorSlug
            || ($data['target_code'] ?? null) !== $targetSlug
            || ($data['training_job_id'] ?? null) !== $job->id
            || ($data['pipeline_version'] ?? null) !== ($pipeline['pipeline_version'] ?? MlPipelineRegistry::PIPELINE_VERSION)
            || ($metadata['model_version'] ?? null) !== $job->job_uuid
            || ($metadata['sector'] ?? null) !== $sectorSlug
            || (($metadata['target_code'] ?? $metadata['target'] ?? null) !== $targetSlug)
            || ($metadata['dataset_id'] ?? null) !== $version->dataset_id
            || ($metadata['dataset_version_id'] ?? null) !== $version->id
            || ($metadata['dataset_checksum'] ?? null) !== $verifiedDatasetChecksum
            || ($metadata['training_job_id'] ?? null) !== $job->id
            || ($metadata['pipeline_version'] ?? null) !== ($pipeline['pipeline_version'] ?? MlPipelineRegistry::PIPELINE_VERSION)
            || ($metadata['checksum'] ?? null) !== $checksum
            || (is_string($metadata['artifact_sha256'] ?? null) && ! hash_equals($checksum, $metadata['artifact_sha256']))
            || ($metadata['active'] ?? null) !== false
            || ! is_array($metadata['feature_schema'] ?? null)
            || ($metadata['feature_schema'] ?? []) === []
            || ! is_array($metadata['dependency_versions'] ?? null)
            || ! is_array($data['metrics'] ?? null)
            || ! is_array($data['parameters'] ?? null)
            || ($datasetProvenance['dataset_id'] ?? null) !== $version->dataset_id
            || ($datasetProvenance['dataset_version_id'] ?? null) !== $version->id
            || ($datasetProvenance['dataset_checksum'] ?? null) !== $verifiedDatasetChecksum
            || ! is_string($data['artifact_path'] ?? null)
            || trim($data['artifact_path']) === ''
            || ($metadata['request_id'] ?? null) !== $job->job_uuid
        ) {
            throw new RuntimeException('Hasil training FastAPI tidak cocok dengan dataset, target, job, atau checksum yang diminta.');
        }

        $algorithm = $metadata['algorithm'] ?? null;
        if (! is_string($algorithm) || ! in_array($algorithm, $pipeline['algorithms'] ?? [], true)) {
            throw new RuntimeException('Algoritma pada metadata artifact tidak diizinkan untuk target ini.');
        }
        $taskType = $metadata['task_type'] ?? null;
        $validTaskType = $targetSlug === 'education_indicator_rf'
            ? in_array($taskType, ['classification', 'regression'], true)
            : $taskType === ($pipeline['task_type'] ?? null);
        if (! $validTaskType) {
            throw new RuntimeException('Task type pada metadata artifact tidak cocok dengan pipeline target.');
        }

        $verification = $this->verifyArtifactByTarget(
            $sectorSlug,
            $targetSlug,
            $job->job_uuid,
            $checksum,
        )['data'] ?? null;
        if (! is_array($verification)
            || ($verification['available'] ?? false) !== true
            || ($verification['checksum_valid'] ?? false) !== true
            || ($verification['compatible'] ?? false) !== true
            || ! hash_equals($checksum, (string) ($verification['checksum'] ?? ''))) {
            throw new RuntimeException('FastAPI tidak dapat memverifikasi artifact candidate yang baru dibuat.');
        }

        return $data;
    }

    public function clusterEducation(array $payload, ?string $candidateId = null): array
    {
        if ($candidateId !== null && trim($candidateId) === '') {
            throw new RuntimeException(
                'Versi model pendidikan pada job tidak valid.',
                422,
            );
        }

        return $this->sendMlRequest(
            path: $candidateId
                ? '/api/ml/pendidikan/cluster-students-by-version'
                : '/api/ml/pendidikan/cluster-students',
            payload: $candidateId
                ? [...$payload, 'candidate_id' => $candidateId]
                : $payload,
            failureMessage: 'ML Service gagal memproses target pendidikan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak pendidikan yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function trainEducation(array $payload, ?int $timeout = null): array
    {
        if (! $this->registry()->getTrainingPipeline('pendidikan', 'student_distribution_cluster')) {
            throw new RuntimeException('Target pendidikan legacy tidak tersedia untuk training.', 422);
        }

        return $this->sendMlRequest(
            path: '/api/ml/pendidikan/train-students',
            payload: $payload,
            timeout: $timeout ?? (int) config('services.ml.training_timeout', 600),
            failureMessage: 'ML Service gagal memproses target pendidikan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak pendidikan yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function activateEducationModel(string $candidateId): array
    {
        if (! $this->registry()->getTrainingPipeline('pendidikan', 'student_distribution_cluster')) {
            throw new RuntimeException('Target pendidikan legacy tidak tersedia untuk aktivasi.', 422);
        }

        return $this->sendMlRequest(
            path: '/api/ml/pendidikan/activate-students',
            payload: ['candidate_id' => $candidateId],
            failureMessage: 'ML Service gagal memproses target pendidikan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak pendidikan yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function rollbackEducationModel(): array
    {
        if (! $this->registry()->getTrainingPipeline('pendidikan', 'student_distribution_cluster')) {
            throw new RuntimeException('Target pendidikan legacy tidak tersedia untuk rollback.', 422);
        }

        return $this->sendMlRequest(
            path: '/api/ml/pendidikan/rollback-students',
            payload: [],
            failureMessage: 'ML Service gagal memproses target pendidikan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak pendidikan yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function activatePopulationModel(string $candidateId): array
    {
        return $this->sendMlRequest(
            path: '/api/ml/kependudukan/activate',
            payload: ['candidate_id' => $candidateId],
            failureMessage: 'ML Service gagal mengaktifkan model kependudukan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak aktivasi yang tidak valid.',
            allowedStatuses: [404, 422],
            requireDataArray: false,
            extractBodyDetail: true,
        );
    }

    public function rollbackPopulationModel(): array
    {
        return $this->sendMlRequest(
            path: '/api/ml/kependudukan/rollback',
            payload: [],
            failureMessage: 'ML Service gagal melakukan rollback model kependudukan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak rollback yang tidak valid.',
            allowedStatuses: [404, 422],
            requireDataArray: false,
            extractBodyDetail: true,
        );
    }

    public function trainPopulation(array $payload, ?int $timeout = null): array
    {
        return $this->sendMlRequest(
            path: '/api/ml/kependudukan/train',
            payload: $payload,
            timeout: $timeout ?? (int) config('services.ml.training_timeout', 600),
            failureMessage: 'ML Service gagal melakukan training kependudukan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak training yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            extractBodyDetail: true,
        );
    }

    public function clusterPopulation(array $payload, ?string $candidateId = null): array
    {
        if ($candidateId !== null && trim($candidateId) === '') {
            throw new RuntimeException(
                'Versi model kependudukan pada job tidak valid.',
                422,
            );
        }

        $result = $this->sendMlRequest(
            path: $candidateId
                ? '/api/ml/kependudukan/cluster-by-version'
                : '/api/ml/kependudukan/cluster',
            payload: $candidateId
                ? [...$payload, 'candidate_id' => $candidateId]
                : $payload,
            failureMessage: 'ML Service gagal memproses clustering kependudukan.',
            invalidContractMessage: 'ML Service mengembalikan kontrak clustering yang tidak valid.',
            allowedStatuses: [404, 422, 501],
            requireDataArray: false,
            extractBodyDetail: true,
        );

        $clusterId = $result['data']['cluster_id'] ?? null;
        if (! is_int($clusterId)) {
            Log::error('ML Service returned an invalid clustering contract.', [
                'path' => $candidateId
                    ? '/api/ml/kependudukan/cluster-by-version'
                    : '/api/ml/kependudukan/cluster',
            ]);

            throw new RuntimeException(
                'ML Service mengembalikan kontrak clustering yang tidak valid.',
                502,
            );
        }

        return $result;
    }

    public function predictDisaster(array $payload): array
    {
        return $this->sendMlRequest(
            path: '/api/ml/kebencanaan/predict-disaster',
            payload: $payload,
            failureMessage: 'ML Service failed to process the request.',
            invalidContractMessage: 'ML Service returned an invalid response.',
            allowedStatuses: [501],
            notAvailableMessage: 'Model prediksi kebencanaan belum tersedia.',
        );
    }

    public function readinessStatus(): string
    {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        if ($baseUrl === '') {
            return 'unavailable';
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(2)
                ->timeout(2)
                ->get($baseUrl.'/ready');

            $body = $response->json();
            $reported = is_array($body) ? ($body['status'] ?? null) : null;
            if ($reported === 'ready') {
                return 'available';
            }
            if (in_array($reported, ['available', 'degraded', 'unavailable'], true)) {
                return $reported;
            }

            return $response->successful() ? 'available' : 'unavailable';
        } catch (\Throwable) {
            return 'unavailable';
        }
    }

    public function cancelTraining(string $jobUuid): array
    {
        return $this->sendMlRequest(
            path: '/api/ml/training/cancel/'.urlencode($jobUuid),
            payload: [],
            timeout: 5,
            failureMessage: 'Gagal mengirim sinyal pembatalan ke ML Service.',
            invalidContractMessage: 'ML Service mengembalikan kontrak pembatalan yang tidak valid.',
            allowedStatuses: [404, 422],
            requireDataArray: false,
            extractBodyDetail: true,
        );
    }

    public function trainingStatus(string $jobUuid): array
    {
        return $this->sendMlRequest(
            path: '/api/ml/training/status/'.urlencode($jobUuid),
            payload: [],
            method: 'GET',
            timeout: 5,
            failureMessage: 'Gagal mengambil status eksekusi training dari ML Service.',
            invalidContractMessage: 'ML Service mengembalikan kontrak status training yang tidak valid.',
            allowedStatuses: [404, 422],
            requireDataArray: false,
            extractBodyDetail: true,
        );
    }

    /**
     * Unified HTTP transport for FastAPI ML service calls with structured error logging.
     *
     * @param  array<int, int>  $allowedStatuses
     */
    private function sendMlRequest(
        string $path,
        array $payload,
        string $failureMessage,
        string $invalidContractMessage,
        array $allowedStatuses = [501],
        string $method = 'POST',
        ?int $timeout = null,
        bool $requireDataArray = true,
        bool $extractBodyDetail = false,
        ?string $notAvailableMessage = null,
    ): array {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');
        $resolvedTimeout = max(1, $timeout ?? (int) config('services.ml.timeout', 30));
        $correlationId = $payload['request_id']
            ?? $payload['job_uuid']
            ?? (app()->bound('request') ? request()->attributes->get(\App\Http\Middleware\AssignRequestId::ATTRIBUTE_KEY) : null);
        if (! is_string($correlationId) || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $correlationId)) {
            $correlationId = (string) Str::uuid();
        }

        if ($baseUrl === '' || $apiKey === '') {
            Log::error('ML Service configuration is incomplete.', [
                'path' => $path,
                'error_code' => 'INTERNAL_ERROR',
                'correlation_id' => $correlationId,
            ]);
            throw new MlServiceException(
                category: 'INTERNAL_ERROR',
                retryable: false,
                httpStatus: 502,
                message: 'ML Service is not configured correctly.',
            );
        }

        try {
            $pending = Http::acceptJson()
                ->asJson()
                ->withHeaders([
                    'X-ML-API-Key' => $apiKey,
                    'X-Correlation-ID' => $correlationId,
                    'X-Request-Id' => $correlationId,
                ])
                ->connectTimeout(5)
                ->timeout($resolvedTimeout);

            $response = $method === 'POST'
                ? $pending->post($baseUrl.$path, $payload)
                : $pending->send($method, $baseUrl.$path);

            if ($response->status() === 501 && $notAvailableMessage !== null) {
                throw new RuntimeException($notAvailableMessage, 501);
            }

            if ($response->failed()) {
                $upstreamStatus = $response->status();
                $body = $extractBodyDetail ? $response->json() : null;
                $detail = is_array($body) && is_array($body['detail'] ?? null)
                    ? $body['detail']
                    : [];
                $remoteCode = '';
                if (is_array($body)) {
                    $remoteCode = strtoupper((string) (
                        $detail['canonical_code']
                        ?? $body['canonical_code']
                        ?? $body['code']
                        ?? $detail['code']
                        ?? ''
                    ));
                    if ($remoteCode === '' && is_string($body['detail'] ?? null)
                        && preg_match('/^([A-Z][A-Z0-9_]{3,60})\s*:/', trim($body['detail']), $matches)) {
                        $remoteCode = strtoupper($matches[1]);
                    }
                }
                $remoteCode = match ($remoteCode) {
                    'PII_NOT_ALLOWED' => 'PII_DETECTED',
                    'FIXTURE_ARTIFACT_NOT_ALLOWED', 'REJECTED_ARTIFACT' => 'MODEL_GOVERNANCE_BLOCKED',
                    'INCOMPATIBLE_MODEL' => 'TARGET_SECTOR_MISMATCH',
                    default => $remoteCode,
                };
                $allowedCategories = [
                    'INVALID_REQUEST',
                    'INVALID_DATASET',
                    'DATASET_NOT_FOUND',
                    'DATASET_VERSION_MISMATCH',
                    'DATASET_CHECKSUM_MISMATCH',
                    'DATASET_NOT_VALIDATED',
                    'DATASET_NOT_TRAINING_READY',
                    'SCHEMA_MISMATCH',
                    'FEATURE_SCHEMA_MISMATCH',
                    'TARGET_MISMATCH',
                    'SECTOR_MISMATCH',
                    'TARGET_SECTOR_MISMATCH',
                    'TARGET_NOT_SUPPORTED',
                    'LEGACY_TARGET_DEPRECATED',
                    'INSUFFICIENT_DATA',
                    'INVALID_LABEL',
                    'DATA_LEAKAGE_DETECTED',
                    'PII_DETECTED',
                    'MODEL_NOT_AVAILABLE',
                    'MODEL_NOT_ACTIVE',
                    'MODEL_GOVERNANCE_BLOCKED',
                    'ARTIFACT_INVALID',
                    'ARTIFACT_CHECKSUM_MISMATCH',
                    'TRAINING_FAILED',
                    'EVALUATION_FAILED',
                    'INFERENCE_FAILED',
                    'SERVICE_UNAVAILABLE',
                    'UPSTREAM_UNAVAILABLE',
                    'UPSTREAM_TIMEOUT',
                    'ML_SERVICE_ERROR',
                    'AUTHENTICATION_FAILED',
                    'REQUEST_TIMEOUT',
                    'GOVERNANCE_REJECTED',
                    'INTERNAL_ERROR',
                ];
                $category = in_array($remoteCode, $allowedCategories, true)
                    ? $remoteCode
                    : match (true) {
                        in_array($upstreamStatus, [401, 403], true) => 'AUTHENTICATION_FAILED',
                        in_array($upstreamStatus, [408, 504], true) => 'REQUEST_TIMEOUT',
                        $upstreamStatus === 410 => 'LEGACY_TARGET_DEPRECATED',
                        $upstreamStatus === 404 => 'MODEL_NOT_AVAILABLE',
                        $upstreamStatus === 422 => 'INVALID_REQUEST',
                        $upstreamStatus === 501 => 'MODEL_NOT_AVAILABLE',
                        $upstreamStatus === 500 => 'ML_SERVICE_ERROR',
                        $upstreamStatus >= 500 => 'SERVICE_UNAVAILABLE',
                        default => 'INVALID_REQUEST',
                    };
                $retryable = in_array($category, ['SERVICE_UNAVAILABLE', 'UPSTREAM_UNAVAILABLE', 'REQUEST_TIMEOUT', 'UPSTREAM_TIMEOUT'], true)
                    || ($category === 'ML_SERVICE_ERROR' && $upstreamStatus === 500);
                $statusCode = match (true) {
                    in_array($upstreamStatus, [401, 403], true) => 502,
                    in_array($upstreamStatus, [408, 504], true) => 504,
                    $upstreamStatus === 410 => 410,
                    $upstreamStatus === 503 => 503,
                    in_array($upstreamStatus, $allowedStatuses, true) => $upstreamStatus,
                    $upstreamStatus >= 500 => 502,
                    default => 422,
                };

                Log::error('ML Service returned an error response.', [
                    'path' => $path,
                    'status' => $upstreamStatus,
                    'error_code' => $category,
                    'correlation_id' => $correlationId,
                ]);

                throw new MlServiceException(
                    category: $category,
                    retryable: $retryable,
                    httpStatus: $statusCode,
                    message: $failureMessage,
                );
            }

            $result = $response->json();
            $validData = ! $requireDataArray || is_array($result['data'] ?? null);

            if (! is_array($result) || ($result['status'] ?? null) !== 'success' || ! $validData) {
                Log::error('ML Service returned an invalid response contract.', [
                    'path' => $path,
                    'status' => $response->status(),
                    'error_code' => 'INTERNAL_ERROR',
                    'correlation_id' => $correlationId,
                ]);

                throw new MlServiceException(
                    category: 'INTERNAL_ERROR',
                    retryable: false,
                    httpStatus: 502,
                    message: $invalidContractMessage,
                );
            }

            return $result;
        } catch (ConnectionException $exception) {
            $exceptionMessage = strtolower($exception->getMessage());
            $isTimeout = str_contains($exceptionMessage, 'timed out')
                || str_contains($exceptionMessage, 'timeout');
            $isConnectionTimeout = $isTimeout && str_contains($exceptionMessage, 'connect');
            $category = $isTimeout ? 'REQUEST_TIMEOUT' : 'SERVICE_UNAVAILABLE';
            $transportStage = $isConnectionTimeout ? 'connection' : ($isTimeout ? 'request' : null);

            Log::error('ML Service transport request failed.', [
                'path' => $path,
                'error_code' => $category,
                'transport_stage' => $transportStage,
                'correlation_id' => $correlationId,
                'connect_timeout_seconds' => 5,
                'request_timeout_seconds' => $resolvedTimeout,
            ]);

            throw new MlServiceException(
                category: $category,
                retryable: true,
                httpStatus: $isTimeout ? 504 : 502,
                message: $isTimeout
                    ? 'ML Service request timed out.'
                    : 'ML Service is currently unreachable.',
                transportStage: $transportStage,
                previous: $exception,
            );
        }
    }
}
