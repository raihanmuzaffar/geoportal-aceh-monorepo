<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class UserSeeder extends Seeder
{
    private const ALLOWED_ROLES = ['admin', 'admin_ml', 'user'];

    private const ROLE_PRIVILEGE_RANK = [
        'user' => 1,
        'analis' => 2,
        'operator' => 3,
        'admin_ml' => 4,
        'admin' => 5,
    ];

    /**
     * Seed non-production bootstrap accounts safely and fail-closed.
     */
    public function run(): void
    {
        if (app()->environment('production') || ! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'UserSeeder hanya diizinkan pada environment local atau testing.'
            );
        }

        $accounts = [
            $this->resolveAccountConfig('admin', true),
        ];

        $optionalAdminMl = $this->resolveAccountConfig('admin_ml', false);
        if ($optionalAdminMl !== null) {
            $accounts[] = $optionalAdminMl;
        }

        $accounts[] = $this->resolveAccountConfig('user', true);

        $emails = array_map(static fn (array $account): string => $account['email'], $accounts);
        if (count($emails) !== count(array_unique($emails))) {
            throw new RuntimeException(
                'Konfigurasi email SEED_ADMIN_EMAIL, SEED_ADMIN_ML_EMAIL, dan SEED_USER_EMAIL tidak boleh duplikat.'
            );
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
    private function resolveAccountConfig(string $type, bool $required): ?array
    {
        if (! in_array($type, self::ALLOWED_ROLES, true)) {
            throw new RuntimeException("Role bootstrap '{$type}' tidak diizinkan pada UserSeeder.");
        }

        $attributes = config("seeding.{$type}", []);
        $envPrefix = 'SEED_'.strtoupper($type);
        $name = trim((string) ($attributes['name'] ?? ''));
        $email = strtolower(trim((string) ($attributes['email'] ?? '')));
        $password = (string) ($attributes['password'] ?? '');

        if (! $required && trim($password) === '') {
            return null;
        }

        if (trim($password) === '') {
            throw new RuntimeException(
                "Set {$envPrefix}_PASSWORD sebelum menjalankan UserSeeder."
            );
        }

        if (mb_strlen($password) < 8) {
            throw new RuntimeException(
                "{$envPrefix}_PASSWORD harus memiliki panjang minimal 8 karakter."
            );
        }

        if ($name === '') {
            throw new RuntimeException(
                "Konfigurasi {$envPrefix}_NAME wajib diisi sebelum menjalankan UserSeeder."
            );
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException(
                "Konfigurasi {$envPrefix}_EMAIL harus berupa alamat email yang valid."
            );
        }

        return [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => $type,
        ];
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
            if ($existing->role !== $account['role']) {
                $currentRank = self::ROLE_PRIVILEGE_RANK[$existing->role] ?? 0;
                $targetRank = self::ROLE_PRIVILEGE_RANK[$account['role']] ?? 0;

                if ($currentRank > $targetRank) {
                    throw new RuntimeException(
                        "Konflik role pada {$account['email']}: akun sudah memiliki role '{$existing->role}' yang lebih tinggi daripada '{$account['role']}'. Penurunan role otomatis dibatalkan."
                    );
                }

                throw new RuntimeException(
                    "Konflik role pada {$account['email']}: akun sudah terdaftar dengan role '{$existing->role}', bukan '{$account['role']}'. Eskalasi atau penggantian role otomatis dibatalkan."
                );
            }

            // Akun sudah ada dengan role yang sesuai: pertahankan password dan role existing.
            return;
        }

        $user = User::query()->create([
            'name' => $account['name'],
            'email' => $account['email'],
            'password' => Hash::make($account['password']),
        ]);

        // role stays outside the model's mass-assignable attributes.
        $user->forceFill([
            'role' => $account['role'],
            'email_verified_at' => now(),
        ])->save();
    }
}
