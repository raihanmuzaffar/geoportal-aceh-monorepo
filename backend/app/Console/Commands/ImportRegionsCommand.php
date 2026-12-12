<?php

namespace App\Console\Commands;

use App\Services\RegionImportService;
use App\Services\RegionSpatialMatcherService;
use Illuminate\Console\Command;

/**
 * Artisan command to import official 4-level region CSV/GeoJSON files or run spatial matching.
 */
class ImportRegionsCommand extends Command
{
    protected $signature = 'regions:import
        {level? : provinces|regencies|districts|villages}
        {file? : Absolute or relative path to CSV or GeoJSON file}
        {--format=csv : Input format (csv or geojson)}
        {--source= : Official source attribution string}
        {--year= : Source reference year}
        {--dry-run : Validate and simulate without committing database writes}
        {--spatial-match : Run PostGIS ST_Covers matching on sector records with existing geometries}
        {--overwrite-spatial : Allow spatial matching to overwrite existing region foreign keys}';

    protected $description = 'Import official BPS/Kemendagri/BIG master regions or match sector geometries via PostGIS.';

    public function handle(
        RegionImportService $importService,
        RegionSpatialMatcherService $matcherService,
    ): int {
        if ($this->option('spatial-match')) {
            $report = $matcherService->matchSectorRecords(
                null,
                (bool) $this->option('overwrite-spatial'),
            );
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return ($report['supported'] ?? false) ? self::SUCCESS : self::FAILURE;
        }

        $level = $this->argument('level');
        $file = $this->argument('file');

        if (! is_string($level) || ! is_string($file)) {
            $this->error('Argumen level dan file wajib diisi, kecuali menggunakan opsi --spatial-match.');

            return self::INVALID;
        }

        $yearOption = $this->option('year');
        $sourceYear = $yearOption !== null && ctype_digit((string) $yearOption)
            ? (int) $yearOption
            : null;

        $summary = $importService->importFromFile(
            $level,
            $file,
            (string) ($this->option('format') ?: 'csv'),
            is_string($this->option('source')) ? $this->option('source') : null,
            $sourceYear,
            (bool) $this->option('dry-run'),
        );

        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return count($summary['errors'] ?? []) === 0 ? self::SUCCESS : self::FAILURE;
    }
}
