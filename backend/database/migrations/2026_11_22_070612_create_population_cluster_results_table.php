<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('population_cluster_results', function (Blueprint $table) {
            $table->id();
            $table->string('kode_wilayah', 4);
            $table->string('nama_wilayah');
            $table->smallInteger('tahun')->default(2024);
            $table->unsignedBigInteger('jumlah_penduduk');
            $table->decimal('kepadatan_penduduk_per_km2', 10, 2);
            $table->decimal('laju_pertumbuhan_penduduk_persen', 6, 2);
            $table->unsignedSmallInteger('cluster_id');
            $table->string('sumber')->default('BPS Aceh WebAPI');
            $table->timestamps();

            $table->unique(
                ['kode_wilayah', 'tahun'],
                'population_cluster_results_wilayah_tahun_unique'
            );
            $table->index(['tahun', 'cluster_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('population_cluster_results');
    }
};
