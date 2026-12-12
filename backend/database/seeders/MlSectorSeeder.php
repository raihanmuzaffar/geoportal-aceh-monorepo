<?php

namespace Database\Seeders;

use App\Models\MlSector;
use App\Models\MlTarget;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MlSectorSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (config('ml_sectors', []) as $sectorSlug => $sectorData) {
                $sectorStaticMetadata = [
                    'source' => 'backend/config/ml_sectors.php',
                ];

                $sectorAttributes = [
                    'name' => $sectorData['name'],
                    'description' => $sectorData['description'] ?? null,
                    'metadata' => $sectorStaticMetadata,
                ];

                $sector = MlSector::query()->where('slug', $sectorSlug)->first();
                if ($sector === null) {
                    $sector = MlSector::query()->create(array_merge(
                        ['slug' => $sectorSlug],
                        $sectorAttributes,
                        ['status' => $sectorData['status'] ?? 'not_ready'],
                    ));
                } else {
                    $existingSectorMetadata = is_array($sector->metadata) ? $sector->metadata : [];
                    $sectorAttributes['metadata'] = array_merge($existingSectorMetadata, $sectorStaticMetadata);
                    $sector->fill($sectorAttributes)->save();
                }

                foreach ($sectorData['targets'] ?? [] as $targetSlug => $targetData) {
                    $targetStaticMetadata = array_merge(
                        ['source' => 'backend/config/ml_sectors.php'],
                        $targetData['metadata'] ?? [],
                    );

                    $targetAttributes = [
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
                        'metadata' => $targetStaticMetadata,
                    ];

                    $target = MlTarget::query()
                        ->where('sector_id', $sector->id)
                        ->where('slug', $targetSlug)
                        ->first();

                    if ($target === null) {
                        MlTarget::query()->create(array_merge(
                            [
                                'sector_id' => $sector->id,
                                'slug' => $targetSlug,
                            ],
                            $targetAttributes,
                            ['status' => $targetData['status'] ?? 'not_ready'],
                        ));
                    } else {
                        $existingTargetMetadata = is_array($target->metadata) ? $target->metadata : [];
                        $targetAttributes['metadata'] = array_merge($existingTargetMetadata, $targetStaticMetadata);
                        $target->fill($targetAttributes)->save();
                    }
                }
            }
        });
    }
}
