<?php

namespace Tests\Feature;

use App\Models\DatasetAcquisition;
use App\Models\DatasetVersion;
use App\Models\User;
use App\Services\OfficialDatasetAcquisitionService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OfficialDatasetAcquisitionPersistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Persistence akuisisi resmi diuji pada PostgreSQL geoportal_test.');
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

    public function test_acquisition_persists_immutable_version_provenance_and_deduplicates_checksum(): void
    {
        $csv = implode("\n", [
            'bps_kode_kabupaten,bps_nama_kabupaten,tahun,jumlah_penduduk',
            '1101,Kabupaten Simeulue,2024,81110',
            '1102,Kabupaten Aceh Singkil,2024,70000',
            '1103,Kabupaten Aceh Selatan,2024,60000',
            '1104,Kabupaten Aceh Tenggara,2024,50000',
        ])."\n";
        Http::fake([
            'https://data.acehprov.go.id/*' => Http::response($csv, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
            ]),
        ]);

        $actor = User::factory()->create(['role' => 'admin_ml']);
        $service = app(OfficialDatasetAcquisitionService::class);

        $first = $service->acquireFromAllowlistedUrl([
            'source_key' => 'ckan_aceh_kependudukan_jumlah_bps',
            'target_slug' => 'population_cluster',
            'period_year' => 2024,
        ], $actor);

        $expectedChecksum = hash('sha256', $csv);
        $version = $first['version'];
        $dataset = $first['dataset'];
        $acquisition = $first['acquisition'];

        $this->assertSame($expectedChecksum, $version->checksum);
        $this->assertSame($expectedChecksum, $dataset->checksum);
        $this->assertTrue(Storage::disk('local')->exists($version->stored_path));
        $this->assertSame('uploaded', $version->status);
        $this->assertSame('population_cluster', $version->metadata['target_slug']);
        $this->assertSame('ckan_aceh_kependudukan_jumlah_bps', $version->metadata['source_catalog_key']);

        $this->assertInstanceOf(DatasetAcquisition::class, $acquisition);
        $this->assertSame($expectedChecksum, $acquisition->file_checksum_sha256);
        $this->assertSame($version->id, $acquisition->dataset_version_id);
        $this->assertSame('acquired', $acquisition->status);
        $this->assertDatabaseCount('dataset_acquisitions', 1);

        $second = $service->acquireFromAllowlistedUrl([
            'source_key' => 'ckan_aceh_kependudukan_jumlah_bps',
            'target_slug' => 'population_cluster',
            'period_year' => 2024,
        ], $actor);

        $this->assertSame($version->id, $second['version']->id);
        $this->assertSame($dataset->id, $second['dataset']->id);
        $this->assertTrue((bool) ($second['acquisition']->metadata['deduplicated_existing_version'] ?? false));
        $this->assertSame(
            1,
            DatasetVersion::query()->where('checksum', $expectedChecksum)->count(),
        );
        $this->assertDatabaseCount('dataset_acquisitions', 2);
    }
}
