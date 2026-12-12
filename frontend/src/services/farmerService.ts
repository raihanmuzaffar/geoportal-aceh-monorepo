import api from '../api/axios';
import {
  buildRegionQueryParams,
  type RegionFilterSelection,
  type RegionMetadataPayload,
} from './regionService';
import type { PaginationEnvelopeMeta } from './agencyService';
import { unwrapApiData } from './serviceHelpers';

export interface FarmerItem {
  id: number;
  kode_petani: string;
  nama_petani: string;
  kelompok_tani: string | null;
  status: 'aktif' | 'nonaktif';
  catatan_terbatas: string | null;
  lands_count: number;
  total_luas_lahan_ha: number;
  is_region_mapped: boolean;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  region?: RegionMetadataPayload | null;
  agricultural_lands?: Array<{
    id: number;
    commodity: string;
    area_size: number;
  }>;
}

export interface FarmerSummaryPayload {
  total_petani: number;
  aktif_count: number;
  nonaktif_count: number;
  unmapped_region_count: number;
  linked_lands_count: number;
  total_luas_lahan_ha: number;
  by_kelompok_tani: Array<{
    kelompok_tani: string;
    farmers_count: number;
  }>;
}

export const farmerService = {
  async getSummary(region?: RegionFilterSelection): Promise<FarmerSummaryPayload> {
    const params = buildRegionQueryParams(region);
    const res = await api.get('/pertanian/petani/summary', { params });
    return unwrapApiData<FarmerSummaryPayload>(res.data);
  },

  async list(params: {
    page?: number;
    per_page?: number;
    search?: string;
    status?: 'aktif' | 'nonaktif' | '';
    region?: RegionFilterSelection;
  }): Promise<{ items: FarmerItem[]; meta: PaginationEnvelopeMeta }> {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      search: params.search?.trim() || undefined,
      status: params.status || undefined,
    });
    const res = await api.get('/pertanian/petani', { params: query });
    const items = Array.isArray(res.data?.data) ? (res.data.data as FarmerItem[]) : [];
    return {
      items,
      meta: (res.data?.meta as PaginationEnvelopeMeta | undefined) ?? {
        current_page: 1,
        per_page: 10,
        total: items.length,
        last_page: 1,
      },
    };
  },

  async getById(id: number): Promise<FarmerItem> {
    const res = await api.get(`/pertanian/petani/${id}`);
    return unwrapApiData<FarmerItem>(res.data);
  },

  async create(payload: Record<string, unknown>): Promise<FarmerItem> {
    const res = await api.post('/pertanian/petani', payload);
    return unwrapApiData<FarmerItem>(res.data);
  },

  async update(id: number, payload: Record<string, unknown>): Promise<FarmerItem> {
    const res = await api.put(`/pertanian/petani/${id}`, payload);
    return unwrapApiData<FarmerItem>(res.data);
  },

  async remove(id: number): Promise<void> {
    await api.delete(`/pertanian/petani/${id}`);
  },

  async downloadAnonymizedCsv(region?: RegionFilterSelection): Promise<Blob> {
    const params = buildRegionQueryParams(region);
    const res = await api.post('/pertanian/petani/export', params, {
      responseType: 'blob',
    });
    return res.data as Blob;
  },
};
