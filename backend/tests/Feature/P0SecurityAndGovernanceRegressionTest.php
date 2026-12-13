<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\AgriculturalLand;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Farmer;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\Province;
use App\Models\Regency;
use App\Models\User;
use App\Services\MlPublicationGovernanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P0SecurityAndGovernanceRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Province $province;
    private Regency $regencyA;
    private Regency $regencyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->province = Province::query()->create([
            'kode_provinsi' => '11',
            'nama_provinsi' => 'Aceh',
        ]);

        $this->regencyA = Regency::query()->create([
            'province_id' => $this->province->id,
            'kode_kabupaten_kota' => '1101',
            'kode_kemendagri' => '11.01',
            'nama_kabupaten_kota' => 'Kabupaten Aceh Selatan',
            'tipe_wilayah' => 'Kabupaten',
        ]);

        $this->regencyB = Regency::query()->create([
            'province_id' => $this->province->id,
            'kode_kabupaten_kota' => '1171',
            'kode_kemendagri' => '11.71',
            'nama_kabupaten_kota' => 'Kota Banda Aceh',
            'tipe_wilayah' => 'Kota',
        ]);
    }

    public function test_approve_publication_without_pending_ticket_succeeds_without_undefined_origin(): void
    {
        Storage::fake('local');

        $creator = User::factory()->create(['role' => 'admin_ml']);
        $approver = User::factory()->create(['role' => 'admin_ml']);

        $sector = MlSector::query()->firstOrCreate(
            ['slug' => 'kependudukan'],
            ['name' => 'Kependudukan', 'status' => 'ready']
        );
        $target = MlTarget::query()->firstOrCreate(
            ['sector_id' => $sector->id, 'slug' => 'population_cluster'],
            ['name' => 'Klaster Kependudukan', 'task_type' => 'clustering', 'status' => 'ready']
        );
        $dataset = Dataset::query()->create([
            'title' => 'BPS Kependudukan',
            'source' => 'BPS Provinsi Aceh',
            'status' => 'approved',
            'original_name' => 'bps_kependudukan.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/kependudukan/bps_kependudukan.csv',
            'size_bytes' => 1024,
            'category' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'uploaded_by' => $creator->id,
            'checksum' => hash('sha256', 'ds-1'),
        ]);
        $datasetVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
            'version_number' => 1,
            'original_name' => 'bps_kependudukan.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/kependudukan/bps_kependudukan.csv',
            'size_bytes' => 1024,
            'checksum' => hash('sha256', 'dsv-1'),
            'row_count' => 1,
            'status' => 'approved',
            'dataset_classification' => 'OFFICIAL',
            'uploaded_by' => $creator->id,
        ]);
        $model = MlModel::query()->create([
            'sector' => 'kependudukan',
            'sector_id' => $sector->id,
            'target' => 'population_cluster',
            'target_id' => $target->id,
            'task_type' => 'clustering',
            'name' => 'KMeans Kependudukan',
            'status' => 'active',
        ]);
        $artifactPath = 'artifacts/kependudukan/v1.0.0.joblib';
        Storage::disk('local')->put($artifactPath, 'fake-joblib-artifact');
        $modelChecksum = hash('sha256', 'mv-1');
        $modelVersion = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $datasetVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
            'version' => 'v1.0.0',
            'disk' => 'local',
            'artifact_path' => $artifactPath,
            'checksum' => $modelChecksum,
            'framework' => 'scikit-learn',
            'pipeline_version' => '2.1.0',
            'algorithm' => 'K-Means',
            'parameters' => ['n_clusters' => 3],
            'metrics' => [
                'silhouette_score' => 0.44,
                'davies_bouldin_index' => 0.81,
            ],
            'evaluation_status' => 'passed',
            'provenance' => [
                'artifact_checksum' => $modelChecksum,
                'dataset_checksum' => $datasetVersion->checksum,
            ],
            'status' => MlModelVersion::STATUS_ACTIVE,
            'is_active' => true,
            'activated_by' => $approver->id,
            'activated_at' => now(),
            'created_by' => $creator->id,
        ]);

        $geoJsonPath = 'ml_publications/test-pub.geojson';
        Storage::disk('local')->put($geoJsonPath, json_encode([
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'geometry' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
                    'properties' => ['kode_wilayah' => '1171', 'cluster_id' => 0],
                ],
            ],
        ]));

        $publication = MlPublication::query()->create([
            'publication_uuid' => (string) Str::uuid(),
            'sector_id' => $sector->id,
            'sector_slug' => 'kependudukan',
            'target_id' => $target->id,
            'target_slug' => 'population_cluster',
            'ml_model_id' => $model->id,
            'model_version_id' => $modelVersion->id,
            'dataset_id' => $dataset->id,
            'dataset_version_id' => $datasetVersion->id,
            'title' => 'Publikasi Uji',
            'summary' => 'Ringkasan publikasi uji klaster kependudukan.',
            'data_period' => '2024',
            'data_source' => 'BPS Provinsi Aceh',
            'algorithm' => 'K-Means',
            'pipeline_version' => '2.1.0',
            'methodology' => 'K-Means terstandarisasi pada indikator kependudukan wilayah.',
            'limitations' => 'Label cluster bukan tingkat risiko atau peringkat wilayah.',
            'publication_status' => MlPublication::STATUS_INTERNAL_ONLY,
            'publication_scope' => MlPublication::SCOPE_PUBLIC_ALL,
            'has_geojson' => true,
            'geojson_disk' => 'local',
            'geojson_path' => $geoJsonPath,
            'geojson_feature_count' => 1,
            'evaluation_summary' => [
                'cluster_count' => 2,
                'centroids' => [
                    ['cluster_id' => 0, 'label' => 'Kepadatan sedang'],
                    ['cluster_id' => 1, 'label' => 'Kepadatan tinggi'],
                ],
                'cluster_interpretation' => 'Klaster menggambarkan pengelompokan indikator statistik wilayah.',
                'silhouette_score' => 0.44,
                'davies_bouldin_index' => 0.81,
            ],
            'analyzed_at' => now()->subMinute(),
            'created_by' => $creator->id,
            'submitted_by' => $creator->id,
            'submitted_at' => now(),
        ]);

        $service = app(MlPublicationGovernanceService::class);
        $approved = $service->approvePublication($publication, $approver, 'Disetujui tanpa tiket pending');

        $this->assertSame(MlPublication::STATUS_APPROVED_PENDING_PUBLICATION, $approved->publication_status);
        $this->assertDatabaseHas('ml_publication_approvals', [
            'publication_id' => $publication->id,
            'status' => 'approved',
            'requested_by' => $creator->id,
            'decided_by' => $approver->id,
        ]);
    }

    public function test_farmer_controller_enforces_operator_scope_idor_and_rbac(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $regularUser = User::factory()->create(['role' => 'user']);
        $operatorWithoutAgency = User::factory()->create(['role' => 'operator']);
        $operatorA = User::factory()->create(['role' => 'operator']);

        $agencyA = Agency::query()->create([
            'kode_kantor' => 'INST-1101',
            'nama_kantor' => 'Dinas Pertanian Aceh Selatan',
            'domain_sistem' => 'pertanian',
            'regency_id' => $this->regencyA->id,
            'status_aktif' => true,
        ]);
        AgencyMember::query()->create([
            'id_kantor' => $agencyA->id,
            'id_user' => $operatorA->id,
            'jabatan' => 'Operator Data Pertanian',
            'status_keanggotaan' => 'aktif',
        ]);

        $farmerA = Farmer::query()->create([
            'kode_petani' => 'PTN-A1',
            'nama_petani' => 'Petani Wilayah A',
            'regency_id' => $this->regencyA->id,
            'status' => 'aktif',
        ]);
        $farmerB = Farmer::query()->create([
            'kode_petani' => 'PTN-B1',
            'nama_petani' => 'Petani Wilayah B',
            'regency_id' => $this->regencyB->id,
            'status' => 'aktif',
        ]);

        $landB = AgriculturalLand::query()->create([
            'commodity' => 'Padi',
            'area_size' => 2.5,
            'regency_id' => $this->regencyB->id,
            'location' => DB::raw("ST_GeomFromText('MULTIPOLYGON(((95.30 5.50, 95.32 5.50, 95.32 5.52, 95.30 5.52, 95.30 5.50)))', 4326)"),
        ]);

        // 1. Operator tanpa instansi aktif ditolak (403)
        Sanctum::actingAs($operatorWithoutAgency);
        $this->getJson('/api/v1/pertanian/petani')->assertStatus(403);
        $this->getJson("/api/v1/pertanian/petani/{$farmerA->id}")->assertStatus(403);

        // 2. Operator dengan instansi aktif hanya melihat wilayahnya & ditolak lintas wilayah
        Sanctum::actingAs($operatorA);
        $indexRes = $this->getJson('/api/v1/pertanian/petani')->assertOk();
        $ids = collect($indexRes->json('data'))->pluck('id')->all();
        $this->assertContains($farmerA->id, $ids);
        $this->assertNotContains($farmerB->id, $ids);

        $this->getJson("/api/v1/pertanian/petani/{$farmerB->id}")->assertStatus(403);

        // 3. Operator mengakses agricultural_lands lintas wilayah saat store/update ditolak (403)
        $this->postJson('/api/v1/pertanian/petani', [
            'kode_petani' => 'PTN-A2',
            'nama_petani' => 'Petani Baru A',
            'regency_id' => $this->regencyA->id,
            'agricultural_land_ids' => [$landB->id],
        ])->assertStatus(403);

        // 4. Admin memiliki akses sah
        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/pertanian/petani/{$farmerB->id}")->assertOk();

        // 5. User biasa tanpa hak akses ditolak (403)
        Sanctum::actingAs($regularUser);
        $this->getJson('/api/v1/pertanian/petani')->assertStatus(403);
        $this->getJson("/api/v1/pertanian/petani/{$farmerA->id}")->assertStatus(403);
    }
}
