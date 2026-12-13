<?php

namespace Tests\Feature;

use App\Jobs\RunPopulationTrainingJob;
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
use App\Services\DatasetValidationService;
use App\Services\MlPipelineRegistry;
use App\Services\MlService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CriticalMlPipelineRemediationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian kritis pipeline ML hanya berjalan pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame(
            'geoportal_test',
            DB::connection()->getDatabaseName(),
            'Pengujian kritis wajib terisolasi di geoportal_test.',
        );

        DB::beginTransaction();
        if (MlSector::query()->count() === 0) {
            $this->seed(MlSectorSeeder::class);
        }

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-secret-key');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function adminMlToken(): string
    {
        $user = new User([
            'name' => 'Admin ML Uji',
            'email' => 'admin.ml.critical+'.Str::uuid().'@geoportal.test',
            'password' => 'Password123!',
        ]);
        $user->forceFill(['role' => 'admin_ml'])->save();

        return $user->createToken('test-token')->plainTextToken;
    }

    public function test_c1_csv_normalization_is_identical_and_deprecated_education_training_is_blocked(): void
    {
        $token = $this->adminMlToken();

        // Education CSV with Indonesian thousand separators (.) and float growth/score commas in Kep
        $eduCsv = "kode_wilayah,nama_wilayah,jumlah_murid_sd,jumlah_murid_smp,jumlah_murid_sma,rasio_murid_guru\n"
            ."1101,Simeulue,9.563,3.995,3.808,\"12,5\"\n"
            ."1102,Aceh Singkil,17.005,7.063,3.756,\"14,2\"\n"
            ."1103,Aceh Selatan,19.998,9.038,1.683,\"11,8\"\n"
            ."1171,Banda Aceh,25.017,11.413,11.599,\"15,0\"\n";

        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pendidikan',
            'target_slug' => 'student_distribution_cluster',
            'title' => 'Dataset Uji Normalisasi Pendidikan',
            'source' => 'Kemendikbud Aceh',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('edu_norm.csv', $eduCsv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $versionId = (int) $upload->json('data.version.id');
        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');
        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/approve")
            ->assertOk();

        $validationService = app(DatasetValidationService::class);
        $version = DatasetVersion::query()->with('dataset')->findOrFail($versionId);

        // Source representation remains untouched while normalized rows convert integers/decimals cleanly
        $raw = $validationService->readRows($version);
        $normalized = $validationService->normalizeRowsForVersion($version, 'student_distribution_cluster');
        $this->assertSame('9.563', $raw['rows'][0]['jumlah_murid_sd']);
        $this->assertSame('1101', $normalized['rows'][0]['kode_wilayah']);
        $this->assertSame(9563, $normalized['rows'][0]['jumlah_murid_sd']);
        $this->assertSame(12.5, $normalized['rows'][0]['rasio_murid_guru']);

        $this->withToken($token)->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $versionId,
            'target_slug' => 'student_distribution_cluster',
            'parameters' => ['features' => ['jumlah_murid_sd', 'jumlah_murid_smp', 'jumlah_murid_sma', 'rasio_murid_guru']],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        Http::assertNothingSent();
    }

    public function test_canonical_education_training_persists_verified_dataset_checksum_in_provenance(): void
    {
        $token = $this->adminMlToken();
        $checker = new User([
            'name' => 'Admin ML Education Checker',
            'email' => 'admin.ml.education-checker+'.Str::uuid().'@geoportal.test',
            'password' => 'Password123!',
        ]);
        $checker->forceFill(['role' => 'admin_ml'])->save();
        $educationOffset = random_int(1, 100000);
        $rows = ['kode_wilayah,nama_wilayah,jumlah_murid_sd,jumlah_sekolah_sd,jumlah_guru,rasio_murid_guru'];
        $regions = ['Simeulue', 'Aceh Singkil', 'Aceh Selatan', 'Aceh Tenggara', 'Aceh Timur', 'Aceh Tengah', 'Aceh Barat', 'Aceh Besar'];
        for ($index = 1; $index <= 8; $index++) {
            $code = '11'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
            $rows[] = "{$code},{$regions[$index - 1]},".($educationOffset + $index * 100).','.($index * 4).','.($index * 20).','.(10 + $index);
        }

        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pendidikan',
            'target_slug' => 'education_indicator_rf',
            'title' => 'Dataset Pendidikan Canonical Checksum',
            'source' => 'Kemendikbud Aceh',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('education_checksum.csv', implode("\n", $rows)),
        ], ['Accept' => 'application/json'])->assertCreated();
        $versionId = (int) $upload->json('data.version.id');
        $validation = $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk();
        $this->assertSame('passed', $validation->json('data.status'), json_encode($validation->json('data')));
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/approve")->assertOk();

        $artifactChecksum = str_repeat('b', 64);
        Http::fake([
            'http://ml-service:8001/api/ml/pendidikan/train-rf' => function (ClientRequest $request) use ($artifactChecksum) {
                $payload = $request->data();
                $metadata = [
                    'model_version' => $payload['job_uuid'],
                    'sector' => 'pendidikan',
                    'target_code' => 'education_indicator_rf',
                    'task_type' => 'regression',
                    'algorithm' => $payload['algorithm'],
                    'dataset_id' => $payload['dataset_id'],
                    'dataset_version_id' => $payload['dataset_version_id'],
                    'dataset_checksum' => $payload['dataset_checksum'],
                    'training_job_id' => $payload['training_job_id'],
                    'request_id' => $payload['job_uuid'],
                    'pipeline_version' => $payload['pipeline_version'],
                    'checksum' => $artifactChecksum,
                    'active' => false,
                    'feature_schema' => $payload['feature_schema'],
                    'dependency_versions' => ['scikit-learn' => 'test'],
                ];

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $payload['job_uuid'],
                        'sector' => 'pendidikan',
                        'training_job_id' => $payload['training_job_id'],
                        'target_code' => 'education_indicator_rf',
                        'pipeline_version' => $payload['pipeline_version'],
                        'status' => 'COMPLETED',
                        'artifact_path' => "artifacts/pendidikan/candidates/{$payload['job_uuid']}.joblib",
                        'checksum' => $artifactChecksum,
                        'artifact_checksum' => $artifactChecksum,
                        'artifact_metadata' => $metadata,
                        'dataset_provenance' => [
                            'dataset_id' => $payload['dataset_id'],
                            'dataset_version_id' => $payload['dataset_version_id'],
                            'dataset_checksum' => $payload['dataset_checksum'],
                        ],
                        'framework' => 'scikit-learn',
                        'parameters' => ['n_estimators' => 100],
                        'metrics' => ['r2' => 0.72],
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/pendidikan/verify-rf' => function (ClientRequest $request) use ($artifactChecksum) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $artifactChecksum,
                    ],
                ], 200);
            },
        ]);

        $request = $this->withToken($token)->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $versionId,
            'target_slug' => 'education_indicator_rf',
            'algorithm' => 'RandomForestRegressor',
            'reason' => 'Regression checksum provenance test',
            'parameters' => [
                'target_column' => 'rasio_murid_guru',
                'n_estimators' => 100,
                'random_state' => 42,
            ],
        ])->assertStatus(202);
        $approval = $this->actingAs($checker, 'sanctum')
            ->postJson('/api/v1/ml/training-requests/'.$request->json('data.id').'/approve');
        $this->assertSame(200, $approval->getStatusCode(), $approval->getContent());

        $job = MlTrainingJob::query()
            ->where('training_request_id', $request->json('data.id'))
            ->firstOrFail();
        $candidate = MlModelVersion::query()->findOrFail($job->candidate_model_version_id);
        $verifiedChecksum = app(DatasetValidationService::class)->verifyVersionIntegrity(
            DatasetVersion::query()->findOrFail($versionId),
        );
        $this->assertSame($verifiedChecksum, $candidate->provenance['dataset_checksum']);
        $this->assertSame($verifiedChecksum, $job->payload['dataset_checksum']);

        $candidateCount = MlModelVersion::query()->where('ml_model_id', $candidate->ml_model_id)->count();
        $fastApiRequestCount = Http::recorded()->count();
        app()->call([new RunSectorTrainingJob((int) $job->id), 'handle']);
        $this->assertSame($candidateCount, MlModelVersion::query()->where('ml_model_id', $candidate->ml_model_id)->count());
        $this->assertSame($fastApiRequestCount, Http::recorded()->count());
    }

    public function test_c1_handles_negative_decimals_thousand_groups_empty_optional_and_rejects_bad_numbers(): void
    {
        $token = $this->adminMlToken();

        // Kependudukan with positive thousand-dot population, decimal comma density, and allowed negative growth
        $popCsv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            ."1101,Simeulue,98.633,\"48,5\",\"-1,25\"\n"
            ."1102,Aceh Singkil,135.684,\"62,0\",\"1,81\"\n"
            ."1171,Banda Aceh,265.019,\"4.319,25\",\"0,00\"\n"
            ."1174,Lhokseumawe,200.403,\"1.107,50\",\"1,54\"\n";

        $popUpload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Kependudukan Normalisasi Uji',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('pop_norm.csv', $popCsv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $popVersionId = (int) $popUpload->json('data.version.id');
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$popVersionId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');

        $popVersion = DatasetVersion::query()->with('dataset')->findOrFail($popVersionId);
        $popNorm = app(DatasetValidationService::class)->normalizeRowsForVersion($popVersion, 'population_cluster');
        $this->assertSame(98633, $popNorm['rows'][0]['jumlah_penduduk']);
        $this->assertSame(48.5, $popNorm['rows'][0]['kepadatan_penduduk_per_km2']);
        $this->assertSame(-1.25, $popNorm['rows'][0]['laju_pertumbuhan_penduduk_persen']);
        $this->assertSame(4319.25, $popNorm['rows'][2]['kepadatan_penduduk_per_km2']);

        // Invalid text in numeric column must fail validation cleanly
        $badCsv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            ."1101,Simeulue,ABC,48,1.56\n"
            ."1102,Aceh Singkil,135684,62,1.81\n"
            ."1171,Banda Aceh,265019,4319,1.16\n"
            ."1174,Lhokseumawe,200403,1107,1.54\n";

        $badUpload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Kependudukan Invalid Uji',
            'period_year' => 2023,
            'file' => UploadedFile::fake()->createWithContent('pop_bad.csv', $badCsv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->withToken($token)->postJson('/api/v1/datasets/versions/'.$badUpload->json('data.version.id').'/validate')
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');
    }

    public function test_c2_validation_catches_incomplete_health_features_single_sample_class_and_partial_optional_agri(): void
    {
        $token = $this->adminMlToken();

        // Kesehatan: class 'Kritis' has only 1 sample + optional feature has blank value leaving 0 complete features
        $badHealthCsv = "kode_wilayah,nama_wilayah,jumlah_kasus_penyakit,kategori_risiko\n"
            ."1101,Wil 1,10,Rendah\n"
            ."1102,Wil 2,12,Rendah\n"
            ."1103,Wil 3,15,Rendah\n"
            ."1104,Wil 4,18,Rendah\n"
            ."1105,Wil 5,20,Rendah\n"
            ."1106,Wil 6,22,Rendah\n"
            ."1107,Wil 7,,Tinggi\n"
            ."1108,Wil 8,80,Tinggi\n"
            ."1109,Wil 9,90,Tinggi\n"
            ."1110,Wil 10,95,Tinggi\n"
            ."1111,Wil 11,100,Tinggi\n"
            ."1171,Wil 12,150,Kritis\n";

        $hUp = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kesehatan',
            'target_slug' => 'health_risk_classification',
            'title' => 'Dataset Kesehatan C2 Invalid',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('health_bad_c2.csv', $badHealthCsv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $hVal = $this->withToken($token)->postJson('/api/v1/datasets/versions/'.$hUp->json('data.version.id').'/validate')
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');
        $anomalyTypes = array_column($hVal->json('data.anomalies') ?? [], 'type');
        $this->assertContains('insufficient_class_samples', $anomalyTypes);
        $this->assertContains('incomplete_feature_columns', $anomalyTypes);

        // Pertanian: optional 'curah_hujan_mm' empty on 1 row passes with explicit warning and normalizes '' -> null
        $regionNames = ['Simeulue', 'Aceh Singkil', 'Aceh Selatan', 'Aceh Tenggara', 'Aceh Timur', 'Aceh Tengah', 'Aceh Barat', 'Aceh Besar', 'Pidie', 'Bireuen'];
        $agriRows = ['kode_wilayah,nama_wilayah,tahun,komoditas,luas_panen_ha,curah_hujan_mm,produktivitas'];
        for ($i = 0; $i < 10; $i++) {
            $rain = $i === 0 ? '' : '2100';
            $agriRows[] = '11'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT).",{$regionNames[$i]},2024,Padi,".(500 + $i * 10).",{$rain},\"5,2\"";
        }
        $aUp = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pertanian',
            'title' => 'Dataset Pertanian C2 Optional',
            'source' => 'BPS Provinsi Aceh',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('agri_opt_c2.csv', implode("\n", $agriRows)),
        ], ['Accept' => 'application/json'])->assertCreated();

        $aVerId = (int) $aUp->json('data.version.id');
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$aVerId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');
        $aVersion = DatasetVersion::query()->findOrFail($aVerId);
        $this->assertNotEmpty($aVersion->metadata['quality_summary']['warnings'] ?? []);

        $aNorm = app(DatasetValidationService::class)->normalizeRowsForVersion(
            DatasetVersion::query()->with('dataset')->findOrFail($aVerId),
            'agricultural_productivity',
        );
        $this->assertNull($aNorm['rows'][0]['curah_hujan_mm']);
        $this->assertSame(5.2, $aNorm['rows'][0]['produktivitas']);
    }

    public function test_c3_retraining_same_dataset_with_identical_checksum_preserves_history_and_blocks_in_flight_duplicates(): void
    {
        $token = $this->adminMlToken();
        $checker = new User([
            'name' => 'Admin ML Retraining Checker',
            'email' => 'admin.ml.retraining-checker+'.Str::uuid().'@geoportal.test',
            'password' => 'Password123!',
        ]);
        $checker->forceFill(['role' => 'admin_ml'])->save();
        $fixedSha = str_repeat('f', 64);
        $populationSeed = 98633 + random_int(1, 100000);

        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            ."1101,Simeulue,{$populationSeed},48,1.56\n"
            ."1102,Aceh Singkil,135684,62,1.81\n"
            ."1171,Banda Aceh,265019,4319,1.16\n"
            ."1174,Lhokseumawe,200403,1107,1.54\n";

        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Kependudukan Retrain C3',
            'source' => 'BPS Provinsi Aceh',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('retrain_c3.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $versionId = (int) $upload->json('data.version.id');
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertOk();
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/approve")->assertOk();

        // Duplicate pending request with exact same parameters must be blocked
        $req1 = $this->withToken($token)->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $versionId,
            'reason' => 'Run #1',
        ])->assertStatus(202);

        $this->withToken($token)->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $versionId,
            'reason' => 'Accidental double-submit',
        ])->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_TRAINING_IN_FLIGHT');

        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/train' => function (ClientRequest $request) use ($fixedSha) {
                $payload = $request->data();
                $metadata = [
                    'model_version' => $payload['job_uuid'],
                    'sector' => $payload['sector'],
                    'target_code' => $payload['target_code'],
                    'dataset_id' => $payload['dataset_id'],
                    'dataset_version_id' => $payload['dataset_version_id'],
                    'dataset_checksum' => $payload['dataset_checksum'],
                    'training_job_id' => $payload['training_job_id'],
                    'request_id' => $payload['request_id'],
                    'pipeline_version' => $payload['pipeline_version'],
                    'checksum' => $fixedSha,
                    'algorithm' => $payload['algorithm'],
                    'task_type' => $payload['task_type'],
                    'active' => false,
                    'feature_schema' => $payload['feature_schema'],
                    'dependency_versions' => ['python' => 'test'],
                ];

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $payload['job_uuid'],
                        'sector' => $payload['sector'],
                        'training_job_id' => $payload['training_job_id'],
                        'target_code' => $payload['target_code'],
                        'pipeline_version' => $payload['pipeline_version'],
                        'status' => 'COMPLETED',
                        'artifact_path' => "artifacts/kependudukan/candidates/{$payload['job_uuid']}.joblib",
                        'checksum' => $fixedSha,
                        'artifact_checksum' => $fixedSha,
                        'artifact_metadata' => $metadata,
                        'dataset_provenance' => [
                            'dataset_id' => $payload['dataset_id'],
                            'dataset_version_id' => $payload['dataset_version_id'],
                            'dataset_checksum' => $payload['dataset_checksum'],
                        ],
                        'framework' => 'scikit-learn',
                        'parameters' => ['n_clusters' => 3, 'random_state' => 42],
                        'metrics' => ['silhouette_score' => 0.41],
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/kependudukan/verify' => Http::response([
                'status' => 'success',
                'data' => [
                    'available' => true,
                    'checksum_valid' => true,
                    'compatible' => true,
                    'checksum' => $fixedSha,
                ],
            ], 200),
        ]);

        // Approve Run #1 -> completes
        $firstApproval = $this->actingAs($checker, 'sanctum')
            ->postJson('/api/v1/ml/training-requests/'.$req1->json('data.id').'/approve');
        $this->assertSame(200, $firstApproval->getStatusCode(), $firstApproval->getContent());

        // After completion, retraining the exact same dataset producing exact same SHA256 must succeed and preserve history
        $maker = User::query()->findOrFail(MlTrainingRequest::query()->findOrFail($req1->json('data.id'))->requested_by);
        $req2 = $this->actingAs($maker, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $versionId,
            'reason' => 'Deterministic retrain verification',
        ])->assertStatus(202);
        $secondApproval = $this->actingAs($checker, 'sanctum')
            ->postJson('/api/v1/ml/training-requests/'.$req2->json('data.id').'/approve');
        $this->assertSame(200, $secondApproval->getStatusCode(), $secondApproval->getContent());

        $versions = MlModelVersion::query()->where('checksum', $fixedSha)->orderBy('id')->get();
        $this->assertCount(2, $versions);
        $this->assertNotSame($versions[0]->version, $versions[1]->version);
    }

    public function test_queue_dispatch_failure_is_visible_and_recoverable_without_duplicate_delivery(): void
    {
        Config::set('services.ml.enforce_maker_checker', true);
        $makerToken = $this->adminMlToken();
        $checker = new User([
            'name' => 'Admin ML Queue Checker',
            'email' => 'admin.ml.queue-checker@geoportal.test',
            'password' => 'Password123!',
        ]);
        $checker->forceFill(['role' => 'admin_ml'])->save();
        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            .'1101,Simeulue,'.(98633 + random_int(1, 100000)).",48,1.56\n"
            ."1102,Aceh Singkil,135684,62,1.81\n"
            ."1171,Banda Aceh,265019,4319,1.16\n"
            ."1174,Lhokseumawe,200403,1107,1.54\n";

        $upload = $this->withToken($makerToken)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA Queue Dispatch',
            'source' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('TEST_FIXTURE_queue_dispatch.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();
        $versionId = (int) $upload->json('data.version.id');
        $this->withToken($makerToken)->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertOk();
        $this->withToken($makerToken)->postJson("/api/v1/datasets/versions/{$versionId}/approve")->assertOk();

        $trainingRequest = $this->withToken($makerToken)->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $versionId,
            'target_slug' => 'population_cluster',
            'reason' => 'TEST_FIXTURE queue dispatch recovery',
        ])->assertStatus(202);

        $realDispatcher = app(Dispatcher::class);
        $dispatcher = \Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')
            ->once()
            ->andThrow(new \RuntimeException('private queue backend error'));
        app()->instance(Dispatcher::class, $dispatcher);

        $failedDispatch = $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/training-requests/{$trainingRequest->json('data.id')}/approve");
        $failedDispatch->assertStatus(503, 'Unexpected approval response: '.$failedDispatch->getContent())
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE')
            ->assertJsonPath('data.queue_dispatch_status', 'pending');
        $trainingJobId = (int) $failedDispatch->json('data.training_job_id');
        $job = MlTrainingJob::query()->findOrFail($trainingJobId);
        $this->assertSame('queued', $job->status);
        $this->assertSame('pending', $job->payload['queue_dispatch']['state']);
        $this->assertSame('QUEUE_DISPATCH_FAILED', $job->payload['queue_dispatch']['last_error_code']);

        app()->instance(Dispatcher::class, $realDispatcher);
        Queue::fake();
        $recoveryExitCode = Artisan::call('ml:recover-undispatched-training-jobs');
        $this->assertSame(0, $recoveryExitCode, Artisan::output());

        Queue::assertPushed(RunPopulationTrainingJob::class, fn (RunPopulationTrainingJob $queuedJob): bool => $queuedJob->uniqueId() === (string) $trainingJobId);
        $this->assertSame('dispatched', $job->fresh()->payload['queue_dispatch']['state']);

        $this->assertSame(0, Artisan::call('ml:recover-undispatched-training-jobs'));
        Queue::assertPushed(RunPopulationTrainingJob::class, 1);
    }

    public function test_concurrent_admin_submissions_for_same_fixture_create_only_one_training_request(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('Process-based PostgreSQL concurrency verification requires proc_open.');
        }

        Http::fake();
        $runId = (string) Str::uuid();
        $user = User::factory()->create([
            'role' => 'admin_ml',
            'email' => "admin.ml.critical+{$runId}@geoportal.test",
        ]);
        $token = $user->createToken('concurrent-admission-test')->plainTextToken;
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();
        $fixturePopulation = 98633 + random_int(1, 100000);
        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            ."1101,Simeulue,{$fixturePopulation},48,1.56\n"
            ."1102,Aceh Singkil,135684,62,1.81\n"
            ."1171,Banda Aceh,265019,4319,1.16\n"
            ."1174,Lhokseumawe,200403,1107,1.54\n";
        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => "TEST_FIXTURE_NOT_OFFICIAL_DATA Concurrent Admission {$runId}",
            'source' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent("TEST_FIXTURE_concurrent_{$runId}.csv", $csv),
        ], ['Accept' => 'application/json'])->assertCreated();
        $versionId = (int) $upload->json('data.version.id');
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertOk();
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/approve")->assertOk();
        $this->assertSame(1, DB::transactionLevel());
        DB::commit();

        DB::beginTransaction();
        MlSector::query()->orderBy('id')->lockForUpdate()->get(['id']);

        $children = [];
        $baseEnvironment = getenv();
        $childEnvironment = array_replace(is_array($baseEnvironment) ? $baseEnvironment : [], [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => 'geoportal_test',
            'DB_HOST' => (string) config('database.connections.pgsql.host'),
            'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
            'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'array',
            'TEST_BEARER_TOKEN' => $token,
            'TEST_LOCAL_STORAGE_ROOT' => Storage::disk('local')->path(''),
            'TEST_REQUEST_BODY' => '',
        ]);
        $childScript = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
if ($app['db']->connection()->getDatabaseName() !== 'geoportal_test') {
    fwrite(STDERR, "Refusing to run concurrent request outside geoportal_test.\n");
    exit(2);
}
$app['db']->connection()->selectOne('select set_config(?, ?, false)', ['application_name', (string) getenv('TEST_APPLICATION_NAME')]);
config(['filesystems.disks.local.root' => (string) getenv('TEST_LOCAL_STORAGE_ROOT')]);
$app['filesystem']->forgetDisk('local');
echo "READY\n";
fflush(STDOUT);
$body = json_decode((string) getenv('TEST_REQUEST_BODY'), true, flags: JSON_THROW_ON_ERROR);
$server = [
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.getenv('TEST_BEARER_TOKEN'),
];
$request = \Illuminate\Http\Request::create('/api/v1/ml/training-requests', 'POST', [], [], [], $server, json_encode($body, JSON_THROW_ON_ERROR));
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR)."\n";
$kernel->terminate($request, $response);
PHP;
        for ($index = 0; $index < 2; $index++) {
            $childEnvironment['TEST_APPLICATION_NAME'] = "ml-concurrency-{$runId}-{$index}";
            $childEnvironment['TEST_REQUEST_BODY'] = json_encode([
                'dataset_version_id' => $versionId,
                'target_slug' => 'population_cluster',
                'reason' => "TEST_FIXTURE concurrent request {$runId} {$index}",
            ], JSON_THROW_ON_ERROR);
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open([PHP_BINARY, '-r', $childScript], $descriptors, $pipes, base_path(), $childEnvironment);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 15);
            $children[] = ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
        }

        foreach ($children as $child) {
            $this->assertSame("READY\n", fgets($child['stdout']));
        }

        $blockedSessions = 0;
        $observedAdmissionLockChain = false;
        $activityDetails = [];
        $parentPid = (string) DB::selectOne('select pg_backend_pid() as pid')->pid;
        $deadline = microtime(true) + 10;
        do {
            $activityDetails = DB::select(
                'select pid, application_name, state, wait_event_type, wait_event, query, pg_blocking_pids(pid) as blocking_pids from pg_stat_activity where datname = current_database() and application_name like ? and pid <> pg_backend_pid()',
                ["ml-concurrency-{$runId}-%"],
            );
            $lockWaiters = array_values(array_filter(
                $activityDetails,
                static fn (object $activity): bool => $activity->wait_event_type === 'Lock',
            ));
            $blockedSessions = count($lockWaiters);
            $childPids = array_map(static fn (object $activity): string => (string) $activity->pid, $lockWaiters);
            $observedAdmissionLockChain = count($lockWaiters) === 2
                && count(array_filter(
                    $lockWaiters,
                    static fn (object $activity): bool => in_array($parentPid, str_getcsv(trim($activity->blocking_pids, '{}')), true),
                )) === 1
                && count(array_filter(
                    $lockWaiters,
                    static fn (object $activity): bool => count(array_intersect(
                        $childPids,
                        str_getcsv(trim($activity->blocking_pids, '{}')),
                    )) > 0,
                )) === 1;
            if ($observedAdmissionLockChain) {
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        DB::commit();
        $results = [];
        foreach ($children as $child) {
            $line = fgets($child['stdout']);
            $results[] = is_string($line) ? json_decode($line, true, flags: JSON_THROW_ON_ERROR) : null;
            fclose($child['stdout']);
            $stderr = stream_get_contents($child['stderr']);
            fclose($child['stderr']);
            $exitCode = proc_close($child['process']);
            $this->assertSame(0, $exitCode, $stderr);
        }

        $successful = array_values(array_filter($results, static fn (?array $result): bool => ($result['status'] ?? null) === 202));
        $duplicates = array_values(array_filter($results, static fn (?array $result): bool => ($result['body']['code'] ?? null) === 'DUPLICATE_TRAINING_IN_FLIGHT'));
        $this->assertCount(1, $successful, json_encode($results));
        $this->assertCount(1, $duplicates, json_encode($results));
        $this->assertTrue(
            $observedAdmissionLockChain,
            'Both child requests must be observed in the PostgreSQL admission lock wait chain: '.json_encode($activityDetails),
        );
        $this->assertSame(1, MlTrainingRequest::query()->where('dataset_version_id', $versionId)->where('target_id', $target->id)->count());
        $this->assertSame(0, MlTrainingJob::query()->whereHas('trainingRequest', fn ($query) => $query->where('dataset_version_id', $versionId))->count());
        Http::assertNothingSent();

        // Reset committed rows from concurrent child-process test cleanly without mutating audit_logs
        Artisan::call('migrate:fresh', ['--force' => true]);
        RefreshDatabaseState::$migrated = true;
        DB::beginTransaction();
    }

    public function test_worker_rejects_deprecated_agriculture_target_before_fastapi_and_finalizes_timeout_failure(): void
    {
        $token = $this->adminMlToken();
        $csvRows = ['kode_wilayah,nama_wilayah,tahun,komoditas,luas_panen_ha,produktivitas'];
        $regions = ['Simeulue', 'Aceh Singkil', 'Aceh Selatan', 'Aceh Tenggara', 'Aceh Timur', 'Aceh Tengah', 'Aceh Barat', 'Aceh Besar', 'Pidie', 'Bireuen'];
        foreach ($regions as $index => $region) {
            $code = '11'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
            $csvRows[] = "{$code},{$region},2024,Padi,".(500 + $index * 10).',5.2';
        }
        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pertanian',
            'target_slug' => 'agricultural_productivity',
            'title' => 'Dataset Deprecated Target Worker Guard',
            'source' => 'Sumber fixture pengujian',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('deprecated_target.csv', implode("\n", $csvRows)),
        ], ['Accept' => 'application/json'])->assertCreated();
        $versionId = (int) $upload->json('data.version.id');
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertOk();
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/approve")->assertOk();

        $this->assertGreaterThan(
            (new RunSectorTrainingJob(0))->timeout,
            (int) config('queue.connections.database.retry_after'),
        );

        $sector = MlSector::query()->where('slug', 'pertanian')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'agricultural_productivity')->firstOrFail();
        $model = MlModel::query()->create([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'pertanian',
            'target' => $target->slug,
            'name' => 'Legacy agriculture fixture',
            'status' => 'registered',
        ]);
        $user = User::query()->where('role', 'admin_ml')->firstOrFail();
        $request = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $versionId,
            'requested_by' => $user->id,
            'status' => 'approved',
            'parameters' => [],
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        $job = MlTrainingJob::query()->create([
            'job_uuid' => '77777777-1111-4111-8111-111111111111',
            'training_request_id' => $request->id,
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 0,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        Http::fake();

        try {
            app()->call([new RunSectorTrainingJob($job->id), 'handle']);
            $this->fail('Deprecated target must fail before contacting FastAPI.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(422, $exception->getCode());
        }

        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertSame('TARGET_DEPRECATED', $job->payload['error_code']);
        Http::assertNothingSent();

        $timedOutJob = MlTrainingJob::query()->create([
            'job_uuid' => '00000000-3333-4333-8333-333333333333',
            'training_request_id' => $request->id,
            'status' => 'retrying',
            'queue_name' => 'training',
            'progress' => 10,
            'attempt' => 3,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        (new RunSectorTrainingJob($timedOutJob->id))->failed(new MaxAttemptsExceededException('Worker timeout reached'));
        $timedOutJob->refresh();
        $this->assertSame('failed', $timedOutJob->status);
        $this->assertNotNull($timedOutJob->completed_at);
    }

    public function test_worker_rejects_cross_sector_dataset_before_calling_fastapi(): void
    {
        $token = $this->adminMlToken();
        $csv = "kode_wilayah,nama_wilayah,luas_tanam_ha,luas_panen_ha\n"
            ."1101,Simeulue,10,9\n"
            ."1102,Aceh Singkil,12,11\n";
        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pertanian',
            'target_slug' => 'agriculture_region_cluster',
            'title' => 'Fixture sektor pertanian untuk isolasi',
            'source' => 'Sumber fixture pengujian',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('sector-isolation.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();
        $versionId = (int) $upload->json('data.version.id');

        $healthSector = MlSector::query()->where('slug', 'kesehatan')->firstOrFail();
        $healthTarget = MlTarget::query()
            ->where('sector_id', $healthSector->id)
            ->where('slug', 'health_region_cluster')
            ->firstOrFail();
        $user = User::query()->where('role', 'admin_ml')->firstOrFail();
        $model = MlModel::query()->create([
            'sector_id' => $healthSector->id,
            'target_id' => $healthTarget->id,
            'task_type' => $healthTarget->task_type,
            'sector' => $healthSector->slug,
            'target' => $healthTarget->slug,
            'name' => 'Model fixture isolasi kesehatan',
            'status' => 'registered',
        ]);
        $request = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $versionId,
            'requested_by' => $user->id,
            'status' => 'approved',
            'parameters' => ['n_clusters' => 2],
            'sector_id' => $healthSector->id,
            'target_id' => $healthTarget->id,
            'task_type' => $healthTarget->task_type,
        ]);
        $job = MlTrainingJob::query()->create([
            'job_uuid' => '88888888-3333-4333-8333-888888888888',
            'training_request_id' => $request->id,
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 0,
            'sector_id' => $healthSector->id,
            'target_id' => $healthTarget->id,
            'task_type' => $healthTarget->task_type,
        ]);
        Http::fake();

        Config::set('queue.default', 'database');
        RunSectorTrainingJob::dispatch($job->id)->onQueue('training-sector-isolation-test');
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training-sector-isolation-test',
            '--once' => true,
            '--tries' => 3,
        ]);

        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertSame('SECTOR_MISMATCH', $job->payload['error_code']);
        Http::assertNothingSent();
    }

    public function test_legacy_model_rollback_is_blocked_without_fastapi_call(): void
    {
        $token = $this->adminMlToken();
        $sector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'student_distribution_cluster')->firstOrFail();
        $model = MlModel::query()->create([
            'sector' => 'pendidikan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'name' => 'Legacy education model',
            'target' => $target->slug,
            'status' => 'active',
        ]);
        Http::fake();

        $this->withToken($token)
            ->postJson("/api/v1/ml/models/{$model->id}/rollback", [
                'reason' => 'Legacy rollback must remain blocked.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TARGET_DEPRECATED');

        Http::assertNothingSent();
    }

    public function test_c4_database_queue_worker_retries_transient_error_and_marks_failed_after_exhaustion(): void
    {
        $token = $this->adminMlToken();
        $testId = (string) Str::uuid();
        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            .'1101,Simeulue,'.(98633 + random_int(1, 100000)).",48,1.56\n"
            ."1102,Aceh Singkil,135684,62,1.81\n"
            ."1171,Banda Aceh,265019,4319,1.16\n"
            ."1174,Lhokseumawe,200403,1107,1.54\n";
        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Queue Retry Population Cluster',
            'source' => 'Badan Pusat Statistik Aceh',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('pop_queue_retry.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $versionId = (int) $upload->json('data.version.id');
        $version = DatasetVersion::query()->findOrFail($versionId);
        $validationResponse = $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate");
        $this->assertSame(200, $validationResponse->getStatusCode(), $validationResponse->getContent());
        $validationResponse->assertJsonPath('data.status', 'passed');
        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/approve")
            ->assertOk();
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'population_cluster')->firstOrFail();
        $model = MlModel::query()->create([
            'sector' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'name' => "TEST_FIXTURE KMeans Kependudukan {$testId}",
            'target' => 'population_cluster',
            'status' => 'registered',
        ]);
        $user = User::query()->where('role', 'admin_ml')->firstOrFail();

        $req = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $versionId,
            'requested_by' => $user->id,
            'status' => 'approved',
            'parameters' => ['n_clusters' => 2],
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        $trainJob = MlTrainingJob::query()->create([
            'job_uuid' => $testId,
            'training_request_id' => $req->id,
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 0,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);

        Config::set('queue.default', 'database');

        $seq = 0;
        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/train' => function (ClientRequest $request) use (&$seq, $trainJob, $version) {
                $seq++;
                if ($seq === 1) {
                    return Http::response(['detail' => 'Temporary ML outage'], 503);
                }

                $candidateId = (string) $request['job_uuid'];
                $checksum = str_repeat('e', 64);
                $metadata = [
                    'model_version' => $candidateId,
                    'sector' => 'kependudukan',
                    'target' => 'population_cluster',
                    'target_code' => 'population_cluster',
                    'task_type' => 'clustering',
                    'algorithm' => 'K-Means',
                    'dataset_id' => $version->dataset_id,
                    'dataset_version_id' => $version->id,
                    'dataset_checksum' => $request['dataset_checksum'],
                    'training_job_id' => $trainJob->id,
                    'request_id' => $request['request_id'],
                    'pipeline_version' => '2.1.0',
                    'checksum' => $checksum,
                    'active' => false,
                    'feature_schema' => ['jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'],
                    'dependency_versions' => ['scikit_learn' => '1.7.0'],
                ];

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $candidateId,
                        'sector' => 'kependudukan',
                        'training_job_id' => $trainJob->id,
                        'artifact_path' => 'artifacts/kependudukan/candidates/'.$candidateId.'.joblib',
                        'checksum' => $checksum,
                        'artifact_checksum' => $checksum,
                        'artifact_metadata' => $metadata,
                        'dataset_provenance' => [
                            'dataset_id' => $version->dataset_id,
                            'dataset_version_id' => $version->id,
                            'dataset_checksum' => $request['dataset_checksum'],
                        ],
                        'target_code' => 'population_cluster',
                        'pipeline_version' => '2.1.0',
                        'status' => 'COMPLETED',
                        'framework' => 'scikit-learn',
                        'parameters' => ['n_clusters' => 2],
                        'metrics' => ['silhouette' => 0.61],
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/kependudukan/verify' => function (ClientRequest $request) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $request['expected_checksum'],
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/pendidikan/cluster-students' => Http::response([
                'detail' => 'Service persistently unavailable',
            ], 503),
        ]);

        RunPopulationTrainingJob::dispatch($trainJob->id)->onQueue('training');

        // Worker attempt 1 encounters 503 -> releases back onto queue with status='retrying'
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $trainJob->refresh();
        $req->refresh();
        $this->assertSame(
            'retrying',
            $trainJob->status,
            'First 503 attempt should remain retryable. Error: '.$trainJob->error_message
                .' Payload: '.json_encode($trainJob->payload),
        );
        $this->assertSame('running', $req->status);
        $this->assertNull($trainJob->completed_at);

        // Travel forward past backoff window (15s) so database queue pops attempt 2
        $this->travel(20)->seconds();
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $trainJob->refresh();
        $req->refresh();
        $this->assertSame('completed', $trainJob->status);
        $this->assertSame('completed', $req->status);
        $this->assertNotNull($trainJob->candidate_model_version_id);
        $this->assertSame(2, $seq);

        app()->call([new RunPopulationTrainingJob($trainJob->id), 'handle']);
        $trainJob->refresh();
        $this->assertSame('completed', $trainJob->status);
        $this->assertSame(2, $seq, 'A duplicate execution of a completed job must not call FastAPI again.');
        $this->assertSame(
            1,
            MlModelVersion::query()->where('training_job_id', $trainJob->id)->count(),
        );

        $exhaustionRequest = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $versionId,
            'requested_by' => $user->id,
            'status' => 'approved',
            'parameters' => ['n_clusters' => 2],
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        $exhaustionJob = MlTrainingJob::query()->create([
            'job_uuid' => 'bbbbbbbb-5555-4555-8555-555555555555',
            'training_request_id' => $exhaustionRequest->id,
            'status' => 'queued',
            'queue_name' => 'training-retry-exhaustion',
            'progress' => 0,
            'attempt' => 0,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        $failedRequests = 0;
        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/train' => function () use (&$failedRequests) {
                $failedRequests++;

                return Http::response(['detail' => 'Temporary ML outage'], 503);
            },
        ]);

        RunPopulationTrainingJob::dispatch($exhaustionJob->id)->onQueue('training-retry-exhaustion');
        for ($try = 1; $try <= 3; $try++) {
            Artisan::call('queue:work', [
                'connection' => 'database',
                '--queue' => 'training-retry-exhaustion',
                '--once' => true,
                '--tries' => 3,
            ]);
            if ($try < 3) {
                $exhaustionJob->refresh();
                $this->assertSame('retrying', $exhaustionJob->status);
                $this->travel($try === 1 ? 20 : 50)->seconds();
            }
        }

        $exhaustionJob->refresh();
        $exhaustionRequest->refresh();
        $this->assertSame('failed', $exhaustionJob->status);
        $this->assertSame('failed', $exhaustionRequest->status);
        $this->assertSame(3, $failedRequests);
        $this->assertNull($exhaustionJob->candidate_model_version_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'training.failed', 'auditable_id' => $exhaustionJob->id]);
    }

    public function test_c5_all_six_targets_activation_and_rollback_send_expected_checksum(): void
    {
        $registry = app(MlPipelineRegistry::class);
        $mlService = app(MlService::class);

        $expectedUrls = [];
        Http::fake([
            'http://ml-service:8001/*' => function (ClientRequest $request) use (&$expectedUrls) {
                $expectedUrls[] = [
                    'url' => $request->url(),
                    'body' => $request->data(),
                ];

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'active_version' => $request['candidate_id'] ?? $request['target_version'] ?? 'v1',
                        'checksum' => $request['expected_checksum'] ?? str_repeat('a', 64),
                        'already_active' => false,
                    ],
                ], 200);
            },
        ]);

        $targets = [
            ['sector' => 'kependudukan', 'target' => 'population_cluster', 'algorithm' => 'K-Means'],
            ['sector' => 'kependudukan', 'target' => 'population_forecast', 'algorithm' => 'SARIMAX'],
            ['sector' => 'pendidikan', 'target' => 'education_indicator_rf', 'algorithm' => 'RandomForestRegressor'],
            ['sector' => 'kesehatan', 'target' => 'health_region_cluster', 'algorithm' => 'K-Means'],
            ['sector' => 'pertanian', 'target' => 'agriculture_region_cluster', 'algorithm' => 'K-Means'],
            ['sector' => 'kebencanaan', 'target' => 'disaster_risk_classification', 'algorithm' => 'RandomForestClassifier'],
        ];

        foreach ($targets as $item) {
            $sha = str_repeat('a', 64);
            $pipeline = $registry->get($item['sector'], $item['target']);
            $this->assertNotNull($pipeline);
            $this->assertSame($item['algorithm'], $pipeline['default_algorithm']);

            $mlService->activateByTarget(
                $item['sector'],
                $item['target'],
                'cand-123',
                $sha,
            );
            $mlService->rollbackByTarget(
                $item['sector'],
                $item['target'],
                'prev-122',
                $sha,
            );
        }

        $this->assertCount(12, $expectedUrls);
        foreach ($expectedUrls as $call) {
            $this->assertSame(str_repeat('a', 64), $call['body']['expected_checksum']);
        }
    }

    public function test_training_registry_rejects_invalid_sector_target_pairs_and_deprecated_legacy_targets(): void
    {
        $registry = app(MlPipelineRegistry::class);
        $validTargets = [
            'kependudukan' => ['population_cluster', 'population_forecast'],
            'pendidikan' => ['education_indicator_rf'],
            'pertanian' => ['agriculture_region_cluster'],
            'kesehatan' => ['health_region_cluster'],
            'kebencanaan' => ['disaster_risk_classification'],
        ];

        foreach ($validTargets as $sector => $targets) {
            foreach ($targets as $target) {
                $this->assertNotNull($registry->getTrainingPipeline($sector, $target));

                foreach (array_keys($validTargets) as $otherSector) {
                    if ($otherSector === $sector) {
                        continue;
                    }
                    $this->assertNull($registry->getTrainingPipeline($otherSector, $target));
                }
            }
        }

        foreach ([
            ['pendidikan', 'student_distribution_cluster'],
            ['kesehatan', 'health_risk_classification'],
            ['pertanian', 'agricultural_productivity'],
            ['kebencanaan', 'disaster_hotspot_clustering'],
        ] as [$sector, $target]) {
            $this->assertNotNull($registry->get($sector, $target));
            $this->assertNull($registry->getTrainingPipeline($sector, $target));
        }
    }

    public function test_c1_json_boolean_parity_and_integer_columns_for_health_and_disaster(): void
    {
        $token = $this->adminMlToken();

        // JSON with boolean in numeric column must fail validate() identically to normalizeRows()
        $boolJson = json_encode([
            ['kode_wilayah' => '1101', 'nama_wilayah' => 'Simeulue', 'jumlah_penduduk' => true, 'kepadatan_penduduk_per_km2' => 48, 'laju_pertumbuhan_penduduk_persen' => 1.5],
            ['kode_wilayah' => '1102', 'nama_wilayah' => 'Aceh Singkil', 'jumlah_penduduk' => 135684, 'kepadatan_penduduk_per_km2' => 62, 'laju_pertumbuhan_penduduk_persen' => 1.8],
            ['kode_wilayah' => '1171', 'nama_wilayah' => 'Banda Aceh', 'jumlah_penduduk' => 265019, 'kepadatan_penduduk_per_km2' => 4319, 'laju_pertumbuhan_penduduk_persen' => 1.1],
            ['kode_wilayah' => '1174', 'nama_wilayah' => 'Lhokseumawe', 'jumlah_penduduk' => 200403, 'kepadatan_penduduk_per_km2' => 1107, 'laju_pertumbuhan_penduduk_persen' => 1.5],
        ]);
        $boolUp = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'JSON Bool Parity C1',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('bool_parity.json', $boolJson),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->withToken($token)
            ->postJson('/api/v1/datasets/versions/'.$boolUp->json('data.version.id').'/validate')
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        // Kebencanaan integer_columns: "1.500" normalizes to int 1500, and kode_wilayah numeric JSON becomes string
        $disJson = json_encode([
            ['kode_wilayah' => 1101, 'latitude' => 5.55, 'longitude' => 95.32, 'tanggal_kejadian' => '2025-01-01', 'jenis_bencana' => 'Banjir', 'warga_terdampak' => '1.500'],
            ['kode_wilayah' => 1102, 'latitude' => 5.56, 'longitude' => 95.33, 'tanggal_kejadian' => '2025-01-02', 'jenis_bencana' => 'Banjir', 'warga_terdampak' => '250'],
            ['kode_wilayah' => 1103, 'latitude' => 5.57, 'longitude' => 95.34, 'tanggal_kejadian' => '2025-01-03', 'jenis_bencana' => 'Longsor', 'warga_terdampak' => ''],
            ['kode_wilayah' => 1104, 'latitude' => 5.58, 'longitude' => 95.35, 'tanggal_kejadian' => '2025-01-04', 'jenis_bencana' => 'Banjir', 'warga_terdampak' => '400'],
            ['kode_wilayah' => 1105, 'latitude' => 5.59, 'longitude' => 95.36, 'tanggal_kejadian' => '2025-01-05', 'jenis_bencana' => 'Banjir', 'warga_terdampak' => '100'],
        ]);
        $disUp = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kebencanaan',
            'target_slug' => 'disaster_hotspot_clustering',
            'title' => 'Kebencanaan Integer Parity C1',
            'period_year' => 2025,
            'file' => UploadedFile::fake()->createWithContent('dis_int.json', $disJson),
        ], ['Accept' => 'application/json'])->assertCreated();

        $disVerId = (int) $disUp->json('data.version.id');
        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$disVerId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');

        $disVer = DatasetVersion::query()->with('dataset')->findOrFail($disVerId);
        $disNorm = app(DatasetValidationService::class)->normalizeRowsForVersion($disVer, 'disaster_hotspot_clustering');
        $this->assertSame('1101', $disNorm['rows'][0]['kode_wilayah']);
        $this->assertSame(1500, $disNorm['rows'][0]['warga_terdampak']);
        $this->assertNull($disNorm['rows'][2]['warga_terdampak']);
    }

    public function test_c4_database_queue_worker_does_not_retry_permanent_422_error(): void
    {
        $token = $this->adminMlToken();
        $testId = (string) Str::uuid();
        $areaOffset = random_int(1, 10000);
        $csvRows = ['kode_wilayah,nama_wilayah,tahun,komoditas,luas_panen_ha,produktivitas'];
        for ($i = 0; $i < 10; $i++) {
            $csvRows[] = '11'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT).",Wil {$i},2024,Padi,".($areaOffset + $i * 10).',5.2';
        }
        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pertanian',
            'title' => 'Dataset Permanent 422 Queue C4',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('perm_422_c4.csv', implode("\n", $csvRows)),
        ], ['Accept' => 'application/json'])->assertCreated();
        $versionId = (int) $upload->json('data.version.id');

        $sector = MlSector::query()->where('slug', 'pertanian')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'agricultural_productivity')->firstOrFail();
        $model = MlModel::query()->create([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'pertanian',
            'target' => 'agricultural_productivity',
            'name' => "TEST_FIXTURE Pertanian Perm Fail Model {$testId}",
            'status' => 'registered',
        ]);
        $user = User::query()->where('role', 'admin_ml')->firstOrFail();
        $req = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $versionId,
            'requested_by' => $user->id,
            'status' => 'approved',
            'parameters' => ['target_column' => 'produktivitas'],
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        $job = MlTrainingJob::query()->create([
            'job_uuid' => $testId,
            'training_request_id' => $req->id,
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 0,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);

        Config::set('queue.default', 'database');
        Http::fake([
            'http://ml-service:8001/api/ml/pertanian/train-productivity' => Http::response([
                'detail' => 'Permintaan training pertanian ditolak permanen oleh validator ML.',
            ], 422),
        ]);

        RunSectorTrainingJob::dispatch($job->id)->onQueue('training');

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $job->refresh();
        $req->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertSame(1, (int) $job->attempt);
        $this->assertSame('failed', $req->status);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'training')->count());
        $this->assertGreaterThanOrEqual(1, DB::table('failed_jobs')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'training.failed', 'auditable_id' => $job->id]);
    }
}
