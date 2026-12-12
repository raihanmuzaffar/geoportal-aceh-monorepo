<?php

namespace Tests\Feature;

use App\Jobs\RunSectorTrainingJob;
use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\Province;
use App\Models\Regency;
use App\Models\School;
use App\Models\User;
use App\Services\MlTrainingDispatchService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Stage7r3AcceptanceVerificationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Stage 7R.3 acceptance tests require PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::scalar('SELECT current_database()'));
        $this->seed(MlSectorSeeder::class);
    }

    private function createUserWithRole(string $role): User
    {
        $user = User::factory()->create([
            'password' => 'stage7r3-pass-123',
        ]);
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    public function test_g3_token_expiry_and_six_role_authorization_matrix_and_security_guards(): void
    {
        // 1. Token issuance & expiry check
        $admin = $this->createUserWithRole('admin');
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'stage7r3-pass-123',
        ])->assertOk();
        $token = (string) $loginRes->json('access_token');

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/user')
            ->assertOk()
            ->assertJsonPath('role', 'admin');

        // Force token expiration in personal_access_tokens -> must return 401
        DB::table('personal_access_tokens')
            ->where('tokenable_id', $admin->id)
            ->update(['expires_at' => now()->subMinute()]);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/user')
            ->assertUnauthorized();

        // 2. Six-role authorization matrix across endpoint groups
        $user = $this->createUserWithRole('user');
        $analis = $this->createUserWithRole('analis');
        $operator = $this->createUserWithRole('operator');
        $adminMl = $this->createUserWithRole('admin_ml');

        // Unauthenticated
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();
        $this->getJson('/api/v1/ml/summary')->assertUnauthorized();
        $this->getJson('/api/v1/users')->assertUnauthorized();

        // Admin cannot access Admin ML workspace/datasets/ml audit logs
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/ml/summary')->assertForbidden();
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/ml/training-center/overview')->assertForbidden();
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/datasets')->assertForbidden();
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/audit-logs')->assertForbidden();

        // Non-admin roles cannot access /api/v1/users
        foreach ([$user, $analis, $operator, $adminMl] as $actor) {
            $this->actingAs($actor, 'sanctum')->getJson('/api/v1/users')->assertForbidden();
        }
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/users')->assertOk();

        // Admin ML & user & analis cannot write sector CRUD
        foreach ([$adminMl, $user, $analis] as $actor) {
            $this->actingAs($actor, 'sanctum')->postJson('/api/v1/pendidikan/schools', [
                'name' => 'Blocked School',
                'level' => 'SD',
                'status' => 'Negeri',
                'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
            ])->assertForbidden();
        }

        // User cannot access admin ml-monitoring
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/dashboard/ml-monitoring')->assertForbidden();
        foreach ([$admin, $adminMl, $operator, $analis] as $actor) {
            $this->actingAs($actor, 'sanctum')->getJson('/api/v1/dashboard/ml-monitoring')->assertOk();
        }

        // 3. Mass assignment guards
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Mass Assign Probe',
            'email' => 'mass-assign@example.test',
            'password' => 'secure-pass-123',
            'password_confirmation' => 'secure-pass-123',
            'role' => 'admin',
        ])->assertUnprocessable()->assertJsonValidationErrors(['role']);

        $filledUser = new User;
        $filledUser->fill(['name' => 'Test', 'email' => 'fill@example.test', 'password' => 'secret123', 'role' => 'admin']);
        $this->assertNull($filledUser->getAttribute('role'));

        // Protected publication columns throw MassAssignmentException on existing persisted record
        $pubModel = new MlPublication;
        $pubModel->exists = true;
        $massAssignBlocked = false;
        try {
            $pubModel->fill(['publication_status' => MlPublication::STATUS_PUBLISHED]);
        } catch (MassAssignmentException) {
            $massAssignBlocked = true;
        }
        $this->assertTrue($massAssignBlocked);

        // 4. SQL injection & wildcard sanitization in search + error envelope header verification
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Request-Id', 'g3-sqli-check-01')
            ->getJson("/api/v1/pendidikan/schools?search=' OR 1=1 -- %_")
            ->assertOk();

        $errRes = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Request-Id', 'g3-err-check-02')
            ->getJson('/api/v1/pendidikan/schools/999999999')
            ->assertNotFound()
            ->assertHeader('X-Request-Id', 'g3-err-check-02')
            ->assertHeader('X-Correlation-ID', 'g3-err-check-02');
        $this->assertStringNotContainsString('SQLSTATE', $errRes->getContent());
        $this->assertStringNotContainsString('password', $errRes->getContent());
    }

    public function test_g6_full_crud_lifecycle_with_validation_rbac_audit_and_region_fk_on_geoportal_test(): void
    {
        $admin = $this->createUserWithRole('admin');
        $operator = $this->createUserWithRole('operator');
        $analis = $this->createUserWithRole('analis');

        $prov = Province::query()->firstOrCreate(
            ['kode_provinsi' => '11'],
            ['nama_provinsi' => 'Aceh']
        );
        $reg = Regency::query()->firstOrCreate(
            ['kode_kabupaten_kota' => '11.71'],
            [
                'province_id' => $prov->id,
                'nama_kabupaten_kota' => 'Kota Banda Aceh',
                'tipe_wilayah' => 'Kota',
            ]
        );

        // Create invalid (422)
        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/pendidikan/schools', ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'level', 'status', 'location']);

        // Create valid (201) + audit log
        $createRes = $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pendidikan/schools', [
            'name' => 'SDN 7R3 Uji',
            'level' => 'SD',
            'status' => 'Negeri',
            'regency_id' => $reg->id,
            'location' => ['type' => 'Point', 'coordinates' => [95.3238, 5.5483]],
        ])->assertCreated();

        $schoolId = (int) $createRes->json('data.id');
        $this->assertGreaterThan(0, $schoolId);
        $this->assertTrue(AuditLog::query()->where('action', 'sector.pendidikan.create')->where('auditable_id', $schoolId)->exists());

        // Read list / detail / filter / empty search
        $this->actingAs($analis, 'sanctum')
            ->getJson('/api/v1/pendidikan/schools?level=SD&status=Negeri')
            ->assertOk()
            ->assertJsonFragment(['name' => 'SDN 7R3 Uji']);

        $this->actingAs($analis, 'sanctum')
            ->getJson("/api/v1/pendidikan/schools/{$schoolId}")
            ->assertOk()
            ->assertJsonPath('data.region.regency.kode_kabupaten_kota', '11.71');

        // Update valid (PATCH) + invalid (422) + forbidden (403)
        $this->actingAs($analis, 'sanctum')
            ->patchJson("/api/v1/pendidikan/schools/{$schoolId}", ['name' => 'Blocked Update'])
            ->assertForbidden();

        $this->actingAs($operator, 'sanctum')
            ->patchJson("/api/v1/pendidikan/schools/{$schoolId}", ['level' => 'INVALID'])
            ->assertUnprocessable();

        $this->actingAs($operator, 'sanctum')
            ->patchJson("/api/v1/pendidikan/schools/{$schoolId}", ['name' => 'SDN 7R3 Revisi'])
            ->assertOk()
            ->assertJsonPath('data.name', 'SDN 7R3 Revisi');

        // Delete: operator blocked (403), admin allowed (200) + audit trail
        $this->actingAs($operator, 'sanctum')
            ->deleteJson("/api/v1/pendidikan/schools/{$schoolId}")
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/pendidikan/schools/{$schoolId}")
            ->assertNoContent();

        $this->assertNull(School::query()->find($schoolId));
        $this->assertTrue(AuditLog::query()->where('action', 'sector.pendidikan.delete')->where('auditable_id', $schoolId)->exists());
    }

    public function test_g8_dispatch_idempotency_and_maker_checker_model_governance_on_geoportal_test(): void
    {
        Bus::fake();

        $adminMlA = $this->createUserWithRole('admin_ml');
        $adminMlB = $this->createUserWithRole('admin_ml');
        $sector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'education_indicator_rf')->firstOrFail();

        $model = MlModel::query()->create([
            'name' => 'Education RF 7R3',
            'sector' => 'pendidikan',
            'target' => 'education_indicator_rf',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'algorithm' => 'RandomForestRegressor',
            'status' => 'registered',
        ]);

        $req = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'requested_by' => $adminMlA->id,
            'status' => 'approved',
            'decided_by' => $adminMlB->id,
            'decided_at' => now(),
            'reason' => 'G8 idempotency verification',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'regression',
        ]);

        $job = MlTrainingJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'training_request_id' => $req->id,
            'status' => 'queued',
            'queue_name' => 'training',
            'progress' => 0,
            'attempt' => 1,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'regression',
        ]);

        /** @var MlTrainingDispatchService $dispatcher */
        $dispatcher = app(MlTrainingDispatchService::class);

        // First dispatch claims & queues job; second immediate dispatch is idempotent (false, no duplicate)
        $this->assertTrue($dispatcher->dispatch($job->id));
        $this->assertFalse($dispatcher->dispatch($job->id));
        Bus::assertDispatchedTimes(RunSectorTrainingJob::class, 1);

        // Self-approval blocked for activation (maker == checker -> 422)
        $version = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'training_job_id' => $job->id,
            'version' => 'v7r3-cand-1',
            'framework' => 'scikit-learn',
            'algorithm' => 'RandomForestRegressor',
            'pipeline_version' => '2.1.0',
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
            'checksum' => hash('sha256', 'missing-artifact'),
            'artifact_path' => 'artifacts/pendidikan/nonexistent-7r3.joblib',
            'created_by' => $adminMlA->id,
        ]);

        $this->actingAs($adminMlA, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$version->id}/approve", ['reason' => 'Self approve test'])
            ->assertStatus(422);
    }
}
