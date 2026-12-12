import { useEffect, useState } from 'react';
import { Link, Navigate } from 'react-router-dom';
import PublishedAnalysisCard from '../../components/analytics/PublishedAnalysisCard';
import ButtonLink from '../../components/ui/ButtonLink';
import Reveal from '../../components/ui/Reveal';
import StatusTag from '../../components/ui/StatusTag';
import { getPublicDomain } from '../../data/publicDomains';
import api from '../../api/axios';
import {
  publicIntelligenceService,
  type AnalyticsRegionOption,
  type PublicSectorAnalytics,
} from '../../services/publicIntelligenceService';
import { formatNullableNumber, sanitizeErrorMessage } from '../../utils/formatters';

type DomainStatusPageProps = {
  slug: string;
};

export default function DomainStatusPage({ slug }: DomainStatusPageProps) {
  const domain = getPublicDomain(slug);
  const [analytics, setAnalytics] = useState<PublicSectorAnalytics | null>(null);
  const [regions, setRegions] = useState<AnalyticsRegionOption[]>([]);
  const [availableYears, setAvailableYears] = useState<number[]>([]);
  const [regencyCode, setRegencyCode] = useState('');
  const [selectedYear, setSelectedYear] = useState<number | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [catalogStatus, setCatalogStatus] = useState<{
    sectorStatus: 'ready' | 'not_ready';
    description: string | null;
    limitations: string[];
  } | null>(null);

  useEffect(() => {
    const controller = new AbortController();

    async function loadFilterOptions() {
      try {
        const overview = await publicIntelligenceService.getAnalyticsOverview({}, controller.signal);
        if (!controller.signal.aborted) {
          setRegions(overview.available_regions);
          setAvailableYears(overview.available_years);
        }
      } catch {
        // Optional filter options; core sector query proceeds independently.
      }
    }

    void loadFilterOptions();
    return () => controller.abort();
  }, []);

  useEffect(() => {
    const controller = new AbortController();

    async function loadSectorData() {
      setIsLoading(true);
      setError(null);
      try {
        const [secRes, catRes] = await Promise.allSettled([
          publicIntelligenceService.getSectorAnalytics(
            slug,
            {
              tahun: selectedYear,
              regency_code: regencyCode || undefined,
            },
            controller.signal,
          ),
          api.get(`/v1/ml/catalog/${slug}`, { signal: controller.signal }),
        ]);

        if (controller.signal.aborted) return;

        if (secRes.status === 'fulfilled') {
          setAnalytics(secRes.value);
        } else {
          setAnalytics(null);
          setError(sanitizeErrorMessage(secRes.reason, 'Gagal memuat analitik sektor dari server.'));
        }

        if (catRes.status === 'fulfilled' && catRes.value.data?.data) {
          const sector = catRes.value.data.data;
          const limitations = (sector.targets ?? [])
            .flatMap((t: { limitations?: string[] | null }) => t.limitations ?? [])
            .filter(Boolean);
          setCatalogStatus({
            sectorStatus: sector.status === 'ready' ? 'ready' : 'not_ready',
            description: sector.description ?? null,
            limitations,
          });
        } else {
          setCatalogStatus(null);
        }
      } finally {
        if (!controller.signal.aborted) setIsLoading(false);
      }
    }

    void loadSectorData();
    return () => controller.abort();
  }, [slug, selectedYear, regencyCode]);

  if (!domain) {
    return <Navigate to="/analitik" replace />;
  }

  const hasPublished = (analytics?.publications_count ?? 0) > 0;
  const hasRawRecords = (analytics?.summary.records_count ?? 0) > 0;
  const liveStatus = hasPublished
    ? 'available'
    : hasRawRecords || catalogStatus?.sectorStatus === 'ready'
      ? 'partial'
      : 'unavailable';

  const liveStatusLabel = hasPublished
    ? `${analytics?.publications_count} publikasi ML berstatus PUBLISHED`
    : analytics?.summary.status_label ?? 'Belum ada hasil analisis yang dipublikasikan';

  const liveSummary = catalogStatus?.description ?? domain.summary;
  const liveLimitations = catalogStatus?.limitations?.length
    ? catalogStatus.limitations
    : domain.limitation
      ? [domain.limitation]
      : [];

  const comparison = analytics?.historical_statistics.regional_comparison ?? [];
  const maxComparison = Math.max(1, ...comparison.map((row) => row.value));
  const series = analytics?.historical_statistics.series ?? [];
  const maxSeries = Math.max(1, ...series.map((pt) => pt.value));

  return (
    <article className="container-content py-12 md:py-16 lg:py-24">
      <nav aria-label="Breadcrumb" className="text-sm text-ink-2">
        <ol className="flex flex-wrap items-center gap-2">
          <li>
            <Link to="/" className="underline-offset-4 hover:underline">
              Home
            </Link>
          </li>
          <li aria-hidden="true">/</li>
          <li>
            <Link to="/analitik" className="underline-offset-4 hover:underline">
              Analitik
            </Link>
          </li>
          <li aria-hidden="true">/</li>
          <li aria-current="page" className="text-ink">
            {domain.name}
          </li>
        </ol>
      </nav>

      <header className="mt-8 flex flex-wrap items-end justify-between gap-6">
        <div className="max-w-prose">
          <p className="text-sm font-semibold text-ink-2">Analitik dan Publikasi Sektor</p>
          <h1 className="mt-3 text-3xl text-ink md:text-4xl">{domain.name}</h1>
          <div className="mt-5">
            <StatusTag status={isLoading ? 'partial' : liveStatus}>
              {isLoading ? 'Memuat status server...' : liveStatusLabel}
            </StatusTag>
          </div>
          <p className="mt-5 text-lg text-ink-2">{liveSummary}</p>
        </div>

        <div className="flex flex-wrap items-end gap-3">
          <div>
            <label htmlFor={`sector-region-${slug}`} className="block text-xs font-semibold text-ink-2">
              Filter wilayah
            </label>
            <select
              id={`sector-region-${slug}`}
              value={regencyCode}
              onChange={(e) => setRegencyCode(e.target.value)}
              className="mt-1 min-h-11 rounded border border-line-strong bg-surface px-3 text-sm text-ink"
            >
              <option value="">Seluruh Aceh</option>
              {regions.map((reg) => (
                <option key={reg.code} value={reg.code}>
                  {reg.name}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor={`sector-year-${slug}`} className="block text-xs font-semibold text-ink-2">
              Filter tahun
            </label>
            <select
              id={`sector-year-${slug}`}
              value={selectedYear ?? ''}
              onChange={(e) => setSelectedYear(e.target.value ? Number(e.target.value) : null)}
              className="mt-1 min-h-11 rounded border border-line-strong bg-surface px-3 text-sm text-ink"
            >
              <option value="">Semua tahun</option>
              {availableYears.map((yr) => (
                <option key={yr} value={yr}>
                  {yr}
                </option>
              ))}
            </select>
          </div>
        </div>
      </header>

      {error && (
        <div role="alert" className="mt-8 rounded border border-danger bg-surface p-4 text-sm text-danger">
          {error}
        </div>
      )}

      {/* Bagian 1: Statistik Historis Nyata */}
      <Reveal className="mt-10 grid gap-8 border-t border-line pt-8 lg:grid-cols-12 lg:gap-12">
        <section aria-labelledby="historical-heading" className="lg:col-span-7">
          <h2 id="historical-heading" className="text-xl text-ink">
            Statistik Historis Sektor ({analytics?.historical_statistics.unit ?? domain.dataLabel})
          </h2>
          <p className="mt-2 text-xs text-ink-3">
            Sumber: {analytics?.historical_statistics.source_note ?? domain.sourceNote}
          </p>

          {isLoading ? (
            <div className="mt-4 h-40 animate-pulse rounded border border-line bg-surface-soft" />
          ) : series.length === 0 && comparison.length === 0 ? (
            <div className="mt-4 rounded border border-line bg-surface p-5">
              <p className="text-sm font-semibold text-ink">
                Belum ada rekaman historis untuk ditampilkan
              </p>
              <p className="mt-1 text-sm text-ink-2">
                Sistem tidak menghasilkan grafik buatan ketika database tidak memiliki data wilayah atau periode yang sesuai.
              </p>
            </div>
          ) : (
            <div className="mt-4 space-y-6">
              {series.length > 0 && (
                <div className="rounded border border-line bg-surface p-4">
                  <p className="text-xs font-semibold text-ink">
                    Tren Periode (Satuan: {analytics?.historical_statistics.unit})
                  </p>
                  <ul className="mt-3 space-y-2">
                    {series.map((pt) => (
                      <li key={String(pt.period)} className="text-xs">
                        <div className="flex justify-between text-ink-2">
                          <span>Tahun {pt.period}</span>
                          <span data-numeric className="font-semibold text-ink">
                            {formatNullableNumber(pt.value)}
                          </span>
                        </div>
                        <div className="mt-1 h-2 overflow-hidden rounded bg-surface-soft">
                          <div
                            className="h-full bg-forest"
                            style={{ width: `${pt.value > 0 ? Math.max(4, Math.round((pt.value / maxSeries) * 100)) : 0}%` }}
                          />
                        </div>
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              {comparison.length > 0 && (
                <div className="rounded border border-line bg-surface p-4">
                  <p className="text-xs font-semibold text-ink">
                    Perbandingan Wilayah / Kategori Aktual
                  </p>
                  <ul className="mt-3 space-y-2">
                    {comparison.map((row) => (
                      <li key={row.region} className="text-xs">
                        <div className="flex justify-between text-ink-2">
                          <span>{row.region}</span>
                          <span data-numeric className="font-semibold text-ink">
                            {formatNullableNumber(row.value)} {row.unit}
                          </span>
                        </div>
                        <div className="mt-1 h-2 overflow-hidden rounded bg-surface-soft">
                          <div
                            className="h-full bg-earth"
                            style={{ width: `${row.value > 0 ? Math.max(4, Math.round((row.value / maxComparison) * 100)) : 0}%` }}
                          />
                        </div>
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </div>
          )}
        </section>

        <aside aria-labelledby="catatan-heading" className="lg:col-span-5">
          <h2 id="catatan-heading" className="text-xl text-ink">
            Tata Kelola &amp; Keterbatasan Model
          </h2>
          <p className="mt-4 text-sm text-ink-2">{domain.sourceNote}</p>
          {liveLimitations.map((limitation) => (
            <p key={limitation} className="mt-3 border-l-2 border-earth pl-3 text-sm text-ink-2">
              {limitation}
            </p>
          ))}
          <dl className="mt-6 grid grid-cols-2 gap-4 border-y border-line py-4 text-sm">
            <div>
              <dt className="text-xs text-ink-3">Rekaman Terdata</dt>
              <dd data-numeric className="mt-1 font-semibold text-ink">
                {isLoading ? 'Memuat...' : formatNullableNumber(analytics?.summary.records_count ?? 0)}
              </dd>
            </div>
            <div>
              <dt className="text-xs text-ink-3">Publikasi PUBLISHED</dt>
              <dd data-numeric className="mt-1 font-semibold text-ink">
                {isLoading ? 'Memuat...' : formatNullableNumber(analytics?.publications_count ?? 0)}
              </dd>
            </div>
          </dl>

          <div className="mt-6 flex flex-wrap gap-3">
            <ButtonLink to="/analitik" variant="secondary">
              Kembali ke analitik
            </ButtonLink>
            <ButtonLink to="/webgis">Buka WebGIS</ButtonLink>
          </div>
        </aside>
      </Reveal>

      {/* Bagian 2: Publikasi Hasil Analisis ML (PUBLISHED) */}
      <section aria-labelledby="published-sector-heading" className="mt-12 border-t border-line pt-10">
        <div className="max-w-prose">
          <h2 id="published-sector-heading" className="text-2xl text-ink">
            Hasil Analisis Machine Learning Terpublikasi ({domain.name})
          </h2>
          <p className="mt-2 text-sm text-ink-2">
            Hanya menayangkan output model kanonik berstatus PUBLISHED yang telah melewati verifikasi metodologi, anti-leakage, dan persetujuan publikasi.
          </p>
        </div>

        {error ? null : !isLoading && analytics?.publication_schema_ready === false ? (
          <div className="mt-6 rounded border border-line bg-surface p-6">
            <p className="text-base font-semibold text-ink">
              Skema publikasi ML belum tersedia di server.
            </p>
            <p className="mt-2 max-w-prose text-sm text-ink-2">
              Halaman ini tidak membuat hasil analisis tiruan selama tabel publikasi belum siap.
            </p>
          </div>
        ) : !isLoading && (analytics?.published_publications.length ?? 0) === 0 ? (
          <div className="mt-6 rounded border border-line bg-surface p-6">
            <p className="text-base font-semibold text-ink">
              Belum ada hasil analisis sektor {domain.name} yang dipublikasikan.
            </p>
            <p className="mt-2 max-w-prose text-sm text-ink-2">
              Hasil training atau model aktif internal tetap bersifat non-publik sampai memenuhi seluruh persyaratan Publication Eligibility Gate dan mendapat status PUBLISHED.
            </p>
          </div>
        ) : (
          <div className="mt-6 grid gap-6 md:grid-cols-2">
            {(analytics?.published_publications ?? []).map((pub) => (
              <PublishedAnalysisCard key={pub.publication_uuid} publication={pub} showDetailLink={false} />
            ))}
          </div>
        )}
      </section>
    </article>
  );
}
