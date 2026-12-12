<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetAcquisition;
use App\Models\DatasetVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\OfficialDataSource;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class OfficialDatasetAcquisitionService
{
    public function __construct(
        private readonly OfficialDataSourceCatalogService $catalogService,
        private readonly DatasetValidationService $validationService,
        private readonly DatasetGovernanceService $governanceService,
    ) {}

    /**
     * Safely acquire a tabular dataset from an allowlisted HTTPS source URL into an immutable Dataset & DatasetVersion.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function acquireFromAllowlistedUrl(array $input, User $actor, ?Request $request = null): array
    {
        $sourceKey = trim((string) ($input['source_key'] ?? ''));
        $source = $this->catalogService->find($sourceKey);
        if (! $source) {
            throw ValidationException::withMessages([
                'source_key' => ['Sumber data resmi tidak ditemukan dalam katalog.'],
            ]);
        }

        if (! $this->catalogService->isAllowlistedForAutoAcquisition($source)) {
            throw new GovernanceException(
                'SOURCE_REQUIRES_MANUAL_OR_NOT_ALLOWLISTED',
                'Sumber ini memerlukan akses manual atau tidak berada dalam daftar unduhan otomatis yang diizinkan.',
                422,
                ['verification_status' => $source['verification_status'] ?? null],
            );
        }

        $targetUrl = trim((string) ($input['download_url'] ?? $source['download_url'] ?? ''));
        $host = $this->assertSafeAllowlistedHttpsUrl($targetUrl);

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'GeoportalAceh-OfficialAcquisition/1.0',
                'Accept' => 'text/csv, application/csv, application/json, application/geo+json, application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
                ->withOptions([
                    'allow_redirects' => false,
                    'verify' => true,
                ])
                ->timeout(20)
                ->connectTimeout(10)
                ->get($targetUrl);
        } catch (ConnectionException $exception) {
            $this->logFailedAcquisition($sourceKey, $source, $targetUrl, $host, $actor, $exception->getMessage());
            throw new RuntimeException('Koneksi akuisisi sumber resmi gagal: '.$exception->getMessage(), 502);
        }

        if ($response->status() >= 300 && $response->status() < 400) {
            $this->logFailedAcquisition($sourceKey, $source, $targetUrl, $host, $actor, 'HTTP redirect diblokir demi keamanan SSRF/allowlist.');
            throw new GovernanceException(
                'ACQUISITION_REDIRECT_BLOCKED',
                'Pengalihan URL (HTTP redirect) diblokir oleh kebijakan keamanan akuisisi resmi.',
                422,
            );
        }

        if (! $response->successful()) {
            $this->logFailedAcquisition($sourceKey, $source, $targetUrl, $host, $actor, "HTTP status {$response->status()}");
            throw new RuntimeException("Sumber resmi mengembalikan HTTP {$response->status()}.", 502);
        }

        $body = (string) $response->body();
        $maxBytes = (int) config('datasets.max_upload_bytes', 20 * 1024 * 1024);
        $sizeBytes = strlen($body);
        if ($sizeBytes <= 0) {
            $this->logFailedAcquisition($sourceKey, $source, $targetUrl, $host, $actor, 'Berkas hasil unduhan kosong.');
            throw ValidationException::withMessages([
                'download_url' => ['Berkas hasil akuisisi kosong (0 byte).'],
            ]);
        }
        if ($sizeBytes > $maxBytes) {
            $this->logFailedAcquisition($sourceKey, $source, $targetUrl, $host, $actor, "Ukuran berkas {$sizeBytes} melebihi batas {$maxBytes} byte.");
            throw ValidationException::withMessages([
                'download_url' => ['Ukuran berkas hasil akuisisi melebihi batas maksimum sistem.'],
            ]);
        }

        $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        $format = $this->resolveAndAssertSafeFormat($targetUrl, $mime, $body);
        $checksum = hash('sha256', $body);

        $rawFileName = basename((string) (parse_url($targetUrl, PHP_URL_PATH) ?: "{$sourceKey}.{$format}"));
        $safeOriginalName = $this->sanitizeFilename($rawFileName, $format);
        $sectorSlug = strtolower((string) ($input['sector'] ?? $source['sector'] ?? 'kependudukan'));
        $targetSlug = isset($input['target_slug']) && trim((string) $input['target_slug']) !== ''
            ? trim((string) $input['target_slug'])
            : ((array) ($source['target_slugs'] ?? []))[0] ?? null;

        $sector = MlSector::query()->where('slug', $sectorSlug)->first();
        $target = $targetSlug ? MlTarget::query()->where('slug', $targetSlug)->first() : null;
        $datasetTitle = trim((string) ($input['title'] ?? $source['dataset_name'] ?? $safeOriginalName));
        $periodYear = isset($input['period_year']) ? (int) $input['period_year'] : $this->extractLatestYear((string) ($source['data_period'] ?? ''));
        $existingDatasetId = isset($input['dataset_id']) ? (int) $input['dataset_id'] : null;

        $disk = 'private';
        $storedName = Str::uuid()->toString().'.'.$format;
        $storedPath = "datasets/{$sectorSlug}/{$storedName}";
        Storage::disk('local')->put($storedPath, $body);

        $profile = ['row_count' => 0, 'headers' => []];
        $columnSchema = [];
        try {
            $probeVersion = new DatasetVersion([
                'disk' => $disk,
                'stored_path' => $storedPath,
                'format' => $format,
            ]);
            $probeVersion->setRelation('dataset', new Dataset([
                'category' => $sectorSlug,
            ]));
            $preview = $this->validationService->preview($probeVersion, 1);
            $profile['row_count'] = (int) ($preview['total_rows'] ?? 0);
            $profile['headers'] = $preview['headers'] ?? [];
            $columnSchema = array_values(array_map(
                fn (array $col): array => [
                    'name' => $col['name'],
                    'type' => $col['inferred_type'] ?? 'string',
                    'missing_count' => $col['missing_count'] ?? 0,
                ],
                $preview['profile']['columns'] ?? [],
            ));
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($storedPath);
            $this->logFailedAcquisition($sourceKey, $source, $targetUrl, $host, $actor, $e->getMessage());
            throw ValidationException::withMessages([
                'download_url' => ['Isi berkas hasil akuisisi gagal diparsing sebagai dataset terstruktur: '.$e->getMessage()],
            ]);
        }

        if ($existingDatasetId === null) {
            $duplicateDataset = Dataset::query()->where('checksum', $checksum)->first();
            if ($duplicateDataset) {
                $existingDatasetId = $duplicateDataset->id;
            }
        }

        $accessedAt = now()->toIso8601String();
        $classification = DatasetGovernanceService::CLASS_OFFICIAL;
        if (! in_array($source['verification_status'] ?? '', [
            OfficialDataSourceCatalogService::STATUS_LICENSE_VERIFIED,
            OfficialDataSourceCatalogService::STATUS_DATA_ACQUIRED,
            OfficialDataSourceCatalogService::STATUS_DATA_VALIDATED,
        ], true)) {
            $classification = DatasetGovernanceService::CLASS_PUBLIC_SECONDARY;
        }

        return DB::transaction(function () use (
            $existingDatasetId,
            $source,
            $sourceKey,
            $targetUrl,
            $host,
            $mime,
            $format,
            $sizeBytes,
            $checksum,
            $safeOriginalName,
            $storedPath,
            $disk,
            $sectorSlug,
            $targetSlug,
            $sector,
            $target,
            $datasetTitle,
            $periodYear,
            $profile,
            $columnSchema,
            $accessedAt,
            $classification,
            $actor,
            $request,
        ): array {
            $dataset = $existingDatasetId ? Dataset::query()->findOrFail($existingDatasetId) : null;
            if ($dataset === null) {
                $dataset = Dataset::query()->create([
                    'uploaded_by' => $actor->id,
                    'category' => $sectorSlug,
                    'sector_id' => $sector?->id,
                    'target_id' => $target?->id,
                    'task_type' => $target?->task_type,
                    'title' => $datasetTitle,
                    'source' => (string) ($source['agency_name'] ?? 'Instansi Resmi'),
                    'period_year' => $periodYear,
                    'region_scope' => (string) ($source['geographic_coverage'] ?? 'Aceh'),
                    'status' => 'uploaded',
                    'original_name' => $safeOriginalName,
                    'format' => $format,
                    'disk' => $disk,
                    'stored_path' => $storedPath,
                    'size_bytes' => $sizeBytes,
                    'checksum' => $checksum,
                    'metadata' => [
                        'row_count' => $profile['row_count'],
                        'headers' => $profile['headers'],
                        'source_catalog_key' => $sourceKey,
                        'dataset_classification' => $classification,
                    ],
                ]);
            }

            $existingMatchingVersion = DatasetVersion::query()
                ->where('dataset_id', $dataset->id)
                ->where('checksum', $checksum)
                ->first();

            if ($existingMatchingVersion) {
                // Keep immutable history; do not overwrite existing version with identical content
                Storage::disk('local')->delete($storedPath);
                $version = $existingMatchingVersion;
            } else {
                $nextVersionNumber = ((int) DatasetVersion::query()
                    ->where('dataset_id', $dataset->id)
                    ->max('version_number')) + 1;

                $version = DatasetVersion::query()->create([
                    'dataset_id' => $dataset->id,
                    'sector_id' => $sector?->id ?? $dataset->sector_id,
                    'target_id' => $target?->id ?? $dataset->target_id,
                    'task_type' => $target?->task_type ?? $dataset->task_type,
                    'version_number' => $nextVersionNumber,
                    'original_name' => $safeOriginalName,
                    'format' => $format,
                    'disk' => $disk,
                    'stored_path' => $storedPath,
                    'size_bytes' => $sizeBytes,
                    'checksum' => $checksum,
                    'row_count' => $profile['row_count'],
                    'status' => 'uploaded',
                    'metadata' => [],
                ]);

                $contract = $this->governanceService->buildContract($dataset, $version, [
                    'target_slug' => $targetSlug,
                    'source_catalog_key' => $sourceKey,
                    'source_organization' => (string) ($source['agency_name'] ?? ''),
                    'source_agency' => (string) ($source['agency_name'] ?? ''),
                    'source_dataset_name' => (string) ($source['dataset_name'] ?? ''),
                    'source_url' => (string) ($source['official_url'] ?? ''),
                    'source_download_url' => $targetUrl,
                    'source_publication_date' => $source['publication_date'] ?? null,
                    'source_accessed_at' => $accessedAt,
                    'source_license' => (string) ($source['license_info'] ?? ''),
                    'license_basis' => (string) ($source['license_info'] ?? ''),
                    'source_document_reference' => (string) ($source['official_url'] ?? ''),
                    'source_reference' => (string) ($source['official_url'] ?? ''),
                    'data_owner' => (string) ($source['agency_name'] ?? ''),
                    'geographic_coverage' => (string) ($source['geographic_coverage'] ?? '23 Kabupaten/Kota Provinsi Aceh'),
                    'administrative_level' => (string) ($source['administrative_level'] ?? 'kabupaten_kota'),
                    'reference_period' => (string) ($source['data_period'] ?? (string) ($periodYear ?? '')),
                    'indicator_definitions' => $source['available_indicators'] ?? [],
                    'column_schema' => $columnSchema,
                    'acquisition_method' => (string) ($source['acquisition_method'] ?? 'ckan_csv_download_allowlisted'),
                    'verification_status' => 'DATA_ACQUIRED',
                    'validation_status' => 'not_validated',
                    'dataset_classification' => $classification,
                    'source_verified' => false,
                ]);

                $version->update([
                    'metadata' => [
                        'headers' => $profile['headers'],
                        'column_schema' => $columnSchema,
                        'target_slug' => $targetSlug,
                        'source_catalog_key' => $sourceKey,
                        'provenance' => $contract['provenance'],
                        'dataset_contract' => $contract,
                        'governance_status' => DatasetGovernanceService::STATUS_UPLOADED,
                    ],
                ]);
            }

            $acquisition = null;
            if (Schema::hasTable('dataset_acquisitions')) {
                $acquisition = DatasetAcquisition::query()->create([
                    'acquisition_uuid' => (string) Str::uuid(),
                    'source_key' => $sourceKey,
                    'dataset_id' => $dataset->id,
                    'dataset_version_id' => $version->id,
                    'acquired_by' => $actor->id,
                    'sector' => $sectorSlug,
                    'target_slug' => $targetSlug,
                    'acquisition_mode' => 'allowlisted_https_download',
                    'source_url' => $targetUrl,
                    'resolved_host' => $host,
                    'mime_type' => $mime,
                    'file_format' => $format,
                    'size_bytes' => $sizeBytes,
                    'file_checksum_sha256' => $checksum,
                    'dataset_classification' => $classification,
                    'status' => 'acquired',
                    'metadata' => [
                        'original_name' => $safeOriginalName,
                        'row_count' => $profile['row_count'],
                        'deduplicated_existing_version' => $existingMatchingVersion !== null,
                    ],
                    'accessed_at' => now(),
                ]);
            }

            if (Schema::hasTable('official_data_sources')) {
                OfficialDataSource::query()->updateOrCreate(
                    ['source_key' => $sourceKey],
                    [
                        'sector' => $sectorSlug,
                        'target_slugs' => (array) ($source['target_slugs'] ?? []),
                        'agency_name' => (string) ($source['agency_name'] ?? ''),
                        'dataset_name' => (string) ($source['dataset_name'] ?? ''),
                        'official_url' => (string) ($source['official_url'] ?? $targetUrl),
                        'download_url' => $source['download_url'] ?? $targetUrl,
                        'api_metadata_url' => $source['api_metadata_url'] ?? null,
                        'source_type' => (string) ($source['source_type'] ?? 'portal_open_data'),
                        'available_indicators' => (array) ($source['available_indicators'] ?? []),
                        'administrative_level' => (string) ($source['administrative_level'] ?? 'kabupaten_kota'),
                        'geographic_coverage' => (string) ($source['geographic_coverage'] ?? ''),
                        'data_period' => (string) ($source['data_period'] ?? ''),
                        'available_formats' => (array) ($source['available_formats'] ?? []),
                        'publication_date' => $source['publication_date'] ?? null,
                        'verified_at' => now(),
                        'license_info' => $source['license_info'] ?? null,
                        'acquisition_method' => (string) ($source['acquisition_method'] ?? 'ckan_csv_download_allowlisted'),
                        'verification_status' => OfficialDataSourceCatalogService::STATUS_DATA_ACQUIRED,
                        'access_limitations' => $source['access_limitations'] ?? null,
                        'provenance_notes' => $source['provenance_notes'] ?? null,
                        'metadata' => array_merge(
                            is_array($source['metadata'] ?? null) ? $source['metadata'] : [],
                            ['acquired_dataset_version_id' => $version->id]
                        ),
                        'updated_by' => $actor->id,
                    ],
                );
            }

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'action' => 'dataset.acquired_official',
                'auditable_type' => DatasetVersion::class,
                'auditable_id' => $version->id,
                'changes' => [
                    'source_key' => $sourceKey,
                    'source_url' => $targetUrl,
                    'resolved_host' => $host,
                    'dataset_id' => $dataset->id,
                    'version_id' => $version->id,
                    'checksum' => $checksum,
                    'dataset_classification' => $classification,
                ],
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
            ]);

            return [
                'dataset' => $dataset->fresh('versions'),
                'version' => $version->fresh('dataset'),
                'acquisition' => $acquisition,
                'source' => $this->catalogService->find($sourceKey),
            ];
        });
    }

    /**
     * Assert URL is strictly HTTPS, contains no userinfo/non-standard port, matches allowlisted host, and does not target private/internal IPs.
     */
    public function assertSafeAllowlistedHttpsUrl(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw ValidationException::withMessages([
                'download_url' => ['URL akuisisi resmi tidak valid.'],
            ]);
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            throw new GovernanceException(
                'ACQUISITION_HTTPS_REQUIRED',
                'Akuisisi otomatis hanya mengizinkan protokol HTTPS yang terenkripsi.',
                422,
            );
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new GovernanceException(
                'ACQUISITION_USERINFO_FORBIDDEN',
                'URL dengan kredensial userinfo tidak diizinkan.',
                422,
            );
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new GovernanceException(
                'ACQUISITION_PORT_FORBIDDEN',
                'Hanya port standar HTTPS (443) yang diizinkan untuk akuisisi resmi.',
                422,
            );
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false || in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
            throw new GovernanceException(
                'ACQUISITION_SSRF_BLOCKED',
                'Alamat IP literal, loopback, atau localhost diblokir oleh proteksi SSRF.',
                422,
            );
        }

        $allowedHosts = array_map('strtolower', (array) config('official_data_sources.allowed_acquisition_hosts', []));
        if (! in_array($host, $allowedHosts, true)) {
            throw new GovernanceException(
                'ACQUISITION_HOST_NOT_ALLOWLISTED',
                "Host '{$host}' tidak termasuk dalam daftar domain resmi yang diizinkan untuk akuisisi otomatis.",
                422,
            );
        }

        if (! app()->runningUnitTests()) {
            $ips = $this->resolveHostIpAddresses($host);
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new GovernanceException(
                        'ACQUISITION_PRIVATE_IP_BLOCKED',
                        "Resolusi IP '{$ip}' untuk '{$host}' termasuk jaringan privat/reserved.",
                        422,
                    );
                }
            }
        }

        return $host;
    }

    /**
     * @return array<int, string>
     */
    protected function resolveHostIpAddresses(string $host): array
    {
        $resolved = @gethostbynamel($host);

        return is_array($resolved) ? $resolved : [];
    }

    private function resolveAndAssertSafeFormat(string $url, string $mime, string $body): string
    {
        $pathExt = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $allowedExt = ['csv', 'json', 'geojson', 'xlsx'];

        $format = in_array($pathExt, $allowedExt, true) ? $pathExt : '';
        if ($format === '') {
            if (str_contains($mime, 'csv') || $mime === 'text/plain') {
                $format = 'csv';
            } elseif (str_contains($mime, 'geo+json')) {
                $format = 'geojson';
            } elseif (str_contains($mime, 'json')) {
                $format = 'json';
            } elseif (str_contains($mime, 'spreadsheetml')) {
                $format = 'xlsx';
            }
        }

        $allowedMimes = array_map('strtolower', (array) config('datasets.allowed_mime_types', []));
        if ($mime !== '' && ! in_array($mime, $allowedMimes, true)) {
            throw ValidationException::withMessages([
                'download_url' => ["Tipe MIME sumber ('{$mime}') tidak diizinkan oleh kebijakan dataset."],
            ]);
        }

        if (! in_array($format, $allowedExt, true)) {
            throw ValidationException::withMessages([
                'download_url' => ['Format file akuisisi harus CSV, XLSX, JSON, atau GeoJSON.'],
            ]);
        }

        $head = substr($body, 0, 256);
        $headTrimmed = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head);

        if ($format === 'csv') {
            if (
                str_contains($head, "\0")
                || preg_match('/^(<\?php|<!doctype\s+html|<html|<script|%PDF-|\x7FELF|MZ)/i', $headTrimmed) === 1
                || str_starts_with($head, "PK\x03\x04")
            ) {
                throw ValidationException::withMessages([
                    'download_url' => ['Isi berkas hasil unduhan terdeteksi bukan teks CSV yang valid (kemungkinan HTML/script/binary).'],
                ]);
            }
        } elseif ($format === 'xlsx') {
            if (! str_starts_with($head, "PK\x03\x04") && ! str_starts_with($head, "PK\x05\x06")) {
                throw ValidationException::withMessages([
                    'download_url' => ['Berkas XLSX hasil akuisisi tidak memiliki signature OpenXML ZIP yang valid.'],
                ]);
            }
        } elseif (in_array($format, ['json', 'geojson'], true)) {
            json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        }

        return $format;
    }

    private function sanitizeFilename(string $name, string $format): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $clean = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $base) ?? 'acquired_dataset';
        $clean = trim($clean, '._-');
        if ($clean === '') {
            $clean = 'acquired_dataset';
        }

        return substr($clean, 0, 120).'.'.$format;
    }

    private function extractLatestYear(string $period): ?int
    {
        if (preg_match_all('/\b(20\d{2})\b/', $period, $matches) && ! empty($matches[1])) {
            return (int) end($matches[1]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function logFailedAcquisition(
        string $sourceKey,
        array $source,
        string $url,
        string $host,
        User $actor,
        string $reason,
    ): void {
        if (Schema::hasTable('dataset_acquisitions')) {
            DatasetAcquisition::query()->create([
                'acquisition_uuid' => (string) Str::uuid(),
                'source_key' => $sourceKey,
                'acquired_by' => $actor->id,
                'sector' => (string) ($source['sector'] ?? 'unknown'),
                'target_slug' => ((array) ($source['target_slugs'] ?? []))[0] ?? null,
                'acquisition_mode' => 'allowlisted_https_download',
                'source_url' => $url,
                'resolved_host' => $host,
                'status' => 'failed',
                'error_message' => $reason,
                'accessed_at' => now(),
            ]);
        }

        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => 'dataset.acquisition_failed',
            'auditable_type' => OfficialDataSource::class,
            'auditable_id' => is_numeric($source['id'] ?? null) ? (int) $source['id'] : 0,
            'changes' => [
                'source_key' => $sourceKey,
                'source_url' => $url,
                'resolved_host' => $host,
                'reason' => $reason,
            ],
        ]);
    }
}
