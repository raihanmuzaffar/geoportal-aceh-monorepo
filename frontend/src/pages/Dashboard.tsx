import { useEffect, useMemo, useRef, useState, type CSSProperties, type PointerEvent } from 'react';
import { Link } from 'react-router-dom';
import {
  ArrowUpRight,
  CalendarDays,
  ChevronsUpDown,
  Download,
  Info,
  MapPin,
  RefreshCw,
  Search,
} from 'lucide-react';
import { useDashboardStore, type DashboardStats } from '../store/dashboardStore';
import { useRBAC } from '../utils/rbac';
import { formatNullableNumber, sanitizeErrorMessage } from '../utils/formatters';
import AdminMlMonitoringSection from '../components/dashboard/AdminMlMonitoringSection';
import LatestPublishedMl from '../components/analytics/LatestPublishedMl';

type Region = DashboardStats['distribusiWilayah'][number];

const unavailable = 'Belum tersedia';
const COLS = 36;
const ROWS = 22;
const GROUP_OPTIONS = [6, 9, 12] as const;
const compact = new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 });

const shortName = (name: string) => name.replace(/^(Kabupaten|Kab\.?)\s+/i, '').replace(/^Kota\s+/i, '');

function niceMax(max: number) {
  if (max <= 0) return 1;
  const step = 10 ** Math.floor(Math.log10(max)) / 2;
  return Math.ceil(max / step) * step;
}

function useCountUp(value: number | null | undefined) {
  const [display, setDisplay] = useState<number | null>(value ?? null);
  const frameRef = useRef<number | null>(null);

  useEffect(() => {
    if (typeof value !== 'number' || !Number.isFinite(value)) {
      setDisplay(null);
      return;
    }
    if (typeof window === 'undefined' || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      setDisplay(value);
      return;
    }

    const start = performance.now();
    setDisplay(0);
    const tick = (now: number) => {
      const progress = Math.min((now - start) / 760, 1);
      setDisplay(Math.round(value * (1 - Math.pow(1 - progress, 3))));
      if (progress < 1) frameRef.current = requestAnimationFrame(tick);
    };
    frameRef.current = requestAnimationFrame(tick);
    return () => {
      if (frameRef.current !== null) cancelAnimationFrame(frameRef.current);
    };
  }, [value]);

  return display;
}

function StatValue({ value }: { value: number | null | undefined }) {
  const formatted = formatNullableNumber(useCountUp(value), 'id-ID', unavailable);
  return <p className={`db-value${formatted === unavailable ? ' is-empty' : ''}`}>{formatted}</p>;
}

function exportCsv(rows: Region[]) {
  const esc = (text: string) => `"${(/^[=+\-@]/.test(text) ? `'${text}` : text).replace(/"/g, '""')}"`;
  const body = rows.map((row) => `${esc(row.wilayah)},${row.penduduk}`).join('\n');
  const blob = new Blob([`\uFEFFWilayah,Penduduk\n${body}`], { type: 'text/csv;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `sebaran-penduduk-${new Date().toISOString().slice(0, 10)}.csv`;
  link.click();
  URL.revokeObjectURL(url);
}

function PanelTitle({ children, info }: { children: string; info: string }) {
  return (
    <h2 className="db-panel-title">
      {children}
      <span className="db-info" title={info} aria-label={info} role="img"><Info aria-hidden="true" /></span>
    </h2>
  );
}

/* ---------- kartu statistik ---------- */
type Card = { label: string; unit: string; value: number | null | undefined; to: string; spark?: number[] };

function StatCards({ stats }: { stats: DashboardStats | null }) {
  const cards: Card[] = [
    {
      label: 'Penduduk terdata',
      unit: 'jiwa',
      value: stats?.totalPenduduk,
      to: '/kependudukan',
      spark: stats?.distribusiWilayah.slice(0, 14).map((row) => row.penduduk),
    },
    { label: 'Fasilitas kesehatan', unit: 'faskes', value: stats?.totalKesehatan, to: '/kesehatan' },
    { label: 'Sekolah terdaftar', unit: 'sekolah', value: stats?.totalPendidikan, to: '/pendidikan' },
    {
      label: 'Wilayah terdata',
      unit: 'wilayah',
      value: stats ? stats.distribusiWilayah.length : null,
      to: '/kependudukan',
    },
  ];

  return (
    <section className="db-stats" aria-label="Ringkasan statistik">
      {cards.map((card, index) => {
        const series = card.spark && card.spark.length > 0 ? card.spark : null;
        const peak = series ? Math.max(...series, 1) : 1;
        const hasValue = typeof card.value === 'number';
        return (
          <article key={card.label} className="db-card app-enter" style={{ '--stagger': index + 1 } as CSSProperties}>
            <div className="db-card-main">
              <p className="db-label">{card.label}</p>
              <div className="db-stat-row">
                <div className="db-stat-value">
                  <StatValue value={card.value} />
                  {hasValue ? <span className="db-unit">{card.unit}</span> : null}
                </div>
                <span className="db-spark" aria-hidden="true">
                  {(series ?? Array.from({ length: 14 }, () => 0)).map((point, i) => (
                    <i
                      key={i}
                      data-peak={series && point === peak ? '' : undefined}
                      style={{ height: `${series ? Math.max((point / peak) * 100, 8) : 12}%`, '--i': i } as CSSProperties}
                    />
                  ))}
                </span>
              </div>
            </div>
            <Link to={card.to} className="db-foot" aria-label={`Lihat detail ${card.label.toLowerCase()}`}>
              <span className="db-foot-icon" aria-hidden="true"><ArrowUpRight /></span>
              <span>Lihat detail</span>
            </Link>
          </article>
        );
      })}
    </section>
  );
}

/* ---------- grafik piksel (kiri) ---------- */
function PixelChart({ rows, groups }: { rows: Region[]; groups: number }) {
  const [hover, setHover] = useState<number | null>(null);
  const plotRef = useRef<HTMLDivElement>(null);

  const data = useMemo(() => rows.slice(0, groups), [rows, groups]);
  const max = useMemo(() => niceMax(Math.max(0, ...data.map((row) => row.penduduk))), [data]);
  const perGroup = COLS / groups;
  const barCols = perGroup - 1;
  const heights = useMemo(
    () => data.map((row) => (row.penduduk > 0 ? Math.max(1, Math.round((row.penduduk / max) * ROWS)) : 0)),
    [data, max],
  );

  const cells = useMemo(() => {
    const out = [];
    for (let r = 0; r < ROWS; r += 1) {
      const fromBottom = ROWS - 1 - r;
      for (let c = 0; c < COLS; c += 1) {
        const group = Math.floor(c / perGroup);
        const on = c % perGroup < barCols && fromBottom < (heights[group] ?? 0);
        out.push(
          <span
            key={`${r}-${c}`}
            className="db-cell"
            data-on={on ? '' : undefined}
            style={on ? ({ '--d': `${fromBottom * 14 + group * 28}ms` } as CSSProperties) : undefined}
          />,
        );
      }
    }
    return out;
  }, [heights, perGroup, barCols]);

  const handleMove = (event: PointerEvent<HTMLDivElement>) => {
    const box = plotRef.current?.getBoundingClientRect();
    if (!box || data.length === 0) return;
    const index = Math.min(groups - 1, Math.max(0, Math.floor(((event.clientX - box.left) / box.width) * groups)));
    setHover(index < data.length ? index : null);
  };

  const ticks = [1, 0.75, 0.5, 0.25, 0].map((ratio) => compact.format(max * ratio));
  const active = hover !== null ? data[hover] : null;
  const left = hover !== null ? `${((hover + 0.5) / groups) * 100}%` : '0%';

  return (
    <div className="db-pixel">
      <div className="db-yaxis" aria-hidden="true">
        {ticks.map((tick, index) => <span key={index}>{tick}</span>)}
      </div>

      <div
        ref={plotRef}
        className="db-plot"
        role="img"
        aria-label={data.length ? `Grafik piksel jumlah penduduk untuk ${data.length} wilayah teratas.` : 'Grafik belum tersedia.'}
        onPointerMove={handleMove}
        onPointerLeave={() => setHover(null)}
      >
        <div className="db-cells">{cells}</div>
        {data.length === 0 ? <p className="db-plot-empty">Agregasi wilayah belum tersedia dari layanan statistik.</p> : null}
        {active && hover !== null ? (
          <>
            <span className="db-guide" style={{ left }} />
            <span className="db-dot" style={{ left, bottom: `${(heights[hover] / ROWS) * 100}%` }} />
            <div className="db-tip" data-side={(hover + 0.5) / groups > 0.6 ? 'left' : 'right'} style={{ left }}>
              <p className="db-tip-head">{shortName(active.wilayah)}</p>
              <p className="db-tip-row">
                <span><i />Penduduk</span>
                <strong>{compact.format(active.penduduk)}</strong>
              </p>
            </div>
          </>
        ) : null}
      </div>

      <div className="db-xlabels" style={{ gridTemplateColumns: `repeat(${groups}, minmax(0, 1fr))` }} aria-hidden="true">
        {Array.from({ length: groups }, (_, index) => (
          <span key={index} data-active={hover === index ? '' : undefined}>
            {data[index] ? shortName(data[index].wilayah) : ''}
          </span>
        ))}
      </div>
    </div>
  );
}

function TrendPanel({ rows }: { rows: Region[] }) {
  const [groups, setGroups] = useState<(typeof GROUP_OPTIONS)[number]>(12);
  const shown = rows.slice(0, groups).reduce((sum, row) => sum + row.penduduk, 0);

  return (
    <section className="db-panel app-enter" aria-labelledby="db-tren" style={{ '--stagger': 5 } as CSSProperties}>
      <div className="db-panel-head">
        <PanelTitle info="Jumlah penduduk per kabupaten atau kota, urut dari terbanyak.">Sebaran penduduk</PanelTitle>
      </div>
      <div className="db-panel-body">
        <div className="db-toolbar">
          <p className="db-total" id="db-tren">
            <span>Total wilayah teratas :</span>
            <strong>{rows.length ? formatNullableNumber(shown, 'id-ID', unavailable) : unavailable}</strong>
          </p>
          <ul className="db-legend" aria-label="Keterangan grafik">
            <li><i />Penduduk</li>
          </ul>
          <div
            className="db-seg"
            role="group"
            aria-label="Jumlah wilayah yang ditampilkan"
            style={{ '--seg': GROUP_OPTIONS.indexOf(groups) } as CSSProperties}
          >
            {GROUP_OPTIONS.map((option) => (
              <button key={option} type="button" aria-pressed={groups === option} onClick={() => setGroups(option)}>
                Top {option}
              </button>
            ))}
          </div>
        </div>
        <PixelChart rows={rows} groups={groups} />
      </div>
    </section>
  );
}

/* ---------- grafik batang (kanan) ---------- */
function RankPanel({ rows, total }: { rows: Region[]; total: number }) {
  const data = rows.slice(0, 16);
  const max = niceMax(Math.max(0, ...data.map((row) => row.penduduk)));

  return (
    <section className="db-panel app-enter" aria-labelledby="db-peringkat" style={{ '--stagger': 6 } as CSSProperties}>
      <div className="db-panel-head">
        <PanelTitle info="Enam belas wilayah dengan jumlah penduduk terbanyak.">Peringkat wilayah</PanelTitle>
      </div>
      <div className="db-panel-body">
        <div className="db-top">
          <div>
            <p className="db-sub" id="db-peringkat">Penduduk semua wilayah</p>
            <p className="db-big">{rows.length ? formatNullableNumber(total, 'id-ID', unavailable) : unavailable}</p>
          </div>
          <span className="db-chip"><MapPin aria-hidden="true" />{rows.length} wilayah</span>
        </div>

        <Link to="/kependudukan" className="db-link-row">
          <span className="db-link-lead" aria-hidden="true"><ArrowUpRight /></span>
          <span>Buka data kependudukan lengkap</span>
          <ArrowUpRight className="db-link-tail" aria-hidden="true" />
        </Link>

        <div
          className="db-bars"
          role="img"
          aria-label={data.length ? 'Grafik batang penduduk untuk wilayah teratas.' : 'Grafik batang belum tersedia.'}
        >
          {data.map((row, index) => {
            const dark = (row.penduduk / max) * 100;
            const light = Math.min(100, Math.ceil(dark / 20) * 20);
            const style = { '--i': index } as CSSProperties;
            return (
              <span className="db-bar" key={`${row.wilayah}-${index}`} title={`${row.wilayah}: ${formatNullableNumber(row.penduduk, 'id-ID', unavailable)}`}>
                <i className="lt" style={{ ...style, height: `${Math.max(light, dark)}%` }} />
                <i className="dk" style={{ ...style, height: `${Math.max(dark, 2)}%` }} />
              </span>
            );
          })}
          {data.length === 0 ? <p className="db-plot-empty">Agregasi wilayah belum tersedia.</p> : null}
        </div>

        <div className="db-range" aria-hidden="true">
          <span>{data[0] ? shortName(data[0].wilayah) : unavailable}</span>
          <i />
          <span>{data.length > 1 ? shortName(data[data.length - 1].wilayah) : unavailable}</span>
        </div>
      </div>
    </section>
  );
}

/* ---------- tabel ---------- */
type SortKey = 'wilayah' | 'penduduk';
const toneLabel = { high: 'Tinggi', mid: 'Sedang', low: 'Rendah' } as const;

function RegionTable({ rows, total, query, onQuery }: { rows: Region[]; total: number; query: string; onQuery: (value: string) => void }) {
  const [sort, setSort] = useState<{ key: SortKey; dir: 'asc' | 'desc' }>({ key: 'penduduk', dir: 'desc' });

  const decorated = useMemo(() => {
    const count = rows.length;
    return rows.map((row, index) => ({
      ...row,
      rank: index + 1,
      share: total > 0 ? (row.penduduk / total) * 100 : 0,
      tone: (index < Math.ceil(count / 3) ? 'high' : index < Math.ceil((2 * count) / 3) ? 'mid' : 'low') as keyof typeof toneLabel,
    }));
  }, [rows, total]);

  const view = useMemo(() => {
    const needle = query.trim().toLowerCase();
    const dir = sort.dir === 'asc' ? 1 : -1;
    return decorated
      .filter((row) => !needle || row.wilayah.toLowerCase().includes(needle))
      .sort((a, b) => (sort.key === 'wilayah' ? a.wilayah.localeCompare(b.wilayah, 'id') * dir : (a.penduduk - b.penduduk) * dir));
  }, [decorated, query, sort]);

  const toggle = (key: SortKey) =>
    setSort((previous) =>
      previous.key === key ? { key, dir: previous.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: key === 'wilayah' ? 'asc' : 'desc' },
    );

  const ariaSort = (key: SortKey) => (sort.key === key ? (sort.dir === 'asc' ? 'ascending' : 'descending') : 'none');

  return (
    <section className="db-panel app-enter" aria-labelledby="db-tabel" style={{ '--stagger': 7 } as CSSProperties}>
      <div className="db-panel-head">
        <PanelTitle info="Daftar wilayah dari layanan statistik kependudukan.">Daftar wilayah</PanelTitle>
        <div className="db-tools">
          <label className="db-search">
            <Search aria-hidden="true" />
            <input type="search" value={query} onChange={(event) => onQuery(event.target.value)} placeholder="Cari wilayah..." aria-label="Cari wilayah" />
          </label>
          <Link to="/kependudukan" className="db-btn">Kelola data</Link>
        </div>
      </div>

      <div className="db-table-wrap" id="db-tabel">
        <table className="db-table">
          <thead>
            <tr>
              <th scope="col">No</th>
              <th scope="col" aria-sort={ariaSort('wilayah')}>
                <button type="button" onClick={() => toggle('wilayah')}>Wilayah <ChevronsUpDown aria-hidden="true" /></button>
              </th>
              <th scope="col" title="Dikelompokkan dari peringkat jumlah penduduk">Kategori</th>
              <th scope="col" aria-sort={ariaSort('penduduk')}>
                <button type="button" onClick={() => toggle('penduduk')}>Penduduk <ChevronsUpDown aria-hidden="true" /></button>
              </th>
              <th scope="col">Pangsa</th>
              <th scope="col">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {view.map((row) => (
              <tr key={row.wilayah}>
                <td className="db-muted">#{String(row.rank).padStart(2, '0')}</td>
                <td className="db-strong">{row.wilayah}</td>
                <td><span className="db-badge" data-tone={row.tone}>{toneLabel[row.tone]}</span></td>
                <td className="db-mono">{formatNullableNumber(row.penduduk, 'id-ID', unavailable)}</td>
                <td className="db-mono">{row.share.toLocaleString('id-ID', { maximumFractionDigits: 1 })}%</td>
                <td>
                  <Link to="/kependudukan" className="db-icon-btn" aria-label={`Lihat data kependudukan ${row.wilayah}`}>
                    <ArrowUpRight aria-hidden="true" />
                  </Link>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        {view.length === 0 ? (
          <p className="db-empty">{rows.length === 0 ? 'Agregasi wilayah belum tersedia dari layanan statistik.' : 'Tidak ada wilayah yang cocok dengan pencarian.'}</p>
        ) : null}
      </div>
    </section>
  );
}

/* ---------- halaman ---------- */
export default function Dashboard() {
  const { stats, isLoading, error, fetchStats } = useDashboardStore();
  const { user } = useRBAC();
  const [query, setQuery] = useState('');

  useEffect(() => {
    void fetchStats();
  }, [fetchStats]);

  // Pencarian dari topbar: dibaca saat halaman dibuka, atau lewat event bila sudah di halaman ini.
  useEffect(() => {
    const pending = sessionStorage.getItem('geoportal-pending-search');
    if (pending) {
      sessionStorage.removeItem('geoportal-pending-search');
      setQuery(pending);
    }
    const handleSearch = (event: Event) => setQuery((event as CustomEvent<string>).detail ?? '');
    window.addEventListener('geoportal:search', handleSearch);
    return () => window.removeEventListener('geoportal:search', handleSearch);
  }, []);

  const rows = useMemo(() => [...(stats?.distribusiWilayah ?? [])].sort((a, b) => b.penduduk - a.penduduk), [stats]);
  const total = useMemo(() => rows.reduce((sum, row) => sum + row.penduduk, 0), [rows]);
  const today = new Date().toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });

  return (
    <div className="db">
      <header className="db-head app-enter" style={{ '--stagger': 0 } as CSSProperties}>
        <h1 className="db-title">Selamat datang kembali, {user?.name ?? 'Pengguna'}</h1>
        <div className="db-head-actions">
          <span className="db-chip"><CalendarDays aria-hidden="true" />{today}</span>
          <button type="button" className="db-btn" onClick={() => void fetchStats()} disabled={isLoading} aria-label="Perbarui data statistik" aria-busy={isLoading}>
            <RefreshCw className={isLoading ? 'is-spinning' : ''} aria-hidden="true" />
          </button>
          <button type="button" className="db-btn" data-variant="dark" onClick={() => exportCsv(rows)} disabled={rows.length === 0}>
            <Download aria-hidden="true" />
            Ekspor CSV
          </button>
        </div>
      </header>

      {error ? (
        <div role="alert" className="app-alert">
          <span>
            <strong>Statistik gagal dimuat.</strong> {sanitizeErrorMessage(error, 'Gagal memuat ringkasan dashboard.')}
          </span>
          <button type="button" onClick={() => void fetchStats()} disabled={isLoading}>Coba lagi</button>
        </div>
      ) : null}

      <StatCards stats={stats} />

      <LatestPublishedMl />

      <AdminMlMonitoringSection />

      <div className="db-row">
        <TrendPanel rows={rows} />
        <RankPanel rows={rows} total={total} />
      </div>

      <RegionTable rows={rows} total={total} query={query} onQuery={setQuery} />
    </div>
  );
}