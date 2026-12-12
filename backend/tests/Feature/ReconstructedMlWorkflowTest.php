<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MlModelVersion;
use App\Models\MlPredictionJob;
use App\Models\User;
use App\Services\MlReadinessService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReconstructedMlWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian arsitektur ML rekonstruksi hanya berjalan pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Config::set('services.ml.enforce_maker_checker', false);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_per_target_readiness_separates_training_inference_and_never_trusts_raw_disk_artifact_alone(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        Http::fake([
            'ml-service:8001/ready' => Http::response([
                'status' => 'degraded',
                'models' => [
                    'kependudukan' => 'available',
                    'pendidikan' => 'unavailable',
                    'kesehatan' => 'unavailable',
                    'pertanian' => 'unavailable',
                    'kebencanaan' => 'unavailable',
                ],
                'targets' => [
                    'population_cluster' => 'available',
                    'population_forecast' => 'unavailable',
                    'education_indicator_rf' => 'unavailable',
                    'agriculture_region_cluster' => 'unavailable',
                    'health_region_cluster' => 'unavailable',
                    'disaster_risk_classification' => 'unavailable',
                ],
            ], 200),
        ]);

        $res = $this->actingAs($adminMl, 'sanctum')->getJson('/api/v1/ml/readiness')->assertStatus(200);
        $entries = collect($res->json('data'));

        // Kependudukan baseline disk artifact exists without governance DB activation => DEGRADED (NOT READY!)
        $pop = $entries->firstWhere('target', 'population_cluster');
        $this->assertNotNull($pop);
        $this->assertSame(MlReadinessService::STATUS_DEGRADED, $pop['status']);
        $this->assertFalse($pop['inference_readiness']['ready']);
        $this->assertFalse($pop['deployment_readiness']['has_active_db_model']);

        // Unseeded targets without datasets report NO_DATA
        foreach (['education_indicator_rf', 'agriculture_region_cluster', 'health_region_cluster', 'disaster_risk_classification'] as $targetSlug) {
            $item = $entries->firstWhere('target', $targetSlug);
            $this->assertNotNull($item, "Missing readiness entry for {$targetSlug}");
            $this->assertContains($item['status'], [MlReadinessService::STATUS_NO_DATA, 'deprecated']);
            $this->assertFalse($item['training_readiness']['ready']);
            $this->assertFalse($item['inference_readiness']['ready']);
        }
    }

    public function test_validation_rejects_pii_and_insufficient_single_feature_clustering_datasets(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        // 1. Kesehatan dataset with PII column must fail validation
        $piiCsv = implode("\n", [
            'kode_wilayah,nama_wilayah,nik,jumlah_faskes,jumlah_tenaga_medis',
            '1101,Simeulue,1101010101010001,12,240',
            '1102,Aceh Singkil,1102010101010001,14,280',
            '1103,Aceh Selatan,1103010101010001,18,320',
            '1108,Aceh Besar,1108010101010001,35,760',
            '1171,Banda Aceh,1171010101010001,48,1450',
            '1174,Lhokseumawe,1174010101010001,24,620',
        ]);
        $upPii = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kesehatan',
            'target_slug' => 'health_region_cluster',
            'title' => 'Kesehatan Dengan PII',
            'file' => UploadedFile::fake()->createWithContent('health_pii.csv', $piiCsv),
        ])->assertStatus(201);

        $valPii = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/datasets/versions/'.$upPii->json('data.version.id').'/validate')
            ->assertStatus(200);
        $this->assertSame('failed', $valPii->json('data.status'));
        $this->assertSame('pii_not_allowed', $valPii->json('data.anomalies.0.type'));

        // 2. Pertanian clustering CSV with only 1 numeric feature must fail validation (min_complete_numeric=2)
        $singleColCsv = implode("\n", [
            'kode_wilayah,nama_wilayah,produksi_padi',
            '1101,Simeulue,15000',
            '1102,Aceh Singkil,18000',
            '1103,Aceh Selatan,24000',
            '1108,Aceh Besar,82000',
            '1111,Aceh Utara,140000',
            '1110,Bireuen,95000',
        ]);
        $upAgri = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'pertanian',
            'target_slug' => 'agriculture_region_cluster',
            'title' => 'Pertanian Satu Fitur',
            'file' => UploadedFile::fake()->createWithContent('agri_1col.csv', $singleColCsv),
        ])->assertStatus(201);

        $valAgri = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/datasets/versions/'.$upAgri->json('data.version.id').'/validate')
            ->assertStatus(200);
        $this->assertSame('failed', $valAgri->json('data.status'));
        $this->assertSame('insufficient_complete_numeric_features', $valAgri->json('data.anomalies.0.type'));
    }

    public function test_education_random_forest_and_disaster_rf_governance_flow_end_to_end(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $checksumEdu = str_repeat('a', 64);
        $checksumDis = str_repeat('b', 64);

        $capturedEduUuid = 'edu-rf-uuid-1';
        $capturedDisUuid = 'dis-rf-uuid-1';
        Http::fake([
            'ml-service:8001/ready' => Http::response([
                'status' => 'degraded',
                'models' => ['kependudukan' => 'available', 'pendidikan' => 'available', 'kebencanaan' => 'available', 'pertanian' => 'unavailable', 'kesehatan' => 'unavailable'],
                'targets' => ['education_indicator_rf' => 'available', 'disaster_risk_classification' => 'available'],
            ], 200),
            'ml-service:8001/api/ml/pendidikan/train-rf' => function (ClientRequest $request) use ($checksumEdu, &$capturedEduUuid) {
                $body = $request->data();
                $capturedEduUuid = (string) ($body['job_uuid'] ?? 'edu-rf-uuid-1');
                $pipelineVersion = (string) ($body['pipeline_version'] ?? '2.1.0');
                $featureSchema = array_values(array_filter((array) ($body['feature_schema'] ?? ['jumlah_guru', 'jumlah_murid_sd'])));

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $capturedEduUuid,
                        'sector' => 'pendidikan',
                        'training_job_id' => $body['training_job_id'] ?? null,
                        'status' => 'COMPLETED',
                        'target_code' => 'education_indicator_rf',
                        'pipeline_version' => $pipelineVersion,
                        'artifact_path' => "artifacts/pendidikan_rf/candidates/{$capturedEduUuid}.joblib",
                        'checksum' => $checksumEdu,
                        'artifact_checksum' => $checksumEdu,
                        'framework' => 'scikit-learn',
                        'parameters' => ['target_column' => 'rasio_murid_guru', 'n_estimators' => 150],
                        'metrics' => [
                            'mae' => 0.41,
                            'rmse' => 0.55,
                            'r2' => 0.89,
                            'feature_importance' => ['jumlah_guru' => 0.62, 'jumlah_murid_sd' => 0.38],
                        ],
                        'dataset_provenance' => [
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                        ],
                        'artifact_metadata' => [
                            'model_version' => $capturedEduUuid,
                            'sector' => 'pendidikan',
                            'target_code' => 'education_indicator_rf',
                            'task_type' => 'regression',
                            'algorithm' => 'RandomForestRegressor',
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                            'training_job_id' => $body['training_job_id'] ?? null,
                            'request_id' => $body['request_id'] ?? null,
                            'pipeline_version' => $pipelineVersion,
                            'checksum' => $checksumEdu,
                            'active' => false,
                            'feature_schema' => $featureSchema !== [] ? $featureSchema : ['jumlah_guru', 'jumlah_murid_sd'],
                            'dependency_versions' => ['python' => '3.14.10', 'scikit-learn' => '1.9.1'],
                        ],
                    ],
                ], 200);
            },
            'ml-service:8001/api/ml/pendidikan/verify-rf*' => function () use ($checksumEdu, &$capturedEduUuid) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $checksumEdu,
                        'version' => $capturedEduUuid,
                    ],
                ], 200);
            },
            'ml-service:8001/api/ml/pendidikan/activate-rf' => function () use ($checksumEdu, &$capturedEduUuid) {
                return Http::response([
                    'status' => 'success',
                    'data' => ['active_version' => $capturedEduUuid, 'checksum' => $checksumEdu],
                ], 200);
            },
            'ml-service:8001/api/ml/pendidikan/predict-rf-by-version' => Http::response([
                'status' => 'success',
                'data' => [
                    'sector' => 'pendidikan',
                    'target' => 'education_indicator_rf',
                    'task_type' => 'regression',
                    'algorithm' => 'RandomForestRegressor',
                    'predictions' => [
                        ['kode_wilayah' => '1171', 'nama_wilayah' => 'Banda Aceh', 'predicted_value' => 12.6, 'unit' => 'rasio'],
                    ],
                ],
            ], 200),
            'ml-service:8001/api/ml/kebencanaan/train-risk' => function (ClientRequest $request) use ($checksumDis, &$capturedDisUuid) {
                $body = $request->data();
                $capturedDisUuid = (string) ($body['job_uuid'] ?? 'dis-rf-uuid-1');
                $pipelineVersion = (string) ($body['pipeline_version'] ?? '2.1.0');
                $featureSchema = array_values(array_filter((array) ($body['feature_schema'] ?? ['elevasi_m', 'curah_hujan_mm'])));

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $capturedDisUuid,
                        'sector' => 'kebencanaan',
                        'training_job_id' => $body['training_job_id'] ?? null,
                        'status' => 'COMPLETED',
                        'target_code' => 'disaster_risk_classification',
                        'pipeline_version' => $pipelineVersion,
                        'artifact_path' => "artifacts/kebencanaan_rf/candidates/{$capturedDisUuid}.joblib",
                        'checksum' => $checksumDis,
                        'artifact_checksum' => $checksumDis,
                        'framework' => 'scikit-learn',
                        'parameters' => ['target_column' => 'kategori_risiko', 'n_estimators' => 150],
                        'metrics' => [
                            'accuracy' => 0.88,
                            'precision' => 0.87,
                            'recall' => 0.88,
                            'f1_score' => 0.87,
                            'confusion_matrix' => [[5, 1], [1, 5]],
                            'feature_importance' => ['elevasi_m' => 0.45, 'curah_hujan_mm' => 0.55],
                        ],
                        'dataset_provenance' => [
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                        ],
                        'artifact_metadata' => [
                            'model_version' => $capturedDisUuid,
                            'sector' => 'kebencanaan',
                            'target_code' => 'disaster_risk_classification',
                            'task_type' => 'classification',
                            'algorithm' => 'RandomForestClassifier',
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                            'training_job_id' => $body['training_job_id'] ?? null,
                            'request_id' => $body['request_id'] ?? null,
                            'pipeline_version' => $pipelineVersion,
                            'checksum' => $checksumDis,
                            'active' => false,
                            'feature_schema' => $featureSchema !== [] ? $featureSchema : ['elevasi_m', 'curah_hujan_mm'],
                            'dependency_versions' => ['python' => '3.14.10', 'scikit-learn' => '1.9.1'],
                        ],
                    ],
                ], 200);
            },
            'ml-service:8001/api/ml/kebencanaan/verify-risk*' => function () use ($checksumDis, &$capturedDisUuid) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $checksumDis,
                        'version' => $capturedDisUuid,
                    ],
                ], 200);
            },
            'ml-service:8001/api/ml/kebencanaan/activate-risk' => function () use ($checksumDis, &$capturedDisUuid) {
                return Http::response([
                    'status' => 'success',
                    'data' => ['active_version' => $capturedDisUuid, 'checksum' => $checksumDis],
                ], 200);
            },
            'ml-service:8001/api/ml/kebencanaan/classify-risk-by-version' => Http::response([
                'status' => 'success',
                'data' => [
                    'sector' => 'kebencanaan',
                    'target' => 'disaster_risk_classification',
                    'task_type' => 'classification',
                    'algorithm' => 'RandomForestClassifier',
                    'predictions' => [
                        ['kode_wilayah' => '1171', 'nama_wilayah' => 'Banda Aceh', 'risk_category' => 'Tinggi', 'confidence' => 0.91],
                    ],
                ],
            ], 200),
        ]);

        // Education RF dataset upload -> validate -> approve -> train -> approve -> activate -> predict
        $eduCsv = implode("\n", [
            'kode_wilayah,nama_wilayah,tahun,jumlah_sekolah_sd,jumlah_murid_sd,jumlah_guru,persen_ruang_baik,rasio_murid_guru',
            '1101,Simeulue,2024,110,9500,750,72.5,12.7',
            '1102,Aceh Singkil,2024,125,17000,1100,68.0,15.5',
            '1103,Aceh Selatan,2024,150,20000,1400,74.0,14.3',
            '1104,Aceh Tenggara,2024,140,18500,1300,75.0,14.2',
            '1108,Aceh Besar,2024,210,32000,2200,79.0,14.5',
            '1109,Pidie,2024,240,34000,2350,77.0,14.5',
            '1111,Aceh Utara,2024,320,58000,3200,70.0,18.1',
            '1171,Banda Aceh,2024,95,25000,2000,88.0,12.5',
        ]);

        $upEdu = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'pendidikan',
            'target_slug' => 'education_indicator_rf',
            'title' => 'Data Rasio Pendidikan Aceh',
            'source' => 'Dinas Pendidikan Aceh',
            'file' => UploadedFile::fake()->createWithContent('edu_rf.csv', $eduCsv),
        ])->assertStatus(201);
        $eduVersionId = $upEdu->json('data.version.id');

        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$eduVersionId}/validate")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'passed');

        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$eduVersionId}/approve")
            ->assertStatus(200);

        $trEdu = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $eduVersionId,
            'target_slug' => 'education_indicator_rf',
            'algorithm' => 'RandomForestRegressor',
            'parameters' => ['target_column' => 'rasio_murid_guru', 'n_estimators' => 150],
        ])->assertStatus(202);

        $approveTrain = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests/'.$trEdu->json('data.id').'/approve')
            ->assertStatus(200);
        $candVersionId = $approveTrain->json('data.jobs.0.candidate_model_version_id');
        $this->assertNotNull($candVersionId);

        // Model must NOT be auto-activated
        $this->assertFalse((bool) MlModelVersion::query()->findOrFail($candVersionId)->is_active);

        $actReq = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$candVersionId}/activate")
            ->assertStatus(202);
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/model-approvals/'.$actReq->json('data.id').'/approve')
            ->assertStatus(200);

        $this->assertTrue((bool) MlModelVersion::query()->findOrFail($candVersionId)->is_active);

        // PII payload in prediction must be blocked before dispatching ML call
        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/predictions', [
            'dataset_version_id' => $eduVersionId,
            'target_slug' => 'education_indicator_rf',
            'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Banda Aceh', 'nik' => '1171010101010001']],
        ])->assertStatus(422)->assertJsonPath('code', 'PII_NOT_ALLOWED');

        $predRes = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/predictions', [
            'dataset_version_id' => $eduVersionId,
            'target_slug' => 'education_indicator_rf',
            'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Banda Aceh', 'jumlah_sekolah_sd' => 95, 'persen_ruang_baik' => 88.0]],
        ])->assertStatus(202);
        $this->assertSame(
            'completed',
            MlPredictionJob::query()->findOrFail($predRes->json('data.id'))->status,
        );

        // Readiness must now be READY for education_indicator_rf
        $readinessRes = $this->actingAs($adminMl, 'sanctum')->getJson('/api/v1/ml/readiness')->assertStatus(200);
        $eduReadiness = collect($readinessRes->json('data'))->firstWhere('target', 'education_indicator_rf');
        $this->assertSame(MlReadinessService::STATUS_READY, $eduReadiness['status']);

        Http::assertSent(fn (ClientRequest $req) => str_contains($req->url(), '/api/ml/pendidikan/train-rf'));
        Http::assertSent(fn (ClientRequest $req) => str_contains($req->url(), '/api/ml/pendidikan/activate-rf'));
        Http::assertSent(fn (ClientRequest $req) => str_contains($req->url(), '/api/ml/pendidikan/predict-rf-by-version'));

        $this->assertTrue(AuditLog::query()->where('action', 'training.approve')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'model.activate')->exists());
    }

    public function test_readiness_service_surfaces_explicit_fastapi_training_capability_degradation(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        $lines = ['kode_wilayah,nama_wilayah,tahun,jumlah_penduduk'];
        foreach ([['1171', 'Kota Banda Aceh', 235000], ['1174', 'Kota Lhokseumawe', 178000]] as [$code, $name, $base]) {
            foreach (range(2016, 2024) as $step => $yr) {
                $lines[] = sprintf('%s,%s,%d,%d', $code, $name, $year = $yr, $base + $step * 3000);
            }
        }

        $upload = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_forecast',
            'title' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA Readiness Capability Check',
            'source' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'source_organization' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'source_reference' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'source_verified' => true,
            'license_basis' => 'Test fixture',
            'period_year' => 2024,
            'region_scope' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA Aceh',
            'file' => UploadedFile::fake()->createWithContent('forecast_cap.csv', implode("\n", $lines)."\n"),
        ])->assertStatus(201);

        $versionId = (int) $upload->json('data.version.id');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertStatus(200);
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$versionId}/approve", [
            'source_organization' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'source_reference' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'source_verified' => true,
            'license_basis' => 'Test fixture',
        ])->assertStatus(200);

        Http::fake([
            'ml-service:8001/ready' => Http::response([
                'status' => 'degraded',
                'targets' => ['population_cluster' => 'available', 'population_forecast' => 'unavailable'],
                'target_capabilities' => [
                    'population_cluster' => ['training' => true, 'dependency_available' => true, 'inference' => true],
                    'population_forecast' => [
                        'training' => false,
                        'dependency_available' => false,
                        'training_reasons' => ['Dependency statsmodels belum tersedia pada runtime ML Service.'],
                        'inference' => false,
                        'inference_reason' => 'Belum ada model SARIMAX aktif.',
                    ],
                ],
            ], 200),
        ]);

        $readiness = $this->actingAs($adminMl, 'sanctum')->getJson('/api/v1/ml/readiness')->assertStatus(200);
        $forecast = collect($readiness->json('data'))->firstWhere('target', 'population_forecast');
        $this->assertFalse((bool) ($forecast['training_readiness']['ready'] ?? true));
        $this->assertSame(MlReadinessService::STATUS_DEGRADED, $forecast['training_readiness']['status']);
        $this->assertFalse((bool) ($forecast['training_readiness']['runtime_training_available'] ?? true));
    }
}
