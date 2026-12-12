<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssistanceTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kode_jenis' => $this->kode_jenis,
            'nama_jenis' => $this->nama_jenis,
            'kategori_bantuan' => $this->kategori_bantuan,
            'deskripsi' => $this->deskripsi,
            'status_aktif' => (bool) $this->status_aktif,
            'programs_count' => $this->programs_count ?? null,
        ];
    }
}
