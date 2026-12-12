<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ml_model_versions')) {
            Schema::table('ml_model_versions', function (Blueprint $table) {
                if (! Schema::hasColumn('ml_model_versions', 'pipeline_version')) {
                    $table->string('pipeline_version', 30)->nullable()->after('framework');
                }
                if (! Schema::hasColumn('ml_model_versions', 'algorithm')) {
                    $table->string('algorithm', 80)->nullable()->after('pipeline_version');
                }
                if (! Schema::hasColumn('ml_model_versions', 'training_job_id')) {
                    $table->foreignId('training_job_id')->nullable()->after('dataset_version_id')
                        ->constrained('ml_training_jobs')->nullOnDelete();
                }
                if (! Schema::hasColumn('ml_model_versions', 'evaluation_status')) {
                    $table->string('evaluation_status', 30)->nullable()->after('metrics');
                }
                if (! Schema::hasColumn('ml_model_versions', 'evaluation_report')) {
                    $table->json('evaluation_report')->nullable()->after('evaluation_status');
                }
                if (! Schema::hasColumn('ml_model_versions', 'evaluated_at')) {
                    $table->timestamp('evaluated_at')->nullable()->after('evaluation_report');
                }
                if (! Schema::hasColumn('ml_model_versions', 'evaluated_by')) {
                    $table->foreignId('evaluated_by')->nullable()->after('evaluated_at')
                        ->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('ml_model_versions', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('evaluated_by');
                }
                if (! Schema::hasColumn('ml_model_versions', 'approved_by')) {
                    $table->foreignId('approved_by')->nullable()->after('approved_at')
                        ->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('ml_model_versions', 'rejected_at')) {
                    $table->timestamp('rejected_at')->nullable()->after('approved_by');
                }
                if (! Schema::hasColumn('ml_model_versions', 'rejected_by')) {
                    $table->foreignId('rejected_by')->nullable()->after('rejected_at')
                        ->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('ml_model_versions', 'rejection_reason')) {
                    $table->text('rejection_reason')->nullable()->after('rejected_by');
                }
                if (! Schema::hasColumn('ml_model_versions', 'deactivated_at')) {
                    $table->timestamp('deactivated_at')->nullable()->after('retired_at');
                }
                if (! Schema::hasColumn('ml_model_versions', 'deactivated_by')) {
                    $table->foreignId('deactivated_by')->nullable()->after('deactivated_at')
                        ->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('ml_model_versions', 'deactivation_reason')) {
                    $table->text('deactivation_reason')->nullable()->after('deactivated_by');
                }
                if (! Schema::hasColumn('ml_model_versions', 'superseded_at')) {
                    $table->timestamp('superseded_at')->nullable()->after('deactivation_reason');
                }
                if (! Schema::hasColumn('ml_model_versions', 'superseded_by_version_id')) {
                    $table->unsignedBigInteger('superseded_by_version_id')->nullable()->after('superseded_at');
                }
                if (! Schema::hasColumn('ml_model_versions', 'provenance')) {
                    $table->json('provenance')->nullable()->after('superseded_by_version_id');
                }
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            if (Schema::hasTable('ml_model_versions')) {
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS ml_model_versions_one_active_per_model_unique ON ml_model_versions (ml_model_id) WHERE is_active = true');
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS ml_model_versions_one_active_per_target_unique ON ml_model_versions (target_id) WHERE is_active = true AND target_id IS NOT NULL');

                DB::statement('ALTER TABLE ml_model_versions DROP CONSTRAINT IF EXISTS ml_model_versions_status_allowed');
                DB::statement(<<<'SQL'
ALTER TABLE ml_model_versions ADD CONSTRAINT ml_model_versions_status_allowed CHECK (
    status IN ('draft', 'training', 'candidate', 'evaluated', 'approved', 'active', 'superseded', 'retired', 'rejected', 'failed')
)
SQL);

                DB::statement('ALTER TABLE ml_model_versions DROP CONSTRAINT IF EXISTS ml_model_versions_active_consistency');
                DB::statement(<<<'SQL'
ALTER TABLE ml_model_versions ADD CONSTRAINT ml_model_versions_active_consistency CHECK (
    (is_active = false) OR (is_active = true AND status = 'active')
)
SQL);
            }

            if (Schema::hasTable('ml_model_approvals')) {
                DB::statement('ALTER TABLE ml_model_approvals DROP CONSTRAINT IF EXISTS ml_model_approvals_action_allowed');
                DB::statement(<<<'SQL'
ALTER TABLE ml_model_approvals ADD CONSTRAINT ml_model_approvals_action_allowed CHECK (
    action IN ('candidate_approve', 'candidate_reject', 'activate', 'rollback', 'deactivate', 'retire', 'publish')
)
SQL);
            }

            if (Schema::hasTable('audit_logs')) {
                DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION prevent_audit_logs_mutation() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'Audit logs bersifat immutable dan hanya boleh ditambahkan (append-only).';
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS audit_logs_immutable_trigger ON audit_logs;
CREATE TRIGGER audit_logs_immutable_trigger
    BEFORE UPDATE OR DELETE ON audit_logs
    FOR EACH ROW EXECUTE FUNCTION prevent_audit_logs_mutation();
SQL);
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_immutable_trigger ON audit_logs; DROP FUNCTION IF EXISTS prevent_audit_logs_mutation();');
            DB::statement('ALTER TABLE ml_model_approvals DROP CONSTRAINT IF EXISTS ml_model_approvals_action_allowed');
            DB::statement('ALTER TABLE ml_model_versions DROP CONSTRAINT IF EXISTS ml_model_versions_active_consistency');
            DB::statement('ALTER TABLE ml_model_versions DROP CONSTRAINT IF EXISTS ml_model_versions_status_allowed');
            DB::statement('DROP INDEX IF EXISTS ml_model_versions_one_active_per_target_unique');
            DB::statement('DROP INDEX IF EXISTS ml_model_versions_one_active_per_model_unique');
        }

        if (Schema::hasTable('ml_model_versions')) {
            $dropCols = [
                'provenance',
                'superseded_by_version_id',
                'superseded_at',
                'deactivation_reason',
                'deactivated_by',
                'deactivated_at',
                'rejection_reason',
                'rejected_by',
                'rejected_at',
                'approved_by',
                'approved_at',
                'evaluated_by',
                'evaluated_at',
                'evaluation_report',
                'evaluation_status',
                'training_job_id',
                'algorithm',
                'pipeline_version',
            ];

            Schema::table('ml_model_versions', function (Blueprint $table) use ($dropCols) {
                foreach ($dropCols as $col) {
                    if (Schema::hasColumn('ml_model_versions', $col)) {
                        if (in_array($col, ['training_job_id', 'evaluated_by', 'approved_by', 'rejected_by', 'deactivated_by'], true)) {
                            $table->dropConstrainedForeignId($col);
                        } else {
                            $table->dropColumn($col);
                        }
                    }
                }
            });
        }
    }
};
