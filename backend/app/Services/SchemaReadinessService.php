<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only schema readiness inspector for Tahap 7G.
 *
 * Distinguishes READY, PARTIALLY_READY, NOT_READY, MIGRATION_REQUIRED, and
 * INCOMPATIBLE from real database metadata instead of a bare connection test.
 * Never writes to the inspected database.
 */
class SchemaReadinessService
{
    public const STATUS_READY = 'READY';

    public const STATUS_PARTIALLY_READY = 'PARTIALLY_READY';

    public const STATUS_NOT_READY = 'NOT_READY';

    public const STATUS_MIGRATION_REQUIRED = 'MIGRATION_REQUIRED';

    public const STATUS_INCOMPATIBLE = 'INCOMPATIBLE';

    /**
     * @return array<string, mixed>
     */
    public function evaluate(?string $connection = null): array
    {
        $connectionName = $connection ?: DB::getDefaultConnection();
        $db = DB::connection($connectionName);
        $driver = $db->getDriverName();
        $requirements = (array) config('schema_requirements.requirements', []);
        $spatialTables = (array) config('schema_requirements.spatial_tables', []);
        $postgisRequired = (bool) config('schema_requirements.postgis_required', false);

        $migrationsTablePresent = $this->safeHasTable($connectionName, 'migrations');
        $applied = [];
        if ($migrationsTablePresent) {
            $applied = $db->table('migrations')->pluck('migration')->all();
        }
        $allMigrations = $this->migrationFiles();
        $pending = array_values(array_diff($allMigrations, $applied));

        $postgisAvailable = false;
        if ($postgisRequired && $driver === 'pgsql') {
            try {
                $postgisAvailable = (bool) $db->scalar(
                    "select count(*) from pg_extension where extname = 'postgis'"
                );
            } catch (Throwable) {
                $postgisAvailable = false;
            }
        }

        $missingTables = [];
        $missingColumns = [];
        $missingIndexes = [];
        $missingForeignKeys = [];
        $tablesOk = 0;

        foreach ($requirements as $table => $spec) {
            $spec = is_array($spec) ? $spec : [];
            if (! $this->safeHasTable($connectionName, $table)) {
                $missingTables[] = $table;

                continue;
            }

            $tablesOk++;
            $columns = $this->safeColumns($connectionName, $table);

            foreach ((array) ($spec['columns'] ?? []) as $column) {
                if (! in_array($column, $columns, true)) {
                    $missingColumns[] = "{$table}.{$column}";
                }
            }

            if ($driver === 'pgsql') {
                $indexes = $this->indexes($db, $table);
                foreach ((array) ($spec['indexes'] ?? []) as $index) {
                    if (! in_array($index, $indexes, true)) {
                        $missingIndexes[] = "{$table}.{$index}";
                    }
                }

                $fkMap = $this->foreignKeys($db, $table);
                foreach ((array) ($spec['foreign_keys'] ?? []) as $fk) {
                    $column = (string) ($fk['column'] ?? '');
                    $targetTable = (string) ($fk['references_table'] ?? '');
                    $targetColumn = (string) ($fk['references_column'] ?? 'id');
                    $key = strtolower($column);
                    if ($column === '' || ($fkMap[$key] ?? null) !== strtolower($targetTable.'.'.$targetColumn)) {
                        $missingForeignKeys[] = "{$table}.{$column}->{$targetTable}.{$targetColumn}";
                    }
                }
            }
        }

        if ($driver === 'pgsql' && $postgisRequired) {
            foreach ($spatialTables as $table => $geomColumn) {
                if (! $this->safeHasTable($connectionName, $table)) {
                    continue;
                }
                $udt = $this->columnUdtName($db, $table, (string) $geomColumn);
                if ($udt !== 'geometry') {
                    $missingColumns[] = "{$table}.{$geomColumn} (geometry)";
                }
            }
        }

        $state = [
            'connection' => $connectionName,
            'driver' => $driver,
            'database' => (string) $db->getDatabaseName(),
            'migrations' => [
                'table_present' => $migrationsTablePresent,
                'applied' => count($applied),
                'total' => count($allMigrations),
                'pending' => $pending,
                'pending_count' => count($pending),
            ],
            'postgis' => [
                'required' => $postgisRequired,
                'available' => $postgisAvailable,
            ],
            'requirements' => [
                'tables_total' => count($requirements),
                'tables_ok' => $tablesOk,
                'missing_tables' => array_values(array_unique($missingTables)),
                'missing_columns' => array_values(array_unique($missingColumns)),
                'missing_indexes' => array_values(array_unique($missingIndexes)),
                'missing_foreign_keys' => array_values(array_unique($missingForeignKeys)),
            ],
            'checked_at' => now()->toIso8601String(),
        ];

        $state['status'] = self::resolveStatus($state);

        return $state;
    }

    /**
     * Pure status resolution, unit-testable without touching a database.
     *
     * @param  array<string, mixed>  $state
     */
    public static function resolveStatus(array $state): string
    {
        if (! (bool) ($state['migrations']['table_present'] ?? false)) {
            return self::STATUS_NOT_READY;
        }

        $postgis = $state['postgis'] ?? ['required' => false, 'available' => false];
        if (($state['driver'] ?? '') === 'pgsql' && (bool) ($postgis['required'] ?? false) && ! (bool) ($postgis['available'] ?? false)) {
            return self::STATUS_INCOMPATIBLE;
        }

        $req = $state['requirements'] ?? [];
        $hasMissing = ((array) ($req['missing_tables'] ?? [])) !== []
            || ((array) ($req['missing_columns'] ?? [])) !== []
            || ((array) ($req['missing_indexes'] ?? [])) !== []
            || ((array) ($req['missing_foreign_keys'] ?? [])) !== [];

        $pendingCount = (int) ($state['migrations']['pending_count'] ?? 0);

        if ($pendingCount > 0) {
            return $hasMissing ? self::STATUS_MIGRATION_REQUIRED : self::STATUS_PARTIALLY_READY;
        }

        return $hasMissing ? self::STATUS_INCOMPATIBLE : self::STATUS_READY;
    }

    /**
     * @return array<int, string>
     */
    private function migrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];

        return array_map(static fn (string $path): string => basename($path, '.php'), $files);
    }

    private function safeHasTable(string $connection, string $table): bool
    {
        try {
            return Schema::connection($connection)->hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    private function safeColumns(string $connection, string $table): array
    {
        try {
            return array_map('strval', Schema::connection($connection)->getColumnListing($table));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, string>
     */
    private function indexes(Connection $db, string $table): array
    {
        try {
            $rows = $db->select(
                'select indexname from pg_indexes where schemaname = ? and tablename = ?',
                ['public', $table]
            );

            return array_map(static fn ($row): string => (string) $row->indexname, $rows);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, string> column => "table.column"
     */
    private function foreignKeys(Connection $db, string $table): array
    {
        try {
            $rows = $db->select(
                'select kcu.column_name as column_name, ccu.table_name as foreign_table, ccu.column_name as foreign_column '
                .'from information_schema.table_constraints tc '
                .'join information_schema.key_column_usage kcu on tc.constraint_name = kcu.constraint_name '
                .'join information_schema.constraint_column_usage ccu on tc.constraint_name = ccu.constraint_name '
                .'where tc.constraint_type = ? and tc.table_schema = ? and tc.table_name = ?',
                ['FOREIGN KEY', 'public', $table]
            );

            $map = [];
            foreach ($rows as $row) {
                $map[strtolower((string) $row->column_name)] = strtolower($row->foreign_table.'.'.$row->foreign_column);
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    private function columnUdtName(Connection $db, string $table, string $column): ?string
    {
        try {
            $value = $db->scalar(
                'select udt_name from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?',
                ['public', $table, $column]
            );

            return $value === null ? null : (string) $value;
        } catch (Throwable) {
            return null;
        }
    }
}
