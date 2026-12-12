import api from '../api/axios';
import type { SekolahItem, CreateSekolahInput, SekolahLevel } from './types';
import {
  buildRegionQueryParams,
  type RegionFilterSelection,
  type RegionMetadataPayload,
} from './regionService';
import { clearGisCache } from './gisService';
import {
  buildGeoJsonPoint,
  extractPointCoordinates,
  fetchAllPaginated,
  toFiniteNumber,
  unwrapApiData,
  classifyApiError,
} from './serviceHelpers';

const SCHOOLS_ENDPOINT = '/pendidikan/schools';
const EDUCATION_LEVELS_ENDPOINT = '/pendidikan/jenjang';

export interface EducationLevelItem {
  id: number;
  kode_jenjang: string;
  nama_jenjang: string;
  keterangan: string | null;
  status_aktif: boolean;
  urutan: number;
  schools_count?: number;
}

function normalizeSchoolLevel(rawLevel: unknown): SekolahLevel {
  const s = String(rawLevel ?? 'SMA');
  if (s === 'SD' || s === 'SD/MI') return 'SD';
  if (s === 'SMP' || s === 'SMP/MTs') return 'SMP';
  if (s === 'SMK') return 'SMK';
  return 'SMA';
}

function normalizeSekolahItem(raw: unknown, index = 0): SekolahItem {
  const item = (typeof raw === 'object' && raw !== null ? raw : {}) as Record<string, unknown>;
  const rawStatus = String(item.status ?? 'Negeri');
  const status: SekolahItem['status'] = rawStatus === 'Swasta' ? 'Swasta' : 'Negeri';
  const coords = extractPointCoordinates(item.location);

  return {
    id: toFiniteNumber(item.id, index + 1),
    nama_sekolah: String(item.name ?? item.nama_sekolah ?? 'Satuan Pendidikan'),
    jenjang: normalizeSchoolLevel(item.level ?? item.jenjang),
    jenjang_id: item.jenjang_id != null ? toFiniteNumber(item.jenjang_id, 0) : null,
    jenjang_detail: (item.jenjang as SekolahItem['jenjang_detail']) ?? null,
    status,
    longitude: coords?.longitude ?? (item.longitude != null ? toFiniteNumber(item.longitude, 0) : null),
    latitude: coords?.latitude ?? (item.latitude != null ? toFiniteNumber(item.latitude, 0) : null),
    regency_id: item.regency_id != null ? toFiniteNumber(item.regency_id, 0) : null,
    district_id: item.district_id != null ? toFiniteNumber(item.district_id, 0) : null,
    village_id: item.village_id != null ? toFiniteNumber(item.village_id, 0) : null,
    region: (item.region as RegionMetadataPayload | null | undefined) ?? null,
  };
}

export const pendidikanService = {
  async getAll(regionFilter?: RegionFilterSelection): Promise<{ items: SekolahItem[]; schemaNotReady: boolean }> {

    const filterParams = buildRegionQueryParams(regionFilter);
    try {
      const items = await fetchAllPaginated<Record<string, unknown>>(async (page) => {
        const response = await api.get(SCHOOLS_ENDPOINT, { params: { page, ...filterParams } });
        return response.data;
      });

      return { items: items.map((item, idx) => normalizeSekolahItem(item, idx)), schemaNotReady: false };
    } catch (caught) {
      if (classifyApiError(caught).kind === 'schema') {
        return { items: [], schemaNotReady: true };
      }
      throw caught;
    }
  },

  async getById(id: number): Promise<SekolahItem | null> {

    const response = await api.get(`${SCHOOLS_ENDPOINT}/${id}`);
    const item = unwrapApiData<unknown>(response.data);
    if (!item) return null;
    return normalizeSekolahItem(item);
  },

  async create(input: CreateSekolahInput): Promise<SekolahItem> {
    const location = buildGeoJsonPoint(input.longitude, input.latitude);


    const apiPayload: Record<string, unknown> = {
      name: input.nama_sekolah.trim(),
      level: normalizeSchoolLevel(input.jenjang),
      status: input.status,
      location,
    };
    if (input.jenjang_id != null) apiPayload.jenjang_id = input.jenjang_id;
    if (input.regency_id != null) apiPayload.regency_id = input.regency_id;
    if (input.district_id != null) apiPayload.district_id = input.district_id;
    if (input.village_id != null) apiPayload.village_id = input.village_id;
    if (input.regency_code) apiPayload.regency_code = input.regency_code;
    if (input.district_code) apiPayload.district_code = input.district_code;
    if (input.village_code) apiPayload.village_code = input.village_code;

    const response = await api.post(SCHOOLS_ENDPOINT, apiPayload);
    const created = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!created || created.id == null) {
      throw new Error('API tidak mengembalikan data sekolah yang valid.');
    }

    clearGisCache();
    return normalizeSekolahItem(created);
  },

  async update(id: number, input: Partial<CreateSekolahInput>): Promise<SekolahItem> {

    const apiPayload: Record<string, unknown> = {};
    if (input.nama_sekolah !== undefined) apiPayload.name = input.nama_sekolah.trim();
    if (input.jenjang !== undefined) apiPayload.level = normalizeSchoolLevel(input.jenjang);
    if (input.jenjang_id !== undefined) apiPayload.jenjang_id = input.jenjang_id;
    if (input.status !== undefined) apiPayload.status = input.status;
    if (input.longitude !== undefined && input.latitude !== undefined) {
      apiPayload.location = buildGeoJsonPoint(input.longitude, input.latitude);
    }
    if (input.regency_id !== undefined) apiPayload.regency_id = input.regency_id;
    if (input.district_id !== undefined) apiPayload.district_id = input.district_id;
    if (input.village_id !== undefined) apiPayload.village_id = input.village_id;
    if (input.regency_code !== undefined) apiPayload.regency_code = input.regency_code;
    if (input.district_code !== undefined) apiPayload.district_code = input.district_code;
    if (input.village_code !== undefined) apiPayload.village_code = input.village_code;

    const response = await api.put(`${SCHOOLS_ENDPOINT}/${id}`, apiPayload);
    const updated = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!updated || updated.id == null) {
      throw new Error('API tidak mengembalikan data sekolah yang valid.');
    }

    clearGisCache();
    return normalizeSekolahItem(updated);
  },

  async delete(id: number): Promise<boolean> {

    await api.delete(`${SCHOOLS_ENDPOINT}/${id}`);
    clearGisCache();
    return true;
  },

  async listEducationLevels(params?: {
    page?: number;
    per_page?: number;
    search?: string;
    status_aktif?: boolean | '';
  }): Promise<{
    items: EducationLevelItem[];
    meta: { current_page: number; per_page: number; total: number; last_page: number };
    schemaNotReady: boolean;
  }> {

    let res;
    try {
      res = await api.get(EDUCATION_LEVELS_ENDPOINT, {
        params: {
          page: params?.page ?? 1,
          per_page: params?.per_page ?? 10,
          search: params?.search?.trim() || undefined,
          status_aktif:
            params?.status_aktif === '' || params?.status_aktif === undefined
              ? undefined
              : params.status_aktif
                ? 1
                : 0,
        },
      });
    } catch (caught) {
      if (classifyApiError(caught).kind === 'schema') {
        return {
          items: [],
          meta: { current_page: 1, per_page: 10, total: 0, last_page: 1 },
          schemaNotReady: true,
        };
      }
      throw caught;
    }
    if (res.status === 403) {
      throw new Error('AKSES DITOLAK: Tidak memiliki izin untuk melihat master jenjang pendidikan. Hubungi administrator.');
    }
    const items = Array.isArray(res.data?.data) ? (res.data.data as EducationLevelItem[]) : [];
    return {
      items,
      meta: res.data?.meta ?? { current_page: 1, per_page: 10, total: items.length, last_page: 1 },
      schemaNotReady: false,
    };
  },

  async createEducationLevel(payload: {
    kode_jenjang: string;
    nama_jenjang: string;
    keterangan?: string | null;
    status_aktif?: boolean;
    urutan?: number;
  }): Promise<EducationLevelItem> {
    const res = await api.post(EDUCATION_LEVELS_ENDPOINT, payload);
    return unwrapApiData<EducationLevelItem>(res.data);
  },

  async updateEducationLevel(
    id: number,
    payload: Record<string, unknown>,
  ): Promise<EducationLevelItem> {
    const res = await api.put(`${EDUCATION_LEVELS_ENDPOINT}/${id}`, payload);
    return unwrapApiData<EducationLevelItem>(res.data);
  },

  async deleteEducationLevel(id: number): Promise<void> {
    await api.delete(`${EDUCATION_LEVELS_ENDPOINT}/${id}`);
  },
};
