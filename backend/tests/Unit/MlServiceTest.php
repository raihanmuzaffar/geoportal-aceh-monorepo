<?php

namespace Tests\Unit;

use App\Exceptions\MlServiceException;
use App\Models\DatasetVersion;
use App\Models\MlTrainingJob;
use App\Services\MlService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MlServiceTest extends TestCase
{
    private MlService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Config::set('services.ml.timeout', 30);

        $this->service = app(MlService::class);
    }

    private function validPayload(): array
    {
        return [
            'disaster_type' => 'Banjir',
            'latitude' => 4.6,
            'longitude' => 96.8,
            'rainfall_mm' => 120,
            'elevation_m' => 50,
            'slope_deg' => 5,
        ];
    }

    public function test_it_sends_api_key_and_payload_to_fastapi(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'success',
                'data' => [
                    'risk_level' => 'Rendah',
                ],
            ], 200),
        ]);

        $result = $this->service->predictDisaster($this->validPayload());

        $this->assertSame('success', $result['status']);
        $this->assertSame('Rendah', $result['data']['risk_level']);

        Http::assertSent(function (ClientRequest $request) {
            return $request->method() === 'POST'
                && $request->url() ===
                    'http://ml-service:8001/api/ml/kebencanaan/predict-disaster'
                && $request->hasHeader(
                    'X-ML-API-Key',
                    'test-ml-secret'
                )
                && $request->hasHeader('X-Correlation-ID')
                && $request['disaster_type'] === 'Banjir';
        });
    }

    public function test_training_uses_request_id_as_transport_correlation_id(): void
    {
        $requestId = 'c92de3a1-c8c1-4ad0-9c2a-0f5adad1c551';
        Http::fake([
            '*' => Http::response(['status' => 'success', 'data' => []], 200),
        ]);

        $this->service->trainByTarget(
            'kependudukan',
            'population_cluster',
            ['request_id' => $requestId],
            timeout: 540,
        );

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'http://ml-service:8001/api/ml/kependudukan/train'
            && $request->hasHeader('X-Correlation-ID', $requestId)
            && $request['request_id'] === $requestId
        );
    }

    public function test_upstream_authentication_errors_are_sanitized_and_non_retryable(): void
    {
        Http::fake([
            '*' => Http::response(['detail' => 'token test-ml-secret leaked'], 401),
        ]);

        try {
            $this->service->predictDisaster($this->validPayload());
            $this->fail('Expected sanitized authentication exception.');
        } catch (MlServiceException $exception) {
            $this->assertSame('AUTHENTICATION_FAILED', $exception->category);
            $this->assertFalse($exception->retryable);
            $this->assertSame(502, $exception->getCode());
            $this->assertStringNotContainsString('test-ml-secret', $exception->getMessage());
            $this->assertSame('ML Service failed to process the request.', $exception->getMessage());
        }
    }

    public function test_it_rejects_missing_service_configuration(): void
    {
        Config::set('services.ml.api_key', '');

        try {
            $this->service->predictDisaster($this->validPayload());
            $this->fail('Expected ML configuration exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame(502, $exception->getCode());
            $this->assertSame(
                'ML Service is not configured correctly.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_it_returns_501_when_model_is_unavailable(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'error',
                'code' => 'MODEL_NOT_AVAILABLE',
                'message' => 'Model belum tersedia.',
                'data' => null,
            ], 501),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(501);
        $this->expectExceptionMessage(
            'Model prediksi kebencanaan belum tersedia.'
        );

        $this->service->predictDisaster($this->validPayload());
    }

    public function test_it_converts_unauthorized_response_to_502(): void
    {
        Http::fake([
            '*' => Http::response([
                'detail' => 'Unauthorized',
            ], 401),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(502);
        $this->expectExceptionMessage(
            'ML Service failed to process the request.'
        );

        $this->service->predictDisaster($this->validPayload());
    }

    public function test_it_converts_server_error_response_to_502(): void
    {
        Http::fake([
            '*' => Http::response([
                'detail' => 'Internal Server Error',
            ], 500),
        ]);

        try {
            $this->service->predictDisaster($this->validPayload());
            $this->fail('Expected ML_SERVICE_ERROR.');
        } catch (MlServiceException $exception) {
            $this->assertSame('ML_SERVICE_ERROR', $exception->category);
            $this->assertSame('ML_SERVICE_ERROR', $exception->apiCode());
            $this->assertTrue($exception->retryable);
            $this->assertSame(502, $exception->getCode());
            $this->assertStringNotContainsString('Internal Server Error', $exception->getMessage());
        }
    }

    public function test_it_classifies_fastapi_503_as_retryable_service_unavailable(): void
    {
        Http::fake([
            '*' => Http::response(['detail' => 'Temporary failure'], 503),
        ]);

        try {
            $this->service->predictDisaster($this->validPayload());
            $this->fail('Expected SERVICE_UNAVAILABLE.');
        } catch (MlServiceException $exception) {
            $this->assertSame('SERVICE_UNAVAILABLE', $exception->category);
            $this->assertSame('SERVICE_UNAVAILABLE', $exception->apiCode());
            $this->assertTrue($exception->retryable);
            $this->assertSame(503, $exception->getCode());
        }
    }

    public function test_it_maps_request_timeout_to_ml_timeout_and_keeps_it_retryable(): void
    {
        Http::fake([
            '*' => Http::response(['detail' => 'Request timeout'], 504),
        ]);

        try {
            $this->service->predictDisaster($this->validPayload());
            $this->fail('Expected request timeout.');
        } catch (MlServiceException $exception) {
            $this->assertSame('REQUEST_TIMEOUT', $exception->category);
            $this->assertSame('ML_TIMEOUT', $exception->apiCode());
            $this->assertTrue($exception->retryable);
            $this->assertSame(504, $exception->getCode());
        }
    }

    public function test_it_converts_connection_failure_to_502(): void
    {
        Http::fake([
            '*' => Http::failedConnection(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(502);
        $this->expectExceptionMessage(
            'ML Service is currently unreachable.'
        );

        $this->service->predictDisaster($this->validPayload());
    }

    public function test_it_rejects_invalid_success_response_contract(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'success',
                'data' => null,
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(502);
        $this->expectExceptionMessage(
            'ML Service returned an invalid response.'
        );

        $this->service->predictDisaster($this->validPayload());
    }

    public function test_it_calls_education_cluster_endpoint_with_api_key(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'success',
                'data' => [
                    'cluster_id' => 1,
                    'cluster_name' => 'Kelompok 2',
                ],
            ], 200),
        ]);

        $result = $this->service->clusterEducation([
            'kode_wilayah' => '1101',
            'nama_wilayah' => 'Kabupaten Simeulue',
            'jumlah_murid_sd' => 9563,
            'jumlah_murid_smp' => 3995,
            'jumlah_murid_sma' => 3808,
        ]);

        $this->assertSame(1, $result['data']['cluster_id']);
        Http::assertSent(function (ClientRequest $request) {
            return $request->method() === 'POST'
                && $request->url() ===
                    'http://ml-service:8001/api/ml/pendidikan/cluster-students'
                && $request->hasHeader(
                    'X-ML-API-Key',
                    'test-ml-secret'
                )
                && $request['kode_wilayah'] === '1101';
        });
    }

    public function test_it_rejects_deprecated_education_training_target_before_http_call(): void
    {
        Http::fake();

        try {
            $this->service->trainEducation([
                'job_uuid' => 'education-candidate',
                'tahun' => 2024,
                'rows' => [],
            ]);
            $this->fail('Deprecated education targets must not dispatch training.');
        } catch (RuntimeException $exception) {
            $this->assertSame(422, $exception->getCode());
        }

        Http::assertNothingSent();
    }

    public function test_it_verifies_candidate_metadata_checksum_and_persisted_artifact_before_registration(): void
    {
        $uuid = '8a1b0205-09b2-4c8f-a41d-6d89139a12ac';
        $datasetChecksum = str_repeat('a', 64);
        $artifactChecksum = str_repeat('b', 64);
        $job = new MlTrainingJob;
        $job->id = 17;
        $job->job_uuid = $uuid;
        $version = new DatasetVersion;
        $version->id = 31;
        $version->dataset_id = 12;

        $metadata = [
            'model_version' => $uuid,
            'sector' => 'kependudukan',
            'target' => 'population_cluster',
            'target_code' => 'population_cluster',
            'task_type' => 'clustering',
            'algorithm' => 'K-Means',
            'dataset_id' => 12,
            'dataset_version_id' => 31,
            'dataset_checksum' => $datasetChecksum,
            'training_job_id' => 17,
            'request_id' => $uuid,
            'pipeline_version' => '2.1.0',
            'checksum' => $artifactChecksum,
            'active' => false,
            'feature_schema' => ['jumlah_penduduk', 'kepadatan_penduduk_per_km2'],
            'dependency_versions' => ['scikit_learn' => '1.7.0'],
        ];
        $trainingResult = [
            'status' => 'success',
            'data' => [
                'candidate_id' => $uuid,
                'sector' => 'kependudukan',
                'training_job_id' => 17,
                'artifact_path' => 'artifacts/kependudukan/candidates/'.$uuid.'.joblib',
                'checksum' => $artifactChecksum,
                'artifact_checksum' => $artifactChecksum,
                'artifact_metadata' => $metadata,
                'dataset_provenance' => [
                    'dataset_id' => 12,
                    'dataset_version_id' => 31,
                    'dataset_checksum' => $datasetChecksum,
                ],
                'target_code' => 'population_cluster',
                'pipeline_version' => '2.1.0',
                'status' => 'COMPLETED',
                'framework' => 'scikit-learn',
                'parameters' => ['n_clusters' => 3],
                'metrics' => ['inertia' => 1.2],
            ],
        ];
        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/verify' => Http::response([
                'status' => 'success',
                'data' => [
                    'available' => true,
                    'checksum_valid' => true,
                    'compatible' => true,
                    'checksum' => $artifactChecksum,
                ],
            ], 200),
        ]);

        $result = $this->service->verifyTrainingCandidate(
            $trainingResult,
            'kependudukan',
            'population_cluster',
            $job,
            $version,
            $datasetChecksum,
        );

        $this->assertSame($uuid, $result['candidate_id']);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'http://ml-service:8001/api/ml/kependudukan/verify'
            && $request['candidate_id'] === $uuid
            && $request['expected_checksum'] === $artifactChecksum
        );
    }

    public function test_it_rejects_candidate_response_with_a_different_dataset_version(): void
    {
        $uuid = '8a1b0205-09b2-4c8f-a41d-6d89139a12ac';
        $job = new MlTrainingJob;
        $job->id = 17;
        $job->job_uuid = $uuid;
        $version = new DatasetVersion;
        $version->id = 31;
        $version->dataset_id = 12;
        $trainingResult = [
            'data' => [
                'candidate_id' => 'different-candidate',
                'checksum' => str_repeat('b', 64),
                'artifact_checksum' => str_repeat('b', 64),
            ],
        ];
        Http::fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Hasil training FastAPI tidak cocok');

        $this->service->verifyTrainingCandidate(
            $trainingResult,
            'kependudukan',
            'population_cluster',
            $job,
            $version,
            str_repeat('a', 64),
        );
    }
}
