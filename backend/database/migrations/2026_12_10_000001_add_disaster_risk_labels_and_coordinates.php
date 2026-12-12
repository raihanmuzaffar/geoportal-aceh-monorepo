<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disaster_annual_metrics', function (Blueprint $table) {
            $table->string('kategori_risiko', 20)->nullable()->index();
            $table->string('sumber_label', 180)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE disaster_annual_metrics ADD CONSTRAINT dis_annual_kategori_risiko_allowed CHECK (kategori_risiko IS NULL OR kategori_risiko IN ('Rendah', 'Sedang', 'Tinggi'))");
            DB::statement('ALTER TABLE disaster_annual_metrics ADD CONSTRAINT dis_annual_latitude_range CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90)');
            DB::statement('ALTER TABLE disaster_annual_metrics ADD CONSTRAINT dis_annual_longitude_range CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE disaster_annual_metrics DROP CONSTRAINT IF EXISTS dis_annual_longitude_range');
            DB::statement('ALTER TABLE disaster_annual_metrics DROP CONSTRAINT IF EXISTS dis_annual_latitude_range');
            DB::statement('ALTER TABLE disaster_annual_metrics DROP CONSTRAINT IF EXISTS dis_annual_kategori_risiko_allowed');
        }

        Schema::table('disaster_annual_metrics', function (Blueprint $table) {
            $table->dropColumn(['kategori_risiko', 'sumber_label', 'latitude', 'longitude']);
        });
    }
};
