<?php

namespace Tests\Feature;

use App\Models\AgriculturalLand;
use App\Models\AuditLog;
use App\Models\DisasterZone;
use App\Models\HealthFacility;
use App\Models\Population;
use App\Models\School;
use App\Models\User;
use Clickbar\Magellan\Data\Geometries\LineString;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Point;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StabilizationSecurityHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian stabilisasi & keamanan memerlukan PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame(
            'geoportal_test',
            DB::connection()->getDatabaseName(),
            'Pengujian stabilisasi wajib terisolasi pada geoportal_test.',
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

    private function headersForRole(string $role, string $prefix = 'stab'): array
    {
        $this->app['auth']->forgetGuards();

        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
        $token = $user->createToken("{$prefix}-{$role}")->plainTextToken;

        return [
            'user' => $user,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ];
    }

    private function withAuthHeaders(array $headers): array
    {
        $this->app['auth']->forgetGuards();

        return $headers;
    }

    private function multiPolygon(float $minLng = 95.30, float $minLat = 5.50, float $maxLng = 95.35, float $maxLat = 5.55): array
    {
        return [
            'type' => 'MultiPolygon',
            'coordinates' => [[[[$minLng, $minLat], [$maxLng, $minLat], [$maxLng, $maxLat], [$minLng, $maxLat], [$minLng, $minLat]]]],
        ];
    }

    public function test_migration_000003_index_is_active_and_idempotent_on_geoportal_test(): void
    {
        $hasRegularIdx = DB::scalar(
            "SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'ml_model_versions' AND indexname = 'ml_model_versions_model_checksum_idx')"
        );
        $hasOldUnique = DB::scalar(
            "SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ml_model_versions_ml_model_id_checksum_unique' AND conrelid = 'ml_model_versions'::regclass)"
        );
        $hasVersionUnique = DB::scalar(
            "SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ml_model_versions_ml_model_id_version_unique' AND conrelid = 'ml_model_versions'::regclass)"
        );

        $this->assertTrue((bool) $hasRegularIdx);
        $this->assertFalse((bool) $hasOldUnique);
        $this->assertTrue((bool) $hasVersionUnique);

        // Calling up() idempotently inside transaction must not error
        $migration = require database_path('migrations/2026_12_04_000003_allow_reproducible_model_checksums_on_ml_model_versions.php');
        $migration->up();
        $this->assertTrue(true);
    }

    public function test_five_sector_crud_and_verify_record_audit_logs_without_pii_or_false_entries(): void
    {
        $adminAuth = $this->headersForRole('admin', 'audit-admin');
        $operatorAuth = $this->headersForRole('operator', 'audit-op');
        $userAuth = $this->headersForRole('user', 'audit-user');
        $admin = $adminAuth['user'];
        $operator = $operatorAuth['user'];

        $beforeCount = AuditLog::query()->count();

        // Failed validation (422) & forbidden write (403) must NOT produce any audit logs
        $this->postJson('/api/pendidikan/schools', [
            'name' => 'Invalid',
            'level' => 'INVALID',
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertStatus(422);

        $this->postJson('/api/pendidikan/schools', [
            'name' => 'Unauthorized',
            'level' => 'SMA',
            'status' => 'Negeri',
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ], $this->withAuthHeaders($userAuth['headers']))->assertForbidden();

        $this->assertSame($beforeCount, AuditLog::query()->count());

        // 1. Kependudukan (create -> update -> delete)
        $popRes = $this->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Banda Aceh',
            'kecamatan' => 'Baiturrahman',
            'jumlah_penduduk' => 35000,
            'tahun' => 2026,
            'area' => $this->multiPolygon(),
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertCreated();
        $popId = (int) $popRes->json('data.id');

        $this->putJson("/api/kependudukan/populations/{$popId}", [
            'jumlah_penduduk' => 36000,
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertOk();

        $this->deleteJson("/api/kependudukan/populations/{$popId}", [], $this->withAuthHeaders($adminAuth['headers']))->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $operator->id,
            'action' => 'sector.kependudukan.create',
            'auditable_type' => Population::class,
            'auditable_id' => $popId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $operator->id,
            'action' => 'sector.kependudukan.update',
            'auditable_type' => Population::class,
            'auditable_id' => $popId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'sector.kependudukan.delete',
            'auditable_type' => Population::class,
            'auditable_id' => $popId,
        ]);

        // 2. Kesehatan (create -> update -> delete)
        $facRes = $this->postJson('/api/kesehatan/facilities', [
            'name' => 'RSUD Uji Audit',
            'type' => 'RS',
            'address' => 'Jl. Banda Aceh No. 1',
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertCreated();
        $facId = (int) $facRes->json('data.id');
        $this->putJson("/api/kesehatan/facilities/{$facId}", ['type' => 'Puskesmas'], $this->withAuthHeaders($operatorAuth['headers']))->assertOk();
        $this->deleteJson("/api/kesehatan/facilities/{$facId}", [], $this->withAuthHeaders($adminAuth['headers']))->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.kesehatan.create',
            'auditable_type' => HealthFacility::class,
            'auditable_id' => $facId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.kesehatan.delete',
            'auditable_type' => HealthFacility::class,
            'auditable_id' => $facId,
        ]);

        // 3. Pendidikan (create -> update -> delete)
        $schRes = $this->postJson('/api/pendidikan/schools', [
            'name' => 'SMAN 2 Uji Audit',
            'level' => 'SMA',
            'status' => 'Negeri',
            'location' => ['type' => 'Point', 'coordinates' => [95.33, 5.54]],
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertCreated();
        $schId = (int) $schRes->json('data.id');
        $this->patchJson("/api/pendidikan/schools/{$schId}", ['status' => 'Swasta'], $this->withAuthHeaders($operatorAuth['headers']))->assertOk();
        $this->deleteJson("/api/pendidikan/schools/{$schId}", [], $this->withAuthHeaders($adminAuth['headers']))->assertNoContent();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.pendidikan.create',
            'auditable_type' => School::class,
            'auditable_id' => $schId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.pendidikan.update',
            'auditable_type' => School::class,
            'auditable_id' => $schId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.pendidikan.delete',
            'auditable_type' => School::class,
            'auditable_id' => $schId,
        ]);

        // 4. Pertanian (create -> update -> delete) MUST redact owner_name PII in audit_logs
        $secretOwner = 'Petani Rahasia PII 991';
        $landRes = $this->postJson('/api/pertanian/lands', [
            'owner_name' => $secretOwner,
            'commodity' => 'Padi Organik',
            'area_size' => 12.5,
            'location' => $this->multiPolygon(96.7, 4.5, 96.75, 4.55),
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertCreated();
        $landId = (int) $landRes->json('data.id');
        $this->patchJson("/api/pertanian/lands/{$landId}", ['owner_name' => 'Pemilik Baru PII 992'], $this->withAuthHeaders($operatorAuth['headers']))->assertOk();
        $this->deleteJson("/api/pertanian/lands/{$landId}", [], $this->withAuthHeaders($adminAuth['headers']))->assertNoContent();

        $landLogs = AuditLog::query()
            ->where('auditable_type', AgriculturalLand::class)
            ->where('auditable_id', $landId)
            ->get();
        $this->assertCount(3, $landLogs);
        $serialized = $landLogs->toJson();
        $this->assertStringNotContainsString($secretOwner, $serialized);
        $this->assertStringNotContainsString('Pemilik Baru PII 992', $serialized);
        $this->assertStringContainsString('[REDACTED]', $serialized);

        // 5. Kebencanaan (Incident create + verify + delete; Zone create + ML zone immutable guard does NOT log)
        $incRes = $this->postJson('/api/kebencanaan/incidents', [
            'disaster_type' => 'Banjir',
            'location_name' => 'Gampong Uji',
            'regency' => 'Kota Banda Aceh',
            'occurred_at' => '2026-12-01T10:00:00Z',
            'impact_level' => 'Sedang',
            'source_name' => 'BPBD Aceh',
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertCreated();
        $incId = (int) $incRes->json('data.id');

        $this->patchJson("/api/kebencanaan/incidents/{$incId}/verification", [
            'verification_status' => 'verified',
        ], $this->withAuthHeaders($adminAuth['headers']))->assertOk();
        $this->deleteJson("/api/kebencanaan/incidents/{$incId}", [], $this->withAuthHeaders($adminAuth['headers']))->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.kebencanaan.verify',
            'auditable_id' => $incId,
        ]);

        // Blocked ML zone mutation must NOT create a fake audit log
        $ring = LineString::make([
            Point::makeGeodetic(5.52, 95.30),
            Point::makeGeodetic(5.52, 95.34),
            Point::makeGeodetic(5.56, 95.34),
            Point::makeGeodetic(5.56, 95.30),
            Point::makeGeodetic(5.52, 95.30),
        ]);
        $mlZone = DisasterZone::create([
            'zone_name' => 'Zona ML Locked',
            'disaster_type' => 'Banjir',
            'susceptibility_level' => 'Tinggi',
            'regency' => 'Kota Banda Aceh',
            'data_source' => 'ML',
            'is_ml_prediction' => true,
            'prediction_date' => now()->toDateString(),
            'ml_metadata' => ['algorithm' => 'st_dbscan'],
            'boundary' => MultiPolygon::make([Polygon::make([$ring])]),
        ]);
        $this->putJson("/api/kebencanaan/zones/{$mlZone->id}", ['zone_name' => 'Blocked'], $this->withAuthHeaders($adminAuth['headers']))->assertStatus(422);
        $this->assertDatabaseMissing('audit_logs', [
            'auditable_type' => DisasterZone::class,
            'auditable_id' => $mlZone->id,
        ]);
    }

    public function test_audit_log_rbac_isolates_ml_logs_from_user_pii_and_sector_logs(): void
    {
        $adminAuth = $this->headersForRole('admin', 'rbac-admin');
        $adminMlAuth = $this->headersForRole('admin_ml', 'rbac-ml');
        $operatorAuth = $this->headersForRole('operator', 'rbac-op');
        $analisAuth = $this->headersForRole('analis', 'rbac-an');
        $userAuth = $this->headersForRole('user', 'rbac-usr');

        AuditLog::query()->create([
            'actor_id' => $adminAuth['user']->id,
            'action' => 'user.role_change',
            'auditable_type' => User::class,
            'auditable_id' => $userAuth['user']->id,
            'changes' => ['role' => 'operator'],
        ]);
        AuditLog::query()->create([
            'actor_id' => $adminMlAuth['user']->id,
            'action' => 'training.request',
            'auditable_type' => 'App\Models\MlTrainingRequest',
            'auditable_id' => 999,
            'changes' => ['status' => 'pending'],
        ]);
        AuditLog::query()->create([
            'actor_id' => $operatorAuth['user']->id,
            'action' => 'sector.pendidikan.create',
            'auditable_type' => School::class,
            'auditable_id' => 888,
            'changes' => ['sector' => 'pendidikan', 'operation' => 'create'],
        ]);

        // Admin ML: sees ONLY ML/dataset logs, NEVER user.* or sector.* logs, and actor omits email
        $mlLogs = $this->getJson('/api/v1/audit-logs', $this->withAuthHeaders($adminMlAuth['headers']))
            ->assertOk()
            ->assertJsonFragment(['action' => 'training.request'])
            ->assertJsonMissing(['action' => 'user.role_change'])
            ->assertJsonMissing(['action' => 'sector.pendidikan.create']);
        $this->assertStringNotContainsString($adminMlAuth['user']->email, $mlLogs->getContent());

        // Admin ML cannot read user audit logs or sector audit logs
        $this->getJson('/api/v1/users/audit-logs', $this->withAuthHeaders($adminMlAuth['headers']))->assertForbidden();
        $this->getJson('/api/v1/sector-audit-logs', $this->withAuthHeaders($adminMlAuth['headers']))->assertForbidden();

        // Admin: reads user & sector audit logs, denied ML audit logs
        $this->getJson('/api/v1/users/audit-logs', $this->withAuthHeaders($adminAuth['headers']))
            ->assertOk()
            ->assertJsonFragment(['action' => 'user.role_change']);
        $this->getJson('/api/v1/sector-audit-logs?sector=pendidikan', $this->withAuthHeaders($adminAuth['headers']))
            ->assertOk()
            ->assertJsonFragment(['action' => 'sector.pendidikan.create'])
            ->assertJsonMissing(['action' => 'training.request']);
        $this->getJson('/api/v1/audit-logs', $this->withAuthHeaders($adminAuth['headers']))->assertForbidden();

        // Operator, Analis, User cannot read any audit logs; Guest gets 401
        foreach ([$operatorAuth, $analisAuth, $userAuth] as $other) {
            $this->getJson('/api/v1/audit-logs', $this->withAuthHeaders($other['headers']))->assertForbidden();
            $this->getJson('/api/v1/users/audit-logs', $this->withAuthHeaders($other['headers']))->assertForbidden();
            $this->getJson('/api/v1/sector-audit-logs', $this->withAuthHeaders($other['headers']))->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/sector-audit-logs')->assertUnauthorized();

        // Audit logs cannot be mutated/deleted by any user via API
        $this->postJson('/api/v1/audit-logs', ['action' => 'fake'], $this->withAuthHeaders($adminMlAuth['headers']))->assertMethodNotAllowed();
        $this->deleteJson('/api/v1/sector-audit-logs', [], $this->withAuthHeaders($adminAuth['headers']))->assertMethodNotAllowed();
    }

    public function test_schools_and_lands_private_endpoints_require_auth_while_six_public_geojson_remain_accessible(): void
    {
        $operatorAuth = $this->headersForRole('operator', 'pubpriv-op');

        $schRes = $this->postJson('/api/pendidikan/schools', [
            'name' => 'SMPN 1 Privat Uji',
            'level' => 'SMP',
            'status' => 'Negeri',
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertCreated();
        $schId = (int) $schRes->json('data.id');

        $landRes = $this->postJson('/api/pertanian/lands', [
            'owner_name' => 'Pemilik Lahan Rahasia',
            'commodity' => 'Kakao Aceh',
            'area_size' => 8.5,
            'location' => $this->multiPolygon(96.8, 4.6, 96.85, 4.65),
        ], $this->withAuthHeaders($operatorAuth['headers']))->assertCreated();
        $landId = (int) $landRes->json('data.id');

        // Unauthenticated requests to schools and lands CRUD/GeoJSON private endpoints MUST fail 401
        foreach ([
            '/api/pendidikan/schools',
            "/api/pendidikan/schools/{$schId}",
            '/api/pendidikan/schools/geojson',
            '/api/v1/pendidikan/schools',
            '/api/pertanian/lands',
            "/api/pertanian/lands/{$landId}",
            '/api/pertanian/lands/geojson',
            '/api/v1/pertanian/lands',
        ] as $privateEndpoint) {
            $this->app['auth']->forgetGuards();
            $this->getJson($privateEndpoint)->assertUnauthorized();
        }

        // All 5 authenticated roles can read private endpoints, and owner_name stays hidden
        foreach (['admin', 'admin_ml', 'operator', 'analis', 'user'] as $role) {
            $auth = $this->headersForRole($role, 'read-role');
            $this->getJson('/api/pendidikan/schools', $this->withAuthHeaders($auth['headers']))->assertOk();
            $landsBody = $this->getJson('/api/pertanian/lands', $this->withAuthHeaders($auth['headers']))
                ->assertOk()
                ->assertJsonFragment(['commodity' => 'Kakao Aceh'])
                ->getContent();
            $this->assertStringNotContainsString('Pemilik Lahan Rahasia', $landsBody);
        }

        // Write permissions blocked for admin_ml, analis, user
        foreach (['admin_ml', 'analis', 'user'] as $nonWriter) {
            $auth = $this->headersForRole($nonWriter, 'nowrite');
            $this->postJson('/api/pendidikan/schools', [], $this->withAuthHeaders($auth['headers']))->assertForbidden();
            $this->postJson('/api/pertanian/lands', [], $this->withAuthHeaders($auth['headers']))->assertForbidden();
        }

        // All 6 public GeoJSON endpoints remain accessible (200) without exposing owner_name
        foreach (['schools', 'facilities', 'populations', 'lands', 'incidents', 'zones'] as $layer) {
            $this->app['auth']->forgetGuards();
            $res = $this->getJson("/api/public/geojson/{$layer}")
                ->assertOk()
                ->assertJsonPath('type', 'FeatureCollection');
            $this->assertStringNotContainsString('Pemilik Lahan Rahasia', $res->getContent());
        }
    }
}
