<?php

namespace App\Services;

use App\Models\DatasetVersion;
use App\Models\MlTarget;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DatasetValidationService
{
    public function __construct(
        private readonly ?RegionCodeNormalizer $regionNormalizer = null,
        private readonly ?XlsxSpreadsheetService $xlsxService = null,
    ) {}

    private function regionHelper(): RegionCodeNormalizer
    {
        return $this->regionNormalizer ?? new RegionCodeNormalizer;
    }

    private function xlsxHelper(): XlsxSpreadsheetService
    {
        return $this->xlsxService ?? new XlsxSpreadsheetService;
    }

    public function normalizeRowsForVersion(DatasetVersion $version, ?string $targetSlug = null): array
    {
        $raw = $this->readRows($version);
        $category = $version->dataset->category;
        $resolvedTarget = $targetSlug ?? $this->resolveTargetSlug($version);
        $schema = $this->resolveSchema($category, $resolvedTarget);

        $normalizedRows = $this->normalizeRows($raw['rows'], $category, $schema);

        return [
            'headers' => $raw['headers'],
            'rows' => $normalizedRows,
            'raw_rows_count' => count($raw['rows']),
            'schema_category' => $category,
            'schema_target' => $resolvedTarget,
        ];
    }

    /**
     * Re-verify stored dataset artifact existence, maximum allowed size, and SHA-256 checksum on disk.
     */
    public function verifyVersionIntegrity(DatasetVersion $version, ?int $maxBytes = null): string
    {
        $diskName = $version->disk === 'private' ? 'local' : $version->disk;
        $disk = Storage::disk($diskName);
        if (! $version->stored_path || ! $disk->exists($version->stored_path)) {
            throw new RuntimeException('Berkas dataset tervalidasi tidak ditemukan di penyimpanan terproteksi.', 422);
        }

        $stream = $disk->readStream($version->stored_path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Berkas dataset tervalidasi tidak dapat dibaca dari penyimpanan.', 422);
        }

        $ctx = hash_init('sha256');
        $bytes = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                fclose($stream);
                throw new RuntimeException('Gagal menghitung checksum SHA-256 berkas dataset.', 422);
            }
            $bytes += strlen($chunk);
            hash_update($ctx, $chunk);
        }
        fclose($stream);

        $limit = $maxBytes ?? (int) config('services.ml.max_training_dataset_bytes', 26214400);
        if ($limit > 0 && $bytes > $limit) {
            throw new RuntimeException(
                "Ukuran dataset ({$bytes} bytes) melebihi batas maksimum training ({$limit} bytes).",
                422,
            );
        }

        $actualChecksum = hash_final($ctx);
        if (! is_string($version->checksum) || ! hash_equals(strtolower($version->checksum), strtolower($actualChecksum))) {
            throw new RuntimeException(
                'Checksum SHA-256 berkas dataset tidak cocok dengan catatan governance resmi.',
                422,
            );
        }

        return $actualChecksum;
    }

    /**
     * Normalize dataset rows strictly according to schema without mutating raw source files.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $schema
     * @return array<int, array<string, mixed>>
     */
    public function normalizeRows(array $rows, string $category, array $schema): array
    {
        $numericColumns = $schema['numeric_columns'] ?? [];
        $integerColumns = $schema['integer_columns'] ?? [];
        $normalized = [];

        foreach ($rows as $index => $row) {
            $out = [];
            foreach ($row as $column => $rawValue) {
                $colName = (string) $column;

                if (! in_array($colName, $numericColumns, true)) {
                    if ($rawValue === null) {
                        $out[$colName] = null;
                    } elseif (is_string($rawValue)) {
                        $trimmed = trim($rawValue);
                        $out[$colName] = $trimmed === '' ? null : $trimmed;
                    } elseif (is_int($rawValue) || is_float($rawValue)) {
                        $out[$colName] = (string) $rawValue;
                    } else {
                        $out[$colName] = $rawValue;
                    }

                    continue;
                }

                if ($rawValue === null) {
                    $out[$colName] = null;

                    continue;
                }

                if (is_bool($rawValue)) {
                    throw new RuntimeException(
                        "Nilai kolom numerik '{$colName}' pada baris ".($index + 2).' tidak valid.',
                        422,
                    );
                }

                $rawStr = trim((string) $rawValue);
                if ($rawStr === '') {
                    $out[$colName] = null;

                    continue;
                }

                $normStr = $this->normalizeNumericValue($rawStr, $category, $colName, $schema);
                if (! is_numeric($normStr) || ! is_finite((float) $normStr)) {
                    throw new RuntimeException(
                        "Format angka pada kolom '{$colName}' baris ".($index + 2)." ('{$rawStr}') tidak valid.",
                        422,
                    );
                }

                $floatVal = (float) $normStr;
                if (in_array($colName, $integerColumns, true)) {
                    if (fmod($floatVal, 1.0) !== 0.0) {
                        throw new RuntimeException(
                            "Kolom '{$colName}' pada baris ".($index + 2).' harus berupa bilangan bulat.',
                            422,
                        );
                    }
                    $out[$colName] = (int) round($floatVal);
                } else {
                    $out[$colName] = $floatVal;
                }
            }

            $normalized[] = $out;
        }

        return $normalized;
    }

    private function resolveSchema(string $category, ?string $targetSlug = null): array
    {
        $schema = ($targetSlug ? config("datasets.target_schemas.{$targetSlug}") : null)
            ?? config("datasets.schemas.{$category}");

        if (! is_array($schema)) {
            throw new RuntimeException("Skema validasi untuk kategori {$category} belum dikonfigurasi.", 422);
        }

        return $schema;
    }

    public function readRows(DatasetVersion $version): array
    {
        $format = strtolower($version->format);

        if ($format === 'csv') {
            return $this->readCsv($version);
        }

        if ($format === 'xlsx') {
            return $this->readXlsx($version);
        }

        if (in_array($format, ['json', 'geojson'], true)) {
            return $this->readJson($version);
        }

        throw new RuntimeException('Format dataset belum didukung untuk pembacaan baris.');
    }

    public function preview(DatasetVersion $version, int $limit = 10): array
    {
        $safeLimit = max(1, min(50, $limit));
        $raw = $this->readRows($version);
        $profile = $this->buildProfileFromParsedRows($version, $raw['headers'], $raw['rows']);

        return [
            'headers' => $raw['headers'],
            'rows' => array_slice($raw['rows'], 0, $safeLimit),
            'total_rows' => count($raw['rows']),
            'column_count' => count($raw['headers']),
            'preview_limit' => $safeLimit,
            'profile' => $profile,
        ];
    }

    public function profile(DatasetVersion $version): array
    {
        $raw = $this->readRows($version);

        return $this->buildProfileFromParsedRows($version, $raw['headers'], $raw['rows']);
    }

    /**
     * Run non-destructive, target-specific deterministic preprocessing readiness and feature normalization.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public function preprocess(DatasetVersion $version, ?string $targetSlug = null, array $parameters = []): array
    {
        $version->loadMissing(['dataset', 'validations']);
        $latestValidation = $version->validations->sortByDesc('id')->first();
        if (! $latestValidation || $latestValidation->status !== 'passed') {
            throw new RuntimeException('Dataset versi ini harus lolos validasi 14-poin sebelum preprocessing dijalankan.', 422);
        }

        $meta = is_array($version->metadata) ? $version->metadata : [];
        if ((bool) ($meta['data_quality_report']['pii_detection']['detected'] ?? false)) {
            throw new RuntimeException('Dataset mengandung kolom/pola PII dan dilarang masuk tahap preprocessing.', 422);
        }

        $checksum = $this->verifyVersionIntegrity($version);
        $category = $version->dataset->category;
        $resolvedTarget = $targetSlug ?: ($this->resolveTargetSlug($version) ?? '');
        $schema = $this->resolveSchema($category, $resolvedTarget !== '' ? $resolvedTarget : null);

        $leakageCols = array_values($schema['forbidden_leakage_columns'] ?? []);
        $normalizedResult = $this->normalizeRowsForVersion($version, $resolvedTarget !== '' ? $resolvedTarget : null);
        $headers = $normalizedResult['headers'];
        $rows = $normalizedResult['rows'];

        $detectedLeakage = array_values(array_intersect($headers, $leakageCols));
        if ($detectedLeakage !== []) {
            throw new RuntimeException(
                'Preprocessing diblokir karena terdeteksi kolom kebocoran pasca-kejadian: '.implode(', ', $detectedLeakage),
                422,
            );
        }

        $numericCols = $schema['numeric_columns'] ?? [];
        $requiredCols = $schema['required_columns'] ?? [];
        $candidateFeaturePool = array_values(array_diff($numericCols, ['tahun']));
        $completeFeatures = [];
        $excludedOptional = [];

        foreach ($candidateFeaturePool as $col) {
            if (! in_array($col, $headers, true)) {
                continue;
            }
            $hasMissing = false;
            foreach ($rows as $row) {
                $val = $row[$col] ?? null;
                if ($val === null || $val === '') {
                    $hasMissing = true;
                    break;
                }
            }
            if ($hasMissing) {
                $excludedOptional[] = $col;
            } else {
                $completeFeatures[] = $col;
            }
        }

        $requestedFeatures = is_array($parameters['features'] ?? null)
            ? array_values(array_intersect($headers, array_map('strval', $parameters['features'])))
            : [];
        $selectedFeatures = $requestedFeatures !== [] ? $requestedFeatures : $completeFeatures;

        $readyRows = 0;
        foreach ($rows as $row) {
            $ok = true;
            foreach ($requiredCols as $req) {
                $v = $row[$req] ?? null;
                if ($v === null || trim((string) $v) === '') {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $readyRows++;
            }
        }

        $regionNormalizedCount = 0;
        $truncatedFixedCount = 0;
        $regionCol = $schema['region_column'] ?? (in_array('kode_wilayah', $headers, true) ? 'kode_wilayah' : null);
        if ($regionCol && in_array($regionCol, $headers, true)) {
            $schemeHint = is_string($meta['dataset_contract']['region_code_scheme'] ?? null)
                ? $meta['dataset_contract']['region_code_scheme']
                : null;
            $helper = $this->regionHelper();
            foreach ($rows as $row) {
                $rawCode = trim((string) ($row[$regionCol] ?? ''));
                if ($rawCode === '') {
                    continue;
                }
                $check = $helper->normalize($rawCode, $schemeHint, isset($row['nama_wilayah']) ? (string) $row['nama_wilayah'] : null);
                if ($check['valid']) {
                    $regionNormalizedCount++;
                    if (! empty($check['excel_truncated'])) {
                        $truncatedFixedCount++;
                    }
                }
            }
        }

        $minRows = (int) ($schema['min_rows'] ?? 4);

        return [
            'dataset_version_id' => $version->id,
            'sector' => $category,
            'target_slug' => $resolvedTarget !== '' ? $resolvedTarget : null,
            'dataset_checksum' => $checksum,
            'rows_input' => count($rows),
            'rows_ready' => $readyRows,
            'dropped_incomplete_rows' => max(0, count($rows) - $readyRows),
            'selected_features' => $selectedFeatures,
            'complete_numeric_features' => $completeFeatures,
            'excluded_optional_columns' => $excludedOptional,
            'excluded_leakage_columns' => $leakageCols,
            'region_codes_normalized_count' => $regionNormalizedCount,
            'excel_truncated_regions_count' => $truncatedFixedCount,
            'missing_value_policy' => 'strict_reject_required_exclude_incomplete_optional_never_zero_fill',
            'scaling_policy' => 'StandardScaler dijalankan terisolasi di ML worker saat training',
            'split_feasibility' => [
                'ready_for_training' => $readyRows >= $minRows,
                'minimum_rows_required' => $minRows,
                'estimated_train_rows' => $readyRows >= 5 ? (int) round($readyRows * 0.8) : $readyRows,
                'estimated_eval_rows' => $readyRows >= 5 ? max(1, $readyRows - (int) round($readyRows * 0.8)) : 0,
            ],
            'processed_at' => now()->toIso8601String(),
        ];
    }

    public function validate(DatasetVersion $version): array
    {
        $format = strtolower($version->format);
        $startedAt = now();

        if (! in_array($format, ['csv', 'xlsx', 'json', 'geojson'], true)) {
            throw new RuntimeException('Format dataset belum didukung untuk validasi.');
        }

        $rows = $this->readRows($version);

        $category = $version->dataset->category;
        $targetSlug = $this->resolveTargetSlug($version);
        $schema = $this->resolveSchema($category, $targetSlug);

        $headers = $rows['headers'];
        $data = $rows['rows'];
        $required = $schema['required_columns'] ?? [];
        $numeric = $schema['numeric_columns'] ?? [];
        $integerColumns = $schema['integer_columns'] ?? [];
        $positive = $schema['positive_columns'] ?? [];
        $nonNegative = $schema['non_negative_columns'] ?? [];
        $coordinateColumns = $schema['coordinate_columns'] ?? [];
        $dateColumns = $schema['date_columns'] ?? [];
        $regionColumn = $schema['region_column'] ?? null;
        $yearColumn = $schema['year_column'] ?? null;
        $categoricalTargets = $schema['categorical_targets'] ?? [];
        $targetColumn = $schema['target_column'] ?? null;
        if (! $targetColumn && $categoricalTargets !== []) {
            foreach ($categoricalTargets as $candTarget) {
                if (in_array($candTarget, $headers, true)) {
                    $targetColumn = $candTarget;
                    break;
                }
            }
        }
        $minCompleteNumeric = (int) ($schema['min_complete_numeric'] ?? 0);
        $minClassSamples = (int) ($schema['min_class_samples'] ?? 1);
        $minRowsPerRegion = (int) ($schema['min_rows_per_region'] ?? 0);
        $targetAnyOf = $schema['target_any_of'] ?? [];
        $atLeastOneColumn = $schema['at_least_one_column'] ?? [];
        $minRows = (int) ($schema['min_rows'] ?? 1);

        $foundPiiHeaders = array_values(array_filter(
            $headers,
            fn (string $col): bool => $this->isForbiddenPiiColumnName($col),
        ));
        $forbiddenLeakageColumns = array_values($schema['forbidden_leakage_columns'] ?? []);
        $foundLeakageHeaders = array_values(array_intersect($headers, $forbiddenLeakageColumns));
        $piiValueColumns = [];
        $regionWhitelist = ['kode_wilayah', 'kode_provinsi', 'kode_kabupaten', 'kode_kabupaten_kota', 'kode_kecamatan', 'kode_kelurahan_desa', 'bps_kode_kabupaten', 'kemendagri_kode_kabupaten_kota'];

        $missingColumns = array_values(array_diff($required, $headers));
        $duplicateHeaders = $this->findDuplicateValues($headers);
        $missingFeatureGroup = $atLeastOneColumn !== []
            && array_intersect($atLeastOneColumn, $headers) === [];
        $missingTargetGroup = $targetAnyOf !== []
            && array_intersect($targetAnyOf, $headers) === [];

        $invalidRows = [];
        $validRows = 0;
        $duplicateRowCount = 0;
        $columnProblems = [];
        $warnings = [];
        $numericValuesByCol = [];
        $observedYearsByRegion = [];

        foreach ($headers as $header) {
            $columnProblems[$header] = [
                'empty' => 0,
                'invalid_type' => 0,
                'duplicates' => 0,
            ];
        }

        $seenRows = [];
        $seenRegionYears = [];
        $regionYearCollisions = [];
        $regionRowCounts = [];
        $distinctTargetClasses = [];
        $targetClassRawVariants = [];
        $outsideAcehCoords = 0;
        $regionNormalizer = $this->regionHelper();
        $versionMeta = is_array($version->metadata) ? $version->metadata : [];
        $schemeHint = is_string($versionMeta['dataset_contract']['region_code_scheme'] ?? null)
            ? $versionMeta['dataset_contract']['region_code_scheme']
            : null;
        $nameCol = in_array('nama_wilayah', $headers, true)
            ? 'nama_wilayah'
            : (in_array('bps_nama_kabupaten', $headers, true) ? 'bps_nama_kabupaten' : null);
        $parentProvCol = in_array('kode_provinsi', $headers, true)
            ? 'kode_provinsi'
            : (in_array('bps_kode_provinsi', $headers, true) ? 'bps_kode_provinsi' : null);
        $invalidRegionCodesList = [];
        $excelTruncatedRegions = [];
        $regionNameMismatches = [];
        $namePrefixVariants = [];
        $observedCanonicalRegions = [];
        $observedRegionYearValues = [];
        $yearOutOfRangeRows = [];

        foreach ($data as $index => $row) {
            $rowProblems = [];
            $serialized = json_encode($row, JSON_UNESCAPED_UNICODE);

            if (isset($seenRows[$serialized])) {
                $duplicateRowCount++;
                $rowProblems[] = 'duplikat';
                $columnProblems['_duplikat'] ??= [
                    'empty' => 0,
                    'invalid_type' => 0,
                    'duplicates' => 0,
                ];
                $columnProblems['_duplikat']['duplicates']++;
            } else {
                $seenRows[$serialized] = true;
            }

            foreach ($headers as $column) {
                $rawCell = $row[$column] ?? null;
                if (is_bool($rawCell) && in_array($column, $numeric, true)) {
                    $columnProblems[$column]['invalid_type']++;
                    $rowProblems[] = "{$column}: bukan angka";

                    continue;
                }

                $value = is_bool($rawCell)
                    ? ($rawCell ? 'true' : 'false')
                    : trim((string) ($rawCell ?? ''));
                $isOptionalNonRequired = ! in_array($column, $required, true)
                    && $column !== $targetColumn
                    && ! in_array($column, $targetAnyOf, true);

                if ($value === '') {
                    if (! $isOptionalNonRequired) {
                        $columnProblems[$column]['empty']++;
                        $rowProblems[] = "{$column}: kosong";
                    } else {
                        $columnProblems[$column]['empty']++;
                    }

                    continue;
                }

                if ($targetColumn === $column) {
                    $normalizedClass = strtolower($value);
                    $distinctTargetClasses[$normalizedClass] = ($distinctTargetClasses[$normalizedClass] ?? 0) + 1;
                    $targetClassRawVariants[$normalizedClass][$value] = true;
                }

                if (in_array($column, $dateColumns, true)) {
                    if (! $this->isValidDate($value)) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: format tanggal tidak valid";
                    }

                    continue;
                }

                if (in_array($column, $numeric, true)) {
                    $normalized = $this->normalizeNumericValue(
                        $value,
                        $category,
                        $column,
                        $schema,
                    );
                    if (! is_numeric($normalized) || ! is_finite((float) $normalized)) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: bukan angka";

                        continue;
                    }

                    $numVal = (float) $normalized;
                    $numericValuesByCol[$column][] = $numVal;
                    if (in_array($column, $integerColumns, true) && fmod($numVal, 1.0) !== 0.0) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: harus berupa bilangan bulat";
                    }

                    if (in_array($column, $positive, true) && $numVal <= 0) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: harus lebih dari nol";
                    }

                    if (in_array($column, $nonNegative, true) && $numVal < 0) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: tidak boleh negatif";
                    }

                    if (in_array($column, $coordinateColumns, true)) {
                        if ($column === 'latitude' && ($numVal < -90 || $numVal > 90)) {
                            $columnProblems[$column]['invalid_type']++;
                            $rowProblems[] = 'latitude: di luar rentang -90..90';
                        } elseif ($column === 'longitude' && ($numVal < -180 || $numVal > 180)) {
                            $columnProblems[$column]['invalid_type']++;
                            $rowProblems[] = 'longitude: di luar rentang -180..180';
                        } elseif (
                            ($column === 'latitude' && ($numVal < 1.0 || $numVal > 6.6))
                            || ($column === 'longitude' && ($numVal < 94.5 || $numVal > 98.8))
                        ) {
                            $outsideAcehCoords++;
                        }
                    }
                }

                if (! in_array($column, $regionWhitelist, true) && preg_match('/^\d{16}$/', $value) === 1) {
                    $piiValueColumns[$column] = true;
                }

                if ($regionColumn === $column) {
                    $nameVal = $nameCol !== null ? trim((string) ($row[$nameCol] ?? '')) : null;
                    $parentVal = $parentProvCol !== null ? ($row[$parentProvCol] ?? null) : null;
                    $regCheck = $regionNormalizer->normalize(
                        $value,
                        $schemeHint,
                        $nameVal !== '' ? $nameVal : null,
                        $parentVal,
                    );
                    if (! $regCheck['valid']) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: ".($regCheck['reason'] ?? 'kode wilayah Aceh tidak dikenal');
                        $invalidRegionCodesList[] = [
                            'row' => $index + 2,
                            'raw_code' => $value,
                            'reason' => $regCheck['reason'],
                        ];
                    } else {
                        $canonCode = (string) ($regCheck['normalized_code'] ?? $regCheck['bps_regency_code'] ?? '');
                        if ($canonCode !== '') {
                            $observedCanonicalRegions[$canonCode] = true;
                        }
                        if ($regCheck['excel_truncated']) {
                            $excelTruncatedRegions[$value] = $regCheck['kemendagri_regency_code'];
                        }
                        if (! empty($regCheck['name_mismatch'])) {
                            $regionNameMismatches[] = [
                                'row' => $index + 2,
                                'code' => $canonCode,
                                'given_name' => $nameVal,
                                'canonical_name' => $regCheck['canonical_name'] ?? null,
                            ];
                        }
                        if ($nameVal !== null && preg_match('/^(kab\.|kt\.)/i', $nameVal) === 1) {
                            $namePrefixVariants[$nameVal] = true;
                        }
                    }
                }
            }

            if (in_array('tahun', $headers, true)) {
                $rawYear = trim((string) ($row['tahun'] ?? ''));
                if ($rawYear !== '') {
                    $normYear = $this->normalizeNumericValue($rawYear, $category, 'tahun', $schema);
                    if (is_numeric($normYear) && is_finite((float) $normYear) && fmod((float) $normYear, 1.0) === 0.0) {
                        $yInt = (int) round((float) $normYear);
                        if ($yInt < 1990 || $yInt > 2100) {
                            $yearOutOfRangeRows[] = ['row' => $index + 2, 'tahun' => $yInt];
                        }
                        $rKey = $regionColumn && isset($row[$regionColumn]) ? trim((string) $row[$regionColumn]) : '1100';
                        $regNorm = $regionNormalizer->normalize($rKey, $schemeHint);
                        $canonReg = $regNorm['normalized_code'] ?? $rKey;
                        $observedYearsByRegion[$canonReg][$yInt] = true;

                        $collisionKey = "{$canonReg}|{$yInt}".(isset($row['jenis_bencana']) ? ('|'.strtolower(trim((string) $row['jenis_bencana']))) : '');
                        if (isset($regionYearCollisions[$collisionKey])) {
                            $regionYearCollisions[$collisionKey]++;
                        } else {
                            $regionYearCollisions[$collisionKey] = 1;
                        }

                        $rowNumericVec = [];
                        foreach ($numeric as $nCol) {
                            if ($nCol !== 'tahun' && array_key_exists($nCol, $row) && trim((string) $row[$nCol]) !== '') {
                                $nNorm = $this->normalizeNumericValue((string) $row[$nCol], $category, $nCol, $schema);
                                if (is_numeric($nNorm)) {
                                    $rowNumericVec[$nCol] = round((float) $nNorm, 4);
                                }
                            }
                        }
                        if ($rowNumericVec !== []) {
                            $observedRegionYearValues[$canonReg][$yInt] = $rowNumericVec;
                        }
                    }
                }
            }

            if ($yearColumn && in_array($yearColumn, $headers, true)) {
                $rawRegion = trim((string) ($row[$regionColumn] ?? '1100'));
                $regNormYear = $regionNormalizer->normalize($rawRegion, $schemeHint);
                $regionVal = $regNormYear['normalized_code'] ?? $rawRegion;
                $rawYear = trim((string) ($row[$yearColumn] ?? ''));
                if ($rawYear !== '') {
                    $normYear = $this->normalizeNumericValue($rawYear, $category, $yearColumn, $schema);
                    $yearVal = (is_numeric($normYear) && is_finite((float) $normYear) && fmod((float) $normYear, 1.0) === 0.0)
                        ? (string) (int) round((float) $normYear)
                        : $rawYear;
                    $key = "{$regionVal}|{$yearVal}";
                    if (isset($seenRegionYears[$key])) {
                        $rowProblems[] = "{$yearColumn}: tahun {$yearVal} duplikat untuk wilayah {$regionVal}";
                    }
                    $seenRegionYears[$key] = true;
                    $regionRowCounts[$regionVal] = ($regionRowCounts[$regionVal] ?? 0) + 1;
                }
            }

            foreach ($missingColumns as $missingColumn) {
                $rowProblems[] = "{$missingColumn}: kolom wajib tidak tersedia";
            }

            if ($rowProblems === []) {
                $validRows++;
            } else {
                $invalidRows[] = [
                    'row' => $index + 2,
                    'problems' => array_values(array_unique($rowProblems)),
                ];
            }
        }

        $checkedRows = count($data);
        $invalidCount = count($invalidRows);
        $anomalies = [];

        if ($checkedRows === 0) {
            $anomalies[] = [
                'type' => 'empty_dataset',
                'message' => 'Dataset tidak memiliki baris data yang dapat divalidasi.',
            ];
        } elseif ($checkedRows < $minRows) {
            $anomalies[] = [
                'type' => 'insufficient_observations',
                'message' => "Jumlah baris ({$checkedRows}) kurang dari batas minimum {$minRows} observasi untuk pipeline ini.",
                'minimum_required' => $minRows,
                'actual_rows' => $checkedRows,
            ];
        }

        $flaggedPiiColumns = array_values(array_unique(array_merge($foundPiiHeaders, array_keys($piiValueColumns))));
        if ($flaggedPiiColumns !== []) {
            $anomalies[] = [
                'type' => 'pii_not_allowed',
                'message' => 'Dataset ML tidak boleh mengandung kolom atau pola identitas pribadi/pasien (PII).',
                'columns' => $flaggedPiiColumns,
            ];
        }

        if ($foundLeakageHeaders !== []) {
            $anomalies[] = [
                'type' => 'leakage_columns_detected',
                'message' => 'Kolom dampak pasca-kejadian (data leakage) dilarang pada dataset training untuk mencegah kebocoran label.',
                'columns' => $foundLeakageHeaders,
            ];
        }

        if ($excelTruncatedRegions !== []) {
            $warnings[] = 'Ditemukan kode Kemendagri yang kehilangan nol di akhir (contoh: '.implode(', ', array_keys($excelTruncatedRegions)).').';
        }

        if ($missingColumns !== []) {
            $anomalies[] = [
                'type' => 'missing_columns',
                'columns' => $missingColumns,
            ];
        }

        if ($missingFeatureGroup) {
            $anomalies[] = [
                'type' => 'missing_feature_columns',
                'message' => 'Minimal satu kolom indikator fitur numerik harus tersedia.',
                'columns' => $atLeastOneColumn,
            ];
        }

        if ($missingTargetGroup) {
            $anomalies[] = [
                'type' => 'missing_target_column',
                'message' => 'Kolom target supervised learning tidak ditemukan pada dataset.',
                'columns' => $targetAnyOf,
            ];
        }

        if ($targetColumn && in_array($targetColumn, $headers, true) && count($distinctTargetClasses) < 2 && $checkedRows > 0) {
            $anomalies[] = [
                'type' => 'insufficient_target_classes',
                'message' => 'Kolom target klasifikasi harus memiliki minimal 2 kategori risiko yang berbeda.',
            ];
        }

        $underrepresentedClasses = $minClassSamples > 1 && $checkedRows > 0
            ? array_filter($distinctTargetClasses, fn (int $cnt) => $cnt < $minClassSamples)
            : [];
        if ($underrepresentedClasses !== []) {
            $anomalies[] = [
                'type' => 'insufficient_class_samples',
                'message' => "Setiap kelas target harus memiliki minimal {$minClassSamples} observasi.",
                'classes' => $underrepresentedClasses,
            ];
        }

        $insufficientRegions = $minRowsPerRegion > 0 && $checkedRows > 0
            ? array_filter($regionRowCounts, fn (int $cnt) => $cnt < $minRowsPerRegion)
            : [];
        if ($insufficientRegions !== []) {
            $anomalies[] = [
                'type' => 'insufficient_region_series',
                'message' => "Setiap kode_wilayah pada deret waktu harus memiliki minimal {$minRowsPerRegion} observasi tahunan.",
                'regions' => $insufficientRegions,
            ];
        }

        $completeAtLeastOne = array_values(array_filter(
            array_intersect($atLeastOneColumn, $headers),
            fn (string $col) => ($columnProblems[$col]['empty'] ?? 0) === 0
                && ($columnProblems[$col]['invalid_type'] ?? 0) === 0,
        ));
        $noCompleteFeatureGroup = $atLeastOneColumn !== []
            && ! $missingFeatureGroup
            && $checkedRows > 0
            && $completeAtLeastOne === [];
        if ($noCompleteFeatureGroup) {
            $anomalies[] = [
                'type' => 'incomplete_feature_columns',
                'message' => 'Minimal satu kolom indikator fitur numerik harus terisi lengkap tanpa nilai kosong (NaN).',
                'columns' => array_values(array_intersect($atLeastOneColumn, $headers)),
            ];
        }

        $completeNumericCols = array_values(array_filter(
            array_intersect(array_diff($numeric, ['tahun']), $headers),
            fn (string $col) => ($columnProblems[$col]['empty'] ?? 0) === 0
                && ($columnProblems[$col]['invalid_type'] ?? 0) === 0,
        ));
        $insufficientNumericFeatures = $minCompleteNumeric > 0
            && $checkedRows > 0
            && count($completeNumericCols) < $minCompleteNumeric;
        if ($insufficientNumericFeatures) {
            $anomalies[] = [
                'type' => 'insufficient_complete_numeric_features',
                'message' => "Clustering membutuhkan minimal {$minCompleteNumeric} kolom fitur numerik lengkap tanpa nilai kosong (ditemukan ".count($completeNumericCols).').',
                'columns' => $completeNumericCols,
            ];
        }

        foreach ($headers as $col) {
            $emptyCount = (int) ($columnProblems[$col]['empty'] ?? 0);
            $isOptional = ! in_array($col, $required, true)
                && $col !== $targetColumn
                && ! in_array($col, $targetAnyOf, true);
            if ($isOptional && $emptyCount > 0 && $checkedRows > 0) {
                $warnings[] = "Kolom opsional '{$col}' memiliki {$emptyCount} nilai kosong dan akan dikecualikan dari pemilihan fitur otomatis kecuali diisi lengkap.";
            }
        }

        if ($duplicateHeaders !== []) {
            $anomalies[] = [
                'type' => 'duplicate_headers',
                'columns' => $duplicateHeaders,
            ];
        }

        if ($invalidRows !== []) {
            $anomalies[] = [
                'type' => 'invalid_rows',
                'count' => $invalidCount,
                'examples' => array_slice($invalidRows, 0, 20),
            ];
        }

        if ($outsideAcehCoords > 0) {
            $warnings[] = "Ditemukan {$outsideAcehCoords} nilai koordinat di luar rentang geografis umum Provinsi Aceh.";
        }

        $periodGaps = [];
        foreach ($observedYearsByRegion as $regCodeKey => $yearsMap) {
            $yrs = array_keys($yearsMap);
            sort($yrs);
            if (count($yrs) > 1) {
                $missingYrs = [];
                for ($y = $yrs[0]; $y <= $yrs[count($yrs) - 1]; $y++) {
                    if (! isset($yearsMap[$y])) {
                        $missingYrs[] = $y;
                    }
                }
                if ($missingYrs !== []) {
                    $periodGaps[] = [
                        'region' => (string) $regCodeKey,
                        'observed_years' => count($yrs),
                        'missing_years' => $missingYrs,
                    ];
                }
            }
        }

        if ($minRowsPerRegion > 0 && $periodGaps !== []) {
            $anomalies[] = [
                'type' => 'period_gaps',
                'message' => 'Terdapat celah tahun hilang pada deret waktu historis wilayah.',
                'details' => array_slice($periodGaps, 0, 10),
            ];
        }

        $numericRanges = [];
        $outliersReport = [];
        foreach ($numericValuesByCol as $numCol => $vals) {
            if ($vals === [] || $numCol === 'tahun') {
                continue;
            }
            sort($vals);
            $cnt = count($vals);
            $mean = array_sum($vals) / $cnt;
            $numericRanges[$numCol] = [
                'min' => round($vals[0], 4),
                'max' => round($vals[$cnt - 1], 4),
                'mean' => round($mean, 4),
            ];
            if ($cnt >= 4) {
                $q1 = $this->linearQuantile($vals, 0.25);
                $q3 = $this->linearQuantile($vals, 0.75);
                $iqr = $q3 - $q1;
                if ($iqr > 0) {
                    $lo = $q1 - 1.5 * $iqr;
                    $hi = $q3 + 1.5 * $iqr;
                    $outCnt = count(array_filter($vals, fn (float $v) => $v < $lo || $v > $hi));
                    if ($outCnt > 0) {
                        $outliersReport[$numCol] = [
                            'count' => $outCnt,
                            'lower_fence' => round($lo, 4),
                            'upper_fence' => round($hi, 4),
                        ];
                    }
                }
            }
        }

        $featureCompleteness = [];
        foreach ($headers as $h) {
            $empty = (int) ($columnProblems[$h]['empty'] ?? 0);
            $featureCompleteness[$h] = $checkedRows > 0
                ? round((($checkedRows - $empty) / $checkedRows) * 100.0, 2)
                : 0.0;
        }

        $regionSummary = $regionColumn && in_array($regionColumn, $headers, true)
            ? $regionNormalizer->summarizeDatasetRegions($data, $regionColumn, $nameCol, $schemeHint, $parentProvCol)
            : ['scheme_detected' => 'none', 'unique_canonical_regions' => 0];

        $contractMeta = is_array($versionMeta['dataset_contract'] ?? null) ? $versionMeta['dataset_contract'] : [];
        $sourceText = trim((string) ($contractMeta['source_organization'] ?? $version->dataset->source ?? ''));
        $sourceComplete = $sourceText !== '';
        if (! $sourceComplete) {
            $warnings[] = 'Metadata sumber instansi resmi belum diisi; approval training produksi memerlukan sumber yang jelas.';
        }

        $status = $checkedRows >= $minRows
            && $flaggedPiiColumns === []
            && $foundLeakageHeaders === []
            && $missingColumns === []
            && ! $missingFeatureGroup
            && ! $noCompleteFeatureGroup
            && ! $insufficientNumericFeatures
            && ! $missingTargetGroup
            && (! $targetColumn || (count($distinctTargetClasses) >= 2 && $underrepresentedClasses === []))
            && $insufficientRegions === []
            && ! ($minRowsPerRegion > 0 && $periodGaps !== [])
            && $duplicateHeaders === []
            && $invalidCount === 0
            ? 'passed'
            : 'failed';

        $recommendations = [];
        if ($flaggedPiiColumns !== []) {
            $recommendations[] = 'Hapus seluruh kolom/pola PII ('.implode(', ', $flaggedPiiColumns).') sebelum mengunggah dataset ke pipeline ML.';
        }
        if ($foundLeakageHeaders !== []) {
            $recommendations[] = 'Hapus kolom dampak pasca-kejadian/leakage ('.implode(', ', $foundLeakageHeaders).') dari dataset training.';
        }
        if ($insufficientNumericFeatures) {
            $recommendations[] = "Sediakan minimal {$minCompleteNumeric} fitur numerik agregat lengkap tanpa nilai kosong agar K-Means dapat dilatih.";
        }
        if ($checkedRows === 0) {
            $recommendations[] = 'Tambahkan minimal satu baris data yang valid sebelum validasi dan import.';
        } elseif ($checkedRows < $minRows) {
            $recommendations[] = "Lengkapi dataset hingga minimal {$minRows} baris observasi agar layak digunakan untuk training.";
        }

        if ($missingColumns !== []) {
            $recommendations[] = 'Lengkapi atau ganti nama kolom wajib sebelum import dan training.';
        }
        if ($missingFeatureGroup) {
            $recommendations[] = 'Tambahkan minimal satu kolom indikator numerik kesehatan ('.implode(', ', $atLeastOneColumn).').';
        }
        if ($missingTargetGroup) {
            $recommendations[] = 'Sertakan kolom target prediksi ('.implode(' atau ', $targetAnyOf).').';
        }
        if ($targetColumn && in_array($targetColumn, $headers, true) && count($distinctTargetClasses) < 2) {
            $recommendations[] = 'Pastikan label kategori_risiko memuat minimal dua kelas risiko yang berbeda.';
        }
        if ($duplicateHeaders !== []) {
            $recommendations[] = 'Perbaiki nama header duplikat.';
        }
        if ($invalidCount > 0) {
            $recommendations[] = 'Perbaiki baris bermasalah atau pisahkan sebagai needs_review.';
        }

        $columnSchema = $this->inferColumnSchema($headers, $data, $columnProblems, $category);
        $missingPercentagePerColumn = [];
        foreach ($headers as $h) {
            $emptyCnt = (int) ($columnProblems[$h]['empty'] ?? 0);
            $missingPercentagePerColumn[$h] = $checkedRows > 0
                ? round(($emptyCnt / $checkedRows) * 100.0, 2)
                : 0.0;
        }

        $categoryCasingVariants = [];
        foreach ($targetClassRawVariants as $normKey => $variants) {
            if (count($variants) > 1) {
                $categoryCasingVariants[$normKey] = array_keys($variants);
            }
        }

        $duplicateRegionKeys = array_filter($regionYearCollisions, static fn (int $cnt): bool => $cnt > 1);
        $staleYearPairs = [];
        $scaleJumpWarnings = [];
        foreach ($observedRegionYearValues as $regCode => $yearMap) {
            $yrs = array_keys($yearMap);
            sort($yrs);
            for ($i = 1; $i < count($yrs); $i++) {
                $prevY = $yrs[$i - 1];
                $currY = $yrs[$i];
                $prevVec = $yearMap[$prevY];
                $currVec = $yearMap[$currY];
                $sharedCols = array_intersect(array_keys($prevVec), array_keys($currVec));
                if ($sharedCols !== [] && count($sharedCols) === count($currVec) && count($sharedCols) === count($prevVec)) {
                    $allEqual = true;
                    foreach ($sharedCols as $sCol) {
                        if ($prevVec[$sCol] !== $currVec[$sCol]) {
                            $allEqual = false;
                            break;
                        }
                    }
                    if ($allEqual) {
                        $staleYearPairs[] = [
                            'region' => (string) $regCode,
                            'years' => [$prevY, $currY],
                        ];
                    }
                }
                foreach ($sharedCols as $sCol) {
                    $p = abs((float) $prevVec[$sCol]);
                    $c = abs((float) $currVec[$sCol]);
                    if ($p > 0 && $c > 0 && (($c / $p) >= 8.0 || ($p / $c) >= 8.0)) {
                        $scaleJumpWarnings[] = [
                            'region' => (string) $regCode,
                            'column' => $sCol,
                            'years' => [$prevY, $currY],
                            'ratio' => round(max($c / $p, $p / $c), 2),
                        ];
                    }
                }
            }
        }

        $masterRegionCrossCheck = $this->crossCheckMasterRegencies(array_keys($observedCanonicalRegions));
        $academicQuality = $this->buildAcademicQualityDimensions([
            'checked_rows' => $checkedRows,
            'min_rows' => $minRows,
            'headers' => $headers,
            'required' => $required,
            'numeric' => $numeric,
            'target_column' => $targetColumn,
            'duplicate_headers' => $duplicateHeaders,
            'missing_columns' => $missingColumns,
            'missing_feature_group' => $missingFeatureGroup,
            'no_complete_feature_group' => $noCompleteFeatureGroup,
            'missing_target_group' => $missingTargetGroup,
            'invalid_count' => $invalidCount,
            'column_problems' => $columnProblems,
            'missing_percentage_per_column' => $missingPercentagePerColumn,
            'insufficient_numeric_features' => $insufficientNumericFeatures,
            'min_complete_numeric' => $minCompleteNumeric,
            'complete_numeric_cols' => $completeNumericCols,
            'distinct_target_classes' => $distinctTargetClasses,
            'underrepresented_classes' => $underrepresentedClasses,
            'category_casing_variants' => $categoryCasingVariants,
            'numeric_ranges' => $numericRanges,
            'outliers_report' => $outliersReport,
            'outside_aceh_coords' => $outsideAcehCoords,
            'duplicate_row_count' => $duplicateRowCount,
            'duplicate_region_keys' => $duplicateRegionKeys,
            'name_prefix_variants' => array_keys($namePrefixVariants),
            'region_name_mismatches' => $regionNameMismatches,
            'flagged_pii_columns' => $flaggedPiiColumns,
            'found_leakage_headers' => $foundLeakageHeaders,
            'region_column' => $regionColumn,
            'region_summary' => $regionSummary,
            'invalid_region_codes' => $invalidRegionCodesList,
            'excel_truncated_regions' => $excelTruncatedRegions,
            'observed_canonical_regions' => array_keys($observedCanonicalRegions),
            'master_region_cross_check' => $masterRegionCrossCheck,
            'has_year_or_date' => in_array('tahun', $headers, true) || $dateColumns !== [],
            'observed_years_by_region' => $observedYearsByRegion,
            'period_gaps' => $periodGaps,
            'min_rows_per_region' => $minRowsPerRegion,
            'year_out_of_range_rows' => $yearOutOfRangeRows,
            'stale_year_pairs' => $staleYearPairs,
            'scale_jump_warnings' => $scaleJumpWarnings,
        ]);

        $dataQualityReport = [
            'overall_status' => $academicQuality['overall_status'],
            'dimensions' => $academicQuality['dimensions'],
            'total_rows' => $checkedRows,
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidCount,
            'duplicate_rows' => $duplicateRowCount,
            'missing_values_per_column' => array_map(
                fn (array $stat) => (int) ($stat['empty'] ?? 0),
                $columnProblems,
            ),
            'missing_percentage_per_column' => $missingPercentagePerColumn,
            'numeric_ranges' => $numericRanges,
            'outliers' => $outliersReport,
            'invalid_region_codes' => array_slice($invalidRegionCodesList, 0, 20),
            'region_code_summary' => $regionSummary,
            'master_region_cross_check' => $masterRegionCrossCheck,
            'region_name_mismatches' => array_slice($regionNameMismatches, 0, 20),
            'name_prefix_variants' => array_keys($namePrefixVariants),
            'category_casing_variants' => $categoryCasingVariants,
            'period_gaps' => array_slice($periodGaps, 0, 20),
            'stale_year_pairs' => array_slice($staleYearPairs, 0, 20),
            'scale_jump_warnings' => array_slice($scaleJumpWarnings, 0, 20),
            'feature_completeness' => $featureCompleteness,
            'pii_detection' => [
                'detected' => $flaggedPiiColumns !== [],
                'flagged_columns' => $flaggedPiiColumns,
            ],
            'leakage_detection' => [
                'detected' => $foundLeakageHeaders !== [],
                'flagged_columns' => $foundLeakageHeaders,
            ],
            'schema_compatibility' => [
                'compatible' => $status === 'passed',
                'sector' => $category,
                'target_slug' => $targetSlug,
                'missing_required_columns' => $missingColumns,
                'complete_numeric_features' => $completeNumericCols,
            ],
            'source_metadata_completeness' => [
                'source_present' => $sourceComplete,
                'source_organization' => $sourceComplete ? $sourceText : null,
                'source_verified' => (bool) ($contractMeta['source_verified'] ?? $sourceComplete),
                'source_catalog_key' => $contractMeta['source_catalog_key'] ?? ($versionMeta['source_catalog_key'] ?? null),
                'dataset_classification' => $contractMeta['dataset_classification'] ?? ($versionMeta['provenance']['dataset_classification'] ?? null),
                'license_basis_present' => ! empty($contractMeta['license_basis']),
                'period_present' => $version->dataset->period_year !== null || ! empty($contractMeta['period_start']),
                'region_scope_present' => ! empty($version->dataset->region_scope) || ! empty($contractMeta['geographic_level']),
            ],
        ];

        return [
            'status' => $status,
            'trainable' => $status === 'passed',
            'checked_rows' => $checkedRows,
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidCount,
            'column_report' => $columnProblems,
            'column_schema' => $columnSchema,
            'data_quality_report' => $dataQualityReport,
            'quality_summary' => [
                'row_count' => $checkedRows,
                'column_count' => count($headers),
                'valid_rows' => $validRows,
                'invalid_rows' => $invalidCount,
                'duplicate_rows' => $duplicateRowCount,
                'trainable' => $status === 'passed',
                'warnings' => $warnings,
            ],
            'warnings' => $warnings,
            'anomalies' => $anomalies,
            'recommendations' => $recommendations,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ];
    }

    private function linearQuantile(array $sortedVals, float $q): float
    {
        $n = count($sortedVals);
        if ($n === 0) {
            return 0.0;
        }
        $pos = ($n - 1) * $q;
        $lo = (int) floor($pos);
        $hi = min($n - 1, $lo + 1);
        $frac = $pos - $lo;

        return $sortedVals[$lo] + $frac * ($sortedVals[$hi] - $sortedVals[$lo]);
    }

    private function resolveTargetSlug(DatasetVersion $version): ?string
    {
        $fromMetadata = $version->metadata['target_slug'] ?? $version->dataset->metadata['target_slug'] ?? null;
        if (is_string($fromMetadata) && $fromMetadata !== '') {
            return $fromMetadata;
        }
        if ($version->target_id) {
            return MlTarget::query()->whereKey($version->target_id)->value('slug');
        }

        return null;
    }

    private function isValidDate(string $value): bool
    {
        try {
            new DateTimeImmutable($value);

            return strtotime($value) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function inferColumnSchema(
        array $headers,
        array $data,
        array $columnProblems,
        string $category,
    ): array {
        $schema = [];
        $sample = array_slice($data, 0, 50);

        foreach ($headers as $header) {
            $numericMatches = 0;
            $dateMatches = 0;
            $nonEmpty = 0;

            foreach ($sample as $row) {
                $val = trim((string) ($row[$header] ?? ''));
                if ($val === '') {
                    continue;
                }
                $nonEmpty++;
                $normalized = $this->normalizeNumericValue($val, $category, $header);
                if (is_numeric($normalized)) {
                    $numericMatches++;
                } elseif (str_contains($header, 'tanggal') || preg_match('/^\d{4}-\d{2}-\d{2}/', $val)) {
                    if ($this->isValidDate($val)) {
                        $dateMatches++;
                    }
                }
            }

            $inferredType = 'string';
            if ($nonEmpty > 0 && $numericMatches === $nonEmpty) {
                $inferredType = 'numeric';
            } elseif ($nonEmpty > 0 && $dateMatches === $nonEmpty) {
                $inferredType = 'date';
            }

            $schema[] = [
                'name' => $header,
                'type' => $inferredType,
                'empty_count' => $columnProblems[$header]['empty'] ?? 0,
                'invalid_count' => $columnProblems[$header]['invalid_type'] ?? 0,
            ];
        }

        return $schema;
    }

    private function readXlsx(DatasetVersion $version): array
    {
        $diskName = $version->disk === 'private' ? 'local' : $version->disk;
        $fullPath = Storage::disk($diskName)->path($version->stored_path);

        return $this->xlsxHelper()->read($fullPath);
    }

    private function isForbiddenPiiColumnName(string $column): bool
    {
        return SensitiveDataCipher::isForbiddenPiiColumn($column);
    }

    /**
     * Build a non-PII, bounded statistical dataset profile for preview and exploration.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function buildProfileFromParsedRows(DatasetVersion $version, array $headers, array $rows): array
    {
        $version->loadMissing('dataset');
        $category = (string) ($version->dataset?->category ?? '');
        $targetSlug = $this->resolveTargetSlug($version);
        $schema = $category !== '' ? ($this->resolveSchema($category, $targetSlug) ?? []) : [];

        $leakagePool = array_values($schema['forbidden_leakage_columns'] ?? []);
        $flaggedLeakage = array_values(array_intersect($headers, $leakagePool));

        $seen = [];
        $duplicateRows = 0;
        foreach ($rows as $row) {
            $sig = json_encode($row, JSON_UNESCAPED_UNICODE);
            if (isset($seen[$sig])) {
                $duplicateRows++;
            } else {
                $seen[$sig] = true;
            }
        }

        $totalRows = count($rows);
        $columns = [];
        $flaggedPii = [];

        foreach ($headers as $col) {
            $missing = 0;
            $nonNull = 0;
            $distinct = [];
            $valueCounts = [];
            $numericVals = [];
            $dateMatches = 0;
            $piiPatternFound = false;

            foreach ($rows as $row) {
                $raw = $row[$col] ?? null;
                $str = is_bool($raw) ? ($raw ? 'true' : 'false') : trim((string) ($raw ?? ''));
                if ($str === '') {
                    $missing++;

                    continue;
                }
                $nonNull++;
                $distinct[$str] = true;
                $valueCounts[$str] = ($valueCounts[$str] ?? 0) + 1;

                if (! str_starts_with($col, 'kode_') && preg_match('/^\d{16}$/', $str) === 1) {
                    $piiPatternFound = true;
                }

                $norm = $this->normalizeNumericValue($str, $category, $col, $schema);
                if (is_numeric($norm) && is_finite((float) $norm)) {
                    $numericVals[] = (float) $norm;
                } elseif ((str_contains($col, 'tanggal') || preg_match('/^\d{4}-\d{2}-\d{2}/', $str)) && $this->isValidDate($str)) {
                    $dateMatches++;
                }
            }

            $isPiiCol = $this->isForbiddenPiiColumnName($col) || $piiPatternFound;
            if ($isPiiCol) {
                $flaggedPii[] = $col;
            }

            $inferredType = 'string';
            if ($nonNull > 0 && count($numericVals) === $nonNull) {
                $inferredType = 'numeric';
            } elseif ($nonNull > 0 && $dateMatches === $nonNull) {
                $inferredType = 'date';
            }

            $numericStats = null;
            if ($inferredType === 'numeric' && $numericVals !== []) {
                sort($numericVals);
                $cnt = count($numericVals);
                $mean = array_sum($numericVals) / $cnt;
                $variance = array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $numericVals)) / $cnt;
                $q1 = $this->linearQuantile($numericVals, 0.25);
                $median = $this->linearQuantile($numericVals, 0.50);
                $q3 = $this->linearQuantile($numericVals, 0.75);
                $iqr = $q3 - $q1;
                $outlierCnt = ($cnt >= 4 && $iqr > 0)
                    ? count(array_filter($numericVals, fn (float $v) => $v < ($q1 - 1.5 * $iqr) || $v > ($q3 + 1.5 * $iqr)))
                    : 0;

                $numericStats = [
                    'min' => round($numericVals[0], 4),
                    'max' => round($numericVals[$cnt - 1], 4),
                    'mean' => round($mean, 4),
                    'median' => round($median, 4),
                    'std_dev' => round(sqrt($variance), 4),
                    'iqr_outlier_count' => $outlierCnt,
                ];
            }

            arsort($valueCounts);
            $topValues = [];
            if ($isPiiCol) {
                $topValues[] = ['value' => '[TERPROTEKSI PII]', 'count' => $nonNull];
            } else {
                foreach (array_slice($valueCounts, 0, 5, true) as $val => $cnt) {
                    $topValues[] = ['value' => mb_substr((string) $val, 0, 80), 'count' => $cnt];
                }
            }

            $columns[] = [
                'name' => $col,
                'inferred_type' => $inferredType,
                'non_null_count' => $nonNull,
                'missing_count' => $missing,
                'missing_pct' => $totalRows > 0 ? round(($missing / $totalRows) * 100.0, 2) : 0.0,
                'unique_count' => count($distinct),
                'pii_flagged' => $isPiiCol,
                'leakage_flagged' => in_array($col, $flaggedLeakage, true),
                'numeric_stats' => $numericStats,
                'top_values' => $topValues,
            ];
        }

        return [
            'dataset_version_id' => $version->id,
            'sector' => $category,
            'target_slug' => $targetSlug,
            'format' => strtolower((string) $version->format),
            'total_rows' => $totalRows,
            'column_count' => count($headers),
            'duplicate_rows' => $duplicateRows,
            'pii_detected' => $flaggedPii !== [],
            'flagged_pii_columns' => array_values(array_unique($flaggedPii)),
            'leakage_columns' => $flaggedLeakage,
            'columns' => $columns,
        ];
    }

    private function readCsv(DatasetVersion $version): array
    {
        $stream = Storage::disk($version->disk === 'private' ? 'local' : $version->disk)
            ->readStream($version->stored_path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Berkas CSV tidak dapat dibaca.');
        }

        $firstLine = fgets($stream);
        if (! is_string($firstLine) || trim($firstLine) === '') {
            fclose($stream);
            throw new RuntimeException('Header CSV tidak tersedia.');
        }

        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',')
            ? ';'
            : ',';
        rewind($stream);

        $headers = fgetcsv($stream, 0, $delimiter);
        if (! is_array($headers) || $headers === []) {
            fclose($stream);
            throw new RuntimeException('Header CSV tidak tersedia.');
        }

        $headers = array_map(
            fn ($header) => $this->normalizeHeader((string) $header),
            $headers,
        );
        $headers = $this->canonicalizeOfficialHeaders($headers);

        $rows = [];
        while (($values = fgetcsv($stream, 0, $delimiter)) !== false) {
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $row = [];
            foreach ($headers as $index => $header) {
                $row[$header] = $values[$index] ?? null;
            }
            $rows[] = $row;
        }

        fclose($stream);

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function readJson(DatasetVersion $version): array
    {
        $contents = Storage::disk($version->disk === 'private' ? 'local' : $version->disk)
            ->get($version->stored_path);

        if (! is_string($contents)) {
            throw new RuntimeException('Berkas JSON tidak dapat dibaca.');
        }

        try {
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Berkas JSON tidak valid.');
        }

        $items = is_array($payload) && array_is_list($payload)
            ? $payload
            : ($payload['features'] ?? $payload['data'] ?? $payload['rows'] ?? []);

        if (! is_array($items)) {
            throw new RuntimeException('Struktur JSON tidak memiliki daftar data.');
        }

        $headers = [];
        $rows = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $row = $item['properties'] ?? $item;
            if (! is_array($row)) {
                continue;
            }

            $normalized = [];
            foreach ($row as $key => $value) {
                $header = $this->normalizeHeader((string) $key);
                $headers[$header] = true;
                $normalized[$header] = is_array($value) ? json_encode($value) : $value;
            }
            $rows[] = $normalized;
        }

        return [
            'headers' => array_keys($headers),
            'rows' => $rows,
        ];
    }

    private function normalizeNumericValue(
        string $value,
        string $category,
        string $column,
        array $schema = [],
    ): string {
        $normalized = trim($value);
        if ($normalized === '') {
            return '';
        }

        $lower = strtolower($normalized);
        if (in_array($lower, ['nan', 'inf', '+inf', '-inf', 'infinity', '-infinity', 'true', 'false', 'null', 'none', 'na', 'n/a'], true)) {
            return $normalized;
        }

        $sign = '';
        if (preg_match('/^([+-])(.*)$/', $normalized, $matches) === 1) {
            $sign = $matches[1] === '-' ? '-' : '';
            $normalized = trim($matches[2]);
        }

        if ($normalized === '' || preg_match('/\s/', $normalized) === 1) {
            return $value;
        }

        $integerColumns = $schema['integer_columns'] ?? [
            'tahun',
            'warga_terdampak',
            'jumlah_penduduk',
            'jumlah_murid_sd',
            'jumlah_murid_smp',
            'jumlah_murid_sma',
            'jumlah_sekolah_sd',
            'jumlah_sekolah_smp',
            'jumlah_sekolah_sma',
            'jumlah_guru',
            'jumlah_kasus_penyakit',
            'jumlah_faskes',
            'jumlah_tenaga_medis',
            'jumlah_kelahiran',
            'jumlah_kematian',
            'migrasi_masuk',
            'migrasi_keluar',
        ];
        $isIntegerCount = in_array($column, $integerColumns, true)
            || ($category === 'pendidikan' && str_starts_with($column, 'jumlah_'));

        $hasComma = str_contains($normalized, ',');
        $hasDot = str_contains($normalized, '.');

        if ($hasComma && $hasDot) {
            if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d+$/', $normalized) === 1) {
                $normalized = str_replace('.', '', $normalized);
                $normalized = str_replace(',', '.', $normalized);
            } elseif (preg_match('/^\d{1,3}(?:,\d{3})+\.\d+$/', $normalized) === 1) {
                $normalized = str_replace(',', '', $normalized);
            } else {
                return $value;
            }
        } elseif ($hasComma) {
            if (preg_match('/^\d+,\d+$/', $normalized) === 1) {
                $normalized = str_replace(',', '.', $normalized);
            } elseif (preg_match('/^\d{1,3}(?:,\d{3}){2,}$/', $normalized) === 1) {
                $normalized = str_replace(',', '', $normalized);
            } else {
                return $value;
            }
        } elseif ($hasDot) {
            if (preg_match('/^\d{1,3}(?:\.\d{3}){2,}$/', $normalized) === 1) {
                $normalized = str_replace('.', '', $normalized);
            } elseif ($isIntegerCount && preg_match('/^\d{1,3}(?:\.\d{3})+$/', $normalized) === 1) {
                $normalized = str_replace('.', '', $normalized);
            } elseif (preg_match('/^\d+\.\d+$/', $normalized) !== 1) {
                return $value;
            }
        } elseif (preg_match('/^\d+$/', $normalized) !== 1) {
            return $value;
        }

        return $sign.$normalized;
    }

    private function normalizeHeader(string $header): string
    {
        $header = trim($header);
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
        $header = strtolower($header);
        $header = str_replace([' ', '-'], '_', $header);

        return trim(preg_replace('/[^a-z0-9_]/', '', $header) ?? '');
    }

    /**
     * Portal data Aceh memakai header BPS/Kemendagri; petakan ke kolom kanonik.
     *
     * @param  array<int, string>  $headers
     * @return array<int, string>
     */
    private function canonicalizeOfficialHeaders(array $headers): array
    {
        $aliases = [
            'kode_kabupaten_kota' => 'kode_wilayah',
            'bps_kode_kabupaten' => 'kode_wilayah',
            'bps_kode_kabupaten_kota' => 'kode_wilayah',
            'kemendagri_kode_kabupaten_kota' => 'kode_wilayah',
            'nama_kabupaten_kota' => 'nama_wilayah',
            'bps_nama_kabupaten' => 'nama_wilayah',
            'bps_nama_kabupaten_kota' => 'nama_wilayah',
            'kemendagri_nama_kabupaten_kota' => 'nama_wilayah',
            'kepadatan_penduduk' => 'kepadatan_penduduk_per_km2',
            'luas_panen_padi' => 'luas_panen_ha',
            'kejadian_bencana' => 'jenis_bencana',
        ];

        $result = [];
        $claimed = [];

        foreach ($headers as $header) {
            $canonical = $aliases[$header] ?? null;
            if (
                $canonical !== null
                && ! in_array($canonical, $headers, true)
                && ! isset($claimed[$canonical])
            ) {
                $claimed[$canonical] = true;
                $result[] = $canonical;

                continue;
            }

            $result[] = $header;
        }

        return $result;
    }

    private function findDuplicateValues(array $values): array
    {
        $counts = array_count_values($values);

        return array_values(array_keys(array_filter(
            $counts,
            fn (int $count) => $count > 1,
        )));
    }

    /**
     * Cross-check normalized 4-digit Aceh BPS codes against master regencies table when populated.
     *
     * @param  array<int, string>  $observedCanonicalRegions
     * @return array<string, mixed>
     */
    private function crossCheckMasterRegencies(array $observedCanonicalRegions): array
    {
        if (
            $observedCanonicalRegions === []
            || ! Schema::hasTable('regencies')
            || ! Schema::hasColumn('regencies', 'kode_kabupaten_kota')
        ) {
            return [
                'checked' => false,
                'observed_count' => count($observedCanonicalRegions),
                'aceh_coverage_ratio' => round(count($observedCanonicalRegions) / 23, 4),
                'unmatched_in_master' => [],
            ];
        }

        $masterCodes = DB::table('regencies')
            ->whereNotNull('kode_kabupaten_kota')
            ->pluck('kode_kabupaten_kota')
            ->map(static fn ($c): string => trim((string) $c))
            ->filter()
            ->values()
            ->all();
        if ($masterCodes === []) {
            return [
                'checked' => false,
                'observed_count' => count($observedCanonicalRegions),
                'aceh_coverage_ratio' => round(count($observedCanonicalRegions) / 23, 4),
                'unmatched_in_master' => [],
            ];
        }
        $unmatched = array_values(array_diff($observedCanonicalRegions, $masterCodes));

        return [
            'checked' => true,
            'observed_count' => count($observedCanonicalRegions),
            'master_count' => count($masterCodes),
            'aceh_coverage_ratio' => round(count($observedCanonicalRegions) / max(1, count($masterCodes)), 4),
            'unmatched_in_master' => $unmatched,
        ];
    }

    /**
     * Build the 8-dimension academic data quality report (PASS / WARNING / FAIL / NOT_ASSESSED).
     *
     * @param  array<string, mixed>  $ctx
     * @return array{overall_status: string, dimensions: array<string, array<string, mixed>>}
     */
    private function buildAcademicQualityDimensions(array $ctx): array
    {
        $checkedRows = (int) ($ctx['checked_rows'] ?? 0);
        $minRows = (int) ($ctx['min_rows'] ?? 1);
        $missingColumns = (array) ($ctx['missing_columns'] ?? []);
        $duplicateHeaders = (array) ($ctx['duplicate_headers'] ?? []);
        $missingFeatureGroup = (bool) ($ctx['missing_feature_group'] ?? false);
        $missingTargetGroup = (bool) ($ctx['missing_target_group'] ?? false);
        $invalidCount = (int) ($ctx['invalid_count'] ?? 0);
        $columnProblems = (array) ($ctx['column_problems'] ?? []);
        $missingPctMap = (array) ($ctx['missing_percentage_per_column'] ?? []);
        $required = (array) ($ctx['required'] ?? []);
        $targetColumn = $ctx['target_column'] ?? null;
        $insufficientNumericFeatures = (bool) ($ctx['insufficient_numeric_features'] ?? false);
        $noCompleteFeatureGroup = (bool) ($ctx['no_complete_feature_group'] ?? false);
        $distinctTargetClasses = (array) ($ctx['distinct_target_classes'] ?? []);
        $underrepresentedClasses = (array) ($ctx['underrepresented_classes'] ?? []);
        $categoryCasingVariants = (array) ($ctx['category_casing_variants'] ?? []);
        $outliersReport = (array) ($ctx['outliers_report'] ?? []);
        $outsideAcehCoords = (int) ($ctx['outside_aceh_coords'] ?? 0);
        $duplicateRowCount = (int) ($ctx['duplicate_row_count'] ?? 0);
        $duplicateRegionKeys = (array) ($ctx['duplicate_region_keys'] ?? []);
        $namePrefixVariants = (array) ($ctx['name_prefix_variants'] ?? []);
        $regionNameMismatches = (array) ($ctx['region_name_mismatches'] ?? []);
        $flaggedPii = (array) ($ctx['flagged_pii_columns'] ?? []);
        $foundLeakage = (array) ($ctx['found_leakage_headers'] ?? []);
        $regionColumn = $ctx['region_column'] ?? null;
        $headers = (array) ($ctx['headers'] ?? []);
        $invalidRegionCodes = (array) ($ctx['invalid_region_codes'] ?? []);
        $excelTruncatedRegions = (array) ($ctx['excel_truncated_regions'] ?? []);
        $observedRegions = (array) ($ctx['observed_canonical_regions'] ?? []);
        $masterCross = (array) ($ctx['master_region_cross_check'] ?? []);
        $hasYearOrDate = (bool) ($ctx['has_year_or_date'] ?? false);
        $periodGaps = (array) ($ctx['period_gaps'] ?? []);
        $minRowsPerRegion = (int) ($ctx['min_rows_per_region'] ?? 0);
        $yearOutOfRangeRows = (array) ($ctx['year_out_of_range_rows'] ?? []);
        $staleYearPairs = (array) ($ctx['stale_year_pairs'] ?? []);
        $scaleJumpWarnings = (array) ($ctx['scale_jump_warnings'] ?? []);

        // 1. Structural Quality
        $structuralFailed = $checkedRows === 0
            || $checkedRows < $minRows
            || $duplicateHeaders !== []
            || $missingColumns !== []
            || $missingFeatureGroup
            || $missingTargetGroup
            || $invalidCount > 0;
        $structuralStatus = $structuralFailed ? 'FAIL' : 'PASS';
        $structuralReason = $structuralFailed
            ? 'Terdapat pelanggaran struktur skema/baris (kolom wajib, header duplikat, tipe tidak valid, atau observasi di bawah batas minimum).'
            : 'Seluruh header, kolom wajib, tipe data, dan batas minimum baris memenuhi kontrak skema.';

        // 2. Completeness
        $requiredMissingCols = [];
        $optionalMissingCols = [];
        foreach ($missingPctMap as $col => $pct) {
            if ($pct <= 0) {
                continue;
            }
            if (in_array($col, $required, true) || $col === $targetColumn) {
                $requiredMissingCols[$col] = $pct;
            } else {
                $optionalMissingCols[$col] = $pct;
            }
        }
        $completenessFailed = $checkedRows === 0
            || $requiredMissingCols !== []
            || $insufficientNumericFeatures
            || $noCompleteFeatureGroup;
        $completenessStatus = $completenessFailed
            ? 'FAIL'
            : ($optionalMissingCols !== [] ? 'WARNING' : 'PASS');
        $completenessReason = $completenessFailed
            ? 'Terdapat nilai kosong pada kolom wajib/target atau fitur numerik lengkap belum mencukupi; sistem dilarang mengisi otomatis dengan 0.'
            : ($optionalMissingCols !== []
                ? 'Kolom wajib lengkap, namun beberapa kolom indikator opsional memiliki nilai kosong ('.count($optionalMissingCols).' kolom).'
                : 'Seluruh kolom indikator dan target terisi lengkap tanpa missing value.');

        // 3. Validity
        $validityFailed = $invalidCount > 0
            || $yearOutOfRangeRows !== []
            || ($targetColumn !== null && in_array($targetColumn, $headers, true) && count($distinctTargetClasses) < 2)
            || $underrepresentedClasses !== [];
        $validityWarning = ! $validityFailed && ($outsideAcehCoords > 0 || $outliersReport !== []);
        $validityStatus = $validityFailed ? 'FAIL' : ($validityWarning ? 'WARNING' : 'PASS');
        $validityReason = $validityFailed
            ? 'Ditemukan nilai di luar domain valid indikator, kelas target tidak seimbang/kurang, atau tahun di luar rentang valid.'
            : ($validityWarning
                ? 'Nilai lolos batas domain wajib, namun terdapat outlier statistik (IQR) atau koordinat di luar Aceh yang perlu ditinjau.'
                : 'Seluruh nilai indikator berada pada rentang definisi yang valid.');

        // 4. Consistency
        $consistencyFailed = $duplicateRegionKeys !== [];
        $consistencyWarning = ! $consistencyFailed && (
            $regionNameMismatches !== []
            || $namePrefixVariants !== []
            || $categoryCasingVariants !== []
            || $scaleJumpWarnings !== []
        );
        $consistencyStatus = $consistencyFailed ? 'FAIL' : ($consistencyWarning ? 'WARNING' : 'PASS');
        $consistencyReason = $consistencyFailed
            ? 'Terdapat duplikasi kunci wilayah-periode yang mengganggu konsistensi deret/observasi.'
            : ($consistencyWarning
                ? 'Terdeteksi inkonsistensi non-fatal (perbedaan nama vs kode wilayah, varian penulisan Kab./Kabupaten, kapitalisasi kelas, atau lonjakan skala >= 8x antar tahun).'
                : 'Konsistensi kode wilayah, nama wilayah, kategori, satuan, dan rentang nilai terjaga.');

        // 5. Duplication
        $duplicationFailed = $duplicateRowCount > 0 || $duplicateRegionKeys !== [];
        $duplicationWarning = ! $duplicationFailed && $namePrefixVariants !== [];
        $duplicationStatus = $duplicationFailed ? 'FAIL' : ($duplicationWarning ? 'WARNING' : 'PASS');
        $duplicationReason = $duplicationFailed
            ? 'Ditemukan baris duplikat atau tabrakan kunci (wilayah, periode); baris tidak dihapus otomatis untuk audit.'
            : ($duplicationWarning
                ? 'Tidak ada baris identik, namun ditemukan variasi penulisan awalan nama wilayah yang berpotensi menimbulkan near-duplicate.'
                : 'Tidak ditemukan baris atau kunci observasi duplikat.');

        // 6. Leakage & Privacy
        $leakageFailed = $flaggedPii !== [] || $foundLeakage !== [];
        $leakageStatus = $leakageFailed ? 'FAIL' : 'PASS';
        $leakageReason = $leakageFailed
            ? 'Ditemukan kolom/nilai PII atau kolom dampak pasca-kejadian yang membahayakan privasi atau menimbulkan kebocoran target.'
            : 'Bersih dari kolom identitas pribadi (NIK/nama pasien/rekam medis) maupun kolom leakage pasca-kejadian.';

        // 7. Geographic Quality
        $hasRegionCol = is_string($regionColumn) && $regionColumn !== '' && in_array($regionColumn, $headers, true);
        if (! $hasRegionCol) {
            $geoStatus = 'NOT_ASSESSED';
            $geoReason = 'Dataset tidak memiliki kolom kode wilayah untuk evaluasi geografis kabupaten/kota.';
        } elseif ($invalidRegionCodes !== [] || (($masterCross['checked'] ?? false) && ! empty($masterCross['unmatched_in_master']))) {
            $geoStatus = 'FAIL';
            $geoReason = 'Ditemukan kode wilayah tidak valid atau tidak terdaftar dalam master wilayah Kabupaten/Kota Provinsi Aceh.';
        } elseif ($excelTruncatedRegions !== [] || ($observedRegions !== [] && count($observedRegions) < 23)) {
            $geoStatus = 'WARNING';
            $geoReason = 'Kode wilayah valid, namun cakupan wilayah belum lengkap 23 kabupaten/kota Aceh atau terdapat kode Kemendagri tanpa nol akhir (Excel truncation).';
        } else {
            $geoStatus = 'PASS';
            $geoReason = 'Seluruh kode wilayah selaras dengan crosswalk BPS/Kemendagri untuk 23 Kabupaten/Kota Provinsi Aceh.';
        }

        // 8. Temporal Quality
        if (! $hasYearOrDate) {
            $tempStatus = 'NOT_ASSESSED';
            $tempReason = 'Dataset cross-sectional tanpa kolom tahun/tanggal sehingga deret temporal tidak dinilai.';
        } elseif (($minRowsPerRegion > 0 && $periodGaps !== []) || $yearOutOfRangeRows !== []) {
            $tempStatus = 'FAIL';
            $tempReason = 'Ditemukan celah tahun hilang pada target deret waktu wajib atau nilai tahun tidak valid.';
        } elseif ($periodGaps !== [] || $staleYearPairs !== []) {
            $tempStatus = 'WARNING';
            $tempReason = 'Terdeteksi celah tahun pada sebagian wilayah atau nilai identik antar tahun berurutan (indikasi data stale/terduplikasi).';
        } else {
            $tempStatus = 'PASS';
            $tempReason = 'Urutan dan kelengkapan periode waktu konsisten tanpa celah terdeteksi.';
        }

        $dimensions = [
            'structural' => [
                'key' => 'structural',
                'label' => 'Kualitas Struktural',
                'status' => $structuralStatus,
                'reason' => $structuralReason,
                'evidence' => [
                    'checked_rows' => $checkedRows,
                    'minimum_rows' => $minRows,
                    'missing_required_columns' => $missingColumns,
                    'duplicate_headers' => $duplicateHeaders,
                    'invalid_rows_count' => $invalidCount,
                ],
            ],
            'completeness' => [
                'key' => 'completeness',
                'label' => 'Kelengkapan (Completeness)',
                'status' => $completenessStatus,
                'reason' => $completenessReason,
                'evidence' => [
                    'required_missing_percentage' => $requiredMissingCols,
                    'optional_missing_percentage' => $optionalMissingCols,
                    'complete_numeric_features' => array_values((array) ($ctx['complete_numeric_cols'] ?? [])),
                    'missing_value_policy' => 'No silent zero-fill on missing values',
                ],
            ],
            'validity' => [
                'key' => 'validity',
                'label' => 'Validitas Domain Indikator',
                'status' => $validityStatus,
                'reason' => $validityReason,
                'evidence' => [
                    'outlier_columns' => array_keys($outliersReport),
                    'distinct_target_classes' => $distinctTargetClasses,
                    'underrepresented_classes' => $underrepresentedClasses,
                    'outside_aceh_coords' => $outsideAcehCoords,
                    'year_out_of_range' => array_slice($yearOutOfRangeRows, 0, 10),
                ],
            ],
            'consistency' => [
                'key' => 'consistency',
                'label' => 'Konsistensi Lintas Variabel',
                'status' => $consistencyStatus,
                'reason' => $consistencyReason,
                'evidence' => [
                    'region_name_mismatches_count' => count($regionNameMismatches),
                    'name_prefix_variants' => $namePrefixVariants,
                    'category_casing_variants' => $categoryCasingVariants,
                    'scale_jump_warnings' => array_slice($scaleJumpWarnings, 0, 10),
                ],
            ],
            'duplication' => [
                'key' => 'duplication',
                'label' => 'Deteksi Duplikasi',
                'status' => $duplicationStatus,
                'reason' => $duplicationReason,
                'evidence' => [
                    'exact_duplicate_rows' => $duplicateRowCount,
                    'duplicate_region_period_keys' => array_slice($duplicateRegionKeys, 0, 10, true),
                    'near_duplicate_name_variants' => $namePrefixVariants,
                ],
            ],
            'leakage_and_privacy' => [
                'key' => 'leakage_and_privacy',
                'label' => 'Privasi & Kebocoran Target',
                'status' => $leakageStatus,
                'reason' => $leakageReason,
                'evidence' => [
                    'pii_columns_detected' => $flaggedPii,
                    'leakage_columns_detected' => $foundLeakage,
                ],
            ],
            'geographic_quality' => [
                'key' => 'geographic_quality',
                'label' => 'Kualitas Geografis Aceh',
                'status' => $geoStatus,
                'reason' => $geoReason,
                'evidence' => [
                    'scheme_detected' => $ctx['region_summary']['scheme_detected'] ?? 'none',
                    'unique_aceh_regencies' => count($observedRegions),
                    'aceh_total_regencies' => 23,
                    'invalid_region_codes_count' => count($invalidRegionCodes),
                    'excel_truncated_codes' => array_values($excelTruncatedRegions),
                    'master_regency_cross_check' => $masterCross,
                ],
            ],
            'temporal_quality' => [
                'key' => 'temporal_quality',
                'label' => 'Kualitas Temporal',
                'status' => $tempStatus,
                'reason' => $tempReason,
                'evidence' => [
                    'regions_with_years' => count((array) ($ctx['observed_years_by_region'] ?? [])),
                    'period_gaps' => array_slice($periodGaps, 0, 10),
                    'stale_year_pairs' => array_slice($staleYearPairs, 0, 10),
                ],
            ],
        ];

        $overall = 'PASS';
        foreach ($dimensions as $dim) {
            if ($dim['status'] === 'FAIL') {
                $overall = 'FAIL';
                break;
            }
            if ($dim['status'] === 'WARNING') {
                $overall = 'WARNING';
            }
        }

        return [
            'overall_status' => $overall,
            'dimensions' => $dimensions,
        ];
    }
}
