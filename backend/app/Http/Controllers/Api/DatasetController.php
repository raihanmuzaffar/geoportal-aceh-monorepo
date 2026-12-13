<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetImport;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\OfficialDataSource;
use App\Services\DatasetGovernanceService;
use App\Services\DatasetImportService;
use App\Services\DatasetTemplateService;
use App\Services\DatasetValidationService;
use App\Services\GovernanceException;
use App\Services\MlPipelineRegistry;
use App\Services\OfficialDataSourceCatalogService;
use App\Services\XlsxSpreadsheetService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class DatasetController extends Controller
{
    public function __construct(
        private readonly DatasetValidationService $validationService,
        private readonly DatasetImportService $importService,
        private readonly MlPipelineRegistry $registry,
        private readonly ?DatasetGovernanceService $governanceService = null,
        private readonly ?DatasetTemplateService $templateService = null,
        private readonly ?XlsxSpreadsheetService $xlsxService = null,
    ) {}

    private function governance(): DatasetGovernanceService
    {
        return $this->governanceService ?? new DatasetGovernanceService;
    }

    private function templatesService(): DatasetTemplateService
    {
        return $this->templateService ?? new DatasetTemplateService(
            $this->registry,
            $this->governance(),
            $this->xlsxHelper(),
        );
    }

    private function xlsxHelper(): XlsxSpreadsheetService
    {
        return $this->xlsxService ?? new XlsxSpreadsheetService;
    }

    public function templates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'nullable', 'string', 'max:50'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Katalog persyaratan dan template dataset berhasil diambil.',
            'data' => $this->templatesService()->catalog(
                $validated['sector'] ?? null,
                $validated['target_slug'] ?? null,
            ),
        ]);
    }

    public function downloadTemplate(string $targetSlug, Request $request): Response
    {
        $validated = $request->validate([
            'format' => ['sometimes', 'string', 'in:csv,xlsx'],
        ]);
        $format = strtolower((string) ($validated['format'] ?? 'csv'));

        try {
            $service = $this->templatesService();
            $service->forTarget($targetSlug);
            $content = $format === 'xlsx'
                ? $service->renderXlsx($targetSlug)
                : $service->renderCsv($targetSlug);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => 'TEMPLATE_TARGET_NOT_FOUND',
                'message' => $exception->getMessage(),
                'data' => null,
            ], 404);
        }

        $mimeType = $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';
        $filename = "template_{$targetSlug}.{$format}";

        return response($content, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'X-Content-Type-Options' => 'nosniff',
            'X-Template-Notice' => 'FORMAT_EXAMPLE_NOT_OFFICIAL_DATA',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['sometimes', 'string', 'max:50'],
            'status' => ['sometimes', 'string', 'max:50'],
            'period_year' => ['sometimes', 'integer', 'min:1', 'max:32767'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'dataset_classification' => ['sometimes', 'nullable', 'string', 'max:50'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Dataset::query()->with(['uploader:id,name,role', 'versions.validations', 'versions.imports']);

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }
        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (isset($validated['period_year'])) {
            $query->where('period_year', $validated['period_year']);
        }
        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(static function ($q) use ($op, $escaped): void {
                $q->where('title', $op, "%{$escaped}%")
                    ->orWhere('source', $op, "%{$escaped}%")
                    ->orWhere('checksum', $op, "%{$escaped}%");
            });
        }
        if (! empty($validated['target_slug'])) {
            $targetSlug = strtolower(trim((string) $validated['target_slug']));
            $query->where(static function ($q) use ($targetSlug): void {
                $q->whereHas('target', static fn ($tq) => $tq->where('slug', $targetSlug))
                    ->orWhere('metadata->target_slug', $targetSlug);
            });
        }
        if (! empty($validated['dataset_classification'])) {
            $cls = strtoupper(trim((string) $validated['dataset_classification']));
            $query->whereHas('versions', static function ($vq) use ($cls): void {
                $vq->where('metadata->provenance->dataset_classification', $cls)
                    ->orWhere('metadata->dataset_contract->dataset_classification', $cls);
            });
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
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'source' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_organization' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_verified' => ['sometimes', 'boolean'],
            'period_year' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:32767'],
            'period_start' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'period_end' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'region_scope' => ['sometimes', 'nullable', 'string', 'max:255'],
            'geographic_level' => ['sometimes', 'nullable', 'string', 'in:province,regency,district,village'],
            'region_code_scheme' => ['sometimes', 'nullable', 'string', 'in:bps,kemendagri,mixed'],
            'license_basis' => ['sometimes', 'nullable', 'string', 'max:255'],
            'missing_value_policy' => ['sometimes', 'nullable', 'string', 'max:150'],
            'source_catalog_key' => ['sometimes', 'nullable', 'string', 'max:120'],
            'source_agency' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_dataset_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'source_publication_date' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_accessed_at' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_license' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_document_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'data_owner' => ['sometimes', 'nullable', 'string', 'max:255'],
            'geographic_coverage' => ['sometimes', 'nullable', 'string', 'max:255'],
            'administrative_level' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reference_period' => ['sometimes', 'nullable', 'string', 'max:120'],
            'indicator_definitions' => ['sometimes', 'nullable', 'array'],
            'acquisition_method' => ['sometimes', 'nullable', 'string', 'max:80'],
            'dataset_classification' => ['sometimes', 'nullable', 'string', 'in:OFFICIAL,PUBLIC_SECONDARY,INTERNAL_AGGREGATE,TEST_FIXTURE,SIMULATED'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'file' => [
                'required',
                'file',
                'max:'.(int) ceil(config('datasets.max_upload_bytes', 20971520) / 1024),
            ],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        ['extension' => $extension, 'checksum' => $checksum, 'real_path' => $realPath] = $this->validateUploadedFilePayload($file);

        $idempotencyKey = $this->normalizeIdempotencyKey($request);
        $sourceText = $validated['source']
            ?? $validated['source_agency']
            ?? $validated['source_organization']
            ?? null;
        $uploadFingerprint = hash('sha256', json_encode([
            'category' => $validated['category'],
            'title' => trim((string) $validated['title']),
            'target_slug' => $validated['target_slug'] ?? null,
            'source' => $sourceText,
            'period_year' => $validated['period_year'] ?? null,
            'checksum' => $checksum,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        if ($idempotencyKey !== null) {
            $priorAudit = AuditLog::query()
                ->where('actor_id', $request->user()?->id)
                ->where('action', 'dataset.upload')
                ->where('changes->idempotency_key', $idempotencyKey)
                ->latest('id')
                ->first();
            if ($priorAudit) {
                $priorFingerprint = (string) ($priorAudit->changes['idempotency_fingerprint'] ?? '');
                if ($priorFingerprint !== '' && ! hash_equals($priorFingerprint, $uploadFingerprint)) {
                    return response()->json([
                        'status' => 'error',
                        'code' => 'IDEMPOTENCY_KEY_CONFLICT',
                        'message' => 'Idempotency-Key sudah pernah digunakan untuk payload dataset yang berbeda.',
                        'data' => null,
                    ], 409);
                }

                $existingDataset = Dataset::query()->with('versions')->find($priorAudit->auditable_id);
                $existingVersion = isset($priorAudit->changes['dataset_version_id'])
                    ? DatasetVersion::query()->find($priorAudit->changes['dataset_version_id'])
                    : $existingDataset?->versions()->latest('id')->first();
                if ($existingDataset && $existingVersion) {
                    return response()->json([
                        'status' => 'success',
                        'idempotent_replay' => true,
                        'message' => 'Upload identik diproses secara idempoten tanpa menduplikasi dataset.',
                        'data' => [
                            'dataset' => $existingDataset,
                            'version' => $existingVersion,
                        ],
                    ], 200);
                }
            }
        }

        if ($idempotencyKey === null) {
            $identicalExisting = Dataset::query()
                ->with('versions')
                ->where('category', $validated['category'])
                ->where('title', $validated['title'])
                ->where('checksum', $checksum)
                ->first();
            if ($identicalExisting) {
                $identicalVersion = $identicalExisting->versions()
                    ->where('checksum', $checksum)
                    ->latest('id')
                    ->first();
                if ($identicalVersion) {
                    return response()->json([
                        'status' => 'success',
                        'idempotent_replay' => true,
                        'message' => 'Dataset dan checksum identik sudah terdaftar; mengembalikan versi aktif secara idempoten.',
                        'data' => [
                            'dataset' => $identicalExisting,
                            'version' => $identicalVersion,
                        ],
                    ], 200);
                }
            }
        }

        if (Dataset::query()->where('checksum', $checksum)->exists()) {
            throw ValidationException::withMessages([
                'file' => ['Dataset dengan isi dan checksum yang sama sudah pernah diunggah. Gunakan upload versi baru pada dataset terkait bila berkas diperbarui.'],
            ]);
        }

        $storedName = Str::uuid()->toString().'.'.$extension;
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
        $targetSlug = $validated['target_slug'] ?? $this->registry->defaultTargetForSector($validated['category']);
        $target = $sector && $targetSlug
            ? MlTarget::query()
                ->where('sector_id', $sector->id)
                ->where('slug', $targetSlug)
                ->first()
            : null;

        if (! empty($validated['target_slug']) && ! $target) {
            Storage::disk('local')->delete($storedPath);
            throw ValidationException::withMessages([
                'target_slug' => ['Target ML tidak ditemukan pada sektor yang dipilih.'],
            ]);
        }

        $sourceText = $validated['source']
            ?? $validated['source_agency']
            ?? $validated['source_organization']
            ?? null;
        $mergedMetadata = $validated['metadata'] ?? [];
        if (! empty($validated['description'])) {
            $mergedMetadata['description'] = $validated['description'];
        }
        if ($targetSlug) {
            $mergedMetadata['target_slug'] = $targetSlug;
        }
        if (! empty($validated['source_catalog_key'])) {
            $mergedMetadata['source_catalog_key'] = $validated['source_catalog_key'];
        }
        $mergedMetadata = $mergedMetadata !== [] ? $mergedMetadata : null;

        if (! empty($validated['dataset_classification'])) {
            try {
                $probeDataset = new Dataset([
                    'title' => $validated['title'],
                    'source' => $sourceText,
                    'region_scope' => $validated['region_scope'] ?? null,
                    'period_year' => $validated['period_year'] ?? null,
                    'metadata' => $mergedMetadata ?? [],
                ]);
                $probeVersion = new DatasetVersion([
                    'original_name' => $file->getClientOriginalName(),
                    'format' => strtolower($extension),
                    'checksum' => $checksum,
                    'metadata' => [],
                ]);
                $this->governance()->assertClassificationTransitionAllowed(
                    $probeDataset,
                    $probeVersion,
                    $validated['dataset_classification'],
                    $validated,
                );
            } catch (GovernanceException $exception) {
                Storage::disk('local')->delete($storedPath);

                return response()->json([
                    'status' => 'error',
                    'code' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                    'data' => $exception->extra,
                ], 422);
            }
        }

        try {
            DB::transaction(function () use (
                &$dataset,
                &$version,
                $validated,
                $sourceText,
                $file,
                $checksum,
                $extension,
                $storedPath,
                $request,
                $sector,
                $target,
                $mergedMetadata,
            ): void {
                $dataset = Dataset::query()->firstOrCreate(
                    [
                        'category' => $validated['category'],
                        'title' => $validated['title'],
                        'source' => $sourceText,
                        'period_year' => $validated['period_year'] ?? null,
                    ],
                    [
                        'uploaded_by' => $request->user()?->id,
                        'region_scope' => $validated['region_scope'] ?? null,
                        'status' => 'draft',
                        'original_name' => basename((string) $file->getClientOriginalName()),
                        'format' => strtoupper($extension),
                        'disk' => 'private',
                        'stored_path' => $storedPath,
                        'size_bytes' => $file->getSize() ?: 0,
                        'checksum' => $checksum,
                        'metadata' => $mergedMetadata,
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
                    throw ValidationException::withMessages([
                        'file' => ['Versi dataset dengan checksum yang sama sudah ada.'],
                    ]);
                }

                $version = DatasetVersion::query()->create([
                    'dataset_id' => $dataset->id,
                    'version_number' => $versionNumber,
                    'original_name' => basename((string) $file->getClientOriginalName()),
                    'format' => strtolower($extension),
                    'disk' => 'private',
                    'stored_path' => $storedPath,
                    'size_bytes' => $file->getSize() ?: 0,
                    'checksum' => $checksum,
                    'status' => 'uploaded',
                    'metadata' => $mergedMetadata,
                    'sector_id' => $sector?->id,
                    'target_id' => $target?->id,
                    'task_type' => $target?->task_type,
                ]);

                $contract = $this->governance()->buildContract($dataset, $version, [
                    'source_catalog_key' => $validated['source_catalog_key'] ?? null,
                    'source_organization' => $sourceText,
                    'source_agency' => $validated['source_agency'] ?? $sourceText,
                    'source_dataset_name' => $validated['source_dataset_name'] ?? $validated['title'],
                    'source_url' => $validated['source_url'] ?? null,
                    'source_publication_date' => $validated['source_publication_date'] ?? null,
                    'source_accessed_at' => $validated['source_accessed_at'] ?? now()->toIso8601String(),
                    'source_license' => $validated['source_license'] ?? ($validated['license_basis'] ?? null),
                    'source_document_reference' => $validated['source_document_reference'] ?? ($validated['source_reference'] ?? null),
                    'source_reference' => $validated['source_reference'] ?? ($validated['source_document_reference'] ?? null),
                    'source_verified' => array_key_exists('source_verified', $validated)
                        ? (bool) $validated['source_verified']
                        : ($sourceText !== null && trim($sourceText) !== ''),
                    'data_owner' => $validated['data_owner'] ?? null,
                    'geographic_coverage' => $validated['geographic_coverage'] ?? ($validated['region_scope'] ?? null),
                    'administrative_level' => $validated['administrative_level'] ?? ($validated['geographic_level'] ?? null),
                    'reference_period' => $validated['reference_period'] ?? null,
                    'indicator_definitions' => $validated['indicator_definitions'] ?? null,
                    'acquisition_method' => $validated['acquisition_method'] ?? null,
                    'dataset_classification' => $validated['dataset_classification'] ?? null,
                    'period_start' => $validated['period_start'] ?? ($validated['period_year'] ?? null),
                    'period_end' => $validated['period_end'] ?? ($validated['period_year'] ?? null),
                    'geographic_level' => $validated['geographic_level'] ?? null,
                    'region_code_scheme' => $validated['region_code_scheme'] ?? null,
                    'license_basis' => $validated['license_basis'] ?? ($validated['source_license'] ?? null),
                    'missing_value_policy' => $validated['missing_value_policy'] ?? null,
                    'approval_status' => DatasetGovernanceService::STATUS_UPLOADED,
                ]);
                $vMeta = is_array($version->metadata) ? $version->metadata : [];
                $vMeta['dataset_contract'] = $contract;
                $vMeta['provenance'] = $contract['provenance'] ?? null;
                $vMeta['governance_status'] = DatasetGovernanceService::STATUS_UPLOADED;
                $version->update(['metadata' => $vMeta]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('local')->delete($storedPath);

            throw ValidationException::withMessages([
                'file' => ['Dataset dengan isi dan checksum yang sama sudah aktif.'],
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($storedPath);
            throw $exception;
        }

        $auditChanges = [
            'dataset_version_id' => $version->id,
            'version_number' => $version->version_number,
            'checksum' => $checksum,
        ];
        if ($idempotencyKey !== null) {
            $auditChanges['idempotency_key'] = $idempotencyKey;
            $auditChanges['idempotency_fingerprint'] = $uploadFingerprint;
        }

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.upload',
            'auditable_type' => Dataset::class,
            'auditable_id' => $dataset->id,
            'changes' => $auditChanges,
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

    public function uploadVersion(Dataset $dataset, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'source_organization' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_verified' => ['sometimes', 'boolean'],
            'region_code_scheme' => ['sometimes', 'nullable', 'string', 'in:bps,kemendagri,mixed'],
            'license_basis' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_catalog_key' => ['sometimes', 'nullable', 'string', 'max:120'],
            'source_agency' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_dataset_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'source_publication_date' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_accessed_at' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_license' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_document_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'data_owner' => ['sometimes', 'nullable', 'string', 'max:255'],
            'geographic_coverage' => ['sometimes', 'nullable', 'string', 'max:255'],
            'administrative_level' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reference_period' => ['sometimes', 'nullable', 'string', 'max:120'],
            'acquisition_method' => ['sometimes', 'nullable', 'string', 'max:80'],
            'dataset_classification' => ['sometimes', 'nullable', 'string', 'in:OFFICIAL,PUBLIC_SECONDARY,INTERNAL_AGGREGATE,TEST_FIXTURE,SIMULATED'],
            'file' => [
                'required',
                'file',
                'max:'.(int) ceil(config('datasets.max_upload_bytes', 20971520) / 1024),
            ],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        ['extension' => $extension, 'checksum' => $checksum] = $this->validateUploadedFilePayload($file);

        $idempotencyKey = $this->normalizeIdempotencyKey($request);
        $versionFingerprint = hash('sha256', json_encode([
            'dataset_id' => $dataset->id,
            'target_slug' => $validated['target_slug'] ?? null,
            'checksum' => $checksum,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        if ($idempotencyKey !== null) {
            $priorAudit = AuditLog::query()
                ->where('actor_id', $request->user()?->id)
                ->where('action', 'dataset.version_upload')
                ->where('changes->idempotency_key', $idempotencyKey)
                ->latest('id')
                ->first();
            if ($priorAudit) {
                $priorFingerprint = (string) ($priorAudit->changes['idempotency_fingerprint'] ?? '');
                if ($priorFingerprint !== '' && ! hash_equals($priorFingerprint, $versionFingerprint)) {
                    return response()->json([
                        'status' => 'error',
                        'code' => 'IDEMPOTENCY_KEY_CONFLICT',
                        'message' => 'Idempotency-Key sudah digunakan untuk payload versi dataset yang berbeda.',
                        'data' => null,
                    ], 409);
                }

                $existingVersion = DatasetVersion::query()->find($priorAudit->auditable_id);
                if ($existingVersion) {
                    return response()->json([
                        'status' => 'success',
                        'idempotent_replay' => true,
                        'message' => "Versi v{$existingVersion->version_number} diproses secara idempoten.",
                        'data' => [
                            'dataset' => $dataset->fresh('versions'),
                            'version' => $existingVersion,
                        ],
                    ], 200);
                }
            }
        }

        if (
            Dataset::query()->where('checksum', $checksum)->exists()
            || DatasetVersion::query()->where('checksum', $checksum)->exists()
        ) {
            throw ValidationException::withMessages([
                'file' => ['Versi dataset dengan isi dan checksum yang sama sudah terdaftar di sistem.'],
            ]);
        }

        $sector = MlSector::query()->where('slug', $dataset->category)->first();
        $targetSlug = $validated['target_slug']
            ?? ($dataset->metadata['target_slug'] ?? null)
            ?? $this->registry->defaultTargetForSector($dataset->category);
        $target = $sector && $targetSlug
            ? MlTarget::query()->where('sector_id', $sector->id)->where('slug', $targetSlug)->first()
            : null;

        if (! empty($validated['target_slug']) && ! $target) {
            throw ValidationException::withMessages([
                'target_slug' => ['Target ML tidak ditemukan pada sektor dataset ini.'],
            ]);
        }

        if (! empty($validated['dataset_classification'])) {
            try {
                $probeVersion = new DatasetVersion([
                    'original_name' => basename((string) $file->getClientOriginalName()),
                    'format' => strtolower($extension),
                    'checksum' => $checksum,
                    'metadata' => [],
                ]);
                $this->governance()->assertClassificationTransitionAllowed(
                    $dataset,
                    $probeVersion,
                    $validated['dataset_classification'],
                    $validated,
                );
            } catch (GovernanceException $exception) {
                return response()->json([
                    'status' => 'error',
                    'code' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                    'data' => $exception->extra,
                ], 422);
            }
        }

        $storedName = Str::uuid()->toString().'.'.$extension;
        $storedPath = "datasets/{$dataset->category}/{$storedName}";
        $stored = Storage::disk('local')->putFileAs("datasets/{$dataset->category}", $file, $storedName);
        if (! $stored) {
            throw new RuntimeException('Berkas versi dataset gagal disimpan.');
        }

        $version = null;
        try {
            DB::transaction(function () use ($dataset, &$version, $validated, $file, $extension, $storedPath, $checksum, $sector, $target, $targetSlug): void {
                $nextVersion = ((int) DatasetVersion::query()->where('dataset_id', $dataset->id)->max('version_number')) + 1;
                $mergedMetadata = is_array($dataset->metadata) ? $dataset->metadata : [];
                if (! empty($validated['description'])) {
                    $mergedMetadata['description'] = $validated['description'];
                }
                if ($targetSlug) {
                    $mergedMetadata['target_slug'] = $targetSlug;
                }

                $version = DatasetVersion::query()->create([
                    'dataset_id' => $dataset->id,
                    'version_number' => $nextVersion,
                    'original_name' => basename((string) $file->getClientOriginalName()),
                    'format' => strtolower($extension),
                    'disk' => 'private',
                    'stored_path' => $storedPath,
                    'size_bytes' => $file->getSize() ?: 0,
                    'checksum' => $checksum,
                    'status' => 'uploaded',
                    'metadata' => $mergedMetadata,
                    'sector_id' => $sector?->id ?? $dataset->sector_id,
                    'target_id' => $target?->id ?? $dataset->target_id,
                    'task_type' => $target?->task_type ?? $dataset->task_type,
                ]);

                $previousVersion = DatasetVersion::query()
                    ->where('dataset_id', $dataset->id)
                    ->where('id', '!=', $version->id)
                    ->latest('version_number')
                    ->first();
                $prevProv = is_array($previousVersion?->metadata['provenance'] ?? null)
                    ? $previousVersion->metadata['provenance']
                    : [];

                $sourceOrg = trim((string) (
                    $validated['source_agency']
                    ?? $validated['source_organization']
                    ?? $prevProv['source_agency']
                    ?? $dataset->source
                    ?? ''
                ));
                $contractInput = array_merge($prevProv, array_filter([
                    'source_catalog_key' => $validated['source_catalog_key'] ?? null,
                    'source_organization' => $sourceOrg !== '' ? $sourceOrg : null,
                    'source_agency' => $validated['source_agency'] ?? ($sourceOrg !== '' ? $sourceOrg : null),
                    'source_dataset_name' => $validated['source_dataset_name'] ?? null,
                    'source_url' => $validated['source_url'] ?? null,
                    'source_publication_date' => $validated['source_publication_date'] ?? null,
                    'source_accessed_at' => $validated['source_accessed_at'] ?? now()->toIso8601String(),
                    'source_license' => $validated['source_license'] ?? ($validated['license_basis'] ?? null),
                    'source_document_reference' => $validated['source_document_reference'] ?? ($validated['source_reference'] ?? null),
                    'source_reference' => $validated['source_reference'] ?? ($validated['source_document_reference'] ?? null),
                    'source_verified' => array_key_exists('source_verified', $validated)
                        ? (bool) $validated['source_verified']
                        : ($sourceOrg !== ''),
                    'region_code_scheme' => $validated['region_code_scheme'] ?? null,
                    'license_basis' => $validated['license_basis'] ?? ($validated['source_license'] ?? null),
                    'data_owner' => $validated['data_owner'] ?? null,
                    'geographic_coverage' => $validated['geographic_coverage'] ?? null,
                    'administrative_level' => $validated['administrative_level'] ?? null,
                    'reference_period' => $validated['reference_period'] ?? null,
                    'acquisition_method' => $validated['acquisition_method'] ?? null,
                    'dataset_classification' => $validated['dataset_classification'] ?? null,
                    'approval_status' => DatasetGovernanceService::STATUS_UPLOADED,
                ], static fn ($v) => $v !== null));

                $contract = $this->governance()->buildContract($dataset, $version, $contractInput);
                $vMeta = is_array($version->metadata) ? $version->metadata : [];
                $vMeta['dataset_contract'] = $contract;
                $vMeta['provenance'] = $contract['provenance'] ?? null;
                $vMeta['governance_status'] = DatasetGovernanceService::STATUS_UPLOADED;
                $version->update(['metadata' => $vMeta]);
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($storedPath);
            throw $exception;
        }

        $versionAuditChanges = [
            'dataset_id' => $dataset->id,
            'version_number' => $version->version_number,
            'checksum' => $checksum,
            'format' => $extension,
        ];
        if ($idempotencyKey !== null) {
            $versionAuditChanges['idempotency_key'] = $idempotencyKey;
            $versionAuditChanges['idempotency_fingerprint'] = $versionFingerprint;
        }

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.version_upload',
            'auditable_type' => DatasetVersion::class,
            'auditable_id' => $version->id,
            'changes' => $versionAuditChanges,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Versi baru v{$version->version_number} berhasil ditambahkan tanpa menimpa versi sebelumnya.",
            'data' => [
                'dataset' => $dataset->fresh('versions'),
                'version' => $version->fresh(),
            ],
        ], 201);
    }

    public function show(Dataset $dataset): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Detail dataset berhasil diambil.',
            'data' => $dataset->load([
                'uploader:id,name,role',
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
            throw ValidationException::withMessages([
                'file' => [$exception->getMessage()],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Preview dataset berhasil diambil.',
            'data' => $preview,
        ]);
    }

    public function profile(DatasetVersion $version): JsonResponse
    {
        try {
            $profile = $this->validationService->profile($version);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'file' => [$exception->getMessage()],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Profil statistik dataset berhasil dihitung.',
            'data' => $profile,
        ]);
    }

    public function preprocess(DatasetVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
            'parameters' => ['sometimes', 'nullable', 'array'],
        ]);

        try {
            $report = $this->validationService->preprocess(
                $version,
                $validated['target_slug'] ?? null,
                $validated['parameters'] ?? [],
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => 'PREPROCESSING_BLOCKED',
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        $meta = is_array($version->metadata) ? $version->metadata : [];
        $meta['preprocessing_report'] = $report;
        $version->update(['metadata' => $meta]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.preprocess',
            'auditable_type' => DatasetVersion::class,
            'auditable_id' => $version->id,
            'changes' => [
                'dataset_id' => $version->dataset_id,
                'target_slug' => $report['target_slug'],
                'rows_ready' => $report['rows_ready'],
                'selected_features' => $report['selected_features'],
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Preprocessing deterministik dataset selesai dan tersimpan untuk verifikasi pra-training.',
            'data' => $report,
        ]);
    }

    public function validate(DatasetVersion $version, Request $request): JsonResponse
    {
        try {
            $result = $this->validationService->validate($version);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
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

        $versionMeta = is_array($version->metadata) ? $version->metadata : [];
        $versionMeta['column_schema'] = $result['column_schema'] ?? [];
        $versionMeta['quality_summary'] = $result['quality_summary'] ?? [];
        $versionMeta['data_quality_report'] = $result['data_quality_report'] ?? [];

        $newVersionStatus = $result['status'] === 'passed'
            ? 'validated'
            : 'needs_review';
        $version->status = $newVersionStatus;

        $govStatus = DatasetGovernanceService::mapLifecycleStatus($newVersionStatus, $result['status']);
        $contract = $this->governance()->buildContract(
            $version->dataset,
            $version,
            ['approval_status' => $govStatus],
            $result,
        );
        $versionMeta['dataset_contract'] = $contract;
        $versionMeta['provenance'] = $contract['provenance'] ?? null;
        $versionMeta['governance_status'] = $govStatus;

        $version->update([
            'row_count' => $result['checked_rows'],
            'status' => $newVersionStatus,
            'metadata' => $versionMeta,
        ]);

        $version->dataset->update([
            'status' => $newVersionStatus,
        ]);

        $catalogKey = $versionMeta['source_catalog_key']
            ?? ($contract['provenance']['source_catalog_key'] ?? null);
        if (
            $result['status'] === 'passed'
            && is_string($catalogKey)
            && $catalogKey !== ''
            && Schema::hasTable('official_data_sources')
        ) {
            OfficialDataSource::query()
                ->where('source_key', $catalogKey)
                ->update([
                    'verification_status' => OfficialDataSourceCatalogService::STATUS_DATA_VALIDATED,
                    'verified_at' => now(),
                ]);
        }

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.validate',
            'auditable_type' => DatasetVersion::class,
            'auditable_id' => $version->id,
            'changes' => [
                'status' => $result['status'],
                'governance_status' => $govStatus,
                'checked_rows' => $result['checked_rows'],
                'valid_rows' => $result['valid_rows'],
                'invalid_rows' => $result['invalid_rows'],
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $validation->setAttribute('data_quality_report', $result['data_quality_report'] ?? []);
        $validation->setAttribute('governance_status', $govStatus);
        $validation->setAttribute('warnings', $result['warnings'] ?? []);

        return response()->json([
            'status' => 'success',
            'message' => 'Validasi dataset selesai.',
            'data' => $validation,
        ]);
    }

    public function validation(DatasetVersion $version): JsonResponse
    {
        $latest = $version->validations()->latest()->first();
        if ($latest) {
            $meta = is_array($version->metadata) ? $version->metadata : [];
            $latest->setAttribute('data_quality_report', $meta['data_quality_report'] ?? null);
            $latest->setAttribute(
                'governance_status',
                $meta['governance_status'] ?? DatasetGovernanceService::mapLifecycleStatus((string) $version->status, $latest->status),
            );
            $latest->setAttribute('warnings', $meta['quality_summary']['warnings'] ?? []);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Hasil validasi terbaru berhasil diambil.',
            'data' => $latest,
        ]);
    }

    public function approve(DatasetVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_organization' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_agency' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_dataset_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'source_publication_date' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_accessed_at' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_license' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_document_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_verified' => ['sometimes', 'boolean'],
            'license_basis' => ['sometimes', 'nullable', 'string', 'max:255'],
            'data_owner' => ['sometimes', 'nullable', 'string', 'max:255'],
            'geographic_coverage' => ['sometimes', 'nullable', 'string', 'max:255'],
            'administrative_level' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reference_period' => ['sometimes', 'nullable', 'string', 'max:120'],
            'acquisition_method' => ['sometimes', 'nullable', 'string', 'max:80'],
            'dataset_classification' => ['sometimes', 'nullable', 'string', 'in:OFFICIAL,PUBLIC_SECONDARY,INTERNAL_AGGREGATE,TEST_FIXTURE,SIMULATED'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $version->loadMissing(['dataset', 'validations']);
        $latestValidation = $version->validations->sortByDesc('id')->first();

        if (! $latestValidation || $latestValidation->status !== 'passed') {
            return response()->json([
                'status' => 'error',
                'code' => 'DATASET_NOT_VALIDATED',
                'message' => 'Dataset versi ini belum lolos validasi dan tidak dapat disetujui.',
                'data' => null,
            ], 422);
        }

        $meta = is_array($version->metadata) ? $version->metadata : [];
        $piiDetected = (bool) ($meta['data_quality_report']['pii_detection']['detected'] ?? false);
        if ($piiDetected) {
            return response()->json([
                'status' => 'error',
                'code' => 'PII_NOT_ALLOWED',
                'message' => 'Dataset mengandung PII dan tidak dapat disetujui untuk training ML.',
                'data' => null,
            ], 422);
        }

        $existingContract = is_array($meta['dataset_contract'] ?? null) ? $meta['dataset_contract'] : [];
        $providedSource = trim((string) ($validated['source_organization'] ?? ''));
        $sourceOrg = $providedSource !== ''
            ? $providedSource
            : trim((string) ($existingContract['source_organization'] ?? $version->dataset->source ?? ''));
        $explicitVerified = array_key_exists('source_verified', $validated)
            ? (bool) $validated['source_verified']
            : null;
        $sourceVerified = $sourceOrg !== ''
            && ($explicitVerified ?? ($providedSource !== '' || ($existingContract['source_verified'] ?? true) !== false));

        if (! empty($validated['dataset_classification'])) {
            try {
                $this->governance()->assertClassificationTransitionAllowed(
                    $version->dataset,
                    $version,
                    $validated['dataset_classification'],
                    $validated,
                );
            } catch (GovernanceException $exception) {
                return response()->json([
                    'status' => 'error',
                    'code' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                    'data' => $exception->extra,
                ], 422);
            }
        }

        if (! $sourceVerified) {
            return response()->json([
                'status' => 'error',
                'code' => 'SOURCE_UNVERIFIED',
                'message' => 'Dataset tanpa sumber instansi yang jelas dan terverifikasi tidak dapat disetujui untuk training produksi.',
                'data' => null,
            ], 422);
        }

        DB::transaction(function () use ($version, $request, $validated, $sourceOrg, $meta): void {
            $previousVersions = DatasetVersion::query()
                ->where('dataset_id', $version->dataset_id)
                ->where('id', '!=', $version->id)
                ->where('status', 'approved')
                ->get();

            foreach ($previousVersions as $prev) {
                $prevMeta = is_array($prev->metadata) ? $prev->metadata : [];
                $prevMeta['governance_status'] = DatasetGovernanceService::STATUS_SUPERSEDED;
                if (is_array($prevMeta['dataset_contract'] ?? null)) {
                    $prevMeta['dataset_contract']['approval_status'] = DatasetGovernanceService::STATUS_SUPERSEDED;
                }
                $prev->update([
                    'status' => 'superseded',
                    'metadata' => $prevMeta,
                ]);
            }

            if ($version->dataset->source === null || trim((string) $version->dataset->source) === '') {
                $version->dataset->source = $sourceOrg;
            }
            $version->dataset->status = 'approved';
            $version->dataset->save();

            $version->status = 'approved';
            $updatedContract = $this->governance()->buildContract(
                $version->dataset,
                $version,
                array_filter([
                    'source_organization' => $sourceOrg,
                    'source_agency' => $validated['source_agency'] ?? $sourceOrg,
                    'source_dataset_name' => $validated['source_dataset_name'] ?? null,
                    'source_url' => $validated['source_url'] ?? null,
                    'source_publication_date' => $validated['source_publication_date'] ?? null,
                    'source_accessed_at' => $validated['source_accessed_at'] ?? null,
                    'source_license' => $validated['source_license'] ?? ($validated['license_basis'] ?? null),
                    'source_document_reference' => $validated['source_document_reference'] ?? ($validated['source_reference'] ?? null),
                    'source_reference' => $validated['source_reference'] ?? ($validated['source_document_reference'] ?? null),
                    'source_verified' => true,
                    'license_basis' => $validated['license_basis'] ?? ($validated['source_license'] ?? null),
                    'data_owner' => $validated['data_owner'] ?? null,
                    'geographic_coverage' => $validated['geographic_coverage'] ?? null,
                    'administrative_level' => $validated['administrative_level'] ?? null,
                    'reference_period' => $validated['reference_period'] ?? null,
                    'acquisition_method' => $validated['acquisition_method'] ?? null,
                    'dataset_classification' => $validated['dataset_classification'] ?? null,
                    'approval_status' => DatasetGovernanceService::STATUS_APPROVED,
                ], static fn ($v) => $v !== null),
            );
            $meta['dataset_contract'] = $updatedContract;
            $meta['provenance'] = $updatedContract['provenance'] ?? null;
            $meta['governance_status'] = DatasetGovernanceService::STATUS_APPROVED;
            $meta['approved_by'] = $request->user()?->id;
            $meta['approved_at'] = now()->toIso8601String();
            if (! empty($validated['notes'])) {
                $meta['approval_notes'] = $validated['notes'];
            }
            $version->update([
                'status' => 'approved',
                'metadata' => $meta,
            ]);
        });

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.approve',
            'auditable_type' => DatasetVersion::class,
            'auditable_id' => $version->id,
            'changes' => [
                'dataset_id' => $version->dataset_id,
                'version_number' => $version->version_number,
                'governance_status' => DatasetGovernanceService::STATUS_APPROVED,
                'source_organization' => $sourceOrg,
                'checksum' => $version->checksum,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Dataset versi ini disetujui dan siap digunakan untuk training ML.',
            'data' => $version->fresh(['dataset', 'validations']),
        ]);
    }

    public function updateProvenance(DatasetVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_catalog_key' => ['sometimes', 'nullable', 'string', 'max:120'],
            'source_agency' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_dataset_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'source_publication_date' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_accessed_at' => ['sometimes', 'nullable', 'string', 'max:60'],
            'source_license' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_document_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'data_owner' => ['sometimes', 'nullable', 'string', 'max:255'],
            'geographic_coverage' => ['sometimes', 'nullable', 'string', 'max:255'],
            'administrative_level' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reference_period' => ['sometimes', 'nullable', 'string', 'max:120'],
            'indicator_definitions' => ['sometimes', 'nullable', 'array'],
            'acquisition_method' => ['sometimes', 'nullable', 'string', 'max:80'],
            'verification_status' => ['sometimes', 'nullable', 'string', 'max:60'],
            'dataset_classification' => ['sometimes', 'nullable', 'string', 'in:OFFICIAL,PUBLIC_SECONDARY,INTERNAL_AGGREGATE,TEST_FIXTURE,SIMULATED'],
        ]);

        $version->loadMissing(['dataset', 'validations']);

        try {
            $this->governance()->assertClassificationTransitionAllowed(
                $version->dataset,
                $version,
                $validated['dataset_classification'] ?? null,
                $validated,
            );
        } catch (GovernanceException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'data' => $exception->extra,
            ], 422);
        }

        $meta = is_array($version->metadata) ? $version->metadata : [];
        $contract = $this->governance()->buildContract(
            $version->dataset,
            $version,
            array_filter($validated, static fn ($v) => $v !== null),
        );
        $meta['dataset_contract'] = $contract;
        $meta['provenance'] = $contract['provenance'] ?? null;
        if (! empty($validated['source_catalog_key'])) {
            $meta['source_catalog_key'] = $validated['source_catalog_key'];
        }
        $version->update(['metadata' => $meta]);

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.provenance_updated',
            'auditable_type' => DatasetVersion::class,
            'auditable_id' => $version->id,
            'changes' => [
                'dataset_id' => $version->dataset_id,
                'version_id' => $version->id,
                'dataset_classification' => $contract['provenance']['dataset_classification'] ?? null,
                'verification_status' => $contract['provenance']['verification_status'] ?? null,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Metadata provenance dataset berhasil diperbarui.',
            'data' => $version->fresh(['dataset', 'validations']),
        ]);
    }

    public function reject(DatasetVersion $version, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $meta = is_array($version->metadata) ? $version->metadata : [];
        if (is_array($meta['dataset_contract'] ?? null)) {
            $meta['dataset_contract']['approval_status'] = DatasetGovernanceService::STATUS_REJECTED;
        }
        $meta['governance_status'] = DatasetGovernanceService::STATUS_REJECTED;
        $meta['rejection_reason'] = $validated['reason'];
        $meta['rejected_by'] = $request->user()?->id;
        $meta['rejected_at'] = now()->toIso8601String();

        $version->update([
            'status' => 'rejected',
            'metadata' => $meta,
        ]);

        $latestVersionId = DatasetVersion::query()
            ->where('dataset_id', $version->dataset_id)
            ->max('id');
        if ((int) $latestVersionId === (int) $version->id) {
            $version->dataset->update(['status' => 'rejected']);
        }

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => 'dataset.reject',
            'auditable_type' => DatasetVersion::class,
            'auditable_id' => $version->id,
            'changes' => [
                'dataset_id' => $version->dataset_id,
                'governance_status' => DatasetGovernanceService::STATUS_REJECTED,
                'reason' => $validated['reason'],
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Dataset versi ini ditolak dan diblokir dari training ML.',
            'data' => $version->fresh(['dataset', 'validations']),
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
        $imports = DatasetImport::query()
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

    /**
     * Enforce strict extension, server-side MIME/magic-byte signature, and structure validation on upload.
     *
     * @return array{extension: string, checksum: string, real_path: string}
     */
    private function validateUploadedFilePayload(UploadedFile $file): array
    {
        $originalName = (string) $file->getClientOriginalName();
        if (
            str_contains($originalName, "\0")
            || str_contains($originalName, '..')
            || str_contains($originalName, '/')
            || str_contains($originalName, '\\')
        ) {
            throw ValidationException::withMessages([
                'file' => ['Nama berkas mengandung karakter path yang tidak diizinkan.'],
            ]);
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        $allowedExtensions = config('datasets.allowed_extensions', []);
        $allowedMimeTypes = config('datasets.allowed_mime_types', []);
        $clientMime = strtolower((string) $file->getClientMimeType());

        if (! in_array($extension, $allowedExtensions, true)) {
            throw ValidationException::withMessages([
                'file' => ['Format file harus CSV, XLSX, JSON, atau GeoJSON.'],
            ]);
        }

        if (! in_array($clientMime, $allowedMimeTypes, true)) {
            throw ValidationException::withMessages([
                'file' => ['Tipe MIME file tidak didukung.'],
            ]);
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '') {
            throw new RuntimeException('Berkas upload tidak dapat dibaca.');
        }

        if (($file->getSize() ?: 0) <= 0) {
            throw ValidationException::withMessages([
                'file' => ['Berkas dataset kosong dan tidak dapat diunggah.'],
            ]);
        }

        $serverMime = strtolower((string) ($file->getMimeType() ?: $clientMime));
        if (! in_array($serverMime, $allowedMimeTypes, true)) {
            throw ValidationException::withMessages([
                'file' => ["Tipe konten berkas terdeteksi ('{$serverMime}') tidak sesuai kebijakan keamanan dataset."],
            ]);
        }

        $handle = @fopen($realPath, 'rb');
        $head = $handle ? (string) fread($handle, 256) : '';
        if (is_resource($handle)) {
            fclose($handle);
        }

        $headTrimmed = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head);
        if ($extension === 'xlsx') {
            $xlsxMimeAllowed = [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/x-zip-compressed',
                'application/octet-stream',
            ];
            if (! in_array($serverMime, $xlsxMimeAllowed, true) || (! str_starts_with($head, "PK\x03\x04") && ! str_starts_with($head, "PK\x05\x06"))) {
                throw ValidationException::withMessages([
                    'file' => ['Berkas ber-ekstensi .xlsx harus berupa arsip OpenXML Excel yang valid (bukan format lain yang diganti nama).'],
                ]);
            }
            try {
                $this->xlsxHelper()->read($realPath, 5);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages([
                    'file' => [$exception->getMessage()],
                ]);
            }
        } elseif ($extension === 'csv') {
            if (
                str_contains($head, "\0")
                || preg_match('/^(<\?php|<!doctype\s+html|<html|<script|%PDF-|\x7FELF|MZ)/i', $headTrimmed) === 1
                || str_starts_with($head, "PK\x03\x04")
            ) {
                throw ValidationException::withMessages([
                    'file' => ['Isi berkas CSV terdeteksi bukan teks CSV yang aman (kemungkinan binary/HTML/script).'],
                ]);
            }
            $rawCsv = @file_get_contents($realPath);
            if (! is_string($rawCsv) || ! mb_check_encoding($rawCsv, 'UTF-8')) {
                throw ValidationException::withMessages([
                    'file' => ['Berkas CSV harus menggunakan encoding UTF-8 yang valid.'],
                ]);
            }
        } elseif (in_array($extension, ['json', 'geojson'], true)) {
            $rawJson = @file_get_contents($realPath);
            if (! is_string($rawJson)) {
                throw new RuntimeException('Berkas JSON tidak dapat dibaca.');
            }
            if (! mb_check_encoding($rawJson, 'UTF-8')) {
                throw ValidationException::withMessages([
                    'file' => ['Berkas JSON/GeoJSON harus menggunakan encoding UTF-8 yang valid.'],
                ]);
            }
            try {
                $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    throw new RuntimeException('JSON harus berupa array atau objek GeoJSON.');
                }
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'file' => ['Berkas JSON/GeoJSON tidak dapat di-decode sebagai JSON yang valid.'],
                ]);
            }
        }

        $checksum = hash_file('sha256', $realPath);
        if (! is_string($checksum)) {
            throw new RuntimeException('Checksum dataset gagal dihitung.');
        }

        return [
            'extension' => $extension,
            'checksum' => $checksum,
            'real_path' => $realPath,
        ];
    }

    private function normalizeIdempotencyKey(Request $request): ?string
    {
        $raw = trim((string) ($request->header('Idempotency-Key') ?? ''));
        if ($raw === '') {
            return null;
        }
        if (strlen($raw) > 128 || preg_match('/[\r\n\0]/', $raw) === 1) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Header Idempotency-Key tidak valid.'],
            ]);
        }

        return $raw;
    }
}
