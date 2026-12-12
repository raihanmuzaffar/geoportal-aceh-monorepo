<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatasetAndMlGovernanceSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped(
                'Pengujian schema metadata memerlukan PostgreSQL/PostGIS.'
            );
        }
    }

    public function test_governance_tables_exist(): void
    {
        $tables = [
            'datasets',
            'dataset_versions',
            'dataset_validation_results',
            'dataset_imports',
            'ml_models',
            'ml_model_versions',
            'ml_training_requests',
            'ml_training_jobs',
            'ml_prediction_jobs',
            'ml_predictions',
            'ml_model_approvals',
            'audit_logs',
            'ml_sectors',
            'ml_targets',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "Tabel {$table} belum tersedia."
            );
        }
    }

    public function test_core_governance_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('datasets', [
            'category',
            'status',
            'checksum',
            'stored_path',
            'uploaded_by',
        ]));

        $this->assertTrue(Schema::hasColumns('dataset_imports', [
            'transaction_id',
            'dataset_version_id',
            'target_table',
            'status',
            'rows_imported',
        ]));

        $this->assertTrue(Schema::hasColumns('ml_model_versions', [
            'ml_model_id',
            'version',
            'artifact_path',
            'metrics',
            'status',
            'is_active',
        ]));

        $this->assertTrue(Schema::hasColumns('audit_logs', [
            'actor_id',
            'action',
            'auditable_type',
            'auditable_id',
            'changes',
        ]));

        $this->assertTrue(Schema::hasColumns('datasets', [
            'sector_id',
            'target_id',
            'task_type',
        ]));

        $this->assertTrue(Schema::hasColumns('ml_model_versions', [
            'dataset_version_id',
            'sector_id',
            'target_id',
            'task_type',
        ]));
    }
}
