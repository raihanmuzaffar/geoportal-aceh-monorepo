<?php

namespace App\Console\Commands;

use App\Models\DatasetVersion;
use App\Models\User;
use App\Services\AnnualMetricIngestionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class IngestAnnualMetricsCommand extends Command
{
    protected $signature = 'datasets:ingest-annual
        {version : ID dataset_version yang telah tervalidasi}
        {--actor= : Email user admin_ml pelaku ingest}
        {--mark-verified : Tandai baris hasil ingest sebagai terverifikasi (hanya untuk versi tervalidasi)}
        {--dry-run : Hitung hasil ingest tanpa menyimpan metrik tahunan}
        {--force : Izinkan penulisan pada database utama (memerlukan persetujuan)}';

    protected $description = 'Mengubah dataset version tervalidasi menjadi metrik tahunan sektoral kanonik.';

    public function handle(AnnualMetricIngestionService $service): int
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

            $version = DatasetVersion::query()->with('dataset')->find((int) $this->argument('version'));
            if (! $version) {
                $this->error('Dataset version tidak ditemukan.');

                return self::FAILURE;
            }

            $result = $service->ingest(
                $version,
                $actor,
                (bool) $this->option('mark-verified'),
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

        if (is_string($email) && $email !== '') {
            return User::query()->where('email', $email)->where('role', 'admin_ml')->first();
        }

        $existing = User::query()->where('role', 'admin_ml')->orderBy('id')->first();
        if ($existing || ! $dryRun) {
            return $existing;
        }

        return User::query()->create([
            'name' => 'Ingestion Dry Run',
            'email' => 'ingestion-dry-run-'.uniqid().'@invalid.local',
            'password' => hash('sha256', random_bytes(32)),
            'role' => 'admin_ml',
        ]);
    }
}
