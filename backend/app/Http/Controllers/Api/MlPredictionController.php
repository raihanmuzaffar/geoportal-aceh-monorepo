<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RunPopulationPredictionJob;
use App\Jobs\RunEducationPredictionJob;
use App\Models\DatasetVersion;
use App\Models\MlPredictionJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlModelVersion;
use Illuminate\Validation\ValidationException;

class MlPredictionController extends Controller
{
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
            'period' => ['sometimes', 'nullable', 'string', 'max:30'],
            'rows' => ['sometimes', 'array'],
            'rows.*.kode_wilayah' => ['sometimes', 'string', 'size:4'],
            'rows.*.nama_wilayah' => ['sometimes', 'string'],
            'rows.*.jumlah_penduduk' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.kepadatan_penduduk_per_km2' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.laju_pertumbuhan_penduduk_persen' => ['sometimes', 'numeric'],
            'rows.*.jumlah_murid_sd' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.jumlah_murid_smp' => ['sometimes', 'numeric', 'gt:0'],
            'rows.*.jumlah_murid_sma' => ['sometimes', 'numeric', 'gt:0'],
        ]);

        $version = DatasetVersion::query()->findOrFail($validated['dataset_version_id']);
        $latestValidation = $version->validations()->latest()->first();
        $category = $version->dataset->category;
        $sector = MlSector::query()->where('slug', $category)->first();

        if (! $sector || ! in_array($category, ['kependudukan', 'pendidikan'], true)) {
            return response()->json([
                'status' => 'error',
                'code' => 'PREDICTION_NOT_SUPPORTED',
                'message' => 'Sector atau target prediksi belum didukung.',
                'data' => null,
            ], 422);
        }

        $targetSlug = $category === 'kependudukan'
            ? 'population_cluster'
            : 'student_distribution_cluster';
        $target = MlTarget::query()
            ->where('sector_id', $sector->id)
            ->where('slug', $targetSlug)
            ->first();

        if (! $target || $target->status !== 'ready') {
            return response()->json([
                'status' => 'error',
                'code' => 'TARGET_NOT_READY',
                'message' => 'Target prediksi belum siap.',
                'data' => null,
            ], 422);
        }

        if (isset($validated['rows'])) {
            $required = $category === 'kependudukan'
                ? [
                    'jumlah_penduduk',
                    'kepadatan_penduduk_per_km2',
                    'laju_pertumbuhan_penduduk_persen',
                ]
                : [
                    'jumlah_murid_sd',
                    'jumlah_murid_smp',
                    'jumlah_murid_sma',
                ];

            $errors = [];
            foreach ($validated['rows'] as $index => $row) {
                foreach ($required as $field) {
                    if (! array_key_exists($field, $row)
                        || ! is_numeric($row[$field])
                        || (float) $row[$field] <= 0) {
                        $errors["rows.{$index}.{$field}"] = [
                            "Field {$field} harus berupa angka lebih dari nol.",
                        ];
                    }
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        $activeModel = MlModelVersion::query()
            ->where('sector_id', $sector->id)
            ->where('target_id', $target->id)
            ->where('is_active', true)
            ->latest('id')
            ->first();

        if (! $activeModel) {
            return response()->json([
                'status' => 'error',
                'code' => 'ACTIVE_MODEL_NOT_FOUND',
                'message' => 'Tidak ada model aktif untuk sektor dan target ini.',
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
            'payload' => [
                'rows' => $validated['rows'] ?? null,
            ],
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'task_type' => $target->task_type,
            'model_version_id' => $activeModel->id,
        ]);

        if ($category === 'pendidikan') {
            RunEducationPredictionJob::dispatch($job->id)->onQueue('predictions');
        } else {
            RunPopulationPredictionJob::dispatch($job->id)->onQueue('predictions');
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Prediction job berhasil dibuat.',
            'data' => $job,
        ], 202);
    }

    public function show(MlPredictionJob $job): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Status prediction job berhasil diambil.',
            'data' => $job->load('predictions'),
        ]);
    }
}
