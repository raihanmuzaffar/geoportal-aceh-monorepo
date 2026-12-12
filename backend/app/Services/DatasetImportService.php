<?php

namespace App\Services;

use App\Jobs\RunPopulationPredictionJob;
use App\Models\AuditLog;
use App\Models\DatasetImport;
use App\Models\DatasetVersion;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlModelVersion;
use App\Jobs\RunEducationPredictionJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class DatasetImportService
{
    public function __construct(
        private readonly DatasetValidationService $validationService,
        private readonly MlService $mlService,
    ) {}

    public function importKependudukan(
        DatasetVersion $version,
        int $actorId,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): DatasetImport {
        $dataset = $version->dataset;

        if ($dataset->category !== 'kependudukan') {
            throw new RuntimeException(
                'Import kategori ini belum didukung pada tahap ini.'
            );
        }

        $latestValidation = $version->validations()->latest()->first();

        if (! $latestValidation || $latestValidation->status !== 'passed') {
            throw new RuntimeException(
                'Dataset harus memiliki hasil validasi yang lulus sebelum diimpor.'
            );
        }

        $this->assertImportGovernanceEligible($version);

        $completedDuplicate = DatasetImport::query()
            ->where('dataset_version_id', $version->id)
            ->where('status', 'completed')
            ->exists();

        if ($completedDuplicate) {
            throw new RuntimeException(
                'Versi dataset ini sudah pernah diimpor.'
            );
        }

        $import = DatasetImport::query()->create([
            'transaction_id' => (string) Str::uuid(),
            'dataset_version_id' => $version->id,
            'actor_id' => $actorId,
            'target_table' => 'population_cluster_results',
            'import_type' => 'replace',
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $readResult = $this->validationService->normalizeRowsForVersion(
                $version,
                'population_cluster',
            );
            $rows = $readResult['rows'];
            if ($rows === []) {
                throw new RuntimeException(
                    'Import dibatalkan: dataset tidak memiliki baris data.',
                );
            }

            $sector = MlSector::query()->where('slug', 'kependudukan')->first();
            $target = $sector
                ? MlTarget::query()
                    ->where('sector_id', $sector->id)
                    ->where('slug', 'population_cluster')
                    ->first()
                : null;
            $activeModelVersion = $sector && $target
                ? MlModelVersion::query()
                    ->where('sector_id', $sector->id)
                    ->where('target_id', $target->id)
                    ->where('is_active', true)
                    ->latest('id')
                    ->first()
                : null;

            $periodYear = (int) ($dataset->period_year ?? 2024);
            $clusterRows = [];

            foreach ($rows as $row) {
                $payload = [
                    'jumlah_penduduk' => (float) $row['jumlah_penduduk'],
                    'kepadatan_penduduk_per_km2' => (float) $row['kepadatan_penduduk_per_km2'],
                    'laju_pertumbuhan_penduduk_persen' => (float) $row['laju_pertumbuhan_penduduk_persen'],
                ];

                $prediction = $this->mlService->clusterPopulation(
                    $payload,
                    $activeModelVersion?->version,
                );
                $clusterId = (int) $prediction['data']['cluster_id'];

                $clusterRows[] = [
                    'kode_wilayah' => (string) $row['kode_wilayah'],
                    'nama_wilayah' => (string) $row['nama_wilayah'],
                    'tahun' => $periodYear,
                    'jumlah_penduduk' => (int) $row['jumlah_penduduk'],
                    'kepadatan_penduduk_per_km2' => (float) $row['kepadatan_penduduk_per_km2'],
                    'laju_pertumbuhan_penduduk_persen' => (float) $row['laju_pertumbuhan_penduduk_persen'],
                    'cluster_id' => $clusterId,
                    'sumber' => 'ML KMeans BPS Aceh ' . $periodYear,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::transaction(function () use (
                $import,
                $version,
                $dataset,
                $clusterRows,
                $rows,
            ): void {
                foreach ($clusterRows as $row) {
                    DB::table('population_cluster_results')->updateOrInsert(
                        [
                            'kode_wilayah' => $row['kode_wilayah'],
                            'tahun' => $row['tahun'],
                        ],
                        $row,
                    );
                }

                $import->update([
                    'status' => 'completed',
                    'rows_read' => count($rows),
                    'rows_imported' => count($clusterRows),
                    'rows_skipped' => 0,
                    'rows_failed' => 0,
                    'completed_at' => now(),
                ]);

                $version->update([
                    'row_count' => count($rows),
                    'status' => 'imported',
                ]);

                $dataset->update([
                    'status' => 'imported',
                ]);
            });

            AuditLog::query()->create([
                'actor_id' => $actorId,
                'action' => 'dataset.import',
                'auditable_type' => DatasetImport::class,
                'auditable_id' => $import->id,
                'changes' => [
                    'target_table' => 'population_cluster_results',
                    'rows_imported' => count($clusterRows),
                    'dataset_version_id' => $version->id,
                    'status' => 'completed',
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            PublicHomeSummaryService::invalidateCache();

            if ($sector && $target && $activeModelVersion) {
                $predictionJob = MlPredictionJob::query()->create([
                    'job_uuid' => (string) Str::uuid(),
                    'dataset_import_id' => $import->id,
                    'dataset_version_id' => $version->id,
                    'model_version_id' => $activeModelVersion->id,
                    'sector_id' => $sector->id,
                    'target_id' => $target->id,
                    'task_type' => $target->task_type,
                    'requested_by' => $actorId,
                    'sector' => 'kependudukan',
                    'period' => (string) ($dataset->period_year ?? 2024),
                    'status' => 'queued',
                    'queue_name' => 'predictions',
                    'progress' => 0,
                    'attempt' => 0,
                    'payload' => [
                        'rows' => array_map(
                            fn (array $row) => [
                                'kode_wilayah' => $row['kode_wilayah'],
                                'nama_wilayah' => $row['nama_wilayah'],
                                'jumlah_penduduk' => $row['jumlah_penduduk'],
                                'kepadatan_penduduk_per_km2' => $row['kepadatan_penduduk_per_km2'],
                                'laju_pertumbuhan_penduduk_persen' => $row['laju_pertumbuhan_penduduk_persen'],
                            ],
                            $clusterRows,
                        ),
                    ],
                ]);

                RunPopulationPredictionJob::dispatch($predictionJob->id)
                    ->onQueue('predictions');
            }

            return $import->refresh();
        } catch (\Throwable $exception) {
            $import->update([
                'status' => 'failed',
                'rows_failed' => 1,
                'error_summary' => [
                    'message' => $exception->getMessage(),
                ],
                'completed_at' => now(),
            ]);

            throw $exception;
        }
    }

    public function importPendidikan(
        DatasetVersion $version,
        int $actorId,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): DatasetImport {
        $dataset = $version->dataset;

        if ($dataset->category !== 'pendidikan') {
            throw new RuntimeException(
                'Import kategori pendidikan diperlukan untuk metode ini.'
            );
        }

        $latestValidation = $version->validations()->latest()->first();
        if (! $latestValidation || $latestValidation->status !== 'passed') {
            throw new RuntimeException(
                'Dataset harus memiliki hasil validasi yang lulus sebelum diimpor.'
            );
        }

        $this->assertImportGovernanceEligible($version);

        $completedDuplicate = DatasetImport::query()
            ->where('dataset_version_id', $version->id)
            ->where('status', 'completed')
            ->exists();

        if ($completedDuplicate) {
            throw new RuntimeException(
                'Versi dataset ini sudah pernah diimpor.'
            );
        }

        $import = DatasetImport::query()->create([
            'transaction_id' => (string) Str::uuid(),
            'dataset_version_id' => $version->id,
            'actor_id' => $actorId,
            'target_table' => 'ml_predictions',
            'import_type' => 'append',
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $readResult = $this->validationService->normalizeRowsForVersion(
                $version,
                'student_distribution_cluster',
            );
            $rows = $readResult['rows'];
            if ($rows === []) {
                throw new RuntimeException(
                    'Import dibatalkan: dataset tidak memiliki baris data.',
                );
            }

            DB::transaction(function () use (
                $import,
                $version,
                $dataset,
                $rows,
            ): void {
                $import->update([
                    'status' => 'completed',
                    'rows_read' => count($rows),
                    'rows_imported' => count($rows),
                    'rows_skipped' => 0,
                    'rows_failed' => 0,
                    'completed_at' => now(),
                ]);
                $version->update([
                    'row_count' => count($rows),
                    'status' => 'imported',
                ]);
                $dataset->update(['status' => 'imported']);
            });

            AuditLog::query()->create([
                'actor_id' => $actorId,
                'action' => 'dataset.import',
                'auditable_type' => DatasetImport::class,
                'auditable_id' => $import->id,
                'changes' => [
                    'target_table' => 'ml_predictions',
                    'rows_imported' => count($rows),
                    'dataset_version_id' => $version->id,
                    'status' => 'completed',
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            PublicHomeSummaryService::invalidateCache();

            $sector = MlSector::query()->where('slug', 'pendidikan')->first();
            $target = $sector
                ? MlTarget::query()
                    ->where('sector_id', $sector->id)
                    ->where('slug', 'student_distribution_cluster')
                    ->first()
                : null;
            $activeModel = $sector && $target
                ? MlModelVersion::query()
                    ->where('sector_id', $sector->id)
                    ->where('target_id', $target->id)
                    ->where('is_active', true)
                    ->latest('id')
                    ->first()
                : null;

            if ($sector && $target && $activeModel) {
                $predictionJob = MlPredictionJob::query()->create([
                    'job_uuid' => (string) Str::uuid(),
                    'dataset_import_id' => $import->id,
                    'dataset_version_id' => $version->id,
                    'model_version_id' => $activeModel->id,
                    'sector_id' => $sector->id,
                    'target_id' => $target->id,
                    'task_type' => $target->task_type,
                    'requested_by' => $actorId,
                    'sector' => 'pendidikan',
                    'period' => (string) ($dataset->period_year ?? 2024),
                    'status' => 'queued',
                    'queue_name' => 'predictions',
                    'progress' => 0,
                    'attempt' => 0,
                    'payload' => [
                        'rows' => array_map(
                            fn (array $row) => [
                                'kode_wilayah' => (string) $row['kode_wilayah'],
                                'nama_wilayah' => (string) $row['nama_wilayah'],
                                'jumlah_murid_sd' => (float) $row['jumlah_murid_sd'],
                                'jumlah_murid_smp' => (float) $row['jumlah_murid_smp'],
                                'jumlah_murid_sma' => (float) $row['jumlah_murid_sma'],
                            ],
                            $rows,
                        ),
                    ],
                ]);

                RunEducationPredictionJob::dispatch($predictionJob->id)
                    ->onQueue('predictions');
            }

            return $import->refresh();
        } catch (\Throwable $exception) {
            $import->update([
                'status' => 'failed',
                'rows_failed' => 1,
                'error_summary' => ['message' => $exception->getMessage()],
                'completed_at' => now(),
            ]);

            throw $exception;
        }
    }

    private function assertImportGovernanceEligible(DatasetVersion $version): void
    {
        $status = strtolower((string) $version->status);
        $meta = is_array($version->metadata) ? $version->metadata : [];
        if (in_array($status, ['rejected', 'invalid', 'superseded'], true)
            || strtolower((string) ($meta['approval_status'] ?? '')) === 'rejected') {
            throw new RuntimeException('Dataset version berstatus rejected, invalid, atau superseded tidak dapat diimpor.');
        }

        if ((bool) ($meta['data_quality_report']['pii_detection']['detected'] ?? false)) {
            throw new RuntimeException('Dataset version terdeteksi mengandung PII dan dilarang diimpor.');
        }

        $classification = strtoupper((string) (
            $meta['provenance']['dataset_classification']
            ?? $meta['dataset_contract']['dataset_classification']
            ?? ''
        ));
        if (in_array($classification, ['TEST_FIXTURE', 'SIMULATED'], true)) {
            throw new RuntimeException("Dataset bertipe {$classification} dilarang diimpor ke tabel operasional.");
        }
    }
}
