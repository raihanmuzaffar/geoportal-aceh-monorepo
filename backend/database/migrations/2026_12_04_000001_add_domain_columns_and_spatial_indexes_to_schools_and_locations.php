<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasAnyMissingColumn = ! Schema::hasColumn('schools', 'name')
            || ! Schema::hasColumn('schools', 'level')
            || ! Schema::hasColumn('schools', 'status')
            || ! Schema::hasColumn('schools', 'location');

        if ($hasAnyMissingColumn) {
            $hasRows = DB::table('schools')->exists();

            Schema::table('schools', function (Blueprint $table) use ($hasRows) {
                if (! Schema::hasColumn('schools', 'name')) {
                    $column = $table->string('name');
                    if ($hasRows) {
                        $column->nullable();
                    }
                }

                if (! Schema::hasColumn('schools', 'level')) {
                    $column = $table->string('level', 20);
                    if ($hasRows) {
                        $column->nullable();
                    }
                }

                if (! Schema::hasColumn('schools', 'status')) {
                    $column = $table->string('status', 20);
                    if ($hasRows) {
                        $column->nullable();
                    }
                }

                if (! Schema::hasColumn('schools', 'location')) {
                    $column = $table->magellanPoint('location', 4326);
                    if ($hasRows) {
                        $column->nullable();
                    }
                }
            });
        }

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE INDEX IF NOT EXISTS schools_location_gist ON schools USING GIST (location)');
        DB::statement('CREATE INDEX IF NOT EXISTS locations_location_gist ON locations USING GIST (location)');

        $this->addCheckConstraintIfMissing(
            'schools',
            'schools_level_allowed',
            "CHECK (level IN ('SD', 'SMP', 'SMA', 'SMK'))"
        );
        $this->addCheckConstraintIfMissing(
            'schools',
            'schools_status_allowed',
            "CHECK (status IN ('Negeri', 'Swasta'))"
        );
        $this->addCheckConstraintIfMissing(
            'schools',
            'schools_location_valid',
            'CHECK (NOT ST_IsEmpty(location) AND ST_IsValid(location) AND ST_X(location) BETWEEN -180 AND 180 AND ST_Y(location) BETWEEN -90 AND 90)'
        );
        $this->addCheckConstraintIfMissing(
            'locations',
            'locations_location_valid',
            'CHECK (NOT ST_IsEmpty(location) AND ST_IsValid(location) AND ST_X(location) BETWEEN -180 AND 180 AND ST_Y(location) BETWEEN -90 AND 90)'
        );
        $this->addCheckConstraintIfMissing(
            'agricultural_lands',
            'agricultural_lands_area_size_positive',
            'CHECK (area_size > 0)'
        );
        $this->addCheckConstraintIfMissing(
            'agricultural_lands',
            'agricultural_lands_location_valid',
            'CHECK (NOT ST_IsEmpty(location) AND ST_IsValid(location))'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE agricultural_lands DROP CONSTRAINT IF EXISTS agricultural_lands_location_valid');
            DB::statement('ALTER TABLE agricultural_lands DROP CONSTRAINT IF EXISTS agricultural_lands_area_size_positive');
            DB::statement('ALTER TABLE locations DROP CONSTRAINT IF EXISTS locations_location_valid');
            DB::statement('DROP INDEX IF EXISTS locations_location_gist');
            DB::statement('ALTER TABLE schools DROP CONSTRAINT IF EXISTS schools_location_valid');
            DB::statement('ALTER TABLE schools DROP CONSTRAINT IF EXISTS schools_status_allowed');
            DB::statement('ALTER TABLE schools DROP CONSTRAINT IF EXISTS schools_level_allowed');
            DB::statement('DROP INDEX IF EXISTS schools_location_gist');
        }

        $columns = array_values(array_filter(
            ['location', 'status', 'level', 'name'],
            fn (string $column) => Schema::hasColumn('schools', $column)
        ));

        if ($columns !== []) {
            Schema::table('schools', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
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
