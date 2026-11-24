import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search, Sparkles, ArrowRight, Check, Clock } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import { kesehatanService } from '../../services/kesehatanService';
import type { FaskesItem } from '../../services/types';
import { useRBAC } from '../../utils/rbac';
import { CardSkeleton } from '../../components/ui/LoadingSkeleton';
import ErrorState from '../../components/ui/ErrorState';
import { formatNullableNumber } from '../../utils/formatters';
import { DashboardStyles, Panel, Kpi, PageHeader, RowActions, Pager, FIELD, LABEL, fmt, short, compact, niceMax } from '../../components/ui/DashboardKit';

export type { FaskesItem };

const WILAYAH_OPTIONS = ['Kota Banda Aceh', 'Kab. Aceh Besar', 'Kab. Pidie', 'Kab. Aceh Utara', 'Kab. Aceh Tengah', 'Kota Lhokseumawe', 'Kota Sabang', 'Kab. Aceh Barat'];
const JENIS: FaskesItem['jenis'][] = ['Rumah Sakit', 'RSIA', 'Puskesmas', 'Klinik Pratama'];
const ROWS = 20;
const PAGE_SIZE = 5;

type Metric = 'faskes' | 'bed' | 'dokter';
const METRICS: { key: Metric; label: string; total: string }[] = [
  { key: 'faskes', label: 'Faskes', total: 'Total Faskes' },
  { key: 'bed', label: 'Bed', total: 'Total Tempat Tidur' },
  { key: 'dokter', label: 'Dokter', total: 'Total Dokter' },
];
const metricValue = (s: FaskesItem, m: Metric) => (m === 'faskes' ? 1 : m === 'bed' ? s.kapasitas_bed : s.jumlah_dokter);

const JENIS_DOT: Record<string, string> = { 'Rumah Sakit': 'bg-[#141414]', RSIA: 'bg-amber-500', Puskesmas: 'bg-emerald-500' };

/* Grafik piksel: kolom = jenis faskes per wilayah, gelap = aktif, abu = siaga/renovasi */
function PixelChart({ items, wilayah, metric }: { items: FaskesItem[]; wilayah: string[]; metric: Metric }) {
  const [hover, setHover] = useState<number | null>(null);
  const cols = useMemo(() => {
    const out: { w: string; j: string; hi: number; lo: number }[] = [];
    wilayah.forEach((w) =>
      JENIS.forEach((j) => {
        const f = items.filter((s) => s.wilayah === w && s.jenis === j);
        const sum = (arr: FaskesItem[]) => arr.reduce((a, s) => a + metricValue(s, metric), 0);
        out.push({ w, j, hi: sum(f.filter((s) => s.status === 'Aktif')), lo: sum(f.filter((s) => s.status !== 'Aktif')) });
      }),
    );
    return out;
  }, [items, wilayah, metric]);

  const peak = Math.max(...cols.map((c) => c.hi + c.lo), 0);
  const max = metric === 'faskes' ? Math.max(5, Math.ceil(peak / 5) * 5) : niceMax(peak);
  const unit = max / ROWS;
  const ticks = [0, 1, 2, 3, 4, 5].map((i) => (max / 5) * i);
  const activeGroup = hover === null ? -1 : Math.floor(hover / JENIS.length);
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
                <div className="truncate rounded-lg bg-[#f4f3f0] px-2.5 py-1.5 text-xs text-neutral-500">{short(h.w)} · {h.j}</div>
                <div className="flex items-center justify-between px-2.5 pt-2 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Siaga/renovasi</span><b className="pd-m">{fmt(h.lo)}</b></div>
                <div className="flex items-center justify-between px-2.5 py-1.5 text-xs"><span className="flex items-center gap-1.5 text-neutral-500"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Aktif</span><b className="pd-m">{fmt(h.hi)}</b></div>
              </div>
            </>
          )}
        </div>
      </div>
      <div className="mt-3 flex pl-12">
        {wilayah.map((w, i) => (
          <span key={w} title={w} className={`pd-m flex-1 truncate text-center text-[10px] uppercase transition-colors ${activeGroup === i ? 'font-semibold text-[#141414]' : 'text-neutral-500'}`}>{short(w)}</span>
        ))}
      </div>
    </div>
  );
}

function StatusPill({ status }: { status: string }) {
  const map: Record<string, string> = { Aktif: 'text-emerald-700', Siaga: 'text-amber-600', Renovasi: 'text-neutral-400' };
  return (
    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs ${map[status] ?? 'text-neutral-400'}`}>
      <span className="grid h-3 w-3 place-items-center rounded-full bg-current text-white">{status === 'Aktif' ? <Check className="h-2.5 w-2.5" /> : <Clock className="h-2.5 w-2.5" />}</span>
      {status}
    </span>
  );
}

export default function KesehatanPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<FaskesItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<FaskesItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');
  const [formError, setFormError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [metric, setMetric] = useState<Metric>('faskes');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());

  const emptyForm = {
    nama_faskes: '', jenis: 'Rumah Sakit' as FaskesItem['jenis'], wilayah: 'Kota Banda Aceh', alamat: '',
    kapasitas_bed: 0, jumlah_dokter: 0, status: 'Aktif' as FaskesItem['status'], kontak: '',
  };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await kesehatanService.getAll());
    } catch (err: unknown) {
      setFetchError(err instanceof Error ? err.message : 'Gagal memuat data faskes');
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => { loadData(); }, [loadData]);

  const totalBeds = useMemo(() => dataList.reduce((a, c) => a + c.kapasitas_bed, 0), [dataList]);
  const totalDokter = useMemo(() => dataList.reduce((a, c) => a + c.jumlah_dokter, 0), [dataList]);
  const rumahSakit = useMemo(() => dataList.filter((f) => f.jenis === 'Rumah Sakit' || f.jenis === 'RSIA'), [dataList]);
  const puskesmas = useMemo(() => dataList.filter((f) => f.jenis === 'Puskesmas'), [dataList]);
  const aktif = (arr: FaskesItem[]) => `${arr.length ? Math.round((arr.filter((f) => f.status === 'Aktif').length / arr.length) * 100) : 0}% aktif`;

  const wilayahList = useMemo(() => [...WILAYAH_OPTIONS, ...new Set(dataList.map((d) => d.wilayah).filter((w) => !WILAYAH_OPTIONS.includes(w)))], [dataList]);
  const chartTotal = dataList.reduce((a, s) => a + metricValue(s, metric), 0);
  const modeIdx = METRICS.findIndex((m) => m.key === metric);

  const perWilayah = useMemo(
    () => wilayahList.map((w) => {
      const f = dataList.filter((s) => s.wilayah === w);
      return { w, bed: f.reduce((a, s) => a + s.kapasitas_bed, 0), bedAktif: f.filter((s) => s.status === 'Aktif').reduce((a, s) => a + s.kapasitas_bed, 0) };
    }),
    [dataList, wilayahList],
  );
  const barMax = Math.max(...perWilayah.map((p) => p.bed), 1);
  const top = [...perWilayah].sort((a, b) => b.bed - a.bed)[0];

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q ? dataList.filter((s) => `${s.nama_faskes} ${s.jenis} ${s.wilayah}`.toLowerCase().includes(q)) : dataList;
  }, [dataList, query]);
  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => { setPage(1); }, [query]);

  const exportCsv = () => {
    const head = ['Nama', 'Jenis', 'Wilayah', 'Alamat', 'Bed', 'Dokter', 'Status', 'Kontak'];
    const body = dataList.map((s) => [s.nama_faskes, s.jenis, s.wilayah, s.alamat, s.kapasitas_bed, s.jumlah_dokter, s.status, s.kontak]
      .map((v) => `"${String(v ?? '').replace(/"/g, '""')}"`).join(','));
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv' }));
    const a = document.createElement('a');
    a.href = url; a.download = 'data-faskes.csv'; a.click();
    URL.revokeObjectURL(url);
  };

  const handleOpenCreate = () => {
    setModalMode('create');
    setFormError(null);
    setFormData({ ...emptyForm, kapasitas_bed: 50, jumlah_dokter: 10 });
    setIsFormModalOpen(true);
  };

  const handleOpenEdit = (item: FaskesItem) => {
    setModalMode('edit');
    setFormError(null);
    setSelectedItem(item);
    setFormData({
      nama_faskes: item.nama_faskes, jenis: item.jenis, wilayah: item.wilayah, alamat: item.alamat,
      kapasitas_bed: item.kapasitas_bed, jumlah_dokter: item.jumlah_dokter, status: item.status, kontak: item.kontak,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    if (!formData.nama_faskes.trim()) { setFormError('Nama fasilitas kesehatan wajib diisi.'); return; }
    const payload = { ...formData, kapasitas_bed: Number(formData.kapasitas_bed), jumlah_dokter: Number(formData.jumlah_dokter) };
    setIsSubmitting(true);
    setFormError(null);
    try {
      if (modalMode === 'create') {
        const created = await kesehatanService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await kesehatanService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      setFormError(err instanceof Error ? err.message : 'Gagal menyimpan data faskes');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await kesehatanService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      setDeleteError(err instanceof Error ? err.message : 'Gagal menghapus faskes');
    } finally {
      setIsSubmitting(false);
    }
  };

  const toggleCheck = (id: string) => setChecked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n; });
  const wilayahOptions = WILAYAH_OPTIONS.includes(formData.wilayah) || !formData.wilayah ? WILAYAH_OPTIONS : [formData.wilayah, ...WILAYAH_OPTIONS];
  const loadingFirst = isLoading && dataList.length === 0;

  return (
    <div className="pd space-y-3">
      <DashboardStyles />
      <PageHeader title="Fasilitas Kesehatan" onRefresh={loadData} isLoading={isLoading} onExport={exportCsv} />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {loadingFirst ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"><CardSkeleton count={4} /></div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Rumah Sakit Terdata" value={rumahSakit.length} unit="RS / RSIA" foot={aktif(rumahSakit)} />
          <Kpi delay={120} label="Puskesmas Wilayah" value={puskesmas.length} unit="unit" foot={aktif(puskesmas)} />
          <Kpi delay={180} label="Total Tempat Tidur" value={totalBeds} unit="bed" foot={`${fmt(Math.round(totalBeds / (dataList.length || 1)))} / faskes`} />
          <Kpi delay={240} label="Tenaga Medis" value={totalDokter} unit="dokter" foot={`1 dokter : ${(totalBeds / (totalDokter || 1)).toFixed(1)} bed`} />
        </div>
      )}

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-[1.75fr_1fr]">
        <Panel title="Sebaran Faskes" delay={300}>
          <div className="p-4">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-baseline gap-3">
                <span className="text-xs text-neutral-500">{METRICS[modeIdx].total} :</span>
                <span className="pd-m text-2xl font-semibold tracking-tight">{formatNullableNumber(chartTotal)}</span>
              </div>
              <div className="pd-m flex items-center gap-4 text-[10px] uppercase text-neutral-500">
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Siaga/renovasi</span>
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Aktif</span>
              </div>
              <div className="relative grid grid-cols-3 rounded-full bg-[#f1f0ed] p-1 text-xs">
                <span className="absolute inset-y-1 left-1 w-[calc((100%-8px)/3)] rounded-full bg-white shadow-sm transition-transform duration-300 ease-out" style={{ transform: `translateX(${modeIdx * 100}%)` }} />
                {METRICS.map((m) => (
                  <button key={m.key} type="button" onClick={() => setMetric(m.key)} className={`relative z-10 px-4 py-1 transition-colors ${metric === m.key ? 'font-medium text-[#141414]' : 'text-neutral-500'}`}>{m.label}</button>
                ))}
              </div>
            </div>
            <PixelChart items={dataList} wilayah={wilayahList} metric={metric} />
          </div>
        </Panel>

        <Panel title="Tempat Tidur per Wilayah" delay={360}>
          <div className="p-4">
            <p className="text-xs text-neutral-500">Total kapasitas rawat inap</p>
            <p className="pd-m mt-1 text-2xl font-semibold tracking-tight">{formatNullableNumber(totalBeds)} <span className="text-xs font-normal text-neutral-500">bed</span></p>
            <button type="button" className="mt-3 flex w-full items-center gap-2.5 rounded-lg bg-[#f4f3f0] px-3 py-2 text-left text-xs text-neutral-700 transition-colors hover:bg-[#ecebe7]">
              <span className="grid h-6 w-6 place-items-center rounded-md bg-white text-neutral-500"><Sparkles className="h-3 w-3" /></span>
              <span className="flex-1 truncate">{top && top.bed ? `${short(top.w)} kapasitas terbesar: ${fmt(top.bed)} bed` : 'Belum ada data untuk dianalisis'}</span>
              <ArrowRight className="h-3 w-3 text-neutral-400" />
            </button>
            <div className="relative mt-5 h-[190px]">
              {[0, 1, 2, 3, 4, 5].map((i) => <div key={i} className="absolute inset-x-0 border-t border-dotted border-neutral-300" style={{ bottom: `${i * 20}%` }} />)}
              <div className="absolute inset-0 flex items-end justify-between px-1">
                {perWilayah.map((p, i) => (
                  <div key={p.w} title={`${p.w}: ${fmt(p.bed)} bed (aktif ${fmt(p.bedAktif)})`} className="relative flex h-full w-3 items-end justify-center">
                    <span className="pd-grow absolute bottom-0 w-[10px] rounded-t-[3px] bg-[#e1dfda]" style={{ height: `${(p.bed / barMax) * 100}%`, animationDelay: `${450 + i * 50}ms` }} />
                    <span className="pd-grow relative w-[6px] rounded-t-[3px] bg-[#141414]" style={{ height: `${(p.bedAktif / barMax) * 100}%`, animationDelay: `${550 + i * 50}ms` }} />
                  </div>
                ))}
              </div>
            </div>
            <div className="pd-m mt-2 flex justify-between text-[10px] text-neutral-500"><span>{short(wilayahList[0])}</span><span>{short(wilayahList[wilayahList.length - 1])}</span></div>
          </div>
        </Panel>
      </div>

      <Panel
        title="Daftar Fasilitas Kesehatan"
        delay={420}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Cari RS, puskesmas, daerah..." className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400" />
            </label>
            {can('create') && (
              <button type="button" onClick={handleOpenCreate} className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]">
                <Plus className="h-3.5 w-3.5" /> Tambah Faskes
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
              <th className="px-2 py-2.5 font-normal">Nama Fasilitas</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Wilayah</th>
              <th className="hidden px-2 py-2.5 font-normal sm:table-cell">Jenis</th>
              <th className="px-2 py-2.5 font-normal">Status</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Bed</th>
              <th className="hidden px-2 py-2.5 font-normal xl:table-cell">Kontak</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Memuat data…</td></tr>}
            {!isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Tidak ada faskes yang cocok dengan pencarian.</td></tr>}
            {rows.map((s, i) => {
              const id = String(s.id);
              return (
                <tr key={id} className="pd-up border-b border-[#efeeeb] transition-colors last:border-0 hover:bg-[#faf9f7]" style={{ animationDelay: `${i * 50}ms` }}>
                  <td className="px-4 py-3"><input type="checkbox" checked={checked.has(id)} onChange={() => toggleCheck(id)} className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]" /></td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">{s.nama_faskes}<span className="block max-w-[260px] truncate text-[11px] font-normal text-neutral-400">{s.alamat || '-'}</span></td>
                  <td className="hidden px-2 py-3 text-neutral-600 md:table-cell">{s.wilayah}</td>
                  <td className="hidden px-2 py-3 sm:table-cell">
                    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs">
                      <i className={`h-1.5 w-1.5 rounded-full ${JENIS_DOT[s.jenis] ?? 'bg-neutral-400'}`} />{s.jenis}
                    </span>
                  </td>
                  <td className="px-2 py-3"><StatusPill status={s.status} /></td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium lg:table-cell">{s.kapasitas_bed} unit</td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-600 xl:table-cell">{s.kontak || '-'}</td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => { setSelectedItem(s); setIsDetailModalOpen(true); }}
                      onEdit={can('update') ? () => handleOpenEdit(s) : undefined}
                      onDelete={can('delete') ? () => { setSelectedItem(s); setDeleteError(null); setIsDeleteModalOpen(true); } : undefined}
                    />
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
        <Pager page={page} pages={pages} total={filtered.length} noun="faskes" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah fasilitas kesehatan' : 'Ubah fasilitas kesehatan'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan faskes' : 'Perbarui faskes'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div className="sm:col-span-2">
            <label htmlFor="faskes-nama" className={LABEL}>Nama fasilitas kesehatan</label>
            <input id="faskes-nama" type="text" value={formData.nama_faskes} onChange={(e) => setFormData({ ...formData, nama_faskes: e.target.value })} placeholder="Contoh: RSUD dr. Zainoel Abidin" aria-invalid={formError ? true : undefined} className={`${FIELD} ${formError ? '!border-rose-400' : ''}`} required />
          </div>
          <div>
            <label htmlFor="faskes-jenis" className={LABEL}>Jenis / tipe faskes</label>
            <select id="faskes-jenis" value={formData.jenis} onChange={(e) => setFormData({ ...formData, jenis: e.target.value as FaskesItem['jenis'] })} className={FIELD}>
              <option value="Rumah Sakit">Rumah Sakit (RSU)</option>
              <option value="RSIA">RS Ibu & Anak (RSIA)</option>
              <option value="Puskesmas">Puskesmas</option>
              <option value="Klinik Pratama">Klinik Pratama</option>
            </select>
          </div>
          <div>
            <label htmlFor="faskes-wilayah" className={LABEL}>Kabupaten / Kota</label>
            <select id="faskes-wilayah" value={formData.wilayah} onChange={(e) => setFormData({ ...formData, wilayah: e.target.value })} className={FIELD}>
              {wilayahOptions.map((o) => <option key={o} value={o}>{o}</option>)}
            </select>
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="faskes-alamat" className={LABEL}>Alamat lengkap</label>
            <input id="faskes-alamat" type="text" value={formData.alamat} onChange={(e) => setFormData({ ...formData, alamat: e.target.value })} placeholder="Jl. Tgk Daud Beureueh No. 108" className={FIELD} />
          </div>
          <div>
            <label htmlFor="faskes-bed" className={LABEL}>Kapasitas tempat tidur (bed)</label>
            <input id="faskes-bed" type="number" value={formData.kapasitas_bed || ''} onChange={(e) => setFormData({ ...formData, kapasitas_bed: Number(e.target.value) })} placeholder="0" className={FIELD} />
          </div>
          <div>
            <label htmlFor="faskes-dokter" className={LABEL}>Jumlah dokter</label>
            <input id="faskes-dokter" type="number" value={formData.jumlah_dokter || ''} onChange={(e) => setFormData({ ...formData, jumlah_dokter: Number(e.target.value) })} placeholder="0" className={FIELD} />
          </div>
          <div>
            <label htmlFor="faskes-status" className={LABEL}>Status operasi</label>
            <select id="faskes-status" value={formData.status} onChange={(e) => setFormData({ ...formData, status: e.target.value as FaskesItem['status'] })} className={FIELD}>
              <option value="Aktif">Aktif beroperasi</option>
              <option value="Renovasi">Dalam renovasi</option>
              <option value="Siaga">Siaga bencana</option>
            </select>
          </div>
          <div>
            <label htmlFor="faskes-kontak" className={LABEL}>Kontak darurat / call center</label>
            <input id="faskes-kontak" type="text" value={formData.kontak} onChange={(e) => setFormData({ ...formData, kontak: e.target.value })} placeholder="0651-34565" className={FIELD} />
          </div>
        </div>
        {formError && <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{formError}</p>}
      </Modal>

      <Modal isOpen={isDeleteModalOpen} onClose={() => setIsDeleteModalOpen(false)} title="Hapus fasilitas kesehatan" confirmVariant="danger" confirmText="Hapus sekarang" isLoading={isSubmitting} onConfirm={handleDeleteConfirm} maxWidth="sm">
        <p className="text-neutral-600">
          Anda akan menghapus data <strong className="text-[#141414]">{selectedItem?.nama_faskes}</strong> ({selectedItem?.wilayah}). Data yang dihapus tidak dapat dipulihkan.
        </p>
        {deleteError && <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{deleteError}</p>}
      </Modal>

      <Modal isOpen={isDetailModalOpen} onClose={() => setIsDetailModalOpen(false)} title="Profil fasilitas kesehatan" cancelText="Tutup">
        {selectedItem && (
          <div className="space-y-3">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.nama_faskes}</h4>
              <p className="text-xs text-neutral-500">{selectedItem.jenis} · {selectedItem.wilayah}</p>
            </div>
            <dl className="grid grid-cols-2 gap-2 text-xs">
              {[
                ['Alamat', selectedItem.alamat || '-', true],
                ['Kontak', selectedItem.kontak || '-', true],
                ['Tempat tidur', `${selectedItem.kapasitas_bed} bed`, false],
                ['Tenaga medis', `${selectedItem.jumlah_dokter} dokter`, false],
              ].map(([k, v, wide]) => (
                <div key={String(k)} className={`rounded-lg border border-[#e8e6e1] bg-white p-3 ${wide ? 'col-span-2' : ''}`}>
                  <dt className="mb-1 text-neutral-400">{k}</dt>
                  <dd className="pd-m text-sm font-semibold">{v}</dd>
                </div>
              ))}
            </dl>
          </div>
        )}
      </Modal>
    </div>
  );
}