<?php

use Database\Seeders\MlSectorSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ml_sectors') || ! Schema::hasTable('ml_targets')) {
            return;
        }

        // Sync canonical 5 sectors & 6 targets aligned with Tahap 7A-1 algorithm architecture
        (new MlSectorSeeder())->run();

        // Ensure superseded legacy targets exist as deprecated tombstones so
        // fresh QA/test installs enforce the exact same deprecation guards as upgraded databases.
        $legacyDefinitions = [
            'student_distribution_cluster' => [
                'sector' => 'pendidikan',
                'name' => 'Klasterisasi Distribusi Siswa (Deprecated)',
                'task_type' => 'clustering',
            ],
            'health_risk_classification' => [
                'sector' => 'kesehatan',
                'name' => 'Klasifikasi Risiko Kesehatan (Deprecated)',
                'task_type' => 'classification',
            ],
            'agricultural_productivity' => [
                'sector' => 'pertanian',
                'name' => 'Produktivitas Pertanian (Deprecated)',
                'task_type' => 'regression',
            ],
            'disaster_hotspot_clustering' => [
                'sector' => 'kebencanaan',
                'name' => 'Klasterisasi Hotspot Bencana (Deprecated)',
                'task_type' => 'clustering',
            ],
        ];

        $sectorIds = DB::table('ml_sectors')->pluck('id', 'slug');

        foreach ($legacyDefinitions as $slug => $def) {
            $sectorId = $sectorIds[$def['sector']] ?? null;
            if ($sectorId === null) {
                continue;
            }

            $existing = DB::table('ml_targets')
                ->where('sector_id', $sectorId)
                ->where('slug', $slug)
                ->first(['id', 'metadata']);

            $meta = [];
            if ($existing !== null && is_string($existing->metadata)) {
                $decoded = json_decode($existing->metadata, true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }
            $meta['deprecated'] = true;
            $meta['superseded_in_phase'] = '7A-1';

            if ($existing !== null) {
                DB::table('ml_targets')
                    ->where('id', $existing->id)
                    ->update([
                        'status' => 'deprecated',
                        'metadata' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('ml_targets')->insert([
                    'sector_id' => $sectorId,
                    'slug' => $slug,
                    'name' => $def['name'],
                    'task_type' => $def['task_type'],
                    'status' => 'deprecated',
                    'metadata' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('ml_targets')) {
            return;
        }

        $legacySlugs = [
            'student_distribution_cluster',
            'health_risk_classification',
            'agricultural_productivity',
            'disaster_hotspot_clustering',
        ];

        DB::table('ml_targets')
            ->whereIn('slug', $legacySlugs)
            ->update([
                'status' => 'not_ready',
                'updated_at' => now(),
            ]);
    }
};
