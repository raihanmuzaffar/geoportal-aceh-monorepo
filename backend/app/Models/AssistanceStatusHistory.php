<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssistanceStatusHistory extends Model
{
    use HasFactory;

    protected $table = 'riwayat_status_bantuan';

    public $timestamps = false;

    protected $fillable = [
        'bantuan_sosial_id',
        'status_sebelumnya',
        'status_sesudah',
        'alasan_encrypted',
        'changed_by',
        'changed_at',
    ];

    protected $hidden = [
        'alasan_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'bantuan_sosial_id' => 'integer',
            'alasan_encrypted' => 'encrypted',
            'changed_at' => 'datetime',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(SocialAssistanceRecipient::class, 'bantuan_sosial_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
