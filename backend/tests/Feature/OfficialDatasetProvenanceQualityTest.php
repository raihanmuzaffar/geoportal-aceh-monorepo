<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\OfficialDataSource;
use App\Models\User;
use App\Services\DatasetGovernanceService;
use App\Services\GovernanceException;
use App\Services\MlEvaluationGateService;
use App\Services\MlModelGovernanceService;
use App\Services\MlPublicationEligibilityService;
use App\Services\OfficialDataSourceCatalogService;
use Database\Seeders\BpsAcehRegionSeeder;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficialDatasetProvenanceQualityTest extends TestCase
{
    private const FIXTURE_LABEL = 'TEST_FIXTURE_NOT_OFFICIAL_DATA';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian provenance, kualitas, dan publikasi dataset resmi memerlukan PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        DB::beginTransaction();

        $this->seed(MlSectorSeeder::class);
        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Http::fake([
            'http://ml-service:8001/ready*' => Http::response(['status' => 'degraded', 'targets' => []], 200),
        ]);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_official_source_catalog_verification_invariants_and_rbac(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);
        $regularUser = User::factory()->create(['role' => 'user']);

        $this->getJson('/api/v1/ml/sources')->assertUnauthorized();
        $this->actingAs($regularUser, 'sanctum')->getJson('/api/v1/ml/sources')->assertForbidden();

        // Admin & operator have read-only catalog visibility; regular admin cannot mutate catalog
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/ml/sources')->assertOk();
        $this->actingAs($operator, 'sanctum')->getJson('/api/v1/ml/sources')->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/ml/sources', [])->assertForbidden();

        $res = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/sources')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $sources = collect($res->json('data.sources'));
        $this->assertGreaterThanOrEqual(20, $sources->count());
        foreach (['kependudukan', 'pendidikan', 'pertanian', 'kesehatan', 'kebencanaan'] as $sec) {
            $this->assertTrue($sources->contains('sector', $sec), "Sector {$sec} must have verified official sources.");
        }

        // Cannot artificially elevate reference-only Dapodik portal to DOWNLOAD_AVAILABLE
        $this->actingAs($adminMl, 'sanctum')
            ->patchJson('/api/v1/ml/sources/kemendikdasmen_dapodik_aceh', [
                'verification_status' => 'DOWNLOAD_AVAILABLE',
            ])
            ->assertStatus(422);

        // Cannot claim DATA_ACQUIRED manually without acquired dataset version evidence
        $this->actingAs($adminMl, 'sanctum')
            ->patchJson('/api/v1/ml/sources/bps_aceh_proyeksi_sp2020_publikasi', [
                'verification_status' => 'DATA_ACQUIRED',
            ])
            ->assertStatus(422);

        // Valid status transition on DISCOVERED -> URL_VERIFIED -> METADATA_VERIFIED
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/sources', [
                'source_key' => 'custom_bpba_aceh_test',
                'sector' => 'kebencanaan',
                'target_slugs' => ['disaster_risk_classification'],
                'agency_name' => 'BPBA Aceh',
                'dataset_name' => 'Katalog Uji BPBA Aceh',
                'official_url' => 'https://data.acehprov.go.id/dataset/indeks-risiko-bencana',
                'administrative_level' => 'kabupaten_kota',
                'available_indicators' => [['name' => 'nilai_indeks_risiko', 'unit' => 'Poin', 'description' => 'Skor IRB']],
                'data_period' => '2024',
                'verification_status' => OfficialDataSourceCatalogService::STATUS_METADATA_VERIFIED,
            ])
            ->assertCreated()
            ->assertJsonPath('data.verification_status', 'METADATA_VERIFIED');
    }

    public function test_safe_allowlisted_https_acquisition_and_ssrf_security_guards(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        $csvBody = implode("\n", [
            'bps_kode_kabupaten_kota,bps_nama_kabupaten_kota,tahun,luas_panen_padi,produksi_padi,produktivitas_ton_per_ha',
            '1101,Kabupaten Simeulue,2024,6085.45,20200.91,3.32',
            '1102,Kabupaten Aceh Singkil,2024,967.02,5430.41,5.61',
            '1103,Kabupaten Aceh Selatan,2024,9242.78,57573.07,6.23',
            '1171,Kota Banda Aceh,2024,120.50,620.15,5.15',
        ]);

        Http::fake([
            'https://data.acehprov.go.id/dataset/60483864-be99-421f-91a7-7767168de018/*' => Http::response(
                $csvBody,
                200,
                ['Content-Type' => 'text/csv; charset=utf-8']
            ),
            'https://data.acehprov.go.id/redirect-evil.csv' => Http::response('', 302, [
                'Location' => 'http://127.0.0.1/latest',
            ]),
            'https://data.acehprov.go.id/fake-html.csv' => Http::response(
                '<!doctype html><html><body>Login required</body></html>',
                200,
                ['Content-Type' => 'text/csv']
            ),
        ]);

        // 1. Allowlisted HTTPS acquisition succeeds cleanly with SHA-256 & OFFICIAL classification
        $acqRes = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/sources/acquire', [
                'source_key' => 'ckan_aceh_bps_padi_luas_panen_produksi',
                'target_slug' => 'agriculture_region_cluster',
                'period_year' => 2024,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.version.checksum', hash('sha256', $csvBody));

        $versionId = (int) $acqRes->json('data.version.id');
        $version = DatasetVersion::query()->findOrFail($versionId);
        $this->assertSame('OFFICIAL', $version->metadata['provenance']['dataset_classification']);
        $this->assertTrue((bool) ($version->metadata['provenance']['is_official_provenance_complete'] ?? false));
        $this->assertSame(
            OfficialDataSourceCatalogService::STATUS_DATA_ACQUIRED,
            OfficialDataSource::query()->where('source_key', 'ckan_aceh_bps_padi_luas_panen_produksi')->value('verification_status'),
        );

        // 2. Manual-only source rejected from automatic acquisition
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/sources/acquire', [
                'source_key' => 'kemendikdasmen_dapodik_aceh',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SOURCE_REQUIRES_MANUAL_OR_NOT_ALLOWLISTED');

        // 3. Reject non-allowlisted domain / non-HTTPS / SSRF private IP
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/sources/acquire', [
                'source_key' => 'ckan_aceh_bps_padi_luas_panen_produksi',
                'download_url' => 'https://evil.example.org/padi.csv',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACQUISITION_HOST_NOT_ALLOWLISTED');

        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/sources/acquire', [
                'source_key' => 'ckan_aceh_bps_padi_luas_panen_produksi',
                'download_url' => 'http://127.0.0.1/internal.csv',
            ])
            ->assertStatus(422);

        // 4. Reject HTTP redirect on allowlisted host
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/sources/acquire', [
                'source_key' => 'ckan_aceh_bps_padi_luas_panen_produksi',
                'download_url' => 'https://data.acehprov.go.id/redirect-evil.csv',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACQUISITION_REDIRECT_BLOCKED');

        // 5. Reject spoofed HTML payload claiming text/csv
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/sources/acquire', [
                'source_key' => 'ckan_aceh_bps_padi_luas_panen_produksi',
                'download_url' => 'https://data.acehprov.go.id/fake-html.csv',
            ])
            ->assertStatus(422);
    }

    public function test_provenance_governance_blocks_fixture_to_official_promotion_and_preserves_versions(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        $csvFixture = implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Kabupaten Simeulue,96000,52.1,1.15',
            '1102,Kabupaten Aceh Singkil,130000,70.2,1.42',
            '1171,Kota Banda Aceh,260000,4320.0,1.72',
            '1172,Kota Sabang,43000,350.0,1.02',
        ]);

        $file1 = UploadedFile::fake()->createWithContent('fixture_kependudukan.csv', $csvFixture);
        $uploadRes = $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'Dataset Kependudukan '.self::FIXTURE_LABEL,
                'source' => self::FIXTURE_LABEL,
                'period_year' => 2024,
                'file' => $file1,
            ])
            ->assertCreated();

        $versionId = (int) $uploadRes->json('data.version.id');
        $datasetId = (int) $uploadRes->json('data.dataset.id');
        $this->assertSame(
            DatasetGovernanceService::CLASS_TEST_FIXTURE,
            $uploadRes->json('data.version.metadata.provenance.dataset_classification'),
        );

        // Attempting to promote TEST_FIXTURE to OFFICIAL via provenance update fails strictly
        $this->actingAs($adminMl, 'sanctum')
            ->patchJson("/api/v1/datasets/versions/{$versionId}/provenance", [
                'dataset_classification' => DatasetGovernanceService::CLASS_OFFICIAL,
                'source_agency' => 'BPS Provinsi Aceh',
                'source_dataset_name' => 'Proyeksi Penduduk SP2020',
                'source_url' => 'https://data.acehprov.go.id/dataset/penduduk',
                'source_license' => 'Creative Commons Attribution',
                'geographic_coverage' => 'Aceh',
                'administrative_level' => 'kabupaten_kota',
                'reference_period' => '2024',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'FIXTURE_CANNOT_BECOME_OFFICIAL');

        // Uploading version 2 of a clean non-fixture dataset preserves v1 provenance independently
        $csvCleanV1 = implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Kabupaten Simeulue,96010,52.1,1.15',
            '1102,Kabupaten Aceh Singkil,130010,70.2,1.42',
            '1171,Kota Banda Aceh,260010,4320.0,1.72',
            '1172,Kota Sabang,43010,350.0,1.02',
        ]);
        $cleanUp = $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'Data Kependudukan Kabupaten/Kota Aceh 2024',
                'source' => 'BPS Provinsi Aceh',
                'source_url' => 'https://data.acehprov.go.id/dataset/kepadatan-penduduk7',
                'source_license' => 'Creative Commons Attribution',
                'reference_period' => '2024',
                'region_scope' => '23 Kabupaten/Kota Aceh',
                'dataset_classification' => 'OFFICIAL',
                'file' => UploadedFile::fake()->createWithContent('bps_v1.csv', $csvCleanV1),
            ])
            ->assertCreated();

        $cleanDatasetId = (int) $cleanUp->json('data.dataset.id');
        $cleanV1 = DatasetVersion::query()->findOrFail((int) $cleanUp->json('data.version.id'));
        $v1Checksum = $cleanV1->checksum;

        $csvCleanV2 = str_replace('96010', '96100', $csvCleanV1);
        $v2Up = $this->actingAs($adminMl, 'sanctum')
            ->post("/api/v1/datasets/{$cleanDatasetId}/versions/upload", [
                'source_agency' => 'BPS Provinsi Aceh (Revisi)',
                'file' => UploadedFile::fake()->createWithContent('bps_v2.csv', $csvCleanV2),
            ])
            ->assertCreated();

        $cleanV2 = DatasetVersion::query()->findOrFail((int) $v2Up->json('data.version.id'));
        $this->assertNotSame($v1Checksum, $cleanV2->checksum);
        $this->assertSame('BPS Provinsi Aceh', $cleanV1->fresh()->metadata['provenance']['source_agency']);
        $this->assertSame('BPS Provinsi Aceh (Revisi)', $cleanV2->metadata['provenance']['source_agency']);
        $this->assertGreaterThan(0, AuditLog::query()->where('action', 'dataset.version_upload')->where('auditable_id', $cleanV2->id)->count());
        $this->assertGreaterThan(0, $datasetId);
    }

    public function test_eight_dimension_academic_data_quality_assessment_reports_reasons_without_silent_mutation(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $this->seed(BpsAcehRegionSeeder::class);

        $csvWithAnomalies = implode("\n", [
            'kode_wilayah,nama_wilayah,tahun,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Kabupaten Simeulue,2020,95000,51.0,1.1',
            '1101,Kabupaten Simeulue,2023,95000,51.0,1.1', // stale identical 2020 vs 2023
            '1102,Kab. Aceh Singkil,2024,130000,69.5,', // optional laju missing (when present in headers) + Kab. prefix variant
            '1171,Kota Banda Aceh,2024,260000,4300.0,1.7',
            '1172,Kota Sabang,2024,43000,348.0,1.0',
        ]);

        $up = $this->actingAs($adminMl, 'sanctum')
            ->post('/api/v1/datasets/upload', [
                'category' => 'kependudukan',
                'target_slug' => 'population_cluster',
                'title' => 'Uji Kualitas 8 Dimensi Aceh',
                'source' => 'BPS Provinsi Aceh',
                'file' => UploadedFile::fake()->createWithContent('quality_probe.csv', $csvWithAnomalies),
            ])
            ->assertCreated();

        $versionId = (int) $up->json('data.version.id');
        $valRes = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk();

        $dims = $valRes->json('data.data_quality_report.dimensions');
        $this->assertIsArray($dims);
        foreach ([
            'structural',
            'completeness',
            'validity',
            'consistency',
            'duplication',
            'leakage_and_privacy',
            'geographic_quality',
            'temporal_quality',
        ] as $dimKey) {
            $this->assertArrayHasKey($dimKey, $dims);
            $this->assertContains($dims[$dimKey]['status'], ['PASS', 'WARNING', 'FAIL', 'NOT_ASSESSED']);
            $this->assertNotEmpty($dims[$dimKey]['reason']);
        }

        // Geographic quality detects partial 4/23 coverage & master region cross-check ran cleanly
        $this->assertSame('WARNING', $dims['geographic_quality']['status']);
        $this->assertTrue((bool) ($valRes->json('data.data_quality_report.master_region_cross_check.checked') ?? false));
        // Consistency flags prefix variance / stale years; temporal flags 2020..2023 missing gap + stale pair
        $this->assertContains($dims['consistency']['status'], ['WARNING', 'FAIL']);
        $this->assertContains($dims['temporal_quality']['status'], ['WARNING', 'FAIL']);
    }

    public function test_publication_eligibility_and_monitoring_enforce_fixture_rejection_and_report_academic_fields(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);
        $admin = User::factory()->create(['role' => 'admin']);

        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();
        $dsChecksum = hash('sha256', 'fixture-ds-'.Str::uuid());
        $artChecksum = hash('sha256', 'fixture-art-'.Str::uuid());

        $dataset = Dataset::query()->create([
            'uploaded_by' => $maker->id,
            'title' => 'Dataset '.self::FIXTURE_LABEL,
            'category' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'source' => self::FIXTURE_LABEL,
            'status' => 'approved',
            'original_name' => 'fixture.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/kependudukan/fixture.csv',
            'size_bytes' => 1024,
            'checksum' => $dsChecksum,
        ]);

        $dsVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version_number' => 1,
            'original_name' => 'fixture.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/kependudukan/fixture.csv',
            'size_bytes' => 1024,
            'checksum' => $dsChecksum,
            'row_count' => 23,
            'status' => 'approved',
            'metadata' => [
                'provenance' => [
                    'dataset_classification' => DatasetGovernanceService::CLASS_TEST_FIXTURE,
                    'source_agency' => self::FIXTURE_LABEL,
                ],
                'data_quality_report' => ['overall_status' => 'PASS', 'pii_detection' => ['detected' => false]],
                'dataset_contract' => ['source_verified' => true, 'dataset_classification' => 'TEST_FIXTURE'],
            ],
        ]);

        DatasetValidationResult::query()->create([
            'dataset_version_id' => $dsVersion->id,
            'validator' => 'configurable',
            'status' => 'passed',
            'checked_rows' => 23,
            'valid_rows' => 23,
            'invalid_rows' => 0,
            'started_at' => now()->subSecond(),
            'finished_at' => now(),
        ]);

        $model = MlModel::query()->firstOrCreate(
            ['sector' => 'kependudukan', 'target' => 'population_cluster'],
            ['sector_id' => $sector->id, 'target_id' => $target->id, 'task_type' => $target->task_type, 'name' => $target->name, 'status' => 'active'],
        );

        $version = new MlModelVersion([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'dataset_version_id' => $dsVersion->id,
            'version' => 'v-fixture-blocked',
            'pipeline_version' => '2.1.0',
            'algorithm' => 'K-Means',
            'artifact_path' => 'artifacts/kependudukan/fixture.joblib',
            'checksum' => $artChecksum,
            'framework' => 'scikit-learn',
            'parameters' => ['n_clusters' => 3, 'features' => ['jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'], 'dataset_checksum' => $dsChecksum],
            'metrics' => ['silhouette_score' => 0.45, 'davies_bouldin_index' => 0.72, 'cluster_sizes' => ['0' => 8, '1' => 8, '2' => 7]],
            'provenance' => ['artifact_checksum' => $artChecksum, 'dataset_checksum' => $dsChecksum, 'dataset_classification' => 'TEST_FIXTURE', 'dataset_version_id' => $dsVersion->id],
            'evaluation_status' => 'passed',
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
            'created_by' => $maker->id,
            'activated_by' => $checker->id,
        ]);
        $version->save();

        // Academic evaluation gate recognizes TEST_FIXTURE as ineligible for official publication
        $gateReport = app(MlEvaluationGateService::class)->assess($version);
        $this->assertTrue($gateReport['passed']);
        $this->assertFalse($gateReport['academic_evaluation_report']['eligibility']['eligible_for_activation']);
        $this->assertFalse($gateReport['academic_evaluation_report']['eligibility']['eligible_for_official_publication']);
        $this->assertSame('TEST_FIXTURE', $gateReport['academic_evaluation_report']['dataset_provenance']['dataset_classification']);

        try {
            app(MlModelGovernanceService::class)->requestActivation($version, $checker);
            $this->fail('Fixture-backed candidate unexpectedly created an activation request.');
        } catch (GovernanceException $exception) {
            $this->assertSame('MODEL_ACTIVATION_FIXTURE_FORBIDDEN', $exception->errorCode);
        }

        // Publication governance strictly blocks fixture-backed model
        $pub = MlPublication::query()->create([
            'publication_uuid' => (string) Str::uuid(),
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'ml_model_id' => $model->id,
            'model_version_id' => $version->id,
            'dataset_id' => $dataset->id,
            'dataset_version_id' => $dsVersion->id,
            'sector_slug' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'task_type' => 'clustering',
            'algorithm' => 'K-Means',
            'pipeline_version' => '2.1.0',
            'title' => 'Fixture Blocked Publication',
            'summary' => 'Test summary',
            'data_period' => '2024',
            'data_source' => 'TEST_FIXTURE_NOT_OFFICIAL_DATA',
            'methodology' => 'K-Means clustering.',
            'limitations' => 'Bukan risiko otomatis dan bukan peringkat resmi.',
            'publication_status' => MlPublication::STATUS_INTERNAL_ONLY,
            'publication_scope' => MlPublication::SCOPE_INTERNAL_ONLY,
            'evaluation_summary' => ['cluster_count' => 3, 'centroids' => [['cluster_id' => 0]], 'cluster_interpretation' => 'Klaster'],
            'analyzed_at' => now(),
            'created_by' => $maker->id,
        ]);

        $eligibility = app(MlPublicationEligibilityService::class)->evaluate($pub);
        $this->assertFalse($eligibility['passed']);
        $fixtureCheck = collect($eligibility['checks'])->firstWhere('key', 'provenance_verified');
        $this->assertFalse($fixtureCheck['passed']);
        $this->assertSame('PUBLICATION_FIXTURE_OR_SIMULATED_FORBIDDEN', $fixtureCheck['error_code']);

        // Admin monitoring endpoint surfaces Phase 8 source catalog, quality, and publication eligibility metrics
        $monRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertOk();

        $this->assertGreaterThan(0, (int) $monRes->json('data.overview.official_sources_total'));
        $this->assertGreaterThan(0, (int) $monRes->json('data.overview.datasets_fixture_or_simulated'));
        $popRow = collect($monRes->json('data.targets'))->firstWhere('target', 'population_cluster');
        $this->assertSame('NO_ACTIVE_MODEL', $popRow['publication_eligibility']);
    }
}
