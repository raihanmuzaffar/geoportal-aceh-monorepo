<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class House extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'rumah';

    protected $fillable = [
        'kode_rumah',
        'alamat_encrypted',
        'province_id',
        'regency_id',
        'district_id',
        'village_id',
        'latitude',
        'longitude',
        'location',
        'status_kepemilikan',
        'kondisi_bangunan',
        'jenis_bangunan',
        'jumlah_lantai',
        'sumber_air_layak',
        'sanitasi_layak',
        'luas_bangunan_m2',
        'tanggal_pendataan',
        'sumber_data',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'alamat_encrypted',
        'location',
    ];

    protected function casts(): array
    {
        return [
            'alamat_encrypted' => 'encrypted',
            'province_id' => 'integer',
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'location' => Point::class,
            'jumlah_lantai' => 'integer',
            'sumber_air_layak' => 'boolean',
            'sanitasi_layak' => 'boolean',
            'luas_bangunan_m2' => 'float',
            'tanggal_pendataan' => 'date:Y-m-d',
        ];
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(HouseOccupancy::class, 'rumah_id');
    }

    public function activeOccupancies(): HasMany
    {
        return $this->hasMany(HouseOccupancy::class, 'rumah_id')
            ->where('status_hunian', 'aktif')
            ->whereNull('ended_at');
    }
}
