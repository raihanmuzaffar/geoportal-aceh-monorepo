<?php

namespace App\Support;

use RuntimeException;

/**
 * Fail-closed runtime guard for APP_ENV=qa.
 *
 * Ensures the QA environment never falls back to the main `geoportal` database,
 * never runs with empty or placeholder credentials, and fails startup safely
 * without leaking secret values in error messages.
 */
final class QaEnvironmentGuard
{
    private const FORBIDDEN_DATABASES = [
        '',
        'geoportal',
        'laravel',
        'postgres',
    ];

    public static function enforce(): void
    {
        if (! app()->environment('qa')) {
            return;
        }

        $defaultConnection = (string) config('database.default', '');
        $connectionConfig = (array) config("database.connections.{$defaultConnection}", []);
        $driver = (string) ($connectionConfig['driver'] ?? $defaultConnection);
        $database = trim((string) ($connectionConfig['database'] ?? ''));

        if (strtolower($database) === 'geoportal') {
            throw new RuntimeException(
                'QA isolation violation: APP_ENV=qa dilarang keras terhubung ke database utama geoportal.'
            );
        }

        if ($driver === 'pgsql') {
            if (in_array(strtolower($database), self::FORBIDDEN_DATABASES, true) || $database !== 'geoportal_qa') {
                throw new RuntimeException(
                    'Konfigurasi QA tidak lengkap atau tidak aman: DB_DATABASE pada PostgreSQL wajib bernilai geoportal_qa.'
                );
            }

            $username = trim((string) ($connectionConfig['username'] ?? ''));
            if ($username === '' || strtolower($username) === 'geoportal' || strtolower($username) === 'root') {
                throw new RuntimeException(
                    'Konfigurasi QA tidak aman: DB_USERNAME wajib menggunakan role QA terpisah (geoportal_qa).'
                );
            }

            $password = (string) ($connectionConfig['password'] ?? '');
            if (self::isUnsafeSecret($password)) {
                throw new RuntimeException(
                    'Konfigurasi QA tidak lengkap: DB_PASSWORD belum diganti dari placeholder atau masih kosong.'
                );
            }

            if (self::isUnsafeSecret((string) config('app.key', ''))) {
                throw new RuntimeException(
                    'Konfigurasi QA tidak lengkap: APP_KEY belum diisi dengan nilai unik yang valid.'
                );
            }

            if (self::isUnsafeSecret((string) config('services.ml.api_key', ''))) {
                throw new RuntimeException(
                    'Konfigurasi QA tidak lengkap: ML_SERVICE_API_KEY belum diisi dengan nilai unik yang valid.'
                );
            }
        }
    }

    public static function isUnsafeSecret(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return true;
        }

        $lower = strtolower($trimmed);

        return str_starts_with($lower, 'change_me')
            || in_array($lower, ['secret', 'password', 'null', 'geoportal'], true);
    }
}
