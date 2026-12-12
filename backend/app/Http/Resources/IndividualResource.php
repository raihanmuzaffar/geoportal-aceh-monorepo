<?php

namespace App\Http\Resources;

use App\Services\SensitiveDataCipher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Strict allowlist DTO for Individual (individu).
 * Never exposes plaintext NIK, full birth date, or detailed KTP address by default.
 */
class IndividualResource extends JsonResource
{
    public function __construct($resource, private readonly bool $includeSensitiveDetail = false)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cipher = app(SensitiveDataCipher::class);
        $actor = $request->user();
        $allowSensitive = $this->includeSensitiveDetail && $actor && in_array($actor->role, ['admin', 'operator'], true);

        return array_merge([
            'id' => $this->id,
            'kode_individu' => $this->kode_individu,
            'nama_lengkap' => $this->nama_lengkap,
            'has_nik' => $this->nik_hmac !== null,
            'nik_masked' => $this->nik_last4 ? $cipher->maskLastFour($this->nik_last4, 16) : null,
            'jenis_kelamin' => $this->jenis_kelamin,
            'tahun_lahir' => $this->tahun_lahir,
            'status_perkawinan' => $this->status_perkawinan,
            'pekerjaan' => $this->pekerjaan,
            'jenjang_pendidikan_id' => $this->jenjang_pendidikan_id,
            'jenjang_pendidikan' => $this->whenLoaded('educationLevel', fn () => $this->educationLevel ? [
                'id' => $this->educationLevel->id,
                'kode_jenjang' => $this->educationLevel->kode_jenjang,
                'nama_jenjang' => $this->educationLevel->nama_jenjang,
            ] : null),
            'pendidikan_terakhir' => $this->pendidikan_terakhir,
            'status_aktif' => (bool) $this->status_aktif,
            'tanggal_pendataan' => $this->tanggal_pendataan?->format('Y-m-d'),
            'sumber_data' => $this->sumber_data,
            'active_family' => $this->whenLoaded('activeFamilyMembership', fn () => $this->activeFamilyMembership ? [
                'membership_id' => $this->activeFamilyMembership->id,
                'keluarga_id' => $this->activeFamilyMembership->keluarga_id,
                'kode_keluarga' => $this->activeFamilyMembership->family?->kode_keluarga,
                'hubungan_kepala_keluarga' => $this->activeFamilyMembership->hubungan_kepala_keluarga,
                'started_at' => $this->activeFamilyMembership->started_at?->format('Y-m-d'),
            ] : null),
            'tempat_lahir' => $allowSensitive ? $this->tempat_lahir_encrypted : null,
            'tanggal_lahir' => $allowSensitive ? $this->tanggal_lahir_encrypted : null,
            'alamat_ktp' => $allowSensitive ? $this->alamat_ktp_encrypted : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ], $this->resource->toRegionMetadata());
    }
}
