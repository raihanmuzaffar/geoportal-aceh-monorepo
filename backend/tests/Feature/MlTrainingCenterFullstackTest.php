<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlModelVersion;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\User;
use App\Services\XlsxSpreadsheetService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MlTrainingCenterFullstackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian fullstack Training Center hanya berjalan pada PostgreSQL geoportal_test.');
        }

        $this->assertSame(
            'geoportal_test',
            DB::connection()->getDatabaseName(),
            'Pengujian wajib terisolasi pada database geoportal_test.',
        );

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
        Storage::fake('local');
        config([
            'queue.default' => 'sync',
            'services.ml.url' => 'http://ml-service:8001',
            'services.ml.api_key' => 'test-internal-key',
            'services.ml.enforce_maker_checker' => false,
        ]);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_dataset_templates_catalog_and_downloads_enforce_rbac_and_generate_valid_csv_and_xlsx(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);
        $regularAdmin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);

        $this->getJson('/api/v1/datasets/templates')->assertUnauthorized();
        $this->actingAs($regularAdmin, 'sanctum')->getJson('/api/v1/datasets/templates')->assertForbidden();
        $this->actingAs($operator, 'sanctum')->getJson('/api/v1/datasets/templates')->assertForbidden();

        $catalogRes = $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/datasets/templates')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $items = collect($catalogRes->json('data'));
        $this->assertCount(6, $items);
        $this->assertSame([
            'population_cluster',
            'population_forecast',
            'education_indicator_rf',
            'agriculture_region_cluster',
            'health_region_cluster',
            'disaster_risk_classification',
        ], $items->pluck('target_slug')->all());

        foreach ($items as $spec) {
            $this->assertTrue($spec['format_example_is_synthetic']);
            $this->assertStringContainsString('BUKAN DATA', strtoupper((string) $spec['format_example_notice']));
            $this->assertNotEmpty($spec['required_columns']);
            $this->assertNotEmpty($spec['template_headers']);
        }

        // CSV template download
        $csvDownload = $this->actingAs($adminMl, 'sanctum')
            ->get('/api/v1/datasets/templates/disaster_risk_classification/download?format=csv')
            ->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvDownload->headers->get('Content-Type'));
        $this->assertSame('FORMAT_EXAMPLE_NOT_OFFICIAL_DATA', $csvDownload->headers->get('X-Template-Notice'));
        $csvBody = $csvDownload->getContent();
        $this->assertStringContainsString('latitude,longitude,jenis_bencana', $csvBody);
        $this->assertStringContainsString('CONTOH_FORMAT_KEBENCANAAN', $csvBody);

        // XLSX template download produces real readable OpenXML workbook with data_template + panduan_kolom
        $xlsxDownload = $this->actingAs($adminMl, 'sanctum')
            ->get('/api/v1/datasets/templates/population_forecast/download?format=xlsx')
            ->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $xlsxDownload->headers->get('Content-Type'),
        );
        $xlsxBytes = $xlsxDownload->getContent();
        $this->assertStringStartsWith("PK\x03\x04", $xlsxBytes);

        $tmp = tempnam(sys_get_temp_dir(), 'tpl_check_');
        file_put_contents($tmp, $xlsxBytes);
        try {
            $parsed = app(XlsxSpreadsheetService::class)->read($tmp);
            $this->assertSame([
                'kode_wilayah',
                'nama_wilayah',
                'tahun',
                'jumlah_penduduk',
                'kepadatan_penduduk_per_km2',
                'laju_pertumbuhan_penduduk_persen',
            ], $parsed['headers']);
            $this->assertCount(2, $parsed['rows']);
            $this->assertSame('CONTOH_FORMAT_DERET_WAKTU', $parsed['rows'][0]['nama_wilayah']);
        } finally {
            @unlink($tmp);
        }

        $this->actingAs($adminMl, 'sanctum')
            ->getJson('/api/v1/datasets/templates/non_existent_target/download?format=csv')
            ->assertNotFound()
            ->assertJsonPath('code', 'TEMPLATE_TARGET_NOT_FOUND');
    }

    public function test_upload_rejects_spoofed_magic_bytes_path_traversal_and_supports_xlsx_plus_immutable_versions(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        // Reject spoofed .xlsx file with plain text body
        $fakeXlsx = UploadedFile::fake()->createWithContent('spoofed.xlsx', 'not a zip workbook');
        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Spoofed XLSX Upload',
            'source' => 'BPS Aceh',
            'file' => $fakeXlsx,
        ])->assertStatus(422);

        // Reject PHP/script content masquerading as CSV
        $phpCsv = UploadedFile::fake()->createWithContent('malicious.csv', "<?php echo 'hacked'; ?>\nkode,nama\n");
        $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Script CSV Upload',
            'source' => 'BPS Aceh',
            'file' => $phpCsv,
        ])->assertStatus(422);

        // Valid real .xlsx build for population_cluster (TEST FIXTURE)
        $xlsxService = app(XlsxSpreadsheetService::class);
        $v1Bytes = $xlsxService->buildXlsxBinary([
            [
                'name' => 'data_template',
                'headers' => ['kode_wilayah', 'nama_wilayah', 'jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'],
                'rows' => [
                    ['1101', 'Kabupaten Simeulue', 96000, 48.5, 1.4],
                    ['1102', 'Kabupaten Aceh Singkil', 132000, 61.2, 1.7],
                    ['1171', 'Kota Banda Aceh', 260000, 4200.1, 1.1],
                    ['1172', 'Kota Sabang', 43000, 355.0, 1.3],
                ],
            ],
        ]);

        $v1File = UploadedFile::fake()->createWithContent('fixture_pop_v1.xlsx', $v1Bytes);
        $uploadRes = $this->actingAs($adminMl, 'sanctum')->post('/api/v1/datasets/upload', [
            'category' => 'kependudukan',
            'target_slug' => 'population_cluster',
            'title' => 'Fixture Kependudukan XLSX',
            'source' => 'TEST_FIXTURE_BPS',
            'period_year' => 2024,
            'file' => $v1File,
        ], ['Accept' => 'application/json'])->assertCreated();

        $datasetId = (int) $uploadRes->json('data.dataset.id');
        $v1Id = (int) $uploadRes->json('data.version.id');
        $v1Checksum = (string) $uploadRes->json('data.version.checksum');
        $this->assertSame('xlsx', $uploadRes->json('data.version.format'));

        // Preview + Profile + Validation work seamlessly on XLSX
        $previewRes = $this->actingAs($adminMl, 'sanctum')
            ->getJson("/api/v1/datasets/versions/{$v1Id}/preview")
            ->assertOk();
        $this->assertCount(4, $previewRes->json('data.rows'));
        $this->assertSame(4, $previewRes->json('data.profile.total_rows'));

        $profileRes = $this->actingAs($adminMl, 'sanctum')
            ->getJson("/api/v1/datasets/versions/{$v1Id}/profile")
            ->assertOk();
        $popCol = collect($profileRes->json('data.columns'))->firstWhere('name', 'jumlah_penduduk');
        $this->assertSame('numeric', $popCol['inferred_type']);
        $this->assertSame(0, $popCol['missing_count']);
        $this->assertSame(4, $popCol['unique_count']);
        $this->assertSame(43000, (int) $popCol['numeric_stats']['min']);
        $this->assertSame(260000, (int) $popCol['numeric_stats']['max']);

        // Validate + Approve v1
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$v1Id}/validate")->assertOk()->assertJsonPath('data.status', 'passed');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$v1Id}/approve", [
            'source_organization' => 'TEST_FIXTURE_BPS',
        ])->assertOk();

        // Explicit Preprocessing on validated version succeeds cleanly
        $preRes = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$v1Id}/preprocess", [
                'target_slug' => 'population_cluster',
            ])
            ->assertOk();
        $this->assertSame(4, $preRes->json('data.rows_ready'));
        $this->assertTrue($preRes->json('data.split_feasibility.ready_for_training'));
        $this->assertSame($v1Checksum, $preRes->json('data.dataset_checksum'));

        // Upload immutable v2 (5th regency added) directly to existing datasetId
        $v2Bytes = $xlsxService->buildXlsxBinary([
            [
                'name' => 'data_template',
                'headers' => ['kode_wilayah', 'nama_wilayah', 'jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'],
                'rows' => [
                    ['1101', 'Kabupaten Simeulue', 96000, 48.5, 1.4],
                    ['1102', 'Kabupaten Aceh Singkil', 132000, 61.2, 1.7],
                    ['1171', 'Kota Banda Aceh', 260000, 4200.1, 1.1],
                    ['1172', 'Kota Sabang', 43000, 355.0, 1.3],
                    ['1173', 'Kota Langsa', 194000, 742.0, 1.3],
                ],
            ],
        ]);
        $v2Res = $this->actingAs($adminMl, 'sanctum')->post("/api/v1/datasets/{$datasetId}/versions/upload", [
            'file' => UploadedFile::fake()->createWithContent('fixture_pop_v2.xlsx', $v2Bytes),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(2, (int) $v2Res->json('data.version.version_number'));
        $v1Fresh = DatasetVersion::query()->findOrFail($v1Id);
        $this->assertSame('approved', $v1Fresh->status);
        $this->assertSame($v1Checksum, $v1Fresh->checksum);

        // Duplicate checksum on same dataset version upload is rejected cleanly
        $this->actingAs($adminMl, 'sanctum')->post("/api/v1/datasets/{$datasetId}/versions/upload", [
            'file' => UploadedFile::fake()->createWithContent('fixture_pop_v2_dup.xlsx', $v2Bytes),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'dataset.version_upload',
            'auditable_id' => (int) $v2Res->json('data.version.id'),
        ]);
    }

    public function test_validation_blocks_leakage_columns_and_training_job_logs_preprocessing_and_retry(): void
    {
        $adminMl = User::factory()->create(['role' => 'admin_ml']);

        // Leakage columns (korban_jiwa, pengungsi) must fail disaster_risk_classification validation
        $leakageCsv = implode("\n", [
            'latitude,longitude,jenis_bencana,elevasi_m,kemiringan_lereng_deg,curah_hujan_mm,jarak_sungai_km,frekuensi_historis,bulan,korban_jiwa,kategori_risiko',
            '5.54,95.32,Banjir,10,3.2,210,0.4,4,1,2,Tinggi',
            '5.55,95.33,Banjir,14,4.0,190,0.6,3,2,0,Sedang',
            '5.56,95.34,Longsor,120,25.0,260,1.2,5,3,1,Tinggi',
            '5.57,95.35,Banjir,8,2.0,150,0.9,2,4,0,Rendah',
            '5.58,95.36,Banjir,15,3.5,175,0.5,3,5,0,Sedang',
            '5.59,95.37,Longsor,140,28.0,280,1.5,6,6,3,Tinggi',
            '5.60,95.38,Banjir,6,1.8,140,1.1,2,7,0,Rendah',
            '5.61,95.39,Banjir,11,2.9,165,0.8,2,8,0,Rendah',
            '5.62,95.40,Longsor,105,22.0,245,0.7,4,9,1,Sedang',
            '5.63,95.41,Banjir,9,2.1,220,0.3,5,10,1,Tinggi',
        ]);

        $leakUp = $this->actingAs($adminMl, 'sanctum')->post('/api/v1/datasets/upload', [
            'category' => 'kebencanaan',
            'target_slug' => 'disaster_risk_classification',
            'title' => 'Fixture Kebencanaan Leakage',
            'source' => 'TEST_FIXTURE_BPBA',
            'file' => UploadedFile::fake()->createWithContent('disaster_leakage.csv', $leakageCsv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $leakVersionId = (int) $leakUp->json('data.version.id');
        $leakVal = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$leakVersionId}/validate")
            ->assertOk();
        $this->assertSame('failed', $leakVal->json('data.status'));
        $this->assertContains('leakage_columns_detected', collect($leakVal->json('data.anomalies'))->pluck('type')->all());

        // Preprocessing on failed version must be blocked 422
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/datasets/versions/{$leakVersionId}/preprocess")
            ->assertStatus(422)
            ->assertJsonPath('code', 'PREPROCESSING_BLOCKED');

        // Valid disaster_risk_classification dataset (10 rows, no leakage, 3 balanced classes)
        $cleanCsv = implode("\n", [
            'latitude,longitude,jenis_bencana,elevasi_m,kemiringan_lereng_deg,curah_hujan_mm,jarak_sungai_km,frekuensi_historis,bulan,kategori_risiko',
            '5.54,95.32,Banjir,10,3.2,210,0.4,4,1,Tinggi',
            '5.55,95.33,Banjir,14,4.0,190,0.6,3,2,Sedang',
            '5.56,95.34,Longsor,120,25.0,260,1.2,5,3,Tinggi',
            '5.57,95.35,Banjir,8,2.0,150,0.9,2,4,Rendah',
            '5.58,95.36,Banjir,15,3.5,175,0.5,3,5,Sedang',
            '5.59,95.37,Longsor,140,28.0,280,1.5,6,6,Tinggi',
            '5.60,95.38,Banjir,6,1.8,140,1.1,2,7,Rendah',
            '5.61,95.39,Banjir,11,2.9,165,0.8,2,8,Rendah',
            '5.62,95.40,Longsor,105,22.0,245,0.7,4,9,Sedang',
            '5.63,95.41,Banjir,9,2.1,220,0.3,5,10,Tinggi',
        ]);

        $cleanUp = $this->actingAs($adminMl, 'sanctum')->post('/api/v1/datasets/upload', [
            'category' => 'kebencanaan',
            'target_slug' => 'disaster_risk_classification',
            'title' => 'Fixture Kebencanaan Valid',
            'source' => 'TEST_FIXTURE_BPBA',
            'period_year' => 2024,
            'file' => UploadedFile::fake()->createWithContent('disaster_clean.csv', $cleanCsv),
        ], ['Accept' => 'application/json'])->assertCreated();

        $cleanVersionId = (int) $cleanUp->json('data.version.id');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$cleanVersionId}/validate")->assertOk()->assertJsonPath('data.status', 'passed');
        $this->actingAs($adminMl, 'sanctum')->postJson("/api/v1/datasets/versions/{$cleanVersionId}/approve", [
            'source_organization' => 'TEST_FIXTURE_BPBA',
        ])->assertOk();

        $attempt = 0;
        $lastUuid = null;
        $lastChecksum = str_repeat('d', 64);
        Http::fake([
            'http://ml-service:8001/api/ml/kebencanaan/train-risk' => function ($request) use (&$attempt, &$lastUuid, &$lastChecksum) {
                $attempt++;
                $body = $request->data();
                $lastUuid = (string) $body['job_uuid'];
                $lastChecksum = $attempt === 1 ? str_repeat('d', 64) : str_repeat('e', 64);
                $pipelineVersion = (string) ($body['pipeline_version'] ?? '2.1.0');
                $featureSchema = array_values(array_filter((array) ($body['feature_schema'] ?? ['curah_hujan_mm', 'elevasi_m'])));

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'candidate_id' => $lastUuid,
                        'sector' => 'kebencanaan',
                        'training_job_id' => $body['training_job_id'] ?? null,
                        'status' => 'COMPLETED',
                        'target_code' => 'disaster_risk_classification',
                        'pipeline_version' => $pipelineVersion,
                        'artifact_path' => "artifacts/kebencanaan/candidates/{$lastUuid}.joblib",
                        'checksum' => $lastChecksum,
                        'artifact_checksum' => $lastChecksum,
                        'framework' => 'scikit-learn',
                        'algorithm' => 'RandomForestClassifier',
                        'parameters' => ['n_estimators' => 100, 'random_state' => 42],
                        'metrics' => [
                            'accuracy' => $attempt === 1 ? 0.88 : 0.90,
                            'precision_weighted' => $attempt === 1 ? 0.87 : 0.90,
                            'recall_weighted' => $attempt === 1 ? 0.88 : 0.90,
                            'f1_weighted' => $attempt === 1 ? 0.87 : 0.90,
                            'confusion_matrix' => ['labels' => ['Rendah', 'Sedang', 'Tinggi'], 'matrix' => [[2, 0, 0], [0, 2, 0], [0, 0, 2]]],
                            'feature_importance' => [['feature' => 'curah_hujan_mm', 'importance' => $attempt === 1 ? 0.42 : 0.45]],
                        ],
                        'dataset_provenance' => [
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                        ],
                        'artifact_metadata' => [
                            'model_version' => $lastUuid,
                            'sector' => 'kebencanaan',
                            'target_code' => 'disaster_risk_classification',
                            'task_type' => 'classification',
                            'algorithm' => 'RandomForestClassifier',
                            'dataset_id' => $body['dataset_id'] ?? null,
                            'dataset_version_id' => $body['dataset_version_id'] ?? null,
                            'dataset_checksum' => $body['dataset_checksum'] ?? null,
                            'training_job_id' => $body['training_job_id'] ?? null,
                            'request_id' => $body['request_id'] ?? null,
                            'pipeline_version' => $pipelineVersion,
                            'checksum' => $lastChecksum,
                            'active' => false,
                            'feature_schema' => $featureSchema !== [] ? $featureSchema : ['curah_hujan_mm', 'elevasi_m'],
                            'dependency_versions' => ['python' => '3.14.10', 'scikit-learn' => '1.9.1'],
                        ],
                    ],
                ], 200);
            },
            'http://ml-service:8001/api/ml/kebencanaan/verify-risk*' => function () use (&$lastUuid, &$lastChecksum) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'available' => true,
                        'checksum_valid' => true,
                        'compatible' => true,
                        'checksum' => $lastChecksum,
                        'version' => $lastUuid,
                    ],
                ], 200);
            },
        ]);
        $startRes = $this->actingAs($adminMl, 'sanctum')->postJson('/api/v1/ml/training-requests', [
            'dataset_version_id' => $cleanVersionId,
            'target_slug' => 'disaster_risk_classification',
            'algorithm' => 'RandomForestClassifier',
            'auto_approve' => true,
            'reason' => 'TEST_FIXTURE fullstack training logs + retry verification',
            'parameters' => [
                'n_estimators' => 100,
                'random_state' => 42,
                'exclude_post_event_leakage' => true,
            ],
        ])->assertStatus(202);

        $firstJobId = (int) $startRes->json('data.jobs.0.id');
        $firstJob = $this->actingAs($adminMl, 'sanctum')->getJson("/api/v1/ml/training-jobs/{$firstJobId}")->assertOk();
        $this->assertSame('COMPLETED', $firstJob->json('data.lifecycle_status'));
        $this->assertFalse($firstJob->json('data.retryable'));

        $logs = collect($firstJob->json('data.logs'));
        $stages = $logs->pluck('stage')->all();
        $this->assertContains('QUEUED', $stages);
        $this->assertContains('VALIDATING', $stages);
        $this->assertContains('PREPROCESSING', $stages);
        $this->assertContains('RUNNING', $stages);
        $this->assertContains('EVALUATING', $stages);
        $this->assertContains('COMPLETED', $stages);

        // Completed job cannot be retried
        $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/training-jobs/{$firstJobId}/retry")
            ->assertStatus(422)
            ->assertJsonPath('code', 'JOB_NOT_RETRYABLE');

        $retryRequest = MlTrainingRequest::query()
            ->findOrFail((int) $startRes->json('data.id'))
            ->replicate();
        $retryRequest->status = 'failed';
        $retryRequest->reason = 'Retry lifecycle fixture';
        $retryRequest->save();

        // Simulate a cancelled job retry -> creates new job cleanly without mutating old cancelled job
        $cancelledJob = MlTrainingJob::query()->create([
            'job_uuid' => 'eeeeeeee-3333-4333-8333-333333333333',
            'training_request_id' => $retryRequest->id,
            'status' => 'cancelled',
            'queue_name' => 'training',
            'progress' => 30,
            'attempt' => 1,
            'sector_id' => (int) $startRes->json('data.sector_id'),
            'target_id' => (int) $startRes->json('data.target_id'),
            'task_type' => 'classification',
            'error_message' => 'Dibatalkan operator sebelum selesai.',
        ]);

        $retryRes = $this->actingAs($adminMl, 'sanctum')
            ->postJson("/api/v1/ml/training-jobs/{$cancelledJob->id}/retry")
            ->assertCreated();
        $retryJobId = (int) $retryRes->json('data.id');
        $this->assertNotSame($cancelledJob->id, $retryJobId);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'training.retry',
            'auditable_id' => $retryJobId,
        ]);

        // Verify candidate model stays inactive until approved/activated & audit logs remain clean
        $candidateId = (int) $firstJob->json('data.candidate_model_version_id');
        $candidateModel = MlModelVersion::query()->findOrFail($candidateId);
        $this->assertFalse((bool) $candidateModel->is_active);
        $this->assertSame('candidate', $candidateModel->status);
    }
}
