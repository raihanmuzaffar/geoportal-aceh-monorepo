<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Strict allowlist DTO for House (rumah).
 * Detailed address and coordinates are withheld unless authorized detail view is requested.
 */
class HouseResource extends JsonResource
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
        $actor = $request->user();
        $allowSensitive = $this->includeSensitiveDetail && $actor && in_array($actor->role, ['admin', 'operator'], true);

        return array_merge([
            'id' => $this->id,
            'kode_rumah' => $this->kode_rumah,
            'has_coordinates' => $this->latitude !== null && $this->longitude !== null,
            'latitude' => $allowSensitive ? $this->latitude : null,
            'longitude' => $allowSensitive ? $this->longitude : null,
            'alamat_lengkap' => $allowSensitive ? $this->alamat_encrypted : null,
            'status_kepemilikan' => $this->status_kepemilikan,
            'kondisi_bangunan' => $this->kondisi_bangunan,
            'jenis_bangunan' => $this->jenis_bangunan,
            'jumlah_lantai' => $this->jumlah_lantai,
            'sumber_air_layak' => $this->sumber_air_layak,
            'sanitasi_layak' => $this->sanitasi_layak,
            'luas_bangunan_m2' => $this->luas_bangunan_m2,
            'tanggal_pendataan' => $this->tanggal_pendataan?->format('Y-m-d'),
            'sumber_data' => $this->sumber_data,
            'active_occupancies_count' => $this->active_occupancies_count ?? null,
            'occupancies' => $this->whenLoaded('occupancies', fn () => HouseOccupancyResource::collection($this->occupancies)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ], $this->resource->toRegionMetadata());
    }
}
