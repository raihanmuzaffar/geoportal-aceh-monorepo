import api from '../api/axios';
import type { PublishedPublicationSummary } from './publicIntelligenceService';
import { unwrapApiData } from './serviceHelpers';

export type SectorSlug =
  | 'kependudukan'
  | 'kesehatan'
  | 'pendidikan'
  | 'pertanian'
  | 'kebencanaan';

export interface PublicGeoJsonLayerSummary {
  sector: SectorSlug;
  endpoint: string;
  features_count: number;
  updated_at: string | null;
}

export interface PublicSectorMlAnalysis {
  sector: SectorSlug;
  catalog: {
    slug: string;
    name: string;
    description: string | null;
    catalog_status: string;
    targets: Array<{
      slug: string;
      name: string;
      task_type: string;
      unit: string | null;
      status: string;
    }>;
  } | null;
  has_active_model: boolean;
  has_valid_result: boolean;
  has_published_result?: boolean;
  status: 'available' | 'partial' | 'raw_data' | 'unavailable';
  status_label: string;
  model: {
    id?: number;
    name: string;
    target: string | null;
    target_name: string | null;
    task_type: string | null;
    algorithm?: string | null;
    version: string | null;
    framework: string | null;
    status: string;
    is_active: boolean;
    trained_at: string | null;
    activated_at: string | null;
    metrics: Record<string, unknown> | null;
  } | null;
  latest_result: {
    job_uuid?: string;
    publication_uuid?: string;
    period: string | null;
    completed_at: string | null;
    predictions_count: number;
    summary: Record<string, unknown> | null;
  } | null;
  publication?: PublishedPublicationSummary | null;
}

export interface PublicHomeSummary {
  generated_at: string;
  latest_updated_at: string | null;
  filters: {
    tahun: number | null;
    wilayah: string | null;
    sektor: SectorSlug | null;
  };
  totals: {
    sector_records: number;
    spatial_features: number;
    total_layers: number;
    active_layers_with_data: number;
    available_years: number[];
  };
  sectors: {
    kependudukan: {
      records_count: number;
      total_penduduk: number | null;
      latest_year: number | null;
      distinct_wilayah_count: number;
      cluster_results_count: number;
      cluster_results_latest_year: number | null;
      geojson_features_count: number;
      updated_at: string | null;
    };
    kesehatan: {
      records_count: number;
      by_type: { RS: number; Puskesmas: number; Klinik: number };
      geojson_features_count: number;
      updated_at: string | null;
    };
    pendidikan: {
      records_count: number;
      negeri_count: number;
      swasta_count: number;
      geojson_features_count: number;
      updated_at: string | null;
    };
    pertanian: {
      records_count: number;
      total_area_ha: number;
      commodities_count: number;
      geojson_features_count: number;
      updated_at: string | null;
    };
    kebencanaan: {
      incidents_count: number;
      verified_incidents_count: number;
      zones_count: number;
      ml_zones_count: number;
      affected_people_total: number;
      incidents_geojson_count: number;
      zones_geojson_count: number;
      geojson_features_count: number;
      incidents_updated_at: string | null;
      zones_updated_at: string | null;
      updated_at: string | null;
    };
  };
  geojson_layers: Record<
    'populations' | 'facilities' | 'schools' | 'lands' | 'incidents' | 'zones',
    PublicGeoJsonLayerSummary
  >;
  ml: {
    service_status: 'available' | 'degraded' | 'unavailable';
    catalog_seeded: boolean;
    catalog_sectors_count: number;
    catalog_targets_count: number;
    active_models_count: number;
    published_publications_count?: number;
    latest_publications?: PublishedPublicationSummary[];
    latest_updated_at: string | null;
    publication_schema_ready: boolean;
    sectors: Record<string, PublicSectorMlAnalysis>;
  };
}

export const publicSummaryService = {
  async getHomeSummary(options?: {
    signal?: AbortSignal;
    tahun?: number | null;
    wilayah?: string;
    sektor?: SectorSlug | '';
    province_code?: string;
    regency_code?: string;
    district_code?: string;
    village_code?: string;
  }): Promise<PublicHomeSummary> {
    const params: Record<string, string | number> = {};
    if (options?.tahun) params.tahun = options.tahun;
    if (options?.wilayah?.trim()) params.wilayah = options.wilayah.trim();
    if (options?.sektor) params.sektor = options.sektor;
    if (options?.province_code) params.province_code = options.province_code;
    if (options?.regency_code) params.regency_code = options.regency_code;
    if (options?.district_code) params.district_code = options.district_code;
    if (options?.village_code) params.village_code = options.village_code;

    const response = await api.get('/public/home-summary', {
      params,
      signal: options?.signal,
      timeout: 10000,
    });

    const data = unwrapApiData<PublicHomeSummary | null>(response.data);
    if (
      !data ||
      typeof data !== 'object' ||
      !('sectors' in data) ||
      typeof data.ml?.publication_schema_ready !== 'boolean'
    ) {
      throw new Error('Format ringkasan publik dari API tidak valid.');
    }

    return data;
  },
};
