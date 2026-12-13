<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use App\Services\DatasetImportService;
use App\Services\DatasetValidationService;
use App\Services\MlModelGovernanceService;
use App\Services\MlService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class P1EducationAndP2PrivacyRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_pendidikan_uses_canonical_education_indicator_rf_target(): void
    {
        $actor = User::factory()->create(['role' => 'admin_ml']);
        $sector = MlSector::query()->firstOrCreate(
            ['slug' => 'pendidikan'],
            ['name' => 'Pendidikan', 'status' => 'not_ready']
        );
        $target = MlTarget::query()->firstOrCreate(
            ['sector_id' => $sector->id, 'slug' => 'education_indicator_rf'],
            ['name' => 'Indikator Pendidikan RF', 'task_type' => 'classification_or_regression', 'status' => 'not_ready']
        );

        $dataset = Dataset::query()->create([
            'title' => 'Dataset Pendidikan Resmi',
            'source' => 'Kemendikbud / BPS',
            'status' => 'approved',
            'original_name' => 'pendidikan_resmi.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/pendidikan/pendidikan_resmi.csv',
            'size_bytes' => 1024,
            'category' => 'pendidikan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'uploaded_by' => $actor->id,
            'checksum' => hash('sha256', 'edu-ds-1'),
        ]);
        $version = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'classification_or_regression',
            'version_number' => 1,
            'original_name' => 'pendidikan_resmi.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/pendidikan/pendidikan_resmi.csv',
            'size_bytes' => 1024,
            'checksum' => hash('sha256', 'edu-dsv-1'),
            'status' => 'approved',
            'dataset_classification' => 'OFFICIAL',
            'uploaded_by' => $actor->id,
        ]);
        DatasetValidationResult::query()->create([
            'dataset_version_id' => $version->id,
            'validator' => 'unified-ml-contract-validator',
            'status' => 'passed',
            'checked_rows' => 1,
            'valid_rows' => 1,
            'invalid_rows' => 0,
            'started_at' => now()->subSeconds(2),
            'finished_at' => now(),
        ]);

        $validationMock = Mockery::mock(DatasetValidationService::class);
        $validationMock->shouldReceive('normalizeRowsForVersion')
            ->once()
            ->with(Mockery::on(fn ($v) => $v->id === $version->id), 'education_indicator_rf')
            ->andReturn(['rows' => [['kode_wilayah' => '1171', 'rasio_murid_guru' => 14.5]]]);

        $this->app->instance(DatasetValidationService::class, $validationMock);

        $service = app(DatasetImportService::class);
        $import = $service->importPendidikan($version, $actor->id);

        $this->assertSame('completed', $import->status);
        $this->assertSame(1, $import->rows_imported);
    }

    public function test_dataset_show_and_governance_mutations_do_not_expose_user_email(): void
    {
        Storage::fake('local');

        $uploader = User::factory()->create(['role' => 'admin_ml', 'email' => 'uploader@example.test']);
        $approver = User::factory()->create(['role' => 'admin_ml', 'email' => 'approver@example.test']);

        $sector = MlSector::query()->firstOrCreate(
            ['slug' => 'kependudukan'],
            ['name' => 'Kependudukan', 'status' => 'ready']
        );
        $target = MlTarget::query()->firstOrCreate(
            ['sector_id' => $sector->id, 'slug' => 'population_cluster'],
            ['name' => 'Klaster Kependudukan', 'task_type' => 'clustering', 'status' => 'ready']
        );

        $dataset = Dataset::query()->create([
            'title' => 'Dataset Kependudukan',
            'original_name' => 'kependudukan_resmi.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/kependudukan/kependudukan_resmi.csv',
            'size_bytes' => 1024,
            'category' => 'kependudukan',
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'uploaded_by' => $uploader->id,
            'checksum' => hash('sha256', 'pop-ds-1'),
        ]);
        $datasetVersion = DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'version_number' => 1,
            'original_name' => 'kependudukan_resmi.csv',
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/kependudukan/kependudukan_resmi.csv',
            'size_bytes' => 1024,
            'checksum' => hash('sha256', 'pop-dsv-1'),
            'status' => 'approved',
            'dataset_classification' => 'OFFICIAL',
            'uploaded_by' => $uploader->id,
        ]);

        Sanctum::actingAs($approver);
        $showRes = $this->getJson("/api/v1/datasets/{$dataset->id}")->assertOk();
        $uploaderPayload = $showRes->json('data.uploader');
        $this->assertSame($uploader->id, $uploaderPayload['id']);
        $this->assertSame($uploader->name, $uploaderPayload['name']);
        $this->assertSame($uploader->role, $uploaderPayload['role']);
        $this->assertArrayNotHasKey('email', $uploaderPayload);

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
        $v1Checksum = hash('sha256', 'mv-1');
        $v1 = MlModelVersion::query()->create([
            'ml_model_id' => $model->id,
            'dataset_version_id' => $datasetVersion->id,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => 'clustering',
            'version' => 'v1.0.0',
            'disk' => 'local',
            'artifact_path' => $artifactPath,
            'checksum' => $v1Checksum,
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
                'artifact_checksum' => $v1Checksum,
                'dataset_checksum' => $datasetVersion->checksum,
            ],
            'status' => MlModelVersion::STATUS_SUPERSEDED,
            'is_active' => false,
            'created_by' => $uploader->id,
            'approved_by' => $approver->id,
        ]);

        $mlMock = Mockery::mock(MlService::class);
        $this->app->instance(MlService::class, $mlMock);

        $governance = app(MlModelGovernanceService::class);
        $rollbackApproval = $governance->requestRollback($model, $uploader, 'Rollback ke v1', $v1->id);
        $rollbackArr = $rollbackApproval->toArray();
        $this->assertArrayNotHasKey('email', $rollbackArr['requester']);
        $this->assertSame($uploader->role, $rollbackArr['requester']['role']);

        $rejectedApproval = $governance->rejectApproval($rollbackApproval, $approver, 'Ditolak untuk uji');
        $rejectedArr = $rejectedApproval->toArray();
        $this->assertArrayNotHasKey('email', $rejectedArr['requester']);
        $this->assertArrayNotHasKey('email', $rejectedArr['decider']);
    }
}
