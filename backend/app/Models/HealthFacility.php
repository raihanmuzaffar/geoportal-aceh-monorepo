<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthFacility extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $fillable = [
        'name',
        'type',
        'address',
        'status_aktif',
        'location',
        'regency_id',
        'district_id',
        'village_id',
    ];

    protected $casts = [
        'status_aktif' => 'boolean',
        'regency_id' => 'integer',
        'district_id' => 'integer',
        'village_id' => 'integer',
        'location' => Point::class,
    ];

    public function services(): HasMany
    {
        return $this->hasMany(HealthService::class, 'health_facility_id');
    }
}
