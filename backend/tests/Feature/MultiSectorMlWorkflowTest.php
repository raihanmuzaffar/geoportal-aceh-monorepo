<?php

namespace Tests\Feature;

use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MultiSectorMlWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Config::set('services.ml.timeout', 30);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::beginTransaction();
        } else {
            $this->createSchema();
        }
        (new MlSectorSeeder)->run();

        $kesehatan = MlSector::query()->where('slug', 'kesehatan')->firstOrFail();
        $pertanian = MlSector::query()->where('slug', 'pertanian')->firstOrFail();

        MlTarget::query()->updateOrCreate(
            ['sector_id' => $kesehatan->id, 'slug' => 'health_risk_classification'],
            [
                'name' => 'Klasifikasi Risiko Kesehatan (Legacy)',
                'task_type' => 'classification',
                'status' => 'deprecated',
                'metadata' => ['legacy' => true],
            ],
        );

        MlTarget::query()->updateOrCreate(
            ['sector_id' => $pertanian->id, 'slug' => 'agricultural_productivity'],
            [
                'name' => 'Prediksi Produktivitas Pertanian (Legacy)',
                'task_type' => 'regression',
                'status' => 'deprecated',
                'metadata' => ['legacy' => true],
            ],
        );
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function createSchema(): void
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
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('task_type', 40)->nullable();
            $table->string('version', 100);
            $table->string('disk', 30)->default('private');
            $table->string('artifact_path');
            $table->string('checksum', 64);
            $table->string('framework', 50)->nullable();
            $table->json('parameters')->nullable();
            $table->json('metrics')->nullable();
            $table->string('status', 30)->default('candidate');
            $table->boolean('is_active')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('activated_by')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('retired_at')->nullable();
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

        return $user->createToken('admin-ml-multisector')->plainTextToken;
    }

    public function test_unvalidated_or_invalid_health_dataset_cannot_enter_training(): void
    {
        $token = $this->adminMlToken();

        // Missing kategori_risiko fails validation
        $badHealthCsv = "kode_wilayah,nama_wilayah,jumlah_faskes\n1101,Simeulue,2\n";
        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'kesehatan',
            'target_slug' => 'health_region_cluster',
            'title' => 'Kesehatan Tanpa Target',
            'file' => UploadedFile::fake()->createWithContent('bad_health.csv', $badHealthCsv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $versionId = $upload->json('data.version.id');
        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        $this->withToken($token)
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DATASET_NOT_VALIDATED');
    }

    public function test_training_rejects_disallowed_parameters_and_mismatched_target(): void
    {
        $token = $this->adminMlToken();
        $rows = ['kode_wilayah,nama_wilayah,komoditas,luas_panen_ha,produktivitas,tahun'];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = '1101,Simeulue,Padi,'.(4000 + $i * 50).','.(4.5 + $i * 0.1).',2024';
        }
        $csv = implode("\n", $rows)."\n";

        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pertanian',
            'target_slug' => 'agricultural_productivity',
            'title' => 'Pertanian Valid',
            'source' => 'Dinas Pertanian Aceh',
            'file' => UploadedFile::fake()->createWithContent('agri.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $versionId = $upload->json('data.version.id');
        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');

        $this->withToken($token)
            ->postJson("/api/v1/datasets/versions/{$versionId}/approve")
            ->assertOk();

        // Wrong parameter
        $this->withToken($token)
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
                'parameters' => ['n_estimators' => 99999],
            ])
            ->assertStatus(422);

        // Wrong target for dataset
        $this->withToken($token)
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
                'target_slug' => 'population_cluster',
            ])
            ->assertStatus(422);
    }

    public function test_deprecated_agriculture_target_cannot_start_training(): void
    {
        Http::fake();
        $token = $this->adminMlToken();
        $rows = ['kode_wilayah,nama_wilayah,komoditas,luas_panen_ha,produktivitas,tahun'];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = '1111,Aceh Utara,Padi,'.(15000 + $i * 100).','.(5.0 + $i * 0.05).','.(2015 + $i);
        }

        $upload = $this->withToken($token)->post('/api/v1/datasets/upload', [
            'category' => 'pertanian',
            'target_slug' => 'agricultural_productivity',
            'title' => 'Produktivitas Padi Aceh',
            'source' => 'BPS Provinsi Aceh',
            'description' => 'Data historis produktivitas padi',
            'file' => UploadedFile::fake()->createWithContent('padi.csv', implode("\n", $rows)."\n"),
        ], ['Accept' => 'application/json'])->assertCreated();

        $versionId = $upload->json('data.version.id');
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/validate")->assertOk()->assertJsonPath('data.status', 'passed');
        $this->withToken($token)->postJson("/api/v1/datasets/versions/{$versionId}/approve")->assertOk();

        $this->withToken($token)->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $versionId,
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        Http::assertNothingSent();
    }
}
