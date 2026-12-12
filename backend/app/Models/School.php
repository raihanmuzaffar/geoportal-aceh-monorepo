<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class School extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $fillable = [
        'name',
        'level',
        'jenjang_id',
        'status',
        'location',
        'regency_id',
        'district_id',
        'village_id',
    ];

    protected function casts(): array
    {
        return [
            'jenjang_id' => 'integer',
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'location' => Point::class,
        ];
    }

    public function educationLevel(): BelongsTo
    {
        return $this->belongsTo(EducationLevel::class, 'jenjang_id');
    }
}
