<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Rumah / Tempat Tinggal (privat, tidak masuk GeoJSON publik)
        Schema::create('rumah', function (Blueprint $table) {
            $table->id();
            $table->string('kode_rumah', 40)->unique();
            $table->text('alamat_encrypted');

            $table->foreignId('province_id')->nullable()->constrained('provinces')->nullOnDelete();
            $table->foreignId('regency_id')->nullable()->constrained('regencies')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();

            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            $table->string('status_kepemilikan', 40)->index();
            $table->string('kondisi_bangunan', 32)->index();
            $table->string('jenis_bangunan', 40);
            $table->unsignedSmallInteger('jumlah_lantai')->nullable();
            $table->boolean('sumber_air_layak')->nullable();
            $table->boolean('sanitasi_layak')->nullable();
            $table->decimal('luas_bangunan_m2', 8, 2)->nullable();

            $table->date('tanggal_pendataan');
            $table->string('sumber_data', 180);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['regency_id', 'district_id', 'village_id'], 'rumah_region_hierarchy_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rumah ADD COLUMN location geometry(Point, 4326) NULL');
            DB::statement('CREATE INDEX rumah_location_gist ON rumah USING GIST (location)');
            DB::statement(
                'ALTER TABLE rumah ADD CONSTRAINT rumah_location_wgs84_valid CHECK (location IS NULL OR (ST_IsValid(location) AND NOT ST_IsEmpty(location) AND ST_X(location) BETWEEN -180 AND 180 AND ST_Y(location) BETWEEN -90 AND 90))'
            );
            DB::statement(
                'ALTER TABLE rumah ADD CONSTRAINT rumah_lat_lng_valid CHECK ((latitude IS NULL AND longitude IS NULL) OR (latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180))'
            );
            DB::statement(
                "ALTER TABLE rumah ADD CONSTRAINT rumah_kepemilikan_allowed CHECK (status_kepemilikan IN ('Milik Sendiri', 'Kontrak/Sewa', 'Bebas Sewa', 'Dinas', 'Lainnya'))"
            );
            DB::statement(
                "ALTER TABLE rumah ADD CONSTRAINT rumah_kondisi_allowed CHECK (kondisi_bangunan IN ('Layak Huni', 'Rusak Ringan', 'Rusak Sedang', 'Rusak Berat'))"
            );
            DB::statement(
                "ALTER TABLE rumah ADD CONSTRAINT rumah_jenis_allowed CHECK (jenis_bangunan IN ('Permanen', 'Semi Permanen', 'Non Permanen'))"
            );
        }

        // 2. Riwayat Hunian Keluarga <-> Rumah
        Schema::create('hunian_keluarga', function (Blueprint $table) {
            $table->id();
            $table->foreignId('keluarga_id')->constrained('keluarga')->cascadeOnDelete();
            $table->foreignId('rumah_id')->constrained('rumah')->restrictOnDelete();
            $table->string('status_hunian', 24)->default('aktif')->index();
            $table->date('started_at');
            $table->date('ended_at')->nullable();
            $table->string('catatan_kepindahan', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['rumah_id', 'status_hunian'], 'hunian_keluarga_rumah_status_idx');
            $table->index(['keluarga_id', 'status_hunian'], 'hunian_keluarga_kel_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE hunian_keluarga ADD CONSTRAINT hunian_keluarga_status_allowed CHECK (status_hunian IN ('aktif', 'berakhir'))"
            );
            DB::statement(
                'ALTER TABLE hunian_keluarga ADD CONSTRAINT hunian_keluarga_period_valid CHECK (ended_at IS NULL OR ended_at >= started_at)'
            );
            DB::statement(
                "CREATE UNIQUE INDEX hunian_keluarga_one_active_per_keluarga_unique ON hunian_keluarga (keluarga_id) WHERE status_hunian = 'aktif' AND ended_at IS NULL"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS hunian_keluarga_one_active_per_keluarga_unique');
            DB::statement('ALTER TABLE hunian_keluarga DROP CONSTRAINT IF EXISTS hunian_keluarga_period_valid');
            DB::statement('ALTER TABLE hunian_keluarga DROP CONSTRAINT IF EXISTS hunian_keluarga_status_allowed');
        }

        Schema::dropIfExists('hunian_keluarga');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS rumah_location_gist');
            DB::statement('ALTER TABLE rumah DROP CONSTRAINT IF EXISTS rumah_jenis_allowed');
            DB::statement('ALTER TABLE rumah DROP CONSTRAINT IF EXISTS rumah_kondisi_allowed');
            DB::statement('ALTER TABLE rumah DROP CONSTRAINT IF EXISTS rumah_kepemilikan_allowed');
            DB::statement('ALTER TABLE rumah DROP CONSTRAINT IF EXISTS rumah_lat_lng_valid');
            DB::statement('ALTER TABLE rumah DROP CONSTRAINT IF EXISTS rumah_location_wgs84_valid');
        }

        Schema::dropIfExists('rumah');
    }
};
