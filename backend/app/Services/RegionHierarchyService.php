<?php

namespace App\Services;

use App\Models\District;
use App\Models\Province;
use App\Models\Regency;
use App\Models\Village;
use Clickbar\Magellan\Data\Geometries\LineString;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Point;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Resolves, validates, and filters 4-level administrative region hierarchy.
 */
class RegionHierarchyService
{
    /**
     * Resolve optional IDs/codes on write and enforce strict parent-child hierarchy.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     province: Province|null,
     *     regency: Regency|null,
     *     district: District|null,
     *     village: Village|null,
     *     regency_id: int|null,
     *     district_id: int|null,
     *     village_id: int|null
     * }
     */
    public function resolveAndValidateForWrite(array $input): array
    {
        $province = $this->resolveLevel(
            Province::class,
            $input['province_id'] ?? null,
            $input['province_code'] ?? null,
            'kode_provinsi',
            'province_id',
            'province_code',
            'Provinsi',
        );

        $regency = $this->resolveLevel(
            Regency::class,
            $input['regency_id'] ?? null,
            $input['regency_code'] ?? null,
            'kode_kabupaten_kota',
            'regency_id',
            'regency_code',
            'Kabupaten/Kota',
        );

        $district = $this->resolveLevel(
            District::class,
            $input['district_id'] ?? null,
            $input['district_code'] ?? null,
            'kode_kecamatan',
            'district_id',
            'district_code',
            'Kecamatan',
        );

        $village = $this->resolveLevel(
            Village::class,
            $input['village_id'] ?? null,
            $input['village_code'] ?? null,
            'kode_kelurahan_desa',
            'village_id',
            'village_code',
            'Desa/Kelurahan',
        );

        // Auto-derive missing parent entities bottom-up while rejecting hierarchy mismatches.
        if ($village !== null) {
            $villageDistrict = $village->district;
            if ($district !== null && $village->district_id !== $district->id) {
                throw ValidationException::withMessages([
                    'village_id' => ['Desa/kelurahan yang dipilih tidak berada di dalam kecamatan tersebut.'],
                ]);
            }
            $district = $villageDistrict;
        }

        if ($district !== null) {
            $districtRegency = $district->regency;
            if ($regency !== null && $district->regency_id !== $regency->id) {
                throw ValidationException::withMessages([
                    'district_id' => ['Kecamatan yang dipilih tidak berada di dalam kabupaten/kota tersebut.'],
                ]);
            }
            $regency = $districtRegency;
        }

        if ($regency !== null) {
            $regencyProvince = $regency->province;
            if ($province !== null && $regency->province_id !== $province->id) {
                throw ValidationException::withMessages([
                    'regency_id' => ['Kabupaten/kota yang dipilih tidak berada di dalam provinsi tersebut.'],
                ]);
            }
            $province = $regencyProvince;
        }

        return [
            'province' => $province,
            'regency' => $regency,
            'district' => $district,
            'village' => $village,
            'regency_id' => $regency?->id,
            'district_id' => $district?->id,
            'village_id' => $village?->id,
        ];
    }

    /**
     * Validate hierarchical filter query parameters without failing when a filter is omitted.
     *
     * @param  array<string, mixed>  $filters
     */
    public function assertValidFilterHierarchy(array $filters): void
    {
        $hasAny = false;
        foreach (['province_id', 'province_code', 'regency_id', 'regency_code', 'district_id', 'district_code', 'village_id', 'village_code'] as $key) {
            if (isset($filters[$key]) && trim((string) $filters[$key]) !== '') {
                $hasAny = true;
                break;
            }
        }

        if (! $hasAny) {
            return;
        }

        $this->resolveAndValidateForWrite($filters);
    }

    /**
     * Apply hierarchical region filtering onto a sector model query builder.
     *
     * @param  array<string, mixed>  $filters
     */
    public function applySectorRegionFilter(Builder $query, array $filters): Builder
    {
        $villageId = $this->nullableInt($filters['village_id'] ?? null);
        $villageCode = $this->nullableCode($filters['village_code'] ?? null);
        $districtId = $this->nullableInt($filters['district_id'] ?? null);
        $districtCode = $this->nullableCode($filters['district_code'] ?? null);
        $regencyId = $this->nullableInt($filters['regency_id'] ?? null);
        $regencyCode = $this->nullableCode($filters['regency_code'] ?? null);
        $provinceId = $this->nullableInt($filters['province_id'] ?? null);
        $provinceCode = $this->nullableCode($filters['province_code'] ?? null);

        if ($villageId !== null) {
            $query->where('village_id', $villageId);
        }
        if ($villageCode !== null) {
            $query->whereHas('villageRegion', fn (Builder $q) => $q->where('kode_kelurahan_desa', $villageCode));
        }

        if ($districtId !== null) {
            $query->where('district_id', $districtId);
        }
        if ($districtCode !== null) {
            $query->whereHas('districtRegion', fn (Builder $q) => $q->where('kode_kecamatan', $districtCode));
        }

        if ($regencyId !== null) {
            $query->where('regency_id', $regencyId);
        }
        if ($regencyCode !== null) {
            $query->whereHas('regencyRegion', fn (Builder $q) => $q->where('kode_kabupaten_kota', $regencyCode));
        }

        if ($provinceId !== null) {
            $query->whereHas('regencyRegion', fn (Builder $q) => $q->where('province_id', $provinceId));
        }
        if ($provinceCode !== null) {
            $query->whereHas('regencyRegion.province', fn (Builder $q) => $q->where('kode_provinsi', $provinceCode));
        }

        return $query;
    }

    /**
     * Parse and validate a GeoJSON Polygon or MultiPolygon payload into SRID 4326 MultiPolygon.
     *
     * @param  array<string, mixed>|null  $geometry
     */
    public function parseRegionMultiPolygon(?array $geometry, string $field = 'geom'): ?MultiPolygon
    {
        if ($geometry === null) {
            return null;
        }

        $type = $geometry['type'] ?? null;
        $rawCoordinates = $geometry['coordinates'] ?? null;

        if (! is_string($type) || ! is_array($rawCoordinates)) {
            throw ValidationException::withMessages([
                $field => ['Geometri wilayah harus berupa objek GeoJSON Polygon atau MultiPolygon yang valid.'],
            ]);
        }

        if ($type === 'Polygon') {
            $polygons = [$this->buildPolygonFromGeoJson($rawCoordinates, $field)];
        } elseif ($type === 'MultiPolygon') {
            if ($rawCoordinates === []) {
                throw ValidationException::withMessages([
                    $field => ['GeoJSON MultiPolygon tidak boleh kosong.'],
                ]);
            }
            $polygons = array_map(
                fn ($polyCoords) => $this->buildPolygonFromGeoJson($polyCoords, $field),
                $rawCoordinates,
            );
        } else {
            throw ValidationException::withMessages([
                $field => ['Tipe geometri wilayah hanya mendukung Polygon atau MultiPolygon.'],
            ]);
        }

        return MultiPolygon::make($polygons, 4326);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel|null
     */
    private function resolveLevel(
        string $modelClass,
        mixed $rawId,
        mixed $rawCode,
        string $codeColumn,
        string $idField,
        string $codeField,
        string $label,
    ) {
        $id = $this->nullableInt($rawId);
        $code = $this->nullableCode($rawCode);

        $byId = null;
        $byCode = null;

        if ($id !== null) {
            $byId = $modelClass::query()->find($id);
            if ($byId === null) {
                throw ValidationException::withMessages([
                    $idField => ["{$label} dengan ID {$id} tidak ditemukan."],
                ]);
            }
        }

        if ($code !== null) {
            $byCode = $modelClass::query()->where($codeColumn, $code)->first();
            if ($byCode === null) {
                throw ValidationException::withMessages([
                    $codeField => ["{$label} dengan kode '{$code}' tidak ditemukan."],
                ]);
            }
        }

        if ($byId !== null && $byCode !== null && $byId->getKey() !== $byCode->getKey()) {
            throw ValidationException::withMessages([
                $codeField => ["Kombinasi {$idField} dan {$codeField} merujuk ke wilayah yang berbeda."],
            ]);
        }

        return $byId ?? $byCode;
    }

    private function buildPolygonFromGeoJson(mixed $rings, string $field): Polygon
    {
        if (! is_array($rings) || $rings === []) {
            throw ValidationException::withMessages([
                $field => ['Ring polygon wilayah tidak valid atau kosong.'],
            ]);
        }

        $lineStrings = [];
        foreach ($rings as $ring) {
            if (! is_array($ring) || count($ring) < 4) {
                throw ValidationException::withMessages([
                    $field => ['Setiap ring polygon harus memiliki minimal 4 titik koordinat tertutup.'],
                ]);
            }

            $points = [];
            foreach ($ring as $coord) {
                if (! is_array($coord) || count($coord) < 2 || ! is_numeric($coord[0]) || ! is_numeric($coord[1])) {
                    throw ValidationException::withMessages([
                        $field => ['Koordinat polygon harus berbentuk [longitude, latitude] numerik.'],
                    ]);
                }
                $lng = (float) $coord[0];
                $lat = (float) $coord[1];
                if (! is_finite($lng) || ! is_finite($lat) || $lng < -180.0 || $lng > 180.0 || $lat < -90.0 || $lat > 90.0) {
                    throw ValidationException::withMessages([
                        $field => ['Koordinat polygon berada di luar batas geografis WGS84 [-180..180, -90..90].'],
                    ]);
                }
                $points[] = Point::makeGeodetic($lat, $lng);
            }

            $first = $points[0];
            $last = $points[count($points) - 1];
            if ($first->getLongitude() !== $last->getLongitude() || $first->getLatitude() !== $last->getLatitude()) {
                $points[] = Point::makeGeodetic($first->getLatitude(), $first->getLongitude());
            }

            $lineStrings[] = LineString::make($points, 4326);
        }

        return Polygon::make($lineStrings, 4326);
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit(trim($value))) {
            $parsed = (int) trim($value);

            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    private function nullableCode(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
