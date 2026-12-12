<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RunEducationPredictionJob;
use App\Jobs\RunPopulationPredictionJob;
use App\Jobs\RunSectorPredictionJob;
use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\MlModelVersion;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Services\MlPipelineRegistry;
use App\Services\SensitiveDataCipher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MlPredictionController extends Controller
{
    public function __construct(
        private readonly MlPipelineRegistry $registry,
        private readonly SensitiveDataCipher $cipher,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MlPredictionJob::query()->with('predictions');

        if (isset($validated['sector'])) {
            $query->where('sector', $validated['sector']);
        }
        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $jobs = $query->latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar prediction job berhasil diambil.',
            'data' => $jobs->items(),
            'meta' => [
                'current_page' => $jobs->currentPage(),
                'per_page' => $jobs->perPage(),
                'total' => $jobs->total(),
                'last_page' => $jobs->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'dataset_version_id' => ['required', 'integer', 'exists:dataset_versions,id'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'period' => ['sometimes', 'nullable', 'string', 'max:30'],
            'horizon' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'kode_wilayah' => ['sometimes', 'nullable', 'string', 'size:4'],
            'future_exog' => ['sometimes', 'nullable', 'array'],
            'rows' => ['sometimes', 'array', 'max:500'],
            'rows.*' => ['array'],
            'rows.*.kode_wilayah' => ['sometimes', 'nullable', 'string', 'size:4'],
            'rows.*.nama_wilayah' => ['sometimes', 'nullable', 'string', 'max:255'],
            'rows.*.jumlah_penduduk' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.kepadatan_penduduk_per_km2' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.laju_pertumbuhan_penduduk_persen' => ['sometimes', 'numeric'],
            'rows.*.jumlah_murid_sd' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.jumlah_murid_smp' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.jumlah_murid_sma' => ['sometimes', 'numeric', 'gt:0'],
        ]);

        $version = DatasetVersion::query()->with('dataset')->findOrFail($validated['dataset_version_id']);
        $latestValidation = $version->validations()->latest()->first();
        $category = $version->dataset->category;
        $sector = MlSector::query()->where('slug', $category)->first();

        $targetSlug = $validated['target_slug']
            ?? ($version->target_id ? MlTarget::query()->whereKey($version->target_id)->value('slug') : null)
            ?? ($version->metadata['target_slug'] ?? $version->dataset->metadata['target_slug'] ?? null)
            ?? $this->registry->defaultTargetForSector($category);

        $pipeline = $targetSlug ? $this->registry->get($category, $targetSlug) : null;
        if (! $sector || ! $targetSlug || ! $pipeline) {
            return response()->json([
                'status' => 'error',
                'code' => 'PREDICTION_NOT_SUPPORTED',
                'message' => 'Sector atau target prediksi belum didukung.',
                'data' => null,
            ], 422);
        }

        $target = MlTarget::query()
            ->where('sector_id', $sector->id)
            ->where('slug', $targetSlug)
            ->first();

        if (! $target) {
            return response()->json([
                'status' => 'error',
                'code' => 'TARGET_NOT_READY',
                'message' => 'Target prediksi belum tersedia.',
                'data' => null,
            ], 422);
        }

        if ($version->target_id !== null && (int) $version->target_id !== (int) $target->id) {
            return response()->json([
                'status' => 'error',
                'code' => 'TARGET_MISMATCH',
                'message' => 'Dataset version yang dipilih terdaftar untuk target ML lain dan tidak boleh digunakan lintas target.',
                'data' => null,
            ], 422);
        }

        if ($target->status === 'deprecated' || ! empty($pipeline['legacy'])) {
            return response()->json([
                'status' => 'error',
                'code' => 'LEGACY_TARGET_DEPRECATED',
                'message' => "Target legacy '{$targetSlug}' telah deprecated dan tidak boleh digunakan untuk inferensi.",
                'data' => null,
            ], 410);
        }

        $activeModel = MlModelVersion::query()
            ->where('sector_id', $sector->id)
            ->where('target_id', $target->id)
            ->where('status', MlModelVersion::STATUS_ACTIVE)
            ->where('is_active', true)
            ->latest('id')
            ->first();

        if (! $activeModel) {
            return response()->json([
                'status' => 'error',
                'code' => 'ACTIVE_MODEL_NOT_FOUND',
                'message' => 'Belum ada model aktif untuk sektor dan target ini. Latih dan aktifkan model terlebih dahulu.',
                'data' => null,
            ], 422);
        }

        try {
            app(\App\Services\MlModelExecutionPolicy::class)->assertExecutableForPrediction(
                modelVersion: $activeModel,
                expectedSectorId: (int) $sector->id,
                expectedTargetId: (int) $target->id,
            );
        } catch (\RuntimeException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => 'MODEL_NOT_AVAILABLE',
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        if (! $latestValidation || $latestValidation->status !== 'passed') {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_NOT_VALIDATED',
                'message' => 'Dataset belum lolos validasi.',
                'data' => null,
            ], 422);
        }

        $dsStatus = strtolower((string) $version->status);
        $dsMeta = is_array($version->metadata) ? $version->metadata : [];
        if (in_array($dsStatus, ['rejected', 'invalid', 'superseded'], true) || strtolower((string) ($dsMeta['approval_status'] ?? '')) === 'rejected') {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_NOT_VALIDATED',
                'message' => 'Dataset version berstatus rejected, invalid, atau superseded dan tidak boleh digunakan untuk inferensi.',
                'data' => null,
            ], 422);
        }
        if ((bool) ($dsMeta['data_quality_report']['pii_detection']['detected'] ?? false)) {
            return response()->json([
                'status' => 'error',
                'code' => 'PII_DETECTED',
                'message' => 'Dataset version terdeteksi mengandung PII dan dilarang digunakan untuk inferensi.',
                'data' => null,
            ], 422);
        }

        try {
            $this->cipher->assertNoPiiKeys([
                'rows' => $request->input('rows', []),
                'future_exog' => $request->input('future_exog', []),
            ]);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => 'PII_NOT_ALLOWED',
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        $rawRows = $request->input('rows');
        $jobPayload = $this->validateAndBuildPayload(
            $targetSlug,
            $validated,
            is_array($rawRows) ? $rawRows : [],
        );

        $job = MlPredictionJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'dataset_version_id' => $version->id,
            'requested_by' => $request->user()?->id,
            'sector' => $category,
            'period' => $validated['period'] ?? ((string) ($version->dataset->period_year ?? 2024)),
            'status' => 'queued',
            'queue_name' => 'predictions',
            'progress' => 0,
            'attempt' => 0,
            'payload' => $jobPayload,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'model_version_id' => $activeModel->id,
        ]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'prediction.request',
            'auditable_type' => MlPredictionJob::class,
            'auditable_id' => $job->id,
            'changes' => [
                'sector' => $category,
                'target' => $targetSlug,
                'dataset_version_id' => $version->id,
                'model_version_id' => $activeModel->id,
                'rows_count' => count($jobPayload['rows'] ?? []),
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        if ($category === 'pendidikan' && $targetSlug === 'student_distribution_cluster') {
            RunEducationPredictionJob::dispatch($job->id)->onQueue('predictions');
        } elseif ($category === 'kependudukan' && $targetSlug === 'population_cluster') {
            RunPopulationPredictionJob::dispatch($job->id)->onQueue('predictions');
        } else {
            RunSectorPredictionJob::dispatch($job->id)->onQueue('predictions');
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Prediction job berhasil dibuat.',
            'data' => $job,
        ], 202);
    }

    private function validateAndBuildPayload(string $targetSlug, array $validated, array $rawRows = []): array
    {
        if ($targetSlug === 'population_forecast') {
            return [
                'horizon' => (int) ($validated['horizon'] ?? 3),
                'kode_wilayah' => $validated['kode_wilayah'] ?? null,
                'future_exog' => $validated['future_exog'] ?? null,
            ];
        }

        $sourceRows = $rawRows !== [] ? $rawRows : ($validated['rows'] ?? null);
        if (! is_array($sourceRows) || $sourceRows === []) {
            throw ValidationException::withMessages([
                'rows' => ['Payload rows wajib diisi dan harus berisi minimal satu baris data.'],
            ]);
        }

        $rows = [];
        $structureErrors = [];
        foreach (array_values($sourceRows) as $index => $row) {
            if (! is_array($row)) {
                $structureErrors["rows.{$index}"] = ['Setiap item pada rows harus berupa objek kolom fitur.'];
                continue;
            }
            $cleanRow = [];
            foreach ($row as $col => $value) {
                if (! is_string($col) || $col === '') {
                    $structureErrors["rows.{$index}"] = ['Nama kolom pada rows tidak valid.'];
                    continue;
                }
                if ($value !== null && ! is_scalar($value)) {
                    $structureErrors["rows.{$index}.{$col}"] = ["Nilai kolom {$col} harus berupa nilai skalar (bukan objek atau array)."];
                    continue;
                }
                if (is_string($value) && preg_match('/(?<!\d)\d{16}(?!\d)/', trim($value))) {
                    $structureErrors["rows.{$index}.{$col}"] = ["Kolom {$col} terdeteksi menyerupai NIK/identitas individu 16 digit yang dilarang pada payload ML."];
                    continue;
                }
                $cleanRow[$col] = $value;
            }
            $rows[] = $cleanRow;
        }
        if ($structureErrors !== []) {
            throw ValidationException::withMessages($structureErrors);
        }

        if ($targetSlug === 'population_cluster') {
            $errors = [];
            foreach ($rows as $index => $row) {
                foreach (['jumlah_penduduk', 'kepadatan_penduduk_per_km2'] as $field) {
                    if (! array_key_exists($field, $row) || ! is_numeric($row[$field]) || (float) $row[$field] <= 0) {
                        $errors["rows.{$index}.{$field}"] = ["Field {$field} harus berupa angka lebih dari nol."];
                    }
                }
                if (! array_key_exists('laju_pertumbuhan_penduduk_persen', $row) || ! is_numeric($row['laju_pertumbuhan_penduduk_persen'])) {
                    $errors["rows.{$index}.laju_pertumbuhan_penduduk_persen"] = ['Field laju_pertumbuhan_penduduk_persen harus berupa angka yang valid.'];
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        if ($targetSlug === 'student_distribution_cluster') {
            $errors = [];
            foreach ($rows as $index => $row) {
                $kode = is_string($row['kode_wilayah'] ?? null) ? trim($row['kode_wilayah']) : '';
                $nama = is_string($row['nama_wilayah'] ?? null) ? trim($row['nama_wilayah']) : '';

                if (strlen($kode) !== 4) {
                    $errors["rows.{$index}.kode_wilayah"] = ['Field kode_wilayah wajib diisi dengan tepat 4 karakter.'];
                }
                if ($nama === '') {
                    $errors["rows.{$index}.nama_wilayah"] = ['Field nama_wilayah wajib diisi.'];
                }

                foreach (['jumlah_murid_sd', 'jumlah_murid_smp', 'jumlah_murid_sma'] as $field) {
                    if (! array_key_exists($field, $row) || ! is_numeric($row[$field]) || (float) $row[$field] <= 0) {
                        $errors["rows.{$index}.{$field}"] = ["Field {$field} harus berupa angka lebih dari nol."];
                    }
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        return ['rows' => $rows];
    }

    public function show(MlPredictionJob $job): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Status prediction job berhasil diambil.',
            'data' => $job->load('predictions', 'modelVersion', 'datasetVersion'),
        ]);
    }

    public function latestResults(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'string', 'in:kependudukan,pendidikan,kesehatan,pertanian,kebencanaan'],
            'target' => ['sometimes', 'string', 'max:100'],
        ]);

        $query = MlPredictionJob::query()
            ->with(['predictions', 'modelVersion', 'datasetVersion.dataset'])
            ->where('status', 'completed')
            ->whereHas('modelVersion', function ($q) {
                $q->where('status', MlModelVersion::STATUS_ACTIVE)
                    ->where('is_active', true);
            });

        if (isset($validated['sector'])) {
            $query->where('sector', $validated['sector']);
        }
        if (isset($validated['target'])) {
            $targetId = MlTarget::query()->where('slug', $validated['target'])->value('id');
            if (! $targetId) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Belum ada hasil prediksi ML yang selesai untuk kriteria ini.',
                    'data' => null,
                ]);
            }
            $query->where('target_id', $targetId);
        }

        $job = $query->latest('completed_at')->latest('id')->first();

        return response()->json([
            'status' => 'success',
            'message' => $job
                ? 'Hasil prediksi ML terbaru berhasil diambil.'
                : 'Belum ada hasil prediksi ML yang selesai untuk kriteria ini.',
            'data' => $job ? [
                'job_id' => $job->id,
                'job_uuid' => $job->job_uuid,
                'sector' => $job->sector,
                'task_type' => $job->task_type,
                'period' => $job->period,
                'completed_at' => $job->completed_at?->toIso8601String(),
                'model_version' => $job->modelVersion ? [
                    'id' => $job->modelVersion->id,
                    'version' => $job->modelVersion->version,
                    'framework' => $job->modelVersion->framework,
                    'metrics' => $job->modelVersion->metrics,
                ] : null,
                'dataset_version_id' => $job->dataset_version_id,
                'result' => $job->result,
                'predictions' => $job->predictions,
            ] : null,
        ]);
    }
}
