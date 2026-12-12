import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, Download, Lock, Plus, Search, UserPlus } from 'lucide-react';
import {
  downloadCsvBlob,
  socialProtectionService,
  type IndividualItem,
} from '../../services/socialProtectionService';
import { pendidikanService, type EducationLevelItem } from '../../services/pendidikanService';
import { formatRegionBadge, type RegionFilterSelection } from '../../services/regionService';
import { useRBAC } from '../../utils/rbac';
import {
  extractLaravelValidationErrors,
  sanitizeErrorMessage,
} from '../../utils/formatters';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import ErrorState from '../../components/ui/ErrorState';
import FormFieldError from '../../components/ui/FormFieldError';
import Modal from '../../components/ui/Modal';
import { DashboardStyles, Pager, Panel, RowActions } from '../../components/ui/DashboardKit';
import { FIELD, LABEL } from '../../components/ui/dashboardKitUtils';

const MARITAL_OPTIONS = ['Belum Kawin', 'Kawin', 'Cerai Hidup', 'Cerai Mati'];

export default function IndividuPage() {
  const { can } = useRBAC();
  const canWrite = can('create', 'individu');
  const canDelete = can('delete', 'individu');

  const [items, setItems] = useState<IndividualItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [genderFilter, setGenderFilter] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [exportNotice, setExportNotice] = useState<string | null>(null);

  const [educationLevels, setEducationLevels] = useState<EducationLevelItem[]>([]);
  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  const [selected, setSelected] = useState<IndividualItem | null>(null);
  const [detailSensitive, setDetailSensitive] = useState<IndividualItem | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');

  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [formData, setFormData] = useState({
    kode_individu: '',
    nik: '',
    nama_lengkap: '',
    jenis_kelamin: 'L' as 'L' | 'P',
    tempat_lahir: '',
    tanggal_lahir: '',
    status_perkawinan: 'Belum Kawin',
    pekerjaan: '',
    jenjang_pendidikan_id: '' as number | '',
    pendidikan_terakhir: '',
    alamat_ktp: '',
    status_aktif: true,
    tanggal_pendataan: new Date().toISOString().slice(0, 10),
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
      const res = await socialProtectionService.listIndividuals({
        page,
        per_page: 10,
        search,
        jenis_kelamin: genderFilter,
        region: regionFilter,
      });
      setItems(res.items);
      setPages(Math.max(1, res.meta.last_page));
      setTotal(res.meta.total);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat data individu'));
    } finally {
      setLoading(false);
    }
  }, [page, search, genderFilter, regionFilter]);

  useEffect(() => {
    void loadList();
  }, [loadList]);

  useEffect(() => {
    pendidikanService
      .listEducationLevels({ status_aktif: true, per_page: 50 })
      .then((res) => setEducationLevels(res.items))
      .catch(() => {});
  }, []);

  const resetForm = () => {
    setFormData({
      kode_individu: '',
      nik: '',
      nama_lengkap: '',
      jenis_kelamin: 'L',
      tempat_lahir: '',
      tanggal_lahir: '',
      status_perkawinan: 'Belum Kawin',
      pekerjaan: '',
      jenjang_pendidikan_id: '',
      pendidikan_terakhir: '',
      alamat_ktp: '',
      status_aktif: true,
      tanggal_pendataan: new Date().toISOString().slice(0, 10),
      sumber_data: '',
    });
    setFormRegion({});
    setValErrors({});
    setGeneralError(null);
  };

  const openCreate = () => {
    setMode('create');
    setSelected(null);
    resetForm();
    setIsFormOpen(true);
  };

  const openEdit = async (item: IndividualItem) => {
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
      const full = await socialProtectionService.getIndividual(item.id, true);
      setFormData({
        kode_individu: full.kode_individu,
        nik: '',
        nama_lengkap: full.nama_lengkap,
        jenis_kelamin: full.jenis_kelamin,
        tempat_lahir: full.tempat_lahir ?? '',
        tanggal_lahir: full.tanggal_lahir ?? '',
        status_perkawinan: full.status_perkawinan ?? 'Belum Kawin',
        pekerjaan: full.pekerjaan ?? '',
        jenjang_pendidikan_id: full.jenjang_pendidikan_id ?? '',
        pendidikan_terakhir: full.pendidikan_terakhir ?? '',
        alamat_ktp: full.alamat_ktp ?? '',
        status_aktif: full.status_aktif,
        tanggal_pendataan: full.tanggal_pendataan ?? new Date().toISOString().slice(0, 10),
        sumber_data: full.sumber_data,
      });
      setIsFormOpen(true);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal membuka detail individu'));
    }
  };

  const openDetail = async (item: IndividualItem) => {
    setSelected(item);
    setDetailSensitive(item);
    setIsDetailOpen(true);
    try {
      const detailed = await socialProtectionService.getIndividual(item.id, false);
      setDetailSensitive(detailed);
    } catch {
      // Tetap tampilkan ringkasan ter-masking jika gagal memuat detail
    }
  };

  const handleLoadSensitiveInDetail = async () => {
    if (!selected) return;
    try {
      const detailed = await socialProtectionService.getIndividual(selected.id, true);
      setDetailSensitive(detailed);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Akses detail sensitif ditolak'));
    }
  };

  const handleSubmit = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.kode_individu.trim()) errors.kode_individu = ['Kode individu wajib diisi.'];
    if (!formData.nama_lengkap.trim()) errors.nama_lengkap = ['Nama lengkap wajib diisi.'];
    if (!formData.sumber_data.trim()) errors.sumber_data = ['Sumber data wajib diisi.'];
    if (formData.nik.trim() !== '' && !/^\d{16}$/.test(formData.nik.trim())) {
      errors.nik = ['NIK opsional harus tepat 16 digit angka tanpa spasi.'];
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
        kode_individu: formData.kode_individu.trim(),
        nama_lengkap: formData.nama_lengkap.trim(),
        jenis_kelamin: formData.jenis_kelamin,
        tempat_lahir: formData.tempat_lahir.trim() || null,
        tanggal_lahir: formData.tanggal_lahir || null,
        status_perkawinan: formData.status_perkawinan || null,
        pekerjaan: formData.pekerjaan.trim() || null,
        jenjang_pendidikan_id: formData.jenjang_pendidikan_id === '' ? null : Number(formData.jenjang_pendidikan_id),
        pendidikan_terakhir: formData.pendidikan_terakhir.trim() || null,
        alamat_ktp: formData.alamat_ktp.trim() || null,
        status_aktif: formData.status_aktif,
        tanggal_pendataan: formData.tanggal_pendataan,
        sumber_data: formData.sumber_data.trim(),
        regency_id: formRegion.regency_id ?? null,
        district_id: formRegion.district_id ?? null,
        village_id: formRegion.village_id ?? null,
        regency_code: formRegion.regency_code,
        district_code: formRegion.district_code,
        village_code: formRegion.village_code,
      };
      if (formData.nik.trim() !== '') {
        payload.nik = formData.nik.trim();
      }

      if (mode === 'create') {
        await socialProtectionService.createIndividual(payload);
      } else if (selected) {
        await socialProtectionService.updateIndividual(selected.id, payload);
      }
      setIsFormOpen(false);
      await loadList();
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan data individu'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await socialProtectionService.deleteIndividual(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadList();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus data individu'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleExport = async () => {
    try {
      const blob = await socialProtectionService.exportIndividualsCsv(regionFilter);
      downloadCsvBlob(blob, 'rekap-individu-teranonimasi.csv');
      setExportNotice('Ekspor CSV teranonimasi selesai (tanpa NIK, nama, tanggal lahir, atau alamat rinci).');
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal mengekspor data individu'));
    }
  };

  return (
    <div className="pd mx-auto max-w-7xl space-y-6 bg-[#F5F8FA] p-1 pb-12 text-[#12304A]">
      <DashboardStyles />

      <div className="flex flex-col gap-3 rounded-2xl border border-[#D4E2EC] bg-white px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <p className="pd-m text-[11px] font-semibold uppercase tracking-wider text-[#0E6D6E]">
            Entitas Induk Kependudukan Mikro
          </p>
          <h1 className="text-2xl font-semibold tracking-tight text-[#12304A]">
            Manajemen Data Individu
          </h1>
          <p className="mt-0.5 text-sm text-[#39556E]">
            NIK dan alamat KTP terenkripsi di server, disamarkan secara default, dan dicatat dalam audit akses sensitif.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => void handleExport()}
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
              <Plus className="h-4 w-4" /> Tambah Individu
            </button>
          )}
        </div>
      </div>

      {exportNotice && (
        <div className="flex items-center justify-between rounded-xl border border-[#159A9C]/40 bg-[#E8F6F6] px-4 py-2.5 text-xs text-[#0B4F50]">
          <span>{exportNotice}</span>
          <button type="button" onClick={() => setExportNotice(null)} className="underline">
            Tutup
          </button>
        </div>
      )}

      {error && (
        <ErrorState title="Gagal Memuat Individu" message={error} onRetry={() => void loadList()} />
      )}

      <Panel
        title={`Daftar Individu Terdata (${total} entri)`}
        right={
          <span className="inline-flex items-center gap-1 rounded-full border border-[#159A9C]/40 bg-[#E8F6F6] px-2.5 py-0.5 text-[11px] font-medium text-[#0B4F50]">
            <Lock className="h-3 w-3" /> NIK Tersamar
          </span>
        }
      >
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
                placeholder="Cari kode individu, pekerjaan, atau NIK 16 digit..."
                className="min-h-[40px] w-full rounded-lg border border-[#cbd5e1] bg-white pl-9 pr-3 text-sm text-[#12304A]"
              />
            </div>
            <div className="flex items-center gap-2">
              <select
                value={genderFilter}
                onChange={(e) => {
                  setGenderFilter(e.target.value);
                  setPage(1);
                }}
                aria-label="Filter jenis kelamin"
                className="min-h-[40px] rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm text-[#12304A]"
              >
                <option value="">Semua Gender</option>
                <option value="L">Laki-laki (L)</option>
                <option value="P">Perempuan (P)</option>
              </select>
            </div>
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
          <div className="p-8 text-center text-sm text-[#39556E]">Memuat data individu...</div>
        ) : items.length === 0 ? (
          <div className="p-10 text-center text-sm text-[#39556E]">
            Belum ada data individu pada cakupan wilayah dan filter ini.
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-[#e8e6e1] bg-[#F5F8FA] text-[12px] font-semibold text-[#12304A]">
                <tr>
                  <th className="px-4 py-3">Kode</th>
                  <th className="px-3 py-3">Nama & Status NIK</th>
                  <th className="px-3 py-3">Gender / Lahir</th>
                  <th className="hidden px-3 py-3 md:table-cell">Pendidikan & Pekerjaan</th>
                  <th className="hidden px-3 py-3 lg:table-cell">Wilayah</th>
                  <th className="px-3 py-3">Keluarga Aktif</th>
                  <th className="px-4 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#eef2f6]">
                {items.map((item) => (
                  <tr key={item.id} className="hover:bg-[#F5F8FA]">
                    <td className="pd-m px-4 py-3 text-xs font-medium text-[#12304A]">
                      {item.kode_individu}
                    </td>
                    <td className="px-3 py-3">
                      <p className="font-medium text-[#12304A]">{item.nama_lengkap}</p>
                      <p className="pd-m text-xs text-[#39556E]">
                        {item.has_nik ? `NIK: ${item.nik_masked ?? 'Terenkripsi'}` : 'NIK belum tercatat'}
                      </p>
                    </td>
                    <td className="px-3 py-3 text-xs text-[#12304A]">
                      {item.jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan'} /{' '}
                      {item.tahun_lahir ?? 'Tidak diketahui'}
                    </td>
                    <td className="hidden px-3 py-3 text-xs text-[#39556E] md:table-cell">
                      <div>{item.jenjang_pendidikan?.nama_jenjang || item.pendidikan_terakhir || '-'}</div>
                      <div>{item.pekerjaan || '-'}</div>
                    </td>
                    <td className="hidden px-3 py-3 text-xs text-[#39556E] lg:table-cell">
                      {formatRegionBadge(item.region)}
                    </td>
                    <td className="px-3 py-3 text-xs">
                      {item.active_family ? (
                        <span className="inline-flex rounded-full border border-[#159A9C]/40 bg-[#E8F6F6] px-2.5 py-0.5 font-medium text-[#0B4F50]">
                          {item.active_family.kode_keluarga} ({item.active_family.hubungan_kepala_keluarga})
                        </span>
                      ) : (
                        <span className="text-[#5C675F]">Belum tertaut keluarga</span>
                      )}
                    </td>
                    <td className="px-4 py-3 text-right">
                      <RowActions
                        onView={() => void openDetail(item)}
                        onEdit={canWrite ? () => void openEdit(item) : undefined}
                        onDelete={
                          canDelete
                            ? () => {
                                setSelected(item);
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
        <Pager page={page} pages={pages} total={total} noun="individu" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={mode === 'create' ? 'Tambah Data Individu Baru' : 'Perbarui Data Individu'}
        onConfirm={() => void handleSubmit()}
        confirmText={mode === 'create' ? 'Simpan Individu' : 'Simpan Perubahan'}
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
            <label htmlFor="ind-kode" className={LABEL}>Kode Internal Individu</label>
            <input
              id="ind-kode"
              value={formData.kode_individu}
              onChange={(e) => setFormData({ ...formData, kode_individu: e.target.value })}
              placeholder="Contoh: IND-1101-0001"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.kode_individu} />
          </div>
          <div>
            <label htmlFor="ind-nik" className={LABEL}>
              NIK 16 Digit (Opsional, dienkripsi)
            </label>
            <input
              id="ind-nik"
              value={formData.nik}
              onChange={(e) => setFormData({ ...formData, nik: e.target.value })}
              placeholder={mode === 'edit' ? 'Biarkan kosong bila tidak diubah' : 'Opsional 16 digit'}
              maxLength={16}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.nik} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ind-nama" className={LABEL}>Nama Lengkap</label>
            <input
              id="ind-nama"
              value={formData.nama_lengkap}
              onChange={(e) => setFormData({ ...formData, nama_lengkap: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.nama_lengkap} />
          </div>
          <div>
            <label htmlFor="ind-jk" className={LABEL}>Jenis Kelamin</label>
            <select
              id="ind-jk"
              value={formData.jenis_kelamin}
              onChange={(e) => setFormData({ ...formData, jenis_kelamin: e.target.value as 'L' | 'P' })}
              className={FIELD}
            >
              <option value="L">Laki-laki</option>
              <option value="P">Perempuan</option>
            </select>
          </div>
          <div>
            <label htmlFor="ind-kawin" className={LABEL}>Status Perkawinan</label>
            <select
              id="ind-kawin"
              value={formData.status_perkawinan}
              onChange={(e) => setFormData({ ...formData, status_perkawinan: e.target.value })}
              className={FIELD}
            >
              {MARITAL_OPTIONS.map((opt) => (
                <option key={opt} value={opt}>{opt}</option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor="ind-tpl" className={LABEL}>Tempat Lahir (Opsional)</label>
            <input
              id="ind-tpl"
              value={formData.tempat_lahir}
              onChange={(e) => setFormData({ ...formData, tempat_lahir: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="ind-tgl" className={LABEL}>Tanggal Lahir (Opsional)</label>
            <input
              id="ind-tgl"
              type="date"
              value={formData.tanggal_lahir}
              onChange={(e) => setFormData({ ...formData, tanggal_lahir: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="ind-pekerjaan" className={LABEL}>Pekerjaan</label>
            <input
              id="ind-pekerjaan"
              value={formData.pekerjaan}
              onChange={(e) => setFormData({ ...formData, pekerjaan: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="ind-jenjang" className={LABEL}>Jenjang Pendidikan Terakhir</label>
            <select
              id="ind-jenjang"
              value={formData.jenjang_pendidikan_id}
              onChange={(e) => {
                const val = e.target.value ? Number(e.target.value) : '';
                const matched = educationLevels.find((l) => l.id === val);
                setFormData({
                  ...formData,
                  jenjang_pendidikan_id: val,
                  pendidikan_terakhir: matched ? matched.nama_jenjang : formData.pendidikan_terakhir,
                });
              }}
              className={FIELD}
            >
              <option value="">Pilih master jenjang (opsional)</option>
              {educationLevels.map((lvl) => (
                <option key={lvl.id} value={lvl.id}>
                  {lvl.kode_jenjang} : {lvl.nama_jenjang}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor="ind-tgl-data" className={LABEL}>Tanggal Pendataan</label>
            <input
              id="ind-tgl-data"
              type="date"
              value={formData.tanggal_pendataan}
              onChange={(e) => setFormData({ ...formData, tanggal_pendataan: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="ind-sumber" className={LABEL}>Sumber Data</label>
            <input
              id="ind-sumber"
              value={formData.sumber_data}
              onChange={(e) => setFormData({ ...formData, sumber_data: e.target.value })}
              placeholder="Contoh: Pendataan Gampong 2026"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.sumber_data} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ind-alamat" className={LABEL}>Alamat KTP Rinci (Terenkripsi)</label>
            <input
              id="ind-alamat"
              value={formData.alamat_ktp}
              onChange={(e) => setFormData({ ...formData, alamat_ktp: e.target.value })}
              className={FIELD}
            />
          </div>
          <div className="sm:col-span-2 rounded-lg border border-[#D4E2EC] bg-[#F5F8FA] p-3">
            <p className="mb-2 text-xs font-semibold text-[#12304A]">Wilayah Resmi KTP / Asal</p>
            <CascadingRegionFilter value={formRegion} onChange={setFormRegion} variant="dashboard" />
            <FormFieldError errors={valErrors.regency_id} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDetailOpen}
        onClose={() => setIsDetailOpen(false)}
        title="Detail Data Individu"
        cancelText="Tutup"
      >
        {detailSensitive && (
          <div className="space-y-3 text-sm text-[#12304A]">
            <div className="flex items-start justify-between rounded-xl border border-[#D4E2EC] bg-[#F5F8FA] p-3">
              <div>
                <p className="pd-m text-xs text-[#39556E]">{detailSensitive.kode_individu}</p>
                <p className="text-base font-semibold">{detailSensitive.nama_lengkap}</p>
                <p className="pd-m text-xs text-[#39556E]">
                  NIK: {detailSensitive.has_nik ? detailSensitive.nik_masked : 'Tidak tercatat'}
                </p>
              </div>
              <button
                type="button"
                onClick={() => void handleLoadSensitiveInDetail()}
                className="inline-flex items-center gap-1 rounded-lg border border-[#12304A] bg-white px-2.5 py-1.5 text-xs font-medium text-[#12304A] hover:bg-[#EDF3F7]"
              >
                <UserPlus className="h-3.5 w-3.5" /> Muat Detail KTP (Teraudit)
              </button>
            </div>
            <div className="grid grid-cols-2 gap-2 text-xs">
              <div className="rounded-lg border border-[#e8e6e1] p-2.5">
                <span className="text-[#5C675F]">Tahun Lahir / Tgl Lahir</span>
                <p className="mt-0.5 font-medium">
                  {detailSensitive.tanggal_lahir ?? detailSensitive.tahun_lahir ?? 'Tidak dibuka'}
                </p>
              </div>
              <div className="rounded-lg border border-[#e8e6e1] p-2.5">
                <span className="text-[#5C675F]">Wilayah</span>
                <p className="mt-0.5 font-medium">{formatRegionBadge(detailSensitive.region)}</p>
              </div>
              <div className="col-span-2 rounded-lg border border-[#e8e6e1] p-2.5">
                <span className="text-[#5C675F]">Alamat KTP</span>
                <p className="mt-0.5 font-medium">
                  {detailSensitive.alamat_ktp ?? 'Disembunyikan secara default hingga akses detail dibuka.'}
                </p>
              </div>
            </div>
          </div>
        )}
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Data Individu"
        onConfirm={() => void handleDelete()}
        confirmText="Konfirmasi Hapus"
        confirmVariant="danger"
        isLoading={isSubmitting}
      >
        <p className="text-sm text-[#12304A]">
          Individu <strong>{selected?.kode_individu}</strong> akan dihapus secara lunak. Sistem menolak hapus bila individu masih berstatus anggota keluarga aktif.
        </p>
        {deleteError && <p className="mt-2 text-xs text-rose-700">{deleteError}</p>}
      </Modal>
    </div>
  );
}
