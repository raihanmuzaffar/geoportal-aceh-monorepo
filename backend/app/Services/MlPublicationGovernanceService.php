<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPredictionJob;
use App\Models\MlPublication;
use App\Models\MlPublicationApproval;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MlPublicationGovernanceService
{
    public function __construct(
        private readonly MlPublicationEligibilityService $eligibilityService,
        private readonly GeoJsonPublicationValidator $geoValidator,
    ) {}

    /**
     * Create a new publication record (never auto-published; fails fast on PII, invalid GeoJSON, or ineligible provenance).
     *
     * @param  array<string, mixed>  $data
     */
    public function createPublication(
        User $actor,
        array $data,
        ?Request $request = null,
    ): MlPublication {
        $version = MlModelVersion::query()
            ->with(['model', 'sector', 'target', 'datasetVersion.dataset', 'trainingJob'])
            ->findOrFail((int) $data['model_version_id']);

        $sector = $version->sector ?? MlSector::query()->where('slug', $data['sector_slug'] ?? $version->model?->sector)->firstOrFail();
        $target = $version->target ?? MlTarget::query()->where('slug', $data['target_slug'] ?? $version->model?->target)->firstOrFail();
        $model = $version->model ?? MlModel::query()->findOrFail($version->ml_model_id);

        if (! empty($data['sector_slug']) && strtolower((string) $data['sector_slug']) !== strtolower((string) $sector->slug)) {
            throw new GovernanceException('SECTOR_MISMATCH', 'Sector publikasi tidak cocok dengan sector model version.', 422);
        }
        if (! empty($data['target_slug']) && strtolower((string) $data['target_slug']) !== strtolower((string) $target->slug)) {
            throw new GovernanceException('TARGET_MISMATCH', 'Target publikasi tidak cocok dengan target model version.', 422);
        }

        $dsVersionId = (int) ($data['dataset_version_id'] ?? $version->dataset_version_id);
        $dsVersion = DatasetVersion::query()->with('dataset')->findOrFail($dsVersionId);
        $trainingJobId = $data['training_job_id'] ?? $version->training_job_id;
        $predictionJobId = $data['prediction_job_id'] ?? null;
        if ($predictionJobId !== null) {
            $predJob = MlPredictionJob::query()->findOrFail((int) $predictionJobId);
            if ($predJob->model_version_id !== null && (int) $predJob->model_version_id !== (int) $version->id) {
                throw new GovernanceException('PREDICTION_JOB_MISMATCH', 'Prediction job tidak berasal dari model version yang sama.', 422);
            }
        }
        if ($trainingJobId !== null) {
            MlTrainingJob::query()->findOrFail((int) $trainingJobId);
        }

        $geoJsonPayload = isset($data['geojson']) && is_array($data['geojson']) ? $data['geojson'] : null;
        if ($geoJsonPayload !== null) {
            $geoCheck = $this->geoValidator->validateFeatureCollection($geoJsonPayload);
            if (! $geoCheck['valid']) {
                throw new GovernanceException(
                    'PUBLICATION_GEOJSON_INVALID',
                    'GeoJSON layer publikasi tidak valid: '.implode('; ', $geoCheck['errors']),
                    422,
                    ['geo_errors' => $geoCheck['errors']]
                );
            }
        }

        $publicPayload = isset($data['public_payload']) && is_array($data['public_payload']) ? $data['public_payload'] : [];
        $evaluationSummary = isset($data['evaluation_summary']) && is_array($data['evaluation_summary']) ? $data['evaluation_summary'] : [];

        try {
            $this->geoValidator->assertNoPii([
                'title' => $data['title'] ?? '',
                'summary' => $data['summary'] ?? '',
                'evaluation_summary' => $evaluationSummary,
                'public_payload' => $publicPayload,
            ], 'publication_input');
        } catch (\RuntimeException $exception) {
            throw new GovernanceException('PUBLICATION_PII_DETECTED', $exception->getMessage(), 422);
        }

        $uuid = (string) Str::uuid();
        $hasGeojson = $geoJsonPayload !== null || (bool) ($data['has_geojson'] ?? false);
        $geojsonDisk = null;
        $geojsonPath = null;
        $featureCount = 0;

        if ($geoJsonPayload !== null) {
            $geojsonDisk = config('filesystems.default', 'local') === 'public' ? 'local' : (string) config('filesystems.default', 'local');
            $geojsonPath = "ml_publications/{$uuid}/layer.geojson";
            Storage::disk($geojsonDisk)->put(
                $geojsonPath,
                json_encode($geoJsonPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );
            $featureCount = count($geoJsonPayload['features'] ?? []);
        }

        $initialScope = (string) ($data['publication_scope'] ?? MlPublication::SCOPE_PUBLIC_ALL);
        if (! in_array($initialScope, MlPublication::ALLOWED_SCOPES, true)) {
            $initialScope = MlPublication::SCOPE_PUBLIC_ALL;
        }

        $draft = new MlPublication([
            'publication_uuid' => $uuid,
            'sector_id' => $sector->id,
            'target_id' => $target->id,
            'ml_model_id' => $model->id,
            'model_version_id' => $version->id,
            'dataset_id' => $dsVersion->dataset_id,
            'dataset_version_id' => $dsVersion->id,
            'training_job_id' => $trainingJobId,
            'prediction_job_id' => $predictionJobId,
            'sector_slug' => $sector->slug,
            'target_slug' => $target->slug,
            'publication_status' => MlPublication::STATUS_NOT_PUBLISHABLE,
            'publication_scope' => $initialScope,
            'title' => (string) $data['title'],
            'summary' => (string) $data['summary'],
            'data_period' => (string) $data['data_period'],
            'data_source' => (string) $data['data_source'],
            'algorithm' => (string) ($data['algorithm'] ?? ($version->algorithm ?: '')),
            'pipeline_version' => (string) ($data['pipeline_version'] ?? ($version->pipeline_version ?: '2.1.0')),
            'methodology' => (string) $data['methodology'],
            'limitations' => (string) $data['limitations'],
            'spatial_coverage' => $data['spatial_coverage'] ?? 'Provinsi Aceh',
            'has_geojson' => $hasGeojson,
            'geojson_disk' => $geojsonDisk,
            'geojson_path' => $geojsonPath,
            'geojson_feature_count' => $featureCount,
            'evaluation_summary' => $evaluationSummary,
            'public_payload' => $publicPayload,
            'analyzed_at' => isset($data['analyzed_at']) ? $data['analyzed_at'] : now(),
            'created_by' => $actor->id,
            'is_latest_for_target' => false,
        ]);

        // Hydrate relations prior to gate assessment so DB lookups never fail on unsaved model
        $draft->setRelation('sector', $sector);
        $draft->setRelation('target', $target);
        $draft->setRelation('model', $model);
        $draft->setRelation('modelVersion', $version);
        $draft->setRelation('dataset', $dsVersion->dataset);
        $draft->setRelation('datasetVersion', $dsVersion);

        if ($hasGeojson && $geoJsonPayload === null) {
            $geoJsonPayload = $this->loadStoredGeoJson($draft);
            if (is_array($geoJsonPayload)) {
                $draft->geojson_feature_count = count($geoJsonPayload['features'] ?? []);
            }
        }

        $gate = $this->eligibilityService->evaluate($draft, $geoJsonPayload);
        $allowNotPublishableDraft = (bool) ($data['allow_not_publishable_draft'] ?? false);

        if (! $gate['passed'] && ! $allowNotPublishableDraft) {
            if ($geojsonDisk && $geojsonPath) {
                Storage::disk($geojsonDisk)->delete($geojsonPath);
            }
            $firstError = $gate['blocking_reasons'][0]['message'] ?? 'Publikasi gagal memenuhi syarat Publication Eligibility Gate.';

            throw new GovernanceException(
                (string) ($gate['primary_error_code'] ?? 'PUBLICATION_ELIGIBILITY_FAILED'),
                $firstError,
                422,
                ['eligibility_report' => $gate]
            );
        }

        // Newly eligible candidates ALWAYS start non-public (INTERNAL_ONLY) until approved & published.
        $draft->publication_status = $gate['passed']
            ? MlPublication::STATUS_INTERNAL_ONLY
            : MlPublication::STATUS_NOT_PUBLISHABLE;
        $draft->eligibility_report = $gate;

        return DB::transaction(function () use ($draft, $actor, $gate, $request): MlPublication {
            $draft->save();

            $this->recordAudit(
                actor: $actor,
                action: 'publication.created',
                publication: $draft,
                changes: [
                    'previous_state' => null,
                    'new_state' => $draft->publication_status,
                    'passed_checks' => $gate['passed_checks'],
                    'total_checks' => $gate['total_checks'],
                    'result' => $gate['passed'] ? 'eligible_internal' : 'not_publishable',
                ],
                request: $request,
            );

            return $draft->fresh(['sector', 'target', 'model', 'modelVersion', 'dataset', 'datasetVersion']);
        });
    }

    /**
     * Evaluate publication eligibility purely read-only without mutating DB state, audit logs, or caches.
     *
     * @return array{passed: bool, report: array<string, mixed>, publication: MlPublication}
     */
    public function previewEligibility(MlPublication $publication): array
    {
        $geoJson = $this->loadStoredGeoJson($publication);
        $report = $this->eligibilityService->evaluate($publication, $geoJson);

        return ['passed' => (bool) $report['passed'], 'report' => $report, 'publication' => $publication];
    }

    /**
     * Re-evaluate eligibility gate on an existing publication record and update report.
     * Auto-suppresses if a previously published/approved record no longer passes the gate.
     */
    public function evaluateEligibility(
        MlPublication $publication,
        User $actor,
        ?Request $request = null,
    ): array {
        $geoJson = $this->loadStoredGeoJson($publication);
        $report = $this->eligibilityService->evaluate($publication, $geoJson);

        $updated = DB::transaction(function () use ($publication, $actor, $report, $request): MlPublication {
            $locked = MlPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            $prevStatus = (string) $locked->publication_status;

            $changes = ['eligibility_report' => $report];
            if (! $report['passed']) {
                if (in_array($prevStatus, [
                    MlPublication::STATUS_PUBLISHED,
                    MlPublication::STATUS_APPROVED_PENDING_PUBLICATION,
                ], true)) {
                    $changes['publication_status'] = MlPublication::STATUS_SUPPRESSED;
                    $changes['suppressed_at'] = now();
                    $changes['suppressed_by'] = $actor->id;
                    $changes['suppression_reason'] = $report['blocking_reasons'][0]['message'] ?? 'Eligibility gate gagal saat evaluasi ulang.';
                    $changes['is_latest_for_target'] = false;
                } else {
                    $changes['publication_status'] = MlPublication::STATUS_NOT_PUBLISHABLE;
                    $changes['is_latest_for_target'] = false;
                }
            }

            $locked->applyGovernedStatusChange($changes);

            $this->recordAudit(
                actor: $actor,
                action: 'publication.eligibility_evaluated',
                publication: $locked,
                changes: [
                    'previous_state' => $prevStatus,
                    'new_state' => $locked->publication_status,
                    'passed' => $report['passed'],
                    'passed_checks' => $report['passed_checks'],
                    'total_checks' => $report['total_checks'],
                    'result' => $report['passed'] ? 'passed' : 'blocked',
                ],
                request: $request,
            );

            return $locked->fresh();
        });

        PublicHomeSummaryService::invalidateCache();

        return ['passed' => (bool) $report['passed'], 'report' => $report, 'publication' => $updated];
    }

    /**
     * Submit an eligible publication for maker-checker approval prior to publishing.
     */
    public function submitForPublication(
        MlPublication $publication,
        User $actor,
        ?string $reason = null,
        ?Request $request = null,
    ): MlPublicationApproval {
        $publication = MlPublication::query()->findOrFail($publication->id);
        $geoJson = $this->loadStoredGeoJson($publication);
        $report = $this->eligibilityService->evaluate($publication, $geoJson);

        if (! $report['passed']) {
            throw new GovernanceException(
                (string) ($report['primary_error_code'] ?? 'PUBLICATION_ELIGIBILITY_FAILED'),
                $report['blocking_reasons'][0]['message'] ?? 'Publikasi belum memenuhi Publication Eligibility Gate.',
                422,
                ['eligibility_report' => $report]
            );
        }

        return DB::transaction(function () use ($publication, $actor, $reason, $report, $request): MlPublicationApproval {
            $locked = MlPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();

            $hasPending = MlPublicationApproval::query()
                ->where('publication_id', $locked->id)
                ->where('status', 'pending')
                ->exists();
            if ($hasPending) {
                throw new GovernanceException(
                    'PUBLICATION_APPROVAL_ALREADY_PENDING',
                    'Permintaan persetujuan publikasi untuk item ini sudah berstatus pending.',
                    422
                );
            }

            $prevStatus = (string) $locked->publication_status;
            if ($prevStatus === MlPublication::STATUS_PUBLISHED) {
                throw new GovernanceException(
                    'PUBLICATION_ALREADY_PUBLISHED',
                    'Publikasi sudah berstatus PUBLISHED dan tidak dapat diajukan ulang.',
                    422
                );
            }
            $locked->applyGovernedStatusChange([
                'publication_status' => $prevStatus === MlPublication::STATUS_NOT_PUBLISHABLE
                    ? MlPublication::STATUS_INTERNAL_ONLY
                    : $prevStatus,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'eligibility_report' => $report,
            ]);

            $approval = MlPublicationApproval::query()->create([
                'publication_id' => $locked->id,
                'action' => MlPublicationApproval::ACTION_APPROVE,
                'status' => 'pending',
                'requested_by' => $actor->id,
                'reason' => $reason ?: 'Pengajuan publikasi hasil analisis ke review governance.',
                'eligibility_snapshot' => [
                    'passed_checks' => $report['passed_checks'],
                    'total_checks' => $report['total_checks'],
                    'assessed_at' => $report['assessed_at'],
                ],
                'requested_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'publication.submitted',
                publication: $locked,
                changes: [
                    'previous_state' => $prevStatus,
                    'new_state' => $locked->publication_status,
                    'approval_id' => $approval->id,
                    'reason' => $reason,
                    'result' => 'pending',
                ],
                request: $request,
            );

            return $approval->load(['publication', 'requester']);
        });
    }

    /**
     * Approve a pending publication -> transitions to APPROVED_PENDING_PUBLICATION (still non-public!).
     */
    public function approvePublication(
        MlPublication $publication,
        User $actor,
        ?string $reason = null,
        ?Request $request = null,
    ): MlPublication {
        $publication = MlPublication::query()->findOrFail($publication->id);
        if (in_array((string) $publication->publication_status, [MlPublication::STATUS_PUBLISHED, MlPublication::STATUS_SUPPRESSED], true)) {
            throw new GovernanceException(
                'PUBLICATION_INVALID_STATE_TRANSITION',
                "Publikasi berstatus '{$publication->publication_status}' tidak dapat disetujui ulang.",
                422
            );
        }
        $this->assertMakerChecker(
            $publication->submitted_by,
            $actor->id,
            'Pengaju publikasi tidak dapat menyetujui publikasinya sendiri saat maker-checker aktif.'
        );
        $this->assertMakerChecker(
            $publication->created_by,
            $actor->id,
            'Pembuat draf publikasi tidak dapat menyetujui publikasinya sendiri saat maker-checker aktif.'
        );

        $geoJson = $this->loadStoredGeoJson($publication);
        $report = $this->eligibilityService->evaluate($publication, $geoJson);
        if (! $report['passed']) {
            throw new GovernanceException(
                (string) ($report['primary_error_code'] ?? 'PUBLICATION_ELIGIBILITY_FAILED'),
                $report['blocking_reasons'][0]['message'] ?? 'Publikasi gagal memenuhi syarat eligibility saat approval.',
                422,
                ['eligibility_report' => $report]
            );
        }

        $updated = DB::transaction(function () use ($publication, $actor, $reason, $report, $request): MlPublication {
            $locked = MlPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            if (in_array((string) $locked->publication_status, [MlPublication::STATUS_PUBLISHED, MlPublication::STATUS_SUPPRESSED], true)) {
                throw new GovernanceException(
                    'PUBLICATION_INVALID_STATE_TRANSITION',
                    "Publikasi berstatus '{$locked->publication_status}' tidak dapat disetujui ulang.",
                    422
                );
            }
            $this->assertMakerChecker(
                $locked->submitted_by,
                $actor->id,
                'Pengaju publikasi tidak dapat menyetujui publikasinya sendiri saat maker-checker aktif.'
            );
            $this->assertMakerChecker(
                $locked->created_by,
                $actor->id,
                'Pembuat draf publikasi tidak dapat menyetujui publikasinya sendiri saat maker-checker aktif.'
            );

            $prevStatus = (string) $locked->publication_status;
            if ($prevStatus === MlPublication::STATUS_PUBLISHED) {
                throw new GovernanceException(
                    'PUBLICATION_ALREADY_PUBLISHED',
                    'Publikasi sudah berstatus PUBLISHED dan tidak dapat diajukan ulang.',
                    422
                );
            }
            $locked->applyGovernedStatusChange([
                'publication_status' => MlPublication::STATUS_APPROVED_PENDING_PUBLICATION,
                'approved_at' => now(),
                'approved_by' => $actor->id,
                'submitted_at' => $locked->submitted_at ?? now(),
                'submitted_by' => $locked->submitted_by ?? $locked->created_by,
                'eligibility_report' => $report,
            ]);

            $pendingTicket = MlPublicationApproval::query()
                ->where('publication_id', $locked->id)
                ->where('status', 'pending')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($pendingTicket) {
                $pendingTicket->update([
                    'status' => 'approved',
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'reason' => $reason ?: $pendingTicket->reason,
                ]);
            } else {
                MlPublicationApproval::query()->create([
                    'publication_id' => $locked->id,
                    'action' => MlPublicationApproval::ACTION_APPROVE,
                    'status' => 'approved',
                    'requested_by' => $locked->submitted_by ?? $locked->created_by ?? $actor->id,
                    'decided_by' => $actor->id,
                    'reason' => $reason ?: 'Disetujui untuk antrean publikasi resmi.',
                    'eligibility_snapshot' => [
                        'passed_checks' => $report['passed_checks'],
                        'total_checks' => $report['total_checks'],
                    ],
                    'requested_at' => $locked->submitted_at ?? now(),
                    'decided_at' => now(),
                ]);
            }

            $this->recordAudit(
                actor: $actor,
                action: 'publication.approved',
                publication: $locked,
                changes: [
                    'previous_state' => $prevStatus,
                    'new_state' => MlPublication::STATUS_APPROVED_PENDING_PUBLICATION,
                    'reason' => $reason,
                    'result' => 'success',
                ],
                request: $request,
            );

            return $locked->fresh();
        });

        PublicHomeSummaryService::invalidateCache();

        return $updated;
    }

    /**
     * Explicitly publish an APPROVED_PENDING_PUBLICATION item -> transitions to PUBLISHED.
     */
    public function publishPublication(
        MlPublication $publication,
        User $actor,
        ?string $reason = null,
        ?string $scope = null,
        ?Request $request = null,
    ): MlPublication {
        $publication = MlPublication::query()->findOrFail($publication->id);
        if ($publication->publication_status !== MlPublication::STATUS_APPROVED_PENDING_PUBLICATION) {
            throw new GovernanceException(
                'PUBLICATION_APPROVAL_REQUIRED',
                'Hanya publikasi berstatus APPROVED_PENDING_PUBLICATION yang dapat diterbitkan ke publik.',
                422
            );
        }

        $originActor = $publication->submitted_by ?? $publication->created_by;
        $this->assertMakerChecker(
            $originActor,
            $actor->id,
            'Pengaju publikasi tidak boleh menerbitkan publikasinya sendiri saat maker-checker aktif.'
        );

        $geoJson = $this->loadStoredGeoJson($publication);
        $report = $this->eligibilityService->evaluate($publication, $geoJson);
        if (! $report['passed']) {
            throw new GovernanceException(
                (string) ($report['primary_error_code'] ?? 'PUBLICATION_ELIGIBILITY_FAILED'),
                $report['blocking_reasons'][0]['message'] ?? 'Publikasi ditolak oleh eligibility gate sebelum rilis.',
                422,
                ['eligibility_report' => $report]
            );
        }

        $updated = DB::transaction(function () use ($publication, $actor, $reason, $scope, $report, $request): MlPublication {
            $locked = MlPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            if ($locked->publication_status !== MlPublication::STATUS_APPROVED_PENDING_PUBLICATION) {
                throw new GovernanceException(
                    'PUBLICATION_APPROVAL_REQUIRED',
                    'Status publikasi telah berubah sebelum penerbitan.',
                    422
                );
            }

            $resolvedScope = ($scope !== null && in_array($scope, MlPublication::ALLOWED_SCOPES, true) && $scope !== MlPublication::SCOPE_INTERNAL_ONLY)
                ? $scope
                : ($locked->publication_scope === MlPublication::SCOPE_INTERNAL_ONLY ? MlPublication::SCOPE_PUBLIC_ALL : $locked->publication_scope);

            MlPublication::query()
                ->where('target_id', $locked->target_id)
                ->where('id', '!=', $locked->id)
                ->where('is_latest_for_target', true)
                ->lockForUpdate()
                ->get()
                ->each(static function (MlPublication $previous): void {
                    $previous->applyGovernedStatusChange(['is_latest_for_target' => false]);
                });

            $prevStatus = (string) $locked->publication_status;
            if ($prevStatus === MlPublication::STATUS_PUBLISHED) {
                throw new GovernanceException(
                    'PUBLICATION_ALREADY_PUBLISHED',
                    'Publikasi sudah berstatus PUBLISHED dan tidak dapat diajukan ulang.',
                    422
                );
            }
            $locked->applyGovernedStatusChange([
                'publication_status' => MlPublication::STATUS_PUBLISHED,
                'publication_scope' => $resolvedScope,
                'published_at' => now(),
                'published_by' => $actor->id,
                'suppressed_at' => null,
                'suppressed_by' => null,
                'suppression_reason' => null,
                'eligibility_report' => $report,
                'is_latest_for_target' => true,
            ]);

            MlPublicationApproval::query()->create([
                'publication_id' => $locked->id,
                'action' => MlPublicationApproval::ACTION_PUBLISH,
                'status' => 'approved',
                'requested_by' => $locked->submitted_by ?? $locked->created_by ?? $actor->id,
                'decided_by' => $actor->id,
                'reason' => $reason ?: 'Dipublikasikan secara eksplisit untuk Public Home, Analytics, dan WebGIS.',
                'eligibility_snapshot' => [
                    'passed_checks' => $report['passed_checks'],
                    'total_checks' => $report['total_checks'],
                    'scope' => $resolvedScope,
                ],
                'requested_at' => $locked->submitted_at ?? now(),
                'decided_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'publication.published',
                publication: $locked,
                changes: [
                    'previous_state' => $prevStatus,
                    'new_state' => MlPublication::STATUS_PUBLISHED,
                    'scope' => $resolvedScope,
                    'reason' => $reason,
                    'result' => 'success',
                ],
                request: $request,
            );

            return $locked->fresh();
        });

        PublicHomeSummaryService::invalidateCache();

        return $updated;
    }

    /**
     * Mark a publication as INTERNAL_ONLY (never exposed on public endpoints).
     */
    public function markInternalOnly(
        MlPublication $publication,
        User $actor,
        string $reason,
        ?Request $request = null,
    ): MlPublication {
        $updated = DB::transaction(function () use ($publication, $actor, $reason, $request): MlPublication {
            $locked = MlPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            $prevStatus = (string) $locked->publication_status;

            $locked->applyGovernedStatusChange([
                'publication_status' => MlPublication::STATUS_INTERNAL_ONLY,
                'publication_scope' => MlPublication::SCOPE_INTERNAL_ONLY,
                'published_at' => null,
                'is_latest_for_target' => false,
            ]);

            MlPublicationApproval::query()->create([
                'publication_id' => $locked->id,
                'action' => MlPublicationApproval::ACTION_INTERNAL_ONLY,
                'status' => 'approved',
                'requested_by' => $actor->id,
                'decided_by' => $actor->id,
                'reason' => $reason,
                'requested_at' => now(),
                'decided_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'publication.marked_internal_only',
                publication: $locked,
                changes: [
                    'previous_state' => $prevStatus,
                    'new_state' => MlPublication::STATUS_INTERNAL_ONLY,
                    'reason' => $reason,
                    'result' => 'success',
                ],
                request: $request,
            );

            return $locked->fresh();
        });

        PublicHomeSummaryService::invalidateCache();

        return $updated;
    }

    /**
     * Suppress a publication immediately due to governance, data quality, or manual decision.
     */
    public function suppressPublication(
        MlPublication $publication,
        User $actor,
        string $reason,
        ?Request $request = null,
    ): MlPublication {
        $updated = DB::transaction(function () use ($publication, $actor, $reason, $request): MlPublication {
            $locked = MlPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            $prevStatus = (string) $locked->publication_status;

            $locked->applyGovernedStatusChange([
                'publication_status' => MlPublication::STATUS_SUPPRESSED,
                'suppressed_at' => now(),
                'suppressed_by' => $actor->id,
                'suppression_reason' => $reason,
                'is_latest_for_target' => false,
            ]);

            MlPublicationApproval::query()->create([
                'publication_id' => $locked->id,
                'action' => MlPublicationApproval::ACTION_SUPPRESS,
                'status' => 'approved',
                'requested_by' => $actor->id,
                'decided_by' => $actor->id,
                'reason' => $reason,
                'requested_at' => now(),
                'decided_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'publication.suppressed',
                publication: $locked,
                changes: [
                    'previous_state' => $prevStatus,
                    'new_state' => MlPublication::STATUS_SUPPRESSED,
                    'reason' => $reason,
                    'result' => 'success',
                ],
                request: $request,
            );

            return $locked->fresh();
        });

        PublicHomeSummaryService::invalidateCache();

        return $updated;
    }

    /**
     * Reject a pending publication submission with mandatory reason.
     */
    public function rejectPublication(
        MlPublication $publication,
        User $actor,
        string $reason,
        ?Request $request = null,
    ): MlPublication {
        if ((string) $publication->publication_status === MlPublication::STATUS_PUBLISHED) {
            throw new GovernanceException(
                'PUBLICATION_PUBLISHED_USE_SUPPRESS',
                'Publikasi yang sudah PUBLISHED harus ditangguhkan melalui aksi suppress, bukan reject.',
                422
            );
        }
        $this->assertMakerChecker(
            $publication->submitted_by,
            $actor->id,
            'Pengaju publikasi tidak boleh memutuskan penolakannya sendiri saat maker-checker aktif.'
        );
        $this->assertMakerChecker(
            $publication->created_by,
            $actor->id,
            'Pembuat draf publikasi tidak boleh memutuskan penolakannya sendiri saat maker-checker aktif.'
        );

        $updated = DB::transaction(function () use ($publication, $actor, $reason, $request): MlPublication {
            $locked = MlPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            $prevStatus = (string) $locked->publication_status;

            $locked->applyGovernedStatusChange([
                'publication_status' => MlPublication::STATUS_NOT_PUBLISHABLE,
                'is_latest_for_target' => false,
                'suppression_reason' => $reason,
            ]);

            MlPublicationApproval::query()
                ->where('publication_id', $locked->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'rejected',
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'reason' => $reason,
                ]);

            MlPublicationApproval::query()->create([
                'publication_id' => $locked->id,
                'action' => MlPublicationApproval::ACTION_REJECT,
                'status' => 'rejected',
                'requested_by' => $locked->submitted_by ?? $locked->created_by ?? $actor->id,
                'decided_by' => $actor->id,
                'reason' => $reason,
                'requested_at' => $locked->submitted_at ?? now(),
                'decided_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'publication.rejected',
                publication: $locked,
                changes: [
                    'previous_state' => $prevStatus,
                    'new_state' => MlPublication::STATUS_NOT_PUBLISHABLE,
                    'reason' => $reason,
                    'result' => 'rejected',
                ],
                request: $request,
            );

            return $locked->fresh();
        });

        PublicHomeSummaryService::invalidateCache();

        return $updated;
    }

    /**
     * Read GeoJSON stored via Laravel Storage abstraction safely (never trusting raw unvalidated disk blobs).
     *
     * @return array<string, mixed>|null
     */
    public function loadStoredGeoJson(MlPublication $publication): ?array
    {
        if (! $publication->has_geojson) {
            return null;
        }

        if (is_string($publication->geojson_disk) && is_string($publication->geojson_path) && $publication->geojson_path !== '') {
            if (Storage::disk($publication->geojson_disk)->exists($publication->geojson_path)) {
                $raw = Storage::disk($publication->geojson_disk)->get($publication->geojson_path);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        // Fall back strictly to joining allowlisted regional rows with real PostGIS boundaries if present
        $rows = is_array($publication->public_payload['rows'] ?? null)
            ? $publication->public_payload['rows']
            : [];

        if ($rows !== []) {
            return $this->geoValidator->buildRegencyGeoJsonFromDb($rows, [
                'publication_uuid' => $publication->publication_uuid,
                'sector' => $publication->sector_slug,
                'target' => $publication->target_slug,
                'algorithm' => $publication->algorithm,
                'data_period' => $publication->data_period,
                'data_source' => $publication->data_source,
                'methodology_note' => $publication->methodology,
                'limitations' => $publication->limitations,
            ]);
        }

        return null;
    }

    private function assertMakerChecker(?int $originActorId, int $currentActorId, string $message): void
    {
        if (config('services.ml.enforce_maker_checker', true)
            && $originActorId !== null
            && $originActorId === $currentActorId) {
            throw new GovernanceException('MAKER_CHECKER_CONFLICT', $message, 422);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function recordAudit(
        User $actor,
        string $action,
        MlPublication $publication,
        array $changes,
        ?Request $request = null,
    ): void {
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'auditable_type' => MlPublication::class,
            'auditable_id' => $publication->id,
            'changes' => [
                'publication_uuid' => $publication->publication_uuid,
                'sector' => $publication->sector_slug,
                'target' => $publication->target_slug,
                'model_version_id' => $publication->model_version_id,
                'actor_role' => $actor->role,
                'request_id' => $request?->header('X-Request-Id') ?: (string) Str::uuid(),
                ...$changes,
            ],
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);
    }
}
