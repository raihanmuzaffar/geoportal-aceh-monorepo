<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Master Jenis Bantuan
        Schema::create('jenis_bantuan', function (Blueprint $table) {
            $table->id();
            $table->string('kode_jenis', 32)->unique();
            $table->string('nama_jenis', 140);
            $table->string('kategori_bantuan', 60)->index();
            $table->text('deskripsi')->nullable();
            $table->boolean('status_aktif')->default(true)->index();
            $table->timestamps();
        });

        // 2. Program Bantuan
        Schema::create('program_bantuan', function (Blueprint $table) {
            $table->id();
            $table->string('kode_program', 40)->unique();
            $table->foreignId('jenis_bantuan_id')->constrained('jenis_bantuan')->restrictOnDelete();
            $table->foreignId('instansi_id')->nullable()->constrained('instansi_kantor')->nullOnDelete();
            $table->string('nama_program', 180);
            $table->string('periode_program', 60)->index();
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai');
            $table->text('kriteria_kelayakan')->nullable();
            $table->string('status_program', 24)->default('aktif')->index();
            $table->string('sumber_data', 180);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // 3. Pengajuan & Penetapan Penerima Bantuan Sosial (bantuan_sosial)
        Schema::create('bantuan_sosial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_bantuan_id')->constrained('program_bantuan')->restrictOnDelete();
            $table->string('periode_penyaluran', 40)->index();
            $table->foreignId('keluarga_id')->nullable()->constrained('keluarga')->restrictOnDelete();
            $table->foreignId('individu_id')->nullable()->constrained('individu')->restrictOnDelete();

            $table->foreignId('province_id')->nullable()->constrained('provinces')->nullOnDelete();
            $table->foreignId('regency_id')->nullable()->constrained('regencies')->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained('districts')->nullOnDelete();
            $table->foreignId('village_id')->nullable()->constrained('villages')->nullOnDelete();

            $table->date('tanggal_pengajuan');
            $table->date('tanggal_penetapan')->nullable();
            $table->string('status_verifikasi', 30)->default('diajukan')->index();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('dokumen_pendukung_ref', 255)->nullable();
            $table->text('catatan_terbatas_encrypted')->nullable();
            $table->string('sumber_data', 180);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['regency_id', 'district_id', 'village_id'], 'bantuan_sosial_region_idx');
            $table->index(['program_bantuan_id', 'status_verifikasi'], 'bantuan_sosial_prog_status_idx');
        });

        // 4. Transaksi Penyaluran Bantuan
        Schema::create('penyaluran_bantuan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bantuan_sosial_id')->constrained('bantuan_sosial')->restrictOnDelete();
            $table->string('kode_penyaluran', 48)->unique();
            $table->date('tanggal_penyaluran');
            $table->unsignedSmallInteger('tahap_ke')->default(1);
            $table->string('status_penyaluran', 30)->default('disalurkan')->index();
            $table->decimal('nominal_bantuan', 14, 2)->nullable();
            $table->string('bentuk_bantuan', 120)->nullable();
            $table->text('catatan_penyaluran_encrypted')->nullable();
            $table->string('dokumen_penyaluran_ref', 255)->nullable();
            $table->foreignId('petugas_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sumber_data', 180);
            $table->timestamps();

            $table->index(['bantuan_sosial_id', 'tanggal_penyaluran'], 'penyaluran_bantuan_recipient_date_idx');
        });

        // 5. Riwayat Perubahan Status Penerima Bantuan
        Schema::create('riwayat_status_bantuan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bantuan_sosial_id')->constrained('bantuan_sosial')->cascadeOnDelete();
            $table->string('status_sebelumnya', 30)->nullable();
            $table->string('status_sesudah', 30);
            $table->text('alasan_encrypted')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE jenis_bantuan ADD CONSTRAINT jenis_bantuan_kategori_allowed CHECK (kategori_bantuan IN ('Tunai', 'Pangan/Sembako', 'Pendidikan', 'Kesehatan', 'Perumahan', 'Usaha Produktif', 'Kebencanaan'))"
            );
            DB::statement(
                "ALTER TABLE program_bantuan ADD CONSTRAINT program_bantuan_status_allowed CHECK (status_program IN ('rencana', 'aktif', 'selesai', 'ditutup'))"
            );
            DB::statement(
                'ALTER TABLE program_bantuan ADD CONSTRAINT program_bantuan_period_valid CHECK (tanggal_selesai >= tanggal_mulai)'
            );
            DB::statement(
                'ALTER TABLE bantuan_sosial ADD CONSTRAINT bantuan_sosial_target_required CHECK (keluarga_id IS NOT NULL OR individu_id IS NOT NULL)'
            );
            DB::statement(
                "ALTER TABLE bantuan_sosial ADD CONSTRAINT bantuan_sosial_status_allowed CHECK (status_verifikasi IN ('diajukan', 'terverifikasi', 'ditetapkan', 'ditolak', 'dibatalkan'))"
            );
            DB::statement(
                "ALTER TABLE penyaluran_bantuan ADD CONSTRAINT penyaluran_bantuan_status_allowed CHECK (status_penyaluran IN ('dijadwalkan', 'disalurkan', 'gagal', 'dibatalkan'))"
            );
            DB::statement(
                'ALTER TABLE penyaluran_bantuan ADD CONSTRAINT penyaluran_bantuan_nominal_non_negative CHECK (nominal_bantuan IS NULL OR nominal_bantuan >= 0)'
            );
            DB::statement(
                'CREATE UNIQUE INDEX bantuan_sosial_prog_periode_keluarga_unique ON bantuan_sosial (program_bantuan_id, periode_penyaluran, keluarga_id) WHERE keluarga_id IS NOT NULL AND deleted_at IS NULL'
            );
            DB::statement(
                'CREATE UNIQUE INDEX bantuan_sosial_prog_periode_individu_unique ON bantuan_sosial (program_bantuan_id, periode_penyaluran, individu_id) WHERE individu_id IS NOT NULL AND deleted_at IS NULL'
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS bantuan_sosial_prog_periode_individu_unique');
            DB::statement('DROP INDEX IF EXISTS bantuan_sosial_prog_periode_keluarga_unique');
            DB::statement('ALTER TABLE penyaluran_bantuan DROP CONSTRAINT IF EXISTS penyaluran_bantuan_nominal_non_negative');
            DB::statement('ALTER TABLE penyaluran_bantuan DROP CONSTRAINT IF EXISTS penyaluran_bantuan_status_allowed');
            DB::statement('ALTER TABLE bantuan_sosial DROP CONSTRAINT IF EXISTS bantuan_sosial_status_allowed');
            DB::statement('ALTER TABLE bantuan_sosial DROP CONSTRAINT IF EXISTS bantuan_sosial_target_required');
            DB::statement('ALTER TABLE program_bantuan DROP CONSTRAINT IF EXISTS program_bantuan_period_valid');
            DB::statement('ALTER TABLE program_bantuan DROP CONSTRAINT IF EXISTS program_bantuan_status_allowed');
            DB::statement('ALTER TABLE jenis_bantuan DROP CONSTRAINT IF EXISTS jenis_bantuan_kategori_allowed');
        }

        Schema::dropIfExists('riwayat_status_bantuan');
        Schema::dropIfExists('penyaluran_bantuan');
        Schema::dropIfExists('bantuan_sosial');
        Schema::dropIfExists('program_bantuan');
        Schema::dropIfExists('jenis_bantuan');
    }
};
