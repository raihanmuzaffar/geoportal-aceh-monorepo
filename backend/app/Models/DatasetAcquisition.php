<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatasetAcquisition extends Model
{
    protected $fillable = [
        'acquisition_uuid',
        'source_key',
        'dataset_id',
        'dataset_version_id',
        'acquired_by',
        'sector',
        'target_slug',
        'acquisition_mode',
        'source_url',
        'resolved_host',
        'mime_type',
        'file_format',
        'size_bytes',
        'file_checksum_sha256',
        'dataset_classification',
        'status',
        'error_message',
        'metadata',
        'accessed_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'metadata' => 'array',
            'accessed_at' => 'datetime',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class);
    }

    public function acquiredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acquired_by');
    }
}
