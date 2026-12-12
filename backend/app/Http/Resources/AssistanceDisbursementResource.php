<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssistanceDisbursementResource extends JsonResource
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
            'bantuan_sosial_id' => $this->bantuan_sosial_id,
            'kode_penyaluran' => $this->kode_penyaluran,
            'tanggal_penyaluran' => $this->tanggal_penyaluran?->format('Y-m-d'),
            'tahap_ke' => $this->tahap_ke,
            'status_penyaluran' => $this->status_penyaluran,
            'nominal_bantuan' => $this->nominal_bantuan,
            'bentuk_bantuan' => $this->bentuk_bantuan,
            'catatan_penyaluran' => $allowSensitive ? $this->catatan_penyaluran_encrypted : null,
            'dokumen_penyaluran_ref' => $allowSensitive ? $this->dokumen_penyaluran_ref : null,
            'sumber_data' => $this->sumber_data,
        ];
    }
}
