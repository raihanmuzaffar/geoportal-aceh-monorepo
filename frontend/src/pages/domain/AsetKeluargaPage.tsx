import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, Download, Layers, Plus, Search } from 'lucide-react';
import {
  downloadCsvBlob,
  socialProtectionService,
  type FamilyAssetItem,
} from '../../services/socialProtectionService';
import { formatRegionBadge, type RegionFilterSelection } from '../../services/regionService';
import { useRBAC } from '../../utils/rbac';
import {
  extractLaravelValidationErrors,
  formatNullableNumber,
  sanitizeErrorMessage,
} from '../../utils/formatters';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import ErrorState from '../../components/ui/ErrorState';
import FormFieldError from '../../components/ui/FormFieldError';
import Modal from '../../components/ui/Modal';
import { DashboardStyles, Pager, Panel, RowActions } from '../../components/ui/DashboardKit';
import { FIELD, LABEL } from '../../components/ui/dashboardKitUtils';

const CATEGORIES = ['Properti', 'Kendaraan', 'Lahan', 'Ternak', 'Peralatan Usaha', 'Aset Produktif Lainnya'];
const OWNERSHIP = ['Milik Sendiri', 'Bersama/Warisan', 'Sewa/Kredit', 'Hak Pakai'];

export default function AsetKeluargaPage() {
  const { can } = useRBAC();
  const canWrite = can('create', 'aset_keluarga');
  const canDelete = can('delete', 'aset_keluarga');

  const [items, setItems] = useState<FamilyAssetItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [categoryFilter, setCategoryFilter] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [isHistoryOpen, setIsHistoryOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);

  const [selected, setSelected] = useState<FamilyAssetItem | null>(null);
  const [detailData, setDetailData] = useState<FamilyAssetItem | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');

  const [formData, setFormData] = useState({
    keluarga_id: '',
    kode_aset: '',
    nama_aset: '',
    kategori: 'Properti',
    jumlah: '1',
    nilai_estimasi: '',
    status_kepemilikan: 'Milik Sendiri',
    tanggal_pendataan: new Date().toISOString().slice(0, 10),
    sumber_data: '',
    keterangan_terbatas: '',
  });

  const [histForm, setHistForm] = useState({
    jenis_perubahan: 'pembaruan_nilai',
    spesifikasi_ringkas: '',
    jumlah_sesudah: '',
    nilai_sesudah: '',
    tanggal_pencatatan: new Date().toISOString().slice(0, 10),
    sumber_data: '',
  });

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const loadList = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await socialProtectionService.listAssets({
        page,
        per_page: 10,
        search,
        kategori: categoryFilter,
        region: regionFilter,
      });
      setItems(res.items);
      setPages(Math.max(1, res.meta.last_page));
      setTotal(res.meta.total);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat data aset keluarga'));
    } finally {
      setLoading(false);
    }
  }, [page, search, categoryFilter, regionFilter]);

  useEffect(() => {
    void loadList();
  }, [loadList]);

  const openCreate = () => {
    setMode('create');
    setSelected(null);
    setFormData({
      keluarga_id: '',
      kode_aset: '',
      nama_aset: '',
      kategori: 'Properti',
      jumlah: '1',
      nilai_estimasi: '',
      status_kepemilikan: 'Milik Sendiri',
      tanggal_pendataan: new Date().toISOString().slice(0, 10),
      sumber_data: '',
      keterangan_terbatas: '',
    });
    setValErrors({});
    setGeneralError(null);
    setIsFormOpen(true);
  };

  const openEdit = async (item: FamilyAssetItem) => {
    setMode('edit');
    setSelected(item);
    setValErrors({});
    setGeneralError(null);
    try {
      const full = await socialProtectionService.getAsset(item.id, true);
      setFormData({
        keluarga_id: String(full.keluarga_id),
        kode_aset: full.kode_aset,
        nama_aset: full.nama_aset,
        kategori: full.kategori,
        jumlah: String(full.jumlah),
        nilai_estimasi: full.nilai_estimasi !== null ? String(full.nilai_estimasi) : '',
        status_kepemilikan: full.status_kepemilikan,
        tanggal_pendataan: full.tanggal_pendataan ?? new Date().toISOString().slice(0, 10),
        sumber_data: full.sumber_data,
        keterangan_terbatas: full.keterangan_terbatas ?? '',
      });
      setIsFormOpen(true);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat detail aset'));
    }
  };

  const openDetail = async (item: FamilyAssetItem) => {
    setSelected(item);
    setDetailData(item);
    setIsDetailOpen(true);
    try {
      setDetailData(await socialProtectionService.getAsset(item.id, true));
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal membuka detail aset'));
    }
  };

  const handleSubmit = async () => {
    const errors: Record<string, string[]> = {};
    if (mode === 'create' && !formData.keluarga_id.trim()) errors.keluarga_id = ['ID keluarga wajib diisi.'];
    if (!formData.kode_aset.trim()) errors.kode_aset = ['Kode aset wajib diisi.'];
    if (!formData.nama_aset.trim()) errors.nama_aset = ['Nama aset wajib diisi.'];
    if (!formData.sumber_data.trim()) errors.sumber_data = ['Sumber data wajib diisi.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload: Record<string, unknown> = {
        ...(mode === 'create' ? { keluarga_id: Number(formData.keluarga_id) } : {}),
        kode_aset: formData.kode_aset.trim(),
        nama_aset: formData.nama_aset.trim(),
        kategori: formData.kategori,
        jumlah: Number(formData.jumlah),
        nilai_estimasi: formData.nilai_estimasi.trim() !== '' ? Number(formData.nilai_estimasi) : null,
        status_kepemilikan: formData.status_kepemilikan,
        tanggal_pendataan: formData.tanggal_pendataan,
        sumber_data: formData.sumber_data.trim(),
        keterangan_terbatas: formData.keterangan_terbatas.trim() || null,
      };
      if (mode === 'create') {
        await socialProtectionService.createAsset(payload);
      } else if (selected) {
        await socialProtectionService.updateAsset(selected.id, payload);
      }
      setIsFormOpen(false);
      await loadList();
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan aset keluarga'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleRecordDetail = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      await socialProtectionService.recordAssetDetail(selected.id, {
        jenis_perubahan: histForm.jenis_perubahan,
        spesifikasi_ringkas: histForm.spesifikasi_ringkas.trim() || null,
        jumlah_sesudah: histForm.jumlah_sesudah.trim() !== '' ? Number(histForm.jumlah_sesudah) : null,
        nilai_sesudah: histForm.nilai_sesudah.trim() !== '' ? Number(histForm.nilai_sesudah) : null,
        tanggal_pencatatan: histForm.tanggal_pencatatan,
        sumber_data: histForm.sumber_data.trim(),
      });
      setIsHistoryOpen(false);
      await loadList();
      if (isDetailOpen) {
        setDetailData(await socialProtectionService.getAsset(selected.id, true));
      }
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal mencatat detail aset'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await socialProtectionService.deleteAsset(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadList();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus aset keluarga'));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <div className="pd mx-auto max-w-7xl space-y-6 bg-[#F5F8FA] p-1 pb-12 text-[#12304A]">
      <DashboardStyles />

      <div className="flex flex-col gap-3 rounded-2xl border border-[#D4E2EC] bg-white px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <p className="pd-m text-[11px] font-semibold uppercase tracking-wider text-[#0E6D6E]">
            Inventaris Sosial Ekonomi Non-Publik
          </p>
          <h1 className="text-2xl font-semibold tracking-tight text-[#12304A]">
            Manajemen Aset Keluarga & Detail Histori
          </h1>
          <p className="mt-0.5 text-sm text-[#39556E]">
            Nilai estimasi bersifat opsional (nullable jika belum diketahui) dan tidak pernah dipakai sebagai penentu otomatis bantuan sosial maupun fitur individu ML.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() =>
              void socialProtectionService
                .exportAssetsCsv(regionFilter)
                .then((b) => downloadCsvBlob(b, 'rekap-aset-keluarga-teranonimasi.csv'))
                .catch((err) => setError(sanitizeErrorMessage(err, 'Gagal mengekspor data aset')))
            }
            className="inline-flex min-h-[42px] items-center gap-2 rounded-lg border border-[#12304A] bg-white px-4 text-sm font-medium text-[#12304A] hover:bg-[#EDF3F7]"
          >
            <Download className="h-4 w-4" /> Export Anonim
          </button>
          {canWrite && (
            <button
              type="button"
              onClick={openCreate}
              className="inline-flex min-h-[42px] items-center gap-2 rounded-lg bg-[#12304A] px-4 text-sm font-medium text-white hover:bg-[#0B2236]"
            >
              <Plus className="h-4 w-4" /> Tambah Aset
            </button>
          )}
        </div>
      </div>

      {error && <ErrorState title="Gagal Memuat Aset Keluarga" message={error} onRetry={() => void loadList()} />}

      <Panel title={`Daftar Aset Keluarga (${total} entri)`}>
        <div className="space-y-3 border-b border-[#e8e6e1] p-4">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div className="relative flex-1 sm:max-w-sm">
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
              <input
                type="search"
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  setPage(1);
                }}
                placeholder="Cari kode aset atau nama aset..."
                className="min-h-[40px] w-full rounded-lg border border-[#cbd5e1] bg-white pl-9 pr-3 text-sm text-[#12304A]"
              />
            </div>
            <select
              value={categoryFilter}
              onChange={(e) => {
                setCategoryFilter(e.target.value);
                setPage(1);
              }}
              aria-label="Filter kategori aset"
              className="min-h-[40px] rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm text-[#12304A]"
            >
              <option value="">Semua Kategori</option>
              {CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
            </select>
          </div>
          <CascadingRegionFilter
            value={regionFilter}
            onChange={(next) => {
              setRegionFilter(next);
              setPage(1);
            }}
            variant="dashboard"
          />
        </div>

        {loading ? (
          <div className="p-8 text-center text-sm text-[#39556E]">Memuat data aset keluarga...</div>
        ) : items.length === 0 ? (
          <div className="p-10 text-center text-sm text-[#39556E]">Belum ada data aset keluarga pada filter ini.</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-[#e8e6e1] bg-[#F5F8FA] text-[12px] font-semibold text-[#12304A]">
                <tr>
                  <th className="px-4 py-3">Kode & Nama Aset</th>
                  <th className="px-3 py-3">Kategori & Jumlah</th>
                  <th className="px-3 py-3">Keluarga & Wilayah</th>
                  <th className="px-3 py-3">Estimasi Nilai</th>
                  <th className="px-4 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#eef2f6]">
                {items.map((a) => (
                  <tr key={a.id} className="hover:bg-[#F5F8FA]">
                    <td className="px-4 py-3 text-xs">
                      <p className="pd-m font-medium text-[#12304A]">{a.kode_aset}</p>
                      <p className="text-[#39556E]">{a.nama_aset}</p>
                    </td>
                    <td className="px-3 py-3 text-xs">
                      <span className="inline-flex rounded-full border border-[#D4E2EC] bg-[#F5F8FA] px-2.5 py-0.5 font-medium text-[#12304A]">
                        {a.kategori}
                      </span>
                      <p className="mt-1 text-[#39556E]">
                        {formatNullableNumber(a.jumlah)} unit ({a.status_kepemilikan})
                      </p>
                    </td>
                    <td className="px-3 py-3 text-xs text-[#39556E]">
                      <div>{a.keluarga?.kode_keluarga ?? `Keluarga #${a.keluarga_id}`}</div>
                      <div>{formatRegionBadge(a.keluarga?.region)}</div>
                    </td>
                    <td className="px-3 py-3 text-xs text-[#39556E]">
                      {a.has_nilai_estimasi ? 'Tersedia di detail teraudit' : 'Belum dinilai'}
                    </td>
                    <td className="px-4 py-3 text-right">
                      <RowActions
                        onView={() => void openDetail(a)}
                        onEdit={canWrite ? () => void openEdit(a) : undefined}
                        onDelete={
                          canDelete
                            ? () => {
                                setSelected(a);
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
        )}
        <Pager page={page} pages={pages} total={total} noun="aset" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={mode === 'create' ? 'Tambah Aset Keluarga' : 'Edit Aset Keluarga'}
        onConfirm={() => void handleSubmit()}
        confirmText={mode === 'create' ? 'Simpan Aset' : 'Simpan Perubahan'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        {generalError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          {mode === 'create' && (
            <div>
              <label htmlFor="ast-kel" className={LABEL}>ID Keluarga</label>
              <input
                id="ast-kel"
                type="number"
                value={formData.keluarga_id}
                onChange={(e) => setFormData({ ...formData, keluarga_id: e.target.value })}
                className={FIELD}
              />
              <FormFieldError errors={valErrors.keluarga_id} />
            </div>
          )}
          <div>
            <label htmlFor="ast-kode" className={LABEL}>Kode Aset</label>
            <input
              id="ast-kode"
              value={formData.kode_aset}
              onChange={(e) => setFormData({ ...formData, kode_aset: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.kode_aset} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ast-nama" className={LABEL}>Nama / Jenis Aset</label>
            <input
              id="ast-nama"
              value={formData.nama_aset}
              onChange={(e) => setFormData({ ...formData, nama_aset: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.nama_aset} />
          </div>
          <div>
            <label htmlFor="ast-kat" className={LABEL}>Kategori</label>
            <select
              id="ast-kat"
              value={formData.kategori}
              onChange={(e) => setFormData({ ...formData, kategori: e.target.value })}
              className={FIELD}
            >
              {CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="ast-own" className={LABEL}>Status Kepemilikan</label>
            <select
              id="ast-own"
              value={formData.status_kepemilikan}
              onChange={(e) => setFormData({ ...formData, status_kepemilikan: e.target.value })}
              className={FIELD}
            >
              {OWNERSHIP.map((o) => <option key={o} value={o}>{o}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="ast-jml" className={LABEL}>Jumlah</label>
            <input
              id="ast-jml"
              type="number"
              step="0.01"
              value={formData.jumlah}
              onChange={(e) => setFormData({ ...formData, jumlah: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="ast-val" className={LABEL}>Nilai Estimasi (Opsional / Biarkan Kosong)</label>
            <input
              id="ast-val"
              type="number"
              min="0"
              value={formData.nilai_estimasi}
              onChange={(e) => setFormData({ ...formData, nilai_estimasi: e.target.value })}
              placeholder="Kosongkan jika belum diketahui"
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="ast-tgl" className={LABEL}>Tanggal Pendataan</label>
            <input
              id="ast-tgl"
              type="date"
              value={formData.tanggal_pendataan}
              onChange={(e) => setFormData({ ...formData, tanggal_pendataan: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="ast-sumber" className={LABEL}>Sumber Data</label>
            <input
              id="ast-sumber"
              value={formData.sumber_data}
              onChange={(e) => setFormData({ ...formData, sumber_data: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.sumber_data} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ast-note" className={LABEL}>Keterangan Terbatas (Opsional, dienkripsi)</label>
            <input
              id="ast-note"
              value={formData.keterangan_terbatas}
              onChange={(e) => setFormData({ ...formData, keterangan_terbatas: e.target.value })}
              className={FIELD}
            />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDetailOpen}
        onClose={() => setIsDetailOpen(false)}
        title={`Detail & Histori Aset (${detailData?.kode_aset ?? ''})`}
        cancelText="Tutup"
        maxWidth="lg"
      >
        {detailData && (
          <div className="space-y-4 text-sm text-[#12304A]">
            <div className="flex items-start justify-between rounded-xl border border-[#D4E2EC] bg-[#F5F8FA] p-3">
              <div>
                <p className="font-semibold">{detailData.nama_aset} ({detailData.kategori})</p>
                <p className="text-xs text-[#39556E]">
                  Nilai estimasi: {detailData.nilai_estimasi !== null ? `Rp ${detailData.nilai_estimasi.toLocaleString('id-ID')}` : 'Belum dinilai / null'}
                </p>
              </div>
              {canWrite && (
                <button
                  type="button"
                  onClick={() => {
                    setSelected(detailData);
                    setValErrors({});
                    setGeneralError(null);
                    setIsHistoryOpen(true);
                  }}
                  className="inline-flex items-center gap-1 rounded-lg bg-[#0E5A82] px-3 py-1.5 text-xs font-medium text-white"
                >
                  <Layers className="h-3.5 w-3.5" /> Catat Perubahan Aset
                </button>
              )}
            </div>

            <div className="divide-y divide-[#eef2f6] rounded-xl border border-[#e8e6e1]">
              {(detailData.details ?? []).map((det) => (
                <div key={det.id} className="px-3 py-2 text-xs">
                  <div className="flex justify-between font-medium">
                    <span>{det.jenis_perubahan}</span>
                    <span>{det.tanggal_pencatatan}</span>
                  </div>
                  <p className="text-[#39556E]">{det.spesifikasi_ringkas ?? '-'}</p>
                </div>
              ))}
            </div>
          </div>
        )}
      </Modal>

      <Modal
        isOpen={isHistoryOpen}
        onClose={() => setIsHistoryOpen(false)}
        title="Catat Histori Perubahan Aset"
        onConfirm={() => void handleRecordDetail()}
        confirmText="Simpan Catatan"
        isLoading={isSubmitting}
      >
        {generalError && <p className="mb-3 text-xs text-rose-700">{generalError}</p>}
        <div className="space-y-3">
          <div>
            <label htmlFor="det-jenis" className={LABEL}>Jenis Perubahan</label>
            <select
              id="det-jenis"
              value={histForm.jenis_perubahan}
              onChange={(e) => setHistForm({ ...histForm, jenis_perubahan: e.target.value })}
              className={FIELD}
            >
              <option value="pembaruan_nilai">Pembaruan Nilai</option>
              <option value="perubahan_jumlah">Perubahan Jumlah</option>
              <option value="pelepasan">Pelepasan Aset</option>
            </select>
          </div>
          <div>
            <label htmlFor="det-spec" className={LABEL}>Spesifikasi Ringkas</label>
            <input
              id="det-spec"
              value={histForm.spesifikasi_ringkas}
              onChange={(e) => setHistForm({ ...histForm, spesifikasi_ringkas: e.target.value })}
              className={FIELD}
            />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label htmlFor="det-jml" className={LABEL}>Jumlah Baru (Opsional)</label>
              <input
                id="det-jml"
                type="number"
                step="0.01"
                value={histForm.jumlah_sesudah}
                onChange={(e) => setHistForm({ ...histForm, jumlah_sesudah: e.target.value })}
                className={FIELD}
              />
            </div>
            <div>
              <label htmlFor="det-val" className={LABEL}>Nilai Baru (Opsional)</label>
              <input
                id="det-val"
                type="number"
                value={histForm.nilai_sesudah}
                onChange={(e) => setHistForm({ ...histForm, nilai_sesudah: e.target.value })}
                className={FIELD}
              />
            </div>
          </div>
          <div>
            <label htmlFor="det-tgl" className={LABEL}>Tanggal Pencatatan</label>
            <input
              id="det-tgl"
              type="date"
              value={histForm.tanggal_pencatatan}
              onChange={(e) => setHistForm({ ...histForm, tanggal_pencatatan: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="det-src" className={LABEL}>Sumber Data</label>
            <input
              id="det-src"
              value={histForm.sumber_data}
              onChange={(e) => setHistForm({ ...histForm, sumber_data: e.target.value })}
              className={FIELD}
            />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Aset Keluarga"
        onConfirm={() => void handleDelete()}
        confirmText="Konfirmasi Hapus"
        confirmVariant="danger"
        isLoading={isSubmitting}
      >
        <p className="text-sm text-[#12304A]">
          Hapus aset <strong>{selected?.kode_aset}</strong> secara lunak?
        </p>
        {deleteError && <p className="mt-2 text-xs text-rose-700">{deleteError}</p>}
      </Modal>
    </div>
  );
}
