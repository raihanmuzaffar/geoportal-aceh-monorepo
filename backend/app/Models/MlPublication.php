<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MlPublication extends Model
{
    public const STATUS_APPROVED_PENDING_PUBLICATION = 'APPROVED_PENDING_PUBLICATION';
    public const STATUS_PUBLISHED = 'PUBLISHED';
    public const STATUS_INTERNAL_ONLY = 'INTERNAL_ONLY';
    public const STATUS_SUPPRESSED = 'SUPPRESSED';
    public const STATUS_NOT_PUBLISHABLE = 'NOT_PUBLISHABLE';

    /**
     * @var array<int, string>
     */
    public const ALLOWED_STATUSES = [
        self::STATUS_APPROVED_PENDING_PUBLICATION,
        self::STATUS_PUBLISHED,
        self::STATUS_INTERNAL_ONLY,
        self::STATUS_SUPPRESSED,
        self::STATUS_NOT_PUBLISHABLE,
    ];

    public const SCOPE_PUBLIC_ALL = 'public_all';
    public const SCOPE_HOME_ONLY = 'home_only';
    public const SCOPE_ANALYTICS_ONLY = 'analytics_only';
    public const SCOPE_WEBGIS_ONLY = 'webgis_only';
    public const SCOPE_INTERNAL_ONLY = 'internal_only';

    /**
     * @var array<int, string>
     */
    public const ALLOWED_SCOPES = [
        self::SCOPE_PUBLIC_ALL,
        self::SCOPE_HOME_ONLY,
        self::SCOPE_ANALYTICS_ONLY,
        self::SCOPE_WEBGIS_ONLY,
        self::SCOPE_INTERNAL_ONLY,
    ];

    /**
     * Protected publication governance fields that require explicit governed mutations.
     *
     * @var array<int, string>
     */
    public const PROTECTED_GOVERNANCE_COLUMNS = [
        'publication_status',
        'approved_at',
        'approved_by',
        'published_at',
        'published_by',
        'suppressed_at',
        'suppressed_by',
        'suppression_reason',
        'is_latest_for_target',
    ];

    private bool $allowGovernedMutation = false;

    protected $fillable = [
        'publication_uuid',
        'sector_id',
        'target_id',
        'ml_model_id',
        'model_version_id',
        'dataset_id',
        'dataset_version_id',
        'training_job_id',
        'prediction_job_id',
        'sector_slug',
        'target_slug',
        'publication_status',
        'publication_scope',
        'title',
        'summary',
        'data_period',
        'data_source',
        'algorithm',
        'pipeline_version',
        'methodology',
        'limitations',
        'spatial_coverage',
        'has_geojson',
        'geojson_disk',
        'geojson_path',
        'geojson_feature_count',
        'evaluation_summary',
        'eligibility_report',
        'public_payload',
        'analyzed_at',
        'submitted_at',
        'approved_at',
        'published_at',
        'suppressed_at',
        'created_by',
        'submitted_by',
        'approved_by',
        'published_by',
        'suppressed_by',
        'suppression_reason',
        'is_latest_for_target',
    ];

    protected function casts(): array
    {
        return [
            'has_geojson' => 'boolean',
            'geojson_feature_count' => 'integer',
            'evaluation_summary' => 'array',
            'eligibility_report' => 'array',
            'public_payload' => 'array',
            'analyzed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'published_at' => 'datetime',
            'suppressed_at' => 'datetime',
            'is_latest_for_target' => 'boolean',
        ];
    }

    public function fill(array $attributes): static
    {
        if (! $this->allowGovernedMutation && $this->exists) {
            foreach (self::PROTECTED_GOVERNANCE_COLUMNS as $column) {
                if (array_key_exists($column, $attributes)) {
                    throw new MassAssignmentException(
                        "Kolom governance publikasi '{$column}' hanya boleh diubah melalui MlPublicationGovernanceService."
                    );
                }
            }
        }

        return parent::fill($attributes);
    }

    public function applyGovernedStatusChange(array $attributes): bool
    {
        $this->allowGovernedMutation = true;

        try {
            return $this->update($attributes);
        } finally {
            $this->allowGovernedMutation = false;
        }
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('publication_status', self::STATUS_PUBLISHED)
            ->whereNotNull('published_at')
            ->where('publication_scope', '!=', self::SCOPE_INTERNAL_ONLY);
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(MlSector::class, 'sector_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(MlTarget::class, 'target_id');
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(MlModel::class, 'ml_model_id');
    }

    public function modelVersion(): BelongsTo
    {
        return $this->belongsTo(MlModelVersion::class, 'model_version_id');
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class, 'dataset_id');
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class, 'dataset_version_id');
    }

    public function trainingJob(): BelongsTo
    {
        return $this->belongsTo(MlTrainingJob::class, 'training_job_id');
    }

    public function predictionJob(): BelongsTo
    {
        return $this->belongsTo(MlPredictionJob::class, 'prediction_job_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(MlPublicationApproval::class, 'publication_id')->latest('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function suppressor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suppressed_by');
    }
}
