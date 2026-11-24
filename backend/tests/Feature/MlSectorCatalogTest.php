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

        $this->seed(MlSectorSeeder::class);
    }

    public function test_catalog_lists_all_supported_sector_statuses(): void
    {
        $this->getJson('/api/v1/ml/catalog')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonFragment(['slug' => 'kependudukan', 'status' => 'ready'])
            ->assertJsonFragment(['slug' => 'pendidikan', 'status' => 'ready'])
            ->assertJsonFragment(['slug' => 'kesehatan', 'status' => 'not_ready'])
            ->assertJsonFragment(['slug' => 'pertanian', 'status' => 'not_ready'])
            ->assertJsonFragment(['slug' => 'kebencanaan', 'status' => 'not_ready']);
    }

    public function test_education_target_is_distinguished_from_dropout(): void
    {
        $this->getJson('/api/v1/ml/catalog/pendidikan')
            ->assertOk()
            ->assertJsonPath('data.slug', 'pendidikan')
            ->assertJsonFragment([
                'slug' => 'student_distribution_cluster',
                'task_type' => 'clustering',
                'status' => 'ready',
            ]);

        $this->getJson('/api/v1/ml/catalog/pendidikan')
            ->assertJsonMissing(['slug' => 'dropout']);
    }
}
