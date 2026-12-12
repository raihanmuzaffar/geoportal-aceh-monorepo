<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DisasterIncident extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $fillable = [
        'disaster_type',
        'location_name',
        'regency',
        'district',
        'regency_id',
        'district_id',
        'village_id',
        'occurred_at',
        'impact_level',
        'affected_people',
        'casualties',
        'displaced_people',
        'damage_summary',
        'location',
        'source_name',
        'source_reference',
        'verification_status',
    ];

    protected function casts(): array
    {
        return [
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'occurred_at' => 'datetime',
            'affected_people' => 'integer',
            'casualties' => 'integer',
            'displaced_people' => 'integer',
            'location' => Point::class,
        ];
    }
}
