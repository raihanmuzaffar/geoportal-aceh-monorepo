<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlTrainingJob extends Model
{
    public const STAGE_QUEUED = 'QUEUED';
    public const STAGE_VALIDATING = 'VALIDATING';
    public const STAGE_PREPROCESSING = 'PREPROCESSING';
    public const STAGE_RUNNING = 'RUNNING';
    public const STAGE_EVALUATING = 'EVALUATING';
    public const STAGE_COMPLETED = 'COMPLETED';
    public const STAGE_FAILED = 'FAILED';
    public const STAGE_CANCEL_REQUESTED = 'CANCEL_REQUESTED';
    public const STAGE_CANCELLED = 'CANCELLED';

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

    protected $appends = [
        'lifecycle_status',
        'stage',
        'duration_seconds',
        'logs',
        'retryable',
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

    public function getLifecycleStatusAttribute(): string
    {
        $raw = strtolower((string) $this->status);
        $payloadStage = strtoupper((string) ($this->payload['stage'] ?? ''));

        if ($raw === 'cancelled') {
            return self::STAGE_CANCELLED;
        }
        if ($raw === 'cancel_requested' || (bool) ($this->payload['cancel_requested'] ?? false)) {
            return self::STAGE_CANCEL_REQUESTED;
        }
        if ($raw === 'completed') {
            return self::STAGE_COMPLETED;
        }
        if ($raw === 'failed') {
            return self::STAGE_FAILED;
        }
        if (in_array($payloadStage, [self::STAGE_VALIDATING, self::STAGE_PREPROCESSING, self::STAGE_RUNNING, self::STAGE_EVALUATING], true)) {
            return $payloadStage;
        }
        if (in_array($raw, ['running', 'retrying'], true)) {
            return self::STAGE_RUNNING;
        }

        return self::STAGE_QUEUED;
    }

    public function getStageAttribute(): string
    {
        return $this->lifecycle_status;
    }

    public function getDurationSecondsAttribute(): ?int
    {
        if (! $this->started_at) {
            return null;
        }
        $end = $this->completed_at ?? now();

        return max(0, (int) $this->started_at->diffInSeconds($end));
    }

    public function getLogsAttribute(): array
    {
        $rawLogs = $this->payload['logs'] ?? [];

        return is_array($rawLogs) ? array_values($rawLogs) : [];
    }

    public function getRetryableAttribute(): bool
    {
        return $this->isRetryable();
    }

    public function isRetryable(): bool
    {
        return in_array(
            strtolower((string) $this->status),
            ['failed', 'cancelled'],
            true,
        );
    }

    public function isCancelRequested(): bool
    {
        return strtolower((string) $this->status) === 'cancelled'
            || strtolower((string) $this->status) === 'cancel_requested'
            || (bool) ($this->payload['cancel_requested'] ?? false);
    }

    public function isCancellable(): bool
    {
        return in_array(
            strtolower((string) $this->status),
            ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested'],
            true,
        );
    }

    public function trainingRequest(): BelongsTo
    {
        return $this->belongsTo(MlTrainingRequest::class);
    }

    public function candidateModelVersion(): BelongsTo
    {
        return $this->belongsTo(MlModelVersion::class, 'candidate_model_version_id');
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(MlSector::class, 'sector_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(MlTarget::class, 'target_id');
    }
}
