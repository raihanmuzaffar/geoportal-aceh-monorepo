import api from '../api/axios';
import {
  buildRegionQueryParams,
  type RegionFilterSelection,
  type RegionMetadataPayload,
} from './regionService';
import type { PaginationEnvelopeMeta } from './agencyService';
import type { SectorSlug } from './publicSummaryService';
import { unwrapApiData, checkApiStatus, classifyApiError } from './serviceHelpers';

export interface AnnualMetricRecord {
  id: number;
  regency_id: number;
  district_id: number | null;
  village_id: number | null;
  kode_wilayah: string;
  tahun: number;
  grain_key: string;
  sumber_data: string;
  dataset_version_id: number | null;
  is_verified: boolean;
  region?: RegionMetadataPayload | null;
  // Sektor spesifik (nullable tanpa fabrikasi angka 0)
  jumlah_penduduk?: number | null;
  kepadatan_penduduk_per_km2?: number | null;
  laju_pertumbuhan_penduduk_persen?: number | null;
  jumlah_kelahiran?: number | null;
  jumlah_kematian?: number | null;
  migrasi_masuk?: number | null;
  migrasi_keluar?: number | null;
  jumlah_murid_sd?: number;
  jumlah_murid_smp?: number;
  jumlah_murid_sma?: number;
  jumlah_sekolah_sd?: number | null;
  jumlah_sekolah_smp?: number | null;
  jumlah_sekolah_sma?: number | null;
  jumlah_guru?: number | null;
  rasio_murid_guru?: number | null;
  jumlah_kasus_penyakit?: number | null;
  jumlah_faskes?: number | null;
  jumlah_tenaga_medis?: number | null;
  rasio_tenaga_medis_per_1000?: number | null;
  indeks_sanitasi?: number | null;
  cakupan_kia?: number | null;
  kategori_risiko?: 'Rendah' | 'Sedang' | 'Tinggi' | null;
  komoditas?: string;
  musim_tanam?: string | null;
  luas_tanam_ha?: number | null;
  luas_panen_ha?: number | null;
  luas_ha?: number | null;
  produksi_ton?: number | null;
  produktivitas?: number | null;
  curah_hujan_mm?: number | null;
  suhu_c?: number | null;
  jenis_bencana?: string;
  jumlah_kejadian?: number;
  kejadian_terverifikasi?: number;
  warga_terdampak?: number;
  korban_jiwa?: number;
  pengungsi?: number;
}

export interface AnnualMlReadiness {
  sector: SectorSlug;
  total_rows: number;
  verified_rows: number;
  distinct_regencies: number;
  years: number[];
  target_readiness: Record<string, boolean>;
  notes: string[];
}

export const annualMetricService = {
  async list(
    sector: SectorSlug,
    params: {
      page?: number;
      per_page?: number;
      tahun?: number | '';
      search?: string;
      region?: RegionFilterSelection;
    },
  ): Promise<{ items: AnnualMetricRecord[]; meta: PaginationEnvelopeMeta; schemaNotReady: boolean }> {
    const query = buildRegionQueryParams(params.region, {
      page: params.page ?? 1,
      per_page: params.per_page ?? 10,
      tahun: params.tahun || undefined,
      search: params.search?.trim() || undefined,
    });
    try {
      const res = await api.get(`/v1/annual-metrics/${sector}`, { params: query });
      const statusCheck = checkApiStatus(res.data);

      if (statusCheck.isSchemaNotReady) {
        return {
          items: [],
          meta: { current_page: 1, per_page: 10, total: 0, last_page: 1 },
          schemaNotReady: true,
        };
      }

      const items = Array.isArray(res.data?.data) ? (res.data.data as AnnualMetricRecord[]) : [];
      return {
        items,
        meta: (res.data?.meta as PaginationEnvelopeMeta | undefined) ?? {
          current_page: 1,
          per_page: 10,
          total: items.length,
          last_page: 1,
        },
        schemaNotReady: false,
      };
    } catch (caught: unknown) {
      if (classifyApiError(caught).kind === 'schema') {
        return {
          items: [],
          meta: { current_page: 1, per_page: 10, total: 0, last_page: 1 },
          schemaNotReady: true,
        };
      }
      throw caught;
    }
  },

  async getMlReadiness(sector: SectorSlug): Promise<{ data: AnnualMlReadiness | null; schemaNotReady: boolean }> {
    try {
      const res = await api.get(`/v1/annual-metrics/${sector}/ml-readiness`);
      const statusCheck = checkApiStatus(res.data);

      if (statusCheck.isSchemaNotReady) {
        return { data: null, schemaNotReady: true };
      }

      const data = unwrapApiData<AnnualMlReadiness>(res.data);
      return { data, schemaNotReady: false };
    } catch (caught: unknown) {
      if (classifyApiError(caught).kind === 'schema') {
        return { data: null, schemaNotReady: true };
      }
      throw caught;
    }
  },

  async create(sector: SectorSlug, payload: Record<string, unknown>): Promise<AnnualMetricRecord> {
    const res = await api.post(`/v1/annual-metrics/${sector}`, payload);
    return unwrapApiData<AnnualMetricRecord>(res.data);
  },

  async update(
    sector: SectorSlug,
    id: number,
    payload: Record<string, unknown>,
  ): Promise<AnnualMetricRecord> {
    const res = await api.put(`/v1/annual-metrics/${sector}/${id}`, payload);
    return unwrapApiData<AnnualMetricRecord>(res.data);
  },

  async remove(sector: SectorSlug, id: number): Promise<void> {
    await api.delete(`/v1/annual-metrics/${sector}/${id}`);
  },
};
