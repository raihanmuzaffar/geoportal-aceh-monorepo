<?php

namespace App\Services;

use App\Models\Regency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class GeoJsonPublicationValidator
{
    public const MAX_FEATURES = 5000;
    public const MAX_PAYLOAD_BYTES = 5242880; // 5 MB reasonable limit for interactive WebGIS responses

    /**
     * @var array<int, string>
     */
    private const FORBIDDEN_PUBLIC_KEYS = [
        'nik',
        'nik_encrypted',
        'nik_hmac',
        'nomor_kk',
        'nomor_kk_encrypted',
        'nomor_kk_hmac',
        'nama',
        'nama_lengkap',
        'nama_petani',
        'owner_name',
        'pemilik',
        'tempat_lahir',
        'tanggal_lahir',
        'alamat',
        'alamat_ktp',
        'alamat_domisili',
        'catatan_terbatas',
        'dokumen_pendukung_ref',
        'alasan_encrypted',
        'email',
        'no_hp',
        'phone',
        'telepon',
        'ip_address',
        'user_agent',
        'artifact_path',
        'checksum_full',
        'password',
        'token',
    ];

    public function __construct(
        private readonly SensitiveDataCipher $cipher,
    ) {}

    /**
     * Validate a full GeoJSON FeatureCollection for public governance safety & RFC 7946 validity.
     *
     * @param  array<string, mixed>  $collection
     * @return array{valid: bool, feature_count: int, errors: array<int, string>}
     */
    public function validateFeatureCollection(array $collection, bool $requireAcehBounds = false): array
    {
        $errors = [];

        if (($collection['type'] ?? null) !== 'FeatureCollection') {
            $errors[] = 'GeoJSON harus memiliki type FeatureCollection sesuai RFC 7946.';
        }

        $features = $collection['features'] ?? null;
        if (! is_array($features)) {
            $errors[] = 'Properti features GeoJSON harus berupa array.';

            return ['valid' => false, 'feature_count' => 0, 'errors' => $errors];
        }

        $featureCount = count($features);
        if ($featureCount === 0) {
            $errors[] = 'GeoJSON layer publikasi tidak boleh memiliki 0 features ketika has_geojson aktif.';
        }

        if ($featureCount > self::MAX_FEATURES) {
            $errors[] = "Jumlah feature GeoJSON ({$featureCount}) melebihi batas aman publik " . self::MAX_FEATURES . '.';
        }

        $encoded = json_encode($collection);
        if ($encoded === false || strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            $errors[] = 'Ukuran payload GeoJSON melebihi batas wajar respon web (5 MB).';
        }

        foreach ($features as $index => $feature) {
            if (! is_array($feature) || ($feature['type'] ?? null) !== 'Feature') {
                $errors[] = "Feature #{$index} bukan GeoJSON Feature valid.";
                break;
            }

            $geometry = $feature['geometry'] ?? null;
            if (! is_array($geometry)) {
                $errors[] = "Feature #{$index} tidak memiliki geometri valid.";
                break;
            }

            $geomErrors = $this->validateGeometry($geometry, $index, $requireAcehBounds);
            if ($geomErrors !== []) {
                array_push($errors, ...$geomErrors);
                break;
            }

            $properties = $feature['properties'] ?? null;
            if (! is_array($properties)) {
                $errors[] = "Feature #{$index} harus memiliki objek properties.";
                break;
            }

            if (! $this->hasValidRegionIdentity($properties)) {
                $errors[] = "Feature #{$index} tidak memiliki identitas wilayah atau lokasi yang sah (kode_wilayah / regency_code / region_name / name).";
                break;
            }

            $piiError = $this->findPiiViolation($properties, "features.{$index}.properties");
            if ($piiError !== null) {
                $errors[] = $piiError;
                break;
            }
        }

        return [
            'valid' => $errors === [],
            'feature_count' => $featureCount,
            'errors' => $errors,
        ];
    }

    /**
     * Assert an arbitrary JSON array payload contains zero forbidden PII keys or raw email/NIK patterns.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertNoPii(array $payload, string $context = 'payload'): void
    {
        $violation = $this->findPiiViolation($payload, $context);
        if ($violation !== null) {
            throw new RuntimeException($violation, 422);
        }
    }

    /**
     * Build a GeoJSON FeatureCollection by joining aggregate regional publication outputs
     * with real PostGIS boundaries from official `regencies` (never fabricating polygons).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $publicationMeta
     * @return array<string, mixed>|null
     */
    public function buildRegencyGeoJsonFromDb(array $rows, array $publicationMeta): ?array
    {
        if (! Schema::hasTable('regencies') || $rows === []) {
            return null;
        }

        $byCode = [];
        foreach ($rows as $row) {
            $code = trim((string) ($row['region_code'] ?? $row['kode_wilayah'] ?? ''));
            if ($code !== '') {
                $byCode[$code] = $row;
            }
        }

        if ($byCode === []) {
            return null;
        }

        $isPg = DB::connection()->getDriverName() === 'pgsql';
        $query = Regency::query()
            ->whereIn('kode_kabupaten_kota', array_keys($byCode))
            ->whereNotNull('geom');

        if ($isPg) {
            $query->select(['regencies.*', DB::raw('ST_AsGeoJSON(geom) AS geojson_geom')]);
        }

        $regencies = $query->orderBy('kode_kabupaten_kota')->get();
        if ($regencies->isEmpty()) {
            return null;
        }

        $features = [];
        foreach ($regencies as $regency) {
            $code = (string) $regency->kode_kabupaten_kota;
            $geometry = $isPg
                ? json_decode((string) $regency->getAttribute('geojson_geom'), true)
                : $regency->getAttribute('geom');

            if (! is_array($geometry) || $this->validateGeometry($geometry, 0, false) !== []) {
                continue;
            }

            $row = $byCode[$code];
            unset($row['email'], $row['owner_name'], $row['nama_petani'], $row['nik']);

            $features[] = [
                'type' => 'Feature',
                'id' => $code,
                'geometry' => $geometry,
                'properties' => array_merge($row, [
                    'kode_wilayah' => $code,
                    'regency_code' => $code,
                    'nama_wilayah' => $row['region_name'] ?? $regency->nama_kabupaten_kota,
                    'publication_uuid' => $publicationMeta['publication_uuid'] ?? null,
                    'sector' => $publicationMeta['sector'] ?? null,
                    'target' => $publicationMeta['target'] ?? null,
                    'algorithm' => $publicationMeta['algorithm'] ?? null,
                    'data_period' => $publicationMeta['data_period'] ?? null,
                    'data_source' => $publicationMeta['data_source'] ?? null,
                    'methodology_note' => $publicationMeta['methodology_note'] ?? null,
                    'disclaimer' => $publicationMeta['limitations'] ?? null,
                ]),
            ];
        }

        if ($features === []) {
            return null;
        }

        $collection = [
            'type' => 'FeatureCollection',
            'crs_note' => 'RFC 7946 WGS84 [longitude, latitude]',
            'features' => $features,
        ];

        $check = $this->validateFeatureCollection($collection);

        return $check['valid'] ? $collection : null;
    }

    /**
     * @param  array<string, mixed>  $geometry
     * @return array<int, string>
     */
    private function validateGeometry(array $geometry, int $index, bool $requireAcehBounds): array
    {
        $type = $geometry['type'] ?? null;
        $coords = $geometry['coordinates'] ?? null;

        if (! is_string($type) || ! in_array($type, ['Point', 'MultiPoint', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon'], true)) {
            return ["Feature #{$index} memakai tipe geometri tidak valid."];
        }

        if (! is_array($coords) || $coords === []) {
            return ["Feature #{$index} memiliki coordinates kosong."];
        }

        $errors = [];
        if ($type === 'Point') {
            $this->validateLngLatPair($coords, $index, $requireAcehBounds, $errors);
        } elseif ($type === 'MultiPoint' || $type === 'LineString') {
            foreach ($coords as $pair) {
                $this->validateLngLatPair($pair, $index, $requireAcehBounds, $errors);
                if ($errors !== []) {
                    break;
                }
            }
        } elseif ($type === 'MultiLineString' || $type === 'Polygon') {
            foreach ($coords as $ring) {
                if (! is_array($ring) || ($type === 'Polygon' && count($ring) < 4)) {
                    $errors[] = "Feature #{$index} memiliki ring Polygon dengan kurang dari 4 titik.";
                    break;
                }
                foreach ($ring as $pair) {
                    $this->validateLngLatPair($pair, $index, $requireAcehBounds, $errors);
                    if ($errors !== []) {
                        break 2;
                    }
                }
                if ($type === 'Polygon' && ! $this->isRingClosed($ring)) {
                    $errors[] = "Feature #{$index} memiliki ring Polygon yang tidak tertutup (titik awal != akhir).";
                    break;
                }
            }
        } elseif ($type === 'MultiPolygon') {
            foreach ($coords as $polygon) {
                if (! is_array($polygon) || $polygon === []) {
                    $errors[] = "Feature #{$index} memiliki MultiPolygon kosong.";
                    break;
                }
                foreach ($polygon as $ring) {
                    if (! is_array($ring) || count($ring) < 4) {
                        $errors[] = "Feature #{$index} memiliki ring MultiPolygon kurang dari 4 titik.";
                        break 2;
                    }
                    foreach ($ring as $pair) {
                        $this->validateLngLatPair($pair, $index, $requireAcehBounds, $errors);
                        if ($errors !== []) {
                            break 3;
                        }
                    }
                    if (! $this->isRingClosed($ring)) {
                        $errors[] = "Feature #{$index} memiliki ring MultiPolygon tidak tertutup.";
                        break 2;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<int, string>  $errors
     */
    private function validateLngLatPair(mixed $pair, int $index, bool $requireAcehBounds, array &$errors): void
    {
        if (! is_array($pair) || count($pair) < 2 || ! is_numeric($pair[0] ?? null) || ! is_numeric($pair[1] ?? null)) {
            $errors[] = "Feature #{$index} mengandung koordinat non-numerik.";

            return;
        }

        $lng = (float) $pair[0];
        $lat = (float) $pair[1];
        if (! is_finite($lng) || ! is_finite($lat) || $lng < -180.0 || $lng > 180.0 || $lat < -90.0 || $lat > 90.0) {
            $errors[] = "Feature #{$index} berada di luar rentang koordinat WGS84 [-180..180, -90..90].";

            return;
        }

        if ($requireAcehBounds && ($lng < 94.0 || $lng > 99.0 || $lat < 1.0 || $lat > 7.0)) {
            $errors[] = "Feature #{$index} berada di luar cakupan geografis Provinsi Aceh.";
        }
    }

    /**
     * @param  array<int, mixed>  $ring
     */
    private function isRingClosed(array $ring): bool
    {
        $first = $ring[0] ?? null;
        $last = $ring[count($ring) - 1] ?? null;
        if (! is_array($first) || ! is_array($last)) {
            return false;
        }

        return abs((float) ($first[0] ?? 0) - (float) ($last[0] ?? 1)) < 1e-6
            && abs((float) ($first[1] ?? 0) - (float) ($last[1] ?? 1)) < 1e-6;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function hasValidRegionIdentity(array $properties): bool
    {
        foreach (['kode_wilayah', 'regency_code', 'district_code', 'village_code', 'region_code', 'region_name', 'nama_wilayah', 'regency', 'regency_name', 'zone_name', 'location_name', 'name'] as $key) {
            $val = $properties[$key] ?? null;
            if ((is_string($val) || is_int($val)) && trim((string) $val) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function findPiiViolation(array $data, string $path): ?string
    {
        try {
            $this->cipher->assertNoPiiKeys($data);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $stack = [[$data, $path]];
        while ($stack !== []) {
            [$current, $currentPath] = array_pop($stack);
            if (! is_array($current)) {
                continue;
            }
            foreach ($current as $key => $value) {
                if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_PUBLIC_KEYS, true)) {
                    return "Terdeteksi key sensitif/PII terlarang '{$key}' pada {$currentPath}.";
                }
                if (is_array($value)) {
                    $stack[] = [$value, "{$currentPath}.{$key}"];
                } elseif (is_string($value)) {
                    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $value)) {
                        return "Terdeteksi pola alamat email dalam output publik pada {$currentPath}.{$key}.";
                    }
                    if (is_string($key) && str_contains(strtolower($key), 'nik') && preg_match('/\b\d{16}\b/', $value)) {
                        return "Terdeteksi pola 16 digit NIK dalam output publik pada {$currentPath}.{$key}.";
                    }
                }
            }
        }

        return null;
    }
}
