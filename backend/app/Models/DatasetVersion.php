<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DatasetVersion extends Model
{
    protected $fillable = [
        'dataset_id',
        'version_number',
        'original_name',
        'format',
        'disk',
        'stored_path',
        'size_bytes',
        'checksum',
        'row_count',
        'status',
        'metadata',
        'sector_id',
        'target_id',
        'task_type',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'size_bytes' => 'integer',
            'row_count' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function validations(): HasMany
    {
        return $this->hasMany(DatasetValidationResult::class);
    }

    public function imports(): HasMany
    {
        return $this->hasMany(DatasetImport::class);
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
