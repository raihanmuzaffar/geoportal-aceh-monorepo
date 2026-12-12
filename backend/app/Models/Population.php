<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Population extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $fillable = [
        'kecamatan',
        'jumlah_penduduk',
        'tahun',
        'area',
        'wilayah',
        'laki_laki',
        'perempuan',
        'luas_km2',
        'kepadatan',
        'regency_id',
        'district_id',
        'village_id',
    ];

    protected $casts = [
        'jumlah_penduduk' => 'integer',
        'tahun' => 'integer',
        'laki_laki' => 'integer',
        'perempuan' => 'integer',
        'luas_km2' => 'float',
        'kepadatan' => 'integer',
        'regency_id' => 'integer',
        'district_id' => 'integer',
        'village_id' => 'integer',
        'area' => MultiPolygon::class,
    ];
}
