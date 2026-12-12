<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Protected farmer profile isolated from public GeoJSON and ML raw exports.
 */
class Farmer extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $table = 'data_petani';

    protected $fillable = [
        'kode_petani',
        'nama_petani',
        'kelompok_tani',
        'status',
        'regency_id',
        'district_id',
        'village_id',
        'catatan_terbatas',
    ];

    protected $hidden = [
        'nama_petani',
        'catatan_terbatas',
    ];

    protected function casts(): array
    {
        return [
            'nama_petani' => 'encrypted',
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
        ];
    }

    public function agriculturalLands(): HasMany
    {
        return $this->hasMany(AgriculturalLand::class, 'farmer_id');
    }
}
