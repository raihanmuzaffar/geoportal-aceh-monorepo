<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetValidationResult;
use App\Models\DatasetVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Deterministic multi-source consolidation for annual sector datasets.
 * Merges canonical indicator columns by region/year/dimension while recording
 * per-value provenance and conflicts instead of silently choosing a value.
 */
class SectorDatasetConsolidationService
{
    private const SPECS = [
        'kependudukan' => [
            'keys' => ['kode_wilayah', 'tahun'],
            'dimensions' => [],
            'indicators' => [
                'jumlah_penduduk',
                'kepadatan_penduduk_per_km2',
                'laju_pertumbuhan_penduduk_persen',
                'jumlah_kelahiran',
                'jumlah_kematian',
                'migrasi_masuk',
                'migrasi_keluar',
            ],
        ],
        'pendidikan' => [
            'keys' => ['kode_wilayah', 'tahun'],
            'dimensions' => [],
            'indicators' => [
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
                'jumlah_sekolah_sd',
                'jumlah_sekolah_smp',
                'jumlah_sekolah_sma',
                'jumlah_guru',
                'rasio_murid_guru',
            ],
        ],
        'pertanian' => [
            'keys' => ['kode_wilayah', 'tahun', 'komoditas', 'musim_tanam'],
            'dimensions' => ['komoditas', 'musim_tanam'],
            'indicators' => [
                'luas_tanam_ha',
                'luas_panen_ha',
                'luas_ha',
                'produksi_ton',
                'produksi_padi',
                'produktivitas',
                'curah_hujan_mm',
                'suhu_c',
            ],
        ],
        'kesehatan' => [
            'keys' => ['kode_wilayah', 'tahun'],
            'dimensions' => [],
            'attributes' => ['kategori_risiko'],
            'indicators' => [
                'jumlah_kasus_penyakit',
                'jumlah_faskes',
                'jumlah_rumah_sakit',
                'jumlah_tenaga_medis',
                'rasio_tenaga_medis_per_1000',
                'rasio_faskes_per_10000',
                'indeks_sanitasi',
                'cakupan_kia',
                'jumlah_penduduk',
            ],
        ],
        'kebencanaan' => [
            'keys' => ['kode_wilayah', 'tahun', 'jenis_bencana'],
            'dimensions' => ['jenis_bencana'],
            'attributes' => ['kategori_risiko', 'sumber_label'],
            'indicators' => [
                'jumlah_kejadian',
                'kejadian_terverifikasi',
                'warga_terdampak',
                'korban_jiwa',
                'pengungsi',
                'latitude',
                'longitude',
            ],
        ],
    ];

    public function __construct(
        private readonly DatasetValidationService $validationService,
        private readonly DatasetGovernanceService $governanceService,
        private readonly RegionCodeNormalizer $regionNormalizer,
    ) {}

    /**
     * @param  array<int, int>  $versionIds
     * @return array<string, mixed>
     */
    public function consolidate(
        string $sector,
        string $targetSlug,
        array $versionIds,
        User $actor,
        bool $dryRun = false,
    ): array {
        $sector = strtolower(trim($sector));
        if (! isset(self::SPECS[$sector])) {
            throw new RuntimeException("Sektor konsolidasi tidak dikenal: {$sector}.", 422);
        }

        $target = MlTarget::query()->where('slug', $targetSlug)->first();
        if (! $target) {
            throw new RuntimeException("Target ML tidak ditemukan: {$targetSlug}.", 422);
        }

        $versions = $this->loadVersions($sector, $targetSlug, $versionIds);
        if ($versions->isEmpty()) {
            throw new RuntimeException('Tidak ada versi dataset valid untuk dikonsolidasikan.', 422);
        }

        $priority = $this->sourcePriorityMap();
        $versions = $versions
            ->sortBy(fn (DatasetVersion $v): array => [
                $priority[$this->sourceKey($v)] ?? PHP_INT_MAX,
                (int) $v->id,
            ])
            ->values();

        $spec = self::SPECS[$sector];
        $records = [];
        $conflicts = [];
        $anomalies = [];
        $fieldSourceCounts = [];

        foreach ($versions as $version) {
            $sourceKey = $this->sourceKey($version);
            $checksum = (string) $version->checksum;
            $sourcePriority = $priority[$sourceKey] ?? PHP_INT_MAX;

            $parsed = $this->validationService->readRows($version);
            foreach ($parsed['rows'] as $index => $row) {
                $rowNumber = $index + 2;
                $region = $this->regionNormalizer->normalize(
                    $row['kode_wilayah'] ?? null,
                    null,
                    isset($row['nama_wilayah']) ? (string) $row['nama_wilayah'] : null,
                );

                if (! $region['valid'] || $region['normalized_code'] === null) {
                    $anomalies[] = [
                        'dataset_version_id' => $version->id,
                        'row' => $rowNumber,
                        'reason' => $region['reason'] ?? 'Kode wilayah tidak valid.',
                    ];

                    continue;
                }

                $year = $this->parseYear($row['tahun'] ?? null);
                if ($year === null) {
                    $anomalies[] = [
                        'dataset_version_id' => $version->id,
                        'row' => $rowNumber,
                        'reason' => 'Tahun tidak valid atau berada di luar rentang 1945-2100.',
                    ];

                    continue;
                }

                $dimensions = [];
                foreach ($spec['dimensions'] as $dimension) {
                    $dimensions[$dimension] = $this->normalizeDimension($row[$dimension] ?? null);
                }

                $key = $this->recordKey($region['normalized_code'], $year, $spec['dimensions'], $dimensions);
                if (! isset($records[$key])) {
                    $records[$key] = [
                        'kode_wilayah' => $region['normalized_code'],
                        'nama_wilayah' => $region['canonical_name'],
                        'tahun' => $year,
                        'dimensions' => $dimensions,
                        'values' => [],
                        'provenance' => [],
                        'conflicts' => [],
                    ];
                }

                foreach ($spec['indicators'] as $indicator) {
                    $value = $this->parseNumericValue($row[$indicator] ?? null);
                    if ($value === null) {
                        continue;
                    }

                    if (! isset($records[$key]['values'][$indicator])) {
                        $records[$key]['values'][$indicator] = $value;
                        $records[$key]['provenance'][$indicator] = [
                            'source_key' => $sourceKey,
                            'dataset_version_id' => (int) $version->id,
                            'checksum_sha256' => $checksum,
                            'priority' => $sourcePriority,
                        ];
                        $fieldSourceCounts[$indicator][$sourceKey] = ($fieldSourceCounts[$indicator][$sourceKey] ?? 0) + 1;

                        continue;
                    }

                    if (! $this->sameValue($records[$key]['values'][$indicator], $value)) {
                        $conflict = [
                            'field' => $indicator,
                            'key' => $key,
                            'chosen' => $records[$key]['values'][$indicator],
                            'chosen_source_key' => $records[$key]['provenance'][$indicator]['source_key'],
                            'rejected' => $value,
                            'rejected_source_key' => $sourceKey,
                            'reason' => 'Precedence mengikuti urutan katalog official_data_sources (entri lebih awal diutamakan).',
                        ];
                        $records[$key]['conflicts'][] = $conflict;
                        $conflicts[] = $conflict;
                    }
                }

                foreach ($spec['attributes'] ?? [] as $attribute) {
                    $value = $this->normalizeAttribute($row[$attribute] ?? null);
                    if ($value === null) {
                        continue;
                    }

                    if (! isset($records[$key]['values'][$attribute])) {
                        $records[$key]['values'][$attribute] = $value;
                        $records[$key]['provenance'][$attribute] = [
                            'source_key' => $sourceKey,
                            'dataset_version_id' => (int) $version->id,
                            'checksum_sha256' => $checksum,
                            'priority' => $sourcePriority,
                        ];
                        $fieldSourceCounts[$attribute][$sourceKey] = ($fieldSourceCounts[$attribute][$sourceKey] ?? 0) + 1;

                        continue;
                    }

                    if (! $this->sameValue($records[$key]['values'][$attribute], $value)) {
                        $conflict = [
                            'field' => $attribute,
                            'key' => $key,
                            'chosen' => $records[$key]['values'][$attribute],
                            'chosen_source_key' => $records[$key]['provenance'][$attribute]['source_key'],
                            'rejected' => $value,
                            'rejected_source_key' => $sourceKey,
                            'reason' => 'Precedence mengikuti urutan katalog official_data_sources (entri lebih awal diutamakan).',
                        ];
                        $records[$key]['conflicts'][] = $conflict;
                        $conflicts[] = $conflict;
                    }
                }
            }
        }

        $rows = array_values(array_map(
            fn (array $record): array => $this->flattenRecord($record),
            $records,
        ));
        usort($rows, fn (array $a, array $b): int => strcmp(
            $a['kode_wilayah'].'|'.$a['tahun'].'|'.json_encode($a['_dimensions'] ?? []),
            $b['kode_wilayah'].'|'.$b['tahun'].'|'.json_encode($b['_dimensions'] ?? []),
        ));

        foreach ($rows as &$row) {
            unset($row['_dimensions']);
        }
        unset($row);

        $csv = $this->buildCsv($rows, $spec);
        $checksum = hash('sha256', $csv);
        $classification = $this->resolveClassification($versions);

        $summary = [
            'status' => $dryRun ? 'dry_run_ok' : 'consolidated',
            'sector' => $sector,
            'target_slug' => $targetSlug,
            'input_versions' => $versions->map(fn (DatasetVersion $v): array => [
                'dataset_version_id' => (int) $v->id,
                'dataset_id' => (int) $v->dataset_id,
                'source_key' => $this->sourceKey($v),
                'checksum_sha256' => (string) $v->checksum,
                'row_count' => (int) $v->row_count,
                'priority' => $priority[$this->sourceKey($v)] ?? PHP_INT_MAX,
            ])->all(),
            'merged_rows' => count($rows),
            'conflict_count' => count($conflicts),
            'conflicts' => array_slice($conflicts, 0, 200),
            'anomaly_count' => count($anomalies),
            'anomalies' => array_slice($anomalies, 0, 200),
            'field_source_counts' => $fieldSourceCounts,
            'dataset_classification' => $classification,
            'checksum_sha256' => $checksum,
            'row_preview' => array_slice($rows, 0, 5),
            'persisted' => false,
        ];

        if ($dryRun) {
            return $summary;
        }

        return $this->persist($summary, $csv, $rows, $records, $versions, $sector, $target, $actor, $classification);
    }

    /**
     * @param  array<int, int>  $versionIds
     * @return Collection<int, DatasetVersion>
     */
    private function loadVersions(string $sector, string $targetSlug, array $versionIds)
    {
        $query = DatasetVersion::query()
            ->with('dataset')
            ->whereHas('dataset', fn ($q) => $q->where('category', $sector)->whereNull('deleted_at'));

        if ($versionIds !== []) {
            $query->whereIn('id', array_map('intval', $versionIds));
        } else {
            $query->where(function ($q) use ($targetSlug): void {
                $q->where('metadata->target_slug', $targetSlug)
                    ->orWhere('target_id', MlTarget::query()->where('slug', $targetSlug)->value('id'));
            })->whereIn('status', ['uploaded', 'validated', 'needs_review', 'approved', 'imported']);
        }

        return $query->get();
    }

    /**
     * @return array<string, int>
     */
    private function sourcePriorityMap(): array
    {
        $map = [];
        foreach ((array) config('official_data_sources.sources', []) as $index => $source) {
            $key = (string) ($source['source_key'] ?? '');
            if ($key !== '') {
                $map[$key] = (int) $index;
            }
        }

        return $map;
    }

    private function sourceKey(DatasetVersion $version): string
    {
        $meta = is_array($version->metadata) ? $version->metadata : [];

        return (string) ($meta['source_catalog_key']
            ?? ($meta['provenance']['source_catalog_key'] ?? '')
            ?? '');
    }

    private function recordKey(string $region, int $year, array $dimensions, array $values): string
    {
        $parts = [$region, (string) $year];
        foreach ($dimensions as $dimension) {
            $parts[] = $values[$dimension] ?? '';
        }

        return implode('|', $parts);
    }

    private function flattenRecord(array $record): array
    {
        $flat = [
            'kode_wilayah' => $record['kode_wilayah'],
            'nama_wilayah' => $record['nama_wilayah'],
            'tahun' => $record['tahun'],
        ];
        foreach ($record['dimensions'] as $dimension => $value) {
            $flat[$dimension] = $value;
        }
        foreach ($record['values'] as $field => $value) {
            $flat[$field] = $value;
        }
        $flat['_dimensions'] = $record['dimensions'];

        return $flat;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $spec
     */
    private function buildCsv(array $rows, array $spec): string
    {
        $headers = ['kode_wilayah', 'nama_wilayah', 'tahun'];
        foreach ($spec['dimensions'] as $dimension) {
            $headers[] = $dimension;
        }
        foreach (array_merge($spec['indicators'], $spec['attributes'] ?? []) as $indicator) {
            $hasValue = false;
            foreach ($rows as $row) {
                if (array_key_exists($indicator, $row) && $row[$indicator] !== null) {
                    $hasValue = true;
                    break;
                }
            }
            if ($hasValue) {
                $headers[] = $indicator;
            }
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Gagal membuat berkas konsolidasi sementara.', 500);
        }
        fputcsv($stream, $headers, ',', '"', '');
        foreach ($rows as $row) {
            $line = [];
            foreach ($headers as $header) {
                $line[] = $row[$header] ?? '';
            }
            fputcsv($stream, $line, ',', '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * @param  Collection<int, DatasetVersion>  $versions
     */
    private function resolveClassification($versions): string
    {
        $classes = $versions->map(function (DatasetVersion $v): string {
            $meta = is_array($v->metadata) ? $v->metadata : [];

            return (string) ($meta['provenance']['dataset_classification']
                ?? $meta['dataset_contract']['dataset_classification']
                ?? DatasetGovernanceService::CLASS_PUBLIC_SECONDARY);
        })->all();

        foreach ([
            DatasetGovernanceService::CLASS_TEST_FIXTURE,
            DatasetGovernanceService::CLASS_SIMULATED,
            DatasetGovernanceService::CLASS_PUBLIC_SECONDARY,
        ] as $blocked) {
            if (in_array($blocked, $classes, true)) {
                return $blocked;
            }
        }

        return DatasetGovernanceService::CLASS_OFFICIAL;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<string, mixed>>  $records
     * @param  Collection<int, DatasetVersion>  $versions
     * @return array<string, mixed>
     */
    private function persist(
        array $summary,
        string $csv,
        array $rows,
        array $records,
        $versions,
        string $sector,
        MlTarget $target,
        User $actor,
        string $classification,
    ): array {
        $checksum = (string) $summary['checksum_sha256'];
        $existing = DatasetVersion::query()
            ->where('checksum', $checksum)
            ->whereHas('dataset', fn ($q) => $q->where('category', $sector)->whereNull('deleted_at'))
            ->with('dataset')
            ->first();

        if ($existing) {
            return array_merge($summary, [
                'status' => 'deduplicated_existing_version',
                'persisted' => true,
                'dataset_id' => (int) $existing->dataset_id,
                'dataset_version_id' => (int) $existing->id,
            ]);
        }

        $storedName = 'consolidated-'.Str::uuid()->toString().'.csv';
        $storedPath = "datasets/{$sector}/{$storedName}";
        $provenancePath = $storedPath.'.provenance.json';
        Storage::disk('local')->put($storedPath, $csv);

        $provenancePayload = [];
        foreach ($records as $key => $record) {
            $provenancePayload[$key] = [
                'fields' => $record['provenance'],
                'conflicts' => $record['conflicts'],
            ];
        }
        Storage::disk('local')->put($provenancePath, json_encode($provenancePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $sectorRecord = MlSector::query()->where('slug', $sector)->first();

        DB::beginTransaction();
        try {
            $dataset = Dataset::query()->create([
                'uploaded_by' => $actor->id,
                'category' => $sector,
                'sector_id' => $sectorRecord?->id,
                'target_id' => $target->id,
                'task_type' => $target->task_type,
                'title' => 'Konsolidasi '.$sector.' '.$target->slug.' ('.count($summary['input_versions']).' sumber)',
                'source' => 'Konsolidasi multi-sumber resmi',
                'period_year' => null,
                'region_scope' => '23 Kabupaten/Kota Provinsi Aceh',
                'status' => 'uploaded',
                'original_name' => $storedName,
                'format' => 'csv',
                'disk' => 'private',
                'stored_path' => $storedPath,
                'size_bytes' => strlen($csv),
                'checksum' => $checksum,
                'metadata' => [
                    'target_slug' => $target->slug,
                    'source_catalog_key' => 'multi_source_consolidation',
                    'dataset_classification' => $classification,
                    'consolidation' => $this->consolidationMetadata($summary, $provenancePath),
                ],
            ]);

            $version = DatasetVersion::query()->create([
                'dataset_id' => $dataset->id,
                'sector_id' => $sectorRecord?->id,
                'target_id' => $target->id,
                'task_type' => $target->task_type,
                'version_number' => 1,
                'original_name' => $storedName,
                'format' => 'csv',
                'disk' => 'private',
                'stored_path' => $storedPath,
                'size_bytes' => strlen($csv),
                'checksum' => $checksum,
                'row_count' => count($rows),
                'status' => 'uploaded',
                'metadata' => [
                    'headers' => array_keys($rows[0] ?? []),
                    'target_slug' => $target->slug,
                    'source_catalog_key' => 'multi_source_consolidation',
                    'consolidation' => $this->consolidationMetadata($summary, $provenancePath),
                ],
            ]);
            $version->setRelation('dataset', $dataset);

            $validation = $this->validationService->validate($version);
            DatasetValidationResult::query()->create([
                'dataset_version_id' => $version->id,
                'validator' => 'configurable',
                'status' => $validation['status'],
                'checked_rows' => $validation['checked_rows'],
                'valid_rows' => $validation['valid_rows'],
                'invalid_rows' => $validation['invalid_rows'],
                'column_report' => $validation['column_report'],
                'anomalies' => $validation['anomalies'],
                'recommendations' => $validation['recommendations'],
                'started_at' => $validation['started_at'],
                'finished_at' => $validation['finished_at'],
            ]);

            $status = $validation['status'] === 'passed' ? 'validated' : 'needs_review';
            $contract = $this->governanceService->buildContract($dataset, $version, [
                'target_slug' => $target->slug,
                'source_catalog_key' => 'multi_source_consolidation',
                'source_organization' => 'Konsolidasi sumber resmi terverifikasi',
                'source_agency' => 'Multi-source official consolidation',
                'source_dataset_name' => $dataset->title,
                'source_url' => 'internal://consolidation/'.$sector,
                'source_download_url' => null,
                'source_accessed_at' => now()->toIso8601String(),
                'source_license' => 'Mengikuti lisensi sumber asal',
                'license_basis' => 'Konsolidasi mempertahankan provenance setiap nilai dari sumber resmi.',
                'source_reference' => implode(', ', array_column($summary['input_versions'], 'source_key')),
                'source_verified' => $classification === DatasetGovernanceService::CLASS_OFFICIAL,
                'reference_period' => null,
                'administrative_level' => 'kabupaten_kota',
                'indicator_definitions' => array_map(
                    fn (string $name): array => ['name' => $name, 'unit' => null, 'description' => 'Konsolidasi indikator sektoral'],
                    array_keys($summary['field_source_counts'] ?? []),
                ),
                'acquisition_method' => 'multi_source_canonical_merge',
                'verification_status' => 'DATA_VALIDATED',
                'validation_status' => $validation['status'],
                'dataset_classification' => $classification,
            ], $validation);

            $versionMeta = [
                'headers' => $validation['data_quality_report'] !== null ? array_keys($rows[0] ?? []) : [],
                'column_schema' => $validation['column_schema'] ?? [],
                'quality_summary' => $validation['quality_summary'] ?? [],
                'data_quality_report' => $validation['data_quality_report'] ?? [],
                'target_slug' => $target->slug,
                'source_catalog_key' => 'multi_source_consolidation',
                'provenance' => $contract['provenance'] ?? null,
                'dataset_contract' => $contract,
                'consolidation' => $this->consolidationMetadata($summary, $provenancePath),
                'governance_status' => DatasetGovernanceService::mapLifecycleStatus($status, $validation['status']),
            ];

            $version->update([
                'status' => $status,
                'row_count' => $validation['checked_rows'],
                'metadata' => $versionMeta,
            ]);
            $dataset->update([
                'status' => $status,
                'metadata' => array_merge($dataset->metadata ?? [], [
                    'consolidation' => $this->consolidationMetadata($summary, $provenancePath),
                ]),
            ]);

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'action' => 'dataset.consolidated_multi_source',
                'auditable_type' => DatasetVersion::class,
                'auditable_id' => $version->id,
                'changes' => [
                    'sector' => $sector,
                    'target_slug' => $target->slug,
                    'checksum' => $checksum,
                    'input_version_ids' => array_column($summary['input_versions'], 'dataset_version_id'),
                    'merged_rows' => count($rows),
                    'conflict_count' => $summary['conflict_count'],
                ],
            ]);

            DB::commit();

            return array_merge($summary, [
                'status' => 'consolidated',
                'persisted' => true,
                'dataset_id' => (int) $dataset->id,
                'dataset_version_id' => (int) $version->id,
                'dataset_status' => $status,
                'validation_status' => $validation['status'],
                'validation_dimensions' => collect($validation['data_quality_report']['dimensions'] ?? [])
                    ->map(fn (array $dimension): ?string => $dimension['status'] ?? null)
                    ->all(),
                'provenance_path' => $provenancePath,
            ]);
        } catch (\Throwable $exception) {
            DB::rollBack();
            Storage::disk('local')->delete($storedPath);
            Storage::disk('local')->delete($provenancePath);
            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function consolidationMetadata(array $summary, string $provenancePath): array
    {
        return [
            'mode' => 'multi_source_canonical_merge',
            'priority_basis' => 'Urutan katalog official_data_sources; entri lebih awal diutamakan.',
            'input_versions' => $summary['input_versions'],
            'merged_rows' => $summary['merged_rows'],
            'conflict_count' => $summary['conflict_count'],
            'conflicts' => $summary['conflicts'],
            'anomaly_count' => $summary['anomaly_count'],
            'anomalies' => $summary['anomalies'],
            'field_source_counts' => $summary['field_source_counts'],
            'provenance_path' => $provenancePath,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function parseYear(mixed $value): ?int
    {
        if (is_int($value)) {
            $year = $value;
        } elseif (is_float($value) && fmod($value, 1.0) === 0.0) {
            $year = (int) $value;
        } else {
            $raw = trim((string) ($value ?? ''));
            if (! preg_match('/^\d{4}$/', $raw)) {
                return null;
            }
            $year = (int) $raw;
        }

        return $year >= 1945 && $year <= 2100 ? $year : null;
    }

    private function normalizeDimension(mixed $value): string
    {
        return strtolower(trim((string) ($value ?? '')));
    }

    private function normalizeAttribute(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));

        return $raw === '' ? null : $raw;
    }

    private function parseNumericValue(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }

        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        $raw = str_replace(' ', '', $raw);
        $hasComma = str_contains($raw, ',');
        $hasDot = str_contains($raw, '.');

        if ($hasComma && $hasDot) {
            if (strrpos($raw, ',') > strrpos($raw, '.')) {
                $raw = str_replace('.', '', $raw);
                $raw = str_replace(',', '.', $raw);
            } else {
                $raw = str_replace(',', '', $raw);
            }
        } elseif ($hasComma) {
            $raw = preg_match('/^\d{1,3}(,\d{3})+$/', $raw) === 1
                ? str_replace(',', '', $raw)
                : str_replace(',', '.', $raw);
        } elseif ($hasDot) {
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $raw) === 1) {
                $raw = str_replace('.', '', $raw);
            }
        }

        return is_numeric($raw) && is_finite((float) $raw) ? (float) $raw : null;
    }

    private function sameValue(float|int|string $left, float|int|string $right): bool
    {
        if (is_numeric($left) && is_numeric($right)) {
            return abs((float) $left - (float) $right) < 1e-9;
        }

        return trim((string) $left) === trim((string) $right);
    }
}
