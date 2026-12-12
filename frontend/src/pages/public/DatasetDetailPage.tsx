import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import Breadcrumb from '../../components/ui/Breadcrumb';
import ButtonLink from '../../components/ui/ButtonLink';
import Reveal from '../../components/ui/Reveal';
import StatusTag from '../../components/ui/StatusTag';
import {
  publicIntelligenceService,
  type PublicDatasetSummary,
} from '../../services/publicIntelligenceService';
import { formatNullableNumber, sanitizeErrorMessage } from '../../utils/formatters';

function formatDate(iso: string | null): string {
  if (!iso) return 'Belum tercatat';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return 'Belum tercatat';
  return d.toLocaleDateString('id-ID', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  });
}

export default function DatasetDetailPage() {
  const { slug } = useParams<{ slug: string }>();
  const [dataset, setDataset] = useState<PublicDatasetSummary | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!slug) {
      setIsLoading(false);
      setDataset(null);
      return;
    }

    const controller = new AbortController();
    setIsLoading(true);
    setError(null);

    publicIntelligenceService
      .getPublicDatasetDetail(slug, controller.signal)
      .then((res) => {
        if (!controller.signal.aborted) {
          setDataset(res);
        }
      })
      .catch((caught: unknown) => {
        if (!controller.signal.aborted) {
          setDataset(null);
          setError(sanitizeErrorMessage(caught, 'Dataset publik tidak ditemukan.'));
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setIsLoading(false);
        }
      });

    return () => controller.abort();
  }, [slug]);

  if (isLoading) {
    return (
      <article className="container-content py-12 md:py-16 lg:py-24">
        <p role="status" className="text-sm text-ink-2">
          Memuat detail dataset publik...
        </p>
      </article>
    );
  }

  if (!dataset) {
    return (
      <article className="container-content py-12 md:py-16 lg:py-24">
        <Breadcrumb
          items={[
            { label: 'Beranda', to: '/' },
            { label: 'Katalog Data', to: '/data' },
            { label: 'Tidak ditemukan' },
          ]}
        />
        <div className="mt-8 max-w-prose animate-rise-in">
          <p className="text-sm font-semibold text-ink-2">Dataset publik</p>
          <h1 className="mt-3 text-3xl text-ink md:text-4xl">
            Dataset tidak ditemukan
          </h1>
          <p className="mt-4 text-ink-2">
            {error ?? 'Alamat dataset tidak cocok dengan entri yang berstatus PUBLISHED.'}
          </p>
          <div className="mt-6 flex flex-wrap items-center gap-3">
            <ButtonLink to="/data" variant="primary">
              Kembali ke katalog
            </ButtonLink>
            <ButtonLink to="/analitik" variant="text">
              Lihat analitik publik
            </ButtonLink>
          </div>
        </div>
      </article>
    );
  }

  const metadataRows = [
    { label: 'Sektor', value: dataset.sector_name },
    { label: 'Sumber resmi', value: dataset.source },
    { label: 'Periode data', value: dataset.data_period || (dataset.period_year ? String(dataset.period_year) : null) },
    { label: 'Cakupan wilayah', value: dataset.region_scope },
    { label: 'Format', value: dataset.format },
    { label: 'Jumlah baris', value: dataset.row_count !== null ? formatNullableNumber(dataset.row_count) : null },
    { label: 'Versi dataset', value: dataset.version_number !== null ? `v${dataset.version_number}` : null },
    { label: 'Lisensi', value: dataset.license },
    { label: 'Tanggal pembaruan', value: formatDate(dataset.updated_at) },
    { label: 'Status publikasi', value: 'Dipublikasikan (PUBLISHED)' },
  ].filter((row): row is { label: string; value: string } => Boolean(row.value));

  return (
    <article className="container-content py-12 md:py-16 lg:py-24">
      <Breadcrumb
        items={[
          { label: 'Beranda', to: '/' },
          { label: 'Katalog Data', to: '/data' },
          { label: dataset.title },
        ]}
      />

      <header className="mt-8 max-w-prose">
        <p className="text-sm font-semibold text-ink-2">{dataset.sector_name}</p>
        <h1 className="mt-3 text-3xl text-ink md:text-4xl">{dataset.title}</h1>
        <div className="mt-4">
          <StatusTag status="available">Dipublikasikan (PUBLISHED)</StatusTag>
        </div>
        <p className="mt-5 text-lg leading-relaxed text-ink-2">
          {dataset.summary}
        </p>
      </header>

      <Reveal className="mt-10 grid gap-10 border-t border-line pt-8 lg:grid-cols-12 lg:gap-12">
        <section aria-labelledby="metadata-heading" className="lg:col-span-7">
          <h2 id="metadata-heading" className="text-xl text-ink">
            Metadata dataset
          </h2>
          <dl className="mt-4 border-t border-line">
            {metadataRows.map((row) => (
              <div
                key={row.label}
                className="grid gap-1 border-b border-line py-3 sm:grid-cols-3 sm:gap-4"
              >
                <dt className="text-xs font-semibold text-ink-3 sm:col-span-1">
                  {row.label}
                </dt>
                <dd className="text-sm text-ink-2 sm:col-span-2">
                  {row.value}
                </dd>
              </div>
            ))}
          </dl>
          {dataset.limitations ? (
            <div className="mt-6 rounded border border-line bg-surface-soft p-4">
              <p className="text-xs font-semibold text-ink">Catatan keterbatasan</p>
              <p className="mt-1 text-sm text-ink-2">{dataset.limitations}</p>
            </div>
          ) : null}
        </section>

        <aside className="lg:col-span-5 lg:border-l lg:border-line lg:pl-8">
          <h2 className="text-xl text-ink">Akses berkas</h2>
          <p className="mt-4 border border-line bg-surface-soft p-4 text-sm text-ink-2">
            Unduhan berkas mentah dibatasi sesuai kebijakan tata kelola dan privasi data.
            Hasil agregat terverifikasi dapat ditelusuri melalui halaman Analitik dan WebGIS.
          </p>
          <div className="mt-6 flex flex-wrap gap-3">
            <ButtonLink to={`/analitik/${dataset.sector}`} variant="primary">
              Buka analitik sektor
            </ButtonLink>
            <ButtonLink to="/data" variant="text">
              Kembali ke katalog data
            </ButtonLink>
          </div>
        </aside>
      </Reveal>
    </article>
  );
}
