<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SectorDatasetConsolidationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ConsolidateSectorDatasetCommand extends Command
{
    protected $signature = 'datasets:consolidate
        {sector : Slug sektor (kependudukan, pendidikan, pertanian, kesehatan, kebencanaan)}
        {target : Slug target ML}
        {--version=* : ID dataset_version yang dikonsolidasikan; kosong berarti semua versi target}
        {--actor= : Email user admin_ml pelaku konsolidasi}
        {--dry-run : Hitung hasil merge tanpa menyimpan dataset/versi baru}
        {--force : Izinkan penulisan pada database utama (memerlukan persetujuan)}';

    protected $description = 'Konsolidasi multi-sumber dataset sektoral dengan provenance dan deteksi konflik.';

    public function handle(SectorDatasetConsolidationService $service): int
    {
        $database = (string) DB::connection()->getDatabaseName();
        $dryRun = (bool) $this->option('dry-run');

        if ($database === 'geoportal' && ! (bool) $this->option('force') && ! $dryRun) {
            $this->error('Database utama geoportal bersifat read-only. Gunakan --dry-run atau tunggu persetujuan.');

            return self::FAILURE;
        }

        try {
            $actor = $this->resolveActor($dryRun);
            if (! $actor) {
                $this->error('Tidak ada user admin_ml. Tentukan --actor=<email>.');

                return self::FAILURE;
            }

            $versions = array_values(array_filter(
                array_map('intval', (array) $this->option('version')),
                fn (int $id): bool => $id > 0,
            ));

            $result = $service->consolidate(
                (string) $this->argument('sector'),
                (string) $this->argument('target'),
                $versions,
                $actor,
                $dryRun,
            );

            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveActor(bool $dryRun): ?User
    {
        $email = $this->option('actor');
        $query = User::query();

        if (is_string($email) && $email !== '') {
            return $query->where('email', $email)->where('role', 'admin_ml')->first();
        }

        $existing = $query->where('role', 'admin_ml')->orderBy('id')->first();
        if ($existing || ! $dryRun) {
            return $existing;
        }

        return User::query()->create([
            'name' => 'Consolidation Dry Run',
            'email' => 'consolidation-dry-run-'.uniqid().'@invalid.local',
            'password' => hash('sha256', random_bytes(32)),
            'role' => 'admin_ml',
        ]);
    }
}
