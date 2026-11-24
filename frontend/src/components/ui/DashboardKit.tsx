import { useState, useEffect, useRef, type ReactNode } from 'react';
import { RefreshCw, ArrowUp, MoreHorizontal, Info, Eye, Pencil, Trash2, CalendarDays, FileText, ChevronDown } from 'lucide-react';
import { formatNullableNumber } from '../../utils/formatters';

export const FIELD = 'w-full rounded-lg border border-[#e3e1dc] bg-[#f8f7f5] p-2.5 text-sm outline-none focus:border-neutral-800 focus:bg-white';
export const LABEL = 'mb-1 block text-xs font-medium text-neutral-600';
export const fmt = (n: number) => n.toLocaleString('id-ID');
export const short = (w: string) => w.replace(/^(Kota|Kab\.)\s/, '');
export const compact = (n: number) => (n >= 1000 ? `${+(n / 1000).toFixed(1)}k` : String(Math.round(n)));
export const niceMax = (n: number) => {
  if (n <= 0) return 10;
  const p = Math.pow(10, Math.floor(Math.log10(n)));
  return Math.ceil(n / p / 2) * 2 * p;
};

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
export const DashboardStyles = () => <style>{CSS}</style>;

export function useCountUp(target: number, decimals = 0, ms = 1000) {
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

export function PageHeader({ title, onRefresh, isLoading, onExport, period = 'Harian' }: { title: string; onRefresh: () => void; isLoading: boolean; onExport: () => void; period?: string }) {
  const today = new Date().toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
  return (
    <div className="pd-up flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <h1 className="text-[26px] font-medium tracking-tight">{title}</h1>
      <div className="flex items-center gap-2">
        <button type="button" onClick={onRefresh} disabled={isLoading} className="grid h-9 w-9 place-items-center rounded-lg border border-[#e3e1dc] bg-white text-neutral-600 transition-colors hover:bg-[#f4f3f0]" aria-label="Perbarui data">
          <RefreshCw className={`h-4 w-4 ${isLoading ? 'animate-spin' : ''}`} />
        </button>
        <div className="flex h-9 items-center overflow-hidden rounded-lg border border-[#e3e1dc] bg-white text-sm">
          <span className="flex h-full items-center gap-2 border-r border-[#e3e1dc] bg-[#f8f7f5] px-3 text-neutral-600">{period} <ChevronDown className="h-3.5 w-3.5" /></span>
          <span className="flex items-center gap-2 px-3 text-neutral-700"><CalendarDays className="h-3.5 w-3.5 text-neutral-500" />{today}</span>
        </div>
        <button type="button" onClick={onExport} className="flex h-9 items-center gap-2 rounded-lg border border-black bg-gradient-to-b from-[#3a3a3a] to-[#141414] px-4 text-sm font-medium text-white shadow-[inset_0_1px_0_rgba(255,255,255,.18)] transition-transform active:scale-95">
          <FileText className="h-4 w-4" /> Export CSV
        </button>
      </div>
    </div>
  );
}

export function Panel({ title, right, delay = 0, className = '', children }: { title: string; right?: ReactNode; delay?: number; className?: string; children: ReactNode }) {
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

export function Kpi({ label, value, unit, foot, delay, decimals = 0, tone = 'good', text }: { label: string; value: number; unit?: string; foot: string; delay: number; decimals?: number; tone?: 'good' | 'warn'; text?: string }) {
  const n = useCountUp(value, decimals);
  return (
    <div className="pd-up rounded-2xl border border-[#e8e6e1] bg-[#f4f3f0] p-1" style={{ animationDelay: `${delay}ms` }}>
      <div className="rounded-xl border border-[#e8e6e1] bg-white px-4 pb-3 pt-3.5">
        <p className="pd-m text-[11px] uppercase tracking-wider text-neutral-500">{label}</p>
        <div className="mt-2 flex items-end justify-between">
          <div className="flex items-baseline gap-2">
            <span className={`pd-m font-semibold leading-none tracking-tight ${text ? 'text-xl' : 'text-[26px]'}`}>
              {text ?? (decimals ? n.toLocaleString('id-ID', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) : formatNullableNumber(n))}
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
        <b className={`pd-m text-xs font-medium ${tone === 'warn' ? 'text-amber-600' : 'text-emerald-700'}`}>{foot}</b>
      </div>
    </div>
  );
}

export function RowActions({ onView, onEdit, onDelete }: { onView: () => void; onEdit?: () => void; onDelete?: () => void }) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, [open]);
  const run = (fn: () => void) => () => { setOpen(false); fn(); };
  return (
    <div className="relative inline-block" ref={ref}>
      <button type="button" onClick={() => setOpen((o) => !o)} className="grid h-7 w-7 place-items-center rounded-md border border-[#e3e1dc] bg-white text-neutral-600 transition-colors hover:bg-[#f4f3f0]" aria-label="Aksi">
        <MoreHorizontal className="h-3.5 w-3.5" />
      </button>
      {open && (
        <div className="pd-menu absolute right-0 top-8 z-20 w-36 rounded-xl border border-[#e8e6e1] bg-white p-1 text-left text-xs shadow-lg">
          <button type="button" onClick={run(onView)} className="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 hover:bg-[#f4f3f0]"><Eye className="h-3.5 w-3.5" />Lihat rincian</button>
          {onEdit && <button type="button" onClick={run(onEdit)} className="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 hover:bg-[#f4f3f0]"><Pencil className="h-3.5 w-3.5" />Edit</button>}
          {onDelete && <button type="button" onClick={run(onDelete)} className="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-red-600 hover:bg-red-50"><Trash2 className="h-3.5 w-3.5" />Hapus</button>}
        </div>
      )}
    </div>
  );
}

export function Pager({ page, pages, total, noun, onChange }: { page: number; pages: number; total: number; noun: string; onChange: (p: number) => void }) {
  return (
    <div className="flex items-center justify-between border-t border-[#e8e6e1] px-4 py-2.5 text-xs text-neutral-500">
      <span>{total} {noun} · halaman {page} dari {pages}</span>
      <div className="flex gap-1.5">
        <button type="button" disabled={page <= 1} onClick={() => onChange(page - 1)} className="rounded-md border border-[#e3e1dc] bg-white px-2.5 py-1 disabled:opacity-40">Sebelumnya</button>
        <button type="button" disabled={page >= pages} onClick={() => onChange(page + 1)} className="rounded-md border border-[#e3e1dc] bg-white px-2.5 py-1 disabled:opacity-40">Berikutnya</button>
      </div>
    </div>
  );
}