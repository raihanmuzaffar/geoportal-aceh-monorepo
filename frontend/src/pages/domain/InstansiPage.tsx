import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, Building2, Plus, Search, UserCheck, UserMinus } from 'lucide-react';
import {
  agencyService,
  type AgencyItem,
  type AgencyMemberItem,
  type UserOption,
} from '../../services/agencyService';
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
import { DashboardStyles, Kpi, Pager, Panel, RowActions } from '../../components/ui/DashboardKit';
import { FIELD, LABEL } from '../../components/ui/dashboardKitUtils';

type Tab = 'agencies' | 'members';

export default function InstansiPage() {
  const { isAdmin, isAdminMl } = useRBAC();
  const [activeTab, setActiveTab] = useState<Tab>('agencies');

  // State instansi
  const [agencies, setAgencies] = useState<AgencyItem[]>([]);
  const [agencyPage, setAgencyPage] = useState(1);
  const [agencyPages, setAgencyPages] = useState(1);
  const [agencyTotal, setAgencyTotal] = useState(0);
  const [agencySearch, setAgencySearch] = useState('');
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [agencyLoading, setAgencyLoading] = useState(true);
  const [agencyError, setAgencyError] = useState<string | null>(null);

  // State anggota
  const [members, setMembers] = useState<AgencyMemberItem[]>([]);
  const [memberPage, setMemberPage] = useState(1);
  const [memberPages, setMemberPages] = useState(1);
  const [memberTotal, setMemberTotal] = useState(0);
  const [memberSearch, setMemberSearch] = useState('');
  const [memberLoading, setMemberLoading] = useState(true);
  const [memberError, setMemberError] = useState<string | null>(null);
  const [userOptions, setUserOptions] = useState<UserOption[]>([]);

  // Modal Instansi
  const [agencyModalOpen, setAgencyModalOpen] = useState(false);
  const [agencyDeleteOpen, setAgencyDeleteOpen] = useState(false);
  const [agencyDetailOpen, setAgencyDetailOpen] = useState(false);
  const [selectedAgency, setSelectedAgency] = useState<AgencyItem | null>(null);
  const [agencyMode, setAgencyMode] = useState<'create' | 'edit'>('create');
  const [agencyRegion, setAgencyRegion] = useState<RegionFilterSelection>({});
  const [agencyForm, setAgencyForm] = useState({
    kode_kantor: '',
    nama_kantor: '',
    domain_sistem: 'umum',
    alamat_kantor: '',
    status_aktif: true,
  });

  // Modal Anggota
  const [memberModalOpen, setMemberModalOpen] = useState(false);
  const [selectedMember, setSelectedMember] = useState<AgencyMemberItem | null>(null);
  const [memberMode, setMemberMode] = useState<'create' | 'edit'>('create');
  const [memberForm, setMemberForm] = useState({
    id_kantor: 0,
    id_user: 0,
    jabatan: '',
    status_keanggotaan: 'aktif' as 'aktif' | 'nonaktif',
    is_primary: false,
    started_at: '',
  });

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [valErrors, setValErrors] = useState<Record<string, string[]>>({});
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const loadAgencies = useCallback(async () => {
    if (isAdminMl) return;
    setAgencyLoading(true);
    setAgencyError(null);
    try {
      const res = await agencyService.listAgencies({
        page: agencyPage,
        per_page: 10,
        search: agencySearch,
        region: regionFilter,
      });
      setAgencies(res.items);
      setAgencyPages(Math.max(1, res.meta.last_page));
      setAgencyTotal(res.meta.total);
    } catch (err: unknown) {
      setAgencyError(sanitizeErrorMessage(err, 'Gagal memuat daftar instansi'));
    } finally {
      setAgencyLoading(false);
    }
  }, [isAdminMl, agencyPage, agencySearch, regionFilter]);

  const loadMembers = useCallback(async () => {
    if (isAdminMl) return;
    setMemberLoading(true);
    setMemberError(null);
    try {
      const res = await agencyService.listMembers({
        page: memberPage,
        per_page: 10,
        search: memberSearch,
      });
      setMembers(res.items);
      setMemberPages(Math.max(1, res.meta.last_page));
      setMemberTotal(res.meta.total);
    } catch (err: unknown) {
      setMemberError(sanitizeErrorMessage(err, 'Gagal memuat keanggotaan instansi'));
    } finally {
      setMemberLoading(false);
    }
  }, [isAdminMl, memberPage, memberSearch]);

  useEffect(() => {
    void loadAgencies();
  }, [loadAgencies]);

  useEffect(() => {
    void loadMembers();
  }, [loadMembers]);

  useEffect(() => {
    if (!isAdmin) return;
    agencyService
      .listUsersForAdmin()
      .then(setUserOptions)
      .catch(() => setUserOptions([]));
  }, [isAdmin]);

  if (isAdminMl) {
    return (
      <div className="pd space-y-3">
        <DashboardStyles />
        <ErrorState error="Admin ML tidak memiliki akses ke administrasi instansi dan keanggotaan pengguna." />
      </div>
    );
  }

  const openCreateAgency = () => {
    setAgencyMode('create');
    setSelectedAgency(null);
    setValErrors({});
    setGeneralError(null);
    setAgencyRegion({});
    setAgencyForm({
      kode_kantor: '',
      nama_kantor: '',
      domain_sistem: 'umum',
      alamat_kantor: '',
      status_aktif: true,
    });
    setAgencyModalOpen(true);
  };

  const openEditAgency = (item: AgencyItem) => {
    setAgencyMode('edit');
    setSelectedAgency(item);
    setValErrors({});
    setGeneralError(null);
    setAgencyRegion({
      province_code: item.region?.province?.kode_provinsi,
      regency_code: item.region?.regency?.kode_kabupaten_kota,
      regency_id: item.regency_id ?? item.region?.regency?.id ?? null,
      district_code: item.region?.district?.kode_kecamatan,
      district_id: item.district_id ?? item.region?.district?.id ?? null,
      village_code: item.region?.village?.kode_kelurahan_desa,
      village_id: item.village_id ?? item.region?.village?.id ?? null,
    });
    setAgencyForm({
      kode_kantor: item.kode_kantor,
      nama_kantor: item.nama_kantor,
      domain_sistem: item.domain_sistem ?? 'umum',
      alamat_kantor: item.alamat_kantor ?? '',
      status_aktif: Boolean(item.status_aktif),
    });
    setAgencyModalOpen(true);
  };

  const submitAgency = async () => {
    const errors: Record<string, string[]> = {};
    if (!agencyForm.kode_kantor.trim()) errors.kode_kantor = ['Kode kantor wajib diisi.'];
    if (!agencyForm.nama_kantor.trim()) errors.nama_kantor = ['Nama kantor wajib diisi.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload = {
        kode_kantor: agencyForm.kode_kantor.trim(),
        nama_kantor: agencyForm.nama_kantor.trim(),
        domain_sistem: agencyForm.domain_sistem.trim() || null,
        alamat_kantor: agencyForm.alamat_kantor.trim() || null,
        status_aktif: agencyForm.status_aktif,
        regency_id: agencyRegion.regency_id ?? null,
        district_id: agencyRegion.district_id ?? null,
        village_id: agencyRegion.village_id ?? null,
        regency_code: agencyRegion.regency_code,
        district_code: agencyRegion.district_code,
        village_code: agencyRegion.village_code,
      };
      if (agencyMode === 'create') {
        await agencyService.createAgency(payload);
      } else if (selectedAgency) {
        await agencyService.updateAgency(selectedAgency.id, payload);
      }
      setAgencyModalOpen(false);
      await loadAgencies();
    } catch (err: unknown) {
      const extracted = extractLaravelValidationErrors(err);
      if (Object.keys(extracted).length > 0) setValErrors(extracted);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan instansi'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const deleteAgency = async () => {
    if (!selectedAgency) return;
    setIsSubmitting(true);
    setDeleteError(null);
    try {
      await agencyService.deleteAgency(selectedAgency.id);
      setAgencyDeleteOpen(false);
      setSelectedAgency(null);
      await loadAgencies();
    } catch (err: unknown) {
      setDeleteError(sanitizeErrorMessage(err, 'Gagal menghapus instansi'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const openCreateMember = () => {
    setMemberMode('create');
    setSelectedMember(null);
    setValErrors({});
    setGeneralError(null);
    const activeAgency = agencies.find((a) => a.status_aktif) ?? agencies[0];
    setMemberForm({
      id_kantor: activeAgency?.id ?? 0,
      id_user: userOptions[0]?.id ?? 0,
      jabatan: '',
      status_keanggotaan: 'aktif',
      is_primary: false,
      started_at: new Date().toISOString().slice(0, 10),
    });
    setMemberModalOpen(true);
  };

  const openEditMember = (item: AgencyMemberItem) => {
    setMemberMode('edit');
    setSelectedMember(item);
    setValErrors({});
    setGeneralError(null);
    setMemberForm({
      id_kantor: item.id_kantor,
      id_user: item.id_user,
      jabatan: item.jabatan,
      status_keanggotaan: item.status_keanggotaan,
      is_primary: item.is_primary,
      started_at: item.started_at ?? '',
    });
    setMemberModalOpen(true);
  };

  const submitMember = async () => {
    const errors: Record<string, string[]> = {};
    if (!memberForm.id_kantor) errors.id_kantor = ['Instansi wajib dipilih.'];
    if (!memberForm.id_user) errors.id_user = ['Pengguna wajib dipilih.'];
    if (!memberForm.jabatan.trim()) errors.jabatan = ['Jabatan wajib diisi.'];
    if (Object.keys(errors).length > 0) {
      setValErrors(errors);
      return;
    }

    setIsSubmitting(true);
    setValErrors({});
    setGeneralError(null);
    try {
      const payload = {
        id_kantor: Number(memberForm.id_kantor),
        id_user: Number(memberForm.id_user),
        jabatan: memberForm.jabatan.trim(),
        status_keanggotaan: memberForm.status_keanggotaan,
        is_primary: memberForm.is_primary,
        started_at: memberForm.started_at || null,
      };
      if (memberMode === 'create') {
        await agencyService.createMember(payload);
      } else if (selectedMember) {
        await agencyService.updateMember(selectedMember.id, payload);
      }
      setMemberModalOpen(false);
      await loadMembers();
      await loadAgencies();
    } catch (err: unknown) {
      const extracted = extractLaravelValidationErrors(err);
      if (Object.keys(extracted).length > 0) setValErrors(extracted);
      else setGeneralError(sanitizeErrorMessage(err, 'Gagal menyimpan anggota instansi'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDeactivateMember = async (member: AgencyMemberItem) => {
    setMemberError(null);
    try {
      await agencyService.deactivateMember(member.id);
      await loadMembers();
    } catch (err: unknown) {
      setMemberError(sanitizeErrorMessage(err, 'Gagal menonaktifkan anggota'));
    }
  };

  return (
    <div className="pd space-y-3">
      <DashboardStyles />
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 className="text-[26px] font-medium tracking-tight">Instansi dan Keanggotaan</h1>
          <p className="text-xs text-neutral-600">
            Pengelolaan unit OPD/instansi terhubung wilayah resmi dan riwayat keanggotaan pengguna.
          </p>
        </div>
        <div className="flex items-center gap-1 rounded-lg border border-[#e3e1dc] bg-white p-1 text-xs">
          <button
            type="button"
            onClick={() => setActiveTab('agencies')}
            className={`min-h-[38px] rounded-md px-3 font-medium ${
              activeTab === 'agencies' ? 'bg-[#141414] text-white' : 'text-neutral-600 hover:bg-[#f4f3f0]'
            }`}
          >
            <Building2 className="mr-1.5 inline h-3.5 w-3.5" aria-hidden="true" />
            Instansi ({agencyTotal})
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('members')}
            className={`min-h-[38px] rounded-md px-3 font-medium ${
              activeTab === 'members' ? 'bg-[#141414] text-white' : 'text-neutral-600 hover:bg-[#f4f3f0]'
            }`}
          >
            <UserCheck className="mr-1.5 inline h-3.5 w-3.5" aria-hidden="true" />
            {isAdmin ? `Anggota (${memberTotal})` : `Keanggotaan Saya (${memberTotal})`}
          </button>
        </div>
      </div>

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Kpi delay={60} label="Total Instansi" value={agencyTotal} unit="Kantor" foot="Terhubung master wilayah" />
        <Kpi
          delay={120}
          label="Instansi Aktif (Halaman)"
          value={agencies.filter((a) => a.status_aktif).length}
          unit="Unit"
          foot="Status operasional aktif"
        />
        <Kpi
          delay={180}
          label={isAdmin ? 'Total Keanggotaan' : 'Keanggotaan Saya'}
          value={memberTotal}
          unit="Relasi"
          foot="Riwayat aktif & nonaktif"
        />
      </div>

      {activeTab === 'agencies' ? (
        <>
          <Panel title="Filter Wilayah Instansi" delay={220}>
            <div className="p-4">
              <CascadingRegionFilter
                value={regionFilter}
                onChange={(next) => {
                  setRegionFilter(next);
                  setAgencyPage(1);
                }}
                variant="dashboard"
              />
            </div>
          </Panel>

          <Panel
            title="Daftar Instansi / OPD"
            delay={260}
            right={
              <div className="flex flex-wrap items-center gap-2">
                <label className="flex min-h-[36px] w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
                  <Search className="h-3.5 w-3.5" aria-hidden="true" />
                  <input
                    value={agencySearch}
                    onChange={(e) => {
                      setAgencySearch(e.target.value);
                      setAgencyPage(1);
                    }}
                    placeholder="Cari kode atau nama kantor..."
                    aria-label="Cari instansi"
                    className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
                  />
                </label>
                {isAdmin && (
                  <button
                    type="button"
                    onClick={openCreateAgency}
                    className="flex min-h-[44px] items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium hover:bg-[#f4f3f0]"
                  >
                    <Plus className="h-3.5 w-3.5" aria-hidden="true" /> Tambah Instansi
                  </button>
                )}
              </div>
            }
          >
            {agencyError && (
              <div className="p-3">
                <ErrorState error={agencyError} onRetry={loadAgencies} isRetrying={agencyLoading} />
              </div>
            )}
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead>
                  <tr className="pd-m border-b border-[#e8e6e1] text-[10px] uppercase text-neutral-500">
                    <th className="px-4 py-2.5 font-normal">Kode</th>
                    <th className="px-2 py-2.5 font-normal">Nama Kantor</th>
                    <th className="hidden px-2 py-2.5 font-normal md:table-cell">Domain</th>
                    <th className="hidden px-2 py-2.5 font-normal lg:table-cell">Wilayah</th>
                    <th className="px-2 py-2.5 font-normal">Anggota</th>
                    <th className="px-2 py-2.5 font-normal">Status</th>
                    <th className="px-4 py-2.5 text-right font-normal">Aksi</th>
                  </tr>
                </thead>
                <tbody>
                  {agencyLoading && agencies.length === 0 && (
                    <tr>
                      <td colSpan={7} className="px-4 py-8 text-center text-xs text-neutral-500">
                        Memuat daftar instansi...
                      </td>
                    </tr>
                  )}
                  {!agencyLoading && agencies.length === 0 && (
                    <tr>
                      <td colSpan={7} className="px-4 py-8 text-center text-xs text-neutral-500">
                        Belum ada data instansi tercatat di server.
                      </td>
                    </tr>
                  )}
                  {agencies.map((a) => (
                    <tr key={a.id} className="border-b border-[#efeeeb] last:border-0 hover:bg-[#faf9f7]">
                      <td className="pd-m px-4 py-3 text-xs font-semibold text-[#141414]">{a.kode_kantor}</td>
                      <td className="px-2 py-3 font-medium text-[#141414]">
                        {a.nama_kantor}
                        {a.alamat_kantor && (
                          <span className="block text-[11px] font-normal text-neutral-500">{a.alamat_kantor}</span>
                        )}
                      </td>
                      <td className="hidden px-2 py-3 text-xs text-neutral-600 md:table-cell">{a.domain_sistem || '-'}</td>
                      <td className="hidden px-2 py-3 text-xs text-neutral-600 lg:table-cell">{formatRegionBadge(a.region)}</td>
                      <td className="pd-m px-2 py-3 text-xs text-neutral-700">{a.members_count ?? 0}</td>
                      <td className="px-2 py-3 text-xs">
                        <span
                          className={`inline-block rounded-full border px-2 py-0.5 text-[11px] font-medium ${
                            a.status_aktif
                              ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                              : 'border-neutral-200 bg-neutral-100 text-neutral-600'
                          }`}
                        >
                          {a.status_aktif ? 'Aktif' : 'Nonaktif'}
                        </span>
                      </td>
                      <td className="px-4 py-3 text-right">
                        <RowActions
                          onView={() => {
                            setSelectedAgency(a);
                            setAgencyDetailOpen(true);
                          }}
                          onEdit={isAdmin ? () => openEditAgency(a) : undefined}
                          onDelete={
                            isAdmin
                              ? () => {
                                  setSelectedAgency(a);
                                  setDeleteError(null);
                                  setAgencyDeleteOpen(true);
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
            <Pager page={agencyPage} pages={agencyPages} total={agencyTotal} noun="instansi" onChange={setAgencyPage} />
          </Panel>
        </>
      ) : (
        <Panel
          title={isAdmin ? 'Keanggotaan Seluruh Instansi' : 'Riwayat Keanggotaan Saya'}
          delay={220}
          right={
            <div className="flex flex-wrap items-center gap-2">
              <label className="flex min-h-[36px] w-48 items-center gap-2 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-500 focus-within:border-neutral-800 sm:w-56">
                <Search className="h-3.5 w-3.5" aria-hidden="true" />
                <input
                  value={memberSearch}
                  onChange={(e) => {
                    setMemberSearch(e.target.value);
                    setMemberPage(1);
                  }}
                  placeholder="Cari jabatan atau instansi..."
                  aria-label="Cari anggota instansi"
                  className="w-full bg-transparent text-[#141414] outline-none placeholder:text-neutral-400"
                />
              </label>
              {isAdmin && (
                <button
                  type="button"
                  onClick={openCreateMember}
                  className="flex min-h-[44px] items-center gap-1.5 rounded-lg border border-[#e3e1dc] bg-white px-3 text-xs font-medium hover:bg-[#f4f3f0]"
                >
                  <Plus className="h-3.5 w-3.5" aria-hidden="true" /> Tambah Anggota
                </button>
              )}
            </div>
          }
        >
          {memberError && (
            <div className="p-3">
              <ErrorState error={memberError} onRetry={loadMembers} isRetrying={memberLoading} />
            </div>
          )}
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead>
                <tr className="pd-m border-b border-[#e8e6e1] text-[10px] uppercase text-neutral-500">
                  <th className="px-4 py-2.5 font-normal">Pengguna</th>
                  <th className="px-2 py-2.5 font-normal">Instansi</th>
                  <th className="px-2 py-2.5 font-normal">Jabatan</th>
                  <th className="px-2 py-2.5 font-normal">Status</th>
                  <th className="hidden px-2 py-2.5 font-normal md:table-cell">Periode</th>
                  {isAdmin && <th className="px-4 py-2.5 text-right font-normal">Aksi</th>}
                </tr>
              </thead>
              <tbody>
                {memberLoading && members.length === 0 && (
                  <tr>
                    <td colSpan={isAdmin ? 6 : 5} className="px-4 py-8 text-center text-xs text-neutral-500">
                      Memuat keanggotaan instansi...
                    </td>
                  </tr>
                )}
                {!memberLoading && members.length === 0 && (
                  <tr>
                    <td colSpan={isAdmin ? 6 : 5} className="px-4 py-8 text-center text-xs text-neutral-500">
                      Belum ada catatan keanggotaan instansi.
                    </td>
                  </tr>
                )}
                {members.map((m) => (
                  <tr key={m.id} className="border-b border-[#efeeeb] last:border-0 hover:bg-[#faf9f7]">
                    <td className="px-4 py-3 font-medium text-[#141414]">
                      {m.user?.name ?? `User #${m.id_user}`}
                      {m.is_primary && (
                        <span className="ml-2 rounded border border-neutral-300 bg-[#f4f3f0] px-1.5 py-0.5 text-[10px] font-medium text-neutral-700">
                          Utama
                        </span>
                      )}
                    </td>
                    <td className="px-2 py-3 text-xs text-neutral-700">
                      {m.agency?.nama_kantor ?? `Instansi #${m.id_kantor}`}
                    </td>
                    <td className="px-2 py-3 text-xs text-neutral-700">{m.jabatan}</td>
                    <td className="px-2 py-3 text-xs">
                      <span
                        className={`inline-block rounded-full border px-2 py-0.5 text-[11px] font-medium ${
                          m.status_keanggotaan === 'aktif'
                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                            : 'border-neutral-200 bg-neutral-100 text-neutral-600'
                        }`}
                      >
                        {m.status_keanggotaan === 'aktif' ? 'Aktif' : 'Nonaktif'}
                      </span>
                    </td>
                    <td className="pd-m hidden px-2 py-3 text-xs text-neutral-500 md:table-cell">
                      {m.started_at || '-'} s.d. {m.ended_at || 'sekarang'}
                    </td>
                    {isAdmin && (
                      <td className="px-4 py-3 text-right">
                        <div className="inline-flex items-center gap-1.5">
                          {m.status_keanggotaan === 'aktif' && (
                            <button
                              type="button"
                              onClick={() => void handleDeactivateMember(m)}
                              title="Nonaktifkan tanpa menghapus riwayat"
                              className="inline-flex min-h-[36px] items-center gap-1 rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-neutral-700 hover:bg-[#f4f3f0]"
                            >
                              <UserMinus className="h-3.5 w-3.5" aria-hidden="true" />
                              Nonaktifkan
                            </button>
                          )}
                          <button
                            type="button"
                            onClick={() => openEditMember(m)}
                            className="inline-flex min-h-[36px] items-center rounded-lg border border-[#e3e1dc] bg-white px-2.5 text-xs text-[#141414] hover:bg-[#f4f3f0]"
                          >
                            Edit
                          </button>
                        </div>
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pager page={memberPage} pages={memberPages} total={memberTotal} noun="keanggotaan" onChange={setMemberPage} />
        </Panel>
      )}

      {/* Modal Form Instansi */}
      <Modal
        isOpen={agencyModalOpen}
        onClose={() => setAgencyModalOpen(false)}
        title={agencyMode === 'create' ? 'Tambah Instansi / OPD' : 'Edit Instansi / OPD'}
        onConfirm={submitAgency}
        confirmText={agencyMode === 'create' ? 'Simpan Instansi' : 'Perbarui Instansi'}
        isLoading={isSubmitting}
        maxWidth="lg"
      >
        {generalError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-500" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="ins-kode" className={LABEL}>Kode Kantor</label>
            <input
              id="ins-kode"
              type="text"
              value={agencyForm.kode_kantor}
              onChange={(e) => setAgencyForm({ ...agencyForm, kode_kantor: e.target.value })}
              placeholder="Contoh: DINAS-DISDIK-ACEH"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.kode_kantor} />
          </div>
          <div>
            <label htmlFor="ins-domain" className={LABEL}>Domain Sistem</label>
            <select
              id="ins-domain"
              value={agencyForm.domain_sistem}
              onChange={(e) => setAgencyForm({ ...agencyForm, domain_sistem: e.target.value })}
              className={FIELD}
            >
              <option value="umum">Umum / Sekretariat</option>
              <option value="kependudukan">Kependudukan</option>
              <option value="kesehatan">Kesehatan</option>
              <option value="pendidikan">Pendidikan</option>
              <option value="pertanian">Pertanian</option>
              <option value="kebencanaan">Kebencanaan</option>
            </select>
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ins-nama" className={LABEL}>Nama Kantor / Instansi</label>
            <input
              id="ins-nama"
              type="text"
              value={agencyForm.nama_kantor}
              onChange={(e) => setAgencyForm({ ...agencyForm, nama_kantor: e.target.value })}
              placeholder="Contoh: Dinas Pendidikan Aceh"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.nama_kantor} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="ins-alamat" className={LABEL}>Alamat Kantor</label>
            <textarea
              id="ins-alamat"
              rows={2}
              value={agencyForm.alamat_kantor}
              onChange={(e) => setAgencyForm({ ...agencyForm, alamat_kantor: e.target.value })}
              className={FIELD}
            />
          </div>
          <div className="sm:col-span-2 rounded-lg border border-[#e8e6e1] bg-[#faf9f7] p-3">
            <p className="mb-2 text-xs font-medium text-neutral-700">Wilayah Administratif Kantor (Opsional)</p>
            <CascadingRegionFilter value={agencyRegion} onChange={setAgencyRegion} variant="dashboard" />
          </div>
          <div className="sm:col-span-2">
            <label className="inline-flex min-h-[44px] items-center gap-2 text-xs font-medium text-neutral-700">
              <input
                type="checkbox"
                checked={agencyForm.status_aktif}
                onChange={(e) => setAgencyForm({ ...agencyForm, status_aktif: e.target.checked })}
                className="h-4 w-4 rounded border-neutral-300 accent-[#141414]"
              />
              Instansi aktif
            </label>
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={agencyDeleteOpen}
        onClose={() => setAgencyDeleteOpen(false)}
        title="Hapus Instansi"
        confirmVariant="danger"
        confirmText="Hapus"
        isLoading={isSubmitting}
        onConfirm={deleteAgency}
      >
        <p className="text-sm text-neutral-700">
          Hapus instansi <strong>{selectedAgency?.nama_kantor}</strong>? Instansi yang masih memiliki anggota tidak dapat dihapus.
        </p>
        {deleteError && (
          <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
            {deleteError}
          </p>
        )}
      </Modal>

      <Modal
        isOpen={agencyDetailOpen}
        onClose={() => setAgencyDetailOpen(false)}
        title="Detail Instansi"
        cancelText="Tutup"
      >
        {selectedAgency && (
          <div className="space-y-2 text-xs text-neutral-700">
            <p><strong>Kode:</strong> {selectedAgency.kode_kantor}</p>
            <p><strong>Nama:</strong> {selectedAgency.nama_kantor}</p>
            <p><strong>Domain:</strong> {selectedAgency.domain_sistem || '-'}</p>
            <p><strong>Alamat:</strong> {selectedAgency.alamat_kantor || '-'}</p>
            <p><strong>Wilayah:</strong> {formatRegionBadge(selectedAgency.region)}</p>
            <p><strong>Status:</strong> {selectedAgency.status_aktif ? 'Aktif' : 'Nonaktif'}</p>
          </div>
        )}
      </Modal>

      {/* Modal Form Anggota */}
      <Modal
        isOpen={memberModalOpen}
        onClose={() => setMemberModalOpen(false)}
        title={memberMode === 'create' ? 'Tambah Anggota Instansi' : 'Edit Anggota Instansi'}
        onConfirm={submitMember}
        confirmText={memberMode === 'create' ? 'Simpan Anggota' : 'Perbarui Anggota'}
        isLoading={isSubmitting}
        maxWidth="md"
      >
        {generalError && (
          <div className="mb-4 flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-500" />
            <span>{generalError}</span>
          </div>
        )}
        <div className="space-y-4">
          <div>
            <label htmlFor="mbr-kantor" className={LABEL}>Instansi</label>
            <select
              id="mbr-kantor"
              value={memberForm.id_kantor}
              onChange={(e) => setMemberForm({ ...memberForm, id_kantor: Number(e.target.value) })}
              className={FIELD}
            >
              <option value={0}>Pilih instansi...</option>
              {agencies.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.kode_kantor} - {a.nama_kantor}
                </option>
              ))}
            </select>
            <FormFieldError errors={valErrors.id_kantor} />
          </div>
          <div>
            <label htmlFor="mbr-user" className={LABEL}>Akun Pengguna</label>
            <select
              id="mbr-user"
              value={memberForm.id_user}
              disabled={memberMode === 'edit'}
              onChange={(e) => setMemberForm({ ...memberForm, id_user: Number(e.target.value) })}
              className={FIELD}
            >
              <option value={0}>Pilih pengguna...</option>
              {userOptions.map((u) => (
                <option key={u.id} value={u.id}>
                  {u.name} ({u.role})
                </option>
              ))}
            </select>
            <FormFieldError errors={valErrors.id_user} />
          </div>
          <div>
            <label htmlFor="mbr-jabatan" className={LABEL}>Jabatan</label>
            <input
              id="mbr-jabatan"
              type="text"
              value={memberForm.jabatan}
              onChange={(e) => setMemberForm({ ...memberForm, jabatan: e.target.value })}
              placeholder="Contoh: Kepala Seksi Data Spasial"
              className={FIELD}
            />
            <FormFieldError errors={valErrors.jabatan} />
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <label htmlFor="mbr-status" className={LABEL}>Status Keanggotaan</label>
              <select
                id="mbr-status"
                value={memberForm.status_keanggotaan}
                onChange={(e) =>
                  setMemberForm({ ...memberForm, status_keanggotaan: e.target.value as 'aktif' | 'nonaktif' })
                }
                className={FIELD}
              >
                <option value="aktif">Aktif</option>
                <option value="nonaktif">Nonaktif</option>
              </select>
            </div>
            <div>
              <label htmlFor="mbr-start" className={LABEL}>Tanggal Mulai</label>
              <input
                id="mbr-start"
                type="date"
                value={memberForm.started_at}
                onChange={(e) => setMemberForm({ ...memberForm, started_at: e.target.value })}
                className={FIELD}
              />
            </div>
          </div>
          <label className="inline-flex min-h-[44px] items-center gap-2 text-xs font-medium text-neutral-700">
            <input
              type="checkbox"
              checked={memberForm.is_primary}
              onChange={(e) => setMemberForm({ ...memberForm, is_primary: e.target.checked })}
              className="h-4 w-4 rounded border-neutral-300 accent-[#141414]"
            />
            Tandai sebagai instansi utama pengguna
          </label>
        </div>
      </Modal>
    </div>
  );
}
