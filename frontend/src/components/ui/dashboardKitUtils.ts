import { useState, useEffect } from 'react';

export const FIELD =
  'w-full rounded-lg border border-[#e3e1dc] bg-[#f8f7f5] p-2.5 text-sm outline-none focus:border-neutral-800 focus:bg-white';
export const LABEL = 'mb-1 block text-xs font-medium text-neutral-600';

export const fmt = (n: number) => n.toLocaleString('id-ID');
export const short = (w: string) => w.replace(/^(Kota|Kab\.)\s/, '');
export const compact = (n: number) => (n >= 1000 ? `${+(n / 1000).toFixed(1)}k` : String(Math.round(n)));
export const niceMax = (n: number) => {
  if (n <= 0) return 10;
  const p = Math.pow(10, Math.floor(Math.log10(n)));
  return Math.ceil(n / p / 2) * 2 * p;
};

/**
 * Neutralize spreadsheet formula prefixes (`=`, `+`, `-`, `@`, tab, CR) on CSV export.
 */
export function sanitizeCsvCell(value: unknown): string {
  const raw = String(value ?? '');
  const trimmed = raw.replace(/\r?\n/g, ' ');
  const safe = /^[=+\-@\t\r]/.test(trimmed) ? `'${trimmed}` : trimmed;
  return `"${safe.replace(/"/g, '""')}"`;
}

export function useCountUp(target: number, decimals = 0, ms = 1000) {
  const [v, setV] = useState(0);

  useEffect(() => {
    if (typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
      setV(target);
      return;
    }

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
