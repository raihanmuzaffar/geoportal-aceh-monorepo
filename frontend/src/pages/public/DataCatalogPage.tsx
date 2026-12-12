import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import Breadcrumb from '../../components/ui/Breadcrumb';
import ButtonLink from '../../components/ui/ButtonLink';
import FilterSelect from '../../components/ui/FilterSelect';
import Reveal from '../../components/ui/Reveal';
import SearchField from '../../components/ui/SearchField';
import StatusTag from '../../components/ui/StatusTag';
import { datasetMetadataFields } from '../../data/datasets';
import {
  publicIntelligenceService,
  type PublicDatasetSummary,
} from '../../services/publicIntelligenceService';
import type { SectorSlug } from '../../services/publicSummaryService';
import { formatNullableNumber, sanitizeErrorMessage } from '../../utils/formatters';

const SECTOR_OPTIONS = [
  { value: '', label: 'Semua sektor' },
  { value: 'kependudukan', label: 'Kependudukan' },
  { value: 'kesehatan', label: 'Kesehatan' },
  { value: 'pendidikan', label: 'Pendidikan' },
  { value: 'pertanian', label: 'Pertanian' },
  { value: 'kebencanaan', label: 'Kebencanaan' },
];

const STATUS_OPTIONS = [
  { value: 'PUBLISHED', label: 'Dipublikasikan (PUBLISHED)' },
];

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

function CatalogEmptyState({
  schemaReady,
  hasFilters,
  onClear,
}: {
  schemaReady: boolean;
  hasFilters: boolean;
  onClear: () => void;
}) {
  if (hasFilters) {
    return (
      <div className="max-w-prose animate-rise-in border-y border-line py-10">
        <h2 className="text-2xl text-ink">Tidak ada dataset yang cocok</h2>
        <p className="mt-4 text-ink-2">
          Tidak ada dataset publik yang sesuai dengan pencarian dan filter saat ini.
          Hapus filter untuk melihat seluruh katalog terpublikasi.
        </p>
        <button
          type="button"
          onClick={onClear}
          className="mt-6 inline-flex min-h-11 items-center rounded border border-forest bg-forest px-5 text-sm font-semibold text-paper transition-[background-color,border-color,color,transform] duration-200 ease-editorial hover:bg-forest-deep active:translate-y-px"
        >
          Hapus semua filter
        </button>
      </div>
    );
  }

  return (
    <div className="grid animate-rise-in gap-10 border-y border-line py-10 lg:grid-cols-12 lg:gap-12">
      <div className="lg:col-span-7">
        <p className="text-sm font-semibold text-ink-2">Status katalog publik</p>
        <h2 className="mt-3 text-2xl text-ink md:text-3xl">
          {schemaReady
            ? 'Belum ada dataset dengan status PUBLISHED.'
            : 'Skema publikasi katalog belum tersedia.'}
        </h2>
        <p className="mt-4 max-w-prose text-ink-2">
          Katalog ini terhubung langsung ke API publik Laravel dan hanya menampilkan
          dataset terverifikasi yang telah lolos Publication Gate (berstatus PUBLISHED).
          Dataset internal, data uji, dan data simulasi tidak ditampilkan di halaman publik.
        </p>
        <div className="mt-6 flex flex-wrap gap-3">
          <ButtonLink to="/analitik" variant="primary">
            Lihat ringkasan analitik
          </ButtonLink>
          <ButtonLink to="/webgis" variant="text">
            Buka WebGIS
          </ButtonLink>
        </div>
      </div>
      <div className="lg:col-span-5 lg:border-l lg:border-line lg:pl-8">
        <h3 className="text-sm font-semibold text-ink">Standar metadata publik</h3>
        <dl className="mt-4 space-y-3">
          {datasetMetadataFields.map((field) => (
            <div key={field.label}>
              <dt className="text-sm font-semibold text-ink">{field.label}</dt>
              <dd className="text-sm text-ink-2">{field.description}</dd>
            </div>
          ))}
        </dl>
      </div>
    </div>
  );
}

export default function DataCatalogPage() {
  const [query, setQuery] = useState('');
  const [sector, setSector] = useState<SectorSlug | ''>('');
  const [yearInput, setYearInput] = useState('');
  const [statusFilter, setStatusFilter] = useState<'PUBLISHED'>('PUBLISHED');
  const [page, setPage] = useState(1);

  const [items, setItems] = useState<PublicDatasetSummary[]>([]);
  const [meta, setMeta] = useState({
    current_page: 1,
    per_page: 12,
    total: 0,
    last_page: 1,
    publication_schema_ready: true,
  });
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [reloadNonce, setReloadNonce] = useState(0);

  const loadCatalog = useCallback(async (signal?: AbortSignal) => {
    setIsLoading(true);
    setError(null);
    try {
      const parsedYear = /^\d{4}$/.test(yearInput.trim()) ? Number(yearInput.trim()) : null;
      const res = await publicIntelligenceService.getPublicDatasets(
        {
          search: query.trim() || undefined,
          sector: sector || undefined,
          tahun: parsedYear,
          status: statusFilter,
          page,
          per_page: 12,
        },
        signal,
      );
      if (!signal?.aborted) {
        setItems(res.items);
        setMeta(res.meta);
      }
    } catch (caught: unknown) {
      if (!signal?.aborted) {
        setError(sanitizeErrorMessage(caught, 'Gagal memuat katalog dataset publik.'));
      }
    } finally {
      if (!signal?.aborted) {
        setIsLoading(false);
      }
    }
  }, [page, query, sector, statusFilter, yearInput]);

  useEffect(() => {
    const controller = new AbortController();
    void loadCatalog(controller.signal);
    return () => controller.abort();
  }, [loadCatalog, reloadNonce]);

  const hasActiveFilters = query.trim() !== '' || sector !== '' || yearInput.trim() !== '';

  const clearFilters = () => {
    setQuery('');
    setSector('');
    setYearInput('');
    setStatusFilter('PUBLISHED');
    setPage(1);
  };

  return (
    <>
      <section aria-labelledby="data-heading" className="border-b border-line">
        <div className="container-content py-12 md:py-16 lg:py-24">
          <Breadcrumb
            items={[{ label: 'Beranda', to: '/' }, { label: 'Katalog Data' }]}
          />

          <div className="mt-8 grid gap-10 lg:grid-cols-12 lg:items-end">
            <div className="lg:col-span-7">
              <p className="text-sm font-semibold text-ink-2">Katalog data publik</p>
              <h1
                id="data-heading"
                className="mt-3 text-3xl text-ink md:text-4xl"
              >
                Katalog Data Geospasial
              </h1>
              <p className="mt-5 max-w-prose text-lg leading-relaxed text-ink-2">
                Menampilkan metadata dataset terverifikasi yang telah disahkan melalui
                Publication Gate, lengkap dengan sumber resmi, periode, cakupan wilayah,
                dan tanggal pembaruan.
              </p>
            </div>
            <div className="lg:col-span-5">
              <SearchField
                id="cari-dataset"
                label="Cari dataset publik"
                value={query}
                onChange={(val) => {
                  setQuery(val);
                  setPage(1);
                }}
                placeholder="Contoh: kependudukan, BPS, Aceh"
                hint="Pencarian dikirim ke endpoint publik Laravel."
              />
            </div>
          </div>
        </div>
      </section>

      <section
        aria-labelledby="filter-data-heading"
        className="border-b border-line bg-surface-soft"
      >
        <div className="container-content py-6 md:py-8">
          <div className="flex flex-wrap items-end justify-between gap-4">
            <div>
              <h2
                id="filter-data-heading"
                className="text-sm font-semibold text-ink"
              >
                Filter katalog publik
              </h2>
              <p className="mt-1 text-xs text-ink-3">
                Hanya menampilkan dataset dengan status publikasi PUBLISHED.
              </p>
            </div>
            {hasActiveFilters ? (
              <button
                type="button"
                onClick={clearFilters}
                className="inline-flex min-h-11 items-center rounded border border-line-strong bg-surface px-4 text-sm font-semibold text-forest transition-[background-color,border-color,color,transform] duration-200 ease-editorial hover:bg-forest-soft active:translate-y-px"
              >
                Bersihkan filter
              </button>
            ) : null}
          </div>

          <div className="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <FilterSelect
              id="filter-sektor"
              label="Sektor"
              value={sector}
              onChange={(val) => {
                setSector(val as SectorSlug | '');
                setPage(1);
              }}
              options={SECTOR_OPTIONS}
            />
            <div>
              <label htmlFor="filter-tahun-publik" className="block text-sm font-semibold text-ink">
                Tahun data
              </label>
              <input
                id="filter-tahun-publik"
                type="number"
                min={1900}
                max={2100}
                value={yearInput}
                onChange={(e) => {
                  setYearInput(e.target.value);
                  setPage(1);
                }}
                placeholder="Semua tahun (mis. 2024)"
                className="mt-2 min-h-11 w-full rounded border border-line-strong bg-surface px-3 text-sm text-ink placeholder:text-ink-3"
              />
            </div>
            <FilterSelect
              id="filter-status-publik"
              label="Status publikasi"
              value={statusFilter}
              onChange={() => setStatusFilter('PUBLISHED')}
              options={STATUS_OPTIONS}
            />
          </div>

          <p role="status" aria-live="polite" className="mt-5 text-sm text-ink-3">
            {isLoading
              ? 'Memuat katalog dataset publik dari server...'
              : `${formatNullableNumber(meta.total)} dataset publik tersedia.`}
          </p>
        </div>
      </section>

      <section
        aria-labelledby="daftar-dataset-heading"
        className="container-content py-12 md:py-16 lg:py-24"
      >
        <h2 id="daftar-dataset-heading" className="sr-only">
          Daftar dataset publik
        </h2>

        {error ? (
          <div role="alert" className="rounded border border-danger/30 bg-surface p-6">
            <p className="text-base font-semibold text-danger">Gagal memuat katalog dataset publik</p>
            <p className="mt-2 text-sm text-ink-2">{error}</p>
            <button
              type="button"
              onClick={() => setReloadNonce((n) => n + 1)}
              className="mt-4 inline-flex min-h-11 items-center rounded border border-line-strong bg-surface px-4 text-sm font-semibold text-forest hover:bg-forest-soft"
            >
              Muat ulang katalog
            </button>
          </div>
        ) : isLoading ? (
          <div role="status" className="border-y border-line py-10 text-sm text-ink-2">
            Memuat data katalog dari layanan Laravel...
          </div>
        ) : items.length === 0 ? (
          <CatalogEmptyState
            schemaReady={meta.publication_schema_ready}
            hasFilters={hasActiveFilters}
            onClear={clearFilters}
          />
        ) : (
          <>
            <ul className="border-t border-line">
              {items.map((dataset, index) => (
                <li
                  key={dataset.id}
                  className="border-b border-line py-6 transition-colors duration-150 ease-editorial hover:bg-surface-soft"
                >
                  <Reveal delay={Math.min(index * 45, 180)}>
                    <div className="grid gap-4 md:grid-cols-12 md:gap-6">
                      <div className="md:col-span-8">
                        <div className="flex flex-wrap items-center gap-3">
                          <h3 className="font-display text-xl text-ink">
                            <Link
                              to={`/data/${dataset.slug}`}
                              className="underline-offset-4 transition-colors duration-200 ease-editorial hover:underline"
                            >
                              {dataset.title}
                            </Link>
                          </h3>
                          <StatusTag status="available">Dipublikasikan (PUBLISHED)</StatusTag>
                        </div>
                        <p className="mt-2 max-w-prose text-sm leading-relaxed text-ink-2">
                          {dataset.summary}
                        </p>
                        <dl className="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-xs text-ink-3">
                          <div className="flex gap-1">
                            <dt>Sektor:</dt>
                            <dd>{dataset.sector_name}</dd>
                          </div>
                          <div className="flex gap-1">
                            <dt>Sumber:</dt>
                            <dd>{dataset.source}</dd>
                          </div>
                          {dataset.period_year !== null ? (
                            <div className="flex gap-1">
                              <dt>Tahun:</dt>
                              <dd>{dataset.period_year}</dd>
                            </div>
                          ) : null}
                          <div className="flex gap-1">
                            <dt>Wilayah:</dt>
                            <dd>{dataset.region_scope}</dd>
                          </div>
                          <div className="flex gap-1">
                            <dt>Diperbarui:</dt>
                            <dd>{formatDate(dataset.updated_at)}</dd>
                          </div>
                        </dl>
                      </div>
                      <div className="md:col-span-4 md:text-right">
                        <Link
                          to={`/data/${dataset.slug}`}
                          className="inline-flex min-h-11 items-center text-sm font-semibold text-forest underline-offset-4 transition-colors duration-200 ease-editorial hover:underline"
                        >
                          Lihat detail dataset
                        </Link>
                      </div>
                    </div>
                  </Reveal>
                </li>
              ))}
            </ul>

            {meta.last_page > 1 ? (
              <nav aria-label="Paginasi katalog" className="mt-8 flex items-center justify-between gap-4">
                <p className="text-sm text-ink-2">
                  Halaman {meta.current_page} dari {meta.last_page}
                </p>
                <div className="flex gap-2">
                  <button
                    type="button"
                    disabled={page <= 1}
                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                    className="inline-flex min-h-11 items-center rounded border border-line-strong bg-surface px-4 text-sm font-semibold text-ink disabled:opacity-50"
                  >
                    Sebelumnya
                  </button>
                  <button
                    type="button"
                    disabled={page >= meta.last_page}
                    onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
                    className="inline-flex min-h-11 items-center rounded border border-line-strong bg-surface px-4 text-sm font-semibold text-ink disabled:opacity-50"
                  >
                    Berikutnya
                  </button>
                </div>
              </nav>
            ) : null}
          </>
        )}
      </section>
    </>
  );
}
