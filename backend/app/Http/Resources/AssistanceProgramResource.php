<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssistanceProgramResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kode_program' => $this->kode_program,
            'jenis_bantuan_id' => $this->jenis_bantuan_id,
            'instansi_id' => $this->instansi_id,
            'nama_program' => $this->nama_program,
            'periode_program' => $this->periode_program,
            'tanggal_mulai' => $this->tanggal_mulai?->format('Y-m-d'),
            'tanggal_selesai' => $this->tanggal_selesai?->format('Y-m-d'),
            'kriteria_kelayakan' => $this->kriteria_kelayakan,
            'status_program' => $this->status_program,
            'sumber_data' => $this->sumber_data,
            'recipients_count' => $this->recipients_count ?? null,
            'jenis_bantuan' => $this->whenLoaded('assistanceType', fn () => $this->assistanceType ? [
                'id' => $this->assistanceType->id,
                'kode_jenis' => $this->assistanceType->kode_jenis,
                'nama_jenis' => $this->assistanceType->nama_jenis,
                'kategori_bantuan' => $this->assistanceType->kategori_bantuan,
            ] : null),
            'instansi' => $this->whenLoaded('agency', fn () => $this->agency ? [
                'id' => $this->agency->id,
                'kode_kantor' => $this->agency->kode_kantor,
                'nama_kantor' => $this->agency->nama_kantor,
            ] : null),
        ];
    }
}
