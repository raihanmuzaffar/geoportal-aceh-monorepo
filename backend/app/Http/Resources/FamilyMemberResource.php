<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FamilyMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'keluarga_id' => $this->keluarga_id,
            'individu_id' => $this->individu_id,
            'hubungan_kepala_keluarga' => $this->hubungan_kepala_keluarga,
            'started_at' => $this->started_at?->format('Y-m-d'),
            'ended_at' => $this->ended_at?->format('Y-m-d'),
            'status_aktif' => (bool) $this->status_aktif,
            'alasan_perubahan' => $this->alasan_perubahan,
            'individu' => $this->whenLoaded('individual', fn () => $this->individual ? [
                'id' => $this->individual->id,
                'kode_individu' => $this->individual->kode_individu,
                'nama_lengkap' => $this->individual->nama_lengkap,
                'jenis_kelamin' => $this->individual->jenis_kelamin,
                'tahun_lahir' => $this->individual->tahun_lahir,
                'status_aktif' => (bool) $this->individual->status_aktif,
            ] : null),
            'keluarga' => $this->whenLoaded('family', fn () => $this->family ? [
                'id' => $this->family->id,
                'kode_keluarga' => $this->family->kode_keluarga,
                'status_keluarga' => $this->family->status_keluarga,
            ] : null),
        ];
    }
}
