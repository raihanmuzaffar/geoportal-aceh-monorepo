import api from '../api/axios';
import type {
  BencanaItem,
  CreateBencanaInput,
  ImpactLevel,
  IncidentVerificationStatus,
} from './types';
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
} from './serviceHelpers';

const INCIDENTS_ENDPOINT = '/kebencanaan/incidents';

function normalizeImpactLevel(raw: unknown): ImpactLevel {
  const s = String(raw ?? 'Sedang');
  if (s === 'Kritis' || s === 'Tinggi' || s === 'Sedang' || s === 'Rendah') {
    return s;
  }
  return 'Sedang';
}

function normalizeVerificationStatus(raw: unknown): IncidentVerificationStatus {
  const s = String(raw ?? 'pending');
  if (s === 'verified' || s === 'rejected' || s === 'pending') {
    return s;
  }
  return 'pending';
}

function normalizeBencanaItem(raw: unknown, index = 0): BencanaItem {
  const item = (typeof raw === 'object' && raw !== null ? raw : {}) as Record<string, unknown>;
  const coords = extractPointCoordinates(item.location);
  const rawDate = String(item.occurred_at ?? item.tanggal_kejadian ?? '');
  const tanggal = /^\d{4}-\d{2}-\d{2}/.test(rawDate)
    ? rawDate.slice(0, 10)
    : new Date().toISOString().slice(0, 10);

  return {
    id: toFiniteNumber(item.id, index + 1),
    jenis_bencana: String(item.disaster_type ?? item.jenis_bencana ?? 'Banjir Luapan'),
    wilayah: String(item.regency ?? item.wilayah ?? 'Aceh'),
    kecamatan: String(item.district ?? item.kecamatan ?? ''),
    lokasi_detail: String(item.location_name ?? item.lokasi_detail ?? ''),
    tanggal_kejadian: tanggal,
    tingkat_dampak: normalizeImpactLevel(item.impact_level ?? item.tingkat_dampak),
    warga_terdampak: toFiniteNumber(item.affected_people ?? item.warga_terdampak, 0),
    korban_jiwa: toFiniteNumber(item.casualties ?? item.korban_jiwa, 0),
    pengungsi: toFiniteNumber(item.displaced_people ?? item.pengungsi, 0),
    ringkasan_kerusakan: String(item.damage_summary ?? item.ringkasan_kerusakan ?? ''),
    sumber_data: String(item.source_name ?? item.sumber_data ?? ''),
    referensi_sumber: String(item.source_reference ?? item.referensi_sumber ?? ''),
    verification_status: normalizeVerificationStatus(item.verification_status),
    longitude: coords?.longitude ?? (item.longitude != null ? toFiniteNumber(item.longitude, 0) : null),
    latitude: coords?.latitude ?? (item.latitude != null ? toFiniteNumber(item.latitude, 0) : null),
    regency_id: item.regency_id != null ? toFiniteNumber(item.regency_id, 0) : null,
    district_id: item.district_id != null ? toFiniteNumber(item.district_id, 0) : null,
    village_id: item.village_id != null ? toFiniteNumber(item.village_id, 0) : null,
    region: (item.region as RegionMetadataPayload | null | undefined) ?? null,
  };
}

export const kebencanaanService = {
  async getAll(regionFilter?: RegionFilterSelection): Promise<BencanaItem[]> {

    const filterParams = buildRegionQueryParams(regionFilter);
    const items = await fetchAllPaginated<Record<string, unknown>>(async (page) => {
      const response = await api.get(INCIDENTS_ENDPOINT, { params: { page, ...filterParams } });
      return response.data;
    });

    return items.map((item, idx) => normalizeBencanaItem(item, idx));
  },

  async getById(id: number): Promise<BencanaItem | null> {

    const response = await api.get(`${INCIDENTS_ENDPOINT}/${id}`);
    const item = unwrapApiData<unknown>(response.data);
    if (!item) return null;
    return normalizeBencanaItem(item);
  },

  async create(input: CreateBencanaInput): Promise<BencanaItem> {
    const location = buildGeoJsonPoint(input.longitude, input.latitude);


    const apiPayload: Record<string, unknown> = {
      disaster_type: input.jenis_bencana.trim(),
      location_name: input.lokasi_detail.trim(),
      regency: input.wilayah.trim(),
      occurred_at: input.tanggal_kejadian,
      impact_level: input.tingkat_dampak,
      affected_people: Math.max(0, Math.round(input.warga_terdampak || 0)),
      source_name: input.sumber_data.trim(),
      location,
    };
    if (input.kecamatan !== undefined && input.kecamatan.trim() !== '') {
      apiPayload.district = input.kecamatan.trim();
    }
    if (input.korban_jiwa !== undefined) {
      apiPayload.casualties = Math.max(0, Math.round(input.korban_jiwa));
    }
    if (input.pengungsi !== undefined) {
      apiPayload.displaced_people = Math.max(0, Math.round(input.pengungsi));
    }
    if (input.ringkasan_kerusakan !== undefined && input.ringkasan_kerusakan.trim() !== '') {
      apiPayload.damage_summary = input.ringkasan_kerusakan.trim();
    }
    if (input.referensi_sumber !== undefined && input.referensi_sumber.trim() !== '') {
      apiPayload.source_reference = input.referensi_sumber.trim();
    }
    if (input.regency_id != null) apiPayload.regency_id = input.regency_id;
    if (input.district_id != null) apiPayload.district_id = input.district_id;
    if (input.village_id != null) apiPayload.village_id = input.village_id;
    if (input.regency_code) apiPayload.regency_code = input.regency_code;
    if (input.district_code) apiPayload.district_code = input.district_code;
    if (input.village_code) apiPayload.village_code = input.village_code;

    const response = await api.post(INCIDENTS_ENDPOINT, apiPayload);
    const created = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!created || created.id == null) {
      throw new Error('API tidak mengembalikan data kejadian bencana yang valid.');
    }

    clearGisCache();
    return normalizeBencanaItem(created);
  },

  async update(id: number, input: Partial<CreateBencanaInput>): Promise<BencanaItem> {

    const apiPayload: Record<string, unknown> = {};
    if (input.jenis_bencana !== undefined) apiPayload.disaster_type = input.jenis_bencana.trim();
    if (input.lokasi_detail !== undefined) apiPayload.location_name = input.lokasi_detail.trim();
    if (input.wilayah !== undefined) apiPayload.regency = input.wilayah.trim();
    if (input.kecamatan !== undefined) apiPayload.district = input.kecamatan.trim() || null;
    if (input.tanggal_kejadian !== undefined) apiPayload.occurred_at = input.tanggal_kejadian;
    if (input.tingkat_dampak !== undefined) apiPayload.impact_level = input.tingkat_dampak;
    if (input.warga_terdampak !== undefined) {
      apiPayload.affected_people = Math.max(0, Math.round(input.warga_terdampak));
    }
    if (input.korban_jiwa !== undefined) {
      apiPayload.casualties = Math.max(0, Math.round(input.korban_jiwa));
    }
    if (input.pengungsi !== undefined) {
      apiPayload.displaced_people = Math.max(0, Math.round(input.pengungsi));
    }
    if (input.ringkasan_kerusakan !== undefined) {
      apiPayload.damage_summary = input.ringkasan_kerusakan.trim() || null;
    }
    if (input.sumber_data !== undefined) apiPayload.source_name = input.sumber_data.trim();
    if (input.referensi_sumber !== undefined) {
      apiPayload.source_reference = input.referensi_sumber.trim() || null;
    }
    if (input.longitude !== undefined && input.latitude !== undefined) {
      apiPayload.location = buildGeoJsonPoint(input.longitude, input.latitude);
    }
    if (input.regency_id !== undefined) apiPayload.regency_id = input.regency_id;
    if (input.district_id !== undefined) apiPayload.district_id = input.district_id;
    if (input.village_id !== undefined) apiPayload.village_id = input.village_id;
    if (input.regency_code !== undefined) apiPayload.regency_code = input.regency_code;
    if (input.district_code !== undefined) apiPayload.district_code = input.district_code;
    if (input.village_code !== undefined) apiPayload.village_code = input.village_code;

    const response = await api.put(`${INCIDENTS_ENDPOINT}/${id}`, apiPayload);
    const updated = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!updated || updated.id == null) {
      throw new Error('API tidak mengembalikan data kejadian bencana yang valid.');
    }

    clearGisCache();
    return normalizeBencanaItem(updated);
  },

  async verify(id: number, verificationStatus: IncidentVerificationStatus): Promise<BencanaItem> {

    const response = await api.patch(`${INCIDENTS_ENDPOINT}/${id}/verification`, {
      verification_status: verificationStatus,
    });
    const updated = unwrapApiData<Record<string, unknown> | null>(response.data);
    if (!updated || updated.id == null) {
      throw new Error('API tidak mengembalikan status verifikasi yang valid.');
    }

    clearGisCache();
    return normalizeBencanaItem(updated);
  },

  async delete(id: number): Promise<boolean> {

    await api.delete(`${INCIDENTS_ENDPOINT}/${id}`);
    clearGisCache();
    return true;
  },
};
