<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminAccountSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AdminAccountSeederTest extends TestCase
{
    private const ADMIN_EMAIL = 'admin@geoportal-aceh.local';

    private const ADMIN_ML_EMAIL = 'admin.ml@geoportal-aceh.local';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::beginTransaction();
            $this->configureValidAccounts();
            return;
        }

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
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status')->default('not_ready');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sector_id');
            $table->string('slug');
            $table->string('name');
            $table->string('task_type');
            $table->string('status')->default('not_ready');
            $table->timestamps();
        });

        Schema::create('datasets', function (Blueprint $table) {
            $table->id();
            $table->string('category');
            $table->string('title');
            $table->string('status')->default('draft');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('dataset_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dataset_id');
            $table->string('status')->default('uploaded');
            $table->timestamps();
        });

        Schema::create('ml_training_requests', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('ml_training_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_request_id');
            $table->string('status')->default('queued');
            $table->timestamps();
        });

        Schema::create('ml_models', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Schema::create('ml_model_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ml_model_id');
            $table->string('status')->default('candidate');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::create('ml_model_approvals', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('ml_prediction_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dataset_version_id')->nullable();
            $table->string('status')->default('queued');
            $table->timestamps();
        });

        Schema::create('ml_predictions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('prediction_job_id');
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action')->nullable();
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->json('changes')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });

        $this->configureValidAccounts();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function configureValidAccounts(
        string $adminPassword = 'TestAdminPass123!',
        string $adminMlPassword = 'TestAdminMlPass123!'
    ): void {
        config()->set('seeding.admin_account', [
            'admin' => [
                'name' => 'Administrator Geoportal',
                'email' => self::ADMIN_EMAIL,
                'password' => $adminPassword,
                'role' => 'admin',
            ],
            'admin_ml' => [
                'name' => 'Administrator ML',
                'email' => self::ADMIN_ML_EMAIL,
                'password' => $adminMlPassword,
                'role' => 'admin_ml',
            ],
        ]);
    }

    public function test_seeder_creates_admin_and_admin_ml_with_hashed_passwords_and_active_status(): void
    {
        $this->seed(AdminAccountSeeder::class);

        $this->assertDatabaseCount('users', 2);

        $admin = User::query()->where('email', self::ADMIN_EMAIL)->firstOrFail();
        $adminMl = User::query()->where('email', self::ADMIN_ML_EMAIL)->firstOrFail();

        $this->assertSame('Administrator Geoportal', $admin->name);
        $this->assertSame('admin', $admin->role);
        $this->assertNotNull($admin->email_verified_at);
        $this->assertNotSame('TestAdminPass123!', $admin->password);
        $this->assertTrue(Hash::check('TestAdminPass123!', $admin->password));

        $this->assertSame('Administrator ML', $adminMl->name);
        $this->assertSame('admin_ml', $adminMl->role);
        $this->assertNotNull($adminMl->email_verified_at);
        $this->assertNotSame('TestAdminMlPass123!', $adminMl->password);
        $this->assertTrue(Hash::check('TestAdminMlPass123!', $adminMl->password));
    }

    public function test_seeded_accounts_can_login_and_wrong_passwords_fail(): void
    {
        $this->seed(AdminAccountSeeder::class);

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'email' => self::ADMIN_EMAIL,
            'password' => 'TestAdminPass123!',
        ]);

        $adminLogin->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email', self::ADMIN_EMAIL)
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonMissingPath('data.password');

        $this->assertIsString($adminLogin->json('access_token'));

        $adminMlLogin = $this->postJson('/api/v1/auth/login', [
            'email' => self::ADMIN_ML_EMAIL,
            'password' => 'TestAdminMlPass123!',
        ]);

        $adminMlLogin->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email', self::ADMIN_ML_EMAIL)
            ->assertJsonPath('data.role', 'admin_ml')
            ->assertJsonMissingPath('data.password');

        $this->assertIsString($adminMlLogin->json('access_token'));

        $this->postJson('/api/v1/auth/login', [
            'email' => self::ADMIN_EMAIL,
            'password' => 'WrongPassword123!',
        ])->assertStatus(422);
    }

    public function test_seeder_is_idempotent_and_preserves_existing_passwords(): void
    {
        $this->seed(AdminAccountSeeder::class);

        $originalAdminHash = User::query()->where('email', self::ADMIN_EMAIL)->value('password');
        $originalAdminMlHash = User::query()->where('email', self::ADMIN_ML_EMAIL)->value('password');

        $this->configureValidAccounts('RotatedPassShouldNotOverwrite1!', 'RotatedMlPassShouldNotOverwrite1!');
        $this->seed(AdminAccountSeeder::class);

        $this->assertDatabaseCount('users', 2);

        $admin = User::query()->where('email', self::ADMIN_EMAIL)->firstOrFail();
        $adminMl = User::query()->where('email', self::ADMIN_ML_EMAIL)->firstOrFail();

        $this->assertSame($originalAdminHash, $admin->password);
        $this->assertSame($originalAdminMlHash, $adminMl->password);
        $this->assertTrue(Hash::check('TestAdminPass123!', $admin->password));
        $this->assertFalse(Hash::check('RotatedPassShouldNotOverwrite1!', $admin->password));

        $this->postJson('/api/v1/auth/login', [
            'email' => self::ADMIN_EMAIL,
            'password' => 'TestAdminPass123!',
        ])->assertOk();
    }

    public function test_seeder_rejects_missing_or_short_passwords_and_duplicate_emails(): void
    {
        $this->configureValidAccounts('', 'TestAdminMlPass123!');
        try {
            $this->seed(AdminAccountSeeder::class);
            $this->fail('Expected RuntimeException for missing ADMIN_PASSWORD.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ADMIN_PASSWORD', $e->getMessage());
        }

        $this->configureValidAccounts('short', 'TestAdminMlPass123!');
        try {
            $this->seed(AdminAccountSeeder::class);
            $this->fail('Expected RuntimeException for short ADMIN_PASSWORD.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('minimal 8 karakter', $e->getMessage());
        }

        config()->set('seeding.admin_account.admin.email', self::ADMIN_EMAIL);
        config()->set('seeding.admin_account.admin.password', 'TestAdminPass123!');
        config()->set('seeding.admin_account.admin_ml.email', self::ADMIN_EMAIL);
        config()->set('seeding.admin_account.admin_ml.password', 'TestAdminMlPass123!');

        try {
            $this->seed(AdminAccountSeeder::class);
            $this->fail('Expected RuntimeException for duplicate ADMIN_EMAIL and ADMIN_ML_EMAIL.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak boleh sama', $e->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_rejects_role_conflict_and_prevents_downgrading_existing_user_role(): void
    {
        $existing = User::query()->create([
            'name' => 'Existing Super Admin',
            'email' => self::ADMIN_ML_EMAIL,
            'password' => Hash::make('ExistingSecret123!'),
        ]);
        $existing->forceFill([
            'role' => 'admin',
            'email_verified_at' => now(),
        ])->save();

        try {
            $this->seed(AdminAccountSeeder::class);
            $this->fail('Expected RuntimeException on role conflict/downgrade.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Konflik role', $e->getMessage());
        }

        $existing->refresh();
        $this->assertSame('admin', $existing->role);
        $this->assertTrue(Hash::check('ExistingSecret123!', $existing->password));
        $this->assertDatabaseMissing('users', ['email' => self::ADMIN_EMAIL]);
    }

    private function withFreshBearerToken(?string $token): self
    {
        Auth::forgetGuards();

        if ($token === null) {
            return $this->withoutHeader('Authorization');
        }

        return $this->withToken($token);
    }

    public function test_role_authorization_boundaries_are_enforced_between_admin_and_admin_ml(): void
    {
        $this->seed(AdminAccountSeeder::class);

        $regularUser = User::factory()->create();
        $regularUser->forceFill(['role' => 'user'])->save();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => self::ADMIN_EMAIL,
            'password' => 'TestAdminPass123!',
        ])->assertOk()->json('access_token');

        $adminMlToken = $this->postJson('/api/v1/auth/login', [
            'email' => self::ADMIN_ML_EMAIL,
            'password' => 'TestAdminMlPass123!',
        ])->assertOk()->json('access_token');

        // Admin biasa: dapat mengakses dashboard & manajemen user, tetapi ditolak di modul Admin ML.
        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/dashboard')->assertOk();
        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/users')->assertOk();
        $this->withFreshBearerToken($adminToken)->patchJson("/api/v1/users/{$regularUser->id}/role", [
            'role' => 'operator',
        ])->assertOk();

        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/datasets')->assertForbidden();
        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/ml/summary')->assertForbidden();
        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/ml/models')->assertForbidden();
        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/ml/training-requests')->assertForbidden();
        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/ml/model-approvals')->assertForbidden();
        $this->withFreshBearerToken($adminToken)->getJson('/api/v1/audit-logs')->assertForbidden();

        // Admin ML: dapat mengakses modul ML & datasets, tetapi ditolak di manajemen user admin biasa.
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/dashboard')->assertOk();
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/datasets')->assertOk();
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/ml/summary')->assertOk();
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/ml/models')->assertOk();
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/ml/training-requests')->assertOk();
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/ml/model-approvals')->assertOk();
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/ml/predictions')->assertOk();
        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/audit-logs')->assertOk();

        $this->withFreshBearerToken($adminMlToken)->getJson('/api/v1/users')->assertForbidden();
        $this->withFreshBearerToken($adminMlToken)->patchJson("/api/v1/users/{$regularUser->id}/role", [
            'role' => 'admin',
        ])->assertForbidden();

        // User biasa: tidak memiliki hak akses administrator biasa maupun Admin ML.
        $userToken = $regularUser->createToken('regular-user-test')->plainTextToken;
        $this->withFreshBearerToken($userToken)->getJson('/api/v1/dashboard')->assertOk();
        $this->withFreshBearerToken($userToken)->getJson('/api/v1/users')->assertForbidden();
        $this->withFreshBearerToken($userToken)->getJson('/api/v1/datasets')->assertForbidden();
        $this->withFreshBearerToken($userToken)->getJson('/api/v1/ml/summary')->assertForbidden();
        $this->withFreshBearerToken($userToken)->getJson('/api/v1/audit-logs')->assertForbidden();

        // Token tidak valid atau tanpa autentikasi: ditolak (401).
        $this->withFreshBearerToken(null)->getJson('/api/v1/dashboard')->assertUnauthorized();
        $this->withFreshBearerToken('999|invalid-sanctum-token')->getJson('/api/v1/dashboard')->assertUnauthorized();
        $this->withFreshBearerToken('invalid-plain-token')->getJson('/api/v1/users')->assertUnauthorized();
        $this->withFreshBearerToken('999|invalid-sanctum-token')->getJson('/api/v1/ml/summary')->assertUnauthorized();
    }
}
