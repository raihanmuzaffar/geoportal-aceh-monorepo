<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\User;
use App\Services\PublicHomeSummaryService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReadOnlyDemoSideEffectAuditTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Audit side-effect read-only membutuhkan koneksi pgsql geoportal_test.');
        }

        if (DB::scalar('SELECT current_database()') !== 'geoportal_test') {
            $this->markTestSkipped('Safety guard: test hanya boleh berjalan pada geoportal_test.');
        }

        $this->seed(MlSectorSeeder::class);
    }

    public function test_auth_login_sanctum_guard_and_logout_write_personal_access_tokens(): void
    {
        $user = User::factory()->create([
            'email' => 'readonly-audit-admin@example.test',
            'password' => 'audit-pass-123',
            'role' => 'admin',
        ]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'audit-pass-123',
        ]);

        $loginRes->assertOk()->assertJsonStructure(['access_token']);
        $token = (string) $loginRes->json('access_token');

        $tokenRow = DB::table('personal_access_tokens')
            ->where('tokenable_id', $user->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($tokenRow);
        $this->assertNull($tokenRow->last_used_at);

        $this->app['auth']->forgetGuards();
        $userRes = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/user');

        $userRes->assertOk();

        $updatedTokenRow = DB::table('personal_access_tokens')
            ->where('id', $tokenRow->id)
            ->first();

        $this->assertNotNull($updatedTokenRow?->last_used_at);

        $this->app['auth']->forgetGuards();
        $logoutRes = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/logout');

        $logoutRes->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $tokenRow->id,
        ]);
    }

    public function test_training_overview_get_endpoint_is_pure_read_and_post_recover_stale_is_idempotent(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();

        $dataset = Dataset::query()->create([
            'title' => 'Dataset Side Effect Audit',
            'category' => 'kependudukan',
            'source' => 'BPS Provinsi Aceh',
            'period_year' => 2024,
            'original_name' => 'audit-pop.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/audit/pop.csv',
            'size_bytes' => 256,
            'checksum' => hash('sha256', 'audit-pop-csv'),
            'status' => 'approved',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'uploaded_by' => $adminMl->id,
        ]);

        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'version_number' => 1,
            'original_name' => 'audit-pop.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/audit/pop.csv',
            'size_bytes' => 256,
            'checksum' => hash('sha256', 'audit-pop-csv'),
            'status' => 'approved',
            'row_count' => 23,
            'uploaded_by' => $adminMl->id,
        ]);

        $model = MlModel::query()->create([
            'name' => 'Audit Pop Model',
            'sector' => 'kependudukan',
            'target' => 'population_cluster',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'algorithm' => 'K-Means',
            'status' => 'registered',
        ]);

        $req = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersion->id,
            'requested_by' => $adminMl->id,
            'status' => 'approved',
            'reason' => 'Audit stale job test',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
        ]);

        $staleJob = MlTrainingJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'training_request_id' => $req->id,
            'status' => 'running',
            'queue_name' => 'training',
            'progress' => 25,
            'attempt' => 1,
            'started_at' => now()->subSeconds(3600),
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
        ]);

        Sanctum::actingAs($adminMl);

        // GET overview must NOT mutate stale jobs or requests
        $overviewRes = $this->getJson('/api/v1/ml/training-center/overview')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertGreaterThanOrEqual(1, (int) $overviewRes->json('data.stale_jobs_count'));
        $this->assertSame('running', $staleJob->fresh()->status);
        $this->assertSame('approved', $req->fresh()->status);

        // Explicit POST recover-stale recovers once and is idempotent on repeat
        $recover1 = $this->postJson('/api/v1/ml/training-center/jobs/recover-stale')
            ->assertOk()
            ->assertJsonPath('status', 'success');
        $this->assertGreaterThanOrEqual(1, (int) $recover1->json('data.recovered_count'));
        $this->assertSame('failed', $staleJob->fresh()->status);
        $this->assertSame('failed', $req->fresh()->status);

        $recover2 = $this->postJson('/api/v1/ml/training-center/jobs/recover-stale')
            ->assertOk()
            ->assertJsonPath('data.recovered_count', 0);
        $this->assertSame([], $recover2->json('data.recovered_job_ids'));
    }

    public function test_publication_eligibility_get_is_pure_read_and_post_evaluates_with_audit(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();

        $dataset = Dataset::query()->create([
            'title' => 'Dataset Eligibility Side Effect Audit',
            'category' => 'kependudukan',
            'source' => 'Test Fixture Source',
            'period_year' => 2024,
            'original_name' => 'audit-pub.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/audit/pub.csv',
            'size_bytes' => 256,
            'checksum' => hash('sha256', 'audit-pub-csv'),
            'status' => 'approved',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'uploaded_by' => $adminMl->id,
        ]);

        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'version_number' => 1,
            'original_name' => 'audit-pub.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/audit/pub.csv',
            'size_bytes' => 256,
            'checksum' => hash('sha256', 'audit-pub-csv'),
            'status' => 'approved',
            'row_count' => 23,
            'uploaded_by' => $adminMl->id,
            'metadata' => [
                'provenance' => ['dataset_classification' => 'TEST_FIXTURE'],
            ],
        ]);

        $model = MlModel::query()->create([
            'name' => 'Audit Pub Model',
            'sector' => 'kependudukan',
            'target' => 'population_cluster',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'algorithm' => 'K-Means',
            'status' => 'active',
        ]);

        $checksum = hash('sha256', 'audit-pub-artifact');
        $version = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'dataset_version_id' => $dsVersion->id,
            'version' => 'v-audit-1',
            'framework' => 'scikit-learn',
            'algorithm' => 'K-Means',
            'pipeline_version' => '2.1.0',
            'status' => MlModelVersion::STATUS_ACTIVE,
            'is_active' => true,
            'checksum' => $checksum,
            'artifact_path' => 'artifacts/kependudukan/v-audit-1.joblib',
        ]);

        $pub = MlPublication::query()->create([
            'publication_uuid' => (string) Str::uuid(),
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'sector_slug' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'ml_model_id' => $model->id,
            'model_version_id' => $version->id,
            'dataset_id' => $dataset->id,
            'dataset_version_id' => $dsVersion->id,
            'publication_status' => MlPublication::STATUS_INTERNAL_ONLY,
            'publication_scope' => MlPublication::SCOPE_PUBLIC_ALL,
            'title' => 'Audit Eligibility Get Side Effect',
            'summary' => 'Audit test',
            'data_period' => '2024',
            'data_source' => 'Test Fixture Source',
            'algorithm' => 'K-Means',
            'pipeline_version' => '2.1.0',
            'methodology' => 'K-Means',
            'limitations' => 'Test fixture',
            'created_by' => $adminMl->id,
        ]);

        Sanctum::actingAs($adminMl);

        // GET eligibility must NOT mutate ml_publications or write audit_logs
        $auditCountBefore = AuditLog::query()->count();
        $this->getJson("/api/v1/ml/publications/{$pub->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.passed', false);

        $freshAfterGet = $pub->fresh();
        $this->assertNull($freshAfterGet?->eligibility_report);
        $this->assertSame(MlPublication::STATUS_INTERNAL_ONLY, $freshAfterGet?->publication_status);
        $this->assertSame($auditCountBefore, AuditLog::query()->count());

        // Explicit POST eligibility performs persisted update and audit logging
        $this->postJson("/api/v1/ml/publications/{$pub->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $freshAfterPost = $pub->fresh();
        $this->assertNotNull($freshAfterPost?->eligibility_report);
        $this->assertSame(MlPublication::STATUS_NOT_PUBLISHABLE, $freshAfterPost?->publication_status);
        $this->assertTrue(
            AuditLog::query()
                ->where('action', 'publication.eligibility_evaluated')
                ->where('auditable_id', $pub->id)
                ->exists()
        );
    }

    public function test_public_home_summary_never_writes_db_cache_even_when_database_store_configured(): void
    {
        PublicHomeSummaryService::invalidateCache();
        $beforeCacheCount = DB::table('cache')->count();

        config(['cache.default' => 'database', 'cache.limiter' => null]);
        Cache::setDefaultDriver('database');
        $this->app->forgetInstance(RateLimiter::class);

        $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertSame($beforeCacheCount, DB::table('cache')->count());
    }

    public function test_pgsql_db_read_only_server_options_enforces_read_only_transactions_on_geoportal_test(): void
    {
        $base = config('database.connections.pgsql');
        $readOnlyConfig = array_merge($base, [
            'server_options' => ['default_transaction_read_only' => 'on'],
        ]);

        config(['database.connections.pgsql_readonly_probe' => $readOnlyConfig]);
        DB::purge('pgsql_readonly_probe');

        try {
            $conn = DB::connection('pgsql_readonly_probe');
            $this->assertSame('geoportal_test', $conn->scalar('SELECT current_database()'));
            $this->assertSame('on', $conn->scalar('SHOW default_transaction_read_only'));
            $this->assertSame(1, (int) $conn->scalar('SELECT 1'));

            $this->expectException(QueryException::class);
            $conn->table('audit_logs')->insert([
                'action' => 'readonly.probe',
                'auditable_type' => 'probe',
                'auditable_id' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::purge('pgsql_readonly_probe');
        }
    }
}
