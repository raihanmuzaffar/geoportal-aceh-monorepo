<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MlPredictionJob extends Model
{
    protected $fillable = [
        'job_uuid',
        'dataset_import_id',
        'dataset_version_id',
        'model_version_id',
        'requested_by',
        'sector',
        'period',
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

    public function datasetImport(): BelongsTo
    {
        return $this->belongsTo(DatasetImport::class);
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class);
    }

    public function modelVersion(): BelongsTo
    {
        return $this->belongsTo(MlModelVersion::class);
    }

    public function predictions(): HasMany
    {
        return $this->hasMany(MlPrediction::class, 'prediction_job_id');
    }

    public function sectorRef(): BelongsTo
    {
        return $this->belongsTo(MlSector::class, 'sector_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(MlTarget::class, 'target_id');
    }
}
