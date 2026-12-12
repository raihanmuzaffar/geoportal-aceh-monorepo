import api from '../api/axios';
import {
  buildRegionQueryParams,
  type RegionFilterSelection,
  type RegionMetadataPayload,
} from './regionService';
import type { PaginationEnvelopeMeta } from './agencyService';
import { unwrapApiData, checkApiStatus, classifyApiError } from './serviceHelpers';

function parsePaginated<T>(payload: unknown): { items: T[]; meta: PaginationEnvelopeMeta } {
  const rec = payload as { data?: T[]; meta?: PaginationEnvelopeMeta } | undefined;
  const items = Array.isArray(rec?.data) ? rec.data : [];
  return {
    items,
    meta: rec?.meta ?? {
      current_page: 1,
      per_page: 15,
      total: items.length,
      last_page: 1,
    },
  };
}

export interface IndividualItem {
  id: number;
  kode_individu: string;
  nama_lengkap: string;
  has_nik: boolean;
  nik_masked: string | null;
  jenis_kelamin: 'L' | 'P';
  tahun_lahir: number | null;
  status_perkawinan: string | null;
  pekerjaan: string | null;
  jenjang_pendidikan_id: number | null;
  jenjang_pendidikan: { id: number; kode_jenjang: string; nama_jenjang: string } | null;
  pendidikan_terakhir: string | null;
  status_aktif: boolean;
  tanggal_pendataan: string | null;
  sumber_data: string;
  active_family: {
    membership_id: number;
    keluarga_id: number;
    kode_keluarga: string | null;
    hubungan_kepala_keluarga: string;
    started_at: string | null;
  } | null;
  tempat_lahir: string | null;
  tanggal_lahir: string | null;
  alamat_ktp: string | null;
  region?: RegionMetadataPayload | null;
}

export interface FamilyMemberItem {
  id: number;
  keluarga_id: number;
  individu_id: number;
  hubungan_kepala_keluarga: string;
  started_at: string | null;
  ended_at: string | null;
  status_aktif: boolean;
  alasan_perubahan: string | null;
  individu?: {
    id: number;
    kode_individu: string;
    nama_lengkap: string;
    jenis_kelamin: string;
    tahun_lahir: number | null;
    status_aktif: boolean;
  } | null;
}

export interface FamilyItem {
  id: number;
  kode_keluarga: string;
  has_nomor_kk: boolean;
  nomor_kk_masked: string | null;
  kepala_keluarga_id: number | null;
  kepala_keluarga: { id: number; kode_individu: string; nama_lengkap: string } | null;
  status_keluarga: 'aktif' | 'nonaktif' | 'pindah' | 'bubar';
  tanggal_pendataan: string | null;
  sumber_data: string;
  active_members_count: number | null;
  assets_count: number | null;
  active_house: {
    occupancy_id: number;
    rumah_id: number;
    kode_rumah: string | null;
    kondisi_bangunan: string | null;
    started_at: string | null;
  } | null;
  members?: FamilyMemberItem[];
  alamat_domisili: string | null;
  catatan_terbatas: string | null;
  region?: RegionMetadataPayload | null;
}

export interface HouseOccupancyItem {
  id: number;
  keluarga_id: number;
  rumah_id: number;
  status_hunian: 'aktif' | 'berakhir';
  started_at: string | null;
  ended_at: string | null;
  catatan_kepindahan: string | null;
  keluarga?: { id: number; kode_keluarga: string; status_keluarga: string } | null;
}

export interface HouseItem {
  id: number;
  kode_rumah: string;
  has_coordinates: boolean;
  latitude: number | null;
  longitude: number | null;
  alamat_lengkap: string | null;
  status_kepemilikan: string;
  kondisi_bangunan: string;
  jenis_bangunan: string;
  jumlah_lantai: number | null;
  sumber_air_layak: boolean | null;
  sanitasi_layak: boolean | null;
  luas_bangunan_m2: number | null;
  tanggal_pendataan: string | null;
  sumber_data: string;
  active_occupancies_count: number | null;
  occupancies?: HouseOccupancyItem[];
  region?: RegionMetadataPayload | null;
}

export interface AssetDetailItem {
  id: number;
  aset_keluarga_id: number;
  jenis_perubahan: string;
  spesifikasi_ringkas: string | null;
  jumlah_sebelumnya: number | null;
  jumlah_sesudah: number | null;
  nilai_sebelumnya: number | null;
  nilai_sesudah: number | null;
  tanggal_pencatatan: string | null;
  sumber_data: string;
  keterangan_terbatas: string | null;
}

export interface FamilyAssetItem {
  id: number;
  keluarga_id: number;
  kode_aset: string;
  nama_aset: string;
  kategori: string;
  jumlah: number;
  nilai_estimasi: number | null;
  has_nilai_estimasi: boolean;
  status_kepemilikan: string;
  tanggal_pendataan: string | null;
  sumber_data: string;
  keterangan_terbatas: string | null;
  status_aktif: boolean;
  details_count: number | null;
  keluarga?: { id: number; kode_keluarga: string; region?: RegionMetadataPayload | null } | null;
  details?: AssetDetailItem[];
}

export interface AssistanceTypeItem {
  id: number;
  kode_jenis: string;
  nama_jenis: string;
  kategori_bantuan: string;
  deskripsi: string | null;
  status_aktif: boolean;
  programs_count: number | null;
}

export interface AssistanceProgramItem {
  id: number;
  kode_program: string;
  jenis_bantuan_id: number;
  instansi_id: number | null;
  nama_program: string;
  periode_program: string;
  tanggal_mulai: string | null;
  tanggal_selesai: string | null;
  kriteria_kelayakan: string | null;
  status_program: 'rencana' | 'aktif' | 'selesai' | 'ditutup';
  sumber_data: string;
  recipients_count: number | null;
  jenis_bantuan: { id: number; kode_jenis: string; nama_jenis: string; kategori_bantuan: string } | null;
  instansi: { id: number; kode_kantor: string; nama_kantor: string } | null;
}

export interface AssistanceDisbursementItem {
  id: number;
  bantuan_sosial_id: number;
  kode_penyaluran: string;
  tanggal_penyaluran: string | null;
  tahap_ke: number;
  status_penyaluran: string;
  nominal_bantuan: number | null;
  bentuk_bantuan: string | null;
  catatan_penyaluran: string | null;
  dokumen_penyaluran_ref: string | null;
  sumber_data: string;
}

export interface SocialAssistanceRecipientItem {
  id: number;
  program_bantuan_id: number;
  periode_penyaluran: string;
  keluarga_id: number | null;
  individu_id: number | null;
  tanggal_pengajuan: string | null;
  tanggal_penetapan: string | null;
  status_verifikasi: 'diajukan' | 'terverifikasi' | 'ditetapkan' | 'ditolak' | 'dibatalkan';
  verified_by: number | null;
  verified_at: string | null;
  sumber_data: string;
  disbursements_count: number | null;
  dokumen_pendukung_ref: string | null;
  catatan_terbatas: string | null;
  program: { id: number; kode_program: string; nama_program: string; periode_program: string; status_program: string } | null;
  keluarga: { id: number; kode_keluarga: string } | null;
  individu: { id: number; kode_individu: string; nama_lengkap: string } | null;
  disbursements?: AssistanceDisbursementItem[];
  status_history?: Array<{
    id: number;
    status_sebelumnya: string | null;
    status_sesudah: string;
    alasan: string | null;
    changed_by: number | null;
    changed_at: string | null;
  }>;
  region?: RegionMetadataPayload | null;
}

export interface SuppressedMetric {
  count: number | null;
  suppressed: boolean;
}

export interface SocialAggregationSummaryPayload {
  suppression_threshold: number;
  privacy_notice: string;
  demography: {
    total_individu: SuppressedMetric;
    laki_laki: SuppressedMetric;
    perempuan: SuppressedMetric;
    usia_dibawah_18: SuppressedMetric;
    usia_18_59: SuppressedMetric;
    usia_60_plus: SuppressedMetric;
  };
  families_and_housing: {
    total_keluarga_aktif: SuppressedMetric;
    total_rumah: SuppressedMetric;
    rumah_layak_huni: SuppressedMetric;
    sumber_air_layak: SuppressedMetric;
    sanitasi_layak: SuppressedMetric;
    indeks_sanitasi_persen: number | null;
  };
  assets: {
    total_aset_aktif: SuppressedMetric;
    by_kategori: Array<{ kategori: string; count: number | null; suppressed: boolean }>;
    catatan: string;
  };
  social_assistance: {
    total_penerima_terdaftar: SuppressedMetric;
    penyaluran_terealisasi: SuppressedMetric;
    by_status_verifikasi: Array<{ status_verifikasi: string; count: number | null; suppressed: boolean }>;
  };
  regional_breakdown: Array<{
    regency_id: number;
    kode_kabupaten_kota: string;
    nama_kabupaten_kota: string;
    individu: SuppressedMetric;
    keluarga: SuppressedMetric;
    rumah: SuppressedMetric;
    penerima_bantuan: SuppressedMetric;
    indeks_sanitasi_persen: number | null;
  }>;
}

export interface SocialMlReadinessPayload {
  suppression_threshold: number;
  pii_stripped: boolean;
  auto_training_enabled: boolean;
  auto_assistance_eligibility: boolean;
  total_regencies_eligible: number;
  total_regencies_suppressed: number;
  target_contributions: Record<string, { ready_rows: number; note: string }>;
  anonymous_regional_features: Array<{
    kode_kabupaten_kota: string;
    nama_kabupaten_kota: string;
    jumlah_penduduk_agregat: number | null;
    jumlah_keluarga_agregat: number | null;
    jumlah_rumah_terdata: number | null;
    indeks_sanitasi: number | null;
  }>;
}

export function downloadCsvBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = filename;
  anchor.click();
  URL.revokeObjectURL(url);
}

export const socialProtectionService = {
  // 1. Individu
  async listIndividuals(params: { page?: number; per_page?: number; search?: string; jenis_kelamin?: string; region?: RegionFilterSelection }) {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      search: params.search?.trim() || undefined,
      jenis_kelamin: params.jenis_kelamin || undefined,
    });
    const res = await api.get('/v1/individu', { params: query });
    return parsePaginated<IndividualItem>(res.data);
  },
  async getIndividual(id: number, includeSensitive = false) {
    const res = includeSensitive
      ? await api.post(`/v1/individu/${id}/sensitive-detail`)
      : await api.get(`/v1/individu/${id}`);
    return unwrapApiData<IndividualItem>(res.data);
  },
  async createIndividual(payload: Record<string, unknown>) {
    const res = await api.post('/v1/individu', payload);
    return unwrapApiData<IndividualItem>(res.data);
  },
  async updateIndividual(id: number, payload: Record<string, unknown>) {
    const res = await api.put(`/v1/individu/${id}`, payload);
    return unwrapApiData<IndividualItem>(res.data);
  },
  async deleteIndividual(id: number) {
    await api.delete(`/v1/individu/${id}`);
  },
  async exportIndividualsCsv(region?: RegionFilterSelection): Promise<Blob> {
    const res = await api.post('/v1/individu/export', buildRegionQueryParams(region), { responseType: 'blob' });
    return res.data as Blob;
  },

  // 2. Keluarga
  async listFamilies(params: { page?: number; per_page?: number; search?: string; status_keluarga?: string; region?: RegionFilterSelection }) {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      search: params.search?.trim() || undefined,
      status_keluarga: params.status_keluarga || undefined,
    });
    const res = await api.get('/v1/keluarga', { params: query });
    return parsePaginated<FamilyItem>(res.data);
  },
  async getFamily(id: number, includeSensitive = false) {
    const res = includeSensitive
      ? await api.post(`/v1/keluarga/${id}/sensitive-detail`)
      : await api.get(`/v1/keluarga/${id}`);
    return unwrapApiData<FamilyItem>(res.data);
  },
  async createFamily(payload: Record<string, unknown>) {
    const res = await api.post('/v1/keluarga', payload);
    return unwrapApiData<FamilyItem>(res.data);
  },
  async updateFamily(id: number, payload: Record<string, unknown>) {
    const res = await api.put(`/v1/keluarga/${id}`, payload);
    return unwrapApiData<FamilyItem>(res.data);
  },
  async addFamilyMember(familyId: number, payload: Record<string, unknown>) {
    const res = await api.post(`/v1/keluarga/${familyId}/members`, payload);
    return unwrapApiData<FamilyMemberItem>(res.data);
  },
  async transferFamilyMember(destinationFamilyId: number, payload: Record<string, unknown>) {
    const res = await api.post(`/v1/keluarga/${destinationFamilyId}/transfer-member`, payload);
    return unwrapApiData<FamilyMemberItem>(res.data);
  },
  async deleteFamily(id: number) {
    await api.delete(`/v1/keluarga/${id}`);
  },
  async exportFamiliesCsv(region?: RegionFilterSelection): Promise<Blob> {
    const res = await api.post('/v1/keluarga/export', buildRegionQueryParams(region), { responseType: 'blob' });
    return res.data as Blob;
  },

  // 3. Rumah
  async listHouses(params: { page?: number; per_page?: number; search?: string; kondisi_bangunan?: string; region?: RegionFilterSelection }) {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      search: params.search?.trim() || undefined,
      kondisi_bangunan: params.kondisi_bangunan || undefined,
    });
    const res = await api.get('/v1/rumah', { params: query });
    return parsePaginated<HouseItem>(res.data);
  },
  async getHouse(id: number, includeSensitive = false) {
    const res = includeSensitive
      ? await api.post(`/v1/rumah/${id}/sensitive-detail`)
      : await api.get(`/v1/rumah/${id}`);
    return unwrapApiData<HouseItem>(res.data);
  },
  async createHouse(payload: Record<string, unknown>) {
    const res = await api.post('/v1/rumah', payload);
    return unwrapApiData<HouseItem>(res.data);
  },
  async updateHouse(id: number, payload: Record<string, unknown>) {
    const res = await api.put(`/v1/rumah/${id}`, payload);
    return unwrapApiData<HouseItem>(res.data);
  },
  async moveFamilyOccupancy(houseId: number, payload: Record<string, unknown>) {
    const res = await api.post(`/v1/rumah/${houseId}/occupancies`, payload);
    return unwrapApiData<HouseOccupancyItem>(res.data);
  },
  async deleteHouse(id: number) {
    await api.delete(`/v1/rumah/${id}`);
  },
  async exportHousesCsv(region?: RegionFilterSelection): Promise<Blob> {
    const res = await api.post('/v1/rumah/export', buildRegionQueryParams(region), { responseType: 'blob' });
    return res.data as Blob;
  },

  // 4. Aset Keluarga
  async listAssets(params: { page?: number; per_page?: number; search?: string; kategori?: string; region?: RegionFilterSelection }) {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      search: params.search?.trim() || undefined,
      kategori: params.kategori || undefined,
    });
    const res = await api.get('/v1/aset-keluarga', { params: query });
    return parsePaginated<FamilyAssetItem>(res.data);
  },
  async getAsset(id: number, includeSensitive = false) {
    const res = includeSensitive
      ? await api.post(`/v1/aset-keluarga/${id}/sensitive-detail`)
      : await api.get(`/v1/aset-keluarga/${id}`);
    return unwrapApiData<FamilyAssetItem>(res.data);
  },
  async createAsset(payload: Record<string, unknown>) {
    const res = await api.post('/v1/aset-keluarga', payload);
    return unwrapApiData<FamilyAssetItem>(res.data);
  },
  async updateAsset(id: number, payload: Record<string, unknown>) {
    const res = await api.put(`/v1/aset-keluarga/${id}`, payload);
    return unwrapApiData<FamilyAssetItem>(res.data);
  },
  async recordAssetDetail(assetId: number, payload: Record<string, unknown>) {
    const res = await api.post(`/v1/aset-keluarga/${assetId}/details`, payload);
    return unwrapApiData<AssetDetailItem>(res.data);
  },
  async deleteAsset(id: number) {
    await api.delete(`/v1/aset-keluarga/${id}`);
  },
  async exportAssetsCsv(region?: RegionFilterSelection): Promise<Blob> {
    const res = await api.post('/v1/aset-keluarga/export', buildRegionQueryParams(region), { responseType: 'blob' });
    return res.data as Blob;
  },

  // 5. Bantuan Sosial
  async listAssistanceTypes() {
    const res = await api.get('/v1/bantuan-sosial/types', { params: { per_page: 50 } });
    return parsePaginated<AssistanceTypeItem>(res.data);
  },
  async createAssistanceType(payload: Record<string, unknown>) {
    const res = await api.post('/v1/bantuan-sosial/types', payload);
    return unwrapApiData<AssistanceTypeItem>(res.data);
  },
  async listAssistancePrograms() {
    const res = await api.get('/v1/bantuan-sosial/programs', { params: { per_page: 50 } });
    return parsePaginated<AssistanceProgramItem>(res.data);
  },
  async createAssistanceProgram(payload: Record<string, unknown>) {
    const res = await api.post('/v1/bantuan-sosial/programs', payload);
    return unwrapApiData<AssistanceProgramItem>(res.data);
  },
  async listRecipients(params: { page?: number; per_page?: number; search?: string; status_verifikasi?: string; program_bantuan_id?: number; region?: RegionFilterSelection }) {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      search: params.search?.trim() || undefined,
      status_verifikasi: params.status_verifikasi || undefined,
      program_bantuan_id: params.program_bantuan_id || undefined,
    });
    const res = await api.get('/v1/bantuan-sosial/recipients', { params: query });
    return parsePaginated<SocialAssistanceRecipientItem>(res.data);
  },
  async getRecipient(id: number, includeSensitive = false) {
    const res = includeSensitive
      ? await api.post(`/v1/bantuan-sosial/recipients/${id}/sensitive-detail`)
      : await api.get(`/v1/bantuan-sosial/recipients/${id}`);
    return unwrapApiData<SocialAssistanceRecipientItem>(res.data);
  },
  async createRecipient(payload: Record<string, unknown>) {
    const res = await api.post('/v1/bantuan-sosial/recipients', payload);
    return unwrapApiData<SocialAssistanceRecipientItem>(res.data);
  },
  async verifyRecipient(id: number, payload: Record<string, unknown>) {
    const res = await api.patch(`/v1/bantuan-sosial/recipients/${id}/verify`, payload);
    return unwrapApiData<SocialAssistanceRecipientItem>(res.data);
  },
  async recordDisbursement(recipientId: number, payload: Record<string, unknown>) {
    const res = await api.post(`/v1/bantuan-sosial/recipients/${recipientId}/disbursements`, payload);
    return unwrapApiData<AssistanceDisbursementItem>(res.data);
  },
  async deleteRecipient(id: number) {
    await api.delete(`/v1/bantuan-sosial/recipients/${id}`);
  },
  async exportRecipientsCsv(region?: RegionFilterSelection): Promise<Blob> {
    const res = await api.post('/v1/bantuan-sosial/recipients/export', buildRegionQueryParams(region), { responseType: 'blob' });
    return res.data as Blob;
  },

  // 6. Statistik & Agregasi Anonim
  async getSocialSummary(region?: RegionFilterSelection) {
    try {
      const res = await api.get('/v1/social-analytics/summary', { params: buildRegionQueryParams(region) });
      const statusCheck = checkApiStatus(res.data);

      if (statusCheck.isSchemaNotReady) {
        return { data: null, schemaNotReady: true } as const;
      }
      return { data: unwrapApiData<SocialAggregationSummaryPayload>(res.data), schemaNotReady: false } as const;
    } catch (caught: unknown) {
      if (classifyApiError(caught).kind === 'schema') {
        return { data: null, schemaNotReady: true } as const;
      }
      throw caught;
    }
  },
  async getSocialMlReadiness(region?: RegionFilterSelection) {
    try {
      const res = await api.get('/v1/social-analytics/ml-readiness', { params: buildRegionQueryParams(region) });
      const statusCheck = checkApiStatus(res.data);

      if (statusCheck.isSchemaNotReady) {
        return { data: null, schemaNotReady: true } as const;
      }
      return { data: unwrapApiData<SocialMlReadinessPayload>(res.data), schemaNotReady: false } as const;
    } catch (caught: unknown) {
      if (classifyApiError(caught).kind === 'schema') {
        return { data: null, schemaNotReady: true } as const;
      }
      throw caught;
    }
  },
};
