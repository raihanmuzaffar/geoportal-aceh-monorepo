<?php

namespace App\Console\Commands;

use App\Services\SchemaReadinessService;
use Illuminate\Console\Command;

class SchemaReadinessCommand extends Command
{
    protected $signature = 'schema:readiness
        {--connection= : Nama koneksi database yang diperiksa}
        {--json : Cetak hasil sebagai JSON}
        {--strict : Keluar dengan kode gagal jika status bukan READY}';

    protected $description = 'Periksa kesiapan skema database (READY, PARTIALLY_READY, NOT_READY, MIGRATION_REQUIRED, INCOMPATIBLE).';

    public function handle(SchemaReadinessService $service): int
    {
        $connection = $this->option('connection');
        $result = $service->evaluate(is_string($connection) && $connection !== '' ? $connection : null);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line('Koneksi   : '.$result['connection'].' ('.$result['driver'].')');
            $this->line('Database  : '.$result['database']);
            $this->line('Status    : '.$result['status']);
            $this->line('Migrasi   : '.$result['migrations']['applied'].'/'.$result['migrations']['total'].' diterapkan, '.$result['migrations']['pending_count'].' tertunda');
            $this->line('PostGIS   : '.($result['postgis']['required'] ? ($result['postgis']['available'] ? 'tersedia' : 'TIDAK tersedia') : 'tidak diwajibkan'));
            $this->line('Tabel     : '.$result['requirements']['tables_ok'].'/'.$result['requirements']['tables_total'].' kontrak inti tersedia');

            $pending = $result['migrations']['pending'];
            if ($pending !== []) {
                $this->newLine();
                $this->line('Migration tertunda:');
                foreach ($pending as $migration) {
                    $this->line('  - '.$migration);
                }
            }

            foreach ([
                'missing_tables' => 'Tabel hilang',
                'missing_columns' => 'Kolom hilang',
                'missing_indexes' => 'Index hilang',
                'missing_foreign_keys' => 'Foreign key hilang',
            ] as $key => $label) {
                $items = $result['requirements'][$key];
                if ($items !== []) {
                    $this->newLine();
                    $this->line($label.':');
                    foreach ($items as $item) {
                        $this->line('  - '.$item);
                    }
                }
            }
        }

        if ((bool) $this->option('strict') && $result['status'] !== SchemaReadinessService::STATUS_READY) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
