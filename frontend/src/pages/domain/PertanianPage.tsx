import { useState, useMemo, useEffect, useCallback, useRef, type ReactNode } from 'react';
import {
  Plus, Search, RefreshCw, ArrowUp, MoreHorizontal, Info, Sparkles, ArrowRight,
  Eye, Pencil, Trash2, Check, CalendarDays, FileText, ChevronDown,
} from 'lucide-react';
import Modal from '../../components/ui/Modal';
import { pertanianService } from '../../services/pertanianService';
import type { PertanianItem } from '../../services/types';
import { useRBAC } from '../../utils/rbac';
import { CardSkeleton } from '../../components/ui/LoadingSkeleton';
import ErrorState from '../../components/ui/ErrorState';
import { formatNullableNumber } from '../../utils/formatters';

export type { PertanianItem };

const WILAYAH = ['Kab. Aceh Tengah', 'Kab. Bener Meriah', 'Kab. Aceh Besar', 'Kab. Pidie', 'Kab. Pidie Jaya', 'Kab. Aceh Utara', 'Kab. Aceh Tamiang', 'Kab. Nagan Raya', 'Kab. Aceh Barat', 'Kab. Aceh Jaya', 'Kab. Aceh Tenggara'];
const LAHAN: PertanianItem['jenis_lahan'][] = ['Sawah Irigasi', 'Perkebunan Rakyat', 'Tegal / Ladang', 'Hortikultura'];
const ROWS = 20;
const PAGE_SIZE = 5;
const short = (w: string) => w.replace(/^(Kota|Kab\.)\s/, '');
const fmt = (n: number) => n.toLocaleString('id-ID');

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

function useCountUp(target: number, decimals = 0, ms = 1000) {
  const [v, setV] = useState(0);
  useEffect(() => {
    let raf = 0;
    const s = performance.now();
    const k = Math.pow(10, decimals);
    const tick = (t: number) => {
      const p = Math.min((t - s) / ms, 1);
      setV(Math.round(target * k * (1 - Math.pow(1 - p, 3))) / k);
      if (p < 1) raf = requestAnimationFrame(tick);
    };
    raf = requestAnimationFrame(tick);
    return () => cancelAnimationFrame(raf);
  }, [target, decimals, ms]);
  return v;
}

const niceMax = (n: number) => {
  if (n <= 0) return 10;
  const p = Math.pow(10, Math.floor(Math.log10(n)));
  return Math.ceil(n / p / 2) * 2 * p;
};
const compact = (n: number) => (n >= 1000 ? `${+(n / 1000).toFixed(1)}k` : String(Math.round(n)));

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

function Kpi({ label, value, unit, foot, delay, decimals = 0 }: { label: string; value: number; unit?: string; foot: string; delay: number; decimals?: number }) {
  const n = useCountUp(value, decimals);
  return (
    <div className="pd-up rounded-2xl border border-[#e8e6e1] bg-[#f4f3f0] p-1" style={{ animationDelay: `${delay}ms` }}>
      <div className="rounded-xl border border-[#e8e6e1] bg-white px-4 pb-3 pt-3.5">
        <p className="pd-m text-[11px] uppercase tracking-wider text-neutral-500">{label}</p>
        <div className="mt-2 flex items-end justify-between">
          <div className="flex items-baseline gap-2">
            <span className="pd-m text-[26px] font-semibold leading-none tracking-tight">
              {decimals ? n.toLocaleString('id-ID', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) : formatNullableNumber(n)}
            </span>
            {unit && <span className="text-xs text-neutral-500">{unit}</span>}
          </div>
          <div className="flex h-8 items-end gap-[3px]">
            {SPARK.map((h, i) => (
              <span key={i} className="pd-grow w-[2px] rounded-full" style={{ height: `${h}%`, background: i === 4 ? '#141414' : '#cfcdc8', animationDelay: `${delay + 250 + i * 40}ms` }} />
            ))}
          </div>
        </div>
      </div>
      <div className="flex items-center justify-between px-3 py-2">
        <span className="grid h-3.5 w-3.5 place-items-center rounded-full bg-neutral-300 text-white"><ArrowUp className="h-2.5 w-2.5" /></span>
        <b className="pd-m text-xs font-medium text-emerald-700">{foot}</b>
      </div>
    </div>
  );
}

/* Grafik piksel: kolom = tipologi lahan per wilayah, gelap = produktivitas di atas rata-rata */
function PixelChart({ items, metric, avg }: { items: PertanianItem[]; metric: 'luas_ha' | 'produksi_ton'; avg: number }) {
  const [hover, setHover] = useState<number | null>(null);
  const cols = useMemo(() => {
    const out: { w: string; j: string; hi: number; lo: number }[] = [];
    WILAYAH.forEach((w) =>
      LAHAN.forEach((j) => {
        const f = items.filter((s) => s.wilayah === w && s.jenis_lahan === j);
        out.push({
          w, j,
          hi: f.filter((s) => s.produktivitas >= avg).reduce((a, s) => a + s[metric], 0),
          lo: f.filter((s) => s.produktivitas < avg).reduce((a, s) => a + s[metric], 0),
        });
      }),
    );
    return out;
  }, [items, metric, avg]);

  const max = niceMax(Math.max(...cols.map((c) => c.hi + c.lo), 0));
  const unit = max / ROWS;
  const ticks = [0, 1, 2, 3, 4, 5].map((i) => (max / 5) * i);
  const activeGroup = hover === null ? -1 : Math.floor(hover / LAHAN.length);
  const h = hover !== null ? cols[hover] : null;
  const u = metric === 'luas_ha' ? 'Ha' : 'Ton';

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
                      style={{ background: r < hi ? '#141414' : filled ? '#d6d4cf' : '#efeeeb', animationDelay: filled ? `${300 + ci * 14 + r * 14}ms` : undefined }}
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
                <div className="rounded-lg bg-[#f4f3f0] px-2.5 py-1.5 text-xs text-neutral-500">{short(h.w)} · {h.j}</div>
                <div className="flex items-center justify-between px-2.5 pt-2 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Di bawah rata-rata</span><b className="pd-m">{compact(h.lo)}</b></div>
                <div className="flex items-center justify-between px-2.5 py-1.5 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Di atas rata-rata</span><b className="pd-m">{compact(h.hi)}</b></div>
                <div className="px-2.5 pb-1 text-[10px] text-neutral-400">Satuan: {u}</div>
              </div>
            </>
          )}
        </div>
      </div>
      <div className="mt-3 flex pl-12">
        {WILAYAH.map((w, i) => (
          <span key={w} title={w} className={`pd-m flex-1 truncate text-center text-[9px] uppercase transition-colors ${activeGroup === i ? 'font-semibold text-[#141414]' : 'text-neutral-500'}`}>{short(w)}</span>
        ))}
      </div>
    </div>
  );
}

function Badge({ lahan }: { lahan: string }) {
  const cls: Record<string, string> = { 'Sawah Irigasi': 'text-emerald-700', 'Perkebunan Rakyat': 'text-amber-600', Hortikultura: 'text-sky-700' };
  return (
    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs ${cls[lahan] ?? 'text-neutral-500'}`}>
      <span className="grid h-3 w-3 place-items-center rounded-full bg-current text-white"><Check className="h-2.5 w-2.5" /></span>
      {lahan}
    </span>
  );
}

export default function PertanianPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<PertanianItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<PertanianItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');

  const [metric, setMetric] = useState<'luas_ha' | 'produksi_ton'>('produksi_ton');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [menuId, setMenuId] = useState<string | null>(null);
  const [checked, setChecked] = useState<Set<string>>(new Set());
  const menuRef = useRef<HTMLDivElement | null>(null);

  const emptyForm = { komoditas: '', jenis_lahan: 'Sawah Irigasi' as PertanianItem['jenis_lahan'], wilayah: 'Kab. Aceh Besar', luas_ha: 0, produksi_ton: 0, musim_tanam: 'Musim Rendengan' };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await pertanianService.getAll());
    } catch (err: unknown) {
      setFetchError(err instanceof Error ? err.message : 'Gagal memuat data pertanian');
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => { loadData(); }, [loadData]);

  useEffect(() => {
    const close = (e: MouseEvent) => { if (menuRef.current && !menuRef.current.contains(e.target as Node)) setMenuId(null); };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);

  const totalLuasHa = useMemo(() => dataList.reduce((a, c) => a + c.luas_ha, 0), [dataList]);
  const totalProduksiTon = useMemo(() => dataList.reduce((a, c) => a + c.produksi_ton, 0), [dataList]);
  const avgProd = totalLuasHa ? totalProduksiTon / totalLuasHa : 0;

  const perWilayah = useMemo(
    () => WILAYAH.map((w) => {
      const f = dataList.filter((s) => s.wilayah === w);
      return { w, total: f.reduce((a, s) => a + s.produksi_ton, 0), sawah: f.filter((s) => s.jenis_lahan === 'Sawah Irigasi').reduce((a, s) => a + s.produksi_ton, 0) };
    }),
    [dataList],
  );
  const barMax = Math.max(...perWilayah.map((p) => p.total), 1);
  const top = [...perWilayah].sort((a, b) => b.total - a.total)[0];
  const topKomoditas = [...dataList].sort((a, b) => b.produksi_ton - a.produksi_ton)[0];

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q ? dataList.filter((s) => `${s.komoditas} ${s.jenis_lahan} ${s.wilayah}`.toLowerCase().includes(q)) : dataList;
  }, [dataList, query]);
  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => { setPage(1); }, [query]);

  const exportCsv = () => {
    const head = ['Komoditas', 'Tipologi Lahan', 'Wilayah', 'Luas (Ha)', 'Produksi (Ton)', 'Produktivitas (Ton/Ha)', 'Musim'];
    const body = dataList.map((s) => [s.komoditas, s.jenis_lahan, s.wilayah, s.luas_ha, s.produksi_ton, s.produktivitas, s.musim_tanam]
      .map((v) => `"${String(v).replace(/"/g, '""')}"`).join(','));
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv' }));
    const a = document.createElement('a');
    a.href = url; a.download = 'data-pertanian.csv'; a.click();
    URL.revokeObjectURL(url);
  };

  const handleOpenCreate = () => {
    setModalMode('create');
    setFormData({ ...emptyForm, luas_ha: 1500, produksi_ton: 7500 });
    setIsFormModalOpen(true);
  };

  const handleOpenEdit = (item: PertanianItem) => {
    setModalMode('edit');
    setSelectedItem(item);
    setFormData({ komoditas: item.komoditas, jenis_lahan: item.jenis_lahan, wilayah: item.wilayah, luas_ha: item.luas_ha, produksi_ton: item.produksi_ton, musim_tanam: item.musim_tanam });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    if (!formData.komoditas.trim()) { alert('Nama komoditas wajib diisi!'); return; }
    const luas = Number(formData.luas_ha) || 1;
    const produksi = Number(formData.produksi_ton) || 0;
    const payload = {
      komoditas: formData.komoditas, jenis_lahan: formData.jenis_lahan, wilayah: formData.wilayah,
      luas_ha: luas, produksi_ton: produksi, produktivitas: Number((produksi / luas).toFixed(2)), musim_tanam: formData.musim_tanam,
    };
    setIsSubmitting(true);
    try {
      if (modalMode === 'create') {
        const created = await pertanianService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await pertanianService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      alert(err instanceof Error ? err.message : 'Gagal menyimpan data pertanian');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    try {
      await pertanianService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      alert(err instanceof Error ? err.message : 'Gagal menghapus data pertanian');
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

      <div className="pd-up flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <h1 className="text-[26px] font-medium tracking-tight">Data Pertanian & Perkebunan</h1>
        <div className="flex items-center gap-2">
          <button type="button" onClick={loadData} disabled={isLoading} className="grid h-9 w-9 place-items-center rounded-lg border border-[#e3e1dc] bg-white text-neutral-600 transition-colors hover:bg-[#f4f3f0]" aria-label="Perbarui data">
            <RefreshCw className={`h-4 w-4 ${isLoading ? 'animate-spin' : ''}`} />
          </button>
          <div className="flex h-9 items-center overflow-hidden rounded-lg border border-[#e3e1dc] bg-white text-sm">
            <span className="flex h-full items-center gap-2 border-r border-[#e3e1dc] bg-[#f8f7f5] px-3 text-neutral-600">Tahunan <ChevronDown className="h-3.5 w-3.5" /></span>
            <span className="flex items-center gap-2 px-3 text-neutral-700"><CalendarDays className="h-3.5 w-3.5 text-neutral-500" />{today}</span>
          </div>
          <button type="button" onClick={exportCsv} className="flex h-9 items-center gap-2 rounded-lg border border-black bg-gradient-to-b from-[#3a3a3a] to-[#141414] px-4 text-sm font-medium text-white shadow-[inset_0_1px_0_rgba(255,255,255,.18)] transition-transform active:scale-95">
            <FileText className="h-4 w-4" /> Export CSV
          </button>
        </div>
      </div>

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"><CardSkeleton count={4} /></div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Luas Lahan" value={totalLuasHa} unit="Ha" foot={`${new Set(dataList.map((d) => d.wilayah)).size} wilayah`} />
          <Kpi delay={120} label="Total Produksi" value={totalProduksiTon} unit="Ton" foot={`${fmt(Math.round(totalProduksiTon / (dataList.length || 1)))} / komoditas`} />
          <Kpi delay={180} label="Komoditas Terdata" value={dataList.length} unit="Komoditas" foot={`${new Set(dataList.map((d) => d.jenis_lahan)).size} tipologi`} />
          <Kpi delay={240} label="Produktivitas Rata-rata" value={avgProd} decimals={2} unit="Ton/Ha" foot={topKomoditas ? `Teratas: ${topKomoditas.komoditas.slice(0, 14)}` : 'Belum ada data'} />
        </div>
      )}

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-[1.75fr_1fr]">
        <Panel title="Sebaran Lahan per Wilayah" delay={300}>
          <div className="p-4">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-baseline gap-3">
                <span className="text-xs text-neutral-500">Total {metric === 'luas_ha' ? 'Luas' : 'Produksi'} :</span>
                <span className="pd-m text-2xl font-semibold tracking-tight">{formatNullableNumber(metric === 'luas_ha' ? totalLuasHa : totalProduksiTon)}</span>
                <span className="text-xs text-neutral-500">{metric === 'luas_ha' ? 'Ha' : 'Ton'}</span>
              </div>
              <div className="pd-m flex items-center gap-4 text-[10px] uppercase text-neutral-500">
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Produktivitas rendah</span>
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Tinggi</span>
              </div>
              <div className="relative grid grid-cols-2 rounded-full bg-[#f1f0ed] p-1 text-xs">
                <span className="absolute inset-y-1 left-1 w-[calc(50%-4px)] rounded-full bg-white shadow-sm transition-transform duration-300 ease-out" style={{ transform: metric === 'luas_ha' ? 'none' : 'translateX(100%)' }} />
                {(['luas_ha', 'produksi_ton'] as const).map((m) => (
                  <button key={m} type="button" onClick={() => setMetric(m)} className={`relative z-10 px-4 py-1 transition-colors ${metric === m ? 'font-medium text-[#141414]' : 'text-neutral-500'}`}>
                    {m === 'luas_ha' ? 'Luas' : 'Produksi'}
                  </button>
                ))}
              </div>
            </div>
            <PixelChart items={dataList} metric={metric} avg={avgProd} />
          </div>
        </Panel>

        <Panel title="Produksi per Wilayah" delay={360}>
          <div className="p-4">
            <p className="text-xs text-neutral-500">Total produksi terdata</p>
            <p className="pd-m mt-1 text-2xl font-semibold tracking-tight">{formatNullableNumber(totalProduksiTon)} <span className="text-xs font-normal text-neutral-500">Ton</span></p>
            <button type="button" className="mt-3 flex w-full items-center gap-2.5 rounded-lg bg-[#f4f3f0] px-3 py-2 text-left text-xs text-neutral-700 transition-colors hover:bg-[#ecebe7]">
              <span className="grid h-6 w-6 place-items-center rounded-md bg-white text-neutral-500"><Sparkles className="h-3 w-3" /></span>
              <span className="flex-1 truncate">{top && top.total ? `${short(top.w)} penghasil terbesar: ${fmt(top.total)} ton` : 'Belum ada data untuk dianalisis'}</span>
              <ArrowRight className="h-3 w-3 text-neutral-400" />
            </button>
            <div className="relative mt-5 h-[190px]">
              {[0, 1, 2, 3, 4, 5].map((i) => <div key={i} className="absolute inset-x-0 border-t border-dotted border-neutral-300" style={{ bottom: `${i * 20}%` }} />)}
              <div className="absolute inset-0 flex items-end justify-between px-1">
                {perWilayah.map((p, i) => (
                  <div key={p.w} title={`${p.w}: ${fmt(p.total)} ton (sawah irigasi ${fmt(p.sawah)} ton)`} className="relative flex h-full w-3 items-end justify-center">
                    <span className="pd-grow absolute bottom-0 w-[10px] rounded-t-[3px] bg-[#e1dfda]" style={{ height: `${(p.total / barMax) * 100}%`, animationDelay: `${450 + i * 50}ms` }} />
                    <span className="pd-grow relative w-[6px] rounded-t-[3px] bg-[#141414]" style={{ height: `${(p.sawah / barMax) * 88}%`, animationDelay: `${550 + i * 50}ms` }} />
                  </div>
                ))}
              </div>
            </div>
            <div className="pd-m mt-2 flex justify-between text-[10px] text-neutral-500"><span>{short(WILAYAH[0])}</span><span>{short(WILAYAH[WILAYAH.length - 1])}</span></div>
          </div>
        </Panel>
      </div>

      <Panel
        title="Komoditas & Lahan"
        delay={420}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Cari komoditas, lahan, wilayah..." className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400" />
            </label>
            {can('create') && (
              <button type="button" onClick={handleOpenCreate} className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]">
                <Plus className="h-3.5 w-3.5" /> Tambah Lahan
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
              <th className="px-2 py-2.5 font-normal">Komoditas</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Wilayah</th>
              <th className="px-2 py-2.5 font-normal">Tipologi</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Luas</th>
              <th className="hidden px-2 py-2.5 font-normal sm:table-cell">Panen</th>
              <th className="hidden px-2 py-2.5 font-normal xl:table-cell">Ton/Ha</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Memuat data…</td></tr>}
            {!isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Tidak ada komoditas yang cocok dengan pencarian.</td></tr>}
            {rows.map((s, i) => {
              const id = String(s.id);
              return (
                <tr key={id} className="pd-up border-b border-[#efeeeb] transition-colors last:border-0 hover:bg-[#faf9f7]" style={{ animationDelay: `${i * 50}ms` }}>
                  <td className="px-4 py-3"><input type="checkbox" checked={checked.has(id)} onChange={() => toggleCheck(id)} className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]" /></td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">{s.komoditas}<span className="block text-[11px] font-normal text-neutral-400">Panen: {s.musim_tanam}</span></td>
                  <td className="hidden px-2 py-3 text-neutral-600 md:table-cell">{s.wilayah}</td>
                  <td className="px-2 py-3"><Badge lahan={s.jenis_lahan} /></td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium lg:table-cell">{fmt(s.luas_ha)} Ha</td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium sm:table-cell">{fmt(s.produksi_ton)} Ton</td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium xl:table-cell">{s.produktivitas.toFixed(2)}</td>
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
          <span>{filtered.length} komoditas · halaman {page} dari {pages}</span>
          <div className="flex gap-1.5">
            <button type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="rounded-md border border-[#e3e1dc] bg-white px-2.5 py-1 disabled:opacity-40">Sebelumnya</button>
            <button type="button" disabled={page >= pages} onClick={() => setPage((p) => p + 1)} className="rounded-md border border-[#e3e1dc] bg-white px-2.5 py-1 disabled:opacity-40">Berikutnya</button>
          </div>
        </div>
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah Data Pertanian' : 'Edit Data Pertanian'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan Lahan' : 'Perbarui Lahan'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label className={lbl}>Nama Komoditas</label>
            <input type="text" value={formData.komoditas} onChange={(e) => setFormData({ ...formData, komoditas: e.target.value })} placeholder="Contoh: Kopi Arabika Gayo" className={field} required />
          </div>
          <div>
            <label className={lbl}>Tipologi Lahan</label>
            <select value={formData.jenis_lahan} onChange={(e) => setFormData({ ...formData, jenis_lahan: e.target.value as PertanianItem['jenis_lahan'] })} className={field}>
              <option value="Sawah Irigasi">Lahan Sawah Irigasi</option>
              <option value="Perkebunan Rakyat">Perkebunan Rakyat</option>
              <option value="Tegal / Ladang">Tegal / Ladang Kering</option>
              <option value="Hortikultura">Lahan Hortikultura</option>
            </select>
          </div>
          <div>
            <label className={lbl}>Kabupaten / Kota Sentra</label>
            <select value={formData.wilayah} onChange={(e) => setFormData({ ...formData, wilayah: e.target.value })} className={field}>
              {WILAYAH.map((w) => <option key={w} value={w}>{w}</option>)}
            </select>
          </div>
          <div>
            <label className={lbl}>Musim Tanam / Panen</label>
            <input type="text" value={formData.musim_tanam} onChange={(e) => setFormData({ ...formData, musim_tanam: e.target.value })} placeholder="Contoh: September - Januari" className={field} />
          </div>
          <div>
            <label className={lbl}>Luas Lahan (Hektar)</label>
            <input type="number" value={formData.luas_ha || ''} onChange={(e) => setFormData({ ...formData, luas_ha: Number(e.target.value) })} placeholder="0" className={field} />
          </div>
          <div>
            <label className={lbl}>Estimasi Produksi (Ton)</label>
            <input type="number" value={formData.produksi_ton || ''} onChange={(e) => setFormData({ ...formData, produksi_ton: Number(e.target.value) })} placeholder="0" className={field} />
          </div>
        </div>
      </Modal>

      <Modal isOpen={isDeleteModalOpen} onClose={() => setIsDeleteModalOpen(false)} title="Konfirmasi Hapus Lahan" confirmVariant="danger" confirmText="Hapus Sekarang" isLoading={isSubmitting} onConfirm={handleDeleteConfirm}>
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus data lahan komoditas <strong className="text-[#141414]">{selectedItem?.komoditas}</strong> di {selectedItem?.wilayah}? Tindakan ini tidak dapat dibatalkan.
        </p>
      </Modal>

      <Modal isOpen={isDetailModalOpen} onClose={() => setIsDetailModalOpen(false)} title="Rincian Komoditas & Lahan" cancelText="Tutup">
        {selectedItem && (
          <div className="space-y-3">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.komoditas}</h4>
              <p className="text-xs text-neutral-500">{selectedItem.jenis_lahan} · {selectedItem.wilayah}</p>
            </div>
            <div className="grid grid-cols-2 gap-2 text-xs">
              {[
                ['Luas Lahan Terdata', `${fmt(selectedItem.luas_ha)} Hektar`],
                ['Total Produksi Panen', `${fmt(selectedItem.produksi_ton)} Ton`],
                ['Tingkat Produktivitas', `${selectedItem.produktivitas.toFixed(2)} Ton / Ha`],
                ['Periode Musim Panen', selectedItem.musim_tanam],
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