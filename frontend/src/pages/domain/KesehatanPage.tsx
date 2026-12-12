import { useState, useMemo, useEffect, useCallback } from 'react';
import { Plus, Search, AlertCircle } from 'lucide-react';
import Modal from '../../components/ui/Modal';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import SectorMlPanel from '../../components/analytics/SectorMlPanel';
import SectorReadinessPanel from '../../components/analytics/SectorReadinessPanel';
import HealthServicesPanel from '../../components/domain/HealthServicesPanel';
import { kesehatanService } from '../../services/kesehatanService';
import type { RegionFilterSelection } from '../../services/regionService';
import type { FaskesItem, FaskesApiType } from '../../services/types';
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

export type { FaskesItem };

const JENIS_OPTIONS: FaskesApiType[] = ['RS', 'Puskesmas', 'Klinik'];
const PAGE_SIZE = 5;

const JENIS_LABEL: Record<FaskesApiType, string> = {
  RS: 'Rumah Sakit (RS)',
  Puskesmas: 'Puskesmas',
  Klinik: 'Klinik',
};

export default function KesehatanPage() {
  const { can } = useRBAC();
  const [dataList, setDataList] = useState<FaskesItem[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fetchError, setFetchError] = useState<string | null>(null);

  const [isFormModalOpen, setIsFormModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isDetailModalOpen, setIsDetailModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState<FaskesItem | null>(null);
  const [modalMode, setModalMode] = useState<'create' | 'edit'>('create');
  const [formValidationErrors, setFormValidationErrors] = useState<Record<string, string[]>>({});
  const [submitGeneralError, setSubmitGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [typeFilter, setTypeFilter] = useState<'ALL' | FaskesApiType>('ALL');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [regionTouched, setRegionTouched] = useState(false);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Set<string>>(new Set());

  const emptyForm = {
    nama_faskes: '',
    jenis: 'RS' as FaskesApiType,
    alamat: '',
    status_aktif: true,
    longitude: 95.3238,
    latitude: 5.5483,
  };
  const [formData, setFormData] = useState(emptyForm);

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setFetchError(null);
    try {
      const res = await kesehatanService.getAll(regionFilter);
      if (res.schemaNotReady) {
        setFetchError('Schema basis data fasilitas kesehatan belum tersedia. Jalankan migrasi tabel health_facilities terlebih dahulu.');
        setDataList([]);
      } else {
        setDataList(res.items);
      }
    } catch (err: unknown) {
      setFetchError(sanitizeErrorMessage(err, 'Gagal memuat data fasilitas kesehatan'));
    } finally {
      setIsLoading(false);
    }
  }, [regionFilter]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const totalFaskes = dataList.length;
  const totalRs = useMemo(() => dataList.filter((d) => d.jenis === 'RS').length, [dataList]);
  const totalPuskesmas = useMemo(() => dataList.filter((d) => d.jenis === 'Puskesmas').length, [dataList]);
  const totalKlinik = useMemo(() => dataList.filter((d) => d.jenis === 'Klinik').length, [dataList]);
  const pct = (n: number) => `${totalFaskes ? Math.round((n / totalFaskes) * 100) : 0}% dari total`;

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return dataList.filter((s) => {
      const matchType = typeFilter === 'ALL' || s.jenis === typeFilter;
      const matchQuery = !q || `${s.nama_faskes} ${s.jenis} ${s.alamat}`.toLowerCase().includes(q);
      return matchType && matchQuery;
    });
  }, [dataList, query, typeFilter]);

  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  useEffect(() => {
    setPage(1);
  }, [query, typeFilter]);

  const exportCsv = () => {
    const head = ['ID', 'Nama Fasilitas', 'Jenis', 'Alamat', 'Longitude', 'Latitude'];
    const body = dataList.map((s) =>
      [s.id, s.nama_faskes, s.jenis, s.alamat, s.longitude ?? '', s.latitude ?? '']
        .map(sanitizeCsvCell)
        .join(',')
    );
    const url = URL.createObjectURL(new Blob([[head.join(','), ...body].join('\n')], { type: 'text/csv;charset=utf-8;' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'data-fasilitas-kesehatan.csv';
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

  const handleOpenEdit = (item: FaskesItem) => {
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
      nama_faskes: item.nama_faskes,
      jenis: item.jenis,
      alamat: item.alamat,
      status_aktif: item.status_aktif ?? true,
      longitude: item.longitude ?? 95.3238,
      latitude: item.latitude ?? 5.5483,
    });
    setIsFormModalOpen(true);
  };

  const handleSubmitForm = async () => {
    const errors: Record<string, string[]> = {};
    if (!formData.nama_faskes.trim()) errors.name = ['Nama fasilitas kesehatan wajib diisi.'];
    if (!formData.alamat.trim()) errors.address = ['Alamat fasilitas wajib diisi.'];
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
        nama_faskes: formData.nama_faskes.trim(),
        jenis: formData.jenis,
        alamat: formData.alamat.trim(),
        status_aktif: formData.status_aktif,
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
        const created = await kesehatanService.create(payload);
        setDataList((prev) => [created, ...prev.filter((i) => i.id !== created.id)]);
      } else if (selectedItem) {
        const updated = await kesehatanService.update(selectedItem.id, payload);
        setDataList((prev) => prev.map((i) => (i.id === selectedItem.id ? updated : i)));
      }
      setIsFormModalOpen(false);
    } catch (err: unknown) {
      const valErrors = extractLaravelValidationErrors(err);
      if (Object.keys(valErrors).length > 0) setFormValidationErrors(valErrors);
      else setSubmitGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan data fasilitas kesehatan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeleteConfirm = async () => {
    if (!selectedItem) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await kesehatanService.delete(selectedItem.id);
      setDataList((prev) => prev.filter((i) => i.id !== selectedItem.id));
      setIsDeleteModalOpen(false);
      setSelectedItem(null);
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus fasilitas kesehatan'));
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
      <PageHeader title="Data Fasilitas Kesehatan" onRefresh={loadData} isLoading={isLoading} onExport={can('export', 'kesehatan') ? exportCsv : undefined} />

      {fetchError && <ErrorState error={fetchError} onRetry={loadData} isRetrying={isLoading} />}

      {isLoading && dataList.length === 0 ? (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <CardSkeleton count={4} />
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Kpi delay={60} label="Total Faskes" value={totalFaskes} unit="Lokasi" foot="Terdata di PostGIS" />
          <Kpi delay={120} label="Rumah Sakit" value={totalRs} unit="Unit" foot={pct(totalRs)} />
          <Kpi delay={180} label="Puskesmas" value={totalPuskesmas} unit="Unit" foot={pct(totalPuskesmas)} />
          <Kpi delay={240} label="Klinik" value={totalKlinik} unit="Unit" foot={pct(totalKlinik)} />
        </div>
      )}

      <Panel
        title="Sebaran Jenis Fasilitas Kesehatan"
        delay={300}
        right={
          <div className="flex items-center gap-1 rounded-full bg-[#f1f0ed] p-1 text-xs">
            {(['ALL', ...JENIS_OPTIONS] as const).map((t) => (
              <button
                key={t}
                type="button"
                onClick={() => setTypeFilter(t)}
                className={`rounded-full px-3 py-1 transition-colors ${
                  typeFilter === t ? 'bg-white font-medium text-[#141414] shadow-sm' : 'text-neutral-500'
                }`}
              >
                {t === 'ALL' ? 'Semua' : t}
              </button>
            ))}
          </div>
        }
      >
        <div className="grid grid-cols-1 gap-4 p-4 sm:grid-cols-3">
          {JENIS_OPTIONS.map((jenis) => {
            const count = dataList.filter((d) => d.jenis === jenis).length;
            const share = totalFaskes ? Math.round((count / totalFaskes) * 100) : 0;
            return (
              <div key={jenis} className="rounded-xl border border-[#e8e6e1] p-3">
                <div className="flex items-center justify-between text-xs text-neutral-500">
                  <span>{JENIS_LABEL[jenis]}</span>
                  <span className="pd-m font-semibold text-[#141414]">{count} unit</span>
                </div>
                <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-[#efeeeb]">
                  <div className="h-full rounded-full bg-[#141414]" style={{ width: `${share}%` }} />
                </div>
                <p className="pd-m mt-1.5 text-[10px] text-neutral-500">{share}% proporsi faskes</p>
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
        title="Daftar Fasilitas Kesehatan"
        delay={360}
        right={
          <div className="flex items-center gap-2">
            <label className="flex h-8 w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
              <Search className="h-3.5 w-3.5" />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Cari faskes, jenis, alamat..."
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {can('create', 'kesehatan') && (
              <button
                type="button"
                onClick={handleOpenCreate}
                className="flex h-8 items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium transition-colors hover:bg-[#f4f3f0]"
              >
                <Plus className="h-3.5 w-3.5" /> Tambah Faskes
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
              <th className="px-2 py-2.5 font-normal">Nama Fasilitas</th>
              <th className="px-2 py-2.5 font-normal">Jenis</th>
              <th className="hidden px-2 py-2.5 font-normal md:table-cell">Alamat</th>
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
                    ? 'Data fasilitas kesehatan tidak dapat dimuat dari server.'
                    : dataList.length === 0
                      ? 'Belum ada fasilitas kesehatan tercatat dari server.'
                      : 'Tidak ada fasilitas yang cocok dengan filter.'}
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
                      aria-label={`Pilih ${s.nama_faskes}`}
                      checked={checked.has(id)}
                      onChange={() => toggleCheck(id)}
                      className="h-3.5 w-3.5 rounded border-neutral-300 accent-[#141414]"
                    />
                  </td>
                  <td className="pd-m px-2 py-3 text-xs text-neutral-400">#{id.slice(-5).padStart(5, '0')}</td>
                  <td className="px-2 py-3 font-medium">
                    <span>{s.nama_faskes}</span>
                    {s.status_aktif === false && (
                      <span className="ml-2 inline-flex rounded-full border border-neutral-200 bg-neutral-100 px-2 py-0.5 text-[11px] font-medium text-neutral-600">
                        Nonaktif
                      </span>
                    )}
                  </td>
                  <td className="px-2 py-3 text-xs">
                    <span className="inline-flex rounded-full border border-[#e3e1dc] bg-white px-2.5 py-0.5">
                      {s.jenis}
                    </span>
                  </td>
                  <td className="hidden max-w-xs truncate px-2 py-3 text-xs text-neutral-600 md:table-cell">
                    {s.alamat || '-'}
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
                      onEdit={can('update', 'kesehatan') ? () => handleOpenEdit(s) : undefined}
                      onDelete={
                        can('delete', 'kesehatan')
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
        <Pager page={page} pages={pages} total={filtered.length} noun="faskes" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormModalOpen}
        onClose={() => setIsFormModalOpen(false)}
        title={modalMode === 'create' ? 'Tambah Fasilitas Kesehatan' : 'Edit Fasilitas Kesehatan'}
        onConfirm={handleSubmitForm}
        confirmText={modalMode === 'create' ? 'Simpan Faskes' : 'Perbarui Faskes'}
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
            <label htmlFor="fsk-nama" className={LABEL}>Nama Fasilitas Kesehatan</label>
            <input
              id="fsk-nama"
              type="text"
              value={formData.nama_faskes}
              onChange={(e) => setFormData({ ...formData, nama_faskes: e.target.value })}
              placeholder="Contoh: RSUD dr. Zainoel Abidin"
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.name} />
          </div>
          <div>
            <label htmlFor="fsk-jenis" className={LABEL}>Jenis Fasilitas</label>
            <select
              id="fsk-jenis"
              value={formData.jenis}
              onChange={(e) => setFormData({ ...formData, jenis: e.target.value as FaskesApiType })}
              className={FIELD}
            >
              {JENIS_OPTIONS.map((j) => (
                <option key={j} value={j}>{JENIS_LABEL[j]}</option>
              ))}
            </select>
            <FormFieldError errors={formValidationErrors.type} />
          </div>
          <div>
            <label htmlFor="fsk-alamat" className={LABEL}>Alamat Lengkap</label>
            <input
              id="fsk-alamat"
              type="text"
              value={formData.alamat}
              onChange={(e) => setFormData({ ...formData, alamat: e.target.value })}
              placeholder="Contoh: Jl. Tgk Daud Beureueh No. 108"
              className={FIELD}
              required
            />
            <FormFieldError errors={formValidationErrors.address} />
          </div>
          <div>
            <label htmlFor="fsk-lng" className={LABEL}>Longitude (X)</label>
            <input
              id="fsk-lng"
              type="number"
              step="0.0001"
              value={formData.longitude}
              onChange={(e) => setFormData({ ...formData, longitude: Number(e.target.value) })}
              className={FIELD}
            />
          </div>
          <div>
            <label htmlFor="fsk-lat" className={LABEL}>Latitude (Y)</label>
            <input
              id="fsk-lat"
              type="number"
              step="0.0001"
              value={formData.latitude}
              onChange={(e) => setFormData({ ...formData, latitude: Number(e.target.value) })}
              className={FIELD}
            />
            <FormFieldError errors={formValidationErrors.location} />
          </div>
          <div className="sm:col-span-2">
            <label
              htmlFor="fsk-status-aktif"
              className="flex min-h-[44px] cursor-pointer items-center gap-2.5 rounded-xl border border-[#e8e6e1] bg-[#faf9f7] px-3 py-2 text-sm text-[#141414]"
            >
              <input
                id="fsk-status-aktif"
                type="checkbox"
                checked={formData.status_aktif}
                onChange={(e) => setFormData({ ...formData, status_aktif: e.target.checked })}
                className="h-4 w-4 accent-[#141414]"
              />
              <span>Fasilitas aktif beroperasi (dapat menerima unit layanan kesehatan)</span>
            </label>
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
        title="Konfirmasi Hapus Faskes"
        confirmVariant="danger"
        confirmText="Hapus Sekarang"
        isLoading={isSubmitting}
        onConfirm={handleDeleteConfirm}
      >
        <p className="text-neutral-600">
          Apakah Anda yakin ingin menghapus <strong className="text-[#141414]">{selectedItem?.nama_faskes}</strong>?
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
        title="Rincian Fasilitas Kesehatan"
        cancelText="Tutup"
      >
        {selectedItem && (
          <div className="space-y-3 text-xs">
            <div className="rounded-xl border border-[#e8e6e1] bg-[#f4f3f0] p-3">
              <h4 className="text-base font-semibold">{selectedItem.nama_faskes}</h4>
              <p className="text-neutral-500">{JENIS_LABEL[selectedItem.jenis]}</p>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="col-span-2 rounded-xl border border-[#e8e6e1] p-2.5">
                <span className="text-[11px] text-neutral-500">Alamat</span>
                <p className="mt-0.5 font-medium text-[#141414]">{selectedItem.alamat || '-'}</p>
              </div>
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

      <HealthServicesPanel facilities={dataList} regionFilter={regionFilter} />

      <SectorReadinessPanel sector="kesehatan" title="Kesiapan Data dan Model Kesehatan" />

      <SectorMlPanel sector="kesehatan" title="Hasil Model ML Kesehatan" />
    </div>
  );
}
