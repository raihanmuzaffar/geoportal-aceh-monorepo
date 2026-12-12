import { useMemo, useState, type FormEvent } from 'react';
import { CheckCircle2, ChevronLeft, ChevronRight, Play, Search, ShieldCheck } from 'lucide-react';
import type {
  Dataset,
  MlModel,
  MlSummary,
  ModelVersion,
  PredictionJob,
} from '../../../services/mlAdminService';
import { useAuthStore } from '../../../store/authStore';
import { useRBAC } from '../../../utils/rbac';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import {
  CANONICAL_SECTORS,
  CANONICAL_TARGETS,
  formatDateTime,
  formatMetricValue,
  isCanonicalTarget,
  statusLabel,
  summarizeScalarMetrics,
} from './mlWorkspaceConstants';

type RegistryConfirm =
  | { type: 'candidate-evaluate'; versionId: number; label: string }
  | { type: 'candidate-approve'; versionId: number; label: string }
  | { type: 'candidate-reject'; versionId: number; label: string; requiresReason: true }
  | { type: 'activation-request'; versionId: number; label: string }
  | { type: 'explicit-activate'; versionId: number; label: string }
  | { type: 'version-deactivate'; versionId: number; label: string; requiresReason: true }
  | { type: 'version-retire'; versionId: number; label: string; requiresReason: true }
  | { type: 'rollback'; modelId: number; targetVersionId?: number; label: string; requiresReason: true };

type Props = {
  models: MlModel[];
  summary: MlSummary | null;
  datasets: Dataset[];
  predictions: PredictionJob[];
  selectedPredictionJob: PredictionJob | null;
  artifactVerifyMap: Record<number, Record<string, unknown>>;
  busy: boolean;
  onVerifyArtifact: (versionId: number) => Promise<void>;
  onOpenConfirmation: (action: RegistryConfirm) => void;
  onLoadPredictionPreview: (versionId: number) => Promise<Array<Record<string, unknown>>>;
  onCreatePrediction: (
    versionId: number,
    period: string,
    options: {
      target_slug?: string;
      rows?: Array<Record<string, unknown>>;
      horizon?: number;
      kode_wilayah?: string;
    },
  ) => Promise<void>;
  onOpenPredictionDetail: (jobId: number) => Promise<void>;
  onReportError: (msg: string) => void;
};

const LIFECYCLE_STEPS = ['draft', 'training', 'candidate', 'evaluated', 'approved', 'active'] as const;
const REGISTRY_PAGE_SIZE = 6;

function LifecycleStepper({ version }: { version: ModelVersion }) {
  const status = (version.is_active ? 'active' : version.status).toLowerCase();
  const isTerminalBranch = ['failed', 'rejected', 'retired', 'superseded'].includes(status);
  const activeIdx = LIFECYCLE_STEPS.indexOf(status as (typeof LIFECYCLE_STEPS)[number]);

  return (
    <div className="ml-ops-lifecycle" aria-label={`Siklus hidup versi ${version.version}`}>
      <ol className="ml-ops-lifecycle-track">
        {LIFECYCLE_STEPS.map((st, idx) => {
          const reached = activeIdx >= idx;
          const current = activeIdx === idx;
          return (
            <li
              key={st}
              className="ml-ops-lifecycle-node"
              data-reached={reached ? 'true' : undefined}
              data-current={current ? 'true' : undefined}
            >
              <span>{st}</span>
            </li>
          );
        })}
      </ol>
      {isTerminalBranch ? (
        <div className="ml-ops-lifecycle-branch">
          <StatusBadge status={status} />
        </div>
      ) : null}
    </div>
  );
}

export default function ModelRegistrySection({
  models,
  summary,
  datasets,
  predictions,
  selectedPredictionJob,
  artifactVerifyMap,
  busy,
  onVerifyArtifact,
  onOpenConfirmation,
  onLoadPredictionPreview,
  onCreatePrediction,
  onOpenPredictionDetail,
  onReportError,
}: Props) {
  const { isAdminMl } = useRBAC();
  const currentUser = useAuthStore((s) => s.user);
  const [searchQuery, setSearchQuery] = useState('');
  const [sectorFilter, setSectorFilter] = useState('');
  const [targetFilter, setTargetFilter] = useState('');
  const [lifecycleFilter, setLifecycleFilter] = useState('');
  const [page, setPage] = useState(1);
  const [selectedVersionId, setSelectedVersionId] = useState<number | null>(null);
  const [rollbackSelectionMap, setRollbackSelectionMap] = useState<Record<number, string>>({});

  // Managed Inference Verification State
  const [predictionVersionId, setPredictionVersionId] = useState('');
  const [predictionPeriod, setPredictionPeriod] = useState('2024');
  const [predictionHorizon, setPredictionHorizon] = useState('3');
  const [predictionKodeWilayah, setPredictionKodeWilayah] = useState('');
  const [predictionRows, setPredictionRows] = useState('');

  const canonicalModels = useMemo(
    () => models.filter((m) => isCanonicalTarget(m.target)),
    [models],
  );

  const filteredModels = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return canonicalModels.filter((model) => {
      if (sectorFilter && model.sector !== sectorFilter) return false;
      if (targetFilter && model.target !== targetFilter) return false;
      if (lifecycleFilter) {
        const hasStatus = model.versions.some((v) =>
          lifecycleFilter === 'active' ? v.is_active && v.status === 'active' : v.status === lifecycleFilter,
        );
        if (!hasStatus) return false;
      }
      if (q) {
        const hay = `${model.name} ${model.sector} ${model.target} ${model.versions.map((v) => `${v.version} ${v.checksum}`).join(' ')}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }, [canonicalModels, sectorFilter, targetFilter, lifecycleFilter, searchQuery]);

  const totalPages = Math.max(1, Math.ceil(filteredModels.length / REGISTRY_PAGE_SIZE));
  const safePage = Math.min(page, totalPages);
  const pagedModels = filteredModels.slice((safePage - 1) * REGISTRY_PAGE_SIZE, safePage * REGISTRY_PAGE_SIZE);

  const filteredVersions = useMemo(
    () => filteredModels.flatMap((m) => m.versions.map((v) => ({ model: m, version: v }))),
    [filteredModels],
  );

  const inspected = useMemo(() => {
    if (filteredVersions.length === 0) return null;
    return filteredVersions.find((item) => item.version.id === selectedVersionId) ?? filteredVersions[0];
  }, [filteredVersions, selectedVersionId]);

  const predictionCandidateVersions = useMemo(
    () =>
      datasets
        .flatMap((dataset) => (dataset.versions ?? []).map((version) => ({ dataset, version })))
        .filter(
          ({ version }) =>
            !version.metadata?.data_quality_report?.pii_detection?.detected &&
            (version.status === 'approved' ||
              version.status === 'validated' ||
              version.status === 'imported'),
        ),
    [datasets],
  );

  const selectedPredDataset = useMemo(
    () => predictionCandidateVersions.find(({ version }) => String(version.id) === predictionVersionId) ?? null,
    [predictionCandidateVersions, predictionVersionId],
  );

  const selectedPredTarget = useMemo(() => {
    if (!selectedPredDataset) return '';
    const vTarget =
      selectedPredDataset.version.metadata?.target_slug ??
      selectedPredDataset.dataset.metadata?.target_slug;
    if (typeof vTarget === 'string' && vTarget) return vTarget;
    return CANONICAL_TARGETS.find((t) => t.sector === selectedPredDataset.dataset.category)?.slug ?? '';
  }, [selectedPredDataset]);

  const selectedPredActiveVersion = useMemo(() => {
    if (!selectedPredTarget) return null;
    const match = canonicalModels.find((m) => m.target === selectedPredTarget);
    return match?.versions.find((v) => v.is_active && v.status === 'active') ?? null;
  }, [canonicalModels, selectedPredTarget]);

  async function handleLoadRowsPreview() {
    const id = Number(predictionVersionId);
    if (!id) {
      onReportError('Pilih dataset version terlebih dahulu.');
      return;
    }
    const rows = await onLoadPredictionPreview(id);
    if (rows.length > 0) {
      setPredictionRows(JSON.stringify(rows, null, 2));
    }
  }

  async function handleSubmitPrediction(event: FormEvent) {
    event.preventDefault();
    if (busy) return;
    const id = Number(predictionVersionId);
    if (!id) {
      onReportError('Pilih dataset version yang valid.');
      return;
    }

    let rows: Array<Record<string, unknown>> | undefined;
    if (selectedPredTarget !== 'population_forecast') {
      try {
        const parsed = JSON.parse(predictionRows);
        if (!Array.isArray(parsed) || parsed.length === 0) {
          throw new Error('Isian baris data harus berupa array JSON minimal 1 baris.');
        }
        rows = parsed as Array<Record<string, unknown>>;
      } catch (caught) {
        onReportError(caught instanceof Error ? caught.message : 'Format JSON baris tidak valid.');
        return;
      }
    } else if (predictionKodeWilayah.trim() && !/^\d{4}$/.test(predictionKodeWilayah.trim())) {
      onReportError('Kode wilayah Aceh harus terdiri dari 4 digit angka (contoh: 1101 atau 1171).');
      return;
    }

    await onCreatePrediction(id, predictionPeriod, {
      target_slug: selectedPredTarget || undefined,
      rows,
      horizon: selectedPredTarget === 'population_forecast' ? Number(predictionHorizon || 3) : undefined,
      kode_wilayah:
        selectedPredTarget === 'population_forecast' && predictionKodeWilayah.trim()
          ? predictionKodeWilayah.trim()
          : undefined,
    });
  }

  return (
    <div className="ml-ops-stack">
      <section className="ml-ops-panel" aria-labelledby="ml-registry-heading">
        <div className="ml-ops-panel-head">
          <div>
            <h2 id="ml-registry-heading" className="ml-ops-panel-title">
              Inventaris & Siklus Hidup Model Registry
            </h2>
            <p className="ml-ops-panel-sub">
              Telusuri versi model, model yang sedang aktif, riwayat versi sebelumnya, serta status evaluasi dan provenance.
            </p>
          </div>
          {summary?.models ? (
            <div className="ml-ops-count-pill">
              {summary.models.active_versions} aktif dari {summary.models.total_versions} versi
            </div>
          ) : null}
        </div>

        <div className="ml-ops-panel-body ml-ops-stack">
          <div className="ml-ops-filter-grid">
            <label className="ml-ops-field">
              <span>Cari model atau checksum</span>
              <div className="ml-ops-search-wrap">
                <Search aria-hidden="true" className="ml-ops-search-icon" />
                <input
                  type="search"
                  value={searchQuery}
                  onChange={(e) => { setSearchQuery(e.target.value); setPage(1); }}
                  placeholder="Nama target, versi, checksum..."
                />
              </div>
            </label>

            <label className="ml-ops-field">
              <span>Sektor</span>
              <select value={sectorFilter} onChange={(e) => { setSectorFilter(e.target.value); setPage(1); }}>
                <option value="">Semua sektor</option>
                {CANONICAL_SECTORS.map((sec) => (
                  <option key={sec.slug} value={sec.slug}>{sec.name}</option>
                ))}
              </select>
            </label>

            <label className="ml-ops-field">
              <span>Target Kanonik</span>
              <select value={targetFilter} onChange={(e) => { setTargetFilter(e.target.value); setPage(1); }}>
                <option value="">Semua target</option>
                {CANONICAL_TARGETS.map((tgt) => (
                  <option key={tgt.slug} value={tgt.slug}>{tgt.name}</option>
                ))}
              </select>
            </label>

            <label className="ml-ops-field">
              <span>Status Siklus Hidup</span>
              <select value={lifecycleFilter} onChange={(e) => { setLifecycleFilter(e.target.value); setPage(1); }}>
                <option value="">Semua status</option>
                <option value="active">Aktif</option>
                <option value="approved">Disetujui (Approved)</option>
                <option value="evaluated">Lolos Evaluasi</option>
                <option value="candidate">Kandidat</option>
                <option value="superseded">Digantikan (Superseded)</option>
                <option value="retired">Dihentikan (Retired)</option>
                <option value="rejected">Ditolak</option>
              </select>
            </label>

            {searchQuery || sectorFilter || targetFilter || lifecycleFilter ? (
              <div className="ml-ops-field">
                <span>&nbsp;</span>
                <button
                  type="button"
                  className="ml-ops-btn ml-ops-btn-secondary"
                  onClick={() => {
                    setSearchQuery('');
                    setSectorFilter('');
                    setTargetFilter('');
                    setLifecycleFilter('');
                    setPage(1);
                  }}
                >
                  Reset Filter
                </button>
              </div>
            ) : null}
          </div>

          {pagedModels.length === 0 ? (
            <WorkspaceEmptyState
              title="Belum ada model di registry yang cocok"
              description="Jalankan Training Center untuk melatih kandidat model pertama atau sesuaikan filter pencarian."
            />
          ) : (
            <div className="ml-ops-stack">
              {pagedModels.map((model) => {
                const activeVersion = model.versions.find((v) => v.is_active && v.status === 'active');
                const rollbackCandidates = model.versions.filter((v) => {
                  const vClass =
                    v.dataset_version?.metadata?.provenance?.dataset_classification ??
                    v.dataset_version?.metadata?.dataset_contract?.dataset_classification ??
                    '';
                  const vFixture =
                    vClass === 'TEST_FIXTURE' ||
                    vClass === 'SIMULATED' ||
                    Boolean(v.evaluation_report?.academic_evaluation_report?.dataset_provenance?.is_fixture_or_simulated);
                  return (
                    v.id !== activeVersion?.id &&
                    !vFixture &&
                    (v.status === 'retired' || v.status === 'superseded' || v.status === 'approved')
                  );
                });
                const selectedRollbackId = rollbackSelectionMap[model.id]
                  ? Number(rollbackSelectionMap[model.id])
                  : rollbackCandidates[0]?.id;

                return (
                  <article key={model.id} className="ml-ops-model-card">
                    <header className="ml-ops-model-head">
                      <div>
                        <h3 className="ml-ops-list-title">{model.name || `${model.sector} - ${model.target}`}</h3>
                        <p className="ml-ops-list-meta">
                          Sektor {model.sector} - Target <code>{model.target}</code>
                          {activeVersion ? ` - Model Aktif: ${activeVersion.version}` : ' - Belum ada model aktif'}
                        </p>
                      </div>
                      <StatusBadge status={activeVersion ? 'active' : model.status} />
                    </header>

                    <div className="ml-ops-list">
                      {model.versions.map((version) => {
                        const vClass =
                          version.dataset_version?.metadata?.provenance?.dataset_classification ??
                          version.dataset_version?.metadata?.dataset_contract?.dataset_classification ??
                          '';
                        const isFixtureModel =
                          vClass === 'TEST_FIXTURE' ||
                          vClass === 'SIMULATED' ||
                          Boolean(
                            version.evaluation_report?.academic_evaluation_report?.dataset_provenance
                              ?.is_fixture_or_simulated,
                          );
                        const isMakerSelf = Boolean(
                          currentUser?.id !== undefined &&
                            version.created_by_user?.id !== undefined &&
                            currentUser.id === version.created_by_user.id,
                        );
                        const evaluationPassed =
                          version.status === 'evaluated' || version.evaluation_status === 'passed';

                        return (
                        <div
                          key={version.id}
                          className="ml-ops-version-card"
                          data-active-model={version.is_active ? 'true' : undefined}
                        >
                          <div className="ml-ops-version-top">
                            <div>
                              <div className="ml-ops-inline-icon-text">
                                <strong>Versi {version.version}</strong>
                                {version.is_active ? (
                                  <span className="ml-ops-active-pill">
                                    <CheckCircle2 aria-hidden="true" />
                                    <span>Aktif Digunakan</span>
                                  </span>
                                ) : null}
                                {isFixtureModel ? (
                                  <StatusBadge
                                    status={vClass || 'TEST_FIXTURE'}
                                    customLabel={vClass === 'SIMULATED' ? 'Data Simulasi' : 'Fixture Uji'}
                                    toneOverride="warning"
                                    showCode={false}
                                  />
                                ) : null}
                                <StatusBadge status={version.is_active ? 'active' : version.status} />
                              </div>
                              <p className="ml-ops-list-meta">
                                {version.algorithm || version.framework || 'Algoritma tercatat'} - Dataset #{version.dataset_version_id ?? '-'} - Dibuat {formatDateTime(version.created_at)}
                              </p>
                              {version.metrics ? (
                                <p className="ml-ops-muted">
                                  {summarizeScalarMetrics(version.metrics)
                                    .map(([k, val]) => `${k}: ${val}`)
                                    .join(' - ')}
                                </p>
                              ) : null}
                              <p className="ml-admin-code ml-ops-muted">
                                SHA-256: {(version.checksum ?? '').slice(0, 16)}...
                              </p>
                            </div>

                            <div className="ml-ops-inline-actions">
                              <button
                                type="button"
                                className="ml-ops-btn ml-ops-btn-secondary"
                                onClick={() => setSelectedVersionId(version.id)}
                              >
                                Detail & Provenance
                              </button>
                              {isAdminMl ? (
                                <>
                                  {version.status === 'candidate' ? (
                                    <button
                                      type="button"
                                      className="ml-ops-btn ml-ops-btn-secondary"
                                      disabled={busy}
                                      onClick={() =>
                                        onOpenConfirmation({
                                          type: 'candidate-evaluate',
                                          versionId: version.id,
                                          label: `Jalankan evaluasi 14 poin untuk kandidat ${version.version}?`,
                                        })
                                      }
                                    >
                                      Evaluasi
                                    </button>
                                  ) : null}
                                  {evaluationPassed && (version.status === 'candidate' || version.status === 'evaluated') ? (
                                    <button
                                      type="button"
                                      className="ml-ops-btn ml-ops-btn-primary"
                                      disabled={busy || isMakerSelf}
                                      title={isMakerSelf ? 'Maker tidak boleh menyetujui kandidat modelnya sendiri (Maker-Checker).' : undefined}
                                      onClick={() =>
                                        onOpenConfirmation({
                                          type: 'candidate-approve',
                                          versionId: version.id,
                                          label: `Setujui kandidat ${version.version} menuju status Approved?`,
                                        })
                                      }
                                    >
                                      Setujui Kandidat
                                    </button>
                                  ) : null}
                                  {(version.status === 'candidate' || version.status === 'evaluated' || version.status === 'approved') ? (
                                    <>
                                      <button
                                        type="button"
                                        className="ml-ops-btn ml-ops-btn-danger"
                                        disabled={busy || isMakerSelf}
                                        title={isMakerSelf ? 'Maker tidak boleh memutuskan persetujuan kandidat modelnya sendiri.' : undefined}
                                        onClick={() =>
                                          onOpenConfirmation({
                                            type: 'candidate-reject',
                                            versionId: version.id,
                                            label: `Tolak kandidat ${version.version}? Versi yang ditolak tidak dapat diaktifkan kembali.`,
                                            requiresReason: true,
                                          })
                                        }
                                      >
                                        Tolak
                                      </button>
                                      <button
                                        type="button"
                                        className="ml-ops-btn ml-ops-btn-secondary"
                                        disabled={busy || isFixtureModel || !evaluationPassed}
                                        title={
                                          isFixtureModel
                                            ? 'Model fixture atau simulasi tidak dapat diminta aktif.'
                                            : !evaluationPassed
                                              ? 'Kandidat harus lolos Evaluation Gate sebelum meminta aktivasi.'
                                              : undefined
                                        }
                                        onClick={() =>
                                          onOpenConfirmation({
                                            type: 'activation-request',
                                            versionId: version.id,
                                            label: `Ajukan permintaan persetujuan aktivasi (Maker-Checker) untuk ${version.version}?`,
                                          })
                                        }
                                      >
                                        Minta Aktivasi
                                      </button>
                                    </>
                                  ) : null}
                                  {version.status === 'approved' ? (
                                    <button
                                      type="button"
                                      className="ml-ops-btn ml-ops-btn-primary"
                                      disabled={busy || isFixtureModel}
                                      title={isFixtureModel ? 'Model berbasis fixture atau simulasi tidak dapat diaktifkan.' : undefined}
                                      onClick={() =>
                                        onOpenConfirmation({
                                          type: 'explicit-activate',
                                          versionId: version.id,
                                          label: `Aktifkan versi ${version.version} secara eksplisit? Model aktif sebelumnya pada target yang sama akan digantikan.`,
                                        })
                                      }
                                    >
                                      Aktifkan Model
                                    </button>
                                  ) : null}
                                  {version.is_active && version.status === 'active' ? (
                                    <button
                                      type="button"
                                      className="ml-ops-btn ml-ops-btn-danger"
                                      disabled={busy}
                                      onClick={() =>
                                        onOpenConfirmation({
                                          type: 'version-deactivate',
                                          versionId: version.id,
                                          label: `Nonaktifkan model aktif ${version.version}?`,
                                          requiresReason: true,
                                        })
                                      }
                                    >
                                      Nonaktifkan
                                    </button>
                                  ) : null}
                                  {!version.is_active &&
                                  ['candidate', 'evaluated', 'approved', 'superseded'].includes(version.status) ? (
                                    <button
                                      type="button"
                                      className="ml-ops-btn ml-ops-btn-secondary"
                                      disabled={busy}
                                      onClick={() =>
                                        onOpenConfirmation({
                                          type: 'version-retire',
                                          versionId: version.id,
                                          label: `Pensiunkan versi ${version.version} (status retired)?`,
                                          requiresReason: true,
                                        })
                                      }
                                    >
                                      Pensiunkan
                                    </button>
                                  ) : null}
                                </>
                              ) : null}
                            </div>
                          </div>

                          <LifecycleStepper version={version} />
                        </div>
                        );
                      })}
                    </div>

                    {isAdminMl && rollbackCandidates.length > 0 ? (
                      <div className="ml-ops-model-foot">
                        <select
                          aria-label={`Pilih versi rollback untuk ${model.target}`}
                          value={rollbackSelectionMap[model.id] ?? String(selectedRollbackId ?? '')}
                          onChange={(e) =>
                            setRollbackSelectionMap((prev) => ({ ...prev, [model.id]: e.target.value }))
                          }
                        >
                          {rollbackCandidates.map((cand) => (
                            <option key={cand.id} value={cand.id}>
                              {cand.version} ({statusLabel(cand.status)})
                            </option>
                          ))}
                        </select>
                        <button
                          type="button"
                          className="ml-ops-btn ml-ops-btn-danger"
                          disabled={busy}
                          onClick={() =>
                            onOpenConfirmation({
                              type: 'rollback',
                              modelId: model.id,
                              targetVersionId: selectedRollbackId,
                              label: `Ajukan permintaan rollback tata kelola untuk ${model.target}?`,
                              requiresReason: true,
                            })
                          }
                        >
                          Ajukan Rollback
                        </button>
                      </div>
                    ) : null}
                  </article>
                );
              })}
            </div>
          )}

          {totalPages > 1 ? (
            <div className="ml-ops-pagination">
              <span className="ml-ops-muted">
                Halaman {safePage} dari {totalPages} ({filteredModels.length} model)
              </span>
              <div className="ml-ops-pagination-btns">
                <button
                  type="button"
                  className="ml-ops-btn ml-ops-btn-secondary"
                  disabled={safePage <= 1}
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                >
                  <ChevronLeft aria-hidden="true" />
                  <span>Sebelumnya</span>
                </button>
                <button
                  type="button"
                  className="ml-ops-btn ml-ops-btn-secondary"
                  disabled={safePage >= totalPages}
                  onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                >
                  <span>Berikutnya</span>
                  <ChevronRight aria-hidden="true" />
                </button>
              </div>
            </div>
          ) : null}
        </div>
      </section>

      {/* Model Detail, Provenance & Artifact Inspection */}
      {inspected ? (
        <section className="ml-ops-panel" aria-labelledby="ml-version-detail-heading">
          <div className="ml-ops-panel-head">
            <div>
              <h2 id="ml-version-detail-heading" className="ml-ops-panel-title">
                Detail Versi & Provenance: {inspected.model.target} ({inspected.version.version})
              </h2>
              <p className="ml-ops-panel-sub">
                Jejak dataset asal, checksum artefak, dan riwayat keputusan tata kelola.
              </p>
            </div>
            {isAdminMl ? (
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-secondary"
                disabled={busy}
                onClick={() => void onVerifyArtifact(inspected.version.id)}
              >
                <ShieldCheck aria-hidden="true" />
                <span>Verifikasi Integritas Artefak</span>
              </button>
            ) : null}
          </div>

          <div className="ml-ops-panel-body ml-ops-stack">
            <dl className="ml-admin-metadata">
              <div><dt>Versi Model</dt><dd>{inspected.version.version}</dd></div>
              <div><dt>Status</dt><dd>{statusLabel(inspected.version.is_active ? 'active' : inspected.version.status)}</dd></div>
              <div><dt>Dataset Sumber</dt><dd>{inspected.version.dataset_version?.dataset?.title || `#${inspected.version.dataset_version_id ?? '-'}`}</dd></div>
              <div><dt>Sumber Data</dt><dd>{inspected.version.provenance?.dataset_source || inspected.version.dataset_version?.dataset?.source || 'Belum tercatat'}</dd></div>
              <div><dt>SHA-256 Artefak</dt><dd className="ml-admin-code">{inspected.version.checksum}</dd></div>
              <div><dt>SHA-256 Dataset</dt><dd className="ml-admin-code">{inspected.version.provenance?.dataset_checksum || inspected.version.dataset_version?.checksum || '-'}</dd></div>
              <div><dt>Dievaluasi Oleh</dt><dd>{inspected.version.evaluated_by_user?.name || 'Belum dievaluasi'}</dd></div>
              <div><dt>Disetujui Oleh</dt><dd>{inspected.version.approved_by_user?.name || 'Belum disetujui'}</dd></div>
            </dl>

            {artifactVerifyMap[inspected.version.id] ? (
              <div className="ml-ops-callout" role="status">
                <p>
                  <strong>Hasil pemeriksaan berkas artefak:</strong> checksum valid={String(artifactVerifyMap[inspected.version.id].checksum_valid ?? false)}, kompatibel={String(artifactVerifyMap[inspected.version.id].compatible ?? false)}.
                </p>
              </div>
            ) : null}

            <details className="ml-ops-details">
              <summary>Detail Teknis: Hyperparameter & Metadata Artefak</summary>
              <div className="ml-ops-details-body">
                <pre className="ml-ops-pre">
                  {JSON.stringify(
                    {
                      artifact_path: inspected.version.artifact_path,
                      pipeline_version: inspected.version.pipeline_version,
                      hyperparameters: inspected.version.provenance?.hyperparameters ?? inspected.version.parameters,
                      library_versions: inspected.version.provenance?.library_versions,
                    },
                    null,
                    2,
                  )}
                </pre>
              </div>
            </details>
          </div>
        </section>
      ) : null}

      {/* Managed Inference Verification (preserved from legacy prediksi tab) */}
      <section className="ml-ops-panel" aria-labelledby="ml-inference-verify-heading">
        <div className="ml-ops-panel-head">
          <div>
            <h2 id="ml-inference-verify-heading" className="ml-ops-panel-title">
              Uji & Pemantauan Prediksi Terkelola
            </h2>
            <p className="ml-ops-panel-sub">
              Jalankan verifikasi prediksi menggunakan model yang berstatus aktif di registry.
            </p>
          </div>
        </div>
        <div className="ml-ops-panel-body ml-ops-stack">
          {models.length === 0 || predictionCandidateVersions.length === 0 ? (
            <WorkspaceEmptyState
              title="Prediksi belum tersedia (MODEL_NOT_AVAILABLE)"
              description={
                models.length === 0
                  ? 'Belum ada model aktif di registry. Unggah dan setujui dataset resmi di menu Dataset, latih kandidat di Training Center, lalu selesaikan evaluasi dan persetujuan aktivasi model.'
                  : 'Belum ada versi dataset tervalidasi atau disetujui yang dapat diuji dengan model aktif saat ini.'
              }
            />
          ) : null}
          <form className="ml-admin-form" onSubmit={(e) => void handleSubmitPrediction(e)}>
            <label>
              Versi Dataset Tervalidasi
              <select value={predictionVersionId} onChange={(e) => setPredictionVersionId(e.target.value)} required>
                <option value="">Pilih versi dataset</option>
                {predictionCandidateVersions.map(({ dataset, version }) => (
                  <option key={version.id} value={version.id}>
                    {dataset.title} ({dataset.category}) - v{version.version_number}
                  </option>
                ))}
              </select>
            </label>
            <label>
              Periode Target
              <input value={predictionPeriod} onChange={(e) => setPredictionPeriod(e.target.value)} placeholder="2024" />
            </label>

            {selectedPredDataset ? (
              <div className="ml-ops-callout ml-admin-form-wide" role="status">
                {selectedPredActiveVersion ? (
                  <p>
                    <strong>Model aktif siap:</strong> {selectedPredTarget} versi {selectedPredActiveVersion.version}.
                  </p>
                ) : (
                  <p>
                    <strong>Prediksi belum tersedia:</strong> Belum ada model aktif untuk target {selectedPredTarget || selectedPredDataset.dataset.category}. Aktifkan model terlebih dahulu di atas.
                  </p>
                )}
              </div>
            ) : null}

            {selectedPredTarget === 'population_forecast' ? (
              <>
                <label>
                  Horizon Proyeksi (tahun)
                  <input type="number" min="1" max="10" value={predictionHorizon} onChange={(e) => setPredictionHorizon(e.target.value)} />
                </label>
                <label>
                  Kode Wilayah (opsional 4 digit)
                  <input value={predictionKodeWilayah} onChange={(e) => setPredictionKodeWilayah(e.target.value)} placeholder="Kosongkan untuk semua wilayah" />
                </label>
              </>
            ) : (
              <>
                <div className="ml-admin-form-wide">
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-secondary"
                    disabled={!predictionVersionId || busy}
                    onClick={() => void handleLoadRowsPreview()}
                  >
                    Muat Baris Contoh dari Preview Dataset
                  </button>
                </div>
                <label className="ml-admin-form-wide">
                  Data Baris Input (JSON)
                  <textarea
                    rows={4}
                    value={predictionRows}
                    onChange={(e) => setPredictionRows(e.target.value)}
                    placeholder='[{"kode_wilayah":"1171","nama_wilayah":"Kota Banda Aceh"}]'
                    required
                  />
                </label>
              </>
            )}

            <button
              type="submit"
              className="ml-ops-btn ml-ops-btn-primary"
              disabled={busy || predictionCandidateVersions.length === 0 || !selectedPredActiveVersion}
            >
              <Play aria-hidden="true" />
              <span>{busy ? 'Memproses...' : 'Jalankan Uji Prediksi'}</span>
            </button>
          </form>

          {predictions.length > 0 ? (
            <div className="ml-ops-subpanel">
              <h3 className="ml-ops-subpanel-title">Riwayat Job Prediksi ({predictions.length})</h3>
              <div className="ml-ops-list">
                {predictions.slice(0, 6).map((job) => (
                  <div key={job.id} className="ml-ops-version-row">
                    <div>
                      <strong>Job Prediksi #{job.id} - {job.sector}</strong>
                      <p className="ml-ops-list-meta">
                        Dataset #{job.dataset_version_id} - Periode {job.period ?? '-'} - {formatDateTime(job.completed_at || job.created_at)}
                      </p>
                    </div>
                    <div className="ml-ops-inline-actions">
                      <StatusBadge status={job.status} />
                      <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => void onOpenPredictionDetail(job.id)}>
                        Lihat Hasil
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            </div>
          ) : null}

          {selectedPredictionJob ? (
            <div className="ml-ops-subpanel">
              <h3 className="ml-ops-subpanel-title">
                Hasil Prediksi Job #{selectedPredictionJob.id} ({selectedPredictionJob.sector})
              </h3>
              {selectedPredictionJob.predictions && selectedPredictionJob.predictions.length > 0 ? (
                <div className="ml-ops-table-wrap">
                  <table className="db-table">
                    <thead>
                      <tr>
                        <th>Kode Wilayah</th>
                        <th>Nama Wilayah</th>
                        <th>Tipe</th>
                        <th>Ringkasan Output</th>
                      </tr>
                    </thead>
                    <tbody>
                      {selectedPredictionJob.predictions.slice(0, 25).map((row) => (
                        <tr key={row.id}>
                          <td className="ml-admin-code">{row.region_code || '-'}</td>
                          <td>{row.region_name || '-'}</td>
                          <td>{row.prediction_type}</td>
                          <td>
                            {typeof row.output.cluster_name === 'string'
                              ? `${row.output.cluster_name} (jarak ${formatMetricValue(row.output.centroid_distance)})`
                              : typeof row.output.risk_category === 'string'
                                ? `${row.output.risk_category} (${formatMetricValue(row.output.confidence)})`
                                : typeof row.output.predicted_category === 'string'
                                  ? `${row.output.predicted_category}`
                                  : typeof row.output.predicted_value === 'number'
                                    ? `${formatMetricValue(row.output.predicted_value)}`
                                    : JSON.stringify(row.output)}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <p className="ml-ops-muted">Job ini belum memiliki baris hasil prediksi tersimpan.</p>
              )}
            </div>
          ) : null}
        </div>
      </section>
    </div>
  );
}
