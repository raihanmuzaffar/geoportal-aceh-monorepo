<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssetDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $actor = $request->user();
        $allowSensitive = $actor && in_array($actor->role, ['admin', 'operator'], true);

        return [
            'id' => $this->id,
            'aset_keluarga_id' => $this->aset_keluarga_id,
            'jenis_perubahan' => $this->jenis_perubahan,
            'spesifikasi_ringkas' => $this->spesifikasi_ringkas,
            'jumlah_sebelumnya' => $this->jumlah_sebelumnya,
            'jumlah_sesudah' => $this->jumlah_sesudah,
            'nilai_sebelumnya' => $allowSensitive ? $this->nilai_sebelumnya : null,
            'nilai_sesudah' => $allowSensitive ? $this->nilai_sesudah : null,
            'tanggal_pencatatan' => $this->tanggal_pencatatan?->format('Y-m-d'),
            'sumber_data' => $this->sumber_data,
            'keterangan_terbatas' => $allowSensitive ? $this->keterangan_terbatas_encrypted : null,
            'recorded_by' => $this->recorded_by,
        ];
    }
}
