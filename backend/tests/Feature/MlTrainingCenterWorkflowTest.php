<?php

namespace Tests\Feature;

use App\Jobs\RunEducationPredictionJob;
use App\Jobs\RunPopulationPredictionJob;
use App\Jobs\RunSectorPredictionJob;
use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\User;
use App\Services\MlModelExecutionPolicy;
use App\Services\MlPipelineRegistry;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MlTrainingCenterWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian ML Training Center hanya berjalan pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Config::set('services.ml.max_concurrent_training_jobs', 2);
        Config::set('services.ml.enforce_maker_checker', false);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function uploadAndApprovePopulation2024(User $adminMl): DatasetVersion
    {
        $csv23 = implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Simeulue,98633,53.9,1.56',
            '1102,Aceh Singkil,135684,73.1,1.81',
            '1103,Aceh Selatan,240961,57.7,0.92',
            '1104,Aceh Tenggara,234955,56.3,1.27',
            '1105,Aceh Timur,449796,74.4,1.39',
            '1106,Aceh Tengah,232158,52.0,1.45',
            '1107,Aceh Barat,207690,71.0,1.11',
            '1108,Aceh Besar,437956,151.0,1.72',
            '1109,Pidie,451565,146.0,1.03',
            '1110,Bireuen,462831,244.0,1.18',
            '1111,Aceh Utara,631984,191.0,1.14',
            '1112,Aceh Barat Daya,157098,67.0,1.07',
            '1113,Gayo Lues,107665,19.0,1.62',
            '1114,Aceh Tamiang,312798,159.0,1.33',
            '1115,Nagan Raya,179115,50.0,1.24',
            '1116,Aceh Jaya,100756,26.0,1.48',
            '1117,Bener Meriah,178655,94.0,1.87',
            '1118,Pidie Jaya,168341,145.0,1.21',
            '1171,Banda Aceh,265111,4319.0,1.16',
            '1172,Sabang,43470,356.0,1.38',
            '1173,Langsa,194711,742.0,1.34',
            '1174,Lhokseumawe,200422,1107.0,1.54',
            '1175,Subulussalam,106954,71.0,2.28',
        ]);

        $up = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Data Kependudukan Konsolidasi 2024',
            'source' => 'BPS Provinsi Aceh (WebAPI var_id 573/55/600)',
            'period_year' => 2024,
            'region_scope' => 'Aceh (23 Kabupaten/Kota)',
            'file' => UploadedFile::fake()->createWithContent('kependudukan_cluster_2024.csv', $csv23),
        ])->assertStatus(201);

        $versionId = (int) $up->json('data.version.id');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertOk();
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$versionId}/approve", [
            'source_organization' => 'BPS Provinsi Aceh',
            'source_reference' => 'WebAPI BPS 2024',
            'license_basis' => 'Data publik agregat resmi BPS',
        ])->assertOk();

        return DatasetVersion::query()->findOrFail($versionId);
    }

    public function test_training_center_rbac_and_overview_contract(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $regularAdmin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);
        $user = User::factory()->create(['role' => 'user']);

        Http::fake([
            'ml-service:8001/ready' => Http::response(['status' => 'unavailable', 'targets' => []], 200),
        ]);

        $overviewBefore = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/training-center/overview')
            ->assertOk();
        foreach ([$regularAdmin, $operator, $user] as $nonMl) {
            $this->actingAs($nonMl, 'sanctum')->getJson('/api/v1/ml/training-center/overview')->assertForbidden();
            $this->actingAs($nonMl, 'sanctum')->getJson('/api/v1/ml/datasets/eligible')->assertForbidden();
            $this->actingAs($nonMl, 'sanctum')->getJson('/api/v1/ml/training-jobs')->assertForbidden();
            $this->actingAs($nonMl, 'sanctum')->getJson('/api/v1/ml/experiments/compare?target_slug=population_cluster')->assertForbidden();
        }

        $res = $this->actingAs($adminMl, 'sanctum')->getJson('/api/v1/ml/training-center/overview')->assertOk();
        $this->assertSame(6, $res->json('data.targets_total'));
        $this->assertSame($overviewBefore->json('data.targets_eligible'), $res->json('data.targets_eligible'));
        $this->assertSame($overviewBefore->json('data.models_active'), $res->json('data.models_active'));
    }

    public function test_kmeans_training_center_lifecycle_checksum_cancellation_and_comparison(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $version = $this->uploadAndApprovePopulation2024($adminMl);

        $capturedPopUuid = null;
        $popChecksum = str_repeat('a', 64);
        Http::fake([
            'ml-service:8001/ready' => Http::response(['status' => 'unavailable', 'targets' => []], 200),
            'ml-service:8001/api/ml/kependudukan/train' => function ($req) use (&$capturedPopUuid, $popChecksum) {
                $body = $req->data();
                $capturedPopUuid = (string) $body['job_uuid'];
                $pipelineVersion = (string) ($body['pipeline_version'] ?? '2.1.0');
                $featureSchema = array_values(array_filter((array) ($body['feature_schema'] ?? ['jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'])));

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $capturedPopUuid,
                        'sector' => 'kependudukan',
                        'training_job_id' => $body['training_job_id'] ?? null,
                        'status' => 'COMPLETED',
                        'target_code' => 'population_cluster',
                        'pipeline_version' => $pipelineVersion,
                        'artifact_path' => "artifacts/kependudukan/candidates/{$capturedPopUuid}.joblib",
                        'checksum' => $popChecksum,
                        'artifact_checksum' => $popChecksum,
                        'framework' => 'scikit-learn',
                        'parameters' => [
                            'n_clusters' => $body['n_clusters'] ?? 3,
                            'init' => $body['init'] ?? 'k-means++',
                            'random_state' => $body['random_state'] ?? 42,
                        ],
                        'metrics' => [
                            'inertia' => 14.25,
                            'silhouette_score' => 0.52,
                            'davies_bouldin_index' => 0.71,
                            'calinski_harabasz_score' => 28.4,
                            'mean_ari' => 0.94,
                        ],
                        'dataset_provenance' => [
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                        ],
                        'artifact_metadata' => [
                            'model_version' => $capturedPopUuid,
                            'sector' => 'kependudukan',
                            'target_code' => 'population_cluster',
                            'task_type' => 'clustering',
                            'algorithm' => 'K-Means',
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                            'training_job_id' => $body['training_job_id'] ?? null,
                            'request_id' => $body['request_id'] ?? null,
                            'pipeline_version' => $pipelineVersion,
                            'checksum' => $popChecksum,
                            'active' => false,
                            'feature_schema' => $featureSchema !== [] ? $featureSchema : ['jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'],
                            'dependency_versions' => ['python' => '3.14.10', 'scikit-learn' => '1.9.1'],
                        ],
                    ],
                ], 200);
            },
            'ml-service:8001/api/ml/kependudukan/verify*' => function () use (&$capturedPopUuid, $popChecksum) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $popChecksum,
                        'version' => $capturedPopUuid,
                    ],
                ], 200);
            },
            'ml-service:8001/api/ml/training/cancel/*' => Http::response([
                'status' => 'success',
                'data' => ['stage' => 'CANCEL_REQUESTED', 'cancel_requested' => true],
            ], 200),
        ]);

        // Eligible dataset endpoint exposes verified approved version
        $eligible = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/datasets/eligible?sector=kependudukan&target_slug=population_cluster')
            ->assertOk();
        $eligibleVersion = collect($eligible->json('data'))->firstWhere('id', $version->id);
        $this->assertNotNull($eligibleVersion);
        $this->assertSame($version->checksum, $eligibleVersion['checksum']);

        // Parameter security check: disabling StandardScaler blocked
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $version->id,
                'target_slug' => 'population_cluster',
                'parameters' => ['n_clusters' => 3, 'use_standard_scaler' => false],
            ])
            ->assertStatus(422);

        // Tampered file checksum rejected cleanly before training
        $originalChecksum = $version->checksum;
        $version->update(['checksum' => str_repeat('0', 64)]);
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $version->id,
                'target_slug' => 'population_cluster',
                'parameters' => ['n_clusters' => 3],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DATASET_CHECKSUM_MISMATCH');
        $version->update(['checksum' => $originalChecksum]);

        // Start training via auto_approve=true (runs sync queue cleanly in test env, creates candidate NEVER auto-activated)
        $start = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $version->id,
                'target_slug' => 'population_cluster',
                'algorithm' => 'K-Means',
                'reason' => 'Eksperimen K=4 Tahap Training Center',
                'auto_approve' => true,
                'parameters' => [
                    'n_clusters' => 4,
                    'init' => 'k-means++',
                    'n_init' => 50,
                    'max_iter' => 300,
                    'random_state' => 42,
                    'use_standard_scaler' => true,
                    'evaluate_k_candidates' => true,
                ],
            ])
            ->assertStatus(202);

        $jobId = (int) $start->json('data.jobs.0.id');
        $jobRes = $this->actingAs($adminMl, 'sanctum')->getJson("/api/v1/ml/training-jobs/{$jobId}")->assertOk();
        $this->assertSame('COMPLETED', $jobRes->json('data.lifecycle_status'));
        $candidateId = (int) $jobRes->json('data.candidate_model_version_id');
        $candidate = MlModelVersion::query()->findOrFail($candidateId);
        $this->assertFalse((bool) $candidate->is_active);
        $this->assertSame('candidate', $candidate->status);

        // Cancelling an already COMPLETED job fails cleanly
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/training-jobs/{$jobId}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', 'JOB_NOT_CANCELLABLE');

        // Queued job cancellation succeeds cleanly & records audit log
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();
        $model = MlModel::query()->where('target', 'population_cluster')->firstOrFail();
        $queuedJob = MlTrainingJob::query()->create([
            'job_uuid' => 'cccccccc-1111-4111-8111-111111111111',
            'training_request_id' => $start->json('data.id'),
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 0,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);

        $cancelRes = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/training-jobs/{$queuedJob->id}/cancel")
            ->assertOk();
        $this->assertSame('CANCELLED', $cancelRes->json('data.lifecycle_status'));
        $this->assertSame(1, AuditLog::query()->where('action', 'training.cancel')->where('auditable_id', $queuedJob->id)->count());

        // Cooperative cancel on RUNNING job marks CANCEL_REQUESTED and hits FastAPI cancel endpoint
        $runningJob = MlTrainingJob::query()->create([
            'job_uuid' => 'dddddddd-2222-4222-8222-222222222222',
            'training_request_id' => $start->json('data.id'),
            'status' => 'running',
            'queue_name' => 'training',
            'progress' => 45,
            'attempt' => 1,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
        ]);
        $coopRes = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/training-jobs/{$runningJob->id}/cancel")
            ->assertOk();
        $this->assertSame('CANCEL_REQUESTED', $coopRes->json('data.lifecycle_status'));

        // Experiment comparison returns comparable report
        $cmp = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/experiments/compare?target_slug=population_cluster')
            ->assertOk();
        $this->assertTrue($cmp->json('data.dataset_comparable'));
        $this->assertCount(1, $cmp->json('data.experiments'));

        // Cross-target experiment comparison rejected cleanly
        $otherTarget = MlTarget::query()->where('slug', 'education_indicator_rf')->firstOrFail();
        $otherModel = MlModel::query()->create([
            'sector_id' => $otherTarget->sector_id,
            'target_id' => $otherTarget->id,
            'task_type' => $otherTarget->task_type,
            'sector' => 'pendidikan',
            'target' => 'education_indicator_rf',
            'name' => 'Other RF Model',
            'status' => 'registered',
        ]);
        $otherVer = MlModelVersion::query()->create([
            'ml_model_id' => $otherModel->id,
            'sector_id' => $otherTarget->sector_id,
            'target_id' => $otherTarget->id,
            'task_type' => $otherTarget->task_type,
            'version' => '9.9.9-rf',
            'artifact_path' => 'artifacts/pendidikan/candidates/rf.joblib',
            'checksum' => str_repeat('f', 64),
            'status' => 'candidate',
            'is_active' => false,
        ]);
        $this->actingAs($adminMl, 'sanctum')
            ->getJson("/api/v1/ml/experiments/compare?target_slug=population_cluster&version_ids[]={$candidate->id}&version_ids[]={$otherVer->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INCOMPATIBLE_EXPERIMENT_COMPARISON');
    }

    public function test_model_governance_activation_guards_and_candidate_inference_isolation(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $operator = User::factory()->create(['role' => 'operator']);
        $adminBiasa = User::factory()->create(['role' => 'admin']);
        $userBiasa = User::factory()->create(['role' => 'user']);

        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'population_cluster')->firstOrFail();

        $dsVersionId = (int) $this->uploadAndApprovePopulation2024($adminMl)->id;

        $model = MlModel::query()->create([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'kependudukan',
            'target' => 'population_cluster',
            'name' => 'KMeans Kependudukan Governance',
            'status' => 'registered',
        ]);

        $priorActive = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersionId,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => '11111111-1111-4111-8111-111111111110',
            'artifact_path' => 'artifacts/kependudukan/candidates/11111111-1111-4111-8111-111111111110.joblib',
            'checksum' => str_repeat('a', 64),
            'framework' => 'scikit-learn',
            'metrics' => ['silhouette_score' => 0.35],
            'status' => 'retired',
            'is_active' => false,
        ]);

        $candWithoutMetrics = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersionId,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => '22222222-2222-4222-8222-222222222220',
            'artifact_path' => 'artifacts/kependudukan/candidates/22222222-2222-4222-8222-222222222220.joblib',
            'checksum' => str_repeat('b', 64),
            'framework' => 'scikit-learn',
            'metrics' => null,
            'status' => 'candidate',
            'is_active' => false,
        ]);

        // 1. Public prediction must reject when only candidate/retired exists (no is_active=true model)
        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/predictions', [
            'dataset_version_id' => $dsVersionId,
            'target_slug' => 'population_cluster',
            'rows' => [[
                'kode_wilayah' => '1171',
                'nama_wilayah' => 'Kota Banda Aceh',
                'jumlah_penduduk' => 265019,
                'kepadatan_penduduk_per_km2' => 4319,
                'laju_pertumbuhan_penduduk_persen' => 1.16,
            ]],
        ])->assertStatus(422)->assertJsonPath('code', 'ACTIVE_MODEL_NOT_FOUND');

        // 2. Direct batch prediction job against unapproved candidate must fail cleanly
        $candidatePredJob = MlPredictionJob::query()->create([
            'job_uuid' => 'eeeeeeee-3333-4333-8333-333333333333',
            'dataset_version_id' => $dsVersionId,
            'model_version_id' => $candWithoutMetrics->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'kependudukan',
            'period' => '2024',
            'status' => 'queued',
            'payload' => ['rows' => [[
                'kode_wilayah' => '1171',
                'nama_wilayah' => 'Kota Banda Aceh',
                'jumlah_penduduk' => 265019,
                'kepadatan_penduduk_per_km2' => 4319,
                'laju_pertumbuhan_penduduk_persen' => 1.16,
            ]]],
        ]);
        RunPopulationPredictionJob::dispatchSync($candidatePredJob->id);
        $this->assertSame('failed', $candidatePredJob->fresh()->status);

        // 3. RBAC blocks non-admin_ml roles on activation request & approval endpoints
        foreach ([$operator, $adminBiasa, $userBiasa] as $unauthorized) {
            $this->actingAs($unauthorized, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$candWithoutMetrics->id}/activate")
                ->assertForbidden();
        }

        // 4. Activation approval blocks candidate lacking evaluation metrics
        $actNoMetrics = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$candWithoutMetrics->id}/activate")
            ->assertStatus(202);
        $appIdNoMetrics = (int) $actNoMetrics->json('data.id');

        foreach ([$operator, $adminBiasa, $userBiasa] as $unauthorized) {
            $this->actingAs($unauthorized, 'sanctum')
                ->postJson("/api/v1/ml/model-approvals/{$appIdNoMetrics}/approve")
                ->assertForbidden();
            $this->actingAs($unauthorized, 'sanctum')
                ->postJson("/api/v1/ml/model-approvals/{$appIdNoMetrics}/reject", ['reason' => 'Unauthorized'])
                ->assertForbidden();
        }

        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$appIdNoMetrics}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'EVALUATION_MISSING');

        // 5. Reject workflow requires reason and rejects candidate permanently
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$appIdNoMetrics}/reject", [])
            ->assertStatus(422);
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$appIdNoMetrics}/reject", ['reason' => 'Belum memenuhi syarat metrik'])
            ->assertOk();
        $this->assertSame('rejected', $candWithoutMetrics->fresh()->status);
        $this->assertFalse((bool) $candWithoutMetrics->fresh()->is_active);
        $this->assertSame(1, AuditLog::query()->where('action', 'model.activation_reject')->where('auditable_id', $appIdNoMetrics)->count());

        // Rejected model cannot re-request activation
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$candWithoutMetrics->id}/activate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MODEL_NOT_CANDIDATE');

        // 6. Atomic activation guarantees only one active model per target and retires prior active version
        $activeForReplacement = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersionId,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => '33333333-3333-4333-8333-333333333329',
            'artifact_path' => 'artifacts/kependudukan/candidates/33333333-3333-4333-8333-333333333329.joblib',
            'checksum' => str_repeat('e', 64),
            'framework' => 'scikit-learn',
            'metrics' => ['silhouette_score' => 0.39, 'davies_bouldin_index' => 0.85],
            'status' => 'active',
            'is_active' => true,
        ]);
        $validCandidate = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersionId,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => '33333333-3333-4333-8333-333333333330',
            'artifact_path' => 'artifacts/kependudukan/candidates/33333333-3333-4333-8333-333333333330.joblib',
            'checksum' => str_repeat('c', 64),
            'framework' => 'scikit-learn',
            'metrics' => ['silhouette_score' => 0.4014, 'davies_bouldin_index' => 0.8375],
            'status' => 'candidate',
            'is_active' => false,
        ]);

        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/activate' => Http::response([
                'status' => 'success',
                'data' => ['candidate_id' => $validCandidate->version],
            ], 200),
        ]);

        $actValid = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$validCandidate->id}/activate")
            ->assertStatus(202);
        $appValidId = (int) $actValid->json('data.id');

        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$appValidId}/approve")
            ->assertOk();

        $this->assertTrue((bool) $validCandidate->fresh()->is_active);
        $this->assertSame('active', $validCandidate->fresh()->status);
        $this->assertFalse((bool) $activeForReplacement->fresh()->is_active);
        $this->assertSame('retired', $activeForReplacement->fresh()->status);
        $this->assertSame(1, MlModelVersion::query()->where('target_id', $target->id)->where('is_active', true)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'model.activate')->where('auditable_id', $validCandidate->id)->count());
    }

    public function test_trusted_proxy_ignores_spoofed_headers_by_default_and_honors_explicit_proxy_cidr(): void
    {
        $this->assertNull(config('trustedproxy.proxies'));

        // Default (unset TRUSTED_PROXIES): spoofed headers from public client must be ignored
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->withHeaders([
                'X-Forwarded-For' => '203.0.113.55',
                'X-Forwarded-Proto' => 'https',
            ])
            ->getJson('/up')
            ->assertOk();
        $this->assertSame('198.51.100.10', request()->ip());
        $this->assertFalse(request()->isSecure());

        // Configured explicit proxy CIDR: untrusted external IP still ignored, trusted proxy honored
        Config::set('trustedproxy.proxies', '172.19.0.0/16');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->withHeaders([
                'X-Forwarded-For' => '203.0.113.55',
                'X-Forwarded-Proto' => 'https',
            ])
            ->getJson('/up')
            ->assertOk();
        $this->assertSame('198.51.100.10', request()->ip());
        $this->assertFalse(request()->isSecure());

        $this->withServerVariables(['REMOTE_ADDR' => '172.19.0.5'])
            ->withHeaders([
                'X-Forwarded-For' => '203.0.113.55',
                'X-Forwarded-Proto' => 'https',
            ])
            ->getJson('/up')
            ->assertOk();
        $this->assertSame('203.0.113.55', request()->ip());
        $this->assertTrue(request()->isSecure());
    }

    public function test_maker_checker_enforces_two_distinct_admin_ml_users_when_enabled(): void
    {
        Config::set('services.ml.enforce_maker_checker', true);

        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'population_cluster')->firstOrFail();
        $dsVersion = $this->uploadAndApprovePopulation2024($maker);

        $model = MlModel::query()->create([
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'kependudukan',
            'target' => 'population_cluster',
            'name' => 'KMeans Maker Checker Test',
            'status' => 'registered',
        ]);

        $candidate = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => '44444444-4444-4444-8444-444444444440',
            'artifact_path' => 'artifacts/kependudukan/candidates/44444444-4444-4444-8444-444444444440.joblib',
            'checksum' => str_repeat('d', 64),
            'framework' => 'scikit-learn',
            'metrics' => ['silhouette_score' => 0.4014, 'davies_bouldin_index' => 0.8375],
            'status' => 'candidate',
            'is_active' => false,
        ]);

        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/activate' => Http::response([
                'status' => 'success',
                'data' => ['candidate_id' => $candidate->version],
            ], 200),
        ]);

        $req = $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$candidate->id}/activate")
            ->assertStatus(202);
        $approvalId = (int) $req->json('data.id');

        // Self-approval blocked cleanly while candidate stays inactive
        $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');
        $this->assertFalse((bool) $candidate->fresh()->is_active);

        // Second distinct admin_ml completes approval and activation
        $approve = $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
            ->assertOk();
        $this->assertSame($maker->id, (int) $approve->json('data.requested_by'));
        $this->assertSame($checker->id, (int) $approve->json('data.decided_by'));
        $this->assertTrue((bool) $candidate->fresh()->is_active);
    }

    public function test_pipeline_registry_and_unified_training_contract_for_canonical_targets(): void
    {
        $registry = app(MlPipelineRegistry::class);

        $canonicalSlugs = [
            ['kependudukan', 'population_cluster'],
            ['kependudukan', 'population_forecast'],
            ['pendidikan', 'education_indicator_rf'],
            ['pertanian', 'agriculture_region_cluster'],
            ['kesehatan', 'health_region_cluster'],
            ['kebencanaan', 'disaster_risk_classification'],
        ];

        foreach ($canonicalSlugs as [$sectorSlug, $targetSlug]) {
            $pipeline = $registry->get($sectorSlug, $targetSlug);
            $this->assertNotNull($pipeline, "Canonical pipeline {$sectorSlug}:{$targetSlug} harus terdaftar.");
            $this->assertSame('2.1.0', $pipeline['pipeline_version']);
            $this->assertIsArray($pipeline['feature_schema']);
        }

        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        $forecastCsv = implode("\n", [
            'kode_wilayah,nama_wilayah,tahun,jumlah_penduduk',
            '1171,Banda Aceh,2017,242000',
            '1171,Banda Aceh,2018,245500',
            '1171,Banda Aceh,2019,249100',
            '1171,Banda Aceh,2020,252890',
            '1171,Banda Aceh,2021,256400',
            '1171,Banda Aceh,2022,259800',
            '1171,Banda Aceh,2023,262450',
            '1171,Banda Aceh,2024,265111',
        ]);
        $upForecast = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_forecast',
            'title' => 'Deret Waktu Kependudukan 2017-2024',
            'source' => 'BPS Provinsi Aceh',
            'period_year' => 2024,
            'region_scope' => 'Kota Banda Aceh',
            'file' => UploadedFile::fake()->createWithContent('population_forecast_2017_2024.csv', $forecastCsv),
        ])->assertStatus(201);
        $dsVersionId = (int) $upForecast->json('data.version.id');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$dsVersionId}/validate")->assertOk();
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$dsVersionId}/approve", [
            'source_organization' => 'BPS Provinsi Aceh',
            'source_reference' => 'BPS Time Series 2017-2024',
            'license_basis' => 'Data publik agregat resmi BPS',
        ])->assertOk();
        $dsVersion = DatasetVersion::query()->findOrFail($dsVersionId);

        // Invalid SARIMAX trend & frequency rejected by Laravel MlPipelineRegistry validation
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $dsVersion->id,
                'target_slug' => 'population_forecast',
                'algorithm' => 'SARIMAX',
                'parameters' => [
                    'order' => [1, 1, 1],
                    'trend' => 'invalid_trend',
                    'frequency' => 'YS',
                ],
            ])
            ->assertStatus(422);

        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $dsVersion->id,
                'target_slug' => 'population_forecast',
                'algorithm' => 'SARIMAX',
                'parameters' => [
                    'order' => [1, 1, 1],
                    'trend' => 'ct',
                    'frequency' => 'QUARTERLY',
                ],
            ])
            ->assertStatus(422);

        // Valid SARIMAX training payload sends unified 7C contract fields and normalizes result cleanly
        $capturedPayload = null;
        $forecastChecksum = str_repeat('e', 64);
        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/train-forecast' => function ($request) use (&$capturedPayload, $forecastChecksum) {
                $capturedPayload = $request->data();
                $jobUuid = (string) $capturedPayload['job_uuid'];
                $pipelineVersion = (string) ($capturedPayload['pipeline_version'] ?? '2.1.0');
                $featureSchema = array_values(array_filter((array) ($capturedPayload['feature_schema'] ?? ['tahun', 'jumlah_penduduk'])));

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $jobUuid,
                        'sector' => 'kependudukan',
                        'training_job_id' => $capturedPayload['training_job_id'] ?? null,
                        'artifact_path' => "artifacts/kependudukan_forecast/candidates/{$jobUuid}.joblib",
                        'metadata_path' => "artifacts/kependudukan_forecast/candidates/{$jobUuid}.json",
                        'checksum' => $forecastChecksum,
                        'artifact_checksum' => $forecastChecksum,
                        'framework' => 'statsmodels',
                        'target_code' => 'population_forecast',
                        'pipeline_version' => $pipelineVersion,
                        'status' => 'COMPLETED',
                        'parameters' => [
                            'order' => $capturedPayload['order'] ?? [1, 1, 1],
                            'trend' => $capturedPayload['trend'] ?? 'ct',
                            'frequency' => $capturedPayload['frequency'] ?? 'YS',
                            'forecast_horizon' => $capturedPayload['forecast_horizon'] ?? 3,
                        ],
                        'metrics' => [
                            'mae' => 1120.5,
                            'rmse' => 1450.2,
                            'mape' => 1.85,
                            'validation_method' => 'walk_forward',
                        ],
                        'diagnostics' => [
                            'validation_method' => 'walk_forward',
                            'sarimax_trend' => 'ct',
                            'sarimax_frequency' => 'YS',
                        ],
                        'dataset_provenance' => [
                            'dataset_id' => $capturedPayload['dataset_id'] ?? null,
                            'dataset_version_id' => $capturedPayload['dataset_version_id'] ?? null,
                            'dataset_checksum' => $capturedPayload['dataset_checksum'] ?? null,
                        ],
                        'artifact_metadata' => [
                            'model_version' => $jobUuid,
                            'sector' => 'kependudukan',
                            'target_code' => 'population_forecast',
                            'task_type' => 'forecasting',
                            'algorithm' => 'SARIMAX',
                            'dataset_id' => $capturedPayload['dataset_id'] ?? null,
                            'dataset_version_id' => $capturedPayload['dataset_version_id'] ?? null,
                            'dataset_checksum' => $capturedPayload['dataset_checksum'] ?? null,
                            'training_job_id' => $capturedPayload['training_job_id'] ?? null,
                            'request_id' => $capturedPayload['request_id'] ?? null,
                            'pipeline_version' => $pipelineVersion,
                            'checksum' => $forecastChecksum,
                            'active' => false,
                            'feature_schema' => $featureSchema !== [] ? $featureSchema : ['tahun', 'jumlah_penduduk'],
                            'dependency_versions' => ['python' => '3.14.10', 'statsmodels' => '0.14.6'],
                        ],
                        'warnings' => [],
                        'execution_duration' => 42.7,
                        'training_duration_ms' => 42.7,
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/kependudukan/verify-forecast*' => function () use (&$capturedPayload, $forecastChecksum) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $forecastChecksum,
                        'version' => $capturedPayload['job_uuid'] ?? null,
                    ],
                ], 200);
            },
        ]);

        $resp = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $dsVersion->id,
                'target_slug' => 'population_forecast',
                'algorithm' => 'SARIMAX',
                'reason' => 'SARIMAX unified contract test',
                'auto_approve' => true,
                'parameters' => [
                    'order' => [1, 1, 1],
                    'seasonal_order' => [0, 0, 0, 0],
                    'trend' => 'ct',
                    'frequency' => 'YS',
                    'forecast_horizon' => 3,
                    'validation_method' => 'walk_forward',
                ],
            ])
            ->assertStatus(202);

        $this->assertNotNull($capturedPayload);
        $this->assertSame('population_forecast', $capturedPayload['target_code']);
        $this->assertSame('2.1.0', $capturedPayload['pipeline_version']);
        $this->assertSame($dsVersion->dataset_id, $capturedPayload['dataset_id']);
        $this->assertSame($dsVersion->id, $capturedPayload['dataset_version_id']);
        $this->assertSame($dsVersion->checksum, $capturedPayload['dataset_checksum']);
        $this->assertSame($adminMl->id, $capturedPayload['requested_by']);
        $this->assertArrayHasKey('training_job_id', $capturedPayload);
        $this->assertArrayHasKey('request_id', $capturedPayload);
        $this->assertSame('ct', $capturedPayload['trend']);
        $this->assertSame('YS', $capturedPayload['frequency']);

        $jobId = (int) $resp->json('data.jobs.0.id');
        $job = MlTrainingJob::query()->findOrFail($jobId);
        $this->assertSame('population_forecast', $job->result['target_code']);
        $this->assertSame('2.1.0', $job->result['pipeline_version']);
        $this->assertSame('COMPLETED', $job->result['status']);
        $this->assertSame($dsVersion->checksum, $job->result['dataset_provenance']['dataset_checksum']);
    }

    public function test_prediction_execution_policy_blocks_candidate_and_rejected_versions_on_all_jobs(): void
    {
        $policy = app(MlModelExecutionPolicy::class);
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $dsVersionId = (int) $this->uploadAndApprovePopulation2024($adminMl)->id;

        $eduSector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $eduLegacyTarget = MlTarget::query()->where('sector_id', $eduSector->id)->where('slug', 'student_distribution_cluster')->firstOrFail();
        $agriSector = MlSector::query()->where('slug', 'pertanian')->firstOrFail();
        $agriTarget = MlTarget::query()->where('sector_id', $agriSector->id)->where('slug', 'agriculture_region_cluster')->firstOrFail();

        $eduModel = MlModel::query()->create([
            'sector_id' => $eduSector->id,
            'target_id' => $eduLegacyTarget->id,
            'task_type' => $eduLegacyTarget->task_type,
            'sector' => 'pendidikan',
            'target' => 'student_distribution_cluster',
            'name' => 'Pendidikan Policy Model',
            'status' => 'registered',
        ]);
        $eduRejected = MlModelVersion::query()->create([
            'ml_model_id' => $eduModel->id,
            'dataset_version_id' => $dsVersionId,
            'sector_id' => $eduSector->id,
            'target_id' => $eduLegacyTarget->id,
            'task_type' => $eduLegacyTarget->task_type,
            'version' => '55555555-5555-4555-8555-555555555551',
            'artifact_path' => 'artifacts/pendidikan/candidates/55555555-5555-4555-8555-555555555551.joblib',
            'checksum' => str_repeat('a', 64),
            'framework' => 'scikit-learn',
            'status' => 'rejected',
            'is_active' => false,
        ]);

        $agriModel = MlModel::query()->create([
            'sector_id' => $agriSector->id,
            'target_id' => $agriTarget->id,
            'task_type' => $agriTarget->task_type,
            'sector' => 'pertanian',
            'target' => 'agriculture_region_cluster',
            'name' => 'Pertanian Policy Model',
            'status' => 'registered',
        ]);
        $agriCandidate = MlModelVersion::query()->create([
            'ml_model_id' => $agriModel->id,
            'dataset_version_id' => $dsVersionId,
            'sector_id' => $agriSector->id,
            'target_id' => $agriTarget->id,
            'task_type' => $agriTarget->task_type,
            'version' => '66666666-6666-4666-8666-666666666661',
            'artifact_path' => 'artifacts/pertanian/candidates/66666666-6666-4666-8666-666666666661.joblib',
            'checksum' => str_repeat('b', 64),
            'framework' => 'scikit-learn',
            'status' => 'candidate',
            'is_active' => false,
        ]);
        $agriActive = MlModelVersion::query()->create([
            'ml_model_id' => $agriModel->id,
            'dataset_version_id' => $dsVersionId,
            'sector_id' => $agriSector->id,
            'target_id' => $agriTarget->id,
            'task_type' => $agriTarget->task_type,
            'version' => '77777777-7777-4777-8777-777777777771',
            'artifact_path' => 'artifacts/pertanian/candidates/77777777-7777-4777-8777-777777777771.joblib',
            'checksum' => str_repeat('c', 64),
            'framework' => 'scikit-learn',
            'status' => 'active',
            'is_active' => true,
        ]);

        Http::fake();

        // Direct policy assertion blocks candidate, rejected, and wrong sector/target
        foreach ([$eduRejected, $agriCandidate] as $blockedVersion) {
            try {
                $policy->assertExecutableForPrediction($blockedVersion);
                $this->fail("Policy seharusnya menolak status {$blockedVersion->status}.");
            } catch (\RuntimeException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }
        $this->assertSame($agriActive->id, $policy->assertExecutableForPrediction($agriActive, $agriSector->id, $agriTarget->id)->id);

        // RunEducationPredictionJob blocks rejected version without hitting FastAPI
        $eduPredJob = MlPredictionJob::query()->create([
            'job_uuid' => '88888888-8888-4888-8888-888888888881',
            'dataset_version_id' => $dsVersionId,
            'model_version_id' => $eduRejected->id,
            'sector_id' => $eduSector->id,
            'target_id' => $eduLegacyTarget->id,
            'task_type' => $eduLegacyTarget->task_type,
            'sector' => 'pendidikan',
            'period' => '2024',
            'status' => 'queued',
            'payload' => ['rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Banda Aceh']]],
        ]);
        RunEducationPredictionJob::dispatchSync($eduPredJob->id);
        $this->assertSame('failed', $eduPredJob->fresh()->status);

        // RunSectorPredictionJob blocks candidate version without hitting FastAPI
        $sectorPredJob = MlPredictionJob::query()->create([
            'job_uuid' => '99999999-9999-4999-8999-999999999991',
            'dataset_version_id' => $dsVersionId,
            'model_version_id' => $agriCandidate->id,
            'sector_id' => $agriSector->id,
            'target_id' => $agriTarget->id,
            'task_type' => $agriTarget->task_type,
            'sector' => 'pertanian',
            'period' => '2024',
            'status' => 'queued',
            'payload' => ['rows' => [['kode_wilayah' => '1171', 'luas_panen_ha' => 1000, 'produksi_ton' => 4500]]],
        ]);
        RunSectorPredictionJob::dispatchSync($sectorPredJob->id);
        $this->assertSame('failed', $sectorPredJob->fresh()->status);

        Http::assertNothingSent();
    }

    public function test_negative_training_request_blocks_unapproved_dataset_and_unauthorized_roles(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $regularUser = User::factory()->create(['role' => 'user']);
        $regularAdmin = User::factory()->create(['role' => 'admin']);

        $validPopulationCsv = implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Simeulue,98633,53.9,1.56',
            '1102,Aceh Singkil,135684,73.1,1.81',
            '1103,Aceh Selatan,240961,57.7,0.92',
            '1104,Aceh Tenggara,234955,56.3,1.27',
            '1105,Aceh Timur,449796,74.4,1.39',
            '1171,Banda Aceh,265111,4319.0,1.16',
        ]);
        $up = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Draft Unapproved Dataset',
            'source' => 'BPS Provinsi Aceh',
            'period_year' => 2024,
            'region_scope' => 'Aceh',
            'file' => UploadedFile::fake()->createWithContent('unapproved_pop.csv', $validPopulationCsv),
        ])->assertStatus(201);
        $unapprovedVersionId = (int) $up->json('data.version.id');

        // Uploaded but not validated yet -> blocked with DATASET_NOT_VALIDATED
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $unapprovedVersionId,
                'target_slug' => 'population_cluster',
                'parameters' => ['n_clusters' => 3],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DATASET_NOT_VALIDATED');

        // Validated but not approved yet -> blocked with DATASET_NOT_APPROVED
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$unapprovedVersionId}/validate")->assertOk();
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $unapprovedVersionId,
                'target_slug' => 'population_cluster',
                'parameters' => ['n_clusters' => 3],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DATASET_NOT_APPROVED');

        foreach ([$regularUser, $regularAdmin] as $nonAdminMl) {
            $this->actingAs($nonAdminMl, 'sanctum')
                ->postJson('/api/v1/ml/training-requests', [
                    'dataset_version_id' => $unapprovedVersionId,
                    'target_slug' => 'population_cluster',
                    'parameters' => ['n_clusters' => 3],
                ])
                ->assertForbidden();
        }
    }
}
