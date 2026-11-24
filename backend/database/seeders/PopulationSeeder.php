<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PopulationSeeder extends Seeder
{
    public function run(): void
    {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException(
                'Konfigurasi ML Service belum tersedia untuk seeding clustering kependudukan.'
            );
        }

        $response = Http::acceptJson()
            ->asJson()
            ->withHeaders(['X-ML-API-Key' => $apiKey])
            ->timeout((int) config('services.ml.timeout', 30))
            ->post("{$baseUrl}/api/ml/kependudukan/cluster-all");

        if (! $response->successful()) {
            throw new RuntimeException(
                "ML Service gagal menghasilkan cluster kependudukan (HTTP {$response->status()})."
            );
        }

        $rows = $response->json('data.rows');

        if (! is_array($rows) || count($rows) !== 23) {
            throw new RuntimeException(
                'ML Service tidak mengembalikan 23 hasil wilayah kependudukan.'
            );
        }

        DB::transaction(function () use ($rows): void {
            DB::table('population_cluster_results')->delete();

            foreach ($rows as $row) {
                DB::table('population_cluster_results')->insert([
                    'kode_wilayah' => (string) $row['kode_wilayah'],
                    'nama_wilayah' => (string) $row['nama_wilayah'],
                    'tahun' => (int) $row['tahun'],
                    'jumlah_penduduk' => (int) $row['jumlah_penduduk'],
                    'kepadatan_penduduk_per_km2' => (float) $row['kepadatan_penduduk_per_km2'],
                    'laju_pertumbuhan_penduduk_persen' => (float) $row['laju_pertumbuhan_penduduk_persen'],
                    'cluster_id' => (int) $row['cluster_id'],
                    'sumber' => 'ML KMeans BPS Aceh 2024',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
};
