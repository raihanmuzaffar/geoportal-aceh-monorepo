<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database safely.
     *
     * Default entry point only runs idempotent, non-destructive seeders:
     * - AdminAccountSeeder: fail-closed provisioning via ADMIN_* environment variables
     * - MlSectorSeeder: static sector/target catalog sync without overwriting operational status
     *
     * PopulationSeeder (destructive delete + legacy FastAPI /cluster-all) is excluded.
     * UserSeeder is strictly gated to local/testing with explicit opt-in.
     * BpsAcehRegionSeeder requires explicit operator invocation after region migrations.
     */
    public function run(): void
    {
        $this->call(AdminAccountSeeder::class);
        $this->call(MlSectorSeeder::class);

        if (
            ! app()->environment('production')
            && app()->environment(['local', 'testing'])
            && config('seeding.allow_legacy_user_seeder') === true
            && filled(config('seeding.admin.password'))
            && filled(config('seeding.user.password'))
        ) {
            $this->call(UserSeeder::class);
        }
    }
}
