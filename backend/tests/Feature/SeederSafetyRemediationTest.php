<?php

namespace Tests\Feature;

use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use App\Services\MlPipelineRegistry;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MlSectorSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SeederSafetyRemediationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertSame(
                'geoportal_test',
                DB::connection()->getDatabaseName(),
                'Seeder regression tests on PostgreSQL must run strictly in geoportal_test.'
            );
            DB::beginTransaction();
        } else {
            $this->createSqliteSchema();
        }

        $this->configureValidAdminAccounts();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function createSqliteSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role', 20)->default('user');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('population_cluster_results', function (Blueprint $table) {
            $table->id();
            $table->string('kode_wilayah', 4);
            $table->string('nama_wilayah');
            $table->smallInteger('tahun')->default(2024);
            $table->unsignedBigInteger('jumlah_penduduk');
            $table->decimal('kepadatan_penduduk_per_km2', 10, 2);
            $table->decimal('laju_pertumbuhan_penduduk_persen', 6, 2);
            $table->unsignedSmallInteger('cluster_id');
            $table->string('sumber')->default('BPS Aceh WebAPI');
            $table->timestamps();
            $table->unique(['kode_wilayah', 'tahun']);
        });

        Schema::create('ml_sectors', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 50)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 30)->default('not_ready');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sector_id');
            $table->string('slug', 80);
            $table->string('name');
            $table->string('task_type', 40);
            $table->string('target_type', 50)->nullable();
            $table->string('unit')->nullable();
            $table->string('period_scope')->nullable();
            $table->string('region_scope')->nullable();
            $table->json('data_requirements')->nullable();
            $table->json('algorithms')->nullable();
            $table->json('metrics')->nullable();
            $table->json('limitations')->nullable();
            $table->json('metadata')->nullable();
            $table->string('status', 30)->default('not_ready');
            $table->timestamps();
            $table->unique(['sector_id', 'slug']);
        });

        Schema::create('ml_models', function (Blueprint $table) {
            $table->id();
            $table->string('sector')->nullable();
            $table->string('target')->nullable();
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('status')->default('registered');
            $table->timestamps();
        });

        Schema::create('ml_model_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ml_model_id');
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('version')->default('v1');
            $table->string('status')->default('candidate');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });
    }

    private function configureValidAdminAccounts(): void
    {
        config()->set('seeding.admin_account', [
            'admin' => [
                'name' => 'Administrator Geoportal',
                'email' => 'admin.remediation@geoportal-aceh.local',
                'password' => 'StrongAdminPass123!',
                'role' => 'admin',
            ],
            'admin_ml' => [
                'name' => 'Administrator ML',
                'email' => 'admin.ml.remediation@geoportal-aceh.local',
                'password' => 'StrongAdminMlPass123!',
                'role' => 'admin_ml',
            ],
        ]);
    }

    public function test_database_seeder_does_not_call_population_seeder_delete_cluster_results_or_call_legacy_ml_endpoint(): void
    {
        Http::fake();

        config()->set('services.ml.url', 'http://ml-service:8001');
        config()->set('services.ml.api_key', 'dummy-test-key');
        config()->set('seeding.admin', [
            'name' => 'Legacy Admin',
            'email' => 'legacy.admin@example.invalid',
            'password' => 'LegacyAdminPass123!',
        ]);
        config()->set('seeding.user', [
            'name' => 'Legacy User',
            'email' => 'legacy.user@example.invalid',
            'password' => 'LegacyUserPass123!',
        ]);
        // Merely having SEED_* passwords set must NOT run UserSeeder without explicit opt-in.
        config()->set('seeding.allow_legacy_user_seeder', false);

        $initialClusterCount = DB::table('population_cluster_results')->count();

        DB::table('population_cluster_results')->insert([
            'kode_wilayah' => '1171',
            'nama_wilayah' => 'Kota Banda Aceh',
            'tahun' => 2099,
            'jumlah_penduduk' => 260000,
            'kepadatan_penduduk_per_km2' => 4235.50,
            'laju_pertumbuhan_penduduk_persen' => 1.45,
            'cluster_id' => 2,
            'sumber' => 'BPS Official Import',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->seed(DatabaseSeeder::class);

        Http::assertNothingSent();
        $this->assertDatabaseHas('population_cluster_results', [
            'kode_wilayah' => '1171',
            'tahun' => 2099,
            'sumber' => 'BPS Official Import',
        ]);
        $this->assertSame($initialClusterCount + 1, DB::table('population_cluster_results')->count());

        // UserSeeder must not run merely because SEED_* passwords exist.
        $this->assertDatabaseMissing('users', ['email' => 'legacy.admin@example.invalid']);
        $this->assertDatabaseMissing('users', ['email' => 'legacy.user@example.invalid']);
        $this->assertDatabaseHas('users', ['email' => 'admin.remediation@geoportal-aceh.local', 'role' => 'admin']);
        $this->assertDatabaseHas('users', ['email' => 'admin.ml.remediation@geoportal-aceh.local', 'role' => 'admin_ml']);
    }

    public function test_user_seeder_blocks_production_and_rejects_invalid_credentials(): void
    {
        $initialUserCount = User::query()->count();

        config()->set('seeding.admin', [
            'name' => 'Bootstrap Admin',
            'email' => 'bootstrap.admin@example.invalid',
            'password' => 'short',
        ]);
        config()->set('seeding.user', [
            'name' => 'Bootstrap User',
            'email' => 'bootstrap.user@example.invalid',
            'password' => 'ValidUserPass123!',
        ]);

        try {
            $this->seed(UserSeeder::class);
            $this->fail('Expected RuntimeException for short SEED_ADMIN_PASSWORD.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('minimal 8 karakter', $e->getMessage());
        }

        config()->set('seeding.admin.password', '');
        try {
            $this->seed(UserSeeder::class);
            $this->fail('Expected RuntimeException for empty SEED_ADMIN_PASSWORD.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SEED_ADMIN_PASSWORD', $e->getMessage());
        }

        config()->set('seeding.admin.password', 'ValidAdminPass123!');
        config()->set('seeding.user.email', 'not-an-email');
        try {
            $this->seed(UserSeeder::class);
            $this->fail('Expected RuntimeException for invalid email.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('email yang valid', $e->getMessage());
        }

        config()->set('seeding.user.email', 'bootstrap.admin@example.invalid');
        try {
            $this->seed(UserSeeder::class);
            $this->fail('Expected RuntimeException for duplicate bootstrap emails.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('duplikat', $e->getMessage());
        }

        $this->assertSame($initialUserCount, User::query()->count());
        $this->assertDatabaseMissing('users', ['email' => 'bootstrap.admin@example.invalid']);
        $this->assertDatabaseMissing('users', ['email' => 'bootstrap.user@example.invalid']);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            config()->set('seeding.user.email', 'bootstrap.user@example.invalid');
            try {
                (new UserSeeder)->run();
                $this->fail('Expected RuntimeException when running UserSeeder in production.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('local atau testing', $e->getMessage());
            }

            // Also verify DatabaseSeeder in production with allow_legacy_user_seeder=true still does not invoke UserSeeder.
            config()->set('seeding.allow_legacy_user_seeder', true);
            (new DatabaseSeeder)->run();
            $this->assertDatabaseMissing('users', ['email' => 'bootstrap.admin@example.invalid']);
            $this->assertDatabaseMissing('users', ['email' => 'bootstrap.user@example.invalid']);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_user_seeder_refuses_silent_role_downgrade_escalation_or_password_overwrite(): void
    {
        $existingAdmin = User::query()->create([
            'name' => 'Existing Admin',
            'email' => 'protected.account@example.invalid',
            'password' => Hash::make('OriginalSecret123!'),
        ]);
        $existingAdmin->forceFill([
            'role' => 'admin',
            'email_verified_at' => now(),
        ])->save();

        config()->set('seeding.admin', [
            'name' => 'Bootstrap Admin',
            'email' => 'new.admin@example.invalid',
            'password' => 'ValidAdminPass123!',
        ]);
        config()->set('seeding.admin_ml', [
            'name' => 'Bootstrap Admin ML',
            'email' => null,
            'password' => null,
        ]);
        config()->set('seeding.user', [
            'name' => 'Attempted Downgrade',
            'email' => 'protected.account@example.invalid',
            'password' => 'NewUserPass123!',
        ]);

        try {
            $this->seed(UserSeeder::class);
            $this->fail('Expected RuntimeException when UserSeeder attempts to downgrade existing admin to user.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Konflik role', $e->getMessage());
        }

        $existingAdmin->refresh();
        $this->assertSame('admin', $existingAdmin->role);
        $this->assertTrue(Hash::check('OriginalSecret123!', $existingAdmin->password));
        $this->assertDatabaseMissing('users', ['email' => 'new.admin@example.invalid']);

        // Also reject escalation from existing 'user' to 'admin'.
        $existingUser = User::query()->create([
            'name' => 'Existing User',
            'email' => 'escalate.target@example.invalid',
            'password' => Hash::make('UserSecret123!'),
        ]);
        $existingUser->forceFill(['role' => 'user'])->save();

        config()->set('seeding.admin.email', 'escalate.target@example.invalid');
        config()->set('seeding.user.email', 'fresh.user@example.invalid');

        try {
            $this->seed(UserSeeder::class);
            $this->fail('Expected RuntimeException when UserSeeder attempts to escalate existing user to admin.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Konflik role', $e->getMessage());
        }

        $existingUser->refresh();
        $this->assertSame('user', $existingUser->role);
        $this->assertDatabaseMissing('users', ['email' => 'fresh.user@example.invalid']);
    }

    public function test_ml_sector_seeder_preserves_governance_operational_statuses_and_is_idempotent(): void
    {
        $this->seed(MlSectorSeeder::class);

        $pendidikanSector = MlSector::query()->where('slug', 'pendidikan')->firstOrFail();
        $pendidikanTarget = MlTarget::query()
            ->where('sector_id', $pendidikanSector->id)
            ->where('slug', 'education_indicator_rf')
            ->firstOrFail();

        $pertanianSector = MlSector::query()->where('slug', 'pertanian')->firstOrFail();
        $pertanianTarget = MlTarget::query()
            ->where('sector_id', $pertanianSector->id)
            ->where('slug', 'agriculture_region_cluster')
            ->firstOrFail();

        // Simulate governance lifecycle status transitions managed by MlModelGovernanceService.
        $pendidikanSector->forceFill(['status' => 'ready'])->save();
        $pendidikanTarget->forceFill(['status' => 'ready'])->save();
        $pertanianTarget->forceFill(['status' => 'registered'])->save();

        // Update static description in config and re-run MlSectorSeeder.
        config()->set('ml_sectors.pendidikan.description', 'Deskripsi statis terbaru sektor pendidikan.');
        $this->seed(MlSectorSeeder::class);

        $pendidikanSector->refresh();
        $pendidikanTarget->refresh();
        $pertanianTarget->refresh();

        // Static fields updated idempotently, operational statuses preserved.
        $this->assertSame('Deskripsi statis terbaru sektor pendidikan.', $pendidikanSector->description);
        $this->assertSame('ready', $pendidikanSector->status);
        $this->assertSame('ready', $pendidikanTarget->status);
        $this->assertSame('registered', $pertanianTarget->status);
        $this->assertSame(5, MlSector::query()->count());
        $this->assertSame(6, MlTarget::query()->where('status', '!=', 'deprecated')->count());
    }

    public function test_six_canonical_targets_are_registered_and_four_legacy_targets_remain_blocked(): void
    {
        $this->seed(MlSectorSeeder::class);

        $pendidikanId = MlSector::query()->where('slug', 'pendidikan')->value('id');
        $kesehatanId = MlSector::query()->where('slug', 'kesehatan')->value('id');
        $pertanianId = MlSector::query()->where('slug', 'pertanian')->value('id');
        $kebencanaanId = MlSector::query()->where('slug', 'kebencanaan')->value('id');

        $legacyPairs = [
            ['sector' => 'pendidikan', 'sector_id' => $pendidikanId, 'slug' => 'student_distribution_cluster'],
            ['sector' => 'kesehatan', 'sector_id' => $kesehatanId, 'slug' => 'health_risk_classification'],
            ['sector' => 'pertanian', 'sector_id' => $pertanianId, 'slug' => 'agricultural_productivity'],
            ['sector' => 'kebencanaan', 'sector_id' => $kebencanaanId, 'slug' => 'disaster_hotspot_clustering'],
        ];

        foreach ($legacyPairs as $legacy) {
            MlTarget::query()->updateOrCreate(
                ['sector_id' => $legacy['sector_id'], 'slug' => $legacy['slug']],
                [
                    'name' => 'Legacy '.$legacy['slug'],
                    'task_type' => 'legacy',
                    'status' => 'deprecated',
                    'metadata' => ['deprecated' => true, 'superseded_in_phase' => '7A-1'],
                ],
            );
        }

        // Re-running MlSectorSeeder must not delete or un-deprecate legacy targets.
        $this->seed(MlSectorSeeder::class);

        $canonicalPairs = [
            ['kependudukan', 'population_cluster'],
            ['kependudukan', 'population_forecast'],
            ['pendidikan', 'education_indicator_rf'],
            ['kesehatan', 'health_region_cluster'],
            ['pertanian', 'agriculture_region_cluster'],
            ['kebencanaan', 'disaster_risk_classification'],
        ];

        /** @var MlPipelineRegistry $registry */
        $registry = app(MlPipelineRegistry::class);

        foreach ($canonicalPairs as [$sectorSlug, $targetSlug]) {
            $sector = MlSector::query()->where('slug', $sectorSlug)->firstOrFail();
            $this->assertDatabaseHas('ml_targets', [
                'sector_id' => $sector->id,
                'slug' => $targetSlug,
            ]);
            $this->assertNotNull(
                $registry->getTrainingPipeline($sectorSlug, $targetSlug),
                "Canonical target {$sectorSlug}:{$targetSlug} must remain trainable."
            );
        }

        foreach ($legacyPairs as $legacy) {
            $this->assertDatabaseHas('ml_targets', [
                'sector_id' => $legacy['sector_id'],
                'slug' => $legacy['slug'],
                'status' => 'deprecated',
            ]);
            $this->assertNull(
                $registry->getTrainingPipeline($legacy['sector'], $legacy['slug']),
                "Legacy target {$legacy['sector']}:{$legacy['slug']} must remain blocked."
            );
        }

        $catalogResponse = $this->getJson('/api/v1/ml/catalog')->assertOk();
        foreach ($legacyPairs as $legacy) {
            $catalogResponse->assertJsonMissing(['slug' => $legacy['slug']]);
        }
    }
}
