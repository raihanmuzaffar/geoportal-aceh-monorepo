<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetAcquisition;
use App\Models\DatasetVersion;
use App\Models\OfficialDataSource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class OfficialDataSourceCatalogService
{
    public const STATUS_DISCOVERED = 'DISCOVERED';
    public const STATUS_URL_VERIFIED = 'URL_VERIFIED';
    public const STATUS_METADATA_VERIFIED = 'METADATA_VERIFIED';
    public const STATUS_DOWNLOAD_AVAILABLE = 'DOWNLOAD_AVAILABLE';
    public const STATUS_LICENSE_VERIFIED = 'LICENSE_VERIFIED';
    public const STATUS_DATA_ACQUIRED = 'DATA_ACQUIRED';
    public const STATUS_DATA_VALIDATED = 'DATA_VALIDATED';
    public const STATUS_UNAVAILABLE = 'UNAVAILABLE';
    public const STATUS_REQUIRES_MANUAL_ACCESS = 'REQUIRES_MANUAL_ACCESS';

    /** @var array<int, string> */
    public const VERIFICATION_STATUSES = [
        self::STATUS_DISCOVERED,
        self::STATUS_URL_VERIFIED,
        self::STATUS_METADATA_VERIFIED,
        self::STATUS_DOWNLOAD_AVAILABLE,
        self::STATUS_LICENSE_VERIFIED,
        self::STATUS_DATA_ACQUIRED,
        self::STATUS_DATA_VALIDATED,
        self::STATUS_UNAVAILABLE,
        self::STATUS_REQUIRES_MANUAL_ACCESS,
    ];

    /** @var array<int, string> */
    public const VERIFIED_AT_LEAST_URL = [
        self::STATUS_URL_VERIFIED,
        self::STATUS_METADATA_VERIFIED,
        self::STATUS_DOWNLOAD_AVAILABLE,
        self::STATUS_LICENSE_VERIFIED,
        self::STATUS_DATA_ACQUIRED,
        self::STATUS_DATA_VALIDATED,
    ];

    /**
     * List catalog sources merged across static verified config and persisted overrides (if migrated).
     * Never writes to DB during read operations.
     *
     * @param  array{sector?: ?string, verification_status?: ?string, target_slug?: ?string, search?: ?string}  $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters = []): array
    {
        $configured = collect(config('official_data_sources.sources', []))
            ->keyBy('source_key');

        $persisted = collect();
        if (Schema::hasTable('official_data_sources')) {
            $persisted = OfficialDataSource::query()
                ->orderBy('sector')
                ->orderBy('id')
                ->get()
                ->keyBy('source_key');
        }

        $acquisitionsBySource = collect();
        if (Schema::hasTable('dataset_acquisitions')) {
            $acquisitionsBySource = DatasetAcquisition::query()
                ->where('status', 'acquired')
                ->orderByDesc('id')
                ->get()
                ->groupBy('source_key');
        }

        $keys = $configured->keys()->merge($persisted->keys())->unique()->values();
        $merged = [];

        foreach ($keys as $key) {
            $cfg = $configured->get($key, []);
            /** @var OfficialDataSource|null $row */
            $row = $persisted->get($key);

            $base = is_array($cfg) ? $cfg : [];
            $item = $row ? array_merge($base, [
                'id' => $row->id,
                'source_key' => $row->source_key,
                'sector' => $row->sector,
                'target_slugs' => $row->target_slugs ?? ($base['target_slugs'] ?? []),
                'agency_name' => $row->agency_name,
                'dataset_name' => $row->dataset_name,
                'official_url' => $row->official_url,
                'download_url' => $row->download_url,
                'api_metadata_url' => $row->api_metadata_url,
                'source_type' => $row->source_type,
                'available_indicators' => $row->available_indicators ?? ($base['available_indicators'] ?? []),
                'administrative_level' => $row->administrative_level,
                'geographic_coverage' => $row->geographic_coverage,
                'data_period' => $row->data_period,
                'available_formats' => $row->available_formats ?? ($base['available_formats'] ?? []),
                'publication_date' => $row->publication_date,
                'verified_at' => $row->verified_at?->toIso8601String() ?? ($base['verified_at'] ?? null),
                'license_info' => $row->license_info,
                'acquisition_method' => $row->acquisition_method,
                'verification_status' => $row->verification_status,
                'access_limitations' => $row->access_limitations,
                'provenance_notes' => $row->provenance_notes,
                'metadata' => $row->metadata ?? [],
                'persisted_in_db' => true,
                'updated_at' => $row->updated_at?->toIso8601String(),
            ]) : array_merge($base, [
                'id' => null,
                'persisted_in_db' => false,
            ]);

            $sourceAcq = $acquisitionsBySource->get($key, collect());
            $item['acquisitions_count'] = $sourceAcq->count();
            $item['latest_acquisition'] = $sourceAcq->first() ? [
                'acquisition_uuid' => $sourceAcq->first()->acquisition_uuid,
                'dataset_id' => $sourceAcq->first()->dataset_id,
                'dataset_version_id' => $sourceAcq->first()->dataset_version_id,
                'file_checksum_sha256' => $sourceAcq->first()->file_checksum_sha256,
                'dataset_classification' => $sourceAcq->first()->dataset_classification,
                'accessed_at' => $sourceAcq->first()->accessed_at?->toIso8601String(),
            ] : null;
            $item['allowlisted_for_auto_acquisition'] = $this->isAllowlistedForAutoAcquisition($item);

            $merged[] = $item;
        }

        $sectorFilter = isset($filters['sector']) ? strtolower(trim((string) $filters['sector'])) : '';
        $statusFilter = isset($filters['verification_status']) ? strtoupper(trim((string) $filters['verification_status'])) : '';
        $targetFilter = isset($filters['target_slug']) ? trim((string) $filters['target_slug']) : '';
        $search = isset($filters['search']) ? strtolower(trim((string) $filters['search'])) : '';

        return array_values(array_filter($merged, static function (array $entry) use ($sectorFilter, $statusFilter, $targetFilter, $search): bool {
            if ($sectorFilter !== '' && strtolower((string) ($entry['sector'] ?? '')) !== $sectorFilter) {
                return false;
            }
            if ($statusFilter !== '' && strtoupper((string) ($entry['verification_status'] ?? '')) !== $statusFilter) {
                return false;
            }
            if ($targetFilter !== '' && ! in_array($targetFilter, (array) ($entry['target_slugs'] ?? []), true)) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    (string) ($entry['source_key'] ?? ''),
                    (string) ($entry['agency_name'] ?? ''),
                    (string) ($entry['dataset_name'] ?? ''),
                    (string) ($entry['official_url'] ?? ''),
                    (string) ($entry['provenance_notes'] ?? ''),
                ]));
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $sourceKey): ?array
    {
        foreach ($this->list() as $item) {
            if (($item['source_key'] ?? '') === $sourceKey) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Create or update a catalog source entry with strict verification status invariants.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createOrUpdate(
        array $payload,
        User $actor,
        ?Request $request = null,
        ?string $explicitKey = null,
    ): array {
        if (! Schema::hasTable('official_data_sources')) {
            throw new GovernanceException(
                'SOURCE_CATALOG_TABLE_UNAVAILABLE',
                'Tabel official_data_sources belum tersedia pada koneksi database saat ini.',
                503,
            );
        }

        $sourceKey = $explicitKey !== null && trim($explicitKey) !== ''
            ? trim($explicitKey)
            : trim((string) ($payload['source_key'] ?? ''));

        if ($sourceKey === '') {
            throw ValidationException::withMessages([
                'source_key' => ['source_key wajib diisi.'],
            ]);
        }

        $existing = $this->find($sourceKey) ?? [];
        $merged = array_merge($existing, $payload, ['source_key' => $sourceKey]);

        $status = strtoupper(trim((string) ($merged['verification_status'] ?? self::STATUS_DISCOVERED)));
        if (! in_array($status, self::VERIFICATION_STATUSES, true)) {
            throw ValidationException::withMessages([
                'verification_status' => ['Status verifikasi sumber tidak valid.'],
            ]);
        }

        $this->assertVerificationStatusInvariants($sourceKey, $status, $merged);

        $record = OfficialDataSource::query()->updateOrCreate(
            ['source_key' => $sourceKey],
            [
                'sector' => strtolower(trim((string) ($merged['sector'] ?? 'kependudukan'))),
                'target_slugs' => array_values((array) ($merged['target_slugs'] ?? [])),
                'agency_name' => trim((string) ($merged['agency_name'] ?? '')),
                'dataset_name' => trim((string) ($merged['dataset_name'] ?? '')),
                'official_url' => trim((string) ($merged['official_url'] ?? '')),
                'download_url' => isset($merged['download_url']) && trim((string) $merged['download_url']) !== ''
                    ? trim((string) $merged['download_url'])
                    : null,
                'api_metadata_url' => isset($merged['api_metadata_url']) && trim((string) $merged['api_metadata_url']) !== ''
                    ? trim((string) $merged['api_metadata_url'])
                    : null,
                'source_type' => trim((string) ($merged['source_type'] ?? 'portal_open_data')),
                'available_indicators' => array_values((array) ($merged['available_indicators'] ?? [])),
                'administrative_level' => trim((string) ($merged['administrative_level'] ?? 'kabupaten_kota')),
                'geographic_coverage' => trim((string) ($merged['geographic_coverage'] ?? '')),
                'data_period' => trim((string) ($merged['data_period'] ?? '')),
                'available_formats' => array_values((array) ($merged['available_formats'] ?? [])),
                'publication_date' => isset($merged['publication_date']) && trim((string) $merged['publication_date']) !== ''
                    ? trim((string) $merged['publication_date'])
                    : null,
                'verified_at' => in_array($status, self::VERIFIED_AT_LEAST_URL, true) ? now() : ($merged['verified_at'] ?? null),
                'license_info' => isset($merged['license_info']) && trim((string) $merged['license_info']) !== ''
                    ? trim((string) $merged['license_info'])
                    : null,
                'acquisition_method' => trim((string) ($merged['acquisition_method'] ?? 'manual_export_upload')),
                'verification_status' => $status,
                'access_limitations' => $merged['access_limitations'] ?? null,
                'provenance_notes' => $merged['provenance_notes'] ?? null,
                'metadata' => is_array($merged['metadata'] ?? null) ? $merged['metadata'] : [],
                'updated_by' => $actor->id,
            ],
        );

        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => 'source_catalog.updated',
            'auditable_type' => OfficialDataSource::class,
            'auditable_id' => $record->id,
            'changes' => [
                'source_key' => $sourceKey,
                'sector' => $record->sector,
                'verification_status' => $record->verification_status,
                'previous_status' => $existing['verification_status'] ?? null,
                'official_url' => $record->official_url,
            ],
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);

        return $this->find($sourceKey) ?? $record->toArray();
    }

    /**
     * Summary metrics for Admin ML Dashboard & Dataset Management Center.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $sources = $this->list();
        $byStatus = array_fill_keys(self::VERIFICATION_STATUSES, 0);
        $bySector = [];

        foreach ($sources as $src) {
            $st = (string) ($src['verification_status'] ?? self::STATUS_DISCOVERED);
            $byStatus[$st] = ($byStatus[$st] ?? 0) + 1;

            $sec = (string) ($src['sector'] ?? 'unknown');
            if (! isset($bySector[$sec])) {
                $bySector[$sec] = [
                    'sector' => $sec,
                    'total' => 0,
                    'verified' => 0,
                    'download_available' => 0,
                    'manual_access' => 0,
                    'unavailable' => 0,
                    'acquired' => 0,
                    'validated' => 0,
                ];
            }
            $bySector[$sec]['total']++;
            if (in_array($st, self::VERIFIED_AT_LEAST_URL, true)) {
                $bySector[$sec]['verified']++;
            }
            if (in_array($st, [self::STATUS_DOWNLOAD_AVAILABLE, self::STATUS_LICENSE_VERIFIED, self::STATUS_DATA_ACQUIRED, self::STATUS_DATA_VALIDATED], true)) {
                $bySector[$sec]['download_available']++;
            }
            if ($st === self::STATUS_REQUIRES_MANUAL_ACCESS) {
                $bySector[$sec]['manual_access']++;
            }
            if ($st === self::STATUS_UNAVAILABLE) {
                $bySector[$sec]['unavailable']++;
            }
            if (in_array($st, [self::STATUS_DATA_ACQUIRED, self::STATUS_DATA_VALIDATED], true)) {
                $bySector[$sec]['acquired']++;
            }
            if ($st === self::STATUS_DATA_VALIDATED) {
                $bySector[$sec]['validated']++;
            }
        }

        $verifiedTotal = array_sum(array_map(
            static fn (string $st): int => $byStatus[$st] ?? 0,
            self::VERIFIED_AT_LEAST_URL,
        ));

        return [
            'total_sources' => count($sources),
            'verified_sources' => $verifiedTotal,
            'download_or_license_verified' => ($byStatus[self::STATUS_DOWNLOAD_AVAILABLE] ?? 0)
                + ($byStatus[self::STATUS_LICENSE_VERIFIED] ?? 0)
                + ($byStatus[self::STATUS_DATA_ACQUIRED] ?? 0)
                + ($byStatus[self::STATUS_DATA_VALIDATED] ?? 0),
            'requires_manual_access' => $byStatus[self::STATUS_REQUIRES_MANUAL_ACCESS] ?? 0,
            'unavailable_sources' => $byStatus[self::STATUS_UNAVAILABLE] ?? 0,
            'data_acquired_sources' => ($byStatus[self::STATUS_DATA_ACQUIRED] ?? 0) + ($byStatus[self::STATUS_DATA_VALIDATED] ?? 0),
            'data_validated_sources' => $byStatus[self::STATUS_DATA_VALIDATED] ?? 0,
            'by_status' => $byStatus,
            'by_sector' => array_values($bySector),
            'allowed_acquisition_hosts' => config('official_data_sources.allowed_acquisition_hosts', []),
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     */
    public function isAllowlistedForAutoAcquisition(array $source): bool
    {
        $downloadUrl = trim((string) ($source['download_url'] ?? ''));
        if ($downloadUrl === '') {
            return false;
        }
        $parts = parse_url($downloadUrl);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowedHosts = array_map('strtolower', (array) config('official_data_sources.allowed_acquisition_hosts', []));
        if (! in_array($host, $allowedHosts, true)) {
            return false;
        }
        $status = strtoupper((string) ($source['verification_status'] ?? ''));

        return ! in_array($status, [self::STATUS_UNAVAILABLE, self::STATUS_REQUIRES_MANUAL_ACCESS, self::STATUS_DISCOVERED], true);
    }

    /**
     * Enforce strict academic rules: never elevate status merely because page opens.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertVerificationStatusInvariants(string $sourceKey, string $status, array $data): void
    {
        $officialUrl = trim((string) ($data['official_url'] ?? ''));
        $downloadUrl = trim((string) ($data['download_url'] ?? ''));
        $agencyName = trim((string) ($data['agency_name'] ?? ''));
        $datasetName = trim((string) ($data['dataset_name'] ?? ''));
        $dataPeriod = trim((string) ($data['data_period'] ?? ''));
        $adminLevel = trim((string) ($data['administrative_level'] ?? ''));
        $licenseInfo = trim((string) ($data['license_info'] ?? ''));
        $acqMethod = trim((string) ($data['acquisition_method'] ?? ''));
        $indicators = (array) ($data['available_indicators'] ?? []);

        if ($status === self::STATUS_DISCOVERED || $status === self::STATUS_UNAVAILABLE || $status === self::STATUS_REQUIRES_MANUAL_ACCESS) {
            return;
        }

        if ($officialUrl === '' || ! filter_var($officialUrl, FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessages([
                'official_url' => ['Status URL_VERIFIED atau lebih tinggi memerlukan official_url yang valid.'],
            ]);
        }

        if ($status === self::STATUS_URL_VERIFIED) {
            return;
        }

        if ($agencyName === '' || $datasetName === '' || $dataPeriod === '' || $adminLevel === '' || $indicators === []) {
            throw ValidationException::withMessages([
                'verification_status' => ['Status METADATA_VERIFIED atau lebih tinggi mewajibkan agency_name, dataset_name, data_period, administrative_level, dan available_indicators.'],
            ]);
        }

        if ($status === self::STATUS_METADATA_VERIFIED) {
            return;
        }

        if (in_array($status, [self::STATUS_DOWNLOAD_AVAILABLE, self::STATUS_LICENSE_VERIFIED, self::STATUS_DATA_ACQUIRED, self::STATUS_DATA_VALIDATED], true)) {
            if ($acqMethod === 'reference_inspection_only') {
                throw ValidationException::withMessages([
                    'verification_status' => ['Sumber inspeksi referensi terbatas tidak boleh dinaikkan menjadi DOWNLOAD_AVAILABLE/LICENSE_VERIFIED.'],
                ]);
            }
            if ($status === self::STATUS_DOWNLOAD_AVAILABLE && $downloadUrl === '') {
                throw ValidationException::withMessages([
                    'download_url' => ['Status DOWNLOAD_AVAILABLE memerlukan download_url langsung yang terverifikasi.'],
                ]);
            }
        }

        if (in_array($status, [self::STATUS_LICENSE_VERIFIED, self::STATUS_DATA_ACQUIRED, self::STATUS_DATA_VALIDATED], true) && $licenseInfo === '') {
            throw ValidationException::withMessages([
                'license_info' => ['Status LICENSE_VERIFIED atau lebih tinggi mewajibkan informasi lisensi yang jelas.'],
            ]);
        }

        if (in_array($status, [self::STATUS_DATA_ACQUIRED, self::STATUS_DATA_VALIDATED], true)) {
            $hasAcquiredEvidence = Schema::hasTable('dataset_acquisitions')
                && DatasetAcquisition::query()
                    ->where('source_key', $sourceKey)
                    ->where('status', 'acquired')
                    ->exists();

            $explicitVersionId = (int) ($data['metadata']['acquired_dataset_version_id'] ?? 0);
            if (! $hasAcquiredEvidence && $explicitVersionId <= 0) {
                throw ValidationException::withMessages([
                    'verification_status' => ['Status DATA_ACQUIRED/DATA_VALIDATED tidak dapat diset manual tanpa bukti akuisisi dataset resmi terlebih dahulu.'],
                ]);
            }

            if ($status === self::STATUS_DATA_VALIDATED) {
                $versionExistsAndPassed = ($explicitVersionId > 0
                    ? DatasetVersion::query()->whereKey($explicitVersionId)->whereIn('status', ['validated', 'approved'])->exists()
                    : false)
                    || (Schema::hasTable('dataset_acquisitions')
                        && DatasetAcquisition::query()
                            ->where('source_key', $sourceKey)
                            ->whereHas('datasetVersion', fn ($q) => $q->whereIn('status', ['validated', 'approved']))
                            ->exists());

                if (! $versionExistsAndPassed) {
                    throw ValidationException::withMessages([
                        'verification_status' => ['Status DATA_VALIDATED memerlukan minimal satu dataset version yang telah lolos validasi.'],
                    ]);
                }
            }
        }
    }
}
