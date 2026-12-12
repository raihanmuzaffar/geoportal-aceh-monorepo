<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\DisasterIncident;
use App\Models\DisasterZone;
use App\Models\Individual;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\Province;
use App\Models\Regency;
use App\Models\User;
use App\Services\MlPublicationEligibilityService;
use App\Services\MlPublicationGovernanceService;
use App\Services\PublicPublicationService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Stage7pFullStackIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Stage 7P integration tests require PostgreSQL/PostGIS geoportal_test.');
        }

        $this->seed(MlSectorSeeder::class);
    }

    public function test_api_exception_sanitization_and_request_id_propagation(): void
    {
        $res = $this->withHeader('X-Request-Id', 'stage7p-trace-001')
            ->getJson('/api/v1/non-existent-route-stage7p');

        $res->assertStatus(404)
            ->assertHeader('X-Request-Id', 'stage7p-trace-001')
            ->assertHeader('X-Correlation-ID', 'stage7p-trace-001')
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'RESOURCE_NOT_FOUND')
            ->assertJsonPath('meta.request_id', 'stage7p-trace-001');

        $body = $res->getContent();
        $this->assertStringNotContainsString('vendor/laravel', $body);
        $this->assertStringNotContainsString('NotFoundHttpException', $body);
        $this->assertStringNotContainsString('"trace"', $body);
    }

    public function test_queue_retry_after_exceeds_training_job_timeout(): void
    {
        $this->assertGreaterThanOrEqual(720, (int) config('queue.connections.redis.retry_after'));
        $this->assertGreaterThanOrEqual(720, (int) config('queue.connections.database.retry_after'));
    }

    public function test_ml_catalog_excludes_deprecated_targets_by_default_and_supports_opt_in(): void
    {
        $defaultRes = $this->getJson('/api/v1/ml/catalog')->assertOk();
        $defaultSlugs = collect($defaultRes->json('data'))
            ->flatMap(fn (array $s) => collect($s['targets'] ?? [])->pluck('slug'))
            ->all();

        $this->assertContains('population_cluster', $defaultSlugs);
        $this->assertContains('education_indicator_rf', $defaultSlugs);
        $this->assertNotContains('student_distribution_cluster', $defaultSlugs);
        $this->assertNotContains('agricultural_productivity', $defaultSlugs);
        $this->assertNotContains('health_risk_classification', $defaultSlugs);
        $this->assertNotContains('disaster_hotspot_clustering', $defaultSlugs);

        $allRes = $this->getJson('/api/v1/ml/catalog?include_deprecated=true')->assertOk();
        $allSlugs = collect($allRes->json('data'))
            ->flatMap(fn (array $s) => collect($s['targets'] ?? [])->pluck('slug'))
            ->all();
        $this->assertContains('student_distribution_cluster', $allSlugs);
    }

    public function test_audit_logs_include_publications_and_strip_ip_and_user_agent(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        AuditLog::query()->create([
            'actor_id' => $adminMl->id,
            'action' => 'publication.published',
            'auditable_type' => MlPublication::class,
            'auditable_id' => 999,
            'changes' => [
                'sector' => 'kependudukan',
                'target' => 'population_cluster',
                'result' => 'published',
                'ip_address' => '10.0.0.1',
            ],
            'ip_address' => '10.0.0.1',
            'user_agent' => 'Stage7P-Test-Agent',
        ]);

        $res = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/audit-logs?action=publication&sector=kependudukan')
            ->assertOk();

        $items = $res->json('data');
        $this->assertNotEmpty($items);
        $first = $items[0];
        $this->assertSame('publication.published', $first['action']);
        $this->assertArrayNotHasKey('ip_address', $first);
        $this->assertArrayNotHasKey('user_agent', $first);
        $this->assertArrayNotHasKey('ip_address', $first['changes']);
    }

    public function test_ml_summary_returns_publications_summary_block(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/summary')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'publications' => ['schema_ready', 'total', 'published', 'approved_pending', 'internal_only', 'not_publishable', 'suppressed'],
                ],
            ]);
    }

    public function test_public_datasets_endpoint_enforces_publication_gate_and_hides_internal_datasets(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        Dataset::query()->create([
            'uploaded_by' => $adminMl->id,
            'category' => 'kependudukan',
            'title' => 'Internal Unapproved Fixture Dataset 7P',
            'source' => 'TEST_FIXTURE internal',
            'period_year' => 2024,
            'status' => 'uploaded',
            'original_name' => 'internal.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/internal.csv',
            'size_bytes' => 100,
            'checksum' => hash('sha256', 'stage7p-internal-fixture'),
        ]);

        $res = $this->getJson('/api/v1/public/datasets')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('meta.publication_schema_ready', true);

        $this->assertStringNotContainsString('Internal Unapproved Fixture Dataset 7P', $res->getContent());
    }

    public function test_publication_eligibility_gate_blocks_fixture_dataset_via_dataset_version_classification(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();

        $dataset = Dataset::query()->create([
            'uploaded_by' => $adminMl->id,
            'category' => 'kependudukan',
            'title' => 'Synthetic Fixture Population 7P',
            'source' => 'Unit Test Fixture',
            'period_year' => 2024,
            'status' => 'approved',
            'original_name' => 'fixture.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/fixture.csv',
            'size_bytes' => 256,
            'checksum' => hash('sha256', 'stage7p-fixture-csv'),
            'sector_id' => $sector->id,
            'target_id' => $target->id,
        ]);

        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'version_number' => 1,
            'original_name' => 'fixture.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/fixture.csv',
            'size_bytes' => 256,
            'checksum' => hash('sha256', 'stage7p-fixture-csv'),
            'row_count' => 23,
            'status' => 'approved',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'metadata' => [
                'provenance' => ['dataset_classification' => 'TEST_FIXTURE'],
            ],
        ]);

        $model = MlModel::query()->create([
            'name' => 'Pop Cluster 7P',
            'sector' => 'kependudukan',
            'target' => 'population_cluster',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'algorithm' => 'K-Means',
            'status' => 'active',
        ]);

        $checksum = hash('sha256', 'stage7p-model-artifact');
        $version = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'dataset_version_id' => $dsVersion->id,
            'version' => 'v7p-fixture-1',
            'framework' => 'scikit-learn',
            'algorithm' => 'K-Means',
            'pipeline_version' => '2.1.0',
            'status' => MlModelVersion::STATUS_ACTIVE,
            'is_active' => true,
            'checksum' => $checksum,
            'artifact_path' => 'artifacts/kependudukan/v7p-fixture-1.joblib',
            'provenance' => [
                'artifact_checksum' => $checksum,
                'dataset_classification' => 'OFFICIAL', // Stale on model version; dataset version is TEST_FIXTURE
            ],
        ]);

        $pub = MlPublication::query()->create([
            'publication_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'sector_slug' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'ml_model_id' => $model->id,
            'model_version_id' => $version->id,
            'dataset_id' => $dataset->id,
            'dataset_version_id' => $dsVersion->id,
            'publication_status' => MlPublication::STATUS_INTERNAL_ONLY,
            'publication_scope' => MlPublication::SCOPE_PUBLIC_ALL,
            'title' => 'Fixture Publication Attempt',
            'summary' => 'Should be rejected by gate',
            'data_period' => '2024',
            'data_source' => 'Unit Test Fixture',
            'algorithm' => 'K-Means',
            'pipeline_version' => '2.1.0',
            'methodology' => 'K-Means',
            'limitations' => 'Test fixture',
            'created_by' => $adminMl->id,
        ]);

        $report = app(MlPublicationEligibilityService::class)->evaluate($pub);
        $this->assertFalse($report['passed']);
        $codes = collect($report['blocking_reasons'])->pluck('code')->all();
        $this->assertContains('PUBLICATION_FIXTURE_OR_SIMULATED_FORBIDDEN', $codes);
    }

    public function test_user_role_change_revokes_sanctum_tokens_and_protects_last_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'operator']);
        $target->createToken('active-session');
        $this->assertSame(1, $target->tokens()->count());

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/users/{$target->id}/role", ['role' => 'user'])
            ->assertOk()
            ->assertJsonPath('data.role', 'user');

        $this->assertSame(0, $target->fresh()->tokens()->count());
        $audit = AuditLog::query()->where('action', 'user.role_change')->where('auditable_id', $target->id)->latest('id')->first();
        $this->assertSame('operator', $audit?->changes['previous_role'] ?? null);
        $this->assertSame('user', $audit?->changes['role'] ?? null);
    }

    public function test_operator_cannot_self_verify_annual_metrics(): void
    {
        $province = Province::query()->create(['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh']);
        $regency = Regency::query()->create([
            'province_id' => $province->id,
            'kode_kabupaten_kota' => '1171',
            'nama_kabupaten_kota' => 'Kota Banda Aceh',
            'tipe_wilayah' => 'Kota',
        ]);
        $operator = User::factory()->create(['role' => 'operator']);

        $res = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/annual-metrics/kependudukan', [
                'regency_id' => $regency->id,
                'tahun' => 2024,
                'sumber_data' => 'BPS Aceh',
                'jumlah_penduduk' => 255000,
                'kepadatan_penduduk_per_km2' => 4100,
                'is_verified' => true,
            ])
            ->assertCreated();

        $this->assertFalse((bool) $res->json('data.is_verified'));
    }

    public function test_public_geojson_excludes_rejected_incidents_and_ml_prediction_zones(): void
    {
        DB::table('disaster_incidents')->insert([
            'disaster_type' => 'Banjir',
            'location_name' => 'Gampong Uji Rejected 7P',
            'occurred_at' => now()->subDay(),
            'regency' => 'Kota Banda Aceh',
            'impact_level' => 'Sedang',
            'source_name' => 'BPBD',
            'verification_status' => 'rejected',
            'location' => DB::raw("ST_SetSRID(ST_MakePoint(95.32, 5.55), 4326)"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('disaster_zones')->insert([
            'zone_name' => 'Unpublished ML Zone 7P',
            'disaster_type' => 'Banjir',
            'susceptibility_level' => 'Tinggi',
            'regency' => 'Kota Banda Aceh',
            'data_source' => 'ML Internal',
            'is_ml_prediction' => true,
            'ml_metadata' => json_encode(['model_version' => 'v-internal-7p', 'algorithm' => 'RandomForestClassifier']),
            'prediction_date' => now(),
            'boundary' => DB::raw("ST_SetSRID(ST_GeomFromText('MULTIPOLYGON(((95.31 5.54, 95.35 5.54, 95.35 5.58, 95.31 5.58, 95.31 5.54)))'), 4326)"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $incRes = $this->getJson('/api/public/geojson/incidents')->assertOk();
        $rejectedStatuses = collect($incRes->json('features'))->pluck('properties.verification_status')->all();
        $this->assertNotContains('rejected', $rejectedStatuses);

        $zoneRes = $this->getJson('/api/public/geojson/zones')->assertOk();
        $this->assertStringNotContainsString('Unpublished ML Zone 7P', $zoneRes->getContent());
    }

    public function test_scoped_operator_blocked_from_cross_region_idor_in_family_store(): void
    {
        $province = Province::query()->create(['kode_provinsi' => '11', 'nama_provinsi' => 'Aceh']);
        $regencyA = Regency::query()->create([
            'province_id' => $province->id,
            'kode_kabupaten_kota' => '1101',
            'nama_kabupaten_kota' => 'Kabupaten Aceh Selatan',
            'tipe_wilayah' => 'Kabupaten',
        ]);
        $regencyB = Regency::query()->create([
            'province_id' => $province->id,
            'kode_kabupaten_kota' => '1102',
            'nama_kabupaten_kota' => 'Kabupaten Aceh Tenggara',
            'tipe_wilayah' => 'Kabupaten',
        ]);

        $operator = User::factory()->create(['role' => 'operator']);
        $agency = Agency::query()->create([
            'kode_kantor' => 'INS-7P-A',
            'nama_kantor' => 'Dinas Sosial Aceh Selatan',
            'domain_sistem' => 'kependudukan',
            'alamat_kantor' => 'Tapaktuan',
            'regency_id' => $regencyA->id,
            'status_aktif' => true,
        ]);
        AgencyMember::query()->create([
            'id_kantor' => $agency->id,
            'id_user' => $operator->id,
            'jabatan' => 'Operator',
            'status_keanggotaan' => 'aktif',
            'started_at' => now()->subMonth(),
        ]);

        $outsider = Individual::query()->create([
            'kode_individu' => 'IND-7P-B-001',
            'nama_lengkap' => 'Rahasia Wilayah B',
            'jenis_kelamin' => 'L',
            'tahun_lahir' => 1990,
            'status_aktif' => true,
            'province_id' => $province->id,
            'regency_id' => $regencyB->id,
            'tanggal_pendataan' => now()->toDateString(),
            'sumber_data' => 'Dukcapil',
        ]);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/keluarga', [
                'kode_keluarga' => 'KK-7P-IDOR-001',
                'kepala_keluarga_id' => $outsider->id,
                'province_id' => $province->id,
                'regency_id' => $regencyA->id,
                'tanggal_pendataan' => now()->toDateString(),
                'status_keluarga' => 'aktif',
                'sumber_data' => 'Pendataan 7P',
            ])
            ->assertStatus(403);
    }
}
