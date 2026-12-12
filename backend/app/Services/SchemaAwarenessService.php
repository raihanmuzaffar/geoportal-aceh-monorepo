<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provides schema-aware checks for database table and column existence.
 * Does not execute migrations or write to the database.
 * Used when the main geoportal database has an incomplete schema.
 */
class SchemaAwarenessService
{
    /**
     * Check which of the required annual metric tables exist in the database.
     *
     * @return array{exist: string[], missing: string[]}
     */
    public function checkAnnualMetricTables(): array
    {
        $required = [
            'population_annual_metrics',
            'education_annual_metrics',
            'health_annual_metrics',
            'agriculture_annual_metrics',
            'disaster_annual_metrics',
        ];

        $exists = [];
        $missing = [];

        foreach ($required as $table) {
            if (Schema::hasTable($table)) {
                $exists[] = $table;
            } else {
                $missing[] = $table;
            }
        }

        return [
            'exist' => $exists,
            'missing' => $missing,
        ];
    }

    /**
     * Check which of the required social protection tables exist.
     *
     * @return array{exist: string[], missing: string[]}
     */
    public function checkSocialProtectionTables(): array
    {
        $required = [
            'individu',
            'keluarga',
            'rumah',
            'aset_keluarga',
            'bantuan_sosial',
            'penyaluran_bantuan',
            'riwayat_status_bantuan',
            'jenis_bantuan',
            'program_bantuan',
        ];

        $exists = [];
        $missing = [];

        foreach ($required as $table) {
            if (Schema::hasTable($table)) {
                $exists[] = $table;
            } else {
                $missing[] = $table;
            }
        }

        return [
            'exist' => $exists,
            'missing' => $missing,
        ];
    }

    /**
     * Check which of the required regional hierarchy tables exist.
     *
     * @return array{exist: string[], missing: string[]}
     */
    public function checkRegionalHierarchyTables(): array
    {
        $required = [
            'provinces',
            'regencies',
            'districts',
            'villages',
        ];

        $exists = [];
        $missing = [];

        foreach ($required as $table) {
            if (Schema::hasTable($table)) {
                $exists[] = $table;
            } else {
                $missing[] = $table;
            }
        }

        return [
            'exist' => $exists,
            'missing' => $missing,
        ];
    }

    /**
     * Check if a specific annual metric table exists.
     *
     * @param string $sector 'kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan'
     * @return bool
     */
    public function isAnnualMetricTableReady(string $sector): bool
    {
        $mapping = [
            'kependudukan' => 'population_annual_metrics',
            'pendidikan' => 'education_annual_metrics',
            'kesehatan' => 'health_annual_metrics',
            'pertanian' => 'agriculture_annual_metrics',
            'kebencanaan' => 'disaster_annual_metrics',
        ];

        $table = $mapping[$sector] ?? '';
        return $table !== '' && Schema::hasTable($table);
    }

    /**
     * Check if social protection schema is ready.
     *
     * @return bool
     */
    public function isSocialProtectionReady(): bool
    {
        return Schema::hasTable('individu')
            && Schema::hasTable('keluarga')
            && Schema::hasTable('rumah')
            && Schema::hasTable('bantuan_sosial');
    }

    /**
     * Check if regional hierarchy schema is ready.
     *
     * @return bool
     */
    public function isRegionalHierarchyReady(): bool
    {
        return Schema::hasTable('provinces')
            && Schema::hasTable('regencies')
            && Schema::hasTable('districts')
            && Schema::hasTable('villages');
    }

    /**
     * Get a structured response when schema is not ready.
     *
     * @param string[] $missingResources
     * @param string $context 'annual_metrics', 'social_protection', 'regional_hierarchy'
     * @return array{status: string, code: string, message: string, missing_resources: string[]}
     */
    public function getSchemaNotReadyResponse(array $missingResources, string $context): array
    {
        $contextMessages = [
            'annual_metrics' => 'Tabel metrik tahunan sektoral',
            'social_protection' => 'Tabel proteksi sosial',
            'regional_hierarchy' => 'Hierar wilayah administrasi',
        ];

        $missingLabel = $contextMessages[$context] ?? 'resource';

        return [
            'status' => 'MIGRATION_REQUIRED',
            'code' => 'SCHEMA_NOT_READY',
            'message' => "Schema {$contextMessages[$context]} tidak lengkap. Beberapa tabel belum diciptakan oleh migrasi. Lakukan migrasi untuk mengaktifkan fitur lengkap ini.",
            'missing_resources' => $missingResources,
        ];
    }
}