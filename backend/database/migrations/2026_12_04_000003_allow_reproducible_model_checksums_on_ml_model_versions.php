<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE ml_model_versions DROP CONSTRAINT IF EXISTS ml_model_versions_ml_model_id_checksum_unique');
            DB::statement('DROP INDEX IF EXISTS ml_model_versions_ml_model_id_checksum_unique');
            DB::statement('CREATE INDEX IF NOT EXISTS ml_model_versions_model_checksum_idx ON ml_model_versions (ml_model_id, checksum)');

            return;
        }

        Schema::table('ml_model_versions', function (Blueprint $table) {
            $table->dropUnique(['ml_model_id', 'checksum']);
            $table->index(['ml_model_id', 'checksum'], 'ml_model_versions_model_checksum_idx');
        });
    }

    public function down(): void
    {
        $hasDuplicates = DB::table('ml_model_versions')
            ->select('ml_model_id', 'checksum')
            ->groupBy('ml_model_id', 'checksum')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS ml_model_versions_model_checksum_idx');
            if (! $hasDuplicates) {
                $hasUnique = DB::scalar(
                    "SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ml_model_versions_ml_model_id_checksum_unique' AND conrelid = 'ml_model_versions'::regclass)",
                );
                if (! $hasUnique) {
                    DB::statement('ALTER TABLE ml_model_versions ADD CONSTRAINT ml_model_versions_ml_model_id_checksum_unique UNIQUE (ml_model_id, checksum)');
                }
            }

            return;
        }

        Schema::table('ml_model_versions', function (Blueprint $table) use ($hasDuplicates) {
            $table->dropIndex('ml_model_versions_model_checksum_idx');
            if (! $hasDuplicates) {
                $table->unique(['ml_model_id', 'checksum']);
            }
        });
    }
};
