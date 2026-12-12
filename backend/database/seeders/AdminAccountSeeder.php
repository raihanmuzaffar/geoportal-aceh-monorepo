<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminAccountSeeder extends Seeder
{
    private const ROLE_PRIVILEGE_RANK = [
        'user' => 1,
        'analis' => 2,
        'operator' => 3,
        'admin_ml' => 4,
        'admin' => 5,
    ];

    /**
     * Seed the initial admin and admin_ml accounts safely and idempotently.
     */
    public function run(): void
    {
        $accounts = [
            $this->resolveAccountConfig('admin', 'ADMIN'),
            $this->resolveAccountConfig('admin_ml', 'ADMIN_ML'),
        ];

        if (strtolower($accounts[0]['email']) === strtolower($accounts[1]['email'])) {
            throw new RuntimeException(
                'ADMIN_EMAIL dan ADMIN_ML_EMAIL tidak boleh sama.'
            );
        }

        DB::transaction(function () use ($accounts): void {
            foreach ($accounts as $account) {
                $this->seedAccount($account);
            }
        });
    }

    /**
     * @return array{name: string, email: string, password: string, role: string}
     */
    private function resolveAccountConfig(string $key, string $envPrefix): array
    {
        $config = config("seeding.admin_account.{$key}", []);
        $name = trim((string) ($config['name'] ?? ''));
        $email = strtolower(trim((string) ($config['email'] ?? '')));
        $password = (string) ($config['password'] ?? '');
        $role = (string) ($config['role'] ?? $key);

        if ($name === '') {
            throw new RuntimeException(
                "Konfigurasi {$envPrefix}_NAME wajib diisi sebelum menjalankan AdminAccountSeeder."
            );
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException(
                "Konfigurasi {$envPrefix}_EMAIL harus berupa alamat email yang valid."
            );
        }

        if (trim($password) === '') {
            throw new RuntimeException(
                "Set {$envPrefix}_PASSWORD pada file .env sebelum menjalankan AdminAccountSeeder."
            );
        }

        if (mb_strlen($password) < 8) {
            throw new RuntimeException(
                "{$envPrefix}_PASSWORD harus memiliki panjang minimal 8 karakter."
            );
        }

        return [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => $role,
        ];
    }

    /**
     * @param array{name: string, email: string, password: string, role: string} $account
     */
    private function seedAccount(array $account): void
    {
        $existing = User::query()
            ->whereRaw('LOWER(email) = ?', [$account['email']])
            ->first();

        if ($existing) {
            if ($existing->role !== $account['role']) {
                $currentRank = self::ROLE_PRIVILEGE_RANK[$existing->role] ?? 0;
                $targetRank = self::ROLE_PRIVILEGE_RANK[$account['role']] ?? 0;

                if ($currentRank > $targetRank) {
                    throw new RuntimeException(
                        "Konflik role pada {$account['email']}: akun sudah memiliki role '{$existing->role}' yang lebih tinggi daripada '{$account['role']}'. Penurunan role otomatis dibatalkan."
                    );
                }

                throw new RuntimeException(
                    "Konflik role pada {$account['email']}: akun sudah terdaftar dengan role '{$existing->role}', bukan '{$account['role']}'. Periksa akun existing sebelum melanjutkan."
                );
            }

            // Akun sudah ada dengan role yang sesuai: jangan menimpa password existing.
            $updates = [];
            if ($existing->name !== $account['name']) {
                $updates['name'] = $account['name'];
            }
            if ($existing->email_verified_at === null) {
                $updates['email_verified_at'] = now();
            }

            if ($updates !== []) {
                $existing->forceFill($updates)->save();
            }

            $this->command?->info(
                "Akun {$account['role']} ({$account['email']}) sudah ada; password existing dipertahankan."
            );

            return;
        }

        $user = User::query()->create([
            'name' => $account['name'],
            'email' => $account['email'],
            'password' => Hash::make($account['password']),
        ]);

        // Role dan status verifikasi (aktif) diset di luar fillable mass-assignment.
        $user->forceFill([
            'role' => $account['role'],
            'email_verified_at' => now(),
        ])->save();

        $this->command?->info(
            "Akun {$account['role']} ({$account['email']}) berhasil dibuat."
        );
    }
}
