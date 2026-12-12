<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FamilyMember extends Model
{
    use HasFactory;

    protected $table = 'anggota_keluarga';

    protected $fillable = [
        'keluarga_id',
        'individu_id',
        'hubungan_kepala_keluarga',
        'started_at',
        'ended_at',
        'status_aktif',
        'alasan_perubahan',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'keluarga_id' => 'integer',
            'individu_id' => 'integer',
            'started_at' => 'date:Y-m-d',
            'ended_at' => 'date:Y-m-d',
            'status_aktif' => 'boolean',
        ];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'keluarga_id');
    }

    public function individual(): BelongsTo
    {
        return $this->belongsTo(Individual::class, 'individu_id');
    }
}
