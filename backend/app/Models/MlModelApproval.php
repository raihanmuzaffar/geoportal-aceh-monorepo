<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlModelApproval extends Model
{
    protected $fillable = [
        'model_version_id',
        'requested_by',
        'decided_by',
        'action',
        'status',
        'reason',
        'snapshot',
        'requested_at',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function modelVersion(): BelongsTo
    {
        return $this->belongsTo(MlModelVersion::class);
    }
}
