import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertCircle, RefreshCw } from 'lucide-react';
import PublishedAnalysisCard from '../../components/analytics/PublishedAnalysisCard';
import MapView from '../../components/map/MapView';
import ButtonLink from '../../components/ui/ButtonLink';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import StatusTag from '../../components/ui/StatusTag';
import type { RegionFilterSelection } from '../../services/regionService';
import { publicDomains, type DomainStatus } from '../../data/publicDomains';
import {
  publicSummaryService,
  type PublicHomeSummary,
  type PublicSectorMlAnalysis,
  type SectorSlug,
} from '../../services/publicSummaryService';
import { formatNullableNumber, sanitizeErrorMessage } from '../../utils/formatters';

function formatIsoDate(iso: string | null | undefined): string {
  if (!iso) return 'Belum ada pembaruan';
  const parsed = new Date(iso);
  if (Number.isNaN(parsed.getTime())) return 'Belum ada pembaruan';
  return parsed.toLocaleString('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short',
  });
}

function mapDomainStatus(analysis?: PublicSectorMlAnalysis): {
  status: DomainStatus;
  label: string;
} {
  if (!analysis) {
    return { status: 'unavailable', label: 'Belum ada data' };
  }
  if (analysis.has_published_result) {
    return { status: 'available', label: 'Dipublikasikan (PUBLISHED)' };
  }
  if (analysis.has_active_model) {
    return { status: 'partial', label: 'Model aktif internal, belum dipublikasikan' };
  }
  if (analysis.status === 'raw_data') {
    return { status: 'partial', label: analysis.status_label };
  }
  return { status: 'unavailable', label: analysis.status_label };
}

export default function HomePage() {
  const [summary, setSummary] = useState<PublicHomeSummary | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [selectedYear, setSelectedYear] = useState<number | null>(null);
  const [selectedSector, setSelectedSector] = useState<SectorSlug | ''>('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [reloadNonce, setReloadNonce] = useState(0);

  const handleRetry = useCallback(() => {
    setReloadNonce((n) => n + 1);
  }, []);

  useEffect(() => {
    const controller = new AbortController();

    async function load() {
      setIsLoading(true);
      setError(null);
      try {
        const result = await publicSummaryService.getHomeSummary({
          signal: controller.signal,
          tahun: selectedYear,
          sektor: selectedSector,
          province_code: regionFilter.province_code,
          regency_code: regionFilter.regency_code,
          district_code: regionFilter.district_code,
          village_code: regionFilter.village_code,
        });
        if (!controller.signal.aborted) {
          setSummary(result);
        }
      } catch (err: unknown) {
        if (controller.signal.aborted) return;
        const canceled =
          typeof err === 'object' &&
          err !== null &&
          'code' in err &&
          (err as { code?: string }).code === 'ERR_CANCELED';
        if (!canceled) {
          setSummary(null);
          setError(sanitizeErrorMessage(err, 'Gagal memuat ringkasan data dari server.'));
        }
      } finally {
        if (!controller.signal.aborted) {
          setIsLoading(false);
        }
      }
    }

    void load();
    return () => controller.abort();
  }, [selectedYear, selectedSector, regionFilter, reloadNonce]);

  const visibleDomains = selectedSector
    ? publicDomains.filter((d) => d.slug === selectedSector)
    : publicDomains;

  const publishedPublications = summary?.ml.latest_publications ?? [];

  const sectorRecordCount = (slug: SectorSlug): number => {
    if (!summary) return 0;
    const s = summary.sectors;
    switch (slug) {
      case 'kependudukan':
        return s.kependudukan.records_count;
      case 'kesehatan':
        return s.kesehatan.records_count;
      case 'pendidikan':
        return s.pendidikan.records_count;
      case 'pertanian':
        return s.pertanian.records_count;
      case 'kebencanaan':
        return s.kebencanaan.incidents_count + s.kebencanaan.zones_count;
    }
  };

  const sectorGeoCount = (slug: SectorSlug): number => {
    if (!summary) return 0;
    return summary.sectors[slug].geojson_features_count;
  };

  const sectorUpdated = (slug: SectorSlug): string | null => {
    if (!summary) return null;
    return summary.sectors[slug].updated_at;
  };

  const layerEntries = summary ? Object.entries(summary.geojson_layers) : [];

  return (
    <>
      <section aria-labelledby="home-hero-heading" className="overflow-x-clip border-b border-line">
        <div className="container-content grid lg:grid-cols-12 lg:items-stretch">
          <div className="py-12 md:py-16 lg:col-span-5 lg:py-20 lg:pr-10">
            <p className="text-sm font-semibold text-ink-2">Geoportal Provinsi Aceh</p>
            <h1 id="home-hero-heading" className="mt-5 max-w-[15ch] text-hero text-ink">
              Membaca Aceh lewat peta dan data
            </h1>
            <p className="mt-6 max-w-prose text-lg text-ink-2">
              Portal publik yang tersambung langsung dengan basis data PostgreSQL/PostGIS,
              enam lapisan GeoJSON WebGIS, dan katalog model analisis lima layanan Aceh.
            </p>
            <div className="mt-8 flex flex-col gap-3 sm:flex-row">
              <ButtonLink to="/webgis">Buka WebGIS</ButtonLink>
              <ButtonLink to="/analitik" variant="secondary">
                Lihat analitik
              </ButtonLink>
            </div>
          </div>

          <div className="flex flex-col justify-between bg-forest p-6 text-paper md:p-8 lg:col-span-7 lg:min-h-[540px] lg:p-10 xl:-mr-[calc((100vw-1280px)/2+3rem)]">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-forest-soft/40 pb-5">
              <p className="text-sm font-semibold text-paper">Ringkasan Data Langsung</p>
              <p className="text-xs text-forest-soft">
                {isLoading
                  ? 'Memuat pembaruan...'
                  : error
                    ? 'Koneksi ringkasan bermasalah'
                    : `Diperbarui: ${formatIsoDate(summary?.latest_updated_at ?? summary?.generated_at)}`}
              </p>
            </div>

            {error ? (
              <div
                role="alert"
                className="my-6 rounded border border-earth-soft bg-paper p-5 text-ink"
              >
                <div className="flex items-start gap-3">
                  <AlertCircle className="mt-0.5 h-5 w-5 shrink-0 text-danger" aria-hidden="true" />
                  <div className="flex-1">
                    <p className="text-sm font-semibold text-ink">
                      Gagal memuat ringkasan data dari server
                    </p>
                    <p className="mt-1 text-sm text-ink-2">{error}</p>
                    <button
                      type="button"
                      onClick={handleRetry}
                      className="mt-4 inline-flex min-h-11 items-center gap-2 rounded bg-forest px-4 py-2 text-sm font-semibold text-paper hover:bg-forest-deep"
                    >
                      <RefreshCw className="h-4 w-4" aria-hidden="true" />
                      Coba lagi
                    </button>
                  </div>
                </div>
              </div>
            ) : (
              <div className="py-8 lg:py-12">
                <p className="font-display text-[clamp(3.2rem,9vw,6.5rem)] leading-none tracking-display text-paper">
                  Aceh
                </p>
                <p className="mt-4 max-w-prose text-sm text-forest-soft">
                  {isLoading
                    ? 'Mengambil agregasi terbaru dari database backend Laravel...'
                    : summary && summary.totals.sector_records > 0
                      ? `${formatNullableNumber(summary.totals.sector_records)} rekaman data dan ${formatNullableNumber(summary.totals.spatial_features)} fitur spasial tersedia dari PostgreSQL/PostGIS.`
                      : 'Database publik saat ini belum memiliki rekaman sektor terisi.'}
                </p>
              </div>
            )}

            <div>
              <div className="h-px bg-forest-soft/40" />
              <dl className="mt-5 grid gap-4 sm:grid-cols-3">
                <div>
                  <dt className="text-xs text-forest-soft">Populasi terdata</dt>
                  <dd data-numeric className="mt-1 text-sm font-semibold text-paper">
                    {isLoading
                      ? 'Memuat...'
                      : error
                        ? 'Belum tersedia'
                        : summary?.sectors.kependudukan.total_penduduk !== null &&
                            summary?.sectors.kependudukan.total_penduduk !== undefined &&
                            summary.sectors.kependudukan.records_count > 0
                          ? `${formatNullableNumber(summary.sectors.kependudukan.total_penduduk)} (${summary.sectors.kependudukan.latest_year ?? '-'})`
                          : 'Belum ada data'}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-forest-soft">Layer GeoJSON aktif</dt>
                  <dd data-numeric className="mt-1 text-sm font-semibold text-paper">
                    {isLoading
                      ? 'Memuat...'
                      : error || !summary
                        ? 'Belum tersedia'
                        : `${summary.totals.active_layers_with_data} / ${summary.totals.total_layers} (${formatNullableNumber(summary.totals.spatial_features)} fitur)`}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-forest-soft">Analisis ML Dipublikasikan</dt>
                  <dd data-numeric className="mt-1 text-sm font-semibold text-paper">
                    {isLoading
                      ? 'Memuat...'
                      : error || !summary
                        ? 'Belum tersedia'
                        : (summary.ml.published_publications_count ?? 0) > 0
                          ? `${summary.ml.published_publications_count} publikasi`
                          : 'Belum dipublikasikan'}
                  </dd>
                </div>
              </dl>
            </div>
          </div>
        </div>
      </section>

      <section aria-labelledby="home-coverage-heading" className="border-b border-line bg-surface-soft">
        <div className="container-content py-12 md:py-16 lg:py-20">
          <div className="flex flex-wrap items-end justify-between gap-4">
            <div className="max-w-prose">
              <p className="text-sm font-semibold text-ink-2">WebGIS PostGIS</p>
              <h2 id="home-coverage-heading" className="mt-2 text-2xl text-ink md:text-3xl">
                Peta Sebaran Spasial Lima Sektor
              </h2>
              <p className="mt-3 text-base text-ink-2">
                Peta di bawah mengambil geometri langsung dari enam endpoint GeoJSON publik
                PostgreSQL/PostGIS lengkap dengan kontrol lapisan, basemap, dan legenda.
              </p>
            </div>
            <ButtonLink to="/webgis" variant="secondary">
              Buka layar penuh WebGIS
            </ButtonLink>
          </div>

          <div className="mt-8 overflow-hidden rounded border border-line bg-surface">
            <MapView height="520px" />
          </div>

          {summary && layerEntries.length > 0 && (
            <div className="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
              {layerEntries.map(([key, layer]) => (
                <div key={key} className="rounded border border-line bg-surface p-3">
                  <p className="text-xs font-semibold capitalize text-ink-2">{layer.sector}</p>
                  <p data-numeric className="mt-1 text-lg font-semibold text-ink">
                    {formatNullableNumber(layer.features_count)} fitur
                  </p>
                  <p className="mt-1 truncate text-xs text-ink-3" title={layer.endpoint}>
                    {key}
                  </p>
                </div>
              ))}
            </div>
          )}
        </div>
      </section>

      <section aria-labelledby="home-domains-heading" className="border-b border-line">
        <div className="container-content py-12 md:py-16 lg:py-20">
          <div className="flex flex-wrap items-end justify-between gap-6">
            <div className="max-w-prose">
              <p className="text-sm font-semibold text-ink-2">Lima sektor layanan</p>
              <h2 id="home-domains-heading" className="mt-2 text-2xl text-ink md:text-3xl">
                Statistik Aktual dan Status Layanan
              </h2>
              <p className="mt-3 text-base text-ink-2">
                Seluruh angka dihitung dari database utama melalui API publik. Layanan tanpa model
                aktif diberi keterangan belum tersedia.
              </p>
            </div>

            <div className="flex flex-wrap items-center gap-3">
              <div>
                <label htmlFor="home-filter-sector" className="block text-xs font-semibold text-ink-2">
                  Filter sektor
                </label>
                <select
                  id="home-filter-sector"
                  value={selectedSector}
                  onChange={(e) => setSelectedSector(e.target.value as SectorSlug | '')}
                  className="mt-1 min-h-11 rounded border border-line-strong bg-surface px-3 text-sm text-ink"
                >
                  <option value="">Semua sektor</option>
                  {publicDomains.map((d) => (
                    <option key={d.slug} value={d.slug}>
                      {d.name}
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label htmlFor="home-filter-year" className="block text-xs font-semibold text-ink-2">
                  Filter tahun
                </label>
                <select
                  id="home-filter-year"
                  value={selectedYear ?? ''}
                  onChange={(e) => setSelectedYear(e.target.value ? Number(e.target.value) : null)}
                  className="mt-1 min-h-11 rounded border border-line-strong bg-surface px-3 text-sm text-ink"
                >
                  <option value="">Semua / terbaru</option>
                  {(summary?.totals.available_years ?? []).map((yr) => (
                    <option key={yr} value={yr}>
                      {yr}
                    </option>
                  ))}
                </select>
              </div>
            </div>
          </div>

          <div className="mt-6 rounded border border-line bg-surface-soft p-4">
            <CascadingRegionFilter
              value={regionFilter}
              onChange={setRegionFilter}
              variant="editorial"
            />
          </div>

          {error && (
            <div role="alert" className="mt-6 flex items-center justify-between gap-4 rounded border border-danger bg-surface p-4 text-sm text-danger">
              <span>{error}</span>
              <button
                type="button"
                onClick={handleRetry}
                className="min-h-11 shrink-0 rounded border border-line-strong bg-surface px-4 text-sm font-semibold text-forest"
              >
                Muat ulang
              </button>
            </div>
          )}

          {isLoading ? (
            <div className="mt-8 grid gap-4 md:grid-cols-2 lg:grid-cols-3" aria-busy="true">
              {[1, 2, 3].map((idx) => (
                <div key={idx} className="h-36 animate-pulse rounded border border-line bg-surface-soft" />
              ))}
            </div>
          ) : (
            <div className="mt-8 overflow-x-auto border-y border-line">
              <table className="w-full border-collapse text-left text-sm">
                <caption className="sr-only">
                  Statistik dan status integrasi ML lima sektor Geoportal Aceh
                </caption>
                <thead>
                  <tr className="border-b border-line-strong">
                    <th scope="col" className="py-3 pr-4 font-semibold text-ink-2">Sektor</th>
                    <th scope="col" className="py-3 pr-4 font-semibold text-ink-2">Jumlah Data</th>
                    <th scope="col" className="py-3 pr-4 font-semibold text-ink-2">Fitur Spasial</th>
                    <th scope="col" className="py-3 pr-4 font-semibold text-ink-2">Status Analisis ML</th>
                    <th scope="col" className="py-3 pr-4 font-semibold text-ink-2">Pembaruan</th>
                    <th scope="col" className="py-3 text-right font-semibold text-ink-2">Tautan</th>
                  </tr>
                </thead>
                <tbody>
                  {visibleDomains.map((domain) => {
                    const mlInfo = summary?.ml.sectors[domain.slug];
                    const mappedStatus = mapDomainStatus(mlInfo);
                    const recCount = sectorRecordCount(domain.slug);
                    const geoCount = sectorGeoCount(domain.slug);
                    const updated = sectorUpdated(domain.slug);

                    return (
                      <tr key={domain.slug} className="border-b border-line hover:bg-surface-soft">
                        <th scope="row" className="py-4 pr-4 font-semibold text-ink">
                          {domain.name}
                          <span className="mt-1 block max-w-xs text-xs font-normal text-ink-3">
                            {domain.summary}
                          </span>
                        </th>
                        <td data-numeric className="py-4 pr-4 text-ink">
                          {error ? 'Belum tersedia' : `${formatNullableNumber(recCount)} rekaman`}
                          {domain.slug === 'pertanian' && summary && summary.sectors.pertanian.total_area_ha > 0 && (
                            <span className="block text-xs text-ink-3">
                              {formatNullableNumber(summary.sectors.pertanian.total_area_ha)} Ha
                            </span>
                          )}
                          {domain.slug === 'kebencanaan' && summary && (
                            <span className="block text-xs text-ink-3">
                              {summary.sectors.kebencanaan.incidents_count} insiden · {summary.sectors.kebencanaan.zones_count} zona
                            </span>
                          )}
                        </td>
                        <td data-numeric className="py-4 pr-4 text-ink-2">
                          {error ? 'Belum tersedia' : `${formatNullableNumber(geoCount)} geometri`}
                        </td>
                        <td className="py-4 pr-4">
                          <StatusTag status={mappedStatus.status}>{mappedStatus.label}</StatusTag>
                        </td>
                        <td className="py-4 pr-4 text-xs text-ink-2">
                          {formatIsoDate(updated)}
                        </td>
                        <td className="py-4 text-right">
                          <Link
                            to={domain.href}
                            className="inline-flex min-h-11 items-center text-sm font-semibold text-forest underline-offset-4 hover:underline"
                          >
                            Buka status
                          </Link>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </section>

      <section aria-labelledby="home-ml-heading" className="bg-surface-soft">
        <div className="container-content py-12 md:py-16 lg:py-20">
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="max-w-prose">
              <p className="text-sm font-semibold text-ink-2">Publikasi Analisis Resmi</p>
              <h2 id="home-ml-heading" className="mt-2 text-2xl text-ink md:text-3xl">
                Latest Published Analysis
              </h2>
              <p className="mt-3 text-base text-ink-2">
                Hanya menampilkan hasil analisis Machine Learning berstatus PUBLISHED yang telah lolos
                evaluasi teknis dan tata kelola persetujuan publikasi. Model aktif internal tidak otomatis dipublikasikan.
              </p>
            </div>
            {summary && (
              <StatusTag
                status={
                  summary.ml.service_status === 'available'
                    ? 'available'
                    : summary.ml.service_status === 'degraded'
                      ? 'partial'
                      : 'unavailable'
                }
              >
                {summary.ml.service_status === 'available'
                  ? 'Layanan ML siap'
                  : summary.ml.service_status === 'degraded'
                    ? 'Layanan ML sebagian siap'
                    : 'Layanan ML tidak tersedia'}
              </StatusTag>
            )}
          </div>

          {!isLoading && !error && publishedPublications.length === 0 && (
            <div className="mt-8 rounded border border-line bg-surface p-6">
              <p className="text-base font-semibold text-ink">
                {summary?.ml.publication_schema_ready
                  ? 'Belum ada hasil analisis yang dipublikasikan.'
                  : 'Skema publikasi belum siap.'}
              </p>
              <p className="mt-2 max-w-prose text-sm text-ink-2">
                {summary?.ml.publication_schema_ready
                  ? 'Setiap publikasi wajib melewati tata kelola dataset, evaluasi model kanonik, dan persetujuan publikasi sebelum dapat tampil kepada masyarakat.'
                  : 'Database belum menyediakan skema yang diperlukan untuk memeriksa publikasi.'}{' '}
                Katalog sistem:{' '}
                {summary?.ml.catalog_seeded
                  ? `${summary.ml.catalog_sectors_count} sektor, ${summary.ml.catalog_targets_count} target terdaftar.`
                  : 'belum di-seed.'}
              </p>
            </div>
          )}

          {!isLoading && !error && publishedPublications.length > 0 && (
            <div className="mt-8 grid gap-6 md:grid-cols-2">
              {publishedPublications.map((pub) => (
                <PublishedAnalysisCard key={pub.publication_uuid} publication={pub} compact />
              ))}
            </div>
          )}
        </div>
      </section>
    </>
  );
}
