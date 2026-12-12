<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlTarget;
use App\Models\PopulationAnnualMetric;
use App\Models\User;
use App\Services\AnnualMetricIngestionService;
use App\Services\AnnualSectorMetricService;
use App\Services\DatasetValidationService;
use Database\Seeders\BpsAcehRegionSeeder;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AnnualMetricIngestionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Ingest metrik tahunan diuji pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
        $this->seed(BpsAcehRegionSeeder::class);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_validated_dataset_is_ingested_into_verified_population_metrics(): void
    {
        $actor = User::factory()->create(['role' => 'admin_ml']);
        $version = $this->createValidatedVersion($actor, implode("\n", [
            'bps_kode_kabupaten,bps_nama_kabupaten,tahun,jumlah_penduduk,kepadatan_penduduk,laju_pertumbuhan_penduduk_persen',
            '1101,Kabupaten Simeulue,2024,81110,100,1.5',
            '1102,Kabupaten Aceh Singkil,2024,70000,120,1.2',
            '1103,Kabupaten Aceh Selatan,2024,60000,130,1.1',
            '1104,Kabupaten Aceh Tenggara,2024,50000,140,1.0',
        ])."\n");

        $result = app(AnnualMetricIngestionService::class)->ingest($version, $actor, markVerified: true);

        $this->assertSame('ingested', $result['status']);
        $this->assertTrue($result['persisted']);
        $this->assertSame(4, $result['created']);
        $this->assertSame(0, $result['skipped']);
        $this->assertSame(4, PopulationAnnualMetric::query()->where('is_verified', true)->count());

        $row = PopulationAnnualMetric::query()->where('kode_wilayah', '1104')->firstOrFail();
        $this->assertSame(50000, (int) $row->jumlah_penduduk);
        $this->assertSame($version->id, (int) $row->dataset_version_id);
        $this->assertSame('BPBA Aceh', $row->sumber_data);

        $readiness = app(AnnualSectorMetricService::class)->evaluateMlReadiness('kependudukan');
        $this->assertTrue($readiness['target_readiness']['population_cluster']);
        $this->assertSame(4, $readiness['verified_distinct_regencies']);
    }

    public function test_invalid_rows_are_reported_not_zero_filled(): void
    {
        $actor = User::factory()->create(['role' => 'admin_ml']);
        $version = $this->createVersion($actor, implode("\n", [
            'bps_kode_kabupaten,bps_nama_kabupaten,tahun,jumlah_penduduk,kepadatan_penduduk,laju_pertumbuhan_penduduk_persen',
            '1101,Kabupaten Simeulue,2024,81110,100,1.5',
            '1102,Kabupaten Aceh Singkil,2024,70000,,1.2',
            '9999,Kabupaten Tidak Dikenal,2024,70000,120,1.2',
            '1103,Kabupaten Aceh Selatan,2024,,130,1.1',
        ])."\n", 'validated');

        $result = app(AnnualMetricIngestionService::class)->ingest($version, $actor);

        $this->assertSame(2, $result['created']);
        $this->assertSame(2, $result['skipped']);
        $this->assertSame(2, PopulationAnnualMetric::query()->count());
        $this->assertSame(0, PopulationAnnualMetric::query()->where('is_verified', true)->count());

        $reasons = implode(' ', array_column($result['anomalies'], 'reason'));
        $this->assertStringContainsString('tidak dikenal di Aceh', $reasons);
        $this->assertStringContainsString('jumlah_penduduk', $reasons);
        $this->assertNull(PopulationAnnualMetric::query()->where('kode_wilayah', '1102')->value('kepadatan_penduduk_per_km2'));
    }

    public function test_mark_verified_is_refused_without_passed_validation(): void
    {
        $actor = User::factory()->create(['role' => 'admin_ml']);
        $version = $this->createVersion($actor, "bps_kode_kabupaten,bps_nama_kabupaten,tahun,jumlah_penduduk\n1101,Kabupaten Simeulue,2024,81110\n", 'uploaded');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Verifikasi metrik hanya boleh');

        app(AnnualMetricIngestionService::class)->ingest($version, $actor, markVerified: true);
    }

    private function createValidatedVersion(User $actor, string $csv): DatasetVersion
    {
        $version = $this->createVersion($actor, $csv, 'validated');
        $validation = app(DatasetValidationService::class)->validate($version);

        DatasetValidationResult::query()->create([
            'dataset_version_id' => $version->id,
            'validator' => 'configurable',
            'status' => $validation['status'],
            'checked_rows' => $validation['checked_rows'],
            'valid_rows' => $validation['valid_rows'],
            'invalid_rows' => $validation['invalid_rows'],
            'column_report' => $validation['column_report'],
            'anomalies' => $validation['anomalies'],
            'recommendations' => $validation['recommendations'],
            'started_at' => $validation['started_at'],
            'finished_at' => $validation['finished_at'],
        ]);

        $this->assertSame('passed', $validation['status'], json_encode($validation['data_quality_report']['dimensions'] ?? []));

        return $version;
    }

    private function createVersion(User $actor, string $csv, string $status): DatasetVersion
    {
        $path = 'datasets/kependudukan/'.uniqid('', true).'.csv';
        Storage::disk('local')->put($path, $csv);
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();

        $dataset = Dataset::query()->create([
            'uploaded_by' => $actor->id,
            'category' => 'kependudukan',
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'title' => 'Jumlah Penduduk Aceh 2024',
            'source' => 'BPBA Aceh',
            'status' => $status,
            'original_name' => basename($path),
            'format' => 'csv',
            'disk' => 'private',
            'stored_path' => $path,
            'size_bytes' => strlen($csv),
            'checksum' => hash('sha256', $csv),
            'metadata' => [
                'target_slug' => 'population_cluster',
                'provenance' => [
                    'source_organization' => 'BPBA Aceh',
                    'dataset_classification' => 'OFFICIAL',
                ],
            ],
        ]);

        return DatasetVersion::query()->create([
            'dataset_id' => $dataset->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'version_number' => 1,
            'original_name' => basename($path),
            'format' => 'csv',
            'disk' => 'private',
            'stored_path' => $path,
            'size_bytes' => strlen($csv),
            'checksum' => hash('sha256', $csv),
            'row_count' => max(0, substr_count(trim($csv), "\n")),
            'status' => $status,
            'metadata' => [
                'target_slug' => 'population_cluster',
                'source_catalog_key' => 'ckan_aceh_kependudukan_jumlah_bps',
                'provenance' => [
                    'source_catalog_key' => 'ckan_aceh_kependudukan_jumlah_bps',
                    'source_organization' => 'BPBA Aceh',
                    'dataset_classification' => 'OFFICIAL',
                ],
            ],
        ]);
    }
}
