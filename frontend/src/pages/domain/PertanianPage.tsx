import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search, AlertCircle } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import SectorMlPanel from '../../components/analytics/SectorMlPanel';
import SectorReadinessPanel from '../../components/analytics/SectorReadinessPanel';
import { pertanianService } from '../../services/pertanianService';
import type { RegionFilterSelection } from '../../services/regionService';
import type { PertanianItem } from '../../services/types';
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
  niceMax,
  compact,
  sanitizeCsvCell,
} from '../../components/ui/dashboardKitUtils';

export type { PertanianItem };

const PAGE_SIZE = 5;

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
  const [formValidationErrors, setFormValidationErrors] = useState<Record<string, string[]>>({});
  const [submitGeneralError, setSubmitGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [regionTouched, setRegionTouched] = useState(false);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());

  const emptyForm = {
    owner_name: '',
    komoditas: '',
    luas_ha: 100,
    min_lng: 95.2,
    min_lat: 5.2,
    max_lng: 95.28,
    max_lat: 5.26,
  };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      setDataList(await pertanianService.getAll(regionFilter));
    } catch (err: unknown) {
      setFetchError(sanitizeErrorMessage(err, 'Gagal memuat data lahan pertanian'));
    } finally {
      setIsLoading(false);
    }
  }, [regionFilter]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const totalPersil = dataList.length;
  const totalLuasHa = useMemo(() => dataList.reduce((a, c) => a + c.luas_ha, 0), [dataList]);
  const avgLuas = totalPersil ? Number((totalLuasHa / totalPersil).toFixed(1)) : 0;

  const komoditasStats = useMemo(() => {
    const grouped = new Map<string, { commodity: string; count: number; totalHa: number }>();
    for (const item of dataList) {
      const key = item.komoditas || 'Lainnya';
      const current = grouped.get(key) ?? { commodity: key, count: 0, totalHa: 0 };
      current.count += 1;
      current.totalHa += item.luas_ha;
      grouped.set(key, current);
    }
    return Array.from(grouped.values()).sort((a, b) => b.totalHa - a.totalHa);
  }, [dataList]);

  const maxCommodityHa = niceMax(Math.max(...komoditasStats.map((k) => k.totalHa), 0));

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q
      ? dataList.filter((s) => `${s.komoditas} ${s.luas_ha}`.toLowerCase().includes(q))
      : dataList;
  }, [dataList, query]);

  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => {
    setPage(1);
  }, [query]);

  const exportCsv = () => {
    const head = ['ID', 'Komoditas', 'Luas (Ha)', 'Min Lng', 'Min Lat', 'Max Lng', 'Max Lat'];
    const body = dataList.map((s) =>
      [s.id, s.komoditas, s.luas_ha, s.min_lng ?? '', s.min_lat ?? '', s.max_lng ?? '', s.max_lat ?? '']
        .map(sanitizeCsvCell)
        .join(',')
    );
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv;charset=utf-8;' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'data-pertanian.csv';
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

  const handleOpenEdit = (item: PertanianItem) => {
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
      owner_name: '',
      komoditas: item.komoditas,
      luas_ha: item.luas_ha,
      min_lng: item.min_lng ?? 95.2,
      min_lat: item.min_lat ?? 5.2,
      max_lng: item.max_lng ?? 95.28,
      max_lat: item.max_lat ?? 5.26,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    const errors: Record<string, string[]> = {};
    if (modalMode === 'create' && !formData.owner_name.trim()) {
      errors.owner_name = ['Nama pengelola atau pemilik lahan wajib diisi saat menambah data baru.'];
    }
    if (!formData.komoditas.trim()) {
      errors.commodity = ['Nama komoditas wajib diisi.'];
    }
    if (!Number.isFinite(formData.luas_ha) || formData.luas_ha <= 0) {
      errors.area_size = ['Luas lahan harus lebih besar dari 0 Ha.'];
    }
    if (formData.min_lng >= formData.max_lng || formData.min_lat >= formData.max_lat) {
      errors.location = ['Batas koordinat minimum poligon harus lebih kecil dari maksimum.'];
    }
    if (Object.keys(errors).length > 0) {
      setFormValidationErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setFormValidationErrors({});
    setSubmitGeneralError(null);

    try {
      if (modalMode === 'create') {
        const created = await pertanianService.create({
          owner_name: formData.owner_name.trim(),
          komoditas: formData.komoditas.trim(),
          luas_ha: Number(formData.luas_ha),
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
        });
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await pertanianService.update(selectedItem.id, {
          ...(formData.owner_name.trim() ? { owner_name: formData.owner_name.trim() } : {}),
          komoditas: formData.komoditas.trim(),
          luas_ha: Number(formData.luas_ha),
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
        });
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      const valErrors = extractLaravelValidationErrors(err);
      if (Object.keys(valErrors).length > 0) setFormValidationErrors(valErrors);
      else setSubmitGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan data pertanian'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await pertanianService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus data lahan pertanian'));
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
      <PageHeader title="Data Lahan Pertanian" onRefresh={loadData} isLoading={isLoading} onExport={can('export', 'pertanian') ? exportCsv : undefined} />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <CardSkeleton count={4} />
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Luas Lahan" value={Math.round(totalLuasHa)} unit="Ha" foot={`${totalPersil} poligon tercatat`} />
          <Kpi delay={120} label="Jumlah Komoditas" value={komoditasStats.length} unit="Jenis" foot={komoditasStats[0]?.commodity ?? '-'} />
          <Kpi delay={180} label="Rata-rata Luas Persil" value={avgLuas} decimals={1} unit="Ha" foot="Per poligon lahan" />
          <Kpi delay={240} label="Komoditas Terluas" value={Math.round(komoditasStats[0]?.totalHa ?? 0)} unit="Ha" foot={komoditasStats[0]?.commodity ?? '-'} />
        </div>
      )}

      <Panel title="Distribusi Luas per Komoditas" delay={300}>
        <div className="p-4">
          {komoditasStats.length === 0 ? (
            <p className="py-6 text-center text-xs text-neutral-500">
              Belum ada sebaran komoditas yang dapat ditampilkan.
            </p>
          ) : (
            <div className="space-y-3">
              {komoditasStats.slice(0, 8).map((item) => {
                const widthPct = maxCommodityHa > 0 ? Math.min(100, Math.round((item.totalHa / maxCommodityHa) * 100)) : 0;
                return (
                  <div key={item.commodity} className="space-y-1">
                    <div className="flex items-center justify-between text-xs">
                      <span className="font-medium text-[#141414]">
                        {item.commodity}{' '}
                        <span className="text-neutral-400">({item.count} persil)</span>
                      </span>
                      <span className="pd-m text-neutral-600">{formatNullableNumber(item.totalHa)} Ha</span>
                    </div>
                    <div className="h-2 w-full overflow-hidden rounded-full bg-[#efeeeb]">
                      <div className="h-full rounded-full bg-[#141414]" style={{ width: `${widthPct}%` }} />
                    </div>
                  </div>
                );
              })}
              <div className="pd-m flex justify-between border-t border-[#efeeeb] pt-2 text-[10px] text-neutral-400">
                <span>0 Ha</span>
                <span>Skala maks {compact(maxCommodityHa)} Ha</span>
              </div>
            </div>
          )}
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
        title="Daftar Lahan Pertanian"
        delay={360}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Cari komoditas, luas..."
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {can('create', 'pertanian') && (
              <button
                type="button"
                onClick={handleOpenCreate}
                className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]"
              >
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
              <th className="px-2 py-2.5 font-normal">Luas Lahan</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Batas Poligon (Bbox)</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={6} className="px-4 py-10 text-center text-xs text-neutral-400">
                  Memuat data...
                </td>
              </tr>
            )}
            {!isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={6} className="px-4 py-10 text-center text-xs text-neutral-500">
                  {fetchError && dataList.length === 0
                    ? 'Data lahan pertanian tidak dapat dimuat dari server.'
                    : dataList.length === 0
                      ? 'Belum ada data lahan pertanian tercatat dari server.'
                      : 'Tidak ada data lahan yang cocok dengan pencarian.'}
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
                      aria-label={`Pilih ${s.komoditas}`}
                      checked={checked.has(id)}
                      onChange={() => toggleCheck(id)}
                      className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]"
                    />
                  </td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">{s.komoditas}</td>
                  <td className="pd-m px-2 py-3 text-xs font-semibold">{fmt(s.luas_ha)} Ha</td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-500 md:table-cell">
                    {s.min_lng != null && s.min_lat != null && s.max_lng != null && s.max_lat != null
                      ? `[${s.min_lng.toFixed(3)}, ${s.min_lat.toFixed(3)}] - [${s.max_lng.toFixed(3)}, ${s.max_lat.toFixed(3)}]`
                      : 'Poligon tersimpan'}
                  </td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => {
                        setSelectedItem(s);
                        setIsDetailModalOpen(true);
                      }}
                      onEdit={can('update', 'pertanian') ? () => handleOpenEdit(s) : undefined}
                      onDelete={
                        can('delete', 'pertanian')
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
        <Pager page={page} pages={pages} total={filtered.length} noun="lahan" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah Lahan Pertanian' : 'Edit Lahan Pertanian'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan Lahan' : 'Perbarui Lahan'}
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
          <div className="sm:col-span-2">
            <label htmlFor="prt-owner" className={LABEL}>
              Nama Pengelola / Pemilik Lahan {modalMode === 'edit' ? '(Opsional - dilindungi di API)' : ''}
            </label>
            <input
              id="prt-owner"
              type="text"
              value={formData.owner_name}
              onChange={(e) => setFormData({ ...formData, owner_name: e.target.value })}
              placeholder="Contoh: Kelompok Tani Makmur Aceh Besar"
              className={FIELD}
              required={modalMode === 'create'}
            />
            <FormFieldError errors={formValidationErrors.owner_name} />
          </div>
          <div>
            <label htmlFor="prt-commodity" className={LABEL}>Komoditas Utama</label>
            <input
              id="prt-commodity"
              type="text"
              value={formData.komoditas}
              onChange={(e) => setFormData({ ...formData, komoditas: e.target.value })}
              placeholder="Contoh: Kopi Arabika Gayo, Padi Sawah"
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.commodity} />
          </div>
          <div>
            <label htmlFor="prt-area" className={LABEL}>Luas Lahan (Ha)</label>
            <input
              id="prt-area"
              type="number"
              step="0.01"
              min={0.01}
              value={formData.luas_ha}
              onChange={(e) => setFormData({ ...formData, luas_ha: Number(e.target.value) })}
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.area_size} />
          </div>
          <div>
            <label htmlFor="prt-min-lng" className={LABEL}>Batas Min Longitude</label>
            <input
              id="prt-min-lng"
              type="number"
              step="0.0001"
              value={formData.min_lng}
              onChange={(e) => setFormData({ ...formData, min_lng: Number(e.target.value) })}
              className={FIELD}
            />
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
              variant="dashboard"
            />
          </div>
          <div>
            <label htmlFor="prt-max-lng" className={LABEL}>Batas Max Longitude</label>
            <input
              id="prt-max-lng"
              type="number"
              step="0.0001"
              value={formData.max_lng}
              onChange={(e) => setFormData({ ...formData, max_lng: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="prt-min-lat" className={LABEL}>Batas Min Latitude</label>
            <input
              id="prt-min-lat"
              type="number"
              step="0.0001"
              value={formData.min_lat}
              onChange={(e) => setFormData({ ...formData, min_lat: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="prt-max-lat" className={LABEL}>Batas Max Latitude</label>
            <input
              id="prt-max-lat"
              type="number"
              step="0.0001"
              value={formData.max_lat}
              onChange={(e) => setFormData({ ...formData, max_lat: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.location} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteModalOpen}
        onClose={() => setIsDeleteModalOpen(false)}
        title="Konfirmasi Hapus Lahan Pertanian"
        confirmVariant="danger"
        confirmText="Hapus Sekarang"
        isLoading={isSubmitting}
        onConfirm={handleDeleteConfirm}
      >
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus lahan komoditas{' '}
          <strong className="text-[#141414]">{selectedItem?.komoditas}</strong>? Tindakan ini tidak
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
        title="Rincian Lahan Pertanian"
        cancelText="Tutup"
      >
        {selectedItem && (
          <div className="space-y-3 text-xs">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.komoditas}</h4>
              <p className="text-neutral-500">Data pemilik disembunyikan untuk privasi</p>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="rounded-xl border border-[#e8e6e1] p-2.5">
                <span className="text-[11px] text-neutral-500">Luas Area</span>
                <p className="pd-m mt-0.5 font-medium text-[#141414]">{fmt(selectedItem.luas_ha)} Ha</p>
              </div>
              <div className="rounded-xl border border-[#e8e6e1] p-2.5">
                <span className="text-[11px] text-neutral-500">Koordinat Bbox</span>
                <p className="pd-m mt-0.5 font-medium text-[#141414]">
                  {selectedItem.min_lng != null && selectedItem.min_lat != null
                    ? `${selectedItem.min_lng.toFixed(3)}, ${selectedItem.min_lat.toFixed(3)}`
                    : 'Tersimpan di PostGIS'}
                </p>
              </div>
            </div>
          </div>
        )}
      </Modal>

      <SectorReadinessPanel sector="pertanian" title="Kesiapan Data dan Model Pertanian" />

      <SectorMlPanel sector="pertanian" title="Hasil Model ML Pertanian" />
    </div>
  );
}
