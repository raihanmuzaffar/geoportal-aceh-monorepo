<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\User;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminDashboardMlMonitoringTest extends TestCase
{
    private User $adminUser;

    private User $adminMlUser;

    private User $operatorUser;

    private User $analisUser;

    private User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian integrasi dashboard monitoring ML memerlukan PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');

        $this->adminUser = $this->createUserWithRole('admin', 'admin-dash@geoportal.local');
        $this->adminMlUser = $this->createUserWithRole('admin_ml', 'ml-dash@geoportal.local');
        $this->operatorUser = $this->createUserWithRole('operator', 'op-dash@geoportal.local');
        $this->analisUser = $this->createUserWithRole('analis', 'analis-dash@geoportal.local');
        $this->regularUser = $this->createUserWithRole('user', 'user-dash@geoportal.local');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function createUserWithRole(string $role, string $email): User
    {
        $user = User::query()->create([
            'name' => strtoupper($role).' Dash User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
        ]);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * @return array{sector: MlSector, target: MlTarget, dataset: Dataset, datasetVersion: DatasetVersion, model: MlModel, trainingRequest: MlTrainingRequest}
     */
    private function seedSectorBaseFixtures(string $sectorSlug, string $targetSlug, string $dsVersionStatus = 'approved'): array
    {
        $sector = MlSector::query()->where('slug', $sectorSlug)->firstOrFail();
        $target = MlTarget::query()->where('slug', $targetSlug)->firstOrFail();
        $dsChecksum = hash('sha256', "ds-{$targetSlug}-".Str::uuid());

        $dataset = Dataset::query()->create([
            'uploaded_by' => $this->adminMlUser->id,
            'title' => "Dataset {$targetSlug}",
            'category' => $sectorSlug,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'source' => 'BPS Aceh',
            'status' => $dsVersionStatus === 'approved' ? 'approved' : 'draft',
            'original_name' => 'data.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => "datasets/{$sectorSlug}/data.csv",
            'size_bytes' => 1024,
            'checksum' => $dsChecksum,
        ]);

        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version_number' => 1,
            'original_name' => 'data.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => "datasets/{$sectorSlug}/data.csv",
            'size_bytes' => 1024,
            'checksum' => $dsChecksum,
            'row_count' => 23,
            'status' => $dsVersionStatus,
            'metadata' => [
                'approval_status' => $dsVersionStatus === 'approved' ? 'approved' : 'pending',
                'approved_by' => $this->adminMlUser->id,
                'source_verification' => ['status' => 'verified', 'verified_by' => $this->adminMlUser->id],
                'data_quality_report' => ['status' => 'passed', 'checked_rows' => 23, 'pii_detection' => ['detected' => false]],
                'dataset_contract' => [
                    'source_verified' => true,
                    'eligible_for_training' => $dsVersionStatus === 'approved',
                    'approval_status' => $dsVersionStatus === 'approved' ? 'APPROVED' : 'DRAFT',
                ],
            ],
        ]);

        DatasetValidationResult::query()->create([
            'dataset_version_id' => $dsVersion->id,
            'validator' => 'unified-ml-contract-validator',
            'status' => 'passed',
            'checked_rows' => 23,
            'valid_rows' => 23,
            'invalid_rows' => 0,
            'started_at' => now()->subSeconds(2),
            'finished_at' => now(),
        ]);

        $model = MlModel::query()->firstOrCreate(
            ['sector' => $sectorSlug, 'target' => $targetSlug],
            [
                'sector_id' => $sector->id,
                'target_id' => $target->id,
                'task_type' => $target->task_type,
                'name' => $target->name,
                'status' => 'registered',
            ]
        );

        $trainingReq = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'status' => 'approved',
            'parameters' => [],
            'requested_by' => $this->adminMlUser->id,
            'decided_by' => $this->adminMlUser->id,
            'decided_at' => now(),
        ]);

        return [
            'sector' => $sector,
            'target' => $target,
            'dataset' => $dataset,
            'datasetVersion' => $dsVersion,
            'model' => $model,
            'trainingRequest' => $trainingReq,
        ];
    }

    public function test_rbac_authorization_and_mutation_blocking_across_all_roles(): void
    {
        Http::fake([
            'http://ml-service:8001/ready' => Http::response(['status' => 'unavailable', 'targets' => []], 200),
        ]);

        // Unauthenticated blocked
        $this->getJson('/api/v1/dashboard/ml-monitoring')->assertUnauthorized();
        $this->getJson('/api/v1/dashboard/ml-monitoring/training-jobs')->assertUnauthorized();

        // Regular user strictly forbidden from Admin ML monitoring endpoints
        $this->actingAs($this->regularUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertForbidden();
        $this->actingAs($this->regularUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring/training-jobs')
            ->assertForbidden();

        // Admin, admin_ml, operator, and analis can read monitoring overview
        foreach ([$this->adminUser, $this->adminMlUser, $this->operatorUser, $this->analisUser] as $allowedUser) {
            $this->actingAs($allowedUser, 'sanctum')
                ->getJson('/api/v1/dashboard/ml-monitoring')
                ->assertOk()
                ->assertJsonPath('status', 'success')
                ->assertJsonPath('data.governance_summary.read_only', true);
        }

        $seeded = $this->seedSectorBaseFixtures('kependudukan', 'population_cluster', 'approved');
        $version = MlModelVersion::query()->create([
            'ml_model_id' => $seeded['model']->id,
            'sector_id' => $seeded['sector']->id,
            'target_id' => $seeded['target']->id,
            'dataset_version_id' => $seeded['datasetVersion']->id,
            'task_type' => $seeded['target']->task_type,
            'pipeline_version' => '2.1.0',
            'version' => 'v-rbac-check',
            'algorithm' => 'K-Means',
            'artifact_path' => 'artifacts/kependudukan/candidates/v-rbac-check.joblib',
            'checksum' => hash('sha256', 'v-rbac-check'),
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
            'created_by' => $this->adminMlUser->id,
        ]);
        $approval = MlModelApproval::query()->create([
            'model_version_id' => $version->id,
            'requested_by' => $this->adminMlUser->id,
            'action' => MlModelApproval::ACTION_ACTIVATE,
            'status' => 'pending',
            'reason' => 'RBAC check',
            'requested_at' => now(),
        ]);

        // Regular admin remains blocked from ALL ML governance & dataset mutation routes
        $this->actingAs($this->adminUser, 'sanctum')->getJson('/api/v1/ml/summary')->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->getJson('/api/v1/ml/models')->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->postJson('/api/v1/datasets/upload', [])->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->postJson('/api/v1/ml/training-requests', [])->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->postJson("/api/v1/ml/model-versions/{$version->id}/activate", [])->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->postJson("/api/v1/ml/model-versions/{$version->id}/approve", [])->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->postJson("/api/v1/ml/model-versions/{$version->id}/reject", ['reason' => 'No'])->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->postJson("/api/v1/ml/model-approvals/{$approval->id}/approve", [])->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->postJson("/api/v1/ml/models/{$seeded['model']->id}/rollback", ['reason' => 'No'])->assertForbidden();

        // Admin ML retains full access to Training Center & Model Registry
        $this->actingAs($this->adminMlUser, 'sanctum')->getJson('/api/v1/ml/summary')->assertOk();
        $this->actingAs($this->adminMlUser, 'sanctum')->getJson('/api/v1/ml/models')->assertOk();
    }

    public function test_existing_monitoring_counts_are_unchanged_by_deprecated_target_and_canonical_six_targets_remain(): void
    {
        Http::fake([
            'http://ml-service:8001/ready' => Http::response(['status' => 'unavailable', 'targets' => []], 200),
        ]);

        $baseline = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertOk();

        // Seed a deprecated legacy row to prove deprecated targets do not pollute canonical 6 monitoring rows
        $eduSector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        MlTarget::query()->updateOrCreate(
            ['sector_id' => $eduSector->id, 'slug' => 'student_distribution_cluster'],
            [
                'name' => 'Legacy Student Distribution',
                'task_type' => 'clustering',
                'status' => 'deprecated',
                'metadata' => ['deprecated' => true],
            ]
        );

        $res = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertOk();

        $res->assertJsonPath('data.overview.sectors_total', 5)
            ->assertJsonPath('data.overview.canonical_targets_total', 6)
            ->assertJsonPath('data.targets.0.publication_status', 'Belum tersedia');

        foreach ([
            'sectors_ready',
            'targets_ready',
            'datasets_total',
            'datasets_approved',
            'models_active_verified',
            'models_candidate',
            'training_jobs_running',
            'training_jobs_completed',
            'training_jobs_failed',
        ] as $overviewKey) {
            $this->assertSame(
                $baseline->json("data.overview.{$overviewKey}"),
                $res->json("data.overview.{$overviewKey}"),
                "Deprecated target unexpectedly changed {$overviewKey}.",
            );
        }

        foreach (['has_dataset_data', 'has_model_data', 'has_training_data'] as $chartKey) {
            $this->assertSame(
                $baseline->json("data.charts.{$chartKey}"),
                $res->json("data.charts.{$chartKey}"),
                "Deprecated target unexpectedly changed charts.{$chartKey}.",
            );
        }

        $this->assertGreaterThanOrEqual(7, $res->json('data.overview.all_targets_total'));
        $this->assertCount(5, $res->json('data.sectors'));
        $this->assertCount(6, $res->json('data.targets'));
        $targetSlugs = array_column($res->json('data.targets'), 'target');
        $this->assertSame([
            'population_cluster',
            'population_forecast',
            'education_indicator_rf',
            'agriculture_region_cluster',
            'health_region_cluster',
            'disaster_risk_classification',
        ], $targetSlugs);
        $this->assertNotContains('student_distribution_cluster', $targetSlugs);
    }

    public function test_lifecycle_execution_policy_filters_pagination_and_zero_pii_leakage(): void
    {
        Http::fake([
            'http://ml-service:8001/ready' => Http::response([
                'status' => 'ready',
                'targets' => [
                    'population_cluster' => 'available',
                    'education_indicator_rf' => 'available',
                ],
            ], 200),
        ]);

        $baseline = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertOk()
            ->json('data.overview');

        // 1. Kependudukan population_cluster: verified active model v1 AND retired v0 AND candidate v2
        $pop = $this->seedSectorBaseFixtures('kependudukan', 'population_cluster', 'approved');
        $v0Retired = MlModelVersion::query()->create([
            'ml_model_id' => $pop['model']->id,
            'sector_id' => $pop['sector']->id,
            'target_id' => $pop['target']->id,
            'dataset_version_id' => $pop['datasetVersion']->id,
            'task_type' => $pop['target']->task_type,
            'pipeline_version' => '2.1.0',
            'version' => 'v0-retired',
            'algorithm' => 'K-Means',
            'artifact_path' => 'artifacts/kependudukan/candidates/v0.joblib',
            'checksum' => hash('sha256', 'v0-art'),
            'status' => MlModelVersion::STATUS_RETIRED,
            'is_active' => false,
            'created_by' => $this->adminMlUser->id,
        ]);
        $v1Active = MlModelVersion::query()->create([
            'ml_model_id' => $pop['model']->id,
            'sector_id' => $pop['sector']->id,
            'target_id' => $pop['target']->id,
            'dataset_version_id' => $pop['datasetVersion']->id,
            'task_type' => $pop['target']->task_type,
            'pipeline_version' => '2.1.0',
            'version' => 'v1-exec-active',
            'algorithm' => 'K-Means',
            'artifact_path' => 'artifacts/kependudukan/candidates/v1.joblib',
            'checksum' => hash('sha256', 'v1-art'),
            'evaluation_status' => 'passed',
            'status' => MlModelVersion::STATUS_ACTIVE,
            'is_active' => true,
            'activated_at' => now(),
            'created_by' => $this->adminMlUser->id,
        ]);
        $v2Cand = MlModelVersion::query()->create([
            'ml_model_id' => $pop['model']->id,
            'sector_id' => $pop['sector']->id,
            'target_id' => $pop['target']->id,
            'dataset_version_id' => $pop['datasetVersion']->id,
            'task_type' => $pop['target']->task_type,
            'pipeline_version' => '2.1.0',
            'version' => 'v2-cand',
            'algorithm' => 'K-Means',
            'artifact_path' => 'artifacts/kependudukan/candidates/v2.joblib',
            'checksum' => hash('sha256', 'v2-art'),
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
            'created_by' => $this->adminMlUser->id,
        ]);
        MlModelApproval::query()->create([
            'model_version_id' => $v2Cand->id,
            'requested_by' => $this->adminMlUser->id,
            'action' => MlModelApproval::ACTION_ACTIVATE,
            'status' => 'pending',
            'reason' => 'Pending review',
            'requested_at' => now(),
        ]);

        // 2. Pendidikan education_indicator_rf: dataset uploaded ONLY (not approved) + active version pointing to rejected dataset => BLOCKED by policy!
        $edu = $this->seedSectorBaseFixtures('pendidikan', 'education_indicator_rf', 'rejected');
        $eduBlockedActive = MlModelVersion::query()->create([
            'ml_model_id' => $edu['model']->id,
            'sector_id' => $edu['sector']->id,
            'target_id' => $edu['target']->id,
            'dataset_version_id' => $edu['datasetVersion']->id,
            'task_type' => $edu['target']->task_type,
            'pipeline_version' => '2.1.0',
            'version' => 'v-blocked-policy',
            'algorithm' => 'RandomForestRegressor',
            'artifact_path' => 'artifacts/pendidikan/candidates/blocked.joblib',
            'checksum' => hash('sha256', 'edu-art'),
            'evaluation_status' => 'passed',
            'status' => MlModelVersion::STATUS_ACTIVE,
            'is_active' => true,
            'created_by' => $this->adminMlUser->id,
        ]);

        // 3. Seed 3 training jobs for pagination + status filter testing
        foreach (['completed', 'failed', 'running'] as $idx => $status) {
            MlTrainingJob::query()->create([
                'job_uuid' => (string) Str::uuid(),
                'training_request_id' => $pop['trainingRequest']->id,
                'candidate_model_version_id' => $idx === 0 ? $v1Active->id : null,
                'status' => $status,
                'progress' => $status === 'completed' ? 100 : 35,
                'sector_id' => $pop['sector']->id,
                'target_id' => $pop['target']->id,
                'task_type' => $pop['target']->task_type,
                'started_at' => now()->subMinutes(5 - $idx),
                'completed_at' => $status === 'running' ? null : now()->subMinutes(3 - $idx),
            ]);
        }

        AuditLog::query()->create([
            'actor_id' => $this->adminMlUser->id,
            'action' => 'model.activate',
            'auditable_type' => MlModelVersion::class,
            'auditable_id' => $v1Active->id,
            'changes' => [
                'sector' => 'kependudukan',
                'target' => 'population_cluster',
                'model_version' => 'v1-exec-active',
                'actor_role' => 'admin_ml',
                'result' => 'success',
            ],
            'ip_address' => '10.20.30.40',
        ]);

        $res = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertOk();

        // Only v1Active (passing MlModelExecutionPolicy) counts as verified active model; eduBlockedActive & candidate/retired excluded!
        $res->assertJsonPath('data.overview.datasets_total', $baseline['datasets_total'] + 2)
            ->assertJsonPath('data.overview.datasets_approved', $baseline['datasets_approved'] + 1)
            ->assertJsonPath('data.overview.models_candidate', $baseline['models_candidate'] + 1)
            ->assertJsonPath('data.overview.models_retired', $baseline['models_retired'] + 1)
            ->assertJsonPath('data.overview.pending_approvals', $baseline['pending_approvals'] + 1)
            ->assertJsonPath('data.overview.training_jobs_completed', $baseline['training_jobs_completed'] + 1)
            ->assertJsonPath('data.overview.training_jobs_failed', $baseline['training_jobs_failed'] + 1)
            ->assertJsonPath('data.overview.training_jobs_running', $baseline['training_jobs_running'] + 1)
            ->assertJsonPath('data.charts.has_dataset_data', true)
            ->assertJsonPath('data.charts.has_model_data', true)
            ->assertJsonPath('data.charts.has_training_data', true);

        $targets = collect($res->json('data.targets'))->keyBy('target');
        $this->assertSame('v1-exec-active', $targets['population_cluster']['active_model']['version']);
        $this->assertSame('EXECUTABLE', $targets['population_cluster']['execution_status']);
        $this->assertGreaterThanOrEqual($baseline['models_active_verified'], $res->json('data.overview.models_active_verified'));
        $this->assertGreaterThanOrEqual($baseline['targets_ready'], $res->json('data.overview.targets_ready'));
        $this->assertNull($targets['education_indicator_rf']['active_model']);
        $this->assertSame('BLOCKED_BY_POLICY', $targets['education_indicator_rf']['execution_status']);

        // Security / zero-PII & zero-artifact-path checks
        $rawBody = $res->getContent();
        $this->assertStringNotContainsString('ml-dash@geoportal.local', $rawBody);
        $this->assertStringNotContainsString('artifacts/kependudukan', $rawBody);
        $this->assertStringNotContainsString($v1Active->checksum, $rawBody);
        $this->assertStringNotContainsString('10.20.30.40', $rawBody);

        // Operator cannot view user personal names on requester_label (role-masked)
        $opJobs = $this->actingAs($this->operatorUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring/training-jobs?per_page=2&page=1')
            ->assertOk();
        $opJobs->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('data.0.requester_label', 'ADMIN_ML');

        // Sector & target filter check + pagination page 2
        $page2 = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring/training-jobs?sector=kependudukan&per_page=2&page=2')
            ->assertOk();
        $this->assertCount(1, $page2->json('data'));

        $filteredOverview = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring?sector=kependudukan&target=population_forecast')
            ->assertOk();
        $this->assertCount(1, $filteredOverview->json('data.sectors'));
        $this->assertCount(1, $filteredOverview->json('data.targets'));
        $this->assertSame('population_forecast', $filteredOverview->json('data.targets.0.target'));
    }
}
