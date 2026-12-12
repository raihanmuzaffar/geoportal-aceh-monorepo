<?php

namespace App\Services;

use App\Models\District;
use App\Models\Province;
use App\Models\Regency;
use App\Models\Village;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validated importer for official 4-level administrative region CSV and GeoJSON files.
 */
class RegionImportService
{
    public function __construct(
        private readonly RegionHierarchyService $hierarchyService,
    ) {}

    /**
     * Import regions or administrative boundaries from a file path on disk.
     *
     * @return array<string, mixed>
     */
    public function importFromFile(
        string $level,
        string $filePath,
        string $format = 'csv',
        ?string $source = null,
        ?int $sourceYear = null,
        bool $dryRun = false,
    ): array {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw ValidationException::withMessages([
                'file' => ["File sumber wilayah tidak ditemukan atau tidak dapat dibaca: {$filePath}"],
            ]);
        }

        $normalizedLevel = strtolower(trim($level));
        if (! in_array($normalizedLevel, ['provinces', 'regencies', 'districts', 'villages'], true)) {
            throw ValidationException::withMessages([
                'level' => ['Level wilayah harus salah satu dari: provinces, regencies, districts, villages.'],
            ]);
        }

        $normalizedFormat = strtolower(trim($format));
        if ($normalizedFormat === 'geojson') {
            $payload = json_decode((string) file_get_contents($filePath), true);
            if (! is_array($payload)) {
                throw ValidationException::withMessages([
                    'file' => ['File GeoJSON wilayah tidak valid.'],
                ]);
            }

            return $this->importGeoJsonPayload($normalizedLevel, $payload, $source, $sourceYear, $dryRun);
        }

        if ($normalizedFormat !== 'csv') {
            throw ValidationException::withMessages([
                'format' => ['Format impor wilayah hanya mendukung csv atau geojson.'],
            ]);
        }

        $rows = $this->readCsvRows($filePath);

        return $this->importRows($normalizedLevel, $rows, $source, $sourceYear, $dryRun);
    }

    /**
     * Import normalized tabular rows for a single administrative level.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function importRows(
        string $level,
        array $rows,
        ?string $source = null,
        ?int $sourceYear = null,
        bool $dryRun = false,
    ): array {
        $summary = [
            'level' => $level,
            'total_rows' => count($rows),
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
            'dry_run' => $dryRun,
        ];

        $execute = function () use ($level, $rows, $source, $sourceYear, &$summary): void {
            foreach ($rows as $index => $row) {
                $rowNumber = $index + 1;
                try {
                    $result = match ($level) {
                        'provinces' => $this->upsertProvince($row, $source, $sourceYear),
                        'regencies' => $this->upsertRegency($row, $source, $sourceYear),
                        'districts' => $this->upsertDistrict($row, $source, $sourceYear),
                        'villages' => $this->upsertVillage($row, $source, $sourceYear),
                        default => throw ValidationException::withMessages(['level' => ['Level wilayah tidak dikenal.']]),
                    };

                    if ($result === 'created') {
                        $summary['created']++;
                    } elseif ($result === 'updated') {
                        $summary['updated']++;
                    } else {
                        $summary['skipped']++;
                    }
                } catch (ValidationException $e) {
                    $summary['errors'][] = [
                        'row' => $rowNumber,
                        'messages' => $e->errors(),
                    ];
                }
            }
        };

        if ($dryRun) {
            DB::beginTransaction();
            try {
                $execute();
            } finally {
                DB::rollBack();
            }
        } else {
            DB::transaction($execute);
        }

        return $summary;
    }

    /**
     * Import administrative boundary geometries from a GeoJSON FeatureCollection matched by official code.
     *
     * @param  array<string, mixed>  $featureCollection
     * @return array<string, mixed>
     */
    public function importGeoJsonPayload(
        string $level,
        array $featureCollection,
        ?string $source = null,
        ?int $sourceYear = null,
        bool $dryRun = false,
    ): array {
        if (($featureCollection['type'] ?? null) !== 'FeatureCollection' || ! is_array($featureCollection['features'] ?? null)) {
            throw ValidationException::withMessages([
                'file' => ['GeoJSON batas wilayah harus berupa FeatureCollection yang valid.'],
            ]);
        }

        if ($level === 'provinces') {
            throw ValidationException::withMessages([
                'level' => ['Impor geometri GeoJSON tersedia untuk regencies, districts, dan villages.'],
            ]);
        }

        $summary = [
            'level' => $level,
            'total_rows' => count($featureCollection['features']),
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
            'dry_run' => $dryRun,
        ];

        $execute = function () use ($level, $featureCollection, $source, $sourceYear, &$summary): void {
            foreach ($featureCollection['features'] as $index => $feature) {
                $rowNumber = $index + 1;
                if (! is_array($feature) || ($feature['type'] ?? null) !== 'Feature') {
                    $summary['errors'][] = ['row' => $rowNumber, 'messages' => ['feature' => ['Item bukan GeoJSON Feature valid.']]];
                    continue;
                }

                $props = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
                $geometryArray = is_array($feature['geometry'] ?? null) ? $feature['geometry'] : null;

                try {
                    $geom = $this->hierarchyService->parseRegionMultiPolygon($geometryArray, 'geom');
                    if ($geom === null) {
                        $summary['skipped']++;
                        continue;
                    }

                    $model = $this->findTargetModelByFeatureProperties($level, $props);
                    if ($model === null) {
                        throw ValidationException::withMessages([
                            'code' => ['Wilayah target tidak ditemukan di master wilayah; impor data atribut wilayah terlebih dahulu sebelum batas geometri.'],
                        ]);
                    }

                    $model->forceFill([
                        'geom' => $geom,
                        'source' => $source ?? ($props['source'] ?? $model->source),
                        'source_year' => $sourceYear ?? ($props['source_year'] ?? $model->source_year),
                    ])->save();

                    $summary['updated']++;
                } catch (ValidationException $e) {
                    $summary['errors'][] = [
                        'row' => $rowNumber,
                        'messages' => $e->errors(),
                    ];
                }
            }
        };

        if ($dryRun) {
            DB::beginTransaction();
            try {
                $execute();
            } finally {
                DB::rollBack();
            }
        } else {
            DB::transaction($execute);
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertProvince(array $row, ?string $source, ?int $sourceYear): string
    {
        $code = $this->extractCleanCode($row['kode_provinsi'] ?? null, 'kode_provinsi');
        $name = $this->extractRequiredText($row['nama_provinsi'] ?? null, 'nama_provinsi');

        $existing = Province::query()->where('kode_provinsi', $code)->first();
        $attrs = [
            'kode_provinsi' => $code,
            'nama_provinsi' => $name,
            'source' => $this->nullableText($row['source'] ?? $source),
            'source_year' => $this->nullableYear($row['source_year'] ?? $sourceYear),
        ];

        if ($existing !== null) {
            $existing->fill($attrs)->save();

            return 'updated';
        }

        Province::query()->create($attrs);

        return 'created';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertRegency(array $row, ?string $source, ?int $sourceYear): string
    {
        $provinceCode = $this->extractCleanCode($row['kode_provinsi'] ?? null, 'kode_provinsi');
        $province = Province::query()->where('kode_provinsi', $provinceCode)->first();
        if ($province === null) {
            throw ValidationException::withMessages([
                'kode_provinsi' => ["Provinsi dengan kode '{$provinceCode}' belum terdaftar."],
            ]);
        }

        $code = $this->extractCleanCode($row['kode_kabupaten_kota'] ?? null, 'kode_kabupaten_kota');
        $name = $this->extractRequiredText($row['nama_kabupaten_kota'] ?? null, 'nama_kabupaten_kota');
        $tipe = $this->normalizeRegencyType($row['tipe_wilayah'] ?? null, $name);
        $kemendagri = $this->nullableCode($row['kode_kemendagri'] ?? null, 'kode_kemendagri');

        $existing = Regency::query()->where('kode_kabupaten_kota', $code)->first();
        $attrs = [
            'province_id' => $province->id,
            'kode_kabupaten_kota' => $code,
            'kode_kemendagri' => $kemendagri,
            'nama_kabupaten_kota' => $name,
            'tipe_wilayah' => $tipe,
            'source' => $this->nullableText($row['source'] ?? $source),
            'source_year' => $this->nullableYear($row['source_year'] ?? $sourceYear),
        ];

        if ($existing !== null) {
            $existing->fill($attrs)->save();

            return 'updated';
        }

        Regency::query()->create($attrs);

        return 'created';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertDistrict(array $row, ?string $source, ?int $sourceYear): string
    {
        $regencyCode = $this->extractCleanCode($row['kode_kabupaten_kota'] ?? null, 'kode_kabupaten_kota');
        $regency = Regency::query()->where('kode_kabupaten_kota', $regencyCode)->first();
        if ($regency === null) {
            throw ValidationException::withMessages([
                'kode_kabupaten_kota' => ["Kabupaten/kota dengan kode '{$regencyCode}' belum terdaftar."],
            ]);
        }

        $code = $this->extractCleanCode($row['kode_kecamatan'] ?? null, 'kode_kecamatan');
        $name = $this->extractRequiredText($row['nama_kecamatan'] ?? null, 'nama_kecamatan');
        $bps = $this->nullableCode($row['kode_bps'] ?? null, 'kode_bps');
        $lat = $this->nullableCoordinate($row['latitude'] ?? null, -90.0, 90.0, 'latitude');
        $lng = $this->nullableCoordinate($row['longitude'] ?? null, -180.0, 180.0, 'longitude');

        $existing = District::query()->where('kode_kecamatan', $code)->first();
        $attrs = [
            'regency_id' => $regency->id,
            'kode_kecamatan' => $code,
            'kode_bps' => $bps,
            'nama_kecamatan' => $name,
            'latitude' => $lat,
            'longitude' => $lng,
            'source' => $this->nullableText($row['source'] ?? $source),
            'source_year' => $this->nullableYear($row['source_year'] ?? $sourceYear),
        ];

        if ($existing !== null) {
            $existing->fill($attrs)->save();

            return 'updated';
        }

        District::query()->create($attrs);

        return 'created';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertVillage(array $row, ?string $source, ?int $sourceYear): string
    {
        $districtCode = $this->extractCleanCode($row['kode_kecamatan'] ?? null, 'kode_kecamatan');
        $district = District::query()->where('kode_kecamatan', $districtCode)->first();
        if ($district === null) {
            throw ValidationException::withMessages([
                'kode_kecamatan' => ["Kecamatan dengan kode '{$districtCode}' belum terdaftar."],
            ]);
        }

        $code = $this->extractCleanCode($row['kode_kelurahan_desa'] ?? null, 'kode_kelurahan_desa');
        $name = $this->extractRequiredText($row['nama_kelurahan_desa'] ?? null, 'nama_kelurahan_desa');
        $tipe = $this->nullableVillageType($row['tipe'] ?? null);

        $existing = Village::query()->where('kode_kelurahan_desa', $code)->first();
        $attrs = [
            'district_id' => $district->id,
            'kode_kelurahan_desa' => $code,
            'nama_kelurahan_desa' => $name,
            'tipe' => $tipe,
            'source' => $this->nullableText($row['source'] ?? $source),
            'source_year' => $this->nullableYear($row['source_year'] ?? $sourceYear),
        ];

        if ($existing !== null) {
            $existing->fill($attrs)->save();

            return 'updated';
        }

        Village::query()->create($attrs);

        return 'created';
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function findTargetModelByFeatureProperties(string $level, array $properties): Regency|District|Village|null
    {
        return match ($level) {
            'regencies' => Regency::query()
                ->when(
                    isset($properties['kode_kabupaten_kota']),
                    fn ($q) => $q->where('kode_kabupaten_kota', trim((string) $properties['kode_kabupaten_kota'])),
                    fn ($q) => isset($properties['kode_kemendagri'])
                        ? $q->where('kode_kemendagri', trim((string) $properties['kode_kemendagri']))
                        : $q->whereRaw('1 = 0'),
                )
                ->first(),
            'districts' => isset($properties['kode_kecamatan'])
                ? District::query()->where('kode_kecamatan', trim((string) $properties['kode_kecamatan']))->first()
                : null,
            'villages' => isset($properties['kode_kelurahan_desa'])
                ? Village::query()->where('kode_kelurahan_desa', trim((string) $properties['kode_kelurahan_desa']))->first()
                : null,
            default => null,
        };
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readCsvRows(string $filePath): array
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages([
                'file' => ['Gagal membuka file CSV wilayah.'],
            ]);
        }

        try {
            $headers = fgetcsv($handle);
            if (! is_array($headers) || $headers === []) {
                throw ValidationException::withMessages([
                    'file' => ['Header CSV wilayah tidak valid atau kosong.'],
                ]);
            }

            // Strip UTF-8 BOM from first header if present.
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]) ?? (string) $headers[0];
            $normalizedHeaders = array_map(fn ($h) => trim((string) $h), $headers);

            $rows = [];
            while (($values = fgetcsv($handle)) !== false) {
                if ($values === [null] || $values === []) {
                    continue;
                }
                $assoc = [];
                foreach ($normalizedHeaders as $i => $header) {
                    if ($header === '') {
                        continue;
                    }
                    $assoc[$header] = isset($values[$i]) ? trim((string) $values[$i]) : '';
                }
                $rows[] = $assoc;
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private function extractCleanCode(mixed $value, string $field): string
    {
        if (! is_string($value) && ! is_int($value)) {
            throw ValidationException::withMessages([
                $field => ["Kolom {$field} wajib berupa string kode resmi."],
            ]);
        }

        $code = trim((string) $value);
        if ($code === '') {
            throw ValidationException::withMessages([
                $field => ["Kolom {$field} tidak boleh kosong."],
            ]);
        }

        if (preg_match('/(e[+-]?\d+|\.0+$)/i', $code) === 1 || preg_match('/^[0-9.]+$/', $code) !== 1) {
            throw ValidationException::withMessages([
                $field => ["Format kode wilayah '{$code}' pada {$field} tidak valid (hindari konversi angka/scientific notation)."],
            ]);
        }

        return $code;
    }

    private function nullableCode(mixed $value, string $field): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return $this->extractCleanCode($value, $field);
    }

    private function extractRequiredText(mixed $value, string $field): string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            throw ValidationException::withMessages([
                $field => ["Kolom {$field} wajib diisi."],
            ]);
        }

        return $text;
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    private function nullableYear(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (! ctype_digit(trim((string) $value))) {
            throw ValidationException::withMessages([
                'source_year' => ['Tahun sumber wilayah harus berupa angka tahun yang valid.'],
            ]);
        }
        $year = (int) trim((string) $value);
        if ($year < 1945 || $year > 2100) {
            throw ValidationException::withMessages([
                'source_year' => ['Tahun sumber wilayah berada di luar rentang yang masuk akal.'],
            ]);
        }

        return $year;
    }

    private function nullableCoordinate(mixed $value, float $min, float $max, string $field): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([
                $field => ["Nilai {$field} harus numerik."],
            ]);
        }
        $float = (float) $value;
        if (! is_finite($float) || $float < $min || $float > $max) {
            throw ValidationException::withMessages([
                $field => ["Nilai {$field} berada di luar batas geografis [{$min}..{$max}]."],
            ]);
        }

        return $float;
    }

    private function normalizeRegencyType(mixed $value, string $name): string
    {
        $raw = strtolower(trim((string) ($value ?? '')));
        if ($raw === 'kabupaten' || $raw === 'kab') {
            return 'Kabupaten';
        }
        if ($raw === 'kota') {
            return 'Kota';
        }
        if ($raw === '') {
            if (str_starts_with(strtolower($name), 'kota ')) {
                return 'Kota';
            }
            if (str_starts_with(strtolower($name), 'kabupaten ')) {
                return 'Kabupaten';
            }
        }

        throw ValidationException::withMessages([
            'tipe_wilayah' => ["tipe_wilayah harus 'Kabupaten' atau 'Kota'."],
        ]);
    }

    private function nullableVillageType(mixed $value): ?string
    {
        $raw = strtolower(trim((string) ($value ?? '')));
        if ($raw === '') {
            return null;
        }

        return match ($raw) {
            'desa' => 'Desa',
            'kelurahan' => 'Kelurahan',
            'gampong' => 'Gampong',
            default => throw ValidationException::withMessages([
                'tipe' => ["Tipe desa/kelurahan harus 'Desa', 'Kelurahan', atau 'Gampong'."],
            ]),
        };
    }
}
