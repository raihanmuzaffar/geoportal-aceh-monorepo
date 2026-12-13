<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\QaEnvironmentGuard;
use Database\Seeders\QaAccountSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class QaAccountSeederTest extends TestCase
{
    private const ACCOUNTS = [
        'admin' => ['QA Admin', 'qa-admin@example.invalid', 'AdminPass123!', 'admin'],
        'admin_ml' => ['QA Admin ML Maker', 'qa-admin-ml@example.invalid', 'AdminMlPass123!', 'admin_ml'],
        'admin_ml_reviewer' => ['QA Admin ML Checker', 'qa-admin-ml-checker@example.invalid', 'AdminMlCheck123!', 'admin_ml'],
        'operator' => ['QA Operator', 'qa-operator@example.invalid', 'OperatorPass123!', 'operator'],
        'analis' => ['QA Analis', 'qa-analis@example.invalid', 'AnalisPass123!', 'analis'],
        'user' => ['QA User', 'qa-user@example.invalid', 'UserPass123!', 'user'],
    ];

    private string $originalDefaultConnection = 'sqlite';

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultConnection = (string) config('database.default', 'sqlite');
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        $this->app->detectEnvironment(static fn (): string => 'qa');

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

        config()->set('services.ml.enforce_maker_checker', true);
        $this->configureAccounts();
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        config()->set('database.default', $this->originalDefaultConnection);

        parent::tearDown();
    }

    private function configureAccounts(): void
    {
        $accounts = [];
        foreach (self::ACCOUNTS as $key => [$name, $email, $password, $role]) {
            $accounts[$key] = compact('name', 'email', 'password', 'role');
        }

        config()->set('seeding.qa_accounts', $accounts);
    }

    public function test_seeder_creates_all_five_roles_and_maker_checker_reviewer_with_hashed_passwords(): void
    {
        $this->seed(QaAccountSeeder::class);

        $this->assertDatabaseCount('users', 6);

        foreach (self::ACCOUNTS as [$name, $email, $password, $role]) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertSame($name, $user->name);
            $this->assertSame($role, $user->role);
            $this->assertNotNull($user->email_verified_at);
            $this->assertNotSame($password, $user->password);
            $this->assertTrue(Hash::check($password, $user->password));
        }
    }

    public function test_seeder_rejects_non_qa_environment(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_ENV=qa');

        $this->artisan('db:seed', ['--class' => QaAccountSeeder::class, '--force' => true]);
    }

    public function test_seeder_rejects_short_or_placeholder_password(): void
    {
        config()->set('seeding.qa_accounts.admin.password', 'CHANGE_ME_QA_ADMIN_PASSWORD');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('placeholder');

        $this->seed(QaAccountSeeder::class);
    }

    public function test_qa_environment_guard_blocks_main_geoportal_database(): void
    {
        config()->set('database.default', 'pgsql');
        config()->set('database.connections.pgsql.database', 'geoportal');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('geoportal');

        QaEnvironmentGuard::enforce();
    }

    public function test_seeder_refuses_role_conflict(): void
    {
        $existing = User::query()->create([
            'name' => 'Existing Admin',
            'email' => self::ACCOUNTS['operator'][1],
            'password' => Hash::make('ExistingPass123!'),
        ]);
        $existing->forceFill(['role' => 'admin'])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Konflik role');

        $this->seed(QaAccountSeeder::class);
    }
}
