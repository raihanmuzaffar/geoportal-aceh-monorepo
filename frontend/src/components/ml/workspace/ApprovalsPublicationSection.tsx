import { useMemo, useState } from 'react';
import { AlertTriangle, CheckCircle2, ShieldAlert, ShieldCheck, XCircle } from 'lucide-react';
import PublicationGovernancePanel from '../PublicationGovernancePanel';
import type { ModelApproval, TrainingRequest } from '../../../services/mlAdminService';
import { useAuthStore } from '../../../store/authStore';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import { formatDateTime, statusLabel, summarizeScalarMetrics } from './mlWorkspaceConstants';

type ApprovalConfirm =
  | { type: 'training-approve'; id: number; label: string }
  | { type: 'training-reject'; id: number; label: string; requiresReason: true }
  | { type: 'activation-approve'; id: number; label: string }
  | { type: 'activation-reject'; id: number; label: string; requiresReason: true };

type Props = {
  approvals: ModelApproval[];
  trainingRequests: TrainingRequest[];
  enforceMakerChecker: boolean;
  busy: boolean;
  onOpenConfirmation: (action: ApprovalConfirm) => void;
};

export default function ApprovalsPublicationSection({
  approvals,
  trainingRequests,
  enforceMakerChecker,
  busy,
  onOpenConfirmation,
}: Props) {
  const currentUser = useAuthStore((state) => state.user);
  const [approvalStatusFilter, setApprovalStatusFilter] = useState<'all' | 'pending' | 'decided'>('all');

  const pendingModelApprovals = useMemo(
    () => approvals.filter((a) => a.status === 'pending'),
    [approvals],
  );
  const pendingTrainingRequests = useMemo(
    () => trainingRequests.filter((r) => r.status === 'pending'),
    [trainingRequests],
  );

  const visibleApprovals = useMemo(() => {
    if (approvalStatusFilter === 'pending') return approvals.filter((a) => a.status === 'pending');
    if (approvalStatusFilter === 'decided') return approvals.filter((a) => a.status !== 'pending');
    return approvals;
  }, [approvals, approvalStatusFilter]);

  return (
    <div className="ml-ops-stack">
      {/* Maker-Checker Governance Explanation */}
      <section className="ml-ops-banner" aria-label="Aturan pemisahan Maker-Checker">
        <div className="ml-ops-banner-main">
          <div className="ml-ops-banner-title-row">
            <h2 className="ml-ops-section-title">Tata Kelola Persetujuan Maker-Checker</h2>
            <StatusBadge
              status={enforceMakerChecker ? 'READY' : 'WARNING'}
              customLabel={enforceMakerChecker ? 'Maker-Checker Ketat Aktif' : 'Mode Non-Strict'}
            />
          </div>
          <p className="ml-ops-muted">
            Untuk mencegah kesalahan operasional, pengaju (Maker) tidak dapat menyetujui pengajuannya sendiri (Checker). Persetujuan model aktif dan publikasi ke portal publik diproses secara terpisah: model aktif belum tentu dipublikasikan.
          </p>
        </div>
        <div className="ml-ops-count-pill">
          {pendingModelApprovals.length + pendingTrainingRequests.length} antrean pending
        </div>
      </section>

      {/* Pending Training Requests */}
      {pendingTrainingRequests.length > 0 ? (
        <section className="ml-ops-panel" aria-labelledby="pending-train-req-heading">
          <div className="ml-ops-panel-head">
            <div>
              <h2 id="pending-train-req-heading" className="ml-ops-panel-title">
                Permintaan Training Menunggu Persetujuan ({pendingTrainingRequests.length})
              </h2>
              <p className="ml-ops-panel-sub">
                Permintaan training yang belum otomatis dijalankan menunggu verifikasi checker sebelum masuk ke antrean.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body ml-ops-list">
            {pendingTrainingRequests.map((req) => {
              const isSelfTrainRequest =
                enforceMakerChecker &&
                currentUser?.id !== undefined &&
                req.requested_by !== null &&
                req.requested_by !== undefined &&
                currentUser.id === req.requested_by;

              return (
              <article key={req.id} className="ml-ops-version-row">
                <div>
                  <div className="ml-ops-inline-icon-text">
                    <strong>Request #{req.id} {req.model ? `- ${req.model.name}` : ''}</strong>
                    <StatusBadge status={req.status} />
                  </div>
                  <p className="ml-ops-list-meta">
                    Dataset version #{req.dataset_version_id} - Diajukan {formatDateTime(req.created_at)}
                    {req.reason ? ` - Catatan: ${req.reason}` : ''}
                  </p>
                  {isSelfTrainRequest ? (
                    <p className="ml-ops-muted">
                      Anda adalah pengaju (Maker) permintaan training ini. Peninjau lain wajib menyetujui (Maker-Checker).
                    </p>
                  ) : null}
                </div>
                <div className="ml-ops-inline-actions">
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-primary"
                    disabled={busy || isSelfTrainRequest}
                    title={isSelfTrainRequest ? 'Maker tidak dapat menyetujui permintaannya sendiri' : undefined}
                    onClick={() =>
                      onOpenConfirmation({
                        type: 'training-approve',
                        id: req.id,
                        label: `Setujui permintaan training #${req.id} dan kirim ke antrean pelatihan?`,
                      })
                    }
                  >
                    <CheckCircle2 aria-hidden="true" />
                    <span>Setujui & Jalankan</span>
                  </button>
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-danger"
                    disabled={busy}
                    onClick={() =>
                      onOpenConfirmation({
                        type: 'training-reject',
                        id: req.id,
                        label: `Tolak permintaan training #${req.id}? Wajib menyertakan alasan penolakan.`,
                        requiresReason: true,
                      })
                    }
                  >
                    <XCircle aria-hidden="true" />
                    <span>Tolak</span>
                  </button>
                </div>
              </article>
              );
            })}
          </div>
        </section>
      ) : null}

      {/* Model Activation & Rollback Approvals */}
      <section className="ml-ops-panel" aria-labelledby="model-approvals-heading">
        <div className="ml-ops-panel-head">
          <div>
            <h2 id="model-approvals-heading" className="ml-ops-panel-title">
              Antrean Persetujuan Aktivasi & Rollback Model
            </h2>
            <p className="ml-ops-panel-sub">
              Verifikasi identitas model, sektor, status evaluasi 14 poin, provenance dataset, dan peringatan sebelum menyetujui.
            </p>
          </div>
          <label className="ml-ops-inline-field">
            <span>Filter Status</span>
            <select
              value={approvalStatusFilter}
              onChange={(e) => setApprovalStatusFilter(e.target.value as 'all' | 'pending' | 'decided')}
            >
              <option value="all">Semua ({approvals.length})</option>
              <option value="pending">Menunggu persetujuan ({pendingModelApprovals.length})</option>
              <option value="decided">Sudah diputuskan ({approvals.length - pendingModelApprovals.length})</option>
            </select>
          </label>
        </div>

        <div className="ml-ops-panel-body">
          {visibleApprovals.length === 0 ? (
            <WorkspaceEmptyState
              title="Belum ada permintaan persetujuan model"
              description="Permintaan aktivasi atau rollback model yang diajukan dari Model Registry akan muncul di sini."
            />
          ) : (
            <div className="ml-ops-list">
              {visibleApprovals.map((approval) => {
                const isSelfRequest =
                  enforceMakerChecker &&
                  currentUser?.id !== undefined &&
                  approval.requested_by !== null &&
                  approval.requested_by !== undefined &&
                  currentUser.id === approval.requested_by;
                const evalPassed = approval.snapshot?.evaluation_passed;
                const metricsSummary = summarizeScalarMetrics(approval.snapshot?.metrics);

                return (
                  <article key={approval.id} className="ml-ops-approval-card">
                    <header className="ml-ops-approval-head">
                      <div>
                        <div className="ml-ops-inline-icon-text">
                          <h3 className="ml-ops-list-title">
                            Persetujuan #{approval.id} - {statusLabel(approval.action)}
                          </h3>
                          <StatusBadge status={approval.status} />
                        </div>
                        <p className="ml-ops-list-meta">
                          {approval.model_version?.model
                            ? `Sektor ${approval.model_version.model.sector} - Target ${approval.model_version.model.target} - Versi ${approval.model_version.version}`
                            : `Model version #${approval.model_version_id}`}
                          {' - '}Diajukan {formatDateTime(approval.requested_at)}
                        </p>
                      </div>
                      {evalPassed !== undefined ? (
                        <StatusBadge
                          status={evalPassed ? 'passed' : 'failed'}
                          customLabel={evalPassed ? 'Evaluasi Lolos' : 'Evaluasi Belum Lolos'}
                        />
                      ) : null}
                    </header>

                    <dl className="ml-admin-metadata">
                      <div>
                        <dt>Pengaju (Maker)</dt>
                        <dd>{approval.requester?.name || `Pengguna #${approval.requested_by ?? '-'}`} ({approval.requester?.role || 'admin_ml'})</dd>
                      </div>
                      <div>
                        <dt>Pemeriksa (Checker)</dt>
                        <dd>{approval.decider ? `${approval.decider.name} (${approval.decider.role})` : 'Belum diputuskan'}</dd>
                      </div>
                      <div>
                        <dt>Transisi Status</dt>
                        <dd>
                          {approval.snapshot?.previous_state && approval.snapshot?.target_state
                            ? `${approval.snapshot.previous_state} -> ${approval.snapshot.target_state}`
                            : 'Aktivasi / Rollback'}
                        </dd>
                      </div>
                      <div>
                        <dt>Checksum Artefak</dt>
                        <dd className="ml-admin-code">
                          {approval.snapshot?.checksum ? `${approval.snapshot.checksum.slice(0, 14)}...` : 'Tercatat di registry'}
                        </dd>
                      </div>
                    </dl>

                    {metricsSummary.length > 0 ? (
                      <p className="ml-ops-muted">
                        <strong>Metrik evaluasi:</strong> {metricsSummary.map(([k, v]) => `${k}: ${v}`).join(' - ')}
                      </p>
                    ) : null}

                    {approval.reason ? (
                      <p className="ml-ops-muted">
                        <strong>Alasan / Catatan:</strong> {approval.reason}
                      </p>
                    ) : null}

                    {isSelfRequest && approval.status === 'pending' ? (
                      <div className="ml-ops-alert" data-tone="warning" role="status">
                        <ShieldAlert aria-hidden="true" />
                        <span>
                          Anda adalah pengaju (Maker) untuk permintaan ini. Sesuai kebijakan Maker-Checker, admin lain yang berwenang harus bertindak sebagai Checker untuk menyetujui.
                        </span>
                      </div>
                    ) : null}

                    {approval.status === 'pending' ? (
                      <div className="ml-ops-inline-actions">
                        <button
                          type="button"
                          className="ml-ops-btn ml-ops-btn-primary"
                          disabled={busy || isSelfRequest}
                          title={isSelfRequest ? 'Maker tidak dapat menyetujui pengajuannya sendiri' : undefined}
                          onClick={() =>
                            onOpenConfirmation({
                              type: 'activation-approve',
                              id: approval.id,
                              label: `Setujui ${approval.action === 'rollback' ? 'rollback' : 'aktivasi'} pada persetujuan #${approval.id}? Model aktif sebelumnya pada target ini akan digantikan secara atomik.`,
                            })
                          }
                        >
                          <ShieldCheck aria-hidden="true" />
                          <span>Setujui & Aktifkan</span>
                        </button>
                        <button
                          type="button"
                          className="ml-ops-btn ml-ops-btn-danger"
                          disabled={busy}
                          onClick={() =>
                            onOpenConfirmation({
                              type: 'activation-reject',
                              id: approval.id,
                              label: `Tolak permintaan persetujuan #${approval.id}? Tuliskan alasan penolakan dengan jelas.`,
                              requiresReason: true,
                            })
                          }
                        >
                          <AlertTriangle aria-hidden="true" />
                          <span>Tolak Permintaan</span>
                        </button>
                      </div>
                    ) : null}
                  </article>
                );
              })}
            </div>
          )}
        </div>
      </section>

      {/* Publication Governance */}
      <PublicationGovernancePanel />
    </div>
  );
}
