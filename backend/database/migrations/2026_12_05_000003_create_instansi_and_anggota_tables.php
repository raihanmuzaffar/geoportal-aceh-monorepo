<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instansi_kantor', function (Blueprint $table) {
            $table->id();
            $table->string('kode_kantor', 32)->unique();
            $table->string('nama_kantor', 180);
            $table->string('domain_sistem', 60)->nullable()->index();
            $table->text('alamat_kantor')->nullable();
            $table->foreignId('regency_id')->nullable()->constrained('regencies')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->boolean('status_aktif')->default(true)->index();
            $table->timestamps();

            $table->index(['regency_id', 'district_id', 'village_id'], 'instansi_kantor_region_hierarchy_idx');
        });

        Schema::create('anggota_instansi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_kantor')->constrained('instansi_kantor')->restrictOnDelete();
            $table->foreignId('id_user')->constrained('users')->cascadeOnDelete();
            $table->string('jabatan', 120);
            $table->string('status_keanggotaan', 20)->default('aktif')->index();
            $table->boolean('is_primary')->default(false);
            $table->date('started_at')->nullable();
            $table->date('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['id_kantor', 'id_user'], 'anggota_instansi_kantor_user_unique');
            $table->index(['id_user', 'status_keanggotaan'], 'anggota_instansi_user_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE anggota_instansi ADD CONSTRAINT anggota_instansi_status_allowed CHECK (status_keanggotaan IN ('aktif', 'nonaktif'))"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE anggota_instansi DROP CONSTRAINT IF EXISTS anggota_instansi_status_allowed');
        }
        Schema::dropIfExists('anggota_instansi');
        Schema::dropIfExists('instansi_kantor');
    }
};
