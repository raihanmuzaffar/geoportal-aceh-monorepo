import api from '../api/axios';
import type { PendudukItem, CreatePendudukInput } from './types';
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

const POPULATION_ENDPOINT = '/kependudukan/populations';
const ML_PREDICTION_ENDPOINT = '/v1/ml/predictions';

function calculatePopulation(input: {
  jumlah_penduduk?: number;
  total_penduduk?: number;
  laki_laki?: number | null;
  perempuan?: number | null;
  luas_km2: number;
}) {
  const explicitTotal = input.jumlah_penduduk ?? input.total_penduduk;
  const total =
    explicitTotal !== undefined && explicitTotal !== null
      ? Number(explicitTotal)
      : Number(input.laki_laki ?? 0) + Number(input.perempuan ?? 0);
  const luas = Number(input.luas_km2);

  if (!Number.isFinite(total) || total < 0) {
    throw new Error('Jumlah penduduk tidak valid.');
  }

  if (!Number.isFinite(luas) || luas <= 0) {
    throw new Error('Luas wilayah harus lebih besar dari 0.');
  }

  return {
    jumlah_penduduk: Math.round(total),
    total_penduduk: Math.round(total),
    kepadatan: Math.round(total / luas),
  };
}

function normalizePopulationItem(item: PendudukItem | Record<string, unknown>): PendudukItem {
  const raw = item as Record<string, unknown>;
  const year = Number(raw.tahun);
  if (raw.tahun == null || raw.tahun === '' || !Number.isInteger(year)) {
    throw new Error('Tahun data kependudukan dari API tidak valid.');
  }

  const total = toFiniteNumber(raw.jumlah_penduduk ?? raw.total_penduduk, 0);
  const lakiLaki = raw.laki_laki == null ? null : toFiniteNumber(raw.laki_laki, 0);
  const perempuan = raw.perempuan == null ? null : toFiniteNumber(raw.perempuan, 0);
  const luas = toFiniteNumber(raw.luas_km2, 0);
  const defaultDensity = luas > 0 ? Math.round(total / luas) : 0;
  const bbox = extractBboxCoordinates(raw.area);

  return {
    id: toFiniteNumber(raw.id, 0),
    wilayah: String(raw.wilayah ?? 'Aceh'),
    kecamatan: String(raw.kecamatan ?? 'Tidak diketahui'),
    total_penduduk: total,
    laki_laki: lakiLaki,
    perempuan: perempuan,
    luas_km2: luas,
    kepadatan: toFiniteNumber(raw.kepadatan, defaultDensity),
    tahun: year,
    min_lng: bbox?.min_lng ?? (raw.min_lng != null ? toFiniteNumber(raw.min_lng, 0) : null),
    min_lat: bbox?.min_lat ?? (raw.min_lat != null ? toFiniteNumber(raw.min_lat, 0) : null),
    max_lng: bbox?.max_lng ?? (raw.max_lng != null ? toFiniteNumber(raw.max_lng, 0) : null),
    max_lat: bbox?.max_lat ?? (raw.max_lat != null ? toFiniteNumber(raw.max_lat, 0) : null),
    regency_id: raw.regency_id != null ? toFiniteNumber(raw.regency_id, 0) : null,
    district_id: raw.district_id != null ? toFiniteNumber(raw.district_id, 0) : null,
    village_id: raw.village_id != null ? toFiniteNumber(raw.village_id, 0) : null,
    region: (raw.region as RegionMetadataPayload | null | undefined) ?? null,
  };
}

export const kependudukanService = {
  async getAll(regionFilter?: RegionFilterSelection): Promise<PendudukItem[]> {

    const filterParams = buildRegionQueryParams(regionFilter);
    const items = await fetchAllPaginated<Record<string, unknown>>(async (page) => {
      const response = await api.get(POPULATION_ENDPOINT, { params: { page, ...filterParams } });
      return response.data;
    });

    return items.map((item) => normalizePopulationItem(item));
  },

  async getById(id: number): Promise<PendudukItem | null> {

    const response = await api.get(`${POPULATION_ENDPOINT}/${id}`);
    const item = unwrapApiData<PendudukItem | null>(response.data);
    if (!item) return null;
    return normalizePopulationItem(item);
  },

  async create(input: CreatePendudukInput): Promise<PendudukItem> {
    const calculated = calculatePopulation(input);
    const area = buildGeoJsonMultiPolygonFromBbox(
      input.min_lng,
      input.min_lat,
      input.max_lng,
      input.max_lat
    );


    const payload: Record<string, unknown> = {
      wilayah: input.wilayah,
      kecamatan: input.kecamatan,
      jumlah_penduduk: calculated.jumlah_penduduk,
      laki_laki: input.laki_laki,
      perempuan: input.perempuan,
      luas_km2: input.luas_km2,
      kepadatan: calculated.kepadatan,
      tahun: input.tahun,
      area,
    };
    if (input.regency_id != null) payload.regency_id = input.regency_id;
    if (input.district_id != null) payload.district_id = input.district_id;
    if (input.village_id != null) payload.village_id = input.village_id;
    if (input.regency_code) payload.regency_code = input.regency_code;
    if (input.district_code) payload.district_code = input.district_code;
    if (input.village_code) payload.village_code = input.village_code;

    const response = await api.post(POPULATION_ENDPOINT, payload);
    const created = unwrapApiData<PendudukItem | Record<string, unknown>>(response.data);

    if (!created || !('id' in created) || created.id == null) {
      throw new Error('API tidak mengembalikan data kependudukan yang valid.');
    }

    clearGisCache();
    return normalizePopulationItem(created);
  },

  async update(
    id: number,
    input: Partial<CreatePendudukInput>
  ): Promise<PendudukItem> {

    const payload: Record<string, unknown> = {};
    if (input.wilayah !== undefined) payload.wilayah = input.wilayah;
    if (input.kecamatan !== undefined) payload.kecamatan = input.kecamatan;
    if (input.laki_laki !== undefined) payload.laki_laki = input.laki_laki;
    if (input.perempuan !== undefined) payload.perempuan = input.perempuan;
    if (input.luas_km2 !== undefined) payload.luas_km2 = input.luas_km2;
    if (input.tahun !== undefined) payload.tahun = input.tahun;
    if (input.regency_id !== undefined) payload.regency_id = input.regency_id;
    if (input.district_id !== undefined) payload.district_id = input.district_id;
    if (input.village_id !== undefined) payload.village_id = input.village_id;
    if (input.regency_code !== undefined) payload.regency_code = input.regency_code;
    if (input.district_code !== undefined) payload.district_code = input.district_code;
    if (input.village_code !== undefined) payload.village_code = input.village_code;

    const totalVal =
      input.jumlah_penduduk ??
      input.total_penduduk ??
      (input.laki_laki !== undefined || input.perempuan !== undefined
        ? Number(input.laki_laki ?? 0) + Number(input.perempuan ?? 0)
        : undefined);
    if (totalVal !== undefined) {
      const roundedTotal = Math.max(0, Math.round(totalVal));
      payload.jumlah_penduduk = roundedTotal;
      if (input.luas_km2 !== undefined && input.luas_km2 > 0) {
        payload.kepadatan = Math.round(roundedTotal / input.luas_km2);
      }
    }

    if (
      input.min_lng !== undefined &&
      input.min_lat !== undefined &&
      input.max_lng !== undefined &&
      input.max_lat !== undefined
    ) {
      payload.area = buildGeoJsonMultiPolygonFromBbox(
        input.min_lng,
        input.min_lat,
        input.max_lng,
        input.max_lat
      );
    }

    const response = await api.put(`${POPULATION_ENDPOINT}/${id}`, payload);
    const updated = unwrapApiData<PendudukItem | Record<string, unknown>>(response.data);

    if (!updated || !('id' in updated) || updated.id == null) {
      throw new Error('API tidak mengembalikan data kependudukan yang valid.');
    }

    clearGisCache();
    return normalizePopulationItem(updated);
  },

  async delete(id: number): Promise<boolean> {

    await api.delete(`${POPULATION_ENDPOINT}/${id}`);
    clearGisCache();
    return true;
  },

  async predict<TResponse = unknown>(
    input: Record<string, unknown>
  ): Promise<TResponse> {

    const datasetVersionId = Number(input.dataset_version_id);
    if (!Number.isInteger(datasetVersionId) || datasetVersionId <= 0) {
      throw new Error('Dataset version wajib ditetapkan untuk prediksi kependudukan.');
    }

    const period =
      typeof input.period === 'string'
        ? input.period.trim()
        : typeof input.period === 'number' && Number.isFinite(input.period)
          ? String(input.period)
          : '';
    if (!period) {
      throw new Error('Periode prediksi kependudukan wajib ditetapkan.');
    }

    const row = input.row;
    if (!row || typeof row !== 'object') {
      throw new Error('Payload wilayah kependudukan wajib disertakan.');
    }

    const response = await api.post(ML_PREDICTION_ENDPOINT, {
      dataset_version_id: datasetVersionId,
      period,
      rows: [row],
    });
    return unwrapApiData<TResponse>(response.data);
  },
};
