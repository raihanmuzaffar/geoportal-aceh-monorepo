<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyMember extends Model
{
    use HasFactory;

    protected $table = 'anggota_instansi';

    protected $fillable = [
        'id_kantor',
        'id_user',
        'jabatan',
        'status_keanggotaan',
        'is_primary',
        'started_at',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'id_kantor' => 'integer',
            'id_user' => 'integer',
            'is_primary' => 'boolean',
            'started_at' => 'date:Y-m-d',
            'ended_at' => 'date:Y-m-d',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class, 'id_kantor');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_user');
    }
}
