import { useState, useMemo, useEffect, useCallback, useRef, type ReactNode } from 'react';
import {
  Plus, Search, RefreshCw, ArrowUp, MoreHorizontal, Info, Sparkles, ArrowRight,
  Eye, Pencil, Trash2, Check, Clock, CalendarDays, FileText, ChevronDown,
} from 'lucide-react';
import Modal from '../../components/ui/Modal';
import { pendidikanService } from '../../services/pendidikanService';
import type { SekolahItem } from '../../services/types';
import { useRBAC } from '../../utils/rbac';
import { CardSkeleton } from '../../components/ui/LoadingSkeleton';
import ErrorState from '../../components/ui/ErrorState';
import { formatNullableNumber } from '../../utils/formatters';

export type { SekolahItem };

const WILAYAH = ['Kota Banda Aceh', 'Kab. Aceh Besar', 'Kab. Pidie', 'Kab. Aceh Utara', 'Kab. Aceh Tengah', 'Kota Lhokseumawe', 'Kota Sabang', 'Kab. Aceh Barat'];
const JENJANG: SekolahItem['jenjang'][] = ['SD/MI', 'SMP/MTs', 'SMA/MA', 'SMK', 'Perguruan Tinggi'];
const ROWS = 20;
const PAGE_SIZE = 5;
const short = (w: string) => w.replace(/^(Kota|Kab\.)\s/, '');

const CSS = `
@import url('https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500;600&display=swap');
.pd{font-family:'Geist',ui-sans-serif,system-ui,sans-serif;color:#141414}
.pd-m{font-family:'Geist Mono',ui-monospace,monospace}
@keyframes pd-up{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}
@keyframes pd-pop{from{transform:scale(0);opacity:0}to{transform:scale(1);opacity:1}}
@keyframes pd-grow{from{transform:scaleY(0)}to{transform:scaleY(1)}}
@keyframes pd-menu{from{opacity:0;transform:translateY(-4px) scale(.97)}to{opacity:1;transform:none}}
.pd-up{animation:pd-up .6s cubic-bezier(.2,.7,.2,1) both}
.pd-pop{animation:pd-pop .38s cubic-bezier(.3,1.5,.5,1) both}
.pd-grow{transform-origin:bottom;animation:pd-grow .9s cubic-bezier(.2,.8,.2,1) both}
.pd-menu{animation:pd-menu .16s ease-out both}
@media (prefers-reduced-motion:reduce){.pd-up,.pd-pop,.pd-grow,.pd-menu{animation:none}}
`;

function useCountUp(target: number, ms = 1000) {
  const [v, setV] = useState(0);
  useEffect(() => {
    let raf = 0;
    const s = performance.now();
    const tick = (t: number) => {
      const p = Math.min((t - s) / ms, 1);
      setV(Math.round(target * (1 - Math.pow(1 - p, 3))));
      if (p < 1) raf = requestAnimationFrame(tick);
    };
    raf = requestAnimationFrame(tick);
    return () => cancelAnimationFrame(raf);
  }, [target, ms]);
  return v;
}

const niceMax = (n: number) => {
  if (n <= 0) return 10;
  const p = Math.pow(10, Math.floor(Math.log10(n)));
  return Math.ceil(n / p / 2) * 2 * p;
};
const compact = (n: number) => (n >= 1000 ? `${+(n / 1000).toFixed(1)}k` : String(n));

/* ---------- Shell kartu: abu hangat di luar, panel putih di dalam ---------- */
function Panel({ title, right, delay = 0, className = '', children }: { title: string; right?: ReactNode; delay?: number; className?: string; children: ReactNode }) {
  return (
    <section className={`pd-up rounded-2xl border border-[#e8e6e1] bg-[#f4f3f0] p-1 ${className}`} style={{ animationDelay: `${delay}ms` }}>
      <header className="flex items-center justify-between px-3 py-2">
        <div className="pd-m flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-neutral-500">
          {title}
          <Info className="h-3 w-3 text-neutral-400" />
        </div>
        {right ?? (
          <button type="button" className="grid h-6 w-6 place-items-center rounded-full border border-[#e3e1dc] bg-white text-neutral-500">
            <MoreHorizontal className="h-3.5 w-3.5" />
          </button>
        )}
      </header>
      <div className="rounded-xl border border-[#e8e6e1] bg-white">{children}</div>
    </section>
  );
}

const SPARK = [34, 52, 40, 64, 100, 58, 44, 36, 30, 24];

function Kpi({ label, value, unit, foot, delay }: { label: string; value: number; unit?: string; foot: string; delay: number }) {
  const n = useCountUp(value);
  return (
    <div className="pd-up rounded-2xl border border-[#e8e6e1] bg-[#f4f3f0] p-1" style={{ animationDelay: `${delay}ms` }}>
      <div className="rounded-xl border border-[#e8e6e1] bg-white px-4 pb-3 pt-3.5">
        <p className="pd-m text-[11px] uppercase tracking-wider text-neutral-500">{label}</p>
        <div className="mt-2 flex items-end justify-between">
          <div className="flex items-baseline gap-2">
            <span className="pd-m text-[26px] font-semibold leading-none tracking-tight">{formatNullableNumber(n)}</span>
            {unit && <span className="text-xs text-neutral-500">{unit}</span>}
          </div>
          <div className="flex h-8 items-end gap-[3px]">
            {SPARK.map((h, i) => (
              <span
                key={i}
                className="pd-grow w-[2px] rounded-full"
                style={{ height: `${h}%`, background: i === 4 ? '#141414' : '#cfcdc8', animationDelay: `${delay + 250 + i * 40}ms` }}
              />
            ))}
          </div>
        </div>
      </div>
      <div className="flex items-center justify-between px-3 py-2">
        <span className="grid h-3.5 w-3.5 place-items-center rounded-full bg-neutral-300 text-white"><ArrowUp className="h-2.5 w-2.5" /></span>
        <span className="text-xs text-neutral-500"><b className="pd-m font-medium text-emerald-700">{foot}</b></span>
      </div>
    </div>
  );
}

/* ---------- Grafik piksel (Sales Trend) ---------- */
function PixelChart({ items, metric }: { items: SekolahItem[]; metric: 'jumlah_siswa' | 'jumlah_guru' }) {
  const [hover, setHover] = useState<number | null>(null);
  const cols = useMemo(() => {
    const out: { w: string; j: string; neg: number; swa: number }[] = [];
    WILAYAH.forEach((w) =>
      JENJANG.forEach((j) => {
        const f = items.filter((s) => s.wilayah === w && s.jenjang === j);
        out.push({
          w, j,
          neg: f.filter((s) => s.status === 'Negeri').reduce((a, s) => a + s[metric], 0),
          swa: f.filter((s) => s.status !== 'Negeri').reduce((a, s) => a + s[metric], 0),
        });
      }),
    );
    return out;
  }, [items, metric]);

  const max = niceMax(Math.max(...cols.map((c) => c.neg + c.swa), 0));
  const unit = max / ROWS;
  const ticks = [0, 1, 2, 3, 4, 5].map((i) => (max / 5) * i);
  const activeGroup = hover === null ? -1 : Math.floor(hover / JENJANG.length);
  const h = hover !== null ? cols[hover] : null;

  return (
    <div>
      <div className="flex">
        <div className="pd-m relative mr-3 h-[240px] w-9 shrink-0 text-right text-[10px] text-neutral-500">
          {ticks.map((t, i) => (
            <span key={i} className="absolute right-0 -translate-y-1/2" style={{ bottom: `${(i / 5) * 100}%`, transform: 'translateY(50%)' }}>{compact(t)}</span>
          ))}
        </div>
        <div className="relative flex h-[240px] flex-1 gap-[2px]" onMouseLeave={() => setHover(null)}>
          {cols.map((c, ci) => {
            const neg = Math.min(ROWS, Math.round(c.neg / unit));
            const swa = Math.min(ROWS - neg, Math.round(c.swa / unit));
            return (
              <div key={ci} onMouseEnter={() => setHover(ci)} className="flex min-w-0 flex-1 flex-col-reverse gap-[2px]">
                {Array.from({ length: ROWS }).map((_, r) => {
                  const filled = r < neg + swa;
                  return (
                    <span
                      key={r}
                      className={`block flex-1 rounded-[2px] ${filled ? 'pd-pop' : ''}`}
                      style={{
                        background: r < neg ? '#141414' : filled ? '#d6d4cf' : '#efeeeb',
                        animationDelay: filled ? `${300 + ci * 16 + r * 14}ms` : undefined,
                      }}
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
                className="pd-menu pointer-events-none absolute top-8 z-10 w-40 rounded-xl border border-[#e8e6e1] bg-white p-1.5 shadow-lg"
                style={{ left: `${((hover + 0.5) / cols.length) * 100}%`, transform: hover > cols.length * 0.7 ? 'translateX(calc(-100% - 12px))' : 'translateX(12px)' }}
              >
                <div className="rounded-lg bg-[#f4f3f0] px-2.5 py-1.5 text-xs text-neutral-500">{short(h.w)} · {h.j}</div>
                <div className="flex items-center justify-between px-2.5 pt-2 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Swasta</span><b className="pd-m">{formatNullableNumber(h.swa)}</b></div>
                <div className="flex items-center justify-between px-2.5 py-1.5 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Negeri</span><b className="pd-m">{formatNullableNumber(h.neg)}</b></div>
              </div>
            </>
          )}
        </div>
      </div>
      <div className="mt-3 flex pl-12">
        {WILAYAH.map((w, i) => (
          <span key={w} className={`pd-m flex-1 truncate text-center text-[10px] uppercase transition-colors ${activeGroup === i ? 'font-semibold text-[#141414]' : 'text-neutral-500'}`}>{short(w)}</span>
        ))}
      </div>
    </div>
  );
}

function Badge({ akreditasi }: { akreditasi: string }) {
  const map: Record<string, { cls: string; label: string; icon: ReactNode }> = {
    A: { cls: 'text-emerald-700', label: 'Unggul', icon: <Check className="h-2.5 w-2.5" /> },
    B: { cls: 'text-amber-600', label: 'Baik', icon: <Clock className="h-2.5 w-2.5" /> },
  };
  const m = map[akreditasi] ?? { cls: 'text-neutral-400', label: akreditasi === 'C' ? 'Cukup' : 'Belum', icon: <Clock className="h-2.5 w-2.5" /> };
  return (
    <span className={`inline-flex items-center gap-1.5 rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs ${m.cls}`}>
      <span className="grid h-3 w-3 place-items-center rounded-full bg-current text-white">{m.icon}</span>
      {m.label}
    </span>
  );
}

export default function PendidikanPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<SekolahItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<SekolahItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');

  const [metric, setMetric] = useState<'jumlah_siswa' | 'jumlah_guru'>('jumlah_siswa');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [menuId, setMenuId] = useState<string | null>(null);
  const [checked, setChecked] = useState<Set<string>>(new Set());
  const menuRef = useRef<HTMLDivElement | null>(null);

  const emptyForm = {
    nama_sekolah: '', jenjang: 'SMA/MA' as SekolahItem['jenjang'], status: 'Negeri' as SekolahItem['status'],
    wilayah: 'Kota Banda Aceh', jumlah_siswa: 0, jumlah_guru: 0, akreditasi: 'A' as SekolahItem['akreditasi'],
  };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await pendidikanService.getAll());
    } catch (err: unknown) {
      setFetchError(err instanceof Error ? err.message : 'Gagal memuat data sekolah');
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => { loadData(); }, [loadData]);

  useEffect(() => {
    const close = (e: MouseEvent) => {
      if (menuRef.current && !menuRef.current.contains(e.target as Node)) setMenuId(null);
    };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);

  const totalSiswa = useMemo(() => dataList.reduce((a, c) => a + c.jumlah_siswa, 0), [dataList]);
  const totalGuru = useMemo(() => dataList.reduce((a, c) => a + c.jumlah_guru, 0), [dataList]);
  const totalNegeri = useMemo(() => dataList.filter((s) => s.status === 'Negeri').length, [dataList]);
  const pct = (n: number, d: number) => (d ? `${Math.round((n / d) * 100)}%` : '0%');

  const perWilayah = useMemo(
    () => WILAYAH.map((w) => {
      const f = dataList.filter((s) => s.wilayah === w);
      return { w, total: f.reduce((a, s) => a + s.jumlah_siswa, 0), negeri: f.filter((s) => s.status === 'Negeri').reduce((a, s) => a + s.jumlah_siswa, 0) };
    }),
    [dataList],
  );
  const barMax = Math.max(...perWilayah.map((p) => p.total), 1);
  const top = [...perWilayah].sort((a, b) => b.total - a.total)[0];

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q ? dataList.filter((s) => `${s.nama_sekolah} ${s.jenjang} ${s.wilayah}`.toLowerCase().includes(q)) : dataList;
  }, [dataList, query]);
  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => { setPage(1); }, [query]);

  const exportCsv = () => {
    const head = ['Nama', 'Jenjang', 'Status', 'Wilayah', 'Siswa', 'Guru', 'Akreditasi'];
    const body = dataList.map((s) => [s.nama_sekolah, s.jenjang, s.status, s.wilayah, s.jumlah_siswa, s.jumlah_guru, s.akreditasi]
      .map((v) => `"${String(v).replace(/"/g, '""')}"`).join(','));
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv' }));
    const a = document.createElement('a');
    a.href = url; a.download = 'data-pendidikan.csv'; a.click();
    URL.revokeObjectURL(url);
  };

  const handleOpenCreate = () => {
    setModalMode('create');
    setFormData({ ...emptyForm, jumlah_siswa: 500, jumlah_guru: 35 });
    setIsFormModalOpen(true);
  };

  const handleOpenEdit = (item: SekolahItem) => {
    setModalMode('edit');
    setSelectedItem(item);
    setFormData({
      nama_sekolah: item.nama_sekolah, jenjang: item.jenjang, status: item.status, wilayah: item.wilayah,
      jumlah_siswa: item.jumlah_siswa, jumlah_guru: item.jumlah_guru, akreditasi: item.akreditasi,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    if (!formData.nama_sekolah.trim()) { alert('Nama satuan pendidikan wajib diisi!'); return; }
    setIsSubmitting(true);
    const payload = { ...formData, jumlah_siswa: Number(formData.jumlah_siswa), jumlah_guru: Number(formData.jumlah_guru) };
    try {
      if (modalMode === 'create') {
        const created = await pendidikanService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await pendidikanService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      alert(err instanceof Error ? err.message : 'Gagal menyimpan data sekolah');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    try {
      await pendidikanService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      alert(err instanceof Error ? err.message : 'Gagal menghapus data sekolah');
    } finally {
      setIsSubmitting(false);
    }
  };

  const toggleCheck = (id: string) => setChecked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n; });
  const field = 'w-full rounded-lg border border-[#e3e1dc] bg-[#f8f7f5] p-2.5 text-sm outline-none focus:border-neutral-800 focus:bg-white';
  const lbl = 'mb-1 block text-xs font-medium text-neutral-600';
  const today = new Date().toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });

  return (
    <div className="pd space-y-3">
      <style>{CSS}</style>

      {/* Header */}
      <div className="pd-up flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <h1 className="text-[26px] font-medium tracking-tight">Data Pendidikan Aceh</h1>
        <div className="flex items-center gap-2">
          <button type="button" onClick={loadData} disabled={isLoading} className="grid h-9 w-9 place-items-center rounded-lg border border-[#e3e1dc] bg-white text-neutral-600 transition-colors hover:bg-[#f4f3f0]" aria-label="Perbarui data">
            <RefreshCw className={`h-4 w-4 ${isLoading ? 'animate-spin' : ''}`} />
          </button>
          <div className="flex h-9 items-center overflow-hidden rounded-lg border border-[#e3e1dc] bg-white text-sm">
            <span className="flex h-full items-center gap-2 border-r border-[#e3e1dc] bg-[#f8f7f5] px-3 text-neutral-600">Harian <ChevronDown className="h-3.5 w-3.5" /></span>
            <span className="flex items-center gap-2 px-3 text-neutral-700"><CalendarDays className="h-3.5 w-3.5 text-neutral-500" />{today}</span>
          </div>
          <button type="button" onClick={exportCsv} className="flex h-9 items-center gap-2 rounded-lg border border-black bg-gradient-to-b from-[#3a3a3a] to-[#141414] px-4 text-sm font-medium text-white shadow-[inset_0_1px_0_rgba(255,255,255,.18)] transition-transform active:scale-95">
            <FileText className="h-4 w-4" /> Export CSV
          </button>
        </div>
      </div>

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {/* KPI */}
      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"><CardSkeleton count={4} /></div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Siswa" value={totalSiswa} foot={`${formatNullableNumber(Math.round(totalSiswa / (dataList.length || 1)))} / lembaga`} />
          <Kpi delay={120} label="Total Pendidik" value={totalGuru} foot={`1 : ${Math.round(totalSiswa / (totalGuru || 1))} rasio`} />
          <Kpi delay={180} label="Sekolah Negeri" value={totalNegeri} unit="Sekolah" foot={`${pct(totalNegeri, dataList.length)} dari total`} />
          <Kpi delay={240} label="Total Lembaga" value={dataList.length} unit="Lembaga" foot={`${new Set(dataList.map((d) => d.wilayah)).size} wilayah`} />
        </div>
      )}

      {/* Grafik */}
      <div className="grid grid-cols-1 gap-3 lg:grid-cols-[1.75fr_1fr]">
        <Panel title="Sebaran per Wilayah" delay={300}>
          <div className="p-4">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-baseline gap-3">
                <span className="text-xs text-neutral-500">Total {metric === 'jumlah_siswa' ? 'Siswa' : 'Guru'} :</span>
                <span className="pd-m text-2xl font-semibold tracking-tight">{formatNullableNumber(metric === 'jumlah_siswa' ? totalSiswa : totalGuru)}</span>
              </div>
              <div className="pd-m flex items-center gap-4 text-[10px] uppercase text-neutral-500">
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Swasta</span>
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Negeri</span>
              </div>
              <div className="relative grid grid-cols-2 rounded-full bg-[#f1f0ed] p-1 text-xs">
                <span className="absolute inset-y-1 left-1 w-[calc(50%-4px)] rounded-full bg-white shadow-sm transition-transform duration-300 ease-out" style={{ transform: metric === 'jumlah_siswa' ? 'none' : 'translateX(100%)' }} />
                {(['jumlah_siswa', 'jumlah_guru'] as const).map((m) => (
                  <button key={m} type="button" onClick={() => setMetric(m)} className={`relative z-10 px-4 py-1 transition-colors ${metric === m ? 'font-medium text-[#141414]' : 'text-neutral-500'}`}>
                    {m === 'jumlah_siswa' ? 'Siswa' : 'Guru'}
                  </button>
                ))}
              </div>
            </div>
            <PixelChart items={dataList} metric={metric} />
          </div>
        </Panel>

        <Panel title="Siswa per Wilayah" delay={360}>
          <div className="p-4">
            <p className="text-xs text-neutral-500">Total siswa terdata</p>
            <p className="pd-m mt-1 text-2xl font-semibold tracking-tight">{formatNullableNumber(totalSiswa)}</p>
            <button type="button" className="mt-3 flex w-full items-center gap-2.5 rounded-lg bg-[#f4f3f0] px-3 py-2 text-left text-xs text-neutral-700 transition-colors hover:bg-[#ecebe7]">
              <span className="grid h-6 w-6 place-items-center rounded-md bg-white text-neutral-500"><Sparkles className="h-3 w-3" /></span>
              <span className="flex-1 truncate">{top && top.total ? `${short(top.w)} paling padat: ${formatNullableNumber(top.total)} siswa` : 'Belum ada data untuk dianalisis'}</span>
              <ArrowRight className="h-3 w-3 text-neutral-400" />
            </button>
            <div className="relative mt-5 h-[190px]">
              {[0, 1, 2, 3, 4, 5].map((i) => (
                <div key={i} className="absolute inset-x-0 border-t border-dotted border-neutral-300" style={{ bottom: `${i * 20}%` }} />
              ))}
              <div className="absolute inset-0 flex items-end justify-between px-1">
                {perWilayah.map((p, i) => (
                  <div key={p.w} title={`${p.w}: ${formatNullableNumber(p.total)} siswa`} className="relative flex h-full w-4 items-end justify-center">
                    <span className="pd-grow absolute bottom-0 w-3 rounded-t-[3px] bg-[#e1dfda]" style={{ height: `${(p.total / barMax) * 100}%`, animationDelay: `${450 + i * 60}ms` }} />
                    <span className="pd-grow relative w-[7px] rounded-t-[3px] bg-[#141414]" style={{ height: `${(p.negeri / barMax) * 88}%`, animationDelay: `${550 + i * 60}ms` }} />
                  </div>
                ))}
              </div>
            </div>
            <div className="pd-m mt-2 flex justify-between text-[10px] text-neutral-500"><span>{short(WILAYAH[0])}</span><span>{short(WILAYAH[WILAYAH.length - 1])}</span></div>
          </div>
        </Panel>
      </div>

      {/* Tabel */}
      <Panel
        title="Satuan Pendidikan"
        delay={420}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Cari sekolah, jenjang, wilayah..." className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400" />
            </label>
            {can('create') && (
              <button type="button" onClick={handleOpenCreate} className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]">
                <Plus className="h-3.5 w-3.5" /> Tambah Sekolah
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
              <th className="px-2 py-2.5 font-normal">Satuan Pendidikan</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Wilayah</th>
              <th className="px-2 py-2.5 font-normal">Akreditasi</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Guru</th>
              <th className="hidden px-2 py-2.5 font-normal sm:table-cell">Siswa</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && <tr><td colSpan={8} className="px-4 py-10 text-center text-xs text-neutral-400">Memuat data…</td></tr>}
            {!isLoading && rows.length === 0 && <tr><td colSpan={8} className="px-4 py-10 text-center text-xs text-neutral-400">Tidak ada sekolah yang cocok dengan pencarian.</td></tr>}
            {rows.map((s, i) => {
              const id = String(s.id);
              return (
                <tr key={id} className="pd-up border-b border-[#efeeeb] transition-colors last:border-0 hover:bg-[#faf9f7]" style={{ animationDelay: `${i * 50}ms` }}>
                  <td className="px-4 py-3">
                    <input type="checkbox" checked={checked.has(id)} onChange={() => toggleCheck(id)} className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]" />
                  </td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">{s.nama_sekolah}<span className="block text-[11px] font-normal text-neutral-400">{s.jenjang} · {s.status}</span></td>
                  <td className="hidden px-2 py-3 text-neutral-600 md:table-cell">{s.wilayah}</td>
                  <td className="px-2 py-3"><Badge akreditasi={s.akreditasi} /></td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium lg:table-cell">{s.jumlah_guru}</td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium sm:table-cell">{s.jumlah_siswa.toLocaleString('id-ID')}</td>
                  <td className="px-4 py-3 text-right">
                    <div className="relative inline-block" ref={menuId === id ? menuRef : undefined}>
                      <button type="button" onClick={() => setMenuId(menuId === id ? null : id)} className="grid h-7 w-7 place-items-center rounded-md border border-[#e3e1dc] bg-white text-neutral-600 transition-colors hover:bg-[#f4f3f0]" aria-label="Aksi">
                        <MoreHorizontal className="h-3.5 w-3.5" />
                      </button>
                      {menuId === id && (
                        <div className="pd-menu absolute right-0 top-8 z-20 w-36 rounded-xl border border-[#e8e6e1] bg-white p-1 text-left text-xs shadow-lg">
                          <button type="button" onClick={() => { setSelectedItem(s); setIsDetailModalOpen(true); setMenuId(null); }} className="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 hover:bg-[#f4f3f0]"><Eye className="h-3.5 w-3.5" />Lihat rincian</button>
                          {can('update') && <button type="button" onClick={() => { handleOpenEdit(s); setMenuId(null); }} className="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 hover:bg-[#f4f3f0]"><Pencil className="h-3.5 w-3.5" />Edit</button>}
                          {can('delete') && <button type="button" onClick={() => { setSelectedItem(s); setIsDeleteModalOpen(true); setMenuId(null); }} className="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-red-600 hover:bg-red-50"><Trash2 className="h-3.5 w-3.5" />Hapus</button>}
                        </div>
                      )}
                    </div>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
        <div className="flex items-center justify-between border-t border-[#e8e6e1] px-4 py-2.5 text-xs text-neutral-500">
          <span>{filtered.length} lembaga · halaman {page} dari {pages}</span>
          <div className="flex gap-1.5">
            <button type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="rounded-md border border-[#e3e1dc] bg-white px-2.5 py-1 disabled:opacity-40">Sebelumnya</button>
            <button type="button" disabled={page >= pages} onClick={() => setPage((p) => p + 1)} className="rounded-md border border-[#e3e1dc] bg-white px-2.5 py-1 disabled:opacity-40">Berikutnya</button>
          </div>
        </div>
      </Panel>

      {/* Modal Form */}
      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah Satuan Pendidikan' : 'Edit Satuan Pendidikan'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan Sekolah' : 'Perbarui Sekolah'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div className="sm:col-span-2">
            <label className={lbl}>Nama Satuan Pendidikan</label>
            <input type="text" value={formData.nama_sekolah} onChange={(e) => setFormData({ ...formData, nama_sekolah: e.target.value })} placeholder="Contoh: SMAN 2 Banda Aceh" className={field} required />
          </div>
          <div>
            <label className={lbl}>Jenjang Pendidikan</label>
            <select value={formData.jenjang} onChange={(e) => setFormData({ ...formData, jenjang: e.target.value as SekolahItem['jenjang'] })} className={field}>
              <option value="SD/MI">SD / Madrasah Ibtidaiyah</option>
              <option value="SMP/MTs">SMP / Madrasah Tsanawiyah</option>
              <option value="SMA/MA">SMA / Madrasah Aliyah</option>
              <option value="SMK">Sekolah Menengah Kejuruan (SMK)</option>
              <option value="Perguruan Tinggi">Perguruan Tinggi / Universitas</option>
            </select>
          </div>
          <div>
            <label className={lbl}>Status Kepemilikan</label>
            <select value={formData.status} onChange={(e) => setFormData({ ...formData, status: e.target.value as SekolahItem['status'] })} className={field}>
              <option value="Negeri">Negeri (Pemerintah)</option>
              <option value="Swasta">Swasta / Yayasan</option>
            </select>
          </div>
          <div>
            <label className={lbl}>Kabupaten / Kota</label>
            <select value={formData.wilayah} onChange={(e) => setFormData({ ...formData, wilayah: e.target.value })} className={field}>
              {WILAYAH.map((w) => <option key={w} value={w}>{w}</option>)}
            </select>
          </div>
          <div>
            <label className={lbl}>Predikat Akreditasi</label>
            <select value={formData.akreditasi} onChange={(e) => setFormData({ ...formData, akreditasi: e.target.value as SekolahItem['akreditasi'] })} className={field}>
              <option value="A">Akreditasi A (Unggul)</option>
              <option value="B">Akreditasi B (Baik)</option>
              <option value="C">Akreditasi C (Cukup)</option>
              <option value="Belum Terakreditasi">Belum Terakreditasi</option>
            </select>
          </div>
          <div>
            <label className={lbl}>Jumlah Siswa</label>
            <input type="number" value={formData.jumlah_siswa || ''} onChange={(e) => setFormData({ ...formData, jumlah_siswa: Number(e.target.value) })} placeholder="0" className={field} />
          </div>
          <div>
            <label className={lbl}>Jumlah Guru / Pendidik</label>
            <input type="number" value={formData.jumlah_guru || ''} onChange={(e) => setFormData({ ...formData, jumlah_guru: Number(e.target.value) })} placeholder="0" className={field} />
          </div>
        </div>
      </Modal>

      {/* Modal Hapus */}
      <Modal isOpen={isDeleteModalOpen} onClose={() => setIsDeleteModalOpen(false)} title="Konfirmasi Hapus Sekolah" confirmVariant="danger" confirmText="Hapus Sekarang" isLoading={isSubmitting} onConfirm={handleDeleteConfirm}>
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus data sekolah <strong className="text-[#141414]">{selectedItem?.nama_sekolah}</strong>? Tindakan ini tidak dapat dibatalkan.
        </p>
      </Modal>

      {/* Modal Detail */}
      <Modal isOpen={isDetailModalOpen} onClose={() => setIsDetailModalOpen(false)} title="Rincian Satuan Pendidikan" cancelText="Tutup">
        {selectedItem && (
          <div className="space-y-3">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.nama_sekolah}</h4>
              <p className="text-xs text-neutral-500">{selectedItem.jenjang} ({selectedItem.status}) · {selectedItem.wilayah}</p>
            </div>
            <div className="grid grid-cols-2 gap-2 text-xs">
              {[
                ['Total Peserta Didik', `${selectedItem.jumlah_siswa.toLocaleString('id-ID')} Siswa`],
                ['Total Tenaga Pendidik', `${selectedItem.jumlah_guru} Guru`],
                ['Rasio Siswa per Guru', `1 : ${Math.round(selectedItem.jumlah_siswa / (selectedItem.jumlah_guru || 1))}`],
                ['Status Akreditasi', `Peringkat ${selectedItem.akreditasi}`],
              ].map(([k, v]) => (
                <div key={k} className="rounded-lg border border-[#e8e6e1] bg-white p-3">
                  <span className="mb-1 block text-neutral-400">{k}</span>
                  <span className="pd-m text-sm font-semibold">{v}</span>
                </div>
              ))}
            </div>
          </div>
        )}
      </Modal>
    </div>
  );
}