<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Province extends Model
{
    protected $fillable = [
        'kode_provinsi',
        'nama_provinsi',
        'source',
        'source_year',
    ];

    protected function casts(): array
    {
        return [
            'source_year' => 'integer',
        ];
    }

    public function regencies(): HasMany
    {
        return $this->hasMany(Regency::class, 'province_id');
    }
}
