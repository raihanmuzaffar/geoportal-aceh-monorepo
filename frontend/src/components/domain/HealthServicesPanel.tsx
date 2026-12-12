import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, Plus, Search } from 'lucide-react';
import {
  kesehatanService,
  type HealthServiceItem,
} from '../../services/kesehatanService';
import type { FaskesItem } from '../../services/types';
import type { RegionFilterSelection } from '../../services/regionService';
import { formatRegionBadge } from '../../services/regionService';
import { useRBAC } from '../../utils/rbac';
import {
  extractLaravelValidationErrors,
  sanitizeErrorMessage,
} from '../../utils/formatters';
import { FIELD, LABEL } from '../ui/dashboardKitUtils';
import ErrorState from '../ui/ErrorState';
import FormFieldError from '../ui/FormFieldError';
import Modal from '../ui/Modal';
import { Pager, Panel, RowActions } from '../ui/DashboardKit';

interface HealthServicesPanelProps {
  facilities: FaskesItem[];
  regionFilter: RegionFilterSelection;
}

export default function HealthServicesPanel({ facilities, regionFilter }: HealthServicesPanelProps) {
  const { can } = useRBAC();
  const [items, setItems] = useState<HealthServiceItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [facilityFilter, setFacilityFilter] = useState<number | ''>('');
  const [search, setSearch] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [selected, setSelected] = useState<HealthServiceItem | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [formData, setFormData] = useState({
    health_facility_id: facilities[0]?.id ?? 0,
    kode_layanan: '',
    jenis_layanan: '',
    keterangan: '',
    status_aktif: true,
  });

  const loadServices = useCallback(async () => {
    setIsLoading(true);
    setError(null);
    try {
      const res = await kesehatanService.listHealthServices({
        page,
        per_page: 5,
        health_facility_id: facilityFilter,
        search,
        region: regionFilter,
      });
      if (res.schemaNotReady) {
        setError('Schema basis data layanan kesehatan belum tersedia. Tabel layanan kesehatan belum dibuat oleh migrasi.');
        setItems([]);
        setPages(1);
        setTotal(0);
      } else {
        setItems(res.items);
        setPages(Math.max(1, res.meta.last_page));
        setTotal(res.meta.total);
      }
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat layanan kesehatan'));
    } finally {
      setIsLoading(false);
    }
  }, [page, facilityFilter, search, regionFilter]);

  useEffect(() => {
    void loadServices();
  }, [loadServices]);

  const handleOpenCreate = () => {
    setMode('create');
    setSelected(null);
    setValErrors({});
    setGeneralError(null);
    const activeFacility = facilities.find((f) => f.status_aktif !== false) ?? facilities[0];
    setFormData({
      health_facility_id: activeFacility?.id ?? 0,
      kode_layanan: '',
      jenis_layanan: '',
      keterangan: '',
      status_aktif: true,
    });
    setIsFormOpen(true);
  };

  const handleOpenEdit = (item: HealthServiceItem) => {
    setMode('edit');
    setSelected(item);
    setValErrors({});
    setGeneralError(null);
    setFormData({
      health_facility_id: item.health_facility_id,
      kode_layanan: item.kode_layanan ?? '',
      jenis_layanan: item.jenis_layanan,
      keterangan: item.keterangan ?? '',
      status_aktif: Boolean(item.status_aktif),
    });
    setIsFormOpen(true);
  };

  const handleSubmit = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.health_facility_id) errors.health_facility_id = ['Fasilitas kesehatan wajib dipilih.'];
    if (!formData.jenis_layanan.trim()) errors.jenis_layanan = ['Jenis layanan wajib diisi.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload = {
        health_facility_id: Number(formData.health_facility_id),
        kode_layanan: formData.kode_layanan.trim() || null,
        jenis_layanan: formData.jenis_layanan.trim(),
        keterangan: formData.keterangan.trim() || null,
        status_aktif: formData.status_aktif,
      };
      if (mode === 'create') {
        await kesehatanService.createHealthService(payload);
      } else if (selected) {
        await kesehatanService.updateHealthService(selected.id, payload);
      }
      setIsFormOpen(false);
      await loadServices();
    } catch (err: unknown) {
      const extracted = extractLaravelValidationErrors(err);
      if (Object.keys(extracted).length > 0) setValErrors(extracted);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan layanan kesehatan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await kesehatanService.deleteHealthService(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadServices();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus layanan kesehatan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <>
      <Panel
        title="Daftar Layanan Kesehatan Fasilitas (Tanpa PII Pasien)"
        delay={400}
        right={
          <div className="flex flex-wrap items-center gap-2">
            <select
              value={facilityFilter}
              onChange={(e) => {
                setFacilityFilter(e.target.value ? Number(e.target.value) : '');
                setPage(1);
              }}
              aria-label="Filter fasilitas layanan kesehatan"
              className="min-h-[36px] rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-[#141414]"
            >
              <option value="">Semua fasilitas</option>
              {facilities.map((f) => (
                <option key={f.id} value={f.id}>
                  {f.nama_faskes} {f.status_aktif === false ? '(Nonaktif)' : ''}
                </option>
              ))}
            </select>
            <label className="flex min-h-[36px] w-44 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-52">
              <Search className="h-3.5 w-3.5" aria-hidden="true" />
              <input
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  setPage(1);
                }}
                placeholder="Cari layanan kesehatan..."
                aria-label="Cari layanan kesehatan"
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {can('create', 'kesehatan') && (
              <button
                type="button"
                disabled={facilities.length === 0}
                onClick={handleOpenCreate}
                className="flex min-h-[44px] items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0] disabled:opacity-50"
              >
                <Plus className="h-3.5 w-3.5" aria-hidden="true" /> Tambah Layanan
              </button>
            )}
          </div>
        }
      >
        {error && (
          <div className="p-3">
            <ErrorState error={error} onRetry={loadServices} isRetrying={isLoading} />
          </div>
        )}
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="pd-m border-b border-[#e8e6e1] text-[10px] uppercase text-neutral-500">
                <th className="px-4 py-2.5 font-normal">Kode</th>
                <th className="px-2 py-2.5 font-normal">Jenis Layanan</th>
                <th className="px-2 py-2.5 font-normal">Fasilitas Kesehatan</th>
                <th className="hidden px-2 py-2.5 font-normal md:table-cell">Wilayah</th>
                <th className="px-2 py-2.5 font-normal">Status</th>
                <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
              </tr>
            </thead>
            <tbody>
              {isLoading && items.length === 0 && (
                <tr>
                  <td colSpan={6} className="px-4 py-8 text-center text-xs text-neutral-500">
                    Memuat daftar layanan kesehatan...
                  </td>
                </tr>
              )}
              {!isLoading && items.length === 0 && (
                <tr>
                  <td colSpan={6} className="px-4 py-8 text-center text-xs text-neutral-500">
                    Belum ada layanan kesehatan tercatat pada fasilitas yang dipilih.
                  </td>
                </tr>
              )}
              {items.map((svc) => (
                <tr key={svc.id} className="border-b border-[#efeeeb] last:border-0 hover:bg-[#faf9f7]">
                  <td className="pd-m px-4 py-3 text-xs text-neutral-600">{svc.kode_layanan || '-'}</td>
                  <td className="px-2 py-3 font-medium text-[#141414]">
                    {svc.jenis_layanan}
                    {svc.keterangan && (
                      <span className="block text-[11px] font-normal text-neutral-500">{svc.keterangan}</span>
                    )}
                  </td>
                  <td className="px-2 py-3 text-xs text-neutral-700">
                    {svc.health_facility?.name ?? `#${svc.health_facility_id}`}
                    {svc.health_facility?.status_aktif === false && (
                      <span className="ml-1.5 text-[10px] font-medium text-amber-700">(Faskes Nonaktif)</span>
                    )}
                  </td>
                  <td className="hidden px-2 py-3 text-xs text-neutral-600 md:table-cell">
                    {formatRegionBadge(svc.health_facility?.region)}
                  </td>
                  <td className="px-2 py-3 text-xs">
                    <span
                      className={`inline-block rounded-full border px-2 py-0.5 text-[11px] font-medium ${
                        svc.status_aktif
                          ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                          : 'border-neutral-200 bg-neutral-100 text-neutral-600'
                      }`}
                    >
                      {svc.status_aktif ? 'Aktif' : 'Nonaktif'}
                    </span>
                  </td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => {
                        setSelected(svc);
                        setIsDetailOpen(true);
                      }}
                      onEdit={can('update', 'kesehatan') ? () => handleOpenEdit(svc) : undefined}
                      onDelete={
                        can('delete', 'kesehatan')
                          ? () => {
                              setSelected(svc);
                              setDeleteError(null);
                              setIsDeleteOpen(true);
                            }
                          : undefined
                      }
                    />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <Pager page={page} pages={pages} total={total} noun="layanan" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={mode === 'create' ? 'Tambah Layanan Kesehatan' : 'Edit Layanan Kesehatan'}
        onConfirm={handleSubmit}
        confirmText={mode === 'create' ? 'Simpan Layanan' : 'Perbarui Layanan'}
        isLoading={isSubmitting}
        maxWidth="md"
      >
        {generalError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-500" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="space-y-4">
          <div>
            <label htmlFor="lyn-faskes" className={LABEL}>Fasilitas Kesehatan</label>
            <select
              id="lyn-faskes"
              value={formData.health_facility_id}
              onChange={(e) => setFormData({ ...formData, health_facility_id: Number(e.target.value) })}
              className={FIELD}
            >
              <option value={0}>Pilih fasilitas kesehatan...</option>
              {facilities.map((f) => (
                <option key={f.id} value={f.id}>
                  {f.nama_faskes} ({f.jenis}){f.status_aktif === false ? ' [Nonaktif]' : ''}
                </option>
              ))}
            </select>
            <FormFieldError errors={valErrors.health_facility_id} />
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <label htmlFor="lyn-kode" className={LABEL}>Kode Layanan (Opsional)</label>
              <input
                id="lyn-kode"
                type="text"
                value={formData.kode_layanan}
                onChange={(e) => setFormData({ ...formData, kode_layanan: e.target.value })}
                placeholder="Contoh: UGD-24J"
                className={FIELD}
              />
              <FormFieldError errors={valErrors.kode_layanan} />
            </div>
            <div>
              <label htmlFor="lyn-jenis" className={LABEL}>Jenis Layanan</label>
              <input
                id="lyn-jenis"
                type="text"
                value={formData.jenis_layanan}
                onChange={(e) => setFormData({ ...formData, jenis_layanan: e.target.value })}
                placeholder="Contoh: IGD 24 Jam, Poli KIA"
                className={FIELD}
                required
              />
              <FormFieldError errors={valErrors.jenis_layanan} />
            </div>
          </div>
          <div>
            <label htmlFor="lyn-ket" className={LABEL}>Keterangan (Tanpa Data Pasien/PII)</label>
            <textarea
              id="lyn-ket"
              rows={2}
              value={formData.keterangan}
              onChange={(e) => setFormData({ ...formData, keterangan: e.target.value })}
              className={FIELD}
            />
          </div>
          <label className="inline-flex min-h-[44px] items-center gap-2 text-xs font-medium text-neutral-700">
            <input
              type="checkbox"
              checked={formData.status_aktif}
              onChange={(e) => setFormData({ ...formData, status_aktif: e.target.checked })}
              className="h-4 w-4 rounded border-neutral-300 accent-[#141414]"
            />
            Layanan berstatus aktif
          </label>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Layanan Kesehatan"
        confirmVariant="danger"
        confirmText="Hapus"
        isLoading={isSubmitting}
        onConfirm={handleDelete}
      >
        <p className="text-sm text-neutral-700">
          Hapus layanan <strong>{selected?.jenis_layanan}</strong> dari{' '}
          <strong>{selected?.health_facility?.name}</strong>?
        </p>
        {deleteError && (
          <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
            {deleteError}
          </p>
        )}
      </Modal>

      <Modal
        isOpen={isDetailOpen}
        onClose={() => setIsDetailOpen(false)}
        title="Rincian Layanan Kesehatan"
        cancelText="Tutup"
      >
        {selected && (
          <div className="space-y-2 text-xs text-neutral-700">
            <p><strong>Jenis Layanan:</strong> {selected.jenis_layanan}</p>
            <p><strong>Kode Layanan:</strong> {selected.kode_layanan || '-'}</p>
            <p><strong>Fasilitas:</strong> {selected.health_facility?.name ?? '-'}</p>
            <p><strong>Status:</strong> {selected.status_aktif ? 'Aktif' : 'Nonaktif'}</p>
            <p><strong>Keterangan:</strong> {selected.keterangan || '-'}</p>
          </div>
        )}
      </Modal>
    </>
  );
}
