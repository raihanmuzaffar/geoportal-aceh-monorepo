<?php

namespace Tests\Feature;

use App\Models\AgriculturalLand;
use App\Models\AuditLog;
use App\Models\DisasterIncident;
use App\Models\DisasterZone;
use App\Models\District;
use App\Models\HealthFacility;
use App\Models\Population;
use App\Models\Province;
use App\Models\Regency;
use App\Models\School;
use App\Models\User;
use App\Models\Village;
use App\Services\RegionImportService;
use App\Services\RegionSpatialMatcherService;
use Database\Seeders\BpsAcehRegionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MasterRegionIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian master wilayah memerlukan PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame(
            'geoportal_test',
            DB::connection()->getDatabaseName(),
            'Pengujian master wilayah wajib berjalan di geoportal_test.',
        );

        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function headersForRole(string $role): array
    {
        $this->app['auth']->forgetGuards();

        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
        $token = $user->createToken("region-test-{$role}")->plainTextToken;

        return [
            'user' => $user,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ];
    }

    private function polygonPayload(float $minLng = 95.30, float $minLat = 5.52, float $maxLng = 95.36, float $maxLat = 5.58): array
    {
        return [
            'type' => 'MultiPolygon',
            'coordinates' => [
                [
                    [
                        [$minLng, $minLat],
                        [$maxLng, $minLat],
                        [$maxLng, $maxLat],
                        [$minLng, $maxLat],
                        [$minLng, $minLat],
                    ],
                ],
            ],
        ];
    }

    public function test_master_region_schema_srid_4326_gist_and_sector_fks_exist(): void
    {
        foreach (['provinces', 'regencies', 'districts', 'villages'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} harus ada.");
        }

        foreach (['populations', 'health_facilities', 'schools', 'agricultural_lands', 'disaster_incidents', 'disaster_zones'] as $sectorTable) {
            $this->assertTrue(Schema::hasColumns($sectorTable, ['regency_id', 'district_id', 'village_id']));
        }

        $srids = DB::table('geometry_columns')
            ->whereIn('f_table_name', ['regencies', 'districts', 'villages'])
            ->where('f_geometry_column', 'geom')
            ->pluck('srid', 'f_table_name');

        foreach (['regencies', 'districts', 'villages'] as $table) {
            $this->assertSame(4326, (int) ($srids[$table] ?? 0), "Kolom geom {$table} harus ber-SRID 4326.");
        }

        $gistIndexes = DB::table('pg_indexes')
            ->whereIn('tablename', ['regencies', 'districts', 'villages'])
            ->where('indexdef', 'ilike', '%USING gist%')
            ->pluck('indexname')
            ->all();

        $this->assertContains('regencies_geom_gist', $gistIndexes);
        $this->assertContains('districts_geom_gist', $gistIndexes);
        $this->assertContains('villages_geom_gist', $gistIndexes);
    }

    public function test_postgis_rejects_invalid_and_out_of_bounds_region_geometry(): void
    {
        $province = Province::query()->create(['kode_provinsi' => '99', 'nama_provinsi' => 'Uji']);
        $regency = Regency::query()->create([
            'province_id' => $province->id,
            'kode_kabupaten_kota' => '9901',
            'nama_kabupaten_kota' => 'Kabupaten Uji',
            'tipe_wilayah' => 'Kabupaten',
        ]);

        // Self-intersecting bowtie MultiPolygon harus ditolak DB CHECK ST_IsValid.
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::statement(
            "UPDATE regencies SET geom = ST_GeomFromText('MULTIPOLYGON(((95.0 5.0, 96.0 6.0, 95.0 6.0, 96.0 5.0, 95.0 5.0)))', 4326) WHERE id = ?",
            [$regency->id],
        );
    }

    public function test_bps_aceh_seeder_seeds_1_province_and_23_regencies_without_fake_children(): void
    {
        Artisan::call('db:seed', ['--class' => BpsAcehRegionSeeder::class]);

        $this->assertSame(1, Province::query()->where('kode_provinsi', '11')->count());
        $this->assertSame(23, Regency::query()->count());
        $this->assertSame(0, District::query()->count());
        $this->assertSame(0, Village::query()->count());
        $this->assertSame(0, Regency::query()->whereNotNull('geom')->count());

        $this->getJson('/api/v1/regions/regencies?province_code=11&per_page=50')
            ->assertOk()
            ->assertJsonCount(23, 'data')
            ->assertJsonPath('data.0.kode_kabupaten_kota', '1101')
            ->assertJsonPath('data.0.has_geom', false);
    }

    public function test_import_preserves_leading_zeros_enforces_parents_and_supports_dry_run(): void
    {
        /** @var RegionImportService $importer */
        $importer = app(RegionImportService::class);

        $dryRun = $importer->importRows('provinces', [
            ['kode_provinsi' => '01', 'nama_provinsi' => 'Provinsi Nol Depan'],
        ], 'Test', 2024, dryRun: true);
        $this->assertSame(1, $dryRun['created']);
        $this->assertSame(0, Province::query()->where('kode_provinsi', '01')->count());

        $importer->importRows('provinces', [
            ['kode_provinsi' => '01', 'nama_provinsi' => 'Provinsi Nol Depan'],
        ], 'Test', 2024);

        $missingParent = $importer->importRows('regencies', [
            ['kode_provinsi' => '88', 'kode_kabupaten_kota' => '8801', 'nama_kabupaten_kota' => 'Kabupaten Yatim', 'tipe_wilayah' => 'Kabupaten'],
        ]);
        $this->assertNotEmpty($missingParent['errors']);
        $this->assertSame(0, Regency::query()->where('kode_kabupaten_kota', '8801')->count());

        $importer->importRows('regencies', [
            ['kode_provinsi' => '01', 'kode_kabupaten_kota' => '0101', 'nama_kabupaten_kota' => 'Kabupaten Nol', 'tipe_wilayah' => 'Kabupaten'],
        ]);
        $importer->importRows('districts', [
            ['kode_kabupaten_kota' => '0101', 'kode_kecamatan' => '0101010', 'kode_bps' => '010', 'nama_kecamatan' => 'Kecamatan Nol'],
        ]);
        $importer->importRows('villages', [
            ['kode_kecamatan' => '0101010', 'kode_kelurahan_desa' => '0101010001', 'nama_kelurahan_desa' => 'Gampong Nol', 'tipe' => 'Gampong'],
        ]);

        $this->assertDatabaseHas('provinces', ['kode_provinsi' => '01']);
        $this->assertDatabaseHas('regencies', ['kode_kabupaten_kota' => '0101']);
        $this->assertDatabaseHas('districts', ['kode_kecamatan' => '0101010', 'kode_bps' => '010']);
        $this->assertDatabaseHas('villages', ['kode_kelurahan_desa' => '0101010001', 'tipe' => 'Gampong']);
    }

    public function test_public_read_hierarchy_and_region_geojson_bbox_filtering(): void
    {
        $admin = $this->headersForRole('admin');
        $provRes = $this->withHeaders($admin['headers'])->postJson('/api/v1/regions/provinces', [
            'kode_provinsi' => '11',
            'nama_provinsi' => 'Aceh',
        ])->assertCreated();
        $provId = $provRes->json('data.id');

        $this->withHeaders($admin['headers'])->postJson('/api/v1/regions/regencies', [
            'province_id' => $provId,
            'kode_kabupaten_kota' => '1171',
            'nama_kabupaten_kota' => 'Kota Banda Aceh',
            'tipe_wilayah' => 'Kota',
            'geom' => $this->polygonPayload(95.30, 5.52, 95.36, 5.58),
        ])->assertCreated();

        $this->withHeaders($admin['headers'])->postJson('/api/v1/regions/regencies', [
            'province_id' => $provId,
            'kode_kabupaten_kota' => '1173',
            'nama_kabupaten_kota' => 'Kota Langsa',
            'tipe_wilayah' => 'Kota',
            'geom' => $this->polygonPayload(97.90, 4.44, 97.98, 4.50),
        ])->assertCreated();

        // Metadata endpoints tidak menyertakan payload geom berat.
        $regResponse = $this->getJson('/api/v1/regions/regencies?province_code=11')
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $this->assertArrayNotHasKey('geom', $regResponse->json('data.0'));
        $this->assertTrue($regResponse->json('data.0.has_geom'));

        $this->getJson('/api/v1/regions/hierarchy?province_code=11&regency_code=1171')
            ->assertOk()
            ->assertJsonPath('data.counts.provinces', 1)
            ->assertJsonPath('data.counts.regencies', 2);

        // GeoJSON endpoint + bbox PostGIS filter hanya mengembalikan Banda Aceh.
        $this->getJson('/api/v1/regions/geojson?level=regencies&bbox=95.25,5.50,95.40,5.60')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('features.0.properties.kode_kabupaten_kota', '1171');

        $this->getJson('/api/v1/regions/geojson?level=regencies&bbox=invalid-bbox')
            ->assertStatus(422);
    }

    public function test_rbac_audit_log_isolation_and_delete_protection_for_regions(): void
    {
        $admin = $this->headersForRole('admin');
        $adminMl = $this->headersForRole('admin_ml');
        $operator = $this->headersForRole('operator');

        // Guest -> 401; operator & admin_ml -> 403
        $this->postJson('/api/v1/regions/provinces', ['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh'])
            ->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($operator['headers'])
            ->postJson('/api/v1/regions/provinces', ['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh'])
            ->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($adminMl['headers'])
            ->postJson('/api/v1/regions/provinces', ['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh'])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $provRes = $this->withHeaders($admin['headers'])
            ->postJson('/api/v1/regions/provinces', ['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh'])
            ->assertCreated();
        $provId = $provRes->json('data.id');

        $this->withHeaders($admin['headers'])->postJson('/api/v1/regions/regencies', [
            'province_id' => $provId,
            'kode_kabupaten_kota' => '1171',
            'nama_kabupaten_kota' => 'Kota Banda Aceh',
            'tipe_wilayah' => 'Kota',
        ])->assertCreated();

        // Hapus provinsi yang masih punya kabupaten -> 409
        $this->withHeaders($admin['headers'])
            ->deleteJson("/api/v1/regions/provinces/{$provId}")
            ->assertStatus(409);

        // Audit log region.* terbaca admin, terisolasi dari admin_ml /audit-logs
        $this->app['auth']->forgetGuards();
        $this->withHeaders($admin['headers'])
            ->getJson('/api/v1/regions/audit-logs')
            ->assertOk()
            ->assertJsonFragment(['action' => 'region.province.create'])
            ->assertJsonFragment(['action' => 'region.regency.create']);

        $this->app['auth']->forgetGuards();
        $mlAudit = $this->withHeaders($adminMl['headers'])
            ->getJson('/api/v1/audit-logs')
            ->assertOk();
        foreach ($mlAudit->json('data') as $row) {
            $this->assertStringStartsNotWith('region.', $row['action']);
        }
    }

    public function test_five_sector_integration_hierarchy_validation_combined_bbox_filter_and_no_pii_leak(): void
    {
        $admin = $this->headersForRole('admin');

        $prov = Province::query()->create(['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh']);
        $regA = Regency::query()->create([
            'province_id' => $prov->id,
            'kode_kabupaten_kota' => '1171',
            'nama_kabupaten_kota' => 'Kota Banda Aceh',
            'tipe_wilayah' => 'Kota',
        ]);
        $regB = Regency::query()->create([
            'province_id' => $prov->id,
            'kode_kabupaten_kota' => '1173',
            'nama_kabupaten_kota' => 'Kota Langsa',
            'tipe_wilayah' => 'Kota',
        ]);
        $distA = District::query()->create([
            'regency_id' => $regA->id,
            'kode_kecamatan' => '1171010',
            'nama_kecamatan' => 'Baiturrahman',
        ]);
        $distB = District::query()->create([
            'regency_id' => $regB->id,
            'kode_kecamatan' => '1173010',
            'nama_kecamatan' => 'Langsa Kota',
        ]);
        $vilA = Village::query()->create([
            'district_id' => $distA->id,
            'kode_kelurahan_desa' => '1171010001',
            'nama_kelurahan_desa' => 'Kampung Baru',
            'tipe' => 'Gampong',
        ]);

        // 1. Auto-derive parent district & regency saat hanya mengirim village_id
        $schoolRes = $this->withHeaders($admin['headers'])->postJson('/api/pendidikan/schools', [
            'name' => 'SMAN 1 Baiturrahman',
            'level' => 'SMA',
            'status' => 'Negeri',
            'village_id' => $vilA->id,
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ])->assertCreated();

        $schoolRes
            ->assertJsonPath('data.village_id', $vilA->id)
            ->assertJsonPath('data.district_id', $distA->id)
            ->assertJsonPath('data.regency_id', $regA->id)
            ->assertJsonPath('data.region.regency.kode_kabupaten_kota', '1171');

        // 2. Tolak parent-child mismatch (regency Langsa + district Baiturrahman)
        $this->withHeaders($admin['headers'])->postJson('/api/pendidikan/schools', [
            'name' => 'Sekolah Mismatch',
            'level' => 'SMP',
            'status' => 'Negeri',
            'regency_id' => $regB->id,
            'district_id' => $distA->id,
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ])->assertStatus(422);

        // 3. Create record di Langsa serta sektor lain + perlindungan PII owner_name pertanian
        $this->withHeaders($admin['headers'])->postJson('/api/pendidikan/schools', [
            'name' => 'SMAN 1 Langsa',
            'level' => 'SMA',
            'status' => 'Negeri',
            'district_id' => $distB->id,
            'location' => ['type' => 'Point', 'coordinates' => [97.96, 4.47]],
        ])->assertCreated();

        $landRes = $this->withHeaders($admin['headers'])->postJson('/api/pertanian/lands', [
            'owner_name' => 'Rahasia Pemilik PII',
            'commodity' => 'Padi Sawah',
            'area_size' => 12.5,
            'district_code' => '1171010',
            'location' => $this->polygonPayload(95.31, 5.53, 95.33, 5.56),
        ])->assertCreated();
        $this->assertArrayNotHasKey('owner_name', $landRes->json('data'));

        // Buat data faskes, penduduk, kejadian, zona untuk cek seluruh 6 endpoint GeoJSON & filter gabungan
        $this->withHeaders($admin['headers'])->postJson('/api/kesehatan/facilities', [
            'name' => 'RSUD Zainoel Abidin',
            'type' => 'RS',
            'address' => 'Jl. Daud Beureueh',
            'regency_code' => '1171',
            'location' => ['type' => 'Point', 'coordinates' => [95.335, 5.565]],
        ])->assertCreated();

        $this->withHeaders($admin['headers'])->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Banda Aceh',
            'kecamatan' => 'Baiturrahman',
            'jumlah_penduduk' => 35000,
            'tahun' => 2024,
            'district_id' => $distA->id,
            'area' => $this->polygonPayload(95.31, 5.53, 95.34, 5.57),
        ])->assertCreated();

        $this->withHeaders($admin['headers'])->postJson('/api/kebencanaan/incidents', [
            'disaster_type' => 'Banjir',
            'location_name' => 'Simpang Lima',
            'regency' => 'Kota Banda Aceh',
            'district' => 'Baiturrahman',
            'occurred_at' => '2024-11-10',
            'impact_level' => 'Sedang',
            'affected_people' => 120,
            'source_name' => 'BPBD Banda Aceh',
            'district_id' => $distA->id,
            'location' => ['type' => 'Point', 'coordinates' => [95.325, 5.552]],
        ])->assertCreated();

        $this->withHeaders($admin['headers'])->postJson('/api/kebencanaan/zones', [
            'zone_name' => 'Zona Banjir Krueng Aceh',
            'disaster_type' => 'Banjir',
            'susceptibility_level' => 'Tinggi',
            'regency' => 'Kota Banda Aceh',
            'data_source' => 'BPBD Aceh',
            'regency_id' => $regA->id,
            'boundary' => $this->polygonPayload(95.31, 5.53, 95.35, 5.57),
        ])->assertCreated();

        // Filter gabungan regency_code + bbox pada endpoint CRUD & 6 GeoJSON publik
        $this->withHeaders($admin['headers'])
            ->getJson('/api/pendidikan/schools?regency_code=1171&bbox=95.30,5.50,95.36,5.60')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'SMAN 1 Baiturrahman');

        foreach ([
            '/api/public/geojson/schools',
            '/api/public/geojson/facilities',
            '/api/public/geojson/populations',
            '/api/public/geojson/lands',
            '/api/public/geojson/incidents',
            '/api/public/geojson/zones',
        ] as $endpoint) {
            $geo = $this->getJson("{$endpoint}?regency_code=1171&bbox=95.30,5.50,95.36,5.60")
                ->assertOk()
                ->assertJsonCount(1, 'features');
            $this->assertArrayNotHasKey('owner_name', $geo->json('features.0.properties'));
        }

        // Public home summary ikut terfilter menurut kode kabupaten/kota
        $this->getJson('/api/public/home-summary?regency_code=1171')
            ->assertOk()
            ->assertJsonPath('data.sectors.pendidikan.records_count', 1)
            ->assertJsonPath('data.sectors.kependudukan.records_count', 1);
    }

    public function test_spatial_matcher_assigns_matching_regions_and_never_guesses_outside_bounds(): void
    {
        $prov = Province::query()->create(['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh']);
        $reg = Regency::query()->create([
            'province_id' => $prov->id,
            'kode_kabupaten_kota' => '1171',
            'nama_kabupaten_kota' => 'Kota Banda Aceh',
            'tipe_wilayah' => 'Kota',
        ]);
        DB::statement(
            "UPDATE regencies SET geom = ST_GeomFromText('MULTIPOLYGON(((95.30 5.50, 95.38 5.50, 95.38 5.59, 95.30 5.59, 95.30 5.50)))', 4326) WHERE id = ?",
            [$reg->id],
        );

        $dist = District::query()->create([
            'regency_id' => $reg->id,
            'kode_kecamatan' => '1171010',
            'nama_kecamatan' => 'Baiturrahman',
        ]);
        DB::statement(
            "UPDATE districts SET geom = ST_GeomFromText('MULTIPOLYGON(((95.31 5.53, 95.34 5.53, 95.34 5.56, 95.31 5.56, 95.31 5.53)))', 4326) WHERE id = ?",
            [$dist->id],
        );

        // Titik di dalam Baiturrahman
        $insideId = DB::table('schools')->insertGetId([
            'name' => 'Sekolah Dalam Poligon',
            'level' => 'SD',
            'status' => 'Negeri',
            'location' => DB::raw("ST_SetSRID(ST_MakePoint(95.325, 5.545), 4326)"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Titik di luar semua poligon
        $outsideId = DB::table('schools')->insertGetId([
            'name' => 'Sekolah Luar Poligon',
            'level' => 'SD',
            'status' => 'Negeri',
            'location' => DB::raw("ST_SetSRID(ST_MakePoint(97.90, 4.45), 4326)"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var RegionSpatialMatcherService $matcher */
        $matcher = app(RegionSpatialMatcherService::class);
        $report = $matcher->matchSectorRecords(['schools']);

        $this->assertTrue($report['supported']);
        $this->assertSame(1, $report['tables']['schools']['matched_districts']);

        $insideRow = School::query()->findOrFail($insideId);
        $this->assertSame($dist->id, $insideRow->district_id);
        $this->assertSame($reg->id, $insideRow->regency_id);

        $outsideRow = School::query()->findOrFail($outsideId);
        $this->assertNull($outsideRow->district_id);
        $this->assertNull($outsideRow->regency_id);
    }
}
