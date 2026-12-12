<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Dataset extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uploaded_by',
        'category',
        'title',
        'source',
        'period_year',
        'region_scope',
        'status',
        'original_name',
        'format',
        'disk',
        'stored_path',
        'size_bytes',
        'checksum',
        'metadata',
        'sector_id',
        'target_id',
        'task_type',
    ];

    protected function casts(): array
    {
        return [
            'period_year' => 'integer',
            'size_bytes' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(DatasetVersion::class)->orderByDesc('version_number');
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
