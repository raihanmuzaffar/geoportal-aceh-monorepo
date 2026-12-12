<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAnnualMetricMetadata;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HealthAnnualMetric extends Model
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
        'jumlah_kasus_penyakit',
        'jumlah_faskes',
        'jumlah_tenaga_medis',
        'rasio_tenaga_medis_per_1000',
        'indeks_sanitasi',
        'cakupan_kia',
        'jumlah_penduduk',
        'kategori_risiko',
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
            'jumlah_kasus_penyakit' => 'integer',
            'jumlah_faskes' => 'integer',
            'jumlah_tenaga_medis' => 'integer',
            'rasio_tenaga_medis_per_1000' => 'float',
            'indeks_sanitasi' => 'float',
            'cakupan_kia' => 'float',
            'jumlah_penduduk' => 'integer',
            'dataset_version_id' => 'integer',
            'is_verified' => 'boolean',
            'created_by' => 'integer',
        ];
    }
}
