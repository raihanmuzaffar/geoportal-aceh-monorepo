import { useMemo, useState } from 'react';
import type { TrainingJob } from '../../services/mlAdminService';

type ClusterProfile = {
  cluster_id: number;
  cluster_name: string;
  interpretation_label?: string;
  interpretation_note?: string;
  count: number;
  wilayah?: string[];
  mean_features?: Record<string, number>;
  standardized_centroid?: Record<string, number>;
};

type CentroidScaleRow = {
  cluster_id: number;
  cluster_name: string;
  values: Record<string, number>;
};

type AssignmentRow = {
  cluster_id: number;
  cluster_name: string;
  centroid_distance: number;
  kode_wilayah?: string;
  nama_wilayah?: string;
  jumlah_penduduk?: number;
  kepadatan_penduduk_per_km2?: number;
  laju_pertumbuhan_penduduk_persen?: number;
  [key: string]: unknown;
};

type CandidateKEval = {
  k: number;
  valid: boolean;
  inertia: number | null;
  silhouette_score: number | null;
  davies_bouldin_index: number | null;
  calinski_harabasz_score: number | null;
  note: string | null;
};

const CLUSTER_COLORS = ['#1e4a3a', '#1677a8', '#8a4a20', '#12304a', '#159a9c', '#5c675f'];

function fmt(val: unknown): string {
  if (val === null || val === undefined || typeof val !== 'number' || !Number.isFinite(val)) {
    return 'Tidak tersedia';
  }
  return val.toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

export default function KMeansExperimentPanel({ job }: { job: TrainingJob }) {
  const [centroidScale, setCentroidScale] = useState<'original' | 'standardized'>('original');
  const [xAxis, setXAxis] = useState<string>('jumlah_penduduk');
  const [yAxis, setYAxis] = useState<string>('kepadatan_penduduk_per_km2');

  const result = (job.result ?? {}) as Record<string, unknown>;
  const metrics = useMemo(() => (result.metrics ?? {}) as Record<string, unknown>, [result.metrics]);
  const params = (result.parameters ?? job.candidate_model_version?.parameters ?? {}) as Record<string, unknown>;
  const deps = (result.dependency_versions ?? {}) as Record<string, unknown>;

  const clusterProfiles = useMemo(
    () => (Array.isArray(metrics.cluster_profiles) ? (metrics.cluster_profiles as ClusterProfile[]) : []),
    [metrics.cluster_profiles],
  );
  const centroidsOriginal = useMemo(
    () => (Array.isArray(metrics.centroids_original) ? (metrics.centroids_original as CentroidScaleRow[]) : []),
    [metrics.centroids_original],
  );
  const centroidsStandardized = Array.isArray(metrics.centroids_standardized)
    ? (metrics.centroids_standardized as CentroidScaleRow[])
    : [];
  const assignments = useMemo(
    () => (Array.isArray(metrics.assignments) ? (metrics.assignments as AssignmentRow[]) : []),
    [metrics.assignments],
  );
  const candidateKEvals = Array.isArray(metrics.candidate_k_evaluations)
    ? (metrics.candidate_k_evaluations as CandidateKEval[])
    : [];
  const metricNotes = Array.isArray(metrics.metric_notes)
    ? (metrics.metric_notes as string[])
    : [];

  const featureNames = useMemo(() => {
    const first = centroidsOriginal[0]?.values ?? clusterProfiles[0]?.mean_features;
    return first ? Object.keys(first) : ['jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'];
  }, [centroidsOriginal, clusterProfiles]);

  const activeXAxis = featureNames.includes(xAxis) ? xAxis : (featureNames[0] ?? xAxis);
  const activeYAxis = featureNames.includes(yAxis)
    ? yAxis
    : (featureNames.find((f) => f !== activeXAxis) ?? featureNames[0] ?? yAxis);

  const scatterData = useMemo(() => {
    if (assignments.length === 0) return null;
    const xs = assignments.map((r) => Number(r[activeXAxis])).filter(Number.isFinite);
    const ys = assignments.map((r) => Number(r[activeYAxis])).filter(Number.isFinite);
    if (xs.length === 0 || ys.length === 0) return null;
    const minX = Math.min(...xs);
    const maxX = Math.max(...xs);
    const minY = Math.min(...ys);
    const maxY = Math.max(...ys);
    const spanX = maxX - minX || 1;
    const spanY = maxY - minY || 1;
    return { minX, maxX, minY, maxY, spanX, spanY };
  }, [assignments, activeXAxis, activeYAxis]);

  const activeCentroids = centroidScale === 'original' ? centroidsOriginal : centroidsStandardized;
  const totalRegions = assignments.length || clusterProfiles.reduce((acc, p) => acc + (p.count || 0), 0);
  const coverage = (metrics.regency_coverage ?? null) as {
    observed_regions?: number;
    expected_aceh_regions?: number | null;
    complete_23_regencies?: boolean | null;
    coverage_note?: string;
  } | null;

  return (
    <article className="db-panel ml-admin-detail-wide" aria-label={`Detail eksperimen job ${job.job_uuid}`}>
      <div className="db-panel-head">
        <div>
          <h2 className="db-panel-title">
            Detail Eksperimen & Evaluasi: Job #{job.id} ({job.job_uuid})
          </h2>
          <p className="ml-admin-meta-line">
            Model candidate: {String(result.candidate_id ?? job.candidate_model_version?.version ?? 'Belum tersedia')} · Checksum artefak: {String(result.checksum ?? job.candidate_model_version?.checksum ?? 'Belum tersedia')}
          </p>
        </div>
      </div>

      <div className="db-panel-body ml-admin-stack">
        <dl className="ml-admin-metadata">
          <div><dt>Dataset checksum</dt><dd className="ml-admin-code">{String(result.dataset_checksum ?? params.dataset_checksum ?? 'Belum tersedia')}</dd></div>
          <div><dt>Parameter</dt><dd className="ml-admin-code">{JSON.stringify(params)}</dd></div>
          <div><dt>Seed & Runtime</dt><dd>Seed {String(params.random_state ?? '42')} · Python {String(deps.python ?? '-')} · scikit-learn {String(deps.scikit_learn ?? '-')}</dd></div>
          <div><dt>Durasi training</dt><dd>{job.duration_seconds !== null && job.duration_seconds !== undefined ? `${job.duration_seconds} detik` : result.training_duration_ms ? `${String(result.training_duration_ms)} ms` : 'Belum tercatat'}</dd></div>
        </dl>

        {coverage ? (
          <p className="ml-admin-meta-line">
            <strong>Wilayah pada dataset:</strong> {coverage.observed_regions ?? totalRegions}
            {typeof coverage.expected_aceh_regions === 'number'
              ? ` dari ${coverage.expected_aceh_regions} kabupaten/kota Aceh${coverage.complete_23_regencies ? ' (lengkap).' : ' (belum lengkap).'}`
              : `. ${coverage.coverage_note ?? 'Kelengkapan cakupan Aceh belum diverifikasi.'}`}
          </p>
        ) : null}

        {typeof metrics.scientific_note === 'string' ? (
          <p className="ml-admin-meta-line"><strong>Catatan interpretasi:</strong> {metrics.scientific_note}</p>
        ) : null}

        {metricNotes.length > 0 ? (
          <div className="ml-admin-alert" data-tone="warning">
            <span>{metricNotes.join(' ')}</span>
          </div>
        ) : null}

        <div className="ml-admin-kpi-grid" aria-label="Metrik evaluasi K-Means">
          <div className="ml-admin-subbox">
            <strong>Inertia (SSE)</strong>
            <p className="ml-admin-kpi-value">{fmt(metrics.inertia)}</p>
          </div>
          <div className="ml-admin-subbox">
            <strong>Silhouette Score</strong>
            <p className="ml-admin-kpi-value">{fmt(metrics.silhouette_score)}</p>
          </div>
          <div className="ml-admin-subbox">
            <strong>Davies-Bouldin Index</strong>
            <p className="ml-admin-kpi-value">{fmt(metrics.davies_bouldin_index)}</p>
          </div>
          <div className="ml-admin-subbox">
            <strong>Calinski-Harabasz / Stabilitas ARI</strong>
            <p className="ml-admin-kpi-value">{fmt(metrics.calinski_harabasz_score)} / {fmt(metrics.mean_ari)}</p>
          </div>
        </div>

        {clusterProfiles.length > 0 ? (
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Distribusi Anggota & Ringkasan Karakteristik Cluster</h3>
            <div className="ml-admin-stack">
              {clusterProfiles.map((profile, idx) => {
                const pct = totalRegions > 0 ? Math.round((profile.count / totalRegions) * 100) : 0;
                const color = CLUSTER_COLORS[profile.cluster_id % CLUSTER_COLORS.length];
                return (
                  <div key={`${profile.cluster_id}-${idx}`} className="ml-cluster-dist-row">
                    <div className="ml-cluster-dist-head">
                      <span><strong>{profile.cluster_name}</strong> ({profile.count} wilayah, {pct}%)</span>
                      <span className="ml-admin-meta-line">{profile.wilayah?.join(', ')}</span>
                    </div>
                    <div className="ml-bar-track" aria-hidden="true">
                      <div className="ml-bar-fill" style={{ width: `${pct}%`, backgroundColor: color }} />
                    </div>
                  </div>
                );
              })}
            </div>
          </div>
        ) : null}

        {scatterData && assignments.length > 0 ? (
          <div className="ml-admin-subbox">
            <div className="ml-admin-sector-head">
              <h3 className="ml-admin-subheading">Scatter Plot Fitur Wilayah per Cluster</h3>
              <div className="ml-admin-filter-bar">
                <label className="ml-admin-inline-filter">
                  <span>Sumbu X</span>
                  <select value={activeXAxis} onChange={(e) => setXAxis(e.target.value)}>
                    {featureNames.map((f) => <option key={f} value={f}>{f}</option>)}
                  </select>
                </label>
                <label className="ml-admin-inline-filter">
                  <span>Sumbu Y</span>
                  <select value={activeYAxis} onChange={(e) => setYAxis(e.target.value)}>
                    {featureNames.map((f) => <option key={f} value={f}>{f}</option>)}
                  </select>
                </label>
              </div>
            </div>
            <figure className="ml-scatter-wrap">
              <svg viewBox="0 0 640 280" className="ml-scatter-svg" role="img" aria-label={`Scatter plot ${activeXAxis} vs ${activeYAxis}`}>
                <line x1="56" y1="240" x2="616" y2="240" stroke="#8a948c" strokeWidth="1" />
                <line x1="56" y1="20" x2="56" y2="240" stroke="#8a948c" strokeWidth="1" />
                {assignments.map((row, idx) => {
                  const xv = Number(row[activeXAxis]);
                  const yv = Number(row[activeYAxis]);
                  if (!Number.isFinite(xv) || !Number.isFinite(yv)) return null;
                  const cx = 66 + ((xv - scatterData.minX) / scatterData.spanX) * 535;
                  const cy = 230 - ((yv - scatterData.minY) / scatterData.spanY) * 200;
                  const color = CLUSTER_COLORS[row.cluster_id % CLUSTER_COLORS.length];
                  return (
                    <g key={`${row.kode_wilayah ?? idx}`}>
                      <circle cx={cx} cy={cy} r={6} fill={color} fillOpacity={0.85} stroke="#ffffff" strokeWidth={1.5}>
                        <title>{`${row.nama_wilayah ?? row.kode_wilayah ?? ''}: Cluster ${row.cluster_id + 1} (${activeXAxis}=${fmt(xv)}, ${activeYAxis}=${fmt(yv)})`}</title>
                      </circle>
                      <text x={cx + 8} y={cy + 3} fontSize="9.5" fill="#18211c">
                        {row.nama_wilayah ? String(row.nama_wilayah).replace(/^Kabupaten |^Kota /, '') : String(row.kode_wilayah ?? '')}
                      </text>
                    </g>
                  );
                })}
                <text x="336" y="268" textAnchor="middle" fontSize="11" fill="#46534b">{activeXAxis}</text>
                <text x="16" y="130" textAnchor="middle" fontSize="11" fill="#46534b" transform="rotate(-90 16 130)">{activeYAxis}</text>
              </svg>
              <figcaption className="ml-admin-meta-line">
                Plot sebaran observasi berdasarkan nilai fitur aktual ({activeXAxis} vs {activeYAxis}) pada {assignments.length} titik observasi.
              </figcaption>
            </figure>
          </div>
        ) : null}

        {activeCentroids.length > 0 ? (
          <div className="ml-admin-subbox">
            <div className="ml-admin-sector-head">
              <h3 className="ml-admin-subheading">Perbandingan Centroid Cluster</h3>
              <div className="ml-admin-actions">
                <button
                  type="button"
                  className="db-btn"
                  data-variant={centroidScale === 'original' ? 'dark' : undefined}
                  onClick={() => setCentroidScale('original')}
                >
                  Skala Asli
                </button>
                <button
                  type="button"
                  className="db-btn"
                  data-variant={centroidScale === 'standardized' ? 'dark' : undefined}
                  onClick={() => setCentroidScale('standardized')}
                >
                  Skala Terstandarisasi
                </button>
              </div>
            </div>
            <div className="ml-admin-table-wrap">
              <table className="db-table">
                <thead>
                  <tr>
                    <th>Cluster</th>
                    {featureNames.map((f) => <th key={f}>{f}</th>)}
                  </tr>
                </thead>
                <tbody>
                  {activeCentroids.map((row) => (
                    <tr key={row.cluster_id}>
                      <td><strong>{row.cluster_name}</strong></td>
                      {featureNames.map((f) => <td key={f}>{fmt(row.values[f])}</td>)}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        ) : null}

        {candidateKEvals.length > 0 ? (
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Evaluasi Kandidat Jumlah Cluster (K=2..6)</h3>
            <p className="ml-admin-meta-line">
              Evaluasi multi-K hanya untuk pembandingan; sistem tidak memilih model aktif secara otomatis berdasarkan satu metrik.
            </p>
            <div className="ml-admin-table-wrap">
              <table className="db-table">
                <thead>
                  <tr>
                    <th>K</th>
                    <th>Inertia</th>
                    <th>Silhouette</th>
                    <th>Davies-Bouldin</th>
                    <th>Calinski-Harabasz</th>
                    <th>Catatan</th>
                  </tr>
                </thead>
                <tbody>
                  {candidateKEvals.map((item) => (
                    <tr key={item.k}>
                      <td>K={item.k}</td>
                      <td>{fmt(item.inertia)}</td>
                      <td>{fmt(item.silhouette_score)}</td>
                      <td>{fmt(item.davies_bouldin_index)}</td>
                      <td>{fmt(item.calinski_harabasz_score)}</td>
                      <td>{item.note ?? (item.valid ? 'Valid' : 'Tidak valid')}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        ) : null}

        {assignments.length > 0 ? (
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Tabel Wilayah & Assignment Cluster</h3>
            <div className="ml-admin-table-wrap">
              <table className="db-table">
                <thead>
                  <tr>
                    <th>Kode</th>
                    <th>Wilayah</th>
                    <th>Kelompok</th>
                    {featureNames.map((f) => <th key={f}>{f}</th>)}
                    <th>Jarak Centroid</th>
                  </tr>
                </thead>
                <tbody>
                  {assignments.map((row, idx) => (
                    <tr key={`${row.kode_wilayah ?? idx}`}>
                      <td className="ml-admin-code">{row.kode_wilayah ?? '-'}</td>
                      <td>{row.nama_wilayah ?? '-'}</td>
                      <td>{row.cluster_name}</td>
                      {featureNames.map((f) => <td key={f}>{fmt(row[f])}</td>)}
                      <td>{fmt(row.centroid_distance)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        ) : null}

        {(metrics.outlier_diagnostics || metrics.stability_summary || metrics.non_ordinal_note || metrics.unit_comparability_note || metrics.denominator_verification || metrics.privacy_summary) ? (
          <div className="ml-admin-subbox ml-admin-stack" aria-label="Diagnostik K-Means Outlier Stabilitas dan Privasi">
            <h3 className="ml-admin-subheading">Diagnostik Stabilitas, Outlier &amp; Kepatuhan Domain</h3>
            <dl className="ml-admin-metadata">
              {typeof metrics.stability_summary === 'object' && metrics.stability_summary !== null ? (
                <div>
                  <dt>Stabilitas Multi-Seed (ARI)</dt>
                  <dd>{String((metrics.stability_summary as Record<string, unknown>).note ?? '')}</dd>
                </div>
              ) : null}
              {typeof metrics.outlier_diagnostics === 'object' && metrics.outlier_diagnostics !== null ? (
                <div>
                  <dt>Diagnostik Outlier</dt>
                  <dd>{String((metrics.outlier_diagnostics as Record<string, unknown>).sensitivity_note ?? '')}</dd>
                </div>
              ) : null}
              {typeof metrics.unit_comparability_note === 'string' ? (
                <div>
                  <dt>Komparabilitas Satuan Pertanian</dt>
                  <dd>{metrics.unit_comparability_note}</dd>
                </div>
              ) : null}
              {typeof metrics.denominator_verification === 'object' && metrics.denominator_verification !== null ? (
                <div>
                  <dt>Verifikasi Penyebut Kesehatan</dt>
                  <dd>{String((metrics.denominator_verification as Record<string, unknown>).note ?? '')}</dd>
                </div>
              ) : null}
              {typeof metrics.privacy_summary === 'object' && metrics.privacy_summary !== null ? (
                <div>
                  <dt>Kepatuhan Privasi (Zero PII)</dt>
                  <dd>{String((metrics.privacy_summary as Record<string, unknown>).note ?? '')}</dd>
                </div>
              ) : null}
              {typeof metrics.non_ordinal_note === 'string' ? (
                <div>
                  <dt>Prinsip Non-Ordinal</dt>
                  <dd>{metrics.non_ordinal_note}</dd>
                </div>
              ) : null}
            </dl>
          </div>
        ) : null}
      </div>
    </article>
  );
}
