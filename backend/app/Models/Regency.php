<?php

namespace App\Models;

use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Regency extends Model
{
    protected $fillable = [
        'province_id',
        'kode_kabupaten_kota',
        'kode_kemendagri',
        'nama_kabupaten_kota',
        'tipe_wilayah',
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

    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class, 'province_id');
    }

    public function districts(): HasMany
    {
        return $this->hasMany(District::class, 'regency_id');
    }
}
