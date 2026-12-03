<?php

namespace App\Models;

use Clickbar\Magellan\Data\Geometries\Geometry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DisasterEvacuationFeature extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'disaster_type',
        'feature_type',
        'capacity',
        'status',
        'geometry',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'geometry' => Geometry::class,
    ];
}