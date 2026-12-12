<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SchemaReadinessService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SchemaReadinessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
            DB::beginTransaction();
        }
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function baseState(): array
    {
        return [
            'driver' => 'pgsql',
            'migrations' => [
                'table_present' => true,
                'applied' => 32,
                'total' => 32,
                'pending' => [],
                'pending_count' => 0,
            ],
            'postgis' => ['required' => true, 'available' => true],
            'requirements' => [
                'missing_tables' => [],
                'missing_columns' => [],
                'missing_indexes' => [],
                'missing_foreign_keys' => [],
            ],
        ];
    }

    public function test_status_resolution_covers_all_five_states(): void
    {
        $ready = $this->baseState();
        $this->assertSame(SchemaReadinessService::STATUS_READY, SchemaReadinessService::resolveStatus($ready));

        $notReady = $this->baseState();
        $notReady['migrations']['table_present'] = false;
        $this->assertSame(SchemaReadinessService::STATUS_NOT_READY, SchemaReadinessService::resolveStatus($notReady));

        $incompatiblePostgis = $this->baseState();
        $incompatiblePostgis['postgis']['available'] = false;
        $this->assertSame(SchemaReadinessService::STATUS_INCOMPATIBLE, SchemaReadinessService::resolveStatus($incompatiblePostgis));

        $migrationRequired = $this->baseState();
        $migrationRequired['migrations']['pending'] = ['2026_12_05_000001_create_master_region_tables'];
        $migrationRequired['migrations']['pending_count'] = 1;
        $migrationRequired['requirements']['missing_tables'] = ['regencies'];
        $this->assertSame(SchemaReadinessService::STATUS_MIGRATION_REQUIRED, SchemaReadinessService::resolveStatus($migrationRequired));

        $partiallyReady = $this->baseState();
        $partiallyReady['migrations']['pending'] = ['2026_12_07_100000_create_official_data_sources_tables'];
        $partiallyReady['migrations']['pending_count'] = 1;
        $this->assertSame(SchemaReadinessService::STATUS_PARTIALLY_READY, SchemaReadinessService::resolveStatus($partiallyReady));

        $incompatibleDrift = $this->baseState();
        $incompatibleDrift['requirements']['missing_columns'] = ['regencies.geom'];
        $this->assertSame(SchemaReadinessService::STATUS_INCOMPATIBLE, SchemaReadinessService::resolveStatus($incompatibleDrift));
    }

    public function test_geoportal_test_schema_is_ready_and_fully_migrated(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Verifikasi skema PostgreSQL/PostGIS memerlukan geoportal_test.');
        }

        $result = (new SchemaReadinessService)->evaluate();

        $this->assertSame(SchemaReadinessService::STATUS_READY, $result['status'], json_encode($result['requirements']));
        $this->assertTrue($result['postgis']['available']);
        $this->assertSame([], $result['migrations']['pending']);
        $this->assertSame([], $result['requirements']['missing_tables']);
        $this->assertSame([], $result['requirements']['missing_columns']);
        $this->assertSame([], $result['requirements']['missing_indexes']);
        $this->assertSame([], $result['requirements']['missing_foreign_keys']);
        $this->assertSame(
            $result['requirements']['tables_total'],
            $result['requirements']['tables_ok']
        );
    }

    public function test_schema_readiness_endpoint_returns_status_for_authorized_roles(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Endpoint schema readiness diuji pada PostgreSQL geoportal_test.');
        }

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/ml/schema-readiness')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', SchemaReadinessService::STATUS_READY)
            ->assertJsonStructure([
                'data' => ['status', 'driver', 'migrations' => ['pending', 'pending_count'], 'requirements'],
            ]);
    }

    public function test_schema_readiness_endpoint_rejects_public_user_role(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Endpoint schema readiness diuji pada PostgreSQL geoportal_test.');
        }

        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/ml/schema-readiness')
            ->assertForbidden();
    }
}
