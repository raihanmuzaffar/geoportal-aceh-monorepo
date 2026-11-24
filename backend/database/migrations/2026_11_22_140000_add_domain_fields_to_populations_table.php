<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('populations', function (Blueprint $table) {
            $table->string('wilayah')->nullable()->after('kecamatan');
            $table->integer('laki_laki')->nullable()->after('jumlah_penduduk');
            $table->integer('perempuan')->nullable()->after('laki_laki');
            $table->decimal('luas_km2', 12, 2)->nullable()->after('perempuan');
            $table->integer('kepadatan')->nullable()->after('luas_km2');
        });
    }

    public function down(): void
    {
        Schema::table('populations', function (Blueprint $table) {
            $table->dropColumn([
                'wilayah',
                'laki_laki',
                'perempuan',
                'luas_km2',
                'kepadatan',
            ]);
        });
    }
};
