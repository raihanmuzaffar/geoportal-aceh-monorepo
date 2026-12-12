import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, ArrowLeftRight, Download, Plus, Search, UserPlus } from 'lucide-react';
import {
  downloadCsvBlob,
  socialProtectionService,
  type FamilyItem,
} from '../../services/socialProtectionService';
import { formatRegionBadge, type RegionFilterSelection } from '../../services/regionService';
import { useRBAC } from '../../utils/rbac';
import { extractLaravelValidationErrors, sanitizeErrorMessage } from '../../utils/formatters';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import ErrorState from '../../components/ui/ErrorState';
import FormFieldError from '../../components/ui/FormFieldError';
import Modal from '../../components/ui/Modal';
import { DashboardStyles, Pager, Panel, RowActions } from '../../components/ui/DashboardKit';
import { FIELD, LABEL } from '../../components/ui/dashboardKitUtils';

const RELATIONS = ['Kepala Keluarga', 'Istri', 'Suami', 'Anak', 'Orang Tua', 'Famili Lain', 'Lainnya'];

export default function KeluargaPage() {
  const { can } = useRBAC();
  const canWrite = can('create', 'keluarga');
  const canDelete = can('delete', 'keluarga');

  const [items, setItems] = useState<FamilyItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [isMemberOpen, setIsMemberOpen] = useState(false);
  const [isTransferOpen, setIsTransferOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);

  const [selected, setSelected] = useState<FamilyItem | null>(null);
  const [detailData, setDetailData] = useState<FamilyItem | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');

  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [formData, setFormData] = useState({
    kode_keluarga: '',
    nomor_kk: '',
    kepala_keluarga_id: '',
    alamat_domisili: '',
    status_keluarga: 'aktif' as 'aktif' | 'nonaktif' | 'pindah' | 'bubar',
    tanggal_pendataan: new Date().toISOString().slice(0, 10),
    sumber_data: '',
  });

  const [memberForm, setMemberForm] = useState({
    individu_id: '',
    hubungan_kepala_keluarga: 'Anak',
    started_at: new Date().toISOString().slice(0, 10),
    alasan_perubahan: '',
  });

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const loadList = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await socialProtectionService.listFamilies({
        page,
        per_page: 10,
        search,
        status_keluarga: statusFilter,
        region: regionFilter,
      });
      setItems(res.items);
      setPages(Math.max(1, res.meta.last_page));
      setTotal(res.meta.total);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat data keluarga'));
    } finally {
      setLoading(false);
    }
  }, [page, search, statusFilter, regionFilter]);

  useEffect(() => {
    void loadList();
  }, [loadList]);

  const openCreate = () => {
    setMode('create');
    setSelected(null);
    setFormData({
      kode_keluarga: '',
      nomor_kk: '',
      kepala_keluarga_id: '',
      alamat_domisili: '',
      status_keluarga: 'aktif',
      tanggal_pendataan: new Date().toISOString().slice(0, 10),
      sumber_data: '',
    });
    setFormRegion({});
    setValErrors({});
    setGeneralError(null);
    setIsFormOpen(true);
  };

  const openEdit = async (item: FamilyItem) => {
    setMode('edit');
    setSelected(item);
    setValErrors({});
    setGeneralError(null);
    setFormRegion({
      province_code: item.region?.province?.kode_provinsi,
      regency_id: item.region?.regency?.id ?? null,
      regency_code: item.region?.regency?.kode_kabupaten_kota,
      district_id: item.region?.district?.id ?? null,
      district_code: item.region?.district?.kode_kecamatan,
      village_id: item.region?.village?.id ?? null,
      village_code: item.region?.village?.kode_kelurahan_desa,
    });
    try {
      const full = await socialProtectionService.getFamily(item.id, true);
      setFormData({
        kode_keluarga: full.kode_keluarga,
        nomor_kk: '',
        kepala_keluarga_id: full.kepala_keluarga_id ? String(full.kepala_keluarga_id) : '',
        alamat_domisili: full.alamat_domisili ?? '',
        status_keluarga: full.status_keluarga,
        tanggal_pendataan: full.tanggal_pendataan ?? new Date().toISOString().slice(0, 10),
        sumber_data: full.sumber_data,
      });
      setIsFormOpen(true);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat detail keluarga'));
    }
  };

  const openDetail = async (item: FamilyItem) => {
    setSelected(item);
    setDetailData(item);
    setIsDetailOpen(true);
    try {
      const detailed = await socialProtectionService.getFamily(item.id, true);
      setDetailData(detailed);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal membuka detail keluarga'));
    }
  };

  const handleSubmitFamily = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.kode_keluarga.trim()) errors.kode_keluarga = ['Kode keluarga wajib diisi.'];
    if (!formData.kepala_keluarga_id.trim()) errors.kepala_keluarga_id = ['ID individu kepala keluarga wajib diisi.'];
    if (!formData.sumber_data.trim()) errors.sumber_data = ['Sumber data wajib diisi.'];
    if (formData.nomor_kk.trim() !== '' && !/^\d{16}$/.test(formData.nomor_kk.trim())) {
      errors.nomor_kk = ['Nomor KK opsional harus tepat 16 digit angka.'];
    }
    if (!formRegion.regency_id && !formRegion.regency_code) {
      errors.regency_id = ['Kabupaten/kota wajib dipilih.'];
    }
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload: Record<string, unknown> = {
        kode_keluarga: formData.kode_keluarga.trim(),
        kepala_keluarga_id: Number(formData.kepala_keluarga_id),
        alamat_domisili: formData.alamat_domisili.trim() || null,
        status_keluarga: formData.status_keluarga,
        tanggal_pendataan: formData.tanggal_pendataan,
        sumber_data: formData.sumber_data.trim(),
        regency_id: formRegion.regency_id ?? null,
        district_id: formRegion.district_id ?? null,
        village_id: formRegion.village_id ?? null,
        regency_code: formRegion.regency_code,
        district_code: formRegion.district_code,
        village_code: formRegion.village_code,
      };
      if (formData.nomor_kk.trim() !== '') {
        payload.nomor_kk = formData.nomor_kk.trim();
      }
      if (mode === 'create') {
        await socialProtectionService.createFamily(payload);
      } else if (selected) {
        await socialProtectionService.updateFamily(selected.id, payload);
      }
      setIsFormOpen(false);
      await loadList();
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan keluarga'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleMemberSubmit = async (isTransfer: boolean) => {
    if (!selected) return;
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      if (isTransfer) {
        await socialProtectionService.transferFamilyMember(selected.id, {
          individu_id: Number(memberForm.individu_id),
          hubungan_kepala_keluarga: memberForm.hubungan_kepala_keluarga,
          effective_date: memberForm.started_at,
          alasan_perubahan: memberForm.alasan_perubahan.trim() || 'Pindah keluarga',
        });
        setIsTransferOpen(false);
      } else {
        await socialProtectionService.addFamilyMember(selected.id, {
          individu_id: Number(memberForm.individu_id),
          hubungan_kepala_keluarga: memberForm.hubungan_kepala_keluarga,
          started_at: memberForm.started_at,
          alasan_perubahan: memberForm.alasan_perubahan.trim() || 'Penambahan anggota',
        });
        setIsMemberOpen(false);
      }
      await loadList();
      if (isDetailOpen) {
        const refreshed = await socialProtectionService.getFamily(selected.id, true);
        setDetailData(refreshed);
      }
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal memperbarui anggota keluarga'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await socialProtectionService.deleteFamily(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadList();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus keluarga'));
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
            Relasi Temporal Anggota Keluarga
          </p>
          <h1 className="text-2xl font-semibold tracking-tight text-[#12304A]">
            Manajemen Keluarga & Anggota
          </h1>
          <p className="mt-0.5 text-sm text-[#39556E]">
            Setiap keluarga menunjuk Kepala Keluarga dari entitas individu resmi serta menyimpan histori perpindahan tanpa duplikasi individu.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() =>
              void socialProtectionService
                .exportFamiliesCsv(regionFilter)
                .then((b) => downloadCsvBlob(b, 'rekap-keluarga-teranonimasi.csv'))
                .catch((err) => setError(sanitizeErrorMessage(err, 'Gagal mengekspor data keluarga')))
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
              <Plus className="h-4 w-4" /> Tambah Keluarga
            </button>
          )}
        </div>
      </div>

      {error && <ErrorState title="Gagal Memuat Keluarga" message={error} onRetry={() => void loadList()} />}

      <Panel title={`Daftar Keluarga (${total} entri)`}>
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
                placeholder="Cari kode keluarga atau Nomor KK 16 digit..."
                className="min-h-[40px] w-full rounded-lg border border-[#cbd5e1] bg-white pl-9 pr-3 text-sm text-[#12304A]"
              />
            </div>
            <select
              value={statusFilter}
              onChange={(e) => {
                setStatusFilter(e.target.value);
                setPage(1);
              }}
              aria-label="Filter status keluarga"
              className="min-h-[40px] rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm text-[#12304A]"
            >
              <option value="">Semua Status</option>
              <option value="aktif">Aktif</option>
              <option value="nonaktif">Nonaktif</option>
              <option value="pindah">Pindah</option>
              <option value="bubar">Bubar</option>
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
          <div className="p-8 text-center text-sm text-[#39556E]">Memuat data keluarga...</div>
        ) : items.length === 0 ? (
          <div className="p-10 text-center text-sm text-[#39556E]">Belum ada data keluarga pada filter ini.</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-[#e8e6e1] bg-[#F5F8FA] text-[12px] font-semibold text-[#12304A]">
                <tr>
                  <th className="px-4 py-3">Kode Keluarga</th>
                  <th className="px-3 py-3">Kepala Keluarga</th>
                  <th className="px-3 py-3">Anggota & Hunian</th>
                  <th className="hidden px-3 py-3 lg:table-cell">Wilayah</th>
                  <th className="px-3 py-3">Status</th>
                  <th className="px-4 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#eef2f6]">
                {items.map((fam) => (
                  <tr key={fam.id} className="hover:bg-[#F5F8FA]">
                    <td className="pd-m px-4 py-3 text-xs font-medium text-[#12304A]">{fam.kode_keluarga}</td>
                    <td className="px-3 py-3">
                      <p className="font-medium text-[#12304A]">
                        {fam.kepala_keluarga?.nama_lengkap ?? 'Belum ditentukan'}
                      </p>
                      <p className="pd-m text-xs text-[#39556E]">
                        {fam.kepala_keluarga?.kode_individu ?? '-'}
                      </p>
                    </td>
                    <td className="px-3 py-3 text-xs text-[#39556E]">
                      <div>{fam.active_members_count ?? 0} anggota aktif, {fam.assets_count ?? 0} aset</div>
                      <div>Rumah: {fam.active_house?.kode_rumah ?? 'Belum terhubung'}</div>
                    </td>
                    <td className="hidden px-3 py-3 text-xs text-[#39556E] lg:table-cell">
                      {formatRegionBadge(fam.region)}
                    </td>
                    <td className="px-3 py-3 text-xs">
                      <span className="inline-flex rounded-full border border-[#D4E2EC] bg-[#F5F8FA] px-2.5 py-0.5 font-medium text-[#12304A]">
                        {fam.status_keluarga}
                      </span>
                    </td>
                    <td className="px-4 py-3 text-right">
                      <RowActions
                        onView={() => void openDetail(fam)}
                        onEdit={canWrite ? () => void openEdit(fam) : undefined}
                        onDelete={
                          canDelete
                            ? () => {
                                setSelected(fam);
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
        <Pager page={page} pages={pages} total={total} noun="keluarga" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={mode === 'create' ? 'Tambah Keluarga Baru' : 'Edit Data Keluarga'}
        onConfirm={() => void handleSubmitFamily()}
        confirmText={mode === 'create' ? 'Simpan Keluarga' : 'Simpan Perubahan'}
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
          <div>
            <label htmlFor="fam-kode" className={LABEL}>Kode Keluarga</label>
            <input
              id="fam-kode"
              value={formData.kode_keluarga}
              onChange={(e) => setFormData({ ...formData, kode_keluarga: e.target.value })}
              placeholder="Contoh: KEL-1101-0001"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.kode_keluarga} />
          </div>
          <div>
            <label htmlFor="fam-kk" className={LABEL}>Nomor KK 16 Digit (Opsional, dienkripsi)</label>
            <input
              id="fam-kk"
              value={formData.nomor_kk}
              onChange={(e) => setFormData({ ...formData, nomor_kk: e.target.value })}
              maxLength={16}
              placeholder="Opsional 16 digit"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.nomor_kk} />
          </div>
          <div>
            <label htmlFor="fam-head" className={LABEL}>ID Individu Kepala Keluarga</label>
            <input
              id="fam-head"
              type="number"
              value={formData.kepala_keluarga_id}
              onChange={(e) => setFormData({ ...formData, kepala_keluarga_id: e.target.value })}
              placeholder="ID numerik entitas individu"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.kepala_keluarga_id} />
          </div>
          <div>
            <label htmlFor="fam-status" className={LABEL}>Status Keluarga</label>
            <select
              id="fam-status"
              value={formData.status_keluarga}
              onChange={(e) =>
                setFormData({
                  ...formData,
                  status_keluarga: e.target.value as 'aktif' | 'nonaktif' | 'pindah' | 'bubar',
                })
              }
              className={FIELD}
            >
              <option value="aktif">Aktif</option>
              <option value="nonaktif">Nonaktif</option>
              <option value="pindah">Pindah</option>
              <option value="bubar">Bubar</option>
            </select>
          </div>
          <div>
            <label htmlFor="fam-tgl" className={LABEL}>Tanggal Pendataan</label>
            <input
              id="fam-tgl"
              type="date"
              value={formData.tanggal_pendataan}
              onChange={(e) => setFormData({ ...formData, tanggal_pendataan: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="fam-sumber" className={LABEL}>Sumber Data</label>
            <input
              id="fam-sumber"
              value={formData.sumber_data}
              onChange={(e) => setFormData({ ...formData, sumber_data: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.sumber_data} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="fam-alamat" className={LABEL}>Alamat Domisili Rinci (Terenkripsi)</label>
            <input
              id="fam-alamat"
              value={formData.alamat_domisili}
              onChange={(e) => setFormData({ ...formData, alamat_domisili: e.target.value })}
              className={FIELD}
            />
          </div>
          <div className="sm:col-span-2 rounded-lg border border-[#D4E2EC] bg-[#F5F8FA] p-3">
            <p className="mb-2 text-xs font-semibold text-[#12304A]">Wilayah Resmi Domisili</p>
            <CascadingRegionFilter value={formRegion} onChange={setFormRegion} variant="dashboard" />
            <FormFieldError errors={valErrors.regency_id} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDetailOpen}
        onClose={() => setIsDetailOpen(false)}
        title={`Riwayat Anggota & Hunian (${detailData?.kode_keluarga ?? ''})`}
        cancelText="Tutup"
        maxWidth="lg"
      >
        {detailData && (
          <div className="space-y-4 text-sm text-[#12304A]">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#D4E2EC] bg-[#F5F8FA] p-3">
              <div>
                <p className="pd-m text-xs text-[#39556E]">
                  No. KK: {detailData.has_nomor_kk ? (detailData.nomor_kk_masked ?? 'Terenkripsi') : 'Belum diisi'}
                </p>
                <p className="font-semibold">Kepala Keluarga: {detailData.kepala_keluarga?.nama_lengkap ?? '-'}</p>
                <p className="text-xs text-[#39556E]">{formatRegionBadge(detailData.region)}</p>
              </div>
              {canWrite && (
                <div className="flex gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      setSelected(detailData);
                      setValErrors({});
                      setGeneralError(null);
                      setIsMemberOpen(true);
                    }}
                    className="inline-flex items-center gap-1 rounded-lg border border-[#12304A] bg-white px-3 py-1.5 text-xs font-medium text-[#12304A]"
                  >
                    <UserPlus className="h-3.5 w-3.5" /> Tambah Anggota
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setSelected(detailData);
                      setValErrors({});
                      setGeneralError(null);
                      setIsTransferOpen(true);
                    }}
                    className="inline-flex items-center gap-1 rounded-lg bg-[#0E5A82] px-3 py-1.5 text-xs font-medium text-white"
                  >
                    <ArrowLeftRight className="h-3.5 w-3.5" /> Pindah Masuk Individu
                  </button>
                </div>
              )}
            </div>

            <div className="space-y-2">
              <h4 className="text-xs font-semibold uppercase tracking-wider text-[#39556E]">
                Riwayat Keanggotaan Keluarga
              </h4>
              {(detailData.members ?? []).length === 0 ? (
                <p className="text-xs text-[#5C675F]">Belum ada catatan anggota keluarga.</p>
              ) : (
                <div className="divide-y divide-[#eef2f6] rounded-xl border border-[#e8e6e1]">
                  {(detailData.members ?? []).map((m) => (
                    <div key={m.id} className="flex items-center justify-between px-3 py-2 text-xs">
                      <div>
                        <p className="font-medium text-[#12304A]">
                          {m.individu?.nama_lengkap ?? `Individu #${m.individu_id}`} ({m.hubungan_kepala_keluarga})
                        </p>
                        <p className="text-[#5C675F]">
                          Mulai {m.started_at} {m.ended_at ? `s.d. ${m.ended_at}` : '(Aktif)'}
                        </p>
                      </div>
                      <span
                        className={`rounded-full px-2 py-0.5 font-medium ${
                          m.status_aktif
                            ? 'bg-[#E8F6F6] text-[#0B4F50]'
                            : 'bg-neutral-100 text-neutral-600'
                        }`}
                      >
                        {m.status_aktif ? 'Aktif' : 'Riwayat'}
                      </span>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </div>
        )}
      </Modal>

      <Modal
        isOpen={isMemberOpen || isTransferOpen}
        onClose={() => {
          setIsMemberOpen(false);
          setIsTransferOpen(false);
        }}
        title={isTransferOpen ? 'Catat Perpindahan Individu ke Keluarga Ini' : 'Tambah Anggota Keluarga'}
        onConfirm={() => void handleMemberSubmit(isTransferOpen)}
        confirmText="Simpan"
        isLoading={isSubmitting}
      >
        {generalError && <p className="mb-3 text-xs text-rose-700">{generalError}</p>}
        <div className="space-y-3">
          <div>
            <label htmlFor="mem-ind" className={LABEL}>ID Individu</label>
            <input
              id="mem-ind"
              type="number"
              value={memberForm.individu_id}
              onChange={(e) => setMemberForm({ ...memberForm, individu_id: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.individu_id} />
          </div>
          <div>
            <label htmlFor="mem-hub" className={LABEL}>Hubungan dengan Kepala Keluarga</label>
            <select
              id="mem-hub"
              value={memberForm.hubungan_kepala_keluarga}
              onChange={(e) => setMemberForm({ ...memberForm, hubungan_kepala_keluarga: e.target.value })}
              className={FIELD}
            >
              {RELATIONS.map((r) => (
                <option key={r} value={r}>{r}</option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor="mem-date" className={LABEL}>
              {isTransferOpen ? 'Tanggal Efektif Perpindahan' : 'Tanggal Mulai Keanggotaan'}
            </label>
            <input
              id="mem-date"
              type="date"
              value={memberForm.started_at}
              onChange={(e) => setMemberForm({ ...memberForm, started_at: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.effective_date} />
          </div>
          <div>
            <label htmlFor="mem-reason" className={LABEL}>Catatan Perubahan</label>
            <input
              id="mem-reason"
              value={memberForm.alasan_perubahan}
              onChange={(e) => setMemberForm({ ...memberForm, alasan_perubahan: e.target.value })}
              className={FIELD}
            />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Data Keluarga"
        onConfirm={() => void handleDelete()}
        confirmText="Konfirmasi Hapus"
        confirmVariant="danger"
        isLoading={isSubmitting}
      >
        <p className="text-sm text-[#12304A]">
          Hapus keluarga <strong>{selected?.kode_keluarga}</strong>? Sistem menolak penghapusan jika masih memiliki aset keluarga terdaftar.
        </p>
        {deleteError && <p className="mt-2 text-xs text-rose-700">{deleteError}</p>}
      </Modal>
    </div>
  );
}
