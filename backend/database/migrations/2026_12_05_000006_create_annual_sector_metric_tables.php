<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Kependudukan (target: population_cluster & population_forecast)
        Schema::create('population_annual_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('regency_id')->constrained('regencies')->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->string('kode_wilayah', 32)->index();
            $table->smallInteger('tahun')->index();
            $table->string('grain_key', 96)->unique();
            $table->unsignedBigInteger('jumlah_penduduk');
            $table->decimal('kepadatan_penduduk_per_km2', 12, 2)->nullable();
            $table->decimal('laju_pertumbuhan_penduduk_persen', 8, 3)->nullable();
            $table->unsignedBigInteger('jumlah_kelahiran')->nullable();
            $table->unsignedBigInteger('jumlah_kematian')->nullable();
            $table->unsignedBigInteger('migrasi_masuk')->nullable();
            $table->unsignedBigInteger('migrasi_keluar')->nullable();
            $table->string('sumber_data', 180);
            $table->foreignId('dataset_version_id')->nullable()->constrained('dataset_versions')->nullOnDelete();
            $table->boolean('is_verified')->default(false)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['regency_id', 'district_id', 'tahun'], 'pop_annual_reg_dist_year_idx');
        });

        // 2. Pendidikan (target: student_distribution_cluster)
        Schema::create('education_annual_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('regency_id')->constrained('regencies')->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->foreignId('jenjang_id')->nullable()->constrained('jenjang_pendidikan')->nullOnDelete();
            $table->string('kode_wilayah', 32)->index();
            $table->smallInteger('tahun')->index();
            $table->string('grain_key', 110)->unique();
            $table->unsignedBigInteger('jumlah_murid_sd');
            $table->unsignedBigInteger('jumlah_murid_smp');
            $table->unsignedBigInteger('jumlah_murid_sma');
            $table->unsignedInteger('jumlah_sekolah_sd')->nullable();
            $table->unsignedInteger('jumlah_sekolah_smp')->nullable();
            $table->unsignedInteger('jumlah_sekolah_sma')->nullable();
            $table->unsignedInteger('jumlah_guru')->nullable();
            $table->decimal('rasio_murid_guru', 8, 2)->nullable();
            $table->string('sumber_data', 180);
            $table->foreignId('dataset_version_id')->nullable()->constrained('dataset_versions')->nullOnDelete();
            $table->boolean('is_verified')->default(false)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['regency_id', 'district_id', 'tahun'], 'edu_annual_reg_dist_year_idx');
        });

        // 3. Kesehatan (target: health_risk_classification)
        Schema::create('health_annual_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('regency_id')->constrained('regencies')->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->string('kode_wilayah', 32)->index();
            $table->smallInteger('tahun')->index();
            $table->string('grain_key', 96)->unique();
            $table->unsignedBigInteger('jumlah_kasus_penyakit')->nullable();
            $table->unsignedInteger('jumlah_faskes')->nullable();
            $table->unsignedInteger('jumlah_tenaga_medis')->nullable();
            $table->decimal('rasio_tenaga_medis_per_1000', 8, 3)->nullable();
            $table->decimal('indeks_sanitasi', 8, 2)->nullable();
            $table->decimal('cakupan_kia', 6, 2)->nullable();
            $table->unsignedBigInteger('jumlah_penduduk')->nullable();
            $table->string('kategori_risiko', 20)->nullable()->index();
            $table->string('sumber_data', 180);
            $table->foreignId('dataset_version_id')->nullable()->constrained('dataset_versions')->nullOnDelete();
            $table->boolean('is_verified')->default(false)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['regency_id', 'district_id', 'tahun'], 'hlth_annual_reg_dist_year_idx');
        });

        // 4. Pertanian (target: agricultural_productivity)
        Schema::create('agriculture_annual_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('regency_id')->constrained('regencies')->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->string('kode_wilayah', 32)->index();
            $table->smallInteger('tahun')->index();
            $table->string('komoditas', 120)->index();
            $table->string('musim_tanam', 60)->nullable();
            $table->string('grain_key', 190)->unique();
            $table->decimal('luas_tanam_ha', 14, 4)->nullable();
            $table->decimal('luas_panen_ha', 14, 4)->nullable();
            $table->decimal('luas_ha', 14, 4)->nullable();
            $table->decimal('produksi_ton', 16, 4)->nullable();
            $table->decimal('produktivitas', 12, 4)->nullable();
            $table->decimal('curah_hujan_mm', 10, 2)->nullable();
            $table->decimal('suhu_c', 6, 2)->nullable();
            $table->string('sumber_data', 180);
            $table->foreignId('dataset_version_id')->nullable()->constrained('dataset_versions')->nullOnDelete();
            $table->boolean('is_verified')->default(false)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['regency_id', 'tahun', 'komoditas'], 'agri_annual_reg_year_comm_idx');
        });

        // 5. Kebencanaan (ringkasan tahunan pelengkap event titik disaster_incidents / hotspot clustering)
        Schema::create('disaster_annual_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('regency_id')->constrained('regencies')->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->string('kode_wilayah', 32)->index();
            $table->smallInteger('tahun')->index();
            $table->string('jenis_bencana', 100)->index();
            $table->string('grain_key', 180)->unique();
            $table->unsignedInteger('jumlah_kejadian')->default(0);
            $table->unsignedInteger('kejadian_terverifikasi')->default(0);
            $table->unsignedBigInteger('warga_terdampak')->default(0);
            $table->unsignedInteger('korban_jiwa')->default(0);
            $table->unsignedInteger('pengungsi')->default(0);
            $table->string('sumber_data', 180);
            $table->foreignId('dataset_version_id')->nullable()->constrained('dataset_versions')->nullOnDelete();
            $table->boolean('is_verified')->default(false)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['regency_id', 'tahun', 'jenis_bencana'], 'dis_annual_reg_year_type_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE population_annual_metrics ADD CONSTRAINT pop_annual_tahun_valid CHECK (tahun BETWEEN 1945 AND 2100)');
            DB::statement('ALTER TABLE population_annual_metrics ADD CONSTRAINT pop_annual_jumlah_penduduk_positive CHECK (jumlah_penduduk > 0)');

            DB::statement('ALTER TABLE education_annual_metrics ADD CONSTRAINT edu_annual_tahun_valid CHECK (tahun BETWEEN 1945 AND 2100)');
            DB::statement('ALTER TABLE education_annual_metrics ADD CONSTRAINT edu_annual_murid_positive CHECK (jumlah_murid_sd > 0 AND jumlah_murid_smp > 0 AND jumlah_murid_sma > 0)');

            DB::statement('ALTER TABLE health_annual_metrics ADD CONSTRAINT hlth_annual_tahun_valid CHECK (tahun BETWEEN 1945 AND 2100)');
            DB::statement("ALTER TABLE health_annual_metrics ADD CONSTRAINT hlth_annual_kategori_allowed CHECK (kategori_risiko IS NULL OR kategori_risiko IN ('Rendah', 'Sedang', 'Tinggi'))");

            DB::statement('ALTER TABLE agriculture_annual_metrics ADD CONSTRAINT agri_annual_tahun_valid CHECK (tahun BETWEEN 1945 AND 2100)');
            DB::statement('ALTER TABLE agriculture_annual_metrics ADD CONSTRAINT agri_annual_positive_metrics CHECK ((luas_tanam_ha IS NULL OR luas_tanam_ha > 0) AND (luas_panen_ha IS NULL OR luas_panen_ha > 0) AND (luas_ha IS NULL OR luas_ha > 0) AND (produksi_ton IS NULL OR produksi_ton > 0) AND (produktivitas IS NULL OR produktivitas > 0))');

            DB::statement('ALTER TABLE disaster_annual_metrics ADD CONSTRAINT dis_annual_tahun_valid CHECK (tahun BETWEEN 1945 AND 2100)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('disaster_annual_metrics');
        Schema::dropIfExists('agriculture_annual_metrics');
        Schema::dropIfExists('health_annual_metrics');
        Schema::dropIfExists('education_annual_metrics');
        Schema::dropIfExists('population_annual_metrics');
    }
};
