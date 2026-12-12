import api from '../api/axios';
import {
  buildRegionQueryParams,
  type RegionFilterSelection,
  type RegionMetadataPayload,
} from './regionService';
import { unwrapApiData } from './serviceHelpers';

export interface PaginationEnvelopeMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface AgencyItem {
  id: number;
  kode_kantor: string;
  nama_kantor: string;
  domain_sistem: string | null;
  alamat_kantor: string | null;
  status_aktif: boolean;
  members_count?: number | null;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  region?: RegionMetadataPayload | null;
}

export interface AgencyMemberItem {
  id: number;
  id_kantor: number;
  id_user: number;
  jabatan: string;
  status_keanggotaan: 'aktif' | 'nonaktif';
  is_primary: boolean;
  started_at: string | null;
  ended_at: string | null;
  agency: {
    id: number;
    kode_kantor: string;
    nama_kantor: string;
    domain_sistem: string | null;
    status_aktif: boolean;
  } | null;
  user: {
    id: number;
    name: string;
    role?: string;
  } | null;
}

export interface UserOption {
  id: number;
  name: string;
  email: string;
  role: string;
}

const defaultMeta = (total = 0): PaginationEnvelopeMeta => ({
  current_page: 1,
  per_page: 15,
  total,
  last_page: 1,
});

export const agencyService = {
  async listAgencies(params: {
    page?: number;
    per_page?: number;
    search?: string;
    status_aktif?: boolean | '';
    region?: RegionFilterSelection;
  }): Promise<{ items: AgencyItem[]; meta: PaginationEnvelopeMeta }> {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      search: params.search?.trim() || undefined,
      status_aktif:
        params.status_aktif === '' || params.status_aktif === undefined
          ? undefined
          : params.status_aktif
            ? 1
            : 0,
    });
    const res = await api.get('/v1/instansi', { params: query });
    const items = Array.isArray(res.data?.data) ? (res.data.data as AgencyItem[]) : [];
    return {
      items,
      meta: (res.data?.meta as PaginationEnvelopeMeta | undefined) ?? defaultMeta(items.length),
    };
  },

  async createAgency(payload: {
    kode_kantor: string;
    nama_kantor: string;
    domain_sistem?: string | null;
    alamat_kantor?: string | null;
    status_aktif?: boolean;
    regency_id?: number | null;
    district_id?: number | null;
    village_id?: number | null;
    regency_code?: string;
    district_code?: string;
    village_code?: string;
  }): Promise<AgencyItem> {
    const res = await api.post('/v1/instansi', payload);
    return unwrapApiData<AgencyItem>(res.data);
  },

  async updateAgency(id: number, payload: Record<string, unknown>): Promise<AgencyItem> {
    const res = await api.put(`/v1/instansi/${id}`, payload);
    return unwrapApiData<AgencyItem>(res.data);
  },

  async deleteAgency(id: number): Promise<void> {
    await api.delete(`/v1/instansi/${id}`);
  },

  async listMembers(params: {
    page?: number;
    per_page?: number;
    id_kantor?: number | '';
    status_keanggotaan?: 'aktif' | 'nonaktif' | '';
    search?: string;
  }): Promise<{ items: AgencyMemberItem[]; meta: PaginationEnvelopeMeta }> {
    const res = await api.get('/v1/anggota-instansi', {
      params: {
        page: params.page ?? 1,
        per_page: params.per_page ?? 10,
        id_kantor: params.id_kantor || undefined,
        status_keanggotaan: params.status_keanggotaan || undefined,
        search: params.search?.trim() || undefined,
      },
    });
    const items = Array.isArray(res.data?.data) ? (res.data.data as AgencyMemberItem[]) : [];
    return {
      items,
      meta: (res.data?.meta as PaginationEnvelopeMeta | undefined) ?? defaultMeta(items.length),
    };
  },

  async createMember(payload: {
    id_kantor: number;
    id_user: number;
    jabatan: string;
    status_keanggotaan?: 'aktif' | 'nonaktif';
    is_primary?: boolean;
    started_at?: string | null;
  }): Promise<AgencyMemberItem> {
    const res = await api.post('/v1/anggota-instansi', payload);
    return unwrapApiData<AgencyMemberItem>(res.data);
  },

  async updateMember(id: number, payload: Record<string, unknown>): Promise<AgencyMemberItem> {
    const res = await api.put(`/v1/anggota-instansi/${id}`, payload);
    return unwrapApiData<AgencyMemberItem>(res.data);
  },

  async deactivateMember(id: number): Promise<AgencyMemberItem> {
    const res = await api.patch(`/v1/anggota-instansi/${id}/deactivate`);
    return unwrapApiData<AgencyMemberItem>(res.data);
  },

  async deleteMember(id: number): Promise<void> {
    await api.delete(`/v1/anggota-instansi/${id}`);
  },

  async listUsersForAdmin(): Promise<UserOption[]> {
    const res = await api.get('/v1/users', { params: { per_page: 100 } });
    return Array.isArray(res.data?.data) ? (res.data.data as UserOption[]) : [];
  },
};
