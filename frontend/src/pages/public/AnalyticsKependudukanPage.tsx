import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';
import ClusterDistribution from '../../components/analytics/ClusterDistribution';
import ClusterScatter, {
  type ClusterFilterValue,
} from '../../components/analytics/ClusterScatter';
import PublishedAnalysisCard from '../../components/analytics/PublishedAnalysisCard';
import { clusterMarkers } from '../../components/analytics/clusterPresentation';
import ButtonLink from '../../components/ui/ButtonLink';
import Reveal from '../../components/ui/Reveal';
import StatusTag from '../../components/ui/StatusTag';
import {
  publicIntelligenceService,
  type PublicSectorAnalytics,
} from '../../services/publicIntelligenceService';
import type { KependudukanClusterId, KependudukanClusterRow } from '../../data/kependudukan';

type SortKey =
  | 'kode'
  | 'wilayah'
  | 'penduduk'
  | 'kepadatan'
  | 'laju'
  | 'cluster';

type SortDirection = 'asc' | 'desc';

type SortState = {
  key: SortKey;
  direction: SortDirection;
};

const decimalFormat = new Intl.NumberFormat('id-ID', {
  minimumFractionDigits: 1,
  maximumFractionDigits: 1,
});

const integerFormat = new Intl.NumberFormat('id-ID');

function formatDecimal(value: number) {
  return decimalFormat.format(value);
}

function formatInteger(value: number) {
  return integerFormat.format(value);
}

function normalizePublishedClusterRow(row: Record<string, unknown>): KependudukanClusterRow {
  const code = String(row.kode_wilayah ?? '').trim();
  const name = String(row.nama_wilayah ?? '').trim();
  const population = Number(row.jumlah_penduduk);
  const density = Number(row.kepadatan_penduduk_per_km2 ?? row.kepadatan);
  const growth = Number(row.laju_pertumbuhan_penduduk_persen ?? row.laju_pertumbuhan);
  const cluster = Number(row.cluster_id);

  if (
    !code ||
    !name ||
    !Number.isFinite(population) ||
    !Number.isFinite(density) ||
    !Number.isFinite(growth) ||
    !Number.isInteger(cluster) ||
    cluster < 0
  ) {
    throw new Error('Format baris publikasi clustering kependudukan tidak valid.');
  }

  return {
    kode: code,
    kabupatenKota: name,
    jumlahPenduduk: population,
    kepadatanPerKm2: density,
    lajuPertumbuhan: growth,
    cluster: cluster as KependudukanClusterId,
  };
}

function sortValue(row: KependudukanClusterRow, key: SortKey) {
  switch (key) {
    case 'kode':
      return Number(row.kode);
    case 'wilayah':
      return row.kabupatenKota;
    case 'penduduk':
      return row.jumlahPenduduk;
    case 'kepadatan':
      return row.kepadatanPerKm2;
    case 'laju':
      return row.lajuPertumbuhan;
    case 'cluster':
      return row.cluster;
  }
}

function ClusterBadge({ cluster }: { cluster: KependudukanClusterId }) {
  const marker = clusterMarkers[cluster] ?? { shapeClass: 'rounded-full', fill: '#64748b' };

  return (
    <span className="inline-flex items-center gap-2 border border-line-strong px-2 py-0.5 text-xs font-semibold text-ink-2">
      <span
        aria-hidden="true"
        className={`block h-2 w-2 ${marker.shapeClass}`}
        style={{ backgroundColor: marker.fill }}
      />
      Cluster {cluster}
    </span>
  );
}

function SortHeader({
  label,
  sortKey,
  sort,
  onSort,
  align = 'left',
}: {
  label: string;
  sortKey: SortKey;
  sort: SortState;
  onSort: (key: SortKey) => void;
  align?: 'left' | 'right';
}) {
  const active = sort.key === sortKey;
  const SortIcon = active
    ? sort.direction === 'asc'
      ? ArrowUp
      : ArrowDown
    : ArrowUpDown;

  return (
    <th
      scope="col"
      aria-sort={
        active
          ? sort.direction === 'asc'
            ? 'ascending'
            : 'descending'
          : 'none'
      }
      className="border-b border-line p-0 font-semibold text-ink-2"
    >
      <button
        type="button"
        onClick={() => onSort(sortKey)}
        className={`inline-flex min-h-11 w-full items-center gap-1.5 px-3 py-2 text-xs font-semibold transition-colors duration-150 ease-editorial hover:text-ink ${
          align === 'right' ? 'justify-end text-right' : 'text-left'
        }`}
      >
        {label}
        <SortIcon
          aria-hidden="true"
          size={14}
          strokeWidth={1.75}
          className={active ? 'text-forest' : 'text-ink-3'}
        />
      </button>
    </th>
  );
}

export default function AnalyticsKependudukanPage() {
  const [rows, setRows] = useState<KependudukanClusterRow[]>([]);
  const [sectorAnalytics, setSectorAnalytics] = useState<PublicSectorAnalytics | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [fetchError, setFetchError] = useState<string | null>(null);
  const [activeCluster, setActiveCluster] =
    useState<ClusterFilterValue>('all');
  const [sort, setSort] = useState<SortState>({
    key: 'kode',
    direction: 'asc',
  });

  useEffect(() => {
    const controller = new AbortController();

    async function loadClusterResults() {
      setIsLoading(true);
      setFetchError(null);

      try {
        const analyticsData = await publicIntelligenceService.getSectorAnalytics(
          'kependudukan',
          {},
          controller.signal,
        );
        if (controller.signal.aborted) return;

        setSectorAnalytics(analyticsData);

        const publishedClustering = analyticsData?.ml_analyses.clustering ?? [];
        const publishedClusterRows = publishedClustering[0]?.public_payload?.rows;
        const liveRows: KependudukanClusterRow[] = Array.isArray(publishedClusterRows)
          ? publishedClusterRows.map((row: unknown) => {
              if (!row || typeof row !== 'object' || Array.isArray(row)) {
                throw new Error('Format baris publikasi clustering kependudukan tidak valid.');
              }
              return normalizePublishedClusterRow(row as Record<string, unknown>);
            })
          : [];

        setRows(liveRows);
      } catch (error) {
        if (!controller.signal.aborted) {
          setFetchError(
            error instanceof Error
              ? error.message
              : 'Gagal memuat data analitik kependudukan dari backend.',
          );
        }
      } finally {
        if (!controller.signal.aborted) setIsLoading(false);
      }
    }

    void loadClusterResults();

    return () => {
      controller.abort();
    };
  }, []);

  const filteredRows = useMemo(
    () =>
      activeCluster === 'all'
        ? rows
        : rows.filter(
            (row) => row.cluster === activeCluster,
          ),
    [activeCluster, rows],
  );

  const sortedRows = useMemo(() => {
    const multiplier = sort.direction === 'asc' ? 1 : -1;

    return [...filteredRows].sort((a, b) => {
      const aValue = sortValue(a, sort.key);
      const bValue = sortValue(b, sort.key);

      if (typeof aValue === 'string' && typeof bValue === 'string') {
        return aValue.localeCompare(bValue, 'id') * multiplier;
      }

      return (Number(aValue) - Number(bValue)) * multiplier;
    });
  }, [filteredRows, sort]);
  const clusterPublications = sectorAnalytics?.ml_analyses.clustering ?? [];

  const highestDensity = useMemo(
    () =>
      rows.reduce<KependudukanClusterRow | null>(
        (highest, row) =>
          !highest || row.kepadatanPerKm2 > highest.kepadatanPerKm2
            ? row
            : highest,
        null,
      ),
    [rows],
  );

  function handleSort(key: SortKey) {
    setSort((current) => {
      if (current.key === key) {
        return {
          key,
          direction: current.direction === 'asc' ? 'desc' : 'asc',
        };
      }

      return {
        key,
        direction: key === 'wilayah' ? 'asc' : 'desc',
      };
    });
  }

  const filterStatus =
    activeCluster === 'all'
      ? `Menampilkan seluruh ${rows.length} wilayah.`
      : `Filter Cluster ${activeCluster}: ${filteredRows.length} dari ${rows.length} wilayah. Grafik dan tabel memakai filter yang sama.`;

  return (
    <article>
      <div className="container-content py-12 md:py-16 lg:py-24">
        {isLoading && (
          <div
            role="status"
            className="mb-8 border border-line bg-surface px-4 py-3 text-sm text-ink-2"
          >
            Memuat hasil clustering kependudukan...
          </div>
        )}
        {fetchError && (
          <div
            role="alert"
            className="mb-8 border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
          >
            <p>{fetchError}</p>
            <button
              type="button"
              onClick={() => window.location.reload()}
              className="mt-3 min-h-11 border border-red-300 bg-white px-4 font-semibold"
            >
              Muat ulang halaman
            </button>
          </div>
        )}
        <nav aria-label="Breadcrumb" className="text-sm text-ink-2">
          <ol className="flex flex-wrap items-center gap-2">
            <li>
              <Link
                to="/"
                className="underline-offset-4 transition-colors duration-200 ease-editorial hover:underline"
              >
                Home
              </Link>
            </li>
            <li aria-hidden="true">/</li>
            <li>
              <Link
                to="/analitik"
                className="underline-offset-4 transition-colors duration-200 ease-editorial hover:underline"
              >
                Analitik
              </Link>
            </li>
            <li aria-hidden="true">/</li>
            <li aria-current="page" className="text-ink">
              Kependudukan
            </li>
          </ol>
        </nav>

        <header className="mt-8 grid gap-10 lg:grid-cols-12 lg:items-end lg:gap-12">
          <div className="lg:col-span-7">
            <p className="text-sm font-semibold text-ink-2">
              Analitik Kependudukan
            </p>
            <h1 className="mt-3 text-3xl text-ink md:text-4xl">
              Statistik Historis, Clustering K-Means &amp; Proyeksi SARIMAX
            </h1>
            <div className="mt-5 flex flex-wrap items-center gap-3">
              <StatusTag
                status={
                  fetchError || sectorAnalytics?.summary.publication_schema_ready === false
                    ? 'unavailable'
                    : clusterPublications.length > 0
                    ? 'available'
                    : rows.length > 0
                      ? 'partial'
                      : 'unavailable'
                }
              >
                {fetchError
                  ? 'Data analitik tidak dapat dimuat'
                  : sectorAnalytics?.summary.publication_schema_ready === false
                  ? 'Skema publikasi belum siap'
                  : clusterPublications.length > 0
                  ? `${clusterPublications.length} publikasi clustering berstatus PUBLISHED`
                  : rows.length > 0
                    ? 'Hasil cluster PUBLISHED tersedia'
                    : 'Belum ada hasil analisis yang dipublikasikan'}
              </StatusTag>
              <span className="text-sm text-ink-3">
                {fetchError
                  ? 'Belum tersedia'
                  : rows.length > 0
                  ? `${rows.length} wilayah terdata dari backend`
                  : `${sectorAnalytics?.summary.records_count ?? 0} rekaman populations di DB`}
              </span>
            </div>
            <p className="mt-5 max-w-prose text-lg text-ink-2">
              Halaman ini memisahkan statistik historis, hasil clustering, dan proyeksi SARIMAX.
              Hasil model hanya tampil jika status publikasinya PUBLISHED.
            </p>
          </div>

          <aside
            aria-labelledby="model-summary-heading"
            className="lg:col-span-5"
          >
            <h2
              id="model-summary-heading"
              className="text-sm font-semibold text-ink-2"
            >
              Ringkasan Publikasi Kependudukan
            </h2>
            {(() => {
              const latestPub = clusterPublications[0];
              const sil = latestPub?.evaluation_summary?.silhouette_score;
              return (
                <>
                  <dl className="mt-3 grid grid-cols-2 gap-x-6 gap-y-4 border-y border-line py-5">
                    <div>
                      <dt className="text-xs text-ink-3">Model Terpublikasi</dt>
                      <dd className="mt-1 text-base font-semibold text-ink">
                        {latestPub ? latestPub.algorithm : 'Belum tersedia'}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-xs text-ink-3">Wilayah Pada Tabel</dt>
                      <dd data-numeric className="mt-1 text-base font-semibold text-ink">
                        {rows.length > 0 ? rows.length : 'Belum tersedia'}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-xs text-ink-3">Periode Data</dt>
                      <dd className="mt-1 text-base font-semibold text-ink">
                        {latestPub?.data_period ?? 'Belum tersedia'}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-xs text-ink-3">Silhouette Score</dt>
                      <dd data-numeric className="mt-1 text-base font-semibold text-ink">
                        {typeof sil === 'number' && Number.isFinite(sil) ? sil.toFixed(4) : 'Belum tersedia'}
                      </dd>
                    </div>
                  </dl>
                  <p className="mt-3 text-xs text-ink-3">
                    {latestPub
                      ? `Sumber resmi: ${latestPub.data_source} (Model v${latestPub.model_version.version ?? 'aktif'}).`
                      : 'Metrik model tidak ditampilkan secara sintetis apabila belum ada publikasi PUBLISHED.'}
                  </p>
                </>
              );
            })()}
          </aside>
        </header>

        <div className="mt-8 max-w-prose border-l-2 border-earth pl-4">
          <p className="text-sm font-semibold text-ink">Batas hasil dan metodologi</p>
          <p className="mt-2 text-sm text-ink-2">
            Clustering K-Means bersifat eksploratif dan tidak menunjukkan tingkat risiko atau peringkat
            kesejahteraan otomatis. Proyeksi SARIMAX menyertakan periode historis serta batas asumsi tren.
          </p>
        </div>
      </div>

      {/* Publikasi Resmi Kependudukan (K-Means & SARIMAX) */}
      {(sectorAnalytics?.published_publications.length ?? 0) > 0 ? (
        <section className="container-content pb-12">
          <h2 className="text-2xl text-ink">Publikasi Kependudukan Resmi (PUBLISHED)</h2>
          <div className="mt-4 grid gap-6 md:grid-cols-2">
            {sectorAnalytics?.published_publications.map((pub) => (
              <PublishedAnalysisCard key={pub.publication_uuid} publication={pub} showDetailLink={false} />
            ))}
          </div>
        </section>
      ) : !isLoading && rows.length === 0 ? (
        <section className="container-content pb-12">
          <div className="rounded border border-line bg-surface p-6">
            <h2 className="text-lg font-semibold text-ink">
              {fetchError
                ? 'Data analitik tidak dapat dimuat.'
                : sectorAnalytics?.publication_schema_ready
                ? 'Belum ada hasil analisis yang dipublikasikan.'
                : 'Skema publikasi belum siap.'}
            </h2>
            <p className="mt-2 max-w-prose text-sm text-ink-2">
              {fetchError
                ? fetchError
                : sectorAnalytics?.publication_schema_ready
                ? 'Database belum menyimpan hasil clustering maupun proyeksi SARIMAX berstatus PUBLISHED untuk sektor kependudukan.'
                : 'Database belum menyediakan skema yang diperlukan untuk memeriksa status publikasi.'}
            </p>
          </div>
        </section>
      ) : null}

      <section
        aria-labelledby="komposisi-heading"
        className="border-y border-line bg-surface-soft"
      >
        <div className="container-content py-12 md:py-16">
          <Reveal className="grid gap-8 lg:grid-cols-12 lg:gap-12">
            <div className="lg:col-span-4">
              <h2 id="komposisi-heading" className="text-2xl text-ink">
                Komposisi cluster
              </h2>
              <p className="mt-4 text-base text-ink-2">
                Komposisi dihitung dari hasil clustering berstatus PUBLISHED yang dikirim backend.
              </p>
              {rows.length > 0 && (
                <p className="mt-4 text-xs text-ink-3">
                  Angka 0, 1, dan 2 adalah label keluaran model, bukan peringkat.
                </p>
              )}
            </div>
            <div className="lg:col-span-8">
              {rows.length > 0 ? (
                <ClusterDistribution rows={rows} />
              ) : (
                <p role="status" className="rounded border border-line bg-surface p-6 text-sm text-ink-2">
                  {fetchError
                    ? 'Komposisi cluster tidak dapat dimuat.'
                    : isLoading
                    ? 'Memuat hasil clustering.'
                    : sectorAnalytics?.publication_schema_ready === false
                      ? 'Skema publikasi belum siap untuk memeriksa komposisi cluster.'
                      : 'Belum ada hasil clustering PUBLISHED untuk ditampilkan.'}
                </p>
              )}
            </div>
          </Reveal>
        </div>
      </section>

      {rows.length > 0 && (
        <section
          aria-labelledby="sebaran-heading"
          className="container-content py-12 md:py-16 lg:py-24"
        >
        <Reveal className="grid gap-10 lg:grid-cols-12 lg:gap-12">
          <div className="lg:col-span-8">
            <div className="max-w-prose">
              <p className="text-sm font-semibold text-ink-2">Sebaran wilayah</p>
              <h2
                id="sebaran-heading"
                className="mt-3 text-2xl text-ink md:text-3xl"
              >
                Tiga fitur dalam satu pandangan
              </h2>
              <p className="mt-4 text-base text-ink-2">
                Setiap titik adalah satu kabupaten/kota. Posisi mendatar
                menunjukkan kepadatan, posisi tegak menunjukkan laju
                pertumbuhan, dan ukuran titik menunjukkan jumlah penduduk.
              </p>
            </div>

            <div className="mt-6 border border-line bg-surface p-4 md:p-6">
              <ClusterScatter
                rows={rows}
                activeCluster={activeCluster}
                onClusterChange={setActiveCluster}
              />
            </div>
          </div>

          <aside aria-labelledby="baca-grafik-heading" className="lg:col-span-4">
            <h2 id="baca-grafik-heading" className="text-xl text-ink">
              Membaca grafik
            </h2>
            <ul className="mt-4 space-y-3 border-y border-line py-5 text-sm text-ink-2">
              <li>
                Warna dan bentuk penanda membedakan cluster. Teks pada legenda
                dan tabel tetap menjadi rujukan utama.
              </li>
              <li>
                Skala log pada sumbu mendatar merentangkan jarak antarnilai
                rendah dan merapatkan nilai tinggi agar pola wilayah tetap
                terbaca.
              </li>
              <li>
                Ukuran titik mengikuti jumlah penduduk, bukan kepadatan atau
                skor model.
              </li>
            </ul>

            <div className="mt-6">
              <h3 className="text-sm font-semibold text-ink">
                Kepadatan tertinggi
              </h3>
              {highestDensity ? (
                <p className="mt-2 text-sm text-ink-2">
                  {highestDensity.kabupatenKota} memiliki kepadatan{' '}
                  {formatInteger(highestDensity.kepadatanPerKm2)} jiwa/km² dan
                  laju pertumbuhan {formatDecimal(highestDensity.lajuPertumbuhan)}%.
                  Wilayah ini berada pada Cluster {highestDensity.cluster}.
                </p>
              ) : (
                <p className="mt-2 text-sm text-ink-2">
                  Data kepadatan tertinggi belum tersedia.
                </p>
              )}
            </div>

            <div className="mt-6 border-l-2 border-line-strong pl-4">
              <p className="text-sm text-ink-2">
                Peta cluster tidak ditampilkan karena geometri batas
                administrasi resmi belum tersedia. Tabel di bawah memuat seluruh
                nilai wilayah.
              </p>
            </div>
          </aside>
        </Reveal>
        </section>
      )}

      {rows.length > 0 && (
        <section
          aria-labelledby="tabel-heading"
          className="border-y border-line bg-surface-soft"
        >
        <div className="container-content py-12 md:py-16 lg:py-24">
          <div>
            <div className="max-w-prose">
              <h2 id="tabel-heading" className="text-2xl text-ink md:text-3xl">
                Hasil per kabupaten/kota
              </h2>
              <p className="mt-4 text-base text-ink-2">
                Klik judul kolom untuk mengurutkan. Filter cluster dari grafik
                di atas juga berlaku pada tabel ini.
              </p>
            </div>

            <div className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <p className="text-sm text-ink-2" role="status">
                {filterStatus}
              </p>
              {activeCluster !== 'all' && (
                <button
                  type="button"
                  onClick={() => setActiveCluster('all')}
                  className="inline-flex min-h-11 shrink-0 items-center justify-center border border-line-strong bg-surface px-4 text-sm font-semibold text-forest transition-colors duration-200 ease-editorial hover:bg-forest-soft"
                >
                  Tampilkan semua cluster
                </button>
              )}
            </div>

            <div className="mt-6 hidden border-y border-line md:block">
              <table
                key={`table-${sortedRows.length}-${activeCluster}`}
                className="w-full border-collapse text-left text-sm"
              >
                <caption className="sr-only">
                  Hasil clustering kependudukan untuk kabupaten/kota di
                  Aceh. Tabel dapat diurutkan berdasarkan kolom.
                </caption>
                <thead className="bg-surface-soft">
                  <tr>
                    <SortHeader
                      label="Kabupaten/kota"
                      sortKey="wilayah"
                      sort={sort}
                      onSort={handleSort}
                    />
                    <SortHeader
                      label="Penduduk (jiwa)"
                      sortKey="penduduk"
                      sort={sort}
                      onSort={handleSort}
                      align="right"
                    />
                    <SortHeader
                      label="Kepadatan (jiwa/km2)"
                      sortKey="kepadatan"
                      sort={sort}
                      onSort={handleSort}
                      align="right"
                    />
                    <SortHeader
                      label="Laju pertumbuhan (%)"
                      sortKey="laju"
                      sort={sort}
                      onSort={handleSort}
                      align="right"
                    />
                    <SortHeader
                      label="Cluster"
                      sortKey="cluster"
                      sort={sort}
                      onSort={handleSort}
                    />
                  </tr>
                </thead>
                <tbody>
                  {isLoading && (
                    <tr>
                      <td colSpan={5} className="px-3 py-8 text-center text-sm text-ink-2">
                        Memuat data hasil clustering...
                      </td>
                    </tr>
                  )}
                  {!isLoading && fetchError && (
                    <tr>
                      <td colSpan={5} className="px-3 py-8 text-center text-sm text-red-800">
                        Hasil clustering belum dapat dimuat.
                      </td>
                    </tr>
                  )}
                  {!isLoading && !fetchError && sortedRows.length === 0 && (
                    <tr>
                      <td colSpan={5} className="px-3 py-8 text-center text-sm text-ink-2">
                        Tidak ada wilayah pada filter cluster ini.
                      </td>
                    </tr>
                  )}
                  {sortedRows.map((row) => (
                    <tr
                      key={row.kode}
                      className="border-b border-line transition-colors duration-150 ease-editorial hover:bg-paper"
                    >
                      <th
                        scope="row"
                        className="px-3 py-3 font-semibold text-ink"
                      >
                        {row.kabupatenKota}
                      </th>
                      <td
                        data-numeric
                        className="px-3 py-3 text-right tabular-nums text-ink-2"
                      >
                        {formatInteger(row.jumlahPenduduk)}
                      </td>
                      <td
                        data-numeric
                        className="px-3 py-3 text-right tabular-nums text-ink-2"
                      >
                        {formatInteger(row.kepadatanPerKm2)}
                      </td>
                      <td
                        data-numeric
                        className="px-3 py-3 text-right tabular-nums text-ink-2"
                      >
                        {formatDecimal(row.lajuPertumbuhan)}
                      </td>
                      <td className="px-3 py-3">
                        <ClusterBadge cluster={row.cluster} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <ul className="mt-6 divide-y divide-line border-y border-line md:hidden">
              {sortedRows.map((row) => (
                <li key={row.kode} className="py-4">
                  <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 className="text-base font-semibold text-ink">
                      {row.kabupatenKota}
                    </h3>
                    <ClusterBadge cluster={row.cluster} />
                  </div>
                  <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2">
                    <div>
                      <dt className="text-xs text-ink-3">
                        Penduduk (jiwa)
                      </dt>
                      <dd
                        data-numeric
                        className="text-sm tabular-nums text-ink-2"
                      >
                        {formatInteger(row.jumlahPenduduk)}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-xs text-ink-3">
                        Kepadatan (jiwa/km2)
                      </dt>
                      <dd
                        data-numeric
                        className="text-sm tabular-nums text-ink-2"
                      >
                        {formatInteger(row.kepadatanPerKm2)}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-xs text-ink-3">
                        Laju pertumbuhan (%)
                      </dt>
                      <dd
                        data-numeric
                        className="text-sm tabular-nums text-ink-2"
                      >
                        {formatDecimal(row.lajuPertumbuhan)}
                      </dd>
                    </div>
                  </dl>
                </li>
              ))}
            </ul>

            <p className="mt-4 break-words text-xs text-ink-3">
              Sumber data: {clusterPublications[0]?.data_source ?? 'Tidak dicantumkan oleh backend.'}
            </p>
          </div>
        </div>
        </section>
      )}

      <div className="container-content py-10 md:py-12">
        <div className="grid gap-6 border-t border-line pt-8 lg:grid-cols-12">
          <div className="lg:col-span-7">
            <h2 className="text-sm font-semibold text-ink">Catatan sumber</h2>
            <p className="mt-3 max-w-prose text-sm text-ink-2">
              {sectorAnalytics?.published_publications[0]
                ? `Publikasi mencakup ${rows.length} wilayah pada periode ${sectorAnalytics.published_publications[0].data_period} dengan sumber ${sectorAnalytics.published_publications[0].data_source}.`
                : fetchError
                  ? 'Sumber data tidak dapat ditampilkan karena analitik gagal dimuat.'
                  : sectorAnalytics?.publication_schema_ready === false
                    ? 'Sumber dan periode belum dapat diperiksa karena skema publikasi belum siap.'
                    : 'Belum ada hasil PUBLISHED yang menyediakan sumber dan periode data.'}
            </p>
          </div>
          <div className="lg:col-span-5 lg:text-right">
            <ButtonLink to="/analitik" variant="secondary">
              Kembali ke analitik
            </ButtonLink>
          </div>
        </div>
      </div>
    </article>
  );
}
