<?php

namespace App\Services;

use App\Exceptions\MlServiceException;
use App\Models\AuditLog;
use App\Models\DatasetVersion;
use App\Models\MlModel;
use App\Models\MlModelApproval;
use App\Models\MlModelVersion;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MlModelGovernanceService
{
    /**
     * @var array<string, bool>
     */
    private static array $columnCache = [];

    public function __construct(
        private readonly MlService $mlService,
        private readonly MlPipelineRegistry $registry,
        private readonly MlEvaluationGateService $evaluationGate,
    ) {}

    /**
     * Run and persist 14-point evaluation gate report on a candidate version.
     *
     * @return array{passed: bool, report: array<string, mixed>, version: MlModelVersion}
     */
    public function evaluateCandidate(
        MlModelVersion $version,
        User $actor,
        ?Request $request = null,
        bool $verifyArtifactLive = false,
    ): array {
        $artifactVerification = null;
        [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($version);
        if ($verifyArtifactLive && $sectorSlug && $targetSlug) {
            try {
                $verifyRes = $this->mlService->verifyArtifactByTarget(
                    $sectorSlug,
                    $targetSlug,
                    $version->version,
                    $version->checksum,
                );
                $artifactVerification = $verifyRes['data'] ?? null;
            } catch (\RuntimeException $exception) {
                $status = in_array($exception->getCode(), [404, 422, 502, 503], true) ? (int) $exception->getCode() : 502;
                throw new GovernanceException('ML_VERIFY_FAILED', $exception->getMessage(), $status);
            }
        }

        $report = $this->evaluationGate->assess($version, $artifactVerification);

        $updatedVersion = DB::transaction(function () use ($version, $actor, $report, $request, $sectorSlug, $targetSlug): MlModelVersion {
            $locked = MlModelVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [
                MlModelVersion::STATUS_REJECTED,
                MlModelVersion::STATUS_ACTIVE,
                MlModelVersion::STATUS_SUPERSEDED,
                MlModelVersion::STATUS_RETIRED,
            ], true)) {
                throw new \DomainException('Versi model pada status saat ini tidak dapat dievaluasi ulang sebagai candidate.', 422);
            }

            $prevStatus = (string) $locked->status;
            $nextStatus = $report['passed'] && $prevStatus === MlModelVersion::STATUS_CANDIDATE
                ? MlModelVersion::STATUS_EVALUATED
                : $prevStatus;

            $locked->applyGovernedLifecycleChange($this->filterColumns([
                'status' => $nextStatus,
                'evaluation_status' => $report['passed'] ? 'passed' : 'failed',
                'evaluation_report' => $report,
                'evaluated_at' => now(),
                'evaluated_by' => $actor->id,
            ]));

            $this->recordAudit(
                actor: $actor,
                action: $report['passed'] ? 'model.evaluated' : 'model.evaluation_failed',
                auditableType: MlModelVersion::class,
                auditableId: $locked->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $locked->version,
                    'previous_state' => $prevStatus,
                    'new_state' => $nextStatus,
                    'evaluation_status' => $report['passed'] ? 'passed' : 'failed',
                    'passed_checks' => $report['passed_checks'],
                    'total_checks' => $report['total_checks'],
                    'blocking_reasons' => $report['blocking_reasons'],
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => $report['passed'] ? 'success' : 'failed',
                ],
                request: $request,
            );

            return $locked->fresh();
        });

        return [
            'passed' => (bool) $report['passed'],
            'report' => $report,
            'version' => $updatedVersion,
        ];
    }

    /**
     * Explicit candidate governance approval (CANDIDATE / EVALUATED -> APPROVED) prior to activation.
     */
    public function approveCandidate(
        MlModelVersion $version,
        User $actor,
        ?string $reason = null,
        ?Request $request = null,
    ): MlModelVersion {
        $this->assertMakerCheckerForVersionActor($version->created_by, $actor->id, 'Pembuat kandidat model tidak boleh menyetujui kandidatnya sendiri saat maker-checker aktif.');

        if (! in_array($version->status, [MlModelVersion::STATUS_CANDIDATE, MlModelVersion::STATUS_EVALUATED], true)) {
            throw new \DomainException('Hanya model candidate atau evaluated yang dapat disetujui.', 422);
        }

        $report = $this->evaluationGate->assess($version);
        if (! $report['passed']) {
            throw new \DomainException($this->formatGateFailureMessage($report), 422);
        }

        return DB::transaction(function () use ($version, $actor, $reason, $report, $request): MlModelVersion {
            $locked = MlModelVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [MlModelVersion::STATUS_CANDIDATE, MlModelVersion::STATUS_EVALUATED], true)) {
                throw new \DomainException('Status model telah berubah sebelum approval selesai.', 422);
            }

            $prevStatus = (string) $locked->status;
            $locked->applyGovernedLifecycleChange($this->filterColumns([
                'status' => MlModelVersion::STATUS_APPROVED,
                'evaluation_status' => 'passed',
                'evaluation_report' => $report,
                'evaluated_at' => $locked->evaluated_at ?? now(),
                'evaluated_by' => $locked->evaluated_by ?? $actor->id,
                'approved_at' => now(),
                'approved_by' => $actor->id,
            ]));

            MlModelApproval::query()->create([
                'model_version_id' => $locked->id,
                'requested_by' => $locked->created_by ?? $actor->id,
                'decided_by' => $actor->id,
                'action' => MlModelApproval::ACTION_CANDIDATE_APPROVE,
                'status' => 'approved',
                'reason' => $reason ?: 'Candidate lolos 14-point evaluation gate dan disetujui untuk aktivasi eksplisit.',
                'snapshot' => $this->buildApprovalSnapshot($locked, $report, $prevStatus, MlModelVersion::STATUS_APPROVED),
                'requested_at' => $locked->created_at ?? now(),
                'decided_at' => now(),
            ]);

            [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($locked);
            $this->recordAudit(
                actor: $actor,
                action: 'model.approved',
                auditableType: MlModelVersion::class,
                auditableId: $locked->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $locked->version,
                    'previous_state' => $prevStatus,
                    'new_state' => MlModelVersion::STATUS_APPROVED,
                    'reason' => $reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'success',
                ],
                request: $request,
            );

            return $locked->fresh();
        });
    }

    /**
     * Explicit candidate rejection (CANDIDATE / EVALUATED / APPROVED -> REJECTED).
     */
    public function rejectCandidate(
        MlModelVersion $version,
        User $actor,
        string $reason,
        ?Request $request = null,
    ): MlModelVersion {
        $this->assertMakerCheckerForVersionActor($version->created_by, $actor->id, 'Pembuat kandidat model tidak dapat memutuskan penolakan sendiri saat maker-checker aktif.');

        if (! in_array($version->status, [
            MlModelVersion::STATUS_CANDIDATE,
            MlModelVersion::STATUS_EVALUATED,
            MlModelVersion::STATUS_APPROVED,
        ], true)) {
            throw new \DomainException('Hanya model candidate, evaluated, atau approved yang dapat ditolak.', 422);
        }

        return DB::transaction(function () use ($version, $actor, $reason, $request): MlModelVersion {
            $locked = MlModelVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [
                MlModelVersion::STATUS_CANDIDATE,
                MlModelVersion::STATUS_EVALUATED,
                MlModelVersion::STATUS_APPROVED,
            ], true)) {
                throw new \DomainException('Status model telah berubah dan tidak dapat ditolak.', 422);
            }

            $prevStatus = (string) $locked->status;
            $locked->applyGovernedLifecycleChange($this->filterColumns([
                'status' => MlModelVersion::STATUS_REJECTED,
                'is_active' => false,
                'rejected_at' => now(),
                'rejected_by' => $actor->id,
                'rejection_reason' => $reason,
            ]));

            MlModelApproval::query()
                ->where('model_version_id', $locked->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'rejected',
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'reason' => $reason,
                ]);

            MlModelApproval::query()->create([
                'model_version_id' => $locked->id,
                'requested_by' => $locked->created_by ?? $actor->id,
                'decided_by' => $actor->id,
                'action' => MlModelApproval::ACTION_CANDIDATE_REJECT,
                'status' => 'rejected',
                'reason' => $reason,
                'snapshot' => $this->buildApprovalSnapshot($locked, null, $prevStatus, MlModelVersion::STATUS_REJECTED),
                'requested_at' => now(),
                'decided_at' => now(),
            ]);

            [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($locked);
            $this->recordAudit(
                actor: $actor,
                action: 'model.rejected',
                auditableType: MlModelVersion::class,
                auditableId: $locked->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $locked->version,
                    'previous_state' => $prevStatus,
                    'new_state' => MlModelVersion::STATUS_REJECTED,
                    'reason' => $reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'success',
                ],
                request: $request,
            );

            return $locked->fresh();
        });
    }

    /**
     * Step 1 of explicit activation: request activation ticket for candidate/evaluated/approved version.
     */
    public function requestActivation(
        MlModelVersion $version,
        User $actor,
        ?string $reason = null,
        ?Request $request = null,
    ): MlModelApproval {
        return DB::transaction(function () use ($version, $actor, $reason, $request): MlModelApproval {
            $locked = MlModelVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            $this->assertFixtureActivationBlocked($locked);

            if (! in_array($locked->status, [
                MlModelVersion::STATUS_CANDIDATE,
                MlModelVersion::STATUS_EVALUATED,
                MlModelVersion::STATUS_APPROVED,
            ], true)) {
                $code = in_array($locked->status, [MlModelVersion::STATUS_RETIRED, MlModelVersion::STATUS_SUPERSEDED], true)
                    ? 'USE_GOVERNED_ROLLBACK'
                    : 'MODEL_NOT_CANDIDATE';
                $message = $code === 'USE_GOVERNED_ROLLBACK'
                    ? 'Versi model retired atau superseded wajib melewati alur rollback governance.'
                    : 'Hanya model candidate, evaluated, atau approved yang dapat diajukan untuk aktivasi.';
                throw new GovernanceException($code, $message, 422);
            }

            $hasPending = MlModelApproval::query()
                ->where('model_version_id', $locked->id)
                ->whereIn('action', [MlModelApproval::ACTION_ACTIVATE, MlModelApproval::ACTION_ROLLBACK])
                ->where('status', 'pending')
                ->exists();

            if ($hasPending) {
                throw new GovernanceException(
                    'ACTIVATION_ALREADY_PENDING',
                    'Permintaan aktivasi untuk versi model ini sudah menunggu persetujuan.',
                    422
                );
            }

            [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($locked);
            if (! $sectorSlug || ! $this->registry->getTrainingPipeline($sectorSlug, $targetSlug)) {
                throw new GovernanceException(
                    'TARGET_DEPRECATED',
                    'Target model tidak aktif atau telah deprecated dan tidak dapat diaktifkan.',
                    422,
                );
            }

            $approval = MlModelApproval::query()->create([
                'model_version_id' => $locked->id,
                'requested_by' => $actor->id,
                'action' => MlModelApproval::ACTION_ACTIVATE,
                'status' => 'pending',
                'reason' => $reason,
                'snapshot' => $this->buildApprovalSnapshot($locked, null, (string) $locked->status, MlModelVersion::STATUS_ACTIVE),
                'requested_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'model.activation_request',
                auditableType: MlModelApproval::class,
                auditableId: $approval->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $locked->version,
                    'status' => 'pending',
                    'model_version_id' => $locked->id,
                    'previous_state' => $locked->status,
                    'requested_state' => MlModelVersion::STATUS_ACTIVE,
                    'reason' => $reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'pending',
                ],
                request: $request,
            );

            return $approval;
        });
    }

    /**
     * Explicit one-shot execution strictly for versions ALREADY in APPROVED state.
     */
    public function executeApprovedActivation(
        MlModelVersion $version,
        User $actor,
        ?string $reason = null,
        ?Request $request = null,
    ): MlModelVersion {
        return DB::transaction(function () use ($version, $actor, $reason, $request): MlModelVersion {
            $locked = MlModelVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            $this->assertFixtureActivationBlocked($locked);

            if ($locked->status !== MlModelVersion::STATUS_APPROVED) {
                throw new GovernanceException(
                    'MODEL_NOT_APPROVED',
                    'Aktivasi eksplisit langsung hanya diizinkan untuk versi model yang sudah berstatus approved.',
                    422
                );
            }

            $hasPending = MlModelApproval::query()
                ->where('model_version_id', $locked->id)
                ->whereIn('action', [MlModelApproval::ACTION_ACTIVATE, MlModelApproval::ACTION_ROLLBACK])
                ->where('status', 'pending')
                ->exists();
            if ($hasPending) {
                throw new GovernanceException(
                    'ACTIVATION_ALREADY_PENDING',
                    'Permintaan aktivasi atau rollback untuk versi ini sudah menunggu persetujuan.',
                    422
                );
            }

            $this->assertMakerCheckerForVersionActor(
                $locked->approved_by ?? $locked->created_by,
                $actor->id,
                'Pihak yang menyetujui kandidat tidak dapat langsung mengeksekusi aktivasi sendiri saat maker-checker aktif.'
            );

            [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($locked);
            $approval = MlModelApproval::query()->create([
                'model_version_id' => $locked->id,
                'requested_by' => $locked->approved_by ?? $locked->created_by ?? $actor->id,
                'action' => MlModelApproval::ACTION_ACTIVATE,
                'status' => 'pending',
                'reason' => $reason ?: 'Aktivasi eksplisit dari versi model approved.',
                'snapshot' => $this->buildApprovalSnapshot($locked, null, MlModelVersion::STATUS_APPROVED, MlModelVersion::STATUS_ACTIVE),
                'requested_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'model.activation_request',
                auditableType: MlModelApproval::class,
                auditableId: $approval->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $locked->version,
                    'status' => 'pending',
                    'model_version_id' => $locked->id,
                    'previous_state' => $locked->status,
                    'requested_state' => MlModelVersion::STATUS_ACTIVE,
                    'reason' => $approval->reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'pending',
                ],
                request: $request,
            );

            $resolved = $this->approveApproval($approval, $actor, $reason, $request);

            return $resolved->modelVersion()->firstOrFail();
        });
    }

    /**
     * Step 2 atomic approval & execution of ACTIVATE or ROLLBACK approval ticket.
     */
    public function approveApproval(
        MlModelApproval $approval,
        User $actor,
        ?string $reason = null,
        ?Request $request = null,
    ): MlModelApproval {
        if (! in_array($approval->action, [MlModelApproval::ACTION_ACTIVATE, MlModelApproval::ACTION_ROLLBACK], true)) {
            throw new GovernanceException('APPROVAL_ACTION_UNSUPPORTED', 'Aksi approval tidak didukung untuk aktivasi.', 422);
        }

        if ($approval->status !== 'pending') {
            throw new GovernanceException('APPROVAL_NOT_PENDING', 'Approval aktivasi tidak dalam status pending.', 422);
        }

        if (
            config('services.ml.enforce_maker_checker', true)
            && (int) $approval->requested_by === (int) $actor->id
        ) {
            throw new GovernanceException(
                'MAKER_CHECKER_CONFLICT',
                'Pembuat permintaan tidak dapat menyetujui permintaannya sendiri saat maker-checker aktif.',
                422
            );
        }

        $initialVersion = $approval->modelVersion()->firstOrFail();
        $this->assertFixtureActivationBlocked($initialVersion);
        $allowedVersionStatuses = $approval->action === MlModelApproval::ACTION_ROLLBACK
            ? [MlModelVersion::STATUS_RETIRED, MlModelVersion::STATUS_SUPERSEDED, MlModelVersion::STATUS_APPROVED]
            : [MlModelVersion::STATUS_CANDIDATE, MlModelVersion::STATUS_EVALUATED, MlModelVersion::STATUS_APPROVED];

        if (! in_array($initialVersion->status, $allowedVersionStatuses, true)) {
            throw new GovernanceException(
                'MODEL_NOT_ACTIVATABLE',
                $approval->action === MlModelApproval::ACTION_ROLLBACK
                    ? 'Versi tujuan rollback tidak berada pada status historis yang sah.'
                    : 'Versi model tidak berada dalam status candidate, evaluated, atau approved.',
                422
            );
        }

        // Run full 14-point evaluation gate & provenance validation BEFORE touching ML runtime or locks
        $gateReport = $this->evaluationGate->assess($initialVersion);
        if (! $gateReport['passed']) {
            $errorCode = (string) ($gateReport['primary_error_code'] ?? 'EVALUATION_GATE_FAILED');
            throw new GovernanceException($errorCode, $this->formatGateFailureMessage($gateReport), 422, ['evaluation_report' => $gateReport]);
        }

        [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($initialVersion);
        if (! $sectorSlug || ! $this->registry->getTrainingPipeline($sectorSlug, $targetSlug)) {
            throw new GovernanceException('TARGET_DEPRECATED', 'Target model tidak aktif atau telah deprecated dan tidak dapat diaktifkan.', 422);
        }
        $resolvedTargetSlug = $targetSlug ?? ($this->registry->defaultTargetForSector($sectorSlug) ?? '');

        $isRollback = $approval->action === MlModelApproval::ACTION_ROLLBACK;
        $fastApiRestoredVersion = null;
        $fastApiAlreadyActive = false;
        $priorIds = [];
        $fastApiSwitched = false;

        try {
            $updatedApproval = DB::transaction(function () use (
                $approval,
                $actor,
                $reason,
                $request,
                $allowedVersionStatuses,
                $gateReport,
                $sectorSlug,
                $resolvedTargetSlug,
                $isRollback,
                &$fastApiRestoredVersion,
                &$fastApiAlreadyActive,
                &$priorIds,
                &$fastApiSwitched
            ): MlModelApproval {
                // 1. Acquire PostgreSQL row-level locks deterministically to prevent concurrent dual activation
                $lockedApproval = MlModelApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
                if ($lockedApproval->status !== 'pending') {
                    throw new GovernanceException('APPROVAL_NOT_PENDING', 'Approval telah diproses oleh transaksi lain.', 422);
                }

                $lockedVersion = MlModelVersion::query()->whereKey($lockedApproval->model_version_id)->lockForUpdate()->firstOrFail();
                if (! in_array($lockedVersion->status, $allowedVersionStatuses, true)) {
                    throw new GovernanceException('ACTIVATION_CONFLICT', 'Status versi model berubah sebelum lock transaksi diperoleh.', 422);
                }

                $modelId = (int) $lockedVersion->ml_model_id;
                $lockedModel = MlModel::query()->whereKey($modelId)->lockForUpdate()->firstOrFail();
                if ($lockedVersion->target_id !== null) {
                    MlTarget::query()->whereKey($lockedVersion->target_id)->lockForUpdate()->first();
                }

                $priorActiveVersions = MlModelVersion::query()
                    ->where('ml_model_id', $modelId)
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($lockedVersion->target_id !== null) {
                    $targetConflicts = MlModelVersion::query()
                        ->where('target_id', $lockedVersion->target_id)
                        ->where('ml_model_id', '!=', $modelId)
                        ->where('is_active', true)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    $priorActiveVersions = $priorActiveVersions->merge($targetConflicts);
                }

                $priorIds = $priorActiveVersions->pluck('id')->all();

                // 2. Execute atomic runtime switch inside locked transaction so DB rolls back on FastAPI error
                if ($isRollback) {
                    $mlRes = $this->mlService->rollbackByTarget(
                        $sectorSlug,
                        $resolvedTargetSlug,
                        $lockedVersion->version,
                        $lockedVersion->checksum,
                    );
                    $fastApiRestoredVersion = is_string($mlRes['data']['active_version'] ?? null)
                        ? trim($mlRes['data']['active_version'])
                        : null;
                    $fastApiAlreadyActive = (bool) ($mlRes['data']['already_active'] ?? false);
                } else {
                    $this->mlService->activateByTarget(
                        $sectorSlug,
                        $resolvedTargetSlug,
                        $lockedVersion->version,
                        $lockedVersion->checksum,
                    );
                }
                $fastApiSwitched = true;

                // 3. Retire prior active versions atomically & record replacement provenance
                foreach ($priorActiveVersions as $priorActive) {
                    if ((int) $priorActive->id === (int) $lockedVersion->id) {
                        continue;
                    }
                    $priorPrevStatus = (string) $priorActive->status;
                    $priorActive->applyGovernedLifecycleChange($this->filterColumns([
                        'is_active' => false,
                        'status' => MlModelVersion::STATUS_RETIRED,
                        'retired_at' => now(),
                        'superseded_at' => now(),
                        'superseded_by_version_id' => $lockedVersion->id,
                    ]));

                    $this->recordAudit(
                        actor: $actor,
                        action: 'model.retired',
                        auditableType: MlModelVersion::class,
                        auditableId: $priorActive->id,
                        changes: [
                            'sector' => $sectorSlug,
                            'target' => $resolvedTargetSlug,
                            'model_version' => $priorActive->version,
                            'previous_state' => $priorPrevStatus,
                            'new_state' => MlModelVersion::STATUS_RETIRED,
                            'superseded_by_version_id' => $lockedVersion->id,
                            'approval_id' => $lockedApproval->id,
                            'reason' => $reason ?: ($isRollback ? 'Digantikan oleh rollback versi historis.' : 'Digantikan oleh aktivasi versi baru.'),
                            'request_id' => $request?->header('X-Request-Id'),
                            'result' => 'success',
                        ],
                        request: $request,
                    );
                }

                // 4. Activate approved/rollback target version
                $prevVersionStatus = (string) $lockedVersion->status;
                $lockedVersion->applyGovernedLifecycleChange($this->filterColumns([
                    'is_active' => true,
                    'status' => MlModelVersion::STATUS_ACTIVE,
                    'evaluation_status' => 'passed',
                    'evaluation_report' => $gateReport,
                    'evaluated_at' => $lockedVersion->evaluated_at ?? now(),
                    'evaluated_by' => $lockedVersion->evaluated_by ?? $actor->id,
                    'approved_at' => $lockedVersion->approved_at ?? now(),
                    'approved_by' => $lockedVersion->approved_by ?? $actor->id,
                    'activated_by' => $actor->id,
                    'activated_at' => now(),
                ]));

                $lockedApproval->update([
                    'status' => 'approved',
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'reason' => $reason ?: $lockedApproval->reason,
                ]);

                $lockedModel->update(['status' => 'active']);
                if ($lockedVersion->target_id) {
                    MlTarget::query()->whereKey($lockedVersion->target_id)->update(['status' => 'ready']);
                }
                if ($lockedVersion->sector_id) {
                    MlSector::query()->whereKey($lockedVersion->sector_id)->update(['status' => 'ready']);
                }

                $this->recordAudit(
                    actor: $actor,
                    action: $isRollback ? 'model.rollback' : 'model.activate',
                    auditableType: $isRollback ? MlModel::class : MlModelVersion::class,
                    auditableId: $isRollback ? $lockedModel->id : $lockedVersion->id,
                    changes: [
                        'sector' => $sectorSlug,
                        'target' => $resolvedTargetSlug,
                        'model_version' => $lockedVersion->version,
                        'approval_id' => $lockedApproval->id,
                        'model_version_id' => $lockedVersion->id,
                        'previous_state' => $prevVersionStatus,
                        'new_state' => MlModelVersion::STATUS_ACTIVE,
                        'replaced_version_ids' => $priorIds,
                        'reason' => $reason ?: $lockedApproval->reason,
                        'request_id' => $request?->header('X-Request-Id'),
                        'result' => 'success',
                    ],
                    request: $request,
                );

                return $lockedApproval->refresh()->load(['modelVersion.datasetVersion.dataset', 'requester:id,name,role', 'decider:id,name,role']);
            });
        } catch (GovernanceException $exception) {
            throw $exception;
        } catch (MlServiceException $exception) {
            $status = in_array($exception->getCode(), [404, 410, 422, 502, 503, 504], true) ? (int) $exception->getCode() : 502;
            throw new GovernanceException($isRollback ? 'ML_ROLLBACK_FAILED' : 'ML_ACTIVATION_FAILED', $exception->getMessage(), $status);
        } catch (\Throwable $exception) {
            // Compensate ML service if DB or lifecycle mutation threw after FastAPI switch
            if ($fastApiSwitched ?? false) {
                try {
                    if (! $isRollback) {
                        if ($priorIds === []) {
                            $this->mlService->deactivateByTarget($sectorSlug, $resolvedTargetSlug, 'Kompensasi kegagalan transaksi aktivasi database.');
                        } else {
                            $this->mlService->rollbackByTarget($sectorSlug, $resolvedTargetSlug);
                        }
                    }
                } catch (\Throwable $rollbackException) {
                    Log::error('Compensating ML rollback failed after DB activation failure.', [
                        'sector' => $sectorSlug,
                        'target' => $resolvedTargetSlug,
                        'error' => $rollbackException->getMessage(),
                    ]);
                }
            }

            if ($exception instanceof \RuntimeException && ! ($exception instanceof \PDOException) && ! ($exception instanceof QueryException)) {
                $status = in_array($exception->getCode(), [404, 422, 502], true) ? (int) $exception->getCode() : 502;
                throw new GovernanceException($isRollback ? 'ML_ROLLBACK_FAILED' : 'ML_ACTIVATION_FAILED', $exception->getMessage(), $status);
            }

            Log::error('Model activation transaction failed.', [
                'sector' => $sectorSlug,
                'target' => $resolvedTargetSlug,
                'is_rollback' => $isRollback,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw new GovernanceException(
                $isRollback ? 'ML_ROLLBACK_FAILED' : 'ML_ACTIVATION_FAILED',
                'Transaksi aktivasi/rollback model gagal diselesaikan dan perubahan runtime telah dikompensasi.',
                500,
            );
        }

        return $updatedApproval;
    }

    /**
     * Reject a pending activation or rollback approval ticket.
     */
    public function rejectApproval(
        MlModelApproval $approval,
        User $actor,
        string $reason,
        ?Request $request = null,
    ): MlModelApproval {
        if (! in_array($approval->action, [MlModelApproval::ACTION_ACTIVATE, MlModelApproval::ACTION_ROLLBACK], true)) {
            throw new GovernanceException('APPROVAL_ACTION_UNSUPPORTED', 'Aksi approval tidak didukung untuk penolakan.', 422);
        }

        if ($approval->status !== 'pending') {
            throw new GovernanceException('APPROVAL_NOT_PENDING', 'Approval aktivasi tidak dalam status pending.', 422);
        }

        if (
            config('services.ml.enforce_maker_checker', true)
            && (int) $approval->requested_by === (int) $actor->id
        ) {
            throw new GovernanceException(
                'MAKER_CHECKER_CONFLICT',
                'Pembuat permintaan tidak dapat menolak permintaannya sendiri saat maker-checker aktif.',
                422
            );
        }

        return DB::transaction(function () use ($approval, $actor, $reason, $request): MlModelApproval {
            $lockedApproval = MlModelApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
            if ($lockedApproval->status !== 'pending') {
                throw new GovernanceException('APPROVAL_NOT_PENDING', 'Approval sudah diputuskan sebelumnya.', 422);
            }

            $lockedApproval->update([
                'status' => 'rejected',
                'reason' => $reason,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);

            $version = MlModelVersion::query()->whereKey($lockedApproval->model_version_id)->lockForUpdate()->firstOrFail();
            $prevStatus = (string) $version->status;

            // Only mark candidate/evaluated/approved version as rejected on activation denial;
            // rollback rejection MUST preserve historical retired/superseded status intact!
            if ($lockedApproval->action === MlModelApproval::ACTION_ACTIVATE) {
                $version->applyGovernedLifecycleChange($this->filterColumns([
                    'status' => MlModelVersion::STATUS_REJECTED,
                    'is_active' => false,
                    'rejected_at' => now(),
                    'rejected_by' => $actor->id,
                    'rejection_reason' => $reason,
                ]));
            }

            [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($version);
            $this->recordAudit(
                actor: $actor,
                action: $lockedApproval->action === MlModelApproval::ACTION_ROLLBACK ? 'model.rollback_rejected' : 'model.activation_reject',
                auditableType: MlModelApproval::class,
                auditableId: $lockedApproval->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $version->version,
                    'status' => 'rejected',
                    'model_version_id' => $version->id,
                    'previous_state' => $prevStatus,
                    'new_state' => $lockedApproval->action === MlModelApproval::ACTION_ACTIVATE ? MlModelVersion::STATUS_REJECTED : $prevStatus,
                    'reason' => $reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'rejected',
                ],
                request: $request,
            );

            return $lockedApproval->refresh()->load(['modelVersion', 'requester:id,name,role', 'decider:id,name,role']);
        });
    }

    /**
     * Request governed rollback to a specific historical version (or latest eligible historical version).
     */
    public function requestRollback(
        MlModel $model,
        User $actor,
        string $reason,
        ?int $targetVersionId = null,
        ?Request $request = null,
    ): MlModelApproval {
        $sectorSlug = $model->sector ?? MlSector::query()->whereKey($model->sector_id)->value('slug');
        $targetSlug = $model->target ?? MlTarget::query()->whereKey($model->target_id)->value('slug');

        if (! $sectorSlug || ! $this->registry->getTrainingPipeline($sectorSlug, $targetSlug)) {
            throw new GovernanceException('TARGET_DEPRECATED', 'Rollback model untuk target yang tidak aktif atau deprecated tidak diizinkan.', 422);
        }

        return DB::transaction(function () use ($model, $actor, $reason, $targetVersionId, $request, $sectorSlug, $targetSlug): MlModelApproval {
            $lockedModel = MlModel::query()->whereKey($model->id)->lockForUpdate()->firstOrFail();
            $current = $lockedModel->versions()->where('is_active', true)->lockForUpdate()->latest('id')->first();

            if (! $current && $targetVersionId === null) {
                throw new GovernanceException('ROLLBACK_NOT_AVAILABLE', 'Tidak ada model aktif saat ini untuk di-rollback. Pilih versi historis secara eksplisit.', 422);
            }

            if ($current !== null && $targetVersionId !== null && (int) $targetVersionId === (int) $current->id) {
                throw new GovernanceException('ROLLBACK_TARGET_SAME_AS_ACTIVE', 'Versi tujuan rollback sudah berstatus aktif saat ini.', 422);
            }

            $targetQuery = $lockedModel->versions();
            if ($current !== null) {
                $targetQuery->whereKeyNot($current->id);
            }

            if ($targetVersionId !== null) {
                $candidate = $targetQuery->whereKey($targetVersionId)->lockForUpdate()->first();
                if (! $candidate) {
                    throw new GovernanceException('ROLLBACK_TARGET_NOT_FOUND', 'Versi tujuan rollback tidak ditemukan pada model ini.', 422);
                }
            } else {
                $candidate = $targetQuery
                    ->whereIn('status', [MlModelVersion::STATUS_RETIRED, MlModelVersion::STATUS_SUPERSEDED, MlModelVersion::STATUS_APPROVED])
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();
            }

            if (! $candidate) {
                throw new GovernanceException('ROLLBACK_NOT_AVAILABLE', 'Tidak ada versi model historis yang tersedia untuk rollback.', 422);
            }

            if ($candidate->status === MlModelVersion::STATUS_REJECTED) {
                throw new GovernanceException('ROLLBACK_REJECTED_VERSION_FORBIDDEN', 'Versi yang telah ditolak (rejected) tidak boleh digunakan untuk rollback.', 422);
            }

            if (! in_array($candidate->status, [MlModelVersion::STATUS_RETIRED, MlModelVersion::STATUS_SUPERSEDED, MlModelVersion::STATUS_APPROVED], true)) {
                throw new GovernanceException('ROLLBACK_VERSION_INVALID_STATUS', "Status versi tujuan '{$candidate->status}' tidak sah untuk rollback.", 422);
            }

            $this->assertFixtureActivationBlocked($candidate);

            $gateReport = $this->evaluationGate->assess($candidate);
            if (! $gateReport['passed']) {
                throw new GovernanceException(
                    (string) ($gateReport['primary_error_code'] ?? 'EVALUATION_GATE_FAILED'),
                    'Rollback ditolak oleh evaluation & integrity gate: '.$this->formatGateFailureMessage($gateReport),
                    422,
                    ['evaluation_report' => $gateReport]
                );
            }

            $pendingRollback = MlModelApproval::query()
                ->where('model_version_id', $candidate->id)
                ->where('action', MlModelApproval::ACTION_ROLLBACK)
                ->where('status', 'pending')
                ->exists();
            if ($pendingRollback) {
                throw new GovernanceException('ROLLBACK_ALREADY_PENDING', 'Permintaan rollback untuk versi ini sudah menunggu persetujuan.', 422);
            }

            $approval = MlModelApproval::query()->create([
                'model_version_id' => $candidate->id,
                'requested_by' => $actor->id,
                'action' => MlModelApproval::ACTION_ROLLBACK,
                'status' => 'pending',
                'reason' => $reason,
                'snapshot' => [
                    ...$this->buildApprovalSnapshot($candidate, $gateReport, (string) $candidate->status, MlModelVersion::STATUS_ACTIVE),
                    'from_version_id' => $current?->id,
                    'from_version' => $current?->version,
                    'to_version_id' => $candidate->id,
                    'to_version' => $candidate->version,
                ],
                'requested_at' => now(),
            ]);

            $this->recordAudit(
                actor: $actor,
                action: 'model.rollback_requested',
                auditableType: MlModelApproval::class,
                auditableId: $approval->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $candidate->version,
                    'approval_id' => $approval->id,
                    'model_id' => $lockedModel->id,
                    'from_version_id' => $current?->id,
                    'to_version_id' => $candidate->id,
                    'previous_state' => $candidate->status,
                    'requested_state' => MlModelVersion::STATUS_ACTIVE,
                    'reason' => $reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'pending',
                ],
                request: $request,
            );

            return $approval->load(['modelVersion', 'requester:id,name,role']);
        });
    }

    /**
     * Explicit governed deactivation of an ACTIVE model version (ACTIVE -> RETIRED, is_active = false).
     */
    public function deactivateVersion(
        MlModelVersion $version,
        User $actor,
        string $reason,
        ?Request $request = null,
    ): MlModelVersion {
        if ($version->status !== MlModelVersion::STATUS_ACTIVE || ! $version->is_active) {
            throw new GovernanceException('MODEL_NOT_ACTIVE', 'Hanya versi model yang sedang aktif yang dapat dinonaktifkan.', 422);
        }

        [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($version);
        if (! $sectorSlug || ! $this->registry->get($sectorSlug, $targetSlug)) {
            throw new GovernanceException('SECTOR_NOT_SUPPORTED', 'Deaktivasi model untuk sektor dan target ini belum didukung.', 422);
        }
        $resolvedTargetSlug = $targetSlug ?? ($this->registry->defaultTargetForSector($sectorSlug) ?? '');

        return DB::transaction(function () use ($version, $actor, $reason, $request, $sectorSlug, $resolvedTargetSlug): MlModelVersion {
            $lockedVersion = MlModelVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            if ($lockedVersion->status !== MlModelVersion::STATUS_ACTIVE || ! $lockedVersion->is_active) {
                throw new GovernanceException('MODEL_NOT_ACTIVE', 'Versi model sudah tidak aktif.', 422);
            }

            $lockedModel = MlModel::query()->whereKey($lockedVersion->ml_model_id)->lockForUpdate()->firstOrFail();

            try {
                $this->mlService->deactivateByTarget($sectorSlug, $resolvedTargetSlug, $reason);
            } catch (\RuntimeException $exception) {
                $status = in_array($exception->getCode(), [404, 422, 502, 503], true) ? (int) $exception->getCode() : 502;
                throw new GovernanceException('ML_DEACTIVATION_FAILED', $exception->getMessage(), $status);
            }

            $lockedVersion->applyGovernedLifecycleChange($this->filterColumns([
                'is_active' => false,
                'status' => MlModelVersion::STATUS_RETIRED,
                'retired_at' => now(),
                'deactivated_at' => now(),
                'deactivated_by' => $actor->id,
                'deactivation_reason' => $reason,
            ]));

            MlModelApproval::query()->create([
                'model_version_id' => $lockedVersion->id,
                'requested_by' => $actor->id,
                'decided_by' => $actor->id,
                'action' => MlModelApproval::ACTION_DEACTIVATE,
                'status' => 'approved',
                'reason' => $reason,
                'snapshot' => $this->buildApprovalSnapshot($lockedVersion, null, MlModelVersion::STATUS_ACTIVE, MlModelVersion::STATUS_RETIRED),
                'requested_at' => now(),
                'decided_at' => now(),
            ]);

            $lockedModel->update(['status' => 'registered']);
            if ($lockedVersion->target_id) {
                MlTarget::query()->whereKey($lockedVersion->target_id)->update(['status' => 'registered']);
            }

            $this->recordAudit(
                actor: $actor,
                action: 'model.deactivated',
                auditableType: MlModelVersion::class,
                auditableId: $lockedVersion->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $resolvedTargetSlug,
                    'model_version' => $lockedVersion->version,
                    'previous_state' => MlModelVersion::STATUS_ACTIVE,
                    'new_state' => MlModelVersion::STATUS_RETIRED,
                    'reason' => $reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'success',
                ],
                request: $request,
            );

            return $lockedVersion->fresh();
        });
    }

    /**
     * Explicitly retire a non-active candidate / evaluated / approved / superseded version.
     */
    public function retireVersion(
        MlModelVersion $version,
        User $actor,
        string $reason,
        ?Request $request = null,
    ): MlModelVersion {
        if ($version->is_active || $version->status === MlModelVersion::STATUS_ACTIVE) {
            throw new GovernanceException('MODEL_CURRENTLY_ACTIVE', 'Model aktif harus dinonaktifkan melalui aksi deactivate, bukan retire.', 422);
        }

        if (! in_array($version->status, [
            MlModelVersion::STATUS_CANDIDATE,
            MlModelVersion::STATUS_EVALUATED,
            MlModelVersion::STATUS_APPROVED,
            MlModelVersion::STATUS_SUPERSEDED,
        ], true)) {
            throw new GovernanceException('MODEL_CANNOT_RETIRE', "Versi dengan status '{$version->status}' tidak dapat di-retire.", 422);
        }

        return DB::transaction(function () use ($version, $actor, $reason, $request): MlModelVersion {
            $lockedVersion = MlModelVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            if ($lockedVersion->is_active || $lockedVersion->status === MlModelVersion::STATUS_ACTIVE) {
                throw new GovernanceException('MODEL_CURRENTLY_ACTIVE', 'Model menjadi aktif sebelum proses retire.', 422);
            }

            $prevStatus = (string) $lockedVersion->status;
            $lockedVersion->applyGovernedLifecycleChange($this->filterColumns([
                'is_active' => false,
                'status' => MlModelVersion::STATUS_RETIRED,
                'retired_at' => now(),
                'deactivation_reason' => $reason,
            ]));

            [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($lockedVersion);
            $this->recordAudit(
                actor: $actor,
                action: 'model.retired',
                auditableType: MlModelVersion::class,
                auditableId: $lockedVersion->id,
                changes: [
                    'sector' => $sectorSlug,
                    'target' => $targetSlug,
                    'model_version' => $lockedVersion->version,
                    'previous_state' => $prevStatus,
                    'new_state' => MlModelVersion::STATUS_RETIRED,
                    'reason' => $reason,
                    'request_id' => $request?->header('X-Request-Id'),
                    'result' => 'success',
                ],
                request: $request,
            );

            return $lockedVersion->fresh();
        });
    }

    /**
     * Verify artifact integrity via FastAPI and record audit trail.
     *
     * @return array<string, mixed>
     */
    public function verifyArtifact(
        MlModelVersion $version,
        User $actor,
        ?Request $request = null,
    ): array {
        if (! is_string($version->checksum) || ! preg_match('/^[a-fA-F0-9]{64}$/', $version->checksum)) {
            throw new GovernanceException('PRECONDITION_CHECKSUM_INVALID', 'Checksum artefak versi model tidak valid.', 422);
        }

        [$sectorSlug, $targetSlug] = $this->resolveSectorTarget($version);
        if (! $sectorSlug || ! $this->registry->get($sectorSlug, $targetSlug)) {
            throw new GovernanceException('SECTOR_NOT_SUPPORTED', 'Target model tidak terdaftar pada pipeline registry.', 422);
        }
        $resolvedTargetSlug = $targetSlug ?? ($this->registry->defaultTargetForSector($sectorSlug) ?? '');

        try {
            $res = $this->mlService->verifyArtifactByTarget(
                $sectorSlug,
                $resolvedTargetSlug,
                $version->version,
                $version->checksum,
            );
        } catch (\RuntimeException $exception) {
            $status = in_array($exception->getCode(), [404, 422, 502, 503], true) ? (int) $exception->getCode() : 502;
            throw new GovernanceException('ML_VERIFY_FAILED', $exception->getMessage(), $status);
        }
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        if (
            array_key_exists('available', $data) && $data['available'] === false
            || array_key_exists('checksum_valid', $data) && $data['checksum_valid'] === false
            || array_key_exists('compatible', $data) && $data['compatible'] === false
        ) {
            throw new GovernanceException(
                'ARTIFACT_INVALID',
                'Verifikasi integritas artefak model gagal: artefak tidak tersedia, checksum tidak cocok, atau tidak kompatibel.',
                422,
            );
        }

        $this->recordAudit(
            actor: $actor,
            action: 'model.artifact_verified',
            auditableType: MlModelVersion::class,
            auditableId: $version->id,
            changes: [
                'sector' => $sectorSlug,
                'target' => $resolvedTargetSlug,
                'model_version' => $version->version,
                'model_version_id' => $version->id,
                'checksum_valid' => (bool) ($data['checksum_valid'] ?? true),
                'compatible' => (bool) ($data['compatible'] ?? true),
                'request_id' => $request?->header('X-Request-Id'),
                'result' => 'verified',
            ],
            request: $request,
        );

        return $data;
    }

    /**
     * Build immutable dataset-to-model provenance snapshot on model version registration.
     *
     * @param  array<string, mixed>  $mlData
     * @return array<string, mixed>
     */
    public function buildProvenanceSnapshot(
        DatasetVersion $dsVersion,
        MlTrainingRequest $trainingRequest,
        MlTrainingJob $job,
        string $verifiedDatasetChecksum,
        array $mlData,
        string $pipelineVersion,
        string $algorithm,
    ): array {
        $dsVersion->loadMissing('dataset');
        $dsMeta = is_array($dsVersion->metadata) ? $dsVersion->metadata : [];
        $contract = is_array($dsMeta['dataset_contract'] ?? null) ? $dsMeta['dataset_contract'] : [];
        $dsProv = is_array($dsMeta['provenance'] ?? null)
            ? $dsMeta['provenance']
            : (is_array($contract['provenance'] ?? null) ? $contract['provenance'] : []);
        $qualitySummary = is_array($dsMeta['data_quality_report'] ?? null) ? [
            'overall_status' => $dsMeta['data_quality_report']['overall_status'] ?? null,
            'total_rows' => $dsMeta['data_quality_report']['total_rows'] ?? $dsVersion->row_count,
            'valid_rows' => $dsMeta['data_quality_report']['valid_rows'] ?? null,
            'invalid_rows' => $dsMeta['data_quality_report']['invalid_rows'] ?? null,
        ] : null;
        $trainingRequest->loadMissing(['sector', 'target']);
        $requestSectorSlug = is_string($trainingRequest->getRawOriginal('sector')) && $trainingRequest->getRawOriginal('sector') !== ''
            ? (string) $trainingRequest->getRawOriginal('sector')
            : (string) ($trainingRequest->sector?->slug ?? $dsVersion->dataset?->category ?? '');
        $requestTargetSlug = $trainingRequest->target?->slug ?? null;
        $pipeline = $requestSectorSlug !== '' ? $this->registry->get($requestSectorSlug, $requestTargetSlug) : null;
        $sourceVerificationStatus = $dsProv['verification_status']
            ?? $dsMeta['source_verification']['status']
            ?? (($contract['source_verified'] ?? false) ? 'verified' : null)
            ?? $dsMeta['governance_status']
            ?? $dsMeta['approval_status']
            ?? $dsVersion->status;

        return [
            'dataset_id' => $dsVersion->dataset_id,
            'dataset_version_id' => $dsVersion->id,
            'dataset_version_number' => $dsVersion->version_number,
            'dataset_checksum' => $verifiedDatasetChecksum,
            'dataset_source' => $dsProv['source_agency'] ?? $dsVersion->dataset?->source,
            'dataset_classification' => $dsProv['dataset_classification'] ?? ($contract['dataset_classification'] ?? null),
            'source_catalog_key' => $dsProv['source_catalog_key'] ?? ($dsMeta['source_catalog_key'] ?? null),
            'dataset_provenance' => $dsProv,
            'dataset_quality_summary' => $qualitySummary,
            'source_verification_status' => $sourceVerificationStatus,
            'dataset_approval_actor_id' => $dsMeta['approved_by'] ?? $dsMeta['source_verification']['verified_by'] ?? null,
            'dataset_approved_at' => $dsMeta['approved_at'] ?? null,
            'training_job_id' => $job->id,
            'training_job_uuid' => $job->job_uuid,
            'training_actor_id' => $trainingRequest->requested_by,
            'training_approval_actor_id' => $trainingRequest->decided_by ?? null,
            'pipeline_version' => $pipelineVersion,
            'algorithm' => $algorithm,
            'task_type' => $mlData['artifact_metadata']['task_type'] ?? ($pipeline['task_type'] ?? null),
            'hyperparameters' => $mlData['parameters'] ?? ($trainingRequest->parameters ?? []),
            'feature_schema' => ($mlData['artifact_metadata']['feature_schema'] ?? null)
                ?: (($mlData['artifact_metadata']['features'] ?? null)
                ?: ($mlData['parameters']['features'] ?? ($pipeline['feature_schema'] ?? null))),
            'target_schema' => $mlData['artifact_metadata']['target_schema']
                ?? ($pipeline['target_schema'] ?? ($mlData['parameters']['target_column'] ?? null)),
            'evaluation_metrics' => $mlData['metrics'] ?? [],
            'artifact_checksum' => $mlData['checksum'] ?? ($mlData['artifact_checksum'] ?? null),
            'library_versions' => $mlData['library_versions'] ?? ($mlData['dependency_versions'] ?? []),
            'trained_at' => $mlData['artifact_metadata']['trained_at_utc'] ?? now()->toIso8601String(),
        ];
    }

    private function assertFixtureActivationBlocked(MlModelVersion $version): void
    {
        $version->loadMissing('datasetVersion');
        $provenance = is_array($version->provenance) ? $version->provenance : [];
        $metadata = is_array($version->datasetVersion?->metadata) ? $version->datasetVersion->metadata : [];
        $classification = strtoupper((string) (
            $provenance['dataset_classification']
            ?? $provenance['dataset_provenance']['dataset_classification']
            ?? $metadata['provenance']['dataset_classification']
            ?? $metadata['dataset_contract']['dataset_classification']
            ?? ''
        ));

        if (in_array($classification, ['TEST_FIXTURE', 'SIMULATED'], true)) {
            throw new GovernanceException(
                'MODEL_ACTIVATION_FIXTURE_FORBIDDEN',
                'Model dari dataset TEST_FIXTURE atau SIMULATED tidak dapat diaktifkan atau dipulihkan melalui rollback.',
                422,
            );
        }
    }

    private function assertMakerCheckerForVersionActor(?int $originActorId, int $currentActorId, string $message): void
    {
        if (config('services.ml.enforce_maker_checker', true)
            && $originActorId !== null
            && $originActorId === $currentActorId) {
            throw new GovernanceException('MAKER_CHECKER_CONFLICT', $message, 422);
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveSectorTarget(MlModelVersion $version): array
    {
        $model = $version->model()->first();
        $sectorSlug = $model?->sector ?? MlSector::query()->whereKey($version->sector_id ?? $model?->sector_id)->value('slug');
        $targetSlug = $model?->target ?? MlTarget::query()->whereKey($version->target_id ?? $model?->target_id)->value('slug');

        return [$sectorSlug, $targetSlug];
    }

    /**
     * @param  array<string, mixed>|null  $report
     * @return array<string, mixed>
     */
    private function buildApprovalSnapshot(MlModelVersion $version, ?array $report, string $previousState, string $targetState): array
    {
        return [
            'metrics' => $version->metrics,
            'parameters' => $version->parameters,
            'checksum' => $version->checksum,
            'artifact_path' => $version->artifact_path,
            'pipeline_version' => $version->pipeline_version,
            'algorithm' => $version->algorithm,
            'dataset_version_id' => $version->dataset_version_id,
            'previous_state' => $previousState,
            'target_state' => $targetState,
            'evaluation_passed' => $report ? (bool) ($report['passed'] ?? false) : ($version->evaluation_status === 'passed'),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function formatGateFailureMessage(array $report): string
    {
        $first = $report['blocking_reasons'][0]['message'] ?? null;

        return $first
            ? "Evaluation & integrity gate menolak versi model: {$first}"
            : 'Versi model belum memenuhi syarat 14-point evaluation gate.';
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function filterColumns(array $attributes): array
    {
        $filtered = [];
        foreach ($attributes as $col => $value) {
            if (self::hasModelVersionColumn($col)) {
                $filtered[$col] = $value;
            }
        }

        return $filtered;
    }

    public static function hasModelVersionColumn(string $column): bool
    {
        $conn = DB::getDefaultConnection();
        $key = "{$conn}:{$column}";
        if (! array_key_exists($key, self::$columnCache)) {
            self::$columnCache[$key] = Schema::hasColumn('ml_model_versions', $column);
        }

        return self::$columnCache[$key];
    }

    public static function resetColumnCache(): void
    {
        self::$columnCache = [];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function recordAudit(
        User $actor,
        string $action,
        string $auditableType,
        int $auditableId,
        array $changes,
        ?Request $request = null,
    ): void {
        $requestId = $changes['request_id'] ?? $request?->header('X-Request-Id');
        $resolvedRequestId = is_string($requestId) && trim($requestId) !== ''
            ? $requestId
            : (string) Str::uuid();

        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'changes' => [
                ...$changes,
                'request_id' => $resolvedRequestId,
                'actor_role' => $actor->role,
                'timestamp' => now()->toIso8601String(),
            ],
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);
    }
}
