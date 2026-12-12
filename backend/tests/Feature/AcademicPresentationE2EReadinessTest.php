<?php

namespace Tests\Feature;

use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AcademicPresentationE2EReadinessTest extends TestCase
{
    private User $adminUser;
    private User $adminMlUser;
    private User $operatorUser;
    private User $analisUser;
    private User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian End-to-End Tahap 7C-5 hanya berjalan pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Config::set('services.ml.url', 'http://ml-service:8001');
        Config::set('services.ml.api_key', 'test-ml-secret');
        Http::fake([
            'http://ml-service:8001/ready*' => Http::response(['status' => 'degraded', 'targets' => []], 200),
        ]);

        $this->adminUser = $this->createUser('admin', 'e2e-admin@geoportal.local');
        $this->adminMlUser = $this->createUser('admin_ml', 'e2e-admin-ml@geoportal.local');
        $this->operatorUser = $this->createUser('operator', 'e2e-operator@geoportal.local');
        $this->analisUser = $this->createUser('analis', 'e2e-analis@geoportal.local');
        $this->regularUser = $this->createUser('user', 'e2e-user@geoportal.local');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function createUser(string $role, string $email): User
    {
        $user = User::query()->create([
            'name' => strtoupper($role) . ' E2E User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
        ]);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function tokenFor(User $user): string
    {
        $this->app['auth']->forgetGuards();

        return $user->createToken('e2e-test-' . $user->role)->plainTextToken;
    }

    public function test_scenario_a_public_user_flow_home_analytics_regions_and_webgis(): void
    {
        // 1. Public Home summary
        $this->getJson('/api/public/home-summary')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonStructure([
                'data' => [
                    'sectors' => ['kependudukan', 'kesehatan', 'pendidikan', 'pertanian', 'kebencanaan'],
                    'geojson_layers',
                    'ml' => ['published_publications_count', 'latest_publications'],
                ],
            ]);

        // 2. Public Analytics overview + filters & all five sector endpoints
        $this->getJson('/api/v1/public/analytics/overview?sector=kependudukan&tahun=2024')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.filters.sector', 'kependudukan');

        foreach (['kependudukan', 'pendidikan', 'pertanian', 'kesehatan', 'kebencanaan'] as $sector) {
            $this->getJson("/api/v1/public/analytics/{$sector}")
                ->assertOk()
                ->assertJsonPath('status', 'success')
                ->assertJsonPath('data.sector', $sector)
                ->assertJsonStructure([
                    'data' => [
                        'summary',
                        'historical_statistics',
                        'ml_analyses' => ['clustering', 'forecast', 'classification_and_regression'],
                        'published_publications',
                    ],
                ]);
        }

        // 3. WebGIS public layer catalog & GeoJSON infrastructure endpoints + region filters
        $this->getJson('/api/v1/public/gis/layers')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        foreach (['schools', 'facilities', 'populations', 'lands', 'incidents', 'zones'] as $layer) {
            $this->getJson("/api/public/geojson/{$layer}")
                ->assertOk()
                ->assertJsonPath('type', 'FeatureCollection');
        }

        $this->getJson('/api/v1/regions/provinces')->assertOk()->assertJsonPath('status', 'success');
        $this->getJson('/api/v1/regions/regencies')->assertOk()->assertJsonPath('status', 'success');
        $this->getJson('/api/v1/regions/hierarchy')->assertOk()->assertJsonPath('status', 'success');
        $this->getJson('/api/v1/regions/geojson?level=regencies')->assertOk()->assertJsonPath('type', 'FeatureCollection');
    }

    public function test_scenario_b_admin_dashboard_monitoring_readonly_and_blocked_from_ml_mutations(): void
    {
        $adminToken = $this->tokenFor($this->adminUser);

        $this->withToken($adminToken)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->withToken($adminToken)
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.governance_summary.read_only', true)
            ->assertJsonCount(5, 'data.sectors')
            ->assertJsonCount(6, 'data.targets');

        $this->withToken($adminToken)
            ->getJson('/api/v1/publications')
            ->assertOk();

        // Admin biasa dilarang mengakses workspace/mutasi Admin ML maupun mutasi publikasi ML
        foreach ([
            '/api/v1/ml/summary',
            '/api/v1/ml/training-center/overview',
            '/api/v1/ml/models',
            '/api/v1/ml/publications',
            '/api/v1/datasets',
            '/api/v1/audit-logs',
        ] as $mlOnlyGetRoute) {
            $this->app['auth']->forgetGuards();
            $this->withToken($adminToken)->getJson($mlOnlyGetRoute)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->postJson('/api/v1/ml/publications', [])->assertForbidden();
    }

    public function test_scenario_c_admin_ml_workspace_registry_detail_and_publication_governance(): void
    {
        $sector = MlSector::query()->where('slug', 'kependudukan')->firstOrFail();
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();
        $model = MlModel::query()->firstOrCreate(
            ['sector' => 'kependudukan', 'target' => 'population_cluster'],
            [
                'sector_id' => $sector->id,
                'target_id' => $target->id,
                'task_type' => $target->task_type,
                'name' => $target->name,
                'status' => 'registered',
            ]
        );

        $version = new MlModelVersion([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version' => 'v1.0.0-e2e',
            'framework' => 'scikit-learn',
            'algorithm' => 'K-Means',
            'pipeline_version' => '2.1.0',
            'artifact_path' => 'artifacts/kependudukan/e2e.joblib',
            'checksum' => hash('sha256', 'e2e-artifact-' . Str::uuid()),
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
        ]);
        $version->save();

        $mlToken = $this->tokenFor($this->adminMlUser);

        $this->withToken($mlToken)->getJson('/api/v1/ml/summary')->assertOk();
        $this->withToken($mlToken)->getJson('/api/v1/ml/training-center/overview')->assertOk();
        $this->withToken($mlToken)->getJson('/api/v1/ml/models')->assertOk();

        // Verifies MlModelController::show() fix (selects `algorithms` instead of non-existent `default_algorithm`)
        $this->withToken($mlToken)
            ->getJson("/api/v1/ml/models/{$model->id}")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.target_ref.slug', 'population_cluster');

        $this->withToken($mlToken)
            ->getJson('/api/v1/ml/publications')
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_scenario_d_unauthorized_and_regular_user_blocked_401_and_403(): void
    {
        $protectedRoutes = [
            ['GET', '/api/v1/dashboard/ml-monitoring'],
            ['GET', '/api/v1/dashboard/ml-monitoring/training-jobs'],
            ['GET', '/api/v1/ml/readiness'],
            ['GET', '/api/v1/ml/results'],
            ['GET', '/api/v1/ml/predictions'],
            ['GET', '/api/v1/ml/models'],
            ['GET', '/api/v1/ml/summary'],
            ['GET', '/api/v1/ml/publications'],
            ['POST', '/api/v1/ml/publications'],
            ['GET', '/api/v1/publications'],
            ['GET', '/api/v1/datasets'],
            ['GET', '/api/v1/individu'],
        ];

        // 1. Unauthenticated guests must receive 401
        foreach ($protectedRoutes as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $this->json($method, $uri)->assertUnauthorized();
        }

        // 2. Regular 'user' accounts must receive 403 on monitoring, ML, publications, datasets, and sensitive PII
        $userToken = $this->tokenFor($this->regularUser);
        foreach ($protectedRoutes as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $this->withToken($userToken)->json($method, $uri)->assertForbidden();
        }
    }

    public function test_six_canonical_targets_and_algorithms_match_mandated_architecture(): void
    {
        $expected = [
            'population_cluster' => ['sector' => 'kependudukan', 'algorithms' => ['K-Means']],
            'population_forecast' => ['sector' => 'kependudukan', 'algorithms' => ['SARIMAX']],
            'education_indicator_rf' => ['sector' => 'pendidikan', 'algorithms' => ['RandomForestRegressor', 'RandomForestClassifier']],
            'agriculture_region_cluster' => ['sector' => 'pertanian', 'algorithms' => ['K-Means']],
            'health_region_cluster' => ['sector' => 'kesehatan', 'algorithms' => ['K-Means']],
            'disaster_risk_classification' => ['sector' => 'kebencanaan', 'algorithms' => ['RandomForestClassifier']],
        ];

        $activeTargets = MlTarget::query()
            ->with('sector:id,slug')
            ->where('status', '!=', 'deprecated')
            ->orderBy('id')
            ->get()
            ->keyBy('slug');

        $this->assertCount(6, $activeTargets);
        foreach ($expected as $slug => $spec) {
            $target = $activeTargets->get($slug);
            $this->assertNotNull($target, "Target kanonik {$slug} wajib terdaftar.");
            $this->assertSame($spec['sector'], $target->sector?->slug);
            $this->assertSame($spec['algorithms'], $target->algorithms);
        }
    }
}
