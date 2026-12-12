<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlPrediction extends Model
{
    protected $fillable = [
        'prediction_job_id',
        'model_version_id',
        'region_code',
        'region_name',
        'period',
        'prediction_type',
        'output',
        'dataset_version_id',
        'sector_id',
        'target_id',
        'task_type',
    ];

    protected function casts(): array
    {
        return ['output' => 'array'];
    }

    public function predictionJob(): BelongsTo
    {
        return $this->belongsTo(MlPredictionJob::class, 'prediction_job_id');
    }

    public function modelVersion(): BelongsTo
    {
        return $this->belongsTo(MlModelVersion::class);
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
