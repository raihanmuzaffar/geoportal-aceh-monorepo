<?php

namespace App\Services;

use App\Models\AgricultureAnnualMetric;
use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\DisasterAnnualMetric;
use App\Models\EducationAnnualMetric;
use App\Models\HealthAnnualMetric;
use App\Models\PopulationAnnualMetric;
use App\Models\Regency;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Converts a validated dataset version into canonical annual sector metric rows.
 * Rows are mapped by canonical headers, region codes, year, and unit-aware
 * numeric columns. Invalid rows are reported, never replaced with zero.
 */
class AnnualMetricIngestionService
{
    /**
     * @var array<string, array{model: class-string<Model>, required_numeric: array<int, string>, numeric: array<int, string>, required_string: array<int, string>, string: array<int, string>}>
     */
    private const SPECS = [
        'kependudukan' => [
            'model' => PopulationAnnualMetric::class,
            'required_string' => ['kode_wilayah'],
            'required_numeric' => ['jumlah_penduduk'],
            'numeric' => [
                'jumlah_penduduk',
                'kepadatan_penduduk_per_km2',
                'laju_pertumbuhan_penduduk_persen',
                'jumlah_kelahiran',
                'jumlah_kematian',
                'migrasi_masuk',
                'migrasi_keluar',
            ],
            'string' => [],
        ],
        'pendidikan' => [
            'model' => EducationAnnualMetric::class,
            'required_string' => ['kode_wilayah'],
            'required_numeric' => ['jumlah_murid_sd', 'jumlah_murid_smp', 'jumlah_murid_sma'],
            'numeric' => [
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
                'jumlah_sekolah_sd',
                'jumlah_sekolah_smp',
                'jumlah_sekolah_sma',
                'jumlah_guru',
                'rasio_murid_guru',
            ],
            'string' => [],
        ],
        'kesehatan' => [
            'model' => HealthAnnualMetric::class,
            'required_string' => ['kode_wilayah'],
            'required_numeric' => [],
            'numeric' => [
                'jumlah_kasus_penyakit',
                'jumlah_faskes',
                'jumlah_tenaga_medis',
                'rasio_tenaga_medis_per_1000',
                'indeks_sanitasi',
                'cakupan_kia',
                'jumlah_penduduk',
            ],
            'string' => ['kategori_risiko'],
        ],
        'pertanian' => [
            'model' => AgricultureAnnualMetric::class,
            'required_string' => ['kode_wilayah', 'komoditas'],
            'required_numeric' => [],
            'numeric' => [
                'luas_tanam_ha',
                'luas_panen_ha',
                'luas_ha',
                'produksi_ton',
                'produktivitas',
                'curah_hujan_mm',
                'suhu_c',
            ],
            'string' => ['musim_tanam'],
        ],
        'kebencanaan' => [
            'model' => DisasterAnnualMetric::class,
            'required_string' => ['kode_wilayah', 'jenis_bencana'],
            'required_numeric' => ['jumlah_kejadian'],
            'numeric' => [
                'jumlah_kejadian',
                'kejadian_terverifikasi',
                'warga_terdampak',
                'korban_jiwa',
                'pengungsi',
                'latitude',
                'longitude',
            ],
            'string' => ['kategori_risiko', 'sumber_label'],
        ],
    ];

    private const RISK_CLASSES = ['Rendah', 'Sedang', 'Tinggi'];

    public function __construct(
        private readonly DatasetValidationService $validationService,
        private readonly RegionCodeNormalizer $regionNormalizer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function ingest(
        DatasetVersion $version,
        User $actor,
        bool $markVerified = false,
        bool $dryRun = false,
    ): array {
        $version->loadMissing('dataset');
        $sector = strtolower(trim((string) $version->dataset?->category));
        if (! isset(self::SPECS[$sector])) {
            throw new RuntimeException("Sektor dataset tidak didukung untuk ingest metrik: {$sector}.", 422);
        }

        $this->assertVersionMayBeIngested($version);

        if ($markVerified) {
            $this->assertVersionMayBeVerified($version);
        }

        $spec = self::SPECS[$sector];
        $parsed = $this->validationService->readRows($version);
        $sourceLabel = $this->resolveSourceLabel($version);
        $datasetId = (int) $version->dataset_id;
        $versionId = (int) $version->id;

        $summary = [
            'status' => $dryRun ? 'dry_run_ok' : 'ingested',
            'sector' => $sector,
            'dataset_version_id' => $versionId,
            'dataset_id' => $datasetId,
            'mark_verified' => $markVerified,
            'source' => $sourceLabel,
            'rows_processed' => 0,
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'conflicts' => 0,
            'anomalies' => [],
            'conflict_details' => [],
            'persisted' => false,
        ];

        DB::beginTransaction();
        try {
            foreach ($parsed['rows'] as $index => $row) {
                $rowNumber = $index + 2;
                $summary['rows_processed']++;

                $region = $this->regionNormalizer->normalize(
                    $row['kode_wilayah'] ?? null,
                    null,
                    isset($row['nama_wilayah']) ? (string) $row['nama_wilayah'] : null,
                );
                if (! $region['valid'] || $region['normalized_code'] === null) {
                    $this->skip($summary, $rowNumber, $region['reason'] ?? 'Kode wilayah tidak valid.');

                    continue;
                }

                $regency = Regency::query()
                    ->where('kode_kabupaten_kota', $region['normalized_code'])
                    ->first();
                if (! $regency) {
                    $this->skip($summary, $rowNumber, 'Kode wilayah tidak ditemukan pada master regencies.');

                    continue;
                }

                $year = $this->parseYear($row['tahun'] ?? null);
                if ($year === null) {
                    $this->skip($summary, $rowNumber, 'Tahun tidak valid atau berada di luar 1945-2100.');

                    continue;
                }

                $values = [
                    'regency_id' => (int) $regency->id,
                    'kode_wilayah' => (string) $region['normalized_code'],
                    'tahun' => $year,
                    'sumber_data' => $sourceLabel,
                    'dataset_version_id' => $versionId,
                ];
                $rowProblems = [];

                foreach ($spec['required_string'] as $column) {
                    if ($column === 'kode_wilayah') {
                        continue;
                    }
                    $raw = trim((string) ($row[$column] ?? ''));
                    if ($raw === '') {
                        $rowProblems[] = "{$column}: wajib diisi.";
                    } else {
                        $values[$column] = $raw;
                    }
                }

                foreach ($spec['numeric'] as $column) {
                    $parsedValue = $this->parseNumericValue($row[$column] ?? null);
                    if ($parsedValue === null) {
                        if (in_array($column, $spec['required_numeric'], true)) {
                            $rowProblems[] = "{$column}: nilai numerik wajib diisi.";
                        }

                        continue;
                    }
                    $values[$column] = $parsedValue;
                }

                foreach ($spec['string'] as $column) {
                    $raw = trim((string) ($row[$column] ?? ''));
                    if ($raw === '') {
                        continue;
                    }
                    if ($column === 'kategori_risiko') {
                        $canonical = ucfirst(strtolower($raw));
                        if (! in_array($canonical, self::RISK_CLASSES, true)) {
                            $rowProblems[] = "kategori_risiko: nilai '{$raw}' bukan kelas risiko yang diizinkan.";
                        } else {
                            $values[$column] = $canonical;
                        }

                        continue;
                    }
                    $values[$column] = $raw;
                }

                if ($sector === 'kesehatan' && ! $this->hasAnyHealthFeature($values)) {
                    $rowProblems[] = 'Minimal satu indikator kesehatan agregat wajib terisi.';
                }
                if ($sector === 'pertanian' && ! $this->hasAnyAgricultureFeature($values)) {
                    $rowProblems[] = 'Minimal satu indikator luas/produksi/produktivitas wajib terisi.';
                }
                if ($sector === 'kebencanaan' && ! empty($values['kategori_risiko'])
                    && empty($values['sumber_label'])) {
                    $rowProblems[] = 'sumber_label: label risiko wajib disertai sumber label resmi.';
                }

                if ($rowProblems !== []) {
                    $this->skip($summary, $rowNumber, implode(' ', $rowProblems));

                    continue;
                }

                $grainKey = $this->computeGrainKey($sector, $values);
                $values['grain_key'] = $grainKey;

                /** @var Model|null $existing */
                $existing = $spec['model']::query()->where('grain_key', $grainKey)->first();
                if ($existing === null) {
                    if (! $dryRun) {
                        $spec['model']::query()->create(array_merge($values, [
                            'is_verified' => $markVerified,
                            'created_by' => $actor->id,
                        ]));
                    }
                    $summary['created']++;

                    continue;
                }

                $conflictingFields = $this->conflictingFields($existing, $values);
                $existingVersion = $existing->getAttribute('dataset_version_id');
                if ($existing->getAttribute('is_verified')
                    && $existingVersion !== null
                    && (int) $existingVersion !== $versionId
                    && $conflictingFields !== []) {
                    $summary['conflicts']++;
                    $summary['conflict_details'][] = [
                        'row' => $rowNumber,
                        'grain_key' => $grainKey,
                        'fields' => $conflictingFields,
                        'existing_dataset_version_id' => (int) $existingVersion,
                        'incoming_dataset_version_id' => $versionId,
                    ];

                    continue;
                }

                if ($conflictingFields === [] && (! $markVerified || $existing->getAttribute('is_verified'))) {
                    $summary['unchanged']++;

                    continue;
                }

                if (! $dryRun) {
                    $update = $values;
                    if ($markVerified) {
                        $update['is_verified'] = true;
                    }
                    $existing->fill($update);
                    $existing->save();
                }
                $summary['updated']++;
            }

            if (! $dryRun) {
                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'action' => 'dataset.annual_metrics_ingested',
                    'auditable_type' => DatasetVersion::class,
                    'auditable_id' => $versionId,
                    'changes' => [
                        'sector' => $sector,
                        'created' => $summary['created'],
                        'updated' => $summary['updated'],
                        'skipped' => $summary['skipped'],
                        'conflicts' => $summary['conflicts'],
                        'mark_verified' => $markVerified,
                    ],
                ]);
            }

            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }

        $summary['persisted'] = ! $dryRun;
        $summary['anomalies'] = array_slice($summary['anomalies'], 0, 200);
        $summary['conflict_details'] = array_slice($summary['conflict_details'], 0, 200);

        return $summary;
    }

    private function assertVersionMayBeIngested(DatasetVersion $version): void
    {
        if (! is_string($version->stored_path) || trim($version->stored_path) === '') {
            throw new RuntimeException('Dataset version tidak memiliki berkas tersimpan.', 422);
        }

        if (! in_array($version->status, ['uploaded', 'validated', 'needs_review', 'approved', 'imported'], true)) {
            throw new RuntimeException("Status dataset version '{$version->status}' tidak dapat diingest menjadi metrik tahunan.", 422);
        }

        $latest = $version->validations()->orderByDesc('id')->first();
        if ($latest !== null && $latest->status === 'failed') {
            throw new RuntimeException('Dataset version gagal validasi; ingest metrik diblokir.', 422);
        }
    }

    private function assertVersionMayBeVerified(DatasetVersion $version): void
    {
        $latest = $version->validations()->orderByDesc('id')->first();
        $passed = $latest !== null && $latest->status === 'passed';

        if (! $passed || ! in_array($version->status, ['validated', 'approved', 'imported'], true)) {
            throw new RuntimeException(
                'Verifikasi metrik hanya boleh untuk dataset version berstatus tervalidasi dengan hasil validasi passed.',
                422,
            );
        }

        $meta = is_array($version->metadata) ? $version->metadata : [];
        $classification = $meta['provenance']['dataset_classification']
            ?? $meta['dataset_contract']['dataset_classification']
            ?? $meta['dataset_classification']
            ?? null;
        if (in_array($classification, [
            DatasetGovernanceService::CLASS_TEST_FIXTURE,
            DatasetGovernanceService::CLASS_SIMULATED,
        ], true)) {
            throw new RuntimeException(
                'Dataset fixture atau simulasi tidak boleh ditandai sebagai metrik terverifikasi resmi.',
                422,
            );
        }
    }

    private function resolveSourceLabel(DatasetVersion $version): string
    {
        $meta = is_array($version->metadata) ? $version->metadata : [];
        $provenance = is_array($meta['provenance'] ?? null) ? $meta['provenance'] : [];
        $candidate = $provenance['source_organization']
            ?? $provenance['source_dataset_name']
            ?? $version->dataset?->source
            ?? $version->dataset?->title
            ?? 'Sumber tidak tercatat';

        return mb_substr(trim((string) $candidate), 0, 180);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function hasAnyHealthFeature(array $values): bool
    {
        foreach ([
            'jumlah_kasus_penyakit',
            'jumlah_faskes',
            'jumlah_tenaga_medis',
            'rasio_tenaga_medis_per_1000',
            'indeks_sanitasi',
            'cakupan_kia',
            'jumlah_penduduk',
        ] as $column) {
            if (isset($values[$column]) && $values[$column] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function hasAnyAgricultureFeature(array $values): bool
    {
        foreach (['luas_tanam_ha', 'luas_panen_ha', 'luas_ha', 'produksi_ton', 'produktivitas'] as $column) {
            if (isset($values[$column]) && $values[$column] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function computeGrainKey(string $sector, array $values): string
    {
        $region = (string) $values['kode_wilayah'];
        $year = (int) $values['tahun'];

        return match ($sector) {
            'pertanian' => sprintf(
                '%s:%d:%s:%s',
                $region,
                $year,
                strtolower(trim((string) $values['komoditas'])),
                strtolower(trim((string) ($values['musim_tanam'] ?? 'tahunan'))) ?: 'tahunan',
            ),
            'kebencanaan' => sprintf(
                '%s:%d:%s',
                $region,
                $year,
                strtolower(trim((string) $values['jenis_bencana'])),
            ),
            default => sprintf('%s:%d', $region, $year),
        };
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return array<int, string>
     */
    private function conflictingFields(Model $existing, array $incoming): array
    {
        $conflicts = [];
        foreach ($incoming as $field => $value) {
            if (in_array($field, ['dataset_version_id', 'sumber_data', 'grain_key', 'regency_id', 'kode_wilayah', 'tahun'], true)) {
                continue;
            }
            $current = $existing->getAttribute($field);
            if ($current === null || $value === null) {
                continue;
            }
            if (is_numeric($current) && is_numeric($value)) {
                if (abs((float) $current - (float) $value) > 1e-9) {
                    $conflicts[] = $field;
                }

                continue;
            }
            if (trim((string) $current) !== trim((string) $value)) {
                $conflicts[] = $field;
            }
        }

        return $conflicts;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function skip(array &$summary, int $rowNumber, string $reason): void
    {
        $summary['skipped']++;
        $summary['anomalies'][] = ['row' => $rowNumber, 'reason' => $reason];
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
}
