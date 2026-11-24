<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('datasets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 50)->index();
            $table->string('title');
            $table->string('source')->nullable();
            $table->smallInteger('period_year')->nullable()->index();
            $table->string('region_scope')->nullable();
            $table->string('status', 30)->default('draft')->index();
            $table->string('original_name');
            $table->string('format', 20);
            $table->string('disk', 30)->default('private');
            $table->string('stored_path');
            $table->unsignedBigInteger('size_bytes');
            $table->string('checksum', 64)->unique();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('dataset_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained('datasets')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('original_name');
            $table->string('format', 20);
            $table->string('disk', 30)->default('private');
            $table->string('stored_path');
            $table->unsignedBigInteger('size_bytes');
            $table->string('checksum', 64);
            $table->unsignedBigInteger('row_count')->nullable();
            $table->string('status', 30)->default('uploaded')->index();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->unique(['dataset_id', 'version_number']);
            $table->unique(['dataset_id', 'checksum']);
        });

        Schema::create('dataset_validation_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_version_id')->constrained('dataset_versions')->cascadeOnDelete();
            $table->string('validator', 50)->default('configurable');
            $table->string('status', 30)->index();
            $table->unsignedBigInteger('checked_rows')->default(0);
            $table->unsignedBigInteger('valid_rows')->default(0);
            $table->unsignedBigInteger('invalid_rows')->default(0);
            $table->jsonb('column_report')->nullable();
            $table->jsonb('anomalies')->nullable();
            $table->jsonb('recommendations')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['dataset_version_id', 'status']);
        });

        Schema::create('dataset_imports', function (Blueprint $table) {
            $table->id();
            $table->uuid('transaction_id')->unique();
            $table->foreignId('dataset_version_id')->constrained('dataset_versions')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('target_table', 100);
            $table->string('import_type', 30)->default('replace');
            $table->string('status', 30)->default('queued')->index();
            $table->unsignedBigInteger('rows_read')->default(0);
            $table->unsignedBigInteger('rows_imported')->default(0);
            $table->unsignedBigInteger('rows_skipped')->default(0);
            $table->unsignedBigInteger('rows_failed')->default(0);
            $table->jsonb('error_summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['dataset_version_id', 'status']);
        });

        Schema::create('ml_models', function (Blueprint $table) {
            $table->id();
            $table->string('sector', 50)->index();
            $table->string('name');
            $table->string('target');
            $table->string('status', 30)->default('registered')->index();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->unique(['sector', 'name', 'target']);
        });

        Schema::create('ml_model_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ml_model_id')->constrained('ml_models')->cascadeOnDelete();
            $table->string('version', 100);
            $table->string('disk', 30)->default('private');
            $table->string('artifact_path');
            $table->string('checksum', 64);
            $table->string('framework', 50)->nullable();
            $table->jsonb('parameters')->nullable();
            $table->jsonb('metrics')->nullable();
            $table->string('status', 30)->default('candidate')->index();
            $table->boolean('is_active')->default(false)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['ml_model_id', 'version']);
            $table->unique(['ml_model_id', 'checksum']);
        });

        Schema::create('ml_training_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ml_model_id')->constrained('ml_models')->cascadeOnDelete();
            $table->foreignId('dataset_version_id')->nullable()->constrained('dataset_versions')->nullOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->string('status', 30)->default('pending')->index();
            $table->text('reason')->nullable();
            $table->jsonb('parameters')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['ml_model_id', 'status']);
        });

        Schema::create('ml_training_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('job_uuid')->unique();
            $table->foreignId('training_request_id')->constrained('ml_training_requests')->cascadeOnDelete();
            $table->foreignId('candidate_model_version_id')->nullable()->constrained('ml_model_versions')->nullOnDelete();
            $table->string('status', 30)->default('queued')->index();
            $table->string('queue_name', 100)->nullable();
            $table->unsignedSmallInteger('progress')->default(0);
            $table->unsignedInteger('attempt')->default(0);
            $table->jsonb('payload')->nullable();
            $table->jsonb('result')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['training_request_id', 'status']);
        });

        Schema::create('ml_prediction_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('job_uuid')->unique();
            $table->foreignId('dataset_import_id')->nullable()->constrained('dataset_imports')->nullOnDelete();
            $table->foreignId('dataset_version_id')->constrained('dataset_versions')->cascadeOnDelete();
            $table->foreignId('model_version_id')->nullable()->constrained('ml_model_versions')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sector', 50)->index();
            $table->string('period', 30)->nullable();
            $table->string('status', 30)->default('queued')->index();
            $table->string('queue_name', 100)->nullable();
            $table->unsignedSmallInteger('progress')->default(0);
            $table->unsignedInteger('attempt')->default(0);
            $table->jsonb('payload')->nullable();
            $table->jsonb('result')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['dataset_version_id', 'status']);
        });

        Schema::create('ml_predictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prediction_job_id')->constrained('ml_prediction_jobs')->cascadeOnDelete();
            $table->foreignId('model_version_id')->nullable()->constrained('ml_model_versions')->nullOnDelete();
            $table->string('region_code', 20)->nullable()->index();
            $table->string('region_name')->nullable();
            $table->string('period', 30)->nullable();
            $table->string('prediction_type', 100);
            $table->jsonb('output');
            $table->timestamps();

            $table->index(['prediction_job_id', 'region_code']);
        });

        Schema::create('ml_model_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_version_id')->constrained('ml_model_versions')->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->string('status', 30)->default('pending')->index();
            $table->text('reason')->nullable();
            $table->jsonb('snapshot')->nullable();
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['model_version_id', 'status']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 100)->index();
            $table->string('auditable_type', 200);
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->jsonb('changes')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['actor_id', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('ml_model_approvals');
        Schema::dropIfExists('ml_predictions');
        Schema::dropIfExists('ml_prediction_jobs');
        Schema::dropIfExists('ml_training_jobs');
        Schema::dropIfExists('ml_training_requests');
        Schema::dropIfExists('ml_model_versions');
        Schema::dropIfExists('ml_models');
        Schema::dropIfExists('dataset_imports');
        Schema::dropIfExists('dataset_validation_results');
        Schema::dropIfExists('dataset_versions');
        Schema::dropIfExists('datasets');
    }
};
