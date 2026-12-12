<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ml_publications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('publication_uuid')->unique();

            $table->foreignId('sector_id')->constrained('ml_sectors')->restrictOnDelete();
            $table->foreignId('target_id')->constrained('ml_targets')->restrictOnDelete();
            $table->foreignId('ml_model_id')->constrained('ml_models')->restrictOnDelete();
            $table->foreignId('model_version_id')->constrained('ml_model_versions')->restrictOnDelete();
            $table->foreignId('dataset_id')->nullable()->constrained('datasets')->nullOnDelete();
            $table->foreignId('dataset_version_id')->constrained('dataset_versions')->restrictOnDelete();
            $table->foreignId('training_job_id')->nullable()->constrained('ml_training_jobs')->nullOnDelete();
            $table->foreignId('prediction_job_id')->nullable()->constrained('ml_prediction_jobs')->nullOnDelete();

            $table->string('sector_slug', 50)->index();
            $table->string('target_slug', 100)->index();
            $table->string('publication_status', 40)->default('NOT_PUBLISHABLE')->index();
            $table->string('publication_scope', 40)->default('public_all');

            $table->string('title', 255);
            $table->text('summary');
            $table->string('data_period', 60);
            $table->string('data_source', 255);
            $table->string('algorithm', 80);
            $table->string('pipeline_version', 30);
            $table->text('methodology');
            $table->text('limitations');
            $table->string('spatial_coverage', 150)->nullable();

            $table->boolean('has_geojson')->default(false);
            $table->string('geojson_disk', 30)->nullable();
            $table->string('geojson_path', 255)->nullable();
            $table->unsignedInteger('geojson_feature_count')->default(0);

            $table->jsonb('evaluation_summary')->nullable();
            $table->jsonb('eligibility_report')->nullable();
            $table->jsonb('public_payload')->nullable();

            $table->timestamp('analyzed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable()->index();
            $table->timestamp('suppressed_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('suppressed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('suppression_reason')->nullable();

            $table->boolean('is_latest_for_target')->default(false)->index();
            $table->timestamps();

            $table->index(['sector_slug', 'publication_status']);
            $table->index(['target_slug', 'publication_status']);
            $table->index(['model_version_id', 'publication_status']);
        });

        Schema::create('ml_publication_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('publication_id')->constrained('ml_publications')->cascadeOnDelete();
            $table->string('action', 40);
            $table->string('status', 30)->default('pending')->index();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->jsonb('eligibility_snapshot')->nullable();
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['publication_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
ALTER TABLE ml_publications ADD CONSTRAINT ml_publications_status_allowed CHECK (
    publication_status IN (
        'APPROVED_PENDING_PUBLICATION',
        'PUBLISHED',
        'INTERNAL_ONLY',
        'SUPPRESSED',
        'NOT_PUBLISHABLE'
    )
)
SQL);

            DB::statement(<<<'SQL'
ALTER TABLE ml_publications ADD CONSTRAINT ml_publications_scope_allowed CHECK (
    publication_scope IN (
        'public_all',
        'home_only',
        'analytics_only',
        'webgis_only',
        'internal_only'
    )
)
SQL);

            DB::statement(<<<'SQL'
ALTER TABLE ml_publication_approvals ADD CONSTRAINT ml_publication_approvals_action_allowed CHECK (
    action IN (
        'submit_for_publication',
        'approve_publication',
        'publish',
        'set_internal_only',
        'suppress',
        'reject_publication'
    )
)
SQL);

            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS ml_publications_one_latest_published_per_target ON ml_publications (target_id) WHERE is_latest_for_target = true AND publication_status = \'PUBLISHED\'');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS ml_publications_one_latest_published_per_target');
        }

        Schema::dropIfExists('ml_publication_approvals');
        Schema::dropIfExists('ml_publications');
    }
};
