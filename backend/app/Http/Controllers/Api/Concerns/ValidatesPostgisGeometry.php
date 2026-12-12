<?php

namespace App\Http\Controllers\Api\Concerns;

use Clickbar\Magellan\Data\Geometries\Geometry;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Point;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Clickbar\Magellan\Rules\GeometryGeojsonRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

trait ValidatesPostgisGeometry
{
    /**
     * Build validation rules for a GeoJSON Point (SRID 4326).
     *
     * @param  array<int, string>  $presence
     * @return array<string, array<int, mixed>>
     */
    protected function pointGeometryRules(string $field, array $presence, string $invalidMessage): array
    {
        return [
            "{$field}.type" => [...$presence, 'in:Point'],
            "{$field}.coordinates" => [...$presence, 'array', 'min:2', 'max:3'],
            "{$field}.coordinates.0" => [...$presence, 'numeric', 'between:-180,180'],
            "{$field}.coordinates.1" => [...$presence, 'numeric', 'between:-90,90'],
            "{$field}.coordinates.2" => ['sometimes', 'numeric'],
            $field => [
                ...$presence,
                'bail',
                'array',
                new GeometryGeojsonRule([Point::class], srid: 4326),
                $this->postgisValidityRule($invalidMessage),
            ],
        ];
    }

    /**
     * Build validation rules for a GeoJSON MultiPolygon (SRID 4326).
     *
     * @param  array<int, string>  $presence
     * @return array<string, array<int, mixed>>
     */
    protected function multiPolygonGeometryRules(string $field, array $presence, string $invalidMessage): array
    {
        return [
            "{$field}.type" => [...$presence, 'in:MultiPolygon'],
            "{$field}.coordinates" => [...$presence, 'array', 'min:1'],
            $field => [
                ...$presence,
                'bail',
                'array',
                new GeometryGeojsonRule([MultiPolygon::class], srid: 4326),
                $this->multiPolygonCoordinateBoundsRule(),
                $this->postgisValidityRule($invalidMessage, checkBounds: true),
            ],
        ];
    }

    /**
     * Validate every vertex in a GeoJSON MultiPolygon lies within [-180..180, -90..90].
     */
    private function multiPolygonCoordinateBoundsRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $polygons = is_array($value) ? ($value['coordinates'] ?? null) : null;
            if (! is_array($polygons) || $polygons === []) {
                $fail('Koordinat MultiPolygon tidak valid.');

                return;
            }

            foreach ($polygons as $polygon) {
                if (! is_array($polygon) || $polygon === []) {
                    $fail('Setiap polygon dalam MultiPolygon harus memiliki minimal satu ring.');

                    return;
                }

                foreach ($polygon as $ring) {
                    if (! is_array($ring) || count($ring) < 4) {
                        $fail('Setiap ring polygon harus memiliki minimal 4 titik koordinat.');

                        return;
                    }

                    foreach ($ring as $point) {
                        if (! is_array($point) || count($point) < 2 || ! is_numeric($point[0]) || ! is_numeric($point[1])) {
                            $fail('Setiap koordinat MultiPolygon harus berupa pasangan angka [longitude, latitude].');

                            return;
                        }

                        $lng = (float) $point[0];
                        $lat = (float) $point[1];

                        if ($lng < -180 || $lng > 180 || $lat < -90 || $lat > 90) {
                            $fail('Seluruh koordinat MultiPolygon harus berada dalam rentang longitude [-180..180] dan latitude [-90..90].');

                            return;
                        }
                    }
                }
            }
        };
    }

    /**
     * Parse validated GeoJSON Point with SRID 4326.
     */
    protected function parsePointWithSrid(array $geoJson, string $field = 'location'): Point
    {
        $geometry = $this->parseGeometryWithSrid($geoJson, Point::class, $field, 'Lokasi harus berupa GeoJSON Point yang valid.');
        assert($geometry instanceof Point);

        return $geometry;
    }

    /**
     * Parse validated GeoJSON MultiPolygon with SRID 4326.
     */
    protected function parseMultiPolygonWithSrid(array $geoJson, string $field = 'location'): MultiPolygon
    {
        $geometry = $this->parseGeometryWithSrid($geoJson, MultiPolygon::class, $field, 'Geometri harus bertipe MultiPolygon.');
        assert($geometry instanceof MultiPolygon);

        return $geometry;
    }

    /**
     * Apply GiST-indexed PostGIS bounding-box filter when `bbox` query param is supplied.
     * Format: "min_lng,min_lat,max_lng,max_lat"
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    protected function applyBboxFilter($query, string $column, ?string $bbox)
    {
        if (! is_string($bbox) || trim($bbox) === '') {
            return $query;
        }

        $parts = array_map('trim', explode(',', $bbox));
        if (count($parts) !== 4) {
            throw ValidationException::withMessages([
                'bbox' => ['Parameter bbox harus berbentuk min_lng,min_lat,max_lng,max_lat.'],
            ]);
        }

        foreach ($parts as $part) {
            if (! is_numeric($part)) {
                throw ValidationException::withMessages([
                    'bbox' => ['Seluruh koordinat bbox harus berupa angka valid.'],
                ]);
            }
        }

        [$minLng, $minLat, $maxLng, $maxLat] = array_map('floatval', $parts);
        if ($minLng < -180 || $maxLng > 180 || $minLat < -90 || $maxLat > 90 || $minLng >= $maxLng || $minLat >= $maxLat) {
            throw ValidationException::withMessages([
                'bbox' => ['Koordinat bbox harus berada dalam rentang geografis valid dan min < max.'],
            ]);
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $query;
        }

        return $query->whereRaw(
            "{$column} && ST_MakeEnvelope(?, ?, ?, ?, 4326) AND ST_Intersects({$column}, ST_MakeEnvelope(?, ?, ?, ?, 4326))",
            [$minLng, $minLat, $maxLng, $maxLat, $minLng, $minLat, $maxLng, $maxLat],
        );
    }

    private function postgisValidityRule(string $invalidMessage, bool $checkBounds = false): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($invalidMessage, $checkBounds): void {
            if (DB::connection()->getDriverName() !== 'pgsql') {
                return;
            }

            try {
                $geoJson = json_encode($value, JSON_THROW_ON_ERROR);
                $sql = $checkBounds
                    ? 'WITH g AS (SELECT ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) AS geom)
                       SELECT NOT ST_IsEmpty(geom) AND ST_IsValid(geom)
                              AND ST_XMin(geom) >= -180 AND ST_XMax(geom) <= 180
                              AND ST_YMin(geom) >= -90 AND ST_YMax(geom) <= 90
                       FROM g'
                    : 'WITH g AS (SELECT ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) AS geom)
                       SELECT NOT ST_IsEmpty(geom) AND ST_IsValid(geom)
                              AND ST_XMin(geom) >= -180 AND ST_XMax(geom) <= 180
                              AND ST_YMin(geom) >= -90 AND ST_YMax(geom) <= 90
                       FROM g';

                $isValid = DB::scalar($sql, [$geoJson]);
            } catch (Throwable) {
                $fail($invalidMessage);

                return;
            }

            if (! $isValid) {
                $fail($invalidMessage);
            }
        };
    }

    /**
     * @template TGeometry of Geometry
     *
     * @param  class-string<TGeometry>  $expectedClass
     * @return TGeometry
     */
    private function parseGeometryWithSrid(
        array $geoJson,
        string $expectedClass,
        string $field,
        string $errorMessage,
    ): Geometry {
        $geometry = app(GeojsonParser::class)->parseWithSrid($geoJson, 4326);

        if (! $geometry instanceof $expectedClass || $geometry->isEmpty()) {
            throw ValidationException::withMessages([
                $field => [$errorMessage],
            ]);
        }

        return $geometry;
    }
}
