import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, Plus, Search } from 'lucide-react';
import {
  pendidikanService,
  type EducationLevelItem,
} from '../../services/pendidikanService';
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

interface EducationLevelPanelProps {
  onLevelsChanged?: () => void;
}

export default function EducationLevelPanel({ onLevelsChanged }: EducationLevelPanelProps) {
  const { isAdmin } = useRBAC();
  const [items, setItems] = useState<EducationLevelItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [selected, setSelected] = useState<EducationLevelItem | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [formData, setFormData] = useState({
    kode_jenjang: '',
    nama_jenjang: '',
    keterangan: '',
    status_aktif: true,
    urutan: 1,
  });

  const loadLevels = useCallback(async () => {
    setIsLoading(true);
    setError(null);
    try {
      const res = await pendidikanService.listEducationLevels({
        page,
        per_page: 5,
        search,
      });
      if (res.schemaNotReady) {
        setError('Schema basis data belum tersedia. Tabel master jenjang pendidikan belum dibuat oleh migrasi.');
        setItems([]);
        setPages(1);
        setTotal(0);
      } else {
        setItems(res.items);
        setPages(Math.max(1, res.meta.last_page));
        setTotal(res.meta.total);
      }
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat master jenjang pendidikan'));
    } finally {
      setIsLoading(false);
    }
  }, [page, search]);

  useEffect(() => {
    void loadLevels();
  }, [loadLevels]);

  const handleOpenCreate = () => {
    setMode('create');
    setSelected(null);
    setValErrors({});
    setGeneralError(null);
    setFormData({
      kode_jenjang: '',
      nama_jenjang: '',
      keterangan: '',
      status_aktif: true,
      urutan: 1,
    });
    setIsFormOpen(true);
  };

  const handleOpenEdit = (item: EducationLevelItem) => {
    setMode('edit');
    setSelected(item);
    setValErrors({});
    setGeneralError(null);
    setFormData({
      kode_jenjang: item.kode_jenjang,
      nama_jenjang: item.nama_jenjang,
      keterangan: item.keterangan ?? '',
      status_aktif: Boolean(item.status_aktif),
      urutan: item.urutan ?? 0,
    });
    setIsFormOpen(true);
  };

  const handleSubmit = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.kode_jenjang.trim()) errors.kode_jenjang = ['Kode jenjang wajib diisi.'];
    if (!formData.nama_jenjang.trim()) errors.nama_jenjang = ['Nama jenjang wajib diisi.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload = {
        kode_jenjang: formData.kode_jenjang.trim().toUpperCase(),
        nama_jenjang: formData.nama_jenjang.trim(),
        keterangan: formData.keterangan.trim() || null,
        status_aktif: formData.status_aktif,
        urutan: Math.max(0, Math.round(Number(formData.urutan) || 0)),
      };
      if (mode === 'create') {
        await pendidikanService.createEducationLevel(payload);
      } else if (selected) {
        await pendidikanService.updateEducationLevel(selected.id, payload);
      }
      setIsFormOpen(false);
      await loadLevels();
      onLevelsChanged?.();
    } catch (err: unknown) {
      const extracted = extractLaravelValidationErrors(err);
      if (Object.keys(extracted).length > 0) setValErrors(extracted);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan master jenjang pendidikan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await pendidikanService.deleteEducationLevel(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadLevels();
      onLevelsChanged?.();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus jenjang pendidikan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <>
      <Panel
        title="Master Jenjang Pendidikan"
        delay={380}
        right={
          <div className="flex flex-wrap items-center gap-2">
            <label className="flex min-h-[36px] w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" aria-hidden="true" />
              <input
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  setPage(1);
                }}
                placeholder="Cari kode atau nama jenjang..."
                aria-label="Cari master jenjang pendidikan"
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {isAdmin && (
              <button
                type="button"
                onClick={handleOpenCreate}
                className="flex min-h-[44px] items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]"
              >
                <Plus className="h-3.5 w-3.5" aria-hidden="true" /> Tambah Jenjang
              </button>
            )}
          </div>
        }
      >
        {error && (
          <div className="p-3">
            <ErrorState error={error} onRetry={loadLevels} isRetrying={isLoading} />
          </div>
        )}
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="pd-m border-b border-[#e8e6e1] text-[10px] uppercase text-neutral-500">
                <th className="px-4 py-2.5 font-normal">Kode</th>
                <th className="px-2 py-2.5 font-normal">Nama Jenjang</th>
                <th className="hidden px-2 py-2.5 font-normal md:table-cell">Keterangan</th>
                <th className="px-2 py-2.5 font-normal">Status</th>
                <th className="px-2 py-2.5 font-normal">Sekolah</th>
                <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
              </tr>
            </thead>
            <tbody>
              {isLoading && items.length === 0 && (
                <tr>
                  <td colSpan={6} className="px-4 py-8 text-center text-xs text-neutral-500">
                    Memuat master jenjang pendidikan...
                  </td>
                </tr>
              )}
              {!isLoading && items.length === 0 && (
                <tr>
                  <td colSpan={6} className="px-4 py-8 text-center text-xs text-neutral-500">
                    Belum ada master jenjang pendidikan terdaftar di server.
                  </td>
                </tr>
              )}
              {items.map((lvl) => (
                <tr key={lvl.id} className="border-b border-[#efeeeb] last:border-0 hover:bg-[#faf9f7]">
                  <td className="pd-m px-4 py-3 text-xs font-semibold text-[#141414]">{lvl.kode_jenjang}</td>
                  <td className="px-2 py-3 font-medium text-[#141414]">{lvl.nama_jenjang}</td>
                  <td className="hidden px-2 py-3 text-xs text-neutral-600 md:table-cell">{lvl.keterangan || '-'}</td>
                  <td className="px-2 py-3 text-xs">
                    <span
                      className={`inline-block rounded-full border px-2 py-0.5 text-[11px] font-medium ${
                        lvl.status_aktif
                          ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                          : 'border-neutral-200 bg-neutral-100 text-neutral-600'
                      }`}
                    >
                      {lvl.status_aktif ? 'Aktif' : 'Nonaktif'}
                    </span>
                  </td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-700">{lvl.schools_count ?? 0}</td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => {
                        setSelected(lvl);
                        setIsDetailOpen(true);
                      }}
                      onEdit={isAdmin ? () => handleOpenEdit(lvl) : undefined}
                      onDelete={
                        isAdmin
                          ? () => {
                              setSelected(lvl);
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
        <Pager page={page} pages={pages} total={total} noun="jenjang" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={mode === 'create' ? 'Tambah Master Jenjang Pendidikan' : 'Edit Master Jenjang Pendidikan'}
        onConfirm={handleSubmit}
        confirmText={mode === 'create' ? 'Simpan Jenjang' : 'Perbarui Jenjang'}
        isLoading={isSubmitting}
        maxWidth="md"
      >
        {generalError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-500" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="jnj-kode" className={LABEL}>Kode Jenjang</label>
            <input
              id="jnj-kode"
              type="text"
              value={formData.kode_jenjang}
              onChange={(e) => setFormData({ ...formData, kode_jenjang: e.target.value })}
              placeholder="Contoh: SD, SMP, SMA, SMK"
              className={FIELD}
              required
            />
            <FormFieldError errors={valErrors.kode_jenjang} />
          </div>
          <div>
            <label htmlFor="jnj-urutan" className={LABEL}>Urutan Tampil</label>
            <input
              id="jnj-urutan"
              type="number"
              min={0}
              value={formData.urutan}
              onChange={(e) => setFormData({ ...formData, urutan: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="jnj-nama" className={LABEL}>Nama Jenjang</label>
            <input
              id="jnj-nama"
              type="text"
              value={formData.nama_jenjang}
              onChange={(e) => setFormData({ ...formData, nama_jenjang: e.target.value })}
              placeholder="Contoh: Sekolah Menengah Atas"
              className={FIELD}
              required
            />
            <FormFieldError errors={valErrors.nama_jenjang} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="jnj-ket" className={LABEL}>Keterangan (Opsional)</label>
            <textarea
              id="jnj-ket"
              rows={2}
              value={formData.keterangan}
              onChange={(e) => setFormData({ ...formData, keterangan: e.target.value })}
              className={FIELD}
            />
          </div>
          <div className="sm:col-span-2">
            <label className="inline-flex min-h-[44px] items-center gap-2 text-xs font-medium text-neutral-700">
              <input
                type="checkbox"
                checked={formData.status_aktif}
                onChange={(e) => setFormData({ ...formData, status_aktif: e.target.checked })}
                className="h-4 w-4 rounded border-neutral-300 accent-[#141414]"
              />
              Jenjang berstatus aktif
            </label>
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Master Jenjang"
        confirmVariant="danger"
        confirmText="Hapus"
        isLoading={isSubmitting}
        onConfirm={handleDelete}
      >
        <p className="text-sm text-neutral-700">
          Hapus jenjang <strong>{selected?.nama_jenjang}</strong> ({selected?.kode_jenjang})? Jenjang yang masih dirujuk oleh sekolah tidak dapat dihapus.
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
        title="Detail Jenjang Pendidikan"
        cancelText="Tutup"
      >
        {selected && (
          <div className="space-y-2 text-xs text-neutral-700">
            <p><strong>Kode:</strong> {selected.kode_jenjang}</p>
            <p><strong>Nama:</strong> {selected.nama_jenjang}</p>
            <p><strong>Status:</strong> {selected.status_aktif ? 'Aktif' : 'Nonaktif'}</p>
            <p><strong>Sekolah terhubung:</strong> {selected.schools_count ?? 0}</p>
            <p><strong>Keterangan:</strong> {selected.keterangan || '-'}</p>
          </div>
        )}
      </Modal>
    </>
  );
}
