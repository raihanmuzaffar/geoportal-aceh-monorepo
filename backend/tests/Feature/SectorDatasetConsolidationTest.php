<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlTarget;
use App\Models\User;
use App\Services\DatasetValidationService;
use App\Services\SectorDatasetConsolidationService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SectorDatasetConsolidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Konsolidasi multi-sumber diuji pada PostgreSQL geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_merges_complementary_sources_with_provenance_and_conflict_detection(): void
    {
        $actor = User::factory()->create(['role' => 'admin_ml']);
        $densityVersion = $this->createVersion(
            $actor,
            'Kepadatan Penduduk',
            'ckan_aceh_kependudukan_kepadatan_bps',
            implode("\n", [
                'bps_kode_kabupaten,bps_nama_kabupaten,tahun,kepadatan_penduduk,laju_pertumbuhan_penduduk_persen',
                '1101,Kabupaten Simeulue,2024,100,1.5',
                '1102,Kabupaten Aceh Singkil,2024,120,1.2',
                '1103,Kabupaten Aceh Selatan,2024,130,1.1',
                '1104,Kabupaten Aceh Tenggara,2024,140,1.0',
            ])."\n",
        );
        $populationVersion = $this->createVersion(
            $actor,
            'Jumlah Penduduk',
            'ckan_aceh_kependudukan_jumlah_bps',
            implode("\n", [
                'bps_kode_kabupaten,bps_nama_kabupaten,tahun,jumlah_penduduk,kepadatan_penduduk',
                '1101,Kabupaten Simeulue,2024,81110,99',
                '1102,Kabupaten Aceh Singkil,2024,70000,119',
                '1103,Kabupaten Aceh Selatan,2024,60000,130',
                '1104,Kabupaten Aceh Tenggara,2024,50000,139',
            ])."\n",
        );

        $service = app(SectorDatasetConsolidationService::class);
        $result = $service->consolidate(
            'kependudukan',
            'population_cluster',
            [(int) $densityVersion->id, (int) $populationVersion->id],
            $actor,
        );

        $this->assertSame('consolidated', $result['status']);
        $this->assertTrue($result['persisted']);
        $this->assertSame(4, $result['merged_rows']);
        $this->assertSame(3, $result['conflict_count']);
        $this->assertSame('passed', $result['validation_status']);

        $consolidated = DatasetVersion::query()->findOrFail($result['dataset_version_id']);
        $consolidated->load('dataset');
        $this->assertSame('validated', $consolidated->status);
        $this->assertSame($result['checksum_sha256'], $consolidated->checksum);
        $this->assertTrue(Storage::disk('local')->exists($consolidated->stored_path));
        $this->assertTrue(Storage::disk('local')->exists($result['provenance_path']));

        $meta = $consolidated->metadata;
        $this->assertSame(2, count($meta['consolidation']['input_versions']));
        $this->assertSame(3, $meta['consolidation']['conflict_count']);
        $this->assertArrayHasKey('kepadatan_penduduk_per_km2', $meta['consolidation']['field_source_counts']);

        $parsed = app(DatasetValidationService::class)->readRows($consolidated);
        $row = collect($parsed['rows'])->firstWhere('kode_wilayah', '1101');
        $this->assertNotNull($row);
        $this->assertSame(81110.0, (float) $row['jumlah_penduduk']);
        $this->assertSame(100.0, (float) $row['kepadatan_penduduk_per_km2']);
        $this->assertSame(1.5, (float) $row['laju_pertumbuhan_penduduk_persen']);

        $conflict = collect($result['conflicts'])->firstWhere('field', 'kepadatan_penduduk_per_km2');
        $this->assertNotNull($conflict);
        $this->assertSame('ckan_aceh_kependudukan_kepadatan_bps', $conflict['chosen_source_key']);
        $this->assertSame('ckan_aceh_kependudukan_jumlah_bps', $conflict['rejected_source_key']);
    }

    public function test_dry_run_does_not_persist_dataset_or_version(): void
    {
        $actor = User::factory()->create(['role' => 'admin_ml']);
        $version = $this->createVersion(
            $actor,
            'Kepadatan Penduduk',
            'ckan_aceh_kependudukan_kepadatan_bps',
            implode("\n", [
                'bps_kode_kabupaten,bps_nama_kabupaten,tahun,kepadatan_penduduk',
                '1101,Kabupaten Simeulue,2024,100',
                '1102,Kabupaten Aceh Singkil,2024,120',
                '1103,Kabupaten Aceh Selatan,2024,130',
                '1104,Kabupaten Aceh Tenggara,2024,140',
            ])."\n",
        );

        $before = Dataset::query()->count();
        $result = app(SectorDatasetConsolidationService::class)->consolidate(
            'kependudukan',
            'population_cluster',
            [(int) $version->id],
            $actor,
            true,
        );

        $this->assertSame('dry_run_ok', $result['status']);
        $this->assertFalse($result['persisted']);
        $this->assertSame(4, $result['merged_rows']);
        $this->assertSame($before, Dataset::query()->count());
    }

    private function createVersion(User $actor, string $title, string $sourceKey, string $csv): DatasetVersion
    {
        $path = 'datasets/kependudukan/'.uniqid().'.csv';
        Storage::disk('local')->put($path, $csv);
        $target = MlTarget::query()->where('slug', 'population_cluster')->firstOrFail();

        $dataset = Dataset::query()->create([
            'uploaded_by' => $actor->id,
            'category' => 'kependudukan',
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'title' => $title,
            'source' => 'BPS Aceh',
            'status' => 'uploaded',
            'original_name' => basename($path),
            'format' => 'csv',
            'disk' => 'private',
            'stored_path' => $path,
            'size_bytes' => strlen($csv),
            'checksum' => hash('sha256', $csv),
            'metadata' => ['target_slug' => 'population_cluster'],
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
            'row_count' => 4,
            'status' => 'validated',
            'metadata' => [
                'target_slug' => 'population_cluster',
                'source_catalog_key' => $sourceKey,
                'provenance' => [
                    'source_catalog_key' => $sourceKey,
                    'dataset_classification' => 'OFFICIAL',
                ],
            ],
        ]);
    }
}
