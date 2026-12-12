<?php

namespace App\Services;

use App\Models\MlTarget;
use InvalidArgumentException;

/**
 * Authoritative dataset requirements, schema metadata, and CSV/XLSX template builder per canonical ML target.
 */
class DatasetTemplateService
{
    public function __construct(
        private readonly MlPipelineRegistry $registry,
        private readonly DatasetGovernanceService $governance,
        private readonly XlsxSpreadsheetService $xlsx,
    ) {}

    /**
     * Return structured requirements and template specification for canonical ML targets.
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalog(?string $sectorFilter = null, ?string $targetFilter = null): array
    {
        $canonicalSlugs = [
            'population_cluster',
            'population_forecast',
            'education_indicator_rf',
            'agriculture_region_cluster',
            'health_region_cluster',
            'disaster_risk_classification',
        ];

        $targetsBySlug = MlTarget::query()
            ->with('sector')
            ->whereIn('slug', $canonicalSlugs)
            ->get()
            ->keyBy('slug');

        $out = [];
        foreach ($canonicalSlugs as $slug) {
            $spec = $this->buildTargetSpec($slug, $targetsBySlug->get($slug));
            if ($sectorFilter && $spec['sector'] !== strtolower(trim($sectorFilter))) {
                continue;
            }
            if ($targetFilter && $spec['target_slug'] !== trim($targetFilter)) {
                continue;
            }
            $out[] = $spec;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function forTarget(string $targetSlug): array
    {
        $items = $this->catalog(null, $targetSlug);
        if ($items === []) {
            throw new InvalidArgumentException("Template dataset untuk target '{$targetSlug}' tidak ditemukan.");
        }

        return $items[0];
    }

    public function renderCsv(string $targetSlug): string
    {
        $spec = $this->forTarget($targetSlug);
        $headers = $spec['template_headers'];
        $sampleRows = $spec['format_example_rows'];

        $lines = [implode(',', array_map([$this, 'escapeCsvCell'], $headers))];
        foreach ($sampleRows as $row) {
            $cells = [];
            foreach ($headers as $col) {
                $cells[] = $this->escapeCsvCell($row[$col] ?? '');
            }
            $lines[] = implode(',', $cells);
        }

        return "\xEF\xBB\xBF" . implode("\n", $lines) . "\n";
    }

    public function renderXlsx(string $targetSlug): string
    {
        $spec = $this->forTarget($targetSlug);
        $headers = $spec['template_headers'];
        $dataRows = [];

        foreach ($spec['format_example_rows'] as $row) {
            $line = [];
            foreach ($headers as $col) {
                $line[] = $row[$col] ?? null;
            }
            $dataRows[] = $line;
        }

        $guideRows = [
            ['PERINGATAN FORMAT TEMPLATE', 'WAJIB DIBACA', 'CONTOH FORMAT (BUKAN DATA RESMI BPS/DINAS)', '', '', '', $spec['format_example_notice']],
        ];
        foreach ($spec['column_specs'] as $colSpec) {
            $guideRows[] = [
                $colSpec['name'],
                $colSpec['required'] ? 'WAJIB' : 'OPSIONAL',
                $colSpec['role'],
                $colSpec['dtype'],
                $colSpec['unit'] ?? '-',
                $colSpec['validation_rule'],
                $colSpec['description'],
            ];
        }

        return $this->xlsx->buildXlsxBinary([
            [
                'name' => 'data_template',
                'headers' => $headers,
                'rows' => $dataRows,
            ],
            [
                'name' => 'panduan_kolom',
                'headers' => ['nama_kolom', 'status', 'peran', 'tipe_data', 'satuan', 'aturan_validasi', 'keterangan'],
                'rows' => $guideRows,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTargetSpec(string $targetSlug, ?MlTarget $targetModel): array
    {
        $sectorSlug = match ($targetSlug) {
            'population_cluster', 'population_forecast' => 'kependudukan',
            'education_indicator_rf' => 'pendidikan',
            'agriculture_region_cluster' => 'pertanian',
            'health_region_cluster' => 'kesehatan',
            'disaster_risk_classification' => 'kebencanaan',
            default => throw new InvalidArgumentException("Target '{$targetSlug}' tidak didukung."),
        };

        $pipeline = $this->registry->get($sectorSlug, $targetSlug) ?? [];
        $schema = config("datasets.target_schemas.{$targetSlug}")
            ?? config("datasets.schemas.{$sectorSlug}", []);
        $targetDict = $this->governance->targetDictionary($targetSlug);
        $featureDict = collect($this->governance->featureDictionary($targetSlug))->keyBy('feature_name');

        $requiredCols = array_values($schema['required_columns'] ?? []);
        $targetAnyOf = array_values($schema['target_any_of'] ?? []);
        $atLeastOne = array_values($schema['at_least_one_column'] ?? []);
        $numericCols = array_values($schema['numeric_columns'] ?? []);
        $integerCols = array_values($schema['integer_columns'] ?? []);
        $positiveCols = array_values($schema['positive_columns'] ?? []);
        $nonNegativeCols = array_values($schema['non_negative_columns'] ?? []);
        $leakageCols = array_values($schema['forbidden_leakage_columns'] ?? []);

        $templateDefs = $this->templateColumnsAndExamples($targetSlug);
        $columnSpecs = [];
        foreach ($templateDefs['columns'] as $colName => $meta) {
            $isRequired = in_array($colName, $requiredCols, true);
            $isTarget = $colName === ($schema['target_column'] ?? null) || in_array($colName, $targetAnyOf, true);
            $isNumeric = in_array($colName, $numericCols, true);
            $isInt = in_array($colName, $integerCols, true);
            $ruleParts = [];
            if ($isRequired) {
                $ruleParts[] = 'Wajib ada & tidak kosong';
            } elseif ($isTarget) {
                $ruleParts[] = 'Salah satu target supervised wajib terisi';
            }
            if ($isInt) {
                $ruleParts[] = 'Bilangan bulat';
            } elseif ($isNumeric) {
                $ruleParts[] = 'Numerik';
            }
            if (in_array($colName, $positiveCols, true)) {
                $ruleParts[] = '> 0';
            } elseif (in_array($colName, $nonNegativeCols, true)) {
                $ruleParts[] = '>= 0';
            }
            if (isset($meta['rule'])) {
                $ruleParts[] = $meta['rule'];
            }

            $dictEntry = $featureDict->get($colName);
            $columnSpecs[] = [
                'name' => $colName,
                'role' => $isTarget ? 'target' : ($meta['role'] ?? ($isNumeric ? 'feature' : 'identifier')),
                'required' => $isRequired,
                'dtype' => $meta['dtype'] ?? ($isInt ? 'integer' : ($isNumeric ? 'float' : 'string')),
                'unit' => $meta['unit'] ?? ($dictEntry['unit'] ?? null),
                'validation_rule' => implode('; ', $ruleParts) ?: 'Opsional',
                'description' => $meta['description'] ?? ($dictEntry['definition'] ?? "Kolom {$colName} untuk target {$targetSlug}."),
            ];
        }

        $optionalCols = array_values(array_filter(
            array_keys($templateDefs['columns']),
            fn (string $c) => ! in_array($c, $requiredCols, true) && ! in_array($c, $targetAnyOf, true),
        ));

        return [
            'sector' => $sectorSlug,
            'sector_name' => $targetModel?->sector?->name ?? ucfirst($sectorSlug),
            'target_slug' => $targetSlug,
            'target_name' => $targetModel?->name ?? ($pipeline['model_name'] ?? $targetSlug),
            'task_type' => $targetModel?->task_type ?? ($pipeline['task_type'] ?? 'unknown'),
            'algorithms' => $pipeline['algorithms'] ?? ($targetModel?->algorithms ?? []),
            'supported_formats' => config('datasets.allowed_extensions', ['csv', 'xlsx', 'json', 'geojson']),
            'max_upload_bytes' => (int) config('datasets.max_upload_bytes', 20_971_520),
            'min_rows' => (int) ($pipeline['min_rows'] ?? $schema['min_rows'] ?? 4),
            'min_complete_numeric' => (int) ($schema['min_complete_numeric'] ?? 0),
            'min_rows_per_region' => (int) ($schema['min_rows_per_region'] ?? 0),
            'required_columns' => $requiredCols,
            'target_columns_any_of' => $targetAnyOf,
            'at_least_one_feature_column' => $atLeastOne,
            'optional_columns' => $optionalCols,
            'forbidden_pii_columns' => [
                'nik', 'nomor_induk_kependudukan', 'no_kk', 'nomor_kk', 'nama_lengkap',
                'nama_pasien', 'nama_petani', 'alamat', 'telepon', 'email', 'diagnosis',
            ],
            'forbidden_leakage_columns' => $leakageCols,
            'source_reference' => $targetDict['calculation_methodology'] ?? 'Metadata sumber resmi instansi wajib terverifikasi',
            'validation_rules' => array_values(array_filter([
                'Minimal ' . (int) ($pipeline['min_rows'] ?? $schema['min_rows'] ?? 4) . ' baris observasi lengkap.',
                ! empty($schema['region_column']) ? 'Kode wilayah Aceh wajib mengikuti standar BPS 4 digit (1101..1175) atau Kemendagri 11.XX.' : null,
                (int) ($schema['min_complete_numeric'] ?? 0) > 0 ? "Minimal {$schema['min_complete_numeric']} fitur numerik lengkap tanpa missing (tidak diisi 0 otomatis)." : null,
                (int) ($schema['min_rows_per_region'] ?? 0) > 0 ? "Deret waktu per wilayah membutuhkan minimal {$schema['min_rows_per_region']} tahun berurutan tanpa celah atau duplikasi tahun." : null,
                $targetAnyOf !== [] ? 'Salah satu kolom target supervised (' . implode(', ', $targetAnyOf) . ') wajib tersedia dan terisi.' : null,
                $leakageCols !== [] ? 'Dilarang menyertakan kolom dampak pasca-kejadian (leakage): ' . implode(', ', $leakageCols) . '.' : null,
                'Wajib bebas PII (NIK/KK/nama individu/alamat/telepon/email/diagnosis).',
            ])),
            'template_headers' => array_keys($templateDefs['columns']),
            'column_specs' => $columnSpecs,
            'format_example_rows' => $templateDefs['example_rows'],
            'format_example_is_synthetic' => true,
            'format_example_notice' => 'CONTOH FORMAT TEMPLATE (BUKAN DATA STATISTIK RESMI): Nilai pada baris contoh hanya mengilustrasikan tipe data dan format kolom. Ganti dengan data resmi instansi sebelum validasi dan training.',
            'download_urls' => [
                'csv' => "/api/v1/datasets/templates/{$targetSlug}/download?format=csv",
                'xlsx' => "/api/v1/datasets/templates/{$targetSlug}/download?format=xlsx",
            ],
        ];
    }

    /**
     * Clearly labeled structural format examples per canonical target (strictly non-official placeholders).
     *
     * @return array{columns: array<string, array<string, mixed>>, example_rows: array<int, array<string, mixed>>}
     */
    private function templateColumnsAndExamples(string $targetSlug): array
    {
        return match ($targetSlug) {
            'population_cluster' => [
                'columns' => [
                    'kode_wilayah' => ['role' => 'identifier', 'dtype' => 'string (4 digit BPS)', 'unit' => 'kode wilayah', 'rule' => '1101..1175'],
                    'nama_wilayah' => ['role' => 'identifier', 'dtype' => 'string', 'unit' => 'nama daerah'],
                    'jumlah_penduduk' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'jiwa'],
                    'kepadatan_penduduk_per_km2' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'jiwa/km2'],
                    'laju_pertumbuhan_penduduk_persen' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'persen'],
                ],
                'example_rows' => [
                    [
                        'kode_wilayah' => '1101',
                        'nama_wilayah' => 'CONTOH_FORMAT_WILAYAH_A',
                        'jumlah_penduduk' => 100000,
                        'kepadatan_penduduk_per_km2' => 50.5,
                        'laju_pertumbuhan_penduduk_persen' => 1.25,
                    ],
                ],
            ],
            'population_forecast' => [
                'columns' => [
                    'kode_wilayah' => ['role' => 'identifier', 'dtype' => 'string (4 digit BPS)', 'unit' => 'kode wilayah', 'rule' => '1101..1175'],
                    'nama_wilayah' => ['role' => 'identifier', 'dtype' => 'string', 'unit' => 'nama daerah'],
                    'tahun' => ['role' => 'time_index', 'dtype' => 'integer', 'unit' => 'tahun YYYY', 'rule' => '>= 6 tahun berurutan'],
                    'jumlah_penduduk' => ['role' => 'target', 'dtype' => 'integer', 'unit' => 'jiwa'],
                    'kepadatan_penduduk_per_km2' => ['role' => 'exogenous_optional', 'dtype' => 'float', 'unit' => 'jiwa/km2'],
                    'laju_pertumbuhan_penduduk_persen' => ['role' => 'exogenous_optional', 'dtype' => 'float', 'unit' => 'persen'],
                ],
                'example_rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'CONTOH_FORMAT_DERET_WAKTU',
                        'tahun' => 2019,
                        'jumlah_penduduk' => 200000,
                        'kepadatan_penduduk_per_km2' => 3000.0,
                        'laju_pertumbuhan_penduduk_persen' => 1.1,
                    ],
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'CONTOH_FORMAT_DERET_WAKTU',
                        'tahun' => 2020,
                        'jumlah_penduduk' => 202200,
                        'kepadatan_penduduk_per_km2' => 3033.0,
                        'laju_pertumbuhan_penduduk_persen' => 1.1,
                    ],
                ],
            ],
            'education_indicator_rf' => [
                'columns' => [
                    'kode_wilayah' => ['role' => 'identifier', 'dtype' => 'string (4 digit BPS)', 'unit' => 'kode wilayah'],
                    'nama_wilayah' => ['role' => 'identifier', 'dtype' => 'string', 'unit' => 'nama daerah'],
                    'tahun' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'tahun YYYY'],
                    'jumlah_sekolah_sd' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'unit'],
                    'jumlah_sekolah_smp' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'unit'],
                    'jumlah_sekolah_sma' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'unit'],
                    'jumlah_murid_sd' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'orang'],
                    'jumlah_murid_smp' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'orang'],
                    'jumlah_murid_sma' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'orang'],
                    'jumlah_guru' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'orang'],
                    'persen_ruang_baik' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'persen'],
                    'rasio_murid_guru' => ['role' => 'target', 'dtype' => 'float', 'unit' => 'rasio murid/guru'],
                    'kategori_kondisi_pendidikan' => ['role' => 'target_optional', 'dtype' => 'string (Baik|Sedang|Kurang)', 'unit' => 'kelas kategori'],
                ],
                'example_rows' => [
                    [
                        'kode_wilayah' => '1101',
                        'nama_wilayah' => 'CONTOH_FORMAT_PENDIDIKAN',
                        'tahun' => 2024,
                        'jumlah_sekolah_sd' => 100,
                        'jumlah_sekolah_smp' => 40,
                        'jumlah_sekolah_sma' => 20,
                        'jumlah_murid_sd' => 12000,
                        'jumlah_murid_smp' => 5000,
                        'jumlah_murid_sma' => 3000,
                        'jumlah_guru' => 1500,
                        'persen_ruang_baik' => 75.0,
                        'rasio_murid_guru' => 13.33,
                        'kategori_kondisi_pendidikan' => 'Sedang',
                    ],
                ],
            ],
            'agriculture_region_cluster' => [
                'columns' => [
                    'kode_wilayah' => ['role' => 'identifier', 'dtype' => 'string (4 digit BPS)', 'unit' => 'kode wilayah'],
                    'nama_wilayah' => ['role' => 'identifier', 'dtype' => 'string', 'unit' => 'nama daerah'],
                    'tahun' => ['role' => 'feature_optional', 'dtype' => 'integer', 'unit' => 'tahun YYYY'],
                    'luas_tanam_ha' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'hektar'],
                    'luas_panen_ha' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'hektar'],
                    'produksi_ton' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'ton'],
                    'produktivitas' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'kuintal/ha atau ton/ha'],
                    'curah_hujan_mm' => ['role' => 'feature_optional', 'dtype' => 'float', 'unit' => 'mm'],
                    'suhu_c' => ['role' => 'feature_optional', 'dtype' => 'float', 'unit' => 'Celsius'],
                ],
                'example_rows' => [
                    [
                        'kode_wilayah' => '1108',
                        'nama_wilayah' => 'CONTOH_FORMAT_PERTANIAN',
                        'tahun' => 2024,
                        'luas_tanam_ha' => 1500.0,
                        'luas_panen_ha' => 1400.0,
                        'produksi_ton' => 7000.0,
                        'produktivitas' => 5.0,
                        'curah_hujan_mm' => 2100.0,
                        'suhu_c' => 27.5,
                    ],
                ],
            ],
            'health_region_cluster' => [
                'columns' => [
                    'kode_wilayah' => ['role' => 'identifier', 'dtype' => 'string (4 digit BPS)', 'unit' => 'kode wilayah'],
                    'nama_wilayah' => ['role' => 'identifier', 'dtype' => 'string', 'unit' => 'nama daerah'],
                    'tahun' => ['role' => 'feature_optional', 'dtype' => 'integer', 'unit' => 'tahun YYYY'],
                    'jumlah_faskes' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'unit faskes'],
                    'jumlah_tenaga_medis' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'orang'],
                    'jumlah_kasus_penyakit' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'kasus'],
                    'indeks_sanitasi' => ['role' => 'feature_optional', 'dtype' => 'float', 'unit' => 'persen/indeks'],
                    'cakupan_kia' => ['role' => 'feature_optional', 'dtype' => 'float', 'unit' => 'persen'],
                    'jumlah_penduduk' => ['role' => 'feature_optional', 'dtype' => 'integer', 'unit' => 'jiwa'],
                ],
                'example_rows' => [
                    [
                        'kode_wilayah' => '1171',
                        'nama_wilayah' => 'CONTOH_FORMAT_KESEHATAN',
                        'tahun' => 2023,
                        'jumlah_faskes' => 15,
                        'jumlah_tenaga_medis' => 450,
                        'jumlah_kasus_penyakit' => 120,
                        'indeks_sanitasi' => 82.0,
                        'cakupan_kia' => 88.5,
                        'jumlah_penduduk' => 250000,
                    ],
                ],
            ],
            'disaster_risk_classification' => [
                'columns' => [
                    'kode_wilayah' => ['role' => 'identifier_optional', 'dtype' => 'string (4 digit BPS)', 'unit' => 'kode wilayah'],
                    'nama_wilayah' => ['role' => 'identifier_optional', 'dtype' => 'string', 'unit' => 'nama daerah'],
                    'tanggal_kejadian' => ['role' => 'time_optional', 'dtype' => 'date (YYYY-MM-DD)', 'unit' => 'ISO-8601'],
                    'latitude' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'derajat WGS84 (-0.5..6.6)'],
                    'longitude' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'derajat WGS84 (94.0..99.5)'],
                    'jenis_bencana' => ['role' => 'feature', 'dtype' => 'string', 'unit' => 'kategori kejadian'],
                    'elevasi_m' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'meter dpl'],
                    'kemiringan_lereng_deg' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'derajat'],
                    'curah_hujan_mm' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'mm'],
                    'jarak_sungai_km' => ['role' => 'feature', 'dtype' => 'float', 'unit' => 'km'],
                    'frekuensi_historis' => ['role' => 'feature', 'dtype' => 'integer', 'unit' => 'kejadian/tahun'],
                    'bulan' => ['role' => 'feature', 'dtype' => 'integer (1..12)', 'unit' => 'bulan'],
                    'kategori_risiko' => ['role' => 'target', 'dtype' => 'string (Rendah|Sedang|Tinggi)', 'unit' => 'kelas risiko'],
                ],
                'example_rows' => [
                    [
                        'kode_wilayah' => '1106',
                        'nama_wilayah' => 'CONTOH_FORMAT_KEBENCANAAN',
                        'tanggal_kejadian' => '2024-01-15',
                        'latitude' => 5.5483,
                        'longitude' => 95.3238,
                        'jenis_bencana' => 'CONTOH_JENIS_BANJIR',
                        'elevasi_m' => 12.0,
                        'kemiringan_lereng_deg' => 3.5,
                        'curah_hujan_mm' => 185.0,
                        'jarak_sungai_km' => 0.8,
                        'frekuensi_historis' => 3,
                        'bulan' => 1,
                        'kategori_risiko' => 'Sedang',
                    ],
                ],
            ],
        };
    }

    private function escapeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        $trimmed = ltrim($str);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($trimmed)) {
            $str = "'" . $str;
        }
        if (str_contains($str, ',') || str_contains($str, '"') || str_contains($str, "\n")) {
            return '"' . str_replace('"', '""', $str) . '"';
        }

        return $str;
    }
}
