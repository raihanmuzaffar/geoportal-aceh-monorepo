import { useCallback, useEffect, useState } from 'react';
import { RefreshCw } from 'lucide-react';
import { IS_DEMO_MODE } from '../../config/appMode';
import {
  mlAdminService,
  type LatestSectorMlResult,
  type PredictionRow,
} from '../../services/mlAdminService';
import { classifyApiError } from '../../services/serviceHelpers';
import { useRBAC } from '../../utils/rbac';
import ErrorBoundary from '../ui/ErrorBoundary';

type SectorSlug = 'kependudukan' | 'pendidikan' | 'kesehatan' | 'pertanian' | 'kebencanaan';

function formatPredictionSummary(row: PredictionRow): string {
  const out = row.output;
  if (!out || typeof out !== 'object' || Array.isArray(out)) {
    return 'Output belum tersedia';
  }
  if (typeof out.cluster_name === 'string' && out.cluster_name.trim() !== '') {
    return typeof out.interpretation_label === 'string' && out.interpretation_label.trim() !== ''
      ? `${out.cluster_name} (${out.interpretation_label})`
      : out.cluster_name;
  }
  if (typeof out.risk_category === 'string' && out.risk_category.trim() !== '') {
    return `${out.risk_category} (kepercayaan ${String(out.confidence ?? 'tidak tersedia')})`;
  }
  if (typeof out.predicted_category === 'string' && out.predicted_category.trim() !== '') {
    return `${out.predicted_category} (kepercayaan ${String(out.confidence ?? 'tidak tersedia')})`;
  }
  if (typeof out.predicted_value === 'number' && Number.isFinite(out.predicted_value)) {
    return `${out.predicted_value} ${String(out.unit ?? '')}`.trim();
  }
  if (typeof out.hotspot_label === 'string' && out.hotspot_label.trim() !== '') {
    return out.hotspot_label;
  }
  if (Array.isArray(out.forecast)) {
    return `${out.forecast.length} periode proyeksi`;
  }
  const serialized = JSON.stringify(out);
  return serialized && serialized !== '{}' ? serialized : 'Output belum tersedia';
}

function SectorMlPanelContent({
  sector,
  target,
  title,
}: {
  sector: SectorSlug;
  target?: string;
  title: string;
}) {
  const { isAdminMl, isUser } = useRBAC();
  const [loading, setLoading] = useState(!IS_DEMO_MODE && !isUser);
  const [result, setResult] = useState<LatestSectorMlResult | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [errorKind, setErrorKind] = useState<string | null>(null);
  const [reloadSeq, setReloadSeq] = useState(0);

  const retry = useCallback(() => {
    setReloadSeq((prev) => prev + 1);
  }, []);

  useEffect(() => {
    if (IS_DEMO_MODE || isUser) {
      setLoading(false);
      setResult(null);
      setError(null);
      setErrorKind(null);
      return;
    }
    let cancelled = false;
    setLoading(true);
    setError(null);
    setErrorKind(null);

    mlAdminService
      .latestResults(sector, target)
      .then((data) => {
        if (!cancelled) {
          setResult(data);
          setError(null);
          setErrorKind(null);
        }
      })
      .catch((caught: unknown) => {
        if (!cancelled) {
          const classified = classifyApiError(caught);
          setResult(null);
          setError(classified.message);
          setErrorKind(classified.kind);
        }
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, [sector, target, reloadSeq, isUser]);

  if (IS_DEMO_MODE) return null;

  const predictions = Array.isArray(result?.predictions) ? result.predictions : [];
  const statusTone = error ? 'danger' : result ? 'success' : 'neutral';
  const statusText = loading
    ? 'Memuat status'
    : error
      ? errorKind === 'schema'
        ? 'Schema belum siap'
        : errorKind === 'forbidden'
          ? 'Akses ditolak'
          : 'Gagal memuat'
      : result
        ? `Model v${result.model_version?.version ?? result.job_id}`
        : 'Model belum aktif';

  return (
    <section className="db-panel mt-4" aria-label={title}>
      <div className="db-panel-head">
        <h2 className="db-panel-title">{title}</h2>
        <span className="db-status" data-tone={statusTone}>
          {statusText}
        </span>
      </div>
      <div className="db-panel-body">
        {loading ? (
          <div role="status" className="space-y-2.5">
            <p className="m-0 text-sm text-neutral-600">
              Memeriksa hasil prediksi model aktif...
            </p>
            <span className="db-skel" style={{ width: '55%' }} aria-hidden="true" />
            <span className="db-skel" style={{ width: '80%' }} aria-hidden="true" />
          </div>
        ) : error ? (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 text-sm">
            <div>
              <p className="m-0 font-semibold text-neutral-800">
                {errorKind === 'schema'
                  ? 'Schema basis data ML belum siap'
                  : errorKind === 'forbidden'
                    ? 'Akses ke hasil model ditolak'
                    : 'Hasil model tidak dapat dimuat'}
              </p>
              <p className="m-0 text-rose-700">{error}</p>
            </div>
            {errorKind !== 'forbidden' ? (
              <button type="button" className="db-btn" onClick={retry}>
                <RefreshCw aria-hidden="true" />
                Coba lagi
              </button>
            ) : null}
          </div>
        ) : !result ? (
          <p className="m-0 text-sm text-neutral-600">
            Belum ada hasil prediksi tersimpan dari model terlatih untuk sektor {sector}.
            {isAdminMl
              ? ' Kelola dataset, training, dan aktivasi melalui Dashboard Admin ML.'
              : ' Hasil akan tampil setelah model sektor ini dilatih, diaktifkan, dan dijalankan.'}
          </p>
        ) : (
          <div className="space-y-3 text-sm">
            <p className="m-0 text-neutral-700">
              Job #{result.job_id} ({result.task_type || sector}) · Periode {result.period || 'Belum tersedia'} ·{' '}
              {predictions.length} entri hasil · Framework {result.model_version?.framework || 'Belum tersedia'}
            </p>
            {predictions.length === 0 ? (
              <p className="m-0 rounded-lg border border-dashed border-neutral-200 p-4 text-neutral-600">
                Job #{result.job_id} telah selesai, tetapi belum memiliki baris hasil prediksi per wilayah.
              </p>
            ) : (
              <div className="overflow-x-auto rounded-lg border border-neutral-200">
                <table className="db-table">
                  <thead>
                    <tr>
                      <th>Wilayah</th>
                      <th>Jenis</th>
                      <th>Hasil utama</th>
                    </tr>
                  </thead>
                  <tbody>
                    {predictions.slice(0, 8).map((row) => (
                      <tr key={row.id}>
                        <td>{row.region_name || row.region_code || 'Wilayah'}</td>
                        <td>{row.prediction_type || 'Prediksi'}</td>
                        <td>{formatPredictionSummary(row)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        )}
      </div>
    </section>
  );
}

export default function SectorMlPanel({
  sector,
  target,
  title = 'Hasil Model ML Aktif',
}: {
  sector: SectorSlug;
  target?: string;
  title?: string;
}) {
  return (
    <ErrorBoundary
      resetKey={`${sector}:${target ?? ''}`}
      title={title}
      description={`Panel hasil ML untuk sektor ${sector} mengalami kendala tampilan.`}
    >
      <SectorMlPanelContent sector={sector} target={target} title={title} />
    </ErrorBoundary>
  );
}
