<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlModelApproval extends Model
{
    public const ACTION_CANDIDATE_APPROVE = 'candidate_approve';
    public const ACTION_CANDIDATE_REJECT = 'candidate_reject';
    public const ACTION_ACTIVATE = 'activate';
    public const ACTION_ROLLBACK = 'rollback';
    public const ACTION_DEACTIVATE = 'deactivate';
    public const ACTION_RETIRE = 'retire';
    public const ACTION_PUBLISH = 'publish';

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

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
