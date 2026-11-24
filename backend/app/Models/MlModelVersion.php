<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MlModelVersion extends Model
{
    protected $fillable = [
        'ml_model_id',
        'version',
        'disk',
        'artifact_path',
        'checksum',
        'framework',
        'parameters',
        'metrics',
        'status',
        'is_active',
        'created_by',
        'activated_by',
        'activated_at',
        'retired_at',
        'dataset_version_id',
        'sector_id',
        'target_id',
        'task_type',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'metrics' => 'array',
            'is_active' => 'boolean',
            'activated_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(MlModel::class, 'ml_model_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(MlModelApproval::class, 'model_version_id');
    }
}
