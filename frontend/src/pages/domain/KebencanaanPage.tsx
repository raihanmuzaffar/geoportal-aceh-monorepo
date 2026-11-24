import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search, Sparkles, ArrowRight, Check, Clock, AlertCircle } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import { kebencanaanService } from '../../services/kebencanaanService';
import type { BencanaItem } from '../../services/types';
import { useRBAC } from '../../utils/rbac';
import { CardSkeleton } from '../../components/ui/LoadingSkeleton';
import ErrorState from '../../components/ui/ErrorState';
import FormFieldError from '../../components/ui/FormFieldError';
import { extractLaravelValidationErrors, formatNullableNumber, sanitizeErrorMessage } from '../../utils/formatters';
import { DashboardStyles, Panel, Kpi, PageHeader, RowActions, Pager, FIELD, LABEL, fmt, short, compact, niceMax } from '../../components/ui/DashboardKit';

export type { BencanaItem };

const WILAYAH = ['Kab. Aceh Tenggara', 'Kab. Aceh Tengah', 'Kab. Aceh Utara', 'Kab. Bener Meriah', 'Kab. Aceh Barat', 'Kab. Nagan Raya', 'Kab. Pidie', 'Kab. Pidie Jaya', 'Kab. Aceh Besar', 'Kota Banda Aceh', 'Kab. Aceh Selatan'];
const JENIS: BencanaItem['jenis_bencana'][] = ['Banjir Luapan', 'Tanah Longsor', 'Gempa Bumi', 'Angin Puting Beliung', 'Kebakaran Hutan'];
const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const ROWS = 20;
const PAGE_SIZE = 5;

type Metric = 'kejadian' | 'warga';

/* Grafik piksel: kolom = jenis bencana per bulan, gelap = dampak tinggi */
function PixelChart({ items, metric }: { items: BencanaItem[]; metric: Metric }) {
  const [hover, setHover] = useState<number | null>(null);
  const cols = useMemo(() => {
    const out: { m: number; j: string; hi: number; lo: number }[] = [];
    BULAN.forEach((_, m) =>
      JENIS.forEach((j) => {
        const f = items.filter((s) => Number(s.tanggal_kejadian.slice(5, 7)) - 1 === m && s.jenis_bencana === j);
        const val = (arr: BencanaItem[]) => (metric === 'kejadian' ? arr.length : arr.reduce((a, s) => a + s.warga_terdampak, 0));
        out.push({ m, j, hi: val(f.filter((s) => s.tingkat_dampak === 'Tinggi')), lo: val(f.filter((s) => s.tingkat_dampak !== 'Tinggi')) });
      }),
    );
    return out;
  }, [items, metric]);

  const peak = Math.max(...cols.map((c) => c.hi + c.lo), 0);
  const max = metric === 'kejadian' ? Math.max(5, Math.ceil(peak / 5) * 5) : niceMax(peak);
  const unit = max / ROWS;
  const ticks = [0, 1, 2, 3, 4, 5].map((i) => (max / 5) * i);
  const activeMonth = hover === null ? -1 : cols[hover].m;
  const h = hover !== null ? cols[hover] : null;

  return (
    <div>
      <div className="flex">
        <div className="pd-m relative mr-3 h-[240px] w-9 shrink-0 text-right text-[10px] text-neutral-500">
          {ticks.map((t, i) => (
            <span key={i} className="absolute right-0" style={{ bottom: `${(i / 5) * 100}%`, transform: 'translateY(50%)' }}>{compact(t)}</span>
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
                      style={{ background: r < hi ? '#141414' : filled ? '#d6d4cf' : '#efeeeb', animationDelay: filled ? `${300 + ci * 12 + r * 14}ms` : undefined }}
                    />
                  );
                })}
              </div>
            );
          })}
          {h && hover !== null && (
            <>
              <div className="pointer-events-none absolute inset-y-0 border-l border-dotted border-neutral-500" style={{ left: `${((hover + 0.5) / cols.length) * 100}%` }} />
              <div
                className="pd-menu pointer-events-none absolute top-8 z-10 w-44 rounded-xl border border-[#e8e6e1] bg-white p-1.5 shadow-lg"
                style={{ left: `${((hover + 0.5) / cols.length) * 100}%`, transform: hover > cols.length * 0.7 ? 'translateX(calc(-100% - 12px))' : 'translateX(12px)' }}
              >
                <div className="rounded-lg bg-[#f4f3f0] px-2.5 py-1.5 text-xs text-neutral-500">{BULAN[h.m]} · {h.j}</div>
                <div className="flex items-center justify-between px-2.5 pt-2 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Sedang/rendah</span><b className="pd-m">{fmt(h.lo)}</b></div>
                <div className="flex items-center justify-between px-2.5 py-1.5 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Dampak tinggi</span><b className="pd-m">{fmt(h.hi)}</b></div>
              </div>
            </>
          )}
        </div>
      </div>
      <div className="mt-3 flex pl-12">
        {BULAN.map((b, i) => (
          <span key={b} className={`pd-m flex-1 text-center text-[10px] uppercase transition-colors ${activeMonth === i ? 'font-semibold text-[#141414]' : 'text-neutral-500'}`}>{b}</span>
        ))}
      </div>
    </div>
  );
}

function StatusPill({ status }: { status: BencanaItem['status_penanganan'] }) {
  if (status === 'Tanggap Darurat')
    return (
      <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs text-rose-600">
        <span className="relative grid h-3 w-3 place-items-center"><i className="absolute h-3 w-3 animate-ping rounded-full bg-rose-400/50" /><i className="h-2 w-2 rounded-full bg-rose-500" /></span>
        {status}
      </span>
    );
  const done = status === 'Selesai';
  return (
    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs ${done ? 'text-emerald-700' : 'text-amber-600'}`}>
      <span className="grid h-3 w-3 place-items-center rounded-full bg-current text-white">{done ? <Check className="h-2.5 w-2.5" /> : <Clock className="h-2.5 w-2.5" />}</span>
      {status}
    </span>
  );
}

const dampakDot: Record<string, string> = { Tinggi: 'bg-rose-500', Sedang: 'bg-amber-500', Rendah: 'bg-emerald-500' };

export default function KebencanaanPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<BencanaItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<BencanaItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');
  const [formValidationErrors, setFormValidationErrors] = useState<Record<string, string[]>>({});
  const [submitGeneralError, setSubmitGeneralError] = useState<string | null>(null);

  const [metric, setMetric] = useState<Metric>('kejadian');
  const [yearPick, setYearPick] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());

  const emptyForm = {
    jenis_bencana: 'Banjir Luapan' as BencanaItem['jenis_bencana'],
    wilayah: 'Kab. Aceh Tenggara',
    lokasi_detail: '',
    tanggal_kejadian: new Date().toISOString().split('T')[0],
    tingkat_dampak: 'Tinggi' as BencanaItem['tingkat_dampak'],
    warga_terdampak: 0,
    status_penanganan: 'Tanggap Darurat' as BencanaItem['status_penanganan'],
  };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await kebencanaanService.getAll());
    } catch (err: unknown) {
      setFetchError(err instanceof Error ? err.message : 'Gagal memuat data bencana');
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => { loadData(); }, [loadData]);

  const totalKejadian = dataList.length;
  const totalWarga = useMemo(() => dataList.reduce((a, c) => a + c.warga_terdampak, 0), [dataList]);
  const totalDarurat = useMemo(() => dataList.filter((b) => b.status_penanganan === 'Tanggap Darurat').length, [dataList]);
  const totalDampakTinggi = useMemo(() => dataList.filter((b) => b.tingkat_dampak === 'Tinggi').length, [dataList]);
  const pct = (n: number) => `${totalKejadian ? Math.round((n / totalKejadian) * 100) : 0}% dari total`;

  const years = useMemo(() => [...new Set(dataList.map((d) => d.tanggal_kejadian.slice(0, 4)))].sort().reverse(), [dataList]);
  const year = yearPick && years.includes(yearPick) ? yearPick : years[0] ?? String(new Date().getFullYear());
  const yearItems = useMemo(() => dataList.filter((d) => d.tanggal_kejadian.startsWith(year)), [dataList, year]);
  const chartTotal = metric === 'kejadian' ? yearItems.length : yearItems.reduce((a, s) => a + s.warga_terdampak, 0);

  const perWilayah = useMemo(
    () => WILAYAH.map((w) => {
      const f = dataList.filter((s) => s.wilayah === w);
      return { w, total: f.reduce((a, s) => a + s.warga_terdampak, 0), darurat: f.filter((s) => s.status_penanganan === 'Tanggap Darurat').reduce((a, s) => a + s.warga_terdampak, 0) };
    }),
    [dataList],
  );
  const barMax = Math.max(...perWilayah.map((p) => p.total), 1);
  const top = [...perWilayah].sort((a, b) => b.total - a.total)[0];

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q ? dataList.filter((s) => `${s.jenis_bencana} ${s.wilayah} ${s.lokasi_detail}`.toLowerCase().includes(q)) : dataList;
  }, [dataList, query]);
  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => { setPage(1); }, [query]);

  const exportCsv = () => {
    const head = ['Jenis Bencana', 'Wilayah', 'Lokasi', 'Tanggal', 'Dampak', 'Warga Terdampak', 'Status'];
    const body = dataList.map((s) => [s.jenis_bencana, s.wilayah, s.lokasi_detail, s.tanggal_kejadian, s.tingkat_dampak, s.warga_terdampak, s.status_penanganan]
      .map((v) => `"${String(v).replace(/"/g, '""')}"`).join(','));
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv' }));
    const a = document.createElement('a');
    a.href = url; a.download = 'data-kebencanaan.csv'; a.click();
    URL.revokeObjectURL(url);
  };

  const handleOpenCreate = () => {
    setModalMode('create');
    setFormValidationErrors({});
    setSubmitGeneralError(null);
    setFormData({ ...emptyForm, tanggal_kejadian: new Date().toISOString().split('T')[0], warga_terdampak: 100 });
    setIsFormModalOpen(true);
  };

  const handleOpenEdit = (item: BencanaItem) => {
    setModalMode('edit');
    setFormValidationErrors({});
    setSubmitGeneralError(null);
    setSelectedItem(item);
    setFormData({
      jenis_bencana: item.jenis_bencana, wilayah: item.wilayah, lokasi_detail: item.lokasi_detail, tanggal_kejadian: item.tanggal_kejadian,
      tingkat_dampak: item.tingkat_dampak, warga_terdampak: item.warga_terdampak, status_penanganan: item.status_penanganan,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    if (!formData.lokasi_detail.trim()) {
      setFormValidationErrors({ lokasi_detail: ['Lokasi spesifik kejadian bencana wajib diisi.'] });
      return;
    }
    setIsSubmitting(true);
    setFormValidationErrors({});
    setSubmitGeneralError(null);
    const payload = { ...formData, warga_terdampak: Number(formData.warga_terdampak) };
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

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    try {
      await kebencanaanService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      alert(err instanceof Error ? err.message : 'Gagal menghapus laporan bencana');
    } finally {
      setIsSubmitting(false);
    }
  };

  const toggleCheck = (id: string) => setChecked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n; });

  return (
    <div className="pd space-y-3">
      <DashboardStyles />
      <PageHeader title="Data Kejadian Bencana" onRefresh={loadData} isLoading={isLoading} onExport={exportCsv} />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"><CardSkeleton count={4} /></div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Kejadian" value={totalKejadian} unit="Titik" foot={`${years.length || 0} tahun tercatat`} />
          <Kpi delay={120} label="Tanggap Darurat" value={totalDarurat} unit="Lokasi" foot={pct(totalDarurat)} tone="warn" />
          <Kpi delay={180} label="Dampak Tinggi" value={totalDampakTinggi} unit="Titik" foot={pct(totalDampakTinggi)} tone="warn" />
          <Kpi delay={240} label="Warga Terdampak" value={totalWarga} unit="Jiwa" foot={`${fmt(Math.round(totalWarga / (totalKejadian || 1)))} / kejadian`} />
        </div>
      )}

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-[1.75fr_1fr]">
        <Panel title="Tren Kejadian" delay={300}>
          <div className="p-4">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-baseline gap-3">
                <span className="text-xs text-neutral-500">{metric === 'kejadian' ? 'Total Kejadian' : 'Total Warga'} {year} :</span>
                <span className="pd-m text-2xl font-semibold tracking-tight">{formatNullableNumber(chartTotal)}</span>
              </div>
              <div className="pd-m flex items-center gap-4 text-[10px] uppercase text-neutral-500">
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Sedang/rendah</span>
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Dampak tinggi</span>
              </div>
              <div className="flex items-center gap-2">
                {years.length > 1 && (
                  <select value={year} onChange={(e) => setYearPick(e.target.value)} className="h-7 rounded-full border border-[#e3e1dc] bg-white px-2.5 text-xs outline-none" aria-label="Tahun">
                    {years.map((y) => <option key={y} value={y}>{y}</option>)}
                  </select>
                )}
                <div className="relative grid grid-cols-2 rounded-full bg-[#f1f0ed] p-1 text-xs">
                  <span className="absolute inset-y-1 left-1 w-[calc(50%-4px)] rounded-full bg-white shadow-sm transition-transform duration-300 ease-out" style={{ transform: metric === 'kejadian' ? 'none' : 'translateX(100%)' }} />
                  {(['kejadian', 'warga'] as const).map((m) => (
                    <button key={m} type="button" onClick={() => setMetric(m)} className={`relative z-10 px-3 py-1 transition-colors ${metric === m ? 'font-medium text-[#141414]' : 'text-neutral-500'}`}>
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
            <p className="pd-m mt-1 text-2xl font-semibold tracking-tight">{formatNullableNumber(totalWarga)} <span className="text-xs font-normal text-neutral-500">Jiwa</span></p>
            <button type="button" className="mt-3 flex w-full items-center gap-2.5 rounded-lg bg-[#f4f3f0] px-3 py-2 text-left text-xs text-neutral-700 transition-colors hover:bg-[#ecebe7]">
              <span className="grid h-6 w-6 place-items-center rounded-md bg-white text-neutral-500"><Sparkles className="h-3 w-3" /></span>
              <span className="flex-1 truncate">{top && top.total ? `${short(top.w)} paling terdampak: ${fmt(top.total)} jiwa` : 'Belum ada data untuk dianalisis'}</span>
              <ArrowRight className="h-3 w-3 text-neutral-400" />
            </button>
            <div className="relative mt-5 h-[190px]">
              {[0, 1, 2, 3, 4, 5].map((i) => <div key={i} className="absolute inset-x-0 border-t border-dotted border-neutral-300" style={{ bottom: `${i * 20}%` }} />)}
              <div className="absolute inset-0 flex items-end justify-between px-1">
                {perWilayah.map((p, i) => (
                  <div key={p.w} title={`${p.w}: ${fmt(p.total)} jiwa (masih tanggap darurat ${fmt(p.darurat)})`} className="relative flex h-full w-3 items-end justify-center">
                    <span className="pd-grow absolute bottom-0 w-[10px] rounded-t-[3px] bg-[#e1dfda]" style={{ height: `${(p.total / barMax) * 100}%`, animationDelay: `${450 + i * 50}ms` }} />
                    <span className="pd-grow relative w-[6px] rounded-t-[3px] bg-[#141414]" style={{ height: `${(p.darurat / barMax) * 88}%`, animationDelay: `${550 + i * 50}ms` }} />
                  </div>
                ))}
              </div>
            </div>
            <div className="pd-m mt-2 flex justify-between text-[10px] text-neutral-500"><span>{short(WILAYAH[0])}</span><span>{short(WILAYAH[WILAYAH.length - 1])}</span></div>
          </div>
        </Panel>
      </div>

      <Panel
        title="Laporan Kejadian"
        delay={420}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Cari bencana, wilayah, lokasi..." className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400" />
            </label>
            {can('create') && (
              <button type="button" onClick={handleOpenCreate} className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]">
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
              <th className="px-2 py-2.5 font-normal">Status</th>
              <th className="hidden px-2 py-2.5 font-normal sm:table-cell">Dampak</th>
              <th className="hidden px-2 py-2.5 font-normal xl:table-cell">Warga</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Memuat data…</td></tr>}
            {!isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Tidak ada laporan yang cocok dengan pencarian.</td></tr>}
            {rows.map((s, i) => {
              const id = String(s.id);
              return (
                <tr key={id} className="pd-up border-b border-[#efeeeb] transition-colors last:border-0 hover:bg-[#faf9f7]" style={{ animationDelay: `${i * 50}ms` }}>
                  <td className="px-4 py-3"><input type="checkbox" checked={checked.has(id)} onChange={() => toggleCheck(id)} className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]" /></td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">{s.jenis_bencana}<span className="block text-[11px] font-normal text-neutral-400">{s.lokasi_detail}</span></td>
                  <td className="hidden px-2 py-3 text-neutral-600 md:table-cell">{s.wilayah}</td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-600 lg:table-cell">{s.tanggal_kejadian}</td>
                  <td className="px-2 py-3"><StatusPill status={s.status_penanganan} /></td>
                  <td className="hidden px-2 py-3 text-xs sm:table-cell"><span className="inline-flex items-center gap-1.5"><i className={`h-1.5 w-1.5 rounded-full ${dampakDot[s.tingkat_dampak] ?? 'bg-neutral-400'}`} />{s.tingkat_dampak}</span></td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium xl:table-cell">{fmt(s.warga_terdampak)}</td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => { setSelectedItem(s); setIsDetailModalOpen(true); }}
                      onEdit={can('update') ? () => handleOpenEdit(s) : undefined}
                      onDelete={can('delete') ? () => { setSelectedItem(s); setIsDeleteModalOpen(true); } : undefined}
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
            <label className={LABEL}>Jenis Bencana</label>
            <select value={formData.jenis_bencana} onChange={(e) => setFormData({ ...formData, jenis_bencana: e.target.value as BencanaItem['jenis_bencana'] })} className={FIELD}>
              <option value="Banjir Luapan">Banjir Luapan Sungai</option>
              <option value="Tanah Longsor">Tanah Longsor Tebing</option>
              <option value="Gempa Bumi">Gempa Bumi Tektonik</option>
              <option value="Angin Puting Beliung">Angin Puting Beliung</option>
              <option value="Kebakaran Hutan">Kebakaran Hutan & Lahan</option>
            </select>
            <FormFieldError errors={formValidationErrors['jenis_bencana']} />
          </div>
          <div>
            <label className={LABEL}>Kabupaten / Kota</label>
            <select value={formData.wilayah} onChange={(e) => setFormData({ ...formData, wilayah: e.target.value })} className={FIELD}>
              {WILAYAH.map((w) => <option key={w} value={w}>{w}</option>)}
            </select>
            <FormFieldError errors={formValidationErrors['wilayah']} />
          </div>
          <div className="sm:col-span-2">
            <label className={LABEL}>Lokasi Detail / Desa / Jalan</label>
            <input
              type="text"
              value={formData.lokasi_detail}
              onChange={(e) => setFormData({ ...formData, lokasi_detail: e.target.value })}
              placeholder="Contoh: Desa Semadam Awal, Km 15"
              className={`${FIELD} ${formValidationErrors['lokasi_detail'] ? '!border-rose-400 !bg-rose-50/30' : ''}`}
              required
            />
            <FormFieldError errors={formValidationErrors['lokasi_detail']} />
          </div>
          <div>
            <label className={LABEL}>Tanggal Kejadian</label>
            <input type="date" value={formData.tanggal_kejadian} onChange={(e) => setFormData({ ...formData, tanggal_kejadian: e.target.value })} className={FIELD} />
          </div>
          <div>
            <label className={LABEL}>Tingkat Dampak / Risiko</label>
            <select value={formData.tingkat_dampak} onChange={(e) => setFormData({ ...formData, tingkat_dampak: e.target.value as BencanaItem['tingkat_dampak'] })} className={FIELD}>
              <option value="Tinggi">Tinggi / Kritis (Evakuasi Warga)</option>
              <option value="Sedang">Sedang (Kerusakan Ringan)</option>
              <option value="Rendah">Rendah (Terkendali)</option>
            </select>
          </div>
          <div>
            <label className={LABEL}>Perkiraan Warga Terdampak (Jiwa)</label>
            <input type="number" value={formData.warga_terdampak || ''} onChange={(e) => setFormData({ ...formData, warga_terdampak: Number(e.target.value) })} placeholder="0" className={FIELD} />
          </div>
          <div>
            <label className={LABEL}>Status Penanganan</label>
            <select value={formData.status_penanganan} onChange={(e) => setFormData({ ...formData, status_penanganan: e.target.value as BencanaItem['status_penanganan'] })} className={FIELD}>
              <option value="Tanggap Darurat">Tanggap Darurat (BPBD/SAR)</option>
              <option value="Pemulihan">Pemulihan / Rehabilitasi</option>
              <option value="Selesai">Selesai Ditangani</option>
            </select>
          </div>
        </div>
      </Modal>

      <Modal isOpen={isDeleteModalOpen} onClose={() => setIsDeleteModalOpen(false)} title="Konfirmasi Hapus Laporan Bencana" confirmVariant="danger" confirmText="Hapus Sekarang" isLoading={isSubmitting} onConfirm={handleDeleteConfirm}>
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus data laporan kejadian bencana <strong className="text-[#141414]">{selectedItem?.jenis_bencana}</strong> di {selectedItem?.wilayah}? Tindakan ini tidak dapat dibatalkan.
        </p>
      </Modal>

      <Modal isOpen={isDetailModalOpen} onClose={() => setIsDetailModalOpen(false)} title="Rincian Laporan Bencana" cancelText="Tutup">
        {selectedItem && (
          <div className="space-y-3">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.jenis_bencana}</h4>
              <p className="text-xs text-neutral-500">{selectedItem.lokasi_detail}, {selectedItem.wilayah}</p>
            </div>
            <div className="grid grid-cols-2 gap-2 text-xs">
              {[
                ['Tanggal Terjadi', selectedItem.tanggal_kejadian],
                ['Tingkat Risiko/Dampak', `Dampak ${selectedItem.tingkat_dampak}`],
                ['Warga Mengungsi/Terdampak', `${fmt(selectedItem.warga_terdampak)} Jiwa`],
                ['Status Penanganan BPBD', selectedItem.status_penanganan],
              ].map(([k, v]) => (
                <div key={k} className="rounded-lg border border-[#e8e6e1] bg-white p-3">
                  <span className="mb-1 block text-neutral-400">{k}</span>
                  <span className="pd-m text-sm font-semibold">{v}</span>
                </div>
              ))}
            </div>
            {can('verify') && (
              <div className="flex items-center justify-between border-t border-[#e8e6e1] pt-3 text-xs">
                <span className="font-medium text-neutral-500">Otorisasi BPBD:</span>
                <button
                  type="button"
                  onClick={() => {
                    setDataList((prev) => prev.map((item) => (item.id === selectedItem.id ? { ...item, status_penanganan: 'Selesai' } : item)));
                    setIsDetailModalOpen(false);
                  }}
                  className="rounded-lg bg-[#141414] px-3 py-1.5 font-semibold text-white transition-transform active:scale-95"
                >
                  Verifikasi Penanganan Selesai
                </button>
              </div>
            )}
          </div>
        )}
      </Modal>
    </div>
  );
}