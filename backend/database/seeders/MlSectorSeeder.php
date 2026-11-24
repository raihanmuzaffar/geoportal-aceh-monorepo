<?php

namespace Database\Seeders;

use App\Models\MlSector;
use App\Models\MlTarget;
use Illuminate\Database\Seeder;

class MlSectorSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('ml_sectors', []) as $sectorSlug => $sectorData) {
            $sector = MlSector::query()->updateOrCreate(
                ['slug' => $sectorSlug],
                [
                    'name' => $sectorData['name'],
                    'description' => $sectorData['description'] ?? null,
                    'status' => $sectorData['status'] ?? 'not_ready',
                    'metadata' => [
                        'source' => 'backend/config/ml_sectors.php',
                    ],
                ],
            );

            foreach ($sectorData['targets'] ?? [] as $targetSlug => $targetData) {
                MlTarget::query()->updateOrCreate(
                    [
                        'sector_id' => $sector->id,
                        'slug' => $targetSlug,
                    ],
                    [
                        'name' => $targetData['name'],
                        'task_type' => $targetData['task_type'],
                        'target_type' => $targetData['target_type'] ?? null,
                        'unit' => $targetData['unit'] ?? null,
                        'period_scope' => $targetData['period_scope'] ?? null,
                        'region_scope' => $targetData['region_scope'] ?? null,
                        'data_requirements' => $targetData['data_requirements'] ?? null,
                        'algorithms' => $targetData['algorithms'] ?? null,
                        'metrics' => $targetData['metrics'] ?? null,
                        'limitations' => $targetData['limitations'] ?? null,
                        'metadata' => [
                            'source' => 'backend/config/ml_sectors.php',
                        ],
                        'status' => $targetData['status'] ?? 'not_ready',
                    ],
                );
            }
        }
    }
}
