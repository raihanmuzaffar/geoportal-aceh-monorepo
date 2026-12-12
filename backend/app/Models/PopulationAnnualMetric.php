<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAnnualMetricMetadata;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PopulationAnnualMetric extends Model
{
    use BelongsToAnnualMetricMetadata;
    use HasFactory;

    protected $fillable = [
        'regency_id',
        'district_id',
        'village_id',
        'kode_wilayah',
        'tahun',
        'grain_key',
        'jumlah_penduduk',
        'kepadatan_penduduk_per_km2',
        'laju_pertumbuhan_penduduk_persen',
        'jumlah_kelahiran',
        'jumlah_kematian',
        'migrasi_masuk',
        'migrasi_keluar',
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
            'jumlah_penduduk' => 'integer',
            'kepadatan_penduduk_per_km2' => 'float',
            'laju_pertumbuhan_penduduk_persen' => 'float',
            'jumlah_kelahiran' => 'integer',
            'jumlah_kematian' => 'integer',
            'migrasi_masuk' => 'integer',
            'migrasi_keluar' => 'integer',
            'dataset_version_id' => 'integer',
            'is_verified' => 'boolean',
            'created_by' => 'integer',
        ];
    }
}
