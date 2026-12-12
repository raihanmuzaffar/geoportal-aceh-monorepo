import { useMemo, useState } from 'react';
import {
  Activity,
  AlertCircle,
  ArrowRight,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Cpu,
  Database,
  Layers,
  ShieldCheck,
} from 'lucide-react';
import type {
  AuditLog,
  Dataset,
  MlModel,
  MlPublicationRecord,
  MlSector,
  MlSummary,
  ModelApproval,
  SchemaReadinessReport,
  TargetReadinessEntry,
  TrainingCenterOverview,
  TrainingJob,
  TrainingRequest,
} from '../../../services/mlAdminService';
import { sanitizeErrorMessage } from '../../../utils/formatters';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import {
  CANONICAL_SECTORS,
  formatDateTime,
  isCanonicalTarget,
  statusLabel,
  type SectorSlug,
  type WorkspaceSectionId,
} from './mlWorkspaceConstants';

type Props = {
  summary: MlSummary | null;
  schemaReadiness: SchemaReadinessReport | null;
  trainingOverview: TrainingCenterOverview | null;
  sectors: MlSector[];
  datasets: Dataset[];
  models: MlModel[];
  trainingRequests: TrainingRequest[];
  trainingJobs: TrainingJob[];
  approvals: ModelApproval[];
  publications: MlPublicationRecord[];
  auditLogs: AuditLog[];
  onNavigate: (section: WorkspaceSectionId, opts?: { sector?: SectorSlug; target?: string }) => void;
};

type ActionItem = {
  id: string;
  category: string;
  title: string;
  detail: string;
  tone: 'warning' | 'danger' | 'info';
  targetSection: WorkspaceSectionId;
  sector?: SectorSlug;
  target?: string;
  cta: string;
};

type ActivityEntry = {
  id: string;
  timestamp: string | null;
  kind: string;
  title: string;
  detail: string;
  status: string;
};

const ACTIVITY_PAGE_SIZE = 5;

export default function OverviewSection({
  summary,
  schemaReadiness,
  trainingOverview,
  sectors,
  datasets,
  models,
  trainingRequests,
  trainingJobs,
  approvals,
  publications,
  auditLogs,
  onNavigate,
}: Props) {
  const [activityPage, setActivityPage] = useState(1);

  const readinessList: TargetReadinessEntry[] = useMemo(() => {
    const raw = trainingOverview?.catalog ?? summary?.target_readiness ?? [];
    return raw.filter((item) => isCanonicalTarget(item.target));
  }, [trainingOverview, summary]);

  const sectorCards = useMemo(() => {
    return CANONICAL_SECTORS.map((canon) => {
      const apiSector = sectors.find((s) => s.slug === canon.slug);
      const targetEntries = readinessList.filter((r) => r.sector === canon.slug);
      const sectorDatasets = datasets.filter((d) => d.category === canon.slug);
      const sectorModels = models.filter((m) => m.sector === canon.slug && isCanonicalTarget(m.target));
      const activeModels = sectorModels.flatMap((m) => m.versions).filter((v) => v.is_active && v.status === 'active');

      const datasetReady = targetEntries.some(
        (t) =>
          t.dataset_status === 'APPROVED' ||
          t.dataset_status === 'APPROVED_FOR_TRAINING' ||
          (t.datasets?.approved_versions ?? 0) > 0,
      )
        ? 'READY'
        : sectorDatasets.some((d) => d.status === 'validated')
          ? 'READY_FOR_REVIEW'
          : sectorDatasets.length > 0
            ? 'DATASET_NOT_READY'
            : 'NO_DATA';

      const trainingReady = targetEntries.some((t) => t.training_readiness?.ready)
        ? 'READY'
        : 'TRAINING_NOT_READY';

      const evaluationReady = targetEntries.some(
        (t) =>
          (t.deployment_readiness?.evaluated_versions_count ?? 0) > 0 ||
          t.active_model?.evaluation_status === 'passed',
      )
        ? 'READY'
        : 'EVALUATION_NOT_READY';

      const inferenceReady = targetEntries.some((t) => t.inference_readiness?.ready)
        ? 'READY'
        : activeModels.length > 0
          ? 'INFERENCE_NOT_READY'
          : 'MODEL_NOT_ACTIVE';

      const primaryBlockReason =
        targetEntries
          .flatMap((t) => [...(t.blocked_reasons ?? []), ...(t.reasons ?? [])])
          .find((reason) => typeof reason === 'string' && reason.trim().length > 0) ??
        (activeModels.length > 0
          ? 'Model aktif tersedia dan siap digunakan.'
          : 'Belum ada model aktif. Lengkapi dataset dan jalankan training.');

      const overallStatus = targetEntries.some((t) => t.status === 'READY')
        ? 'READY'
        : targetEntries[0]?.status ??
          (apiSector?.status === 'ready'
            ? 'READY'
            : sectorDatasets.length === 0
              ? 'NO_DATA'
              : 'MODEL_NOT_ACTIVE');

      return {
        ...canon,
        overallStatus,
        datasetReady,
        trainingReady,
        evaluationReady,
        activeCount: activeModels.length,
        inferenceReady,
        primaryBlockReason,
        primaryTarget: canon.targetSlugs[0],
      };
    });
  }, [sectors, readinessList, datasets, models]);

  const actionItems = useMemo<ActionItem[]>(() => {
    const list: ActionItem[] = [];

    const unvalidatedDatasets = datasets.filter((d) =>
      (d.versions ?? []).some((v) => v.status === 'uploaded' || v.status === 'draft'),
    );
    if (unvalidatedDatasets.length > 0) {
      list.push({
        id: 'datasets-validate',
        category: 'Dataset',
        title: `${unvalidatedDatasets.length} dataset perlu validasi skema`,
        detail: `Contoh: ${unvalidatedDatasets[0].title}. Jalankan validasi sebelum dataset dapat dipakai untuk training.`,
        tone: 'warning',
        targetSection: 'datasets',
        cta: 'Periksa Dataset',
      });
    }

    const pendingDatasetApprovals = datasets.filter((d) =>
      (d.versions ?? []).some((v) => v.status === 'validated'),
    );
    if (pendingDatasetApprovals.length > 0) {
      list.push({
        id: 'datasets-approve',
        category: 'Persetujuan Data',
        title: `${pendingDatasetApprovals.length} dataset menunggu persetujuan training`,
        detail: `Dataset tervalidasi (${pendingDatasetApprovals[0].title}) perlu disetujui sebelum masuk wizard training.`,
        tone: 'info',
        targetSection: 'datasets',
        cta: 'Tinjau Persetujuan',
      });
    }

    const failedJobs = trainingJobs.filter((j) => j.status === 'failed');
    if (failedJobs.length > 0) {
      list.push({
        id: 'jobs-failed',
        category: 'Training',
        title: `${failedJobs.length} proses training gagal`,
        detail: failedJobs[0].error_message || `Job #${failedJobs[0].id} gagal diselesaikan.`,
        tone: 'danger',
        targetSection: 'training',
        cta: 'Lihat Detail Kegagalan',
      });
    }

    const candidateVersions = models
      .filter((m) => isCanonicalTarget(m.target))
      .flatMap((m) =>
        m.versions
          .filter((v) => v.status === 'candidate')
          .map((v) => ({ model: m, version: v })),
      );
    if (candidateVersions.length > 0) {
      list.push({
        id: 'eval-attention',
        category: 'Evaluasi',
        title: `${candidateVersions.length} kandidat model perlu evaluasi 14 poin`,
        detail: `Kandidat ${candidateVersions[0].model.target} (${candidateVersions[0].version.version}) belum melewati gerbang evaluasi.`,
        tone: 'warning',
        targetSection: 'evaluation',
        cta: 'Buka Evaluasi',
      });
    }

    const pendingModelApprovals = approvals.filter((a) => a.status === 'pending').length;
    const pendingTrainingReqs = trainingRequests.filter((r) => r.status === 'pending').length;
    if (pendingModelApprovals + pendingTrainingReqs > 0) {
      list.push({
        id: 'approvals-pending',
        category: 'Maker-Checker',
        title: `${pendingModelApprovals + pendingTrainingReqs} permintaan menunggu persetujuan`,
        detail: `${pendingModelApprovals} persetujuan model dan ${pendingTrainingReqs} permintaan training memerlukan checker.`,
        tone: 'info',
        targetSection: 'approvals',
        cta: 'Buka Antrean Persetujuan',
      });
    }

    const blockedPubs = publications.filter(
      (p) => p.publication_status === 'NOT_PUBLISHABLE' || p.publication_status === 'APPROVED_PENDING_PUBLICATION',
    );
    if (blockedPubs.length > 0) {
      list.push({
        id: 'pub-attention',
        category: 'Publikasi',
        title: `${blockedPubs.length} publikasi belum dirilis atau masih terblokir`,
        detail: `Status saat ini: ${statusLabel(blockedPubs[0].publication_status)} (${blockedPubs[0].title}).`,
        tone: 'warning',
        targetSection: 'approvals',
        cta: 'Kelola Publikasi',
      });
    }

    return list;
  }, [datasets, trainingJobs, models, approvals, trainingRequests, publications]);

  const recentActivity = useMemo<ActivityEntry[]>(() => {
    const items: ActivityEntry[] = [];

    for (const job of trainingJobs.slice(0, 10)) {
      items.push({
        id: `job-${job.id}`,
        timestamp: job.completed_at ?? job.started_at ?? null,
        kind: 'Training Job',
        title: `Training ${job.target?.slug ?? job.training_request?.model?.target ?? 'target'} (#${job.id})`,
        detail: job.error_message
          ? sanitizeErrorMessage(job.error_message)
          : `Progress ${job.progress ?? 0}%`,
        status: job.lifecycle_status || job.status,
      });
    }

    for (const log of auditLogs.slice(0, 15)) {
      items.push({
        id: `audit-${log.id}`,
        timestamp: log.created_at,
        kind: 'Audit Aktivitas',
        title: log.action,
        detail: `${log.actor?.name || 'Sistem'} - ${(log.auditable_type || 'Entitas').split('\\').pop()} #${log.auditable_id ?? '-'}`,
        status: 'Tercatat',
      });
    }

    return items.sort((a, b) => {
      const ta = a.timestamp ? Date.parse(a.timestamp) : 0;
      const tb = b.timestamp ? Date.parse(b.timestamp) : 0;
      return tb - ta;
    });
  }, [trainingJobs, auditLogs]);

  const totalActivityPages = Math.max(1, Math.ceil(recentActivity.length / ACTIVITY_PAGE_SIZE));
  const safeActivityPage = Math.min(activityPage, totalActivityPages);
  const pagedActivity = recentActivity.slice(
    (safeActivityPage - 1) * ACTIVITY_PAGE_SIZE,
    safeActivityPage * ACTIVITY_PAGE_SIZE,
  );

  const schemaStatusCode = schemaReadiness?.status ?? 'READY';

  return (
    <div className="ml-ops-stack">
      {/* A. System Status Bar */}
      <section className="ml-ops-banner" aria-label="Status operasional sistem ML">
        <div className="ml-ops-banner-main">
          <div className="ml-ops-banner-title-row">
            <h2 className="ml-ops-section-title">Kondisi Operasional Sistem ML</h2>
            <StatusBadge status={schemaStatusCode} />
          </div>
          <p className="ml-ops-muted">
            {schemaStatusCode === 'READY'
              ? 'Struktur database dan layanan pengelolaan ML siap digunakan. Setiap model baru melalui validasi dataset, pelatihan, evaluasi 14 poin, dan persetujuan terpisah.'
              : `Perhatian struktur data: ${statusLabel(schemaStatusCode)}. Beberapa fitur mungkin memerlukan pembaruan skema dari tim backend.`}
          </p>
        </div>
        <div className="ml-ops-banner-actions">
          <button
            type="button"
            className="ml-ops-btn ml-ops-btn-primary"
            onClick={() => onNavigate('training')}
          >
            <span>Mulai Wizard Training</span>
            <ArrowRight aria-hidden="true" />
          </button>
        </div>
      </section>

      {/* B. Operational Summary (Real Backend Counts Only) */}
      <section aria-label="Ringkasan operasional sistem ML">
        {summary ? (
          <div className="ml-ops-kpi-grid">
            <article className="ml-ops-kpi">
              <div className="ml-ops-kpi-head">
                <span>Total Sektor</span>
                <Layers aria-hidden="true" />
              </div>
              <p className="ml-ops-kpi-val" data-numeric>{summary.sectors.total}</p>
              <p className="ml-ops-kpi-note">{summary.sectors.ready} sektor siap operasional</p>
            </article>

            <article className="ml-ops-kpi">
              <div className="ml-ops-kpi-head">
                <span>Target ML Kanonik</span>
                <Cpu aria-hidden="true" />
              </div>
              <p className="ml-ops-kpi-val" data-numeric>{summary.sectors.targets_total}</p>
              <p className="ml-ops-kpi-note">{summary.sectors.targets_ready} target siap digunakan</p>
            </article>

            <article className="ml-ops-kpi">
              <div className="ml-ops-kpi-head">
                <span>Dataset Tersedia</span>
                <Database aria-hidden="true" />
              </div>
              <p className="ml-ops-kpi-val" data-numeric>{summary.datasets.total}</p>
              <p className="ml-ops-kpi-note">
                {summary.datasets.approved_versions !== undefined
                  ? `${summary.datasets.approved_versions} versi disetujui dari ${summary.datasets.total_versions} versi`
                  : `${summary.datasets.validated_versions} versi tervalidasi dari ${summary.datasets.total_versions} versi`}
              </p>
            </article>

            <article className="ml-ops-kpi">
              <div className="ml-ops-kpi-head">
                <span>Training Jobs</span>
                <Activity aria-hidden="true" />
              </div>
              <p className="ml-ops-kpi-val" data-numeric>{summary.training.total_jobs}</p>
              <p className="ml-ops-kpi-note">
                {summary.training.queued_or_running_jobs} berjalan, {summary.training.completed_jobs} selesai, {summary.training.failed_jobs} gagal
              </p>
            </article>

            <article className="ml-ops-kpi">
              <div className="ml-ops-kpi-head">
                <span>Model di Registry</span>
                <Layers aria-hidden="true" />
              </div>
              <p className="ml-ops-kpi-val" data-numeric>{summary.models.total_models}</p>
              <p className="ml-ops-kpi-note">
                {summary.models.total_versions} versi ({summary.models.candidate_versions} kandidat)
              </p>
            </article>

            <article className="ml-ops-kpi">
              <div className="ml-ops-kpi-head">
                <span>Model Aktif</span>
                <CheckCircle2 aria-hidden="true" />
              </div>
              <p className="ml-ops-kpi-val" data-numeric>{summary.models.active_versions}</p>
              <p className="ml-ops-kpi-note">
                {summary.predictions.total_predictions} hasil prediksi tersimpan
              </p>
            </article>

            <article className="ml-ops-kpi">
              <div className="ml-ops-kpi-head">
                <span>Menunggu Persetujuan</span>
                <ShieldCheck aria-hidden="true" />
              </div>
              <p className="ml-ops-kpi-val" data-numeric>
                {summary.models.pending_approvals + summary.training.pending_requests}
              </p>
              <p className="ml-ops-kpi-note">
                {summary.models.pending_approvals} model dan {summary.training.pending_requests} request training
              </p>
            </article>
          </div>
        ) : (
          <WorkspaceEmptyState
            title="Ringkasan sistem belum tersedia"
            description="Data ringkasan dari layanan backend belum berhasil dimuat atau masih kosong."
          />
        )}
      </section>

      {/* C. Five-Sector Readiness */}
      <section className="ml-ops-panel" aria-labelledby="ml-five-sectors-heading">
        <div className="ml-ops-panel-head">
          <div>
            <h2 id="ml-five-sectors-heading" className="ml-ops-panel-title">
              Kesiapan Lima Sektor Geoportal Aceh
            </h2>
            <p className="ml-ops-panel-sub">
              Pantau kesiapan dataset, pelatihan, evaluasi, model aktif, dan alasan penghambat tiap sektor sebelum memulai training.
            </p>
          </div>
        </div>
        <div className="ml-ops-panel-body">
          <div className="ml-ops-sector-grid">
            {sectorCards.map((sec) => (
              <article key={sec.slug} className="ml-ops-sector-card">
                <header className="ml-ops-sector-card-head">
                  <div>
                    <h3 className="ml-ops-sector-name">{sec.name}</h3>
                    <p className="ml-ops-sector-desc">{sec.shortDesc}</p>
                  </div>
                  <StatusBadge status={sec.overallStatus} />
                </header>

                <dl className="ml-ops-sector-dl">
                  <div>
                    <dt>Dataset</dt>
                    <dd>{statusLabel(sec.datasetReady)}</dd>
                  </div>
                  <div>
                    <dt>Training</dt>
                    <dd>{statusLabel(sec.trainingReady)}</dd>
                  </div>
                  <div>
                    <dt>Evaluasi</dt>
                    <dd>{statusLabel(sec.evaluationReady)}</dd>
                  </div>
                  <div>
                    <dt>Model Aktif</dt>
                    <dd>{sec.activeCount > 0 ? `${sec.activeCount} aktif` : 'Belum ada'}</dd>
                  </div>
                  <div>
                    <dt>Inferensi</dt>
                    <dd>{statusLabel(sec.inferenceReady)}</dd>
                  </div>
                </dl>

                <p className="ml-ops-sector-blocker">
                  <strong>Catatan utama:</strong> {sec.primaryBlockReason}
                </p>

                <div className="ml-ops-sector-actions">
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-secondary"
                    onClick={() => onNavigate('sectors', { sector: sec.slug })}
                  >
                    Detail Sektor
                  </button>
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-primary"
                    onClick={() => onNavigate('training', { sector: sec.slug, target: sec.primaryTarget })}
                  >
                    Buka Training
                  </button>
                </div>
              </article>
            ))}
          </div>
        </div>
      </section>

      {/* D. Action Center & E. Recent Activity */}
      <div className="ml-ops-two-col">
        <section className="ml-ops-panel" aria-labelledby="ml-action-center-heading">
          <div className="ml-ops-panel-head">
            <div>
              <h2 id="ml-action-center-heading" className="ml-ops-panel-title">
                Pusat Tindakan Prioritas
              </h2>
              <p className="ml-ops-panel-sub">
                Tindakan yang perlu ditindaklanjuti berdasarkan status aktual data dan model.
              </p>
            </div>
            <span className="ml-ops-count-pill">{actionItems.length} item</span>
          </div>
          <div className="ml-ops-panel-body">
            {actionItems.length === 0 ? (
              <WorkspaceEmptyState
                title="Tidak ada hambatan yang menunggu tindakan"
                description="Semua antrean validasi dataset, evaluasi kandidat, dan persetujuan saat ini bersih."
              />
            ) : (
              <ul className="ml-ops-action-list">
                {actionItems.map((item) => (
                  <li key={item.id} className="ml-ops-action-item" data-tone={item.tone}>
                    <div className="ml-ops-action-copy">
                      <span className="ml-ops-action-cat">
                        <AlertCircle aria-hidden="true" />
                        {item.category}
                      </span>
                      <h3 className="ml-ops-action-title">{item.title}</h3>
                      <p className="ml-ops-action-detail">{item.detail}</p>
                    </div>
                    <button
                      type="button"
                      className="ml-ops-btn ml-ops-btn-secondary"
                      onClick={() => onNavigate(item.targetSection, { sector: item.sector, target: item.target })}
                    >
                      {item.cta}
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </section>

        <section className="ml-ops-panel" aria-labelledby="ml-recent-activity-heading">
          <div className="ml-ops-panel-head">
            <div>
              <h2 id="ml-recent-activity-heading" className="ml-ops-panel-title">
                Aktivitas Terbaru
              </h2>
              <p className="ml-ops-panel-sub">
                Riwayat job pelatihan, peristiwa model, dan aktivitas audit terkini.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body">
            {pagedActivity.length === 0 ? (
              <WorkspaceEmptyState
                title="Belum ada aktivitas terbaru"
                description="Aktivitas pelatihan, pembaruan dataset, dan audit model akan tampil di sini secara otomatis."
              />
            ) : (
              <>
                <ul className="ml-ops-activity-list">
                  {pagedActivity.map((act) => (
                    <li key={act.id} className="ml-ops-activity-item">
                      <div>
                        <span className="ml-ops-activity-kind">{act.kind}</span>
                        <h3 className="ml-ops-activity-title">{act.title}</h3>
                        <p className="ml-ops-activity-detail">{act.detail}</p>
                        <p className="ml-ops-activity-time">{formatDateTime(act.timestamp)}</p>
                      </div>
                      <StatusBadge status={act.status} />
                    </li>
                  ))}
                </ul>

                {totalActivityPages > 1 ? (
                  <div className="ml-ops-pagination">
                    <span className="ml-ops-muted">
                      Halaman {safeActivityPage} dari {totalActivityPages} ({recentActivity.length} aktivitas)
                    </span>
                    <div className="ml-ops-pagination-btns">
                      <button
                        type="button"
                        className="ml-ops-btn ml-ops-btn-secondary"
                        disabled={safeActivityPage <= 1}
                        onClick={() => setActivityPage((p) => Math.max(1, p - 1))}
                        aria-label="Aktivitas sebelumnya"
                      >
                        <ChevronLeft aria-hidden="true" />
                      </button>
                      <button
                        type="button"
                        className="ml-ops-btn ml-ops-btn-secondary"
                        disabled={safeActivityPage >= totalActivityPages}
                        onClick={() => setActivityPage((p) => Math.min(totalActivityPages, p + 1))}
                        aria-label="Aktivitas berikutnya"
                      >
                        <ChevronRight aria-hidden="true" />
                      </button>
                    </div>
                  </div>
                ) : null}
              </>
            )}
          </div>
        </section>
      </div>
    </div>
  );
}
