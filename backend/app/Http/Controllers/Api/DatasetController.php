<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Services\DatasetValidationService;
use App\Services\DatasetImportService;
use App\Models\MlSector;
use App\Models\MlTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class DatasetController extends Controller
{
    public function __construct(
        private readonly DatasetValidationService $validationService,
        private readonly DatasetImportService $importService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'period_year' => ['sometimes', 'integer', 'min:1', 'max:32767'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Dataset::query()->with('versions');

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }
        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (isset($validated['period_year'])) {
            $query->where('period_year', $validated['period_year']);
        }

        $datasets = $query
            ->latest()
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar dataset berhasil diambil.',
            'data' => $datasets->items(),
            'meta' => [
                'current_page' => $datasets->currentPage(),
                'per_page' => $datasets->perPage(),
                'total' => $datasets->total(),
                'last_page' => $datasets->lastPage(),
            ],
        ]);
    }

    public function upload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['required', 'string', 'in:kependudukan,pendidikan,kesehatan,pertanian,kebencanaan'],
            'title' => ['required', 'string', 'max:255'],
            'source' => ['sometimes', 'nullable', 'string', 'max:255'],
            'period_year' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:32767'],
            'region_scope' => ['sometimes', 'nullable', 'string', 'max:255'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'file' => [
                'required',
                'file',
                'max:' . (int) ceil(config('datasets.max_upload_bytes', 20971520) / 1024),
            ],
        ]);

        $file = $request->file('file');
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $allowedExtensions = config('datasets.allowed_extensions', []);
        $allowedMimeTypes = config('datasets.allowed_mime_types', []);
        $mimeType = (string) $file->getClientMimeType();

        if (! in_array($extension, $allowedExtensions, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => ['Format file harus CSV, JSON, atau GeoJSON.'],
            ]);
        }

        if (! in_array($mimeType, $allowedMimeTypes, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => ['Tipe MIME file tidak didukung.'],
            ]);
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '') {
            throw new RuntimeException('Berkas upload tidak dapat dibaca.');
        }

        $checksum = hash_file('sha256', $realPath);
        if (! is_string($checksum)) {
            throw new RuntimeException('Checksum dataset gagal dihitung.');
        }

        if (Dataset::query()->where('checksum', $checksum)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => ['Dataset dengan isi dan checksum yang sama sudah pernah diunggah.'],
            ]);
        }

        $storedName = Str::uuid()->toString() . '.' . $extension;
        $storedPath = "datasets/{$validated['category']}/{$storedName}";
        $stored = Storage::disk('local')->putFileAs(
            "datasets/{$validated['category']}",
            $file,
            $storedName,
        );

        if (! $stored) {
            throw new RuntimeException('Berkas dataset gagal disimpan.');
        }

        $dataset = null;
        $version = null;
        $sector = MlSector::query()->where('slug', $validated['category'])->first();
        $targetSlug = $validated['category'] === 'kependudukan'
            ? 'population_cluster'
            : ($validated['category'] === 'pendidikan'
                ? 'student_distribution_cluster'
                : null);
        $target = $sector && $targetSlug
            ? MlTarget::query()
                ->where('sector_id', $sector->id)
                ->where('slug', $targetSlug)
                ->first()
            : null;

        DB::transaction(function () use (
            &$dataset,
            &$version,
            $validated,
            $file,
            $checksum,
            $extension,
            $storedPath,
            $request,
            $sector,
            $target,
        ): void {
            $dataset = Dataset::query()->firstOrCreate(
                [
                    'category' => $validated['category'],
                    'title' => $validated['title'],
                    'source' => $validated['source'] ?? null,
                    'period_year' => $validated['period_year'] ?? null,
                ],
                [
                    'uploaded_by' => $request->user()?->id,
                    'region_scope' => $validated['region_scope'] ?? null,
                    'status' => 'draft',
                    'original_name' => $file->getClientOriginalName(),
                    'format' => strtoupper($extension),
                    'disk' => 'private',
                    'stored_path' => $storedPath,
                    'size_bytes' => $file->getSize() ?: 0,
                    'checksum' => $checksum,
                    'metadata' => $validated['metadata'] ?? null,
                    'sector_id' => $sector?->id,
                    'target_id' => $target?->id,
                    'task_type' => $target?->task_type,
                ],
            );

            $lastVersion = DatasetVersion::query()
                ->where('dataset_id', $dataset->id)
                ->max('version_number');

            $versionNumber = ((int) $lastVersion) + 1;

            if (DatasetVersion::query()
                ->where('dataset_id', $dataset->id)
                ->where('checksum', $checksum)
                ->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'file' => ['Versi dataset dengan checksum yang sama sudah ada.'],
                ]);
            }

            $version = DatasetVersion::query()->create([
                'dataset_id' => $dataset->id,
                'version_number' => $versionNumber,
                'original_name' => $file->getClientOriginalName(),
                'format' => strtolower($extension),
                'disk' => 'private',
                'stored_path' => $storedPath,
                'size_bytes' => $file->getSize() ?: 0,
                'checksum' => $checksum,
                'status' => 'uploaded',
                'metadata' => $validated['metadata'] ?? null,
                'sector_id' => $sector?->id,
                'target_id' => $target?->id,
                'task_type' => $target?->task_type,
            ]);
        });

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.upload',
            'auditable_type' => Dataset::class,
            'auditable_id' => $dataset->id,
            'changes' => [
                'dataset_version_id' => $version->id,
                'version_number' => $version->version_number,
                'checksum' => $checksum,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Dataset berhasil diunggah.',
            'data' => [
                'dataset' => $dataset->load('versions'),
                'version' => $version,
            ],
        ], 201);
    }

    public function show(Dataset $dataset): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Detail dataset berhasil diambil.',
            'data' => $dataset->load([
                'uploader',
                'versions.validations',
                'versions.imports',
            ]),
        ]);
    }

    public function preview(DatasetVersion $version): JsonResponse
    {
        try {
            $preview = $this->validationService->preview($version);
        } catch (RuntimeException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => [$exception->getMessage()],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Preview dataset berhasil diambil.',
            'data' => $preview,
        ]);
    }

    public function validate(DatasetVersion $version, Request $request): JsonResponse
    {
        try {
            $result = $this->validationService->validate($version);
        } catch (RuntimeException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => [$exception->getMessage()],
            ]);
        }

        $validation = DatasetValidationResult::query()->create([
            'dataset_version_id' => $version->id,
            'validator' => 'configurable',
            'status' => $result['status'],
            'checked_rows' => $result['checked_rows'],
            'valid_rows' => $result['valid_rows'],
            'invalid_rows' => $result['invalid_rows'],
            'column_report' => $result['column_report'],
            'anomalies' => $result['anomalies'],
            'recommendations' => $result['recommendations'],
            'started_at' => $result['started_at'],
            'finished_at' => $result['finished_at'],
        ]);

        $version->update([
            'row_count' => $result['checked_rows'],
            'status' => $result['status'] === 'passed'
                ? 'validated'
                : 'needs_review',
        ]);

        $version->dataset->update([
            'status' => $result['status'] === 'passed'
                ? 'validated'
                : 'needs_review',
        ]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.validate',
            'auditable_type' => DatasetVersion::class,
            'auditable_id' => $version->id,
            'changes' => [
                'status' => $result['status'],
                'checked_rows' => $result['checked_rows'],
                'valid_rows' => $result['valid_rows'],
                'invalid_rows' => $result['invalid_rows'],
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Validasi dataset selesai.',
            'data' => $validation,
        ]);
    }

    public function validation(DatasetVersion $version): JsonResponse
    {
        $latest = $version->validations()->latest()->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Hasil validasi terbaru berhasil diambil.',
            'data' => $latest,
        ]);
    }

    public function versions(Dataset $dataset): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Riwayat versi dataset berhasil diambil.',
            'data' => $dataset->versions()->get(),
        ]);
    }

    public function imports(Dataset $dataset): JsonResponse
    {
        $imports = \App\Models\DatasetImport::query()
            ->whereHas('datasetVersion', function ($query) use ($dataset) {
                $query->where('dataset_id', $dataset->id);
            })
            ->latest()
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Riwayat import dataset berhasil diambil.',
            'data' => $imports,
        ]);
    }

    public function import(
        Dataset $dataset,
        DatasetVersion $version,
        Request $request,
    ): JsonResponse {
        if ($version->dataset_id !== $dataset->id) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_DATASET_VERSION',
                'message' => 'Versi tidak termasuk dalam dataset yang dipilih.',
                'data' => null,
            ], 422);
        }

        try {
            $import = $dataset->category === 'pendidikan'
                ? $this->importService->importPendidikan(
                    $version,
                    (int) $request->user()->id,
                    $request->ip(),
                    $request->userAgent(),
                )
                : $this->importService->importKependudukan(
                    $version,
                    (int) $request->user()->id,
                    $request->ip(),
                    $request->userAgent(),
                );
        } catch (RuntimeException $exception) {
            $status = in_array($exception->getCode(), [501, 502], true)
                ? $exception->getCode()
                : 422;

            return response()->json([
                'status' => 'error',
                'code' => $status === 502 ? 'ML_SERVICE_ERROR' : (
                    $status === 501 ? 'MODEL_NOT_AVAILABLE' : 'IMPORT_NOT_ALLOWED'
                ),
                'message' => $exception->getMessage(),
                'data' => null,
            ], $status);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Import dataset berhasil diproses.',
            'data' => $import,
        ], 201);
    }
}
