<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HouseOccupancyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'keluarga_id' => $this->keluarga_id,
            'rumah_id' => $this->rumah_id,
            'status_hunian' => $this->status_hunian,
            'started_at' => $this->started_at?->format('Y-m-d'),
            'ended_at' => $this->ended_at?->format('Y-m-d'),
            'catatan_kepindahan' => $this->catatan_kepindahan,
            'keluarga' => $this->whenLoaded('family', fn () => $this->family ? [
                'id' => $this->family->id,
                'kode_keluarga' => $this->family->kode_keluarga,
                'status_keluarga' => $this->family->status_keluarga,
            ] : null),
            'rumah' => $this->whenLoaded('house', fn () => $this->house ? [
                'id' => $this->house->id,
                'kode_rumah' => $this->house->kode_rumah,
                'kondisi_bangunan' => $this->house->kondisi_bangunan,
            ] : null),
        ];
    }
}
