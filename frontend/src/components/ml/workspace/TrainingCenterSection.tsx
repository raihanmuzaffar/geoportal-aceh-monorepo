import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import {
  Activity,
  ArrowLeft,
  ArrowRight,
  CheckCircle2,
  ClipboardCheck,
  Play,
  RefreshCw,
  ShieldAlert,
  XCircle,
} from 'lucide-react';
import KMeansExperimentPanel from '../KMeansExperimentPanel';
import ModelEvaluationPanel from '../ModelEvaluationPanel';
import { useAuthStore } from '../../../store/authStore';
import { sanitizeErrorMessage } from '../../../utils/formatters';
import type {
  Dataset,
  EligibleDatasetOption,
  MlModel,
  MlSector,
  MlSummary,
  TargetReadinessEntry,
  TrainingCenterOverview,
  TrainingJob,
  TrainingRequest,
} from '../../../services/mlAdminService';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import {
  CANONICAL_SECTORS,
  CANONICAL_TARGETS,
  datasetQualityLabel,
  formatDateTime,
  formatDuration,
  getCanonicalTargetMeta,
  statusLabel,
  summarizeScalarMetrics,
  type SectorSlug,
  type WorkspaceSectionId,
} from './mlWorkspaceConstants';

type JobConfirm =
  | { type: 'training-approve'; id: number; label: string }
  | { type: 'training-reject'; id: number; label: string; requiresReason: true }
  | { type: 'training-cancel'; jobId: number; jobUuid: string; label: string }
  | { type: 'training-retry'; jobId: number; jobUuid: string; label: string };

type Props = {
  sectors: MlSector[];
  summary: MlSummary | null;
  trainingOverview: TrainingCenterOverview | null;
  eligibleDatasets: EligibleDatasetOption[];
  datasets: Dataset[];
  models: MlModel[];
  trainingRequests: TrainingRequest[];
  trainingJobs: TrainingJob[];
  busy: boolean;
  initialSector?: SectorSlug;
  initialTarget?: string;
  onCreateTraining: (
    datasetVersionId: number,
    reason: string,
    options: {
      target_slug: string;
      algorithm: string;
      parameters: Record<string, unknown>;
      auto_approve: boolean;
      idempotency_key: string;
    },
  ) => Promise<TrainingRequest | null>;
  onRefreshJob: (jobId: number) => Promise<TrainingJob | null>;
  onRecoverStaleJobs?: () => Promise<void>;
  onOpenConfirmation: (action: JobConfirm) => void;
  onNavigate: (section: WorkspaceSectionId, opts?: { sector?: SectorSlug; target?: string }) => void;
  onReportError: (msg: string) => void;
};

const WIZARD_STEPS = [
  { step: 1, title: 'Sektor & Target' },
  { step: 2, title: 'Pilih Dataset' },
  { step: 3, title: 'Kesiapan Data' },
  { step: 4, title: 'Konfigurasi' },
  { step: 5, title: 'Tinjauan Akhir' },
  { step: 6, title: 'Kirim Training' },
  { step: 7, title: 'Monitor Job' },
  { step: 8, title: 'Evaluasi' },
  { step: 9, title: 'Kandidat & Governance' },
] as const;

export default function TrainingCenterSection({
  sectors,
  summary,
  trainingOverview,
  eligibleDatasets,
  datasets,
  models,
  trainingRequests,
  trainingJobs,
  busy,
  initialSector,
  initialTarget,
  onCreateTraining,
  onRefreshJob,
  onRecoverStaleJobs,
  onOpenConfirmation,
  onNavigate,
  onReportError,
}: Props) {
  const currentUser = useAuthStore((s) => s.user);
  const [wizardStep, setWizardStep] = useState<number>(1);
  const [selectedSector, setSelectedSector] = useState<SectorSlug>(initialSector ?? 'kependudukan');
  const [selectedTarget, setSelectedTarget] = useState<string>(() => {
    if (initialTarget && CANONICAL_TARGETS.some((t) => t.slug === initialTarget)) {
      return initialTarget;
    }
    return 'population_cluster';
  });
  const [selectedAlgorithm, setSelectedAlgorithm] = useState<string>('K-Means');
  const [selectedVersionId, setSelectedVersionId] = useState<string>('');
  const [experimentReason, setExperimentReason] = useState<string>('');
  const [submitIdempotencyKey, setSubmitIdempotencyKey] = useState<string>(() =>
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
      ? `train-${crypto.randomUUID()}`
      : `train-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`,
  );

  // Supported backend hyperparameters (safe defaults)
  const [clusterK, setClusterK] = useState('3');
  const [kmeansInit, setKmeansInit] = useState<'k-means++' | 'random'>('k-means++');
  const [kmeansNInit, setKmeansNInit] = useState('50');
  const [kmeansMaxIter, setKmeansMaxIter] = useState('300');
  const [kmeansRandomState, setKmeansRandomState] = useState('42');
  const [kmeansEvaluateK, setKmeansEvaluateK] = useState(true);

  const [sarimaxOrder, setSarimaxOrder] = useState('1,1,1');
  const [sarimaxHorizon, setSarimaxHorizon] = useState('3');
  const [sarimaxTrend, setSarimaxTrend] = useState<'n' | 'c' | 't' | 'ct'>('c');
  const [sarimaxFrequency, setSarimaxFrequency] = useState<'YS' | 'AS' | 'YE' | 'Y' | 'A'>('YS');
  const [sarimaxValMethod, setSarimaxValMethod] = useState<'time_split' | 'walk_forward'>('time_split');
  const [sarimaxKodeWilayah, setSarimaxKodeWilayah] = useState('');
  const [sarimaxExog, setSarimaxExog] = useState('');

  const [eduTargetCol, setEduTargetCol] = useState('rasio_murid_guru');
  const [eduTaskMode, setEduTaskMode] = useState('auto');
  const [disasterTargetCol, setDisasterTargetCol] = useState('kategori_risiko');
  const [disasterSplitStrategy, setDisasterSplitStrategy] = useState('auto');
  const [rfEstimators, setRfEstimators] = useState('150');
  const [rfMaxDepth, setRfMaxDepth] = useState('10');
  const [rfMinSplit, setRfMinSplit] = useState('2');
  const [rfMinLeaf, setRfMinLeaf] = useState('1');
  const [rfRandomState, setRfRandomState] = useState('42');
  const [rfBalance, setRfBalance] = useState(true);

  // Submission & Monitor State
  const [submittedRequest, setSubmittedRequest] = useState<TrainingRequest | null>(null);
  const [activeMonitorJobId, setActiveMonitorJobId] = useState<number | null>(null);
  const [expandedLogJobId, setExpandedLogJobId] = useState<number | null>(null);
  const [jobStatusFilter, setJobStatusFilter] = useState('');

  // Sync if user navigates via deep link with initialSector/initialTarget
  useEffect(() => {
    if (initialSector) {
      setSelectedSector(initialSector);
      const sectorTargets = CANONICAL_TARGETS.filter((t) => t.sector === initialSector);
      if (initialTarget && sectorTargets.some((t) => t.slug === initialTarget)) {
        setSelectedTarget(initialTarget);
      } else if (sectorTargets[0]) {
        setSelectedTarget(sectorTargets[0].slug);
      }
      setSelectedVersionId('');
    }
  }, [initialSector, initialTarget]);

  const sectorTargets = useMemo(
    () => CANONICAL_TARGETS.filter((t) => t.sector === selectedSector),
    [selectedSector],
  );

  const activeTargetMeta = useMemo(
    () => sectorTargets.find((t) => t.slug === selectedTarget) ?? sectorTargets[0],
    [sectorTargets, selectedTarget],
  );

  const apiTargetObj = useMemo(() => {
    const sec = sectors.find((s) => s.slug === selectedSector);
    return sec?.targets?.find((t) => t.slug === activeTargetMeta?.slug) ?? null;
  }, [sectors, selectedSector, activeTargetMeta]);

  // Safely derive algorithm when target changes
  useEffect(() => {
    const slug = activeTargetMeta?.slug;
    if (!slug) return;
    if (slug !== selectedTarget) {
      setSelectedTarget(slug);
    }
    if (slug === 'education_indicator_rf') {
      const isClassifier =
        eduTaskMode === 'classification' ||
        (eduTaskMode === 'auto' &&
          (eduTargetCol === 'kategori_kondisi_pendidikan' || eduTargetCol === 'kategori_distribusi_sekolah'));
      setSelectedAlgorithm(isClassifier ? 'RandomForestClassifier' : 'RandomForestRegressor');
      return;
    }
    const algos = apiTargetObj?.algorithms ?? [];
    if (algos.length > 0) {
      setSelectedAlgorithm(algos[0]);
    } else if (slug === 'disaster_risk_classification') {
      setSelectedAlgorithm('RandomForestClassifier');
    } else if (slug === 'population_forecast') {
      setSelectedAlgorithm('SARIMAX');
    } else {
      setSelectedAlgorithm('K-Means');
    }
  }, [activeTargetMeta, selectedTarget, apiTargetObj, eduTaskMode, eduTargetCol]);

  const handleChangeSector = (nextSector: SectorSlug) => {
    setSelectedSector(nextSector);
    const firstTarget = CANONICAL_TARGETS.find((t) => t.sector === nextSector);
    setSelectedTarget(firstTarget ? firstTarget.slug : '');
    setSelectedVersionId('');
  };

  const handleChangeTarget = (nextTarget: string) => {
    setSelectedTarget(nextTarget);
    setSelectedVersionId('');
  };

  const targetReadiness: TargetReadinessEntry | null = useMemo(
    () =>
      trainingOverview?.catalog?.find((entry) => entry.target === activeTargetMeta?.slug) ??
      summary?.target_readiness?.find((entry) => entry.target === activeTargetMeta?.slug) ??
      null,
    [trainingOverview, summary, activeTargetMeta],
  );

  // Step 2: Compatible eligible vs incompatible datasets
  const { compatibleDatasets, incompatibleDatasets } = useMemo(() => {
    const eligibleMap = new Map<number, EligibleDatasetOption>();
    for (const opt of eligibleDatasets) {
      if (opt.sector === selectedSector && (!opt.target_slug || opt.target_slug === activeTargetMeta?.slug)) {
        eligibleMap.set(opt.id, opt);
      }
    }

    const compatible: Array<{
      id: number;
      title: string;
      versionNumber: number;
      checksum: string;
      rowCount: number | null;
      source: string;
      qualityLabel: string;
      qualityTone: 'success' | 'warning' | 'danger' | 'info' | 'neutral';
      status: string;
      datasetClassification: string;
      periodYear: number | null;
    }> = [];

    const incompatible: Array<{
      id: number;
      title: string;
      versionNumber: number;
      status: string;
      blockingReason: string;
    }> = [];

    const seenIds = new Set<number>();

    for (const ds of datasets) {
      if (ds.category !== selectedSector) continue;
      for (const ver of ds.versions ?? []) {
        const verTarget = ver.metadata?.target_slug ?? ds.metadata?.target_slug;
        const targetMatches = !verTarget || verTarget === activeTargetMeta?.slug;
        const hasPii = Boolean(ver.metadata?.data_quality_report?.pii_detection?.detected);
        const hasLeakage = Boolean(ver.metadata?.data_quality_report?.leakage_detection?.detected);
        const schemaCompat = ver.metadata?.data_quality_report?.schema_compatibility?.compatible;
        const isApproved = ver.status === 'approved' || ver.status === 'imported';
        const qual = datasetQualityLabel(ver.metadata?.data_quality_report?.overall_status, ver.status);
        const classification =
          ver.metadata?.provenance?.dataset_classification ??
          ver.metadata?.dataset_contract?.dataset_classification ??
          'INTERNAL_AGGREGATE';

        if (eligibleMap.has(ver.id) || (targetMatches && isApproved && !hasPii && schemaCompat !== false)) {
          seenIds.add(ver.id);
          compatible.push({
            id: ver.id,
            title: ds.title,
            versionNumber: ver.version_number,
            checksum: ver.checksum,
            rowCount: ver.row_count,
            source: ds.source || 'Sumber belum tercatat',
            qualityLabel: qual.label,
            qualityTone: qual.tone,
            status: ver.status,
            datasetClassification: classification,
            periodYear: ds.period_year,
          });
        } else {
          const reasons: string[] = [];
          if (!targetMatches) reasons.push(`Target dataset (${verTarget}) tidak cocok dengan ${activeTargetMeta?.slug}`);
          if (hasPii) reasons.push('Terdeteksi data pribadi (PII)');
          if (hasLeakage) reasons.push('Terdeteksi kolom kebocoran pasca-kejadian');
          if (schemaCompat === false) reasons.push('Kolom wajib belum sesuai skema target');
          if (!isApproved) reasons.push(`Status saat ini: ${statusLabel(ver.status)} (perlu validasi & persetujuan)`);
          incompatible.push({
            id: ver.id,
            title: ds.title,
            versionNumber: ver.version_number,
            status: ver.status,
            blockingReason: reasons.join('. ') || 'Belum memenuhi syarat training.',
          });
        }
      }
    }

    for (const opt of eligibleMap.values()) {
      if (!seenIds.has(opt.id)) {
        compatible.push({
          id: opt.id,
          title: opt.dataset_title,
          versionNumber: opt.version_number,
          checksum: opt.checksum,
          rowCount: opt.row_count,
          source: opt.source_organization || 'Sumber terverifikasi',
          qualityLabel: 'Valid dan disetujui',
          qualityTone: 'success',
          status: 'approved',
          datasetClassification: 'VERIFIED',
          periodYear: opt.period_year,
        });
      }
    }

    return { compatibleDatasets: compatible, incompatibleDatasets: incompatible };
  }, [eligibleDatasets, datasets, selectedSector, activeTargetMeta]);

  const selectedDatasetRecord = useMemo(
    () => compatibleDatasets.find((d) => String(d.id) === selectedVersionId) ?? null,
    [compatibleDatasets, selectedVersionId],
  );

  const selectedRawVersion = useMemo(() => {
    const idNum = Number(selectedVersionId);
    if (!idNum) return null;
    const allVersions = datasets.flatMap((ds) => (ds.versions ?? []).map((version) => ({ dataset: ds, version })));
    return allVersions.find((item) => item.version.id === idNum) ?? null;
  }, [datasets, selectedVersionId]);

  // Step 3: Backend-derived Data Readiness Checklist
  const readinessChecklist = useMemo(() => {
    const dqr = selectedRawVersion?.version.metadata?.data_quality_report ?? null;
    const minRows = targetReadiness?.training_readiness?.min_rows_required ?? 5;
    const actualRows = selectedDatasetRecord?.rowCount ?? dqr?.valid_rows ?? 0;

    return [
      {
        label: 'Kolom wajib & kompatibilitas skema target',
        passed: dqr ? Boolean(dqr.schema_compatibility?.compatible) : Boolean(selectedDatasetRecord),
        detail:
          dqr?.schema_compatibility?.missing_required_columns?.length
            ? `Kolom kurang: ${dqr.schema_compatibility.missing_required_columns.join(', ')}`
            : 'Seluruh kolom wajib terpenuhi.',
      },
      {
        label: 'Fitur numerik lengkap',
        passed: dqr
          ? (dqr.schema_compatibility?.complete_numeric_features?.length ?? 1) > 0
          : Boolean(selectedDatasetRecord),
        detail: dqr?.schema_compatibility?.complete_numeric_features?.length
          ? `Fitur tersedia: ${dqr.schema_compatibility.complete_numeric_features.join(', ')}`
          : 'Memerlukan indikator numerik lengkap tanpa kosong total.',
      },
      {
        label: 'Ketersediaan label target (untuk supervised)',
        passed: targetReadiness?.label_status?.required
          ? Boolean(targetReadiness.label_status.available)
          : true,
        detail: targetReadiness?.label_status?.required
          ? targetReadiness.label_status.available
            ? `Label ${targetReadiness.label_status.column} tersedia (${targetReadiness.label_status.verified_label_rows} baris).`
            : 'Kolom label historis wajib belum tersedia.'
          : 'Target unsupervised clustering tidak memerlukan label kelas.',
      },
      {
        label: `Jumlah observasi minimum (${minRows} baris)`,
        passed: actualRows >= minRows,
        detail: `${actualRows} baris tercatat pada versi dataset terpilih.`,
      },
      ...(activeTargetMeta?.slug === 'population_forecast'
        ? [
            {
              label: 'Kontinuitas deret waktu tahunan',
              passed: !dqr?.period_gaps?.length,
              detail: dqr?.period_gaps?.length
                ? `Ditemukan celah periode pada ${dqr.period_gaps.length} wilayah.`
                : 'Urutan tahun deret waktu valid.',
            },
          ]
        : []),
      {
        label: 'Cakupan geografis wilayah Aceh',
        passed: (dqr?.region_code_summary?.unique_canonical_regions ?? 1) > 0,
        detail: dqr?.region_code_summary?.unique_canonical_regions
          ? `${dqr.region_code_summary.unique_canonical_regions} wilayah terpetakan (${dqr.region_code_summary.scheme_detected ?? 'BPS'}).`
          : 'Cakupan wilayah akan diverifikasi saat training.',
      },
      {
        label: 'Pemeriksaan bebas PII & kebocoran data (leakage)',
        passed: !dqr?.pii_detection?.detected && !dqr?.leakage_detection?.detected,
        detail: dqr?.pii_detection?.detected
          ? `Terdeteksi PII: ${dqr.pii_detection.flagged_columns.join(', ')}`
          : dqr?.leakage_detection?.detected
            ? `Terdeteksi leakage: ${dqr.leakage_detection.flagged_columns.join(', ')}`
            : 'Tidak ada kolom PII maupun kebocoran pasca-kejadian.',
      },
      {
        label: 'Kelengkapan provenance & persetujuan dataset',
        passed: selectedDatasetRecord?.status === 'approved' || selectedDatasetRecord?.status === 'imported',
        detail: `Sumber: ${selectedDatasetRecord?.source ?? 'Belum tercatat'} (${selectedDatasetRecord?.datasetClassification ?? '-'}).`,
      },
    ];
  }, [selectedRawVersion, selectedDatasetRecord, targetReadiness, activeTargetMeta]);

  // Step 4: Supported Training Parameters Builder
  const buildParameters = useCallback((): { valid: boolean; params: Record<string, unknown>; error?: string } => {
    const slug = activeTargetMeta?.slug;
    if (slug === 'population_cluster' || slug === 'agriculture_region_cluster' || slug === 'health_region_cluster') {
      const k = Number(clusterK);
      const nInit = Number(kmeansNInit);
      const maxIter = Number(kmeansMaxIter);
      const seed = Number(kmeansRandomState);
      if (!Number.isInteger(k) || k < 2 || k > 6) {
        return { valid: false, params: {}, error: 'Jumlah cluster harus bilangan bulat antara 2 sampai 6.' };
      }
      if (!Number.isInteger(nInit) || nInit < 10 || nInit > 100) {
        return { valid: false, params: {}, error: 'Nilai n_init harus antara 10 sampai 100.' };
      }
      if (!Number.isInteger(maxIter) || maxIter < 100 || maxIter > 1000) {
        return { valid: false, params: {}, error: 'Nilai max_iter harus antara 100 sampai 1000.' };
      }
      if (!Number.isInteger(seed) || seed < 0 || seed > 999999) {
        return { valid: false, params: {}, error: 'Random seed harus antara 0 sampai 999999.' };
      }
      return {
        valid: true,
        params: {
          n_clusters: k,
          init: kmeansInit,
          n_init: nInit,
          max_iter: maxIter,
          random_state: seed,
          use_standard_scaler: true,
          evaluate_k_candidates: kmeansEvaluateK,
        },
      };
    }

    if (slug === 'population_forecast') {
      const orderParts = sarimaxOrder.split(',').map((s) => Number(s.trim()));
      if (orderParts.length !== 3 || orderParts.some((n) => !Number.isInteger(n) || n < 0 || n > 3)) {
        return { valid: false, params: {}, error: 'Order SARIMAX harus 3 bilangan bulat 0..3, contoh 1,1,1.' };
      }
      const horizon = Number(sarimaxHorizon);
      if (!Number.isInteger(horizon) || horizon < 1 || horizon > 10) {
        return { valid: false, params: {}, error: 'Horizon proyeksi harus antara 1 sampai 10 tahun.' };
      }
      const exog = sarimaxExog.split(',').map((s) => s.trim()).filter(Boolean);
      return {
        valid: true,
        params: {
          order: orderParts,
          seasonal_order: [0, 0, 0, 0],
          forecast_horizon: horizon,
          trend: sarimaxTrend,
          frequency: sarimaxFrequency,
          validation_method: sarimaxValMethod,
          ...(exog.length > 0 ? { exog_columns: exog } : {}),
          ...(sarimaxKodeWilayah.trim() ? { kode_wilayah: sarimaxKodeWilayah.trim() } : {}),
        },
      };
    }

    if (slug === 'education_indicator_rf' || slug === 'disaster_risk_classification') {
      const nEst = Number(rfEstimators);
      const maxD = rfMaxDepth.trim() === '' ? null : Number(rfMaxDepth);
      const minSplit = Number(rfMinSplit);
      const minLeaf = Number(rfMinLeaf);
      const seed = Number(rfRandomState);
      if (!Number.isInteger(nEst) || nEst < 10 || nEst > 500) {
        return { valid: false, params: {}, error: 'Jumlah pohon (n_estimators) harus antara 10 sampai 500.' };
      }
      if (maxD !== null && (!Number.isInteger(maxD) || maxD < 2 || maxD > 30)) {
        return { valid: false, params: {}, error: 'Kedalaman maksimum (max_depth) harus 2..30 atau dikosongkan.' };
      }
      if (!Number.isInteger(minSplit) || minSplit < 2 || minSplit > 20) {
        return { valid: false, params: {}, error: 'Minimum sampel pemecahan harus 2..20.' };
      }
      if (!Number.isInteger(minLeaf) || minLeaf < 1 || minLeaf > 20) {
        return { valid: false, params: {}, error: 'Minimum sampel daun harus 1..20.' };
      }

      if (slug === 'education_indicator_rf') {
        return {
          valid: true,
          params: {
            target_column: eduTargetCol,
            task_mode: eduTaskMode,
            n_estimators: nEst,
            max_depth: maxD,
            min_samples_split: minSplit,
            min_samples_leaf: minLeaf,
            random_state: Number.isInteger(seed) && seed >= 0 ? seed : 42,
            balance_classes: rfBalance,
            exclude_derived_leakage: true,
          },
        };
      }

      return {
        valid: true,
        params: {
          target_column: disasterTargetCol,
          n_estimators: nEst,
          max_depth: maxD,
          min_samples_split: minSplit,
          min_samples_leaf: minLeaf,
          random_state: Number.isInteger(seed) && seed >= 0 ? seed : 42,
          balance_classes: rfBalance,
          exclude_post_event_leakage: true,
          split_strategy: disasterSplitStrategy,
        },
      };
    }

    return { valid: true, params: {} };
  }, [
    activeTargetMeta,
    clusterK,
    kmeansInit,
    kmeansNInit,
    kmeansMaxIter,
    kmeansRandomState,
    kmeansEvaluateK,
    sarimaxOrder,
    sarimaxHorizon,
    sarimaxTrend,
    sarimaxFrequency,
    sarimaxValMethod,
    sarimaxKodeWilayah,
    sarimaxExog,
    eduTargetCol,
    eduTaskMode,
    disasterTargetCol,
    disasterSplitStrategy,
    rfEstimators,
    rfMaxDepth,
    rfMinSplit,
    rfMinLeaf,
    rfRandomState,
    rfBalance,
  ]);

  const paramCheck = useMemo(() => buildParameters(), [buildParameters]);
  const paramSignature = useMemo(
    () => `${selectedVersionId}|${selectedTarget}|${selectedAlgorithm}|${experimentReason}|${JSON.stringify(paramCheck.params)}`,
    [selectedVersionId, selectedTarget, selectedAlgorithm, experimentReason, paramCheck.params],
  );
  useEffect(() => {
    setSubmitIdempotencyKey(
      typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? `train-${crypto.randomUUID()}`
        : `train-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`,
    );
  }, [paramSignature]);
  const allMandatoryReady = useMemo(
    () => Boolean(selectedDatasetRecord) && readinessChecklist.every((chk) => chk.passed),
    [selectedDatasetRecord, readinessChecklist],
  );
  const isSelectedFixture =
    selectedDatasetRecord?.datasetClassification === 'TEST_FIXTURE' ||
    selectedDatasetRecord?.datasetClassification === 'SIMULATED';

  const canReachStep = useCallback(
    (step: number) => {
      if (step <= 2 || step >= 7) return true;
      if (step === 3) return Boolean(selectedDatasetRecord);
      if (step === 4) return allMandatoryReady;
      if (step === 5 || step === 6) return allMandatoryReady && paramCheck.valid;
      return true;
    },
    [selectedDatasetRecord, allMandatoryReady, paramCheck.valid],
  );

  async function handleSubmitWizardTraining(event: FormEvent) {
    event.preventDefault();
    if (busy) return;
    const versionIdNum = Number(selectedVersionId);
    if (!Number.isInteger(versionIdNum) || versionIdNum <= 0) {
      onReportError('Pilih versi dataset yang valid dan disetujui terlebih dahulu.');
      return;
    }
    if (!allMandatoryReady) {
      onReportError('Daftar periksa kesiapan data pada Langkah 3 belum seluruhnya terpenuhi.');
      return;
    }
    if (!paramCheck.valid) {
      onReportError(paramCheck.error || 'Konfigurasi pelatihan tidak valid.');
      return;
    }
    if (!activeTargetMeta) return;

    const autoApprove = !trainingOverview?.enforce_maker_checker;
    const created = await onCreateTraining(versionIdNum, experimentReason, {
      target_slug: activeTargetMeta.slug,
      algorithm: selectedAlgorithm,
      parameters: paramCheck.params,
      auto_approve: autoApprove,
      idempotency_key: submitIdempotencyKey,
    });

    if (created) {
      setSubmittedRequest(created);
      const firstJob = created.jobs?.[0];
      if (firstJob) setActiveMonitorJobId(firstJob.id);
      setSubmitIdempotencyKey(
        typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
          ? `train-${crypto.randomUUID()}`
          : `train-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`,
      );
      setWizardStep(7);
    }
  }

  const monitoredJob = useMemo(() => {
    if (activeMonitorJobId) {
      return trainingJobs.find((j) => j.id === activeMonitorJobId) ?? trainingJobs[0] ?? null;
    }
    return trainingJobs[0] ?? null;
  }, [trainingJobs, activeMonitorJobId]);

  const candidateVersion = useMemo(() => {
    const candidateId = monitoredJob?.candidate_model_version_id;
    if (!candidateId) return null;
    const allVersions = models.flatMap((model) => model.versions.map((version) => ({ model, version })));
    return allVersions.find((item) => item.version.id === candidateId) ?? null;
  }, [models, monitoredJob]);

  const filteredJobs = useMemo(
    () =>
      trainingJobs.filter((j) => {
        if (!jobStatusFilter) return true;
        return j.status === jobStatusFilter;
      }),
    [trainingJobs, jobStatusFilter],
  );

  return (
    <div className="ml-ops-stack">
      {/* Top Bar: Stepper & Quick Jump to Monitor */}
      <section className="ml-ops-panel" aria-label="Navigasi wizard training">
        <div className="ml-ops-panel-head">
          <div>
            <h2 className="ml-ops-panel-title">Wizard Pelatihan Model Terpandu</h2>
            <p className="ml-ops-panel-sub">
              Ikuti langkah 1 hingga 9 untuk melatih kandidat model baru secara aman, atau lompat ke Langkah 7 untuk memantau antrean job berjalan.
            </p>
          </div>
          <div className="ml-ops-inline-actions">
            <button
              type="button"
              className="ml-ops-btn ml-ops-btn-secondary"
              onClick={() => setWizardStep(7)}
            >
              <Activity aria-hidden="true" />
              <span>Pantau Job ({trainingJobs.length})</span>
            </button>
          </div>
        </div>

        <div className="ml-ops-panel-body">
          <ol className="ml-ops-wizard-steps" aria-label="Tahapan wizard training">
            {WIZARD_STEPS.map((st) => {
              const current = wizardStep === st.step;
              const completed = wizardStep > st.step;
              const reachable = canReachStep(st.step);
              return (
                <li key={st.step}>
                  <button
                    type="button"
                    className="ml-ops-wizard-step-btn"
                    data-current={current ? 'true' : undefined}
                    data-done={completed ? 'true' : undefined}
                    aria-current={current ? 'step' : undefined}
                    disabled={!reachable}
                    title={reachable ? st.title : 'Lengkapi prasyarat pada langkah sebelumnya terlebih dahulu.'}
                    onClick={() => {
                      if (reachable) setWizardStep(st.step);
                    }}
                  >
                    <span className="ml-ops-wizard-num">{st.step}</span>
                    <span className="ml-ops-wizard-label">{st.title}</span>
                  </button>
                </li>
              );
            })}
          </ol>
        </div>
      </section>

      {/* STEP 1: Select Sector and Canonical Target */}
      {wizardStep === 1 ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-1">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-1" className="ml-ops-panel-title">
                Langkah 1: Pilih Sektor & Target Kanonik
              </h3>
              <p className="ml-ops-panel-sub">
                Hanya enam target kanonik resmi yang dapat dilatih. Target lama yang sudah dihentikan tidak ditampilkan.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body ml-ops-stack">
            <div className="ml-admin-form">
              <label>
                Sektor Geoportal
                <select
                  value={selectedSector}
                  onChange={(e) => handleChangeSector(e.target.value as SectorSlug)}
                >
                  {CANONICAL_SECTORS.map((sec) => (
                    <option key={sec.slug} value={sec.slug}>{sec.name}</option>
                  ))}
                </select>
              </label>

              <label>
                Target Model Kanonik
                <select
                  value={activeTargetMeta?.slug ?? ''}
                  onChange={(e) => handleChangeTarget(e.target.value)}
                >
                  {sectorTargets.map((tgt) => (
                    <option key={tgt.slug} value={tgt.slug}>
                      {tgt.name} ({tgt.algorithm})
                    </option>
                  ))}
                </select>
              </label>
            </div>

            {activeTargetMeta ? (
              <div className="ml-ops-callout ml-ops-stack-sm">
                <div className="ml-ops-inline-icon-text">
                  <strong>{activeTargetMeta.name}</strong>
                  <StatusBadge status={targetReadiness?.eligibility_status ?? 'NO_DATA'} />
                </div>
                <p><strong>Algoritma:</strong> {activeTargetMeta.algorithm}</p>
                <p><strong>Tujuan analitik:</strong> {activeTargetMeta.purpose}</p>
                <p><strong>Persyaratan data:</strong> {activeTargetMeta.requirementsSummary}</p>
                {targetReadiness?.reasons?.length ? (
                  <p className="ml-ops-muted">
                    <strong>Status kesiapan saat ini:</strong> {targetReadiness.reasons.join(' ')}
                  </p>
                ) : null}
              </div>
            ) : null}

            <div className="ml-ops-step-nav">
              <span />
              <button type="button" className="ml-ops-btn ml-ops-btn-primary" onClick={() => setWizardStep(2)}>
                <span>Lanjut ke Langkah 2: Pilih Dataset</span>
                <ArrowRight aria-hidden="true" />
              </button>
            </div>
          </div>
        </section>
      ) : null}

      {/* STEP 2: Select Compatible Dataset */}
      {wizardStep === 2 ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-2">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-2" className="ml-ops-panel-title">
                Langkah 2: Pilih Dataset yang Kompatibel ({activeTargetMeta?.name})
              </h3>
              <p className="ml-ops-panel-sub">
                Hanya dataset yang valid, bebas PII, cocok dengan target, dan sudah disetujui yang dapat dipilih.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body ml-ops-stack">
            {compatibleDatasets.length === 0 ? (
              <WorkspaceEmptyState
                title="Belum ada dataset yang memenuhi syarat untuk target ini"
                description="Unggah dataset, jalankan validasi skema, dan lakukan persetujuan dataset terlebih dahulu di halaman Datasets."
                action={
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-primary"
                    onClick={() => onNavigate('datasets', { sector: selectedSector, target: activeTargetMeta?.slug })}
                  >
                    Buka Halaman Datasets
                  </button>
                }
              />
            ) : (
              <div className="ml-ops-list" role="radiogroup" aria-label="Pilih versi dataset untuk training">
                {compatibleDatasets.map((ds) => {
                  const chosen = String(ds.id) === selectedVersionId;
                  const isFixture =
                    ds.datasetClassification === 'TEST_FIXTURE' || ds.datasetClassification === 'SIMULATED';
                  return (
                    <button
                      key={ds.id}
                      type="button"
                      role="radio"
                      aria-checked={chosen}
                      className="ml-ops-list-item"
                      data-selected={chosen ? 'true' : undefined}
                      onClick={() => setSelectedVersionId(String(ds.id))}
                    >
                      <div>
                        <h4 className="ml-ops-list-title">{ds.title} (Versi {ds.versionNumber})</h4>
                        <p className="ml-ops-list-meta">
                          Sumber: {ds.source} ({ds.datasetClassification}) - {ds.rowCount ?? 0} baris - Periode {ds.periodYear ?? '-'}
                        </p>
                        <p className="ml-ops-list-sub ml-admin-code">SHA-256: {ds.checksum.slice(0, 16)}...</p>
                      </div>
                      <div className="ml-ops-inline-badges">
                        {isFixture ? (
                          <StatusBadge
                            status={ds.datasetClassification}
                            customLabel={ds.datasetClassification === 'TEST_FIXTURE' ? 'Fixture Uji' : 'Simulasi'}
                            toneOverride="warning"
                            showCode={false}
                          />
                        ) : null}
                        <StatusBadge status={ds.status} customLabel={ds.qualityLabel} toneOverride={ds.qualityTone} />
                      </div>
                    </button>
                  );
                })}
              </div>
            )}

            {incompatibleDatasets.length > 0 ? (
              <details className="ml-ops-details">
                <summary>
                  Dataset sektor {selectedSector} yang belum memenuhi syarat ({incompatibleDatasets.length})
                </summary>
                <div className="ml-ops-details-body ml-ops-list">
                  {incompatibleDatasets.map((inc) => (
                    <div key={inc.id} className="ml-ops-disabled-item">
                      <div>
                        <strong>{inc.title} (Versi {inc.versionNumber})</strong>
                        <p className="ml-ops-muted">Alasan terblokir: {inc.blockingReason}</p>
                      </div>
                      <StatusBadge status={inc.status} />
                    </div>
                  ))}
                </div>
              </details>
            ) : null}

            <div className="ml-ops-step-nav">
              <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setWizardStep(1)}>
                <ArrowLeft aria-hidden="true" />
                <span>Kembali</span>
              </button>
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-primary"
                disabled={!selectedDatasetRecord}
                onClick={() => setWizardStep(3)}
              >
                <span>Lanjut ke Langkah 3: Kesiapan Data</span>
                <ArrowRight aria-hidden="true" />
              </button>
            </div>
          </div>
        </section>
      ) : null}

      {/* STEP 3: Data Readiness Checklist */}
      {wizardStep === 3 ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-3">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-3" className="ml-ops-panel-title">
                Langkah 3: Pemeriksaan Kesiapan Data Pra-Training
              </h3>
              <p className="ml-ops-panel-sub">
                Daftar periksa ini diturunkan dari hasil validasi dan metadata dataset terpilih di backend.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body ml-ops-stack">
            {!selectedDatasetRecord ? (
              <WorkspaceEmptyState
                title="Pilih dataset pada Langkah 2 terlebih dahulu"
                description="Checklist kesiapan data ditampilkan berdasarkan versi dataset yang dipilih."
              />
            ) : (
              <ul className="ml-ops-checklist">
                {readinessChecklist.map((chk) => (
                  <li key={chk.label} className="ml-ops-check-item" data-passed={chk.passed ? 'true' : 'false'}>
                    {chk.passed ? (
                      <CheckCircle2 aria-hidden="true" className="ml-ops-check-icon-ok" />
                    ) : (
                      <XCircle aria-hidden="true" className="ml-ops-check-icon-bad" />
                    )}
                    <div>
                      <strong>{chk.label}</strong>
                      <p className="ml-ops-muted">{chk.detail}</p>
                    </div>
                  </li>
                ))}
              </ul>
            )}

            {selectedDatasetRecord && !allMandatoryReady ? (
              <div role="alert" className="ml-ops-alert" data-tone="warning">
                <ShieldAlert aria-hidden="true" />
                <span>
                  Satu atau lebih persyaratan data belum terpenuhi. Lengkapi validasi dataset di halaman Datasets sebelum melanjutkan konfigurasi training.
                </span>
              </div>
            ) : null}

            <div className="ml-ops-step-nav">
              <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setWizardStep(2)}>
                <ArrowLeft aria-hidden="true" />
                <span>Kembali</span>
              </button>
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-primary"
                disabled={!allMandatoryReady}
                onClick={() => setWizardStep(4)}
              >
                <span>Lanjut ke Langkah 4: Konfigurasi</span>
                <ArrowRight aria-hidden="true" />
              </button>
            </div>
          </div>
        </section>
      ) : null}

      {/* STEP 4: Training Configuration */}
      {wizardStep === 4 ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-4">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-4" className="ml-ops-panel-title">
                Langkah 4: Konfigurasi Parameter Pelatihan ({activeTargetMeta?.algorithm})
              </h3>
              <p className="ml-ops-panel-sub">
                Pengaturan standar telah disediakan untuk penggunaan aman. Parameter lanjutan tersedia di bagian perluasan.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body ml-ops-stack">
            {(activeTargetMeta?.slug === 'population_cluster' ||
              activeTargetMeta?.slug === 'agriculture_region_cluster' ||
              activeTargetMeta?.slug === 'health_region_cluster') ? (
              <div className="ml-ops-stack">
                <div className="ml-admin-form">
                  <label>
                    Jumlah kelompok wilayah (Cluster K: 2 hingga 6)
                    <input type="number" min="2" max="6" value={clusterK} onChange={(e) => setClusterK(e.target.value)} />
                  </label>
                  <label>
                    Bandingkan kandidat K = 2..6
                    <select value={kmeansEvaluateK ? 'true' : 'false'} onChange={(e) => setKmeansEvaluateK(e.target.value === 'true')}>
                      <option value="true">Aktif (disarankan untuk evaluasi)</option>
                      <option value="false">Hanya K terpilih</option>
                    </select>
                  </label>
                </div>
                <details className="ml-ops-details">
                  <summary>Konfigurasi Lanjutan K-Means (Inisialisasi, Iterasi, Seed)</summary>
                  <div className="ml-ops-details-body ml-admin-form">
                    <label>
                      Metode inisialisasi centroid
                      <select value={kmeansInit} onChange={(e) => setKmeansInit(e.target.value as 'k-means++' | 'random')}>
                        <option value="k-means++">k-means++ (bawaan)</option>
                        <option value="random">random</option>
                      </select>
                    </label>
                    <label>
                      Jumlah inisialisasi (n_init: 10..100)
                      <input type="number" min="10" max="100" value={kmeansNInit} onChange={(e) => setKmeansNInit(e.target.value)} />
                    </label>
                    <label>
                      Maksimum iterasi (100..1000)
                      <input type="number" min="100" max="1000" value={kmeansMaxIter} onChange={(e) => setKmeansMaxIter(e.target.value)} />
                    </label>
                    <label>
                      Random seed
                      <input type="number" min="0" max="999999" value={kmeansRandomState} onChange={(e) => setKmeansRandomState(e.target.value)} />
                    </label>
                  </div>
                </details>
              </div>
            ) : null}

            {activeTargetMeta?.slug === 'population_forecast' ? (
              <div className="ml-ops-stack">
                <div className="ml-admin-form">
                  <label>
                    Horizon proyeksi (tahun ke depan: 1..10)
                    <input type="number" min="1" max="10" value={sarimaxHorizon} onChange={(e) => setSarimaxHorizon(e.target.value)} />
                  </label>
                  <label>
                    Metode validasi historis
                    <select value={sarimaxValMethod} onChange={(e) => setSarimaxValMethod(e.target.value as 'time_split' | 'walk_forward')}>
                      <option value="time_split">Pemisahan waktu historis (time_split)</option>
                      <option value="walk_forward">Rolling backtest (walk_forward)</option>
                    </select>
                  </label>
                </div>
                <details className="ml-ops-details">
                  <summary>Konfigurasi Lanjutan SARIMAX (Order, Trend, Frekuensi, Eksogen)</summary>
                  <div className="ml-ops-details-body ml-admin-form">
                    <label>
                      Order (p,d,q)
                      <input value={sarimaxOrder} onChange={(e) => setSarimaxOrder(e.target.value)} placeholder="1,1,1" />
                    </label>
                    <label>
                      Komponen trend
                      <select value={sarimaxTrend} onChange={(e) => setSarimaxTrend(e.target.value as 'n' | 'c' | 't' | 'ct')}>
                        <option value="c">c (konstan)</option>
                        <option value="t">t (linear)</option>
                        <option value="ct">ct (konstan + linear)</option>
                        <option value="n">n (tanpa trend)</option>
                      </select>
                    </label>
                    <label>
                      Frekuensi data
                      <select value={sarimaxFrequency} onChange={(e) => setSarimaxFrequency(e.target.value as 'YS' | 'AS' | 'YE' | 'Y' | 'A')}>
                        <option value="YS">YS (Tahunan awal tahun)</option>
                        <option value="YE">YE (Tahunan akhir tahun)</option>
                        <option value="AS">AS (Annual start)</option>
                        <option value="Y">Y (Tahunan pandas)</option>
                        <option value="A">A (Annual legacy)</option>
                      </select>
                    </label>
                    <label>
                      Filter kode wilayah (opsional 4 digit)
                      <input value={sarimaxKodeWilayah} onChange={(e) => setSarimaxKodeWilayah(e.target.value)} placeholder="Semua wilayah jika kosong" />
                    </label>
                    <label className="ml-admin-form-wide">
                      Kolom eksogen (opsional, pisah koma)
                      <input value={sarimaxExog} onChange={(e) => setSarimaxExog(e.target.value)} placeholder="jumlah_kelahiran,jumlah_kematian" />
                    </label>
                  </div>
                </details>
              </div>
            ) : null}

            {(activeTargetMeta?.slug === 'education_indicator_rf' ||
              activeTargetMeta?.slug === 'disaster_risk_classification') ? (
              <div className="ml-ops-stack">
                <div className="ml-admin-form">
                  {activeTargetMeta.slug === 'education_indicator_rf' ? (
                    <>
                      <label>
                        Indikator target pendidikan
                        <select value={eduTargetCol} onChange={(e) => setEduTargetCol(e.target.value)}>
                          <option value="rasio_murid_guru">rasio_murid_guru (Regresi)</option>
                          <option value="rata_rata_lama_sekolah">rata_rata_lama_sekolah (Regresi)</option>
                          <option value="kategori_kondisi_pendidikan">kategori_kondisi_pendidikan (Klasifikasi)</option>
                          <option value="kategori_distribusi_sekolah">kategori_distribusi_sekolah (Klasifikasi)</option>
                        </select>
                      </label>
                      <label>
                        Mode Random Forest
                        <select value={eduTaskMode} onChange={(e) => setEduTaskMode(e.target.value)}>
                          <option value="auto">Otomatis sesuai tipe target</option>
                          <option value="regression">Regresi (RandomForestRegressor)</option>
                          <option value="classification">Klasifikasi (RandomForestClassifier)</option>
                        </select>
                      </label>
                    </>
                  ) : (
                    <>
                      <label>
                        Kolom label risiko historis
                        <select value={disasterTargetCol} onChange={(e) => setDisasterTargetCol(e.target.value)}>
                          <option value="kategori_risiko">kategori_risiko</option>
                          <option value="tingkat_risiko">tingkat_risiko</option>
                          <option value="risk_level">risk_level</option>
                        </select>
                      </label>
                      <label>
                        Strategi validasi split
                        <select value={disasterSplitStrategy} onChange={(e) => setDisasterSplitStrategy(e.target.value)}>
                          <option value="auto">Otomatis (Group wilayah / Stratified)</option>
                          <option value="stratified">Stratified split</option>
                          <option value="region">Region group split</option>
                        </select>
                      </label>
                    </>
                  )}
                </div>

                <details className="ml-ops-details">
                  <summary>Konfigurasi Lanjutan Random Forest (Pohon, Kedalaman, Penyeimbangan Kelas)</summary>
                  <div className="ml-ops-details-body ml-admin-form">
                    <label>
                      Jumlah pohon (n_estimators: 10..500)
                      <input type="number" min="10" max="500" value={rfEstimators} onChange={(e) => setRfEstimators(e.target.value)} />
                    </label>
                    <label>
                      Kedalaman maksimum (2..30 atau kosong)
                      <input type="number" min="2" max="30" value={rfMaxDepth} onChange={(e) => setRfMaxDepth(e.target.value)} />
                    </label>
                    <label>
                      min_samples_split (2..20)
                      <input type="number" min="2" max="20" value={rfMinSplit} onChange={(e) => setRfMinSplit(e.target.value)} />
                    </label>
                    <label>
                      min_samples_leaf (1..20)
                      <input type="number" min="1" max="20" value={rfMinLeaf} onChange={(e) => setRfMinLeaf(e.target.value)} />
                    </label>
                    <label>
                      Random seed
                      <input type="number" min="0" max="999999" value={rfRandomState} onChange={(e) => setRfRandomState(e.target.value)} />
                    </label>
                    <label>
                      Penyeimbangan kelas (Klasifikasi)
                      <select value={rfBalance ? 'true' : 'false'} onChange={(e) => setRfBalance(e.target.value === 'true')}>
                        <option value="true">Aktif (balanced)</option>
                        <option value="false">Standar</option>
                      </select>
                    </label>
                  </div>
                </details>
              </div>
            ) : null}

            <label className="ml-ops-field">
              <span>Catatan atau alasan eksperimen pelatihan</span>
              <textarea
                rows={2}
                value={experimentReason}
                onChange={(e) => setExperimentReason(e.target.value)}
                placeholder="Contoh: Pelatihan model awal menggunakan data terverifikasi tahun 2024"
              />
            </label>

            {!paramCheck.valid ? (
              <div role="alert" className="ml-ops-alert" data-tone="danger">
                <span>{paramCheck.error}</span>
              </div>
            ) : null}

            <div className="ml-ops-step-nav">
              <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setWizardStep(3)}>
                <ArrowLeft aria-hidden="true" />
                <span>Kembali</span>
              </button>
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-primary"
                disabled={!paramCheck.valid}
                onClick={() => setWizardStep(5)}
              >
                <span>Lanjut ke Langkah 5: Tinjauan Akhir</span>
                <ArrowRight aria-hidden="true" />
              </button>
            </div>
          </div>
        </section>
      ) : null}

      {/* STEP 5 & 6: Final Review and Submit */}
      {(wizardStep === 5 || wizardStep === 6) ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-5">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-5" className="ml-ops-panel-title">
                {wizardStep === 5 ? 'Langkah 5: Tinjauan Akhir Sebelum Pengiriman' : 'Langkah 6: Kirim Permintaan Training'}
              </h3>
              <p className="ml-ops-panel-sub">
                Pastikan seluruh informasi sudah benar sebelum mengirim tugas ke antrean pelatihan backend.
              </p>
            </div>
          </div>
          <form className="ml-ops-panel-body ml-ops-stack" onSubmit={(e) => void handleSubmitWizardTraining(e)}>
            <dl className="ml-admin-metadata">
              <div><dt>Sektor</dt><dd>{selectedSector}</dd></div>
              <div><dt>Target Kanonik</dt><dd>{activeTargetMeta?.name} ({activeTargetMeta?.slug})</dd></div>
              <div><dt>Algoritma</dt><dd>{selectedAlgorithm}</dd></div>
              <div>
                <dt>Dataset & Versi</dt>
                <dd>
                  {selectedDatasetRecord
                    ? `${selectedDatasetRecord.title} (v${selectedDatasetRecord.versionNumber})`
                    : 'Belum dipilih'}
                </dd>
              </div>
              <div><dt>Provenance Data</dt><dd>{selectedDatasetRecord?.source ?? '-'} ({selectedDatasetRecord?.datasetClassification ?? '-'})</dd></div>
              <div><dt>Catatan Eksperimen</dt><dd>{experimentReason.trim() || 'Tidak ada catatan'}</dd></div>
            </dl>

            <div className="ml-ops-callout" data-tone="info">
              <p>
                <strong>Alur tata kelola yang diharapkan:</strong> Proses pelatihan ini akan menghasilkan{' '}
                <strong>kandidat model (candidate)</strong>, bukan model aktif otomatis. Setelah training selesai, kandidat harus melewati{' '}
                <strong>Evaluasi 14 Poin</strong> dan <strong>Persetujuan Maker-Checker</strong> sebelum diaktifkan.
              </p>
            </div>

            {isSelectedFixture ? (
              <div role="alert" className="ml-ops-alert" data-tone="warning">
                <ShieldAlert aria-hidden="true" />
                <span>
                  Dataset ini bertipe {selectedDatasetRecord?.datasetClassification}. Model hasil pelatihan hanya berlaku sebagai kandidat uji dan tidak dapat diaktifkan sebagai model produksi resmi.
                </span>
              </div>
            ) : null}

            <details className="ml-ops-details">
              <summary>Ringkasan Teknis Parameter Konfigurasi</summary>
              <div className="ml-ops-details-body">
                <pre className="ml-ops-pre">{JSON.stringify(paramCheck.params, null, 2)}</pre>
              </div>
            </details>

            {wizardStep === 5 ? (
              <div className="ml-ops-step-nav">
                <button
                  type="button"
                  className="ml-ops-btn ml-ops-btn-secondary"
                  onClick={() => setWizardStep(4)}
                >
                  <ArrowLeft aria-hidden="true" />
                  <span>Ubah Konfigurasi</span>
                </button>
                <button
                  type="button"
                  className="ml-ops-btn ml-ops-btn-primary"
                  disabled={!selectedDatasetRecord || !allMandatoryReady || !paramCheck.valid}
                  onClick={() => setWizardStep(6)}
                >
                  <span>Lanjut ke Langkah 6: Kirim Training</span>
                  <ArrowRight aria-hidden="true" />
                </button>
              </div>
            ) : (
              <div className="ml-ops-step-nav">
                <button
                  type="button"
                  className="ml-ops-btn ml-ops-btn-secondary"
                  disabled={busy}
                  onClick={() => setWizardStep(5)}
                >
                  <ArrowLeft aria-hidden="true" />
                  <span>Kembali ke Tinjauan</span>
                </button>
                <button
                  type="submit"
                  className="ml-ops-btn ml-ops-btn-primary"
                  disabled={busy || !selectedDatasetRecord || !allMandatoryReady || !paramCheck.valid}
                >
                  <Play aria-hidden="true" />
                  <span>{busy ? 'Mengirim permintaan...' : 'Kirim Permintaan Training'}</span>
                </button>
              </div>
            )}
          </form>
        </section>
      ) : null}

      {/* STEP 7: Monitor Training */}
      {wizardStep === 7 ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-7">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-7" className="ml-ops-panel-title">
                Langkah 7: Pemantauan Job Pelatihan & Antrean
              </h3>
              <p className="ml-ops-panel-sub">
                Status dan persentase progres ditampilkan langsung dari data antrean backend tanpa perkiraan buatan.
              </p>
            </div>
            <div className="ml-ops-inline-actions">
              <label className="ml-ops-inline-field">
                <span>Filter Status</span>
                <select value={jobStatusFilter} onChange={(e) => setJobStatusFilter(e.target.value)}>
                  <option value="">Semua status</option>
                  <option value="queued">Dalam antrean</option>
                  <option value="running">Sedang berjalan</option>
                  <option value="completed">Selesai</option>
                  <option value="failed">Gagal</option>
                  <option value="cancelled">Dibatalkan</option>
                </select>
              </label>
              {onRecoverStaleJobs ? (
                <button
                  type="button"
                  className="ml-ops-btn ml-ops-btn-secondary"
                  disabled={busy}
                  onClick={() => void onRecoverStaleJobs()}
                >
                  <RefreshCw aria-hidden="true" />
                  <span>Pulihkan Job Macet</span>
                </button>
              ) : null}
            </div>
          </div>

          <div className="ml-ops-panel-body ml-ops-stack">
            {submittedRequest ? (
              <div className="ml-ops-callout ml-ops-stack-sm" role="status">
                <p>
                  <strong>Permintaan #{submittedRequest.id} tercatat:</strong> Status saat ini{' '}
                  <strong>{statusLabel(submittedRequest.status)}</strong>.
                </p>
                {submittedRequest.status === 'pending' ? (
                  <div className="ml-ops-inline-actions">
                    <p className="ml-ops-muted">
                      Kebijakan Maker-Checker aktif: permintaan ini menunggu persetujuan peninjau lain sebelum job antrean dijalankan.
                    </p>
                    <button
                      type="button"
                      className="ml-ops-btn ml-ops-btn-secondary"
                      onClick={() => onNavigate('approvals')}
                    >
                      Buka Antrean Persetujuan
                    </button>
                  </div>
                ) : null}
              </div>
            ) : null}

            {filteredJobs.length === 0 ? (
              <WorkspaceEmptyState
                title="Belum ada training job tercatat"
                description="Mulai pelatihan baru dari Langkah 1 hingga Langkah 6 untuk menjalankan eksperimen model."
              />
            ) : (
              <div className="ml-ops-list">
                {filteredJobs.map((job) => {
                  const stageCode = job.lifecycle_status || job.status;
                  const cancellable = ['queued', 'validating', 'running', 'evaluating', 'retrying', 'cancel_requested'].includes(job.status);
                  const logs = Array.isArray(job.logs) ? job.logs : [];
                  const logsOpen = expandedLogJobId === job.id;
                  const hasBackendProgress = typeof job.progress === 'number' && Number.isFinite(job.progress);

                  return (
                    <article key={job.id} className="ml-ops-job-card">
                      <header className="ml-ops-job-head">
                        <div>
                          <div className="ml-ops-inline-icon-text">
                            <h4 className="ml-ops-list-title">
                              Job #{job.id} ({job.job_uuid.slice(0, 8)}) - {job.target?.slug ?? job.training_request?.model?.target ?? '-'}
                            </h4>
                            <StatusBadge status={stageCode} />
                          </div>
                          <p className="ml-ops-list-meta">
                            Percobaan ke-{job.attempt ?? 0}
                            {job.duration_seconds !== null && job.duration_seconds !== undefined
                              ? ` - Durasi ${formatDuration(job.duration_seconds)}`
                              : ''}
                            {job.candidate_model_version_id ? ` - Kandidat Versi #${job.candidate_model_version_id}` : ''}
                          </p>
                        </div>
                        <div className="ml-ops-inline-actions">
                          <button
                            type="button"
                            className="ml-ops-btn ml-ops-btn-secondary"
                            onClick={() => {
                              setActiveMonitorJobId(job.id);
                              void onRefreshJob(job.id);
                            }}
                          >
                            <RefreshCw aria-hidden="true" />
                            <span>Segarkan</span>
                          </button>
                          {job.status === 'completed' && job.result ? (
                            <button
                              type="button"
                              className="ml-ops-btn ml-ops-btn-primary"
                              onClick={() => {
                                setActiveMonitorJobId(job.id);
                                setWizardStep(8);
                              }}
                            >
                              <span>Lihat Evaluasi</span>
                            </button>
                          ) : null}
                          {job.retryable ? (
                            <button
                              type="button"
                              className="ml-ops-btn ml-ops-btn-secondary"
                              onClick={() =>
                                onOpenConfirmation({
                                  type: 'training-retry',
                                  jobId: job.id,
                                  jobUuid: job.job_uuid,
                                  label: `Jalankan ulang training job #${job.id} (${job.job_uuid.slice(0, 8)})?`,
                                })
                              }
                            >
                              Jalankan Ulang
                            </button>
                          ) : null}
                          {cancellable ? (
                            <button
                              type="button"
                              className="ml-ops-btn ml-ops-btn-danger"
                              onClick={() =>
                                onOpenConfirmation({
                                  type: 'training-cancel',
                                  jobId: job.id,
                                  jobUuid: job.job_uuid,
                                  label: `Batalkan training job #${job.id} (${job.job_uuid.slice(0, 8)})?`,
                                })
                              }
                            >
                              Batalkan
                            </button>
                          ) : null}
                        </div>
                      </header>

                      {hasBackendProgress ? (
                        <div className="ml-ops-stack-sm">
                          <div className="ml-ops-progress-head">
                            <span>Progres dari server</span>
                            <span>{job.progress}%</span>
                          </div>
                          <div className="ml-bar-track" aria-hidden="true">
                            <div
                              className="ml-bar-fill"
                              style={{
                                width: `${Math.max(0, Math.min(100, job.progress))}%`,
                                backgroundColor: job.status === 'failed' || job.status === 'cancelled' ? '#9B3A2B' : '#159A9C',
                              }}
                            />
                          </div>
                        </div>
                      ) : null}

                      <dl className="ml-admin-metadata">
                        <div><dt>Dibuat</dt><dd>{formatDateTime(job.training_request?.created_at)}</dd></div>
                        <div><dt>Mulai Berjalan</dt><dd>{formatDateTime(job.started_at)}</dd></div>
                        <div><dt>Selesai</dt><dd>{formatDateTime(job.completed_at)}</dd></div>
                        <div><dt>Durasi</dt><dd>{formatDuration(job.duration_seconds)}</dd></div>
                      </dl>

                      {job.result && typeof job.result.metrics === 'object' && job.result.metrics ? (
                        <p className="ml-ops-muted">
                          <strong>Ringkasan metrik:</strong>{' '}
                          {summarizeScalarMetrics(job.result.metrics as Record<string, unknown>)
                            .map(([k, v]) => `${k}: ${v}`)
                            .join(' - ')}
                        </p>
                      ) : null}

                      {job.error_message ? (
                        <div role="alert" className="ml-ops-alert" data-tone="danger">
                          <ShieldAlert aria-hidden="true" />
                          <span>{sanitizeErrorMessage(job.error_message)}</span>
                        </div>
                      ) : null}

                      {logs.length > 0 ? (
                        <div>
                          <button
                            type="button"
                            className="ml-ops-btn ml-ops-btn-secondary"
                            onClick={() => setExpandedLogJobId(logsOpen ? null : job.id)}
                          >
                            {logsOpen ? 'Tutup Log Eksekusi' : `Lihat Log Eksekusi (${logs.length})`}
                          </button>
                          {logsOpen ? (
                            <ul className="ml-admin-bullet-list ml-admin-code ml-ops-mt-sm">
                              {logs.map((entry, idx) => (
                                <li key={`${job.id}-log-${idx}`}>
                                  [{entry.stage}] {formatDateTime(entry.timestamp)} - {entry.message}
                                </li>
                              ))}
                            </ul>
                          ) : null}
                        </div>
                      ) : null}
                    </article>
                  );
                })}
              </div>
            )}

            {/* Pending training requests */}
            {trainingRequests.filter((r) => r.status === 'pending').length > 0 ? (
              <div className="ml-ops-subpanel">
                <h4 className="ml-ops-subpanel-title">Permintaan Menunggu Persetujuan Antrean</h4>
                <div className="ml-ops-list">
                  {trainingRequests
                    .filter((r) => r.status === 'pending')
                    .map((req) => {
                      const enforceMc = Boolean(trainingOverview?.enforce_maker_checker ?? true);
                      const isSelfMaker =
                        enforceMc &&
                        currentUser?.id !== undefined &&
                        req.requested_by !== null &&
                        req.requested_by !== undefined &&
                        currentUser.id === req.requested_by;
                      return (
                        <div key={req.id} className="ml-ops-version-row">
                          <div>
                            <strong>Request #{req.id} ({req.model?.target ?? '-'})</strong>
                            <p className="ml-ops-list-meta">
                              Dataset versi #{req.dataset_version_id} - {formatDateTime(req.created_at)}
                              {isSelfMaker ? ' - Diajukan oleh Anda (Maker-Checker melarang persetujuan sendiri)' : ''}
                            </p>
                          </div>
                          <div className="ml-ops-inline-actions">
                            <button
                              type="button"
                              className="ml-ops-btn ml-ops-btn-primary"
                              disabled={busy || isSelfMaker}
                              title={isSelfMaker ? 'Pengusul tidak boleh menyetujui permintaannya sendiri (Maker-Checker).' : undefined}
                              onClick={() =>
                                onOpenConfirmation({
                                  type: 'training-approve',
                                  id: req.id,
                                  label: `Setujui training request #${req.id} dan masukkan ke antrean?`,
                                })
                              }
                            >
                              Setujui & Jalankan
                            </button>
                            <button
                              type="button"
                              className="ml-ops-btn ml-ops-btn-danger"
                              disabled={busy}
                              onClick={() =>
                                onOpenConfirmation({
                                  type: 'training-reject',
                                  id: req.id,
                                  label: `Tolak training request #${req.id}?`,
                                  requiresReason: true,
                                })
                              }
                            >
                              Tolak
                            </button>
                          </div>
                        </div>
                      );
                    })}
                </div>
              </div>
            ) : null}

            <div className="ml-ops-step-nav">
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-secondary"
                onClick={() => setWizardStep(canReachStep(5) ? 5 : 1)}
              >
                <ArrowLeft aria-hidden="true" />
                <span>{canReachStep(5) ? 'Kembali ke Tinjauan' : 'Kembali ke Langkah 1'}</span>
              </button>
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-primary"
                disabled={!monitoredJob || monitoredJob.status !== 'completed'}
                onClick={() => setWizardStep(8)}
              >
                <span>Lanjut ke Langkah 8: Evaluasi</span>
                <ArrowRight aria-hidden="true" />
              </button>
            </div>
          </div>
        </section>
      ) : null}

      {/* STEP 8: Evaluation */}
      {wizardStep === 8 ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-8">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-8" className="ml-ops-panel-title">
                Langkah 8: Evaluasi Ilmiah Kandidat Model
              </h3>
              <p className="ml-ops-panel-sub">
                Periksa metrik evaluasi aktual sesuai jenis model, perbandingan baseline, dan pemeriksaan kebocoran data.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body ml-ops-stack">
            {monitoredJob && monitoredJob.status === 'completed' && monitoredJob.result ? (
              (() => {
                const jobTarget = monitoredJob.target?.slug ?? monitoredJob.training_request?.model?.target ?? '';
                const jobMeta = getCanonicalTargetMeta(jobTarget);
                return jobMeta?.taskGroup === 'clustering' ? (
                  <KMeansExperimentPanel job={monitoredJob} />
                ) : (
                  <ModelEvaluationPanel job={monitoredJob} />
                );
              })()
            ) : (
              <WorkspaceEmptyState
                title="Hasil evaluasi belum tersedia"
                description="Pilih job training yang sudah berstatus selesai di Langkah 7 untuk melihat evaluasi metrik."
              />
            )}

            <div className="ml-ops-step-nav">
              <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setWizardStep(7)}>
                <ArrowLeft aria-hidden="true" />
                <span>Kembali ke Monitor Job</span>
              </button>
              <button type="button" className="ml-ops-btn ml-ops-btn-primary" onClick={() => setWizardStep(9)}>
                <span>Lanjut ke Langkah 9: Kandidat & Tata Kelola</span>
                <ArrowRight aria-hidden="true" />
              </button>
            </div>
          </div>
        </section>
      ) : null}

      {/* STEP 9: Candidate & Governance */}
      {wizardStep === 9 ? (
        <section className="ml-ops-panel" aria-labelledby="wizard-step-9">
          <div className="ml-ops-panel-head">
            <div>
              <h3 id="wizard-step-9" className="ml-ops-panel-title">
                Langkah 9: Identitas Kandidat & Kelayakan Tata Kelola
              </h3>
              <p className="ml-ops-panel-sub">
                Model kandidat tidak diaktifkan otomatis. Lanjutkan ke Evaluasi 14 Poin dan Persetujuan di Model Registry atau Approvals.
              </p>
            </div>
          </div>
          <div className="ml-ops-panel-body ml-ops-stack">
            {candidateVersion ? (
              <div className="ml-ops-subpanel ml-ops-stack">
                <div className="ml-ops-subpanel-head">
                  <h4 className="ml-ops-subpanel-title">
                    Kandidat: {candidateVersion.model.target} ({candidateVersion.version.version})
                  </h4>
                  <StatusBadge status={candidateVersion.version.is_active ? 'active' : candidateVersion.version.status} />
                </div>
                <dl className="ml-admin-metadata">
                  <div><dt>Dataset Sumber</dt><dd>{candidateVersion.version.dataset_version?.dataset?.title || `#${candidateVersion.version.dataset_version_id}`}</dd></div>
                  <div><dt>Checksum Artefak</dt><dd className="ml-admin-code">{candidateVersion.version.checksum}</dd></div>
                  <div><dt>Status Gate Evaluasi</dt><dd>{candidateVersion.version.evaluation_status || 'Belum dievaluasi'}</dd></div>
                  <div><dt>Pemeriksa / Approver</dt><dd>{candidateVersion.version.approved_by_user?.name || 'Menunggu persetujuan'}</dd></div>
                </dl>
                <div className="ml-ops-inline-actions">
                  <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => onNavigate('evaluation')}>
                    <ClipboardCheck aria-hidden="true" />
                    <span>Jalankan / Periksa Evaluation Gate</span>
                  </button>
                  <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => onNavigate('models')}>
                    <span>Buka Model Registry</span>
                  </button>
                  <button type="button" className="ml-ops-btn ml-ops-btn-primary" onClick={() => onNavigate('approvals')}>
                    <span>Buka Antrean Persetujuan</span>
                  </button>
                </div>
              </div>
            ) : (
              <WorkspaceEmptyState
                title="Kandidat model belum terhubung dengan job terpilih"
                description="Setelah job training selesai penuh, versi kandidat akan muncul otomatis di Model Registry."
                action={
                  <button type="button" className="ml-ops-btn ml-ops-btn-primary" onClick={() => onNavigate('models')}>
                    Periksa Model Registry
                  </button>
                }
              />
            )}

            <div className="ml-ops-step-nav">
              <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setWizardStep(8)}>
                <ArrowLeft aria-hidden="true" />
                <span>Kembali ke Evaluasi</span>
              </button>
              <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setWizardStep(1)}>
                Mulai Pelatihan Baru
              </button>
            </div>
          </div>
        </section>
      ) : null}
    </div>
  );
}
