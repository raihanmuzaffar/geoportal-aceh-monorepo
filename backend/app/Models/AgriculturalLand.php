<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgriculturalLand extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $fillable = [
        'farmer_id',
        'owner_name',
        'commodity',
        'area_size',
        'location',
        'regency_id',
        'district_id',
        'village_id',
    ];

    protected $hidden = [
        'owner_name',
    ];

    protected function casts(): array
    {
        return [
            'farmer_id' => 'integer',
            'area_size' => 'float',
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'location' => MultiPolygon::class,
        ];
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(Farmer::class, 'farmer_id');
    }
}