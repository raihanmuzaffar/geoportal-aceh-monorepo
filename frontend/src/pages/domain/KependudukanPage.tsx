import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import { kependudukanService } from '../../services/kependudukanService';
import type { PendudukItem } from '../../services/types';
import { useRBAC } from '../../utils/rbac';
import { CardSkeleton } from '../../components/ui/LoadingSkeleton';
import ErrorState from '../../components/ui/ErrorState';
import { formatNullableNumber } from '../../utils/formatters';
import { DashboardStyles, Panel, Kpi, PageHeader, RowActions, Pager, FIELD, LABEL, fmt, short } from '../../components/ui/DashboardKit';

export type { PendudukItem };

const WILAYAH_OPTIONS = ['Kota Banda Aceh', 'Kab. Aceh Besar', 'Kab. Pidie', 'Kab. Aceh Utara', 'Kab. Aceh Tengah', 'Kota Lhokseumawe', 'Kota Sabang', 'Kab. Aceh Barat'];
const unavailable = 'Belum tersedia';
const PAGE_SIZE = 5;

type Mode = 'total' | 'laki' | 'perempuan';
const MODES: { key: Mode; label: string }[] = [{ key: 'total', label: 'Total' }];

const tone = (k: number) => (k > 4000 ? 'bg-rose-500' : k > 1000 ? 'bg-amber-500' : 'bg-emerald-500');

/* Ringkasan sebaran: lima wilayah teratas agar mudah dipindai tanpa grafik yang terlalu tinggi. */
function PixelChart({ items, wilayah, mode }: { items: PendudukItem[]; wilayah: string[]; mode: Mode }) {
  const rows = useMemo(() => {
    const out: { wilayah: string; value: number }[] = [];
    wilayah.forEach((w) => {
      const matches = items.filter((item) => item.wilayah === w);
      const totals = matches.reduce((acc, item) => acc + item.total_penduduk, 0);
      if (totals > 0) {
        out.push({ wilayah: w, value: totals });
      }
    });
    return out.sort((a, b) => b.value - a.value).slice(0, 5);
  }, [items, mode, wilayah]);

  const maxValue = Math.max(...rows.map((row) => row.value), 1);

  return (
    rows.length === 0 ? (
      <div className="flex h-40 items-center justify-center rounded-lg border border-dashed border-[#dedcd7] text-xs text-neutral-500">
        Belum ada data sebaran untuk tahun ini.
      </div>
    ) : (
      <div className="space-y-3" aria-label="Lima wilayah dengan nilai penduduk tertinggi">
        {rows.map((row, index) => (
          <div key={row.wilayah} className="grid grid-cols-[minmax(5.5rem,0.8fr)_minmax(4.5rem,1.4fr)_4.5rem] items-center gap-2 sm:gap-3">
            <div className="min-w-0">
              <p className="truncate text-xs font-medium text-neutral-700" title={row.wilayah}>{short(row.wilayah)}</p>
            </div>
            <div className="h-2.5 overflow-hidden rounded-full bg-[#efeeeb]" aria-hidden="true">
              <span
                className="pd-grow block h-full rounded-full bg-[#252525]"
                style={{
                  width: `${Math.max((row.value / maxValue) * 100, 4)}%`,
                  animationDelay: `${index * 70}ms`,
                }}
              />
            </div>
            <span className="pd-m text-right text-xs font-semibold tabular-nums">{fmt(row.value)}</span>
          </div>
        ))}
      </div>
    )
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
  const [formError, setFormError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [mode, setMode] = useState<Mode>('total');
  const [yearPick, setYearPick] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());

  const [formData, setFormData] = useState({ wilayah: '', kecamatan: '', laki_laki: 0, perempuan: 0, luas_km2: 0, tahun: 2024 });

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await kependudukanService.getAll());
    } catch (err: unknown) {
      setFetchError(err instanceof Error ? err.message : 'Gagal memuat data kependudukan');
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => { loadData(); }, [loadData]);

  const totalPendudukAll = useMemo(() => dataList.reduce((a, c) => a + c.total_penduduk, 0), [dataList]);
  const rataKepadatan = useMemo(() => (dataList.length === 0 ? 0 : Math.round(dataList.reduce((a, c) => a + c.kepadatan, 0) / dataList.length)), [dataList]);
  const kategori = dataList.length === 0 ? null : rataKepadatan > 4000 ? 'Tinggi' : rataKepadatan > 1000 ? 'Sedang' : 'Rendah';

  const wilayahList = useMemo(() => [...WILAYAH_OPTIONS, ...new Set(dataList.map((d) => d.wilayah).filter((w) => !WILAYAH_OPTIONS.includes(w)))], [dataList]);
  const years = useMemo(() => [...new Set(dataList.map((d) => String(d.tahun)))].sort().reverse(), [dataList]);
  const year = yearPick && years.includes(yearPick) ? yearPick : years[0] ?? '';
  const yearItems = useMemo(() => dataList.filter((d) => String(d.tahun) === year), [dataList, year]);
  const chartTotal = yearItems.reduce((a, s) => a + s.total_penduduk, 0);

  const perWilayah = useMemo(
    () => wilayahList.map((w) => {
      const f = yearItems.filter((s) => s.wilayah === w);
      return { w, avg: f.length ? f.reduce((a, s) => a + s.kepadatan, 0) / f.length : 0, peak: f.reduce((a, s) => Math.max(a, s.kepadatan), 0) };
    }),
    [yearItems, wilayahList],
  );
  const barMax = Math.max(...perWilayah.map((p) => p.peak), 1);
  const top = [...perWilayah].sort((a, b) => b.avg - a.avg)[0];

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q ? dataList.filter((s) => `${s.wilayah} ${s.kecamatan}`.toLowerCase().includes(q)) : dataList;
  }, [dataList, query]);
  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => { setPage(1); }, [query]);

  const exportCsv = () => {
    const head = ['Wilayah', 'Kecamatan', 'Tahun', 'Laki-laki', 'Perempuan', 'Total', 'Luas (km2)', 'Kepadatan'];
    const body = dataList.map((s) => [s.wilayah, s.kecamatan, s.tahun, s.laki_laki, s.perempuan, s.total_penduduk, s.luas_km2, s.kepadatan]
      .map((v) => `"${String(v).replace(/"/g, '""')}"`).join(','));
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv' }));
    const a = document.createElement('a');
    a.href = url; a.download = 'data-kependudukan.csv'; a.click();
    URL.revokeObjectURL(url);
  };

  const handleOpenCreate = () => {
    setModalMode('create');
    setFormError(null);
    setFormData({ wilayah: 'Kota Banda Aceh', kecamatan: '', laki_laki: 0, perempuan: 0, luas_km2: 10, tahun: 2024 });
    setIsFormModalOpen(true);
  };

  const handleOpenEdit = (item: PendudukItem) => {
    setModalMode('edit');
    setFormError(null);
    setSelectedItem(item);
    setFormData({ wilayah: item.wilayah, kecamatan: item.kecamatan, laki_laki: item.laki_laki ?? 0, perempuan: item.perempuan ?? 0, luas_km2: item.luas_km2, tahun: item.tahun });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    if (!formData.kecamatan.trim()) { setFormError('Nama kecamatan wajib diisi.'); return; }
    const payload = {
      wilayah: formData.wilayah, kecamatan: formData.kecamatan, laki_laki: Number(formData.laki_laki), perempuan: Number(formData.perempuan),
      luas_km2: Number(formData.luas_km2) || 1, tahun: Number(formData.tahun),
    };
    setIsSubmitting(true);
    setFormError(null);
    try {
      if (modalMode === 'create') {
        const created = await kependudukanService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await kependudukanService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      setFormError(err instanceof Error ? err.message : 'Gagal menyimpan data');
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
      setDeleteError(err instanceof Error ? err.message : 'Gagal menghapus data');
    } finally {
      setIsSubmitting(false);
    }
  };

  const toggleCheck = (id: string) => setChecked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n; });
  const wilayahOptions = WILAYAH_OPTIONS.includes(formData.wilayah) || !formData.wilayah ? WILAYAH_OPTIONS : [formData.wilayah, ...WILAYAH_OPTIONS];
  const loadingFirst = isLoading && dataList.length === 0;
  const modeIdx = MODES.findIndex((m) => m.key === mode);

  return (
    <div className="pd space-y-3">
      <DashboardStyles />
      <PageHeader title="Data Kependudukan" onRefresh={loadData} isLoading={isLoading} onExport={exportCsv} period="Tahunan" />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {loadingFirst ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"><CardSkeleton count={4} /></div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Sampel Penduduk" value={totalPendudukAll} unit="jiwa" foot="Jiwa terdata di tabel" />
          <Kpi delay={120} label="Rata-rata Kepadatan" value={rataKepadatan} unit="jiwa/km²" foot="Semua kecamatan" />
          <Kpi delay={180} label="Wilayah Kecamatan" value={dataList.length} unit="kecamatan" foot={`${new Set(dataList.map((d) => d.wilayah)).size} kab./kota`} />
          <Kpi delay={240} label="Kategori Kepadatan" value={0} text={kategori ?? unavailable} foot="Dari rata-rata kepadatan" tone={kategori === 'Tinggi' ? 'warn' : 'good'} />
        </div>
      )}

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-[1.75fr_1fr]">
        <Panel title="Sebaran Penduduk" delay={300}>
          <div className="p-4">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-baseline gap-3">
                <span className="text-xs text-neutral-500">Total {mode === 'total' ? 'Penduduk' : mode === 'laki' ? 'Laki-laki' : 'Perempuan'}{year && ` ${year}`} :</span>
                <span className="pd-m text-2xl font-semibold tracking-tight">{formatNullableNumber(chartTotal)}</span>
              </div>
              <div className="pd-m flex items-center gap-4 text-[10px] uppercase text-neutral-500">
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-neutral-300" />Perempuan</span>
                <span className="flex items-center gap-1.5"><i className="h-1.5 w-1.5 rounded-full bg-[#141414]" />Laki-laki</span>
              </div>
              <div className="flex items-center gap-2">
                {years.length > 1 && (
                  <select value={year} onChange={(e) => setYearPick(e.target.value)} className="h-7 rounded-full border border-[#e3e1dc] bg-white px-2.5 text-xs outline-none" aria-label="Tahun">
                    {years.map((y) => <option key={y} value={y}>{y}</option>)}
                  </select>
                )}
                <div className="relative grid grid-cols-3 rounded-full bg-[#f1f0ed] p-1 text-xs">
                  <span className="absolute inset-y-1 left-1 w-[calc((100%-8px)/3)] rounded-full bg-white shadow-sm transition-transform duration-300 ease-out" style={{ transform: `translateX(${modeIdx * 100}%)` }} />
                  {MODES.map((m) => (
                    <button key={m.key} type="button" onClick={() => setMode(m.key)} className={`relative z-10 px-3 py-1 transition-colors ${mode === m.key ? 'font-medium text-[#141414]' : 'text-neutral-500'}`}>{m.label}</button>
                  ))}
                </div>
              </div>
            </div>
            <PixelChart items={yearItems} wilayah={wilayahList} mode={mode} />
          </div>
        </Panel>

        <Panel title="Kepadatan per Wilayah" delay={360}>
          <div className="p-4">
            <p className="text-xs text-neutral-500">Rata-rata kepadatan</p>
            <p className="pd-m mt-1 text-2xl font-semibold tracking-tight">{formatNullableNumber(rataKepadatan)} <span className="text-xs font-normal text-neutral-500">jiwa/km²</span></p>
            <div className="mt-3 flex w-full items-center rounded-lg bg-[#f4f3f0] px-3 py-2 text-xs text-neutral-700">
              <span className="truncate">{top && top.avg ? `${short(top.w)} terpadat: ${fmt(Math.round(top.avg))} jiwa/km²` : 'Belum ada data untuk dianalisis'}</span>
            </div>
            <div className="relative mt-4 h-[150px]">
              {[0, 1, 2, 3, 4, 5].map((i) => <div key={i} className="absolute inset-x-0 border-t border-dotted border-neutral-300" style={{ bottom: `${i * 20}%` }} />)}
              <div className="absolute inset-0 flex items-end justify-between px-1">
                {perWilayah.map((p, i) => (
                  <div key={p.w} title={`${p.w}: rata-rata ${fmt(Math.round(p.avg))}, tertinggi ${fmt(p.peak)} jiwa/km²`} className="relative flex h-full w-3 items-end justify-center">
                    <span className="pd-grow absolute bottom-0 w-[10px] rounded-t-[3px] bg-[#e1dfda]" style={{ height: `${(p.peak / barMax) * 100}%`, animationDelay: `${450 + i * 50}ms` }} />
                    <span className="pd-grow relative w-[6px] rounded-t-[3px] bg-[#141414]" style={{ height: `${(p.avg / barMax) * 100}%`, animationDelay: `${550 + i * 50}ms` }} />
                  </div>
                ))}
              </div>
            </div>
            <div className="pd-m mt-2 flex justify-between text-[10px] text-neutral-500"><span>{short(wilayahList[0])}</span><span>{short(wilayahList[wilayahList.length - 1])}</span></div>
          </div>
        </Panel>
      </div>

      <Panel
        title="Daftar Kependudukan"
        delay={420}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Cari wilayah atau kecamatan..." className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400" />
            </label>
            {can('create') && (
              <button type="button" onClick={handleOpenCreate} className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]">
                <Plus className="h-3.5 w-3.5" /> Tambah Data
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
              <th className="px-2 py-2.5 font-normal">Kecamatan</th>
              <th className="px-2 py-2.5 font-normal">Kepadatan</th>
              <th className="hidden px-2 py-2.5 font-normal sm:table-cell">Total</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Laki-laki</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Perempuan</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Tahun</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Memuat data…</td></tr>}
            {!isLoading && rows.length === 0 && <tr><td colSpan={9} className="px-4 py-10 text-center text-xs text-neutral-400">Tidak ada data yang cocok dengan pencarian.</td></tr>}
            {rows.map((s, i) => {
              const id = String(s.id);
              return (
                <tr key={id} className="pd-up border-b border-[#efeeeb] transition-colors last:border-0 hover:bg-[#faf9f7]" style={{ animationDelay: `${i * 50}ms` }}>
                  <td className="px-4 py-3"><input type="checkbox" checked={checked.has(id)} onChange={() => toggleCheck(id)} className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]" /></td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">{s.kecamatan}<span className="block text-[11px] font-normal text-neutral-400">{s.wilayah}</span></td>
                  <td className="px-2 py-3">
                    <span className="pd-m inline-flex items-center gap-1.5 rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5 text-xs">
                      <i className={`h-1.5 w-1.5 rounded-full ${tone(s.kepadatan)}`} />{fmt(s.kepadatan)}
                    </span>
                  </td>
                  <td className="pd-m hidden px-2 py-3 text-xs font-medium sm:table-cell">{fmt(s.total_penduduk)} jiwa</td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-400 lg:table-cell">{formatNullableNumber(s.laki_laki, 'id-ID', 'Tidak tersedia')}</td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-400 lg:table-cell">{formatNullableNumber(s.perempuan, 'id-ID', 'Tidak tersedia')}</td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-600 md:table-cell">{s.tahun}</td>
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
        <Pager page={page} pages={pages} total={filtered.length} noun="kecamatan" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah data kependudukan' : 'Ubah data kependudukan'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan data' : 'Perbarui data'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="pend-wilayah" className={LABEL}>Kabupaten / Kota</label>
            <select id="pend-wilayah" value={formData.wilayah} onChange={(e) => setFormData({ ...formData, wilayah: e.target.value })} className={FIELD}>
              {wilayahOptions.map((o) => <option key={o} value={o}>{o}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="pend-kecamatan" className={LABEL}>Nama kecamatan</label>
            <input id="pend-kecamatan" type="text" value={formData.kecamatan} onChange={(e) => setFormData({ ...formData, kecamatan: e.target.value })} placeholder="Contoh: Lueng Bata" aria-invalid={formError ? true : undefined} className={`${FIELD} ${formError ? '!border-rose-400' : ''}`} required />
          </div>
          <div>
            <label htmlFor="pend-laki" className={LABEL}>Jumlah laki-laki (jiwa)</label>
            <input id="pend-laki" type="number" value={formData.laki_laki || ''} onChange={(e) => setFormData({ ...formData, laki_laki: Number(e.target.value) })} placeholder="0" className={FIELD} />
          </div>
          <div>
            <label htmlFor="pend-perempuan" className={LABEL}>Jumlah perempuan (jiwa)</label>
            <input id="pend-perempuan" type="number" value={formData.perempuan || ''} onChange={(e) => setFormData({ ...formData, perempuan: Number(e.target.value) })} placeholder="0" className={FIELD} />
          </div>
          <div>
            <label htmlFor="pend-luas" className={LABEL}>Luas wilayah (km²)</label>
            <input id="pend-luas" type="number" step="0.01" value={formData.luas_km2 || ''} onChange={(e) => setFormData({ ...formData, luas_km2: Number(e.target.value) })} placeholder="10.5" className={FIELD} />
          </div>
          <div>
            <label htmlFor="pend-tahun" className={LABEL}>Tahun pendataan</label>
            <input id="pend-tahun" type="number" value={formData.tahun} onChange={(e) => setFormData({ ...formData, tahun: Number(e.target.value) })} className={FIELD} />
          </div>
        </div>
        {formError && <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{formError}</p>}
      </Modal>

      <Modal isOpen={isDeleteModalOpen} onClose={() => setIsDeleteModalOpen(false)} title="Hapus data kependudukan" confirmVariant="danger" confirmText="Hapus sekarang" isLoading={isSubmitting} onConfirm={handleDeleteConfirm} maxWidth="sm">
        <p className="text-neutral-600">
          Anda akan menghapus data kependudukan <strong className="text-[#141414]">Kecamatan {selectedItem?.kecamatan}, {selectedItem?.wilayah}</strong>. Tindakan ini tidak dapat dibatalkan.
        </p>
        {deleteError && <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{deleteError}</p>}
      </Modal>

      <Modal isOpen={isDetailModalOpen} onClose={() => setIsDetailModalOpen(false)} title="Rincian data kependudukan" cancelText="Tutup">
        {selectedItem && (
          <div className="space-y-3">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">Kecamatan {selectedItem.kecamatan}</h4>
              <p className="text-xs text-neutral-500">{selectedItem.wilayah} · Tahun {selectedItem.tahun}</p>
            </div>
            <dl className="grid grid-cols-2 gap-2 text-xs">
              {[
                ['Total penduduk', `${fmt(selectedItem.total_penduduk)} jiwa`],
                ['Kepadatan', `${fmt(selectedItem.kepadatan)} /km²`],
                ['Laki-laki', formatNullableNumber(selectedItem.laki_laki, 'id-ID', 'Tidak tersedia')],
                ['Perempuan', formatNullableNumber(selectedItem.perempuan, 'id-ID', 'Tidak tersedia')],
              ].map(([k, v]) => (
                <div key={k} className="rounded-lg border border-[#e8e6e1] bg-white p-3">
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