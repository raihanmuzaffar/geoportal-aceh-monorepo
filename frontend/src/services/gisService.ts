/**
 * GIS Service & GeoJSON Contract Normalizer
 * Geoportal Aceh Frontend Architecture
 */

import api from '../api/axios';
import { IS_DEMO_MODE } from '../config/appMode';
import { useAuthStore } from '../store/authStore';
import type {
  GeoJSONFeatureCollection,
  SchoolPointFeature,
  HealthPointFeature,
  HealthFacilityProperties,
  DisasterPointFeature,
  DisasterIncidentProperties,
  DisasterZoneFeature,
  PopulationDistrictFeature,
  AgricultureFeature,
} from '../components/map/types';

// Mock datasets STRICTLY for IS_DEMO_MODE === true
import mockSchools from '../components/map/mock/schoolsData.json';
import mockHealth from '../components/map/mock/healthData.json';
import mockDisaster from '../components/map/mock/disasterData.json';
import mockDistricts from '../components/map/mock/acehDistricts.json';
import mockAgriculture from '../components/map/mock/agricultureData.json';

interface CacheEntry<T> {
  data: T;
  timestamp: number;
}
const cacheStore = new Map<string, CacheEntry<unknown>>();
const inFlightStore = new Map<string, Promise<unknown>>();
const CACHE_TTL_MS = 5 * 60 * 1000;

function hasVerifiedAuthSession(): boolean {
  try {
    const state = useAuthStore.getState();
    return Boolean(
      state.user &&
        state.token &&
        typeof localStorage !== 'undefined' &&
        localStorage.getItem('token'),
    );
  } catch {
    return false;
  }
}

function getCached<T>(key: string): T | null {
  const entry = cacheStore.get(key);
  if (!entry) return null;
  if (Date.now() - entry.timestamp > CACHE_TTL_MS) {
    cacheStore.delete(key);
    return null;
  }
  return entry.data as T;
}

function setCache<T>(key: string, data: T): void {
  cacheStore.set(key, { data, timestamp: Date.now() });
}

export function clearGisCache(): void {
  cacheStore.clear();
  inFlightStore.clear();
}

function resolveGeoJsonEndpoint(authEndpoint: string, publicEndpoint: string): string {
  return hasVerifiedAuthSession() ? authEndpoint : publicEndpoint;
}

async function withDeduplicatedFetch<T>(
  cacheKey: string,
  loader: () => Promise<LayerFetchResult<T>>,
  signal?: AbortSignal,
): Promise<LayerFetchResult<T>> {
  let promise = inFlightStore.get(cacheKey) as Promise<LayerFetchResult<T>> | undefined;
  if (!promise) {
    promise = loader().finally(() => {
      inFlightStore.delete(cacheKey);
    });
    inFlightStore.set(cacheKey, promise);
  }

  if (!signal) {
    return promise;
  }

  if (signal.aborted) {
    throw new DOMException('Aborted', 'AbortError');
  }

  return new Promise<LayerFetchResult<T>>((resolve, reject) => {
    const onAbort = () => reject(new DOMException('Aborted', 'AbortError'));
    signal.addEventListener('abort', onAbort, { once: true });
    promise.then(
      (res) => {
        signal.removeEventListener('abort', onAbort);
        resolve(res);
      },
      (err) => {
        signal.removeEventListener('abort', onAbort);
        reject(err);
      },
    );
  });
}

/**
 * Coordinate validator: ensures coordinates array has at least 2 valid numbers
 */
export function isValidPointCoordinates(coord: unknown): coord is [number, number] {
  return (
    Array.isArray(coord) &&
    coord.length >= 2 &&
    typeof coord[0] === 'number' &&
    typeof coord[1] === 'number' &&
    !isNaN(coord[0]) &&
    !isNaN(coord[1])
  );
}

/**
 * Normalizes coordinates to GeoJSON standard [longitude, latitude].
 * Detects and corrects reversed [lat, lng] coordinates (Aceh is ~ 2-6°N, 95-98°E).
 */
export function normalizePointCoordinates(coords: [number, number]): [number, number] {
  const [c0, c1] = coords;
  if (c0 >= 1 && c0 <= 8 && c1 >= 90 && c1 <= 100) {
    return [c1, c0];
  }
  return [c0, c1];
}

function isPolygonGeometry(
  geometry: RawGeoFeature['geometry'] | null | undefined,
): geometry is { type: 'Polygon' | 'MultiPolygon'; coordinates: [number, number][][] | [number, number][][][] } {
  return Boolean(
    geometry &&
      (geometry.type === 'Polygon' || geometry.type === 'MultiPolygon') &&
      Array.isArray(geometry.coordinates) &&
      geometry.coordinates.length > 0,
  );
}

export interface LayerFetchResult<T> {
  data: GeoJSONFeatureCollection<T>;
  isLive: boolean;
  source: string;
}

export interface GisLayerFilters {
  province_code?: string;
  regency_code?: string;
  district_code?: string;
  village_code?: string;
  bbox?: string;
}

export function buildGisQueryParams(filters?: GisLayerFilters): Record<string, string> | undefined {
  if (!filters) return undefined;
  const params: Record<string, string> = {};
  if (filters.province_code) params.province_code = filters.province_code;
  if (filters.regency_code) params.regency_code = filters.regency_code;
  if (filters.district_code) params.district_code = filters.district_code;
  if (filters.village_code) params.village_code = filters.village_code;
  if (filters.bbox) params.bbox = filters.bbox;
  return Object.keys(params).length > 0 ? params : undefined;
}

function buildGisCacheKey(base: string, filters?: GisLayerFilters): string {
  const mode = hasVerifiedAuthSession() ? 'auth' : 'pub';
  const params = buildGisQueryParams(filters);
  if (!params) {
    return `${base}_${mode}`;
  }
  const suffix = Object.entries(params)
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([k, v]) => `${k}=${v}`)
    .join('&');
  return `${base}_${mode}_${suffix}`;
}

function resolveRegionLabel(
  properties: Record<string, unknown> | undefined,
  level: 'regency' | 'district',
  fallback: string,
): string {
  const region = properties?.region as Record<string, Record<string, unknown> | null> | undefined;
  if (level === 'regency') {
    const val = properties?.regency || properties?.wilayah || region?.regency?.nama_kabupaten_kota;
    return val ? String(val) : fallback;
  }
  const val = properties?.district || properties?.kecamatan || region?.district?.nama_kecamatan;
  return val ? String(val) : fallback;
}

interface RawGeoFeature {
  type?: string;
  id?: string | number;
  geometry?: {
    type?: string;
    coordinates?: unknown;
  } | null;
  properties?: Record<string, unknown>;
  [key: string]: unknown;
}

export const gisService = {
  /**
   * 1. Ambil data titik sekolah (GeoJSON Point)
   */
  async getSchoolsGeoJSON(signal?: AbortSignal, filters?: GisLayerFilters): Promise<LayerFetchResult<SchoolPointFeature>> {
    const cacheKey = buildGisCacheKey('gis_schools', filters);
    const cached = getCached<GeoJSONFeatureCollection<SchoolPointFeature>>(cacheKey);
    if (cached) {
      return { data: cached, isLive: !IS_DEMO_MODE, source: 'Cache / Memory' };
    }

    if (IS_DEMO_MODE) {
      const fallback = mockSchools as unknown as GeoJSONFeatureCollection<SchoolPointFeature>;
      setCache(cacheKey, fallback);
      return { data: fallback, isLive: false, source: 'BPS Aceh Dataset (Mode Demo)' };
    }

    return withDeduplicatedFetch(cacheKey, async () => {
      const endpoint = resolveGeoJsonEndpoint('/pendidikan/schools/geojson', '/public/geojson/schools');
      const response = await api.get(endpoint, { params: buildGisQueryParams(filters) });
      const raw = response.data;
      if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
        throw new Error('Format response GeoJSON sekolah dari API tidak valid.');
      }

      const sanitizedFeatures: SchoolPointFeature[] = (raw.features as RawGeoFeature[])
        .filter((f) => f?.geometry?.type === 'Point' && isValidPointCoordinates(f?.geometry?.coordinates))
        .map((f) => ({
          type: 'Feature',
          id: f.id ?? (f.properties?.id as string | number | undefined),
          geometry: {
            type: 'Point',
            coordinates: normalizePointCoordinates(f.geometry!.coordinates as [number, number]),
          },
          properties: {
            id: (f.properties?.id ?? f.id ?? 0) as number,
            name: String(f.properties?.name || 'Sekolah'),
            level: (f.properties?.level || f.properties?.stage || 'SD') as 'SD' | 'SMP' | 'SMA' | 'SMK',
            status: (f.properties?.status || 'Negeri') as 'Negeri' | 'Swasta',
            regency: resolveRegionLabel(f.properties, 'regency', 'Aceh'),
            district: resolveRegionLabel(f.properties, 'district', 'Aceh'),
            address: f.properties?.address ? String(f.properties.address) : undefined,
            students_count: f.properties?.students_count != null ? Number(f.properties.students_count) : undefined,
            teachers_count: f.properties?.teachers_count != null ? Number(f.properties.teachers_count) : undefined,
          },
        }));

      const collection: GeoJSONFeatureCollection<SchoolPointFeature> = {
        type: 'FeatureCollection',
        features: sanitizedFeatures,
      };
      setCache(cacheKey, collection);
      return { data: collection, isLive: true, source: `Laravel API (${endpoint})` };
    }, signal);
  },

  /**
   * 2. Ambil data titik fasilitas kesehatan (GeoJSON Point)
   */
  async getHealthGeoJSON(signal?: AbortSignal, filters?: GisLayerFilters): Promise<LayerFetchResult<HealthPointFeature>> {
    const cacheKey = buildGisCacheKey('gis_health', filters);
    const cached = getCached<GeoJSONFeatureCollection<HealthPointFeature>>(cacheKey);
    if (cached) {
      return { data: cached, isLive: !IS_DEMO_MODE, source: 'Cache / Memory' };
    }

    if (IS_DEMO_MODE) {
      const fallback = mockHealth as unknown as GeoJSONFeatureCollection<HealthPointFeature>;
      setCache(cacheKey, fallback);
      return { data: fallback, isLive: false, source: 'Dinas Kesehatan Aceh Dataset (Mode Demo)' };
    }

    return withDeduplicatedFetch(cacheKey, async () => {
      const endpoint = resolveGeoJsonEndpoint('/kesehatan/facilities/geojson', '/public/geojson/facilities');
      const response = await api.get(endpoint, { params: buildGisQueryParams(filters) });
      const raw = response.data;
      if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
        throw new Error('Format response GeoJSON fasilitas kesehatan dari API tidak valid.');
      }

      const sanitizedFeatures: HealthPointFeature[] = (raw.features as RawGeoFeature[])
        .filter((f) => f?.geometry?.type === 'Point' && isValidPointCoordinates(f?.geometry?.coordinates))
        .map((f) => {
          const rawType = String(f.properties?.type || 'Puskesmas');
          const facilityType =
            rawType === 'RS' || rawType === 'RSUD' || rawType === 'Rumah Sakit'
              ? 'Rumah Sakit'
              : (rawType as HealthFacilityProperties['type']);
          return {
            type: 'Feature',
            id: f.id ?? (f.properties?.id as string | number | undefined),
            geometry: {
              type: 'Point',
              coordinates: normalizePointCoordinates(f.geometry!.coordinates as [number, number]),
            },
            properties: {
              id: (f.properties?.id ?? f.id ?? 0) as number,
              name: String(f.properties?.name || 'Fasilitas Kesehatan'),
              type: facilityType,
              regency: resolveRegionLabel(f.properties, 'regency', 'Aceh'),
              district: resolveRegionLabel(f.properties, 'district', 'Aceh'),
              address: String(f.properties?.address || ''),
              capacity: f.properties?.capacity ? Number(f.properties.capacity) : undefined,
              phone: f.properties?.phone ? String(f.properties.phone) : undefined,
              emergency_ready: Boolean(f.properties?.emergency_ready),
            },
          };
        });

      const collection: GeoJSONFeatureCollection<HealthPointFeature> = {
        type: 'FeatureCollection',
        features: sanitizedFeatures,
      };
      setCache(cacheKey, collection);
      return { data: collection, isLive: true, source: `Laravel API (${endpoint})` };
    }, signal);
  },

  /**
   * 3. Ambil titik kejadian bencana (GeoJSON Point)
   */
  async getDisasterIncidentsGeoJSON(signal?: AbortSignal, filters?: GisLayerFilters): Promise<LayerFetchResult<DisasterPointFeature>> {
    const cacheKey = buildGisCacheKey('gis_disaster_incidents', filters);
    const cached = getCached<GeoJSONFeatureCollection<DisasterPointFeature>>(cacheKey);
    if (cached) {
      return { data: cached, isLive: !IS_DEMO_MODE, source: 'Cache / Memory' };
    }

    if (IS_DEMO_MODE) {
      const pointFeatures = (mockDisaster.features as RawGeoFeature[]).filter(
        (f) => f?.geometry?.type === 'Point',
      ) as unknown as DisasterPointFeature[];

      const fallback: GeoJSONFeatureCollection<DisasterPointFeature> = {
        type: 'FeatureCollection',
        features: pointFeatures,
      };
      setCache(cacheKey, fallback);
      return { data: fallback, isLive: false, source: 'BPBD Aceh Dataset (Mode Demo)' };
    }

    return withDeduplicatedFetch(cacheKey, async () => {
      const endpoint = resolveGeoJsonEndpoint('/kebencanaan/incidents/geojson', '/public/geojson/incidents');
      const response = await api.get(endpoint, { params: buildGisQueryParams(filters) });
      const raw = response.data;
      if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
        throw new Error('Format response GeoJSON kejadian bencana dari API tidak valid.');
      }

      const sanitizedFeatures: DisasterPointFeature[] = (raw.features as RawGeoFeature[])
        .filter((f) => f?.geometry?.type === 'Point' && isValidPointCoordinates(f?.geometry?.coordinates))
        .map((f) => {
          const rawDisaster = String(f.properties?.disaster_type || 'Banjir');
          const disasterType = rawDisaster as DisasterIncidentProperties['disaster_type'];

          return {
            type: 'Feature',
            id: f.id ?? (f.properties?.id as string | number | undefined),
            geometry: {
              type: 'Point',
              coordinates: normalizePointCoordinates(f.geometry!.coordinates as [number, number]),
            },
            properties: {
              id: (f.properties?.id ?? f.id ?? 0) as number,
              disaster_type: disasterType,
              date: String(
                f.properties?.date ||
                  (typeof f.properties?.occurred_at === 'string'
                    ? f.properties.occurred_at.split('T')[0]
                    : ''),
              ),
              location_name: String(f.properties?.location_name || 'Aceh'),
              regency: String(f.properties?.regency || 'Provinsi Aceh'),
              district: f.properties?.district ? String(f.properties.district) : '',
              impact_level: (f.properties?.impact_level || 'Sedang') as
                | 'Rendah'
                | 'Sedang'
                | 'Tinggi'
                | 'Kritis',
              casualties: Number(f.properties?.casualties ?? 0),
              displaced_people: Number(f.properties?.displaced_people ?? f.properties?.affected_people ?? 0),
              damage_summary: f.properties?.damage_summary ? String(f.properties.damage_summary) : '',
            },
          };
        });

      const collection: GeoJSONFeatureCollection<DisasterPointFeature> = {
        type: 'FeatureCollection',
        features: sanitizedFeatures,
      };
      setCache(cacheKey, collection);
      return { data: collection, isLive: true, source: `Laravel API (${endpoint})` };
    }, signal);
  },

  /**
   * 4. Ambil zona kerawanan bencana & ML Susceptibility (GeoJSON Polygon/MultiPolygon)
   */
  async getDisasterZonesGeoJSON(signal?: AbortSignal, filters?: GisLayerFilters): Promise<LayerFetchResult<DisasterZoneFeature>> {
    const cacheKey = buildGisCacheKey('gis_disaster_zones', filters);
    const cached = getCached<GeoJSONFeatureCollection<DisasterZoneFeature>>(cacheKey);
    if (cached) {
      return { data: cached, isLive: !IS_DEMO_MODE, source: 'Cache / Memory' };
    }

    if (IS_DEMO_MODE) {
      const zoneFeatures = (mockDisaster.features as RawGeoFeature[]).filter(
        (f) => f?.geometry?.type === 'Polygon' || f?.geometry?.type === 'MultiPolygon',
      ) as unknown as DisasterZoneFeature[];

      const fallback: GeoJSONFeatureCollection<DisasterZoneFeature> = {
        type: 'FeatureCollection',
        features: zoneFeatures,
      };
      setCache(cacheKey, fallback);
      return { data: fallback, isLive: false, source: 'Kajian Risiko Bencana Aceh (Mode Demo)' };
    }

    return withDeduplicatedFetch(cacheKey, async () => {
      const endpoint = resolveGeoJsonEndpoint('/kebencanaan/zones/geojson', '/public/geojson/zones');
      const response = await api.get(endpoint, { params: buildGisQueryParams(filters) });
      const raw = response.data;
      if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
        throw new Error('Format response GeoJSON zona kerawanan dari API tidak valid.');
      }

      const sanitizedFeatures: DisasterZoneFeature[] = (raw.features as RawGeoFeature[])
        .filter((f) => isPolygonGeometry(f?.geometry))
        .map((f) => ({
          type: 'Feature',
          id: f.id ?? (f.properties?.id as string | number | undefined),
          geometry: f.geometry as DisasterZoneFeature['geometry'],
          properties: {
            id: (f.properties?.id ?? f.id ?? 0) as number,
            zone_name: String(f.properties?.zone_name || 'Zona Kerawanan'),
            disaster_type: String(f.properties?.disaster_type || 'Banjir'),
            susceptibility_level: (f.properties?.susceptibility_level || 'Sedang') as
              | 'Sangat Rendah'
              | 'Rendah'
              | 'Sedang'
              | 'Tinggi'
              | 'Sangat Tinggi',
            regency: String(f.properties?.regency || 'Aceh'),
            district: f.properties?.district ? String(f.properties.district) : undefined,
            area_ha: f.properties?.area_ha != null ? Number(f.properties.area_ha) : undefined,
            is_ml_prediction: Boolean(f.properties?.is_ml_prediction),
            ml_metadata: f.properties?.ml_metadata as DisasterZoneFeature['properties']['ml_metadata'],
          },
        }));

      const collection: GeoJSONFeatureCollection<DisasterZoneFeature> = {
        type: 'FeatureCollection',
        features: sanitizedFeatures,
      };
      setCache(cacheKey, collection);
      return { data: collection, isLive: true, source: `Laravel API (${endpoint})` };
    }, signal);
  },

  /**
   * 5. Ambil data poligon komoditas lahan pertanian (GeoJSON Polygon/MultiPolygon)
   */
  async getAgricultureGeoJSON(signal?: AbortSignal, filters?: GisLayerFilters): Promise<LayerFetchResult<AgricultureFeature>> {
    const cacheKey = buildGisCacheKey('gis_agriculture', filters);
    const cached = getCached<GeoJSONFeatureCollection<AgricultureFeature>>(cacheKey);
    if (cached) {
      return { data: cached, isLive: !IS_DEMO_MODE, source: 'Cache / Memory' };
    }

    if (IS_DEMO_MODE) {
      const fallback = mockAgriculture as unknown as GeoJSONFeatureCollection<AgricultureFeature>;
      setCache(cacheKey, fallback);
      return { data: fallback, isLive: false, source: 'Sensus Pertanian BPS Aceh (Mode Demo)' };
    }

    return withDeduplicatedFetch(cacheKey, async () => {
      const endpoint = resolveGeoJsonEndpoint('/pertanian/lands/geojson', '/public/geojson/lands');
      const response = await api.get(endpoint, { params: buildGisQueryParams(filters) });
      const raw = response.data;
      if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
        throw new Error('Format response GeoJSON pertanian dari API tidak valid.');
      }

      const sanitizedFeatures: AgricultureFeature[] = (raw.features as RawGeoFeature[])
        .filter((f) => isPolygonGeometry(f?.geometry))
        .map((f) => {
          const id = (f.properties?.id ?? f.id ?? 0) as number;
          const commodity = String(f.properties?.commodity || 'Lainnya');
          const areaSize = Number(f.properties?.area_ha ?? f.properties?.area_size ?? 0);

          return {
            type: 'Feature',
            id: f.id ?? id,
            geometry: f.geometry as AgricultureFeature['geometry'],
            properties: {
              id,
              land_name: String(f.properties?.land_name || `Lahan ${commodity} #${id}`),
              commodity,
              land_use_type: f.properties?.land_use_type ? String(f.properties.land_use_type) : undefined,
              area_ha: Number.isFinite(areaSize) ? areaSize : 0,
              regency: resolveRegionLabel(f.properties, 'regency', 'Aceh'),
              district: resolveRegionLabel(f.properties, 'district', ''),
              estimated_yield_ton:
                f.properties?.estimated_yield_ton != null
                  ? Number(f.properties.estimated_yield_ton)
                  : undefined,
              suitability_class: f.properties?.suitability_class as
                | AgricultureFeature['properties']['suitability_class']
                | undefined,
            },
          };
        });

      const collection: GeoJSONFeatureCollection<AgricultureFeature> = {
        type: 'FeatureCollection',
        features: sanitizedFeatures,
      };
      setCache(cacheKey, collection);
      return { data: collection, isLive: true, source: `Laravel API (${endpoint})` };
    }, signal);
  },

  /**
   * 6. Ambil batas administrasi & kepadatan penduduk untuk Choropleth (GeoJSON Polygon/MultiPolygon)
   */
  async getPopulationDistrictsGeoJSON(signal?: AbortSignal, filters?: GisLayerFilters): Promise<LayerFetchResult<PopulationDistrictFeature>> {
    const cacheKey = buildGisCacheKey('gis_districts_population', filters);
    const cached = getCached<GeoJSONFeatureCollection<PopulationDistrictFeature>>(cacheKey);
    if (cached) {
      return { data: cached, isLive: !IS_DEMO_MODE, source: 'Cache / Memory' };
    }

    if (IS_DEMO_MODE) {
      const fallback = mockDistricts as unknown as GeoJSONFeatureCollection<PopulationDistrictFeature>;
      setCache(cacheKey, fallback);
      return { data: fallback, isLive: false, source: 'BPS Provinsi Aceh (Mode Demo)' };
    }

    return withDeduplicatedFetch(cacheKey, async () => {
      const endpoint = resolveGeoJsonEndpoint('/kependudukan/populations/geojson', '/public/geojson/populations');
      const response = await api.get(endpoint, { params: buildGisQueryParams(filters) });
      const raw = response.data;
      if (raw?.type !== 'FeatureCollection' || !Array.isArray(raw.features)) {
        throw new Error('Format response GeoJSON kependudukan dari API tidak valid.');
      }

      const sanitizedFeatures: PopulationDistrictFeature[] = (raw.features as RawGeoFeature[])
        .filter((f) => isPolygonGeometry(f?.geometry))
        .map((f) => {
          const id = (f.properties?.id ?? f.id ?? 0) as number;
          const totalPop = Number(
            f.properties?.total_population ?? f.properties?.jumlah_penduduk ?? 0,
          );
          const areaKm2 = Number(f.properties?.area_km2 ?? f.properties?.luas_km2 ?? 0);
          const density = Number(
            f.properties?.density_per_km2 ??
              f.properties?.kepadatan ??
              (areaKm2 > 0 ? Math.round(totalPop / areaKm2) : 0),
          );

          return {
            type: 'Feature',
            id: f.id ?? id,
            geometry: f.geometry as PopulationDistrictFeature['geometry'],
            properties: {
              id,
              regency_name: String(f.properties?.regency_name || f.properties?.wilayah || f.properties?.kecamatan || 'Aceh'),
              district_name: String(f.properties?.district_name || f.properties?.kecamatan || f.properties?.wilayah || 'Aceh'),
              total_population: Number.isFinite(totalPop) ? totalPop : 0,
              male_population: Number(f.properties?.male_population ?? f.properties?.laki_laki ?? 0),
              female_population: Number(f.properties?.female_population ?? f.properties?.perempuan ?? 0),
              area_km2: Number.isFinite(areaKm2) ? areaKm2 : 0,
              density_per_km2: Number.isFinite(density) ? density : 0,
              growth_rate_pct:
                f.properties?.growth_rate_pct != null ? Number(f.properties.growth_rate_pct) : undefined,
              is_ml_forecast:
                f.properties?.is_ml_forecast != null ? Boolean(f.properties.is_ml_forecast) : undefined,
              ml_forecast_year:
                f.properties?.ml_forecast_year != null ? Number(f.properties.ml_forecast_year) : undefined,
            },
          };
        });

      const collection: GeoJSONFeatureCollection<PopulationDistrictFeature> = {
        type: 'FeatureCollection',
        features: sanitizedFeatures,
      };
      setCache(cacheKey, collection);
      return { data: collection, isLive: true, source: `Laravel API (${endpoint})` };
    }, signal);
  },
};
