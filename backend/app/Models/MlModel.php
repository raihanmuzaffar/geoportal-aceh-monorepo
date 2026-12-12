<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MlModel extends Model
{
    protected $fillable = [
        'sector',
        'name',
        'target',
        'status',
        'metadata',
        'sector_id',
        'target_id',
        'task_type',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MlModelVersion::class);
    }

    public function activeVersion(): ?MlModelVersion
    {
        return $this->versions()->where('is_active', true)->latest('id')->first();
    }

    public function sectorRef(): BelongsTo
    {
        return $this->belongsTo(MlSector::class, 'sector_id');
    }

    public function targetRef(): BelongsTo
    {
        return $this->belongsTo(MlTarget::class, 'target_id');
    }
}
