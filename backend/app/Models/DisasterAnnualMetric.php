<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAnnualMetricMetadata;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DisasterAnnualMetric extends Model
{
    use BelongsToAnnualMetricMetadata;
    use HasFactory;

    protected $fillable = [
        'regency_id',
        'district_id',
        'village_id',
        'kode_wilayah',
        'tahun',
        'jenis_bencana',
        'grain_key',
        'jumlah_kejadian',
        'kejadian_terverifikasi',
        'warga_terdampak',
        'korban_jiwa',
        'pengungsi',
        'kategori_risiko',
        'sumber_label',
        'latitude',
        'longitude',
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
            'jumlah_kejadian' => 'integer',
            'kejadian_terverifikasi' => 'integer',
            'warga_terdampak' => 'integer',
            'korban_jiwa' => 'integer',
            'pengungsi' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'dataset_version_id' => 'integer',
            'is_verified' => 'boolean',
            'created_by' => 'integer',
        ];
    }
}
