<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ml_sectors', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 50)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 30)->default('not_ready')->index();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sector_id')->constrained('ml_sectors')->cascadeOnDelete();
            $table->string('slug', 80);
            $table->string('name');
            $table->string('task_type', 40);
            $table->string('target_type', 50)->nullable();
            $table->string('unit')->nullable();
            $table->string('period_scope')->nullable();
            $table->string('region_scope')->nullable();
            $table->jsonb('data_requirements')->nullable();
            $table->jsonb('algorithms')->nullable();
            $table->jsonb('metrics')->nullable();
            $table->jsonb('limitations')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->string('status', 30)->default('not_ready')->index();
            $table->timestamps();

            $table->unique(['sector_id', 'slug']);
            $table->index(['sector_id', 'task_type', 'status']);
        });

        Schema::table('datasets', function (Blueprint $table) {
            $table->foreignId('sector_id')->nullable()->after('category')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();

            $table->index(['sector_id', 'target_id', 'task_type']);
        });

        Schema::table('dataset_versions', function (Blueprint $table) {
            $table->foreignId('sector_id')->nullable()->after('dataset_id')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();
        });

        Schema::table('ml_models', function (Blueprint $table) {
            $table->foreignId('sector_id')->nullable()->after('sector')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();
        });

        Schema::table('ml_model_versions', function (Blueprint $table) {
            $table->foreignId('dataset_version_id')->nullable()->after('ml_model_id')->constrained('dataset_versions')->nullOnDelete();
            $table->foreignId('sector_id')->nullable()->after('dataset_version_id')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();
        });

        Schema::table('ml_training_requests', function (Blueprint $table) {
            $table->foreignId('sector_id')->nullable()->after('ml_model_id')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();
        });

        Schema::table('ml_training_jobs', function (Blueprint $table) {
            $table->foreignId('sector_id')->nullable()->after('training_request_id')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();
        });

        Schema::table('ml_prediction_jobs', function (Blueprint $table) {
            $table->foreignId('sector_id')->nullable()->after('dataset_version_id')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();
        });

        Schema::table('ml_predictions', function (Blueprint $table) {
            $table->foreignId('dataset_version_id')->nullable()->after('prediction_job_id')->constrained('dataset_versions')->nullOnDelete();
            $table->foreignId('sector_id')->nullable()->after('dataset_version_id')->constrained('ml_sectors')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->after('sector_id')->constrained('ml_targets')->nullOnDelete();
            $table->string('task_type', 40)->nullable()->after('target_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('ml_predictions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dataset_version_id');
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });
        Schema::table('ml_prediction_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });
        Schema::table('ml_training_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });
        Schema::table('ml_training_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });
        Schema::table('ml_model_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dataset_version_id');
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });
        Schema::table('ml_models', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });
        Schema::table('dataset_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });
        Schema::table('datasets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sector_id');
            $table->dropConstrainedForeignId('target_id');
            $table->dropColumn('task_type');
        });

        Schema::dropIfExists('ml_targets');
        Schema::dropIfExists('ml_sectors');
    }
};
