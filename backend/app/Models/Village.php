<?php

namespace App\Models;

use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Village extends Model
{
    protected $fillable = [
        'district_id',
        'kode_kelurahan_desa',
        'nama_kelurahan_desa',
        'tipe',
        'geom',
        'source',
        'source_year',
    ];

    protected function casts(): array
    {
        return [
            'geom' => MultiPolygon::class,
            'source_year' => 'integer',
        ];
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class, 'district_id');
    }
}
