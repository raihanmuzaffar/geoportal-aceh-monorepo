<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_petani', function (Blueprint $table) {
            $table->id();
            $table->string('kode_petani', 40)->unique();
            $table->text('nama_petani'); // Disimpan terenkripsi oleh model Laravel (PII)
            $table->string('kelompok_tani', 160)->nullable()->index();
            $table->string('status', 20)->default('aktif')->index();
            $table->foreignId('regency_id')->nullable()->constrained('regencies')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->text('catatan_terbatas')->nullable();
            $table->timestamps();

            $table->index(['regency_id', 'district_id', 'village_id'], 'data_petani_region_hierarchy_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE data_petani ADD CONSTRAINT data_petani_status_allowed CHECK (status IN ('aktif', 'nonaktif'))"
            );
        }

        if (Schema::hasTable('agricultural_lands')) {
            Schema::table('agricultural_lands', function (Blueprint $table) {
                if (! Schema::hasColumn('agricultural_lands', 'farmer_id')) {
                    $table->foreignId('farmer_id')
                        ->nullable()
                        ->after('id')
                        ->constrained('data_petani')
                        ->nullOnDelete();
                    $table->index('farmer_id', 'agricultural_lands_farmer_id_idx');
                }
                if (Schema::hasColumn('agricultural_lands', 'owner_name')) {
                    $table->string('owner_name')->nullable()->change();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('agricultural_lands')) {
            Schema::table('agricultural_lands', function (Blueprint $table) {
                if (Schema::hasColumn('agricultural_lands', 'farmer_id')) {
                    $table->dropIndex('agricultural_lands_farmer_id_idx');
                    $table->dropConstrainedForeignId('farmer_id');
                }
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE data_petani DROP CONSTRAINT IF EXISTS data_petani_status_allowed');
        }

        Schema::dropIfExists('data_petani');
    }
};
