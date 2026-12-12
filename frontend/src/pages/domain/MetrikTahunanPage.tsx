import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, CheckCircle2, Plus, Search } from 'lucide-react';
import {
  annualMetricService,
  type AnnualMetricRecord,
  type AnnualMlReadiness,
} from '../../services/annualMetricService';
import type { SectorSlug } from '../../services/publicSummaryService';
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

const SECTORS: Array<{ slug: SectorSlug; label: string; targets: string }> = [
  { slug: 'kependudukan', label: 'Kependudukan', targets: 'population_cluster & population_forecast' },
  { slug: 'pendidikan', label: 'Pendidikan', targets: 'education_indicator_rf' },
  { slug: 'kesehatan', label: 'Kesehatan', targets: 'health_region_cluster' },
  { slug: 'pertanian', label: 'Pertanian', targets: 'agriculture_region_cluster' },
  { slug: 'kebencanaan', label: 'Kebencanaan', targets: 'disaster_risk_classification' },
];

export default function MetrikTahunanPage() {
  const { can, isUser } = useRBAC();
  const canWrite = can('create', 'annual_metrics');
  const canDelete = can('delete', 'annual_metrics');

  const [sector, setSector] = useState<SectorSlug>('kependudukan');
  const [items, setItems] = useState<AnnualMetricRecord[]>([]);
  const [readiness, setReadiness] = useState<AnnualMlReadiness | null>(null);
  const [schemaNotReady, setSchemaNotReady] = useState(false);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [yearFilter, setYearFilter] = useState<string>('');
  const [search, setSearch] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isFormOpen, setIsFormOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [selected, setSelected] = useState<AnnualMetricRecord | null>(null);
  const [mode, setMode] = useState<'create' | 'edit'>('create');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [formRegion, setFormRegion] = useState<RegionFilterSelection>({});
  const [formState, setFormState] = useState<Record<string, string>>({});

  const loadData = useCallback(async () => {
    setIsLoading(true);
    setError(null);
    try {
      const [listRes, readyRes] = await Promise.all([
        annualMetricService.list(sector, {
          page,
          per_page: 10,
          tahun: yearFilter && /^\d+$/.test(yearFilter) ? Number(yearFilter) : '',
          search,
          region: regionFilter,
        }),
        isUser ? Promise.resolve(null) : annualMetricService.getMlReadiness(sector).catch(() => null),
      ]);
      setItems(listRes.items);
      setPages(Math.max(1, listRes.meta.last_page));
      setTotal(listRes.meta.total);
      setSchemaNotReady(Boolean(listRes.schemaNotReady || readyRes?.schemaNotReady));
      setReadiness(readyRes?.data ?? null);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat metrik tahunan sektor'));
    } finally {
      setIsLoading(false);
    }
  }, [sector, page, yearFilter, search, regionFilter, isUser]);

  useEffect(() => {
    void loadData();
  }, [loadData]);

  const toFormRecord = (rec?: AnnualMetricRecord | null): Record<string, string> => ({
    tahun: rec ? String(rec.tahun) : String(new Date().getFullYear()),
    sumber_data: rec?.sumber_data ?? '',
    jumlah_penduduk: rec?.jumlah_penduduk != null ? String(rec.jumlah_penduduk) : '',
    kepadatan_penduduk_per_km2: rec?.kepadatan_penduduk_per_km2 != null ? String(rec.kepadatan_penduduk_per_km2) : '',
    laju_pertumbuhan_penduduk_persen:
      rec?.laju_pertumbuhan_penduduk_persen != null ? String(rec.laju_pertumbuhan_penduduk_persen) : '',
    jumlah_murid_sd: rec?.jumlah_murid_sd != null ? String(rec.jumlah_murid_sd) : '',
    jumlah_murid_smp: rec?.jumlah_murid_smp != null ? String(rec.jumlah_murid_smp) : '',
    jumlah_murid_sma: rec?.jumlah_murid_sma != null ? String(rec.jumlah_murid_sma) : '',
    jumlah_guru: rec?.jumlah_guru != null ? String(rec.jumlah_guru) : '',
    jumlah_kasus_penyakit: rec?.jumlah_kasus_penyakit != null ? String(rec.jumlah_kasus_penyakit) : '',
    jumlah_faskes: rec?.jumlah_faskes != null ? String(rec.jumlah_faskes) : '',
    jumlah_tenaga_medis: rec?.jumlah_tenaga_medis != null ? String(rec.jumlah_tenaga_medis) : '',
    indeks_sanitasi: rec?.indeks_sanitasi != null ? String(rec.indeks_sanitasi) : '',
    kategori_risiko: rec?.kategori_risiko ?? '',
    komoditas: rec?.komoditas ?? '',
    musim_tanam: rec?.musim_tanam ?? '',
    luas_panen_ha: rec?.luas_panen_ha != null ? String(rec.luas_panen_ha) : '',
    produksi_ton: rec?.produksi_ton != null ? String(rec.produksi_ton) : '',
    produktivitas: rec?.produktivitas != null ? String(rec.produktivitas) : '',
    curah_hujan_mm: rec?.curah_hujan_mm != null ? String(rec.curah_hujan_mm) : '',
    jenis_bencana: rec?.jenis_bencana ?? '',
    jumlah_kejadian: rec?.jumlah_kejadian != null ? String(rec.jumlah_kejadian) : '0',
    warga_terdampak: rec?.warga_terdampak != null ? String(rec.warga_terdampak) : '0',
  });

  const openCreate = () => {
    setMode('create');
    setSelected(null);
    setValErrors({});
    setGeneralError(null);
    setFormRegion({});
    setFormState(toFormRecord(null));
    setIsFormOpen(true);
  };

  const openEdit = (item: AnnualMetricRecord) => {
    setMode('edit');
    setSelected(item);
    setValErrors({});
    setGeneralError(null);
    setFormRegion({
      province_code: item.region?.province?.kode_provinsi,
      regency_code: item.region?.regency?.kode_kabupaten_kota,
      regency_id: item.regency_id,
      district_code: item.region?.district?.kode_kecamatan,
      district_id: item.district_id,
      village_code: item.region?.village?.kode_kelurahan_desa,
      village_id: item.village_id,
    });
    setFormState(toFormRecord(item));
    setIsFormOpen(true);
  };

  const parseOptNum = (key: string) => {
    const val = (formState[key] ?? '').trim();
    return val === '' ? null : Number(val);
  };

  const handleSubmit = async () => {
    const errors: Record<string, string[]> = {};
    if (!formRegion.regency_code && !formRegion.regency_id) {
      errors.regency_id = ['Kabupaten/kota pada master wilayah wajib dipilih.'];
    }
    if (!formState.sumber_data?.trim()) errors.sumber_data = ['Sumber data wajib diisi.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    const basePayload: Record<string, unknown> = {
      regency_id: formRegion.regency_id ?? null,
      district_id: formRegion.district_id ?? null,
      village_id: formRegion.village_id ?? null,
      regency_code: formRegion.regency_code,
      district_code: formRegion.district_code,
      village_code: formRegion.village_code,
      tahun: Number(formState.tahun),
      sumber_data: formState.sumber_data.trim(),
    };

    if (sector === 'kependudukan') {
      basePayload.jumlah_penduduk = parseOptNum('jumlah_penduduk');
      basePayload.kepadatan_penduduk_per_km2 = parseOptNum('kepadatan_penduduk_per_km2');
      basePayload.laju_pertumbuhan_penduduk_persen = parseOptNum('laju_pertumbuhan_penduduk_persen');
    } else if (sector === 'pendidikan') {
      basePayload.jumlah_murid_sd = parseOptNum('jumlah_murid_sd');
      basePayload.jumlah_murid_smp = parseOptNum('jumlah_murid_smp');
      basePayload.jumlah_murid_sma = parseOptNum('jumlah_murid_sma');
      basePayload.jumlah_guru = parseOptNum('jumlah_guru');
    } else if (sector === 'kesehatan') {
      basePayload.jumlah_kasus_penyakit = parseOptNum('jumlah_kasus_penyakit');
      basePayload.jumlah_faskes = parseOptNum('jumlah_faskes');
      basePayload.jumlah_tenaga_medis = parseOptNum('jumlah_tenaga_medis');
      basePayload.indeks_sanitasi = parseOptNum('indeks_sanitasi');
      basePayload.kategori_risiko = formState.kategori_risiko || null;
    } else if (sector === 'pertanian') {
      basePayload.komoditas = formState.komoditas?.trim();
      basePayload.musim_tanam = formState.musim_tanam?.trim() || null;
      basePayload.luas_panen_ha = parseOptNum('luas_panen_ha');
      basePayload.produksi_ton = parseOptNum('produksi_ton');
      basePayload.produktivitas = parseOptNum('produktivitas');
      basePayload.curah_hujan_mm = parseOptNum('curah_hujan_mm');
    } else {
      basePayload.jenis_bencana = formState.jenis_bencana?.trim();
      basePayload.jumlah_kejadian = parseOptNum('jumlah_kejadian') ?? 0;
      basePayload.warga_terdampak = parseOptNum('warga_terdampak') ?? 0;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      if (mode === 'create') {
        await annualMetricService.create(sector, basePayload);
      } else if (selected) {
        await annualMetricService.update(sector, selected.id, basePayload);
      }
      setIsFormOpen(false);
      await loadData();
    } catch (err: unknown) {
      const extracted = extractLaravelValidationErrors(err);
      if (Object.keys(extracted).length > 0) setValErrors(extracted);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan metrik tahunan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await annualMetricService.remove(sector, selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadData();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus metrik tahunan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const currentMeta = SECTORS.find((s) => s.slug === sector)!;

  return (
    <div className="pd space-y-3">
      <DashboardStyles />
      <div>
        <h1 className="text-[26px] font-medium tracking-tight">Metrik Sektoral Tahunan</h1>
        <p className="text-xs text-neutral-600">
          Observasi agregat terstruktur per grain wilayah-tahun untuk analitik historis dan kesiapan fitur 6 target ML.
        </p>
      </div>

      <div className="flex flex-wrap gap-1.5 rounded-xl border border-[#e3e1dc] bg-white p-1.5">
        {SECTORS.map((s) => (
          <button
            key={s.slug}
            type="button"
            onClick={() => {
              setSector(s.slug);
              setPage(1);
            }}
            className={`min-h-[40px] rounded-lg px-3.5 text-xs font-medium transition-colors ${
              sector === s.slug ? 'bg-[#141414] text-white' : 'text-neutral-600 hover:bg-[#f4f3f0]'
            }`}
          >
            {s.label}
          </button>
        ))}
      </div>

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Kpi delay={60} label="Observasi Tersimpan" value={schemaNotReady ? 0 : (readiness?.total_rows ?? total)} unit="Baris" foot={currentMeta.targets} />
        <Kpi delay={120} label="Terverifikasi" value={schemaNotReady ? 0 : (readiness?.verified_rows ?? 0)} unit="Baris" foot="Provenance & sumber tercatat" />
        <Kpi delay={180} label="Cakupan Kab/Kota" value={schemaNotReady ? 0 : (readiness?.distinct_regencies ?? 0)} unit="Wilayah" foot={`Tahun: ${schemaNotReady ? '-' : readiness?.years?.join(', ') || '-'}`} />
      </div>

      {schemaNotReady ? (
        <div role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900">
          <p className="m-0 font-semibold">Schema metrik tahunan sektor ini belum tersedia</p>
          <p className="m-0">
            Tabel metrik tahunan belum dibuat oleh migrasi. Angka di atas tidak mewakili data nol; pengisian metrik
            dinonaktifkan sampai schema tersedia.
          </p>
        </div>
      ) : null}

      {readiness && (
        <div className="rounded-xl border border-[#e8e6e1] bg-white p-4 text-xs">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="font-semibold text-[#141414]">Status Kesiapan Fitur ML ({currentMeta.label})</span>
            <div className="flex flex-wrap gap-2">
              {Object.entries(readiness.target_readiness).map(([target, ready]) => (
                <span
                  key={target}
                  className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[11px] font-medium ${
                    ready
                      ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                      : 'border-amber-200 bg-amber-50 text-amber-800'
                  }`}
                >
                  {ready && <CheckCircle2 className="h-3 w-3" aria-hidden="true" />}
                  {target}: {ready ? 'Siap' : 'Belum memenuhi syarat'}
                </span>
              ))}
            </div>
          </div>
          {readiness.notes.length > 0 && (
            <ul className="mt-2 list-disc space-y-1 pl-4 text-neutral-600">
              {readiness.notes.map((n) => (
                <li key={n}>{n}</li>
              ))}
            </ul>
          )}
        </div>
      )}

      <Panel title="Filter Wilayah & Tahun" delay={220}>
        <div className="space-y-3 p-4">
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

      <Panel
        title={`Data Metrik Tahunan - ${currentMeta.label}`}
        delay={260}
        right={
          <div className="flex flex-wrap items-center gap-2">
            <input
              type="number"
              min={1945}
              max={2100}
              value={yearFilter}
              onChange={(e) => {
                setYearFilter(e.target.value);
                setPage(1);
              }}
              placeholder="Tahun"
              aria-label="Filter tahun"
              className="min-h-[36px] w-24 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-[#141414]"
            />
            <label className="flex min-h-[36px] w-44 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-52">
              <Search className="h-3.5 w-3.5" aria-hidden="true" />
              <input
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  setPage(1);
                }}
                placeholder="Cari kode wilayah, sumber..."
                aria-label="Cari metrik tahunan"
                className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
              />
            </label>
            {canWrite && (
              <button
                type="button"
                onClick={openCreate}
                disabled={schemaNotReady}
                className="flex min-h-[44px] items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium hover:bg-[#f4f3f0] disabled:cursor-not-allowed disabled:opacity-50"
              >
                <Plus className="h-3.5 w-3.5" aria-hidden="true" /> Input Metrik
              </button>
            )}
          </div>
        }
      >
        {error && (
          <div className="p-3">
            <ErrorState error={error} onRetry={loadData} isRetrying={isLoading} />
          </div>
        )}
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="pd-m border-b border-[#e8e6e1] text-[10px] uppercase text-neutral-500">
                <th className="px-4 py-2.5 font-normal">Kode</th>
                <th className="px-2 py-2.5 font-normal">Wilayah</th>
                <th className="px-2 py-2.5 font-normal">Tahun</th>
                <th className="px-2 py-2.5 font-normal">Indikator Utama</th>
                <th className="hidden px-2 py-2.5 font-normal md:table-cell">Sumber</th>
                <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
              </tr>
            </thead>
            <tbody>
              {isLoading && items.length === 0 && (
                <tr>
                  <td colSpan={6} className="px-4 py-8 text-center text-xs text-neutral-500">
                    Memuat metrik tahunan...
                  </td>
                </tr>
              )}
              {!isLoading && items.length === 0 && (
                <tr>
                  <td colSpan={6} className="px-4 py-8 text-center text-xs text-neutral-500">
                    Belum ada observasi metrik tahunan pada sektor ini.
                  </td>
                </tr>
              )}
              {items.map((row) => (
                <tr key={row.id} className="border-b border-[#efeeeb] last:border-0 hover:bg-[#faf9f7]">
                  <td className="pd-m px-4 py-3 text-xs font-semibold">{row.kode_wilayah}</td>
                  <td className="px-2 py-3 text-xs text-neutral-700">{formatRegionBadge(row.region)}</td>
                  <td className="pd-m px-2 py-3 text-xs">{row.tahun}</td>
                  <td className="px-2 py-3 text-xs text-[#141414]">
                    {sector === 'kependudukan' &&
                      `Penduduk: ${formatNullableNumber(row.jumlah_penduduk)} | Kepadatan: ${formatNullableNumber(row.kepadatan_penduduk_per_km2)}`}
                    {sector === 'pendidikan' &&
                      `SD: ${formatNullableNumber(row.jumlah_murid_sd)} | SMP: ${formatNullableNumber(row.jumlah_murid_smp)} | SMA: ${formatNullableNumber(row.jumlah_murid_sma)}`}
                    {sector === 'kesehatan' &&
                      `Kasus: ${formatNullableNumber(row.jumlah_kasus_penyakit)} | Faskes: ${formatNullableNumber(row.jumlah_faskes)} | Risiko: ${row.kategori_risiko ?? 'Belum tersedia'}`}
                    {sector === 'pertanian' &&
                      `${row.komoditas ?? '-'} | Produktivitas: ${formatNullableNumber(row.produktivitas)} ton/ha`}
                    {sector === 'kebencanaan' &&
                      `${row.jenis_bencana ?? '-'} | Kejadian: ${formatNullableNumber(row.jumlah_kejadian)} | Terdampak: ${formatNullableNumber(row.warga_terdampak)}`}
                  </td>
                  <td className="hidden px-2 py-3 text-xs text-neutral-600 md:table-cell">{row.sumber_data}</td>
                  <td className="px-4 py-3 text-right">
                    <RowActions
                      onView={() => {
                        setSelected(row);
                        setIsDetailOpen(true);
                      }}
                      onEdit={canWrite ? () => openEdit(row) : undefined}
                      onDelete={
                        canDelete
                          ? () => {
                              setSelected(row);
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
        <Pager page={page} pages={pages} total={total} noun="observasi" onChange={setPage} />
      </Panel>

      <Modal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        title={`${mode === 'create' ? 'Input' : 'Edit'} Metrik Tahunan ${currentMeta.label}`}
        onConfirm={handleSubmit}
        confirmText={mode === 'create' ? 'Simpan Metrik' : 'Perbarui Metrik'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        {generalError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-500" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="space-y-4">
          <div className="rounded-lg border border-[#e8e6e1] bg-[#faf9f7] p-3">
            <p className="mb-2 text-xs font-medium text-neutral-700">Wilayah Administratif (Wajib minimal Kabupaten/Kota)</p>
            <CascadingRegionFilter value={formRegion} onChange={setFormRegion} variant="dashboard" />
            <FormFieldError errors={valErrors.regency_id} />
          </div>

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <label htmlFor="mtr-tahun" className={LABEL}>Tahun</label>
              <input
                id="mtr-tahun"
                type="number"
                value={formState.tahun ?? ''}
                onChange={(e) => setFormState({ ...formState, tahun: e.target.value })}
                className={FIELD}
              />
              <FormFieldError errors={valErrors.tahun} />
            </div>
            <div>
              <label htmlFor="mtr-sumber" className={LABEL}>Sumber Data</label>
              <input
                id="mtr-sumber"
                type="text"
                value={formState.sumber_data ?? ''}
                onChange={(e) => setFormState({ ...formState, sumber_data: e.target.value })}
                placeholder="Contoh: BPS Provinsi Aceh 2024"
                className={FIELD}
              />
              <FormFieldError errors={valErrors.sumber_data} />
            </div>

            {sector === 'kependudukan' && (
              <>
                <div>
                  <label htmlFor="mtr-pop" className={LABEL}>Jumlah Penduduk (Wajib &gt; 0)</label>
                  <input id="mtr-pop" type="number" value={formState.jumlah_penduduk ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_penduduk: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.jumlah_penduduk} />
                </div>
                <div>
                  <label htmlFor="mtr-dens" className={LABEL}>Kepadatan / km2 (Opsional)</label>
                  <input id="mtr-dens" type="number" step="0.01" value={formState.kepadatan_penduduk_per_km2 ?? ''} onChange={(e) => setFormState({ ...formState, kepadatan_penduduk_per_km2: e.target.value })} className={FIELD} />
                </div>
                <div>
                  <label htmlFor="mtr-growth" className={LABEL}>Laju Pertumbuhan % (Opsional)</label>
                  <input id="mtr-growth" type="number" step="0.01" value={formState.laju_pertumbuhan_penduduk_persen ?? ''} onChange={(e) => setFormState({ ...formState, laju_pertumbuhan_penduduk_persen: e.target.value })} className={FIELD} />
                </div>
              </>
            )}

            {sector === 'pendidikan' && (
              <>
                <div>
                  <label htmlFor="mtr-sd" className={LABEL}>Jumlah Murid SD (Wajib &gt; 0)</label>
                  <input id="mtr-sd" type="number" value={formState.jumlah_murid_sd ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_murid_sd: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.jumlah_murid_sd} />
                </div>
                <div>
                  <label htmlFor="mtr-smp" className={LABEL}>Jumlah Murid SMP (Wajib &gt; 0)</label>
                  <input id="mtr-smp" type="number" value={formState.jumlah_murid_smp ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_murid_smp: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.jumlah_murid_smp} />
                </div>
                <div>
                  <label htmlFor="mtr-sma" className={LABEL}>Jumlah Murid SMA (Wajib &gt; 0)</label>
                  <input id="mtr-sma" type="number" value={formState.jumlah_murid_sma ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_murid_sma: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.jumlah_murid_sma} />
                </div>
                <div>
                  <label htmlFor="mtr-guru" className={LABEL}>Jumlah Guru (Opsional)</label>
                  <input id="mtr-guru" type="number" value={formState.jumlah_guru ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_guru: e.target.value })} className={FIELD} />
                </div>
              </>
            )}

            {sector === 'kesehatan' && (
              <>
                <div>
                  <label htmlFor="mtr-faskes" className={LABEL}>Jumlah Faskes</label>
                  <input id="mtr-faskes" type="number" value={formState.jumlah_faskes ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_faskes: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.jumlah_faskes} />
                </div>
                <div>
                  <label htmlFor="mtr-kasus" className={LABEL}>Jumlah Kasus Penyakit (Opsional)</label>
                  <input id="mtr-kasus" type="number" value={formState.jumlah_kasus_penyakit ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_kasus_penyakit: e.target.value })} className={FIELD} />
                </div>
                <div>
                  <label htmlFor="mtr-nakes" className={LABEL}>Jumlah Tenaga Medis (Opsional)</label>
                  <input id="mtr-nakes" type="number" value={formState.jumlah_tenaga_medis ?? ''} onChange={(e) => setFormState({ ...formState, jumlah_tenaga_medis: e.target.value })} className={FIELD} />
                </div>
                <div>
                  <label htmlFor="mtr-risiko" className={LABEL}>Kategori Risiko (Label Opsional)</label>
                  <select id="mtr-risiko" value={formState.kategori_risiko ?? ''} onChange={(e) => setFormState({ ...formState, kategori_risiko: e.target.value })} className={FIELD}>
                    <option value="">Belum dilabeli</option>
                    <option value="Rendah">Rendah</option>
                    <option value="Sedang">Sedang</option>
                    <option value="Tinggi">Tinggi</option>
                  </select>
                </div>
              </>
            )}

            {sector === 'pertanian' && (
              <>
                <div>
                  <label htmlFor="mtr-kom" className={LABEL}>Komoditas</label>
                  <input id="mtr-kom" type="text" value={formState.komoditas ?? ''} onChange={(e) => setFormState({ ...formState, komoditas: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.komoditas} />
                </div>
                <div>
                  <label htmlFor="mtr-musim" className={LABEL}>Musim Tanam (Opsional)</label>
                  <input id="mtr-musim" type="text" value={formState.musim_tanam ?? ''} onChange={(e) => setFormState({ ...formState, musim_tanam: e.target.value })} className={FIELD} />
                </div>
                <div>
                  <label htmlFor="mtr-panen" className={LABEL}>Luas Panen Ha (Opsional)</label>
                  <input id="mtr-panen" type="number" step="0.01" value={formState.luas_panen_ha ?? ''} onChange={(e) => setFormState({ ...formState, luas_panen_ha: e.target.value })} className={FIELD} />
                </div>
                <div>
                  <label htmlFor="mtr-prodv" className={LABEL}>Produktivitas ton/ha</label>
                  <input id="mtr-prodv" type="number" step="0.01" value={formState.produktivitas ?? ''} onChange={(e) => setFormState({ ...formState, produktivitas: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.produktivitas} />
                </div>
              </>
            )}

            {sector === 'kebencanaan' && (
              <>
                <div>
                  <label htmlFor="mtr-jns" className={LABEL}>Jenis Bencana</label>
                  <input id="mtr-jns" type="text" value={formState.jenis_bencana ?? ''} onChange={(e) => setFormState({ ...formState, jenis_bencana: e.target.value })} className={FIELD} />
                  <FormFieldError errors={valErrors.jenis_bencana} />
                </div>
                <div>
                  <label htmlFor="mtr-kjd" className={LABEL}>Jumlah Kejadian</label>
                  <input id="mtr-kjd" type="number" value={formState.jumlah_kejadian ?? '0'} onChange={(e) => setFormState({ ...formState, jumlah_kejadian: e.target.value })} className={FIELD} />
                </div>
                <div>
                  <label htmlFor="mtr-wrg" className={LABEL}>Warga Terdampak</label>
                  <input id="mtr-wrg" type="number" value={formState.warga_terdampak ?? '0'} onChange={(e) => setFormState({ ...formState, warga_terdampak: e.target.value })} className={FIELD} />
                </div>
              </>
            )}
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Metrik Tahunan"
        confirmVariant="danger"
        confirmText="Hapus"
        isLoading={isSubmitting}
        onConfirm={handleDelete}
      >
        <p className="text-sm text-neutral-700">
          Hapus observasi grain <strong>{selected?.grain_key}</strong>?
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
        title="Detail Metrik Tahunan"
        cancelText="Tutup"
      >
        {selected && (
          <div className="space-y-2 text-xs text-neutral-700">
            <p><strong>Grain Key:</strong> {selected.grain_key}</p>
            <p><strong>Wilayah:</strong> {formatRegionBadge(selected.region)}</p>
            <p><strong>Tahun:</strong> {selected.tahun}</p>
            <p><strong>Sumber Data:</strong> {selected.sumber_data}</p>
          </div>
        )}
      </Modal>
    </div>
  );
}
