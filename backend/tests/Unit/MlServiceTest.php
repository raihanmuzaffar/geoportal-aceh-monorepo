<?php

namespace Tests\Unit;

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
                && $request['disaster_type'] === 'Banjir';
        });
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

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(502);
        $this->expectExceptionMessage(
            'ML Service failed to process the request.'
        );

        $this->service->predictDisaster($this->validPayload());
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

    public function test_it_calls_education_training_endpoint(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'success',
                'data' => [
                    'candidate_id' => 'education-candidate',
                    'checksum' => 'test-checksum',
                    'framework' => 'scikit-learn',
                    'parameters' => ['n_clusters' => 3],
                    'metrics' => ['silhouette_score' => 0.61],
                    'artifact_path' => 'artifacts/education.joblib',
                ],
            ], 200),
        ]);

        $result = $this->service->trainEducation([
            'job_uuid' => 'education-candidate',
            'tahun' => 2024,
            'rows' => [],
        ]);

        $this->assertSame(
            'education-candidate',
            $result['data']['candidate_id']
        );
        Http::assertSent(function (ClientRequest $request) {
            return $request->url() ===
                'http://ml-service:8001/api/ml/pendidikan/train-students';
        });
    }
}
