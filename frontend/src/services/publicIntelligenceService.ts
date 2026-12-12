import api from '../api/axios';
import type { SectorSlug } from './publicSummaryService';
import type { GeoJSONFeatureCollection } from '../components/map/types';

export interface PublicDatasetSummary {
  id: number;
  slug: string;
  publication_uuid: string;
  title: string;
  summary: string;
  sector: SectorSlug | string;
  sector_name: string;
  period_year: number | null;
  data_period: string;
  region_scope: string;
  source: string;
  license: string | null;
  format: string;
  row_count: number | null;
  version_number: number | null;
  publication_status: 'PUBLISHED';
  updated_at: string | null;
  download_allowed: boolean;
  limitations: string;
}

export interface PublishedPublicationSummary {
  id: number;
  publication_uuid: string;
  sector: SectorSlug | string;
  sector_name: string;
  target: string;
  target_name: string;
  task_type: string | null;
  publication_status: 'PUBLISHED';
  publication_scope: string;
  title: string;
  summary: string;
  data_period: string;
  data_source: string;
  algorithm: string;
  pipeline_version: string;
  methodology: string;
  limitations: string;
  spatial_coverage: string | null;
  has_geojson: boolean;
  geojson_feature_count: number;
  analyzed_at: string | null;
  published_at: string | null;
  model_version: {
    version: string | null;
    framework: string | null;
  };
  dataset: {
    title: string | null;
    version_number: number | null;
    row_count: number | null;
  };
  evaluation_summary: Record<string, unknown>;
  public_payload: Record<string, unknown> | null;
}

export interface AnalyticsRegionOption {
  code: string;
  name: string;
  type: string | null;
}

export interface AnalyticsSectorSnapshot {
  sector: SectorSlug | string;
  name: string;
  records_count: number;
  metrics: Record<string, unknown>;
  unit: string;
  published_publications_count: number;
  has_published_analysis: boolean;
  source_schema_ready: boolean;
  publication_schema_ready: boolean;
  latest_publication: {
    publication_uuid: string;
    title: string;
    target: string;
    algorithm: string;
    data_period: string;
    published_at: string | null;
  } | null;
  status_label: string;
}

export interface PartitionedPublishedAnalyses {
  clustering: PublishedPublicationSummary[];
  forecast: PublishedPublicationSummary[];
  classification_and_regression: PublishedPublicationSummary[];
}

export interface PublicAnalyticsOverview {
  filters: {
    sector: string | null;
    tahun: number | null;
    period: string | null;
    regency_code: string | null;
  };
  available_regions: AnalyticsRegionOption[];
  available_years: number[];
  sectors: AnalyticsSectorSnapshot[];
  published_analyses: PartitionedPublishedAnalyses;
  publications_count: number;
  publication_schema_ready: boolean;
  generated_at: string;
}

export interface HistoricalSeriesPoint {
  period: string | number;
  value: number;
  count: number;
}

export interface RegionalComparisonRow {
  region: string;
  value: number;
  unit: string;
}

export interface PublicSectorAnalytics {
  sector: SectorSlug | string;
  sector_name: string;
  filters: {
    tahun: number | null;
    period: string | null;
    regency_code: string | null;
    target: string | null;
  };
  summary: AnalyticsSectorSnapshot;
  historical_statistics: {
    has_data: boolean;
    series: HistoricalSeriesPoint[];
    regional_comparison: RegionalComparisonRow[];
    unit: string;
    source_note: string;
  };
  ml_analyses: PartitionedPublishedAnalyses;
  published_publications: PublishedPublicationSummary[];
  publications_count: number;
  publication_schema_ready: boolean;
  generated_at: string;
}

export interface PublicGisLayerItem {
  id: string;
  layer_type: 'base_spatial' | 'published_ml_analysis' | string;
  publication_uuid?: string;
  sector: SectorSlug | string;
  sector_name?: string;
  target?: string;
  algorithm?: string;
  title: string;
  data_period?: string;
  data_source?: string;
  methodology?: string;
  limitations?: string;
  published_at?: string | null;
  endpoint: string;
  features_count: number;
  source: string;
}

export const publicIntelligenceService = {
  async getPublications(
    params?: {
      sector?: SectorSlug | '';
      target?: string;
      period?: string;
      page?: number;
      per_page?: number;
    },
    signal?: AbortSignal,
  ): Promise<{
    items: PublishedPublicationSummary[];
    meta: {
      current_page: number;
      per_page: number;
      total: number;
      last_page: number;
      publication_schema_ready: boolean;
    };
  }> {
    const res = await api.get('/v1/public/publications', {
      params: {
        ...(params?.sector ? { sector: params.sector } : {}),
        ...(params?.target ? { target: params.target } : {}),
        ...(params?.period ? { period: params.period } : {}),
        ...(params?.page ? { page: params.page } : {}),
        ...(params?.per_page ? { per_page: params.per_page } : {}),
      },
      signal,
      timeout: 10000,
    });

    if (
      res.data?.status !== 'success' ||
      !Array.isArray(res.data?.data) ||
      typeof res.data?.meta?.publication_schema_ready !== 'boolean'
    ) {
      throw new Error('Format daftar publikasi publik tidak valid.');
    }

    return {
      items: res.data.data as PublishedPublicationSummary[],
      meta: res.data.meta,
    };
  },

  async getPublicationDetail(idOrUuid: string, signal?: AbortSignal): Promise<PublishedPublicationSummary> {
    const res = await api.get(`/v1/public/publications/${encodeURIComponent(idOrUuid)}`, {
      signal,
      timeout: 10000,
    });

    if (res.data?.status !== 'success' || !res.data?.data) {
      throw new Error('Publikasi tidak tersedia untuk umum.');
    }

    return res.data.data as PublishedPublicationSummary;
  },

  async getAnalyticsOverview(
    params?: {
      sector?: SectorSlug | '';
      tahun?: number | null;
      period?: string;
      regency_code?: string;
    },
    signal?: AbortSignal,
  ): Promise<PublicAnalyticsOverview> {
    const res = await api.get('/v1/public/analytics/overview', {
      params: {
        ...(params?.sector ? { sector: params.sector } : {}),
        ...(params?.tahun ? { tahun: params.tahun } : {}),
        ...(params?.period ? { period: params.period } : {}),
        ...(params?.regency_code ? { regency_code: params.regency_code } : {}),
      },
      signal,
      timeout: 12000,
    });

    if (
      res.data?.status !== 'success' ||
      !res.data?.data ||
      typeof res.data.data.publication_schema_ready !== 'boolean'
    ) {
      throw new Error('Format analitik publik tidak valid.');
    }

    return res.data.data as PublicAnalyticsOverview;
  },

  async getSectorAnalytics(
    sector: SectorSlug | string,
    params?: {
      tahun?: number | null;
      period?: string;
      regency_code?: string;
      target?: string;
    },
    signal?: AbortSignal,
  ): Promise<PublicSectorAnalytics> {
    const res = await api.get(`/v1/public/analytics/${encodeURIComponent(sector)}`, {
      params: {
        ...(params?.tahun ? { tahun: params.tahun } : {}),
        ...(params?.period ? { period: params.period } : {}),
        ...(params?.regency_code ? { regency_code: params.regency_code } : {}),
        ...(params?.target ? { target: params.target } : {}),
      },
      signal,
      timeout: 12000,
    });

    if (
      res.data?.status !== 'success' ||
      !res.data?.data ||
      typeof res.data.data.publication_schema_ready !== 'boolean' ||
      typeof res.data.data.summary?.publication_schema_ready !== 'boolean'
    ) {
      throw new Error('Format analitik sektor tidak valid.');
    }

    return res.data.data as PublicSectorAnalytics;
  },

  async getPublicGisLayers(signal?: AbortSignal): Promise<PublicGisLayerItem[]> {
    const res = await api.get('/v1/public/gis/layers', {
      signal,
      timeout: 10000,
    });

    if (res.data?.status !== 'success' || !Array.isArray(res.data?.data)) {
      throw new Error('Format katalog layer WebGIS tidak valid.');
    }

    return res.data.data as PublicGisLayerItem[];
  },

  async getPublicDatasets(
    params?: {
      search?: string;
      sector?: SectorSlug | '';
      tahun?: number | null;
      status?: 'PUBLISHED' | '';
      page?: number;
      per_page?: number;
    },
    signal?: AbortSignal,
  ): Promise<{
    items: PublicDatasetSummary[];
    meta: {
      current_page: number;
      per_page: number;
      total: number;
      last_page: number;
      publication_schema_ready: boolean;
    };
  }> {
    const res = await api.get('/v1/public/datasets', {
      params: {
        ...(params?.search ? { search: params.search } : {}),
        ...(params?.sector ? { sector: params.sector } : {}),
        ...(params?.tahun ? { tahun: params.tahun } : {}),
        ...(params?.status ? { status: params.status } : {}),
        page: params?.page ?? 1,
        per_page: params?.per_page ?? 12,
      },
      signal,
      timeout: 12000,
    });

    if (
      res.data?.status !== 'success' ||
      !Array.isArray(res.data?.data) ||
      typeof res.data?.meta?.publication_schema_ready !== 'boolean'
    ) {
      throw new Error('Format katalog dataset publik tidak valid.');
    }

    return {
      items: res.data.data as PublicDatasetSummary[],
      meta: res.data.meta,
    };
  },

  async getPublicDatasetDetail(idOrSlug: string, signal?: AbortSignal): Promise<PublicDatasetSummary> {
    const res = await api.get(`/v1/public/datasets/${encodeURIComponent(idOrSlug)}`, {
      signal,
      timeout: 12000,
    });

    if (res.data?.status !== 'success' || !res.data?.data) {
      throw new Error('Detail dataset publik tidak tersedia.');
    }

    return res.data.data as PublicDatasetSummary;
  },

  async getPublishedLayerGeoJson(layerId: string, signal?: AbortSignal): Promise<GeoJSONFeatureCollection> {
    const res = await api.get(`/v1/public/gis/layers/${encodeURIComponent(layerId)}/geojson`, {
      signal,
      timeout: 12000,
    });

    const raw = res.data;
    if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
      throw new Error('Format GeoJSON publikasi tidak valid sesuai RFC 7946.');
    }

    return raw as GeoJSONFeatureCollection;
  },
};
