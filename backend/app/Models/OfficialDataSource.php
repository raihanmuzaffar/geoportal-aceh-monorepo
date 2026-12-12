<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OfficialDataSource extends Model
{
    protected $fillable = [
        'source_key',
        'sector',
        'target_slugs',
        'agency_name',
        'dataset_name',
        'official_url',
        'download_url',
        'api_metadata_url',
        'source_type',
        'available_indicators',
        'administrative_level',
        'geographic_coverage',
        'data_period',
        'available_formats',
        'publication_date',
        'verified_at',
        'license_info',
        'acquisition_method',
        'verification_status',
        'access_limitations',
        'provenance_notes',
        'metadata',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'target_slugs' => 'array',
            'available_indicators' => 'array',
            'available_formats' => 'array',
            'metadata' => 'array',
            'verified_at' => 'datetime',
        ];
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function acquisitions(): HasMany
    {
        return $this->hasMany(DatasetAcquisition::class, 'source_key', 'source_key');
    }
}
