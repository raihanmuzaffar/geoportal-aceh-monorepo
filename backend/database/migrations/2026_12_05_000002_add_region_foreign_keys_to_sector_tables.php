<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private const SECTOR_TABLES = [
        'populations',
        'health_facilities',
        'schools',
        'agricultural_lands',
        'disaster_incidents',
        'disaster_zones',
    ];

    public function up(): void
    {
        foreach (self::SECTOR_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'regency_id')) {
                    $table->foreignId('regency_id')
                        ->nullable()
                        ->constrained('regencies')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn($tableName, 'district_id')) {
                    $table->foreignId('district_id')
                        ->nullable()
                        ->constrained('districts')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn($tableName, 'village_id')) {
                    $table->foreignId('village_id')
                        ->nullable()
                        ->constrained('villages')
                        ->nullOnDelete();
                }

                $table->index(['regency_id', 'district_id', 'village_id'], "{$tableName}_region_hierarchy_idx");
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::SECTOR_TABLES) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropIndex("{$tableName}_region_hierarchy_idx");

                if (Schema::hasColumn($tableName, 'village_id')) {
                    $table->dropConstrainedForeignId('village_id');
                }
                if (Schema::hasColumn($tableName, 'district_id')) {
                    $table->dropConstrainedForeignId('district_id');
                }
                if (Schema::hasColumn($tableName, 'regency_id')) {
                    $table->dropConstrainedForeignId('regency_id');
                }
            });
        }
    }
};
