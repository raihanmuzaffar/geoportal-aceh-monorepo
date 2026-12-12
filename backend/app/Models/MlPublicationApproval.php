<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlPublicationApproval extends Model
{
    public const ACTION_SUBMIT = 'submit_for_publication';
    public const ACTION_APPROVE = 'approve_publication';
    public const ACTION_PUBLISH = 'publish';
    public const ACTION_INTERNAL_ONLY = 'set_internal_only';
    public const ACTION_SUPPRESS = 'suppress';
    public const ACTION_REJECT = 'reject_publication';

    protected $fillable = [
        'publication_id',
        'action',
        'status',
        'requested_by',
        'decided_by',
        'reason',
        'eligibility_snapshot',
        'requested_at',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'eligibility_snapshot' => 'array',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(MlPublication::class, 'publication_id');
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
