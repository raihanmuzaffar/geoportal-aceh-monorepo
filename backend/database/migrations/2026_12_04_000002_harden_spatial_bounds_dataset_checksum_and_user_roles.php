<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Allow re-uploading or keeping soft-deleted datasets while keeping active checksums unique.
        DB::statement('ALTER TABLE datasets DROP CONSTRAINT IF EXISTS datasets_checksum_unique');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS datasets_checksum_active_unique ON datasets (checksum) WHERE deleted_at IS NULL');

        $this->addCheckConstraintIfMissing(
            'users',
            'users_role_allowed',
            "CHECK (role IN ('admin', 'admin_ml', 'operator', 'analis', 'user'))"
        );

        $this->addCheckConstraintIfMissing(
            'populations',
            'populations_area_bounds_valid',
            'CHECK (ST_XMin(area) >= -180 AND ST_XMax(area) <= 180 AND ST_YMin(area) >= -90 AND ST_YMax(area) <= 90)'
        );

        $this->addCheckConstraintIfMissing(
            'agricultural_lands',
            'agricultural_lands_location_bounds_valid',
            'CHECK (ST_XMin(location) >= -180 AND ST_XMax(location) <= 180 AND ST_YMin(location) >= -90 AND ST_YMax(location) <= 90)'
        );

        $this->addCheckConstraintIfMissing(
            'disaster_zones',
            'disaster_zones_boundary_bounds_valid',
            'CHECK (ST_XMin(boundary) >= -180 AND ST_XMax(boundary) <= 180 AND ST_YMin(boundary) >= -90 AND ST_YMax(boundary) <= 90)'
        );

        $this->addCheckConstraintIfMissing(
            'disaster_incidents',
            'disaster_incidents_location_bounds_valid',
            'CHECK (ST_X(location) BETWEEN -180 AND 180 AND ST_Y(location) BETWEEN -90 AND 90)'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE disaster_incidents DROP CONSTRAINT IF EXISTS disaster_incidents_location_bounds_valid');
        DB::statement('ALTER TABLE disaster_zones DROP CONSTRAINT IF EXISTS disaster_zones_boundary_bounds_valid');
        DB::statement('ALTER TABLE agricultural_lands DROP CONSTRAINT IF EXISTS agricultural_lands_location_bounds_valid');
        DB::statement('ALTER TABLE populations DROP CONSTRAINT IF EXISTS populations_area_bounds_valid');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_allowed');

        DB::statement('DROP INDEX IF EXISTS datasets_checksum_active_unique');

        $hasConstraint = DB::scalar(
            "SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'datasets_checksum_unique' AND conrelid = 'datasets'::regclass)"
        );
        $hasDuplicates = DB::scalar(
            'SELECT EXISTS (SELECT 1 FROM datasets GROUP BY checksum HAVING COUNT(*) > 1)'
        );

        if (! $hasConstraint && ! $hasDuplicates) {
            DB::statement('ALTER TABLE datasets ADD CONSTRAINT datasets_checksum_unique UNIQUE (checksum)');
        }
    }

    private function addCheckConstraintIfMissing(string $table, string $constraintName, string $checkClause): void
    {
        $exists = DB::scalar(
            'SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass)',
            [$constraintName, $table]
        );

        if (! $exists) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraintName} {$checkClause}");
        }
    }
};
