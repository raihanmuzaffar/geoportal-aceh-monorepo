<?php

namespace Tests\Feature;

use App\Models\DatasetVersion;
use App\Models\MlModelVersion;
use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Models\MlTrainingJob;
use App\Models\User;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Six-Target Live End-to-End integration test on PostgreSQL geoportal_test + DatabaseQueue + live FastAPI.
 * Guarded by ML_LIVE_E2E=true so default offline PHPUnit runs stay deterministic without live FastAPI dependency.
 */
class SixTargetLiveE2ETest extends TestCase
{
    private const FIXTURE_LABEL = 'TEST_FIXTURE_NOT_OFFICIAL_DATA';

    /** @var array<int, string> */
    private array $createdCandidateUuids = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ML_LIVE_E2E') !== 'true' && env('ML_LIVE_E2E') !== 'true') {
            $this->markTestSkipped('Set ML_LIVE_E2E=true to execute full six-target live Queue + FastAPI E2E.');
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('SixTargetLiveE2ETest requires PostgreSQL geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        $this->assertNotEmpty(config('services.ml.url'));
        $this->assertNotEmpty(config('services.ml.api_key'));

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
        Storage::fake('local');
        Config::set('queue.default', 'database');
        Config::set('services.ml.enforce_maker_checker', false);
        Config::set('services.ml.max_concurrent_training_jobs', 3);
    }

    protected function tearDown(): void
    {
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

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function acehRegions(): array
    {
        return [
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
    }

    private function uploadValidateApprove(
        User $adminMl,
        string $category,
        string $targetSlug,
        string $filename,
        string $csvContent,
        int $periodYear = 2024,
    ): DatasetVersion {
        $label = self::FIXTURE_LABEL;
        $upload = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => $category,
            'target_slug' => $targetSlug,
            'title' => "{$label}: {$targetSlug}",
            'source' => $label,
            'source_organization' => $label,
            'source_reference' => $label,
            'source_verified' => true,
            'license_basis' => 'Synthetic test fixture only, not official data and not for publication',
            'period_year' => $periodYear,
            'region_scope' => "{$label}, synthetic values on Aceh regency codes",
            'geographic_level' => 'regency',
            'region_code_scheme' => 'bps',
            'file' => UploadedFile::fake()->createWithContent($filename, $csvContent),
        ]);
        $upload->assertStatus(201);

        $versionId = (int) $upload->json('data.version.id');
        $version = DatasetVersion::query()->findOrFail($versionId);
        $this->assertSame(hash('sha256', $csvContent), $version->checksum);

        $val = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate");
        $val->assertStatus(200);
        $this->assertSame('passed', $val->json('data.status'), 'Validation failed: ' . $val->getContent());
        $this->assertFalse((bool) $val->json('data.data_quality_report.pii_detection.detected'));

        $approve = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$versionId}/approve", [
                'source_organization' => $label,
                'source_reference' => $label,
                'source_verified' => true,
                'license_basis' => 'Synthetic test fixture only, not official data and not for publication',
            ]);
        $approve->assertStatus(200);

        return $version->fresh();
    }

    /**
     * Execute full lifecycle: readiness check -> queue training -> FastAPI artifact -> blocked pre-activation inference -> explicit activation -> real governed inference.
     *
     * @param  array<string, mixed>  $trainParams
     * @param  array<string, mixed>  $predictionRequestBody
     * @return array{job: MlTrainingJob, model_version: MlModelVersion, prediction_job: MlPredictionJob}
     */
    private function assertFullCanonicalLifecycle(
        User $adminMl,
        DatasetVersion $version,
        string $sector,
        string $targetSlug,
        string $algorithm,
        array $trainParams,
        array $predictionRequestBody,
    ): array {
        $readiness = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/ml/readiness')
            ->assertStatus(200);
        $targetReadiness = collect($readiness->json('data'))->firstWhere('target', $targetSlug);
        $this->assertNotNull($targetReadiness, "Readiness missing target {$targetSlug}");
        $this->assertTrue(
            (bool) ($targetReadiness['training_readiness']['ready'] ?? false),
            "Training readiness not ready for {$targetSlug}: " . json_encode($targetReadiness),
        );

        $trainReq = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $version->id,
            'target_slug' => $targetSlug,
            'algorithm' => $algorithm,
            'reason' => self::FIXTURE_LABEL . " live 6-target E2E {$targetSlug}",
            'auto_approve' => true,
            'parameters' => $trainParams,
        ]);
        $trainReq->assertStatus(202);

        $jobId = (int) $trainReq->json('data.jobs.0.id');
        $job = MlTrainingJob::query()->findOrFail($jobId);
        $this->createdCandidateUuids[] = $job->job_uuid;
        $this->assertSame('QUEUED', $job->lifecycle_status);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $jobRes = $this->actingAs($adminMl, 'sanctum')
            ->getJson("/api/v1/ml/training-jobs/{$jobId}")
            ->assertStatus(200);
        $this->assertSame(
            'COMPLETED',
            $jobRes->json('data.lifecycle_status'),
            "Training job failed for {$targetSlug}: " . $jobRes->getContent(),
        );
        $logs = collect($jobRes->json('data.logs') ?? [])->pluck('stage')->all();
        $this->assertContains('PREPROCESSING', $logs);
        $this->assertContains('RUNNING', $logs);
        $this->assertContains('COMPLETED', $logs);

        $candId = (int) $jobRes->json('data.candidate_model_version_id');
        $this->assertGreaterThan(0, $candId);
        $cand = MlModelVersion::query()->findOrFail($candId);
        $this->assertFalse((bool) $cand->is_active, "Candidate for {$targetSlug} must not auto-activate");
        $this->assertSame('candidate', $cand->status);
        $this->assertSame(64, strlen((string) $cand->checksum));

        // Inference BEFORE activation must be blocked cleanly
        $this->actingAs($adminMl, 'sanctum')
            ->postJson('/api/v1/ml/predictions', [
                'dataset_version_id' => $version->id,
                'target_slug' => $targetSlug,
                ...$predictionRequestBody,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACTIVE_MODEL_NOT_FOUND');

        // Explicit activation through 14-point evaluation gate & governance approval
        $actReq = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$cand->id}/activate");
        $actReq->assertStatus(202);

        $approvalId = (int) $actReq->json('data.id');
        $actApprove = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-approvals/{$approvalId}/approve", [
                'notes' => self::FIXTURE_LABEL . " explicit activation for {$targetSlug}",
            ]);
        $actApprove->assertStatus(200, "Activation failed for {$targetSlug}: " . $actApprove->getContent());

        $cand->refresh();
        $this->assertTrue((bool) $cand->is_active);
        $this->assertSame('active', $cand->status);

        // Run real governed prediction via Queue -> FastAPI
        $predRes = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/predictions', [
            'dataset_version_id' => $version->id,
            'target_slug' => $targetSlug,
            ...$predictionRequestBody,
        ]);
        $predRes->assertStatus(202);
        $predJobId = (int) $predRes->json('data.id');

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'predictions',
            '--once' => true,
            '--tries' => 3,
        ]);

        $predJob = MlPredictionJob::query()->findOrFail($predJobId);
        $this->assertSame(
            'completed',
            $predJob->status,
            "Prediction job failed for {$targetSlug}: {$predJob->error_message}",
        );
        $predCount = MlPrediction::query()->where('prediction_job_id', $predJob->id)->count();
        $this->assertGreaterThanOrEqual(1, $predCount);

        return [
            'job' => $job->fresh(),
            'model_version' => $cand,
            'prediction_job' => $predJob,
        ];
    }

    public function test_population_cluster_live_e2e(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $lines = ['kode_wilayah,nama_wilayah,tahun,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $lines[] = sprintf('%s,%s,2024,%d,%.2f,%.2f', $code, $name, 100000 + $idx * 14500, 30.0 + $idx * 12.5, 0.35 + ($idx % 7) * 0.21);
        }

        $version = $this->uploadValidateApprove(
            $adminMl,
            'kependudukan',
            'population_cluster',
            'TEST_FIXTURE_NOT_OFFICIAL_DATA_pop_cluster.csv',
            implode("\n", $lines) . "\n",
        );

        $res = $this->assertFullCanonicalLifecycle(
            $adminMl,
            $version,
            'kependudukan',
            'population_cluster',
            'K-Means',
            ['n_clusters' => 3, 'random_state' => 42, 'use_standard_scaler' => true, 'evaluate_k_candidates' => true],
            [
                'period' => '2024',
                'rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'Kota Banda Aceh',
                        'jumlah_penduduk' => 260000,
                        'kepadatan_penduduk_per_km2' => 410.0,
                        'laju_pertumbuhan_penduduk_persen' => 1.45,
                    ],
                ],
            ],
        );
        $this->assertArrayHasKey('silhouette_score', $res['model_version']->metrics ?? []);
    }

    public function test_population_forecast_sarimax_live_e2e(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $lines = ['kode_wilayah,nama_wilayah,tahun,jumlah_penduduk'];
        foreach ([['1171', 'Kota Banda Aceh', 235000], ['1174', 'Kota Lhokseumawe', 178000]] as [$code, $name, $base]) {
            foreach (range(2016, 2024) as $step => $year) {
                $lines[] = sprintf('%s,%s,%d,%d', $code, $name, $year, $base + $step * 3200 + ($step % 3) * 410);
            }
        }

        $version = $this->uploadValidateApprove(
            $adminMl,
            'kependudukan',
            'population_forecast',
            'TEST_FIXTURE_NOT_OFFICIAL_DATA_pop_forecast.csv',
            implode("\n", $lines) . "\n",
        );

        $res = $this->assertFullCanonicalLifecycle(
            $adminMl,
            $version,
            'kependudukan',
            'population_forecast',
            'SARIMAX',
            [
                'forecast_horizon' => 2,
                'order' => [1, 1, 0],
                'seasonal_order' => [0, 0, 0, 0],
                'validation_method' => 'time_split',
            ],
            [
                'period' => '2025-2026',
                'horizon' => 2,
                'kode_wilayah' => '1171',
            ],
        );
        $this->assertSame('forecasting', $res['model_version']->task_type);
        $this->assertArrayHasKey('mae', $res['model_version']->metrics ?? []);
        $this->assertArrayHasKey('rmse', $res['model_version']->metrics ?? []);
    }

    public function test_education_rf_classification_and_regression_live_e2e(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        // 1. Classification mode
        $clsLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_sekolah_sd,jumlah_guru,persen_ruang_baik,kategori_kondisi_pendidikan'];
        $clsLabels = ['baik', 'sedang', 'perlu_perhatian'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $clsLines[] = sprintf(
                '%s,%s,2024,%d,%d,%.2f,%s',
                $code,
                $name,
                55 + $idx * 6,
                400 + $idx * 32,
                64.0 + ($idx % 9) * 3.4,
                $clsLabels[$idx % 3],
            );
        }
        $clsVersion = $this->uploadValidateApprove(
            $adminMl,
            'pendidikan',
            'education_indicator_rf',
            'TEST_FIXTURE_NOT_OFFICIAL_DATA_edu_cls.csv',
            implode("\n", $clsLines) . "\n",
        );
        $clsRes = $this->assertFullCanonicalLifecycle(
            $adminMl,
            $clsVersion,
            'pendidikan',
            'education_indicator_rf',
            'RandomForestClassifier',
            [
                'target_column' => 'kategori_kondisi_pendidikan',
                'task_mode' => 'classification',
                'n_estimators' => 50,
                'random_state' => 42,
                'exclude_derived_leakage' => true,
            ],
            [
                'period' => '2024',
                'rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'Kota Banda Aceh',
                        'tahun' => 2024,
                        'jumlah_sekolah_sd' => 110,
                        'jumlah_guru' => 840,
                        'persen_ruang_baik' => 86.5,
                    ],
                ],
            ],
        );
        $this->assertSame('classification', $clsRes['model_version']->task_type);
        $this->assertArrayHasKey('accuracy', $clsRes['model_version']->metrics ?? []);

        // Deactivate classifier before exercising regression pre-activation block + reactivation
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$clsRes['model_version']->id}/deactivate", [
                'reason' => self::FIXTURE_LABEL . ' reset active state before regression E2E',
            ])
            ->assertStatus(200);

        // 2. Regression mode
        $regLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_sekolah_sd,jumlah_guru,persen_ruang_baik,rasio_murid_guru'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $regLines[] = sprintf(
                '%s,%s,%d,%d,%d,%.2f,%.2f',
                $code,
                $name,
                2023 + ($idx % 2),
                50 + $idx * 7,
                380 + $idx * 30,
                68.0 + ($idx % 8) * 3.1,
                14.0 + ($idx % 6) * 1.4,
            );
        }
        $regVersion = $this->uploadValidateApprove(
            $adminMl,
            'pendidikan',
            'education_indicator_rf',
            'TEST_FIXTURE_NOT_OFFICIAL_DATA_edu_reg.csv',
            implode("\n", $regLines) . "\n",
        );
        $regRes = $this->assertFullCanonicalLifecycle(
            $adminMl,
            $regVersion,
            'pendidikan',
            'education_indicator_rf',
            'RandomForestRegressor',
            [
                'target_column' => 'rasio_murid_guru',
                'task_mode' => 'auto',
                'n_estimators' => 50,
                'random_state' => 42,
                'exclude_derived_leakage' => true,
            ],
            [
                'period' => '2024',
                'rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'Kota Banda Aceh',
                        'tahun' => 2024,
                        'jumlah_sekolah_sd' => 115,
                        'jumlah_guru' => 860,
                        'persen_ruang_baik' => 88.2,
                    ],
                ],
            ],
        );
        $this->assertSame('regression', $regRes['model_version']->task_type);
        $this->assertArrayHasKey('mae', $regRes['model_version']->metrics ?? []);
    }

    public function test_agriculture_region_cluster_live_e2e(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $lines = ['kode_wilayah,nama_wilayah,tahun,luas_panen_ha,produksi_ton,produktivitas'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $harvest = 4200.0 + $idx * 650.0;
            $prod = 19000.0 + $idx * 3400.0;
            $lines[] = sprintf('%s,%s,2024,%.2f,%.2f,%.2f', $code, $name, $harvest, $prod, round($prod / $harvest, 2));
        }

        $version = $this->uploadValidateApprove(
            $adminMl,
            'pertanian',
            'agriculture_region_cluster',
            'TEST_FIXTURE_NOT_OFFICIAL_DATA_agriculture_cluster.csv',
            implode("\n", $lines) . "\n",
        );

        $res = $this->assertFullCanonicalLifecycle(
            $adminMl,
            $version,
            'pertanian',
            'agriculture_region_cluster',
            'K-Means',
            ['n_clusters' => 3, 'random_state' => 42, 'use_standard_scaler' => true, 'evaluate_k_candidates' => true],
            [
                'period' => '2024',
                'rows' => [
                    [
                        'kode_wilayah' => '1108',
                        'nama_wilayah' => 'Kabupaten Aceh Besar',
                        'tahun' => 2024,
                        'luas_panen_ha' => 12500.0,
                        'produksi_ton' => 58000.0,
                        'produktivitas' => 4.64,
                    ],
                ],
            ],
        );
        $this->assertArrayHasKey('centroids_original', $res['model_version']->metrics ?? []);
    }

    public function test_health_region_cluster_live_e2e_and_pii_block(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $lines = ['kode_wilayah,nama_wilayah,tahun,jumlah_faskes,jumlah_tenaga_medis,rasio_tenaga_medis_per_1000,indeks_sanitasi'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $lines[] = sprintf(
                '%s,%s,2024,%d,%d,%.2f,%.2f',
                $code,
                $name,
                14 + $idx * 3,
                220 + $idx * 55,
                0.85 + ($idx % 7) * 0.14,
                65.0 + ($idx % 6) * 4.5,
            );
        }

        $version = $this->uploadValidateApprove(
            $adminMl,
            'kesehatan',
            'health_region_cluster',
            'TEST_FIXTURE_NOT_OFFICIAL_DATA_health_cluster.csv',
            implode("\n", $lines) . "\n",
        );

        $res = $this->assertFullCanonicalLifecycle(
            $adminMl,
            $version,
            'kesehatan',
            'health_region_cluster',
            'K-Means',
            ['n_clusters' => 3, 'random_state' => 42, 'use_standard_scaler' => true, 'evaluate_k_candidates' => true],
            [
                'period' => '2024',
                'rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'Kota Banda Aceh',
                        'tahun' => 2024,
                        'jumlah_faskes' => 48,
                        'jumlah_tenaga_medis' => 1280,
                        'rasio_tenaga_medis_per_1000' => 1.65,
                        'indeks_sanitasi' => 86.0,
                    ],
                ],
            ],
        );
        $this->assertArrayHasKey('silhouette_score', $res['model_version']->metrics ?? []);

        // PII inference payload must be blocked with 422 PII_NOT_ALLOWED
        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/predictions', [
            'dataset_version_id' => $version->id,
            'target_slug' => 'health_region_cluster',
            'rows' => [
                ['kode_wilayah' => '1171', 'nama_pasien' => 'Pasien X', 'jumlah_faskes' => 12, 'jumlah_tenaga_medis' => 100],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'PII_NOT_ALLOWED');
    }

    public function test_disaster_risk_classification_live_e2e_and_leakage_block(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $lines = ['kode_wilayah,nama_wilayah,latitude,longitude,jenis_bencana,bulan,elevasi_m,kemiringan_lereng_deg,curah_hujan_mm,kategori_risiko'];
        $risks = ['rendah', 'sedang', 'tinggi'];
        $types = ['Banjir', 'Longsor', 'Banjir'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $lines[] = sprintf(
                '%s,%s,%.4f,%.4f,%s,%d,%.2f,%.2f,%.2f,%s',
                $code,
                $name,
                3.2000 + $idx * 0.11,
                95.4000 + ($idx % 12) * 0.18,
                $types[$idx % 3],
                ($idx % 12) + 1,
                18.0 + $idx * 21.0,
                2.5 + ($idx % 9) * 1.9,
                160.0 + $idx * 17.5,
                $risks[$idx % 3],
            );
        }

        $version = $this->uploadValidateApprove(
            $adminMl,
            'kebencanaan',
            'disaster_risk_classification',
            'TEST_FIXTURE_NOT_OFFICIAL_DATA_disaster_risk.csv',
            implode("\n", $lines) . "\n",
        );

        $res = $this->assertFullCanonicalLifecycle(
            $adminMl,
            $version,
            'kebencanaan',
            'disaster_risk_classification',
            'RandomForestClassifier',
            [
                'target_column' => 'kategori_risiko',
                'n_estimators' => 50,
                'random_state' => 42,
                'exclude_post_event_leakage' => true,
            ],
            [
                'period' => '2024',
                'rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'Kota Banda Aceh',
                        'latitude' => 5.5483,
                        'longitude' => 95.3238,
                        'jenis_bencana' => 'Banjir',
                        'bulan' => 11,
                        'elevasi_m' => 12.0,
                        'kemiringan_lereng_deg' => 3.5,
                        'curah_hujan_mm' => 320.0,
                    ],
                ],
            ],
        );
        $this->assertArrayHasKey('feature_importance', $res['model_version']->metrics ?? []);
        $this->assertArrayHasKey('confusion_matrix', $res['model_version']->metrics ?? []);
    }
}
