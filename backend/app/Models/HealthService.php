<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthService extends Model
{
    use HasFactory;

    protected $table = 'layanan_kesehatan';

    protected $fillable = [
        'health_facility_id',
        'kode_layanan',
        'jenis_layanan',
        'keterangan',
        'status_aktif',
    ];

    protected function casts(): array
    {
        return [
            'health_facility_id' => 'integer',
            'status_aktif' => 'boolean',
        ];
    }

    public function healthFacility(): BelongsTo
    {
        return $this->belongsTo(HealthFacility::class, 'health_facility_id');
    }
}
