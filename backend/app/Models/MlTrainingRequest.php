<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MlTrainingRequest extends Model
{
    protected $fillable = [
        'ml_model_id',
        'dataset_version_id',
        'requested_by',
        'status',
        'reason',
        'parameters',
        'decided_at',
        'decided_by',
        'sector_id',
        'target_id',
        'task_type',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(MlModel::class, 'ml_model_id');
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(MlTrainingJob::class, 'training_request_id');
    }
}
