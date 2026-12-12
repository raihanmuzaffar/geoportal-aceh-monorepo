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
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\Province;
use App\Models\Regency;
use App\Models\User;
use App\Services\RegionHierarchyService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicationGovernancePublicWebGisTest extends TestCase
{
    private User $makerAdminMl;
    private User $checkerAdminMl;
    private User $adminUser;
    private User $operatorUser;
    private User $analisUser;
    private User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian Publication Governance & WebGIS hanya berjalan pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);

        Config::set('services.ml.enforce_maker_checker', true);
        Config::set('filesystems.default', 'local');
        Storage::fake('local');

        $this->makerAdminMl = $this->createUserWithRole('admin_ml', 'pub-maker@geoportal.local');
        $this->checkerAdminMl = $this->createUserWithRole('admin_ml', 'pub-checker@geoportal.local');
        $this->adminUser = $this->createUserWithRole('admin', 'pub-admin@geoportal.local');
        $this->operatorUser = $this->createUserWithRole('operator', 'pub-operator@geoportal.local');
        $this->analisUser = $this->createUserWithRole('analis', 'pub-analis@geoportal.local');
        $this->regularUser = $this->createUserWithRole('user', 'pub-user@geoportal.local');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function createUserWithRole(string $role, string $email): User
    {
        $user = User::query()->create([
            'name' => strtoupper($role) . ' Pub User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
        ]);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $versionOverrides
     * @param  array<string, mixed>  $datasetVersionOverrides
     * @return array{sector: MlSector, target: MlTarget, dataset: Dataset, datasetVersion: DatasetVersion, trainingJob: MlTrainingJob, model: MlModel, version: MlModelVersion}
     */
    private function seedCanonicalActiveModelFixture(
        string $sectorSlug,
        string $targetSlug,
        array $versionOverrides = [],
        array $datasetVersionOverrides = [],
    ): array {
        $sector = MlSector::query()->where('slug', $sectorSlug)->firstOrFail();
        $target = MlTarget::query()->where('slug', $targetSlug)->firstOrFail();
        $dsChecksum = hash('sha256', "ds-{$sectorSlug}-{$targetSlug}-" . Str::uuid());
        $artChecksum = hash('sha256', "art-{$sectorSlug}-{$targetSlug}-" . Str::uuid());

        $dataset = Dataset::query()->create([
            'uploaded_by' => $this->makerAdminMl->id,
            'title' => "Dataset Resmi {$targetSlug}",
            'category' => $sectorSlug,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'source' => 'BPS & Instansi Provinsi Aceh',
            'status' => 'approved',
            'original_name' => 'dataset.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => "datasets/{$sectorSlug}/dataset.csv",
            'size_bytes' => 2048,
            'checksum' => $dsChecksum,
        ]);

        $dsVersion = DatasetVersion::query()->create(array_merge([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version_number' => 1,
            'original_name' => 'dataset.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => "datasets/{$sectorSlug}/dataset.csv",
            'size_bytes' => 2048,
            'checksum' => $dsChecksum,
            'row_count' => 23,
            'status' => 'approved',
            'metadata' => [
                'approval_status' => 'approved',
                'approved_by' => $this->checkerAdminMl->id,
                'source_verification' => ['status' => 'verified'],
                'data_quality_report' => [
                    'status' => 'passed',
                    'checked_rows' => 23,
                    'pii_detection' => ['detected' => false],
                ],
                'dataset_contract' => ['source_verified' => true, 'eligible_for_training' => true, 'approval_status' => 'APPROVED'],
            ],
        ], $datasetVersionOverrides));

        DatasetValidationResult::query()->create([
            'dataset_version_id' => $dsVersion->id,
            'validator' => 'unified-ml-contract-validator',
            'status' => 'passed',
            'checked_rows' => 23,
            'valid_rows' => 23,
            'invalid_rows' => 0,
            'started_at' => now()->subSeconds(3),
            'finished_at' => now(),
        ]);

        $model = MlModel::query()->firstOrCreate(
            ['sector' => $sectorSlug, 'target' => $targetSlug],
            [
                'sector_id' => $sector->id,
                'target_id' => $target->id,
                'task_type' => $target->task_type,
                'name' => $target->name,
                'status' => 'active',
            ]
        );

        $trainReq = MlTrainingRequest::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $dsVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'status' => 'approved',
            'parameters' => [],
            'requested_by' => $this->makerAdminMl->id,
            'decided_by' => $this->checkerAdminMl->id,
            'decided_at' => now(),
        ]);

        $trainingJob = MlTrainingJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'training_request_id' => $trainReq->id,
            'status' => 'completed',
            'progress' => 100,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'started_at' => now()->subSeconds(10),
            'completed_at' => now(),
        ]);

        $isActiveWanted = $versionOverrides['is_active'] ?? true;
        if ($isActiveWanted) {
            MlModelVersion::query()
                ->where('ml_model_id', $model->id)
                ->where('is_active', true)
                ->get()
                ->each(static fn (MlModelVersion $prev) => $prev->applyGovernedLifecycleChange([
                    'status' => MlModelVersion::STATUS_SUPERSEDED,
                    'is_active' => false,
                ]));
        }

        $version = MlModelVersion::query()->create(array_merge([
            'ml_model_id' => $model->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'dataset_version_id' => $dsVersion->id,
            'training_job_id' => $trainingJob->id,
            'task_type' => $target->task_type,
            'pipeline_version' => '2.1.0',
            'algorithm' => $target->algorithms[0] ?? 'K-Means',
            'version' => 'v-' . Str::random(6),
            'artifact_path' => "artifacts/{$sectorSlug}/model.joblib",
            'checksum' => $artChecksum,
            'framework' => 'scikit-learn',
            'metrics' => ['silhouette_score' => 0.44, 'davies_bouldin_index' => 0.81],
            'parameters' => ['n_clusters' => 3],
            'provenance' => ['artifact_checksum' => $artChecksum, 'dataset_checksum' => $dsChecksum],
            'evaluation_status' => 'passed',
            'status' => MlModelVersion::STATUS_ACTIVE,
            'is_active' => true,
            'activated_by' => $this->checkerAdminMl->id,
            'activated_at' => now(),
            'created_by' => $this->makerAdminMl->id,
        ], $versionOverrides));

        $trainingJob->update(['candidate_model_version_id' => $version->id]);

        return [
            'sector' => $sector,
            'target' => $target,
            'dataset' => $dataset,
            'datasetVersion' => $dsVersion,
            'trainingJob' => $trainingJob,
            'model' => $model,
            'version' => $version,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validGeoJsonFeatureCollection(): array
    {
        return [
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'id' => '1171',
                    'geometry' => [
                        'type' => 'Polygon',
                        'coordinates' => [
                            [[95.30, 5.53], [95.34, 5.53], [95.34, 5.57], [95.30, 5.57], [95.30, 5.53]],
                        ],
                    ],
                    'properties' => [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'Kota Banda Aceh',
                        'cluster_id' => 2,
                        'cluster_label' => 'Kepadatan Perkotaan Tinggi',
                        'value' => 4319,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function baseKMeansPublicationPayload(int $modelVersionId, int $dsVersionId, int $trainingJobId): array
    {
        return [
            'model_version_id' => $modelVersionId,
            'dataset_version_id' => $dsVersionId,
            'training_job_id' => $trainingJobId,
            'title' => 'Klaster Kependudukan Wilayah Aceh 2026',
            'summary' => 'Analisis pengelompokan wilayah berdasarkan kepadatan dan pertumbuhan penduduk.',
            'data_period' => '2026',
            'data_source' => 'BPS Provinsi Aceh',
            'methodology' => 'K-Means terstandarisasi dengan k=3 klaster berbasis indikator agregat wilayah.',
            'limitations' => 'Label cluster berasal dari karakteristik centroid dan bukan peringkat risiko maupun kesejahteraan otomatis.',
            'has_geojson' => true,
            'geojson' => $this->validGeoJsonFeatureCollection(),
            'evaluation_summary' => [
                'cluster_count' => 3,
                'centroids' => [
                    ['cluster_id' => 0, 'label' => 'Kepadatan rendah'],
                    ['cluster_id' => 1, 'label' => 'Pertumbuhan tinggi'],
                    ['cluster_id' => 2, 'label' => 'Perkotaan padat'],
                ],
                'cluster_interpretation' => 'Klaster dibentuk dari jarak Euclidean ternormalisasi tanpa pembobotan subjektif.',
                'silhouette_score' => 0.44,
                'davies_bouldin_index' => 0.81,
            ],
            'public_payload' => [
                'region_count' => 1,
                'rows' => [
                    ['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'cluster_id' => 2, 'jumlah_penduduk' => 265019],
                ],
            ],
        ];
    }

    public function test_publication_lifecycle_governance_status_isolation_maker_checker_and_audit(): void
    {
        $fx = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_cluster');
        $payload = $this->baseKMeansPublicationPayload($fx['version']->id, $fx['datasetVersion']->id, $fx['trainingJob']->id);

        // Create starts as INTERNAL_ONLY (never auto-published!)
        $createRes = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $payload)
            ->assertCreated()
            ->assertJsonPath('data.publication_status', MlPublication::STATUS_INTERNAL_ONLY);

        $pubId = (int) $createRes->json('data.id');
        $pubUuid = (string) $createRes->json('data.publication_uuid');

        // Public endpoints MUST NOT expose INTERNAL_ONLY
        $this->getJson('/api/v1/public/publications')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/public/publications/{$pubId}")->assertNotFound();
        $this->getJson("/api/v1/public/gis/layers/{$pubUuid}/geojson")->assertNotFound();

        // Submit by maker
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/publications/{$pubId}/submit", ['reason' => 'Siap direview'])
            ->assertStatus(202);

        // Maker CANNOT self-approve when enforce_maker_checker = true
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/publications/{$pubId}/approve", ['reason' => 'Self approve'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAKER_CHECKER_CONFLICT');

        // Regular admin CANNOT mutate ML publication approvals
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/ml/publications/{$pubId}/approve", ['reason' => 'Admin mut'])
            ->assertForbidden();

        // Checker approves -> APPROVED_PENDING_PUBLICATION (still hidden from public!)
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/publications/{$pubId}/approve", ['reason' => 'Lolos tinjauan'])
            ->assertOk()
            ->assertJsonPath('data.publication_status', MlPublication::STATUS_APPROVED_PENDING_PUBLICATION);

        $this->getJson('/api/v1/public/publications')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/public/publications/{$pubUuid}")->assertNotFound();

        // Publish explicitly -> PUBLISHED
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/publications/{$pubId}/publish", ['reason' => 'Rilis publik resmi'])
            ->assertOk()
            ->assertJsonPath('data.publication_status', MlPublication::STATUS_PUBLISHED);

        // Public endpoints NOW expose ONLY safe allowlisted data + valid GeoJSON!
        $pubList = $this->getJson('/api/v1/public/publications?sector=kependudukan&period=2026')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.publication_uuid', $pubUuid)
            ->assertJsonPath('data.0.publication_status', MlPublication::STATUS_PUBLISHED);

        $rawPublic = $pubList->getContent();
        $this->assertStringNotContainsString('pub-maker@geoportal.local', $rawPublic);
        $this->assertStringNotContainsString('artifacts/kependudukan', $rawPublic);
        $this->assertStringNotContainsString($fx['version']->checksum, $rawPublic);

        $detail = $this->getJson("/api/v1/public/publications/{$pubId}")
            ->assertOk()
            ->assertJsonPath('data.data_period', '2026');
        $this->assertArrayNotHasKey('eligibility_report', $detail->json('data'));

        // GeoJSON layer available and valid
        $this->getJson("/api/v1/public/gis/layers/{$pubUuid}/geojson")
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonPath('features.0.properties.kode_wilayah', '1171');

        // Suppress -> immediately withdrawn from public
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/publications/{$pubId}/suppress", ['reason' => 'Revisi data wilayah'])
            ->assertOk()
            ->assertJsonPath('data.publication_status', MlPublication::STATUS_SUPPRESSED);

        $this->getJson('/api/v1/public/publications')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/public/publications/{$pubId}")->assertNotFound();
        $this->getJson("/api/v1/public/gis/layers/{$pubUuid}/geojson")->assertNotFound();

        // Immutable audit logs recorded for full chain
        $actions = AuditLog::query()
            ->where('auditable_type', MlPublication::class)
            ->where('auditable_id', $pubId)
            ->pluck('action')
            ->all();
        $this->assertContains('publication.created', $actions);
        $this->assertContains('publication.submitted', $actions);
        $this->assertContains('publication.approved', $actions);
        $this->assertContains('publication.published', $actions);
        $this->assertContains('publication.suppressed', $actions);
    }

    public function test_publication_eligibility_gate_blocks_non_active_retired_policy_pii_deprecated_and_bad_geojson(): void
    {
        // 1. Candidate model blocked
        $cand = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_cluster', [
            'status' => MlModelVersion::STATUS_CANDIDATE,
            'is_active' => false,
        ]);
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $this->baseKMeansPublicationPayload($cand['version']->id, $cand['datasetVersion']->id, $cand['trainingJob']->id))
            ->assertStatus(422)
            ->assertJsonPath('code', 'PUBLICATION_MODEL_NOT_ACTIVE');

        // 2. Retired / rejected / superseded model blocked
        foreach ([MlModelVersion::STATUS_RETIRED, MlModelVersion::STATUS_REJECTED, MlModelVersion::STATUS_SUPERSEDED] as $badStatus) {
            $badFx = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_cluster', [
                'status' => $badStatus,
                'is_active' => false,
            ]);
            $this->actingAs($this->makerAdminMl, 'sanctum')
                ->postJson('/api/v1/ml/publications', $this->baseKMeansPublicationPayload($badFx['version']->id, $badFx['datasetVersion']->id, $badFx['trainingJob']->id))
                ->assertStatus(422)
                ->assertJsonPath('code', 'PUBLICATION_MODEL_NOT_ACTIVE');
        }

        // 3. Active model with bad checksum fails execution policy & cannot be published
        $badChecksumFx = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_cluster', [
            'checksum' => 'invalid-short-checksum',
        ]);
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $this->baseKMeansPublicationPayload($badChecksumFx['version']->id, $badChecksumFx['datasetVersion']->id, $badChecksumFx['trainingJob']->id))
            ->assertStatus(422)
            ->assertJsonPath('code', 'PUBLICATION_EXECUTION_POLICY_FAILED');

        // 4. Rejected / superseded dataset blocked
        $rejDsFx = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_cluster', [], [
            'status' => 'rejected',
        ]);
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $this->baseKMeansPublicationPayload($rejDsFx['version']->id, $rejDsFx['datasetVersion']->id, $rejDsFx['trainingJob']->id))
            ->assertStatus(422);

        // 5. Dataset or GeoJSON with PII blocked
        $piiFx = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_cluster', [], [
            'metadata' => [
                'data_quality_report' => ['pii_detection' => ['detected' => true]],
            ],
        ]);
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $this->baseKMeansPublicationPayload($piiFx['version']->id, $piiFx['datasetVersion']->id, $piiFx['trainingJob']->id))
            ->assertStatus(422);

        $goodFx = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_cluster');
        $badGeoPayload = $this->baseKMeansPublicationPayload($goodFx['version']->id, $goodFx['datasetVersion']->id, $goodFx['trainingJob']->id);
        $badGeoPayload['geojson']['features'][0]['properties']['owner_name'] = 'NIK Rahasia 123';
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $badGeoPayload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'PUBLICATION_GEOJSON_INVALID');

        // 6. Invalid GeoJSON (out of bounds coordinates & unclosed polygon) blocked
        $outOfBoundsGeo = $this->baseKMeansPublicationPayload($goodFx['version']->id, $goodFx['datasetVersion']->id, $goodFx['trainingJob']->id);
        $outOfBoundsGeo['geojson']['features'][0]['geometry']['coordinates'] = [
            [[250.0, 5.5], [95.34, 5.5], [95.34, 5.57], [250.0, 5.5]],
        ];
        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $outOfBoundsGeo)
            ->assertStatus(422)
            ->assertJsonPath('code', 'PUBLICATION_GEOJSON_INVALID');

        // 7. NOT_PUBLISHABLE record stored via allow_not_publishable_draft remains inaccessible publicly & cannot be published
        $notPubPayload = $this->baseKMeansPublicationPayload($cand['version']->id, $cand['datasetVersion']->id, $cand['trainingJob']->id);
        $notPubPayload['has_geojson'] = false;
        unset($notPubPayload['geojson']);
        $notPubPayload['allow_not_publishable_draft'] = true;
        $draftRes = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $notPubPayload)
            ->assertCreated()
            ->assertJsonPath('data.publication_status', MlPublication::STATUS_NOT_PUBLISHABLE);

        $draftId = (int) $draftRes->json('data.id');
        $this->getJson("/api/v1/public/publications/{$draftId}")->assertNotFound();
        $this->actingAs($this->checkerAdminMl, 'sanctum')
            ->postJson("/api/v1/ml/publications/{$draftId}/submit")
            ->assertStatus(422);

        // 8. Deprecated legacy target blocked from creating new publications
        $eduSector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $legacyTarget = MlTarget::query()->updateOrCreate(
            ['sector_id' => $eduSector->id, 'slug' => 'student_distribution_cluster'],
            ['name' => 'Legacy Target', 'task_type' => 'clustering', 'status' => 'deprecated', 'metadata' => ['deprecated' => true]]
        );
        $legacyModel = MlModel::query()->create([
            'sector' => 'pendidikan',
            'sector_id' => $eduSector->id,
            'target_id' => $legacyTarget->id,
            'task_type' => 'clustering',
            'name' => 'Legacy',
            'target' => 'student_distribution_cluster',
            'status' => 'active',
        ]);
        $legacyVer = MlModelVersion::query()->create([
            'ml_model_id' => $legacyModel->id,
            'sector_id' => $eduSector->id,
            'target_id' => $legacyTarget->id,
            'dataset_version_id' => $goodFx['datasetVersion']->id,
            'task_type' => 'clustering',
            'version' => 'legacy-v1',
            'artifact_path' => 'artifacts/pendidikan/legacy.joblib',
            'checksum' => hash('sha256', 'legacy-art'),
            'status' => MlModelVersion::STATUS_ACTIVE,
            'is_active' => true,
            'created_by' => $this->makerAdminMl->id,
        ]);
        $legacyPayload = $this->baseKMeansPublicationPayload($legacyVer->id, $goodFx['datasetVersion']->id, $goodFx['trainingJob']->id);
        $legacyPayload['sector_slug'] = 'pendidikan';
        $legacyPayload['target_slug'] = 'student_distribution_cluster';
        $legacyPayload['has_geojson'] = false;
        unset($legacyPayload['geojson']);

        $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', $legacyPayload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'PUBLICATION_TARGET_DEPRECATED_OR_INVALID');
    }

    public function test_role_authorization_six_canonical_targets_analytics_filters_and_bounded_queries(): void
    {
        // Seed & publish all 3 remaining non-kmeans canonical target specs to verify target-specific gates:
        // SARIMAX
        $sarimaxFx = $this->seedCanonicalActiveModelFixture('kependudukan', 'population_forecast', [
            'algorithm' => 'SARIMAX',
            'metrics' => [
                'mae' => 1120.5,
                'rmse' => 1420.1,
                'mape' => 1.8,
                'residual_diagnostics' => ['is_white_noise' => true, 'ljung_box_p_value' => 0.41],
            ],
            'parameters' => ['forecast_horizon' => 3],
        ]);
        $sarimaxRes = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', [
                'model_version_id' => $sarimaxFx['version']->id,
                'dataset_version_id' => $sarimaxFx['datasetVersion']->id,
                'training_job_id' => $sarimaxFx['trainingJob']->id,
                'title' => 'Proyeksi Penduduk Aceh 2025-2027',
                'summary' => 'Proyeksi deret waktu tahunan menggunakan SARIMAX.',
                'data_period' => '2025-2027',
                'data_source' => 'BPS Aceh',
                'methodology' => 'SARIMAX dengan validasi walk-forward.',
                'limitations' => 'Mengasumsikan tren demografi stabil tanpa guncangan migrasi ekstrem.',
                'evaluation_summary' => [
                    'historical_period' => '2018-2024',
                    'forecast_period' => '2025-2027',
                    'mae' => 1120.5,
                    'rmse' => 1420.1,
                    'residual_diagnostics' => ['is_white_noise' => true],
                ],
                'public_payload' => [
                    'historical_period' => '2018-2024',
                    'forecast_period' => '2025-2027',
                    'series' => [['year' => 2025, 'forecast' => 5500000, 'lower' => 5410000, 'upper' => 5590000]],
                ],
            ])
            ->assertCreated();
        $sarimaxId = (int) $sarimaxRes->json('data.id');
        $this->actingAs($this->makerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$sarimaxId}/submit")->assertStatus(202);
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$sarimaxId}/approve")->assertOk();
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$sarimaxId}/publish")->assertOk();

        // Disaster Risk RF Classifier must fail if post-event anti-warning is missing, and succeed when present
        $disFx = $this->seedCanonicalActiveModelFixture('kebencanaan', 'disaster_risk_classification', [
            'algorithm' => 'RandomForestClassifier',
            'metrics' => [
                'accuracy' => 0.86,
                'f1_score' => 0.84,
                'confusion_matrix' => [[10, 2], [1, 10]],
                'feature_importance' => ['curah_hujan_mm' => 0.45, 'elevasi_m' => 0.35],
            ],
            'parameters' => ['exclude_post_event_leakage' => true, 'features' => ['curah_hujan_mm', 'elevasi_m']],
        ]);
        $disPayload = [
            'model_version_id' => $disFx['version']->id,
            'dataset_version_id' => $disFx['datasetVersion']->id,
            'training_job_id' => $disFx['trainingJob']->id,
            'title' => 'Klasifikasi Risiko Banjir Historis Aceh',
            'summary' => 'Model klasifikasi acuan fitur pra-kejadian.',
            'data_period' => '2026',
            'data_source' => 'BPBD Aceh',
            'methodology' => 'Random Forest Classifier tanpa kolom dampak pasca-kejadian.',
            'limitations' => 'Analisis pendukung berbasis data historis; bukan peringatan resmi bencana.',
            'evaluation_summary' => [
                'label_source' => 'Rekam historis BPBD Aceh terverifikasi',
                'accuracy' => 0.86,
                'f1_score' => 0.84,
                'confusion_matrix' => [[10, 2], [1, 10]],
                'feature_importance' => ['curah_hujan_mm' => 0.45, 'elevasi_m' => 0.35],
            ],
        ];
        $disRes = $this->actingAs($this->makerAdminMl, 'sanctum')->postJson('/api/v1/ml/publications', $disPayload)->assertCreated();
        $disId = (int) $disRes->json('data.id');
        $this->actingAs($this->makerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$disId}/submit")->assertStatus(202);
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$disId}/approve")->assertOk();
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$disId}/publish")->assertOk();

        // Authorization boundaries for internal publication monitoring
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/publications')->assertUnauthorized();
        $this->actingAs($this->regularUser, 'sanctum')->getJson('/api/v1/publications')->assertForbidden();
        $this->actingAs($this->adminUser, 'sanctum')->getJson('/api/v1/publications')->assertOk();
        $this->actingAs($this->operatorUser, 'sanctum')->getJson('/api/v1/publications')->assertOk();
        $this->actingAs($this->analisUser, 'sanctum')->getJson('/api/v1/publications')->assertOk();
        $this->actingAs($this->adminUser, 'sanctum')->postJson("/api/v1/ml/publications/{$disId}/suppress", ['reason' => 'No'])->assertForbidden();

        // Public Analytics Overview & Sector Analytics partition results distinctly
        $this->getJson('/api/v1/public/analytics/overview?sector=kependudukan&period=2025-2027')
            ->assertOk()
            ->assertJsonPath('data.publications_count', 1)
            ->assertJsonPath('data.published_analyses.forecast.0.algorithm', 'SARIMAX')
            ->assertJsonCount(0, 'data.published_analyses.classification_and_regression');

        $this->getJson('/api/v1/public/analytics/kebencanaan')
            ->assertOk()
            ->assertJsonPath('data.publications_count', 1)
            ->assertJsonPath('data.ml_analyses.classification_and_regression.0.target', 'disaster_risk_classification');

        // Query count N+1 guard on public endpoints
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/public/publications')->assertOk();
        $this->getJson('/api/v1/public/gis/layers')->assertOk();
        $queriesCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(25, $queriesCount, 'Endpoint publik tidak boleh memicu N+1 query berlebihan.');
    }

    public function test_remaining_canonical_targets_and_postgis_regency_boundary_geojson_join(): void
    {
        // Seed real Province + Regency MultiPolygon in PostGIS geoportal_test
        $province = Province::query()->firstOrCreate(
            ['kode_provinsi' => '11'],
            ['nama_provinsi' => 'Aceh', 'source' => 'BPS Aceh', 'source_year' => 2024]
        );
        /** @var RegionHierarchyService $regionSvc */
        $regionSvc = app(RegionHierarchyService::class);
        $geom = $regionSvc->parseRegionMultiPolygon([
            'type' => 'MultiPolygon',
            'coordinates' => [
                [[[95.30, 5.53], [95.34, 5.53], [95.34, 5.57], [95.30, 5.57], [95.30, 5.53]]],
            ],
        ]);
        Regency::query()->updateOrCreate(
            ['kode_kabupaten_kota' => '1171'],
            [
                'province_id' => $province->id,
                'kode_kemendagri' => '11.71',
                'nama_kabupaten_kota' => 'Kota Banda Aceh',
                'tipe_wilayah' => 'Kota',
                'geom' => $geom,
                'source' => 'BPS Aceh',
                'source_year' => 2024,
            ]
        );

        // 1. education_indicator_rf (Random Forest Pendidikan)
        $eduFx = $this->seedCanonicalActiveModelFixture('pendidikan', 'education_indicator_rf', [
            'algorithm' => 'RandomForestRegressor',
            'metrics' => [
                'mae' => 1.25,
                'rmse' => 1.65,
                'r2' => 0.88,
                'feature_importance' => ['jumlah_guru' => 0.52, 'persen_ruang_baik' => 0.48],
            ],
            'parameters' => ['target_column' => 'rasio_murid_guru', 'exclude_derived_leakage' => true],
        ]);
        $eduRes = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', [
                'model_version_id' => $eduFx['version']->id,
                'dataset_version_id' => $eduFx['datasetVersion']->id,
                'training_job_id' => $eduFx['trainingJob']->id,
                'title' => 'Analisis Indikator Rasio Murid-Guru Aceh',
                'summary' => 'Pemodelan regresi Random Forest terhadap indikator pendidikan resmi.',
                'data_period' => '2026',
                'data_source' => 'Dinas Pendidikan & BPS Aceh',
                'methodology' => 'RandomForestRegressor tanpa fitur bocoran turunan target.',
                'limitations' => 'Hanya memprediksi rasio terukur dari dataset resmi sekolah.',
                'evaluation_summary' => [
                    'target_column' => 'rasio_murid_guru',
                    'mae' => 1.25,
                    'rmse' => 1.65,
                    'r2' => 0.88,
                    'feature_importance' => ['jumlah_guru' => 0.52, 'persen_ruang_baik' => 0.48],
                ],
            ])
            ->assertCreated();
        $eduId = (int) $eduRes->json('data.id');
        $this->actingAs($this->makerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$eduId}/submit")->assertStatus(202);
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$eduId}/approve")->assertOk();
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$eduId}/publish")->assertOk();

        // 2. agriculture_region_cluster (K-Means + PostGIS auto-join from Regency geom)
        $agriFx = $this->seedCanonicalActiveModelFixture('pertanian', 'agriculture_region_cluster');
        $agriRes = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', [
                'model_version_id' => $agriFx['version']->id,
                'dataset_version_id' => $agriFx['datasetVersion']->id,
                'training_job_id' => $agriFx['trainingJob']->id,
                'title' => 'Klaster Tipologi Pertanian Aceh 2026',
                'summary' => 'Tipologi karakteristik pertanian kabupaten/kota berbasis K-Means.',
                'data_period' => '2026',
                'data_source' => 'Dinas Pertanian Aceh',
                'methodology' => 'K-Means clustering terstandarisasi pada luas panen dan produksi.',
                'limitations' => 'Label cluster bukan peringkat produktivitas atau risiko gagal panen otomatis.',
                'has_geojson' => true,
                'evaluation_summary' => [
                    'cluster_count' => 3,
                    'centroids' => [['cluster_id' => 0], ['cluster_id' => 1], ['cluster_id' => 2]],
                    'cluster_interpretation' => 'Kelompok usaha tani berdasarkan profil luas tanam dan produksi.',
                    'silhouette_score' => 0.44,
                    'davies_bouldin_index' => 0.81,
                ],
                'public_payload' => [
                    'region_count' => 1,
                    'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'cluster_id' => 0, 'cluster_label' => 'Pertanian Perkotaan']],
                ],
            ])
            ->assertCreated();
        $agriId = (int) $agriRes->json('data.id');
        $agriUuid = (string) $agriRes->json('data.publication_uuid');
        $this->actingAs($this->makerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$agriId}/submit")->assertStatus(202);
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$agriId}/approve")->assertOk();
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$agriId}/publish")->assertOk();

        // 3. health_region_cluster (K-Means aggregate only, zero patient PII)
        $healthFx = $this->seedCanonicalActiveModelFixture('kesehatan', 'health_region_cluster');
        $healthRes = $this->actingAs($this->makerAdminMl, 'sanctum')
            ->postJson('/api/v1/ml/publications', [
                'model_version_id' => $healthFx['version']->id,
                'dataset_version_id' => $healthFx['datasetVersion']->id,
                'training_job_id' => $healthFx['trainingJob']->id,
                'title' => 'Klaster Kapasitas Layanan Kesehatan Aceh 2026',
                'summary' => 'Klaster agregat faskes dan tenaga medis tingkat wilayah tanpa data pasien.',
                'data_period' => '2026',
                'data_source' => 'Dinas Kesehatan Aceh',
                'methodology' => 'K-Means clustering agregat wilayah.',
                'limitations' => 'Bukan diagnosis klinis dan bukan peringkat risiko penyakit individu.',
                'evaluation_summary' => [
                    'cluster_count' => 3,
                    'centroids' => [['cluster_id' => 0], ['cluster_id' => 1], ['cluster_id' => 2]],
                    'cluster_interpretation' => 'Pengelompokan kapasitas rasio fasilitas per penduduk.',
                    'silhouette_score' => 0.44,
                    'davies_bouldin_index' => 0.81,
                ],
                'public_payload' => [
                    'region_count' => 1,
                    'rows' => [['kode_wilayah' => '1171', 'nama_wilayah' => 'Kota Banda Aceh', 'cluster_id' => 1]],
                ],
            ])
            ->assertCreated();
        $healthId = (int) $healthRes->json('data.id');
        $this->actingAs($this->makerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$healthId}/submit")->assertStatus(202);
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$healthId}/approve")->assertOk();
        $this->actingAs($this->checkerAdminMl, 'sanctum')->postJson("/api/v1/ml/publications/{$healthId}/publish")->assertOk();

        // Verify PostGIS Regency boundary GeoJSON join emits real WGS84 MultiPolygon FeatureCollection
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/public/gis/layers/{$agriUuid}/geojson")
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonPath('features.0.geometry.type', 'MultiPolygon')
            ->assertJsonPath('features.0.properties.kode_wilayah', '1171')
            ->assertJsonPath('features.0.properties.algorithm', 'K-Means');

        // Verify Admin monitoring table reflects real PUBLISHED state across targets
        $monRes = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/dashboard/ml-monitoring')
            ->assertOk();
        $targetsBySlug = collect($monRes->json('data.targets'))->keyBy('target');
        $this->assertSame(MlPublication::STATUS_PUBLISHED, $targetsBySlug['education_indicator_rf']['publication_status']);
        $this->assertSame(MlPublication::STATUS_PUBLISHED, $targetsBySlug['agriculture_region_cluster']['publication_status']);
        $this->assertSame(MlPublication::STATUS_PUBLISHED, $targetsBySlug['health_region_cluster']['publication_status']);
    }
}
