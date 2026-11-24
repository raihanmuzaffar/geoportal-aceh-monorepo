<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MlSector extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function targets(): HasMany
    {
        return $this->hasMany(MlTarget::class, 'sector_id');
    }
}
