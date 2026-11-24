<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminMlAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('datasets', function (Blueprint $table) {
            $table->id();
            $table->string('category');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('dataset_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dataset_id');
            $table->timestamps();
        });

        Schema::create('ml_training_requests', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Schema::create('ml_training_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_request_id');
            $table->timestamps();
        });

        Schema::create('ml_models', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Schema::create('ml_model_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ml_model_id');
            $table->timestamps();
        });

        Schema::create('ml_model_approvals', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Schema::create('ml_prediction_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dataset_version_id')->nullable();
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
            $table->timestamps();
        });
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

    public function test_admin_ml_can_access_training_and_model_routes(): void
    {
        $token = $this->tokenFor('admin_ml');

        $this->withToken($token)
            ->getJson('/api/v1/ml/training-requests')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/ml/models')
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
            ->getJson('/api/v1/ml/training-requests')
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v1/audit-logs')
            ->assertForbidden();
    }

    public function test_operator_analis_and_user_do_not_get_admin_ml_access(): void
    {
        foreach (['operator', 'analis', 'user'] as $role) {
            $this->withToken($this->tokenFor($role))
                ->getJson('/api/v1/datasets')
                ->assertForbidden();
        }
    }

    public function test_operator_still_has_prediction_access(): void
    {
        $this->withToken($this->tokenFor('operator'))
            ->getJson('/api/v1/ml/predictions')
            ->assertOk();
    }

    public function test_admin_ml_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/datasets')->assertUnauthorized();
        $this->getJson('/api/v1/ml/training-requests')->assertUnauthorized();
        $this->getJson('/api/v1/audit-logs')->assertUnauthorized();
    }
}
