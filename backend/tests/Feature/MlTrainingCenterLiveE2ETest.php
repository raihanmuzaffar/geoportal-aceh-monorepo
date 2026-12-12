<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\MlModelVersion;
use App\Models\MlTrainingJob;
use App\Models\User;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Live Docker-internal End-to-End integration test against geoportal_test + Database Queue + live geoportal-ml FastAPI.
 * Guarded by ML_LIVE_E2E=true so offline CI phpunit remains deterministic while live E2E exercises real FastAPI & .joblib artifacts.
 */
class MlTrainingCenterLiveE2ETest extends TestCase
{
    /** @var array<int, string> */
    private array $createdCandidateUuids = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ML_LIVE_E2E') !== 'true' && env('ML_LIVE_E2E') !== 'true') {
            $this->markTestSkipped('Set ML_LIVE_E2E=true to execute live geoportal-ml Docker container integration E2E.');
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Live E2E membutuhkan PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        $this->assertNotEmpty(config('services.ml.url'));
        $this->assertNotEmpty(config('services.ml.api_key'));

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
        Storage::fake('local');
        Config::set('queue.default', 'database');
        Config::set('services.ml.enforce_maker_checker', false);
        Config::set('services.ml.max_concurrent_training_jobs', 2);
    }

    protected function tearDown(): void
    {
        // Notify cleanup marker path without touching existing legacy artifacts
        foreach ($this->createdCandidateUuids as $uuid) {
            if ($uuid !== '') {
                fwrite(STDOUT, "\n[LIVE_E2E_CANDIDATE_UUID] {$uuid}\n");
            }
        }

        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function syntheticKependudukanTestFixtureCsv(): string
    {
        $lines = [
            'kode_wilayah,nama_wilayah,tahun,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen',
        ];
        $regions = [
            ['1101', 'Kabupaten Simeulue'],
            ['1102', 'Kabupaten Aceh Singkil'],
            ['1103', 'Kabupaten Aceh Selatan'],
            ['1104', 'Kabupaten Aceh Tenggara'],
            ['1105', 'Kabupaten Aceh Timur'],
            ['1106', 'Kabupaten Aceh Tengah'],
            ['1107', 'Kabupaten Aceh Barat'],
            ['1108', 'Kabupaten Aceh Besar'],
            ['1109', 'Kabupaten Pidie'],
            ['1110', 'Kabupaten Bireuen'],
            ['1111', 'Kabupaten Aceh Utara'],
            ['1112', 'Kabupaten Aceh Barat Daya'],
            ['1113', 'Kabupaten Gayo Lues'],
            ['1114', 'Kabupaten Aceh Tamiang'],
            ['1115', 'Kabupaten Nagan Raya'],
            ['1116', 'Kabupaten Aceh Jaya'],
            ['1117', 'Kabupaten Bener Meriah'],
            ['1118', 'Kabupaten Pidie Jaya'],
            ['1171', 'Kota Banda Aceh'],
            ['1172', 'Kota Sabang'],
            ['1173', 'Kota Langsa'],
            ['1174', 'Kota Lhokseumawe'],
            ['1175', 'Kota Subulussalam'],
        ];

        foreach ($regions as $index => [$code, $name]) {
            $population = 100000 + (12500 * $index);
            $density = 25.0 + (11.25 * $index);
            $growth = 0.25 + (0.18 * ($index % 7));
            $lines[] = sprintf(
                '%s,%s,2024,%d,%.2f,%.2f',
                $code,
                $name,
                $population,
                $density,
                $growth,
            );
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    public function test_live_full_pipeline_laravel_queue_fastapi_artifact_registry_and_comparison(): void
    {
        // Tahap B: Authentication & RBAC check across non-admin_ml roles
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);
        $user = User::factory()->create(['role' => 'user']);

        $this->getJson('/api/v1/ml/training-center/overview')->assertUnauthorized();
        foreach ([$admin, $operator, $user] as $nonMl) {
            $this->actingAs($nonMl, 'sanctum')->getJson('/api/v1/ml/training-center/overview')->assertForbidden();
            $this->actingAs($nonMl, 'sanctum')->getJson('/api/v1/ml/datasets/eligible')->assertForbidden();
            $this->actingAs($nonMl, 'sanctum')->postJson('/api/v1/ml/training-requests', [])->assertForbidden();
        }

        // Tahap C: Upload synthetic fixture values, validate, approve on geoportal_test
        $csvContent = $this->syntheticKependudukanTestFixtureCsv();
        $fixtureLabel = 'TEST_FIXTURE_NOT_OFFICIAL_DATA';
        $up = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => "{$fixtureLabel}: Population clustering Live E2E",
            'source' => $fixtureLabel,
            'source_organization' => $fixtureLabel,
            'source_reference' => $fixtureLabel,
            'source_verified' => true,
            'license_basis' => 'Synthetic test fixture, not for publication',
            'period_year' => 2024,
            'region_scope' => "{$fixtureLabel}, Aceh region codes with synthetic feature values",
            'geographic_level' => 'regency',
            'region_code_scheme' => 'bps',
            'file' => UploadedFile::fake()->createWithContent('TEST_FIXTURE_NOT_OFFICIAL_DATA_population_cluster.csv', $csvContent),
        ])->assertStatus(201);

        $versionId = (int) $up->json('data.version.id');
        $version = DatasetVersion::query()->findOrFail($versionId);
        $this->assertSame(hash('sha256', $csvContent), $version->checksum);
        $this->assertStringContainsString($fixtureLabel, $version->dataset->title);

        // Cannot train before validation & approval
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
                'target_slug' => 'population_cluster',
                'auto_approve' => true,
            ])
            ->assertStatus(422);

        $val = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate")
            ->assertOk();
        $this->assertSame('passed', $val->json('data.status'));
        $this->assertFalse((bool) $val->json('data.data_quality_report.pii_detection.detected'));

        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$versionId}/approve", [
                'source_organization' => $fixtureLabel,
                'source_reference' => $fixtureLabel,
                'source_verified' => true,
                'license_basis' => 'Synthetic test fixture, not for publication',
            ])
            ->assertOk();

        // Tahap I: Verify all 6 targets & eligibility status
        $overview = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/training-center/overview')
            ->assertOk();
        $this->assertSame(6, $overview->json('data.targets_total'));
        $this->assertSame(1, $overview->json('data.targets_eligible'));

        $eligibleList = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/datasets/eligible?sector=kependudukan&target_slug=population_cluster')
            ->assertOk();
        $this->assertCount(1, $eligibleList->json('data'));
        $this->assertSame(hash('sha256', $csvContent), $eligibleList->json('data.0.checksum'));

        // Tahap D + E + F: Experiment 1 (K=3, evaluate_k_candidates=true) queued on DB -> Queue Worker -> LIVE FastAPI
        $exp1Req = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
                'target_slug' => 'population_cluster',
                'algorithm' => 'K-Means',
                'reason' => 'Live E2E Experiment 1 (K=3)',
                'auto_approve' => true,
                'parameters' => [
                    'n_clusters' => 3,
                    'init' => 'k-means++',
                    'n_init' => 50,
                    'max_iter' => 300,
                    'random_state' => 42,
                    'use_standard_scaler' => true,
                    'evaluate_k_candidates' => true,
                ],
            ])
            ->assertStatus(202);

        $job1Id = (int) $exp1Req->json('data.jobs.0.id');
        $job1 = MlTrainingJob::query()->findOrFail($job1Id);
        $this->assertSame('QUEUED', $job1->lifecycle_status);
        $this->createdCandidateUuids[] = $job1->job_uuid;

        // Run real Database Queue worker against live geoportal-ml FastAPI container
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $job1Res = $this->actingAs($adminMl, 'sanctum')
            ->getJson("/api/v1/ml/training-jobs/{$job1Id}")
            ->assertOk();
        $this->assertSame('COMPLETED', $job1Res->json('data.lifecycle_status'));
        $this->assertNotNull($job1Res->json('data.candidate_model_version_id'));

        $metrics1 = $job1Res->json('data.result.metrics');
        $this->assertNotNull($metrics1['inertia'] ?? null);
        $this->assertNotNull($metrics1['silhouette_score'] ?? null);
        $this->assertNotNull($metrics1['davies_bouldin_index'] ?? null);
        $this->assertNotNull($metrics1['calinski_harabasz_score'] ?? null);
        $this->assertNotNull($metrics1['mean_ari'] ?? null);
        $this->assertCount(3, $metrics1['centroids_original'] ?? []);
        $this->assertCount(3, $metrics1['centroids_standardized'] ?? []);
        $this->assertCount(23, $metrics1['assignments'] ?? []);
        $this->assertCount(5, $metrics1['candidate_k_evaluations'] ?? []);
        $this->assertNull($metrics1['regency_coverage']['complete_23_regencies'] ?? null);

        // Verify ModelVersion saved as non-active candidate with exact SHA256
        $cand1 = MlModelVersion::query()->findOrFail((int) $job1Res->json('data.candidate_model_version_id'));
        $this->assertFalse((bool) $cand1->is_active);
        $this->assertSame('candidate', $cand1->status);
        $this->assertSame(64, strlen((string) $cand1->checksum));
        $this->assertSame($job1->job_uuid, $cand1->version);

        // Probe live FastAPI candidate inference directly (without activating!) to prove .joblib bundle on disk works
        $mlUrl = rtrim((string) config('services.ml.url'), '/');
        $mlKey = (string) config('services.ml.api_key');
        $probe = Http::withHeaders(['X-ML-API-Key' => $mlKey])
            ->timeout(5)
            ->post($mlUrl . '/api/ml/kependudukan/cluster-by-version', [
                'candidate_id' => $cand1->version,
                'jumlah_penduduk' => 100000,
                'kepadatan_penduduk_per_km2' => 25.0,
                'laju_pertumbuhan_penduduk_persen' => 0.25,
            ]);
        $this->assertSame(200, $probe->status());
        $this->assertIsInt($probe->json('data.cluster_id'));

        // Tahap H: Experiment 2 (K=4, init='random', seed=77) on exact same dataset + compare
        $exp2Req = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
                'target_slug' => 'population_cluster',
                'algorithm' => 'K-Means',
                'reason' => 'Live E2E Experiment 2 (K=4 random)',
                'auto_approve' => true,
                'parameters' => [
                    'n_clusters' => 4,
                    'init' => 'random',
                    'n_init' => 30,
                    'max_iter' => 300,
                    'random_state' => 77,
                    'use_standard_scaler' => true,
                    'evaluate_k_candidates' => false,
                ],
            ])
            ->assertStatus(202);

        $job2Id = (int) $exp2Req->json('data.jobs.0.id');
        $job2 = MlTrainingJob::query()->findOrFail($job2Id);
        $this->createdCandidateUuids[] = $job2->job_uuid;

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $job2Res = $this->actingAs($adminMl, 'sanctum')
            ->getJson("/api/v1/ml/training-jobs/{$job2Id}")
            ->assertOk();
        $this->assertSame('COMPLETED', $job2Res->json('data.lifecycle_status'));
        $cand2Id = (int) $job2Res->json('data.candidate_model_version_id');
        $this->assertNotSame($cand1->id, $cand2Id);

        $compare = $this->actingAs($adminMl, 'sanctum')
            ->getJson("/api/v1/ml/experiments/compare?target_slug=population_cluster&version_ids[]={$cand1->id}&version_ids[]={$cand2Id}")
            ->assertOk();
        $this->assertTrue((bool) $compare->json('data.dataset_comparable'));
        $this->assertCount(2, $compare->json('data.experiments'));

        // Tahap G: Cooperative cancel sent BEFORE queued worker picks up Job 3 -> FastAPI cancels cleanly, no artifact created
        $exp3Req = $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/training-requests', [
                'dataset_version_id' => $versionId,
                'target_slug' => 'population_cluster',
                'algorithm' => 'K-Means',
                'reason' => 'Live E2E Cancellation Probe',
                'auto_approve' => true,
                'parameters' => [
                    'n_clusters' => 5,
                    'random_state' => 99,
                    'use_standard_scaler' => true,
                    'evaluate_k_candidates' => false,
                ],
            ])
            ->assertStatus(202);

        $job3Id = (int) $exp3Req->json('data.jobs.0.id');
        $job3 = MlTrainingJob::query()->findOrFail($job3Id);
        $this->createdCandidateUuids[] = $job3->job_uuid;

        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/training-jobs/{$job3Id}/cancel")
            ->assertOk();

        // Also test live FastAPI runtime cancel status persistence directly
        $cancelProbe = Http::withHeaders(['X-ML-API-Key' => $mlKey])
            ->timeout(5)
            ->post($mlUrl . '/api/ml/training/cancel/' . $job3->job_uuid);
        $this->assertSame(200, $cancelProbe->status());
        $this->assertTrue((bool) $cancelProbe->json('data.cancel_requested'));

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $job3->refresh();
        $this->assertSame('CANCELLED', $job3->lifecycle_status);
        $this->assertNull($job3->candidate_model_version_id);

        // Verify AuditLogs recorded
        $this->assertGreaterThanOrEqual(2, AuditLog::query()->where('action', 'training.completed')->count());
        $this->assertGreaterThanOrEqual(1, AuditLog::query()->where('action', 'training.cancel')->count());
    }
}
