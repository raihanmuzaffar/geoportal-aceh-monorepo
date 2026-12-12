<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertIsolatedPostgresTestDatabase();

        if (DB::connection()->getDriverName() === 'sqlite') {
            \App\Services\MlModelGovernanceService::resetColumnCache();
        }
    }

    protected function assertIsolatedPostgresTestDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $configuredDb = (string) DB::connection()->getDatabaseName();
        $actualDb = (string) DB::scalar('SELECT current_database()');

        if ($configuredDb !== 'geoportal_test' || $actualDb !== 'geoportal_test') {
            throw new RuntimeException(
                "Refusing to execute PostgreSQL tests outside isolated geoportal_test database (configured={$configuredDb}, actual={$actualDb})."
            );
        }
    }
}
