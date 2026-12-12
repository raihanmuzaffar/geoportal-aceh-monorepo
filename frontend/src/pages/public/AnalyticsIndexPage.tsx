import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import PublishedAnalysisCard from '../../components/analytics/PublishedAnalysisCard';
import ButtonLink from '../../components/ui/ButtonLink';
import StatusTag from '../../components/ui/StatusTag';
import { publicDomains, type DomainStatus } from '../../data/publicDomains';
import {
  publicIntelligenceService,
  type PublicAnalyticsOverview,
} from '../../services/publicIntelligenceService';
import {
  publicSummaryService,
  type PublicHomeSummary,
  type PublicSectorMlAnalysis,
  type SectorSlug,
} from '../../services/publicSummaryService';
import { formatNullableNumber, sanitizeErrorMessage } from '../../utils/formatters';

function resolveStatus(
  hasPublished: boolean,
  publicationSchemaReady: boolean,
  analysis?: PublicSectorMlAnalysis,
  recordsCount = 0,
): { status: DomainStatus; label: string } {
  if (!publicationSchemaReady) {
    return { status: 'unavailable', label: 'Skema publikasi belum siap' };
  }
  if (hasPublished || analysis?.has_published_result) {
    return { status: 'available', label: 'Dipublikasikan (PUBLISHED)' };
  }
  if (analysis?.has_active_model) {
    return { status: 'partial', label: 'Model aktif internal; hasil belum dipublikasikan' };
  }
  if (recordsCount > 0 || analysis?.status === 'raw_data') {
    return { status: 'partial', label: 'Data sektoral tersedia; analisis belum dipublikasikan' };
  }
  return { status: 'unavailable', label: 'Belum ada hasil analisis yang dipublikasikan' };
}

export default function AnalyticsIndexPage() {
  const [summary, setSummary] = useState<PublicHomeSummary | null>(null);
  const [overview, setOverview] = useState<PublicAnalyticsOverview | null>(null);
  const [sectorFilter, setSectorFilter] = useState<SectorSlug | ''>('');
  const [regencyFilter, setRegencyFilter] = useState('');
  const [yearFilter, setYearFilter] = useState<number | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const controller = new AbortController();

    async function load() {
      setIsLoading(true);
      setError(null);
      try {
        const [homeRes, analyticsRes] = await Promise.all([
          publicSummaryService.getHomeSummary({
            signal: controller.signal,
            sektor: sectorFilter,
            tahun: yearFilter,
            regency_code: regencyFilter || undefined,
          }),
          publicIntelligenceService.getAnalyticsOverview(
            {
              sector: sectorFilter,
              tahun: yearFilter,
              regency_code: regencyFilter || undefined,
            },
            controller.signal,
          ),
        ]);
        if (!controller.signal.aborted) {
          setSummary(homeRes);
          setOverview(analyticsRes);
        }
      } catch (err: unknown) {
        if (!controller.signal.aborted) {
          setSummary(null);
          setOverview(null);
          setError(sanitizeErrorMessage(err, 'Gagal memuat ringkasan analitik dari server.'));
        }
      } finally {
        if (!controller.signal.aborted) setIsLoading(false);
      }
    }

    void load();
    return () => controller.abort();
  }, [sectorFilter, regencyFilter, yearFilter]);

  const kepAnalysis = summary?.ml.sectors.kependudukan;
  const kepSnapshot = overview?.sectors.find((s) => s.sector === 'kependudukan');
  const kepStatus = resolveStatus(
    Boolean(kepSnapshot?.has_published_analysis),
    overview?.publication_schema_ready ?? false,
    kepAnalysis,
    summary?.sectors.kependudukan.records_count ?? 0,
  );

  const maxRecords = Math.max(1, ...(overview?.sectors.map((s) => s.records_count) ?? [1]));

  return (
    <section className="container-content py-12 md:py-16 lg:py-24">
      <div className="flex flex-wrap items-end justify-between gap-6">
        <div className="max-w-prose">
          <p className="text-sm font-semibold text-ink-2">Analitik Publik Tervalidasi</p>
          <h1 className="mt-4 text-3xl text-ink md:text-4xl">Data dan publikasi lima sektor</h1>
          <p className="mt-5 text-lg text-ink-2">
            Ringkasan statistik historis dan publikasi analisis Machine Learning berstatus PUBLISHED
            langsung dari backend Laravel tanpa angka buatan.
          </p>
        </div>

        <div className="flex flex-wrap items-end gap-3">
          <div>
            <label htmlFor="analytics-sector" className="block text-xs font-semibold text-ink-2">
              Filter sektor
            </label>
            <select
              id="analytics-sector"
              value={sectorFilter}
              onChange={(e) => setSectorFilter(e.target.value as SectorSlug | '')}
              className="mt-1 min-h-11 rounded border border-line-strong bg-surface px-3 text-sm text-ink"
            >
              <option value="">Semua sektor (5)</option>
              {publicDomains.map((d) => (
                <option key={d.slug} value={d.slug}>
                  {d.name}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor="analytics-regency" className="block text-xs font-semibold text-ink-2">
              Filter wilayah
            </label>
            <select
              id="analytics-regency"
              value={regencyFilter}
              onChange={(e) => setRegencyFilter(e.target.value)}
              className="mt-1 min-h-11 rounded border border-line-strong bg-surface px-3 text-sm text-ink"
            >
              <option value="">Seluruh Aceh</option>
              {(overview?.available_regions ?? []).map((reg) => (
                <option key={reg.code} value={reg.code}>
                  {reg.name}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor="analytics-year" className="block text-xs font-semibold text-ink-2">
              Periode tahun
            </label>
            <select
              id="analytics-year"
              value={yearFilter ?? ''}
              onChange={(e) => setYearFilter(e.target.value ? Number(e.target.value) : null)}
              className="mt-1 min-h-11 rounded border border-line-strong bg-surface px-3 text-sm text-ink"
            >
              <option value="">Semua tahun</option>
              {(overview?.available_years ?? summary?.totals.available_years ?? []).map((yr) => (
                <option key={yr} value={yr}>
                  {yr}
                </option>
              ))}
            </select>
          </div>
        </div>
      </div>

      {error && (
        <div role="alert" className="mt-8 rounded border border-danger bg-surface p-4 text-sm text-danger">
          {error}
        </div>
      )}

      <div className="mt-10 border-y border-line py-8">
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div>
            <p className="text-sm font-semibold text-ink-2">Fokus Sektor Kependudukan</p>
            <div className="mt-2">
              <StatusTag status={isLoading ? 'partial' : kepStatus.status}>
                {isLoading ? 'Memuat status server...' : kepStatus.label}
              </StatusTag>
            </div>
          </div>
          <ButtonLink to="/analitik/kependudukan">Buka analisis kependudukan</ButtonLink>
        </div>

        <dl className="mt-6 grid grid-cols-2 gap-6 sm:grid-cols-4">
          <div>
            <dt className="text-xs text-ink-3">Rekaman Populations</dt>
            <dd data-numeric className="mt-1 text-base font-semibold text-ink">
              {isLoading || error ? 'Belum tersedia' : formatNullableNumber(summary?.sectors.kependudukan.records_count)}
            </dd>
          </div>
          <div>
            <dt className="text-xs text-ink-3">Hasil Cluster DB</dt>
            <dd data-numeric className="mt-1 text-base font-semibold text-ink">
              {isLoading || error
                ? 'Belum tersedia'
                : formatNullableNumber(summary?.sectors.kependudukan.cluster_results_count)}
            </dd>
          </div>
          <div>
            <dt className="text-xs text-ink-3">Versi Model Terpublikasi</dt>
            <dd className="mt-1 text-base font-semibold text-ink">
              {isLoading || error
                ? 'Belum tersedia'
                : kepAnalysis?.model?.version ?? 'Belum tersedia'}
            </dd>
          </div>
          <div>
            <dt className="text-xs text-ink-3">Publikasi Resmi (PUBLISHED)</dt>
            <dd data-numeric className="mt-1 text-base font-semibold text-ink">
              {isLoading || error || overview?.publication_schema_ready === false
                ? 'Belum tersedia'
                : formatNullableNumber(overview?.publications_count ?? 0)}
            </dd>
          </div>
        </dl>
      </div>

      {/* Perbandingan Volume Data Sektoral Aktual */}
      <div className="mt-12">
        <h2 className="text-2xl text-ink">Volume rekaman data aktual lintas sektor</h2>
        <p className="mt-2 text-sm text-ink-2">
          Sumber: agregat database PostgreSQL sesuai filter wilayah dan tahun aktif (satuan mengikuti masing-masing sektor).
        </p>
        {isLoading ? (
          <div className="mt-6 h-36 animate-pulse rounded border border-line bg-surface-soft" />
        ) : overview && overview.sectors.some((s) => s.records_count > 0) ? (
          <ul className="mt-6 space-y-3 rounded border border-line bg-surface p-5">
            {overview.sectors.map((sec) => (
              <li key={sec.sector}>
                <div className="flex items-center justify-between text-xs text-ink-2">
                  <span className="font-semibold text-ink">{sec.name}</span>
                  <span data-numeric className="font-semibold text-ink">
                    {formatNullableNumber(sec.records_count)} rekaman ({sec.unit})
                  </span>
                </div>
                <div className="mt-1.5 h-2.5 overflow-hidden rounded bg-surface-soft">
                  <div
                    className="h-full bg-forest"
                    style={{
                      width: `${sec.records_count > 0 ? Math.max(4, Math.round((sec.records_count / maxRecords) * 100)) : 0}%`,
                    }}
                  />
                </div>
              </li>
            ))}
          </ul>
        ) : (
          <p className="mt-6 rounded border border-line bg-surface p-5 text-sm text-ink-2">
            Belum ada rekaman sektoral yang cocok dengan filter wilayah atau periode saat ini.
          </p>
        )}
      </div>

      {/* Publikasi ML Terpisah Menurut Jenis Model */}
      <div className="mt-12 space-y-10">
        <div>
          <h2 className="text-2xl text-ink">Publikasi analisis Machine Learning (PUBLISHED)</h2>
          <p className="mt-2 text-sm text-ink-2">
            Menampilkan clustering eksploratif, proyeksi deret waktu, serta klasifikasi atau regresi secara terpisah.
          </p>
        </div>

        {!isLoading && overview && overview.publications_count === 0 && (
          <div className="rounded border border-line bg-surface p-6">
            <p className="text-base font-semibold text-ink">
              {overview.publication_schema_ready
                ? 'Belum ada hasil analisis yang dipublikasikan.'
                : 'Skema publikasi belum siap.'}
            </p>
            <p className="mt-2 max-w-prose text-sm text-ink-2">
              {overview.publication_schema_ready
                ? 'Halaman ini hanya menayangkan publikasi yang telah memperoleh status PUBLISHED melalui Publication Governance.'
                : 'Status publikasi belum dapat diverifikasi karena skema publikasi belum tersedia pada database.'}
            </p>
          </div>
        )}

        {overview && overview.published_analyses.clustering.length > 0 && (
          <div>
            <h3 className="text-lg font-semibold text-ink">Hasil Clustering Wilayah (K-Means)</h3>
            <p className="mt-1 text-xs text-ink-3">
              Label klaster menggambarkan profil centroid dan tidak bermakna tingkat risiko otomatis.
            </p>
            <div className="mt-4 grid gap-6 md:grid-cols-2">
              {overview.published_analyses.clustering.map((pub) => (
                <PublishedAnalysisCard key={pub.publication_uuid} publication={pub} />
              ))}
            </div>
          </div>
        )}

        {overview && overview.published_analyses.forecast.length > 0 && (
          <div>
            <h3 className="text-lg font-semibold text-ink">Proyeksi Deret Waktu (SARIMAX)</h3>
            <div className="mt-4 grid gap-6 md:grid-cols-2">
              {overview.published_analyses.forecast.map((pub) => (
                <PublishedAnalysisCard key={pub.publication_uuid} publication={pub} />
              ))}
            </div>
          </div>
        )}

        {overview && overview.published_analyses.classification_and_regression.length > 0 && (
          <div>
            <h3 className="text-lg font-semibold text-ink">Klasifikasi &amp; Regresi (Random Forest)</h3>
            <div className="mt-4 grid gap-6 md:grid-cols-2">
              {overview.published_analyses.classification_and_regression.map((pub) => (
                <PublishedAnalysisCard key={pub.publication_uuid} publication={pub} />
              ))}
            </div>
          </div>
        )}
      </div>

      <div className="mt-12">
        <h2 className="text-2xl text-ink">Status lima layanan</h2>
        <ul className="mt-6 border-t border-line">
          {publicDomains.map((domain) => {
            const analysis = summary?.ml.sectors[domain.slug];
            const snap = overview?.sectors.find((s) => s.sector === domain.slug);
            const mapped = resolveStatus(
              Boolean(snap?.has_published_analysis),
              overview?.publication_schema_ready ?? false,
              analysis,
              snap?.records_count ?? 0,
            );
            return (
              <li
                key={domain.slug}
                className="grid gap-4 border-b border-line py-6 md:grid-cols-12 md:items-start md:gap-6"
              >
                <div className="md:col-span-3">
                  <h3 className="font-display text-2xl text-ink">{domain.name}</h3>
                </div>
                <div className="md:col-span-6">
                  <StatusTag status={isLoading ? 'partial' : mapped.status}>
                    {isLoading ? 'Memuat...' : mapped.label}
                  </StatusTag>
                  <p className="mt-3 text-sm text-ink-2">{domain.summary}</p>
                </div>
                <div className="md:col-span-3 md:text-right">
                  <Link
                    to={domain.href}
                    className="inline-flex min-h-11 items-center text-sm font-semibold text-forest underline-offset-4 hover:underline"
                  >
                    Buka analitik {domain.name}
                  </Link>
                </div>
              </li>
            );
          })}
        </ul>
      </div>

      <div className="mt-12 flex justify-end">
        <ButtonLink to="/webgis" variant="secondary">
          Lihat peta sebaran di WebGIS
        </ButtonLink>
      </div>
    </section>
  );
}
