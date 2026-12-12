<?php

namespace App\Services;

use RuntimeException;

/**
 * Provides keyed HMAC deterministic lookups and safe masking helpers for sensitive identifiers.
 * Never logs or exposes application key material.
 */
class SensitiveDataCipher
{
    /**
     * Generate a keyed HMAC-SHA256 digest for exact lookups on encrypted fields (NIK, Nomor KK).
     */
    public function hmacLookup(string $purpose, ?string $rawValue): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        $normalized = preg_replace('/\s+/', '', trim($rawValue)) ?? '';
        if ($normalized === '') {
            return null;
        }

        $appKey = (string) config('app.key');
        if ($appKey === '') {
            throw new RuntimeException('Application key is required for keyed identifier hashing.');
        }

        $derivedSubKey = hash_hmac('sha256', "geoportal-aceh:{$purpose}:lookup-v1", $appKey, true);

        return hash_hmac('sha256', $normalized, $derivedSubKey);
    }

    public function extractLastFour(?string $rawValue): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $rawValue) ?? '';
        if ($digits === '') {
            return null;
        }

        return substr($digits, -4);
    }

    public function maskLastFour(?string $last4, int $totalLength = 16): ?string
    {
        if ($last4 === null || $last4 === '') {
            return null;
        }

        $prefixLen = max(4, $totalLength - strlen($last4));

        return str_repeat('*', $prefixLen) . $last4;
    }

    /** @var array<int, string> */
    private const FORBIDDEN_PII_COLUMNS = [
        'nik', 'nomor_induk_kependudukan', 'nik_encrypted', 'nik_hmac', 'nik_pasien',
        'no_ktp', 'nomor_ktp',
        'nomor_kk', 'no_kk', 'nomor_kartu_keluarga', 'nomor_kk_encrypted', 'nomor_kk_hmac',
        'nama', 'nama_lengkap', 'nama_petani', 'nama_pasien', 'pasien_nama', 'nama_ibu_kandung', 'owner_name', 'patient_name',
        'identitas_pasien', 'identitas_individu', 'patient_identity',
        'tempat_lahir', 'tanggal_lahir', 'tgl_lahir',
        'alamat', 'alamat_ktp', 'alamat_domisili', 'koordinat_rumah',
        'telepon', 'no_telepon', 'telepon_hp', 'no_hp', 'email',
        'diagnosis', 'diagnosa', 'diagnosis_individu', 'diagnosis_awal', 'diagnosis_utama', 'patient_diagnosis',
        'pasien_id', 'id_pasien', 'kode_pasien', 'patient_id', 'patient_identifier',
        'no_rm', 'no_rekam_medis', 'nomor_rekam_medis', 'no_rekam_medis_pasien', 'rekam_medis', 'rekam_medik',
        'medical_record_number', 'medical_record_no', 'catatan_medis',
        'no_bpjs', 'nomor_bpjs', 'bpjs_id', 'kode_icd', 'icd10',
        'catatan_terbatas', 'dokumen_pendukung_ref', 'alasan_encrypted',
    ];

    /** @var array<int, string> */
    private const FORBIDDEN_PII_TOKENS = [
        'rekammedis',
        'rekammedik',
        'namapasien',
        'pasiennama',
        'idpasien',
        'kodepasien',
        'nikpasien',
        'identitaspasien',
        'identitasindividu',
        'patientid',
        'patientidentity',
        'nobpjs',
        'bpjsid',
        'noktp',
        'diagnosis',
        'diagnosa',
    ];

    public static function isForbiddenPiiColumn(string $column): bool
    {
        $lower = strtolower(trim($column));
        if (in_array($lower, self::FORBIDDEN_PII_COLUMNS, true)) {
            return true;
        }

        $normalized = (string) preg_replace('/[^a-z0-9]/', '', $lower);
        foreach (self::FORBIDDEN_PII_TOKENS as $token) {
            if (str_contains($normalized, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Assert that no disallowed PII key exists in an anonymous payload or ML dataset row.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertNoPiiKeys(array $payload): void
    {
        $stack = [$payload];
        while ($stack !== []) {
            $current = array_pop($stack);
            if (! is_array($current)) {
                continue;
            }
            foreach ($current as $key => $value) {
                if (is_string($key) && self::isForbiddenPiiColumn($key)) {
                    throw new RuntimeException("Blocked potentially sensitive PII key '{$key}' in anonymous output.");
                }
                if (is_array($value)) {
                    $stack[] = $value;
                }
            }
        }
    }
}
