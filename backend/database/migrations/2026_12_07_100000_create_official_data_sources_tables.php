<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('official_data_sources')) {
            Schema::create('official_data_sources', function (Blueprint $table) {
                $table->id();
                $table->string('source_key', 120)->unique();
                $table->string('sector', 50)->index();
                $table->json('target_slugs')->nullable();
                $table->string('agency_name');
                $table->string('dataset_name');
                $table->string('official_url', 1000);
                $table->string('download_url', 1000)->nullable();
                $table->string('api_metadata_url', 1000)->nullable();
                $table->string('source_type', 60)->default('portal_open_data');
                $table->json('available_indicators')->nullable();
                $table->string('administrative_level', 80)->default('kabupaten_kota');
                $table->string('geographic_coverage')->nullable();
                $table->string('data_period', 120)->nullable();
                $table->json('available_formats')->nullable();
                $table->string('publication_date', 60)->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->string('license_info')->nullable();
                $table->string('acquisition_method', 80)->default('manual_export_upload');
                $table->string('verification_status', 40)->default('DISCOVERED')->index();
                $table->text('access_limitations')->nullable();
                $table->text('provenance_notes')->nullable();
                $table->json('metadata')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('dataset_acquisitions')) {
            Schema::create('dataset_acquisitions', function (Blueprint $table) {
                $table->id();
                $table->string('acquisition_uuid', 64)->unique();
                $table->string('source_key', 120)->index();
                $table->foreignId('dataset_id')->nullable()->constrained('datasets')->nullOnDelete();
                $table->foreignId('dataset_version_id')->nullable()->constrained('dataset_versions')->nullOnDelete();
                $table->foreignId('acquired_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('sector', 50)->index();
                $table->string('target_slug', 80)->nullable()->index();
                $table->string('acquisition_mode', 40)->default('manual_upload');
                $table->string('source_url', 1000)->nullable();
                $table->string('resolved_host', 255)->nullable();
                $table->string('mime_type', 120)->nullable();
                $table->string('file_format', 20)->nullable();
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->string('file_checksum_sha256', 64)->nullable();
                $table->string('dataset_classification', 40)->default('PUBLIC_SECONDARY');
                $table->string('status', 40)->default('acquired')->index();
                $table->text('error_message')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('accessed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dataset_acquisitions');
        Schema::dropIfExists('official_data_sources');
    }
};
