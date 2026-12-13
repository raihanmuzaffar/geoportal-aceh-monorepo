import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { BrainCircuit, RefreshCw } from 'lucide-react';
import {
  publicIntelligenceService,
  type PublishedPublicationSummary,
} from '../../services/publicIntelligenceService';
import { sanitizeErrorMessage } from '../../utils/formatters';

function formatDate(value: string | null): string {
  if (!value) return 'Tanggal publikasi belum tercantum';
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  });
}

export default function LatestPublishedMl({
  title = 'Hasil ML terpublikasi',
  limit = 3,
}: {
  title?: string;
  limit?: number;
}) {
  const [items, setItems] = useState<PublishedPublicationSummary[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [reload, setReload] = useState(0);

  const retry = useCallback(() => setReload((value) => value + 1), []);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setError('');

    publicIntelligenceService
      .getPublications({ per_page: limit }, controller.signal)
      .then((result) => {
        if (controller.signal.aborted) return;
        setItems(result.items);
      })
      .catch((caught: unknown) => {
        if (controller.signal.aborted) return;
        setItems([]);
        setError(sanitizeErrorMessage(caught, 'Gagal memuat hasil ML terpublikasi'));
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false);
      });

    return () => controller.abort();
  }, [limit, reload]);

  return (
    <section className="db-panel" aria-label={title}>
      <div className="db-panel-head">
        <h2 className="db-panel-title">{title}</h2>
        <Link to="/analitik" className="text-xs font-medium text-azure underline-offset-4 hover:underline">
          Buka analitik publik
        </Link>
      </div>
      <div className="db-panel-body">
        {loading ? (
          <div className="space-y-2" role="status" aria-label="Memuat hasil ML terpublikasi">
            {[0, 1].map((row) => (
              <span key={row} className="db-skel block" style={{ width: row === 0 ? '65%' : '85%' }} aria-hidden="true" />
            ))}
          </div>
        ) : error ? (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 text-sm">
            <p className="m-0 text-rose-700">{error}</p>
            <button type="button" className="db-btn" onClick={retry}>
              <RefreshCw aria-hidden="true" />
              Coba lagi
            </button>
          </div>
        ) : items.length === 0 ? (
          <div className="flex items-start gap-2.5 text-sm text-neutral-600">
            <BrainCircuit className="mt-0.5 h-4 w-4 shrink-0 text-neutral-400" aria-hidden="true" />
            <p className="m-0">
              Belum ada hasil ML yang dipublikasikan. Hasil akan tampil setelah model diverifikasi dan
              publikasinya disetujui.
            </p>
          </div>
        ) : (
          <ul className="m-0 divide-y divide-neutral-100 p-0">
            {items.map((item) => (
              <li key={item.publication_uuid} className="flex flex-col gap-1 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                <div className="min-w-0">
                  <p className="m-0 text-sm font-semibold text-neutral-900">{item.title}</p>
                  <p className="m-0 mt-0.5 text-xs text-neutral-500">
                    {item.sector_name} · {item.target_name} · {item.algorithm} · Periode {item.data_period}
                  </p>
                </div>
                <div className="flex shrink-0 items-center gap-3 text-xs text-neutral-500">
                  <span>{formatDate(item.published_at)}</span>
                  <Link
                    to={`/analitik/${item.sector}`}
                    className="font-medium text-azure underline-offset-4 hover:underline"
                  >
                    Detail
                  </Link>
                </div>
              </li>
            ))}
          </ul>
        )}
      </div>
    </section>
  );
}
