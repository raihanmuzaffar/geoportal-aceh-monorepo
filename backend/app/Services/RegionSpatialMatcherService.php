<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Matches spatial sector records against official PostGIS region geometries without guessing.
 */
class RegionSpatialMatcherService
{
    /**
     * Sector tables eligible for PostGIS spatial matching and their geometry characteristics.
     *
     * @var array<string, array{geom_column: string, is_polygon: bool}>
     */
    private const SECTOR_TABLES = [
        'populations' => ['geom_column' => 'area', 'is_polygon' => true],
        'health_facilities' => ['geom_column' => 'location', 'is_polygon' => false],
        'schools' => ['geom_column' => 'location', 'is_polygon' => false],
        'agricultural_lands' => ['geom_column' => 'location', 'is_polygon' => true],
        'disaster_incidents' => ['geom_column' => 'location', 'is_polygon' => false],
        'disaster_zones' => ['geom_column' => 'boundary', 'is_polygon' => true],
    ];

    /**
     * Match sector records whose geometry falls inside official master region boundaries.
     *
     * @param  array<int, string>|null  $tables
     * @return array<string, mixed>
     */
    public function matchSectorRecords(?array $tables = null, bool $overwriteExisting = false): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return [
                'supported' => false,
                'message' => 'Pencocokan spasial wilayah memerlukan database PostgreSQL/PostGIS.',
                'tables' => [],
            ];
        }

        $targetTables = $tables !== null && $tables !== []
            ? array_values(array_intersect($tables, array_keys(self::SECTOR_TABLES)))
            : array_keys(self::SECTOR_TABLES);

        $report = [
            'supported' => true,
            'overwrite_existing' => $overwriteExisting,
            'tables' => [],
        ];

        DB::transaction(function () use ($targetTables, $overwriteExisting, &$report): void {
            foreach ($targetTables as $table) {
                $config = self::SECTOR_TABLES[$table];
                $geomCol = $config['geom_column'];
                $probeExpr = $config['is_polygon']
                    ? "ST_PointOnSurface(s.{$geomCol})"
                    : "s.{$geomCol}";

                $matchedVillages = $this->matchVillageLevel($table, $geomCol, $probeExpr, $overwriteExisting);
                $matchedDistricts = $this->matchDistrictLevel($table, $geomCol, $probeExpr, $overwriteExisting);
                $matchedRegencies = $this->matchRegencyLevel($table, $geomCol, $probeExpr, $overwriteExisting);

                $totalWithGeom = (int) DB::table($table)->whereNotNull($geomCol)->count();
                $unmatched = (int) DB::table($table)
                    ->whereNotNull($geomCol)
                    ->whereNull('regency_id')
                    ->whereNull('district_id')
                    ->whereNull('village_id')
                    ->count();

                $report['tables'][$table] = [
                    'scanned_with_geometry' => $totalWithGeom,
                    'matched_villages' => $matchedVillages,
                    'matched_districts' => $matchedDistricts,
                    'matched_regencies' => $matchedRegencies,
                    'unmatched_with_geometry' => $unmatched,
                ];
            }
        });

        return $report;
    }

    private function matchVillageLevel(string $table, string $geomCol, string $probeExpr, bool $overwriteExisting): int
    {
        $guard = $overwriteExisting ? '1 = 1' : 's.village_id IS NULL';

        return DB::update(
            "UPDATE {$table} AS s
             SET
                village_id = match.village_id,
                district_id = match.district_id,
                regency_id = match.regency_id
             FROM (
                SELECT DISTINCT ON (s2.id)
                    s2.id AS sector_id,
                    v.id AS village_id,
                    d.id AS district_id,
                    d.regency_id AS regency_id
                FROM {$table} AS s2
                JOIN villages AS v ON v.geom IS NOT NULL AND ST_Covers(v.geom, " . str_replace('s.', 's2.', $probeExpr) . ")
                JOIN districts AS d ON d.id = v.district_id
                WHERE s2.{$geomCol} IS NOT NULL
                ORDER BY s2.id, v.id
             ) AS match
             WHERE s.id = match.sector_id AND {$guard}"
        );
    }

    private function matchDistrictLevel(string $table, string $geomCol, string $probeExpr, bool $overwriteExisting): int
    {
        $guard = $overwriteExisting ? 's.village_id IS NULL' : 's.district_id IS NULL';

        return DB::update(
            "UPDATE {$table} AS s
             SET
                district_id = match.district_id,
                regency_id = match.regency_id
             FROM (
                SELECT DISTINCT ON (s2.id)
                    s2.id AS sector_id,
                    d.id AS district_id,
                    d.regency_id AS regency_id
                FROM {$table} AS s2
                JOIN districts AS d ON d.geom IS NOT NULL AND ST_Covers(d.geom, " . str_replace('s.', 's2.', $probeExpr) . ")
                WHERE s2.{$geomCol} IS NOT NULL
                ORDER BY s2.id, d.id
             ) AS match
             WHERE s.id = match.sector_id AND {$guard}"
        );
    }

    private function matchRegencyLevel(string $table, string $geomCol, string $probeExpr, bool $overwriteExisting): int
    {
        $guard = $overwriteExisting ? 's.district_id IS NULL' : 's.regency_id IS NULL';

        return DB::update(
            "UPDATE {$table} AS s
             SET regency_id = match.regency_id
             FROM (
                SELECT DISTINCT ON (s2.id)
                    s2.id AS sector_id,
                    r.id AS regency_id
                FROM {$table} AS s2
                JOIN regencies AS r ON r.geom IS NOT NULL AND ST_Covers(r.geom, " . str_replace('s.', 's2.', $probeExpr) . ")
                WHERE s2.{$geomCol} IS NOT NULL
                ORDER BY s2.id, r.id
             ) AS match
             WHERE s.id = match.sector_id AND {$guard}"
        );
    }
}
