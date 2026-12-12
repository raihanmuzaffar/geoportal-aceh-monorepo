<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DatasetValidationService;
use App\Services\OfficialDatasetAcquisitionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AcquireOfficialDatasetCommand extends Command
{
    protected $signature = 'datasets:acquire
        {source_key : Kunci sumber resmi pada katalog}
        {--target= : Slug target ML}
        {--period= : Tahun periode dataset}
        {--actor= : Email user admin_ml pelaku akuisisi}
        {--dry-run : Unduh dan validasi tanpa menyimpan perubahan database}
        {--validate : Jalankan validasi kualitas delapan dimensi pada berkas hasil akuisisi}
        {--force : Izinkan penulisan pada database utama (memerlukan persetujuan)}';

    protected $description = 'Akuisisi dataset dari sumber resmi allowlisted secara aman dan tercatat.';

    public function handle(OfficialDatasetAcquisitionService $service, DatasetValidationService $validationService): int
    {
        $database = (string) DB::connection()->getDatabaseName();
        $dryRun = (bool) $this->option('dry-run');

        if ($database === 'geoportal' && ! (bool) $this->option('force') && ! $dryRun) {
            $this->error('Database utama geoportal bersifat read-only. Gunakan --dry-run atau tunggu persetujuan migrasi/aktivasi.');

            return self::FAILURE;
        }

        if ($dryRun) {
            DB::beginTransaction();
        }

        $storedPath = null;

        try {
            $actor = $this->resolveActor($dryRun);
            if (! $actor) {
                if ($dryRun) {
                    DB::rollBack();
                }
                $this->error('Tidak ada user admin_ml. Tentukan --actor=<email> atau siapkan user admin_ml terlebih dahulu.');

                return self::FAILURE;
            }

            $input = ['source_key' => (string) $this->argument('source_key')];
            if (is_string($this->option('target')) && $this->option('target') !== '') {
                $input['target_slug'] = (string) $this->option('target');
            }
            if (is_string($this->option('period')) && $this->option('period') !== '') {
                $input['period_year'] = (int) $this->option('period');
            }

            $result = $service->acquireFromAllowlistedUrl($input, $actor);
            $version = $result['version'];
            $acquisition = $result['acquisition'] ?? null;
            $storedPath = $version?->stored_path;

            $payload = [
                'status' => $dryRun ? 'dry_run_ok' : 'acquired',
                'database' => $database,
                'source_key' => $input['source_key'],
                'source_url' => $acquisition?->source_url,
                'dataset_id' => $result['dataset']?->id,
                'dataset_version_id' => $version?->id,
                'version_number' => $version?->version_number,
                'file_format' => $version?->format,
                'mime_type' => $acquisition?->mime_type,
                'size_bytes' => $version?->size_bytes,
                'row_count' => $version?->row_count,
                'sha256' => $version?->checksum,
                'dataset_classification' => $acquisition?->dataset_classification
                    ?? ($version?->metadata['dataset_contract']['dataset_classification'] ?? null),
                'validation_status' => 'not_validated',
                'acquired_at' => $acquisition?->accessed_at?->toIso8601String(),
                'persisted' => ! $dryRun,
            ];

            if ((bool) $this->option('validate') && $version !== null) {
                $validation = $validationService->validate($version);
                $report = $validation['data_quality_report'] ?? [];
                $payload['validation'] = [
                    'status' => $validation['status'] ?? null,
                    'trainable' => (bool) ($validation['trainable'] ?? false),
                    'checked_rows' => $validation['checked_rows'] ?? null,
                    'valid_rows' => $validation['valid_rows'] ?? null,
                    'invalid_rows' => $validation['invalid_rows'] ?? null,
                    'dimensions' => collect($report['dimensions'] ?? [])
                        ->map(fn (array $dimension): ?string => $dimension['status'] ?? null)
                        ->all(),
                    'pii_detected' => (bool) ($report['pii_detection']['detected'] ?? false),
                    'leakage_detected' => (bool) ($report['leakage_detection']['detected'] ?? false),
                    'schema_compatible' => (bool) ($report['schema_compatibility']['compatible'] ?? false),
                    'missing_required_columns' => $report['schema_compatibility']['missing_required_columns'] ?? [],
                ];
            }

            if ($dryRun) {
                DB::rollBack();
                if ($storedPath !== null) {
                    Storage::disk('local')->delete($storedPath);
                }
            }

            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($dryRun && DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($dryRun && $storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }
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
            'name' => 'Acquisition Dry Run',
            'email' => 'dry-run-'.Str::uuid().'@invalid.local',
            'password' => hash('sha256', Str::random(32)),
            'role' => 'admin_ml',
        ]);
    }
}
