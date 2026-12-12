<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SocialAssistanceRecipientResource extends JsonResource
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
            'program_bantuan_id' => $this->program_bantuan_id,
            'periode_penyaluran' => $this->periode_penyaluran,
            'keluarga_id' => $this->keluarga_id,
            'individu_id' => $this->individu_id,
            'tanggal_pengajuan' => $this->tanggal_pengajuan?->format('Y-m-d'),
            'tanggal_penetapan' => $this->tanggal_penetapan?->format('Y-m-d'),
            'status_verifikasi' => $this->status_verifikasi,
            'verified_by' => $this->verified_by,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'sumber_data' => $this->sumber_data,
            'disbursements_count' => $this->disbursements_count ?? null,
            'dokumen_pendukung_ref' => $allowSensitive ? $this->dokumen_pendukung_ref : null,
            'catatan_terbatas' => $allowSensitive ? $this->catatan_terbatas_encrypted : null,
            'program' => $this->whenLoaded('program', fn () => $this->program ? [
                'id' => $this->program->id,
                'kode_program' => $this->program->kode_program,
                'nama_program' => $this->program->nama_program,
                'periode_program' => $this->program->periode_program,
                'status_program' => $this->program->status_program,
            ] : null),
            'keluarga' => $this->whenLoaded('family', fn () => $this->family ? [
                'id' => $this->family->id,
                'kode_keluarga' => $this->family->kode_keluarga,
            ] : null),
            'individu' => $this->whenLoaded('individual', fn () => $this->individual ? [
                'id' => $this->individual->id,
                'kode_individu' => $this->individual->kode_individu,
                'nama_lengkap' => $this->individual->nama_lengkap,
            ] : null),
            'disbursements' => $this->whenLoaded('disbursements', fn () => AssistanceDisbursementResource::collection($this->disbursements)),
            'status_history' => $this->whenLoaded('statusHistory', fn () => $this->statusHistory->map(fn ($row) => [
                'id' => $row->id,
                'status_sebelumnya' => $row->status_sebelumnya,
                'status_sesudah' => $row->status_sesudah,
                'alasan' => $allowSensitive ? $row->alasan_encrypted : null,
                'changed_by' => $row->changed_by,
                'changed_at' => $row->changed_at?->toIso8601String(),
            ])->values()),
        ], $this->resource->toRegionMetadata());
    }
}
