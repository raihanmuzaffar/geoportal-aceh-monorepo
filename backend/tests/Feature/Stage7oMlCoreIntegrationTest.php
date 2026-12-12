<?php

namespace Tests\Feature;

use App\Exceptions\MlServiceException;
use App\Jobs\RunSectorTrainingJob;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\User;
use App\Services\DatasetGovernanceService;
use App\Services\GovernanceException;
use App\Services\MlModelExecutionPolicy;
use App\Services\MlModelGovernanceService;
use App\Services\MlPipelineRegistry;
use App\Services\MlService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class Stage7oMlCoreIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Stage 7O ML Core integration tests require PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'stage7o-integration-test-key');
        Config::set('services.ml.timeout', 30);
        Config::set('services.ml.training_timeout', 600);
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_laravel_pipeline_registry_matches_all_six_canonical_targets_and_blocks_legacy_targets(): void
    {
        $registry = app(MlPipelineRegistry::class);

        $expectedCanonical = [
            ['kependudukan', 'population_cluster', '/api/ml/kependudukan/train', '/api/ml/kependudukan/cluster', ['K-Means']],
            ['kependudukan', 'population_forecast', '/api/ml/kependudukan/train-forecast', '/api/ml/kependudukan/forecast', ['SARIMAX']],
            ['pendidikan', 'education_indicator_rf', '/api/ml/pendidikan/train-rf', '/api/ml/pendidikan/predict-rf', ['RandomForestRegressor', 'RandomForestClassifier']],
            ['pertanian', 'agriculture_region_cluster', '/api/ml/pertanian/train-clusters', '/api/ml/pertanian/cluster', ['K-Means']],
            ['kesehatan', 'health_region_cluster', '/api/ml/kesehatan/train-clusters', '/api/ml/kesehatan/cluster', ['K-Means']],
            ['kebencanaan', 'disaster_risk_classification', '/api/ml/kebencanaan/train-risk', '/api/ml/kebencanaan/classify-risk', ['RandomForestClassifier']],
        ];

        foreach ($expectedCanonical as [$sector, $target, $trainPath, $predictPath, $algorithms]) {
            $pipeline = $registry->getTrainingPipeline($sector, $target);
            $this->assertNotNull($pipeline, "Canonical target {$sector}:{$target} must be registered.");
            $this->assertSame($trainPath, $pipeline['train_path']);
            $this->assertSame($predictPath, $pipeline['predict_path']);
            $this->assertSame($algorithms, $pipeline['algorithms']);
            $this->assertSame(MlPipelineRegistry::PIPELINE_VERSION, $pipeline['pipeline_version']);
        }

        $legacyPairs = [
            ['pendidikan', 'student_distribution_cluster'],
            ['pertanian', 'agricultural_productivity'],
            ['kesehatan', 'health_risk_classification'],
            ['kebencanaan', 'disaster_hotspot_clustering'],
        ];

        foreach ($legacyPairs as [$sector, $target]) {
            $this->assertNull($registry->getTrainingPipeline($sector, $target));
        }

        Http::fake();
        $mlService = app(MlService::class);
        foreach ($legacyPairs as [$sector, $target]) {
            try {
                $mlService->predictByTarget($sector, $target, ['rows' => []]);
                $this->fail("Expected LEGACY_TARGET_DEPRECATED for {$sector}:{$target}.");
            } catch (MlServiceException $exc) {
                $this->assertSame('LEGACY_TARGET_DEPRECATED', $exc->category);
                $this->assertFalse($exc->retryable);
                $this->assertSame(410, $exc->getCode());
            }
        }
        Http::assertNothingSent();
    }

    public function test_ml_service_maps_stage7o_canonical_error_codes_and_sanitizes_messages(): void
    {
        $mlService = app(MlService::class);

        $cases = [
            [410, ['status' => 'error', 'code' => 'LEGACY_TARGET_DEPRECATED', 'message' => 'deprecated'], 'LEGACY_TARGET_DEPRECATED', false, 410],
            [422, ['detail' => ['code' => 'DATA_LEAKAGE_DETECTED', 'canonical_code' => 'DATA_LEAKAGE_DETECTED', 'message' => 'leakage /var/secret']], 'DATA_LEAKAGE_DETECTED', false, 422],
            [422, ['detail' => ['code' => 'PII_NOT_ALLOWED', 'canonical_code' => 'PII_DETECTED', 'message' => 'NIK detected']], 'PII_DETECTED', false, 422],
            [422, ['detail' => ['code' => 'FEATURE_SCHEMA_MISMATCH', 'canonical_code' => 'FEATURE_SCHEMA_MISMATCH', 'message' => 'missing col']], 'FEATURE_SCHEMA_MISMATCH', false, 422],
            [422, ['detail' => ['code' => 'INVALID_LABEL', 'canonical_code' => 'INVALID_LABEL', 'message' => 'bad label']], 'INVALID_LABEL', false, 422],
            [422, ['detail' => ['code' => 'INSUFFICIENT_DATA', 'canonical_code' => 'INSUFFICIENT_DATA', 'message' => 'too few rows']], 'INSUFFICIENT_DATA', false, 422],
            [422, ['detail' => ['code' => 'FIXTURE_ARTIFACT_NOT_ALLOWED', 'canonical_code' => 'MODEL_GOVERNANCE_BLOCKED', 'message' => 'fixture']], 'MODEL_GOVERNANCE_BLOCKED', false, 422],
            [503, ['detail' => 'ARTIFACT_CHECKSUM_MISMATCH: Checksum tidak cocok'], 'ARTIFACT_CHECKSUM_MISMATCH', false, 503],
            [501, ['detail' => ['code' => 'MODEL_NOT_AVAILABLE', 'message' => 'not active']], 'MODEL_NOT_AVAILABLE', false, 501],
            [504, ['detail' => ['code' => 'UPSTREAM_TIMEOUT', 'message' => 'timeout']], 'UPSTREAM_TIMEOUT', true, 504],
            [503, ['detail' => ['code' => 'UPSTREAM_UNAVAILABLE', 'message' => 'down']], 'UPSTREAM_UNAVAILABLE', true, 503],
        ];

        $sequence = Http::sequence();
        foreach ($cases as [$httpStatus, $body]) {
            $sequence->push($body, $httpStatus);
        }
        Http::fake(['http://ml-service:8001/*' => $sequence]);

        foreach ($cases as [$httpStatus, $body, $expectedCategory, $expectedRetryable, $expectedCode]) {
            try {
                $mlService->trainByTarget('kependudukan', 'population_cluster', ['request_id' => 'req-7o-test']);
                $this->fail("Expected MlServiceException for {$expectedCategory}.");
            } catch (MlServiceException $exc) {
                $this->assertSame($expectedCategory, $exc->category);
                $this->assertSame($expectedRetryable, $exc->retryable);
                $this->assertSame($expectedCode, $exc->getCode());
                $this->assertStringNotContainsString('/var/secret', $exc->getMessage());
                $this->assertStringNotContainsString('stage7o-integration-test-key', $exc->getMessage());
            }
        }
    }

    public function test_training_queue_job_propagates_correlation_id_verifies_candidate_and_never_auto_activates(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $sector = MlSector::query()->where('slug', 'pertanian')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'agriculture_region_cluster')->firstOrFail();

        $csv = "kode_wilayah,nama_wilayah,luas_tanam_ha,luas_panen_ha,produksi_ton,produktivitas\n";
        for ($i = 1; $i <= 8; $i++) {
            $csv .= sprintf("11%02d,FIXTURE Area %d,%d,%d,%d,4.5\n", $i, $i, 1000 + $i * 200, 950 + $i * 180, 4500 + $i * 800);
        }
        $filePath = 'datasets/stage7o_agri_fixture.csv';
        Storage::disk('local')->put($filePath, $csv);
        $dsChecksum = hash('sha256', $csv);

        $dataset = Dataset::query()->create([
            'title' => 'TEST_FIXTURE Agriculture Queue',
            'category' => 'pertanian',
            'sector_id' => $sector->id,
            'source' => 'TEST_FIXTURE',
            'original_name' => 'stage7o_agri_fixture.csv',
            'format' => 'csv',
            'stored_path' => $filePath,
            'disk' => 'local',
            'size_bytes' => strlen($csv),
            'checksum' => $dsChecksum,
            'status' => 'approved',
        ]);
        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'version_number' => 1,
            'original_name' => 'stage7o_agri_fixture.csv',
            'format' => 'csv',
            'stored_path' => $filePath,
            'disk' => 'local',
            'checksum' => $dsChecksum,
            'row_count' => 8,
            'size_bytes' => strlen($csv),
            'status' => 'approved',
            'metadata' => [
                'governance_status' => DatasetGovernanceService::STATUS_APPROVED,
                'approval_status' => 'approved',
                'target_slug' => 'agriculture_region_cluster',
                'provenance' => ['dataset_classification' => 'TEST_FIXTURE'],
                'dataset_contract' => [
                    'source_verified' => true,
                    'dataset_classification' => 'TEST_FIXTURE',
                    'source_organization' => 'TEST_FIXTURE',
                ],
                'data_quality_report' => [
                    'overall_status' => 'PASS',
                    'pii_detection' => ['detected' => false],
                ],
            ],
        ]);
        $dsVersion->validations()->create([
            'status' => 'passed',
            'checked_rows' => 8,
            'invalid_rows' => 0,
            'summary' => ['valid' => true],
        ]);

        $model = MlModel::query()->create([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'sector' => 'pertanian',
            'target' => 'agriculture_region_cluster',
            'task_type' => 'clustering',
            'name' => 'KMeans Clustering Wilayah Pertanian',
            'status' => 'registered',
        ]);

        $trainingReq = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
            'requested_by' => $admin->id,
            'approved_by' => $admin->id,
            'status' => 'approved',
            'parameters' => ['n_clusters' => 3, 'random_state' => 42],
        ]);

        $jobUuid = (string) Str::uuid();
        $job = MlTrainingJob::query()->create([
            'job_uuid' => $jobUuid,
            'training_request_id' => $trainingReq->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 0,
        ]);

        $artChecksum = str_repeat('e', 64);
        Http::fake([
            'http://ml-service:8001/api/ml/pertanian/train-clusters' => Http::response([
                'status' => 'success',
                'data' => [
                    'candidate_id' => $jobUuid,
                    'artifact_path' => "artifacts/pertanian_cluster/candidates/{$jobUuid}.joblib",
                    'metadata_path' => "artifacts/pertanian_cluster/candidates/{$jobUuid}.json",
                    'checksum' => $artChecksum,
                    'artifact_checksum' => $artChecksum,
                    'sector' => 'pertanian',
                    'target' => 'agriculture_region_cluster',
                    'target_code' => 'agriculture_region_cluster',
                    'algorithm' => 'K-Means',
                    'task_type' => 'clustering',
                    'framework' => 'scikit-learn',
                    'training_job_id' => $job->id,
                    'pipeline_version' => MlPipelineRegistry::PIPELINE_VERSION,
                    'status' => 'COMPLETED',
                    'parameters' => ['n_clusters' => 3, 'random_state' => 42],
                    'metrics' => ['silhouette_score' => 0.42, 'davies_bouldin_index' => 0.78, 'calinski_harabasz_score' => 14.5],
                    'dataset_provenance' => [
                        'dataset_id' => $dataset->id,
                        'dataset_version_id' => $dsVersion->id,
                        'dataset_checksum' => $dsChecksum,
                        'dataset_classification' => 'TEST_FIXTURE',
                    ],
                    'artifact_metadata' => [
                        'model_version' => $jobUuid,
                        'sector' => 'pertanian',
                        'target' => 'agriculture_region_cluster',
                        'target_code' => 'agriculture_region_cluster',
                        'task_type' => 'clustering',
                        'algorithm' => 'K-Means',
                        'dataset_id' => $dataset->id,
                        'dataset_version_id' => $dsVersion->id,
                        'dataset_checksum' => $dsChecksum,
                        'dataset_classification' => 'TEST_FIXTURE',
                        'training_job_id' => $job->id,
                        'request_id' => $jobUuid,
                        'pipeline_version' => MlPipelineRegistry::PIPELINE_VERSION,
                        'checksum' => $artChecksum,
                        'artifact_sha256' => $artChecksum,
                        'active' => false,
                        'feature_schema' => ['luas_tanam_ha', 'luas_panen_ha', 'produksi_ton', 'produktivitas'],
                        'dependency_versions' => ['scikit_learn' => '1.5.2'],
                    ],
                ],
            ], 200),
            'http://ml-service:8001/api/ml/pertanian/verify-clusters' => Http::response([
                'status' => 'success',
                'data' => [
                    'available' => true,
                    'checksum_valid' => true,
                    'compatible' => true,
                    'checksum' => $artChecksum,
                ],
            ], 200),
        ]);

        RunSectorTrainingJob::dispatchSync($job->id);

        Http::assertSent(fn (ClientRequest $req): bool => $req->url() === 'http://ml-service:8001/api/ml/pertanian/train-clusters'
            && $req->hasHeader('X-Correlation-ID', $jobUuid)
            && $req->hasHeader('X-ML-API-Key', 'stage7o-integration-test-key')
            && $req['dataset_checksum'] === $dsChecksum
        );

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertNotNull($job->candidate_model_version_id);

        $candidate = MlModelVersion::query()->findOrFail($job->candidate_model_version_id);
        $this->assertSame('candidate', $candidate->status);
        $this->assertFalse($candidate->is_active);
        $this->assertSame($artChecksum, $candidate->checksum);
    }

    public function test_fixture_and_simulated_models_are_blocked_from_activation_and_execution_policy(): void
    {
        $maker = User::factory()->create(['role' => 'admin']);
        $sector = MlSector::query()->where('slug', 'pertanian')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'agriculture_region_cluster')->firstOrFail();

        $dataset = Dataset::query()->create([
            'title' => 'TEST_FIXTURE Agriculture',
            'category' => 'pertanian',
            'sector_id' => $sector->id,
            'source' => 'TEST_FIXTURE',
            'original_name' => 'fixture.csv',
            'format' => 'csv',
            'stored_path' => 'datasets/fixture.csv',
            'disk' => 'local',
            'size_bytes' => 128,
            'checksum' => str_repeat('a', 64),
            'status' => 'approved',
        ]);
        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'version_number' => 1,
            'original_name' => 'fixture.csv',
            'format' => 'csv',
            'stored_path' => 'datasets/fixture.csv',
            'disk' => 'local',
            'size_bytes' => 128,
            'checksum' => str_repeat('a', 64),
            'status' => 'approved',
            'metadata' => [
                'provenance' => ['dataset_classification' => 'TEST_FIXTURE'],
            ],
        ]);
        $model = MlModel::query()->create([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'sector' => 'pertanian',
            'target' => 'agriculture_region_cluster',
            'task_type' => 'clustering',
            'name' => 'KMeans Pertanian',
            'status' => 'registered',
        ]);
        $fixtureVersion = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
            'version' => 'fixture-cand-v1',
            'disk' => 'private',
            'artifact_path' => 'artifacts/pertanian_cluster/candidates/fixture-cand-v1.joblib',
            'checksum' => str_repeat('b', 64),
            'framework' => 'scikit-learn',
            'algorithm' => 'K-Means',
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
            'created_by' => $maker->id,
            'provenance' => [
                'dataset_classification' => 'TEST_FIXTURE',
                'dataset_checksum' => str_repeat('a', 64),
                'artifact_checksum' => str_repeat('b', 64),
            ],
            'metrics' => ['silhouette_score' => 0.45, 'davies_bouldin_index' => 0.8],
        ]);

        $governance = app(MlModelGovernanceService::class);
        try {
            $governance->requestActivation($fixtureVersion, $maker, 'Should fail');
            $this->fail('Expected TEST_FIXTURE activation to be blocked.');
        } catch (GovernanceException $exc) {
            $this->assertSame('MODEL_ACTIVATION_FIXTURE_FORBIDDEN', $exc->errorCode);
        }

        // Even if forced to active in memory, ExecutionPolicy MUST refuse to run TEST_FIXTURE/SIMULATED model
        $fixtureVersion->status = MlModelVersion::STATUS_ACTIVE;
        $fixtureVersion->is_active = true;

        $policy = app(MlModelExecutionPolicy::class);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('TEST_FIXTURE atau SIMULATED');
        $policy->assertExecutableForPrediction($fixtureVersion, $sector->id, $target->id, 'clustering');
    }

    public function test_prediction_api_rejects_deprecated_legacy_target_with_410(): void
    {
        $admin = User::factory()->create(['role' => 'admin_ml']);
        $sector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $legacyTarget = MlTarget::query()->updateOrCreate(
            ['sector_id' => $sector->id, 'slug' => 'student_distribution_cluster'],
            [
                'name' => 'Legacy Student Cluster',
                'task_type' => 'clustering',
                'status' => 'deprecated',
            ],
        );
        $dataset = Dataset::query()->create([
            'title' => 'Pendidikan Dataset',
            'category' => 'pendidikan',
            'sector_id' => $sector->id,
            'original_name' => 'edu.csv',
            'format' => 'csv',
            'stored_path' => 'datasets/edu.csv',
            'disk' => 'local',
            'size_bytes' => 128,
            'checksum' => str_repeat('c', 64),
            'status' => 'approved',
        ]);
        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $legacyTarget->id,
            'version_number' => 1,
            'original_name' => 'edu.csv',
            'format' => 'csv',
            'stored_path' => 'datasets/edu.csv',
            'disk' => 'local',
            'size_bytes' => 128,
            'checksum' => str_repeat('c', 64),
            'status' => 'approved',
        ]);

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/ml/predictions', [
            'dataset_version_id' => $dsVersion->id,
            'target_slug' => 'student_distribution_cluster',
            'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Banda Aceh', 'jumlah_murid_sd' => 1000, 'jumlah_murid_smp' => 500, 'jumlah_murid_sma' => 400]],
        ]);

        $response->assertStatus(410)
            ->assertJsonPath('code', 'LEGACY_TARGET_DEPRECATED');
    }
}
