<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DisasterZone;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use Clickbar\Magellan\Data\Geometries\LineString;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Point;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RemediationContractsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian kontrak PostgreSQL/PostGIS memerlukan koneksi pgsql.');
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

    private function headersForRole(string $role, string $tokenName = 'remediation-test'): array
    {
        $this->app['auth']->forgetGuards();

        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
        $token = $user->createToken($tokenName)->plainTextToken;

        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    private function withAuthHeaders(array $headers): array
    {
        $this->app['auth']->forgetGuards();

        return $headers;
    }

    private function multiPolygonGeoJson(float $minLng, float $minLat, float $maxLng, float $maxLat): array
    {
        return [
            'type' => 'MultiPolygon',
            'coordinates' => [[[[$minLng, $minLat], [$maxLng, $minLat], [$maxLng, $maxLat], [$minLng, $maxLat], [$minLng, $minLat]]]],
        ];
    }

    public function test_out_of_range_multipolygon_coordinates_are_rejected_across_sectors(): void
    {
        $adminHeaders = $this->headersForRole('admin');
        $invalidBox = $this->multiPolygonGeoJson(250.0, 5.2, 250.1, 5.3);

        $this->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Banda Aceh',
            'kecamatan' => 'Koordinat Invalid',
            'jumlah_penduduk' => 1000,
            'tahun' => 2026,
            'area' => $invalidBox,
        ], $this->withAuthHeaders($adminHeaders))->assertStatus(422);

        $this->postJson('/api/pertanian/lands', [
            'owner_name' => 'Petani Uji',
            'commodity' => 'Padi',
            'area_size' => 12.5,
            'location' => $invalidBox,
        ], $this->withAuthHeaders($adminHeaders))->assertStatus(422);

        $this->postJson('/api/kebencanaan/zones', [
            'zone_name' => 'Zona Invalid',
            'disaster_type' => 'Banjir',
            'susceptibility_level' => 'Tinggi',
            'regency' => 'Kota Banda Aceh',
            'data_source' => 'BPBD',
            'boundary' => $invalidBox,
        ], $this->withAuthHeaders($adminHeaders))->assertStatus(422);
    }

    public function test_postgres_spatial_bounds_and_user_role_check_constraints_are_enforced(): void
    {
        foreach (['admin', 'admin_ml', 'operator', 'analis', 'user'] as $allowedRole) {
            $id = DB::table('users')->insertGetId([
                'name' => "Role {$allowedRole}",
                'email' => "role-{$allowedRole}-" . uniqid() . '@example.com',
                'password' => bcrypt('Secret123!'),
                'role' => $allowedRole,
            ]);
            $this->assertGreaterThan(0, $id);
        }

        $this->expectException(QueryException::class);

        DB::table('users')->insert([
            'name' => 'Invalid Role User',
            'email' => 'invalid-role-' . uniqid() . '@example.com',
            'password' => bcrypt('Secret123!'),
            'role' => 'superadmin',
        ]);
    }

    public function test_postgres_spatial_bounds_db_check_rejects_out_of_range_multipolygon_vertex(): void
    {
        $this->expectException(QueryException::class);

        // Second polygon has a single vertex with longitude 185.5 (> 180)
        DB::statement(
            "INSERT INTO populations (wilayah, kecamatan, jumlah_penduduk, tahun, area, created_at, updated_at)
             VALUES ('Aceh', 'Kec. Vertex Invalid', 100, 2026,
             ST_GeomFromText('MULTIPOLYGON(((95.30 5.50, 95.35 5.50, 95.35 5.55, 95.30 5.55, 95.30 5.50)),((95.40 5.50, 185.50 5.50, 95.45 5.55, 95.40 5.55, 95.40 5.50)))', 4326),
             NOW(), NOW())"
        );
    }

    public function test_postgres_disaster_incident_bounds_db_check_rejects_invalid_point(): void
    {
        $this->expectException(QueryException::class);

        DB::statement(
            "INSERT INTO disaster_incidents (disaster_type, location_name, regency, occurred_at, impact_level, source_name, location, created_at, updated_at)
             VALUES ('Banjir', 'Lokasi Invalid', 'Kota Banda Aceh', NOW(), 'Rendah', 'BPBD',
             ST_GeomFromText('POINT(95.32 95.0)', 4326), NOW(), NOW())"
        );
    }

    public function test_restoring_soft_deleted_dataset_with_active_duplicate_checksum_is_rejected(): void
    {
        Storage::fake('local');

        $adminMlHeaders = $this->headersForRole('admin_ml', 'restore-ml');
        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            . "1101,Simeulue,98633,48,1.56\n";

        $first = $this->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Restore Test 1',
            'file' => UploadedFile::fake()->createWithContent('restore1.csv', $csv),
        ], $this->withAuthHeaders($adminMlHeaders))->assertCreated();

        $firstId = (int) $first->json('data.dataset.id');
        Dataset::query()->findOrFail($firstId)->delete();

        $this->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Restore Test 2 Active',
            'file' => UploadedFile::fake()->createWithContent('restore2.csv', $csv),
        ], $this->withAuthHeaders($adminMlHeaders))->assertCreated();

        $this->expectException(QueryException::class);
        Dataset::withTrashed()->findOrFail($firstId)->restore();
    }

    public function test_populations_luas_km2_zero_bbox_filter_and_filters_work(): void
    {
        $adminHeaders = $this->headersForRole('admin');

        $this->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Banda Aceh',
            'kecamatan' => 'Luas Nol Uji',
            'jumlah_penduduk' => 1000,
            'luas_km2' => 0,
            'tahun' => 2026,
            'area' => $this->multiPolygonGeoJson(95.30, 5.52, 95.34, 5.56),
        ], $this->withAuthHeaders($adminHeaders))->assertStatus(422);

        $this->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Banda Aceh',
            'kecamatan' => 'Kec. Dalam Bbox',
            'jumlah_penduduk' => 12000,
            'luas_km2' => 8.5,
            'tahun' => 2026,
            'area' => $this->multiPolygonGeoJson(95.30, 5.52, 95.34, 5.56),
        ], $this->withAuthHeaders($adminHeaders))->assertCreated();

        $this->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Langsa',
            'kecamatan' => 'Kec. Luar Bbox',
            'jumlah_penduduk' => 9000,
            'luas_km2' => 10.0,
            'tahun' => 2025,
            'area' => $this->multiPolygonGeoJson(97.90, 4.42, 97.95, 4.48),
        ], $this->withAuthHeaders($adminHeaders))->assertCreated();

        $this->getJson('/api/kependudukan/populations?tahun=2026&kecamatan=Dalam', $this->withAuthHeaders($adminHeaders))
            ->assertOk()
            ->assertJsonFragment(['kecamatan' => 'Kec. Dalam Bbox'])
            ->assertJsonMissing(['kecamatan' => 'Kec. Luar Bbox']);

        $this->getJson('/api/public/geojson/populations?bbox=95.25,5.48,95.40,5.60')
            ->assertOk()
            ->assertJsonFragment(['kecamatan' => 'Kec. Dalam Bbox'])
            ->assertJsonMissing(['kecamatan' => 'Kec. Luar Bbox']);
    }

    public function test_public_geojson_endpoints_work_without_auth_and_hide_agricultural_owner_name(): void
    {
        $adminHeaders = $this->headersForRole('admin');

        $this->postJson('/api/pertanian/lands', [
            'owner_name' => 'Rahasia Pemilik Lahan',
            'commodity' => 'Kopi Arabika',
            'area_size' => 25.0,
            'location' => $this->multiPolygonGeoJson(96.80, 4.60, 96.85, 4.65),
        ], $this->withAuthHeaders($adminHeaders))->assertCreated();

        $res = $this->getJson('/api/public/geojson/lands')
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonFragment(['commodity' => 'Kopi Arabika']);

        $this->assertStringNotContainsString('Rahasia Pemilik Lahan', $res->getContent());

        foreach (['schools', 'facilities', 'populations', 'incidents', 'zones'] as $layer) {
            $this->getJson("/api/public/geojson/{$layer}")
                ->assertOk()
                ->assertJsonPath('type', 'FeatureCollection');
        }
    }

    public function test_ml_generated_disaster_zones_cannot_be_edited_or_deleted_via_crud(): void
    {
        $adminHeaders = $this->headersForRole('admin');

        $ring = LineString::make([
            Point::makeGeodetic(5.52, 95.30),
            Point::makeGeodetic(5.52, 95.34),
            Point::makeGeodetic(5.56, 95.34),
            Point::makeGeodetic(5.56, 95.30),
            Point::makeGeodetic(5.52, 95.30),
        ]);
        $zone = DisasterZone::create([
            'zone_name' => 'Zona Prediksi ML Terkunci',
            'disaster_type' => 'Banjir',
            'susceptibility_level' => 'Tinggi',
            'regency' => 'Kota Banda Aceh',
            'data_source' => 'ML ST-DBSCAN',
            'is_ml_prediction' => true,
            'prediction_date' => now()->toDateString(),
            'ml_metadata' => ['algorithm' => 'st_dbscan', 'version' => '1.0.0'],
            'boundary' => MultiPolygon::make([Polygon::make([$ring])]),
        ]);

        $this->putJson("/api/kebencanaan/zones/{$zone->id}", [
            'zone_name' => 'Coba Ubah',
        ], $this->withAuthHeaders($adminHeaders))
            ->assertStatus(422)
            ->assertJsonPath('code', 'ML_PREDICTION_ZONE_IMMUTABLE');

        $this->deleteJson("/api/kebencanaan/zones/{$zone->id}", [], $this->withAuthHeaders($adminHeaders))
            ->assertStatus(422)
            ->assertJsonPath('code', 'ML_PREDICTION_ZONE_IMMUTABLE');
    }

    public function test_location_crud_and_pagination_meta_work(): void
    {
        $operatorHeaders = $this->headersForRole('operator');
        $adminHeaders = $this->headersForRole('admin');

        $createRes = $this->postJson('/api/locations', [
            'name' => 'Titik Posko Uji',
            'description' => 'Deskripsi posko',
            'latitude' => 5.5483,
            'longitude' => 95.3238,
        ], $this->withAuthHeaders($operatorHeaders))->assertCreated();

        $locationId = (int) $createRes->json('data.id');

        $this->getJson('/api/locations?per_page=10', $this->withAuthHeaders($operatorHeaders))
            ->assertOk()
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonFragment(['name' => 'Titik Posko Uji']);

        $this->getJson("/api/locations/{$locationId}", $this->withAuthHeaders($operatorHeaders))
            ->assertOk()
            ->assertJsonPath('data.id', $locationId);

        $this->putJson("/api/locations/{$locationId}", [
            'name' => 'Titik Posko Diperbarui',
        ], $this->withAuthHeaders($operatorHeaders))
            ->assertOk()
            ->assertJsonPath('data.name', 'Titik Posko Diperbarui');

        $this->deleteJson("/api/locations/{$locationId}", [], $this->withAuthHeaders($operatorHeaders))->assertForbidden();
        $this->deleteJson("/api/locations/{$locationId}", [], $this->withAuthHeaders($adminHeaders))->assertOk();
    }

    public function test_users_audit_logs_accessible_only_to_admin_and_unknown_ml_target_returns_null(): void
    {
        $adminHeaders = $this->headersForRole('admin');
        $adminMlHeaders = $this->headersForRole('admin_ml');

        $this->getJson('/api/v1/users/audit-logs', $this->withAuthHeaders($adminHeaders))
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->getJson('/api/v1/users/audit-logs', $this->withAuthHeaders($adminMlHeaders))
            ->assertForbidden();

        $this->getJson('/api/v1/ml/results?target=non_existent_target_xyz')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_soft_deleted_dataset_allows_reupload_with_same_checksum_and_maker_checker_blocks_self_approval(): void
    {
        Storage::fake('local');

        $adminMlHeaders = $this->headersForRole('admin_ml', 'remediation-ml');
        $csv = "kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen\n"
            . "1101,Simeulue,98633,48,1.56\n";

        $firstUpload = $this->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Duplikat Checksum 1',
            'file' => UploadedFile::fake()->createWithContent('same.csv', $csv),
        ], $this->withAuthHeaders($adminMlHeaders))->assertCreated();

        $datasetId = (int) $firstUpload->json('data.dataset.id');

        $this->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Duplikat Aktif',
            'file' => UploadedFile::fake()->createWithContent('same.csv', $csv),
        ], $this->withAuthHeaders($adminMlHeaders))->assertStatus(422);

        Dataset::query()->findOrFail($datasetId)->delete();

        $this->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'title' => 'Dataset Duplikat Setelah Soft Delete',
            'file' => UploadedFile::fake()->createWithContent('same.csv', $csv),
        ], $this->withAuthHeaders($adminMlHeaders))->assertCreated();

        Config::set('services.ml.enforce_maker_checker', true);
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('sector_id', $sector->id)->where('slug', 'population_cluster')->firstOrFail();

        $model = MlModel::query()->create([
            'sector' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'name' => 'Maker Checker Test Model',
            'target' => 'population_cluster',
            'status' => 'active',
        ]);

        $version = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => '9.9.9-mc',
            'artifact_path' => 'artifacts/kependudukan/candidates/mc.joblib',
            'checksum' => str_repeat('c', 64),
            'framework' => 'scikit-learn',
            'status' => 'candidate',
            'is_active' => false,
        ]);

        $reqRes = $this->postJson("/api/v1/ml/model-versions/{$version->id}/activate", [
            'reason' => 'Uji maker checker',
        ], $this->withAuthHeaders($adminMlHeaders))->assertStatus(202);

        $approvalId = (int) $reqRes->json('data.id');

        $this->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve", [], $this->withAuthHeaders($adminMlHeaders))
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');
    }

    public function test_student_distribution_cluster_prediction_requires_kode_wilayah(): void
    {
        Storage::fake('local');
        $adminMlHeaders = $this->headersForRole('admin_ml', 'remediation-edu-ml');

        $eduCsv = "kode_wilayah,nama_wilayah,jumlah_murid_sd,jumlah_murid_smp,jumlah_murid_sma\n"
            . "1101,Simeulue,9563,3995,3808\n"
            . "1102,Aceh Singkil,17005,7063,3756\n";

        $upload = $this->post('/api/v1/datasets/upload', [
            'category' => 'pendidikan',
            'title' => 'Dataset Pendidikan Validasi Kode Wilayah',
            'file' => UploadedFile::fake()->createWithContent('edu.csv', $eduCsv),
        ], $this->withAuthHeaders($adminMlHeaders))->assertCreated();

        $versionId = (int) $upload->json('data.version.id');

        $this->postJson('/api/v1/ml/predictions', [
            'sector' => 'pendidikan',
            'target' => 'student_distribution_cluster',
            'dataset_version_id' => $versionId,
            'rows' => [
                [
                    'jumlah_murid_sd' => 1000,
                    'jumlah_murid_smp' => 500,
                    'jumlah_murid_sma' => 400,
                ],
            ],
        ], $this->withAuthHeaders($adminMlHeaders))->assertStatus(422);
    }
}
