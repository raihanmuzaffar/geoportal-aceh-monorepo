<?php

namespace App\Models;

use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Population extends Model
{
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
    ];

    protected $casts = [
        'jumlah_penduduk' => 'integer',
        'tahun' => 'integer',
        'laki_laki' => 'integer',
        'perempuan' => 'integer',
        'luas_km2' => 'float',
        'kepadatan' => 'integer',
        'area' => MultiPolygon::class,
    ];
}
