import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search, AlertCircle } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import SectorMlPanel from '../../components/analytics/SectorMlPanel';
import SectorReadinessPanel from '../../components/analytics/SectorReadinessPanel';
import { kependudukanService } from '../../services/kependudukanService';
import { regionService, type RegionFilterSelection } from '../../services/regionService';
import type { PendudukItem } from '../../services/types';
import { useRBAC } from '../../utils/rbac';
import { CardSkeleton } from '../../components/ui/LoadingSkeleton';
import ErrorState from '../../components/ui/ErrorState';
import FormFieldError from '../../components/ui/FormFieldError';
import {
  extractLaravelValidationErrors,
  formatNullableNumber,
  sanitizeErrorMessage,
} from '../../utils/formatters';
import {
  DashboardStyles,
  Panel,
  Kpi,
  PageHeader,
  RowActions,
  Pager,
} from '../../components/ui/DashboardKit';
import {
  FIELD,
  LABEL,
  fmt,
  short,
  compact,
  niceMax,
  sanitizeCsvCell,
} from '../../components/ui/dashboardKitUtils';

export type { PendudukItem };

const ACEH_WILAYAH_LIST = [
  'Kota Banda Aceh',
  'Kab. Aceh Besar',
  'Kab. Pidie',
  'Kab. Pidie Jaya',
  'Kab. Bireuen',
  'Kab. Aceh Utara',
  'Kota Lhokseumawe',
  'Kab. Aceh Timur',
  'Kota Langsa',
  'Kab. Aceh Tamiang',
  'Kab. Aceh Tengah',
  'Kab. Bener Meriah',
  'Kab. Aceh Barat',
  'Kab. Nagan Raya',
  'Kab. Aceh Selatan',
  'Kab. Aceh Tenggara',
  'Kota Sabang',
];

const ROWS = 20;
const PAGE_SIZE = 5;

type ChartMode = 'penduduk' | 'kepadatan';

function PixelChart({
  items,
  wilayah,
  mode,
}: {
  items: PendudukItem[];
  wilayah: string[];
  mode: ChartMode;
}) {
  const [hover, setHover] = useState<number | null>(null);
  const cols = useMemo(
    () =>
      wilayah.map((w) => {
        const list = items.filter((d) => d.wilayah === w);
        const totalPenduduk = list.reduce((a, b) => a + b.total_penduduk, 0);
        const avgKepadatan = list.length
          ? Math.round(list.reduce((a, b) => a + b.kepadatan, 0) / list.length)
          : 0;
        const val = mode === 'penduduk' ? totalPenduduk : avgKepadatan;
        const ratio =
          list.length && totalPenduduk > 0
            ? list.reduce((a, b) => a + (b.laki_laki ?? 0), 0) / totalPenduduk
            : 0.5;
        return { w, val, laki: Math.round(val * ratio), perempuan: Math.max(0, val - Math.round(val * ratio)) };
      }),
    [items, wilayah, mode]
  );

  const max = niceMax(Math.max(...cols.map((c) => c.val), 0));
  const unit = max / ROWS;
  const ticks = [0, 1, 2, 3, 4, 5].map((i) => (max / 5) * i);
  const hovered = hover !== null ? cols[hover] : null;

  return (
    <div>
      <div className="flex">
        <div className="pd-m relative mr-3 h-[240px] w-10 shrink-0 text-right text-[10px] text-neutral-500">
          {ticks.map((t, i) => (
            <span
              key={i}
              className="absolute right-0"
              style={{ bottom: `${(i / 5) * 100}%`, transform: 'translateY(50%)' }}
            >
              {compact(Math.round(t))}
            </span>
          ))}
        </div>
        <div
          className="relative flex h-[240px] flex-1 gap-1.5"
          onMouseLeave={() => setHover(null)}
        >
          {cols.map((c, ci) => {
            const totalBlocks = Math.min(ROWS, Math.round(c.val / unit));
            const maleBlocks = Math.min(totalBlocks, Math.round(c.laki / unit));
            return (
              <div
                key={c.w}
                onMouseEnter={() => setHover(ci)}
                className="flex min-w-0 flex-1 flex-col-reverse gap-[2px]"
              >
                {Array.from({ length: ROWS }).map((_, r) => {
                  const filled = r < totalBlocks;
                  return (
                    <span
                      key={r}
                      className={`block flex-1 rounded-[2px] ${filled ? 'pd-pop' : ''}`}
                      style={{
                        background: r < maleBlocks ? '#141414' : filled ? '#d6d4cf' : '#efeeeb',
                        animationDelay: filled ? `${220 + ci * 18 + r * 12}ms` : undefined,
                      }}
                    />
                  );
                })}
              </div>
            );
          })}
          {hovered && hover !== null && (
            <>
              <div
                className="pointer-events-none absolute inset-y-0 border-l border-dotted border-neutral-500"
                style={{ left: `${((hover + 0.5) / Math.max(cols.length, 1)) * 100}%` }}
              />
              <div
                className="pd-menu pointer-events-none absolute top-8 z-10 w-48 rounded-xl border border-[#e8e6e1] bg-white p-2 shadow-lg"
                style={{
                  left: `${((hover + 0.5) / Math.max(cols.length, 1)) * 100}%`,
                  transform:
                    hover > cols.length * 0.65
                      ? 'translateX(calc(-100% - 12px))'
                      : 'translateX(12px)',
                }}
              >
                <div className="rounded-lg bg-[#f4f3f0] px-2.5 py-1.5 text-xs font-medium text-[#141414]">
                  {hovered.w}
                </div>
                <div className="flex items-center justify-between px-2 pt-2 text-xs">
                  <span className="text-neutral-500">
                    {mode === 'penduduk' ? 'Total Jiwa' : 'Kepadatan'}
                  </span>
                  <b className="pd-m">
                    {fmt(hovered.val)} {mode === 'kepadatan' ? '/km2' : ''}
                  </b>
                </div>
              </div>
            </>
          )}
        </div>
      </div>
      <div className="mt-3 flex gap-1.5 pl-13">
        {wilayah.map((w, i) => (
          <span
            key={w}
            title={w}
            className={`pd-m flex-1 truncate text-center text-[9px] uppercase ${
              hover === i ? 'font-semibold text-[#141414]' : 'text-neutral-500'
            }`}
          >
            {short(w)}
          </span>
        ))}
      </div>
    </div>
  );
}

export default function KependudukanPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<PendudukItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<PendudukItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');
  const [formValidationErrors, setFormValidationErrors] = useState<Record<string, string[]>>({});
  const [submitGeneralError, setSubmitGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [mode, setMode] = useState<ChartMode>('penduduk');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [regionTouched, setRegionTouched] = useState(false);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());
  const [regencyNames, setRegencyNames] = useState<string[]>([]);

  const emptyForm = {
    wilayah: 'Kota Banda Aceh',
    kecamatan: '',
    laki_laki: 0,
    perempuan: 0,
    luas_km2: 20,
    tahun: new Date().getFullYear(),
    min_lng: 95.28,
    min_lat: 5.5,
    max_lng: 95.36,
    max_lat: 5.58,
  };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await kependudukanService.getAll(regionFilter));
    } catch (err: unknown) {
      setFetchError(sanitizeErrorMessage(err, 'Gagal memuat data kependudukan'));
    } finally {
      setIsLoading(false);
    }
  }, [regionFilter]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  useEffect(() => {
    let active = true;
    regionService.getRegencies('11').then((rows) => {
      if (active) setRegencyNames(rows.map((r) => r.nama_kabupaten_kota));
    }).catch(() => {});
    return () => { active = false; };
  }, []);

  const regencyChoices = regencyNames.length > 0 ? regencyNames : ACEH_WILAYAH_LIST;

  const totalPenduduk = useMemo(
    () => dataList.reduce((a, c) => a + c.total_penduduk, 0),
    [dataList]
  );
  const totalLaki = useMemo(
    () => dataList.reduce((a, c) => a + (c.laki_laki ?? 0), 0),
    [dataList]
  );
  const totalPerempuan = useMemo(
    () => dataList.reduce((a, c) => a + (c.perempuan ?? 0), 0),
    [dataList]
  );
  const totalLuas = useMemo(
    () => dataList.reduce((a, c) => a + (c.luas_km2 > 0 ? c.luas_km2 : 0), 0),
    [dataList]
  );
  const avgKepadatan = useMemo(() => {
    if (totalLuas > 0) return Math.round(totalPenduduk / totalLuas);
    if (dataList.length === 0) return 0;
    return Math.round(dataList.reduce((a, c) => a + c.kepadatan, 0) / dataList.length);
  }, [dataList, totalLuas, totalPenduduk]);

  const activeWilayah = useMemo(() => {
    const unique = Array.from(new Set(dataList.map((d) => d.wilayah)));
    return unique.length > 0 ? unique.slice(0, 8) : regencyChoices.slice(0, 6);
  }, [dataList, regencyChoices]);

  const rasioGender = totalPerempuan > 0 ? Number(((totalLaki / totalPerempuan) * 100).toFixed(1)) : 0;

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q
      ? dataList.filter((s) => `${s.wilayah} ${s.kecamatan} ${s.tahun}`.toLowerCase().includes(q))
      : dataList;
  }, [dataList, query]);

  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => {
    setPage(1);
  }, [query]);

  const exportCsv = () => {
    const head = ['ID', 'Wilayah', 'Kecamatan', 'Tahun', 'Total Penduduk', 'Laki-laki', 'Perempuan', 'Luas (km2)', 'Kepadatan'];
    const body = dataList.map((s) =>
      [s.id, s.wilayah, s.kecamatan, s.tahun, s.total_penduduk, s.laki_laki ?? '', s.perempuan ?? '', s.luas_km2, s.kepadatan]
        .map(sanitizeCsvCell)
        .join(',')
    );
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv;charset=utf-8;' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'data-kependudukan.csv';
    a.click();
    URL.revokeObjectURL(url);
  };

  const handleOpenCreate = () => {
    setModalMode('create');
    setFormValidationErrors({});
    setSubmitGeneralError(null);
    setFormData(emptyForm);
    setFormRegion({});
    setRegionTouched(false);
    setIsFormModalOpen(true);
  };

  const handleOpenEdit = (item: PendudukItem) => {
    setModalMode('edit');
    setFormValidationErrors({});
    setSubmitGeneralError(null);
    setSelectedItem(item);
    setFormRegion({
      province_code: item.region?.province?.kode_provinsi,
      regency_code: item.region?.regency?.kode_kabupaten_kota,
      regency_id: item.regency_id ?? item.region?.regency?.id ?? null,
      district_code: item.region?.district?.kode_kecamatan,
      district_id: item.district_id ?? item.region?.district?.id ?? null,
      village_code: item.region?.village?.kode_kelurahan_desa,
      village_id: item.village_id ?? item.region?.village?.id ?? null,
    });
    setRegionTouched(false);
    setFormData({
      wilayah: item.wilayah,
      kecamatan: item.kecamatan,
      laki_laki: item.laki_laki ?? 0,
      perempuan: item.perempuan ?? 0,
      luas_km2: item.luas_km2 > 0 ? item.luas_km2 : 20,
      tahun: item.tahun,
      min_lng: item.min_lng ?? 95.28,
      min_lat: item.min_lat ?? 5.5,
      max_lng: item.max_lng ?? 95.36,
      max_lat: item.max_lat ?? 5.58,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.kecamatan.trim()) errors.kecamatan = ['Nama kecamatan wajib diisi.'];
    if (formData.luas_km2 <= 0) errors.luas_km2 = ['Luas wilayah harus lebih besar dari 0 km2.'];
    if (formData.min_lng >= formData.max_lng || formData.min_lat >= formData.max_lat) {
      errors.area = ['Batas koordinat minimum harus lebih kecil dari maksimum.'];
    }
    if (Object.keys(errors).length > 0) {
      setFormValidationErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setFormValidationErrors({});
    setSubmitGeneralError(null);

    try {
      const payload = {
        wilayah: formData.wilayah.trim(),
        kecamatan: formData.kecamatan.trim(),
        laki_laki: Math.max(0, Math.round(Number(formData.laki_laki))),
        perempuan: Math.max(0, Math.round(Number(formData.perempuan))),
        luas_km2: Number(formData.luas_km2),
        tahun: Math.max(1900, Math.round(Number(formData.tahun))),
        min_lng: Number(formData.min_lng),
        min_lat: Number(formData.min_lat),
        max_lng: Number(formData.max_lng),
        max_lat: Number(formData.max_lat),
        ...(regionTouched
          ? {
              regency_id: formRegion.regency_id ?? null,
              district_id: formRegion.district_id ?? null,
              village_id: formRegion.village_id ?? null,
              regency_code: formRegion.regency_code,
              district_code: formRegion.district_code,
              village_code: formRegion.village_code,
            }
          : {}),
      };

      if (modalMode === 'create') {
        const created = await kependudukanService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await kependudukanService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      const valErrors = extractLaravelValidationErrors(err);
      if (Object.keys(valErrors).length > 0) setFormValidationErrors(valErrors);
      else setSubmitGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan data kependudukan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await kependudukanService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus data kependudukan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const toggleCheck = (id: string) =>
    setChecked((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });

  return (
    <div className="pd space-y-3">
      <DashboardStyles />
      <PageHeader title="Data Kependudukan" onRefresh={loadData} isLoading={isLoading} onExport={can('export', 'kependudukan') ? exportCsv : undefined} />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <CardSkeleton count={4} />
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Penduduk" value={totalPenduduk} unit="Jiwa" foot={`${dataList.length} catatan wilayah`} />
          <Kpi delay={120} label="Rata-rata Kepadatan" value={avgKepadatan} unit="Jiwa/km2" foot={totalLuas > 0 ? `Luas ${fmt(Math.round(totalLuas))} km2` : 'Agregat database'} />
          <Kpi delay={180} label="Rasio Jenis Kelamin" value={rasioGender} decimals={1} unit="L / 100 P" foot={totalLaki + totalPerempuan > 0 ? 'Data L/P lengkap' : 'Data L/P kosong'} />
          <Kpi delay={240} label="Cakupan Wilayah" value={activeWilayah.length} unit="Kab/Kota" foot={`${dataList.length} kecamatan/zona`} />
        </div>
      )}

      <Panel title="Distribusi Penduduk & Kepadatan" delay={300}>
        <div className="p-4">
          <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-baseline gap-3">
              <span className="text-xs text-neutral-500">
                {mode === 'penduduk' ? 'Total Terdata :' : 'Kepadatan Rata-rata :'}
              </span>
              <span className="pd-m text-2xl font-semibold tracking-tight">
                {formatNullableNumber(mode === 'penduduk' ? totalPenduduk : avgKepadatan)}
              </span>
            </div>
            <div className="relative grid grid-cols-2 rounded-full bg-[#f1f0ed] p-1 text-xs">
              <span
                className="absolute inset-y-1 left-1 w-[calc(50%-4px)] rounded-full bg-white shadow-sm transition-transform duration-300 ease-out"
                style={{ transform: mode === 'penduduk' ? 'none' : 'translateX(100%)' }}
              />
              {(['penduduk', 'kepadatan'] as const).map((m) => (
                <button
                  key={m}
                  type="button"
                  onClick={() => setMode(m)}
                  className={`relative z-10 px-3 py-1 transition-colors ${
                    mode === m ? 'font-medium text-[#141414]' : 'text-neutral-500'
                  }`}
                >
                  {m === 'penduduk' ? 'Populasi' : 'Kepadatan'}
                </button>
              ))}
            </div>
          </div>
          <PixelChart items={dataList} wilayah={activeWilayah} mode={mode} />
        </div>
      </Panel>

      <Panel title="Filter Wilayah Administratif" delay={330}>
        <div className="p-4">
          <CascadingRegionFilter
            value={regionFilter}
            onChange={setRegionFilter}
            variant="dashboard"
          />
        </div>
      </Panel>

      <Panel
        title="Daftar Data Kependudukan"
        delay={360}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Cari wilayah, kecamatan..."
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {can('create', 'kependudukan') && (
              <button
                type="button"
                onClick={handleOpenCreate}
                className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]"
              >
                <Plus className="h-3.5 w-3.5" /> Tambah Wilayah
              </button>
            )}
          </div>
        }
      >
        <table className="w-full text-left text-sm">
          <thead>
            <tr className="pd-m border-b border-[#e8e6e1] text-[10px] uppercase text-neutral-500">
              <th className="w-10 px-4 py-2.5 font-normal" />
              <th className="px-2 py-2.5 font-normal">ID</th>
              <th className="px-2 py-2.5 font-normal">Kecamatan / Wilayah</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Tahun</th>
              <th className="px-2 py-2.5 font-normal">Populasi</th>
              <th className="hidden px-2 py-2.5 font-normal sm:table-cell">Luas (km2)</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Kepadatan</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={8} className="px-4 py-10 text-center text-xs text-neutral-400">
                  Memuat data...
                </td>
              </tr>
            )}
            {!isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={8} className="px-4 py-10 text-center text-xs text-neutral-500">
                  {fetchError && dataList.length === 0
                    ? 'Data kependudukan tidak dapat dimuat dari server.'
                    : dataList.length === 0
                      ? 'Belum ada data kependudukan tercatat dari server.'
                      : 'Tidak ada data yang cocok dengan pencarian.'}
                </td>
              </tr>
            )}
            {rows.map((s, i) => {
              const id = String(s.id);
              return (
                <tr
                  key={id}
                  className="pd-up border-b border-[#efeeeb] transition-colors last:border-0 hover:bg-[#faf9f7]"
                  style={{ animationDelay: `${i * 40}ms` }}
                >
                  <td className="px-4 py-3">
                    <input
                      type="checkbox"
                      aria-label={`Pilih ${s.kecamatan}`}
                      checked={checked.has(id)}
                      onChange={() => toggleCheck(id)}
                      className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]"
                    />
                  </td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">
                    #{id.slice(-5).padStart(5, '0')}
                  </td>
                  <td className="px-2 py-3 font-medium">
                    {s.kecamatan}
                    <span className="block text-[11px] font-normal text-neutral-500">{s.wilayah}</span>
                  </td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-600 md:table-cell">
                    {s.tahun}
                  </td>
                  <td className="pd-m px-2 py-3 text-xs font-semibold">
                    {fmt(s.total_penduduk)}
                  </td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-600 sm:table-cell">
                    {s.luas_km2 > 0 ? s.luas_km2.toLocaleString('id-ID') : '-'}
                  </td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-600 lg:table-cell">
                    {fmt(s.kepadatan)} /km2
                  </td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => {
                        setSelectedItem(s);
                        setIsDetailModalOpen(true);
                      }}
                      onEdit={can('update', 'kependudukan') ? () => handleOpenEdit(s) : undefined}
                      onDelete={
                        can('delete', 'kependudukan')
                          ? () => {
                              setSelectedItem(s);
                              setDeleteError(null);
                              setIsDeleteModalOpen(true);
                            }
                          : undefined
                      }
                    />
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
        <Pager page={page} pages={pages} total={filtered.length} noun="wilayah" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah Data Kependudukan' : 'Edit Data Kependudukan'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan Data' : 'Perbarui Data'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        {submitGeneralError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-500" />
            <span>{submitGeneralError}</span>
          </div>
        )}
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="kpd-wilayah" className={LABEL}>Kabupaten / Kota</label>
            <select
              id="kpd-wilayah"
              value={formData.wilayah}
              onChange={(e) => setFormData({ ...formData, wilayah: e.target.value })}
              className={FIELD}
            >
              {formData.wilayah && !regencyChoices.includes(formData.wilayah) ? (
                <option value={formData.wilayah}>{formData.wilayah}</option>
              ) : null}
              {regencyChoices.map((w) => (
                <option key={w} value={w}>{w}</option>
              ))}
            </select>
            <FormFieldError errors={formValidationErrors.wilayah} />
          </div>
          <div>
            <label htmlFor="kpd-kecamatan" className={LABEL}>Kecamatan</label>
            <input
              id="kpd-kecamatan"
              type="text"
              value={formData.kecamatan}
              onChange={(e) => setFormData({ ...formData, kecamatan: e.target.value })}
              placeholder="Contoh: Kec. Baiturrahman"
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.kecamatan} />
          </div>
          <div className="sm:col-span-2 rounded-lg border border-[#e8e6e1] bg-[#faf9f7] p-3">
            <p className="mb-2 text-xs font-medium text-neutral-700">
              Referensi Master Wilayah (Opsional)
            </p>
            <CascadingRegionFilter
              value={formRegion}
              onChange={(next) => {
                setFormRegion(next);
                setRegionTouched(true);
              }}
              onRegencyLabelChange={(label) => {
                if (label) setFormData((prev) => ({ ...prev, wilayah: label }));
              }}
              onDistrictLabelChange={(label) => {
                if (label) setFormData((prev) => ({ ...prev, kecamatan: label }));
              }}
              variant="dashboard"
            />
          </div>
          <div>
            <label htmlFor="kpd-laki" className={LABEL}>Laki-laki (Jiwa)</label>
            <input
              id="kpd-laki"
              type="number"
              min={0}
              value={formData.laki_laki}
              onChange={(e) => setFormData({ ...formData, laki_laki: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.laki_laki} />
          </div>
          <div>
            <label htmlFor="kpd-perempuan" className={LABEL}>Perempuan (Jiwa)</label>
            <input
              id="kpd-perempuan"
              type="number"
              min={0}
              value={formData.perempuan}
              onChange={(e) => setFormData({ ...formData, perempuan: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.perempuan} />
          </div>
          <div>
            <label htmlFor="kpd-luas" className={LABEL}>Luas Wilayah (km2)</label>
            <input
              id="kpd-luas"
              type="number"
              step="0.01"
              min={0.01}
              value={formData.luas_km2}
              onChange={(e) => setFormData({ ...formData, luas_km2: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.luas_km2} />
          </div>
          <div>
            <label htmlFor="kpd-tahun" className={LABEL}>Tahun</label>
            <input
              id="kpd-tahun"
              type="number"
              min={1900}
              max={2100}
              value={formData.tahun}
              onChange={(e) => setFormData({ ...formData, tahun: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.tahun} />
          </div>
          <div>
            <label htmlFor="kpd-min-lng" className={LABEL}>Batas Min Longitude</label>
            <input
              id="kpd-min-lng"
              type="number"
              step="0.0001"
              value={formData.min_lng}
              onChange={(e) => setFormData({ ...formData, min_lng: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="kpd-max-lng" className={LABEL}>Batas Max Longitude</label>
            <input
              id="kpd-max-lng"
              type="number"
              step="0.0001"
              value={formData.max_lng}
              onChange={(e) => setFormData({ ...formData, max_lng: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="kpd-min-lat" className={LABEL}>Batas Min Latitude</label>
            <input
              id="kpd-min-lat"
              type="number"
              step="0.0001"
              value={formData.min_lat}
              onChange={(e) => setFormData({ ...formData, min_lat: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="kpd-max-lat" className={LABEL}>Batas Max Latitude</label>
            <input
              id="kpd-max-lat"
              type="number"
              step="0.0001"
              value={formData.max_lat}
              onChange={(e) => setFormData({ ...formData, max_lat: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.area} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteModalOpen}
        onClose={() => setIsDeleteModalOpen(false)}
        title="Konfirmasi Hapus Data Kependudukan"
        confirmVariant="danger"
        confirmText="Hapus Sekarang"
        isLoading={isSubmitting}
        onConfirm={handleDeleteConfirm}
      >
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus data kependudukan{' '}
          <strong className="text-[#141414]">{selectedItem?.kecamatan}</strong>? Tindakan ini tidak
          dapat dibatalkan.
        </p>
        {deleteError && (
          <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
            {deleteError}
          </p>
        )}
      </Modal>

      <Modal
        isOpen={isDetailModalOpen}
        onClose={() => setIsDetailModalOpen(false)}
        title="Rincian Wilayah Kependudukan"
        cancelText="Tutup"
      >
        {selectedItem && (
          <div className="space-y-3 text-xs">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.kecamatan}</h4>
              <p className="text-neutral-500">{selectedItem.wilayah} · Tahun {selectedItem.tahun}</p>
            </div>
            <div className="grid grid-cols-2 gap-2">
              {[
                ['Total Penduduk', `${fmt(selectedItem.total_penduduk)} Jiwa`],
                ['Kepadatan', `${fmt(selectedItem.kepadatan)} Jiwa/km2`],
                ['Laki-laki', selectedItem.laki_laki != null ? `${fmt(selectedItem.laki_laki)} Jiwa` : 'Tidak tersedia'],
                ['Perempuan', selectedItem.perempuan != null ? `${fmt(selectedItem.perempuan)} Jiwa` : 'Tidak tersedia'],
                ['Luas Wilayah', `${selectedItem.luas_km2} km2`],
                [
                  'Batas Bbox',
                  selectedItem.min_lng != null && selectedItem.min_lat != null
                    ? `${selectedItem.min_lng.toFixed(3)}, ${selectedItem.min_lat.toFixed(3)}`
                    : 'Tersimpan di PostGIS',
                ],
              ].map(([k, v]) => (
                <div key={k} className="rounded-xl border border-[#e8e6e1] p-2.5">
                  <span className="text-[11px] text-neutral-500">{k}</span>
                  <p className="mt-0.5 font-medium text-[#141414]">{v}</p>
                </div>
              ))}
            </div>
          </div>
        )}
      </Modal>

      <SectorReadinessPanel sector="kependudukan" title="Kesiapan Data dan Model Kependudukan" />

      <SectorMlPanel sector="kependudukan" title="Hasil Model ML Kependudukan" />
    </div>
  );
}
