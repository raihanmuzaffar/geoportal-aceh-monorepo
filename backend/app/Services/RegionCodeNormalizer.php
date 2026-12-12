<?php

namespace App\Services;

/**
 * Shared administrative region code normalizer & BPS/Kemendagri crosswalk for Provinsi Aceh.
 * Preserves codes strictly as strings (never numeric/int) and never fabricates missing child codes.
 */
class RegionCodeNormalizer
{
    public const PROVINCE_CODE = '11';
    public const PROVINCE_NAME = 'Aceh';

    /**
     * Verified bijection between BPS 4-digit regency codes (1101-1175)
     * and Kemendagri dotted codes (11.01-11.75) for all 23 Kab/Kota in Aceh.
     *
     * @var array<string, array{bps: string, kemendagri: string, name: string, tipe: string}>
     */
    public const ACEH_REGENCIES = [
        '1101' => ['bps' => '1101', 'kemendagri' => '11.09', 'name' => 'Kabupaten Simeulue', 'tipe' => 'Kabupaten'],
        '1102' => ['bps' => '1102', 'kemendagri' => '11.10', 'name' => 'Kabupaten Aceh Singkil', 'tipe' => 'Kabupaten'],
        '1103' => ['bps' => '1103', 'kemendagri' => '11.01', 'name' => 'Kabupaten Aceh Selatan', 'tipe' => 'Kabupaten'],
        '1104' => ['bps' => '1104', 'kemendagri' => '11.02', 'name' => 'Kabupaten Aceh Tenggara', 'tipe' => 'Kabupaten'],
        '1105' => ['bps' => '1105', 'kemendagri' => '11.03', 'name' => 'Kabupaten Aceh Timur', 'tipe' => 'Kabupaten'],
        '1106' => ['bps' => '1106', 'kemendagri' => '11.04', 'name' => 'Kabupaten Aceh Tengah', 'tipe' => 'Kabupaten'],
        '1107' => ['bps' => '1107', 'kemendagri' => '11.05', 'name' => 'Kabupaten Aceh Barat', 'tipe' => 'Kabupaten'],
        '1108' => ['bps' => '1108', 'kemendagri' => '11.06', 'name' => 'Kabupaten Aceh Besar', 'tipe' => 'Kabupaten'],
        '1109' => ['bps' => '1109', 'kemendagri' => '11.07', 'name' => 'Kabupaten Pidie', 'tipe' => 'Kabupaten'],
        '1110' => ['bps' => '1110', 'kemendagri' => '11.11', 'name' => 'Kabupaten Bireuen', 'tipe' => 'Kabupaten'],
        '1111' => ['bps' => '1111', 'kemendagri' => '11.08', 'name' => 'Kabupaten Aceh Utara', 'tipe' => 'Kabupaten'],
        '1112' => ['bps' => '1112', 'kemendagri' => '11.12', 'name' => 'Kabupaten Aceh Barat Daya', 'tipe' => 'Kabupaten'],
        '1113' => ['bps' => '1113', 'kemendagri' => '11.13', 'name' => 'Kabupaten Gayo Lues', 'tipe' => 'Kabupaten'],
        '1114' => ['bps' => '1114', 'kemendagri' => '11.16', 'name' => 'Kabupaten Aceh Tamiang', 'tipe' => 'Kabupaten'],
        '1115' => ['bps' => '1115', 'kemendagri' => '11.15', 'name' => 'Kabupaten Nagan Raya', 'tipe' => 'Kabupaten'],
        '1116' => ['bps' => '1116', 'kemendagri' => '11.14', 'name' => 'Kabupaten Aceh Jaya', 'tipe' => 'Kabupaten'],
        '1117' => ['bps' => '1117', 'kemendagri' => '11.17', 'name' => 'Kabupaten Bener Meriah', 'tipe' => 'Kabupaten'],
        '1118' => ['bps' => '1118', 'kemendagri' => '11.18', 'name' => 'Kabupaten Pidie Jaya', 'tipe' => 'Kabupaten'],
        '1171' => ['bps' => '1171', 'kemendagri' => '11.71', 'name' => 'Kota Banda Aceh', 'tipe' => 'Kota'],
        '1172' => ['bps' => '1172', 'kemendagri' => '11.72', 'name' => 'Kota Sabang', 'tipe' => 'Kota'],
        '1173' => ['bps' => '1173', 'kemendagri' => '11.74', 'name' => 'Kota Langsa', 'tipe' => 'Kota'],
        '1174' => ['bps' => '1174', 'kemendagri' => '11.73', 'name' => 'Kota Lhokseumawe', 'tipe' => 'Kota'],
        '1175' => ['bps' => '1175', 'kemendagri' => '11.75', 'name' => 'Kota Subulussalam', 'tipe' => 'Kota'],
    ];

    /**
     * Normalize a raw region code without fabricating missing sub-levels.
     *
     * @return array{
     *     valid: bool,
     *     level: string,
     *     scheme: string,
     *     raw_code: string,
     *     normalized_code: ?string,
     *     bps_regency_code: ?string,
     *     kemendagri_regency_code: ?string,
     *     canonical_name: ?string,
     *     excel_truncated: bool,
     *     name_mismatch: bool,
     *     missing_parent: bool,
     *     reason: ?string
     * }
     */
    public function normalize(
        mixed $rawCode,
        ?string $schemeHint = null,
        ?string $regionName = null,
        mixed $parentProvinceCode = null,
    ): array {
        $rawStr = trim((string) ($rawCode ?? ''));
        if ($rawStr === '') {
            return $this->errorResult($rawStr, 'Region code kosong.');
        }

        if (preg_match('/[eE]/', $rawStr) === 1 || str_starts_with($rawStr, '-')) {
            return $this->errorResult($rawStr, 'Kode wilayah mengandung format numerik tidak valid.');
        }

        $missingParent = false;
        if ($parentProvinceCode !== null && trim((string) $parentProvinceCode) !== '') {
            $normParent = trim((string) $parentProvinceCode);
            if ($normParent !== self::PROVINCE_CODE) {
                $missingParent = true;
            }
        }

        // Exact Kemendagri dotted regency format: 11.XX or Excel-truncated 11.1 -> 11.10
        $excelTruncated = false;
        $hint = $schemeHint ? strtolower(trim($schemeHint)) : null;

        if (preg_match('/^(\d{2})\.(\d{1,2})$/', $rawStr, $m) === 1) {
            if ($m[1] !== self::PROVINCE_CODE) {
                return $this->errorResult($rawStr, "Kode provinsi Kemendagri bukan Aceh ({$m[1]}).", $missingParent);
            }
            $seg = $m[2];
            if (strlen($seg) === 1) {
                // Spreadsheet float export frequently truncates trailing zero (11.10 -> 11.1)
                $seg = $seg . '0';
                $excelTruncated = true;
            }
            $kemCode = $m[1] . '.' . $seg;
            $meta = $this->findByKemendagri($kemCode);
            if ($meta === null) {
                return $this->errorResult($rawStr, "Kode kabupaten/kota Kemendagri '{$kemCode}' tidak dikenal di Aceh.", $missingParent);
            }

            $nameMismatch = $this->checkNameMismatch($regionName, $meta['name']);

            return [
                'valid' => ! $nameMismatch && ! $missingParent,
                'level' => 'regency',
                'scheme' => 'kemendagri',
                'raw_code' => $rawStr,
                'normalized_code' => $meta['bps'],
                'bps_regency_code' => $meta['bps'],
                'kemendagri_regency_code' => $meta['kemendagri'],
                'canonical_name' => $meta['name'],
                'excel_truncated' => $excelTruncated,
                'name_mismatch' => $nameMismatch,
                'missing_parent' => $missingParent,
                'reason' => $nameMismatch
                    ? "Nama wilayah ('{$regionName}') tidak cocok dengan kode Kemendagri {$kemCode} ({$meta['name']})."
                    : ($missingParent ? 'Kode provinsi induk tidak sesuai dengan kode Aceh (11).' : null),
            ];
        }

        // Hierarchical district (11.XX.YY or 7-digit BPS) or village (11.XX.YY.ZZZZ or 10-digit BPS)
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{2})(?:\.(\d{4}))?$/', $rawStr, $m) === 1) {
            $kemReg = $m[1] . '.' . $m[2];
            $meta = $this->findByKemendagri($kemReg);
            if ($meta === null) {
                return $this->errorResult($rawStr, "Parent kabupaten/kota Kemendagri '{$kemReg}' tidak valid.", true);
            }
            $level = isset($m[4]) && $m[4] !== '' ? 'village' : 'district';

            return [
                'valid' => ! $missingParent,
                'level' => $level,
                'scheme' => 'kemendagri',
                'raw_code' => $rawStr,
                'normalized_code' => $rawStr,
                'bps_regency_code' => $meta['bps'],
                'kemendagri_regency_code' => $meta['kemendagri'],
                'canonical_name' => $meta['name'],
                'excel_truncated' => false,
                'name_mismatch' => false,
                'missing_parent' => $missingParent,
                'reason' => $missingParent ? 'Kode provinsi induk tidak cocok dengan Aceh (11).' : null,
            ];
        }

        // Exact BPS 4-digit regency code (or BPS 7-digit district / 10-digit village)
        if (preg_match('/^\d{4}$/', $rawStr) === 1) {
            if ($hint === 'kemendagri') {
                return $this->errorResult($rawStr, "Kode '{$rawStr}' tidak berformat Kemendagri (11.XX).", $missingParent);
            }
            $meta = self::ACEH_REGENCIES[$rawStr] ?? null;
            if ($meta === null) {
                return $this->errorResult($rawStr, "Kode wilayah BPS '{$rawStr}' tidak dikenal di Aceh.", $missingParent);
            }

            $nameMismatch = $this->checkNameMismatch($regionName, $meta['name']);

            return [
                'valid' => ! $nameMismatch && ! $missingParent,
                'level' => 'regency',
                'scheme' => 'bps',
                'raw_code' => $rawStr,
                'normalized_code' => $meta['bps'],
                'bps_regency_code' => $meta['bps'],
                'kemendagri_regency_code' => $meta['kemendagri'],
                'canonical_name' => $meta['name'],
                'excel_truncated' => false,
                'name_mismatch' => $nameMismatch,
                'missing_parent' => $missingParent,
                'reason' => $nameMismatch
                    ? "Potensi tabrakan kode BPS/Kemendagri: nama ('{$regionName}') tidak cocok dengan kode BPS {$rawStr} ({$meta['name']})."
                    : ($missingParent ? 'Kode provinsi induk tidak sesuai dengan Aceh (11).' : null),
            ];
        }

        if (preg_match('/^(\d{4})(\d{3})(?:\d{3})?$/', $rawStr, $m) === 1) {
            $meta = self::ACEH_REGENCIES[$m[1]] ?? null;
            if ($meta === null) {
                return $this->errorResult($rawStr, "Parent kabupaten/kota BPS '{$m[1]}' tidak valid.", true);
            }
            $level = strlen($rawStr) === 10 ? 'village' : 'district';

            return [
                'valid' => ! $missingParent,
                'level' => $level,
                'scheme' => 'bps',
                'raw_code' => $rawStr,
                'normalized_code' => $rawStr,
                'bps_regency_code' => $meta['bps'],
                'kemendagri_regency_code' => $meta['kemendagri'],
                'canonical_name' => $meta['name'],
                'excel_truncated' => false,
                'name_mismatch' => false,
                'missing_parent' => $missingParent,
                'reason' => $missingParent ? 'Kode provinsi induk tidak cocok dengan Aceh (11).' : null,
            ];
        }

        if ($rawStr === self::PROVINCE_CODE) {
            return [
                'valid' => true,
                'level' => 'province',
                'scheme' => 'bps',
                'raw_code' => $rawStr,
                'normalized_code' => self::PROVINCE_CODE,
                'bps_regency_code' => null,
                'kemendagri_regency_code' => null,
                'canonical_name' => self::PROVINCE_NAME,
                'excel_truncated' => false,
                'name_mismatch' => false,
                'missing_parent' => false,
                'reason' => null,
            ];
        }

        return $this->errorResult($rawStr, "Format kode wilayah '{$rawStr}' tidak sesuai standar BPS (4/7/10 digit) atau Kemendagri (11.XX).", $missingParent);
    }

    /**
     * Evaluate all region codes in a tabular dataset and summarize scheme/anomalies.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function summarizeDatasetRegions(
        array $rows,
        string $regionColumn,
        ?string $nameColumn = null,
        ?string $schemeHint = null,
        ?string $parentColumn = null,
    ): array {
        $schemes = [];
        $invalidCodes = [];
        $unknownCodes = [];
        $nameMismatches = [];
        $missingParents = [];
        $excelTruncated = [];
        $canonicalCodes = [];

        foreach ($rows as $index => $row) {
            $rawCode = trim((string) ($row[$regionColumn] ?? ''));
            if ($rawCode === '') {
                continue;
            }
            $nameVal = $nameColumn ? trim((string) ($row[$nameColumn] ?? '')) : null;
            $parentVal = $parentColumn ? ($row[$parentColumn] ?? null) : null;

            $res = $this->normalize($rawCode, $schemeHint, $nameVal !== '' ? $nameVal : null, $parentVal);
            if ($res['scheme'] !== 'unknown') {
                $schemes[$res['scheme']] = ($schemes[$res['scheme']] ?? 0) + 1;
            }
            if ($res['excel_truncated']) {
                $excelTruncated[$rawCode] = $res['kemendagri_regency_code'];
            }
            if ($res['normalized_code'] !== null) {
                $canonicalCodes[$res['normalized_code']] = true;
            }
            if (! $res['valid']) {
                $entry = [
                    'row' => $index + 2,
                    'raw_code' => $rawCode,
                    'reason' => $res['reason'],
                ];
                if ($res['name_mismatch']) {
                    $nameMismatches[] = $entry;
                } elseif ($res['missing_parent']) {
                    $missingParents[] = $entry;
                } elseif (str_contains((string) $res['reason'], 'tidak dikenal')) {
                    $unknownCodes[] = $entry;
                } else {
                    $invalidCodes[] = $entry;
                }
            }
        }

        return [
            'scheme_detected' => count($schemes) > 1 ? 'mixed' : (array_key_first($schemes) ?? 'unknown'),
            'scheme_counts' => $schemes,
            'unique_canonical_regions' => count($canonicalCodes),
            'canonical_codes_sample' => array_slice(array_keys($canonicalCodes), 0, 25),
            'invalid_region_codes' => $invalidCodes,
            'unknown_region_codes' => $unknownCodes,
            'region_name_mismatches' => $nameMismatches,
            'missing_parent_codes' => $missingParents,
            'excel_truncated_codes' => $excelTruncated,
        ];
    }

    /**
     * @return array{bps: string, kemendagri: string, name: string, tipe: string}|null
     */
    private function findByKemendagri(string $kemendagriCode): ?array
    {
        foreach (self::ACEH_REGENCIES as $item) {
            if ($item['kemendagri'] === $kemendagriCode) {
                return $item;
            }
        }

        return null;
    }

    private function checkNameMismatch(?string $suppliedName, string $canonicalName): bool
    {
        if ($suppliedName === null || trim($suppliedName) === '') {
            return false;
        }

        $clean = fn (string $v): string => trim((string) preg_replace(
            '/^(kabupaten|kabupatan|kab\.?|kota)\s+/i',
            '',
            strtolower(preg_replace('/\s+/', ' ', trim($v)) ?? ''),
        ));

        $a = $clean($suppliedName);
        $b = $clean($canonicalName);

        if ($a === '' || $b === '') {
            return false;
        }

        return $a !== $b;
    }

    private function errorResult(string $rawStr, string $reason, bool $missingParent = false): array
    {
        return [
            'valid' => false,
            'level' => 'unknown',
            'scheme' => 'unknown',
            'raw_code' => $rawStr,
            'normalized_code' => null,
            'bps_regency_code' => null,
            'kemendagri_regency_code' => null,
            'canonical_name' => null,
            'excel_truncated' => false,
            'name_mismatch' => false,
            'missing_parent' => $missingParent,
            'reason' => $reason,
        ];
    }
}
