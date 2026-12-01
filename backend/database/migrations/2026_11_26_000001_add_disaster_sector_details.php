<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $targetTable = Schema::hasTable('disaster_incidents') ? 'disaster_incidents' : 'disaster_risks';

        if (Schema::hasTable($targetTable)) {
            Schema::table($targetTable, function (Blueprint $table) use ($targetTable) {
                if (!Schema::hasColumn($targetTable, 'affected_people')) {
                    $table->unsignedInteger('affected_people')->default(0);
                }
                if (!Schema::hasColumn($targetTable, 'fatalities')) {
                    $table->unsignedInteger('fatalities')->default(0);
                }
                if (!Schema::hasColumn($targetTable, 'property_loss')) {
                    $table->string('property_loss')->nullable();
                }
            });
        }

        if (!Schema::hasTable('disaster_evacuation_features')) {
            Schema::create('disaster_evacuation_features', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->enum('disaster_type', ['Banjir', 'Gempa', 'Longsor']);
                $table->enum('feature_type', ['posko_pengungsian', 'jalur_evakuasi']);
                $table->unsignedInteger('capacity')->nullable();
                $table->string('status')->default('aktif');
                $table->geometry('geometry', subtype: 'geometry', srid: 4326);
                $table->timestamps();
                $table->spatialIndex('geometry');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('disaster_evacuation_features');

        $targetTable = Schema::hasTable('disaster_incidents') ? 'disaster_incidents' : 'disaster_risks';

        if (Schema::hasTable($targetTable)) {
            Schema::table($targetTable, function (Blueprint $table) use ($targetTable) {
                $cols = array_filter(
                    ['affected_people', 'fatalities', 'property_loss'],
                    fn ($col) => Schema::hasColumn($targetTable, $col)
                );
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};