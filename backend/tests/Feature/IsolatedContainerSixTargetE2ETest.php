<?php

namespace Tests\Feature;

use App\Models\DatasetVersion;
use App\Models\MlModelVersion;
use App\Models\MlTrainingJob;
use App\Models\User;
use App\Services\MlModelExecutionPolicy;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Isolated Container Six-Target End-to-End Integration Test (Tahap 7D-1D).
 * Executes fixture upload through candidate registration and evaluation on PostgreSQL geoportal_test.
 * Fixture candidates remain inactive and never publish or replace active artifacts.
 */
class IsolatedContainerSixTargetE2ETest extends TestCase
{
    private const FIXTURE_LABEL = 'TEST_FIXTURE_NOT_OFFICIAL_DATA';

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ML_ISOLATED_CONTAINER_E2E') !== 'true' && env('ML_ISOLATED_CONTAINER_E2E') !== 'true') {
            $this->markTestSkipped('Set ML_ISOLATED_CONTAINER_E2E=true to execute isolated ML container six-target E2E.');
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('IsolatedContainerSixTargetE2ETest requires PostgreSQL geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        $mlUrl = (string) config('services.ml.url');
        $this->assertNotEmpty($mlUrl);
        $this->assertNotEmpty(config('services.ml.api_key'));
        $artifactRoot = (string) getenv('ML_ISOLATED_TEST_ARTIFACT_ROOT');
        $mlPort = (int) parse_url($mlUrl, PHP_URL_PORT);
        $this->assertNotSame(8001, $mlPort, 'Refusing to run isolated container E2E against the active ML service port.');
        $this->assertNotSame('', $artifactRoot, 'Isolated artifact root must be explicitly configured for this test.');

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
        Storage::fake('local');
        Config::set('queue.default', 'database');
        Config::set('services.ml.enforce_maker_checker', true);
        Config::set('services.ml.max_concurrent_training_jobs', 3);
    }

    protected function tearDown(): void
    {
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
        User $maker,
        string $category,
        string $targetSlug,
        string $filename,
        string $csvContent,
        int $periodYear = 2024,
    ): DatasetVersion {
        $label = self::FIXTURE_LABEL;
        $upload = $this->actingAs($maker, 'sanctum')->postJson('/api/v1/datasets/upload', [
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

        $val = $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$versionId}/validate");
        $val->assertStatus(200);
        $this->assertSame('passed', $val->json('data.status'), 'Validation failed: '.$val->getContent());
        $this->assertFalse((bool) $val->json('data.data_quality_report.pii_detection.detected'));

        $approve = $this->actingAs($maker, 'sanctum')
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
     * Train a candidate under strict maker-checker rules without activating it yet.
     *
     * @param  array<string, mixed>  $trainParams
     * @return array{job: MlTrainingJob, candidate: MlModelVersion}
     */
    private function trainCandidateWithMakerChecker(
        User $maker,
        User $checker,
        DatasetVersion $version,
        string $targetSlug,
        string $algorithm,
        array $trainParams,
    ): array {
        $reqRes = $this->actingAs($maker, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $version->id,
            'target_slug' => $targetSlug,
            'algorithm' => $algorithm,
            'reason' => self::FIXTURE_LABEL." isolated container E2E {$targetSlug}",
            'auto_approve' => true, // Must remain pending under enforce_maker_checker=true
            'parameters' => $trainParams,
        ]);
        $reqRes->assertStatus(202);
        $trainingReqId = (int) $reqRes->json('data.id');
        $this->assertSame('pending', $reqRes->json('data.status'));

        // Maker cannot self-approve training request
        $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/ml/training-requests/{$trainingReqId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');

        // Checker approves and dispatches job to DatabaseQueue
        $approveRes = $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/training-requests/{$trainingReqId}/approve")
            ->assertStatus(200);

        $jobId = (int) $approveRes->json('data.jobs.0.id');
        $job = MlTrainingJob::query()->findOrFail($jobId);
        $this->assertSame('QUEUED', $job->lifecycle_status);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'training',
            '--once' => true,
            '--tries' => 3,
        ]);

        $jobRes = $this->actingAs($maker, 'sanctum')
            ->getJson("/api/v1/ml/training-jobs/{$jobId}")
            ->assertStatus(200);
        $this->assertSame('COMPLETED', $jobRes->json('data.lifecycle_status'), $jobRes->getContent());

        $logs = collect($jobRes->json('data.logs') ?? [])->pluck('stage')->all();
        $this->assertContains('PREPROCESSING', $logs);
        $this->assertContains('RUNNING', $logs);
        $this->assertContains('COMPLETED', $logs);

        $cand = MlModelVersion::query()->findOrFail((int) $jobRes->json('data.candidate_model_version_id'));
        $this->assertFalse((bool) $cand->is_active);
        $this->assertSame('candidate', $cand->status);
        $this->assertSame(64, strlen((string) $cand->checksum));
        $this->assertStringStartsWith('geoportal-ml-runtime-test-artifacts/', (string) $cand->artifact_path);

        return [
            'job' => $job->fresh(),
            'candidate' => $cand,
        ];
    }

    /**
     * Evaluate and verify a fixture-backed candidate while asserting activation remains blocked.
     *
     * @param  array<string, mixed>  $trainParams
     * @param  array<string, mixed>  $predictionBody
     * @return array{job: MlTrainingJob, model_version: MlModelVersion}
     */
    private function assertIsolatedFixtureCandidateVerified(
        User $maker,
        User $checker,
        DatasetVersion $version,
        string $sectorSlug,
        string $targetSlug,
        string $algorithm,
        array $trainParams,
        array $predictionBody,
    ): array {
        $trained = $this->trainCandidateWithMakerChecker(
            $maker,
            $checker,
            $version,
            $targetSlug,
            $algorithm,
            $trainParams,
        );
        $cand = $trained['candidate'];

        // Explicit 14-point evaluation gate + live SHA-256 verification on isolated container
        $evalRes = $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$cand->id}/evaluate", [
                'verify_artifact_live' => true,
            ]);
        $evalRes->assertStatus(200, "Evaluation gate failed for {$targetSlug}: ".$evalRes->getContent());
        $this->assertTrue((bool) $evalRes->json('data.evaluation_report.passed'));
        $this->assertSame(14, (int) $evalRes->json('data.evaluation_report.passed_checks'));
        $this->assertFalse((bool) $evalRes->json('data.evaluation_report.academic_evaluation_report.eligibility.eligible_for_activation'));

        $verifyRes = $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$cand->id}/verify-artifact");
        $verifyRes->assertStatus(200);
        $this->assertTrue((bool) $verifyRes->json('data.checksum_valid'));
        $this->assertTrue((bool) $verifyRes->json('data.compatible'));

        // A fixture-backed candidate cannot enter activation or inference workflows.
        $actReq = $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$cand->id}/activate", [
                'reason' => self::FIXTURE_LABEL." activation must remain blocked for {$targetSlug}",
            ]);
        $actReq->assertStatus(422)
            ->assertJsonPath('code', 'MODEL_ACTIVATION_FIXTURE_FORBIDDEN');
        $this->assertFalse((bool) $cand->fresh()->is_active);
        $this->assertSame('evaluated', $cand->fresh()->status);

        $this->actingAs($maker, 'sanctum')
            ->postJson('/api/v1/ml/predictions', [
                'dataset_version_id' => $version->id,
                'target_slug' => $targetSlug,
                ...$predictionBody,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACTIVE_MODEL_NOT_FOUND');

        fwrite(STDOUT, "\n[ISOLATED_E2E_TARGET] ".json_encode([
            'target' => $targetSlug,
            'sector' => $sectorSlug,
            'algorithm' => $cand->algorithm,
            'task_type' => $cand->task_type,
            'version' => $cand->version,
            'checksum' => $cand->checksum,
            'artifact_path' => $cand->artifact_path,
            'evaluation_passed_checks' => $evalRes->json('data.evaluation_report.passed_checks'),
            'eligible_for_activation' => false,
            'metrics_summary' => collect($cand->metrics)->only([
                'silhouette_score', 'davies_bouldin_index', 'calinski_harabasz_score', 'inertia', 'mean_ari',
                'mae', 'rmse', 'mape', 'aic', 'adf_pvalue',
                'accuracy', 'precision', 'recall', 'f1_score', 'r2', 'roc_auc',
            ])->toArray(),
        ], JSON_UNESCAPED_SLASHES)."\n");

        return [
            'job' => $trained['job'],
            'model_version' => $cand,
        ];
    }

    public function test_population_cluster_isolated_container_e2e(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $popLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $popLines[] = sprintf('%s,%s,2024,%d,%.2f,%.2f', $code, $name, 100000 + $idx * 14500, 30.0 + $idx * 12.5, 0.35 + ($idx % 7) * 0.21);
        }
        $popVer = $this->uploadValidateApprove($maker, 'kependudukan', 'population_cluster', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_pop_cluster.csv', implode("\n", $popLines)."\n");
        $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $popVer,
            'kependudukan',
            'population_cluster',
            'K-Means',
            ['n_clusters' => 3, 'random_state' => 42, 'use_standard_scaler' => true, 'evaluate_k_candidates' => true],
            ['period' => '2024', 'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'jumlah_penduduk' => 260000, 'kepadatan_penduduk_per_km2' => 410.0, 'laju_pertumbuhan_penduduk_persen' => 1.45]]],
        );
    }

    public function test_population_forecast_sarimax_isolated_container_e2e(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $fcLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_penduduk'];
        foreach ([['1171', 'Kota Banda Aceh', 235000], ['1174', 'Kota Lhokseumawe', 178000]] as [$code, $name, $base]) {
            foreach (range(2016, 2024) as $step => $yr) {
                $fcLines[] = sprintf('%s,%s,%d,%d', $code, $name, $yr, $base + $step * 3200 + ($step % 3) * 410);
            }
        }
        $fcVer = $this->uploadValidateApprove($maker, 'kependudukan', 'population_forecast', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_pop_forecast.csv', implode("\n", $fcLines)."\n");
        $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $fcVer,
            'kependudukan',
            'population_forecast',
            'SARIMAX',
            ['forecast_horizon' => 2, 'order' => [1, 1, 0], 'seasonal_order' => [0, 0, 0, 0], 'validation_method' => 'time_split'],
            ['period' => '2025-2026', 'horizon' => 2, 'kode_wilayah' => '1171'],
        );
    }

    public function test_education_rf_classification_and_regression_isolated_container_e2e(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        // 3a. education_indicator_rf (RandomForestClassifier)
        $eduClsLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_sekolah_sd,jumlah_guru,persen_ruang_baik,kategori_kondisi_pendidikan'];
        $clsLabels = ['baik', 'sedang', 'perlu_perhatian'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $eduClsLines[] = sprintf('%s,%s,2024,%d,%d,%.2f,%s', $code, $name, 55 + $idx * 6, 400 + $idx * 32, 64.0 + ($idx % 9) * 3.4, $clsLabels[$idx % 3]);
        }
        $eduClsVer = $this->uploadValidateApprove($maker, 'pendidikan', 'education_indicator_rf', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_edu_cls.csv', implode("\n", $eduClsLines)."\n");
        $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $eduClsVer,
            'pendidikan',
            'education_indicator_rf',
            'RandomForestClassifier',
            ['target_column' => 'kategori_kondisi_pendidikan', 'task_mode' => 'classification', 'n_estimators' => 50, 'random_state' => 42, 'exclude_derived_leakage' => true],
            ['period' => '2024', 'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2024, 'jumlah_sekolah_sd' => 110, 'jumlah_guru' => 840, 'persen_ruang_baik' => 86.5]]],
        );

        // 3b. education_indicator_rf (RandomForestRegressor), kept inactive as a fixture candidate.
        $eduRegLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_sekolah_sd,jumlah_guru,persen_ruang_baik,rasio_murid_guru'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $eduRegLines[] = sprintf('%s,%s,%d,%d,%d,%.2f,%.2f', $code, $name, 2023 + ($idx % 2), 50 + $idx * 7, 380 + $idx * 30, 68.0 + ($idx % 8) * 3.1, 14.0 + ($idx % 6) * 1.4);
        }
        $eduRegVer = $this->uploadValidateApprove($maker, 'pendidikan', 'education_indicator_rf', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_edu_reg.csv', implode("\n", $eduRegLines)."\n");
        $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $eduRegVer,
            'pendidikan',
            'education_indicator_rf',
            'RandomForestRegressor',
            ['target_column' => 'rasio_murid_guru', 'task_mode' => 'auto', 'n_estimators' => 50, 'random_state' => 42, 'exclude_derived_leakage' => true],
            ['period' => '2024', 'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2024, 'jumlah_sekolah_sd' => 115, 'jumlah_guru' => 860, 'persen_ruang_baik' => 88.2]]],
        );
    }

    public function test_agriculture_cluster_isolated_container_e2e(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $agriLines = ['kode_wilayah,nama_wilayah,tahun,luas_panen_ha,produksi_ton,produktivitas'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $harvest = 4200.0 + $idx * 650.0;
            $prod = 19000.0 + $idx * 3400.0;
            $agriLines[] = sprintf('%s,%s,2024,%.2f,%.2f,%.2f', $code, $name, $harvest, $prod, round($prod / $harvest, 2));
        }
        $agriVer = $this->uploadValidateApprove($maker, 'pertanian', 'agriculture_region_cluster', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_agri_cluster.csv', implode("\n", $agriLines)."\n");
        $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $agriVer,
            'pertanian',
            'agriculture_region_cluster',
            'K-Means',
            ['n_clusters' => 3, 'random_state' => 42, 'use_standard_scaler' => true, 'evaluate_k_candidates' => true],
            ['period' => '2024', 'rows' => [['kode_wilayah' => '1108', 'nama_wilayah' => 'Kabupaten Aceh Besar', 'tahun' => 2024, 'luas_panen_ha' => 12500.0, 'produksi_ton' => 58000.0, 'produktivitas' => 4.64]]],
        );
    }

    public function test_health_cluster_isolated_container_e2e(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $healthLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_faskes,jumlah_tenaga_medis,rasio_tenaga_medis_per_1000,indeks_sanitasi'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $healthLines[] = sprintf('%s,%s,2024,%d,%d,%.2f,%.2f', $code, $name, 14 + $idx * 3, 220 + $idx * 55, 0.85 + ($idx % 7) * 0.14, 65.0 + ($idx % 6) * 4.5);
        }
        $healthVer = $this->uploadValidateApprove($maker, 'kesehatan', 'health_region_cluster', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_health_cluster.csv', implode("\n", $healthLines)."\n");
        $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $healthVer,
            'kesehatan',
            'health_region_cluster',
            'K-Means',
            ['n_clusters' => 3, 'random_state' => 42, 'use_standard_scaler' => true, 'evaluate_k_candidates' => true],
            ['period' => '2024', 'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2024, 'jumlah_faskes' => 48, 'jumlah_tenaga_medis' => 1280, 'rasio_tenaga_medis_per_1000' => 1.65, 'indeks_sanitasi' => 86.0]]],
        );
    }

    public function test_disaster_risk_classification_isolated_container_e2e(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $disLines = ['kode_wilayah,nama_wilayah,latitude,longitude,jenis_bencana,bulan,elevasi_m,kemiringan_lereng_deg,curah_hujan_mm,kategori_risiko'];
        $risks = ['rendah', 'sedang', 'tinggi'];
        $types = ['Banjir', 'Longsor', 'Banjir'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $disLines[] = sprintf('%s,%s,%.4f,%.4f,%s,%d,%.2f,%.2f,%.2f,%s', $code, $name, 3.2000 + $idx * 0.11, 95.4000 + ($idx % 12) * 0.18, $types[$idx % 3], ($idx % 12) + 1, 18.0 + $idx * 21.0, 2.5 + ($idx % 9) * 1.9, 160.0 + $idx * 17.5, $risks[$idx % 3]);
        }
        $disVer = $this->uploadValidateApprove($maker, 'kebencanaan', 'disaster_risk_classification', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_disaster_risk.csv', implode("\n", $disLines)."\n");
        $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $disVer,
            'kebencanaan',
            'disaster_risk_classification',
            'RandomForestClassifier',
            ['target_column' => 'kategori_risiko', 'n_estimators' => 50, 'random_state' => 42, 'exclude_post_event_leakage' => true],
            ['period' => '2024', 'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'latitude' => 5.5483, 'longitude' => 95.3238, 'jenis_bencana' => 'Banjir', 'bulan' => 11, 'elevasi_m' => 12.0, 'kemiringan_lereng_deg' => 3.5, 'curah_hujan_mm' => 320.0]]],
        );
    }

    public function test_fixture_candidates_remain_inactive_and_rejected_candidates_cannot_be_activated(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $checker = User::factory()->create(['role' => 'admin_ml']);

        $popLines = ['kode_wilayah,nama_wilayah,tahun,jumlah_penduduk,kepadatan_penduduk_per_km2,laju_pertumbuhan_penduduk_persen'];
        foreach ($this->acehRegions() as $idx => [$code, $name]) {
            $popLines[] = sprintf('%s,%s,2024,%d,%.2f,%.2f', $code, $name, 95000 + $idx * 14000, 28.0 + $idx * 11.5, 0.30 + ($idx % 6) * 0.22);
        }
        $popVer = $this->uploadValidateApprove($maker, 'kependudukan', 'population_cluster', 'TEST_FIXTURE_NOT_OFFICIAL_DATA_rollback_pop.csv', implode("\n", $popLines)."\n");

        // Train and evaluate a fixture-backed candidate; it must remain inactive.
        $v1Res = $this->assertIsolatedFixtureCandidateVerified(
            $maker,
            $checker,
            $popVer,
            'kependudukan',
            'population_cluster',
            'K-Means',
            ['n_clusters' => 3, 'random_state' => 42, 'use_standard_scaler' => true, 'evaluate_k_candidates' => false],
            ['period' => '2024', 'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'jumlah_penduduk' => 260000, 'kepadatan_penduduk_per_km2' => 410.0, 'laju_pertumbuhan_penduduk_persen' => 1.45]]],
        );
        $v1 = $v1Res['model_version'];

        // Train candidate v_rej -> Checker explicitly rejects it -> cannot be activated or executed
        $rejTrained = $this->trainCandidateWithMakerChecker(
            $maker,
            $checker,
            $popVer,
            'population_cluster',
            'K-Means',
            ['n_clusters' => 5, 'random_state' => 99, 'use_standard_scaler' => true, 'evaluate_k_candidates' => false],
        );
        $vRej = $rejTrained['candidate'];

        $this->actingAs($checker, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$vRej->id}/reject", [
                'reason' => self::FIXTURE_LABEL.' reject candidate K=5 to verify rejected inference/activation guard',
            ])
            ->assertStatus(200);
        $vRej->refresh();
        $this->assertSame('rejected', $vRej->status);
        $this->assertFalse((bool) $vRej->is_active);

        $this->actingAs($maker, 'sanctum')
            ->postJson("/api/v1/ml/model-versions/{$vRej->id}/activate")
            ->assertStatus(422);

        $rejectedBlocked = false;
        try {
            app(MlModelExecutionPolicy::class)->assertExecutableForPrediction($vRej, (int) $vRej->sector_id, (int) $vRej->target_id);
        } catch (\RuntimeException) {
            $rejectedBlocked = true;
        }
        $this->assertTrue($rejectedBlocked, 'Execution policy must block rejected model version.');

        $this->assertFalse((bool) $v1->fresh()->is_active);
        $this->assertSame(MlModelVersion::STATUS_EVALUATED, $v1->fresh()->status);
        $this->assertSame(MlModelVersion::STATUS_REJECTED, $vRej->status);
    }

    public function test_isolated_container_enforces_pii_period_and_leakage_guards(): void
    {
        $maker = User::factory()->create(['role' => 'admin_ml']);
        $mlUrl = rtrim((string) config('services.ml.url'), '/');
        $mlKey = (string) config('services.ml.api_key');

        // 1. Direct container PII rejection on kesehatan aggregate endpoint
        $piiResp = Http::withHeaders(['X-ML-API-Key' => $mlKey])
            ->timeout(5)
            ->post($mlUrl.'/api/ml/kesehatan/train-clusters', [
                'job_uuid' => (string) Str::uuid(),
                'rows' => array_map(
                    static fn (int $idx): array => [
                        'kode_wilayah' => (string) (1101 + $idx),
                        'nama_wilayah' => "Wilayah {$idx}",
                        'identitas_pasien' => "P-{$idx}",
                        'jumlah_faskes' => 12 + $idx,
                        'jumlah_tenaga_medis' => 200 + $idx * 10,
                    ],
                    range(0, 9),
                ),
            ]);
        $this->assertSame(422, $piiResp->status());

        // 2. Direct container SARIMAX period-gap rejection
        $gapResp = Http::withHeaders(['X-ML-API-Key' => $mlKey])
            ->timeout(5)
            ->post($mlUrl.'/api/ml/kependudukan/train-forecast', [
                'job_uuid' => (string) Str::uuid(),
                'forecast_horizon' => 2,
                'rows' => [
                    ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2018, 'jumlah_penduduk' => 240000],
                    ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2019, 'jumlah_penduduk' => 243000],
                    ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2021, 'jumlah_penduduk' => 249000],
                    ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2022, 'jumlah_penduduk' => 252000],
                    ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2023, 'jumlah_penduduk' => 255000],
                    ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'tahun' => 2024, 'jumlah_penduduk' => 258000],
                ],
            ]);
        $this->assertSame(422, $gapResp->status());

        // 3. Post-event leakage upload blocked by Laravel dataset validation BEFORE hitting FastAPI
        $leakCsv = "kode_wilayah,nama_wilayah,latitude,longitude,jenis_bencana,korban_jiwa,kategori_risiko\n"
            ."1171,Kota Banda Aceh,5.55,95.32,Banjir,5,tinggi\n"
            ."1108,Aceh Besar,5.45,95.42,Banjir,1,rendah\n";
        $upLeak = $this->actingAs($maker, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kebencanaan',
            'target_slug' => 'disaster_risk_classification',
            'title' => self::FIXTURE_LABEL.' leakage check',
            'file' => UploadedFile::fake()->createWithContent('TEST_FIXTURE_NOT_OFFICIAL_DATA_leak.csv', $leakCsv),
        ])->assertStatus(201);
        $valLeak = $this->actingAs($maker, 'sanctum')
            ->postJson('/api/v1/datasets/versions/'.$upLeak->json('data.version.id').'/validate')
            ->assertStatus(200);
        $this->assertSame('failed', $valLeak->json('data.status'));
    }
}
