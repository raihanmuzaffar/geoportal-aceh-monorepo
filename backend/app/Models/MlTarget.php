<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlTarget extends Model
{
    protected $fillable = [
        'sector_id',
        'slug',
        'name',
        'task_type',
        'target_type',
        'unit',
        'period_scope',
        'region_scope',
        'data_requirements',
        'algorithms',
        'metrics',
        'limitations',
        'metadata',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'data_requirements' => 'array',
            'algorithms' => 'array',
            'metrics' => 'array',
            'limitations' => 'array',
            'metadata' => 'array',
        ];
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(MlSector::class, 'sector_id');
    }
}
