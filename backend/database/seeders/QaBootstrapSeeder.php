<?php

namespace Database\Seeders;

use App\Support\QaEnvironmentGuard;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Isolated QA bootstrap seeder.
 *
 * Non-destructively provisions ONLY:
 * 1. Official BPS administrative region hierarchy codes (Provinsi Aceh + 23 Kabupaten/Kota).
 * 2. Static ML sector & 6-target catalog metadata (zero active models, zero synthetic statistics).
 * 3. QA RBAC test accounts across all 5 roles (+ second admin_ml reviewer for Maker-Checker).
 *
 * Refuses execution outside APP_ENV=qa or if connected to main database `geoportal`.
 */
class QaBootstrapSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        if (! app()->environment('qa')) {
            throw new RuntimeException('QaBootstrapSeeder hanya boleh dijalankan pada APP_ENV=qa.');
        }

        QaEnvironmentGuard::enforce();

        $databaseName = strtolower(trim((string) DB::connection()->getDatabaseName()));
        if ($databaseName === 'geoportal') {
            throw new RuntimeException('QaBootstrapSeeder dilarang dijalankan pada database utama geoportal.');
        }

        $this->call([
            BpsAcehRegionSeeder::class,
            MlSectorSeeder::class,
            QaAccountSeeder::class,
        ]);
    }
}
