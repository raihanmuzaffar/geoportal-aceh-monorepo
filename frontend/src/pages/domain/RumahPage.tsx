import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, Download, Home, Plus, Search, Shield } from 'lucide-react';
import {
  downloadCsvBlob,
  socialProtectionService,
  type HouseItem,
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

const OWNERSHIP = ['Milik Sendiri', 'Kontrak/Sewa', 'Bebas Sewa', 'Dinas', 'Lainnya'];
const CONDITIONS = ['Layak Huni', 'Rusak Ringan', 'Rusak Sedang', 'Rusak Berat'];
const TYPES = ['Permanen', 'Semi Permanen', 'Non Permanen'];

export default function RumahPage() {
  const { can } = useRBAC();
  const canWrite = can('create', 'rumah');
  const canDelete = can('delete', 'rumah');

  const [items, setItems] = useState<HouseItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [conditionFilter, setConditionFilter] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [isMoveOpen, setIsMoveOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  const [selected, setSelected] = useState<HouseItem | null>(null);
  const [detailData, setDetailData] = useState<HouseItem | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');

  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [formData, setFormData] = useState({
    kode_rumah: '',
    alamat_lengkap: '',
    latitude: '',
    longitude: '',
    status_kepemilikan: 'Milik Sendiri',
    kondisi_bangunan: 'Layak Huni',
    jenis_bangunan: 'Permanen',
    jumlah_lantai: '1',
    sumber_air_layak: true,
    sanitasi_layak: true,
    tanggal_pendataan: new Date().toISOString().slice(0, 10),
    sumber_data: '',
  });

  const [moveForm, setMoveForm] = useState({
    keluarga_id: '',
    started_at: new Date().toISOString().slice(0, 10),
    catatan_kepindahan: '',
  });

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const loadList = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await socialProtectionService.listHouses({
        page,
        per_page: 10,
        search,
        kondisi_bangunan: conditionFilter,
        region: regionFilter,
      });
      setItems(res.items);
      setPages(Math.max(1, res.meta.last_page));
      setTotal(res.meta.total);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat data rumah'));
    } finally {
      setLoading(false);
    }
  }, [page, search, conditionFilter, regionFilter]);

  useEffect(() => {
    void loadList();
  }, [loadList]);

  const openCreate = () => {
    setMode('create');
    setSelected(null);
    setFormData({
      kode_rumah: '',
      alamat_lengkap: '',
      latitude: '',
      longitude: '',
      status_kepemilikan: 'Milik Sendiri',
      kondisi_bangunan: 'Layak Huni',
      jenis_bangunan: 'Permanen',
      jumlah_lantai: '1',
      sumber_air_layak: true,
      sanitasi_layak: true,
      tanggal_pendataan: new Date().toISOString().slice(0, 10),
      sumber_data: '',
    });
    setFormRegion({});
    setValErrors({});
    setGeneralError(null);
    setIsFormOpen(true);
  };

  const openEdit = async (item: HouseItem) => {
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
      const full = await socialProtectionService.getHouse(item.id, true);
      setFormData({
        kode_rumah: full.kode_rumah,
        alamat_lengkap: full.alamat_lengkap ?? '',
        latitude: full.latitude !== null ? String(full.latitude) : '',
        longitude: full.longitude !== null ? String(full.longitude) : '',
        status_kepemilikan: full.status_kepemilikan,
        kondisi_bangunan: full.kondisi_bangunan,
        jenis_bangunan: full.jenis_bangunan,
        jumlah_lantai: full.jumlah_lantai !== null ? String(full.jumlah_lantai) : '1',
        sumber_air_layak: full.sumber_air_layak ?? false,
        sanitasi_layak: full.sanitasi_layak ?? false,
        tanggal_pendataan: full.tanggal_pendataan ?? new Date().toISOString().slice(0, 10),
        sumber_data: full.sumber_data,
      });
      setIsFormOpen(true);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal membuka detail rumah'));
    }
  };

  const openDetail = async (item: HouseItem) => {
    setSelected(item);
    setDetailData(item);
    setIsDetailOpen(true);
    try {
      const full = await socialProtectionService.getHouse(item.id, true);
      setDetailData(full);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal membuka riwayat hunian'));
    }
  };

  const handleSubmit = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.kode_rumah.trim()) errors.kode_rumah = ['Kode rumah wajib diisi.'];
    if (!formData.alamat_lengkap.trim()) errors.alamat_lengkap = ['Alamat rumah wajib diisi.'];
    if (!formData.sumber_data.trim()) errors.sumber_data = ['Sumber data wajib diisi.'];
    if (!formRegion.regency_id && !formRegion.regency_code) errors.regency_id = ['Kabupaten/kota wajib dipilih.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload: Record<string, unknown> = {
        kode_rumah: formData.kode_rumah.trim(),
        alamat_lengkap: formData.alamat_lengkap.trim(),
        latitude: formData.latitude.trim() !== '' ? Number(formData.latitude) : null,
        longitude: formData.longitude.trim() !== '' ? Number(formData.longitude) : null,
        status_kepemilikan: formData.status_kepemilikan,
        kondisi_bangunan: formData.kondisi_bangunan,
        jenis_bangunan: formData.jenis_bangunan,
        jumlah_lantai: formData.jumlah_lantai ? Number(formData.jumlah_lantai) : null,
        sumber_air_layak: formData.sumber_air_layak,
        sanitasi_layak: formData.sanitasi_layak,
        tanggal_pendataan: formData.tanggal_pendataan,
        sumber_data: formData.sumber_data.trim(),
        regency_id: formRegion.regency_id ?? null,
        district_id: formRegion.district_id ?? null,
        village_id: formRegion.village_id ?? null,
        regency_code: formRegion.regency_code,
        district_code: formRegion.district_code,
        village_code: formRegion.village_code,
      };
      if (mode === 'create') {
        await socialProtectionService.createHouse(payload);
      } else if (selected) {
        await socialProtectionService.updateHouse(selected.id, payload);
      }
      setIsFormOpen(false);
      await loadList();
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan data rumah'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleMoveOccupancy = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      await socialProtectionService.moveFamilyOccupancy(selected.id, {
        keluarga_id: Number(moveForm.keluarga_id),
        started_at: moveForm.started_at,
        catatan_kepindahan: moveForm.catatan_kepindahan.trim() || 'Pindah hunian keluarga',
      });
      setIsMoveOpen(false);
      await loadList();
      if (isDetailOpen) {
        setDetailData(await socialProtectionService.getHouse(selected.id, true));
      }
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal mencatat hunian keluarga'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await socialProtectionService.deleteHouse(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadList();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus rumah'));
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
            Privat PostGIS SRID 4326 (Non-Publik)
          </p>
          <h1 className="text-2xl font-semibold tracking-tight text-[#12304A]">
            Manajemen Rumah & Riwayat Hunian
          </h1>
          <p className="mt-0.5 text-sm text-[#39556E]">
            Koordinat rumah bersifat privat (tidak tampil di GeoJSON publik) dan menyimpan histori perpindahan penghuni.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() =>
              void socialProtectionService
                .exportHousesCsv(regionFilter)
                .then((b) => downloadCsvBlob(b, 'rekap-rumah-teranonimasi.csv'))
                .catch((err) => setError(sanitizeErrorMessage(err, 'Gagal mengekspor data rumah')))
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
              <Plus className="h-4 w-4" /> Tambah Rumah
            </button>
          )}
        </div>
      </div>

      {error && <ErrorState title="Gagal Memuat Rumah" message={error} onRetry={() => void loadList()} />}

      <Panel
        title={`Daftar Rumah (${total} unit)`}
        right={
          <span className="inline-flex items-center gap-1 rounded-full border border-[#159A9C]/40 bg-[#E8F6F6] px-2.5 py-0.5 text-[11px] font-medium text-[#0B4F50]">
            <Shield className="h-3 w-3" /> Koordinat Terisolasi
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
                placeholder="Cari kode rumah, jenis bangunan, atau sumber..."
                className="min-h-[40px] w-full rounded-lg border border-[#cbd5e1] bg-white pl-9 pr-3 text-sm text-[#12304A]"
              />
            </div>
            <select
              value={conditionFilter}
              onChange={(e) => {
                setConditionFilter(e.target.value);
                setPage(1);
              }}
              aria-label="Filter kondisi bangunan"
              className="min-h-[40px] rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm text-[#12304A]"
            >
              <option value="">Semua Kondisi</option>
              {CONDITIONS.map((c) => (
                <option key={c} value={c}>{c}</option>
              ))}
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
          <div className="p-8 text-center text-sm text-[#39556E]">Memuat data rumah...</div>
        ) : items.length === 0 ? (
          <div className="p-10 text-center text-sm text-[#39556E]">Belum ada data rumah pada filter ini.</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-[#e8e6e1] bg-[#F5F8FA] text-[12px] font-semibold text-[#12304A]">
                <tr>
                  <th className="px-4 py-3">Kode Rumah</th>
                  <th className="px-3 py-3">Kondisi & Tipe</th>
                  <th className="px-3 py-3">Air & Sanitasi</th>
                  <th className="hidden px-3 py-3 lg:table-cell">Wilayah</th>
                  <th className="px-3 py-3">Penghuni Aktif</th>
                  <th className="px-4 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#eef2f6]">
                {items.map((h) => (
                  <tr key={h.id} className="hover:bg-[#F5F8FA]">
                    <td className="pd-m px-4 py-3 text-xs font-medium text-[#12304A]">{h.kode_rumah}</td>
                    <td className="px-3 py-3 text-xs">
                      <p className="font-medium text-[#12304A]">{h.kondisi_bangunan}</p>
                      <p className="text-[#39556E]">{h.jenis_bangunan} / {h.status_kepemilikan}</p>
                    </td>
                    <td className="px-3 py-3 text-xs text-[#39556E]">
                      Air: {h.sumber_air_layak === null ? 'Tidak tercatat' : h.sumber_air_layak ? 'Layak' : 'Belum layak'} /{' '}
                      Sanitasi: {h.sanitasi_layak === null ? 'Tidak tercatat' : h.sanitasi_layak ? 'Layak' : 'Belum layak'}
                    </td>
                    <td className="hidden px-3 py-3 text-xs text-[#39556E] lg:table-cell">
                      {formatRegionBadge(h.region)}
                    </td>
                    <td className="px-3 py-3 text-xs">
                      {h.active_occupancies_count ?? 0} keluarga aktif
                    </td>
                    <td className="px-4 py-3 text-right">
                      <RowActions
                        onView={() => void openDetail(h)}
                        onEdit={canWrite ? () => void openEdit(h) : undefined}
                        onDelete={
                          canDelete
                            ? () => {
                                setSelected(h);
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
        <Pager page={page} pages={pages} total={total} noun="rumah" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={mode === 'create' ? 'Tambah Rumah Baru' : 'Edit Data Rumah'}
        onConfirm={() => void handleSubmit()}
        confirmText={mode === 'create' ? 'Simpan Rumah' : 'Simpan Perubahan'}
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
            <label htmlFor="rmh-kode" className={LABEL}>Kode Rumah</label>
            <input
              id="rmh-kode"
              value={formData.kode_rumah}
              onChange={(e) => setFormData({ ...formData, kode_rumah: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.kode_rumah} />
          </div>
          <div>
            <label htmlFor="rmh-status" className={LABEL}>Status Kepemilikan</label>
            <select
              id="rmh-status"
              value={formData.status_kepemilikan}
              onChange={(e) => setFormData({ ...formData, status_kepemilikan: e.target.value })}
              className={FIELD}
            >
              {OWNERSHIP.map((o) => <option key={o} value={o}>{o}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="rmh-kondisi" className={LABEL}>Kondisi Bangunan</label>
            <select
              id="rmh-kondisi"
              value={formData.kondisi_bangunan}
              onChange={(e) => setFormData({ ...formData, kondisi_bangunan: e.target.value })}
              className={FIELD}
            >
              {CONDITIONS.map((c) => <option key={c} value={c}>{c}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="rmh-jenis" className={LABEL}>Jenis Bangunan</label>
            <select
              id="rmh-jenis"
              value={formData.jenis_bangunan}
              onChange={(e) => setFormData({ ...formData, jenis_bangunan: e.target.value })}
              className={FIELD}
            >
              {TYPES.map((t) => <option key={t} value={t}>{t}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="rmh-lat" className={LABEL}>Latitude Opsional (Biarkan kosong bila belum diukur)</label>
            <input
              id="rmh-lat"
              type="number"
              step="0.00001"
              value={formData.latitude}
              onChange={(e) => setFormData({ ...formData, latitude: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="rmh-lng" className={LABEL}>Longitude Opsional</label>
            <input
              id="rmh-lng"
              type="number"
              step="0.00001"
              value={formData.longitude}
              onChange={(e) => setFormData({ ...formData, longitude: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="rmh-tgl" className={LABEL}>Tanggal Pendataan</label>
            <input
              id="rmh-tgl"
              type="date"
              value={formData.tanggal_pendataan}
              onChange={(e) => setFormData({ ...formData, tanggal_pendataan: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="rmh-sumber" className={LABEL}>Sumber Data</label>
            <input
              id="rmh-sumber"
              value={formData.sumber_data}
              onChange={(e) => setFormData({ ...formData, sumber_data: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.sumber_data} />
          </div>
          <div className="flex items-center gap-4 sm:col-span-2">
            <label className="flex min-h-[40px] items-center gap-2 text-xs text-[#12304A]">
              <input
                type="checkbox"
                checked={formData.sumber_air_layak}
                onChange={(e) => setFormData({ ...formData, sumber_air_layak: e.target.checked })}
              />
              Sumber Air Minum Layak
            </label>
            <label className="flex min-h-[40px] items-center gap-2 text-xs text-[#12304A]">
              <input
                type="checkbox"
                checked={formData.sanitasi_layak}
                onChange={(e) => setFormData({ ...formData, sanitasi_layak: e.target.checked })}
              />
              Sanitasi / Jamban Layak
            </label>
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="rmh-alamat" className={LABEL}>Alamat Rumah Lengkap (Terenkripsi)</label>
            <input
              id="rmh-alamat"
              value={formData.alamat_lengkap}
              onChange={(e) => setFormData({ ...formData, alamat_lengkap: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.alamat_lengkap} />
          </div>
          <div className="sm:col-span-2 rounded-lg border border-[#D4E2EC] bg-[#F5F8FA] p-3">
            <p className="mb-2 text-xs font-semibold text-[#12304A]">Wilayah Administratif Rumah</p>
            <CascadingRegionFilter value={formRegion} onChange={setFormRegion} variant="dashboard" />
            <FormFieldError errors={valErrors.regency_id} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDetailOpen}
        onClose={() => setIsDetailOpen(false)}
        title={`Detail & Riwayat Penghuni (${detailData?.kode_rumah ?? ''})`}
        cancelText="Tutup"
        maxWidth="lg"
      >
        {detailData && (
          <div className="space-y-4 text-sm text-[#12304A]">
            <div className="flex items-start justify-between rounded-xl border border-[#D4E2EC] bg-[#F5F8FA] p-3">
              <div>
                <p className="font-semibold">{detailData.kode_rumah} ({detailData.kondisi_bangunan})</p>
                <p className="text-xs text-[#39556E]">
                  Alamat: {detailData.alamat_lengkap ?? 'Terenkripsi'}
                </p>
                <p className="pd-m text-xs text-[#39556E]">
                  Koordinat: {detailData.has_coordinates && detailData.latitude !== null
                    ? `${detailData.latitude}, ${detailData.longitude}`
                    : 'Belum diukur'}
                </p>
              </div>
              {canWrite && (
                <button
                  type="button"
                  onClick={() => {
                    setSelected(detailData);
                    setValErrors({});
                    setGeneralError(null);
                    setIsMoveOpen(true);
                  }}
                  className="inline-flex items-center gap-1 rounded-lg bg-[#0E5A82] px-3 py-1.5 text-xs font-medium text-white"
                >
                  <Home className="h-3.5 w-3.5" /> Catat Hunian / Pindah
                </button>
              )}
            </div>

            <div className="divide-y divide-[#eef2f6] rounded-xl border border-[#e8e6e1]">
              {(detailData.occupancies ?? []).length === 0 ? (
                <p className="p-3 text-xs text-[#5C675F]">Belum ada riwayat keluarga penghuni.</p>
              ) : (
                (detailData.occupancies ?? []).map((occ) => (
                  <div key={occ.id} className="flex items-center justify-between px-3 py-2 text-xs">
                    <div>
                      <p className="font-medium">{occ.keluarga?.kode_keluarga ?? `Keluarga #${occ.keluarga_id}`}</p>
                      <p className="text-[#5C675F]">
                        {occ.started_at} {occ.ended_at ? `s.d. ${occ.ended_at}` : '(Aktif menempati)'}
                      </p>
                    </div>
                    <span className="rounded-full bg-[#F5F8FA] px-2 py-0.5 font-medium text-[#12304A]">
                      {occ.status_hunian}
                    </span>
                  </div>
                ))
              )}
            </div>
          </div>
        )}
      </Modal>

      <Modal
        isOpen={isMoveOpen}
        onClose={() => setIsMoveOpen(false)}
        title="Catat Keluarga Menghuni Rumah Ini"
        onConfirm={() => void handleMoveOccupancy()}
        confirmText="Simpan Hunian"
        isLoading={isSubmitting}
      >
        {generalError && <p className="mb-3 text-xs text-rose-700">{generalError}</p>}
        <div className="space-y-3">
          <div>
            <label htmlFor="occ-kel" className={LABEL}>ID Keluarga</label>
            <input
              id="occ-kel"
              type="number"
              value={moveForm.keluarga_id}
              onChange={(e) => setMoveForm({ ...moveForm, keluarga_id: e.target.value })}
              className={FIELD}
            />
            <FormFieldError errors={valErrors.keluarga_id} />
          </div>
          <div>
            <label htmlFor="occ-date" className={LABEL}>Tanggal Mulai Menempati</label>
            <input
              id="occ-date"
              type="date"
              value={moveForm.started_at}
              onChange={(e) => setMoveForm({ ...moveForm, started_at: e.target.value })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="occ-note" className={LABEL}>Catatan Kepindahan</label>
            <input
              id="occ-note"
              value={moveForm.catatan_kepindahan}
              onChange={(e) => setMoveForm({ ...moveForm, catatan_kepindahan: e.target.value })}
              className={FIELD}
            />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Data Rumah"
        onConfirm={() => void handleDelete()}
        confirmText="Konfirmasi Hapus"
        confirmVariant="danger"
        isLoading={isSubmitting}
      >
        <p className="text-sm text-[#12304A]">
          Hapus rumah <strong>{selected?.kode_rumah}</strong>? Penghapusan ditolak jika masih berpenghuni aktif.
        </p>
        {deleteError && <p className="mt-2 text-xs text-rose-700">{deleteError}</p>}
      </Modal>
    </div>
  );
}
