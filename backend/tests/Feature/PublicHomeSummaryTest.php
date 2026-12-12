<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use App\Services\MlPublicationGovernanceService;
use App\Services\PublicHomeSummaryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicHomeSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian ringkasan publik PostgreSQL/PostGIS memerlukan koneksi pgsql.');
        }

        DB::beginTransaction();
        Cache::flush();
        Config::set('services.ml.url', 'http://ml-service:8001');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        Cache::flush();
        parent::tearDown();
    }

    private function adminHeaders(): array
    {
        $this->app['auth']->forgetGuards();
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();

        return [
            'Authorization' => 'Bearer '.$admin->createToken('home-summary-test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    public function test_publication_list_reports_schema_readiness_in_pagination_metadata(): void
    {
        $this->getJson('/api/v1/public/publications')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('meta.publication_schema_ready', true);
    }

    public function test_home_summary_returns_zero_metrics_when_database_and_ml_are_empty_even_if_ml_service_down(): void
    {
        // Clear any catalog/test rows within this rolled-back transaction to simulate empty DB.
        DB::table('ml_predictions')->delete();
        DB::table('ml_prediction_jobs')->delete();
        DB::table('ml_model_versions')->delete();
        DB::table('ml_models')->delete();
        DB::table('ml_targets')->delete();
        DB::table('ml_sectors')->delete();

        Http::fake([
            'http://ml-service:8001/ready' => function () {
                throw new ConnectionException('Connection refused');
            },
        ]);

        $response = $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.totals.sector_records', 0)
            ->assertJsonPath('data.totals.spatial_features', 0)
            ->assertJsonPath('data.totals.active_layers_with_data', 0)
            ->assertJsonPath('data.sectors.kependudukan.records_count', 0)
            ->assertJsonPath('data.sectors.kependudukan.total_penduduk', null)
            ->assertJsonPath('data.ml.service_status', 'unavailable')
            ->assertJsonPath('data.ml.publication_schema_ready', true)
            ->assertJsonPath('data.ml.active_models_count', 0)
            ->assertJsonPath('data.ml.sectors.kependudukan.has_active_model', false)
            ->assertJsonPath('data.ml.sectors.kependudukan.model', null)
            ->assertJsonPath('data.ml.sectors.kependudukan.latest_result', null);

        $this->assertNull($response->json('data.latest_updated_at'));
    }

    public function test_home_summary_reflects_live_database_data_cache_invalidation_filters_and_geojson(): void
    {
        Http::fake([
            'http://ml-service:8001/ready' => Http::response(['status' => 'degraded'], 503),
        ]);

        $headers = $this->adminHeaders();

        $this->postJson('/api/kependudukan/populations', [
            'wilayah' => 'Kota Banda Aceh',
            'kecamatan' => 'Kec. Baiturrahman',
            'jumlah_penduduk' => 35000,
            'luas_km2' => 4.5,
            'tahun' => 2026,
            'area' => [
                'type' => 'MultiPolygon',
                'coordinates' => [[[[95.30, 5.53], [95.34, 5.53], [95.34, 5.57], [95.30, 5.57], [95.30, 5.53]]]],
            ],
        ], $headers)->assertCreated();

        $this->postJson('/api/kesehatan/facilities', [
            'name' => 'RSUD Uji Publik',
            'type' => 'RS',
            'address' => 'Kota Banda Aceh',
            'location' => ['type' => 'Point', 'coordinates' => [95.32, 5.55]],
        ], $headers)->assertCreated();

        $this->postJson('/api/pendidikan/schools', [
            'name' => 'SMAN Uji Publik',
            'level' => 'SMA',
            'status' => 'Negeri',
            'location' => ['type' => 'Point', 'coordinates' => [95.325, 5.555]],
        ], $headers)->assertCreated();

        $this->postJson('/api/pertanian/lands', [
            'owner_name' => 'Rahasia Pemilik Lahan Home',
            'commodity' => 'Kopi Gayo',
            'area_size' => 15.5,
            'location' => [
                'type' => 'MultiPolygon',
                'coordinates' => [[[[96.80, 4.60], [96.84, 4.60], [96.84, 4.64], [96.80, 4.64], [96.80, 4.60]]]],
            ],
        ], $headers)->assertCreated();

        $this->postJson('/api/kebencanaan/incidents', [
            'disaster_type' => 'Banjir',
            'location_name' => 'Desa Uji Home',
            'regency' => 'Kota Banda Aceh',
            'occurred_at' => '2026-10-12',
            'impact_level' => 'Tinggi',
            'affected_people' => 120,
            'source_name' => 'BPBD Uji',
            'location' => ['type' => 'Point', 'coordinates' => [95.33, 5.56]],
        ], $headers)->assertCreated();

        $this->postJson('/api/kebencanaan/zones', [
            'zone_name' => 'Zona Uji Home',
            'disaster_type' => 'Banjir',
            'susceptibility_level' => 'Tinggi',
            'regency' => 'Kota Banda Aceh',
            'data_source' => 'BPBD Uji',
            'boundary' => [
                'type' => 'MultiPolygon',
                'coordinates' => [[[[95.31, 5.54], [95.35, 5.54], [95.35, 5.58], [95.31, 5.58], [95.31, 5.54]]]],
            ],
        ], $headers)->assertCreated();

        // Guest request without token
        $this->app['auth']->forgetGuards();

        $summaryRes = $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('data.sectors.kependudukan.records_count', 1)
            ->assertJsonPath('data.sectors.kependudukan.total_penduduk', 35000)
            ->assertJsonPath('data.sectors.kesehatan.records_count', 1)
            ->assertJsonPath('data.sectors.pendidikan.records_count', 1)
            ->assertJsonPath('data.sectors.pertanian.records_count', 1)
            ->assertJsonPath('data.sectors.kebencanaan.incidents_count', 1)
            ->assertJsonPath('data.sectors.kebencanaan.zones_count', 1)
            ->assertJsonPath('data.totals.active_layers_with_data', 6)
            ->assertJsonPath('data.totals.spatial_features', 6);

        $this->assertStringNotContainsString('Rahasia Pemilik Lahan Home', $summaryRes->getContent());
        $this->assertNotNull($summaryRes->json('data.latest_updated_at'));

        // Verify year filter excludes non-matching years
        $this->getJson('/api/public/home-summary?tahun=2025')
            ->assertOk()
            ->assertJsonPath('data.sectors.kependudukan.records_count', 0)
            ->assertJsonPath('data.sectors.kebencanaan.incidents_count', 0);

        // Verify cache invalidates automatically when another school is added
        $this->postJson('/api/pendidikan/schools', [
            'name' => 'SMPN Cache Check',
            'level' => 'SMP',
            'status' => 'Negeri',
            'location' => ['type' => 'Point', 'coordinates' => [95.33, 5.55]],
        ], $headers)->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('data.sectors.pendidikan.records_count', 2);

        // Verify all 6 public GeoJSON endpoints return the live features cleanly
        foreach (['schools', 'facilities', 'populations', 'lands', 'incidents', 'zones'] as $layer) {
            $geo = $this->getJson("/api/public/geojson/{$layer}")
                ->assertOk()
                ->assertJsonPath('type', 'FeatureCollection');
            $this->assertNotEmpty($geo->json('features'), "GeoJSON {$layer} must return live features");
        }
    }

    public function test_home_summary_shows_only_active_verified_ml_model_and_blocks_guest_admin_endpoints(): void
    {
        Http::fake([
            'http://ml-service:8001/ready' => Http::response(['status' => 'available'], 200),
        ]);

        $sector = MlSector::query()->firstOrCreate(
            ['slug' => 'kependudukan'],
            ['name' => 'Kependudukan', 'status' => 'ready']
        );
        $target = MlTarget::query()->firstOrCreate(
            ['sector_id' => $sector->id, 'slug' => 'population_cluster'],
            ['name' => 'Cluster kependudukan BPS', 'task_type' => 'clustering', 'status' => 'ready']
        );

        $dataset = Dataset::query()->create([
            'category' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'title' => 'Dataset Kependudukan Uji Home',
            'format' => 'csv',
            'original_name' => 'home.csv',
            'stored_path' => 'datasets/home.csv',
            'checksum' => str_repeat('9', 64),
            'size_bytes' => 128,
            'mime_type' => 'text/csv',
        ]);

        $datasetVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version_number' => 1,
            'format' => 'csv',
            'stored_path' => 'datasets/home.csv',
            'original_name' => 'home.csv',
            'checksum' => str_repeat('8', 64),
            'size_bytes' => 128,
            'mime_type' => 'text/csv',
            'status' => 'validated',
        ]);

        $model = MlModel::query()->create([
            'sector' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'name' => 'KMeans Kependudukan Aktif',
            'target' => 'population_cluster',
            'status' => 'active',
        ]);

        // Retired version whose predictions must NEVER be returned as active result
        $retiredVersion = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $datasetVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'pipeline_version' => '2.1.0',
            'algorithm' => 'K-Means',
            'version' => '0.9.0-retired',
            'artifact_path' => 'artifacts/kependudukan/old.joblib',
            'checksum' => str_repeat('0', 64),
            'framework' => 'scikit-learn',
            'status' => 'retired',
            'is_active' => false,
        ]);

        MlPredictionJob::query()->create([
            'job_uuid' => '99999999-9999-4999-8999-999999999999',
            'dataset_version_id' => $datasetVersion->id,
            'model_version_id' => $retiredVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'kependudukan',
            'period' => '2023',
            'status' => 'completed',
            'completed_at' => now()->subDay(),
            'result' => ['note' => 'expired'],
        ]);

        $activeVersion = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $datasetVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'pipeline_version' => '2.1.0',
            'algorithm' => 'K-Means',
            'version' => '2.1.0-verified',
            'artifact_path' => 'artifacts/kependudukan/active.joblib',
            'checksum' => str_repeat('1', 64),
            'framework' => 'scikit-learn',
            'metrics' => [
                'silhouette_score' => 0.4512,
                'davies_bouldin_index' => 0.812,
            ],
            'status' => 'active',
            'is_active' => true,
            'activated_at' => now(),
        ]);

        $activeJob = MlPredictionJob::query()->create([
            'job_uuid' => '88888888-8888-4888-8888-888888888888',
            'dataset_version_id' => $datasetVersion->id,
            'model_version_id' => $activeVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'sector' => 'kependudukan',
            'period' => '2026',
            'status' => 'completed',
            'completed_at' => now(),
            'result' => ['total_rows' => 1],
        ]);

        MlPrediction::query()->create([
            'prediction_job_id' => $activeJob->id,
            'dataset_version_id' => $datasetVersion->id,
            'model_version_id' => $activeVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'region_code' => '1171',
            'region_name' => 'Kota Banda Aceh',
            'period' => '2026',
            'prediction_type' => 'kependudukan_cluster',
            'output' => ['cluster_id' => 1],
        ]);

        PublicHomeSummaryService::invalidateCache();

        // Tahap 7C-4 invariant: MODEL ACTIVE DOES NOT AUTO-PUBLISH before passing Publication Governance!
        $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('data.ml.service_status', 'available')
            ->assertJsonPath('data.ml.published_publications_count', 0)
            ->assertJsonPath('data.ml.sectors.kependudukan.has_active_model', false)
            ->assertJsonPath('data.ml.sectors.kependudukan.has_published_result', false)
            ->assertJsonPath('data.ml.sectors.kependudukan.model', null);

        $maker = User::factory()->create();
        $maker->forceFill(['role' => 'admin_ml'])->save();
        $checker = User::factory()->create();
        $checker->forceFill(['role' => 'admin_ml'])->save();

        /** @var MlPublicationGovernanceService $pubGov */
        $pubGov = app(MlPublicationGovernanceService::class);
        $publication = $pubGov->createPublication($maker, [
            'model_version_id' => $activeVersion->id,
            'dataset_version_id' => $datasetVersion->id,
            'prediction_job_id' => $activeJob->id,
            'title' => 'Klaster Kependudukan Aceh 2026',
            'summary' => 'Ringkasan terpublikasi klaster kependudukan provinsi.',
            'data_period' => '2026',
            'data_source' => 'BPS Aceh',
            'methodology' => 'K-Means terstandarisasi pada 23 wilayah.',
            'limitations' => 'Label cluster bukan peringkat kesejahteraan atau tingkat risiko otomatis.',
            'evaluation_summary' => [
                'cluster_count' => 3,
                'centroids' => [['cluster_id' => 0], ['cluster_id' => 1], ['cluster_id' => 2]],
                'cluster_interpretation' => 'Klaster berdasarkan kepadatan dan pertumbuhan.',
                'silhouette_score' => 0.4512,
                'davies_bouldin_index' => 0.812,
            ],
            'public_payload' => ['region_count' => 1],
        ]);

        $pubGov->submitForPublication($publication, $maker);
        $publication = $pubGov->approvePublication($publication, $checker);

        // Still APPROVED_PENDING_PUBLICATION: must remain hidden from public!
        $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('data.ml.published_publications_count', 0);

        $publication = $pubGov->publishPublication($publication, $checker);

        $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('data.ml.service_status', 'available')
            ->assertJsonPath('data.ml.active_models_count', 1)
            ->assertJsonPath('data.ml.published_publications_count', 1)
            ->assertJsonPath('data.ml.sectors.kependudukan.has_active_model', true)
            ->assertJsonPath('data.ml.sectors.kependudukan.has_published_result', true)
            ->assertJsonPath('data.ml.sectors.kependudukan.model.version', '2.1.0-verified')
            ->assertJsonPath('data.ml.sectors.kependudukan.latest_result.publication_uuid', $publication->publication_uuid)
            ->assertJsonPath('data.ml.latest_publications.0.publication_status', MlPublication::STATUS_PUBLISHED);

        // Guest cannot access admin / ML / protected endpoints
        foreach ([
            '/api/v1/dashboard',
            '/api/v1/ml/summary',
            '/api/v1/ml/models',
            '/api/v1/ml/training-requests',
            '/api/v1/publications',
            '/api/v1/users',
        ] as $protectedRoute) {
            $this->getJson($protectedRoute)->assertUnauthorized();
        }
    }
}
