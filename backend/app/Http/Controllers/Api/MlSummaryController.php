<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlPrediction;
use App\Models\MlPredictionJob;
use App\Models\MlPublication;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Services\DatasetGovernanceService;
use App\Services\MlReadinessService;
use App\Services\OfficialDataSourceCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;

class MlSummaryController extends Controller
{
    public function index(
        MlReadinessService $readinessService,
        OfficialDataSourceCatalogService $sourceCatalog,
        DatasetGovernanceService $governanceService,
    ): JsonResponse {
        $mlAuditQuery = AuditLog::query()->where(function ($q) {
            $q->where('action', 'like', 'dataset.%')
                ->orWhere('action', 'like', 'training.%')
                ->orWhere('action', 'like', 'prediction.%')
                ->orWhere('action', 'like', 'model.%')
                ->orWhere('action', 'like', 'publication.%');
        });
        $latestAudit = (clone $mlAuditQuery)->latest('id')->first();
        $targetReadiness = $readinessService->evaluateAllTargets(includeDeprecated: false);
        $readyTargetsCount = count(array_filter(
            $targetReadiness,
            static fn (array $item) => ($item['status'] ?? '') === MlReadinessService::STATUS_READY,
        ));
        $sourceSummary = $sourceCatalog->summary();
        $activeVersions = DatasetVersion::query()
            ->with('dataset:id,title,source,category,deleted_at')
            ->whereHas('dataset', static fn ($q) => $q->whereNull('deleted_at'))
            ->get(['id', 'dataset_id', 'status', 'metadata']);
        $qualityBreakdown = ['PASS' => 0, 'WARNING' => 0, 'FAIL' => 0, 'NOT_ASSESSED' => 0];
        $classificationBreakdown = ['OFFICIAL' => 0, 'PUBLIC_SECONDARY' => 0, 'INTERNAL_AGGREGATE' => 0, 'TEST_FIXTURE' => 0, 'SIMULATED' => 0];
        foreach ($activeVersions as $dv) {
            $meta = is_array($dv->metadata) ? $dv->metadata : [];
            $st = strtoupper((string) ($meta['data_quality_report']['overall_status'] ?? 'NOT_ASSESSED'));
            $qualityBreakdown[array_key_exists($st, $qualityBreakdown) ? $st : 'NOT_ASSESSED']++;
            $cls = $dv->dataset ? $governanceService->resolveDatasetClassification($dv->dataset, $dv) : 'INTERNAL_AGGREGATE';
            $classificationBreakdown[$cls] = ($classificationBreakdown[$cls] ?? 0) + 1;
        }

        $publicationsSummary = [
            'schema_ready' => Schema::hasTable('ml_publications'),
            'total' => 0,
            'published' => 0,
            'approved_pending' => 0,
            'internal_only' => 0,
            'not_publishable' => 0,
            'suppressed' => 0,
        ];
        if ($publicationsSummary['schema_ready']) {
            $publicationsSummary['total'] = MlPublication::query()->count();
            $publicationsSummary['published'] = MlPublication::query()->where('publication_status', MlPublication::STATUS_PUBLISHED)->count();
            $publicationsSummary['approved_pending'] = MlPublication::query()->where('publication_status', MlPublication::STATUS_APPROVED_PENDING_PUBLICATION)->count();
            $publicationsSummary['internal_only'] = MlPublication::query()->where('publication_status', MlPublication::STATUS_INTERNAL_ONLY)->count();
            $publicationsSummary['not_publishable'] = MlPublication::query()->where('publication_status', MlPublication::STATUS_NOT_PUBLISHABLE)->count();
            $publicationsSummary['suppressed'] = MlPublication::query()->where('publication_status', MlPublication::STATUS_SUPPRESSED)->count();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Ringkasan sistem ML berhasil diambil.',
            'data' => [
                'sectors' => [
                    'total' => MlSector::query()->count(),
                    'ready' => MlSector::query()->where('status', 'ready')->count(),
                    'not_ready' => MlSector::query()->where('status', '!=', 'ready')->count(),
                    'targets_total' => MlTarget::query()->where('status', '!=', 'deprecated')->count() ?: MlTarget::query()->count(),
                    'targets_total_all' => MlTarget::query()->count(),
                    'targets_ready' => $readyTargetsCount,
                ],
                'target_readiness' => $targetReadiness,
                'datasets' => [
                    'total' => Dataset::query()->count(),
                    'draft' => Dataset::query()->where('status', 'draft')->count(),
                    'validated' => Dataset::query()->where('status', 'validated')->count(),
                    'approved' => Dataset::query()->where('status', 'approved')->count(),
                    'rejected' => Dataset::query()->where('status', 'rejected')->count(),
                    'imported' => Dataset::query()->where('status', 'imported')->count(),
                    'needs_review' => Dataset::query()->where('status', 'needs_review')->count(),
                    'total_versions' => DatasetVersion::query()->count(),
                    'validated_versions' => DatasetVersion::query()
                        ->whereIn('status', ['validated', 'approved', 'imported'])
                        ->count(),
                    'approved_versions' => DatasetVersion::query()
                        ->whereIn('status', ['approved', 'imported'])
                        ->count(),
                ],
                'training' => [
                    'total_requests' => MlTrainingRequest::query()->count(),
                    'pending_requests' => MlTrainingRequest::query()->where('status', 'pending')->count(),
                    'approved_requests' => MlTrainingRequest::query()->where('status', 'approved')->count(),
                    'rejected_requests' => MlTrainingRequest::query()->where('status', 'rejected')->count(),
                    'total_jobs' => MlTrainingJob::query()->count(),
                    'queued_or_running_jobs' => MlTrainingJob::query()
                        ->whereIn('status', ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested'])
                        ->count(),
                    'completed_jobs' => MlTrainingJob::query()->where('status', 'completed')->count(),
                    'failed_jobs' => MlTrainingJob::query()->where('status', 'failed')->count(),
                    'cancelled_jobs' => MlTrainingJob::query()->where('status', 'cancelled')->count(),
                ],
                'models' => [
                    'total_models' => MlModel::query()->count(),
                    'total_versions' => MlModelVersion::query()->count(),
                    'draft_versions' => MlModelVersion::query()->where('status', 'draft')->count(),
                    'training_versions' => MlModelVersion::query()->where('status', 'training')->count(),
                    'candidate_versions' => MlModelVersion::query()->where('status', 'candidate')->count(),
                    'evaluated_versions' => MlModelVersion::query()->where('status', 'evaluated')->count(),
                    'approved_versions' => MlModelVersion::query()->where('status', 'approved')->count(),
                    'active_versions' => MlModelVersion::query()->where('is_active', true)->count(),
                    'superseded_versions' => MlModelVersion::query()->where('status', 'superseded')->count(),
                    'retired_versions' => MlModelVersion::query()->where('status', 'retired')->count(),
                    'rejected_versions' => MlModelVersion::query()->where('status', 'rejected')->count(),
                    'pending_approvals' => MlModelApproval::query()->where('status', 'pending')->count(),
                ],
                'predictions' => [
                    'total_jobs' => MlPredictionJob::query()->count(),
                    'queued_or_running_jobs' => MlPredictionJob::query()
                        ->whereIn('status', ['queued', 'running'])
                        ->count(),
                    'completed_jobs' => MlPredictionJob::query()->where('status', 'completed')->count(),
                    'failed_jobs' => MlPredictionJob::query()->where('status', 'failed')->count(),
                    'total_predictions' => MlPrediction::query()->count(),
                ],
                'publications' => $publicationsSummary,
                'audit' => [
                    'total_logs' => $mlAuditQuery->count(),
                    'latest_at' => $latestAudit?->created_at?->toIso8601String(),
                ],
                'sources' => $sourceSummary,
                'provenance' => [
                    'quality_breakdown' => $qualityBreakdown,
                    'classification_breakdown' => $classificationBreakdown,
                ],
            ],
        ]);
    }
}
