<?php

namespace Tests\Feature;

use App\Models\AgriculturalLand;
use App\Models\DisasterIncident;
use App\Models\DisasterZone;
use App\Models\HealthFacility;
use App\Models\Population;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PostgresPostgisIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian integrasi penuh PostgreSQL/PostGIS memerlukan koneksi pgsql.');
        }

        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function headersForRole(string $role, string $tokenName = 'postgis-test'): array
    {
        $this->app['auth']->forgetGuards();

        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return [
            'Authorization' => 'Bearer ' . $user->createToken($tokenName)->plainTextToken,
        ];
    }

    private function withAuthHeaders(array $headers): array
    {
        $this->app['auth']->forgetGuards();

        return $headers;
    }

    private function validMultiPolygon(float $minLng = 95.2, float $minLat = 5.4, float $maxLng = 95.5, float $maxLat = 5.7): array
    {
        return [
            'type' => 'MultiPolygon',
            'coordinates' => [[[[$minLng, $minLat], [$maxLng, $minLat], [$maxLng, $maxLat], [$minLng, $maxLat], [$minLng, $minLat]]]],
        ];
    }

    public function test_isolated_test_database_and_postgis_extension_are_active(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('geoportal_test', DB::scalar('SELECT current_database()'));

        $postgisInstalled = DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'postgis')");
        $this->assertTrue((bool) $postgisInstalled);
    }

    public function test_all_spatial_tables_have_srid_4326_gist_indexes_and_required_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('schools', ['id', 'name', 'level', 'status', 'location', 'created_at', 'updated_at']));

        $expectedGeometries = [
            ['table' => 'agricultural_lands', 'column' => 'location', 'type' => 'MULTIPOLYGON'],
            ['table' => 'disaster_incidents', 'column' => 'location', 'type' => 'POINT'],
            ['table' => 'disaster_zones', 'column' => 'boundary', 'type' => 'MULTIPOLYGON'],
            ['table' => 'health_facilities', 'column' => 'location', 'type' => 'POINT'],
            ['table' => 'locations', 'column' => 'location', 'type' => 'POINT'],
            ['table' => 'populations', 'column' => 'area', 'type' => 'MULTIPOLYGON'],
            ['table' => 'schools', 'column' => 'location', 'type' => 'POINT'],
        ];

        $geometryRows = DB::table('geometry_columns')
            ->where('f_table_schema', 'public')
            ->get()
            ->keyBy('f_table_name');

        foreach ($expectedGeometries as $expected) {
            $row = $geometryRows->get($expected['table']);
            $this->assertNotNull($row, "Kolom geometri untuk {$expected['table']} tidak ditemukan di geometry_columns.");
            $this->assertSame($expected['column'], $row->f_geometry_column);
            $this->assertSame(4326, (int) $row->srid);
            $this->assertSame($expected['type'], strtoupper((string) $row->type));

            $hasGistIndex = DB::scalar(
                "SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND tablename = ? AND indexdef ILIKE '%USING gist%')",
                [$expected['table']]
            );
            $this->assertTrue((bool) $hasGistIndex, "Index spasial GiST belum tersedia pada tabel {$expected['table']}.");
        }
    }

    public function test_database_constraints_foreign_keys_unique_keys_and_transaction_rollback_work(): void
    {
        // Foreign key enforcement on dataset_versions.dataset_id
        $fkRejected = false;
        try {
            DB::statement('SAVEPOINT sp_fk_test');
            DB::table('dataset_versions')->insert([
                'dataset_id' => 999999999,
                'version_number' => 1,
                'original_name' => 'orphan.csv',
                'format' => 'csv',
                'disk' => 'private',
                'stored_path' => 'datasets/orphan.csv',
                'size_bytes' => 10,
                'checksum' => str_repeat('a', 64),
                'status' => 'uploaded',
            ]);
        } catch (QueryException) {
            $fkRejected = true;
            DB::statement('ROLLBACK TO SAVEPOINT sp_fk_test');
        }
        $this->assertTrue($fkRejected, 'PostgreSQL harus menolak foreign key dataset_id yang tidak valid.');

        // Unique constraint enforcement on population_cluster_results(kode_wilayah, tahun)
        DB::table('population_cluster_results')->insert([
            'kode_wilayah' => '1199',
            'nama_wilayah' => 'Kab. Uji Unik',
            'tahun' => 2099,
            'jumlah_penduduk' => 1000,
            'kepadatan_penduduk_per_km2' => 10.50,
            'laju_pertumbuhan_penduduk_persen' => 1.25,
            'cluster_id' => 1,
        ]);

        $uniqueRejected = false;
        try {
            DB::statement('SAVEPOINT sp_unique_test');
            DB::table('population_cluster_results')->insert([
                'kode_wilayah' => '1199',
                'nama_wilayah' => 'Kab. Uji Duplikat',
                'tahun' => 2099,
                'jumlah_penduduk' => 2000,
                'kepadatan_penduduk_per_km2' => 20.50,
                'laju_pertumbuhan_penduduk_persen' => 1.25,
                'cluster_id' => 2,
            ]);
        } catch (QueryException) {
            $uniqueRejected = true;
            DB::statement('ROLLBACK TO SAVEPOINT sp_unique_test');
        }
        $this->assertTrue($uniqueRejected, 'Constraint unik (kode_wilayah, tahun) harus menolak duplikat.');

        // Check constraint enforcement for PostGIS geometry bounds on schools
        $checkRejected = false;
        try {
            DB::statement('SAVEPOINT sp_check_test');
            DB::statement(
                "INSERT INTO schools (name, level, status, location, created_at, updated_at) VALUES ('Invalid School', 'SMA', 'Negeri', ST_SetSRID(ST_MakePoint(210, 5), 4326), NOW(), NOW())"
            );
        } catch (QueryException) {
            $checkRejected = true;
            DB::statement('ROLLBACK TO SAVEPOINT sp_check_test');
        }
        $this->assertTrue($checkRejected, 'Check constraint koordinat sekolah harus menolak longitude > 180.');

        // Nested DB::transaction rollback safety
        try {
            DB::transaction(function (): void {
                DB::statement(
                    "INSERT INTO locations (name, description, location, created_at, updated_at) VALUES ('Lokasi Rollback', 'Uji transaksi', ST_SetSRID(ST_MakePoint(95.32, 5.55), 4326), NOW(), NOW())"
                );
                throw new RuntimeException('Simulasi kegagalan di tengah transaksi.');
            });
        } catch (RuntimeException) {
            // Expected rollback trigger
        }

        $this->assertDatabaseMissing('locations', ['name' => 'Lokasi Rollback']);
    }

    public function test_school_crud_geojson_spatial_validation_and_rbac_on_postgis(): void
    {
        $adminHeaders = $this->headersForRole('admin', 'school-admin');
        $operatorHeaders = $this->headersForRole('operator', 'school-operator');
        $userHeaders = $this->headersForRole('user', 'school-user');

        $this->postJson('/api/pendidikan/schools', [])->assertUnauthorized();
        $this->postJson('/api/pendidikan/schools', [], $this->withAuthHeaders($userHeaders))->assertForbidden();

        // Reject invalid enum, out-of-range coordinates, and non-Point geometry
        $this->postJson('/api/pendidikan/schools', [
            'name' => 'Sekolah Invalid',
            'level' => 'TK',
            'status' => 'Yayasan',
            'location' => ['type' => 'Point', 'coordinates' => [185, 5.55]],
        ], $this->withAuthHeaders($operatorHeaders))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['level', 'status', 'location.coordinates.0']);

        $createResponse = $this->postJson('/api/pendidikan/schools', [
            'name' => 'SMAN 1 Uji Banda Aceh',
            'level' => 'SMA',
            'status' => 'Negeri',
            'location' => ['type' => 'Point', 'coordinates' => [95.3238, 5.5483]],
        ], $this->withAuthHeaders($operatorHeaders));

        $createResponse
            ->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.name', 'SMAN 1 Uji Banda Aceh')
            ->assertJsonPath('data.location.type', 'Point')
            ->assertJsonPath('data.location.coordinates', [95.3238, 5.5483]);

        $schoolId = (int) $createResponse->json('data.id');
        $storedSrid = DB::scalar('SELECT ST_SRID(location) FROM schools WHERE id = ?', [$schoolId]);
        $this->assertSame(4326, (int) $storedSrid);

        $this->getJson('/api/pendidikan/schools?level=SMA', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonFragment(['id' => $schoolId, 'name' => 'SMAN 1 Uji Banda Aceh']);

        $this->getJson("/api/pendidikan/schools/{$schoolId}", $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('data.location.type', 'Point');

        $this->getJson('/api/pendidikan/schools/geojson?status=Negeri', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonPath('features.0.geometry.type', 'Point')
            ->assertJsonFragment(['name' => 'SMAN 1 Uji Banda Aceh']);

        $this->patchJson("/api/pendidikan/schools/{$schoolId}", [
            'name' => 'SMAN 1 Uji Diperbarui',
            'location' => ['type' => 'Point', 'coordinates' => [95.35, 5.56]],
        ], $this->withAuthHeaders($operatorHeaders))
            ->assertOk()
            ->assertJsonPath('data.name', 'SMAN 1 Uji Diperbarui')
            ->assertJsonPath('data.location.coordinates', [95.35, 5.56]);

        // Operator cannot delete; Admin can delete
        $this->deleteJson("/api/pendidikan/schools/{$schoolId}", [], $this->withAuthHeaders($operatorHeaders))->assertForbidden();
        $this->deleteJson("/api/pendidikan/schools/{$schoolId}", [], $this->withAuthHeaders($adminHeaders))->assertNoContent();
        $this->assertDatabaseMissing('schools', ['id' => $schoolId]);
    }

    public function test_agricultural_land_crud_geojson_privacy_and_spatial_validation_on_postgis(): void
    {
        $adminHeaders = $this->headersForRole('admin', 'agri-admin');
        $operatorHeaders = $this->headersForRole('operator', 'agri-operator');
        $userHeaders = $this->headersForRole('user', 'agri-user');

        // Self-intersecting bowtie MultiPolygon and negative area_size must fail
        $this->postJson('/api/pertanian/lands', [
            'owner_name' => 'Petani Uji',
            'commodity' => 'Padi',
            'area_size' => 0,
            'location' => [
                'type' => 'MultiPolygon',
                'coordinates' => [[[[0, 0], [2, 2], [0, 2], [2, 0], [0, 0]]]],
            ],
        ], $this->withAuthHeaders($operatorHeaders))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['area_size', 'location']);

        $createResponse = $this->postJson('/api/pertanian/lands', [
            'owner_name' => 'Kelompok Tani Rahasia',
            'commodity' => 'Kopi Arabika Gayo',
            'area_size' => 14.75,
            'location' => $this->validMultiPolygon(96.7, 4.5, 96.8, 4.6),
        ], $this->withAuthHeaders($operatorHeaders));

        $createResponse
            ->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.commodity', 'Kopi Arabika Gayo')
            ->assertJsonPath('data.location.type', 'MultiPolygon')
            ->assertJsonMissing(['owner_name' => 'Kelompok Tani Rahasia']);

        $landId = (int) $createResponse->json('data.id');
        $land = AgriculturalLand::query()->findOrFail($landId);
        $this->assertSame('Kelompok Tani Rahasia', $land->owner_name);

        $this->getJson('/api/pertanian/lands?commodity=Kopi', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonFragment(['id' => $landId, 'commodity' => 'Kopi Arabika Gayo'])
            ->assertJsonMissing(['owner_name' => 'Kelompok Tani Rahasia']);

        $this->getJson("/api/pertanian/lands/{$landId}", $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('data.location.type', 'MultiPolygon');

        $this->getJson('/api/pertanian/lands/geojson', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonFragment(['commodity' => 'Kopi Arabika Gayo'])
            ->assertJsonMissing(['owner_name' => 'Kelompok Tani Rahasia']);

        $this->patchJson("/api/pertanian/lands/{$landId}", [
            'area_size' => 18.25,
        ], $this->withAuthHeaders($operatorHeaders))
            ->assertOk()
            ->assertJsonPath('data.area_size', 18.25);

        $this->deleteJson("/api/pertanian/lands/{$landId}", [], $this->withAuthHeaders($operatorHeaders))->assertForbidden();
        $this->deleteJson("/api/pertanian/lands/{$landId}", [], $this->withAuthHeaders($adminHeaders))->assertNoContent();
        $this->assertDatabaseMissing('agricultural_lands', ['id' => $landId]);
    }

    public function test_health_and_population_geojson_endpoints_and_postgis_spatial_queries_work(): void
    {
        $adminHeaders = $this->headersForRole('admin', 'spatial-admin');
        $userHeaders = $this->headersForRole('user', 'spatial-user');

        $this->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Banda Aceh',
            'kecamatan' => 'Kecamatan Spatial Uji',
            'jumlah_penduduk' => 45000,
            'tahun' => 2026,
            'area' => $this->validMultiPolygon(95.25, 5.45, 95.45, 5.65),
        ], $this->withAuthHeaders($adminHeaders))->assertCreated();

        $this->postJson('/api/kesehatan/facilities', [
            'name' => 'RS Spatial Dalam Wilayah',
            'type' => 'RS',
            'address' => 'Jl. Spatial No. 1',
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ], $this->withAuthHeaders($adminHeaders))->assertCreated();

        $this->postJson('/api/kesehatan/facilities', [
            'name' => 'Klinik Spatial Luar Wilayah',
            'type' => 'Klinik',
            'address' => 'Jl. Luar Wilayah No. 2',
            'location' => ['type' => 'Point', 'coordinates' => [97.10, 5.10]],
        ], $this->withAuthHeaders($adminHeaders))->assertCreated();

        $this->getJson('/api/kependudukan/populations/geojson?tahun=2026', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonFragment(['kecamatan' => 'Kecamatan Spatial Uji']);

        $this->getJson('/api/kesehatan/facilities/geojson', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonFragment(['name' => 'RS Spatial Dalam Wilayah']);

        // Execute real PostGIS ST_Contains spatial query across populations and health_facilities
        $insideFacilities = DB::select(
            "SELECT hf.name
             FROM health_facilities hf
             JOIN populations p ON ST_Contains(p.area, hf.location)
             WHERE p.kecamatan = ?",
            ['Kecamatan Spatial Uji']
        );

        $names = array_map(fn ($row) => $row->name, $insideFacilities);
        $this->assertSame(['RS Spatial Dalam Wilayah'], $names);

        // Execute PostGIS geodesic area measurement (ST_Area on geography > 0)
        $areaSqMeters = DB::scalar(
            "SELECT ST_Area(area::geography) FROM populations WHERE kecamatan = ?",
            ['Kecamatan Spatial Uji']
        );
        $this->assertGreaterThan(100_000_000, (float) $areaSqMeters);
    }

    public function test_disaster_crud_geojson_verification_rbac_and_postgres_statistics_work(): void
    {
        $adminHeaders = $this->headersForRole('admin', 'disaster-admin');
        $operatorHeaders = $this->headersForRole('operator', 'disaster-operator');
        $userHeaders = $this->headersForRole('user', 'disaster-user');

        $incidentRes = $this->postJson('/api/kebencanaan/incidents', [
            'disaster_type' => 'Banjir',
            'location_name' => 'Gampong Uji PostGIS',
            'regency' => 'Kota Banda Aceh',
            'district' => 'Syiah Kuala',
            'occurred_at' => '2026-11-20T09:30:00Z',
            'impact_level' => 'Tinggi',
            'affected_people' => 250,
            'casualties' => 0,
            'displaced_people' => 40,
            'damage_summary' => 'Genangan jalan utama',
            'source_name' => 'BPBD Uji',
            'location' => ['type' => 'Point', 'coordinates' => [95.36, 5.57]],
        ], $this->withAuthHeaders($operatorHeaders));

        $incidentRes
            ->assertCreated()
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.location.type', 'Point');

        $incidentId = (int) $incidentRes->json('data.id');

        $zoneRes = $this->postJson('/api/kebencanaan/zones', [
            'zone_name' => 'Zona Rawan Banjir Uji',
            'disaster_type' => 'Banjir',
            'susceptibility_level' => 'Tinggi',
            'regency' => 'Kota Banda Aceh',
            'district' => 'Syiah Kuala',
            'area_ha' => 125.5,
            'data_source' => 'BPBD Aceh',
            'boundary' => $this->validMultiPolygon(95.34, 5.55, 95.39, 5.60),
        ], $this->withAuthHeaders($operatorHeaders));

        $zoneRes
            ->assertCreated()
            ->assertJsonPath('data.is_ml_prediction', false)
            ->assertJsonPath('data.boundary.type', 'MultiPolygon');

        $zoneId = (int) $zoneRes->json('data.id');

        // Operator cannot verify or delete; Admin can verify and delete
        $this->patchJson("/api/kebencanaan/incidents/{$incidentId}/verification", [
            'verification_status' => 'verified',
        ], $this->withAuthHeaders($operatorHeaders))->assertForbidden();

        $this->patchJson("/api/kebencanaan/incidents/{$incidentId}/verification", [
            'verification_status' => 'verified',
        ], $this->withAuthHeaders($adminHeaders))
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified');

        $this->getJson('/api/kebencanaan/incidents/geojson', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonFragment(['location_name' => 'Gampong Uji PostGIS']);

        $this->getJson('/api/kebencanaan/zones/geojson', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonFragment(['zone_name' => 'Zona Rawan Banjir Uji']);

        // Exercises PostgreSQL native TO_CHAR + DATE_TRUNC + FILTER(WHERE ...) syntax
        $this->getJson('/api/kebencanaan/statistics?year=2026', $this->withAuthHeaders($userHeaders))
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.incidents.total', 1)
            ->assertJsonPath('data.zones.total', 1);

        $this->deleteJson("/api/kebencanaan/incidents/{$incidentId}", [], $this->withAuthHeaders($operatorHeaders))->assertForbidden();
        $this->deleteJson("/api/kebencanaan/incidents/{$incidentId}", [], $this->withAuthHeaders($adminHeaders))->assertOk();
        $this->deleteJson("/api/kebencanaan/zones/{$zoneId}", [], $this->withAuthHeaders($adminHeaders))->assertOk();

        $this->assertDatabaseMissing('disaster_incidents', ['id' => $incidentId]);
        $this->assertDatabaseMissing('disaster_zones', ['id' => $zoneId]);
    }
}
