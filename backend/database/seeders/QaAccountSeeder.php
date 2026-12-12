<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\QaEnvironmentGuard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class QaAccountSeeder extends Seeder
{
    private const ROLE_PRIVILEGE_RANK = [
        'user' => 1,
        'analis' => 2,
        'operator' => 3,
        'admin_ml' => 4,
        'admin' => 5,
    ];

    public function run(): void
    {
        if (! app()->environment('qa')) {
            throw new RuntimeException('QaAccountSeeder hanya boleh dijalankan pada APP_ENV=qa.');
        }

        QaEnvironmentGuard::enforce();

        $databaseName = strtolower(trim((string) DB::connection()->getDatabaseName()));
        if ($databaseName === 'geoportal') {
            throw new RuntimeException('QaAccountSeeder dilarang dijalankan pada database utama geoportal.');
        }

        $accounts = [];
        foreach (['admin', 'admin_ml', 'operator', 'analis', 'user'] as $key) {
            $accounts[] = $this->resolveAccount($key, true);
        }

        $reviewerRequired = (bool) config('services.ml.enforce_maker_checker', false);
        $reviewer = $this->resolveAccount('admin_ml_reviewer', $reviewerRequired);
        if ($reviewer !== null) {
            $accounts[] = $reviewer;
        }

        $emails = array_map(static fn (array $account): string => $account['email'], $accounts);
        if (count($emails) !== count(array_unique($emails))) {
            throw new RuntimeException('QA account emails must be unique.');
        }

        DB::transaction(function () use ($accounts): void {
            foreach ($accounts as $account) {
                $this->seedAccount($account);
            }
        });
    }

    /**
     * @return array{name: string, email: string, password: string, role: string}|null
     */
    private function resolveAccount(string $key, bool $required): ?array
    {
        $config = config("seeding.qa_accounts.{$key}", []);
        $name = trim((string) ($config['name'] ?? ''));
        $email = strtolower(trim((string) ($config['email'] ?? '')));
        $password = (string) ($config['password'] ?? '');
        $role = (string) ($config['role'] ?? $key);
        $envPrefix = 'QA_'.strtoupper($key);

        if (! $required && $name === '' && $email === '' && trim($password) === '') {
            return null;
        }

        if ($name === '') {
            throw new RuntimeException("{$envPrefix}_NAME wajib diisi.");
        }
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException("{$envPrefix}_EMAIL harus berupa alamat email yang valid.");
        }
        if (trim($password) === '' || mb_strlen($password) < 12) {
            throw new RuntimeException("{$envPrefix}_PASSWORD wajib diisi, minimal 12 karakter.");
        }
        if (QaEnvironmentGuard::isUnsafeSecret($password)) {
            throw new RuntimeException("{$envPrefix}_PASSWORD masih menggunakan placeholder tidak aman.");
        }

        return compact('name', 'email', 'password', 'role');
    }

    /**
     * @param  array{name: string, email: string, password: string, role: string}  $account
     */
    private function seedAccount(array $account): void
    {
        $existing = User::query()
            ->whereRaw('LOWER(email) = ?', [$account['email']])
            ->first();

        if ($existing !== null) {
            $currentRank = self::ROLE_PRIVILEGE_RANK[$existing->role] ?? 0;
            $targetRank = self::ROLE_PRIVILEGE_RANK[$account['role']] ?? 0;

            if ($existing->role !== $account['role'] || $currentRank > $targetRank) {
                throw new RuntimeException(
                    "Konflik role pada {$account['email']}: existing '{$existing->role}', target '{$account['role']}'. Periksa akun sebelum melanjutkan."
                );
            }

            return;
        }

        $user = User::query()->create([
            'name' => $account['name'],
            'email' => $account['email'],
            'password' => Hash::make($account['password']),
        ]);

        $user->forceFill([
            'role' => $account['role'],
            'email_verified_at' => now(),
        ])->save();
    }
}
