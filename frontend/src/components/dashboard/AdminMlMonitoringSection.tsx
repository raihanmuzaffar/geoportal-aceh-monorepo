import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  Activity,
  AlertCircle,
  ArrowRight,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock,
  Cpu,
  Database,
  Info,
  Layers,
  Lock,
  RefreshCw,
  ShieldCheck,
  XCircle,
} from 'lucide-react';
import {
  classifyMonitoringError,
  dashboardMonitoringService,
  type AdminMlMonitoringPayload,
  type MonitoringRequestError,
  type TrainingActivity,
  type TrainingActivityPaginationMeta,
} from '../../services/dashboardMonitoringService';
import { formatNullableNumber } from '../../utils/formatters';
import { useRBAC } from '../../utils/rbac';

const SECTOR_OPTIONS = [
  { value: '', label: 'Semua sektor (5)' },
  { value: 'kependudukan', label: 'Kependudukan' },
  { value: 'pendidikan', label: 'Pendidikan' },
  { value: 'pertanian', label: 'Pertanian' },
  { value: 'kesehatan', label: 'Kesehatan' },
  { value: 'kebencanaan', label: 'Kebencanaan' },
];

const TARGET_OPTIONS = [
  { value: '', label: 'Semua target kanonik (6)' },
  { value: 'population_cluster', label: 'population_cluster (K-Means)' },
  { value: 'population_forecast', label: 'population_forecast (SARIMAX)' },
  { value: 'education_indicator_rf', label: 'education_indicator_rf (Random Forest)' },
  { value: 'agriculture_region_cluster', label: 'agriculture_region_cluster (K-Means)' },
  { value: 'health_region_cluster', label: 'health_region_cluster (K-Means)' },
  { value: 'disaster_risk_classification', label: 'disaster_risk_classification (Random Forest Classifier)' },
];

function formatDateTime(value: string | null | undefined): string {
  if (!value) return 'Belum tersedia';
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function formatDuration(seconds: number | null | undefined): string {
  if (typeof seconds !== 'number' || !Number.isFinite(seconds)) return 'Belum tersedia';
  if (seconds < 60) return `${seconds} dtk`;
  const mins = Math.floor(seconds / 60);
  const rem = seconds % 60;
  return rem > 0 ? `${mins} mnt ${rem} dtk` : `${mins} mnt`;
}

function statusTone(status: string): 'ok' | 'warn' | 'bad' | 'info' {
  const clean = status.toUpperCase();
  if (
    clean === 'READY' ||
    clean === 'ACTIVE' ||
    clean === 'EXECUTABLE' ||
    clean === 'APPROVED' ||
    clean === 'APPROVED_FOR_TRAINING' ||
    clean === 'PASSED' ||
    clean === 'COMPLETED'
  ) {
    return 'ok';
  }
  if (
    clean === 'INVALID_DATA' ||
    clean === 'INCOMPATIBLE_MODEL' ||
    clean === 'FAILED' ||
    clean === 'CANCELLED' ||
    clean === 'REJECTED' ||
    clean === 'BLOCKED' ||
    clean === 'BLOCKED_BY_POLICY'
  ) {
    return 'bad';
  }
  if (clean === 'RUNNING' || clean === 'QUEUED' || clean === 'VALIDATING' || clean === 'EVALUATING') {
    return 'info';
  }
  return 'warn';
}

function StatusPill({ value }: { value: string }) {
  const tone = statusTone(value);
  const Icon =
    tone === 'ok'
      ? CheckCircle2
      : tone === 'bad'
        ? XCircle
        : tone === 'info'
          ? Clock
          : AlertCircle;

  return (
    <span className="db-ml-pill" data-tone={tone}>
      <Icon aria-hidden="true" />
      <span>{value}</span>
    </span>
  );
}

export default function AdminMlMonitoringSection() {
  const { isAdminMl } = useRBAC();
  const [payload, setPayload] = useState<AdminMlMonitoringPayload | null>(null);
  const [trainingItems, setTrainingItems] = useState<TrainingActivity[]>([]);
  const [trainingMeta, setTrainingMeta] = useState<TrainingActivityPaginationMeta>({
    current_page: 1,
    per_page: 8,
    total: 0,
    last_page: 1,
  });

  const [sectorFilter, setSectorFilter] = useState('');
  const [targetFilter, setTargetFilter] = useState('');
  const [trainingStatusFilter, setTrainingStatusFilter] = useState('');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [pagingLoading, setPagingLoading] = useState(false);
  const [error, setError] = useState<MonitoringRequestError | null>(null);

  const loadMonitoring = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const data = await dashboardMonitoringService.fetchOverview({
        sector: sectorFilter || undefined,
        target: targetFilter || undefined,
        status: trainingStatusFilter || undefined,
        per_page: 8,
        page: 1,
      });
      setPayload(data);
      setTrainingItems(data.training_activity.items);
      setTrainingMeta(data.training_activity.meta);
      setPage(1);
    } catch (caught) {
      setError(classifyMonitoringError(caught));
      setPayload(null);
    } finally {
      setLoading(false);
    }
  }, [sectorFilter, targetFilter, trainingStatusFilter]);

  useEffect(() => {
    void loadMonitoring();
  }, [loadMonitoring]);

  const loadTrainingPage = useCallback(
    async (nextPage: number, statusOverride?: string) => {
      setPagingLoading(true);
      try {
        const res = await dashboardMonitoringService.fetchTrainingJobs({
          sector: sectorFilter || undefined,
          target: targetFilter || undefined,
          status: (statusOverride ?? trainingStatusFilter) || undefined,
          per_page: 8,
          page: nextPage,
        });
        setTrainingItems(res.items);
        setTrainingMeta(res.meta);
        setPage(res.meta.current_page);
      } catch (caught) {
        setError(classifyMonitoringError(caught));
      } finally {
        setPagingLoading(false);
      }
    },
    [sectorFilter, targetFilter, trainingStatusFilter],
  );

  const overview = payload?.overview;
  const maxDatasetSector = Math.max(
    1,
    ...(payload?.charts.dataset_distribution_by_sector.map((row) => Math.max(row.total, row.approved)) ?? [1]),
  );
  const maxLifecycleCount = Math.max(
    1,
    ...(payload?.charts.model_lifecycle_distribution.map((row) => row.count) ?? [1]),
  );
  const maxTrainingCount = Math.max(
    1,
    ...(payload?.charts.training_status_distribution.map((row) => row.count) ?? [1]),
  );

  return (
    <section className="db-ml" aria-label="Monitoring Terpadu ML dan Kesiapan Lima Sektor">
      <header className="db-ml-head">
        <div>
          <p className="db-ml-kicker">Unified ML Monitoring &amp; Sector Overview</p>
          <h2 className="db-ml-title">Kesiapan Lima Sektor, Model Registry &amp; Aktivitas Training</h2>
          <p className="db-ml-subtitle">
            Pemantauan kondisi data, kesiapan pipeline enam target kanonik, kebijakan eksekusi model, serta histori training dari backend secara real-time.
          </p>
        </div>

        <div className="db-ml-filters">
          <label className="db-ml-filter">
            <span>Sektor</span>
            <select
              aria-label="Filter sektor monitoring ML"
              value={sectorFilter}
              onChange={(event) => {
                setSectorFilter(event.target.value);
                setTargetFilter('');
              }}
            >
              {SECTOR_OPTIONS.map((opt) => (
                <option key={opt.value} value={opt.value}>{opt.label}</option>
              ))}
            </select>
          </label>
          <label className="db-ml-filter">
            <span>Target ML</span>
            <select
              aria-label="Filter target kanonik monitoring ML"
              value={targetFilter}
              onChange={(event) => setTargetFilter(event.target.value)}
            >
              {TARGET_OPTIONS.map((opt) => (
                <option key={opt.value} value={opt.value}>{opt.label}</option>
              ))}
            </select>
          </label>
          <button
            type="button"
            className="db-btn"
            onClick={() => void loadMonitoring()}
            disabled={loading}
            aria-busy={loading}
          >
            <RefreshCw className={loading ? 'is-spinning' : ''} aria-hidden="true" />
            <span>{loading ? 'Memuat...' : 'Segarkan ML'}</span>
          </button>
        </div>
      </header>

      {error ? (
        <div role="alert" className="db-ml-alert" data-tone={error.kind === 'forbidden' ? 'warn' : 'bad'}>
          <div className="db-ml-alert-copy">
            <strong>
              {error.kind === 'unauthorized'
                ? 'Sesi belum terautentikasi (401).'
                : error.kind === 'forbidden'
                  ? 'Akses monitoring dibatasi (403).'
                  : 'Gagal memuat ringkasan monitoring ML.'}
            </strong>
            <p>{error.message}</p>
          </div>
          {error.kind === 'unauthorized' ? (
            <Link to="/login" className="db-btn">Masuk kembali</Link>
          ) : error.kind === 'forbidden' ? null : (
            <button type="button" className="db-btn" onClick={() => void loadMonitoring()}>
              Coba lagi
            </button>
          )}
        </div>
      ) : null}

      {loading && !payload ? (
        <div role="status" className="db-ml-loading">
          <div className="db-ml-kpi-grid">
            {Array.from({ length: 8 }).map((_, idx) => (
              <div key={idx} className="db-ml-kpi db-ml-skeleton" aria-hidden="true" />
            ))}
          </div>
          <p className="db-ml-meta">Memuat status lima sektor, enam target kanonik, dan aktivitas training...</p>
        </div>
      ) : payload && overview ? (
        <>
          {payload.notices.length > 0 ? (
            <div className="db-ml-notices" aria-label="Pemberitahuan kondisi ML">
              {payload.notices.map((notice) => (
                <div key={notice.code} className="db-ml-notice" data-tone={notice.level}>
                  <Info aria-hidden="true" />
                  <span>{notice.message}</span>
                </div>
              ))}
            </div>
          ) : null}

          {/* A. Dashboard Overview (8 KPI Nyata) */}
          <section className="db-ml-kpi-grid" aria-label="Ringkasan statistik ML dan governance">
            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Total Sektor</span>
                <Layers aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.sectors_total, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">{overview.sectors_ready} sektor berstatus READY penuh</p>
            </article>

            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Target ML Kanonik</span>
                <Cpu aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.canonical_targets_total, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">
                {overview.targets_ready} target siap pakai ({overview.all_targets_total} total target historis)
              </p>
            </article>

            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Dataset Tersedia</span>
                <Database aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.datasets_total, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">{overview.datasets_uploaded} versi dataset terunggah</p>
            </article>

            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Dataset Disetujui</span>
                <CheckCircle2 aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.datasets_approved, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">{overview.datasets_validated} versi lolos validasi teknis</p>
            </article>

            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Model Aktif Terverifikasi</span>
                <ShieldCheck aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.models_active_verified, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">{overview.models_candidate} kandidat belum aktif ({overview.pending_approvals} approval pending)</p>
            </article>

            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Training Berjalan</span>
                <Clock aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.training_jobs_running, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">Antrean aktif dari {overview.training_jobs_total} job</p>
            </article>

            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Training Berhasil</span>
                <Activity aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.training_jobs_completed, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">Selesai dan masuk tahap evaluasi</p>
            </article>

            <article className="db-ml-kpi">
              <div className="db-ml-kpi-top">
                <span>Training Gagal</span>
                <XCircle aria-hidden="true" />
              </div>
              <p className="db-ml-kpi-val">{formatNullableNumber(overview.training_jobs_failed, 'id-ID', '0')}</p>
              <p className="db-ml-kpi-note">Status failed atau cancelled di DB</p>
            </article>

            {overview.official_sources_total !== undefined ? (
              <article className="db-ml-kpi">
                <div className="db-ml-kpi-top">
                  <span>Sumber Resmi Terverifikasi</span>
                  <ShieldCheck aria-hidden="true" />
                </div>
                <p className="db-ml-kpi-val">
                  {formatNullableNumber(overview.official_sources_verified, 'id-ID', '0')} / {formatNullableNumber(overview.official_sources_total, 'id-ID', '0')}
                </p>
                <p className="db-ml-kpi-note">
                  {overview.official_sources_downloadable ?? 0} unduhan lisensi CC-BY, {overview.official_sources_manual_access ?? 0} akses manual
                </p>
              </article>
            ) : null}

            {overview.datasets_quality_pass !== undefined ? (
              <article className="db-ml-kpi">
                <div className="db-ml-kpi-top">
                  <span>Kualitas &amp; Provenance Data</span>
                  <Database aria-hidden="true" />
                </div>
                <p className="db-ml-kpi-val">
                  {overview.datasets_official ?? 0} OFFICIAL
                </p>
                <p className="db-ml-kpi-note">
                  Quality Pass: {overview.datasets_quality_pass ?? 0} · Warning: {overview.datasets_quality_warning ?? 0} · Fail: {overview.datasets_quality_fail ?? 0} · Fixture/Sim: {overview.datasets_fixture_or_simulated ?? 0}
                </p>
              </article>
            ) : null}
          </section>

          {/* B. Sector Monitoring (5 Sector Cards) */}
          <section className="db-panel" aria-labelledby="db-ml-sectors-title">
            <div className="db-panel-head">
              <h3 className="db-panel-title" id="db-ml-sectors-title">Monitoring Kesiapan Lima Sektor</h3>
              <span className="db-ml-meta">Sumber: MlReadinessService &amp; Registry Terpusat</span>
            </div>
            <div className="db-panel-body">
              <div className="db-ml-sector-grid">
                {payload.sectors.map((sec) => (
                  <article key={sec.sector} className="db-ml-sector-card">
                    <div className="db-ml-sector-head">
                      <div>
                        <h4>{sec.name}</h4>
                        <p className="db-ml-sector-targets">{sec.targets.join(', ')}</p>
                      </div>
                      <StatusPill value={sec.readiness_status} />
                    </div>
                    <dl className="db-ml-sector-stats">
                      <div>
                        <dt>Target kanonik</dt>
                        <dd>{sec.canonical_targets_count} ({sec.ready_targets_count} siap)</dd>
                      </div>
                      <div>
                        <dt>Dataset / Approved</dt>
                        <dd>{sec.datasets_total} / {sec.datasets_approved}</dd>
                      </div>
                      <div>
                        <dt>Model aktif</dt>
                        <dd>{sec.active_models_count}</dd>
                      </div>
                      <div>
                        <dt>Training terakhir</dt>
                        <dd>{sec.last_training_status}</dd>
                      </div>
                    </dl>
                    <p className="db-ml-sector-foot">
                      Pembaruan terakhir: {formatDateTime(sec.last_updated_at)}
                    </p>
                  </article>
                ))}
              </div>
            </div>
          </section>

          {/* C. Target-Level Monitoring (6 Canonical Targets Table) */}
          <section className="db-panel" aria-labelledby="db-ml-targets-title">
            <div className="db-panel-head">
              <h3 className="db-panel-title" id="db-ml-targets-title">Pemantauan Enam Target ML Kanonik</h3>
              <span className="db-ml-meta">Hanya model active terverifikasi execution policy</span>
            </div>
            <div className="db-panel-body">
              <div className="db-scroll">
                <table className="db-table">
                  <thead>
                    <tr>
                      <th scope="col">Target &amp; Sektor</th>
                      <th scope="col">Algoritma &amp; Pipeline</th>
                      <th scope="col">Kesiapan Data</th>
                      <th scope="col">Kesiapan Training</th>
                      <th scope="col">Kesiapan Evaluasi</th>
                      <th scope="col">Model Aktif</th>
                      <th scope="col">Kandidat &amp; Baseline</th>
                      <th scope="col">Execution Policy</th>
                      <th scope="col">Publikasi &amp; Eligibilitas</th>
                    </tr>
                  </thead>
                  <tbody>
                    {payload.targets.map((row) => (
                      <tr key={row.target}>
                        <td>
                          <div className="db-strong">{row.target}</div>
                          <div className="db-ml-cell-sub">{row.sector_name} ({row.target_name})</div>
                        </td>
                        <td>
                          <div>{row.algorithm}</div>
                          <div className="db-mono db-ml-cell-sub">v{row.pipeline_version}</div>
                        </td>
                        <td><StatusPill value={row.dataset_readiness} /></td>
                        <td><StatusPill value={row.training_readiness} /></td>
                        <td><StatusPill value={row.evaluation_readiness} /></td>
                        <td>
                          {row.active_model ? (
                            <div>
                              <span className="db-strong">{row.active_model.version}</span>
                              <div className="db-mono db-ml-cell-sub">SHA: {row.active_model.checksum_prefix}...</div>
                            </div>
                          ) : (
                            <span className="db-ml-cell-sub">Belum ada model aktif</span>
                          )}
                        </td>
                        <td>
                          {row.candidate_quality ? (
                            <div>
                              <div className="db-strong">
                                {row.candidate_quality.version.slice(0, 12)} ({row.candidate_quality.status})
                              </div>
                              {row.candidate_quality.dataset_classification ? (
                                <div className="db-mono db-ml-cell-sub">{row.candidate_quality.dataset_classification}</div>
                              ) : null}
                              {row.candidate_quality.baseline_summary ? (
                                <div className="db-ml-cell-sub">{row.candidate_quality.baseline_summary}</div>
                              ) : null}
                            </div>
                          ) : (
                            <span className="db-ml-cell-sub">Belum ada kandidat</span>
                          )}
                        </td>
                        <td><StatusPill value={row.execution_status} /></td>
                        <td>
                          <div>{row.publication_status}</div>
                          {row.publication_eligibility ? (
                            <div className="db-mono db-ml-cell-sub">{row.publication_eligibility}</div>
                          ) : null}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                {payload.targets.length === 0 ? (
                  <p className="db-empty">Tidak ada target kanonik yang cocok dengan filter yang dipilih.</p>
                ) : null}
              </div>
            </div>
          </section>

          {/* D. Visualisasi Nyata (Ditampilkan secara jujur bila data backend tersedia) */}
          <section className="db-ml-chart-grid" aria-label="Visualisasi distribusi data, lifecycle model, dan training">
            <article className="db-panel">
              <div className="db-panel-head">
                <h3 className="db-panel-title">Distribusi Dataset per Sektor</h3>
              </div>
              <div className="db-panel-body">
                {payload.charts.has_dataset_data ? (
                  <ul className="db-ml-bars" aria-label="Grafik dataset total dan disetujui per sektor">
                    {payload.charts.dataset_distribution_by_sector.map((item) => (
                      <li key={item.sector} className="db-ml-bar-row">
                        <div className="db-ml-bar-label">
                          <span>{item.name}</span>
                          <span className="db-mono">{item.total} total / {item.approved} approved</span>
                        </div>
                        <div className="db-ml-bar-track">
                          <div
                            className="db-ml-bar-fill"
                            style={{ width: `${Math.max(4, Math.round((item.total / maxDatasetSector) * 100))}%` }}
                          />
                          {item.approved > 0 ? (
                            <div
                              className="db-ml-bar-fill is-approved"
                              style={{ width: `${Math.max(4, Math.round((item.approved / maxDatasetSector) * 100))}%` }}
                            />
                          ) : null}
                        </div>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="db-ml-empty-chart">
                    Belum ada dataset yang diunggah atau disetujui untuk sektor mana pun. Grafik akan tampil otomatis setelah dataset tersedia.
                  </p>
                )}
              </div>
            </article>

            <article className="db-panel">
              <div className="db-panel-head">
                <h3 className="db-panel-title">Status Lifecycle Model Registry</h3>
              </div>
              <div className="db-panel-body">
                {payload.charts.has_model_data ? (
                  <ul className="db-ml-bars" aria-label="Grafik distribusi status lifecycle model">
                    {payload.charts.model_lifecycle_distribution.map((item) => (
                      <li key={item.status} className="db-ml-bar-row">
                        <div className="db-ml-bar-label">
                          <span>{item.label}</span>
                          <span className="db-mono">{item.count} versi</span>
                        </div>
                        <div className="db-ml-bar-track">
                          <div
                            className={`db-ml-bar-fill${item.status === 'active' ? ' is-approved' : ''}`}
                            style={{ width: `${item.count > 0 ? Math.max(4, Math.round((item.count / maxLifecycleCount) * 100)) : 0}%` }}
                          />
                        </div>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="db-ml-empty-chart">
                    Belum ada versi model yang tercatat di Model Registry. Grafik lifecycle tidak dibuat secara sintetis ketika database kosong.
                  </p>
                )}
              </div>
            </article>

            <article className="db-panel">
              <div className="db-panel-head">
                <h3 className="db-panel-title">Aktivitas Training Pipeline</h3>
              </div>
              <div className="db-panel-body">
                {payload.charts.has_training_data ? (
                  <ul className="db-ml-bars" aria-label="Grafik status aktivitas training">
                    {payload.charts.training_status_distribution.map((item) => (
                      <li key={item.status} className="db-ml-bar-row">
                        <div className="db-ml-bar-label">
                          <span>{item.label}</span>
                          <span className="db-mono">{item.count} job</span>
                        </div>
                        <div className="db-ml-bar-track">
                          <div
                            className={`db-ml-bar-fill${item.status === 'completed' ? ' is-approved' : item.status === 'failed' ? ' is-bad' : ''}`}
                            style={{ width: `${item.count > 0 ? Math.max(4, Math.round((item.count / maxTrainingCount) * 100)) : 0}%` }}
                          />
                        </div>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="db-ml-empty-chart">
                    Belum ada riwayat training job di database. Target tetap menunggu data pelatihan resmi sebelum model dapat dilatih.
                  </p>
                )}
              </div>
            </article>
          </section>

          {/* E. Training Activity & F. Read-Only Governance Monitoring */}
          <div className="db-ml-bottom-grid">
            <section className="db-panel" aria-labelledby="db-ml-jobs-title">
              <div className="db-panel-head">
                <h3 className="db-panel-title" id="db-ml-jobs-title">Riwayat Aktivitas Training ML</h3>
                <label className="db-ml-filter">
                  <span>Status job</span>
                  <select
                    aria-label="Filter status training job"
                    value={trainingStatusFilter}
                    onChange={(event) => {
                      const next = event.target.value;
                      setTrainingStatusFilter(next);
                      void loadTrainingPage(1, next);
                    }}
                  >
                    <option value="">Semua status</option>
                    <option value="running">Berjalan / Antrean</option>
                    <option value="completed">Selesai (completed)</option>
                    <option value="failed">Gagal / Dibatalkan</option>
                  </select>
                </label>
              </div>
              <div className="db-panel-body">
                <div className="db-scroll">
                  <table className="db-table">
                    <thead>
                      <tr>
                        <th scope="col">ID / UUID</th>
                        <th scope="col">Sektor &amp; Target</th>
                        <th scope="col">Algoritma</th>
                        <th scope="col">Status</th>
                        <th scope="col">Mulai &amp; Selesai</th>
                        <th scope="col">Durasi</th>
                        <th scope="col">Pengaju</th>
                      </tr>
                    </thead>
                    <tbody>
                      {trainingItems.map((job) => (
                        <tr key={job.id}>
                          <td className="db-mono">
                            #{job.id}
                            <div className="db-ml-cell-sub">{job.job_uuid.slice(0, 8)}...</div>
                          </td>
                          <td>
                            <div className="db-strong">{job.target}</div>
                            <div className="db-ml-cell-sub">{job.sector}</div>
                          </td>
                          <td>{job.algorithm}</td>
                          <td><StatusPill value={job.lifecycle_status || job.status} /></td>
                          <td>
                            <div>{formatDateTime(job.started_at)}</div>
                            <div className="db-ml-cell-sub">Selesai: {formatDateTime(job.completed_at)}</div>
                          </td>
                          <td className="db-mono">{formatDuration(job.duration_seconds)}</td>
                          <td>{job.requester_label}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                  {trainingItems.length === 0 ? (
                    <p className="db-empty">Belum ada training job yang tercatat pada database.</p>
                  ) : null}
                </div>
                {trainingMeta.last_page > 1 ? (
                  <div className="db-pager">
                    <p>Halaman {trainingMeta.current_page} dari {trainingMeta.last_page} ({trainingMeta.total} total job)</p>
                    <div>
                      <button
                        type="button"
                        className="db-btn"
                        disabled={pagingLoading || page <= 1}
                        onClick={() => void loadTrainingPage(page - 1)}
                        aria-label="Halaman training sebelumnya"
                      >
                        <ChevronLeft aria-hidden="true" />
                      </button>
                      <span>{page}</span>
                      <button
                        type="button"
                        className="db-btn"
                        disabled={pagingLoading || page >= trainingMeta.last_page}
                        onClick={() => void loadTrainingPage(page + 1)}
                        aria-label="Halaman training berikutnya"
                      >
                        <ChevronRight aria-hidden="true" />
                      </button>
                    </div>
                  </div>
                ) : null}
              </div>
            </section>

            <section className="db-panel" aria-labelledby="db-ml-gov-title">
              <div className="db-panel-head">
                <h3 className="db-panel-title" id="db-ml-gov-title">Governance Monitoring (Read-Only)</h3>
                <span className="db-ml-readonly-tag">
                  <Lock aria-hidden="true" />
                  <span>Hanya-baca</span>
                </span>
              </div>
              <div className="db-panel-body db-ml-gov-body">
                <dl className="db-kv-grid">
                  <div className="db-kv">
                    <dt>Menunggu Evaluasi</dt>
                    <dd>{payload.governance_summary.awaiting_evaluation}</dd>
                  </div>
                  <div className="db-kv">
                    <dt>Menunggu Approval</dt>
                    <dd>{payload.governance_summary.awaiting_approval}</dd>
                  </div>
                  <div className="db-kv">
                    <dt>Approved Siap Aktif</dt>
                    <dd>{payload.governance_summary.approved_versions}</dd>
                  </div>
                  <div className="db-kv">
                    <dt>Aktif Terverifikasi</dt>
                    <dd>{payload.governance_summary.active_versions}</dd>
                  </div>
                  <div className="db-kv">
                    <dt>Ditolak (Rejected)</dt>
                    <dd>{payload.governance_summary.rejected_versions}</dd>
                  </div>
                  <div className="db-kv">
                    <dt>Superseded / Retired</dt>
                    <dd>{payload.governance_summary.superseded_versions} / {payload.governance_summary.retired_versions}</dd>
                  </div>
                </dl>

                <div className="db-ml-gov-note" role="note">
                  <p>{payload.governance_summary.workspace_notice}</p>
                  {isAdminMl ? (
                    <Link to="/admin/ml" className="db-btn">
                      <span>Buka Workspace Admin ML</span>
                      <ArrowRight aria-hidden="true" />
                    </Link>
                  ) : null}
                </div>

                <div>
                  <h4 className="db-ml-subhead">Aktivitas Governance Terbaru</h4>
                  {payload.governance_summary.recent_events.length > 0 ? (
                    <ul className="db-ml-audit-list">
                      {payload.governance_summary.recent_events.map((evt) => (
                        <li key={evt.id} className="db-ml-audit-item">
                          <div>
                            <strong>{evt.action}</strong>
                            <span className="db-ml-cell-sub">
                              {evt.target ? `Target: ${evt.target}` : 'Sistem'}
                              {evt.model_version ? ` | Versi: ${evt.model_version}` : ''}
                              {` | Peran: ${evt.actor_role}`}
                            </span>
                          </div>
                          <span className="db-mono db-ml-cell-sub">{formatDateTime(evt.created_at)}</span>
                        </li>
                      ))}
                    </ul>
                  ) : (
                    <p className="db-ml-empty-chart">Belum ada aktivitas governance ML yang tercatat.</p>
                  )}
                </div>
              </div>
            </section>
          </div>
        </>
      ) : null}
    </section>
  );
}
