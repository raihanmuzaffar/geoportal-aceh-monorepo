<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jenjang_pendidikan', function (Blueprint $table) {
            $table->id();
            $table->string('kode_jenjang', 20)->unique();
            $table->string('nama_jenjang', 120);
            $table->text('keterangan')->nullable();
            $table->boolean('status_aktif')->default(true)->index();
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->timestamps();
        });

        if (Schema::hasTable('schools') && ! Schema::hasColumn('schools', 'jenjang_id')) {
            Schema::table('schools', function (Blueprint $table) {
                $table->foreignId('jenjang_id')
                    ->nullable()
                    ->after('level')
                    ->constrained('jenjang_pendidikan')
                    ->nullOnDelete();
                $table->index('jenjang_id', 'schools_jenjang_id_idx');
            });
        }

        if (Schema::hasTable('health_facilities') && ! Schema::hasColumn('health_facilities', 'status_aktif')) {
            Schema::table('health_facilities', function (Blueprint $table) {
                $table->boolean('status_aktif')->default(true)->after('address')->index();
            });
        }

        Schema::create('layanan_kesehatan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('health_facility_id')->constrained('health_facilities')->restrictOnDelete();
            $table->string('kode_layanan', 40)->nullable();
            $table->string('jenis_layanan', 120)->index();
            $table->text('keterangan')->nullable();
            $table->boolean('status_aktif')->default(true)->index();
            $table->timestamps();

            $table->unique(['health_facility_id', 'kode_layanan'], 'layanan_kesehatan_facility_kode_unique');
            $table->index(['health_facility_id', 'status_aktif'], 'layanan_kesehatan_facility_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('layanan_kesehatan');

        if (Schema::hasTable('health_facilities') && Schema::hasColumn('health_facilities', 'status_aktif')) {
            Schema::table('health_facilities', function (Blueprint $table) {
                $table->dropIndex(['status_aktif']);
                $table->dropColumn('status_aktif');
            });
        }

        if (Schema::hasTable('schools') && Schema::hasColumn('schools', 'jenjang_id')) {
            Schema::table('schools', function (Blueprint $table) {
                $table->dropIndex('schools_jenjang_id_idx');
                $table->dropConstrainedForeignId('jenjang_id');
            });
        }

        Schema::dropIfExists('jenjang_pendidikan');
    }
};
