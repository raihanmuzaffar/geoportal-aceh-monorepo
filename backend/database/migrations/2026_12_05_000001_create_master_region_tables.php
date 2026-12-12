<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $isPgsql = DB::getDriverName() === 'pgsql';

        Schema::create('provinces', function (Blueprint $table) {
            $table->id();
            $table->string('kode_provinsi', 10)->unique();
            $table->string('nama_provinsi', 150);
            $table->string('source', 150)->nullable();
            $table->smallInteger('source_year')->nullable();
            $table->timestamps();
        });

        Schema::create('regencies', function (Blueprint $table) use ($isPgsql) {
            $table->id();
            $table->foreignId('province_id')->constrained('provinces')->restrictOnDelete();
            $table->string('kode_kabupaten_kota', 10)->unique();
            $table->string('kode_kemendagri', 16)->nullable()->unique();
            $table->string('nama_kabupaten_kota', 150);
            $table->string('tipe_wilayah', 30);
            if ($isPgsql) {
                $table->geometry('geom', 'MULTIPOLYGON', 4326)->nullable();
                $table->spatialIndex('geom', 'regencies_geom_gist');
            } else {
                $table->json('geom')->nullable();
            }
            $table->string('source', 150)->nullable();
            $table->smallInteger('source_year')->nullable();
            $table->timestamps();

            $table->index(['province_id', 'kode_kabupaten_kota'], 'regencies_province_code_idx');
            $table->index('nama_kabupaten_kota', 'regencies_name_idx');
        });

        Schema::create('districts', function (Blueprint $table) use ($isPgsql) {
            $table->id();
            $table->foreignId('regency_id')->constrained('regencies')->restrictOnDelete();
            $table->string('kode_kecamatan', 20)->unique();
            $table->string('kode_bps', 20)->nullable()->unique();
            $table->string('nama_kecamatan', 150);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            if ($isPgsql) {
                $table->geometry('geom', 'MULTIPOLYGON', 4326)->nullable();
                $table->spatialIndex('geom', 'districts_geom_gist');
            } else {
                $table->json('geom')->nullable();
            }
            $table->string('source', 150)->nullable();
            $table->smallInteger('source_year')->nullable();
            $table->timestamps();

            $table->index(['regency_id', 'kode_kecamatan'], 'districts_regency_code_idx');
            $table->index('nama_kecamatan', 'districts_name_idx');
        });

        Schema::create('villages', function (Blueprint $table) use ($isPgsql) {
            $table->id();
            $table->foreignId('district_id')->constrained('districts')->restrictOnDelete();
            $table->string('kode_kelurahan_desa', 20)->unique();
            $table->string('nama_kelurahan_desa', 150);
            $table->string('tipe', 30)->nullable();
            if ($isPgsql) {
                $table->geometry('geom', 'MULTIPOLYGON', 4326)->nullable();
                $table->spatialIndex('geom', 'villages_geom_gist');
            } else {
                $table->json('geom')->nullable();
            }
            $table->string('source', 150)->nullable();
            $table->smallInteger('source_year')->nullable();
            $table->timestamps();

            $table->index(['district_id', 'kode_kelurahan_desa'], 'villages_district_code_idx');
            $table->index('nama_kelurahan_desa', 'villages_name_idx');
        });

        if ($isPgsql) {
            DB::statement("ALTER TABLE regencies ADD CONSTRAINT regencies_tipe_wilayah_check CHECK (tipe_wilayah IN ('Kabupaten', 'Kota'))");
            DB::statement(
                'ALTER TABLE regencies ADD CONSTRAINT regencies_geom_valid_check CHECK (geom IS NULL OR (NOT ST_IsEmpty(geom) AND ST_IsValid(geom) AND ST_XMin(geom) >= -180 AND ST_XMax(geom) <= 180 AND ST_YMin(geom) >= -90 AND ST_YMax(geom) <= 90))'
            );

            DB::statement('ALTER TABLE districts ADD CONSTRAINT districts_lat_lng_bounds_check CHECK ((latitude IS NULL OR (latitude >= -90 AND latitude <= 90)) AND (longitude IS NULL OR (longitude >= -180 AND longitude <= 180)))');
            DB::statement(
                'ALTER TABLE districts ADD CONSTRAINT districts_geom_valid_check CHECK (geom IS NULL OR (NOT ST_IsEmpty(geom) AND ST_IsValid(geom) AND ST_XMin(geom) >= -180 AND ST_XMax(geom) <= 180 AND ST_YMin(geom) >= -90 AND ST_YMax(geom) <= 90))'
            );

            DB::statement("ALTER TABLE villages ADD CONSTRAINT villages_tipe_check CHECK (tipe IS NULL OR tipe IN ('Desa', 'Kelurahan', 'Gampong'))");
            DB::statement(
                'ALTER TABLE villages ADD CONSTRAINT villages_geom_valid_check CHECK (geom IS NULL OR (NOT ST_IsEmpty(geom) AND ST_IsValid(geom) AND ST_XMin(geom) >= -180 AND ST_XMax(geom) <= 180 AND ST_YMin(geom) >= -90 AND ST_YMax(geom) <= 90))'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('villages');
        Schema::dropIfExists('districts');
        Schema::dropIfExists('regencies');
        Schema::dropIfExists('provinces');
    }
};
