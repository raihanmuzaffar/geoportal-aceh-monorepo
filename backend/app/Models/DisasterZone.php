<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DisasterZone extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $fillable = [
        'zone_name',
        'disaster_type',
        'susceptibility_level',
        'regency',
        'district',
        'regency_id',
        'district_id',
        'village_id',
        'area_ha',
        'boundary',
        'data_source',
        'source_reference',
        'is_ml_prediction',
        'ml_metadata',
        'prediction_date',
    ];

    protected function casts(): array
    {
        return [
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'area_ha' => 'float',
            'boundary' => MultiPolygon::class,
            'is_ml_prediction' => 'boolean',
            'ml_metadata' => 'array',
            'prediction_date' => 'datetime',
        ];
    }
}
