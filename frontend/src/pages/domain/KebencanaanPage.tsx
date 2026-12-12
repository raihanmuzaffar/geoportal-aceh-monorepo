import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search, Check, Clock, AlertCircle, XCircle, ShieldCheck } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import SectorMlPanel from '../../components/analytics/SectorMlPanel';
import SectorReadinessPanel from '../../components/analytics/SectorReadinessPanel';
import { kebencanaanService } from '../../services/kebencanaanService';
import { regionService, type RegionFilterSelection } from '../../services/regionService';
import type {
  BencanaItem,
  ImpactLevel,
  IncidentVerificationStatus,
} from '../../services/types';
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

export type { BencanaItem };

const WILAYAH = [
  'Kab. Aceh Tenggara',
  'Kab. Aceh Tengah',
  'Kab. Aceh Utara',
  'Kab. Bener Meriah',
  'Kab. Aceh Barat',
  'Kab. Nagan Raya',
  'Kab. Pidie',
  'Kab. Pidie Jaya',
  'Kab. Aceh Besar',
  'Kota Banda Aceh',
  'Kab. Aceh Selatan',
];

const JENIS_PRESETS = [
  'Banjir Luapan',
  'Tanah Longsor',
  'Gempa Bumi',
  'Angin Puting Beliung',
  'Kebakaran Hutan',
  'Tsunami',
  'Kekeringan',
];

const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const ROWS = 20;
const PAGE_SIZE = 5;

type Metric = 'kejadian' | 'warga';

function PixelChart({ items, metric }: { items: BencanaItem[]; metric: Metric }) {
  const [hover, setHover] = useState<number | null>(null);
  const categories = useMemo(() => {
    const dynamic = Array.from(new Set(items.map((i) => i.jenis_bencana))).filter(Boolean);
    return dynamic.length > 0 ? dynamic.slice(0, 6) : JENIS_PRESETS.slice(0, 5);
  }, [items]);

  const cols = useMemo(() => {
    const out: { m: number; j: string; hi: number; lo: number }[] = [];
    BULAN.forEach((_, m) =>
      categories.forEach((j) => {
        const f = items.filter((s) => Number(s.tanggal_kejadian.slice(5, 7)) - 1 === m && s.jenis_bencana === j);
        const val = (arr: BencanaItem[]) => (metric === 'kejadian' ? arr.length : arr.reduce((a, s) => a + s.warga_terdampak, 0));
        const highSet = f.filter((s) => s.tingkat_dampak === 'Tinggi' || s.tingkat_dampak === 'Kritis');
        const lowSet = f.filter((s) => s.tingkat_dampak !== 'Tinggi' && s.tingkat_dampak !== 'Kritis');
        out.push({ m, j, hi: val(highSet), lo: val(lowSet) });
      })
    );
    return out;
  }, [items, metric, categories]);

  const peak = Math.max(...cols.map((c) => c.hi + c.lo), 0);
  const max = metric === 'kejadian' ? Math.max(5, Math.ceil(peak / 5) * 5) : niceMax(peak);
  const unit = max / ROWS;
  const ticks = [0, 1, 2, 3, 4, 5].map((i) => (max / 5) * i);
  const activeMonth = hover === null || !cols[hover] ? -1 : cols[hover].m;
  const h = hover !== null ? cols[hover] : null;

  return (
    <div>
      <div className="flex">
        <div className="pd-m relative mr-3 h-[240px] w-9 shrink-0 text-right text-[10px] text-neutral-500">
          {ticks.map((t, i) => (
            <span key={i} className="absolute right-0" style={{ bottom: `${(i / 5) * 100}%`, transform: 'translateY(50%)' }}>
              {compact(t)}
            </span>
          ))}
        </div>
        <div className="relative flex h-[240px] flex-1 gap-[2px]" onMouseLeave={() => setHover(null)}>
          {cols.map((c, ci) => {
            const hi = Math.min(ROWS, Math.round(c.hi / unit));
            const lo = Math.min(ROWS - hi, Math.round(c.lo / unit));
            return (
              <div key={ci} onMouseEnter={() => setHover(ci)} className="flex min-w-0 flex-1 flex-col-reverse gap-[2px]">
                {Array.from({ length: ROWS }).map((_, r) => {
                  const filled = r < hi + lo;
                  return (
                    <span
                      key={r}
                      className={`block flex-1 rounded-[2px] ${filled ? 'pd-pop' : ''}`}
                      style={{
                        background: r < hi ? '#141414' : filled ? '#d6d4cf' : '#efeeeb',
                        animationDelay: filled ? `${300 + ci * 12 + r * 14}ms` : undefined,
                      }}
                    />
                  );
                })}
              </div>
            );
          })}
          {h && hover !== null && (
            <>
              <div
                className="pointer-events-none absolute inset-y-0 border-l border-dotted border-neutral-500"
                style={{ left: `${((hover + 0.5) / Math.max(cols.length, 1)) * 100}%` }}
              />
              <div
                className="pd-menu pointer-events-none absolute top-8 z-10 w-44 rounded-xl border border-[#e8e6e1] bg-white p-1.5 shadow-lg"
                style={{
                  left: `${((hover + 0.5) / Math.max(cols.length, 1)) * 100}%`,
                  transform: hover > cols.length * 0.7 ? 'translateX(calc(-100% - 12px))' : 'translateX(12px)',
                }}
              >
                <div className="rounded-lg bg-[#f4f3f0] px-2.5 py-1.5 text-xs text-neutral-500">
                  {BULAN[h.m]} · {h.j}
                </div>
                <div className="flex items-center justify-between px-2.5 pt-2 text-xs">
                  <span className="flex items-center gap-1.5 text-neutral-500">
                    <i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />
                    Sedang/rendah
                  </span>
                  <b className="pd-m">{fmt(h.lo)}</b>
                </div>
                <div className="flex items-center justify-between px-2.5 py-1.5 text-xs">
                  <span className="flex items-center gap-1.5 text-neutral-500">
                    <i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />
                    Tinggi/Kritis
                  </span>
                  <b className="pd-m">{fmt(h.hi)}</b>
                </div>
              </div>
            </>
          )}
        </div>
      </div>
      <div className="mt-3 flex pl-12">
        {BULAN.map((b, i) => (
          <span
            key={b}
            className={`pd-m flex-1 text-center text-[10px] uppercase transition-colors ${
              activeMonth === i ? 'font-semibold text-[#141414]' : 'text-neutral-500'
            }`}
          >
            {b}
          </span>
        ))}
      </div>
    </div>
  );
}

function VerificationPill({ status }: { status: IncidentVerificationStatus }) {
  if (status === 'verified') {
    return (
      <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs text-emerald-700">
        <span className="grid h-3 w-3 place-items-center rounded-full bg-emerald-600 text-white">
          <Check className="h-2.5 w-2.5" />
        </span>
        Terverifikasi
      </span>
    );
  }
  if (status === 'rejected') {
    return (
      <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs text-rose-700">
        <XCircle className="h-3 w-3 text-rose-600" />
        Ditolak
      </span>
    );
  }
  return (
    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs text-amber-700">
      <Clock className="h-3 w-3 text-amber-600" />
      Pending
    </span>
  );
}

const dampakDot: Record<ImpactLevel, string> = {
  Kritis: 'bg-rose-700',
  Tinggi: 'bg-rose-500',
  Sedang: 'bg-amber-500',
  Rendah: 'bg-emerald-500',
};

export default function KebencanaanPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<BencanaItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [isVerifying, setIsVerifying] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);
  const [verifyError, setVerifyError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<BencanaItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');
  const [formValidationErrors, setFormValidationErrors] = useState<Record<string, string[]>>({});
  const [submitGeneralError, setSubmitGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [metric, setMetric] = useState<Metric>('kejadian');
  const [yearPick, setYearPick] = useState<string | null>(null);
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [regionTouched, setRegionTouched] = useState(false);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());
  const [regencyNames, setRegencyNames] = useState<string[]>([]);

  const emptyForm = {
    jenis_bencana: 'Banjir Luapan',
    wilayah: 'Kab. Aceh Tenggara',
    kecamatan: '',
    lokasi_detail: '',
    tanggal_kejadian: new Date().toISOString().split('T')[0],
    tingkat_dampak: 'Tinggi' as ImpactLevel,
    warga_terdampak: 0,
    korban_jiwa: 0,
    pengungsi: 0,
    ringkasan_kerusakan: '',
    sumber_data: 'BPBD Aceh',
    referensi_sumber: '',
    longitude: 95.3238,
    latitude: 5.5483,
  };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await kebencanaanService.getAll(regionFilter));
    } catch (err: unknown) {
      setFetchError(sanitizeErrorMessage(err, 'Gagal memuat data bencana'));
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

  const wilayahOptions = regencyNames.length > 0 ? regencyNames : WILAYAH;

  const totalKejadian = dataList.length;
  const totalWarga = useMemo(() => dataList.reduce((a, c) => a + c.warga_terdampak, 0), [dataList]);
  const totalPending = useMemo(
    () => dataList.filter((b) => b.verification_status === 'pending').length,
    [dataList]
  );
  const totalDampakTinggiKritis = useMemo(
    () => dataList.filter((b) => b.tingkat_dampak === 'Tinggi' || b.tingkat_dampak === 'Kritis').length,
    [dataList]
  );
  const pct = (n: number) => `${totalKejadian ? Math.round((n / totalKejadian) * 100) : 0}% dari total`;

  const years = useMemo(
    () => [...new Set(dataList.map((d) => d.tanggal_kejadian.slice(0, 4)))].sort().reverse(),
    [dataList]
  );
  const year = yearPick && years.includes(yearPick) ? yearPick : years[0] ?? String(new Date().getFullYear());
  const yearItems = useMemo(
    () => dataList.filter((d) => d.tanggal_kejadian.startsWith(year)),
    [dataList, year]
  );
  const chartTotal = metric === 'kejadian' ? yearItems.length : yearItems.reduce((a, s) => a + s.warga_terdampak, 0);

  const perWilayah = useMemo(
    () =>
      wilayahOptions.map((w) => {
        const f = dataList.filter((s) => s.wilayah === w);
        return {
          w,
          total: f.reduce((a, s) => a + s.warga_terdampak, 0),
          kritisTinggi: f
            .filter((s) => s.tingkat_dampak === 'Kritis' || s.tingkat_dampak === 'Tinggi')
            .reduce((a, s) => a + s.warga_terdampak, 0),
        };
      }),
    [dataList, wilayahOptions]
  );
  const barMax = Math.max(...perWilayah.map((p) => p.total), 1);

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q
      ? dataList.filter((s) =>
          `${s.jenis_bencana} ${s.wilayah} ${s.kecamatan} ${s.lokasi_detail} ${s.verification_status}`
            .toLowerCase()
            .includes(q)
        )
      : dataList;
  }, [dataList, query]);

  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => {
    setPage(1);
  }, [query]);

  const exportCsv = () => {
    const head = [
      'ID',
      'Jenis Bencana',
      'Kabupaten/Kota',
      'Kecamatan',
      'Lokasi Detail',
      'Tanggal',
      'Dampak',
      'Warga Terdampak',
      'Korban Jiwa',
      'Pengungsi',
      'Verifikasi',
      'Sumber',
    ];
    const body = dataList.map((s) =>
      [
        s.id,
        s.jenis_bencana,
        s.wilayah,
        s.kecamatan,
        s.lokasi_detail,
        s.tanggal_kejadian,
        s.tingkat_dampak,
        s.warga_terdampak,
        s.korban_jiwa,
        s.pengungsi,
        s.verification_status,
        s.sumber_data,
      ]
        .map(sanitizeCsvCell)
        .join(',')
    );
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv;charset=utf-8;' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'data-kebencanaan.csv';
    a.click();
    URL.revokeObjectURL(url);
  };

  const handleOpenCreate = () => {
    setModalMode('create');
    setFormValidationErrors({});
    setSubmitGeneralError(null);
    setFormData({ ...emptyForm, tanggal_kejadian: new Date().toISOString().split('T')[0], warga_terdampak: 100 });
    setFormRegion({});
    setRegionTouched(false);
    setIsFormModalOpen(true);
  };

  const handleOpenEdit = (item: BencanaItem) => {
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
      jenis_bencana: item.jenis_bencana,
      wilayah: item.wilayah,
      kecamatan: item.kecamatan,
      lokasi_detail: item.lokasi_detail,
      tanggal_kejadian: item.tanggal_kejadian,
      tingkat_dampak: item.tingkat_dampak,
      warga_terdampak: item.warga_terdampak,
      korban_jiwa: item.korban_jiwa,
      pengungsi: item.pengungsi,
      ringkasan_kerusakan: item.ringkasan_kerusakan,
      sumber_data: item.sumber_data || 'BPBD Aceh',
      referensi_sumber: item.referensi_sumber,
      longitude: item.longitude ?? 95.3238,
      latitude: item.latitude ?? 5.5483,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.jenis_bencana.trim()) errors.disaster_type = ['Jenis bencana wajib diisi.'];
    if (!formData.wilayah.trim()) errors.regency = ['Kabupaten / Kota wajib diisi.'];
    if (!formData.lokasi_detail.trim()) errors.location_name = ['Lokasi spesifik kejadian wajib diisi.'];
    if (!formData.sumber_data.trim()) errors.source_name = ['Sumber data laporan wajib diisi.'];
    if (formData.longitude < -180 || formData.longitude > 180 || formData.latitude < -90 || formData.latitude > 90) {
      errors.location = ['Koordinat berada di luar rentang longitude [-180..180] atau latitude [-90..90].'];
    }
    if (Object.keys(errors).length > 0) {
      setFormValidationErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setFormValidationErrors({});
    setSubmitGeneralError(null);

    const payload = {
      jenis_bencana: formData.jenis_bencana.trim(),
      wilayah: formData.wilayah.trim(),
      kecamatan: formData.kecamatan.trim(),
      lokasi_detail: formData.lokasi_detail.trim(),
      tanggal_kejadian: formData.tanggal_kejadian,
      tingkat_dampak: formData.tingkat_dampak,
      warga_terdampak: Number(formData.warga_terdampak),
      korban_jiwa: Number(formData.korban_jiwa),
      pengungsi: Number(formData.pengungsi),
      ringkasan_kerusakan: formData.ringkasan_kerusakan.trim(),
      sumber_data: formData.sumber_data.trim(),
      referensi_sumber: formData.referensi_sumber.trim(),
      longitude: Number(formData.longitude),
      latitude: Number(formData.latitude),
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

    try {
      if (modalMode === 'create') {
        const created = await kebencanaanService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await kebencanaanService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      const valErrors = extractLaravelValidationErrors(err);
      if (Object.keys(valErrors).length > 0) setFormValidationErrors(valErrors);
      else setSubmitGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan laporan bencana'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleVerifyIncident = async (id: number, status: IncidentVerificationStatus) => {
    setIsVerifying(true);
    setVerifyError(null);
    try {
      const updated = await kebencanaanService.verify(id, status);
      setDataList((prev) => prev.map((item) => (item.id === id ? updated : item)));
      setSelectedItem(updated);
    } catch (err: unknown) {
      setVerifyError(sanitizeErrorMessage(err, 'Gagal memperbarui status verifikasi kejadian'));
    } finally {
      setIsVerifying(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await kebencanaanService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus laporan bencana'));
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
      <PageHeader title="Data Kejadian Bencana" onRefresh={loadData} isLoading={isLoading} onExport={can('export', 'kebencanaan') ? exportCsv : undefined} />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <CardSkeleton count={4} />
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Kejadian" value={totalKejadian} unit="Titik" foot={`${years.length || 0} tahun tercatat`} />
          <Kpi delay={120} label="Menunggu Verifikasi" value={totalPending} unit="Laporan" foot={pct(totalPending)} tone="warn" />
          <Kpi delay={180} label="Dampak Tinggi/Kritis" value={totalDampakTinggiKritis} unit="Titik" foot={pct(totalDampakTinggiKritis)} tone="warn" />
          <Kpi delay={240} label="Warga Terdampak" value={totalWarga} unit="Jiwa" foot={`${fmt(Math.round(totalWarga / (totalKejadian || 1)))} / kejadian`} />
        </div>
      )}

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-[1.75fr_1fr]">
        <Panel title="Tren Kejadian" delay={300}>
          <div className="p-4">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-baseline gap-3">
                <span className="text-xs text-neutral-500">
                  {metric === 'kejadian' ? 'Total Kejadian' : 'Total Warga'} {year} :
                </span>
                <span className="pd-m text-2xl font-semibold tracking-tight">{formatNullableNumber(chartTotal)}</span>
              </div>
              <div className="pd-m flex items-center gap-4 text-[10px] uppercase text-neutral-500">
                <span className="flex items-center gap-1.5">
                  <i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />
                  Sedang/rendah
                </span>
                <span className="flex items-center gap-1.5">
                  <i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />
                  Tinggi/Kritis
                </span>
              </div>
              <div className="flex items-center gap-2">
                {years.length > 1 && (
                  <select
                    value={year}
                    onChange={(e) => setYearPick(e.target.value)}
                    className="h-7 rounded-full border border-[#e3e1dc] bg-white px-2.5 text-xs outline-none"
                    aria-label="Tahun"
                  >
                    {years.map((y) => (
                      <option key={y} value={y}>{y}</option>
                    ))}
                  </select>
                )}
                <div className="relative grid grid-cols-2 rounded-full bg-[#f1f0ed] p-1 text-xs">
                  <span
                    className="absolute inset-y-1 left-1 w-[calc(50%-4px)] rounded-full bg-white shadow-sm transition-transform duration-300 ease-out"
                    style={{ transform: metric === 'kejadian' ? 'none' : 'translateX(100%)' }}
                  />
                  {(['kejadian', 'warga'] as const).map((m) => (
                    <button
                      key={m}
                      type="button"
                      onClick={() => setMetric(m)}
                      className={`relative z-10 px-3 py-1 transition-colors ${
                        metric === m ? 'font-medium text-[#141414]' : 'text-neutral-500'
                      }`}
                    >
                      {m === 'kejadian' ? 'Kejadian' : 'Warga'}
                    </button>
                  ))}
                </div>
              </div>
            </div>
            <PixelChart items={yearItems} metric={metric} />
          </div>
        </Panel>

        <Panel title="Warga Terdampak per Wilayah" delay={360}>
          <div className="p-4">
            <p className="text-xs text-neutral-500">Total warga terdampak</p>
            <p className="pd-m mt-1 text-2xl font-semibold tracking-tight">
              {formatNullableNumber(totalWarga)} <span className="text-xs font-normal text-neutral-500">Jiwa</span>
            </p>
            <div className="relative mt-5 h-[190px]">
              {[0, 1, 2, 3, 4, 5].map((i) => (
                <div
                  key={i}
                  className="absolute inset-x-0 border-t border-dotted border-neutral-300"
                  style={{ bottom: `${i * 20}%` }}
                />
              ))}
              <div className="absolute inset-0 flex items-end justify-between px-1">
                {perWilayah.map((p, i) => (
                  <div
                    key={p.w}
                    title={`${p.w}: ${fmt(p.total)} jiwa (dampak tinggi/kritis ${fmt(p.kritisTinggi)})`}
                    className="relative flex h-full w-3 items-end justify-center"
                  >
                    <span
                      className="pd-grow absolute bottom-0 w-[10px] rounded-t-[3px] bg-[#e1dfda]"
                      style={{ height: `${(p.total / barMax) * 100}%`, animationDelay: `${450 + i * 50}ms` }}
                    />
                    <span
                      className="pd-grow relative w-[6px] rounded-t-[3px] bg-[#141414]"
                      style={{ height: `${(p.kritisTinggi / barMax) * 88}%`, animationDelay: `${550 + i * 50}ms` }}
                    />
                  </div>
                ))}
              </div>
            </div>
            <div className="pd-m mt-2 flex justify-between text-[10px] text-neutral-500">
              <span>{short(wilayahOptions[0])}</span>
              <span>{short(wilayahOptions[wilayahOptions.length - 1])}</span>
            </div>
          </div>
        </Panel>
      </div>

      <Panel title="Filter Wilayah Administratif" delay={390}>
        <div className="p-4">
          <CascadingRegionFilter
            value={regionFilter}
            onChange={setRegionFilter}
            variant="dashboard"
          />
        </div>
      </Panel>

      <Panel
        title="Laporan Kejadian"
        delay={420}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Cari bencana, wilayah, lokasi..."
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {can('create', 'kebencanaan') && (
              <button
                type="button"
                onClick={handleOpenCreate}
                className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]"
              >
                <Plus className="h-3.5 w-3.5" /> Lapor Kejadian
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
              <th className="px-2 py-2.5 font-normal">Jenis Bencana</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Wilayah</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Tanggal</th>
              <th className="px-2 py-2.5 font-normal">Verifikasi</th>
              <th className="hidden px-2 py-2.5 font-normal sm:table-cell">Dampak</th>
              <th className="hidden px-2 py-2.5 font-normal xl:table-cell">Warga</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">
                  Memuat data...
                </td>
              </tr>
            )}
            {!isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-500">
                  {fetchError && dataList.length === 0
                    ? 'Laporan kejadian bencana tidak dapat dimuat dari server.'
                    : dataList.length === 0
                      ? 'Belum ada laporan kejadian bencana tercatat dari server.'
                      : 'Tidak ada laporan yang cocok dengan pencarian.'}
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
                      aria-label={`Pilih ${s.jenis_bencana}`}
                      checked={checked.has(id)}
                      onChange={() => toggleCheck(id)}
                      className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]"
                    />
                  </td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">
                    {s.jenis_bencana}
                    <span className="block text-[11px] font-normal text-neutral-400">{s.lokasi_detail}</span>
                  </td>
                  <td className="hidden px-2 py-3 text-neutral-600 md:table-cell">{s.wilayah}</td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-600 lg:table-cell">{s.tanggal_kejadian}</td>
                  <td className="px-2 py-3"><VerificationPill status={s.verification_status} /></td>
                  <td className="hidden px-2 py-3 text-xs sm:table-cell">
                    <span className="inline-flex items-center gap-1.5">
                      <i className={`h-1.5 w-1.5 rounded-full ${dampakDot[s.tingkat_dampak]}`} />
                      {s.tingkat_dampak}
                    </span>
                  </td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium xl:table-cell">{fmt(s.warga_terdampak)}</td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => {
                        setSelectedItem(s);
                        setVerifyError(null);
                        setIsDetailModalOpen(true);
                      }}
                      onEdit={can('update', 'kebencanaan') ? () => handleOpenEdit(s) : undefined}
                      onDelete={
                        can('delete', 'kebencanaan')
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
        <Pager page={page} pages={pages} total={filtered.length} noun="laporan" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Lapor Kejadian Bencana Baru' : 'Edit Laporan Bencana'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan Laporan' : 'Perbarui Laporan'}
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
            <label htmlFor="kbn-jenis" className={LABEL}>Jenis Bencana</label>
            <input
              id="kbn-jenis"
              list="kbn-jenis-list"
              type="text"
              value={formData.jenis_bencana}
              onChange={(e) => setFormData({ ...formData, jenis_bencana: e.target.value })}
              className={FIELD}
              required
            />
            <datalist id="kbn-jenis-list">
              {JENIS_PRESETS.map((j) => (
                <option key={j} value={j} />
              ))}
            </datalist>
            <FormFieldError errors={formValidationErrors.disaster_type} />
          </div>
          <div>
            <label htmlFor="kbn-regency" className={LABEL}>Kabupaten / Kota</label>
            <select
              id="kbn-regency"
              value={formData.wilayah}
              onChange={(e) => setFormData({ ...formData, wilayah: e.target.value })}
              className={FIELD}
            >
              {formData.wilayah && !wilayahOptions.includes(formData.wilayah) ? (
                <option value={formData.wilayah}>{formData.wilayah}</option>
              ) : null}
              {wilayahOptions.map((w) => (
                <option key={w} value={w}>{w}</option>
              ))}
            </select>
            <FormFieldError errors={formValidationErrors.regency} />
          </div>
          <div>
            <label htmlFor="kbn-district" className={LABEL}>Kecamatan (Opsional)</label>
            <input
              id="kbn-district"
              type="text"
              value={formData.kecamatan}
              onChange={(e) => setFormData({ ...formData, kecamatan: e.target.value })}
              placeholder="Contoh: Kec. Semadam"
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.district} />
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
            <label htmlFor="kbn-loc" className={LABEL}>Lokasi Detail / Desa / Jalan</label>
            <input
              id="kbn-loc"
              type="text"
              value={formData.lokasi_detail}
              onChange={(e) => setFormData({ ...formData, lokasi_detail: e.target.value })}
              placeholder="Contoh: Desa Semadam Awal, Km 15"
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.location_name} />
          </div>
          <div>
            <label htmlFor="kbn-date" className={LABEL}>Tanggal Kejadian</label>
            <input
              id="kbn-date"
              type="date"
              value={formData.tanggal_kejadian}
              onChange={(e) => setFormData({ ...formData, tanggal_kejadian: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.occurred_at} />
          </div>
          <div>
            <label htmlFor="kbn-impact" className={LABEL}>Tingkat Dampak</label>
            <select
              id="kbn-impact"
              value={formData.tingkat_dampak}
              onChange={(e) => setFormData({ ...formData, tingkat_dampak: e.target.value as ImpactLevel })}
              className={FIELD}
            >
              <option value="Kritis">Kritis (Darurat Utama)</option>
              <option value="Tinggi">Tinggi (Evakuasi Warga)</option>
              <option value="Sedang">Sedang (Kerusakan Ringan)</option>
              <option value="Rendah">Rendah (Terkendali)</option>
            </select>
            <FormFieldError errors={formValidationErrors.impact_level} />
          </div>
          <div>
            <label htmlFor="kbn-warga" className={LABEL}>Warga Terdampak (Jiwa)</label>
            <input
              id="kbn-warga"
              type="number"
              min={0}
              value={formData.warga_terdampak}
              onChange={(e) => setFormData({ ...formData, warga_terdampak: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.affected_people} />
          </div>
          <div>
            <label htmlFor="kbn-source" className={LABEL}>Sumber Data Laporan</label>
            <input
              id="kbn-source"
              type="text"
              value={formData.sumber_data}
              onChange={(e) => setFormData({ ...formData, sumber_data: e.target.value })}
              placeholder="Contoh: BPBD Aceh"
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.source_name} />
          </div>
          <div>
            <label htmlFor="kbn-casualties" className={LABEL}>Korban Jiwa</label>
            <input
              id="kbn-casualties"
              type="number"
              min={0}
              value={formData.korban_jiwa}
              onChange={(e) => setFormData({ ...formData, korban_jiwa: Math.max(0, Number(e.target.value) || 0) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.casualties} />
          </div>
          <div>
            <label htmlFor="kbn-displaced" className={LABEL}>Pengungsi (Jiwa)</label>
            <input
              id="kbn-displaced"
              type="number"
              min={0}
              value={formData.pengungsi}
              onChange={(e) => setFormData({ ...formData, pengungsi: Math.max(0, Number(e.target.value) || 0) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.displaced_people} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="kbn-damage" className={LABEL}>Ringkasan Kerusakan (Opsional)</label>
            <input
              id="kbn-damage"
              type="text"
              value={formData.ringkasan_kerusakan}
              onChange={(e) => setFormData({ ...formData, ringkasan_kerusakan: e.target.value })}
              placeholder="Contoh: 12 rumah terendam, 1 jembatan terdampak"
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.damage_summary} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="kbn-ref" className={LABEL}>Referensi Sumber (Opsional)</label>
            <input
              id="kbn-ref"
              type="text"
              value={formData.referensi_sumber}
              onChange={(e) => setFormData({ ...formData, referensi_sumber: e.target.value })}
              placeholder="Nomor laporan atau tautan resmi BPBD/BNPB"
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.source_reference} />
          </div>
          <div>
            <label htmlFor="kbn-lng" className={LABEL}>Longitude (X)</label>
            <input
              id="kbn-lng"
              type="number"
              step="0.0001"
              value={formData.longitude}
              onChange={(e) => setFormData({ ...formData, longitude: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="kbn-lat" className={LABEL}>Latitude (Y)</label>
            <input
              id="kbn-lat"
              type="number"
              step="0.0001"
              value={formData.latitude}
              onChange={(e) => setFormData({ ...formData, latitude: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.location} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteModalOpen}
        onClose={() => setIsDeleteModalOpen(false)}
        title="Konfirmasi Hapus Laporan Bencana"
        confirmVariant="danger"
        confirmText="Hapus Sekarang"
        isLoading={isSubmitting}
        onConfirm={handleDeleteConfirm}
      >
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus data laporan kejadian bencana{' '}
          <strong className="text-[#141414]">{selectedItem?.jenis_bencana}</strong> di{' '}
          {selectedItem?.wilayah}? Tindakan ini tidak dapat dibatalkan.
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
        title="Rincian & Verifikasi Kejadian Bencana"
        cancelText="Tutup"
      >
        {selectedItem && (
          <div className="space-y-3 text-xs">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <h4 className="text-base font-semibold">{selectedItem.jenis_bencana}</h4>
                  <p className="text-neutral-500">
                    {selectedItem.lokasi_detail}
                    {selectedItem.kecamatan ? `, ${selectedItem.kecamatan}` : ''}, {selectedItem.wilayah}
                  </p>
                </div>
                <VerificationPill status={selectedItem.verification_status} />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              {[
                ['Tanggal Terjadi', selectedItem.tanggal_kejadian],
                ['Tingkat Dampak', `Dampak ${selectedItem.tingkat_dampak}`],
                ['Warga Terdampak', `${fmt(selectedItem.warga_terdampak)} Jiwa`],
                ['Korban Jiwa / Pengungsi', `${selectedItem.korban_jiwa} / ${selectedItem.pengungsi}`],
                ['Sumber Data', selectedItem.sumber_data || '-'],
                [
                  'Koordinat Point',
                  selectedItem.longitude != null && selectedItem.latitude != null
                    ? `${selectedItem.latitude.toFixed(4)}, ${selectedItem.longitude.toFixed(4)}`
                    : '-',
                ],
              ].map(([k, v]) => (
                <div key={k} className="rounded-xl border border-[#e8e6e1] p-2.5">
                  <span className="text-[11px] text-neutral-500">{k}</span>
                  <p className="mt-0.5 font-medium text-[#141414]">{v}</p>
                </div>
              ))}
            </div>
            {can('verify', 'kebencanaan') && (
              <div className="rounded-xl border border-[#e8e6e1] bg-[#faf9f7] p-3">
                <p className="mb-2 flex items-center gap-1.5 font-medium text-[#141414]">
                  <ShieldCheck className="h-3.5 w-3.5 text-emerald-700" /> Verifikasi Resmi Admin
                </p>
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    disabled={isVerifying || selectedItem.verification_status === 'verified'}
                    onClick={() => handleVerifyIncident(selectedItem.id, 'verified')}
                    className="rounded-lg bg-emerald-700 px-3 py-1.5 font-medium text-white transition-colors hover:bg-emerald-800 disabled:opacity-50"
                  >
                    Verifikasi (Valid)
                  </button>
                  <button
                    type="button"
                    disabled={isVerifying || selectedItem.verification_status === 'rejected'}
                    onClick={() => handleVerifyIncident(selectedItem.id, 'rejected')}
                    className="rounded-lg border border-rose-300 bg-white px-3 py-1.5 font-medium text-rose-700 transition-colors hover:bg-rose-50 disabled:opacity-50"
                  >
                    Tolak Laporan
                  </button>
                </div>
                {verifyError && (
                  <p role="alert" className="mt-2 text-xs text-rose-700">
                    {verifyError}
                  </p>
                )}
              </div>
            )}
          </div>
        )}
      </Modal>

      <SectorReadinessPanel sector="kebencanaan" title="Kesiapan Data dan Model Kebencanaan" />

      <SectorMlPanel sector="kebencanaan" title="Hasil Analisis Spasial-Temporal Kebencanaan" />
    </div>
  );
}
