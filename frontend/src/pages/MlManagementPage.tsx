import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import {
  Activity,
  Award,
  CheckCircle2,
  ClipboardList,
  Database,
  Layers,
  LayoutDashboard,
  Menu,
  PlayCircle,
  RefreshCw,
  ShieldCheck,
  X,
} from 'lucide-react';
import Modal from '../components/ui/Modal';
import ApprovalsPublicationSection from '../components/ml/workspace/ApprovalsPublicationSection';
import AuditSection from '../components/ml/workspace/AuditSection';
import DatasetsSection from '../components/ml/workspace/DatasetsSection';
import EvaluationSection from '../components/ml/workspace/EvaluationSection';
import ModelRegistrySection from '../components/ml/workspace/ModelRegistrySection';
import OverviewSection from '../components/ml/workspace/OverviewSection';
import SectorsModelsSection from '../components/ml/workspace/SectorsModelsSection';
import StatusBadge from '../components/ml/workspace/StatusBadge';
import TrainingCenterSection from '../components/ml/workspace/TrainingCenterSection';
import { WorkspaceErrorState, WorkspaceLoadingState } from '../components/ml/workspace/WorkspaceStateNotice';
import {
  ADMIN_ML_NAV_SECTIONS,
  CANONICAL_SECTORS,
  classifyMlError,
  friendlyErrorMessage,
  statusLabel,
  type MlErrorKind,
  type SectorSlug,
  type WorkspaceSectionId,
} from '../components/ml/workspace/mlWorkspaceConstants';
import {
  mlAdminService,
  type AuditLog,
  type Dataset,
  type DatasetImport,
  type DatasetPreprocessReport,
  type DatasetProfile,
  type DatasetTemplateSpec,
  type DatasetValidation,
  type EligibleDatasetOption,
  type ExperimentComparisonReport,
  type MlModel,
  type MlPublicationRecord,
  type MlSector,
  type MlSummary,
  type ModelApproval,
  type OfficialDataSourceEntry,
  type OfficialDataSourceSummary,
  type PredictionJob,
  type SchemaReadinessReport,
  type TrainingCenterOverview,
  type TrainingJob,
  type TrainingRequest,
} from '../services/mlAdminService';

type ConfirmAction =
  | { type: 'dataset-approve'; datasetId: number; versionId: number; label: string }
  | { type: 'dataset-reject'; datasetId: number; versionId: number; label: string; requiresReason: true }
  | { type: 'import'; datasetId: number; versionId: number; label: string }
  | { type: 'training-approve'; id: number; label: string }
  | { type: 'training-reject'; id: number; label: string; requiresReason: true }
  | { type: 'training-cancel'; jobId: number; jobUuid: string; label: string }
  | { type: 'training-retry'; jobId: number; jobUuid: string; label: string }
  | { type: 'candidate-evaluate'; versionId: number; label: string }
  | { type: 'candidate-approve'; versionId: number; label: string }
  | { type: 'candidate-reject'; versionId: number; label: string; requiresReason: true }
  | { type: 'activation-request'; versionId: number; label: string }
  | { type: 'explicit-activate'; versionId: number; label: string }
  | { type: 'activation-approve'; id: number; label: string }
  | { type: 'activation-reject'; id: number; label: string; requiresReason: true }
  | { type: 'version-deactivate'; versionId: number; label: string; requiresReason: true }
  | { type: 'version-retire'; versionId: number; label: string; requiresReason: true }
  | { type: 'rollback'; modelId: number; targetVersionId?: number; label: string; requiresReason: true };

const SECTION_ICONS: Record<WorkspaceSectionId, typeof LayoutDashboard> = {
  overview: LayoutDashboard,
  sectors: Layers,
  datasets: Database,
  training: PlayCircle,
  evaluation: Award,
  models: ShieldCheck,
  approvals: CheckCircle2,
  audit: ClipboardList,
};

function resolveSectionId(param: string | undefined): WorkspaceSectionId {
  switch (param) {
    case 'sectors':
      return 'sectors';
    case 'datasets':
    case 'dataset':
      return 'datasets';
    case 'training':
      return 'training';
    case 'evaluation':
      return 'evaluation';
    case 'models':
    case 'model':
    case 'registry':
      return 'models';
    case 'approvals':
    case 'publikasi':
      return 'approvals';
    case 'audit':
      return 'audit';
    case 'overview':
    case 'ringkasan':
    default:
      return 'overview';
  }
}

export default function MlManagementPage() {
  const { section } = useParams<{ section?: string }>();
  const [searchParams, setSearchParams] = useSearchParams();
  const navigate = useNavigate();

  const activeSection = resolveSectionId(section);
  const sectorParam = searchParams.get('sector');
  const targetParam = searchParams.get('target') ?? undefined;
  const initialSector: SectorSlug = CANONICAL_SECTORS.some((s) => s.slug === sectorParam)
    ? (sectorParam as SectorSlug)
    : 'kependudukan';

  const [selectedSector, setSelectedSector] = useState<SectorSlug>(initialSector);
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  useEffect(() => {
    if (sectorParam && CANONICAL_SECTORS.some((s) => s.slug === sectorParam)) {
      setSelectedSector(sectorParam as SectorSlug);
    }
  }, [sectorParam]);

  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [uploadProgress, setUploadProgress] = useState<number | null>(null);
  const [loadError, setLoadError] = useState<{
    kind: MlErrorKind;
    title: string;
    message: string;
    code?: string;
  } | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  // Core backend states
  const [summary, setSummary] = useState<MlSummary | null>(null);
  const [schemaReadiness, setSchemaReadiness] = useState<SchemaReadinessReport | null>(null);
  const [sectors, setSectors] = useState<MlSector[]>([]);
  const [datasets, setDatasets] = useState<Dataset[]>([]);
  const [models, setModels] = useState<MlModel[]>([]);
  const [trainingRequests, setTrainingRequests] = useState<TrainingRequest[]>([]);
  const [trainingJobs, setTrainingJobs] = useState<TrainingJob[]>([]);
  const [trainingOverview, setTrainingOverview] = useState<TrainingCenterOverview | null>(null);
  const [eligibleDatasets, setEligibleDatasets] = useState<EligibleDatasetOption[]>([]);
  const [approvals, setApprovals] = useState<ModelApproval[]>([]);
  const [publications, setPublications] = useState<MlPublicationRecord[]>([]);
  const [predictions, setPredictions] = useState<PredictionJob[]>([]);
  const [selectedPredictionJob, setSelectedPredictionJob] = useState<PredictionJob | null>(null);

  // Audit log pagination & filter
  const [auditLogs, setAuditLogs] = useState<AuditLog[]>([]);
  const [auditPage, setAuditPage] = useState(1);
  const [auditTotalPages, setAuditTotalPages] = useState(1);
  const [auditTotalItems, setAuditTotalItems] = useState(0);
  const [auditActionFilter, setAuditActionFilter] = useState('');

  // Dataset inspection states
  const [selectedDataset, setSelectedDataset] = useState<Dataset | null>(null);
  const [datasetImports, setDatasetImports] = useState<DatasetImport[]>([]);
  const [selectedValidation, setSelectedValidation] = useState<DatasetValidation | null>(null);
  const [selectedProfile, setSelectedProfile] = useState<DatasetProfile | null>(null);
  const [preprocessReport, setPreprocessReport] = useState<DatasetPreprocessReport | null>(null);
  const [preview, setPreview] = useState<{ headers: string[]; rows: Array<Record<string, unknown>>; total_rows?: number } | null>(null);
  const [previewVersionId, setPreviewVersionId] = useState<number | null>(null);

  // Templates & official sources
  const [datasetTemplates, setDatasetTemplates] = useState<DatasetTemplateSpec[]>([]);
  const [officialSources, setOfficialSources] = useState<OfficialDataSourceEntry[]>([]);
  const [officialSourceSummary, setOfficialSourceSummary] = useState<OfficialDataSourceSummary | null>(null);
  const [verificationStatuses, setVerificationStatuses] = useState<string[]>([]);

  // Evaluation & Registry inspection
  const [experimentComparison, setExperimentComparison] = useState<ExperimentComparisonReport | null>(null);
  const [artifactVerifyMap, setArtifactVerifyMap] = useState<Record<number, Record<string, unknown>>>({});

  // Confirmation modal
  const [confirm, setConfirm] = useState<ConfirmAction | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [modalError, setModalError] = useState<string | null>(null);

  const loadSeqRef = useRef(0);
  const pollSeqRef = useRef(0);
  const mountedRef = useRef(true);
  const auditSeqRef = useRef(0);
  const auditPageRef = useRef(auditPage);
  const auditActionFilterRef = useRef(auditActionFilter);
  const uploadAbortRef = useRef<AbortController | null>(null);

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
      uploadAbortRef.current?.abort();
    };
  }, []);

  useEffect(() => {
    auditPageRef.current = auditPage;
  }, [auditPage]);

  useEffect(() => {
    auditActionFilterRef.current = auditActionFilter;
  }, [auditActionFilter]);

  useEffect(() => {
    return () => {
      uploadAbortRef.current?.abort();
    };
  }, []);

  const loadAudit = useCallback(async (page: number, action: string) => {
    const seq = ++auditSeqRef.current;
    try {
      const res = await mlAdminService.audit(action || undefined, undefined, page, 30);
      if (seq !== auditSeqRef.current) return;
      setAuditLogs(res.data);
      setAuditPage(res.meta?.current_page ?? page);
      setAuditTotalPages(res.meta?.last_page ?? 1);
      setAuditTotalItems(res.meta?.total ?? res.data.length);
    } catch (caught) {
      if (seq !== auditSeqRef.current) return;
      setActionError(friendlyErrorMessage(caught));
    }
  }, []);

  const loadAll = useCallback(async () => {
    const seq = ++loadSeqRef.current;
    setLoading(true);
    setLoadError(null);
    const activeAuditAction = auditActionFilterRef.current;
    const activeAuditPage = auditPageRef.current;
    const results = await Promise.allSettled([
      mlAdminService.summary(),
      mlAdminService.sectors(),
      mlAdminService.datasets({ per_page: 100 }),
      mlAdminService.models(),
      mlAdminService.trainingRequests(),
      mlAdminService.approvals(),
      mlAdminService.predictions(),
      mlAdminService.audit(activeAuditAction || undefined, undefined, activeAuditPage, 30),
      mlAdminService.trainingOverview(),
      mlAdminService.eligibleDatasets(),
      mlAdminService.trainingJobs(),
      mlAdminService.datasetTemplates(),
      mlAdminService.sources(),
      mlAdminService.publications(),
      mlAdminService.schemaReadiness(),
    ]);

    const [
      summaryRes,
      sectorRes,
      datasetRes,
      modelRes,
      trainingRes,
      approvalRes,
      predictionRes,
      auditRes,
      overviewRes,
      eligibleRes,
      jobsRes,
      templatesRes,
      sourcesRes,
      publicationsRes,
      schemaRes,
    ] = results;

    if (seq !== loadSeqRef.current) return;

    let criticalFailure: unknown = null;

    if (summaryRes.status === 'fulfilled') setSummary(summaryRes.value);
    else criticalFailure = summaryRes.reason;

    if (sectorRes.status === 'fulfilled') setSectors(sectorRes.value);
    else if (!criticalFailure) criticalFailure = sectorRes.reason;

    if (datasetRes.status === 'fulfilled') setDatasets(datasetRes.value.data);
    if (modelRes.status === 'fulfilled') setModels(modelRes.value);
    if (trainingRes.status === 'fulfilled') setTrainingRequests(trainingRes.value);
    if (approvalRes.status === 'fulfilled') setApprovals(approvalRes.value);
    if (predictionRes.status === 'fulfilled') setPredictions(predictionRes.value);
    if (auditRes.status === 'fulfilled') {
      setAuditLogs(auditRes.value.data);
      setAuditTotalPages(auditRes.value.meta?.last_page ?? 1);
      setAuditTotalItems(auditRes.value.meta?.total ?? auditRes.value.data.length);
    }
    if (overviewRes.status === 'fulfilled') setTrainingOverview(overviewRes.value);
    if (eligibleRes.status === 'fulfilled') setEligibleDatasets(eligibleRes.value);
    if (jobsRes.status === 'fulfilled') setTrainingJobs(jobsRes.value);
    if (templatesRes.status === 'fulfilled') setDatasetTemplates(templatesRes.value);
    if (sourcesRes.status === 'fulfilled') {
      setOfficialSources(sourcesRes.value.sources);
      setOfficialSourceSummary(sourcesRes.value.summary);
      setVerificationStatuses(sourcesRes.value.verification_statuses);
    }
    if (publicationsRes.status === 'fulfilled') setPublications(publicationsRes.value);
    if (schemaRes.status === 'fulfilled') setSchemaReadiness(schemaRes.value);

    const allCriticalFailed =
      summaryRes.status === 'rejected' &&
      sectorRes.status === 'rejected' &&
      datasetRes.status === 'rejected';

    if (allCriticalFailed && criticalFailure) {
      setLoadError(classifyMlError(criticalFailure));
    } else if (criticalFailure) {
      const classified = classifyMlError(criticalFailure);
      if (classified.kind === 'unauthorized' || classified.kind === 'forbidden' || classified.kind === 'migration_required') {
        setLoadError(classified);
      } else {
        setActionError(classified.message);
      }
    }

    setLoading(false);
  }, []);

  useEffect(() => {
    void loadAll();
  }, [loadAll]);

  const hasActiveJobs = useMemo(
    () =>
      trainingJobs.some((j) =>
        ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested'].includes(j.status),
      ) ||
      trainingRequests.some((req) =>
        req.jobs?.some((j) => j.status === 'queued' || j.status === 'running' || j.status === 'retrying'),
      ) ||
      predictions.some((p) => p.status === 'queued' || p.status === 'running'),
    [trainingJobs, trainingRequests, predictions],
  );

  const pollActiveProgress = useCallback(async () => {
    const seq = ++pollSeqRef.current;
    const [jobsRes, reqRes, predRes, summaryRes] = await Promise.allSettled([
      mlAdminService.trainingJobs(),
      mlAdminService.trainingRequests(),
      mlAdminService.predictions(),
      mlAdminService.summary(),
    ]);
    if (!mountedRef.current || seq !== pollSeqRef.current) return;
    if (jobsRes.status === 'fulfilled') setTrainingJobs(jobsRes.value);
    if (reqRes.status === 'fulfilled') setTrainingRequests(reqRes.value);
    if (predRes.status === 'fulfilled') setPredictions(predRes.value);
    if (summaryRes.status === 'fulfilled') setSummary(summaryRes.value);
  }, []);

  useEffect(() => {
    if (!hasActiveJobs) return;
    const timer = window.setInterval(() => {
      void pollActiveProgress();
    }, 5000);
    return () => window.clearInterval(timer);
  }, [hasActiveJobs, pollActiveProgress]);

  const handleNavigateSection = useCallback(
    (nextSection: WorkspaceSectionId, opts?: { sector?: SectorSlug; target?: string }) => {
      const targetMeta = ADMIN_ML_NAV_SECTIONS.find((s) => s.id === nextSection) ?? ADMIN_ML_NAV_SECTIONS[0];
      const params = new URLSearchParams();
      if (opts?.sector) params.set('sector', opts.sector);
      if (opts?.target) params.set('target', opts.target);
      const qs = params.toString();
      setMobileMenuOpen(false);
      navigate(qs ? `${targetMeta.path}?${qs}` : targetMeta.path);
    },
    [navigate],
  );

  const openDataset = useCallback(async (dataset: Dataset) => {
    setActionError(null);
    setSelectedProfile(null);
    setPreprocessReport(null);
    try {
      const [detail, imports] = await Promise.all([
        mlAdminService.dataset(dataset.id),
        mlAdminService.datasetImports(dataset.id),
      ]);
      setSelectedDataset(detail);
      setDatasetImports(imports);
      setSelectedValidation(detail.versions?.[0]?.validations?.[0] ?? null);
    } catch (caught) {
      setActionError(friendlyErrorMessage(caught));
    }
  }, []);

  const handleCancelUpload = useCallback(() => {
    uploadAbortRef.current?.abort();
  }, []);

  const handleUploadDataset = useCallback(
    async (form: FormData): Promise<boolean> => {
      if (uploadAbortRef.current) {
        uploadAbortRef.current.abort();
      }
      const controller = new AbortController();
      uploadAbortRef.current = controller;

      setBusy(true);
      setActionError(null);
      setNotice(null);
      setUploadProgress(0);
      try {
        const res = await mlAdminService.upload(
          form,
          (pct) => setUploadProgress(pct),
          controller.signal,
        );
        setNotice(
          `Dataset "${res.dataset.title}" berhasil diunggah (Versi #${res.version.id}). Jalankan validasi dan persetujuan sebelum training.`,
        );
        await loadAll();
        await openDataset(res.dataset);
        return true;
      } catch (caught) {
        setActionError(friendlyErrorMessage(caught));
        return false;
      } finally {
        if (uploadAbortRef.current === controller) {
          uploadAbortRef.current = null;
        }
        setUploadProgress(null);
        setBusy(false);
      }
    },
    [loadAll, openDataset],
  );

  const handleUploadNewVersion = useCallback(
    async (dataset: Dataset, file: File) => {
      setBusy(true);
      setActionError(null);
      setNotice(null);
      try {
        const form = new FormData();
        form.append('file', file);
        const targetMeta = dataset.metadata?.target_slug;
        if (typeof targetMeta === 'string' && targetMeta) {
          form.append('target_slug', targetMeta);
        }
        const res = await mlAdminService.uploadDatasetVersion(dataset.id, form);
        setNotice(`Versi baru v${res.version.version_number} berhasil ditambahkan tanpa menimpa versi sebelumnya.`);
        await loadAll();
        await openDataset(res.dataset);
      } catch (caught) {
        setActionError(friendlyErrorMessage(caught));
      } finally {
        setBusy(false);
      }
    },
    [loadAll, openDataset],
  );

  const handleConfirmAction = useCallback(async () => {
    if (!confirm || busy) return;
    if ('requiresReason' in confirm && confirm.requiresReason && !rejectReason.trim()) {
      setModalError('Alasan wajib diisi untuk tindakan tata kelola ini.');
      return;
    }

    setBusy(true);
    setModalError(null);
    setActionError(null);
    setNotice(null);
    try {
      if (confirm.type === 'dataset-approve') {
        await mlAdminService.approveDatasetVersion(confirm.versionId);
        setNotice(`Dataset versi #${confirm.versionId} disetujui dan siap dipakai untuk training.`);
        await openDataset({ id: confirm.datasetId } as Dataset);
      } else if (confirm.type === 'dataset-reject') {
        await mlAdminService.rejectDatasetVersion(confirm.versionId, rejectReason.trim());
        setNotice(`Dataset versi #${confirm.versionId} ditolak dan tidak dapat digunakan untuk training.`);
        await openDataset({ id: confirm.datasetId } as Dataset);
      } else if (confirm.type === 'import') {
        const res = await mlAdminService.importVersion(confirm.datasetId, confirm.versionId);
        setNotice(`Impor selesai: ${res.rows_imported} baris masuk ke ${res.target_table}.`);
        await openDataset({ id: confirm.datasetId } as Dataset);
      } else if (confirm.type === 'training-approve') {
        await mlAdminService.approveTraining(confirm.id);
        setNotice(`Permintaan training #${confirm.id} disetujui dan dikirim ke antrean.`);
      } else if (confirm.type === 'training-reject') {
        await mlAdminService.rejectTraining(confirm.id, rejectReason.trim());
        setNotice(`Permintaan training #${confirm.id} ditolak.`);
      } else if (confirm.type === 'training-cancel') {
        const cancelled = await mlAdminService.cancelTrainingJob(confirm.jobId);
        setNotice(`Training job #${cancelled.id}: ${statusLabel(cancelled.lifecycle_status || cancelled.status)}.`);
      } else if (confirm.type === 'training-retry') {
        const retried = await mlAdminService.retryTrainingJob(confirm.jobId);
        setNotice(`Training job #${confirm.jobId} dijadwalkan ulang sebagai job #${retried.id}.`);
      } else if (confirm.type === 'candidate-evaluate') {
        const evalRes = await mlAdminService.evaluateVersion(confirm.versionId, false);
        setNotice(
          `Evaluasi 14 poin versi #${confirm.versionId} selesai: ${evalRes.evaluation_report.passed_checks}/${evalRes.evaluation_report.total_checks} lolos.`,
        );
      } else if (confirm.type === 'candidate-approve') {
        const approved = await mlAdminService.approveCandidate(confirm.versionId);
        setNotice(`Kandidat versi ${approved.version} disetujui dan siap diaktifkan.`);
      } else if (confirm.type === 'candidate-reject') {
        const rejected = await mlAdminService.rejectCandidate(confirm.versionId, rejectReason.trim());
        setNotice(`Kandidat versi ${rejected.version} ditolak.`);
      } else if (confirm.type === 'activation-request') {
        await mlAdminService.requestActivation(confirm.versionId);
        setNotice(`Permintaan aktivasi model versi #${confirm.versionId} masuk ke antrean persetujuan.`);
      } else if (confirm.type === 'explicit-activate') {
        const activeVer = await mlAdminService.executeActivation(confirm.versionId);
        setNotice(`Model versi ${activeVer.version} telah diaktifkan.`);
      } else if (confirm.type === 'activation-approve') {
        await mlAdminService.approveActivation(confirm.id);
        setNotice(`Persetujuan #${confirm.id} disetujui dan dieksekusi.`);
      } else if (confirm.type === 'activation-reject') {
        await mlAdminService.rejectActivation(confirm.id, rejectReason.trim());
        setNotice(`Persetujuan #${confirm.id} ditolak.`);
      } else if (confirm.type === 'version-deactivate') {
        const deactivated = await mlAdminService.deactivateVersion(confirm.versionId, rejectReason.trim());
        setNotice(`Model versi ${deactivated.version} dinonaktifkan.`);
      } else if (confirm.type === 'version-retire') {
        const retired = await mlAdminService.retireVersion(confirm.versionId, rejectReason.trim());
        setNotice(`Versi ${retired.version} dipensiunkan.`);
      } else if (confirm.type === 'rollback') {
        const ticket = await mlAdminService.rollback(confirm.modelId, rejectReason.trim(), confirm.targetVersionId);
        setNotice(`Permintaan rollback #${ticket.id} dikirim ke antrean persetujuan Maker-Checker.`);
      }
      setConfirm(null);
      setModalError(null);
      setRejectReason('');
      await loadAll();
    } catch (caught) {
      const msg = friendlyErrorMessage(caught);
      setModalError(msg);
      if (confirm.type === 'candidate-evaluate') {
        await loadAll();
      }
    } finally {
      setBusy(false);
    }
  }, [confirm, busy, rejectReason, loadAll, openDataset]);

  const currentNavMeta = ADMIN_ML_NAV_SECTIONS.find((s) => s.id === activeSection) ?? ADMIN_ML_NAV_SECTIONS[0];

  const pendingBadgeCounts = useMemo(() => {
    const pendingApprovals = approvals.filter((a) => a.status === 'pending').length +
      trainingRequests.filter((r) => r.status === 'pending').length;
    const activeJobsCount = trainingJobs.filter((j) =>
      ['queued', 'validating', 'running', 'evaluating', 'retrying'].includes(j.status),
    ).length;
    return { pendingApprovals, activeJobsCount };
  }, [approvals, trainingRequests, trainingJobs]);

  return (
    <div className="ml-ops-workspace">
      {/* Header */}
      <header className="ml-ops-header">
        <div>
          <p className="ml-ops-kicker">Geoportal Aceh - Tata Kelola Kecerdasan Spasial</p>
          <h1 className="ml-ops-title">ML Operations Center</h1>
          <p className="ml-ops-subtitle">
            {currentNavMeta.description}. Kelola kesiapan lima sektor, dataset resmi, pelatihan model terpandu, evaluasi, dan tata kelola publikasi.
          </p>
        </div>

        <div className="ml-ops-header-actions">
          <StatusBadge
            status={schemaReadiness?.status ?? (loading ? 'validating' : loadError ? 'SCHEMA_NOT_READY' : 'NOT_ASSESSED')}
            showCode={false}
          />
          {hasActiveJobs ? (
            <span className="ml-ops-live-pill" role="status">
              <Activity aria-hidden="true" />
              <span>{pendingBadgeCounts.activeJobsCount} job aktif</span>
            </span>
          ) : null}
          <button
            type="button"
            className="ml-ops-btn ml-ops-btn-secondary"
            onClick={() => void loadAll()}
            disabled={loading || busy}
            aria-busy={loading}
          >
            <RefreshCw aria-hidden="true" className={loading ? 'is-spinning' : ''} />
            <span>{loading ? 'Memuat...' : 'Segarkan'}</span>
          </button>
        </div>
      </header>

      {/* Workspace Navigation (Desktop Tabs + Mobile Drawer Trigger) */}
      <div className="ml-ops-nav-shell">
        <div className="ml-ops-mobile-nav-bar">
          <span className="ml-ops-mobile-current">{currentNavMeta.label}</span>
          <button
            type="button"
            className="ml-ops-btn ml-ops-btn-secondary"
            aria-expanded={mobileMenuOpen}
            aria-controls="ml-ops-nav-list"
            onClick={() => setMobileMenuOpen((prev) => !prev)}
          >
            {mobileMenuOpen ? <X aria-hidden="true" /> : <Menu aria-hidden="true" />}
            <span>{mobileMenuOpen ? 'Tutup Menu' : 'Menu Workspace'}</span>
          </button>
        </div>

        <nav
          id="ml-ops-nav-list"
          aria-label="Navigasi ML Operations Workspace"
          className="ml-ops-nav"
          data-mobile-open={mobileMenuOpen ? 'true' : undefined}
        >
          {ADMIN_ML_NAV_SECTIONS.map((item) => {
            const Icon = SECTION_ICONS[item.id];
            const active = activeSection === item.id;
            const badgeCount =
              item.id === 'approvals' && pendingBadgeCounts.pendingApprovals > 0
                ? pendingBadgeCounts.pendingApprovals
                : item.id === 'training' && pendingBadgeCounts.activeJobsCount > 0
                  ? pendingBadgeCounts.activeJobsCount
                  : null;

            return (
              <button
                key={item.id}
                type="button"
                aria-current={active ? 'page' : undefined}
                className="ml-ops-nav-btn"
                data-active={active ? 'true' : undefined}
                title={item.description}
                onClick={() => handleNavigateSection(item.id)}
              >
                <Icon aria-hidden="true" className="ml-ops-nav-icon" />
                <span>{item.label}</span>
                {badgeCount !== null ? <span className="ml-ops-nav-badge">{badgeCount}</span> : null}
              </button>
            );
          })}
        </nav>
      </div>

      {/* Global Action Feedback */}
      {actionError ? (
        <div role="alert" className="ml-ops-alert" data-tone="danger">
          <span>{actionError}</span>
          <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setActionError(null)}>
            Tutup
          </button>
        </div>
      ) : null}

      {notice ? (
        <div role="status" className="ml-ops-alert" data-tone="success">
          <CheckCircle2 aria-hidden="true" />
          <span>{notice}</span>
          <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setNotice(null)}>
            Tutup
          </button>
        </div>
      ) : null}

      {/* Main Content Area */}
      {loading && !summary && !loadError ? (
        <WorkspaceLoadingState />
      ) : loadError ? (
        <WorkspaceErrorState
          kind={loadError.kind}
          title={loadError.title}
          message={loadError.message}
          code={loadError.code}
          onRetry={() => void loadAll()}
          retrying={loading}
        />
      ) : (
        <>
          {activeSection === 'overview' ? (
            <OverviewSection
              summary={summary}
              schemaReadiness={schemaReadiness}
              trainingOverview={trainingOverview}
              sectors={sectors}
              datasets={datasets}
              models={models}
              trainingRequests={trainingRequests}
              trainingJobs={trainingJobs}
              approvals={approvals}
              publications={publications}
              auditLogs={auditLogs}
              onNavigate={handleNavigateSection}
            />
          ) : null}

          {activeSection === 'sectors' ? (
            <SectorsModelsSection
              selectedSector={selectedSector}
              onSelectSector={(sec) => {
                setSelectedSector(sec);
                setSearchParams({ sector: sec }, { replace: true });
              }}
              sectors={sectors}
              summary={summary}
              trainingOverview={trainingOverview}
              datasets={datasets}
              models={models}
              trainingJobs={trainingJobs}
              onNavigate={handleNavigateSection}
            />
          ) : null}

          {activeSection === 'datasets' ? (
            <DatasetsSection
              datasets={datasets}
              datasetTemplates={datasetTemplates}
              officialSources={officialSources}
              officialSourceSummary={officialSourceSummary}
              verificationStatuses={verificationStatuses}
              selectedDataset={selectedDataset}
              datasetImports={datasetImports}
              selectedValidation={selectedValidation}
              selectedProfile={selectedProfile}
              preprocessReport={preprocessReport}
              preview={preview}
              previewVersionId={previewVersionId}
              busy={busy}
              uploadProgress={uploadProgress}
              initialSector={sectorParam ? initialSector : undefined}
              initialTarget={targetParam}
              onOpenDataset={openDataset}
              onLoadValidation={async (versionId) => {
                setActionError(null);
                try {
                  setSelectedValidation(await mlAdminService.validation(versionId));
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                }
              }}
              onValidateVersion={async (datasetId, versionId) => {
                if (busy) return;
                setBusy(true);
                setActionError(null);
                try {
                  const res = await mlAdminService.validateVersion(versionId);
                  setSelectedValidation(res);
                  setNotice(
                    `Validasi versi #${versionId} selesai: ${statusLabel(res.status)} (${res.valid_rows}/${res.checked_rows} baris valid).`,
                  );
                  await openDataset({ id: datasetId } as Dataset);
                  await loadAll();
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onOpenPreview={async (versionId) => {
                setActionError(null);
                setPreview(null);
                setPreviewVersionId(versionId);
                try {
                  const data = await mlAdminService.preview(versionId);
                  setPreview(data);
                  if (data.profile) setSelectedProfile(data.profile);
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                }
              }}
              onOpenProfile={async (versionId) => {
                setActionError(null);
                try {
                  const profile = await mlAdminService.datasetProfile(versionId);
                  setSelectedProfile(profile);
                  setNotice(`Profil dataset versi #${versionId} dimuat (${profile.total_rows} baris).`);
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                }
              }}
              onRunPreprocess={async (datasetId, versionId, targetSlugValue) => {
                if (busy) return;
                setBusy(true);
                setActionError(null);
                try {
                  const report = await mlAdminService.preprocessDataset(versionId, {
                    ...(targetSlugValue ? { target_slug: targetSlugValue } : {}),
                  });
                  setPreprocessReport(report);
                  setNotice(`Preprocessing versi #${versionId} selesai (${report.rows_ready} baris siap).`);
                  await openDataset({ id: datasetId } as Dataset);
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onUploadDataset={handleUploadDataset}
              onCancelUpload={handleCancelUpload}
              onUploadNewVersion={handleUploadNewVersion}
              onAcquireOfficialSource={async (src) => {
                if (busy) return;
                setBusy(true);
                setActionError(null);
                try {
                  const acquired = await mlAdminService.acquireSource({
                    source_key: src.source_key,
                    sector: src.sector,
                    target_slug: src.target_slugs[0],
                    title: src.dataset_name,
                  });
                  setNotice(
                    `Akuisisi dataset resmi '${acquired.dataset.title}' berhasil (Versi #${acquired.version.id}). Jalankan validasi sebelum persetujuan.`,
                  );
                  await loadAll();
                  await openDataset(acquired.dataset);
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onSaveProvenance={async (versionId, payload) => {
                if (busy) return;
                setBusy(true);
                setActionError(null);
                try {
                  await mlAdminService.updateDatasetProvenance(versionId, payload);
                  setNotice(`Provenance versi #${versionId} berhasil diperbarui.`);
                  if (selectedDataset) await openDataset(selectedDataset);
                  await loadAll();
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onDownloadTemplate={async (tgt, fmt) => {
                if (busy) return;
                setBusy(true);
                setActionError(null);
                try {
                  const { blob, filename } = await mlAdminService.downloadTemplateBlob(tgt, fmt);
                  const url = window.URL.createObjectURL(blob);
                  const anchor = document.createElement('a');
                  anchor.href = url;
                  anchor.download = filename;
                  document.body.appendChild(anchor);
                  anchor.click();
                  anchor.remove();
                  window.URL.revokeObjectURL(url);
                  setNotice(`Template ${fmt.toUpperCase()} untuk ${tgt} berhasil diunduh.`);
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onOpenConfirmation={(act) => {
                setModalError(null);
                setRejectReason('');
                setConfirm(act);
              }}
              onReportError={(msg) => setActionError(msg)}
            />
          ) : null}

          {activeSection === 'training' ? (
            <TrainingCenterSection
              sectors={sectors}
              summary={summary}
              trainingOverview={trainingOverview}
              eligibleDatasets={eligibleDatasets}
              datasets={datasets}
              models={models}
              trainingRequests={trainingRequests}
              trainingJobs={trainingJobs}
              busy={busy}
              initialSector={sectorParam ? initialSector : undefined}
              initialTarget={targetParam}
              onCreateTraining={async (datasetVersionId, reason, options) => {
                if (busy) return null;
                setBusy(true);
                setActionError(null);
                setNotice(null);
                try {
                  const created = await mlAdminService.createTraining(datasetVersionId, reason, options);
                  setNotice(
                    options.auto_approve
                      ? `Permintaan training #${created.id} (${options.target_slug}) dikirim ke antrean.`
                      : `Permintaan training #${created.id} dibuat dan menunggu persetujuan checker.`,
                  );
                  await loadAll();
                  return created;
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                  return null;
                } finally {
                  setBusy(false);
                }
              }}
              onRefreshJob={async (jobId) => {
                setActionError(null);
                try {
                  const job = await mlAdminService.trainingJob(jobId);
                  setTrainingJobs((prev) =>
                    prev.some((j) => j.id === job.id) ? prev.map((j) => (j.id === job.id ? job : j)) : [job, ...prev],
                  );
                  setNotice(`Status job #${job.id}: ${statusLabel(job.lifecycle_status || job.status)}.`);
                  return job;
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                  return null;
                }
              }}
              onRecoverStaleJobs={async () => {
                if (busy) return;
                setBusy(true);
                setActionError(null);
                try {
                  const res = await mlAdminService.recoverStaleJobs();
                  setNotice(
                    res.recovered_count > 0
                      ? `Pemulihan antrean selesai: ${res.recovered_count} job macet dipulihkan.`
                      : 'Tidak ada training job macet yang perlu dipulihkan.',
                  );
                  await loadAll();
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onOpenConfirmation={(act) => {
                setModalError(null);
                setRejectReason('');
                setConfirm(act);
              }}
              onNavigate={handleNavigateSection}
              onReportError={(msg) => setActionError(msg)}
            />
          ) : null}

          {activeSection === 'evaluation' ? (
            <EvaluationSection
              models={models}
              trainingJobs={trainingJobs}
              experimentComparison={experimentComparison}
              busy={busy}
              onEvaluateVersion={(versionId) => {
                setModalError(null);
                setRejectReason('');
                setConfirm({
                  type: 'candidate-evaluate',
                  versionId,
                  label: `Jalankan evaluasi 14 poin untuk kandidat model versi #${versionId}?`,
                });
              }}
              onLoadComparison={async (targetSlug) => {
                setActionError(null);
                try {
                  const report = await mlAdminService.compareExperiments(targetSlug);
                  setExperimentComparison(report);
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                }
              }}
            />
          ) : null}

          {activeSection === 'models' ? (
            <ModelRegistrySection
              models={models}
              summary={summary}
              datasets={datasets}
              predictions={predictions}
              selectedPredictionJob={selectedPredictionJob}
              artifactVerifyMap={artifactVerifyMap}
              busy={busy}
              onVerifyArtifact={async (versionId) => {
                setBusy(true);
                setActionError(null);
                try {
                  const res = await mlAdminService.verifyArtifact(versionId);
                  setArtifactVerifyMap((prev) => ({ ...prev, [versionId]: res }));
                  setNotice(`Pemeriksaan integritas artefak versi #${versionId} selesai.`);
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onOpenConfirmation={(act) => {
                setModalError(null);
                setRejectReason('');
                setConfirm(act);
              }}
              onLoadPredictionPreview={async (versionId) => {
                setActionError(null);
                try {
                  const data = await mlAdminService.preview(versionId);
                  if (data.rows.length === 0) {
                    setActionError('Preview dataset version ini tidak memiliki baris data.');
                    return [];
                  }
                  setNotice(`Memuat ${data.rows.length} baris contoh dari preview dataset.`);
                  return data.rows;
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                  return [];
                }
              }}
              onCreatePrediction={async (versionId, period, options) => {
                if (busy) return;
                setBusy(true);
                setActionError(null);
                try {
                  const job = await mlAdminService.createPrediction(versionId, period, options);
                  setNotice(`Job uji prediksi #${job.id} berhasil dibuat.`);
                  await loadAll();
                  setSelectedPredictionJob(await mlAdminService.prediction(job.id));
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                } finally {
                  setBusy(false);
                }
              }}
              onOpenPredictionDetail={async (jobId) => {
                setActionError(null);
                try {
                  setSelectedPredictionJob(await mlAdminService.prediction(jobId));
                } catch (caught) {
                  setActionError(friendlyErrorMessage(caught));
                }
              }}
              onReportError={(msg) => setActionError(msg)}
            />
          ) : null}

          {activeSection === 'approvals' ? (
            <ApprovalsPublicationSection
              approvals={approvals}
              trainingRequests={trainingRequests}
              enforceMakerChecker={Boolean(trainingOverview?.enforce_maker_checker ?? true)}
              busy={busy}
              onOpenConfirmation={(act) => {
                setModalError(null);
                setRejectReason('');
                setConfirm(act);
              }}
            />
          ) : null}

          {activeSection === 'audit' ? (
            <AuditSection
              auditLogs={auditLogs}
              currentPage={auditPage}
              totalPages={auditTotalPages}
              totalItems={auditTotalItems}
              onChangePage={(nextPage) => void loadAudit(nextPage, auditActionFilter)}
              actionFilter={auditActionFilter}
              onChangeActionFilter={(nextAction) => {
                setAuditActionFilter(nextAction);
                void loadAudit(1, nextAction);
              }}
              onResetFilters={() => {
                setAuditActionFilter('');
                void loadAudit(1, '');
              }}
            />
          ) : null}
        </>
      )}

      {/* Confirmation Modal */}
      <Modal
        isOpen={confirm !== null}
        onClose={() => {
          setConfirm(null);
          setModalError(null);
          setRejectReason('');
        }}
        title="Konfirmasi Tindakan Tata Kelola ML"
        confirmText="Lanjutkan"
        confirmVariant={
          confirm &&
          [
            'rollback',
            'training-reject',
            'activation-reject',
            'candidate-reject',
            'version-deactivate',
            'dataset-reject',
          ].includes(confirm.type)
            ? 'danger'
            : 'primary'
        }
        isLoading={busy}
        onConfirm={handleConfirmAction}
        maxWidth="sm"
      >
        <div className="ml-ops-stack">
          <p className="db-modal-text">{confirm?.label}</p>
          {confirm && 'requiresReason' in confirm && confirm.requiresReason ? (
            <label className="ml-admin-modal-field">
              <span>Alasan untuk catatan audit (wajib)</span>
              <textarea
                value={rejectReason}
                onChange={(e) => {
                  setRejectReason(e.target.value);
                  if (modalError) setModalError(null);
                }}
                rows={3}
                placeholder="Tuliskan alasan keputusan tata kelola ini secara jelas"
                required
              />
            </label>
          ) : null}
          {modalError ? (
            <div role="alert" className="ml-ops-alert" data-tone="danger">
              <span>{modalError}</span>
            </div>
          ) : null}
        </div>
      </Modal>
    </div>
  );
}
