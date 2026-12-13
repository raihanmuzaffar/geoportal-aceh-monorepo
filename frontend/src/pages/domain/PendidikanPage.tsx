import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search, AlertCircle } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import SectorMlPanel from '../../components/analytics/SectorMlPanel';
import SectorReadinessPanel from '../../components/analytics/SectorReadinessPanel';
import EducationAnalyticsDashboard from '../../components/analytics/education/EducationAnalyticsDashboard';
import EducationLevelPanel from '../../components/domain/EducationLevelPanel';
import {
  pendidikanService,
  type EducationLevelItem,
} from '../../services/pendidikanService';
import type { RegionFilterSelection } from '../../services/regionService';
import type { SekolahItem, SekolahLevel } from '../../services/types';
import { useRBAC } from '../../utils/rbac';
import { CardSkeleton } from '../../components/ui/LoadingSkeleton';
import ErrorState from '../../components/ui/ErrorState';
import FormFieldError from '../../components/ui/FormFieldError';
import {
  extractLaravelValidationErrors,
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
  sanitizeCsvCell,
} from '../../components/ui/dashboardKitUtils';

export type { SekolahItem };

const JENJANG_OPTIONS: SekolahLevel[] = ['SD', 'SMP', 'SMA', 'SMK'];
const PAGE_SIZE = 5;

export default function PendidikanPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<SekolahItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<SekolahItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');
  const [formValidationErrors, setFormValidationErrors] = useState<Record<string, string[]>>({});
  const [submitGeneralError, setSubmitGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [levelFilter, setLevelFilter] = useState<'ALL' | SekolahLevel>('ALL');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [regionTouched, setRegionTouched] = useState(false);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());

  const emptyForm = {
    nama_sekolah: '',
    jenjang: 'SMA' as SekolahLevel,
    jenjang_id: '' as number | '',
    status: 'Negeri' as 'Negeri' | 'Swasta',
    longitude: 95.3238,
    latitude: 5.5483,
  };
  const [formData, setFormData] = useState(emptyForm);
  const [jenjangOptions, setJenjangOptions] = useState<EducationLevelItem[]>([]);

  const loadLevels = useCallback(async () => {
    try {
      const res = await pendidikanService.listEducationLevels({ status_aktif: true, per_page: 50 });
      if (res.schemaNotReady) {
        setFetchError('Schema basis data belum tersedia. Tabel master jenjang pendidikan belum dibuat oleh migrasi.');
        setJenjangOptions([]);
      } else {
        setJenjangOptions(res.items);
      }
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : 'Gagal memuat master jenjang';
      if (message.startsWith('AKSES DITOLAK')) {
        setFetchError(message);
      } else {
        setFetchError(sanitizeErrorMessage(err, 'Gagal memuat master jenjang pendidikan'));
      }
    }
  }, []);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      const res = await pendidikanService.getAll(regionFilter);
      if (res.schemaNotReady) {
        setFetchError('Schema basis data satuan pendidikan belum tersedia. Jalankan migrasi tabel schools terlebih dahulu.');
        setDataList([]);
      } else {
        setDataList(res.items);
      }
    } catch (err: unknown) {
      setFetchError(sanitizeErrorMessage(err, 'Gagal memuat data pendidikan'));
    } finally {
      setIsLoading(false);
    }
  }, [regionFilter]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  useEffect(() => {
    loadLevels();
  }, [loadLevels]);

  const totalSekolah = dataList.length;
  const totalNegeri = useMemo(() => dataList.filter((d) => d.status === 'Negeri').length, [dataList]);
  const totalSwasta = useMemo(() => dataList.filter((d) => d.status === 'Swasta').length, [dataList]);
  const totalSmaSmk = useMemo(() => dataList.filter((d) => d.jenjang === 'SMA' || d.jenjang === 'SMK').length, [dataList]);
  const pct = (n: number) => `${totalSekolah ? Math.round((n / totalSekolah) * 100) : 0}% dari total`;

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return dataList.filter((s) => {
      const matchLevel = levelFilter === 'ALL' || s.jenjang === levelFilter;
      const matchQuery = !q || `${s.nama_sekolah} ${s.jenjang} ${s.status}`.toLowerCase().includes(q);
      return matchLevel && matchQuery;
    });
  }, [dataList, query, levelFilter]);

  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => {
    setPage(1);
  }, [query, levelFilter]);

  const exportCsv = () => {
    const head = ['ID', 'Nama Sekolah', 'Jenjang', 'Status', 'Longitude', 'Latitude'];
    const body = dataList.map((s) =>
      [s.id, s.nama_sekolah, s.jenjang, s.status, s.longitude ?? '', s.latitude ?? '']
        .map(sanitizeCsvCell)
        .join(',')
    );
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv;charset=utf-8;' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'data-pendidikan.csv';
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

  const handleOpenEdit = (item: SekolahItem) => {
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
      nama_sekolah: item.nama_sekolah,
      jenjang: item.jenjang,
      jenjang_id: item.jenjang_id ?? '',
      status: item.status,
      longitude: item.longitude ?? 95.3238,
      latitude: item.latitude ?? 5.5483,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.nama_sekolah.trim()) errors.name = ['Nama sekolah wajib diisi.'];
    if (formData.longitude < -180 || formData.longitude > 180 || formData.latitude < -90 || formData.latitude > 90) {
      errors.location = ['Koordinat Point berada di luar rentang longitude [-180..180] atau latitude [-90..90].'];
    }
    if (Object.keys(errors).length > 0) {
      setFormValidationErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setFormValidationErrors({});
    setSubmitGeneralError(null);

    try {
      const payload = {
        nama_sekolah: formData.nama_sekolah.trim(),
        jenjang: formData.jenjang,
        jenjang_id: formData.jenjang_id === '' ? null : Number(formData.jenjang_id),
        status: formData.status,
        longitude: Number(formData.longitude),
        latitude: Number(formData.latitude),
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
      };
      if (modalMode === 'create') {
        const created = await pendidikanService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await pendidikanService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      const valErrors = extractLaravelValidationErrors(err);
      if (Object.keys(valErrors).length > 0) setFormValidationErrors(valErrors);
      else setSubmitGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan data sekolah'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await pendidikanService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus data sekolah'));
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
    <div className="pd space-y-4">
      <DashboardStyles />
      <EducationAnalyticsDashboard
        area="admin"
        breadcrumbItems={[
          { label: 'Dashboard', to: '/dashboard' },
          { label: 'Pendidikan' },
        ]}
        schools={dataList}
        regionFilter={regionFilter}
        onRegionFilterChange={setRegionFilter}
        onExportCsv={exportCsv}
      />

      <PageHeader title="Data Satuan Pendidikan" onRefresh={loadData} isLoading={isLoading} onExport={can('export', 'pendidikan') ? exportCsv : undefined} />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <CardSkeleton count={4} />
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Sekolah" value={totalSekolah} unit="Unit" foot="Terdata di PostGIS" />
          <Kpi delay={120} label="Sekolah Negeri" value={totalNegeri} unit="Unit" foot={pct(totalNegeri)} />
          <Kpi delay={180} label="Sekolah Swasta" value={totalSwasta} unit="Unit" foot={pct(totalSwasta)} />
          <Kpi delay={240} label="Jenjang SMA / SMK" value={totalSmaSmk} unit="Unit" foot={pct(totalSmaSmk)} />
        </div>
      )}

      <Panel
        title="Rekapitulasi per Jenjang"
        delay={300}
        right={
          <div className="flex items-center gap-1 rounded-full bg-[#f1f0ed] p-1 text-xs">
            {(['ALL', ...JENJANG_OPTIONS] as const).map((lvl) => (
              <button
                key={lvl}
                type="button"
                onClick={() => setLevelFilter(lvl)}
                className={`rounded-full px-3 py-1 transition-colors ${
                  levelFilter === lvl ? 'bg-white font-medium text-[#141414] shadow-sm' : 'text-neutral-500'
                }`}
              >
                {lvl === 'ALL' ? 'Semua' : lvl}
              </button>
            ))}
          </div>
        }
      >
        <div className="grid grid-cols-1 gap-4 p-4 sm:grid-cols-4">
          {JENJANG_OPTIONS.map((lvl) => {
            const count = dataList.filter((d) => d.jenjang === lvl).length;
            const share = totalSekolah ? Math.round((count / totalSekolah) * 100) : 0;
            return (
              <div key={lvl} className="rounded-xl border border-[#e8e6e1] p-3">
                <div className="flex items-center justify-between text-xs text-neutral-500">
                  <span>Jenjang {lvl}</span>
                  <span className="pd-m font-semibold text-[#141414]">{count} unit</span>
                </div>
                <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-[#efeeeb]">
                  <div className="h-full rounded-full bg-[#141414]" style={{ width: `${share}%` }} />
                </div>
                <p className="pd-m mt-1.5 text-[10px] text-neutral-500">{share}% dari sekolah</p>
              </div>
            );
          })}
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
        title="Daftar Satuan Pendidikan"
        delay={360}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Cari sekolah, jenjang, status..."
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {can('create', 'pendidikan') && (
              <button
                type="button"
                onClick={handleOpenCreate}
                className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]"
              >
                <Plus className="h-3.5 w-3.5" /> Tambah Sekolah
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
              <th className="px-2 py-2.5 font-normal">Nama Sekolah</th>
              <th className="px-2 py-2.5 font-normal">Jenjang</th>
              <th className="px-2 py-2.5 font-normal">Status</th>
              <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Koordinat</th>
              <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={7} className="px-4 py-10 text-center text-xs text-neutral-400">
                  Memuat data...
                </td>
              </tr>
            )}
            {!isLoading && rows.length === 0 && (
              <tr>
                <td colSpan={7} className="px-4 py-10 text-center text-xs text-neutral-500">
                  {fetchError && dataList.length === 0
                    ? 'Data satuan pendidikan tidak dapat dimuat dari server.'
                    : dataList.length === 0
                      ? 'Belum ada data sekolah tercatat dari server.'
                      : 'Tidak ada sekolah yang cocok dengan filter.'}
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
                      aria-label={`Pilih ${s.nama_sekolah}`}
                      checked={checked.has(id)}
                      onChange={() => toggleCheck(id)}
                      className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]"
                    />
                  </td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">{s.nama_sekolah}</td>
                  <td className="px-2 py-3 text-xs">
                    <span className="inline-flex rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5">
                      {s.jenjang}
                    </span>
                  </td>
                  <td className="px-2 py-3 text-xs">
                    <span className={s.status === 'Negeri' ? 'font-medium text-emerald-700' : 'text-amber-700'}>
                      {s.status}
                    </span>
                  </td>
                  <td className="pd-m hidden px-2 py-3 text-xs text-neutral-500 lg:table-cell">
                    {s.longitude != null && s.latitude != null
                      ? `${s.latitude.toFixed(4)}, ${s.longitude.toFixed(4)}`
                      : '-'}
                  </td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => {
                        setSelectedItem(s);
                        setIsDetailModalOpen(true);
                      }}
                      onEdit={can('update', 'pendidikan') ? () => handleOpenEdit(s) : undefined}
                      onDelete={
                        can('delete', 'pendidikan')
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
        <Pager page={page} pages={pages} total={filtered.length} noun="sekolah" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah Satuan Pendidikan' : 'Edit Satuan Pendidikan'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan Sekolah' : 'Perbarui Sekolah'}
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
            <label htmlFor="pdk-nama" className={LABEL}>Nama Sekolah</label>
            <input
              id="pdk-nama"
              type="text"
              value={formData.nama_sekolah}
              onChange={(e) => setFormData({ ...formData, nama_sekolah: e.target.value })}
              placeholder="Contoh: SMAN 1 Banda Aceh"
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.name} />
          </div>
          <div>
            <label htmlFor="pdk-jenjang" className={LABEL}>Jenjang Pendidikan</label>
            <select
              id="pdk-jenjang"
              value={formData.jenjang}
              onChange={(e) => {
                const nextLevel = e.target.value as SekolahLevel;
                const matchedMaster = jenjangOptions.find(
                  (opt) => opt.kode_jenjang.toUpperCase() === nextLevel,
                );
                setFormData({
                  ...formData,
                  jenjang: nextLevel,
                  jenjang_id: matchedMaster ? matchedMaster.id : '',
                });
              }}
              className={FIELD}
            >
              {JENJANG_OPTIONS.map((j) => (
                <option key={j} value={j}>{j}</option>
              ))}
            </select>
            <FormFieldError errors={formValidationErrors.level} />
          </div>
          {jenjangOptions.length > 0 && (
            <div className="sm:col-span-2">
              <label htmlFor="pdk-jenjang-master" className={LABEL}>
                Master Jenjang Pendidikan (Opsional)
              </label>
              <select
                id="pdk-jenjang-master"
                value={formData.jenjang_id}
                onChange={(e) => {
                  const val = e.target.value ? Number(e.target.value) : '';
                  const found = jenjangOptions.find((opt) => opt.id === val);
                  const codeUpper = found?.kode_jenjang.toUpperCase();
                  const nextLevel =
                    codeUpper && JENJANG_OPTIONS.includes(codeUpper as SekolahLevel)
                      ? (codeUpper as SekolahLevel)
                      : formData.jenjang;
                  setFormData({ ...formData, jenjang_id: val, jenjang: nextLevel });
                }}
                className={FIELD}
              >
                <option value="">Otomatis berdasarkan jenjang ({formData.jenjang})</option>
                {jenjangOptions.map((opt) => (
                  <option key={opt.id} value={opt.id}>
                    {opt.kode_jenjang} - {opt.nama_jenjang}
                  </option>
                ))}
              </select>
              <FormFieldError errors={formValidationErrors.jenjang_id} />
            </div>
          )}
          <div>
            <label htmlFor="pdk-status" className={LABEL}>Status Sekolah</label>
            <select
              id="pdk-status"
              value={formData.status}
              onChange={(e) => setFormData({ ...formData, status: e.target.value as 'Negeri' | 'Swasta' })}
              className={FIELD}
            >
              <option value="Negeri">Negeri</option>
              <option value="Swasta">Swasta</option>
            </select>
            <FormFieldError errors={formValidationErrors.status} />
          </div>
          <div>
            <label htmlFor="pdk-lng" className={LABEL}>Longitude (X)</label>
            <input
              id="pdk-lng"
              type="number"
              step="0.0001"
              value={formData.longitude}
              onChange={(e) => setFormData({ ...formData, longitude: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="pdk-lat" className={LABEL}>Latitude (Y)</label>
            <input
              id="pdk-lat"
              type="number"
              step="0.0001"
              value={formData.latitude}
              onChange={(e) => setFormData({ ...formData, latitude: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.location} />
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
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteModalOpen}
        onClose={() => setIsDeleteModalOpen(false)}
        title="Konfirmasi Hapus Sekolah"
        confirmVariant="danger"
        confirmText="Hapus Sekarang"
        isLoading={isSubmitting}
        onConfirm={handleDeleteConfirm}
      >
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus <strong className="text-[#141414]">{selectedItem?.nama_sekolah}</strong>?
          Tindakan ini tidak dapat dibatalkan.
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
        title="Rincian Satuan Pendidikan"
        cancelText="Tutup"
      >
        {selectedItem && (
          <div className="space-y-3 text-xs">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.nama_sekolah}</h4>
              <p className="text-neutral-500">Jenjang {selectedItem.jenjang} · {selectedItem.status}</p>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="rounded-xl border border-[#e8e6e1] p-2.5">
                <span className="text-[11px] text-neutral-500">Longitude</span>
                <p className="pd-m mt-0.5 font-medium text-[#141414]">{selectedItem.longitude ?? '-'}</p>
              </div>
              <div className="rounded-xl border border-[#e8e6e1] p-2.5">
                <span className="text-[11px] text-neutral-500">Latitude</span>
                <p className="pd-m mt-0.5 font-medium text-[#141414]">{selectedItem.latitude ?? '-'}</p>
              </div>
            </div>
          </div>
        )}
      </Modal>

      <EducationLevelPanel onLevelsChanged={loadLevels} />

      <SectorReadinessPanel sector="pendidikan" title="Kesiapan Data dan Model Pendidikan" />

      <SectorMlPanel sector="pendidikan" title="Hasil Model ML Pendidikan" />
    </div>
  );
}
