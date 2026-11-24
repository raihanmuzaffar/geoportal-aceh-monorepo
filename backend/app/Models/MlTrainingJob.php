<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlTrainingJob extends Model
{
    protected $fillable = [
        'job_uuid',
        'training_request_id',
        'candidate_model_version_id',
        'status',
        'queue_name',
        'progress',
        'attempt',
        'payload',
        'result',
        'error_message',
        'started_at',
        'completed_at',
        'sector_id',
        'target_id',
        'task_type',
    ];

    protected function casts(): array
    {
        return [
            'progress' => 'integer',
            'attempt' => 'integer',
            'payload' => 'array',
            'result' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function trainingRequest(): BelongsTo
    {
        return $this->belongsTo(MlTrainingRequest::class);
    }

    public function candidateModelVersion(): BelongsTo
    {
        return $this->belongsTo(MlModelVersion::class, 'candidate_model_version_id');
    }
}
