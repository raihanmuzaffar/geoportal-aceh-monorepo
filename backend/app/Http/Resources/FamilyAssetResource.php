<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FamilyAssetResource extends JsonResource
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

        return [
            'id' => $this->id,
            'keluarga_id' => $this->keluarga_id,
            'kode_aset' => $this->kode_aset,
            'nama_aset' => $this->nama_aset,
            'kategori' => $this->kategori,
            'jumlah' => $this->jumlah,
            'nilai_estimasi' => $allowSensitive ? $this->nilai_estimasi : null,
            'has_nilai_estimasi' => $this->nilai_estimasi !== null,
            'status_kepemilikan' => $this->status_kepemilikan,
            'tanggal_pendataan' => $this->tanggal_pendataan?->format('Y-m-d'),
            'sumber_data' => $this->sumber_data,
            'keterangan_terbatas' => $allowSensitive ? $this->keterangan_terbatas_encrypted : null,
            'status_aktif' => (bool) $this->status_aktif,
            'details_count' => $this->details_count ?? null,
            'keluarga' => $this->whenLoaded('family', fn () => $this->family ? array_merge([
                'id' => $this->family->id,
                'kode_keluarga' => $this->family->kode_keluarga,
            ], $this->family->toRegionMetadata()) : null),
            'details' => $this->whenLoaded('details', fn () => AssetDetailResource::collection($this->details)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
