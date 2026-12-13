<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminMlAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::beginTransaction();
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
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function tokenFor(string $role): string
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return $user->createToken('admin-ml-test')->plainTextToken;
    }

    public function test_admin_ml_can_access_admin_ml_dataset_route(): void
    {
        $this->withToken($this->tokenFor('admin_ml'))
            ->getJson('/api/v1/datasets')
            ->assertOk();
    }

    public function test_admin_ml_can_access_summary_training_and_model_routes(): void
    {
        $token = $this->tokenFor('admin_ml');

        $this->withToken($token)
            ->getJson('/api/v1/ml/summary')
            ->assertOk()
            ->assertJsonStructure([
                'status',
                'data' => ['sectors', 'datasets', 'training', 'models', 'predictions', 'audit'],
            ]);

        $this->withToken($token)
            ->getJson('/api/v1/ml/training-requests')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/ml/models')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/ml/model-approvals')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/audit-logs')
            ->assertOk();
    }

    public function test_regular_admin_cannot_access_admin_ml_routes(): void
    {
        $token = $this->tokenFor('admin');

        $this->withToken($token)
            ->getJson('/api/v1/datasets')
            ->assertForbidden();

        $this->withToken($token)
            ->postJson('/api/v1/datasets/upload', [])
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/ml/summary')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/ml/training-requests')
            ->assertForbidden();

        $this->withToken($token)
            ->postJson('/api/v1/ml/training-requests', [])
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/ml/models')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/ml/model-approvals')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/audit-logs')
            ->assertForbidden();
    }

    public function test_operator_analis_and_user_do_not_get_admin_ml_access(): void
    {
        foreach (['operator', 'analis', 'user'] as $role) {
            $token = $this->tokenFor($role);

            $this->withToken($token)
                ->getJson('/api/v1/datasets')
                ->assertForbidden();

            $this->withToken($token)
                ->getJson('/api/v1/ml/summary')
                ->assertForbidden();

            $this->withToken($token)
                ->getJson('/api/v1/ml/training-requests')
                ->assertForbidden();

            $this->withToken($token)
                ->getJson('/api/v1/ml/models')
                ->assertForbidden();

            $this->withToken($token)
                ->getJson('/api/v1/audit-logs')
                ->assertForbidden();
        }
    }

    public function test_analis_and_user_cannot_access_prediction_jobs(): void
    {
        foreach (['analis', 'user'] as $role) {
            $token = $this->tokenFor($role);

            $this->withToken($token)
                ->getJson('/api/v1/ml/predictions')
                ->assertForbidden();

            $this->withToken($token)
                ->postJson('/api/v1/ml/predictions', [])
                ->assertForbidden();
        }
    }

    public function test_operator_still_has_prediction_access(): void
    {
        $this->withToken($this->tokenFor('operator'))
            ->getJson('/api/v1/ml/predictions')
            ->assertOk();
    }

    public function test_only_regular_admin_can_assign_admin_ml_role(): void
    {
        $targetUser = User::factory()->create();
        $adminToken = $this->tokenFor('admin');

        $this->withToken($adminToken)
            ->patchJson("/api/v1/users/{$targetUser->id}/role", ['role' => 'admin_ml'])
            ->assertOk()
            ->assertJsonPath('data.role', 'admin_ml');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.role_change',
            'auditable_id' => $targetUser->id,
        ]);

        foreach (['admin_ml', 'operator', 'analis', 'user'] as $nonAdminRole) {
            Auth::forgetGuards();
            $this->withToken($this->tokenFor($nonAdminRole))
                ->patchJson("/api/v1/users/{$targetUser->id}/role", ['role' => 'user'])
                ->assertForbidden();
        }
    }

    public function test_admin_ml_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/datasets')->assertUnauthorized();
        $this->getJson('/api/v1/ml/summary')->assertUnauthorized();
        $this->getJson('/api/v1/ml/training-requests')->assertUnauthorized();
        $this->getJson('/api/v1/ml/models')->assertUnauthorized();
        $this->getJson('/api/v1/ml/predictions')->assertUnauthorized();
        $this->getJson('/api/v1/audit-logs')->assertUnauthorized();
    }
}
