<?php

namespace Tests\Feature;

use App\Jobs\RunPopulationPredictionJob;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminMlWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Config::set('services.ml.timeout', 30);
        Http::preventStrayRequests();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::beginTransaction();
        } else {
            $this->createGovernanceTables();
        }
        (new MlSectorSeeder)->run();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function createGovernanceTables(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role', 20)->default('user');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('ml_sectors', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 50)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 30)->default('not_ready');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sector_id');
            $table->string('slug', 100);
            $table->string('name');
            $table->string('task_type', 40);
            $table->string('target_type', 40)->nullable();
            $table->string('unit', 40)->nullable();
            $table->string('period_scope', 100)->nullable();
            $table->string('region_scope', 100)->nullable();
            $table->json('data_requirements')->nullable();
            $table->json('algorithms')->nullable();
            $table->json('metrics')->nullable();
            $table->json('limitations')->nullable();
            $table->json('metadata')->nullable();
            $table->string('status', 30)->default('not_ready');
            $table->timestamps();
        });

        Schema::create('datasets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('category', 50);
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->string('title');
            $table->string('source')->nullable();
            $table->smallInteger('period_year')->nullable();
            $table->string('region_scope')->nullable();
            $table->string('status', 30)->default('draft');
            $table->string('original_name');
            $table->string('format', 20);
            $table->string('disk', 30)->default('private');
            $table->string('stored_path');
            $table->unsignedBigInteger('size_bytes');
            $table->string('checksum', 64)->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('dataset_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dataset_id');
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->unsignedInteger('version_number');
            $table->string('original_name');
            $table->string('format', 20);
            $table->string('disk', 30)->default('private');
            $table->string('stored_path');
            $table->unsignedBigInteger('size_bytes');
            $table->string('checksum', 64);
            $table->unsignedBigInteger('row_count')->nullable();
            $table->string('status', 30)->default('uploaded');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('dataset_validation_results', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dataset_version_id');
            $table->string('validator', 50)->default('configurable');
            $table->string('status', 30);
            $table->unsignedBigInteger('checked_rows')->default(0);
            $table->unsignedBigInteger('valid_rows')->default(0);
            $table->unsignedBigInteger('invalid_rows')->default(0);
            $table->json('column_report')->nullable();
            $table->json('anomalies')->nullable();
            $table->json('recommendations')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('dataset_imports', function (Blueprint $table) {
            $table->id();
            $table->uuid('transaction_id')->unique();
            $table->unsignedBigInteger('dataset_version_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('target_table', 100);
            $table->string('import_type', 30)->default('replace');
            $table->string('status', 30)->default('queued');
            $table->unsignedBigInteger('rows_read')->default(0);
            $table->unsignedBigInteger('rows_imported')->default(0);
            $table->unsignedBigInteger('rows_skipped')->default(0);
            $table->unsignedBigInteger('rows_failed')->default(0);
            $table->json('error_summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('population_cluster_results', function (Blueprint $table) {
            $table->id();
            $table->string('kode_wilayah', 20);
            $table->string('nama_wilayah');
            $table->smallInteger('tahun');
            $table->unsignedBigInteger('jumlah_penduduk');
            $table->double('kepadatan_penduduk_per_km2');
            $table->double('laju_pertumbuhan_penduduk_persen');
            $table->unsignedSmallInteger('cluster_id');
            $table->string('sumber')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_models', function (Blueprint $table) {
            $table->id();
            $table->string('sector', 50);
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->string('name');
            $table->string('target');
            $table->string('status', 30)->default('registered');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_model_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ml_model_id');
            $table->unsignedBigInteger('dataset_version_id')->nullable();
            $table->unsignedBigInteger('training_job_id')->nullable();
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->string('version', 100);
            $table->string('disk', 30)->default('private');
            $table->string('artifact_path');
            $table->string('checksum', 64);
            $table->string('framework', 50)->nullable();
            $table->string('pipeline_version', 30)->nullable();
            $table->string('algorithm', 80)->nullable();
            $table->json('parameters')->nullable();
            $table->json('metrics')->nullable();
            $table->string('evaluation_status', 30)->nullable();
            $table->json('evaluation_report')->nullable();
            $table->timestamp('evaluated_at')->nullable();
            $table->unsignedBigInteger('evaluated_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('status', 30)->default('candidate');
            $table->boolean('is_active')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('activated_by')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->unsignedBigInteger('deactivated_by')->nullable();
            $table->text('deactivation_reason')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->unsignedBigInteger('superseded_by_version_id')->nullable();
            $table->json('provenance')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_training_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ml_model_id');
            $table->unsignedBigInteger('dataset_version_id')->nullable();
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->unsignedBigInteger('requested_by');
            $table->string('status', 30)->default('pending');
            $table->text('reason')->nullable();
            $table->json('parameters')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_training_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('job_uuid')->unique();
            $table->unsignedBigInteger('training_request_id');
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->unsignedBigInteger('candidate_model_version_id')->nullable();
            $table->string('status', 30)->default('queued');
            $table->string('queue_name', 100)->nullable();
            $table->unsignedSmallInteger('progress')->default(0);
            $table->unsignedInteger('attempt')->default(0);
            $table->json('payload')->nullable();
            $table->json('result')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_prediction_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('job_uuid')->unique();
            $table->unsignedBigInteger('dataset_import_id')->nullable();
            $table->unsignedBigInteger('dataset_version_id');
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->unsignedBigInteger('model_version_id')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('sector', 50);
            $table->string('period', 30)->nullable();
            $table->string('status', 30)->default('queued');
            $table->string('queue_name', 100)->nullable();
            $table->unsignedSmallInteger('progress')->default(0);
            $table->unsignedInteger('attempt')->default(0);
            $table->json('payload')->nullable();
            $table->json('result')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_predictions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('prediction_job_id');
            $table->unsignedBigInteger('dataset_version_id')->nullable();
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->unsignedBigInteger('model_version_id')->nullable();
            $table->string('region_code', 20)->nullable();
            $table->string('region_name')->nullable();
            $table->string('period', 30)->nullable();
            $table->string('prediction_type', 100);
            $table->json('output');
            $table->timestamps();
        });

        Schema::create('ml_model_approvals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('model_version_id');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->string('action', 30);
            $table->string('status', 30)->default('pending');
            $table->text('reason')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 100);
            $table->string('auditable_type', 200);
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->json('changes')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
    }

    private function adminMlToken(): string
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => 'admin_ml'])->save();

        return $user->createToken('admin-ml')->plainTextToken;
    }

    public function test_empty_dataset_upload_and_header_only_csv_fail_validation_and_import(): void
    {
        $token = $this->adminMlToken();

        $emptyFile = UploadedFile::fake()->createWithContent('empty.csv', '');
        $this->withToken($token)
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'title' => 'Empty File',
                'file' => $emptyFile,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $headerOnlyCsv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n";
        $headerOnlyFile = UploadedFile::fake()->createWithContent('header_only.csv', $headerOnlyCsv);

        $upload = $this->withToken($token)
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'title' => 'Header Only',
                'file' => $headerOnlyFile,
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $datasetId = $upload->json('data.dataset.id');
        $versionId = $upload->json('data.version.id');

        $validation = $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.checked_rows', 0);

        $this->assertSame('empty_dataset', $validation->json('data.anomalies.0.type'));

        $this->withToken($token)
            ->postJson("/api/v1/datasets/{$datasetId}/versions/{$versionId}/import")
            ->assertStatus(422);
    }

    public function test_prediction_rejects_empty_or_missing_rows_payload(): void
    {
        $token = $this->adminMlToken();
        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            ."1101,Kabupaten Simeulue,98633,48,1.56\n"
            ."1102,Kabupaten Aceh Singkil,135684,62,1.81\n"
            ."1171,Kota Banda Aceh,265019,4319,1.16\n"
            ."1174,Kota Lhokseumawe,200403,1107,1.54\n";

        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Kependudukan 2024',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('pop.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $versionId = $upload->json('data.version.id');
        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');

        $this->withToken($token)
            ->postJson('/api/v1/ml/predictions', [
                'dataset_version_id' => $versionId,
            ])
            ->assertStatus(422);

        $this->withToken($token)
            ->postJson('/api/v1/ml/predictions', [
                'dataset_version_id' => $versionId,
                'rows' => [],
            ])
            ->assertStatus(422);
    }

    public function test_full_governance_lifecycle_and_job_version_isolation(): void
    {
        $candidateChecksum = str_repeat('a', 64);
        $baselineChecksum = str_repeat('b', 64);

        Http::fake([
            'http://ml-service:8001/ready' => Http::response([
                'status' => 'degraded',
                'models' => ['kependudukan' => 'available'],
                'targets' => ['population_cluster' => 'available'],
                'target_capabilities' => [
                    'population_cluster' => [
                        'training' => true,
                        'dependency_available' => true,
                        'inference' => true,
                    ],
                ],
            ], 200),
            'http://ml-service:8001/api/ml/kependudukan/train' => function (ClientRequest $request) use ($candidateChecksum) {
                $body = $request->data();
                $jobUuid = (string) ($body['job_uuid'] ?? 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
                $pipelineVersion = (string) ($body['pipeline_version'] ?? '2.1.0');
                $featureSchema = array_values(array_filter((array) ($body['feature_schema'] ?? [
                    'jumlah_penduduk',
                    'kepadatan_penduduk_per_km2',
                    'laju_pertumbuhan_penduduk_persen',
                ])));

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'sector' => 'kependudukan',
                        'target' => 'population_cluster',
                        'target_code' => 'population_cluster',
                        'algorithm' => 'K-Means',
                        'task_type' => 'clustering',
                        'status' => 'COMPLETED',
                        'candidate_id' => $jobUuid,
                        'training_job_id' => $body['training_job_id'] ?? null,
                        'pipeline_version' => $pipelineVersion,
                        'artifact_path' => "artifacts/kependudukan/candidates/{$jobUuid}.joblib",
                        'checksum' => $candidateChecksum,
                        'artifact_checksum' => $candidateChecksum,
                        'framework' => 'scikit-learn',
                        'parameters' => ['n_clusters' => 3],
                        'metrics' => [
                            'silhouette_score' => 0.42,
                            'davies_bouldin_index' => 0.78,
                            'calinski_harabasz_score' => 24.5,
                            'inertia' => 14.5,
                            'mean_ari' => 0.91,
                            'cluster_sizes' => [0 => 2, 1 => 1, 2 => 1],
                        ],
                        'dataset_provenance' => [
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                        ],
                        'artifact_metadata' => [
                            'model_version' => $jobUuid,
                            'sector' => 'kependudukan',
                            'target' => 'population_cluster',
                            'target_code' => 'population_cluster',
                            'task_type' => 'clustering',
                            'algorithm' => 'K-Means',
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                            'training_job_id' => $body['training_job_id'] ?? null,
                            'request_id' => $body['request_id'] ?? null,
                            'pipeline_version' => $pipelineVersion,
                            'checksum' => $candidateChecksum,
                            'active' => false,
                            'feature_schema' => $featureSchema,
                            'dependency_versions' => ['python' => '3.11.18', 'scikit-learn' => '1.5.2'],
                        ],
                        'warnings' => [],
                        'errors' => [],
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/kependudukan/verify' => function (ClientRequest $request) use ($candidateChecksum) {
                $body = $request->data();
                $candidateId = (string) ($body['candidate_id'] ?? '');
                $expected = (string) ($body['expected_checksum'] ?? $candidateChecksum);

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $candidateId,
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $expected,
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/kependudukan/activate' => function (ClientRequest $request) use ($candidateChecksum) {
                $body = $request->data();
                $candidateId = (string) ($body['candidate_id'] ?? '');

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $candidateId,
                        'active_version' => $candidateId,
                        'checksum' => $candidateChecksum,
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/kependudukan/rollback' => Http::response([
                'status' => 'success',
                'data' => [
                    'active_model' => 'artifacts/kependudukan/kmeans_kependudukan_bps_2024.joblib',
                    'active_version' => '2.0.0-bps-2024',
                    'checksum' => $baselineChecksum,
                ],
            ], 200),
            'http://ml-service:8001/api/ml/kependudukan/cluster-by-version' => Http::response([
                'status' => 'success',
                'data' => [
                    'cluster_id' => 1,
                    'cluster_name' => 'Kelompok 2',
                    'centroid_distance' => 0.1234,
                ],
            ], 200),
        ]);

        $maker = User::factory()->create();
        $maker->forceFill(['role' => 'admin_ml'])->save();
        $token = $maker->createToken('admin-ml-maker')->plainTextToken;
        $checker = User::factory()->create();
        $checker->forceFill(['role' => 'admin_ml'])->save();
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'population_cluster')->firstOrFail();

        $model = MlModel::query()->create([
            'sector' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'name' => 'KMeans Kependudukan',
            'target' => 'population_cluster',
            'status' => 'active',
        ]);

        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            ."1101,Kabupaten Simeulue,98633,48,1.56\n"
            ."1102,Kabupaten Aceh Singkil,135684,62,1.81\n"
            ."1171,Kota Banda Aceh,265019,4319,0.00\n"
            ."1174,Kota Lhokseumawe,200403,1107,-0.25\n";

        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Kependudukan Uji',
            'source' => 'BPS Provinsi Aceh',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('pop_valid.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $datasetId = $upload->json('data.dataset.id');
        $versionId = $upload->json('data.version.id');

        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');

        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/approve")
            ->assertOk();

        $v1 = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $versionId,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => '2.0.0-bps-2024',
            'artifact_path' => 'artifacts/kependudukan/kmeans_kependudukan_bps_2024.joblib',
            'checksum' => str_repeat('b', 64),
            'framework' => 'scikit-learn',
            'metrics' => ['silhouette_score' => 0.4014, 'davies_bouldin_index' => 0.8375],
            'status' => 'active',
            'is_active' => true,
        ]);

        // Create a prediction job tied to v1 BEFORE v2 is activated
        $job = MlPredictionJob::query()->create([
            'job_uuid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
            'dataset_version_id' => $versionId,
            'model_version_id' => $v1->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'kependudukan',
            'period' => '2024',
            'status' => 'queued',
            'payload' => [
                'rows' => [[
                    'kode_wilayah' => '1174',
                    'nama_wilayah' => 'Kota Lhokseumawe',
                    'jumlah_penduduk' => 200403,
                    'kepadatan_penduduk_per_km2' => 1107,
                    'laju_pertumbuhan_penduduk_persen' => -0.25,
                ]],
            ],
        ]);

        // Training -> approval -> candidate -> activation approval -> v2 active (v1 retired)
        $trainingReq = $this->withToken($token)
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
                'reason' => 'Uji training',
            ])
            ->assertStatus(202);

        $reqId = $trainingReq->json('data.id');
        $approveTraining = $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/training-requests/{$reqId}/approve")
            ->assertOk();

        $candidateId = $approveTraining->json('data.jobs.0.candidate_model_version_id');
        $this->assertNotNull($candidateId);

        $actReq = $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$candidateId}/activate")
            ->assertStatus(202);

        $approvalId = $actReq->json('data.id');
        $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
            ->assertOk();

        $v1->refresh();
        $this->assertFalse($v1->is_active);
        $this->assertSame('retired', $v1->status);

        // Retired model cannot execute inference directly under 7C-2 strict execution policy
        RunPopulationPredictionJob::dispatchSync($job->id);
        $this->assertDatabaseHas('ml_prediction_jobs', [
            'id' => $job->id,
            'status' => 'failed',
            'model_version_id' => $v1->id,
        ]);

        // Governed rollback restores v1 atomically through pending approval
        $rollbackReq = $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/ml/models/{$model->id}/rollback", [
                'reason' => 'Restore verified BPS 2024 baseline',
            ])
            ->assertStatus(202);
        $this->actingAs($checker, 'sanctum')
            ->postJson('/api/v1/ml/model-approvals/'.$rollbackReq->json('data.id').'/approve')
            ->assertOk()
            ->assertJsonPath('data.model_version.id', $v1->id)
            ->assertJsonPath('data.model_version.is_active', true);

        // After governed rollback re-activates v1, prediction completes safely
        $job2 = MlPredictionJob::query()->create([
            'job_uuid' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
            'dataset_version_id' => $versionId,
            'model_version_id' => $v1->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'kependudukan',
            'period' => '2024',
            'status' => 'queued',
            'payload' => $job->payload,
        ]);
        RunPopulationPredictionJob::dispatchSync($job2->id);
        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === 'http://ml-service:8001/api/ml/kependudukan/cluster-by-version'
                && $request['candidate_id'] === '2.0.0-bps-2024';
        });
        $this->assertDatabaseHas('ml_prediction_jobs', [
            'id' => $job2->id,
            'status' => 'completed',
            'model_version_id' => $v1->id,
        ]);

        // Import works and records audit log
        $this->withToken($token)
            ->postJson("/api/v1/datasets/{$datasetId}/versions/{$versionId}/import")
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseHas('audit_logs', ['action' => 'model.rollback']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dataset.import']);
    }
}
