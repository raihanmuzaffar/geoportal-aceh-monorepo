<?php

namespace App\Models;

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MlModelVersion extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_TRAINING = 'training';
    public const STATUS_CANDIDATE = 'candidate';
    public const STATUS_EVALUATED = 'evaluated';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUPERSEDED = 'superseded';
    public const STATUS_RETIRED = 'retired';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_FAILED = 'failed';

    public const IMMUTABLE_PROVENANCE_COLUMNS = [
        'ml_model_id',
        'version',
        'disk',
        'artifact_path',
        'checksum',
        'framework',
        'pipeline_version',
        'algorithm',
        'parameters',
        'metrics',
        'dataset_version_id',
        'training_job_id',
        'sector_id',
        'target_id',
        'task_type',
        'created_by',
        'provenance',
    ];

    public const LIFECYCLE_PROTECTED_COLUMNS = [
        'status',
        'is_active',
        'activated_by',
        'activated_at',
        'retired_at',
        'evaluated_at',
        'evaluated_by',
        'evaluation_status',
        'evaluation_report',
        'approved_at',
        'approved_by',
        'rejected_at',
        'rejected_by',
        'rejection_reason',
        'deactivated_at',
        'deactivated_by',
        'deactivation_reason',
        'superseded_at',
        'superseded_by_version_id',
    ];

    /**
     * Explicit finite-state lifecycle transitions permitted through governed services.
     *
     * @var array<string, array<int, string>>
     */
    public const ALLOWED_TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_TRAINING, self::STATUS_FAILED],
        self::STATUS_TRAINING => [self::STATUS_CANDIDATE, self::STATUS_FAILED],
        self::STATUS_CANDIDATE => [
            self::STATUS_EVALUATED,
            self::STATUS_APPROVED,
            self::STATUS_ACTIVE,
            self::STATUS_RETIRED,
            self::STATUS_REJECTED,
        ],
        self::STATUS_EVALUATED => [
            self::STATUS_APPROVED,
            self::STATUS_ACTIVE,
            self::STATUS_RETIRED,
            self::STATUS_REJECTED,
        ],
        self::STATUS_APPROVED => [
            self::STATUS_ACTIVE,
            self::STATUS_RETIRED,
            self::STATUS_REJECTED,
        ],
        self::STATUS_ACTIVE => [
            self::STATUS_SUPERSEDED,
            self::STATUS_RETIRED,
        ],
        self::STATUS_SUPERSEDED => [
            self::STATUS_ACTIVE,
            self::STATUS_RETIRED,
        ],
        self::STATUS_RETIRED => [
            self::STATUS_ACTIVE,
            self::STATUS_REJECTED,
        ],
        self::STATUS_REJECTED => [],
        self::STATUS_FAILED => [],
    ];

    private bool $allowGovernedMutation = false;

    protected $fillable = [
        'ml_model_id',
        'version',
        'disk',
        'artifact_path',
        'checksum',
        'framework',
        'pipeline_version',
        'algorithm',
        'parameters',
        'metrics',
        'evaluation_status',
        'evaluation_report',
        'evaluated_at',
        'evaluated_by',
        'approved_at',
        'approved_by',
        'rejected_at',
        'rejected_by',
        'rejection_reason',
        'status',
        'is_active',
        'created_by',
        'activated_by',
        'activated_at',
        'retired_at',
        'deactivated_at',
        'deactivated_by',
        'deactivation_reason',
        'superseded_at',
        'superseded_by_version_id',
        'dataset_version_id',
        'training_job_id',
        'sector_id',
        'target_id',
        'task_type',
        'provenance',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'metrics' => 'array',
            'evaluation_report' => 'array',
            'provenance' => 'array',
            'is_active' => 'boolean',
            'activated_at' => 'datetime',
            'retired_at' => 'datetime',
            'evaluated_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            if (! $version->allowGovernedMutation) {
                foreach (self::LIFECYCLE_PROTECTED_COLUMNS as $col) {
                    if ($version->isDirty($col)) {
                        throw new \LogicException("Mutasi langsung kolom lifecycle '{$col}' dilarang; gunakan MlModelGovernanceService.");
                    }
                }
            }

            foreach (self::IMMUTABLE_PROVENANCE_COLUMNS as $immutableCol) {
                if ($version->isDirty($immutableCol)) {
                    throw new \LogicException("Provenance model version bersifat immutable: kolom '{$immutableCol}' tidak boleh diubah.");
                }
            }

            if ($version->isDirty('status')) {
                $from = (string) $version->getOriginal('status');
                $to = (string) $version->status;
                $allowed = self::ALLOWED_TRANSITIONS[$from] ?? [];
                if ($from !== $to && ! in_array($to, $allowed, true)) {
                    throw new \LogicException("Transisi status versi model tidak diizinkan: '{$from}' -> '{$to}'.");
                }
            }

            if ($version->is_active && $version->status !== self::STATUS_ACTIVE) {
                throw new \LogicException("Flag is_active=true hanya sah untuk versi model berstatus 'active'.");
            }
        });
    }

    public function fill(array $attributes)
    {
        if ($this->exists && ! $this->allowGovernedMutation) {
            $blocked = array_intersect(
                array_keys($attributes),
                [...self::IMMUTABLE_PROVENANCE_COLUMNS, ...self::LIFECYCLE_PROTECTED_COLUMNS]
            );
            if ($blocked !== []) {
                throw new MassAssignmentException(sprintf(
                    'Perubahan langsung atribut terproteksi (%s) pada %s ditolak; gunakan jalur governance resmi.',
                    implode(', ', $blocked),
                    static::class
                ));
            }
        }

        return parent::fill($attributes);
    }

    /**
     * Execute a strictly controlled lifecycle state mutation from governance services.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function applyGovernedLifecycleChange(array $attributes): void
    {
        foreach (array_keys($attributes) as $key) {
            if (in_array($key, self::IMMUTABLE_PROVENANCE_COLUMNS, true)) {
                throw new \LogicException("Kolom provenance '{$key}' bersifat immutable dan tidak dapat diubah saat transisi lifecycle.");
            }
        }

        $this->allowGovernedMutation = true;
        try {
            $this->forceFill($attributes);
            $this->save();
        } finally {
            $this->allowGovernedMutation = false;
        }
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(MlModel::class, 'ml_model_id');
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class, 'dataset_version_id');
    }

    public function trainingJob(): BelongsTo
    {
        return $this->belongsTo(MlTrainingJob::class, 'training_job_id');
    }

    public function trainingJobs(): HasMany
    {
        return $this->hasMany(MlTrainingJob::class, 'candidate_model_version_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(MlModelApproval::class, 'model_version_id');
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(MlSector::class, 'sector_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(MlTarget::class, 'target_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function evaluatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluated_by');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function activatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    public function deactivatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deactivated_by');
    }

    public function supersededByVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_version_id');
    }
}
