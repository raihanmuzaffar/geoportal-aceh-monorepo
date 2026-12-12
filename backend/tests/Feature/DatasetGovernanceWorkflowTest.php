<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\Regency;
use App\Models\User;
use App\Services\DatasetGovernanceService;
use App\Services\MlReadinessService;
use App\Services\RegionCodeNormalizer;
use Database\Seeders\BpsAcehRegionSeeder;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DatasetGovernanceWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian governance dataset ML hanya berjalan pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Storage::fake('local');
        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_region_normalizer_and_bps_seeder_prevent_bps_kemendagri_collisions(): void
    {
        $normalizer = app(RegionCodeNormalizer::class);

        // Kemendagri 11.01 is Kabupaten Aceh Selatan -> canonical BPS 1103
        $kem = $normalizer->normalize('11.01', 'kemendagri', 'Kabupaten Aceh Selatan', '11');
        $this->assertTrue($kem['valid']);
        $this->assertSame('1103', $kem['normalized_code']);

        // Naively stripping dot (1101) while keeping Aceh Selatan name must fail!
        $collision = $normalizer->normalize('1101', 'bps', 'Kabupaten Aceh Selatan', '11');
        $this->assertFalse($collision['valid']);
        $this->assertTrue($collision['name_mismatch']);

        // Excel truncated 11.1 -> 11.10 (Aceh Singkil -> BPS 1102)
        $trunc = $normalizer->normalize('11.1', null, 'Aceh Singkil', '11');
        $this->assertTrue($trunc['valid']);
        $this->assertTrue($trunc['excel_truncated']);
        $this->assertSame('11.10', $trunc['kemendagri_regency_code']);
        $this->assertSame('1102', $trunc['normalized_code']);

        // Seeder populates both kode_kabupaten_kota and kode_kemendagri cleanly inside geoportal_test tx
        $this->seed(BpsAcehRegionSeeder::class);
        $this->assertSame('11.01', Regency::query()->where('kode_kabupaten_kota', '1103')->value('kode_kemendagri'));
        $this->assertSame('11.09', Regency::query()->where('kode_kabupaten_kota', '1101')->value('kode_kemendagri'));

        // Handle historical BPS source typo 'Kabupatan Aceh Barat Daya' for BPS 1112 cleanly
        $typoFix = $normalizer->normalize('1112', 'bps', 'Kabupatan Aceh Barat Daya', '11');
        $this->assertTrue($typoFix['valid']);
        $this->assertSame('1112', $typoFix['normalized_code']);
    }

    public function test_dataset_approval_rejection_superseding_and_training_eligibility_lifecycle(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $regularAdmin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);

        Http::fake([
            'ml-service:8001/ready' => Http::response([
                'status' => 'unavailable',
                'targets' => [
                    'population_cluster' => 'unavailable',
                ],
            ], 200),
        ]);

        // 1. Upload dataset WITHOUT source first -> never auto-approved
        $csvNoSource = implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Simeulue,98633,48,1.56',
            '1102,Aceh Singkil,135684,62,1.81',
            '1171,Banda Aceh,265019,4319,1.16',
            '1174,Lhokseumawe,200403,1107,1.54',
        ]);

        $up1 = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Data Kependudukan Uji Governance',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('pop_gov1.csv', $csvNoSource),
        ])->assertStatus(201);

        $v1Id = (int) $up1->json('data.version.id');
        $this->assertSame('uploaded', $up1->json('data.version.status'));
        $this->assertSame(
            DatasetGovernanceService::STATUS_UPLOADED,
            $up1->json('data.version.metadata.governance_status'),
        );

        // Validate v1 -> generates full data_quality_report
        $val1 = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$v1Id}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'passed');

        $report1 = $val1->json('data.data_quality_report');
        $this->assertSame(4, $report1['total_rows']);
        $this->assertSame(0, $report1['duplicate_rows']);
        $this->assertFalse($report1['pii_detection']['detected']);
        $this->assertFalse($report1['source_metadata_completeness']['source_present']);
        $this->assertArrayHasKey('jumlah_penduduk', $report1['numeric_ranges']);

        // Unapproved validated dataset MUST be blocked from training
        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $v1Id,
            'reason' => 'Attempt training before dataset approval',
        ])->assertStatus(422)->assertJsonPath('code', 'DATASET_NOT_APPROVED');

        // A separate approved fixture may make the aggregate target ready, but this version remains ineligible.
        $eligibleBeforeApproval = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/datasets/eligible?sector=kependudukan&target_slug=population_cluster')
            ->assertOk();
        $this->assertNotContains($v1Id, array_column($eligibleBeforeApproval->json('data'), 'id'));

        // Approval without verified source MUST fail
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$v1Id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SOURCE_UNVERIFIED');

        // Non-admin_ml users receive 403 on approve/reject
        $this->actingAs($regularAdmin, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$v1Id}/approve", ['source_organization' => 'BPS'])
            ->assertForbidden();
        $this->actingAs($operator, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$v1Id}/reject", ['reason' => 'Not authorized'])
            ->assertForbidden();

        // Approve v1 with verified source organization
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$v1Id}/approve", [
                'source_organization' => 'BPS Provinsi Aceh',
                'source_reference' => 'WebAPI BPS SP2020',
                'license_basis' => 'Data publik agregat resmi BPS',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.metadata.governance_status', DatasetGovernanceService::STATUS_APPROVED);

        $this->assertSame(1, AuditLog::query()->where('action', 'dataset.approve')->where('auditable_id', $v1Id)->count());
        $eligibleAfterApproval = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/datasets/eligible?sector=kependudukan&target_slug=population_cluster')
            ->assertOk();
        $this->assertContains($v1Id, array_column($eligibleAfterApproval->json('data'), 'id'));

        // Readiness now shows training_readiness.ready = true for population_cluster
        $readiness2 = $this->actingAs($adminMl, 'sanctum')->getJson('/api/v1/ml/readiness')->assertOk();
        $popEntry2 = collect($readiness2->json('data'))->firstWhere('target', 'population_cluster');
        $this->assertTrue($popEntry2['training_readiness']['ready']);
        $this->assertSame(MlReadinessService::STATUS_READY, $popEntry2['training_readiness']['status']);

        // 2. Upload v2 of the same dataset -> approve v2 -> v1 becomes SUPERSEDED & blocked from training
        $csvV2 = implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Simeulue,98700,48,1.56',
            '1102,Aceh Singkil,135800,62,1.81',
            '1171,Banda Aceh,265500,4325,1.16',
            '1174,Lhokseumawe,200600,1108,1.54',
        ]);
        $up2 = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Data Kependudukan Uji Governance',
            'source' => 'BPS Provinsi Aceh',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('pop_gov2.csv', $csvV2),
        ])->assertStatus(201);

        $v2Id = (int) $up2->json('data.version.id');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$v2Id}/validate")->assertOk();
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$v2Id}/approve")->assertOk();

        $v1Fresh = DatasetVersion::query()->findOrFail($v1Id);
        $this->assertSame('superseded', $v1Fresh->status);
        $this->assertSame(
            DatasetGovernanceService::STATUS_SUPERSEDED,
            $v1Fresh->metadata['governance_status'],
        );

        // Superseded v1 is blocked from entering training
        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $v1Id,
            'reason' => 'Should fail superseded',
        ])->assertStatus(422)->assertJsonPath('code', 'DATASET_SUPERSEDED');

        // Rejecting v2 blocks v2 from training and logs audit event
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$v2Id}/reject", [
                'reason' => 'Perlu verifikasi revisi angka penduduk 2024.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertSame(1, AuditLog::query()->where('action', 'dataset.reject')->where('auditable_id', $v2Id)->count());

        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $v2Id,
            'reason' => 'Should fail rejected',
        ])->assertStatus(422)->assertJsonPath('code', 'DATASET_REJECTED');
    }

    public function test_validation_catches_pii_patterns_and_sarimax_period_gaps(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        // 16-digit NIK disguised inside innocent column name 'catatan_kode' must still be flagged as PII
        $piiPatternCsv = implode("\n", [
            'kode_wilayah,nama_wilayah,catatan_kode,jumlah_faskes,jumlah_tenaga_medis',
            '1101,Simeulue,1101010101010001,12,240',
            '1102,Aceh Singkil,ok,14,280',
            '1103,Aceh Selatan,ok,18,320',
            '1108,Aceh Besar,ok,35,760',
            '1171,Banda Aceh,ok,48,1450',
            '1174,Lhokseumawe,ok,24,620',
        ]);
        $upPii = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kesehatan',
            'target_slug' => 'health_region_cluster',
            'title' => 'Kesehatan Pola PII Tersembunyi',
            'source' => 'Dinkes Aceh',
            'file' => UploadedFile::fake()->createWithContent('health_hidden_pii.csv', $piiPatternCsv),
        ])->assertStatus(201);

        $valPii = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/datasets/versions/'.$upPii->json('data.version.id').'/validate')
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        $this->assertTrue($valPii->json('data.data_quality_report.pii_detection.detected'));
        $this->assertContains('catatan_kode', $valPii->json('data.data_quality_report.pii_detection.flagged_columns'));
        // Never leak the 16-digit NIK raw string inside the validation response
        $this->assertStringNotContainsString('1101010101010001', $valPii->getContent());

        // SARIMAX dataset missing year 2020 must fail with period_gaps anomaly
        $gapCsv = implode("\n", [
            'kode_wilayah,nama_wilayah,tahun,jumlah_penduduk',
            '1101,Simeulue,2018,90000',
            '1101,Simeulue,2019,91000',
            '1101,Simeulue,2021,93000',
            '1101,Simeulue,2022,94000',
            '1101,Simeulue,2023,95000',
            '1101,Simeulue,2024,96000',
        ]);
        $upGap = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_forecast',
            'title' => 'SARIMAX Tahun Hilang',
            'source' => 'BPS Aceh',
            'file' => UploadedFile::fake()->createWithContent('sarimax_gap.csv', $gapCsv),
        ])->assertStatus(201);

        $valGap = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/datasets/versions/'.$upGap->json('data.version.id').'/validate')
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        $anomalyTypes = array_column($valGap->json('data.anomalies') ?? [], 'type');
        $this->assertContains('period_gaps', $anomalyTypes);
    }

    public function test_readiness_exposes_feature_target_dictionaries_and_eligibility_matrix(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        Http::fake([
            'ml-service:8001/ready' => Http::response([
                'status' => 'unavailable',
                'targets' => [],
            ], 200),
        ]);

        // Initial baseline without uploaded versions must return NO_DATA + dictionaries for all 6 targets
        $initial = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/readiness')
            ->assertOk();
        $entries = collect($initial->json('data'));
        $this->assertGreaterThanOrEqual(6, $entries->count());

        $popInitial = $entries->firstWhere('target', 'population_cluster');
        $this->assertContains($popInitial['eligibility_status'], [
            DatasetGovernanceService::ELIGIBILITY_NO_DATA,
            DatasetGovernanceService::ELIGIBILITY_APPROVED_FOR_TRAINING,
        ]);
        $this->assertNotEmpty($popInitial['target_dictionary']);
        $this->assertCount(3, $popInitial['feature_dictionary']);

        $disasterInitial = $entries->firstWhere('target', 'disaster_risk_classification');
        $this->assertContains($disasterInitial['eligibility_status'], [
            DatasetGovernanceService::ELIGIBILITY_NO_DATA,
            DatasetGovernanceService::ELIGIBILITY_APPROVED_FOR_TRAINING,
        ]);
        $this->assertSame('kebencanaan', $disasterInitial['target_dictionary']['sector']);

        // Upload verified 23-regency-style population cluster CSV -> validate -> READY_FOR_REVIEW -> approve -> APPROVED_FOR_TRAINING
        $csv23 = implode("\n", [
            'kode_wilayah,nama_wilayah,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
            '1101,Simeulue,98633,53.9,1.56',
            '1102,Aceh Singkil,135684,73.1,1.81',
            '1103,Aceh Selatan,240961,57.7,0.92',
            '1104,Aceh Tenggara,234955,56.3,1.27',
            '1105,Aceh Timur,449796,74.4,1.39',
            '1106,Aceh Tengah,232158,52.0,1.45',
            '1107,Aceh Barat,207690,71.0,1.11',
            '1108,Aceh Besar,437956,151.0,1.72',
            '1109,Pidie,451565,146.0,1.03',
            '1110,Bireuen,462831,244.0,1.18',
            '1111,Aceh Utara,631984,191.0,1.14',
            '1112,Aceh Barat Daya,157098,67.0,1.07',
            '1113,Gayo Lues,107665,19.0,1.62',
            '1114,Aceh Tamiang,312798,159.0,1.33',
            '1115,Nagan Raya,179115,50.0,1.24',
            '1116,Aceh Jaya,100756,26.0,1.48',
            '1117,Bener Meriah,178655,94.0,1.87',
            '1118,Pidie Jaya,168341,145.0,1.21',
            '1171,Banda Aceh,265111,4319.0,1.16',
            '1172,Sabang,43470,356.0,1.38',
            '1173,Langsa,194711,742.0,1.34',
            '1174,Lhokseumawe,200422,1107.0,1.54',
            '1175,Subulussalam,106954,71.0,2.28',
        ]);

        $up = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Data Kependudukan Konsolidasi 2024',
            'source' => 'BPS Provinsi Aceh (WebAPI var_id 573/55/600)',
            'period_year' => 2024,
            'region_scope' => 'Aceh (23 Kabupaten/Kota)',
            'file' => UploadedFile::fake()->createWithContent('kependudukan_cluster_2024.csv', $csv23),
        ])->assertStatus(201);

        $vId = (int) $up->json('data.version.id');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$vId}/validate")->assertOk();

        $eligibleBeforeApprove = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/datasets/eligible?sector=kependudukan&target_slug=population_cluster')
            ->assertOk();
        $this->assertNotContains($vId, array_column($eligibleBeforeApprove->json('data'), 'id'));

        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$vId}/approve", [
                'source_organization' => 'BPS Provinsi Aceh',
                'source_reference' => 'WebAPI BPS 2024',
                'license_basis' => 'Data publik agregat resmi BPS',
            ])
            ->assertOk();

        $eligibleAfterApprove = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/datasets/eligible?sector=kependudukan&target_slug=population_cluster')
            ->assertOk();
        $this->assertContains($vId, array_column($eligibleAfterApprove->json('data'), 'id'));
        $afterApprove = $this->actingAs($adminMl, 'sanctum')->getJson('/api/v1/ml/readiness')->assertOk();
        $popAfter = collect($afterApprove->json('data'))->firstWhere('target', 'population_cluster');
        $this->assertTrue($popAfter['training_readiness']['ready']);
    }
}
