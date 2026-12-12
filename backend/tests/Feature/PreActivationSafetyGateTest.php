<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PreActivationSafetyGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pre-activation safety gate membutuhkan koneksi pgsql geoportal_test.');
        }

        if (DB::scalar('SELECT current_database()') !== 'geoportal_test') {
            $this->markTestSkipped('Safety guard: test hanya boleh berjalan pada geoportal_test.');
        }
    }

    public function test_pg_role_privileges_and_guc_override_demonstrate_need_for_least_privilege_role(): void
    {
        $role = DB::selectOne('
            SELECT rolname, rolsuper, rolinherit, rolcreaterole, rolcreatedb
            FROM pg_roles
            WHERE rolname = current_user
        ');

        $this->assertNotNull($role);
        $this->assertTrue((bool) $role->rolsuper);
        $this->assertTrue((bool) $role->rolcreatedb);
        $this->assertTrue((bool) $role->rolcreaterole);

        $base = config('database.connections.pgsql');
        config([
            'database.connections.pgsql_readonly_probe' => array_merge($base, [
                'server_options' => ['default_transaction_read_only' => 'on'],
            ]),
        ]);
        DB::purge('pgsql_readonly_probe');

        try {
            $conn = DB::connection('pgsql_readonly_probe');
            $this->assertSame('on', $conn->scalar('SHOW default_transaction_read_only'));

            $writeRejected = false;
            try {
                $conn->table('audit_logs')->insert([
                    'action' => 'gate.probe.blocked',
                    'auditable_type' => 'probe',
                    'auditable_id' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (QueryException $e) {
                $writeRejected = str_contains(strtolower($e->getMessage()), 'read-only');
            }
            $this->assertTrue($writeRejected, 'Session default_transaction_read_only=on harus menolak INSERT default.');

            // Prove PostgreSQL USERSET GUC can be disabled in-session by the privileged application role.
            $conn->statement('SET SESSION CHARACTERISTICS AS TRANSACTION READ WRITE');
            $conn->statement('SET default_transaction_read_only = off');
            $this->assertSame('off', $conn->scalar('SHOW default_transaction_read_only'));

            $conn->beginTransaction();
            $conn->table('audit_logs')->insert([
                'action' => 'gate.probe.guc_bypass',
                'auditable_type' => 'probe',
                'auditable_id' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $conn->rollBack();
        } finally {
            DB::purge('pgsql_readonly_probe');
        }
    }

    public function test_database_queue_pop_behavior_under_read_only_transaction(): void
    {
        $base = config('database.connections.pgsql');
        config([
            'database.connections.pgsql_readonly_queue' => array_merge($base, [
                'server_options' => ['default_transaction_read_only' => 'on'],
            ]),
        ]);
        DB::purge('pgsql_readonly_queue');

        try {
            $conn = DB::connection('pgsql_readonly_queue');
            $this->assertSame('on', $conn->scalar('SHOW default_transaction_read_only'));

            // PostgreSQL checks read-only transaction mode for FOR UPDATE row locking clauses.
            $forUpdateBlocked = false;
            try {
                $conn->beginTransaction();
                $conn->select('SELECT id FROM jobs WHERE reserved_at IS NULL LIMIT 1 FOR UPDATE SKIP LOCKED');
                $conn->commit();
            } catch (QueryException $e) {
                if ($conn->transactionLevel() > 0) {
                    $conn->rollBack();
                }
                $forUpdateBlocked = str_contains(strtolower($e->getMessage()), 'read-only')
                    || str_contains(strtolower($e->getMessage()), 'for update');
            }

            // Record empirical PostgreSQL behavior explicitly: FOR UPDATE in read-only tx fails immediately.
            $this->assertTrue(
                $forUpdateBlocked,
                'PostgreSQL menolak SELECT ... FOR UPDATE SKIP LOCKED pada transaksi READ ONLY meskipun tabel jobs kosong.'
            );

            // Verify Laravel DatabaseQueue::pop() itself fails with QueryException under DB_READ_ONLY=true.
            $originalDbQueue = config('queue.connections.database');
            try {
                config([
                    'queue.connections.database_readonly_probe' => array_merge($originalDbQueue, [
                        'connection' => 'pgsql_readonly_queue',
                    ]),
                ]);

                $popException = null;
                try {
                    Queue::connection('database_readonly_probe')->pop('predictions');
                } catch (QueryException $e) {
                    $popException = $e;
                }

                $this->assertNotNull($popException, 'DatabaseQueue::pop() harus melempar QueryException saat DB_READ_ONLY=true.');
                $this->assertStringContainsStringIgnoringCase('read-only', $popException->getMessage());
            } finally {
                config(['queue.connections.database_readonly_probe' => null]);
            }
        } finally {
            DB::purge('pgsql_readonly_queue');
        }
    }

    public function test_public_and_webgis_endpoints_require_file_cache_and_succeed_under_db_read_only(): void
    {
        $originalPgsql = config('database.connections.pgsql');
        $originalCache = config('cache.default');
        $originalLimiter = config('cache.limiter');
        $originalSession = config('session.driver');

        try {
            // 1. Direct database cache write is rejected by PostgreSQL under DB_READ_ONLY=true.
            config([
                'database.connections.pgsql' => array_merge($originalPgsql, [
                    'server_options' => ['default_transaction_read_only' => 'on'],
                ]),
                'cache.default' => 'database',
                'cache.limiter' => null,
                'session.driver' => 'file',
            ]);
            DB::purge('pgsql');
            Cache::setDefaultDriver('database');
            $this->app->forgetInstance(RateLimiter::class);

            $this->assertSame('on', DB::scalar('SHOW default_transaction_read_only'));

            $directDbCacheBlocked = false;
            try {
                Cache::store('database')->put('gate_probe_key', 'val', 60);
            } catch (QueryException $e) {
                $directDbCacheBlocked = str_contains(strtolower($e->getMessage()), 'read-only');
            }
            $this->assertTrue($directDbCacheBlocked, 'Direct database cache write must fail under DB_READ_ONLY=true.');

            // Even with cache.default=database, public/WebGIS GET routes use safe file store & succeed (200).
            $this->getJson('/api/public/home-summary')->assertOk();

            // 2. With DB_READ_ONLY=true + CACHE_STORE=file + SESSION_DRIVER=file, public & WebGIS GET routes succeed (200).
            config([
                'cache.default' => 'file',
                'cache.limiter' => null,
                'session.driver' => 'file',
            ]);
            Cache::setDefaultDriver('file');
            $this->app->forgetInstance(RateLimiter::class);

            $publicEndpoints = [
                '/api/public/home-summary',
                '/api/v1/public/datasets',
                '/api/v1/public/publications',
                '/api/v1/public/analytics/overview',
                '/api/v1/public/analytics/kependudukan',
                '/api/v1/public/sectors/kependudukan/summary',
                '/api/v1/public/gis/layers',
                '/api/public/geojson/schools',
                '/api/public/geojson/facilities',
                '/api/public/geojson/incidents',
                '/api/public/geojson/zones',
                '/api/public/geojson/populations',
                '/api/public/geojson/lands',
                '/api/v1/regions/provinces',
                '/api/v1/regions/regencies',
                '/api/v1/regions/districts',
                '/api/v1/regions/villages',
                '/api/v1/regions/hierarchy',
                '/api/v1/regions/geojson',
                '/api/v1/ml/catalog',
                '/api/kependudukan/population-clusters',
                '/api/kependudukan/population-clusters/summary',
            ];

            foreach ($publicEndpoints as $uri) {
                $res = $this->getJson($uri);
                $res->assertOk();
            }

            $this->assertSame('on', DB::scalar('SHOW default_transaction_read_only'));
        } finally {
            config([
                'database.connections.pgsql' => $originalPgsql,
                'cache.default' => $originalCache,
                'cache.limiter' => $originalLimiter,
                'session.driver' => $originalSession,
            ]);
            Cache::setDefaultDriver((string) $originalCache);
            $this->app->forgetInstance(RateLimiter::class);
            DB::purge('pgsql');
        }
    }
}
