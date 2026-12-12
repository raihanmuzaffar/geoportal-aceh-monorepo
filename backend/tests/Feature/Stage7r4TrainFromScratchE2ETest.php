<?php

namespace Tests\Feature;

use App\Exceptions\MlServiceException;
use App\Jobs\RunPopulationPredictionJob;
use App\Jobs\RunPopulationTrainingJob;
use App\Jobs\RunSectorPredictionJob;
use App\Jobs\RunSectorTrainingJob;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Models\MlPublication;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\User;
use App\Services\DatasetGovernanceService;
use App\Services\DatasetValidationService;
use App\Services\MlModelExecutionPolicy;
use App\Services\MlPipelineRegistry;
use App\Services\MlService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Stage7r4TrainFromScratchE2ETest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Stage 7R.4 E2E tests require PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'stage7r4-test-key');
        Config::set('services.ml.timeout', 30);
        Config::set('services.ml.training_timeout', 600);
        Config::set('services.ml.enforce_maker_checker', true);
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_t2_empty_states_when_ml_models_zero_are_honest_and_predictions_reject(): void
    {
        MlPublication::query()->delete();
        MlPrediction::query()->delete();
        MlPredictionJob::query()->delete();
        MlModelApproval::query()->delete();
        MlTrainingJob::query()->delete();
        MlTrainingRequest::query()->delete();
        MlModelVersion::query()->delete();
        MlModel::query()->delete();

        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $regularAdmin = User::factory()->create(['role' => 'admin']);

        // Regular admin must be strictly forbidden on /api/v1/ml/*
        $this->actingAs($regularAdmin, 'sanctum')
            ->getJson('/api/v1/ml/models')
            ->assertStatus(403);
        $this->actingAs($regularAdmin, 'sanctum')
            ->getJson('/api/v1/ml/training-center/overview')
            ->assertStatus(403);

        // Zero models state
        $summary = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/summary')
            ->assertOk();
        $this->assertSame(0, (int) $summary->json('data.models.active_versions'));
        $this->assertSame(0, (int) $summary->json('data.models.total_versions'));

        $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/models')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $overview = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/training-center/overview')
            ->assertOk();
        $this->assertSame(0, (int) $overview->json('data.models_active'));
        $this->assertCount(6, $overview->json('data.catalog'));

        // Public & sector latest results return explicit null/empty rather than fake metrics
        $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/results?sector=kependudukan&target=population_cluster')
            ->assertOk()
            ->assertJsonPath('data', null);

        $publicHome = $this->getJson('/api/public/home-summary')->assertOk();
        $this->assertEmpty($publicHome->json('data.featured_publications') ?? []);

        // Prediction without an active model must be rejected cleanly
        $version = $this->createValidatedApprovedFixtureDataset(
            $adminMl,
            'kependudukan',
            'population_cluster',
            'TEST_FIXTURE Empty Prediction Gate',
            $this->populationClusterCsv(),
            false,
        );

        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/predictions', [
                'dataset_version_id' => $version->id,
                'target_slug' => 'population_cluster',
                'rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'Kota Banda Aceh',
                        'jumlah_penduduk' => 260000,
                        'kepadatan_penduduk_per_km2' => 4237.0,
                        'laju_pertumbuhan_penduduk_persen' => 1.5,
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACTIVE_MODEL_NOT_FOUND');
    }

    public function test_t3_upload_enforces_utf8_encoding_idempotent_replay_conflict_and_rollback(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        // 1. Invalid UTF-8 bytes must be rejected cleanly with 422 at upload
        $badUtf8 = "\xFF\xFE\x80kode_wilayah,nama_wilayah\n1171,Banda\xC3\x28Aceh\n";
        $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'TEST_FIXTURE Bad UTF8',
                'dataset_classification' => 'TEST_FIXTURE',
                'file' => UploadedFile::fake()->createWithContent('bad_utf8.csv', $badUtf8),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // 2. Identical upload with Idempotency-Key replays existing dataset & version without duplication
        $csv = $this->populationClusterCsv();
        $first = $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'TEST_FIXTURE Idempotent Upload',
                'source' => 'TEST_FIXTURE BPS Aceh',
                'period_year' => 2024,
                'dataset_classification' => 'TEST_FIXTURE',
                'file' => UploadedFile::fake()->createWithContent('pop.csv', $csv),
            ], [
                'Accept' => 'application/json',
                'Idempotency-Key' => 'idem-upload-pop-1',
            ])
            ->assertCreated();

        $datasetId = (int) $first->json('data.dataset.id');
        $versionId = (int) $first->json('data.version.id');
        $checksum = (string) $first->json('data.version.checksum');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $checksum);

        $replay = $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'TEST_FIXTURE Idempotent Upload',
                'source' => 'TEST_FIXTURE BPS Aceh',
                'period_year' => 2024,
                'dataset_classification' => 'TEST_FIXTURE',
                'file' => UploadedFile::fake()->createWithContent('pop.csv', $csv),
            ], [
                'Accept' => 'application/json',
                'Idempotency-Key' => 'idem-upload-pop-1',
            ])
            ->assertOk();

        $this->assertTrue((bool) $replay->json('idempotent_replay'));
        $this->assertSame($datasetId, (int) $replay->json('data.dataset.id'));
        $this->assertSame($versionId, (int) $replay->json('data.version.id'));
        $this->assertSame(1, Dataset::query()->where('checksum', $checksum)->count());
        $this->assertSame(1, DatasetVersion::query()->where('checksum', $checksum)->count());

        // 3. Reusing same Idempotency-Key with a DIFFERENT file/title returns 409 Conflict
        $otherCsv = $csv."1108,Aceh Besar,435000,149.2,1.62\n";
        $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'TEST_FIXTURE Idempotent Different Title',
                'source' => 'TEST_FIXTURE BPS Aceh',
                'period_year' => 2024,
                'dataset_classification' => 'TEST_FIXTURE',
                'file' => UploadedFile::fake()->createWithContent('pop_other.csv', $otherCsv),
            ], [
                'Accept' => 'application/json',
                'Idempotency-Key' => 'idem-upload-pop-1',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_CONFLICT');

        // 4. Mid-upload failure rollback check: invalid classification OFFICIAL without required provenance cleans up stored file & DB
        $beforeDatasetCount = Dataset::query()->count();
        $beforeVersionCount = DatasetVersion::query()->count();
        $filesBefore = count(Storage::disk('local')->allFiles());
        $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'Incomplete Official Provenance',
                'dataset_classification' => 'OFFICIAL',
                'file' => UploadedFile::fake()->createWithContent('official_incomplete.csv', $otherCsv),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OFFICIAL_PROVENANCE_INCOMPLETE');

        $this->assertSame($beforeDatasetCount, Dataset::query()->count());
        $this->assertSame($beforeVersionCount, DatasetVersion::query()->count());
        $this->assertSame($filesBefore, count(Storage::disk('local')->allFiles()));
    }

    public function test_t5_training_submit_and_retry_honor_idempotency_key_and_failed_job_leaves_zero_models(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $version = $this->createValidatedApprovedFixtureDataset(
            $maker,
            'pendidikan',
            'education_indicator_rf',
            'TEST_FIXTURE Pendidikan Training Idempotency',
            $this->educationRfCsv(),
            false,
        );

        Queue::fake();

        $payload = [
            'dataset_version_id' => $version->id,
            'target_slug' => 'education_indicator_rf',
            'algorithm' => 'RandomForestRegressor',
            'reason' => 'T5 idempotent training submit verification',
            'parameters' => [
                'target_column' => 'rasio_murid_guru',
                'task_mode' => 'regression',
                'n_estimators' => 50,
                'random_state' => 42,
                'exclude_derived_leakage' => true,
            ],
        ];

        $first = $this->actingAs($maker, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'idem-train-edu-1'])
            ->postJson('/api/v1/ml/training-requests', $payload)
            ->assertStatus(202);

        $requestId = (int) $first->json('data.id');
        $this->assertSame(1, MlTrainingRequest::query()->where('dataset_version_id', $version->id)->count());

        // Exact retry with same Idempotency-Key returns replay without creating a duplicate request
        $replay = $this->actingAs($maker, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'idem-train-edu-1'])
            ->postJson('/api/v1/ml/training-requests', $payload)
            ->assertOk();

        $this->assertTrue((bool) $replay->json('idempotent_replay'));
        $this->assertSame($requestId, (int) $replay->json('data.id'));
        $this->assertSame(1, MlTrainingRequest::query()->where('dataset_version_id', $version->id)->count());

        // Different payload with same Idempotency-Key returns 409 Conflict
        $conflictPayload = $payload;
        $conflictPayload['parameters']['n_estimators'] = 100;
        $this->actingAs($maker, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'idem-train-edu-1'])
            ->postJson('/api/v1/ml/training-requests', $conflictPayload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_CONFLICT');

        // Checker approves training request -> job queued
        $approveRes = $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/training-requests/{$requestId}/approve")
            ->assertOk();
        $jobId = (int) $approveRes->json('data.jobs.0.id');
        Queue::assertPushed(RunSectorTrainingJob::class, 1);

        // Simulate upstream FastAPI permanent failure: failed job must leave ZERO candidate/active model versions
        Http::fake([
            'http://ml-service:8001/api/ml/pendidikan/train-rf' => Http::response([
                'detail' => ['code' => 'TRAINING_FAILED', 'canonical_code' => 'TRAINING_FAILED', 'message' => 'Simulated training failure'],
            ], 422),
        ]);

        try {
            (new RunSectorTrainingJob($jobId))->handle(
                app(MlService::class),
                app(DatasetValidationService::class),
                app(DatasetGovernanceService::class),
                app(MlPipelineRegistry::class),
            );
            $this->fail('Expected MlServiceException to be thrown on failed training.');
        } catch (MlServiceException) {
            // Expected synchronous throw when invoked outside Queue Worker loop
        }

        $failedJob = MlTrainingJob::query()->findOrFail($jobId);
        $this->assertSame('failed', $failedJob->status);
        $this->assertNull($failedJob->candidate_model_version_id);
        $this->assertSame(0, MlModelVersion::query()->count());

        // Retry failed job with Idempotency-Key must replay cleanly without creating 2 queued jobs
        $retry1 = $this->actingAs($checker, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'idem-retry-job-1'])
            ->postJson("/api/v1/ml/training-jobs/{$jobId}/retry")
            ->assertStatus(201);
        $retryJobId = (int) $retry1->json('data.id');
        $this->assertNotSame($jobId, $retryJobId);

        $retryReplay = $this->actingAs($checker, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'idem-retry-job-1'])
            ->postJson("/api/v1/ml/training-jobs/{$jobId}/retry")
            ->assertOk();
        $this->assertTrue((bool) $retryReplay->json('idempotent_replay'));
        $this->assertSame($retryJobId, (int) $retryReplay->json('data.id'));
        $this->assertSame(2, MlTrainingJob::query()->where('training_request_id', $requestId)->count());
    }

    public function test_t4_t6_t7_t8_t10_full_from_scratch_lifecycle_across_canonical_targets_and_disaster_block(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $legacyCheckCsv = str_replace('245,42000,2800', '246,42100,2810', $this->educationRfCsv());
        // Legacy target remains HTTP 410 / blocked
        $this->actingAs($maker, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $this->createValidatedApprovedFixtureDataset(
                    $maker,
                    'pendidikan',
                    'education_indicator_rf',
                    'TEST_FIXTURE Legacy Block Check',
                    $legacyCheckCsv,
                    false,
                )->id,
                'target_slug' => 'student_distribution_cluster',
            ])
            ->assertStatus(422);

        // Eligibility negative rules (T4):
        // - health_region_cluster rejects PII columns
        $healthPiiFile = UploadedFile::fake()->createWithContent(
            'health_pii.csv',
            "kode_wilayah,nama_wilayah,nik,jumlah_faskes,jumlah_kasus_penyakit\n".
            "1171,Kota Banda Aceh,1171010101010001,12,120\n1172,Kota Sabang,1172010101010001,4,45\n1173,Kota Langsa,1173010101010001,8,88\n1174,Kota Lhokseumawe,1174010101010001,9,92\n1101,Aceh Selatan,1101010101010001,10,110\n1102,Aceh Tenggara,1102010101010001,7,74\n",
        );
        $healthPiiUpload = $this->actingAs($maker, 'sanctum')->post('/api/v1/datasets/upload', [
            'category' => 'kesehatan',
            'target_slug' => 'health_region_cluster',
            'title' => 'TEST_FIXTURE Health With PII',
            'source' => 'TEST_FIXTURE Dinkes',
            'dataset_classification' => 'TEST_FIXTURE',
            'file' => $healthPiiFile,
        ], ['Accept' => 'application/json'])->assertCreated();
        $healthPiiVersionId = (int) $healthPiiUpload->json('data.version.id');
        $this->actingAs($maker, 'sanctum')->postJson("/api/v1/datasets/versions/{$healthPiiVersionId}/validate")->assertOk();
        $this->actingAs($checker, 'sanctum')->postJson("/api/v1/datasets/versions/{$healthPiiVersionId}/approve")->assertStatus(422);

        // - population_forecast rejects year gaps
        $forecastGapFile = UploadedFile::fake()->createWithContent(
            'forecast_gap.csv',
            "kode_wilayah,nama_wilayah,tahun,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n".
            "1171,Kota Banda Aceh,2019,250000,4074.0,1.4\n".
            "1171,Kota Banda Aceh,2021,255000,4156.0,1.45\n".
            "1171,Kota Banda Aceh,2022,258000,4204.0,1.48\n".
            "1171,Kota Banda Aceh,2023,261000,4253.0,1.5\n",
        );
        $gapUpload = $this->actingAs($maker, 'sanctum')->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_forecast',
            'title' => 'TEST_FIXTURE Forecast Gap',
            'source' => 'TEST_FIXTURE BPS',
            'dataset_classification' => 'TEST_FIXTURE',
            'file' => $forecastGapFile,
        ], ['Accept' => 'application/json'])->assertCreated();
        $gapVid = (int) $gapUpload->json('data.version.id');
        $gapVal = $this->actingAs($maker, 'sanctum')->postJson("/api/v1/datasets/versions/{$gapVid}/validate")->assertOk();
        $this->assertSame('failed', $gapVal->json('data.status'));

        // - disaster_risk_classification without official provenance/verified historical label stays BLOCKED_BY_DATA / blocked (T10)
        $disasterFixtureFile = UploadedFile::fake()->createWithContent(
            'disaster_leak.csv',
            "latitude,longitude,jenis_bencana,elevasi_m,kemiringan_lereng_deg,curah_hujan_mm,jarak_sungai_km,frekuensi_historis,bulan,korban_jiwa,kategori_risiko\n".
            "5.55,95.32,banjir,12,2.1,210,0.4,5,11,3,Tinggi\n".
            "5.18,97.14,banjir,18,3.2,185,0.8,4,12,1,Sedang\n".
            "4.47,97.96,longsor,120,18.4,240,1.5,6,10,4,Tinggi\n".
            "3.26,97.17,banjir,22,4.0,160,1.2,2,9,0,Rendah\n",
        );
        $disUp = $this->actingAs($maker, 'sanctum')->post('/api/v1/datasets/upload', [
            'category' => 'kebencanaan',
            'target_slug' => 'disaster_risk_classification',
            'title' => 'TEST_FIXTURE Disaster Unofficial Leakage',
            'source' => 'TEST_FIXTURE Internal',
            'dataset_classification' => 'TEST_FIXTURE',
            'file' => $disasterFixtureFile,
        ], ['Accept' => 'application/json'])->assertCreated();
        $disVid = (int) $disUp->json('data.version.id');
        $disVal = $this->actingAs($maker, 'sanctum')->postJson("/api/v1/datasets/versions/{$disVid}/validate")->assertOk();
        $this->assertSame('failed', $disVal->json('data.status'));

        // Full E2E Train-from-Scratch for fixture-eligible targets:
        // Use synthetic OFFICIAL-labeled TEST_FIXTURE provenance ONLY inside this rolled-back test transaction
        // so full activation -> publication -> prediction path can be verified end-to-end without leaving geoportal_test dirty.
        $targetsSpec = [
            [
                'sector' => 'kependudukan',
                'target' => 'population_cluster',
                'algorithm' => 'K-Means',
                'train_path' => '/api/ml/kependudukan/train',
                'verify_path' => '/api/ml/kependudukan/verify',
                'activate_path' => '/api/ml/kependudukan/activate',
                'predict_path' => '/api/ml/kependudukan/cluster',
                'predict_version_path' => '/api/ml/kependudukan/cluster-by-version',
                'csv' => $this->populationClusterCsv(),
                'features' => ['jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'],
                'train_params' => ['n_clusters' => 3, 'random_state' => 42],
                'metrics' => ['silhouette_score' => 0.61, 'davies_bouldin_index' => 0.58, 'calinski_harabasz_score' => 42.1, 'inertia' => 11.4, 'n_clusters' => 3, 'n_samples' => 6, 'cluster_sizes' => [2, 2, 2], 'reproducible' => true],
                'predict_body' => [
                    'rows' => [
                        ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'jumlah_penduduk' => 260000, 'kepadatan_penduduk_per_km2' => 4237.0, 'laju_pertumbuhan_penduduk_persen' => 1.5],
                    ],
                ],
                'predict_response' => [
                    'status' => 'success',
                    'data' => [
                        'cluster_id' => 1,
                        'cluster_name' => 'Klaster Padat',
                        'centroid_distance' => 0.24,
                    ],
                ],
            ],
            [
                'sector' => 'kependudukan',
                'target' => 'population_forecast',
                'algorithm' => 'SARIMAX',
                'train_path' => '/api/ml/kependudukan/train-forecast',
                'verify_path' => '/api/ml/kependudukan/verify-forecast',
                'activate_path' => '/api/ml/kependudukan/activate-forecast',
                'predict_path' => '/api/ml/kependudukan/forecast',
                'predict_version_path' => '/api/ml/kependudukan/forecast-by-version',
                'csv' => $this->populationForecastCsv(),
                'features' => ['tahun', 'jumlah_penduduk'],
                'train_params' => ['order' => [1, 1, 1], 'seasonal_order' => [0, 0, 0, 0], 'forecast_horizon' => 2, 'validation_method' => 'time_split'],
                'metrics' => ['mae' => 1120.5, 'rmse' => 1450.2, 'mape' => 1.85, 'validation_method' => 'time_split', 'aic' => 182.4, 'bic' => 186.9, 'lb_pvalue' => 0.42, 'adf_pvalue' => 0.03, 'residual_diagnostics' => ['is_white_noise' => true, 'status' => 'passed']],
                'predict_body' => ['horizon' => 2, 'kode_wilayah' => '1171'],
                'predict_response' => [
                    'status' => 'success',
                    'data' => [
                        'forecasts' => [[
                            'kode_wilayah' => '1171',
                            'nama_wilayah' => 'Kota Banda Aceh',
                            'historical' => [['tahun' => 2024, 'jumlah_penduduk' => 258000]],
                            'forecast' => [
                                ['tahun' => 2025, 'prediksi_penduduk' => 264500],
                                ['tahun' => 2026, 'prediksi_penduduk' => 268200],
                            ],
                        ]],
                    ],
                ],
            ],
            [
                'sector' => 'pendidikan',
                'target' => 'education_indicator_rf',
                'algorithm' => 'RandomForestRegressor',
                'train_path' => '/api/ml/pendidikan/train-rf',
                'verify_path' => '/api/ml/pendidikan/verify-rf',
                'activate_path' => '/api/ml/pendidikan/activate-rf',
                'predict_path' => '/api/ml/pendidikan/predict-rf',
                'predict_version_path' => '/api/ml/pendidikan/predict-rf-by-version',
                'csv' => $this->educationRfCsv(),
                'features' => ['jumlah_sekolah_sd', 'jumlah_murid_sd', 'jumlah_guru', 'persen_ruang_baik'],
                'train_params' => ['target_column' => 'rasio_murid_guru', 'task_mode' => 'regression', 'n_estimators' => 50, 'random_state' => 42, 'exclude_derived_leakage' => true],
                'metrics' => ['r2' => 0.88, 'mae' => 0.9, 'rmse' => 1.1, 'cv_r2_mean' => 0.81, 'feature_importance' => ['jumlah_guru' => 0.48, 'jumlah_murid_sd' => 0.34, 'jumlah_sekolah_sd' => 0.12, 'persen_ruang_baik' => 0.06]],
                'predict_body' => [
                    'rows' => [
                        ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'jumlah_sekolah_sd' => 70, 'jumlah_murid_sd' => 24000, 'jumlah_guru' => 1800, 'persen_ruang_baik' => 86.5],
                    ],
                ],
                'predict_response' => [
                    'status' => 'success',
                    'data' => [
                        'predictions' => [[
                            'kode_wilayah' => '1171',
                            'nama_wilayah' => 'Kota Banda Aceh',
                            'predicted_value' => 13.4,
                        ]],
                    ],
                ],
            ],
            [
                'sector' => 'pertanian',
                'target' => 'agriculture_region_cluster',
                'algorithm' => 'K-Means',
                'train_path' => '/api/ml/pertanian/train-clusters',
                'verify_path' => '/api/ml/pertanian/verify-clusters',
                'activate_path' => '/api/ml/pertanian/activate-clusters',
                'predict_path' => '/api/ml/pertanian/cluster',
                'predict_version_path' => '/api/ml/pertanian/cluster-by-version',
                'csv' => $this->agricultureClusterCsv(),
                'features' => ['luas_tanam_ha', 'luas_panen_ha', 'produksi_ton'],
                'train_params' => ['n_clusters' => 3, 'random_state' => 42],
                'metrics' => ['silhouette_score' => 0.59, 'davies_bouldin_index' => 0.62, 'calinski_harabasz_score' => 31.4, 'inertia' => 14.2, 'n_clusters' => 3, 'n_samples' => 6, 'cluster_sizes' => [2, 2, 2], 'reproducible' => true],
                'predict_body' => [
                    'rows' => [
                        ['kode_wilayah' => '1108', 'nama_wilayah' => 'Kabupaten Aceh Besar', 'luas_tanam_ha' => 31000, 'luas_panen_ha' => 29500, 'produksi_ton' => 162000],
                    ],
                ],
                'predict_response' => [
                    'status' => 'success',
                    'data' => [
                        'predictions' => [[
                            'kode_wilayah' => '1108',
                            'nama_wilayah' => 'Kabupaten Aceh Besar',
                            'cluster_id' => 0,
                            'cluster_name' => 'Produksi Tinggi',
                            'centroid_distance' => 0.19,
                        ]],
                    ],
                ],
            ],
            [
                'sector' => 'kesehatan',
                'target' => 'health_region_cluster',
                'algorithm' => 'K-Means',
                'train_path' => '/api/ml/kesehatan/train-clusters',
                'verify_path' => '/api/ml/kesehatan/verify-clusters',
                'activate_path' => '/api/ml/kesehatan/activate-clusters',
                'predict_path' => '/api/ml/kesehatan/cluster',
                'predict_version_path' => '/api/ml/kesehatan/cluster-by-version',
                'csv' => $this->healthClusterCsv(),
                'features' => ['jumlah_faskes', 'jumlah_tenaga_medis', 'jumlah_kasus_penyakit'],
                'train_params' => ['n_clusters' => 3, 'random_state' => 42],
                'metrics' => ['silhouette_score' => 0.64, 'davies_bouldin_index' => 0.55, 'calinski_harabasz_score' => 36.8, 'inertia' => 10.1, 'n_clusters' => 3, 'n_samples' => 6, 'cluster_sizes' => [2, 2, 2], 'reproducible' => true],
                'predict_body' => [
                    'rows' => [
                        ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'jumlah_faskes' => 14, 'jumlah_tenaga_medis' => 820, 'jumlah_kasus_penyakit' => 420],
                    ],
                ],
                'predict_response' => [
                    'status' => 'success',
                    'data' => [
                        'predictions' => [[
                            'kode_wilayah' => '1171',
                            'nama_wilayah' => 'Kota Banda Aceh',
                            'cluster_id' => 2,
                            'cluster_name' => 'Kapasitas Layanan Baik',
                            'centroid_distance' => 0.21,
                        ]],
                    ],
                ],
            ],
        ];

        foreach ($targetsSpec as $idx => $spec) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.74.0.'.(10 + $idx)]);
            $dsVersion = $this->createValidatedApprovedFixtureDataset(
                User::factory()->create(['role' => 'admin_ml']),
                $spec['sector'],
                $spec['target'],
                "Dataset Uji Terkelola {$spec['target']} #{$idx}",
                $spec['csv'],
                true,
            );
            $dsChecksum = (string) $dsVersion->checksum;

            Queue::fake();
            $submit = $this->actingAs($maker, 'sanctum')
                ->withHeaders(['Idempotency-Key' => "idem-e2e-{$spec['target']}"])
                ->postJson('/api/v1/ml/training-requests', [
                    'dataset_version_id' => $dsVersion->id,
                    'target_slug' => $spec['target'],
                    'algorithm' => $spec['algorithm'],
                    'reason' => "Stage 7R.4 E2E {$spec['target']}",
                    'parameters' => $spec['train_params'],
                ])
                ->assertStatus(202);
            $reqId = (int) $submit->json('data.id');

            $approveTrain = $this->actingAs($checker, 'sanctum')
                ->postJson("/api/v1/ml/training-requests/{$reqId}/approve")
                ->assertOk();
            $jobId = (int) $approveTrain->json('data.jobs.0.id');
            $jobModel = MlTrainingJob::query()->findOrFail($jobId);
            $candidateChecksum = hash('sha256', "stage7r4-artifact-{$spec['target']}-{$jobModel->job_uuid}");
            $artifactRelPath = "artifacts/{$spec['sector']}/{$spec['target']}_{$jobModel->job_uuid}.joblib";
            Storage::disk('local')->put($artifactRelPath, 'fake-serialized-model-bytes');

            $this->mockFastApiForTarget($spec, $jobModel, $dsVersion, $dsChecksum, $candidateChecksum, $artifactRelPath);

            if ($spec['target'] === 'population_cluster') {
                (new RunPopulationTrainingJob($jobId))->handle(
                    app(MlService::class),
                    app(DatasetValidationService::class),
                    app(DatasetGovernanceService::class),
                    app(MlPipelineRegistry::class),
                );
            } else {
                (new RunSectorTrainingJob($jobId))->handle(
                    app(MlService::class),
                    app(DatasetValidationService::class),
                    app(DatasetGovernanceService::class),
                    app(MlPipelineRegistry::class),
                );
            }

            $jobFresh = MlTrainingJob::query()->findOrFail($jobId);
            $this->assertSame('completed', $jobFresh->status);
            $versionId = (int) $jobFresh->candidate_model_version_id;
            $versionModel = MlModelVersion::query()->findOrFail($versionId);
            $this->assertSame('candidate', $versionModel->status);
            $this->assertFalse((bool) $versionModel->is_active);
            $this->assertSame($candidateChecksum, $versionModel->checksum);

            // T7 Governance negative checks: cannot activate unapproved candidate or publish non-active model
            $this->actingAs($maker, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$versionId}/execute-activate", ['reason' => 'Premature activation'])
                ->assertStatus(422)
                ->assertJsonPath('code', 'MODEL_NOT_APPROVED');
            $this->actingAs($maker, 'sanctum')
                ->postJson('/api/v1/ml/publications', [
                    'model_version_id' => $versionId,
                    'title' => "Premature Pub {$spec['target']}",
                    'summary' => 'Should reject',
                    'data_source' => 'BPS Provinsi Aceh',
                    'data_period' => '2024',
                    'methodology' => 'Test',
                    'limitations' => 'Test',
                ])
                ->assertStatus(422);

            // Evaluate (14-point gate)
            $this->actingAs($maker, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$versionId}/evaluate")
                ->assertOk()
                ->assertJsonPath('data.version.status', 'evaluated');

            // Maker-checker conflict: creator cannot approve own candidate
            $this->actingAs($maker, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$versionId}/approve")
                ->assertStatus(422)
                ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');

            // Checker approves candidate -> status=approved (still NOT active)
            $this->actingAs($checker, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$versionId}/approve")
                ->assertOk()
                ->assertJsonPath('data.status', 'approved')
                ->assertJsonPath('data.is_active', false);

            // Explicit activation via approval flow (maker != checker)
            $actReq = $this->actingAs($maker, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$versionId}/activate", [
                    'reason' => "Activate {$spec['target']} after 14-point gate",
                ])
                ->assertStatus(202);
            $approvalId = (int) $actReq->json('data.id');

            $this->actingAs($checker, 'sanctum')
                ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
                ->assertOk()
                ->assertJsonPath('data.status', 'approved');

            $versionActivated = MlModelVersion::query()->findOrFail($versionId);
            $this->assertTrue((bool) $versionActivated->is_active);
            $this->assertSame('active', $versionActivated->status);

            // Corrupted artifact verification must fail clearly (T6)
            Http::swap(new Factory);
            Http::fake([
                "http://ml-service:8001{$spec['verify_path']}" => Http::response([
                    'detail' => ['code' => 'ARTIFACT_CHECKSUM_MISMATCH', 'canonical_code' => 'ARTIFACT_CHECKSUM_MISMATCH', 'message' => 'Checksum mismatch'],
                ], 422),
            ]);
            $this->actingAs($maker, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$versionId}/verify-artifact")
                ->assertStatus(422);

            // Restore healthy verification + prediction mock (T8)
            Http::swap(new Factory);
            $this->mockFastApiForTarget($spec, $jobModel, $dsVersion, $dsChecksum, $candidateChecksum, $artifactRelPath);

            // Execute prediction via queue -> FastAPI (T8)
            $predSubmit = $this->actingAs($maker, 'sanctum')
                ->postJson('/api/v1/ml/predictions', [
                    'dataset_version_id' => $dsVersion->id,
                    'target_slug' => $spec['target'],
                    'period' => '2024',
                    ...$spec['predict_body'],
                ])
                ->assertStatus(202);
            $predJobId = (int) $predSubmit->json('data.id');

            if ($spec['target'] === 'population_cluster') {
                (new RunPopulationPredictionJob($predJobId))->handle(
                    app(MlService::class),
                    app(MlModelExecutionPolicy::class),
                );
            } else {
                (new RunSectorPredictionJob($predJobId))->handle(
                    app(MlService::class),
                    app(MlPipelineRegistry::class),
                    app(MlModelExecutionPolicy::class),
                );
            }

            $predDone = MlPredictionJob::query()->findOrFail($predJobId);
            $this->assertSame('completed', $predDone->status);
            $this->assertGreaterThan(0, MlPrediction::query()->where('prediction_job_id', $predJobId)->count());

            // Publication governance (maker != checker, strict GET eligibility preview)
            $pubCreate = $this->actingAs($maker, 'sanctum')
                ->postJson('/api/v1/ml/publications', [
                    'model_version_id' => $versionId,
                    'prediction_job_id' => $predJobId,
                    'title' => "Publikasi Uji {$spec['target']} #{$idx}",
                    'summary' => 'Ringkasan publikasi E2E terkelola Stage 7R.4.',
                    'data_source' => 'BPS Provinsi Aceh (Catalog Uji Terkelola)',
                    'data_period' => '2024',
                    'methodology' => "Pipeline {$spec['algorithm']} tervalidasi 14-point evaluation gate.",
                    'limitations' => 'Menggunakan data uji terkelola pada geoportal_test; bukan rilis operasional.',
                    'publication_scope' => 'public_all',
                    'limitations' => $spec['target'] === 'population_forecast'
                        ? 'Bergantung pada kesesuaian asumsi stasioneritas deret waktu tahunan historis.'
                        : 'Label cluster bukan peringkat atau tingkat risiko resmi wilayah.',
                    'evaluation_summary' => array_merge($versionActivated->metrics ?? [], match ($spec['target']) {
                        'population_forecast' => [
                            'historical_period' => '2018-2024',
                            'forecast_period' => '2025-2026',
                        ],
                        'education_indicator_rf' => [
                            'target_column' => 'rasio_murid_guru',
                        ],
                        default => [
                            'cluster_count' => 3,
                            'centroids' => [['cluster' => 0], ['cluster' => 1], ['cluster' => 2]],
                            'cluster_interpretation' => 'Karakteristik klaster diinterpretasikan melalui nilai rata-rata centroid tanpa peringkat.',
                        ],
                    }),
                    'public_payload' => array_merge(['summary' => $predDone->result ?? []], $spec['target'] === 'population_forecast'
                        ? ['historical_period' => '2018-2024', 'forecast_period' => '2025-2026']
                        : (in_array($spec['target'], ['population_cluster', 'agriculture_region_cluster', 'health_region_cluster'], true)
                            ? ['cluster_profiles' => [['cluster' => 0, 'label' => 'Kelompok A'], ['cluster' => 1, 'label' => 'Kelompok B']]]
                            : [])),
                ])
                ->assertStatus(201);
            $pubId = (int) $pubCreate->json('data.id');
            $this->actingAs($maker, 'sanctum')->getJson("/api/v1/ml/publications/{$pubId}/eligibility")->assertOk();
            $this->actingAs($maker, 'sanctum')->postJson("/api/v1/ml/publications/{$pubId}/eligibility")->assertOk();
            $this->actingAs($maker, 'sanctum')->postJson("/api/v1/ml/publications/{$pubId}/submit")->assertStatus(202);
            $this->actingAs($checker, 'sanctum')->postJson("/api/v1/ml/publications/{$pubId}/approve")->assertOk();
            $this->actingAs($checker, 'sanctum')->postJson("/api/v1/ml/publications/{$pubId}/publish", ['scope' => 'public_all'])
                ->assertOk()
                ->assertJsonPath('data.publication_status', MlPublication::STATUS_PUBLISHED);
        }
    }

    private function mockFastApiForTarget(
        array $spec,
        MlTrainingJob $job,
        DatasetVersion $dsVersion,
        string $dsChecksum,
        string $candidateChecksum,
        string $artifactRelPath,
    ): void {
        $trainResponse = [
            'status' => 'success',
            'data' => [
                'candidate_id' => $job->job_uuid,
                'status' => 'COMPLETED',
                'sector' => $spec['sector'],
                'target_code' => $spec['target'],
                'training_job_id' => $job->id,
                'pipeline_version' => MlPipelineRegistry::PIPELINE_VERSION,
                'framework' => 'scikit-learn',
                'algorithm' => $spec['algorithm'],
                'artifact_path' => $artifactRelPath,
                'checksum' => $candidateChecksum,
                'artifact_checksum' => $candidateChecksum,
                'metrics' => $spec['metrics'],
                'parameters' => array_merge($spec['train_params'], ['dataset_checksum' => $dsChecksum]),
                'dataset_provenance' => [
                    'dataset_id' => $dsVersion->dataset_id,
                    'dataset_version_id' => $dsVersion->id,
                    'dataset_checksum' => $dsChecksum,
                    'source' => 'BPS Provinsi Aceh',
                ],
                'artifact_metadata' => [
                    'model_version' => $job->job_uuid,
                    'sector' => $spec['sector'],
                    'target_code' => $spec['target'],
                    'task_type' => $spec['target'] === 'population_forecast' ? 'forecasting' : ($spec['target'] === 'education_indicator_rf' ? 'regression' : 'clustering'),
                    'algorithm' => $spec['algorithm'],
                    'dataset_id' => $dsVersion->dataset_id,
                    'dataset_version_id' => $dsVersion->id,
                    'dataset_checksum' => $dsChecksum,
                    'training_job_id' => $job->id,
                    'pipeline_version' => MlPipelineRegistry::PIPELINE_VERSION,
                    'checksum' => $candidateChecksum,
                    'artifact_sha256' => $candidateChecksum,
                    'active' => false,
                    'feature_schema' => $spec['features'],
                    'dependency_versions' => ['python' => '3.12', 'scikit_learn' => '1.5.2'],
                    'request_id' => $job->job_uuid,
                ],
            ],
        ];

        Http::fake([
            "http://ml-service:8001{$spec['train_path']}" => Http::response($trainResponse, 200),
            "http://ml-service:8001{$spec['verify_path']}" => Http::response([
                'status' => 'success',
                'data' => [
                    'available' => true,
                    'checksum_valid' => true,
                    'compatible' => true,
                    'checksum' => $candidateChecksum,
                ],
            ], 200),
            "http://ml-service:8001{$spec['activate_path']}" => Http::response([
                'status' => 'success',
                'data' => ['activated' => true, 'version' => $job->job_uuid],
            ], 200),
            "http://ml-service:8001{$spec['predict_path']}" => Http::response($spec['predict_response'], 200),
            "http://ml-service:8001{$spec['predict_version_path']}" => Http::response($spec['predict_response'], 200),
        ]);
    }

    private function createValidatedApprovedFixtureDataset(
        User $actor,
        string $sector,
        string $targetSlug,
        string $title,
        string $csvContent,
        bool $markOfficialForGovernanceFlow,
    ): DatasetVersion {
        $checker = User::factory()->create(['role' => 'admin_ml']);
        $payload = [
            'category' => $sector,
            'target_slug' => $targetSlug,
            'title' => $title,
            'source' => $markOfficialForGovernanceFlow ? 'BPS Provinsi Aceh' : 'TEST_FIXTURE Internal',
            'period_year' => 2024,
            'source_catalog_key' => $markOfficialForGovernanceFlow ? 'bps_pop_regency_2024' : null,
            'source_agency' => $markOfficialForGovernanceFlow ? 'BPS Provinsi Aceh' : 'TEST_FIXTURE Internal',
            'source_dataset_name' => $title,
            'source_url' => $markOfficialForGovernanceFlow ? 'https://aceh.bps.go.id/data-statistik-resmi' : null,
            'source_license' => $markOfficialForGovernanceFlow ? 'Open Government Data BPS' : null,
            'geographic_coverage' => 'Provinsi Aceh',
            'administrative_level' => 'kabupaten_kota',
            'reference_period' => '2024',
            'dataset_classification' => $markOfficialForGovernanceFlow ? 'OFFICIAL' : 'TEST_FIXTURE',
            'file' => UploadedFile::fake()->createWithContent("{$targetSlug}.csv", $csvContent),
        ];

        $up = $this->actingAs($actor, 'sanctum')
            ->post('/api/v1/datasets/upload', array_filter($payload, fn ($v) => $v !== null), ['Accept' => 'application/json'])
            ->assertCreated();
        $versionId = (int) $up->json('data.version.id');
        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertOk();
        $this->actingAs($checker, 'sanctum')->postJson("/api/v1/datasets/versions/{$versionId}/approve", [
            'source_organization' => $markOfficialForGovernanceFlow ? 'BPS Provinsi Aceh' : 'TEST_FIXTURE Internal',
            'source_reference' => $markOfficialForGovernanceFlow ? 'Catalog BPS Aceh 2024' : 'TEST_FIXTURE Controlled',
            'license_basis' => $markOfficialForGovernanceFlow ? 'Open Government Data BPS' : 'TEST_FIXTURE Internal',
            'source_verified' => true,
        ])->assertOk();

        return DatasetVersion::query()->with('dataset')->findOrFail($versionId);
    }

    private function populationClusterCsv(): string
    {
        return implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1171,Kota Banda Aceh,260000,4237.0,1.50',
            '1172,Kota Sabang,43000,352.0,1.10',
            '1173,Kota Langsa,190000,725.0,1.35',
            '1174,Kota Lhokseumawe,195000,1077.0,1.42',
            '1101,Kabupaten Simeulue,98600,48.0,1.25',
            '1108,Kabupaten Aceh Besar,430000,149.0,1.60',
        ]);
    }

    private function populationForecastCsv(): string
    {
        $rows = ['kode_wilayah,nama_wilayah,tahun,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen'];
        $regions = [
            ['1171', 'Kota Banda Aceh', 240000, 3900.0, 1.4],
            ['1172', 'Kota Sabang', 38000, 310.0, 1.1],
        ];
        foreach ($regions as [$code, $name, $basePop, $baseDens, $rate]) {
            for ($y = 2018; $y <= 2024; $y++) {
                $step = $y - 2018;
                $rows[] = "{$code},{$name},{$y},".($basePop + $step * 3000).','.($baseDens + $step * 45).','.($rate + $step * 0.02);
            }
        }

        return implode("\n", $rows);
    }

    private function educationRfCsv(): string
    {
        return implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_sekolah_sd,jumlah_murid_sd,jumlah_guru,persen_ruang_baik,rasio_murid_guru',
            '1171,Kota Banda Aceh,70,24000,1800,86.5,13.3',
            '1172,Kota Sabang,24,4200,380,82.0,11.1',
            '1173,Kota Langsa,58,19200,1400,78.5,13.7',
            '1174,Kota Lhokseumawe,62,21000,1500,80.1,14.0',
            '1101,Kabupaten Simeulue,110,12000,850,72.4,14.1',
            '1102,Kabupaten Aceh Singkil,120,16000,1050,70.2,15.2',
            '1103,Kabupaten Aceh Selatan,195,28000,1900,68.9,14.7',
            '1108,Kabupaten Aceh Besar,245,42000,2800,76.3,15.0',
        ]);
    }

    private function agricultureClusterCsv(): string
    {
        return implode("\n", [
            'kode_wilayah,nama_wilayah,luas_tanam_ha,luas_panen_ha,produksi_ton',
            '1108,Kabupaten Aceh Besar,31000,29500,162000',
            '1109,Kabupaten Pidie,42000,40000,224000',
            '1111,Kabupaten Aceh Utara,48500,46100,248000',
            '1103,Kabupaten Aceh Selatan,14500,13800,72000',
            '1102,Kabupaten Aceh Singkil,9500,9100,45000',
            '1171,Kota Banda Aceh,450,410,2100',
        ]);
    }

    private function healthClusterCsv(): string
    {
        return implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_faskes,jumlah_tenaga_medis,jumlah_kasus_penyakit',
            '1171,Kota Banda Aceh,14,820,420',
            '1172,Kota Sabang,4,160,95',
            '1173,Kota Langsa,8,410,280',
            '1174,Kota Lhokseumawe,9,450,310',
            '1101,Kabupaten Simeulue,7,220,190',
            '1108,Kabupaten Aceh Besar,24,690,640',
        ]);
    }
}
