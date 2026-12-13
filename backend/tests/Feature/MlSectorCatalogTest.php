<?php

namespace Tests\Feature;

use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MlSectorCatalogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped(
                'Catalog ML lifecycle testing requires PostgreSQL/PostGIS.'
            );
        }

        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_catalog_lists_all_supported_sector_statuses(): void
    {
        $this->getJson('/api/v1/ml/catalog')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonFragment(['slug' => 'kependudukan', 'status' => 'ready'])
            ->assertJsonFragment(['slug' => 'pendidikan', 'status' => 'not_ready'])
            ->assertJsonFragment(['slug' => 'kesehatan', 'status' => 'not_ready'])
            ->assertJsonFragment(['slug' => 'pertanian', 'status' => 'not_ready'])
            ->assertJsonFragment(['slug' => 'kebencanaan', 'status' => 'not_ready']);
    }

    public function test_education_and_reconstructed_sector_targets_match_final_algorithm_decisions(): void
    {
        $this->getJson('/api/v1/ml/catalog/pendidikan')
            ->assertOk()
            ->assertJsonPath('data.slug', 'pendidikan')
            ->assertJsonFragment([
                'slug' => 'education_indicator_rf',
                'task_type' => 'classification_or_regression',
            ])
            ->assertJsonMissing(['slug' => 'dropout']);

        $this->getJson('/api/v1/ml/catalog/pertanian')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'agriculture_region_cluster', 'task_type' => 'clustering']);

        $this->getJson('/api/v1/ml/catalog/kesehatan')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'health_region_cluster', 'task_type' => 'clustering']);

        $this->getJson('/api/v1/ml/catalog/kebencanaan')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'disaster_risk_classification', 'task_type' => 'classification']);
    }
}
