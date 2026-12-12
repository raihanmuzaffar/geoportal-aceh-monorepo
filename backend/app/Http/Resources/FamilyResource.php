<?php

namespace App\Http\Resources;

use App\Services\SensitiveDataCipher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Strict allowlist DTO for Family (keluarga).
 * Never returns raw encrypted Nomor KK, address, or restricted notes by default.
 */
class FamilyResource extends JsonResource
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
        $rawKkLast4 = null;
        if ($allowSensitive && $this->nomor_kk_encrypted) {
            $rawKkLast4 = $cipher->extractLastFour($this->nomor_kk_encrypted);
        }

        return array_merge([
            'id' => $this->id,
            'kode_keluarga' => $this->kode_keluarga,
            'has_nomor_kk' => $this->nomor_kk_hmac !== null,
            'nomor_kk_masked' => $rawKkLast4 ? $cipher->maskLastFour($rawKkLast4, 16) : null,
            'kepala_keluarga_id' => $this->kepala_keluarga_id,
            'kepala_keluarga' => $this->whenLoaded('headOfFamily', fn () => $this->headOfFamily ? [
                'id' => $this->headOfFamily->id,
                'kode_individu' => $this->headOfFamily->kode_individu,
                'nama_lengkap' => $this->headOfFamily->nama_lengkap,
            ] : null),
            'status_keluarga' => $this->status_keluarga,
            'tanggal_pendataan' => $this->tanggal_pendataan?->format('Y-m-d'),
            'sumber_data' => $this->sumber_data,
            'active_members_count' => $this->active_members_count ?? null,
            'assets_count' => $this->assets_count ?? null,
            'active_house' => $this->whenLoaded('activeOccupancy', fn () => $this->activeOccupancy ? [
                'occupancy_id' => $this->activeOccupancy->id,
                'rumah_id' => $this->activeOccupancy->rumah_id,
                'kode_rumah' => $this->activeOccupancy->house?->kode_rumah,
                'kondisi_bangunan' => $this->activeOccupancy->house?->kondisi_bangunan,
                'started_at' => $this->activeOccupancy->started_at?->format('Y-m-d'),
            ] : null),
            'members' => $this->whenLoaded('members', fn () => FamilyMemberResource::collection($this->members)),
            'alamat_domisili' => $allowSensitive ? $this->alamat_domisili_encrypted : null,
            'catatan_terbatas' => $allowSensitive ? $this->catatan_terbatas_encrypted : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ], $this->resource->toRegionMetadata());
    }
}
