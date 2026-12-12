import { Link } from 'react-router-dom';
import StatusTag from '../ui/StatusTag';
import type { PublishedPublicationSummary } from '../../services/publicIntelligenceService';
import { formatNullableNumber } from '../../utils/formatters';

function formatPublishedDate(iso: string | null | undefined): string {
  if (!iso) return 'Belum tercantum';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' });
}

function classifyAnalysisNature(pub: PublishedPublicationSummary): {
  kind: 'clustering' | 'forecast' | 'classification';
  badge: string;
} {
  const t = (pub.task_type || '').toLowerCase();
  const target = (pub.target || '').toLowerCase();
  if (t === 'forecasting' || target === 'population_forecast') {
    return { kind: 'forecast', badge: 'Forecast Deret Waktu (SARIMAX)' };
  }
  if (t === 'clustering' || target.includes('cluster')) {
    return { kind: 'clustering', badge: 'Clustering Eksploratif (K-Means)' };
  }
  if (target === 'disaster_risk_classification' || pub.sector === 'kebencanaan') {
    return { kind: 'classification', badge: 'Klasifikasi Risiko Historis' };
  }
  return { kind: 'classification', badge: 'Pemodelan Indikator (Random Forest)' };
}

function normalizeImportanceEntries(raw: unknown): Array<{ feature: string; weight: number }> {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return [];
  return Object.entries(raw as Record<string, unknown>)
    .map(([feature, val]) => ({
      feature,
      weight: typeof val === 'number' && Number.isFinite(val) ? val : 0,
    }))
    .filter((row) => row.weight > 0)
    .sort((a, b) => b.weight - a.weight)
    .slice(0, 6);
}

export default function PublishedAnalysisCard({
  publication,
  showDetailLink = true,
  compact = false,
}: {
  publication: PublishedPublicationSummary;
  showDetailLink?: boolean;
  compact?: boolean;
}) {
  const nature = classifyAnalysisNature(publication);
  const evalSummary = publication.evaluation_summary ?? {};
  const importance = normalizeImportanceEntries(
    evalSummary.feature_importance ?? evalSummary.feature_importances,
  );
  const maxImportance = importance[0]?.weight ?? 1;
  const forecastSeries = Array.isArray(publication.public_payload?.series)
    ? (publication.public_payload.series as Array<Record<string, unknown>>)
    : [];
  const centroids = Array.isArray(evalSummary.centroids)
    ? (evalSummary.centroids as Array<Record<string, unknown>>)
    : [];

  return (
    <article className="rounded border border-line bg-surface p-5 md:p-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="text-xs font-semibold text-ink-2">
            {publication.sector_name} · {nature.badge}
          </p>
          <h3 className="mt-1 font-display text-xl text-ink">{publication.title}</h3>
        </div>
        <StatusTag status="available">PUBLISHED</StatusTag>
      </div>

      <p className="mt-3 max-w-prose text-sm leading-relaxed text-ink-2">{publication.summary}</p>

      <dl className="mt-4 grid gap-3 border-y border-line py-4 text-xs sm:grid-cols-2 lg:grid-cols-4">
        <div>
          <dt className="text-ink-3">Algoritma &amp; Target</dt>
          <dd className="mt-1 font-semibold text-ink">
            {publication.algorithm} ({publication.target})
          </dd>
        </div>
        <div>
          <dt className="text-ink-3">Periode Data</dt>
          <dd className="mt-1 font-semibold text-ink">{publication.data_period}</dd>
        </div>
        <div>
          <dt className="text-ink-3">Sumber Data</dt>
          <dd className="mt-1 font-semibold text-ink">{publication.data_source}</dd>
        </div>
        <div>
          <dt className="text-ink-3">Tanggal Publikasi</dt>
          <dd className="mt-1 font-semibold text-ink">
            {formatPublishedDate(publication.published_at)}
          </dd>
        </div>
      </dl>

      {!compact && (
        <div className="mt-4 space-y-4">
          <div className="grid gap-4 md:grid-cols-2">
            <div className="rounded border border-line bg-paper p-3">
              <p className="text-xs font-semibold text-ink">Metodologi</p>
              <p className="mt-1 text-xs leading-relaxed text-ink-2">{publication.methodology}</p>
            </div>
            <div className="rounded border border-earth-soft bg-paper p-3">
              <p className="text-xs font-semibold text-earth">Keterbatasan &amp; Disclaimer</p>
              <p className="mt-1 text-xs leading-relaxed text-ink-2">{publication.limitations}</p>
            </div>
          </div>

          {nature.kind === 'clustering' && centroids.length > 0 && (
            <div>
              <p className="text-xs font-semibold text-ink">Ringkasan Centroid / Klaster</p>
              <div className="mt-2 grid gap-2 sm:grid-cols-3">
                {centroids.map((c, idx) => (
                  <div key={idx} className="rounded border border-line bg-surface-soft px-3 py-2 text-xs">
                    <span className="font-semibold text-ink">
                      Cluster {String(c.cluster_id ?? idx)}
                    </span>
                    {c.label ? <span className="mt-0.5 block text-ink-2">{String(c.label)}</span> : null}
                  </div>
                ))}
              </div>
            </div>
          )}

          {nature.kind === 'forecast' && forecastSeries.length > 0 && (
            <div>
              <p className="text-xs font-semibold text-ink">
                Seri Proyeksi SARIMAX ({String(evalSummary.historical_period ?? 'Historis')} ke{' '}
                {String(evalSummary.forecast_period ?? publication.data_period)})
              </p>
              <div className="mt-2 overflow-x-auto border border-line">
                <table className="w-full border-collapse text-left text-xs">
                  <thead className="bg-surface-soft">
                    <tr>
                      <th scope="col" className="px-3 py-2 font-semibold text-ink-2">Tahun</th>
                      <th scope="col" className="px-3 py-2 font-semibold text-ink-2">Proyeksi</th>
                      <th scope="col" className="px-3 py-2 font-semibold text-ink-2">Interval Bawah - Atas</th>
                    </tr>
                  </thead>
                  <tbody>
                    {forecastSeries.map((pt, idx) => (
                      <tr key={idx} className="border-t border-line">
                        <td data-numeric className="px-3 py-2 font-semibold text-ink">
                          {String(pt.year ?? pt.period ?? '-')}
                        </td>
                        <td data-numeric className="px-3 py-2 text-ink">
                          {formatNullableNumber(typeof pt.forecast === 'number' ? pt.forecast : null)}
                        </td>
                        <td data-numeric className="px-3 py-2 text-ink-2">
                          {typeof pt.lower === 'number' && typeof pt.upper === 'number'
                            ? `${formatNullableNumber(pt.lower)} - ${formatNullableNumber(pt.upper)}`
                            : 'Tidak tersedia'}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          )}

          {importance.length > 0 && (
            <div>
              <p className="text-xs font-semibold text-ink">Feature Importance Model</p>
              <ul className="mt-2 space-y-2">
                {importance.map((row) => (
                  <li key={row.feature} className="text-xs">
                    <div className="flex items-center justify-between gap-2 text-ink-2">
                      <span>{row.feature}</span>
                      <span data-numeric className="font-semibold text-ink">
                        {(row.weight * 100).toFixed(1)}%
                      </span>
                    </div>
                    <div className="mt-1 h-2 overflow-hidden rounded bg-surface-soft">
                      <div
                        className="h-full bg-forest"
                        style={{ width: `${Math.max(4, Math.round((row.weight / maxImportance) * 100))}%` }}
                      />
                    </div>
                  </li>
                ))}
              </ul>
            </div>
          )}

          {nature.kind === 'classification' && publication.sector === 'kebencanaan' && (
            <p className="rounded border border-line bg-paper px-3 py-2 text-xs text-ink-2">
              Peringatan anti-leakage &amp; operasional: Fitur model mengecualikan dampak pasca-kejadian; hasil ini bersifat pendukung historis dan bukan peringatan resmi bencana.
            </p>
          )}
        </div>
      )}

      {showDetailLink && (
        <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-line pt-3 text-xs">
          <span className="text-ink-3">
            Model v{publication.model_version.version ?? 'terverifikasi'} · Pipeline v{publication.pipeline_version}
          </span>
          <Link
            to={`/analitik/${publication.sector}`}
            className="inline-flex min-h-11 items-center font-semibold text-forest underline-offset-4 hover:underline"
          >
            Buka analitik {publication.sector_name}
          </Link>
        </div>
      )}
    </article>
  );
}
