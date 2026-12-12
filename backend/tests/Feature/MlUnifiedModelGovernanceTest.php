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
use App\Services\MlEvaluationGateService;
use App\Services\MlModelExecutionPolicy;
use App\Services\MlPipelineRegistry;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MlUnifiedModelGovernanceTest extends TestCase
{
    private User $makerAdminMl;

    private User $checkerAdminMl;

    private User $regularAdmin;

    private User $operatorUser;

    private User $analisUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian Unified Model Governance hanya berjalan pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Config::set('services.ml.enforce_maker_checker', true);

        $this->makerAdminMl = $this->createUserWithRole('admin_ml', 'maker@geoportal.local');
        $this->checkerAdminMl = $this->createUserWithRole('admin_ml', 'checker@geoportal.local');
        $this->regularAdmin = $this->createUserWithRole('admin', 'admin@geoportal.local');
        $this->operatorUser = $this->createUserWithRole('operator', 'operator@geoportal.local');
        $this->analisUser = $this->createUserWithRole('analis', 'analis@geoportal.local');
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
            'name' => strtoupper($role).' Test User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
        ]);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * @return array{
     *     sector: MlSector,
     *     target: MlTarget,
     *     dataset: Dataset,
     *     datasetVersion: DatasetVersion,
     *     trainingRequest: MlTrainingRequest,
     *     trainingJob: MlTrainingJob,
     *     model: MlModel,
     *     version: MlModelVersion
     * }
     */
    private function seedCandidateArtifactForTarget(
        string $sectorSlug,
        string $targetSlug,
        array $metrics,
        array $parameters = [],
        array $versionOverrides = [],
        array $datasetVersionOverrides = [],
    ): array {
        $sector = MlSector::query()->where('slug', $sectorSlug)->firstOrFail();
        $target = MlTarget::query()->where('slug', $targetSlug)->firstOrFail();
        $resolvedAlgorithm = is_array($target->algorithms) && $target->algorithms !== []
            ? (string) $target->algorithms[0]
            : (string) (app(MlPipelineRegistry::class)->get($sectorSlug, $targetSlug)['default_algorithm'] ?? 'K-Means');
        $datasetChecksum = hash('sha256', "dataset-{$sectorSlug}-{$targetSlug}-".Str::uuid());
        $artifactChecksum = hash('sha256', "artifact-{$sectorSlug}-{$targetSlug}-".Str::uuid());

        $dataset = Dataset::query()->create([
            'uploaded_by' => $this->makerAdminMl->id,
            'title' => "Dataset {$targetSlug}",
            'category' => $sectorSlug,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'source' => 'BPS Provinsi Aceh',
            'status' => 'approved',
            'original_name' => 'sample.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => "datasets/{$sectorSlug}/sample.csv",
            'size_bytes' => 2048,
            'checksum' => $datasetChecksum,
        ]);

        $dsVersion = DatasetVersion::query()->create(array_merge([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version_number' => 1,
            'original_name' => 'sample.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => "datasets/{$sectorSlug}/sample.csv",
            'size_bytes' => 2048,
            'checksum' => $datasetChecksum,
            'row_count' => 23,
            'status' => 'approved',
            'metadata' => [
                'approval_status' => 'approved',
                'approved_by' => $this->checkerAdminMl->id,
                'approved_at' => now()->toIso8601String(),
                'source_verification' => ['status' => 'verified', 'verified_by' => $this->checkerAdminMl->id],
                'data_quality_report' => ['status' => 'passed', 'checked_rows' => 23],
                'dataset_contract' => [
                    'source_verified' => true,
                    'eligible_for_training' => true,
                    'approval_status' => 'APPROVED',
                ],
            ],
        ], $datasetVersionOverrides));

        DatasetValidationResult::query()->create([
            'dataset_version_id' => $dsVersion->id,
            'validator' => 'unified-ml-contract-validator',
            'status' => strtolower((string) ($datasetVersionOverrides['status'] ?? '')) === 'failed' ? 'failed' : 'passed',
            'checked_rows' => 23,
            'valid_rows' => 23,
            'invalid_rows' => 0,
            'started_at' => now()->subSecond(),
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
            'parameters' => $parameters,
            'requested_by' => $this->makerAdminMl->id,
            'decided_by' => $this->checkerAdminMl->id,
            'decided_at' => now(),
        ]);

        $candUuid = (string) Str::uuid();
        $versionCode = $versionOverrides['version'] ?? ('cand-'.substr($candUuid, 0, 8));
        $effectiveArtifactChecksum = $versionOverrides['checksum'] ?? $artifactChecksum;

        $job = MlTrainingJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'training_request_id' => $trainingReq->id,
            'status' => 'completed',
            'progress' => 100,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'payload' => ['dataset_version_id' => $dsVersion->id],
            'result' => [
                'candidate_id' => $versionCode,
                'dataset_checksum' => $dsVersion->checksum,
                'artifact_checksum' => $effectiveArtifactChecksum,
                'pipeline_version' => '2.1.0',
                'artifact_metadata' => [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $versionCode,
                    'algorithm' => $resolvedAlgorithm,
                ],
                'warnings' => [],
            ],
            'started_at' => now()->subSeconds(5),
            'completed_at' => now(),
        ]);

        $version = MlModelVersion::query()->create(array_merge([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'dataset_version_id' => $dsVersion->id,
            'training_job_id' => $job->id,
            'task_type' => $target->task_type,
            'pipeline_version' => '2.1.0',
            'version' => $versionCode,
            'algorithm' => $resolvedAlgorithm,
            'artifact_path' => "artifacts/{$sectorSlug}/candidates/{$versionCode}.joblib",
            'checksum' => $effectiveArtifactChecksum,
            'parameters' => $parameters,
            'metrics' => $metrics,
            'provenance' => [
                'dataset_id' => $dataset->id,
                'dataset_version_id' => $dsVersion->id,
                'dataset_checksum' => $dsVersion->checksum,
                'dataset_approval_actor_id' => $this->checkerAdminMl->id,
                'training_job_id' => $job->id,
                'training_job_uuid' => $job->job_uuid,
                'training_actor_id' => $this->makerAdminMl->id,
                'training_approval_actor_id' => $this->checkerAdminMl->id,
                'pipeline_version' => '2.1.0',
                'algorithm' => $resolvedAlgorithm,
                'artifact_checksum' => $effectiveArtifactChecksum,
                'trained_at' => now()->toIso8601String(),
            ],
            'evaluation_status' => 'pending',
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
            'created_by' => $this->makerAdminMl->id,
        ], $versionOverrides));

        $job->update(['candidate_model_version_id' => $version->id]);

        return [
            'sector' => $sector,
            'target' => $target,
            'dataset' => $dataset,
            'datasetVersion' => $dsVersion,
            'trainingRequest' => $trainingReq,
            'trainingJob' => $job,
            'model' => $model,
            'version' => $version,
        ];
    }

    public function test_summary_reports_zero_ready_targets_when_no_models_active_and_filters_by_target(): void
    {
        $summary = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->getJson('/api/v1/ml/summary')
            ->assertOk();

        $summary->assertJsonPath('data.sectors.total', 5);
        $summary->assertJsonPath('data.sectors.targets_ready', 0);
        $summary->assertJsonPath('data.models.active_versions', 0);
        $this->assertSame(6, $summary->json('data.sectors.targets_total'));

        $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_cluster',
            [
                'silhouette_score' => 0.48,
                'davies_bouldin_index' => 0.65,
                'calinski_harabasz_score' => 31.2,
                'inertia' => 12.4,
                'cluster_sizes' => [0 => 7, 1 => 8, 2 => 8],
            ],
            ['n_clusters' => 3]
        );
        $this->seedCandidateArtifactForTarget(
            'kebencanaan',
            'disaster_risk_classification',
            [
                'accuracy' => 0.89,
                'f1_score' => 0.88,
                'macro_f1' => 0.87,
                'confusion_matrix' => [[6, 1], [1, 7]],
                'feature_importance' => ['elevasi_m' => 0.4, 'curah_hujan_mm' => 0.6],
            ],
            ['exclude_post_event_leakage' => true]
        );

        $filtered = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->getJson('/api/v1/ml/models?target=population_cluster')
            ->assertOk();
        $this->assertCount(1, $filtered->json('data'));
        $this->assertSame('population_cluster', $filtered->json('data.0.target'));
    }

    public function test_postgresql_governance_invariants_mass_assignment_provenance_and_audit_immutability(): void
    {
        $seeded = $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_cluster',
            [
                'silhouette_score' => 0.51,
                'davies_bouldin_index' => 0.61,
                'inertia' => 11.2,
                'cluster_sizes' => [0 => 10, 1 => 13],
            ],
            ['n_clusters' => 2]
        );

        /** @var MlModelVersion $version */
        $version = $seeded['version'];

        // 1. Direct mass assignment must NOT bypass lifecycle transitions to ACTIVE
        $this->expectExceptionOnceOrCatch(MassAssignmentException::class, function () use ($version): void {
            $version->update(['status' => MlModelVersion::STATUS_ACTIVE, 'is_active' => true]);
        });
        $version->refresh();
        $this->assertSame(MlModelVersion::STATUS_CANDIDATE, $version->status);
        $this->assertFalse($version->is_active);

        // 2. Illegal direct transition (REJECTED -> ACTIVE) throws LogicException
        $version->applyGovernedLifecycleChange(['status' => MlModelVersion::STATUS_REJECTED, 'is_active' => false]);
        $this->expectExceptionOnceOrCatch(\LogicException::class, function () use ($version): void {
            $version->applyGovernedLifecycleChange(['status' => MlModelVersion::STATUS_ACTIVE, 'is_active' => true]);
        });

        // 3. Immutable provenance fields cannot be modified once set
        $this->expectExceptionOnceOrCatch(\LogicException::class, function () use ($version): void {
            $version->applyGovernedLifecycleChange(['provenance' => ['tampered' => true]]);
        });

        // 4. PostgreSQL partial unique index & check constraints block dual active versions for the same target
        $vA = $this->seedCandidateArtifactForTarget(
            'pertanian',
            'agriculture_region_cluster',
            ['silhouette_score' => 0.44, 'davies_bouldin_index' => 0.72, 'cluster_sizes' => [0 => 5, 1 => 6]],
        )['version'];
        $vB = $this->seedCandidateArtifactForTarget(
            'pertanian',
            'agriculture_region_cluster',
            ['silhouette_score' => 0.46, 'davies_bouldin_index' => 0.70, 'cluster_sizes' => [0 => 5, 1 => 6]],
        )['version'];

        DB::table('ml_model_versions')->where('id', $vA->id)->update(['status' => 'active', 'is_active' => true]);
        $caughtDualActive = false;
        try {
            DB::transaction(function () use ($vB): void {
                DB::table('ml_model_versions')->where('id', $vB->id)->update(['status' => 'active', 'is_active' => true]);
            });
        } catch (QueryException) {
            $caughtDualActive = true;
        }
        $this->assertTrue($caughtDualActive, 'PostgreSQL partial unique index wajib menolak dua versi aktif simultan.');

        // 5. Audit logs are append-only in PostgreSQL (trigger blocks UPDATE/DELETE)
        $audit = AuditLog::query()->create([
            'actor_id' => $this->makerAdminMl->id,
            'action' => 'model.evaluated',
            'auditable_type' => MlModelVersion::class,
            'auditable_id' => $vA->id,
            'changes' => ['result' => 'success'],
        ]);

        $caughtUpdateAudit = false;
        try {
            DB::transaction(function () use ($audit): void {
                DB::table('audit_logs')->where('id', $audit->id)->update(['action' => 'tampered']);
            });
        } catch (QueryException) {
            $caughtUpdateAudit = true;
        }
        $this->assertTrue($caughtUpdateAudit, 'Trigger PostgreSQL audit_logs_immutable_trigger wajib memblokir UPDATE.');

        $caughtDeleteAudit = false;
        try {
            DB::transaction(function () use ($audit): void {
                DB::table('audit_logs')->where('id', $audit->id)->delete();
            });
        } catch (QueryException) {
            $caughtDeleteAudit = true;
        }
        $this->assertTrue($caughtDeleteAudit, 'Trigger PostgreSQL audit_logs_immutable_trigger wajib memblokir DELETE.');
    }

    public function test_fourteen_point_evaluation_gate_rejects_incomplete_or_tampered_candidates_per_algorithm(): void
    {
        /** @var MlEvaluationGateService $gate */
        $gate = app(MlEvaluationGateService::class);

        // SARIMAX without holdout/backtesting or negative MAE/failed residual diagnostics must fail
        $sarimaxBad = $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_forecast',
            ['mae' => 120.5, 'rmse' => 150.2], // missing temporal holdout/backtesting on training-job model
        )['version'];
        $repSarimaxBad = $gate->assess($sarimaxBad);
        $this->assertFalse($repSarimaxBad['passed']);
        $this->assertSame('EVALUATION_GATE_FAILED', $repSarimaxBad['primary_error_code']);

        $sarimaxCiBad = $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_forecast',
            ['mae' => 100.0, 'rmse' => 120.0, 'mape' => 3.5, 'ci_valid' => false, 'validation_method' => 'temporal_holdout'],
        )['version'];
        $this->assertFalse($gate->assess($sarimaxCiBad)['passed']);

        $sarimaxGood = $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_forecast',
            [
                'mae' => 95.4,
                'rmse' => 118.2,
                'mape' => 2.1,
                'validation_method' => 'temporal_holdout',
                'residual_diagnostics' => ['is_white_noise' => true, 'status' => 'passed'],
                'ci_valid' => true,
            ],
        )['version'];
        $this->assertTrue($gate->assess($sarimaxGood)['passed']);

        // Disaster RF with leakage feature or missing confusion_matrix / feature_importance fails
        $disasterLeak = $this->seedCandidateArtifactForTarget(
            'kebencanaan',
            'disaster_risk_classification',
            [
                'accuracy' => 0.99,
                'f1_score' => 0.99,
                'confusion_matrix' => [[10, 0], [0, 10]],
                'feature_importance' => ['korban_jiwa' => 0.9, 'curah_hujan_mm' => 0.1],
            ],
            ['features' => ['korban_jiwa', 'curah_hujan_mm']],
        )['version'];
        $repLeak = $gate->assess($disasterLeak);
        $this->assertFalse($repLeak['passed']);
        $failedKeys = array_column(array_filter($repLeak['checks'], static fn ($c) => ! $c['passed']), 'key');
        $this->assertContains('data_governance_clean', $failedKeys);

        // Education RF missing feature_importance fails
        $eduMissingImp = $this->seedCandidateArtifactForTarget(
            'pendidikan',
            'education_indicator_rf',
            ['mae' => 0.35, 'rmse' => 0.48, 'r2' => 0.91],
            ['target_column' => 'rasio_murid_guru'],
        )['version'];
        $this->assertFalse($gate->assess($eduMissingImp)['passed']);

        // K-Means with invalid pipeline version '1.0.0' or mismatched dataset checksum or degenerate single cluster fails
        $kmeansDegenerate = $this->seedCandidateArtifactForTarget(
            'kesehatan',
            'health_region_cluster',
            ['silhouette_score' => 0.52, 'davies_bouldin_index' => 0.68, 'cluster_sizes' => [0 => 23, 1 => 0]],
        )['version'];
        $this->assertFalse($gate->assess($kmeansDegenerate)['passed']);

        $kmeansOldPipeline = $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_cluster',
            ['silhouette_score' => 0.48, 'davies_bouldin_index' => 0.71, 'cluster_sizes' => [0 => 11, 1 => 12]],
            [],
            ['pipeline_version' => '1.0.0'],
        )['version'];
        $this->assertFalse($gate->assess($kmeansOldPipeline)['passed']);

        $dsSuperseded = $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_cluster',
            ['silhouette_score' => 0.48, 'davies_bouldin_index' => 0.71, 'cluster_sizes' => [0 => 11, 1 => 12]],
            [],
            [],
            ['status' => 'superseded'],
        )['version'];
        $this->assertSame('DATASET_GOVERNANCE_BLOCKED', $gate->assess($dsSuperseded)['primary_error_code']);
    }

    public function test_maker_checker_rbac_duplicate_requests_and_failure_compensation_work_atomically(): void
    {
        Http::fake([
            'http://ml-service:8001/api/ml/kependudukan/activate' => Http::sequence()
                ->push(['detail' => 'Artifact checksum mismatch'], 422)
                ->push(['status' => 'success', 'data' => ['active_version' => 'v1-mc']], 200),
        ]);

        $seeded = $this->seedCandidateArtifactForTarget(
            'kependudukan',
            'population_cluster',
            [
                'silhouette_score' => 0.49,
                'davies_bouldin_index' => 0.67,
                'calinski_harabasz_score' => 28.4,
                'inertia' => 13.1,
                'cluster_sizes' => [0 => 8, 1 => 7, 2 => 8],
            ],
            ['n_clusters' => 3],
            ['version' => 'v1-mc']
        );
        $v1 = $seeded['version'];

        // Non-admin_ml roles must receive 403
        foreach ([$this->regularAdmin, $this->operatorUser, $this->analisUser] as $nonMlUser) {
            $this->actingAs($nonMlUser, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$v1->id}/evaluate")
                ->assertStatus(403);
            $this->actingAs($nonMlUser, 'sanctum')
                ->postJson("/api/v1/ml/model-versions/{$v1->id}/activate")
                ->assertStatus(403);
        }

        // Maker evaluates candidate -> becomes evaluated
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/evaluate")
            ->assertOk()
            ->assertJsonPath('data.version.status', 'evaluated');

        // Self-approval of candidate by maker rejected by maker-checker
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');

        // Checker approves candidate -> status = approved
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/approve", ['reason' => 'Metrik terverifikasi baik'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Checker cannot self-execute direct activation immediately after approving candidate
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/execute-activate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');

        // Maker requests activation -> 202 pending ticket; duplicate request blocked (ACTIVATION_ALREADY_PENDING)
        $reqRes = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/activate", ['reason' => 'Siap aktif produksi'])
            ->assertStatus(202);
        $approvalId = $reqRes->json('data.id');

        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/activate", ['reason' => 'Duplikat'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACTIVATION_ALREADY_PENDING');

        // Self-approval / self-rejection of activation ticket rejected
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/reject", ['reason' => 'Test'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');

        // FastAPI 422 failure on first activation attempt leaves DB state clean (still pending & approved, NOT active)
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'ML_ACTIVATION_FAILED');
        $this->assertSame('approved', $v1->fresh()->status);
        $this->assertFalse($v1->fresh()->is_active);
        $this->assertSame('pending', MlModelApproval::query()->findOrFail($approvalId)->status);

        // Retry activation succeeds cleanly on second Http sequence response
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.model_version.status', 'active');

        // Duplicate approve on resolved approval ticket fails cleanly
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'APPROVAL_NOT_PENDING');
    }

    public function test_explicit_activation_deactivation_rollback_and_strict_execution_policy(): void
    {
        Http::fake([
            'http://ml-service:8001/ready' => Http::response([
                'status' => 'ready',
                'targets' => ['population_cluster' => 'available'],
            ], 200),
            'http://ml-service:8001/api/ml/kependudukan/activate' => Http::response(['status' => 'success', 'data' => ['active_version' => 'ok']], 200),
            'http://ml-service:8001/api/ml/kependudukan/deactivate' => Http::response(['status' => 'success', 'data' => ['deactivated' => true]], 200),
            'http://ml-service:8001/api/ml/kependudukan/rollback' => Http::response(['status' => 'success', 'data' => ['active_version' => 'v1-hist', 'already_active' => false]], 200),
            'http://ml-service:8001/api/ml/kependudukan/verify' => Http::response(['status' => 'success', 'data' => ['available' => true, 'checksum_valid' => true, 'compatible' => true]], 200),
        ]);

        $metrics = [
            'silhouette_score' => 0.47,
            'davies_bouldin_index' => 0.69,
            'calinski_harabasz_score' => 27.0,
            'inertia' => 14.0,
            'cluster_sizes' => [0 => 7, 1 => 8, 2 => 8],
        ];
        $s1 = $this->seedCandidateArtifactForTarget('kependudukan', 'population_cluster', $metrics, ['n_clusters' => 3], ['version' => 'v1-hist']);
        $s2 = $this->seedCandidateArtifactForTarget('kependudukan', 'population_cluster', $metrics, ['n_clusters' => 3], ['version' => 'v2-new']);
        $sRej = $this->seedCandidateArtifactForTarget('kependudukan', 'population_cluster', $metrics, ['n_clusters' => 3], ['version' => 'v3-rej']);

        $v1 = $s1['version'];
        $v2 = $s2['version'];
        $vRej = $sRej['version'];
        $model = $s1['model'];

        // Maker approves rejection? Checker rejects v3 -> REJECTED cannot rollback or activate
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$vRej->id}/reject", ['reason' => 'Kualitas klaster tidak stabil'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        // Activate v1 (checker approves candidate -> maker executes explicit activation)
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/approve")
            ->assertOk();
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/execute-activate", ['reason' => 'Rilis awal v1'])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        // Summary reflects exactly 1 target ready
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->getJson('/api/v1/ml/summary')
            ->assertOk()
            ->assertJsonPath('data.sectors.targets_ready', 1);

        // Activate v2 -> atomically retires v1 with superseded_by_version_id = v2.id
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v2->id}/approve")
            ->assertOk();
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v2->id}/execute-activate", ['reason' => 'Upgrade ke v2'])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        $v1->refresh();
        $this->assertFalse($v1->is_active);
        $this->assertSame('retired', $v1->status);
        $this->assertSame($v2->id, $v1->superseded_by_version_id);

        // Strict execution policy: ONLY active v2 is runnable; retired v1, rejected v3, and sector/target/task mismatches are blocked for normal inference
        /** @var MlModelExecutionPolicy $policy */
        $policy = app(MlModelExecutionPolicy::class);
        $v2Active = $v2->fresh();
        $policy->assertExecutableForPrediction($v2Active, $s2['sector']->id, $s2['target']->id, $s2['target']->task_type);
        $this->expectExceptionOnceOrCatch(\RuntimeException::class, fn () => $policy->assertExecutableForPrediction($v1, $s1['sector']->id, $s1['target']->id, $s1['target']->task_type));
        $this->expectExceptionOnceOrCatch(\RuntimeException::class, fn () => $policy->assertExecutableForPrediction($vRej->fresh(), $sRej['sector']->id, $sRej['target']->id, $sRej['target']->task_type));
        $this->expectExceptionOnceOrCatch(\RuntimeException::class, fn () => $policy->assertExecutableForPrediction($v2Active, $s2['sector']->id + 999, $s2['target']->id, $s2['target']->task_type));
        $this->expectExceptionOnceOrCatch(\RuntimeException::class, fn () => $policy->assertExecutableForPrediction($v2Active, $s2['sector']->id, $s2['target']->id, 'forecasting'));

        $missingSectorIdentity = clone $v2Active;
        $missingSectorIdentity->setAttribute('sector_id', null);
        $this->expectExceptionOnceOrCatch(
            \RuntimeException::class,
            fn () => $policy->assertExecutableForPrediction($missingSectorIdentity, $s2['sector']->id, $s2['target']->id),
        );

        $missingTargetIdentity = clone $v2Active;
        $missingTargetIdentity->setAttribute('target_id', null);
        $this->expectExceptionOnceOrCatch(
            \RuntimeException::class,
            fn () => $policy->assertExecutableForPrediction($missingTargetIdentity, $s2['sector']->id, $s2['target']->id),
        );

        // Explicit deactivation of active v2
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v2->id}/deactivate", ['reason' => 'Maintenance & audit pasca-insiden'])
            ->assertOk()
            ->assertJsonPath('data.status', 'retired')
            ->assertJsonPath('data.is_active', false);

        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->getJson('/api/v1/ml/summary')
            ->assertOk()
            ->assertJsonPath('data.sectors.targets_ready', 0);

        // Rejected version cannot be used as rollback target
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/models/{$model->id}/rollback", [
                'model_version_id' => $vRej->id,
                'reason' => 'Coba rollback ilegal ke versi rejected',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ROLLBACK_REJECTED_VERSION_FORBIDDEN');

        // Explicit governed rollback to historical v1 works even after active v2 was deactivated
        $rbReq = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/rollback-request", ['reason' => 'Kembalikan ke baseline v1 yang tervalidasi'])
            ->assertStatus(202);
        $rbApprovalId = $rbReq->json('data.id');

        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$rbApprovalId}/approve", ['reason' => 'Rollback disetujui checker'])
            ->assertOk()
            ->assertJsonPath('data.model_version.id', $v1->id)
            ->assertJsonPath('data.model_version.is_active', true);

        // Verify artifact endpoint succeeds & records model.artifact_verified audit log
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$v1->id}/verify-artifact")
            ->assertOk()
            ->assertJsonPath('data.checksum_valid', true);

        $recordedActions = AuditLog::query()->pluck('action')->all();
        foreach ([
            'model.approved',
            'model.activation_request',
            'model.activate',
            'model.retired',
            'model.deactivated',
            'model.rollback_requested',
            'model.rollback',
            'model.artifact_verified',
        ] as $expectedAction) {
            $this->assertContains($expectedAction, $recordedActions);
        }

        // Every governance audit log must have actor_role, target, model_version, request_id, and timestamp
        $rollbackLog = AuditLog::query()->where('action', 'model.rollback')->latest('id')->firstOrFail();
        $this->assertSame('population_cluster', $rollbackLog->changes['target'] ?? null);
        $this->assertSame('v1-hist', $rollbackLog->changes['model_version'] ?? null);
        $this->assertNotEmpty($rollbackLog->changes['request_id'] ?? null);
        $this->assertNotEmpty($rollbackLog->changes['timestamp'] ?? null);
        $this->assertSame('admin_ml', $rollbackLog->changes['actor_role'] ?? null);
    }

    private function expectExceptionOnceOrCatch(string $exceptionClass, callable $fn): void
    {
        $thrown = false;
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $exceptionClass) {
                $thrown = true;
            } else {
                throw $e;
            }
        }
        $this->assertTrue($thrown, "Expected exception {$exceptionClass} was not thrown.");
    }
}
