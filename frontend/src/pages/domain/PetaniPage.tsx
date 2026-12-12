import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, Download, Lock, Plus, Search, ShieldAlert } from 'lucide-react';
import {
  farmerService,
  type FarmerItem,
  type FarmerSummaryPayload,
} from '../../services/farmerService';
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
import { DashboardStyles, Kpi, Pager, Panel, RowActions } from '../../components/ui/DashboardKit';
import { FIELD, LABEL } from '../../components/ui/dashboardKitUtils';

export default function PetaniPage() {
  const { can, isAnalis } = useRBAC();
  const canReadPii = can('read', 'petani');
  const canWrite = can('create', 'petani');
  const canDelete = can('delete', 'petani');

  const [summary, setSummary] = useState<FarmerSummaryPayload | null>(null);
  const [summaryError, setSummaryError] = useState<string | null>(null);
  const [summaryLoading, setSummaryLoading] = useState(true);

  const [farmers, setFarmers] = useState<FarmerItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [listLoading, setListLoading] = useState(false);
  const [listError, setListError] = useState<string | null>(null);

  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [selected, setSelected] = useState<FarmerItem | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);
  const [exportNotice, setExportNotice] = useState<string | null>(null);

  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [formData, setFormData] = useState({
    kode_petani: '',
    nama_petani: '',
    kelompok_tani: '',
    status: 'aktif' as 'aktif' | 'nonaktif',
    catatan_terbatas: '',
  });

  const loadSummary = useCallback(async () => {
    setSummaryLoading(true);
    setSummaryError(null);
    try {
      setSummary(await farmerService.getSummary(regionFilter));
    } catch (err: unknown) {
      setSummaryError(sanitizeErrorMessage(err, 'Gagal memuat ringkasan data petani'));
    } finally {
      setSummaryLoading(false);
    }
  }, [regionFilter]);

  const loadList = useCallback(async () => {
    if (!canReadPii) return;
    setListLoading(true);
    setListError(null);
    try {
      const res = await farmerService.list({
        page,
        per_page: 10,
        search,
        region: regionFilter,
      });
      setFarmers(res.items);
      setPages(Math.max(1, res.meta.last_page));
      setTotal(res.meta.total);
    } catch (err: unknown) {
      setListError(sanitizeErrorMessage(err, 'Gagal memuat daftar data petani'));
    } finally {
      setListLoading(false);
    }
  }, [canReadPii, page, search, regionFilter]);

  useEffect(() => {
    void loadSummary();
  }, [loadSummary]);

  useEffect(() => {
    void loadList();
  }, [loadList]);

  const handleExportCsv = async () => {
    setExportNotice(null);
    try {
      const blob = await farmerService.downloadAnonymizedCsv(regionFilter);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'rekap-petani-teranonimasi.csv';
      a.click();
      URL.revokeObjectURL(url);
      setExportNotice('Ekspor rekap CSV teranonimasi berhasil diunduh (tanpa nama petani/PII).');
    } catch (err: unknown) {
      setExportNotice(sanitizeErrorMessage(err, 'Gagal mengekspor data teranonimasi'));
    }
  };

  const openCreate = () => {
    setMode('create');
    setSelected(null);
    setValErrors({});
    setGeneralError(null);
    setFormRegion({});
    setFormData({
      kode_petani: '',
      nama_petani: '',
      kelompok_tani: '',
      status: 'aktif',
      catatan_terbatas: '',
    });
    setIsFormOpen(true);
  };

  const openEdit = (item: FarmerItem) => {
    setMode('edit');
    setSelected(item);
    setValErrors({});
    setGeneralError(null);
    setFormRegion({
      province_code: item.region?.province?.kode_provinsi,
      regency_code: item.region?.regency?.kode_kabupaten_kota,
      regency_id: item.regency_id ?? item.region?.regency?.id ?? null,
      district_code: item.region?.district?.kode_kecamatan,
      district_id: item.district_id ?? item.region?.district?.id ?? null,
      village_code: item.region?.village?.kode_kelurahan_desa,
      village_id: item.village_id ?? item.region?.village?.id ?? null,
    });
    setFormData({
      kode_petani: item.kode_petani,
      nama_petani: item.nama_petani,
      kelompok_tani: item.kelompok_tani ?? '',
      status: item.status,
      catatan_terbatas: item.catatan_terbatas ?? '',
    });
    setIsFormOpen(true);
  };

  const handleSubmit = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.kode_petani.trim()) errors.kode_petani = ['Kode petani wajib diisi.'];
    if (!formData.nama_petani.trim()) errors.nama_petani = ['Nama petani wajib diisi.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload = {
        kode_petani: formData.kode_petani.trim(),
        nama_petani: formData.nama_petani.trim(),
        kelompok_tani: formData.kelompok_tani.trim() || null,
        status: formData.status,
        catatan_terbatas: formData.catatan_terbatas.trim() || null,
        regency_id: formRegion.regency_id ?? null,
        district_id: formRegion.district_id ?? null,
        village_id: formRegion.village_id ?? null,
        regency_code: formRegion.regency_code,
        district_code: formRegion.district_code,
        village_code: formRegion.village_code,
      };
      if (mode === 'create') {
        await farmerService.create(payload);
      } else if (selected) {
        await farmerService.update(selected.id, payload);
      }
      setIsFormOpen(false);
      await loadList();
      await loadSummary();
    } catch (err: unknown) {
      const extracted = extractLaravelValidationErrors(err);
      if (Object.keys(extracted).length > 0) setValErrors(extracted);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan data petani'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await farmerService.remove(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadList();
      await loadSummary();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus data petani'));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <div className="pd space-y-3">
      <DashboardStyles />
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 className="text-[26px] font-medium tracking-tight">Data Petani (Akses Terbatas)</h1>
          <p className="text-xs text-neutral-600">
            Identitas petani disimpan terenkripsi terpisah dari lahan pertanian; ekspor & WebGIS tetap teranonimasi.
          </p>
        </div>
        {canReadPii && (
          <button
            type="button"
            onClick={() => void handleExportCsv()}
            className="flex min-h-[44px] items-center gap-2 rounded-lg border border-black bg-[#141414] px-4 text-sm font-medium text-white hover:bg-neutral-800"
          >
            <Download className="h-4 w-4" aria-hidden="true" />
            Ekspor Rekap Anonim CSV
          </button>
        )}
      </div>

      {exportNotice && (
        <p role="status" className="rounded-lg border border-[#e3e1dc] bg-white px-3 py-2 text-xs text-neutral-700">
          {exportNotice}
        </p>
      )}

      {summaryError && <ErrorState error={summaryError} onRetry={loadSummary} isRetrying={summaryLoading} />}

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Kpi delay={60} label="Total Petani" value={summary?.total_petani ?? 0} unit="Orang" foot="Agregasi anonim" />
        <Kpi delay={120} label="Petani Aktif" value={summary?.aktif_count ?? 0} unit="Orang" foot="Status aktif" />
        <Kpi delay={180} label="Lahan Terhubung" value={summary?.linked_lands_count ?? 0} unit="Persil" foot="Referensi agricultural_lands" />
        <Kpi
          delay={240}
          label="Total Luas Terkait"
          value={Math.round(summary?.total_luas_lahan_ha ?? 0)}
          unit="Ha"
          foot="Dihitung langsung dari lahan"
        />
      </div>

      <Panel title="Filter Wilayah Administratif" delay={260}>
        <div className="p-4">
          <CascadingRegionFilter
            value={regionFilter}
            onChange={(next) => {
              setRegionFilter(next);
              setPage(1);
            }}
            variant="dashboard"
          />
        </div>
      </Panel>

      {isAnalis || !canReadPii ? (
        <Panel title="Ringkasan Kelompok Tani (Mode Teranonimasi)" delay={300}>
          <div className="space-y-3 p-4">
            <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
              <Lock className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
              <span>
                Nama individu petani bersifat PII terbatas bagi administrator dan operator pertanian. Peran Anda hanya menampilkan agregasi anonim.
              </span>
            </div>
            {(summary?.by_kelompok_tani ?? []).length === 0 ? (
              <p className="py-4 text-center text-xs text-neutral-500">
                Belum ada ringkasan kelompok tani yang tersedia.
              </p>
            ) : (
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                {summary?.by_kelompok_tani.map((g) => (
                  <div key={g.kelompok_tani} className="rounded-lg border border-[#e8e6e1] bg-[#faf9f7] p-3 text-xs">
                    <p className="font-medium text-[#141414]">{g.kelompok_tani}</p>
                    <p className="pd-m mt-1 text-neutral-600">{formatNullableNumber(g.farmers_count)} anggota</p>
                  </div>
                ))}
              </div>
            )}
          </div>
        </Panel>
      ) : (
        <Panel
          title="Daftar Petani Terlindungi"
          delay={300}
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
                  placeholder="Cari kode atau kelompok tani..."
                  aria-label="Cari kode atau kelompok tani"
                  className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
                />
              </label>
              {canWrite && (
                <button
                  type="button"
                  onClick={openCreate}
                  className="flex min-h-[44px] items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium hover:bg-[#f4f3f0]"
                >
                  <Plus className="h-3.5 w-3.5" aria-hidden="true" /> Tambah Petani
                </button>
              )}
            </div>
          }
        >
          {listError && (
            <div className="p-3">
              <ErrorState error={listError} onRetry={loadList} isRetrying={listLoading} />
            </div>
          )}
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead>
                <tr className="pd-m border-b border-[#e8e6e1] text-[10px] uppercase text-neutral-500">
                  <th className="px-4 py-2.5 font-normal">Kode</th>
                  <th className="px-2 py-2.5 font-normal">Nama Petani (PII)</th>
                  <th className="px-2 py-2.5 font-normal">Kelompok Tani</th>
                  <th className="hidden px-2 py-2.5 font-normal md:table-cell">Wilayah</th>
                  <th className="px-2 py-2.5 font-normal">Lahan / Luas</th>
                  <th className="px-2 py-2.5 font-normal">Status</th>
                  <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
                </tr>
              </thead>
              <tbody>
                {listLoading && farmers.length === 0 && (
                  <tr>
                    <td colSpan={7} className="px-4 py-8 text-center text-xs text-neutral-500">
                      Memuat daftar petani...
                    </td>
                  </tr>
                )}
                {!listLoading && farmers.length === 0 && (
                  <tr>
                    <td colSpan={7} className="px-4 py-8 text-center text-xs text-neutral-500">
                      Belum ada data petani terdaftar di server.
                    </td>
                  </tr>
                )}
                {farmers.map((f) => (
                  <tr key={f.id} className="border-b border-[#efeeeb] last:border-0 hover:bg-[#faf9f7]">
                    <td className="pd-m px-4 py-3 text-xs font-semibold text-[#141414]">{f.kode_petani}</td>
                    <td className="px-2 py-3 font-medium text-[#141414]">{f.nama_petani}</td>
                    <td className="px-2 py-3 text-xs text-neutral-700">{f.kelompok_tani || '-'}</td>
                    <td className="hidden px-2 py-3 text-xs text-neutral-600 md:table-cell">
                      {f.is_region_mapped ? formatRegionBadge(f.region) : 'Belum terpetakan'}
                    </td>
                    <td className="pd-m px-2 py-3 text-xs text-neutral-700">
                      {f.lands_count} persil ({f.total_luas_lahan_ha.toLocaleString('id-ID')} Ha)
                    </td>
                    <td className="px-2 py-3 text-xs">
                      <span
                        className={`inline-block rounded-full border px-2 py-0.5 text-[11px] font-medium ${
                          f.status === 'aktif'
                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                            : 'border-neutral-200 bg-neutral-100 text-neutral-600'
                        }`}
                      >
                        {f.status === 'aktif' ? 'Aktif' : 'Nonaktif'}
                      </span>
                    </td>
                    <td className="px-4 py-3 text-right">
                      <RowActions
                        onView={() => {
                          setSelected(f);
                          setIsDetailOpen(true);
                        }}
                        onEdit={canWrite ? () => openEdit(f) : undefined}
                        onDelete={
                          canDelete
                            ? () => {
                                setSelected(f);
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
          <Pager page={page} pages={pages} total={total} noun="petani" onChange={setPage} />
        </Panel>
      )}

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={mode === 'create' ? 'Tambah Data Petani' : 'Edit Data Petani'}
        onConfirm={handleSubmit}
        confirmText={mode === 'create' ? 'Simpan Petani' : 'Perbarui Petani'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        {generalError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-500" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="mb-3 flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
          <ShieldAlert className="h-4 w-4 shrink-0" aria-hidden="true" />
          <span>Nama petani dienkripsi saat disimpan dan disamarkan pada audit log serta tidak pernah dikirim ke GeoJSON publik.</span>
        </div>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="ptn-kode" className={LABEL}>Kode Petani</label>
            <input
              id="ptn-kode"
              type="text"
              value={formData.kode_petani}
              onChange={(e) => setFormData({ ...formData, kode_petani: e.target.value })}
              placeholder="Contoh: PTN-1108-001"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.kode_petani} />
          </div>
          <div>
            <label htmlFor="ptn-status" className={LABEL}>Status</label>
            <select
              id="ptn-status"
              value={formData.status}
              onChange={(e) => setFormData({ ...formData, status: e.target.value as 'aktif' | 'nonaktif' })}
              className={FIELD}
            >
              <option value="aktif">Aktif</option>
              <option value="nonaktif">Nonaktif</option>
            </select>
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ptn-nama" className={LABEL}>Nama Petani (PII Terenkripsi)</label>
            <input
              id="ptn-nama"
              type="text"
              value={formData.nama_petani}
              onChange={(e) => setFormData({ ...formData, nama_petani: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.nama_petani} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ptn-kelompok" className={LABEL}>Kelompok Tani</label>
            <input
              id="ptn-kelompok"
              type="text"
              value={formData.kelompok_tani}
              onChange={(e) => setFormData({ ...formData, kelompok_tani: e.target.value })}
              placeholder="Contoh: Poktan Tani Makmur"
              className={FIELD}
            />
          </div>
          <div className="sm:col-span-2 rounded-lg border border-[#e8e6e1] bg-[#faf9f7] p-3">
            <p className="mb-2 text-xs font-medium text-neutral-700">Wilayah Administratif (Opsional, tanpa mengarang kode)</p>
            <CascadingRegionFilter value={formRegion} onChange={setFormRegion} variant="dashboard" />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ptn-catatan" className={LABEL}>Catatan Terbatas (Opsional)</label>
            <textarea
              id="ptn-catatan"
              rows={2}
              value={formData.catatan_terbatas}
              onChange={(e) => setFormData({ ...formData, catatan_terbatas: e.target.value })}
              className={FIELD}
            />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Data Petani"
        confirmVariant="danger"
        confirmText="Hapus"
        isLoading={isSubmitting}
        onConfirm={handleDelete}
      >
        <p className="text-sm text-neutral-700">
          Hapus profil petani <strong>{selected?.kode_petani}</strong>? Lahan terkait akan dilepaskan (`farmer_id = null`) tanpa menghapus poligon lahan.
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
        title="Detail Data Petani"
        cancelText="Tutup"
      >
        {selected && (
          <div className="space-y-2 text-xs text-neutral-700">
            <p><strong>Kode Petani:</strong> {selected.kode_petani}</p>
            <p><strong>Nama:</strong> {selected.nama_petani}</p>
            <p><strong>Kelompok Tani:</strong> {selected.kelompok_tani || '-'}</p>
            <p><strong>Wilayah:</strong> {selected.is_region_mapped ? formatRegionBadge(selected.region) : 'Belum terpetakan'}</p>
            <p><strong>Total Luas Terkait:</strong> {selected.total_luas_lahan_ha} Ha ({selected.lands_count} persil)</p>
          </div>
        )}
      </Modal>
    </div>
  );
}
