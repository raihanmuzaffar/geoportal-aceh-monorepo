<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAnnualMetricMetadata;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AgricultureAnnualMetric extends Model
{
    use BelongsToAnnualMetricMetadata;
    use HasFactory;

    protected $fillable = [
        'regency_id',
        'district_id',
        'village_id',
        'kode_wilayah',
        'tahun',
        'komoditas',
        'musim_tanam',
        'grain_key',
        'luas_tanam_ha',
        'luas_panen_ha',
        'luas_ha',
        'produksi_ton',
        'produktivitas',
        'curah_hujan_mm',
        'suhu_c',
        'sumber_data',
        'dataset_version_id',
        'is_verified',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'tahun' => 'integer',
            'luas_tanam_ha' => 'float',
            'luas_panen_ha' => 'float',
            'luas_ha' => 'float',
            'produksi_ton' => 'float',
            'produktivitas' => 'float',
            'curah_hujan_mm' => 'float',
            'suhu_c' => 'float',
            'dataset_version_id' => 'integer',
            'is_verified' => 'boolean',
            'created_by' => 'integer',
        ];
    }
}
