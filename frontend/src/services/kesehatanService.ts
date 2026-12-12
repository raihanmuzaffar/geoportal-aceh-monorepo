import api from '../api/axios';
import type { FaskesItem, CreateFaskesInput, FaskesApiType } from './types';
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
  checkApiStatus,
  classifyApiError,
} from './serviceHelpers';

const FACILITIES_ENDPOINT = '/kesehatan/facilities';
const HEALTH_SERVICES_ENDPOINT = '/kesehatan/services';

export interface HealthServiceItem {
  id: number;
  health_facility_id: number;
  kode_layanan: string | null;
  jenis_layanan: string;
  keterangan: string | null;
  status_aktif: boolean;
  health_facility: {
    id: number;
    name: string;
    type: string;
    status_aktif: boolean;
    region?: RegionMetadataPayload | null;
  } | null;
}

function normalizeFacilityType(rawType: unknown): FaskesApiType {
  const s = String(rawType ?? 'RS');
  if (s === 'Puskesmas') return 'Puskesmas';
  if (s === 'Klinik' || s === 'Klinik Pratama') return 'Klinik';
  return 'RS';
}

function normalizeFaskesItem(raw: unknown, index = 0): FaskesItem {
  const item = (typeof raw === 'object' && raw !== null ? raw : {}) as Record<string, unknown>;
  const coords = extractPointCoordinates(item.location);

  return {
    id: toFiniteNumber(item.id, index + 1),
    nama_faskes: String(item.name ?? item.nama_faskes ?? 'Fasilitas Kesehatan'),
    jenis: normalizeFacilityType(item.type ?? item.jenis),
    alamat: String(item.address ?? item.alamat ?? ''),
    status_aktif: item.status_aktif !== undefined ? Boolean(item.status_aktif) : true,
    services_count: item.services_count != null ? toFiniteNumber(item.services_count, 0) : null,
    longitude: coords?.longitude ?? (item.longitude != null ? toFiniteNumber(item.longitude, 0) : null),
    latitude: coords?.latitude ?? (item.latitude != null ? toFiniteNumber(item.latitude, 0) : null),
    regency_id: item.regency_id != null ? toFiniteNumber(item.regency_id, 0) : null,
    district_id: item.district_id != null ? toFiniteNumber(item.district_id, 0) : null,
    village_id: item.village_id != null ? toFiniteNumber(item.village_id, 0) : null,
    region: (item.region as RegionMetadataPayload | null | undefined) ?? null,
  };
}

export const kesehatanService = {
  async getAll(regionFilter?: RegionFilterSelection): Promise<{ items: FaskesItem[]; schemaNotReady: boolean }> {

    const filterParams = buildRegionQueryParams(regionFilter);
    try {
      const items = await fetchAllPaginated<Record<string, unknown>>(async (page) => {
        const response = await api.get(FACILITIES_ENDPOINT, { params: { page, ...filterParams } });
        return response.data;
      });

      return { items: items.map((item, idx) => normalizeFaskesItem(item, idx)), schemaNotReady: false };
    } catch (caught) {
      if (classifyApiError(caught).kind === 'schema') {
        return { items: [], schemaNotReady: true };
      }
      throw caught;
    }
  },

  async getById(id: number): Promise<FaskesItem | null> {

    const response = await api.get(`${FACILITIES_ENDPOINT}/${id}`);
    const item = unwrapApiData<unknown>(response.data);
    if (!item) return null;
    return normalizeFaskesItem(item);
  },

  async create(input: CreateFaskesInput): Promise<FaskesItem> {
    const location = buildGeoJsonPoint(input.longitude, input.latitude);


    const apiPayload: Record<string, unknown> = {
      name: input.nama_faskes.trim(),
      type: normalizeFacilityType(input.jenis),
      address: input.alamat.trim(),
      location,
    };
    if (input.status_aktif !== undefined) apiPayload.status_aktif = input.status_aktif;
    if (input.regency_id != null) apiPayload.regency_id = input.regency_id;
    if (input.district_id != null) apiPayload.district_id = input.district_id;
    if (input.village_id != null) apiPayload.village_id = input.village_id;
    if (input.regency_code) apiPayload.regency_code = input.regency_code;
    if (input.district_code) apiPayload.district_code = input.district_code;
    if (input.village_code) apiPayload.village_code = input.village_code;

    const response = await api.post(FACILITIES_ENDPOINT, apiPayload);
    const created = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!created || created.id == null) {
      throw new Error('API tidak mengembalikan data fasilitas kesehatan yang valid.');
    }

    clearGisCache();
    return normalizeFaskesItem(created);
  },

  async update(id: number, input: Partial<CreateFaskesInput>): Promise<FaskesItem> {

    const apiPayload: Record<string, unknown> = {};
    if (input.nama_faskes !== undefined) apiPayload.name = input.nama_faskes.trim();
    if (input.jenis !== undefined) apiPayload.type = normalizeFacilityType(input.jenis);
    if (input.alamat !== undefined) apiPayload.address = input.alamat.trim();
    if (input.status_aktif !== undefined) apiPayload.status_aktif = input.status_aktif;
    if (input.longitude !== undefined && input.latitude !== undefined) {
      apiPayload.location = buildGeoJsonPoint(input.longitude, input.latitude);
    }
    if (input.regency_id !== undefined) apiPayload.regency_id = input.regency_id;
    if (input.district_id !== undefined) apiPayload.district_id = input.district_id;
    if (input.village_id !== undefined) apiPayload.village_id = input.village_id;
    if (input.regency_code !== undefined) apiPayload.regency_code = input.regency_code;
    if (input.district_code !== undefined) apiPayload.district_code = input.district_code;
    if (input.village_code !== undefined) apiPayload.village_code = input.village_code;

    const response = await api.put(`${FACILITIES_ENDPOINT}/${id}`, apiPayload);
    const updated = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!updated || updated.id == null) {
      throw new Error('API tidak mengembalikan data fasilitas kesehatan yang valid.');
    }

    clearGisCache();
    return normalizeFaskesItem(updated);
  },

  async delete(id: number): Promise<boolean> {

    await api.delete(`${FACILITIES_ENDPOINT}/${id}`);
    clearGisCache();
    return true;
  },

  async listHealthServices(params?: {
    page?: number;
    per_page?: number;
    health_facility_id?: number | '';
    status_aktif?: boolean | '';
    search?: string;
    region?: RegionFilterSelection;
  }): Promise<{
    items: HealthServiceItem[];
    meta: { current_page: number; per_page: number; total: number; last_page: number };
    schemaNotReady: boolean;
  }> {

    const query = buildRegionQueryParams(params?.region, {
      page: params?.page ?? 1,
      per_page: params?.per_page ?? 10,
      health_facility_id: params?.health_facility_id || undefined,
      search: params?.search?.trim() || undefined,
      status_aktif:
        params?.status_aktif === '' || params?.status_aktif === undefined
          ? undefined
          : params.status_aktif
            ? 1
            : 0,
    });

    try {
      const res = await api.get(HEALTH_SERVICES_ENDPOINT, { params: query });
      const statusCheck = checkApiStatus(res.data);

      if (statusCheck.isSchemaNotReady) {
        return {
          items: [],
          meta: { current_page: 1, per_page: 10, total: 0, last_page: 1 },
          schemaNotReady: true,
        };
      }

      const items = Array.isArray(res.data?.data) ? (res.data.data as HealthServiceItem[]) : [];
      return {
        items,
        meta: res.data?.meta ?? { current_page: 1, per_page: 10, total: items.length, last_page: 1 },
        schemaNotReady: false,
      };
    } catch (caught: unknown) {
      const classified = classifyApiError(caught);
      if (classified.kind === 'schema') {
        return {
          items: [],
          meta: { current_page: 1, per_page: 10, total: 0, last_page: 1 },
          schemaNotReady: true,
        };
      }
      if (classified.kind === 'forbidden') {
        throw new Error(
          'AKSES DITOLAK: Tidak memiliki izin untuk melihat layanan kesehatan. Hubungi administrator.',
          { cause: caught },
        );
      }
      throw caught;
    }
  },

  async createHealthService(payload: {
    health_facility_id: number;
    kode_layanan?: string | null;
    jenis_layanan: string;
    keterangan?: string | null;
    status_aktif?: boolean;
  }): Promise<HealthServiceItem> {
    const res = await api.post(HEALTH_SERVICES_ENDPOINT, payload);
    return unwrapApiData<HealthServiceItem>(res.data);
  },

  async updateHealthService(
    id: number,
    payload: Record<string, unknown>,
  ): Promise<HealthServiceItem> {
    const res = await api.put(`${HEALTH_SERVICES_ENDPOINT}/${id}`, payload);
    return unwrapApiData<HealthServiceItem>(res.data);
  },

  async deleteHealthService(id: number): Promise<void> {
    await api.delete(`${HEALTH_SERVICES_ENDPOINT}/${id}`);
  },
};
