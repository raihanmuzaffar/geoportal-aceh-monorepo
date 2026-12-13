import api from '../api/axios';
import { IS_DEMO_MODE } from '../config/appMode';
export {
  applyParentRegionChange,
  buildRegionQueryParams,
  formatRegionBadge,
  type RegionFilterSelection,
  type RegionMetadataPayload,
} from '../utils/regionFilterHelpers';

export interface ProvinceOption {
  id: number;
  kode_provinsi: string;
  nama_provinsi: string;
  regencies_count?: number;
}

export interface RegencyOption {
  id: number;
  province_id: number;
  kode_kabupaten_kota: string;
  kode_kemendagri?: string | null;
  nama_kabupaten_kota: string;
  tipe_wilayah: 'Kabupaten' | 'Kota';
  districts_count?: number;
}

export interface DistrictOption {
  id: number;
  regency_id: number;
  kode_kecamatan: string;
  kode_bps?: string | null;
  nama_kecamatan: string;
  latitude?: number | null;
  longitude?: number | null;
  villages_count?: number;
}

export interface VillageOption {
  id: number;
  district_id: number;
  kode_kelurahan_desa: string;
  nama_kelurahan_desa: string;
  tipe?: 'Desa' | 'Kelurahan' | 'Gampong' | null;
}

const DEMO_PROVINCES: ProvinceOption[] = [
  { id: 1, kode_provinsi: '11', nama_provinsi: 'Aceh', regencies_count: 23 },
];

const DEMO_REGENCIES: RegencyOption[] = [
  { id: 1, province_id: 1, kode_kabupaten_kota: '1101', nama_kabupaten_kota: 'Kabupaten Simeulue', tipe_wilayah: 'Kabupaten' },
  { id: 2, province_id: 1, kode_kabupaten_kota: '1102', nama_kabupaten_kota: 'Kabupaten Aceh Singkil', tipe_wilayah: 'Kabupaten' },
  { id: 3, province_id: 1, kode_kabupaten_kota: '1103', nama_kabupaten_kota: 'Kabupaten Aceh Selatan', tipe_wilayah: 'Kabupaten' },
  { id: 4, province_id: 1, kode_kabupaten_kota: '1104', nama_kabupaten_kota: 'Kabupaten Aceh Tenggara', tipe_wilayah: 'Kabupaten' },
  { id: 5, province_id: 1, kode_kabupaten_kota: '1105', nama_kabupaten_kota: 'Kabupaten Aceh Timur', tipe_wilayah: 'Kabupaten' },
  { id: 6, province_id: 1, kode_kabupaten_kota: '1106', nama_kabupaten_kota: 'Kabupaten Aceh Tengah', tipe_wilayah: 'Kabupaten' },
  { id: 7, province_id: 1, kode_kabupaten_kota: '1107', nama_kabupaten_kota: 'Kabupaten Aceh Barat', tipe_wilayah: 'Kabupaten' },
  { id: 8, province_id: 1, kode_kabupaten_kota: '1108', nama_kabupaten_kota: 'Kabupaten Aceh Besar', tipe_wilayah: 'Kabupaten' },
  { id: 9, province_id: 1, kode_kabupaten_kota: '1109', nama_kabupaten_kota: 'Kabupaten Pidie', tipe_wilayah: 'Kabupaten' },
  { id: 10, province_id: 1, kode_kabupaten_kota: '1110', nama_kabupaten_kota: 'Kabupaten Bireuen', tipe_wilayah: 'Kabupaten' },
  { id: 11, province_id: 1, kode_kabupaten_kota: '1111', nama_kabupaten_kota: 'Kabupaten Aceh Utara', tipe_wilayah: 'Kabupaten' },
  { id: 12, province_id: 1, kode_kabupaten_kota: '1112', nama_kabupaten_kota: 'Kabupaten Aceh Barat Daya', tipe_wilayah: 'Kabupaten' },
  { id: 13, province_id: 1, kode_kabupaten_kota: '1113', nama_kabupaten_kota: 'Kabupaten Gayo Lues', tipe_wilayah: 'Kabupaten' },
  { id: 14, province_id: 1, kode_kabupaten_kota: '1114', nama_kabupaten_kota: 'Kabupaten Aceh Tamiang', tipe_wilayah: 'Kabupaten' },
  { id: 15, province_id: 1, kode_kabupaten_kota: '1115', nama_kabupaten_kota: 'Kabupaten Nagan Raya', tipe_wilayah: 'Kabupaten' },
  { id: 16, province_id: 1, kode_kabupaten_kota: '1116', nama_kabupaten_kota: 'Kabupaten Aceh Jaya', tipe_wilayah: 'Kabupaten' },
  { id: 17, province_id: 1, kode_kabupaten_kota: '1117', nama_kabupaten_kota: 'Kabupaten Bener Meriah', tipe_wilayah: 'Kabupaten' },
  { id: 18, province_id: 1, kode_kabupaten_kota: '1118', nama_kabupaten_kota: 'Kabupaten Pidie Jaya', tipe_wilayah: 'Kabupaten' },
  { id: 19, province_id: 1, kode_kabupaten_kota: '1171', nama_kabupaten_kota: 'Kota Banda Aceh', tipe_wilayah: 'Kota' },
  { id: 20, province_id: 1, kode_kabupaten_kota: '1172', nama_kabupaten_kota: 'Kota Sabang', tipe_wilayah: 'Kota' },
  { id: 21, province_id: 1, kode_kabupaten_kota: '1173', nama_kabupaten_kota: 'Kota Langsa', tipe_wilayah: 'Kota' },
  { id: 22, province_id: 1, kode_kabupaten_kota: '1174', nama_kabupaten_kota: 'Kota Lhokseumawe', tipe_wilayah: 'Kota' },
  { id: 23, province_id: 1, kode_kabupaten_kota: '1175', nama_kabupaten_kota: 'Kota Subulussalam', tipe_wilayah: 'Kota' },
];

export const regionService = {
  async getProvinces(search?: string, signal?: AbortSignal): Promise<ProvinceOption[]> {
    if (IS_DEMO_MODE) {
      return search
        ? DEMO_PROVINCES.filter((p) => p.nama_provinsi.toLowerCase().includes(search.toLowerCase()))
        : DEMO_PROVINCES;
    }

    const response = await api.get('/v1/regions/provinces', {
      params: { per_page: 200, search: search?.trim() || undefined },
      signal,
    });
    return Array.isArray(response.data?.data) ? response.data.data : [];
  },

  async getRegencies(provinceCode?: string, search?: string, signal?: AbortSignal): Promise<RegencyOption[]> {
    if (IS_DEMO_MODE) {
      return DEMO_REGENCIES.filter((r) => {
        if (provinceCode && provinceCode !== '11') return false;
        if (search) {
          return r.nama_kabupaten_kota.toLowerCase().includes(search.toLowerCase());
        }
        return true;
      });
    }

    const response = await api.get('/v1/regions/regencies', {
      params: {
        province_code: provinceCode || undefined,
        search: search?.trim() || undefined,
        per_page: 200,
      },
      signal,
    });
    return Array.isArray(response.data?.data) ? response.data.data : [];
  },

  async getDistricts(regencyCode: string, search?: string, signal?: AbortSignal): Promise<DistrictOption[]> {
    if (!regencyCode.trim() || IS_DEMO_MODE) {
      return [];
    }

    const response = await api.get('/v1/regions/districts', {
      params: {
        regency_code: regencyCode.trim(),
        search: search?.trim() || undefined,
        per_page: 500,
      },
      signal,
    });
    return Array.isArray(response.data?.data) ? response.data.data : [];
  },

  async getVillages(districtCode: string, search?: string, signal?: AbortSignal): Promise<VillageOption[]> {
    if (!districtCode.trim() || IS_DEMO_MODE) {
      return [];
    }

    const response = await api.get('/v1/regions/villages', {
      params: {
        district_code: districtCode.trim(),
        search: search?.trim() || undefined,
        per_page: 500,
      },
      signal,
    });
    return Array.isArray(response.data?.data) ? response.data.data : [];
  },

  async getRegenciesGeoJSON(
    provinceCode = '11',
    signal?: AbortSignal,
  ): Promise<{
    type: 'FeatureCollection';
    features: Array<{
      type: 'Feature';
      geometry: { type: string; coordinates: unknown } | null;
      properties: {
        id?: number;
        kode_kabupaten_kota?: string;
        nama_kabupaten_kota?: string;
        tipe_wilayah?: string;
        kode_provinsi?: string;
      };
    }>;
  }> {
    if (IS_DEMO_MODE) {
      return { type: 'FeatureCollection', features: [] };
    }

    const response = await api.get('/v1/regions/geojson', {
      params: {
        level: 'regencies',
        province_code: provinceCode,
        limit: 100,
      },
      signal,
    });
    const raw = response.data;
    if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
      throw new Error('Format response GeoJSON batas kabupaten/kota dari API tidak valid.');
    }
    return {
      type: 'FeatureCollection',
      features: raw.features,
    };
  },
};
