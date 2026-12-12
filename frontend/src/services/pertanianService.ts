import api from '../api/axios';
import type { PertanianItem, CreatePertanianInput, UpdatePertanianInput } from './types';
import {
  buildRegionQueryParams,
  type RegionFilterSelection,
  type RegionMetadataPayload,
} from './regionService';
import { clearGisCache } from './gisService';
import {
  buildGeoJsonMultiPolygonFromBbox,
  extractBboxCoordinates,
  fetchAllPaginated,
  toFiniteNumber,
  unwrapApiData,
} from './serviceHelpers';

const LANDS_ENDPOINT = '/pertanian/lands';

function normalizePertanianItem(raw: unknown, index = 0): PertanianItem {
  const item = (typeof raw === 'object' && raw !== null ? raw : {}) as Record<string, unknown>;
  const bbox = extractBboxCoordinates(item.location);

  return {
    id: toFiniteNumber(item.id, index + 1),
    komoditas: String(item.commodity ?? item.komoditas ?? 'Komoditas'),
    luas_ha: toFiniteNumber(item.area_size ?? item.luas_ha, 0),
    min_lng: bbox?.min_lng ?? (item.min_lng != null ? toFiniteNumber(item.min_lng, 0) : null),
    min_lat: bbox?.min_lat ?? (item.min_lat != null ? toFiniteNumber(item.min_lat, 0) : null),
    max_lng: bbox?.max_lng ?? (item.max_lng != null ? toFiniteNumber(item.max_lng, 0) : null),
    max_lat: bbox?.max_lat ?? (item.max_lat != null ? toFiniteNumber(item.max_lat, 0) : null),
    regency_id: item.regency_id != null ? toFiniteNumber(item.regency_id, 0) : null,
    district_id: item.district_id != null ? toFiniteNumber(item.district_id, 0) : null,
    village_id: item.village_id != null ? toFiniteNumber(item.village_id, 0) : null,
    region: (item.region as RegionMetadataPayload | null | undefined) ?? null,
  };
}

export const pertanianService = {
  async getAll(regionFilter?: RegionFilterSelection): Promise<PertanianItem[]> {

    const filterParams = buildRegionQueryParams(regionFilter);
    const items = await fetchAllPaginated<Record<string, unknown>>(async (page) => {
      const response = await api.get(LANDS_ENDPOINT, { params: { page, ...filterParams } });
      return response.data;
    });

    return items.map((item, idx) => normalizePertanianItem(item, idx));
  },

  async getById(id: number): Promise<PertanianItem | null> {

    const response = await api.get(`${LANDS_ENDPOINT}/${id}`);
    const item = unwrapApiData<unknown>(response.data);
    if (!item) return null;
    return normalizePertanianItem(item);
  },

  async create(input: CreatePertanianInput): Promise<PertanianItem> {
    const ownerName = input.owner_name.trim();
    if (!ownerName) {
      throw new Error('Nama pengelola atau pemilik lahan wajib diisi.');
    }
    const luas = Number(input.luas_ha);
    if (!Number.isFinite(luas) || luas <= 0) {
      throw new Error('Luas lahan harus lebih besar dari 0 Ha.');
    }
    const location = buildGeoJsonMultiPolygonFromBbox(
      input.min_lng,
      input.min_lat,
      input.max_lng,
      input.max_lat
    );


    const apiPayload: Record<string, unknown> = {
      owner_name: ownerName,
      commodity: input.komoditas.trim(),
      area_size: luas,
      location,
    };
    if (input.regency_id != null) apiPayload.regency_id = input.regency_id;
    if (input.district_id != null) apiPayload.district_id = input.district_id;
    if (input.village_id != null) apiPayload.village_id = input.village_id;
    if (input.regency_code) apiPayload.regency_code = input.regency_code;
    if (input.district_code) apiPayload.district_code = input.district_code;
    if (input.village_code) apiPayload.village_code = input.village_code;

    const response = await api.post(LANDS_ENDPOINT, apiPayload);
    const created = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!created || created.id == null) {
      throw new Error('API tidak mengembalikan data lahan pertanian yang valid.');
    }

    clearGisCache();
    return normalizePertanianItem(created);
  },

  async update(id: number, input: UpdatePertanianInput): Promise<PertanianItem> {

    const apiPayload: Record<string, unknown> = {};
    if (input.owner_name !== undefined && input.owner_name.trim() !== '') {
      apiPayload.owner_name = input.owner_name.trim();
    }
    if (input.komoditas !== undefined) apiPayload.commodity = input.komoditas.trim();
    if (input.luas_ha !== undefined) {
      if (!Number.isFinite(input.luas_ha) || input.luas_ha <= 0) {
        throw new Error('Luas lahan harus lebih besar dari 0 Ha.');
      }
      apiPayload.area_size = input.luas_ha;
    }
    if (
      input.min_lng !== undefined &&
      input.min_lat !== undefined &&
      input.max_lng !== undefined &&
      input.max_lat !== undefined
    ) {
      apiPayload.location = buildGeoJsonMultiPolygonFromBbox(
        input.min_lng,
        input.min_lat,
        input.max_lng,
        input.max_lat
      );
    }
    if (input.regency_id !== undefined) apiPayload.regency_id = input.regency_id;
    if (input.district_id !== undefined) apiPayload.district_id = input.district_id;
    if (input.village_id !== undefined) apiPayload.village_id = input.village_id;
    if (input.regency_code !== undefined) apiPayload.regency_code = input.regency_code;
    if (input.district_code !== undefined) apiPayload.district_code = input.district_code;
    if (input.village_code !== undefined) apiPayload.village_code = input.village_code;

    const response = await api.put(`${LANDS_ENDPOINT}/${id}`, apiPayload);
    const updated = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!updated || updated.id == null) {
      throw new Error('API tidak mengembalikan data lahan pertanian yang valid.');
    }

    clearGisCache();
    return normalizePertanianItem(updated);
  },

  async delete(id: number): Promise<boolean> {

    await api.delete(`${LANDS_ENDPOINT}/${id}`);
    clearGisCache();
    return true;
  },
};
