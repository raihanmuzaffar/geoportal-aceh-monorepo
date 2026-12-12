<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminMlMonitoringService
{
    private const CANONICAL_SECTORS = [
        'kependudukan' => 'Kependudukan',
        'pendidikan' => 'Pendidikan',
        'pertanian' => 'Pertanian',
        'kesehatan' => 'Kesehatan',
        'kebencanaan' => 'Kebencanaan',
    ];

    /**
     * Canonical targets mapped to their sector and final mandated algorithm.
     *
     * @var array<string, array{sector: string, algorithm: string}>
     */
    private const CANONICAL_TARGETS = [
        'population_cluster' => [
            'sector' => 'kependudukan',
            'algorithm' => 'K-Means',
        ],
        'population_forecast' => [
            'sector' => 'kependudukan',
            'algorithm' => 'SARIMAX',
        ],
        'education_indicator_rf' => [
            'sector' => 'pendidikan',
            'algorithm' => 'Random Forest',
        ],
        'agriculture_region_cluster' => [
            'sector' => 'pertanian',
            'algorithm' => 'K-Means',
        ],
        'health_region_cluster' => [
            'sector' => 'kesehatan',
            'algorithm' => 'K-Means',
        ],
        'disaster_risk_classification' => [
            'sector' => 'kebencanaan',
            'algorithm' => 'Random Forest Classifier',
        ],
    ];

    public function __construct(
        private readonly MlReadinessService $readinessService,
        private readonly MlPipelineRegistry $registry,
        private readonly MlModelExecutionPolicy $executionPolicy,
        private readonly ?OfficialDataSourceCatalogService $sourceCatalog = null,
    ) {}

    /**
     * Build complete read-only monitoring payload for administrative overview.
     *
     * @param  array{sector?: string, target?: string, status?: string, per_page?: int, page?: int}  $filters
     * @return array<string, mixed>
     */
    public function getMonitoringOverview(User $viewer, array $filters = []): array
    {
        $sectorFilter = isset($filters['sector']) && $filters['sector'] !== '' ? (string) $filters['sector'] : null;
        $targetFilter = isset($filters['target']) && $filters['target'] !== '' ? (string) $filters['target'] : null;
        $statusFilter = isset($filters['status']) && $filters['status'] !== '' ? (string) $filters['status'] : null;

        $canonicalSlugs = array_keys(self::CANONICAL_TARGETS);
        $canonicalTargetIds = MlTarget::query()
            ->whereIn('slug', $canonicalSlugs)
            ->where('status', '!=', 'deprecated')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $readinessEntries = collect($this->readinessService->evaluateAllTargets(includeDeprecated: false))
            ->filter(static fn (array $entry): bool => in_array((string) ($entry['target'] ?? ''), $canonicalSlugs, true))
            ->values();

        // Efficient grouped dataset aggregations
        $datasetsTotal = Dataset::query()->count();
        $datasetsUploaded = DatasetVersion::query()
            ->whereHas('dataset', static fn ($q) => $q->whereNull('deleted_at'))
            ->count();
        $datasetsValidated = DatasetVersion::query()
            ->whereHas('dataset', static fn ($q) => $q->whereNull('deleted_at'))
            ->whereIn('status', ['validated', 'passed', 'approved', 'imported'])
            ->count();
        $datasetsApproved = DatasetVersion::query()
            ->whereHas('dataset', static fn ($q) => $q->whereNull('deleted_at'))
            ->whereIn('status', ['approved', 'imported'])
            ->count();

        $catalogSummary = ($this->sourceCatalog ?? app(OfficialDataSourceCatalogService::class))->summary();
        $activeDatasetVersions = DatasetVersion::query()
            ->with('dataset:id,title,source,category,deleted_at')
            ->whereHas('dataset', static fn ($q) => $q->whereNull('deleted_at'))
            ->get(['id', 'dataset_id', 'status', 'metadata']);

        $qualityCounts = ['PASS' => 0, 'WARNING' => 0, 'FAIL' => 0, 'NOT_ASSESSED' => 0];
        $classificationCounts = ['OFFICIAL' => 0, 'PUBLIC_SECONDARY' => 0, 'INTERNAL_AGGREGATE' => 0, 'TEST_FIXTURE' => 0, 'SIMULATED' => 0];
        $provenanceCompleteCount = 0;
        $provenanceIncompleteCount = 0;
        $govHelper = app(DatasetGovernanceService::class);
        foreach ($activeDatasetVersions as $dv) {
            $meta = is_array($dv->metadata) ? $dv->metadata : [];
            $dqrStatus = strtoupper((string) ($meta['data_quality_report']['overall_status'] ?? 'NOT_ASSESSED'));
            if (! array_key_exists($dqrStatus, $qualityCounts)) {
                $dqrStatus = 'NOT_ASSESSED';
            }
            $qualityCounts[$dqrStatus]++;

            $cls = $dv->dataset
                ? $govHelper->resolveDatasetClassification($dv->dataset, $dv)
                : 'INTERNAL_AGGREGATE';
            $classificationCounts[$cls] = ($classificationCounts[$cls] ?? 0) + 1;

            $prov = is_array($meta['provenance'] ?? null)
                ? $meta['provenance']
                : (is_array($meta['dataset_contract']['provenance'] ?? null) ? $meta['dataset_contract']['provenance'] : []);
            if ($cls === DatasetGovernanceService::CLASS_OFFICIAL && ($prov['is_official_provenance_complete'] ?? false) === true) {
                $provenanceCompleteCount++;
            } else {
                $provenanceIncompleteCount++;
            }
        }

        $datasetSectorCounts = Dataset::query()
            ->selectRaw('category, COUNT(*) as total_count')
            ->groupBy('category')
            ->pluck('total_count', 'category');

        $approvedDatasetSectorCounts = DatasetVersion::query()
            ->join('datasets', 'datasets.id', '=', 'dataset_versions.dataset_id')
            ->whereNull('datasets.deleted_at')
            ->whereIn('dataset_versions.status', ['approved', 'imported'])
            ->selectRaw('datasets.category as sector_slug, COUNT(DISTINCT dataset_versions.dataset_id) as approved_datasets')
            ->groupBy('datasets.category')
            ->pluck('approved_datasets', 'sector_slug');

        $datasetLastUpdatedBySector = Dataset::query()
            ->selectRaw('category, MAX(updated_at) as last_updated_at')
            ->groupBy('category')
            ->pluck('last_updated_at', 'category');

        // Single grouped query for canonical model lifecycle counts (excluding legacy targets where linked)
        $versionStatusCounts = MlModelVersion::query()
            ->when(
                $canonicalTargetIds !== [],
                static fn ($q) => $q->where(function ($sub) use ($canonicalTargetIds): void {
                    $sub->whereIn('target_id', $canonicalTargetIds)
                        ->orWhereNull('target_id');
                }),
            )
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        // Verify strictly active canonical model versions against MlModelExecutionPolicy
        $activeCandidates = MlModelVersion::query()
            ->where('status', MlModelVersion::STATUS_ACTIVE)
            ->where('is_active', true)
            ->with(['model', 'sector', 'target', 'datasetVersion.dataset'])
            ->get();

        $verifiedActiveByTarget = [];
        $activeModelsUpdatedBySector = [];
        foreach ($activeCandidates as $activeVersion) {
            $targetSlug = (string) ($activeVersion->target?->slug ?? $activeVersion->model?->target ?? '');
            $sectorSlug = (string) ($activeVersion->sector?->slug ?? $activeVersion->model?->sector ?? '');
            if (! array_key_exists($targetSlug, self::CANONICAL_TARGETS)) {
                continue;
            }

            try {
                $this->executionPolicy->assertExecutableForPrediction(
                    $activeVersion,
                    $activeVersion->sector_id !== null ? (int) $activeVersion->sector_id : null,
                    $activeVersion->target_id !== null ? (int) $activeVersion->target_id : null,
                    $activeVersion->task_type,
                );
                $verifiedActiveByTarget[$targetSlug] = $activeVersion;
                if ($sectorSlug !== '') {
                    $ts = $activeVersion->activated_at?->toIso8601String() ?? $activeVersion->updated_at?->toIso8601String();
                    if ($ts && (! isset($activeModelsUpdatedBySector[$sectorSlug]) || $ts > $activeModelsUpdatedBySector[$sectorSlug])) {
                        $activeModelsUpdatedBySector[$sectorSlug] = $ts;
                    }
                }
            } catch (\RuntimeException) {
                // Fails execution policy: NOT counted as verified executable model
            }
        }

        // Training job status counts (strictly DB canonical training status)
        $jobStatusCounts = MlTrainingJob::query()
            ->selectRaw('LOWER(status) as job_status, COUNT(*) as total')
            ->groupBy(DB::raw('LOWER(status)'))
            ->pluck('total', 'job_status');

        $runningStatuses = ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested'];
        $trainingRunning = 0;
        foreach ($runningStatuses as $st) {
            $trainingRunning += (int) ($jobStatusCounts[$st] ?? 0);
        }
        $trainingCompleted = (int) ($jobStatusCounts['completed'] ?? 0);
        $trainingFailed = (int) (($jobStatusCounts['failed'] ?? 0) + ($jobStatusCounts['cancelled'] ?? 0));

        $pendingApprovalsCount = MlModelApproval::query()
            ->where('status', 'pending')
            ->count();

        $sectorsTotal = count(self::CANONICAL_SECTORS);
        $canonicalTargetsTotal = count(self::CANONICAL_TARGETS);
        $allTargetsTotal = MlTarget::query()->count();
        $targetsReadyCount = $readinessEntries->filter(
            fn (array $entry): bool => ($entry['status'] ?? '') === MlReadinessService::STATUS_READY
                && isset($verifiedActiveByTarget[(string) ($entry['target'] ?? '')]),
        )->count();

        $latestJobsBySector = $this->resolveLatestTrainingBySector();

        // Build 5 Sector Cards
        $sectorCards = $this->buildSectorCards(
            $readinessEntries,
            $datasetSectorCounts,
            $approvedDatasetSectorCounts,
            $verifiedActiveByTarget,
            $latestJobsBySector,
            $datasetLastUpdatedBySector,
            $activeModelsUpdatedBySector,
            $sectorFilter,
        );

        $sectorsReadyCount = count(array_filter(
            $this->buildSectorCards(
                $readinessEntries,
                $datasetSectorCounts,
                $approvedDatasetSectorCounts,
                $verifiedActiveByTarget,
                $latestJobsBySector,
                $datasetLastUpdatedBySector,
                $activeModelsUpdatedBySector,
                null,
            ),
            static fn (array $card): bool => $card['readiness_status'] === MlReadinessService::STATUS_READY,
        ));

        // Build 6 Canonical Target Monitoring Table Rows
        $targetRows = $this->buildCanonicalTargetRows(
            $readinessEntries,
            $verifiedActiveByTarget,
            $sectorFilter,
            $targetFilter,
            $statusFilter,
        );

        // Lifecycle breakdown for charts & read-only governance summary
        $lifecycleCounts = [
            'candidate' => (int) ($versionStatusCounts['candidate'] ?? 0),
            'evaluated' => (int) ($versionStatusCounts['evaluated'] ?? 0),
            'approved' => (int) ($versionStatusCounts['approved'] ?? 0),
            'active' => count($verifiedActiveByTarget),
            'superseded' => (int) ($versionStatusCounts['superseded'] ?? 0),
            'retired' => (int) ($versionStatusCounts['retired'] ?? 0),
            'rejected' => (int) ($versionStatusCounts['rejected'] ?? 0),
        ];
        $totalVersionsTracked = array_sum($lifecycleCounts);

        $recentGovernanceLogs = AuditLog::query()
            ->where(static function ($q): void {
                $q->where('action', 'like', 'model.%')
                    ->orWhere('action', 'like', 'training.%')
                    ->orWhere('action', 'like', 'dataset.%')
                    ->orWhere('action', 'like', 'publication.%');
            })
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(static function (AuditLog $log): array {
                $changes = is_array($log->changes) ? $log->changes : [];

                return [
                    'id' => $log->id,
                    'action' => $log->action,
                    'sector' => is_string($changes['sector'] ?? null) ? $changes['sector'] : null,
                    'target' => is_string($changes['target'] ?? null) ? $changes['target'] : null,
                    'model_version' => is_string($changes['model_version'] ?? null) ? $changes['model_version'] : null,
                    'actor_role' => is_string($changes['actor_role'] ?? null) ? $changes['actor_role'] : 'sistem',
                    'result' => is_string($changes['result'] ?? null) ? $changes['result'] : null,
                    'reason' => is_string($changes['reason'] ?? null) ? $changes['reason'] : null,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $notices = $this->buildMonitoringNotices(
            $datasetsTotal,
            $datasetsApproved,
            count($verifiedActiveByTarget),
            $lifecycleCounts['candidate'],
            $pendingApprovalsCount,
            $trainingFailed,
            $readinessEntries,
        );

        $trainingActivity = $this->getPaginatedTrainingActivity($viewer, $filters);

        $overview = [
            'sectors_total' => $sectorsTotal,
            'sectors_ready' => $sectorsReadyCount,
            'canonical_targets_total' => $canonicalTargetsTotal,
            'all_targets_total' => $allTargetsTotal,
            'targets_ready' => $targetsReadyCount,
            'datasets_total' => $datasetsTotal,
            'datasets_uploaded' => $datasetsUploaded,
            'datasets_validated' => $datasetsValidated,
            'datasets_approved' => $datasetsApproved,
            'official_sources_total' => $catalogSummary['total_sources'] ?? 0,
            'official_sources_verified' => $catalogSummary['verified_sources'] ?? 0,
            'official_sources_downloadable' => $catalogSummary['download_or_license_verified'] ?? 0,
            'official_sources_manual_access' => $catalogSummary['requires_manual_access'] ?? 0,
            'official_sources_unavailable' => $catalogSummary['unavailable_sources'] ?? 0,
            'datasets_official' => $classificationCounts['OFFICIAL'],
            'datasets_fixture_or_simulated' => $classificationCounts['TEST_FIXTURE'] + $classificationCounts['SIMULATED'],
            'datasets_quality_pass' => $qualityCounts['PASS'],
            'datasets_quality_warning' => $qualityCounts['WARNING'],
            'datasets_quality_fail' => $qualityCounts['FAIL'],
            'provenance_complete_versions' => $provenanceCompleteCount,
            'provenance_incomplete_versions' => $provenanceIncompleteCount,
            'models_active_verified' => count($verifiedActiveByTarget),
            'models_candidate' => $lifecycleCounts['candidate'],
            'models_evaluated' => $lifecycleCounts['evaluated'],
            'models_approved' => $lifecycleCounts['approved'],
            'models_retired' => $lifecycleCounts['retired'],
            'models_superseded' => $lifecycleCounts['superseded'],
            'models_rejected' => $lifecycleCounts['rejected'],
            'pending_approvals' => $pendingApprovalsCount,
            'training_jobs_running' => $trainingRunning,
            'training_jobs_completed' => $trainingCompleted,
            'training_jobs_failed' => $trainingFailed,
            'training_jobs_total' => $trainingRunning + $trainingCompleted + $trainingFailed,
        ];

        $datasetBySectorChart = array_values(array_map(
            static fn (string $slug, string $label) => [
                'sector' => $slug,
                'name' => $label,
                'total' => (int) ($datasetSectorCounts[$slug] ?? 0),
                'approved' => (int) ($approvedDatasetSectorCounts[$slug] ?? 0),
            ],
            array_keys(self::CANONICAL_SECTORS),
            array_values(self::CANONICAL_SECTORS),
        ));

        return [
            'overview' => $overview,
            'notices' => $notices,
            'sectors' => $sectorCards,
            'targets' => $targetRows,
            'charts' => [
                'has_dataset_data' => $datasetsTotal > 0,
                'has_model_data' => $totalVersionsTracked > 0,
                'has_training_data' => ($trainingRunning + $trainingCompleted + $trainingFailed) > 0,
                'dataset_distribution_by_sector' => $datasetBySectorChart,
                'model_lifecycle_distribution' => [
                    ['status' => 'candidate', 'label' => 'Candidate', 'count' => $lifecycleCounts['candidate']],
                    ['status' => 'evaluated', 'label' => 'Evaluated', 'count' => $lifecycleCounts['evaluated']],
                    ['status' => 'approved', 'label' => 'Approved', 'count' => $lifecycleCounts['approved']],
                    ['status' => 'active', 'label' => 'Active', 'count' => $lifecycleCounts['active']],
                    ['status' => 'superseded', 'label' => 'Superseded', 'count' => $lifecycleCounts['superseded']],
                    ['status' => 'retired', 'label' => 'Retired', 'count' => $lifecycleCounts['retired']],
                    ['status' => 'rejected', 'label' => 'Rejected', 'count' => $lifecycleCounts['rejected']],
                ],
                'training_status_distribution' => [
                    ['status' => 'running', 'label' => 'Berjalan', 'count' => $trainingRunning],
                    ['status' => 'completed', 'label' => 'Berhasil', 'count' => $trainingCompleted],
                    ['status' => 'failed', 'label' => 'Gagal / Dibatalkan', 'count' => $trainingFailed],
                ],
            ],
            'governance_summary' => [
                'read_only' => true,
                'awaiting_evaluation' => $lifecycleCounts['candidate'],
                'awaiting_approval' => $pendingApprovalsCount,
                'approved_versions' => $lifecycleCounts['approved'],
                'active_versions' => $lifecycleCounts['active'],
                'rejected_versions' => $lifecycleCounts['rejected'],
                'superseded_versions' => $lifecycleCounts['superseded'],
                'retired_versions' => $lifecycleCounts['retired'],
                'recent_events' => $recentGovernanceLogs,
                'official_sources_summary' => $catalogSummary,
                'dataset_quality_breakdown' => $qualityCounts,
                'dataset_classification_breakdown' => $classificationCounts,
                'provenance_completeness' => [
                    'official_complete' => $provenanceCompleteCount,
                    'incomplete_or_non_official' => $provenanceIncompleteCount,
                ],
                'workspace_notice' => 'Monitoring ini bersifat hanya-baca. Seluruh training, evaluasi, approval, aktivasi, penolakan, dan rollback dikelola eksklusif oleh admin_ml melalui ML Governance Workspace.',
            ],
            'training_activity' => $trainingActivity,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Paginated & filtered ML training activity strictly read-only without PII leakage.
     *
     * @param  array{sector?: string, target?: string, status?: string, per_page?: int, page?: int}  $filters
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, int>}
     */
    public function getPaginatedTrainingActivity(User $viewer, array $filters = []): array
    {
        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 10)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $canViewRequesterName = in_array($viewer->role, ['admin', 'admin_ml'], true);

        $query = MlTrainingJob::query()
            ->with([
                'sector:id,slug,name',
                'target:id,slug,name,algorithms',
                'trainingRequest:id,ml_model_id,requested_by,parameters,sector_id,target_id',
                'trainingRequest.model:id,sector,target,name',
                'trainingRequest.requestedByUser:id,name,role',
            ])
            ->latest('id');

        if (! empty($filters['sector'])) {
            $sectorSlug = (string) $filters['sector'];
            $query->whereHas('sector', static fn ($q) => $q->where('slug', $sectorSlug));
        }

        if (! empty($filters['target'])) {
            $targetSlug = (string) $filters['target'];
            $query->whereHas('target', static fn ($q) => $q->where('slug', $targetSlug));
        }

        if (! empty($filters['status'])) {
            $status = strtolower((string) $filters['status']);
            if ($status === 'running') {
                $query->whereIn(DB::raw('LOWER(status)'), ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested']);
            } elseif ($status === 'failed') {
                $query->whereIn(DB::raw('LOWER(status)'), ['failed', 'cancelled']);
            } else {
                $query->whereRaw('LOWER(status) = ?', [$status]);
            }
        }

        $paginated = $query->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginated->items())->map(function (MlTrainingJob $job) use ($canViewRequesterName): array {
            $sectorSlug = $job->sector?->slug ?? $job->trainingRequest?->model?->sector ?? 'tidak_diketahui';
            $targetSlug = $job->target?->slug ?? $job->trainingRequest?->model?->target ?? null;
            $canonicalAlgo = $targetSlug && isset(self::CANONICAL_TARGETS[$targetSlug])
                ? self::CANONICAL_TARGETS[$targetSlug]['algorithm']
                : ($job->target?->algorithms[0] ?? 'N/A');

            $requester = $job->trainingRequest?->requestedByUser;
            $requesterRole = $requester?->role;
            $requesterLabel = $requester
                ? ($canViewRequesterName ? "{$requester->name} ({$requesterRole})" : strtoupper((string) $requesterRole))
                : 'Sistem';

            return [
                'id' => $job->id,
                'job_uuid' => $job->job_uuid,
                'sector' => $sectorSlug,
                'target' => $targetSlug ?? 'tidak_diketahui',
                'algorithm' => $canonicalAlgo,
                'status' => strtolower((string) $job->status),
                'lifecycle_status' => $job->lifecycle_status,
                'progress' => (int) $job->progress,
                'started_at' => $job->started_at?->toIso8601String(),
                'completed_at' => $job->completed_at?->toIso8601String(),
                'created_at' => $job->created_at?->toIso8601String(),
                'duration_seconds' => $job->duration_seconds,
                'requester_role' => $requesterRole,
                'requester_label' => $requesterLabel,
            ];
        })->values()->all();

        return [
            'items' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ];
    }

    /**
     * @return array<string, array{status: string, at: ?string}>
     */
    private function resolveLatestTrainingBySector(): array
    {
        $jobs = MlTrainingJob::query()
            ->with(['sector:id,slug', 'trainingRequest.model:id,sector'])
            ->latest('id')
            ->limit(60)
            ->get();

        $out = [];
        foreach ($jobs as $job) {
            $slug = $job->sector?->slug ?? $job->trainingRequest?->model?->sector;
            if (! is_string($slug) || $slug === '' || isset($out[$slug])) {
                continue;
            }
            $ts = $job->completed_at?->toIso8601String()
                ?? $job->started_at?->toIso8601String()
                ?? $job->updated_at?->toIso8601String();
            $out[$slug] = [
                'status' => strtolower((string) $job->status),
                'at' => $ts,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $readinessEntries
     * @param  Collection<string, int|string>  $datasetSectorCounts
     * @param  Collection<string, int|string>  $approvedDatasetSectorCounts
     * @param  array<string, MlModelVersion>  $verifiedActiveByTarget
     * @param  array<string, array{status: string, at: ?string}>  $latestJobsBySector
     * @param  Collection<string, string>  $datasetLastUpdatedBySector
     * @param  array<string, string>  $activeModelsUpdatedBySector
     * @return array<int, array<string, mixed>>
     */
    private function buildSectorCards(
        Collection $readinessEntries,
        Collection $datasetSectorCounts,
        Collection $approvedDatasetSectorCounts,
        array $verifiedActiveByTarget,
        array $latestJobsBySector,
        Collection $datasetLastUpdatedBySector,
        array $activeModelsUpdatedBySector,
        ?string $sectorFilter,
    ): array {
        $sectors = [];
        foreach (self::CANONICAL_SECTORS as $sectorSlug => $sectorLabel) {
            if ($sectorFilter !== null && $sectorFilter !== $sectorSlug) {
                continue;
            }

            $sectorTargets = array_keys(array_filter(
                self::CANONICAL_TARGETS,
                static fn (array $meta): bool => $meta['sector'] === $sectorSlug,
            ));

            $targetEntries = $readinessEntries->where('sector', $sectorSlug)->values();
            $readyTargets = $targetEntries->filter(
                fn (array $entry): bool => ($entry['status'] ?? '') === MlReadinessService::STATUS_READY
                    && isset($verifiedActiveByTarget[(string) ($entry['target'] ?? '')]),
            )->count();

            $activeModelsCount = count(array_filter(
                $sectorTargets,
                static fn (string $slug): bool => isset($verifiedActiveByTarget[$slug]),
            ));

            $readinessStatus = $this->resolveSectorReadinessStatus($targetEntries, $readyTargets, count($sectorTargets));
            $lastTraining = $latestJobsBySector[$sectorSlug] ?? null;

            $timestamps = array_filter([
                isset($datasetLastUpdatedBySector[$sectorSlug]) ? (string) $datasetLastUpdatedBySector[$sectorSlug] : null,
                $activeModelsUpdatedBySector[$sectorSlug] ?? null,
                $lastTraining['at'] ?? null,
            ]);
            rsort($timestamps);

            $sectors[] = [
                'sector' => $sectorSlug,
                'name' => $sectorLabel,
                'canonical_targets_count' => count($sectorTargets),
                'ready_targets_count' => $readyTargets,
                'targets' => $sectorTargets,
                'datasets_total' => (int) ($datasetSectorCounts[$sectorSlug] ?? 0),
                'datasets_approved' => (int) ($approvedDatasetSectorCounts[$sectorSlug] ?? 0),
                'active_models_count' => $activeModelsCount,
                'readiness_status' => $readinessStatus,
                'last_training_status' => $lastTraining['status'] ?? 'Belum ada aktivitas',
                'last_training_at' => $lastTraining['at'] ?? null,
                'last_updated_at' => $timestamps[0] ?? null,
            ];
        }

        return $sectors;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $targetEntries
     */
    private function resolveSectorReadinessStatus(Collection $targetEntries, int $readyCount, int $expectedTotal): string
    {
        if ($expectedTotal > 0 && $readyCount === $expectedTotal) {
            return MlReadinessService::STATUS_READY;
        }
        if ($readyCount > 0) {
            return MlReadinessService::STATUS_DEGRADED;
        }

        $statuses = $targetEntries->pluck('status')->all();
        if (in_array(MlReadinessService::STATUS_INCOMPATIBLE_MODEL, $statuses, true)) {
            return MlReadinessService::STATUS_INCOMPATIBLE_MODEL;
        }
        if (in_array(MlReadinessService::STATUS_DEGRADED, $statuses, true)) {
            return MlReadinessService::STATUS_DEGRADED;
        }
        if (in_array(MlReadinessService::STATUS_MODEL_INACTIVE, $statuses, true)) {
            return MlReadinessService::STATUS_MODEL_INACTIVE;
        }
        if (in_array(MlReadinessService::STATUS_INVALID_DATA, $statuses, true)) {
            return MlReadinessService::STATUS_INVALID_DATA;
        }
        if (in_array(MlReadinessService::STATUS_INSUFFICIENT_DATA, $statuses, true)) {
            return MlReadinessService::STATUS_INSUFFICIENT_DATA;
        }

        return MlReadinessService::STATUS_NO_DATA;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $readinessEntries
     * @param  array<string, MlModelVersion>  $verifiedActiveByTarget
     * @return array<int, array<string, mixed>>
     */
    private function buildCanonicalTargetRows(
        Collection $readinessEntries,
        array $verifiedActiveByTarget,
        ?string $sectorFilter,
        ?string $targetFilter,
        ?string $statusFilter,
    ): array {
        $rows = [];
        $hasPublicationTable = Schema::hasTable('ml_publications');
        $latestPublicationByTarget = $hasPublicationTable
            ? MlPublication::query()
                ->select(['target_slug', 'publication_status', 'id'])
                ->latest('id')
                ->get()
                ->groupBy('target_slug')
                ->map(static function ($group): string {
                    $published = $group->firstWhere('publication_status', MlPublication::STATUS_PUBLISHED);

                    return (string) ($published?->publication_status ?? $group->first()->publication_status);
                })
            : collect();

        $latestVersionByTarget = MlModelVersion::query()
            ->with(['target:id,slug', 'model:id,target', 'datasetVersion.dataset'])
            ->latest('id')
            ->get()
            ->groupBy(static fn (MlModelVersion $v): string => (string) ($v->target?->slug ?? $v->model?->target ?? ''))
            ->map(static fn (Collection $group) => $group->first());

        $sourceSummaryBySector = collect($this->sourceCatalog?->summary()['by_sector']
            ?? app(OfficialDataSourceCatalogService::class)->summary()['by_sector']
            ?? [])->keyBy('sector');

        foreach (self::CANONICAL_TARGETS as $targetSlug => $spec) {
            $sectorSlug = $spec['sector'];
            if ($sectorFilter !== null && $sectorFilter !== $sectorSlug) {
                continue;
            }
            if ($targetFilter !== null && $targetFilter !== $targetSlug) {
                continue;
            }

            $entry = $readinessEntries->firstWhere('target', $targetSlug) ?? [];
            $pipeline = $this->registry->get($sectorSlug, $targetSlug) ?? [];
            $activeVersion = $verifiedActiveByTarget[$targetSlug] ?? null;
            $overallStatus = (string) ($entry['status'] ?? MlReadinessService::STATUS_NO_DATA);

            if ($statusFilter !== null && strtoupper($statusFilter) !== strtoupper($overallStatus)) {
                continue;
            }

            $inferenceStatus = (string) ($entry['inference_readiness']['status'] ?? MlReadinessService::STATUS_MODEL_NOT_AVAILABLE);
            $executionStatus = $activeVersion !== null
                ? ($entry['inference_readiness']['ready'] ?? false
                    ? 'EXECUTABLE'
                    : 'POLICY_VERIFIED_RUNTIME_UNAVAILABLE')
                : ($inferenceStatus === MlReadinessService::STATUS_INCOMPATIBLE_MODEL ? 'BLOCKED_BY_POLICY' : 'NO_ACTIVE_MODEL');

            $evaluationReadiness = $activeVersion?->evaluation_status
                ? strtoupper((string) $activeVersion->evaluation_status)
                : ((($entry['deployment_readiness']['evaluated_versions_count'] ?? 0) > 0)
                    ? 'EVALUATED_PENDING_APPROVAL'
                    : ((($entry['deployment_readiness']['candidate_versions_count'] ?? 0) > 0)
                        ? 'CANDIDATE_AWAITING_EVALUATION'
                        : 'NOT_EVALUATED'));

            $latestCandidate = $latestVersionByTarget->get($targetSlug);
            $latestMetrics = is_array($latestCandidate?->metrics) ? $latestCandidate->metrics : [];
            $latestProv = is_array($latestCandidate?->provenance) ? $latestCandidate->provenance : [];
            $latestDsClass = $latestProv['dataset_classification']
                ?? $latestCandidate?->datasetVersion?->metadata['provenance']['dataset_classification']
                ?? null;
            $baselineSummary = is_array($latestMetrics['baseline_comparison'] ?? null)
                ? ($latestMetrics['baseline_comparison']['summary'] ?? null)
                : null;
            $pubStatus = $hasPublicationTable
                ? (string) ($latestPublicationByTarget[$targetSlug] ?? 'Belum tersedia')
                : 'Belum tersedia';
            $isFixtureOrSim = in_array(strtoupper((string) $latestDsClass), ['TEST_FIXTURE', 'SIMULATED'], true);
            $pubEligibility = match (true) {
                $pubStatus === MlPublication::STATUS_PUBLISHED => 'PUBLISHED',
                $activeVersion === null => 'NO_ACTIVE_MODEL',
                $isFixtureOrSim => 'BLOCKED_FIXTURE_OR_SIMULATED',
                default => 'ELIGIBLE_FOR_REVIEW',
            };
            $sectorSrcSummary = $sourceSummaryBySector->get($sectorSlug, []);

            $rows[] = [
                'target' => $targetSlug,
                'target_name' => (string) ($entry['target_name'] ?? ($pipeline['model_name'] ?? $targetSlug)),
                'sector' => $sectorSlug,
                'sector_name' => self::CANONICAL_SECTORS[$sectorSlug],
                'algorithm' => $spec['algorithm'],
                'pipeline_version' => (string) ($activeVersion?->pipeline_version ?? $entry['pipeline_version'] ?? ($pipeline['pipeline_version'] ?? '2.1.0')),
                'dataset_readiness' => (string) ($entry['training_readiness']['eligibility_status'] ?? $entry['eligibility_status'] ?? 'NO_DATA'),
                'training_readiness' => (string) ($entry['training_readiness']['status'] ?? MlReadinessService::STATUS_NO_DATA),
                'evaluation_readiness' => $evaluationReadiness,
                'overall_status' => $overallStatus,
                'execution_status' => $executionStatus,
                'publication_status' => $pubStatus,
                'publication_eligibility' => $pubEligibility,
                'official_sources_verified' => (int) ($sectorSrcSummary['verified'] ?? 0),
                'candidate_quality' => $latestCandidate ? [
                    'version' => $latestCandidate->version,
                    'status' => $latestCandidate->status,
                    'evaluation_status' => $latestCandidate->evaluation_status,
                    'dataset_classification' => $latestDsClass,
                    'baseline_summary' => $baselineSummary,
                ] : null,
                'active_model' => $activeVersion ? [
                    'version' => $activeVersion->version,
                    'status' => 'active',
                    'is_executable' => true,
                    'checksum_prefix' => substr((string) $activeVersion->checksum, 0, 12),
                    'activated_at' => $activeVersion->activated_at?->toIso8601String(),
                    'evaluation_status' => $activeVersion->evaluation_status ?? 'passed',
                ] : null,
                'reasons' => is_array($entry['reasons'] ?? null)
                    ? $entry['reasons']
                    : ['Target sudah terdaftar, tetapi belum memiliki data pelatihan atau model aktif.'],
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $readinessEntries
     * @return array<int, array{level: string, code: string, message: string}>
     */
    private function buildMonitoringNotices(
        int $datasetsTotal,
        int $datasetsApproved,
        int $activeModelsCount,
        int $candidateCount,
        int $pendingApprovals,
        int $failedTrainingJobs,
        Collection $readinessEntries,
    ): array {
        $notices = [];

        if ($datasetsTotal === 0) {
            $notices[] = [
                'level' => 'info',
                'code' => 'NO_DATASETS_UPLOADED',
                'message' => 'Belum ada dataset yang diunggah ke platform. Target ML tetap terdaftar dengan angka kesiapan 0.',
            ];
        } elseif ($datasetsApproved === 0) {
            $notices[] = [
                'level' => 'warning',
                'code' => 'NO_APPROVED_DATASETS',
                'message' => 'Dataset tersedia, namun belum ada versi dataset berstatus APPROVED yang siap dilatih.',
            ];
        }

        if ($activeModelsCount === 0) {
            $notices[] = [
                'level' => 'warning',
                'code' => 'NO_ACTIVE_EXECUTION_MODELS',
                'message' => 'Belum ada model aktif yang memenuhi execution policy pada keenam target kanonik.',
            ];
        }

        $unavailableFastApi = $readinessEntries->filter(
            static fn (array $entry): bool => ($entry['inference_readiness']['fastapi_status'] ?? 'unavailable') !== 'available',
        )->count();
        if ($unavailableFastApi > 0 && $readinessEntries->isNotEmpty()) {
            $notices[] = [
                'level' => 'warning',
                'code' => 'FASTAPI_RUNTIME_DEGRADED',
                'message' => "{$unavailableFastApi} dari {$readinessEntries->count()} target kanonik belum dilaporkan siap oleh runtime ML Service.",
            ];
        }

        if ($candidateCount > 0 || $pendingApprovals > 0) {
            $notices[] = [
                'level' => 'info',
                'code' => 'GOVERNANCE_ACTION_PENDING',
                'message' => "Terdapat {$candidateCount} kandidat menunggu evaluasi/persetujuan dan {$pendingApprovals} tiket approval governance untuk ditinjau oleh admin_ml.",
            ];
        }

        if ($failedTrainingJobs > 0) {
            $notices[] = [
                'level' => 'warning',
                'code' => 'FAILED_TRAINING_JOBS_PRESENT',
                'message' => "Tercatat {$failedTrainingJobs} training job berstatus gagal atau dibatalkan.",
            ];
        }

        return $notices;
    }
}
