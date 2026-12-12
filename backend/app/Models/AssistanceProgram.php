<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssistanceProgram extends Model
{
    use HasFactory;

    protected $table = 'program_bantuan';

    protected $fillable = [
        'kode_program',
        'jenis_bantuan_id',
        'instansi_id',
        'nama_program',
        'periode_program',
        'tanggal_mulai',
        'tanggal_selesai',
        'kriteria_kelayakan',
        'status_program',
        'sumber_data',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'jenis_bantuan_id' => 'integer',
            'instansi_id' => 'integer',
            'tanggal_mulai' => 'date:Y-m-d',
            'tanggal_selesai' => 'date:Y-m-d',
        ];
    }

    public function assistanceType(): BelongsTo
    {
        return $this->belongsTo(AssistanceType::class, 'jenis_bantuan_id');
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class, 'instansi_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(SocialAssistanceRecipient::class, 'program_bantuan_id');
    }
}
