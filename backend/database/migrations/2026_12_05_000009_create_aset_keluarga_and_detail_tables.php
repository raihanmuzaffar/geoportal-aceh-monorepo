<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Aset Keluarga
        Schema::create('aset_keluarga', function (Blueprint $table) {
            $table->id();
            $table->foreignId('keluarga_id')->constrained('keluarga')->restrictOnDelete();
            $table->string('kode_aset', 40)->unique();
            $table->string('nama_aset', 180);
            $table->string('kategori', 48)->index();
            $table->decimal('jumlah', 14, 2)->default(1);
            $table->decimal('nilai_estimasi', 16, 2)->nullable(); // Wajib nullable jika belum diketahui
            $table->string('status_kepemilikan', 40);
            $table->date('tanggal_pendataan');
            $table->string('sumber_data', 180);
            $table->text('keterangan_terbatas_encrypted')->nullable();
            $table->boolean('status_aktif')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['keluarga_id', 'kategori'], 'aset_keluarga_fam_kat_idx');
        });

        // 2. Detail & Histori Perubahan Aset
        Schema::create('detail_aset', function (Blueprint $table) {
            $table->id();
            $table->foreignId('aset_keluarga_id')->constrained('aset_keluarga')->cascadeOnDelete();
            $table->string('jenis_perubahan', 40)->index();
            $table->string('spesifikasi_ringkas', 255)->nullable();
            $table->decimal('jumlah_sebelumnya', 14, 2)->nullable();
            $table->decimal('jumlah_sesudah', 14, 2)->nullable();
            $table->decimal('nilai_sebelumnya', 16, 2)->nullable();
            $table->decimal('nilai_sesudah', 16, 2)->nullable();
            $table->date('tanggal_pencatatan');
            $table->string('sumber_data', 180);
            $table->text('keterangan_terbatas_encrypted')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['aset_keluarga_id', 'tanggal_pencatatan'], 'detail_aset_aset_date_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE aset_keluarga ADD CONSTRAINT aset_keluarga_kategori_allowed CHECK (kategori IN ('Properti', 'Kendaraan', 'Lahan', 'Ternak', 'Peralatan Usaha', 'Aset Produktif Lainnya'))"
            );
            DB::statement(
                "ALTER TABLE aset_keluarga ADD CONSTRAINT aset_keluarga_kepemilikan_allowed CHECK (status_kepemilikan IN ('Milik Sendiri', 'Bersama/Warisan', 'Sewa/Kredit', 'Hak Pakai'))"
            );
            DB::statement('ALTER TABLE aset_keluarga ADD CONSTRAINT aset_keluarga_jumlah_positive CHECK (jumlah > 0)');
            DB::statement('ALTER TABLE aset_keluarga ADD CONSTRAINT aset_keluarga_nilai_non_negative CHECK (nilai_estimasi IS NULL OR nilai_estimasi >= 0)');
            DB::statement(
                "ALTER TABLE detail_aset ADD CONSTRAINT detail_aset_jenis_allowed CHECK (jenis_perubahan IN ('pendataan_awal', 'pembaruan_nilai', 'perubahan_jumlah', 'pelepasan'))"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE detail_aset DROP CONSTRAINT IF EXISTS detail_aset_jenis_allowed');
            DB::statement('ALTER TABLE aset_keluarga DROP CONSTRAINT IF EXISTS aset_keluarga_nilai_non_negative');
            DB::statement('ALTER TABLE aset_keluarga DROP CONSTRAINT IF EXISTS aset_keluarga_jumlah_positive');
            DB::statement('ALTER TABLE aset_keluarga DROP CONSTRAINT IF EXISTS aset_keluarga_kepemilikan_allowed');
            DB::statement('ALTER TABLE aset_keluarga DROP CONSTRAINT IF EXISTS aset_keluarga_kategori_allowed');
        }

        Schema::dropIfExists('detail_aset');
        Schema::dropIfExists('aset_keluarga');
    }
};
