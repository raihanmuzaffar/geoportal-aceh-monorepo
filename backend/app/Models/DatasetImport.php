<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatasetImport extends Model
{
    protected $fillable = [
        'transaction_id',
        'dataset_version_id',
        'actor_id',
        'target_table',
        'import_type',
        'status',
        'rows_read',
        'rows_imported',
        'rows_skipped',
        'rows_failed',
        'error_summary',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'rows_read' => 'integer',
            'rows_imported' => 'integer',
            'rows_skipped' => 'integer',
            'rows_failed' => 'integer',
            'error_summary' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
