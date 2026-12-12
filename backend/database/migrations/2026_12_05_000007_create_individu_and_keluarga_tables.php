<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Entitas Induk Penduduk (individu) - PK internal non-PII, NIK opsional terenkripsi + keyed HMAC
        Schema::create('individu', function (Blueprint $table) {
            $table->id();
            $table->string('kode_individu', 40)->unique();
            $table->text('nik_encrypted')->nullable();
            $table->string('nik_hmac', 64)->nullable()->unique();
            $table->string('nik_last4', 4)->nullable();
            $table->text('nama_lengkap'); // Disimpan terenkripsi (Laravel encrypted cast)
            $table->string('jenis_kelamin', 1)->index();
            $table->text('tempat_lahir_encrypted')->nullable();
            $table->text('tanggal_lahir_encrypted')->nullable();
            $table->unsignedSmallInteger('tahun_lahir')->nullable()->index();
            $table->string('status_perkawinan', 32)->nullable()->index();
            $table->string('pekerjaan', 120)->nullable();
            $table->foreignId('jenjang_pendidikan_id')->nullable()->constrained('jenjang_pendidikan')->nullOnDelete();
            $table->string('pendidikan_terakhir', 80)->nullable();
            $table->boolean('status_aktif')->default(true)->index();

            // Wilayah KTP / asal individu
            $table->foreignId('province_id')->nullable()->constrained('provinces')->nullOnDelete();
            $table->foreignId('regency_id')->nullable()->constrained('regencies')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();
            $table->text('alamat_ktp_encrypted')->nullable();

            $table->date('tanggal_pendataan');
            $table->string('sumber_data', 180);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['regency_id', 'district_id', 'village_id'], 'individu_region_hierarchy_idx');
            $table->index(['status_aktif', 'tahun_lahir'], 'individu_active_birth_year_idx');
        });

        // 2. Keluarga (keluarga) - kepala keluarga merujuk individu
        Schema::create('keluarga', function (Blueprint $table) {
            $table->id();
            $table->string('kode_keluarga', 40)->unique();
            $table->text('nomor_kk_encrypted')->nullable();
            $table->string('nomor_kk_hmac', 64)->nullable()->unique();
            $table->foreignId('kepala_keluarga_id')->nullable()->constrained('individu')->nullOnDelete();
            $table->text('alamat_domisili_encrypted')->nullable();

            // Referensi wilayah 4 tingkat
            $table->foreignId('province_id')->nullable()->constrained('provinces')->nullOnDelete();
            $table->foreignId('regency_id')->nullable()->constrained('regencies')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();

            $table->string('status_keluarga', 32)->default('aktif')->index();
            $table->date('tanggal_pendataan');
            $table->string('sumber_data', 180);
            $table->text('catatan_terbatas_encrypted')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['regency_id', 'district_id', 'village_id'], 'keluarga_region_hierarchy_idx');
        });

        // 3. Relasi Temporal Anggota Keluarga (mendukung perpindahan keluarga tanpa duplikasi individu)
        Schema::create('anggota_keluarga', function (Blueprint $table) {
            $table->id();
            $table->foreignId('keluarga_id')->constrained('keluarga')->cascadeOnDelete();
            $table->foreignId('individu_id')->constrained('individu')->restrictOnDelete();
            $table->string('hubungan_kepala_keluarga', 40)->index();
            $table->date('started_at');
            $table->date('ended_at')->nullable();
            $table->boolean('status_aktif')->default(true)->index();
            $table->string('alasan_perubahan', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['keluarga_id', 'status_aktif'], 'anggota_keluarga_fam_active_idx');
            $table->index(['individu_id', 'status_aktif'], 'anggota_keluarga_ind_active_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE individu ADD CONSTRAINT individu_jenis_kelamin_allowed CHECK (jenis_kelamin IN ('L', 'P'))"
            );
            DB::statement(
                'ALTER TABLE individu ADD CONSTRAINT individu_tahun_lahir_valid CHECK (tahun_lahir IS NULL OR (tahun_lahir BETWEEN 1900 AND 2100))'
            );
            DB::statement(
                "ALTER TABLE keluarga ADD CONSTRAINT keluarga_status_allowed CHECK (status_keluarga IN ('aktif', 'nonaktif', 'pindah', 'bubar'))"
            );
            DB::statement(
                'ALTER TABLE anggota_keluarga ADD CONSTRAINT anggota_keluarga_period_valid CHECK (ended_at IS NULL OR ended_at >= started_at)'
            );
            DB::statement(
                "ALTER TABLE anggota_keluarga ADD CONSTRAINT anggota_keluarga_hubungan_allowed CHECK (hubungan_kepala_keluarga IN ('Kepala Keluarga', 'Istri', 'Suami', 'Anak', 'Orang Tua', 'Famili Lain', 'Lainnya'))"
            );
            // Satu individu hanya boleh memiliki maksimal 1 keanggotaan keluarga aktif.
            DB::statement(
                'CREATE UNIQUE INDEX anggota_keluarga_one_active_per_individu_unique ON anggota_keluarga (individu_id) WHERE status_aktif = true AND ended_at IS NULL'
            );
            // Satu keluarga hanya boleh memiliki maksimal 1 kepala keluarga aktif.
            DB::statement(
                "CREATE UNIQUE INDEX anggota_keluarga_one_active_head_per_family_unique ON anggota_keluarga (keluarga_id) WHERE status_aktif = true AND ended_at IS NULL AND hubungan_kepala_keluarga = 'Kepala Keluarga'"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS anggota_keluarga_one_active_head_per_family_unique');
            DB::statement('DROP INDEX IF EXISTS anggota_keluarga_one_active_per_individu_unique');
            DB::statement('ALTER TABLE anggota_keluarga DROP CONSTRAINT IF EXISTS anggota_keluarga_hubungan_allowed');
            DB::statement('ALTER TABLE anggota_keluarga DROP CONSTRAINT IF EXISTS anggota_keluarga_period_valid');
            DB::statement('ALTER TABLE keluarga DROP CONSTRAINT IF EXISTS keluarga_status_allowed');
            DB::statement('ALTER TABLE individu DROP CONSTRAINT IF EXISTS individu_tahun_lahir_valid');
            DB::statement('ALTER TABLE individu DROP CONSTRAINT IF EXISTS individu_jenis_kelamin_allowed');
        }

        Schema::dropIfExists('anggota_keluarga');
        Schema::dropIfExists('keluarga');
        Schema::dropIfExists('individu');
    }
};
