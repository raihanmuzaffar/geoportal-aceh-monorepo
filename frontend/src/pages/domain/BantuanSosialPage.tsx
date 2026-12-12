import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, CheckCircle2, Download, Plus, Search, Send } from 'lucide-react';
import {
  downloadCsvBlob,
  socialProtectionService,
  type AssistanceProgramItem,
  type AssistanceTypeItem,
  type SocialAssistanceRecipientItem,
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

type Tab = 'recipients' | 'programs' | 'types';
const TYPE_CATEGORIES = ['Tunai', 'Pangan/Sembako', 'Pendidikan', 'Kesehatan', 'Perumahan', 'Usaha Produktif', 'Kebencanaan'];

export default function BantuanSosialPage() {
  const { can } = useRBAC();
  const canWrite = can('create', 'bantuan_sosial');
  const canVerify = can('verify', 'bantuan_sosial');
  const canDelete = can('delete', 'bantuan_sosial');

  const [activeTab, setActiveTab] = useState<Tab>('recipients');
  const [types, setTypes] = useState<AssistanceTypeItem[]>([]);
  const [programs, setPrograms] = useState<AssistanceProgramItem[]>([]);
  const [recipients, setRecipients] = useState<SocialAssistanceRecipientItem[]>([]);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isRecipientOpen, setIsRecipientOpen] = useState(false);
  const [isProgramOpen, setIsProgramOpen] = useState(false);
  const [isTypeOpen, setIsTypeOpen] = useState(false);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [isVerifyOpen, setIsVerifyOpen] = useState(false);
  const [isDisburseOpen, setIsDisburseOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);

  const [selected, setSelected] = useState<SocialAssistanceRecipientItem | null>(null);
  const [detailData, setDetailData] = useState<SocialAssistanceRecipientItem | null>(null);

  const [typeForm, setTypeForm] = useState({
    kode_jenis: '',
    nama_jenis: '',
    kategori_bantuan: 'Tunai',
    deskripsi: '',
  });

  const [programForm, setProgramForm] = useState({
    kode_program: '',
    jenis_bantuan_id: '',
    nama_program: '',
    periode_program: '2026',
    tanggal_mulai: '2026-01-01',
    tanggal_selesai: '2026-12-31',
    kriteria_kelayakan: '',
    sumber_data: '',
  });

  const [recForm, setRecForm] = useState({
    program_bantuan_id: '',
    periode_penyaluran: '2026-Q1',
    keluarga_id: '',
    individu_id: '',
    tanggal_pengajuan: new Date().toISOString().slice(0, 10),
    sumber_data: '',
    catatan_terbatas: '',
  });

  const [verifyForm, setVerifyForm] = useState({
    status_verifikasi: 'terverifikasi',
    alasan: '',
  });

  const [disburseForm, setDisburseForm] = useState({
    kode_penyaluran: '',
    tanggal_penyaluran: new Date().toISOString().slice(0, 10),
    tahap_ke: '1',
    nominal_bantuan: '',
    bentuk_bantuan: '',
    sumber_data: '',
  });

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const loadMasters = useCallback(async () => {
    try {
      const [tRes, pRes] = await Promise.all([
        socialProtectionService.listAssistanceTypes(),
        socialProtectionService.listAssistancePrograms(),
      ]);
      setTypes(tRes.items);
      setPrograms(pRes.items);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat master jenis & program bantuan'));
    }
  }, []);

  const loadRecipients = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await socialProtectionService.listRecipients({
        page,
        per_page: 10,
        search,
        status_verifikasi: statusFilter,
        region: regionFilter,
      });
      setRecipients(res.items);
      setPages(Math.max(1, res.meta.last_page));
      setTotal(res.meta.total);
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat daftar penerima bantuan'));
    } finally {
      setLoading(false);
    }
  }, [page, search, statusFilter, regionFilter]);

  useEffect(() => {
    void loadMasters();
  }, [loadMasters]);

  useEffect(() => {
    void loadRecipients();
  }, [loadRecipients]);

  const openDetail = async (item: SocialAssistanceRecipientItem) => {
    setSelected(item);
    setDetailData(item);
    setIsDetailOpen(true);
    try {
      setDetailData(await socialProtectionService.getRecipient(item.id, true));
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat riwayat bantuan penerima'));
    }
  };

  const handleSaveType = async () => {
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      await socialProtectionService.createAssistanceType(typeForm);
      setIsTypeOpen(false);
      await loadMasters();
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan jenis bantuan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleSaveProgram = async () => {
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      await socialProtectionService.createAssistanceProgram({
        ...programForm,
        jenis_bantuan_id: Number(programForm.jenis_bantuan_id),
      });
      setIsProgramOpen(false);
      await loadMasters();
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan program bantuan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleSaveRecipient = async () => {
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      await socialProtectionService.createRecipient({
        program_bantuan_id: Number(recForm.program_bantuan_id),
        periode_penyaluran: recForm.periode_penyaluran.trim(),
        keluarga_id: recForm.keluarga_id.trim() !== '' ? Number(recForm.keluarga_id) : null,
        individu_id: recForm.individu_id.trim() !== '' ? Number(recForm.individu_id) : null,
        tanggal_pengajuan: recForm.tanggal_pengajuan,
        sumber_data: recForm.sumber_data.trim(),
        catatan_terbatas: recForm.catatan_terbatas.trim() || null,
      });
      setIsRecipientOpen(false);
      await loadRecipients();
      await loadMasters();
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal mendaftarkan penerima bantuan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleVerify = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      await socialProtectionService.verifyRecipient(selected.id, verifyForm);
      setIsVerifyOpen(false);
      await loadRecipients();
      if (isDetailOpen) {
        setDetailData(await socialProtectionService.getRecipient(selected.id, true));
      }
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal memverifikasi status penerima'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDisburse = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      await socialProtectionService.recordDisbursement(selected.id, {
        kode_penyaluran: disburseForm.kode_penyaluran.trim(),
        tanggal_penyaluran: disburseForm.tanggal_penyaluran,
        tahap_ke: Number(disburseForm.tahap_ke),
        nominal_bantuan: disburseForm.nominal_bantuan.trim() !== '' ? Number(disburseForm.nominal_bantuan) : null,
        bentuk_bantuan: disburseForm.bentuk_bantuan.trim() || null,
        sumber_data: disburseForm.sumber_data.trim(),
      });
      setIsDisburseOpen(false);
      await loadRecipients();
      if (isDetailOpen) {
        setDetailData(await socialProtectionService.getRecipient(selected.id, true));
      }
    } catch (err: unknown) {
      const parsed = extractLaravelValidationErrors(err);
      if (Object.keys(parsed).length > 0) setValErrors(parsed);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal mencatat penyaluran bantuan'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!selected) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await socialProtectionService.deleteRecipient(selected.id);
      setIsDeleteOpen(false);
      setSelected(null);
      await loadRecipients();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus penerima bantuan'));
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
            Tata Kelola Penyaluran Terverifikasi
          </p>
          <h1 className="text-2xl font-semibold tracking-tight text-[#12304A]">
            Manajemen Bantuan Sosial
          </h1>
          <p className="mt-0.5 text-sm text-[#39556E]">
            Memisahkan master jenis & program bantuan dari pengajuan penerima, verifikasi admin, dan transaksi penyaluran (tanpa keputusan otomatis ML).
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() =>
              void socialProtectionService
                .exportRecipientsCsv(regionFilter)
                .then((b) => downloadCsvBlob(b, 'rekap-bantuan-sosial-teranonimasi.csv'))
                .catch((err) => setError(sanitizeErrorMessage(err, 'Gagal mengekspor data bantuan')))
            }
            className="inline-flex min-h-[42px] items-center gap-2 rounded-lg border border-[#12304A] bg-white px-4 text-sm font-medium text-[#12304A] hover:bg-[#EDF3F7]"
          >
            <Download className="h-4 w-4" /> Export Anonim
          </button>
          {canVerify && activeTab === 'types' && (
            <button
              type="button"
              onClick={() => {
                setValErrors({});
                setGeneralError(null);
                setIsTypeOpen(true);
              }}
              className="inline-flex min-h-[42px] items-center gap-2 rounded-lg bg-[#12304A] px-4 text-sm font-medium text-white"
            >
              <Plus className="h-4 w-4" /> Tambah Jenis Bantuan
            </button>
          )}
          {canVerify && activeTab === 'programs' && (
            <button
              type="button"
              onClick={() => {
                setValErrors({});
                setGeneralError(null);
                setIsProgramOpen(true);
              }}
              className="inline-flex min-h-[42px] items-center gap-2 rounded-lg bg-[#12304A] px-4 text-sm font-medium text-white"
            >
              <Plus className="h-4 w-4" /> Tambah Program
            </button>
          )}
          {canWrite && activeTab === 'recipients' && (
            <button
              type="button"
              onClick={() => {
                setValErrors({});
                setGeneralError(null);
                setIsRecipientOpen(true);
              }}
              className="inline-flex min-h-[42px] items-center gap-2 rounded-lg bg-[#12304A] px-4 text-sm font-medium text-white"
            >
              <Plus className="h-4 w-4" /> Ajukan Penerima
            </button>
          )}
        </div>
      </div>

      <div className="flex flex-wrap gap-2">
        {[
          { key: 'recipients', label: `Penerima & Penyaluran (${total})` },
          { key: 'programs', label: `Program Bantuan (${programs.length})` },
          { key: 'types', label: `Master Jenis Bantuan (${types.length})` },
        ].map((tab) => (
          <button
            key={tab.key}
            type="button"
            onClick={() => setActiveTab(tab.key as Tab)}
            className={`min-h-[40px] rounded-xl px-4 text-sm font-medium transition ${
              activeTab === tab.key
                ? 'bg-[#12304A] text-white'
                : 'border border-[#D4E2EC] bg-white text-[#12304A] hover:bg-[#EDF3F7]'
            }`}
          >
            {tab.label}
          </button>
        ))}
      </div>

      {error && <ErrorState title="Gagal Memuat Bantuan Sosial" message={error} onRetry={() => void loadRecipients()} />}

      {activeTab === 'recipients' && (
        <Panel title="Daftar Penerima & Status Penyaluran">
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
                  placeholder="Cari kode program, periode, keluarga/individu..."
                  className="min-h-[40px] w-full rounded-lg border border-[#cbd5e1] bg-white pl-9 pr-3 text-sm text-[#12304A]"
                />
              </div>
              <select
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setPage(1);
                }}
                aria-label="Filter status verifikasi"
                className="min-h-[40px] rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm text-[#12304A]"
              >
                <option value="">Semua Status</option>
                <option value="diajukan">Diajukan</option>
                <option value="terverifikasi">Terverifikasi</option>
                <option value="ditetapkan">Ditetapkan</option>
                <option value="ditolak">Ditolak</option>
                <option value="dibatalkan">Dibatalkan</option>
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
            <div className="p-8 text-center text-sm text-[#39556E]">Memuat data penerima...</div>
          ) : recipients.length === 0 ? (
            <div className="p-10 text-center text-sm text-[#39556E]">Belum ada penerima bantuan sosial pada filter ini.</div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead className="border-b border-[#e8e6e1] bg-[#F5F8FA] text-[12px] font-semibold text-[#12304A]">
                  <tr>
                    <th className="px-4 py-3">Program & Periode</th>
                    <th className="px-3 py-3">Penerima Terdaftar</th>
                    <th className="px-3 py-3">Wilayah</th>
                    <th className="px-3 py-3">Status & Penyaluran</th>
                    <th className="px-4 py-3 text-right">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#eef2f6]">
                  {recipients.map((rec) => (
                    <tr key={rec.id} className="hover:bg-[#F5F8FA]">
                      <td className="px-4 py-3 text-xs">
                        <p className="font-semibold text-[#12304A]">{rec.program?.nama_program ?? '-'}</p>
                        <p className="pd-m text-[#39556E]">{rec.periode_penyaluran}</p>
                      </td>
                      <td className="px-3 py-3 text-xs text-[#12304A]">
                        {rec.keluarga && <div>Keluarga: {rec.keluarga.kode_keluarga}</div>}
                        {rec.individu && <div>Individu: {rec.individu.kode_individu}</div>}
                      </td>
                      <td className="px-3 py-3 text-xs text-[#39556E]">{formatRegionBadge(rec.region)}</td>
                      <td className="px-3 py-3 text-xs">
                        <span className="inline-flex rounded-full border border-[#D4E2EC] bg-[#F5F8FA] px-2.5 py-0.5 font-medium text-[#12304A]">
                          {rec.status_verifikasi}
                        </span>
                        <p className="mt-1 text-[#39556E]">{rec.disbursements_count ?? 0} kali penyaluran</p>
                      </td>
                      <td className="px-4 py-3 text-right">
                        <RowActions
                          onView={() => void openDetail(rec)}
                          onDelete={
                            canDelete
                              ? () => {
                                  setSelected(rec);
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
          <Pager page={page} pages={pages} total={total} noun="penerima" onChange={setPage} />
        </Panel>
      )}

      {activeTab === 'programs' && (
        <Panel title="Daftar Program Bantuan Sosial">
          {programs.length === 0 ? (
            <div className="p-8 text-center text-sm text-[#39556E]">Belum ada program bantuan tercatat.</div>
          ) : (
            <div className="divide-y divide-[#eef2f6]">
              {programs.map((p) => (
                <div key={p.id} className="flex flex-col justify-between gap-2 px-4 py-3 sm:flex-row sm:items-center">
                  <div>
                    <p className="text-sm font-semibold text-[#12304A]">
                      {p.kode_program} : {p.nama_program}
                    </p>
                    <p className="text-xs text-[#39556E]">
                      Jenis: {p.jenis_bantuan?.nama_jenis ?? '-'} | Periode: {p.periode_program} ({p.tanggal_mulai} s.d. {p.tanggal_selesai})
                    </p>
                  </div>
                  <div className="text-xs font-medium text-[#0B4F50]">
                    {p.status_program} ({p.recipients_count ?? 0} penerima)
                  </div>
                </div>
              ))}
            </div>
          )}
        </Panel>
      )}

      {activeTab === 'types' && (
        <Panel title="Master Jenis Bantuan">
          {types.length === 0 ? (
            <div className="p-8 text-center text-sm text-[#39556E]">Belum ada master jenis bantuan.</div>
          ) : (
            <div className="divide-y divide-[#eef2f6]">
              {types.map((t) => (
                <div key={t.id} className="flex items-center justify-between px-4 py-3">
                  <div>
                    <p className="text-sm font-semibold text-[#12304A]">{t.kode_jenis} : {t.nama_jenis}</p>
                    <p className="text-xs text-[#39556E]">{t.kategori_bantuan}</p>
                  </div>
                  <span className="text-xs text-[#39556E]">{t.programs_count ?? 0} program</span>
                </div>
              ))}
            </div>
          )}
        </Panel>
      )}

      <Modal
        isOpen={isTypeOpen}
        onClose={() => setIsTypeOpen(false)}
        title="Tambah Master Jenis Bantuan"
        onConfirm={() => void handleSaveType()}
        confirmText="Simpan Jenis Bantuan"
        isLoading={isSubmitting}
      >
        {generalError && <p className="mb-3 text-xs text-rose-700">{generalError}</p>}
        <div className="space-y-3">
          <div>
            <label htmlFor="bt-kode" className={LABEL}>Kode Jenis</label>
            <input id="bt-kode" value={typeForm.kode_jenis} onChange={(e) => setTypeForm({ ...typeForm, kode_jenis: e.target.value })} className={FIELD} />
            <FormFieldError errors={valErrors.kode_jenis} />
          </div>
          <div>
            <label htmlFor="bt-nama" className={LABEL}>Nama Jenis Bantuan</label>
            <input id="bt-nama" value={typeForm.nama_jenis} onChange={(e) => setTypeForm({ ...typeForm, nama_jenis: e.target.value })} className={FIELD} />
          </div>
          <div>
            <label htmlFor="bt-kat" className={LABEL}>Kategori</label>
            <select id="bt-kat" value={typeForm.kategori_bantuan} onChange={(e) => setTypeForm({ ...typeForm, kategori_bantuan: e.target.value })} className={FIELD}>
              {TYPE_CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
            </select>
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isProgramOpen}
        onClose={() => setIsProgramOpen(false)}
        title="Tambah Program Bantuan"
        onConfirm={() => void handleSaveProgram()}
        confirmText="Simpan Program"
        isLoading={isSubmitting}
      >
        {generalError && <p className="mb-3 text-xs text-rose-700">{generalError}</p>}
        <div className="space-y-3">
          <div>
            <label htmlFor="bp-kode" className={LABEL}>Kode Program</label>
            <input id="bp-kode" value={programForm.kode_program} onChange={(e) => setProgramForm({ ...programForm, kode_program: e.target.value })} className={FIELD} />
            <FormFieldError errors={valErrors.kode_program} />
          </div>
          <div>
            <label htmlFor="bp-type" className={LABEL}>Jenis Bantuan</label>
            <select id="bp-type" value={programForm.jenis_bantuan_id} onChange={(e) => setProgramForm({ ...programForm, jenis_bantuan_id: e.target.value })} className={FIELD}>
              <option value="">Pilih jenis bantuan</option>
              {types.map((t) => <option key={t.id} value={t.id}>{t.kode_jenis} : {t.nama_jenis}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="bp-nama" className={LABEL}>Nama Program</label>
            <input id="bp-nama" value={programForm.nama_program} onChange={(e) => setProgramForm({ ...programForm, nama_program: e.target.value })} className={FIELD} />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label htmlFor="bp-mulai" className={LABEL}>Tanggal Mulai</label>
              <input id="bp-mulai" type="date" value={programForm.tanggal_mulai} onChange={(e) => setProgramForm({ ...programForm, tanggal_mulai: e.target.value })} className={FIELD} />
            </div>
            <div>
              <label htmlFor="bp-selesai" className={LABEL}>Tanggal Selesai</label>
              <input id="bp-selesai" type="date" value={programForm.tanggal_selesai} onChange={(e) => setProgramForm({ ...programForm, tanggal_selesai: e.target.value })} className={FIELD} />
            </div>
          </div>
          <div>
            <label htmlFor="bp-sumber" className={LABEL}>Sumber Data</label>
            <input id="bp-sumber" value={programForm.sumber_data} onChange={(e) => setProgramForm({ ...programForm, sumber_data: e.target.value })} className={FIELD} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isRecipientOpen}
        onClose={() => setIsRecipientOpen(false)}
        title="Ajukan Calon Penerima Bantuan"
        onConfirm={() => void handleSaveRecipient()}
        confirmText="Ajukan Penerima"
        isLoading={isSubmitting}
      >
        {generalError && (
          <div className="mb-3 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="space-y-3">
          <div>
            <label htmlFor="rec-prog" className={LABEL}>Program Bantuan</label>
            <select id="rec-prog" value={recForm.program_bantuan_id} onChange={(e) => setRecForm({ ...recForm, program_bantuan_id: e.target.value })} className={FIELD}>
              <option value="">Pilih program</option>
              {programs.map((p) => <option key={p.id} value={p.id}>{p.kode_program} : {p.nama_program}</option>)}
            </select>
            <FormFieldError errors={valErrors.program_bantuan_id} />
          </div>
          <div>
            <label htmlFor="rec-per" className={LABEL}>Periode Penyaluran</label>
            <input id="rec-per" value={recForm.periode_penyaluran} onChange={(e) => setRecForm({ ...recForm, periode_penyaluran: e.target.value })} className={FIELD} />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label htmlFor="rec-kel" className={LABEL}>ID Keluarga (Opsional bila Individu diisi)</label>
              <input id="rec-kel" type="number" value={recForm.keluarga_id} onChange={(e) => setRecForm({ ...recForm, keluarga_id: e.target.value })} className={FIELD} />
              <FormFieldError errors={valErrors.keluarga_id} />
            </div>
            <div>
              <label htmlFor="rec-ind" className={LABEL}>ID Individu (Opsional bila Keluarga diisi)</label>
              <input id="rec-ind" type="number" value={recForm.individu_id} onChange={(e) => setRecForm({ ...recForm, individu_id: e.target.value })} className={FIELD} />
              <FormFieldError errors={valErrors.individu_id} />
            </div>
          </div>
          <div>
            <label htmlFor="rec-tgl" className={LABEL}>Tanggal Pengajuan</label>
            <input id="rec-tgl" type="date" value={recForm.tanggal_pengajuan} onChange={(e) => setRecForm({ ...recForm, tanggal_pengajuan: e.target.value })} className={FIELD} />
          </div>
          <div>
            <label htmlFor="rec-src" className={LABEL}>Sumber Data</label>
            <input id="rec-src" value={recForm.sumber_data} onChange={(e) => setRecForm({ ...recForm, sumber_data: e.target.value })} className={FIELD} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDetailOpen}
        onClose={() => setIsDetailOpen(false)}
        title="Detail Penerima, Verifikasi & Penyaluran"
        cancelText="Tutup"
        maxWidth="lg"
      >
        {detailData && (
          <div className="space-y-4 text-sm text-[#12304A]">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#D4E2EC] bg-[#F5F8FA] p-3">
              <div>
                <p className="font-semibold">{detailData.program?.nama_program} ({detailData.periode_penyaluran})</p>
                <p className="text-xs text-[#39556E]">Status saat ini: {detailData.status_verifikasi}</p>
              </div>
              <div className="flex gap-2">
                {canVerify && (
                  <button
                    type="button"
                    onClick={() => {
                      setSelected(detailData);
                      setIsVerifyOpen(true);
                    }}
                    className="inline-flex items-center gap-1 rounded-lg border border-[#12304A] bg-white px-3 py-1.5 text-xs font-medium text-[#12304A]"
                  >
                    <CheckCircle2 className="h-3.5 w-3.5" /> Verifikasi Status
                  </button>
                )}
                {canWrite && (
                  <button
                    type="button"
                    onClick={() => {
                      setSelected(detailData);
                      setIsDisburseOpen(true);
                    }}
                    className="inline-flex items-center gap-1 rounded-lg bg-[#0E5A82] px-3 py-1.5 text-xs font-medium text-white"
                  >
                    <Send className="h-3.5 w-3.5" /> Catat Penyaluran
                  </button>
                )}
              </div>
            </div>

            <div>
              <h4 className="mb-1 text-xs font-semibold uppercase text-[#39556E]">Riwayat Penyaluran</h4>
              {(detailData.disbursements ?? []).length === 0 ? (
                <p className="text-xs text-[#5C675F]">Belum ada transaksi penyaluran.</p>
              ) : (
                <div className="divide-y divide-[#eef2f6] rounded-xl border border-[#e8e6e1]">
                  {(detailData.disbursements ?? []).map((d) => (
                    <div key={d.id} className="flex justify-between px-3 py-2 text-xs">
                      <span>{d.kode_penyaluran} (Tahap {d.tahap_ke}, {d.tanggal_penyaluran})</span>
                      <span>{d.status_penyaluran}</span>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </div>
        )}
      </Modal>

      <Modal
        isOpen={isVerifyOpen}
        onClose={() => setIsVerifyOpen(false)}
        title="Verifikasi & Penetapan Penerima"
        onConfirm={() => void handleVerify()}
        confirmText="Simpan Keputusan"
        isLoading={isSubmitting}
      >
        <div className="space-y-3">
          <div>
            <label htmlFor="ver-stat" className={LABEL}>Status Baru</label>
            <select id="ver-stat" value={verifyForm.status_verifikasi} onChange={(e) => setVerifyForm({ ...verifyForm, status_verifikasi: e.target.value })} className={FIELD}>
              <option value="terverifikasi">Terverifikasi</option>
              <option value="ditetapkan">Ditetapkan</option>
              <option value="ditolak">Ditolak</option>
              <option value="dibatalkan">Dibatalkan</option>
            </select>
          </div>
          <div>
            <label htmlFor="ver-als" className={LABEL}>Catatan Keputusan</label>
            <input id="ver-als" value={verifyForm.alasan} onChange={(e) => setVerifyForm({ ...verifyForm, alasan: e.target.value })} className={FIELD} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDisburseOpen}
        onClose={() => setIsDisburseOpen(false)}
        title="Catat Transaksi Penyaluran Bantuan"
        onConfirm={() => void handleDisburse()}
        confirmText="Simpan Penyaluran"
        isLoading={isSubmitting}
      >
        {generalError && <p className="mb-3 text-xs text-rose-700">{generalError}</p>}
        <div className="space-y-3">
          <div>
            <label htmlFor="dis-kode" className={LABEL}>Kode Transaksi Penyaluran</label>
            <input id="dis-kode" value={disburseForm.kode_penyaluran} onChange={(e) => setDisburseForm({ ...disburseForm, kode_penyaluran: e.target.value })} className={FIELD} />
            <FormFieldError errors={valErrors.kode_penyaluran} />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label htmlFor="dis-tgl" className={LABEL}>Tanggal Penyaluran</label>
              <input id="dis-tgl" type="date" value={disburseForm.tanggal_penyaluran} onChange={(e) => setDisburseForm({ ...disburseForm, tanggal_penyaluran: e.target.value })} className={FIELD} />
            </div>
            <div>
              <label htmlFor="dis-thp" className={LABEL}>Tahap Ke</label>
              <input id="dis-thp" type="number" min="1" value={disburseForm.tahap_ke} onChange={(e) => setDisburseForm({ ...disburseForm, tahap_ke: e.target.value })} className={FIELD} />
            </div>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label htmlFor="dis-nom" className={LABEL}>Nominal (Rp, Opsional)</label>
              <input id="dis-nom" type="number" value={disburseForm.nominal_bantuan} onChange={(e) => setDisburseForm({ ...disburseForm, nominal_bantuan: e.target.value })} className={FIELD} />
            </div>
            <div>
              <label htmlFor="dis-bnt" className={LABEL}>Bentuk Bantuan (Opsional)</label>
              <input id="dis-bnt" value={disburseForm.bentuk_bantuan} onChange={(e) => setDisburseForm({ ...disburseForm, bentuk_bantuan: e.target.value })} className={FIELD} />
            </div>
          </div>
          <div>
            <label htmlFor="dis-src" className={LABEL}>Sumber Data</label>
            <input id="dis-src" value={disburseForm.sumber_data} onChange={(e) => setDisburseForm({ ...disburseForm, sumber_data: e.target.value })} className={FIELD} />
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isDeleteOpen}
        onClose={() => setIsDeleteOpen(false)}
        title="Hapus Data Penerima"
        onConfirm={() => void handleDelete()}
        confirmText="Konfirmasi Hapus"
        confirmVariant="danger"
        isLoading={isSubmitting}
      >
        <p className="text-sm text-[#12304A]">
          Hapus data pengajuan penerima ini? Sistem menolak hapus jika penyaluran sudah tercatat.
        </p>
        {deleteError && <p className="mt-2 text-xs text-rose-700">{deleteError}</p>}
      </Modal>
    </div>
  );
}
