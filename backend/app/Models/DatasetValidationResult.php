<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatasetValidationResult extends Model
{
    protected $fillable = [
        'dataset_version_id',
        'validator',
        'status',
        'checked_rows',
        'valid_rows',
        'invalid_rows',
        'column_report',
        'anomalies',
        'recommendations',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'checked_rows' => 'integer',
            'valid_rows' => 'integer',
            'invalid_rows' => 'integer',
            'column_report' => 'array',
            'anomalies' => 'array',
            'recommendations' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class);
    }
}
