<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAnnualMetricMetadata;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EducationAnnualMetric extends Model
{
    use BelongsToAnnualMetricMetadata;
    use HasFactory;

    protected $fillable = [
        'regency_id',
        'district_id',
        'village_id',
        'jenjang_id',
        'kode_wilayah',
        'tahun',
        'grain_key',
        'jumlah_murid_sd',
        'jumlah_murid_smp',
        'jumlah_murid_sma',
        'jumlah_sekolah_sd',
        'jumlah_sekolah_smp',
        'jumlah_sekolah_sma',
        'jumlah_guru',
        'rasio_murid_guru',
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
            'jenjang_id' => 'integer',
            'tahun' => 'integer',
            'jumlah_murid_sd' => 'integer',
            'jumlah_murid_smp' => 'integer',
            'jumlah_murid_sma' => 'integer',
            'jumlah_sekolah_sd' => 'integer',
            'jumlah_sekolah_smp' => 'integer',
            'jumlah_sekolah_sma' => 'integer',
            'jumlah_guru' => 'integer',
            'rasio_murid_guru' => 'float',
            'dataset_version_id' => 'integer',
            'is_verified' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    public function educationLevel(): BelongsTo
    {
        return $this->belongsTo(EducationLevel::class, 'jenjang_id');
    }
}
