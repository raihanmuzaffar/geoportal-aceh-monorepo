import { useState, useEffect, useRef, useCallback, useMemo } from 'react';
import { gisService, type GisLayerFilters, type LayerFetchResult } from '../services/gisService';
import type {
  GeoJSONFeatureCollection,
  SchoolPointFeature,
  HealthPointFeature,
  DisasterPointFeature,
  DisasterZoneFeature,
  PopulationDistrictFeature,
  AgricultureFeature,
  LayerVisibilityState,
} from '../components/map/types';

export interface LayerMetadata {
  isLive: boolean;
  source: string;
  count: number;
}

export interface GeoJSONLayersState {
  schools: GeoJSONFeatureCollection<SchoolPointFeature> | null;
  health: GeoJSONFeatureCollection<HealthPointFeature> | null;
  disasterPoints: GeoJSONFeatureCollection<DisasterPointFeature> | null;
  disasterZones: GeoJSONFeatureCollection<DisasterZoneFeature> | null;
  population: GeoJSONFeatureCollection<PopulationDistrictFeature> | null;
  agriculture: GeoJSONFeatureCollection<AgricultureFeature> | null;
}

export interface UseGeoJSONLayersReturn {
  layers: GeoJSONLayersState;
  metadata: Record<string, LayerMetadata>;
  loading: Record<string, boolean>;
  isAnyLoading: boolean;
  errors: Record<string, string | null>;
  refetchLayer: (layerKey: keyof GeoJSONLayersState) => Promise<void>;
  refetchAll: () => Promise<void>;
}

export function useGeoJSONLayers(
  visibility?: LayerVisibilityState,
  filters?: GisLayerFilters,
): UseGeoJSONLayersReturn {
  const [layers, setLayers] = useState<GeoJSONLayersState>({
    schools: null,
    health: null,
    disasterPoints: null,
    disasterZones: null,
    population: null,
    agriculture: null,
  });

  const [metadata, setMetadata] = useState<Record<string, LayerMetadata>>({});
  const [loading, setLoading] = useState<Record<string, boolean>>({});
  const [errors, setErrors] = useState<Record<string, string | null>>({});

  const normalizedFilters = useMemo<GisLayerFilters | undefined>(() => {
    if (!filters) return undefined;
    const next: GisLayerFilters = {};
    if (filters.province_code) next.province_code = filters.province_code;
    if (filters.regency_code) next.regency_code = filters.regency_code;
    if (filters.district_code) next.district_code = filters.district_code;
    if (filters.village_code) next.village_code = filters.village_code;
    if (filters.bbox) next.bbox = filters.bbox;
    return Object.keys(next).length > 0 ? next : undefined;
  }, [filters]);
  const filtersKey = JSON.stringify(normalizedFilters ?? {});
  const prevFiltersKeyRef = useRef(filtersKey);

  // AbortController refs to allow request cancellation on unmount and avoid stale state
  const abortControllersRef = useRef<Map<string, AbortController>>(new Map());
  const attemptedRef = useRef<Set<keyof GeoJSONLayersState>>(new Set());

  const fetchLayer = useCallback(
    async <T>(
      layerKey: keyof GeoJSONLayersState,
      fetcher: (signal?: AbortSignal) => Promise<LayerFetchResult<T>>,
      setter: (data: GeoJSONFeatureCollection<T>) => void
    ) => {
      attemptedRef.current.add(layerKey);

      // Cancel previous pending request for this layer if any
      const existingCtrl = abortControllersRef.current.get(layerKey);
      if (existingCtrl) {
        existingCtrl.abort();
      }

      const controller = new AbortController();
      abortControllersRef.current.set(layerKey, controller);

      setLoading((prev) => ({ ...prev, [layerKey]: true }));
      setErrors((prev) => ({ ...prev, [layerKey]: null }));

      try {
        const result = await fetcher(controller.signal);
        if (abortControllersRef.current.get(layerKey) !== controller) {
          return;
        }
        setter(result.data);
        setMetadata((prev) => ({
          ...prev,
          [layerKey]: {
            isLive: result.isLive,
            source: result.source,
            count: result.data.features?.length || 0,
          },
        }));
      } catch (err: unknown) {
        if (controller.signal.aborted) {
          attemptedRef.current.delete(layerKey);
          return;
        }
        const msg = err instanceof Error ? err.message : 'Gagal memuat layer spasial';
        setErrors((prev) => ({ ...prev, [layerKey]: msg }));
      } finally {
        if (abortControllersRef.current.get(layerKey) === controller) {
          setLoading((prev) => ({ ...prev, [layerKey]: false }));
        }
      }
    },
    []
  );

  const fetchSchools = useCallback(
    () =>
      fetchLayer(
        'schools',
        (sig) => gisService.getSchoolsGeoJSON(sig, normalizedFilters),
        (data) => setLayers((prev) => ({ ...prev, schools: data }))
      ),
    [fetchLayer, normalizedFilters]
  );

  const fetchHealth = useCallback(
    () =>
      fetchLayer(
        'health',
        (sig) => gisService.getHealthGeoJSON(sig, normalizedFilters),
        (data) => setLayers((prev) => ({ ...prev, health: data }))
      ),
    [fetchLayer, normalizedFilters]
  );

  const fetchDisasterPoints = useCallback(
    () =>
      fetchLayer(
        'disasterPoints',
        (sig) => gisService.getDisasterIncidentsGeoJSON(sig, normalizedFilters),
        (data) => setLayers((prev) => ({ ...prev, disasterPoints: data }))
      ),
    [fetchLayer, normalizedFilters]
  );

  const fetchDisasterZones = useCallback(
    () =>
      fetchLayer(
        'disasterZones',
        (sig) => gisService.getDisasterZonesGeoJSON(sig, normalizedFilters),
        (data) => setLayers((prev) => ({ ...prev, disasterZones: data }))
      ),
    [fetchLayer, normalizedFilters]
  );

  const fetchPopulation = useCallback(
    () =>
      fetchLayer(
        'population',
        (sig) => gisService.getPopulationDistrictsGeoJSON(sig, normalizedFilters),
        (data) => setLayers((prev) => ({ ...prev, population: data }))
      ),
    [fetchLayer, normalizedFilters]
  );

  const fetchAgriculture = useCallback(
    () =>
      fetchLayer(
        'agriculture',
        (sig) => gisService.getAgricultureGeoJSON(sig, normalizedFilters),
        (data) => setLayers((prev) => ({ ...prev, agriculture: data }))
      ),
    [fetchLayer, normalizedFilters]
  );

  const refetchLayer = useCallback(
    async (layerKey: keyof GeoJSONLayersState) => {
      switch (layerKey) {
        case 'schools':
          return fetchSchools();
        case 'health':
          return fetchHealth();
        case 'disasterPoints':
          return fetchDisasterPoints();
        case 'disasterZones':
          return fetchDisasterZones();
        case 'population':
          return fetchPopulation();
        case 'agriculture':
          return fetchAgriculture();
      }
    },
    [fetchSchools, fetchHealth, fetchDisasterPoints, fetchDisasterZones, fetchPopulation, fetchAgriculture]
  );

  const refetchAll = useCallback(async () => {
    await Promise.allSettled([
      fetchSchools(),
      fetchHealth(),
      fetchDisasterPoints(),
      fetchDisasterZones(),
      fetchPopulation(),
      fetchAgriculture(),
    ]);
  }, [fetchSchools, fetchHealth, fetchDisasterPoints, fetchDisasterZones, fetchPopulation, fetchAgriculture]);

  // Reset cached attempt flags whenever spatial or region filters change
  useEffect(() => {
    if (prevFiltersKeyRef.current !== filtersKey) {
      prevFiltersKeyRef.current = filtersKey;
      attemptedRef.current.clear();
      setLayers({
        schools: null,
        health: null,
        disasterPoints: null,
        disasterZones: null,
        population: null,
        agriculture: null,
      });
    }
  }, [filtersKey]);

  // Load visible layers initially or when visibility changes (without retry loop on error)
  useEffect(() => {
    if (!visibility) {
      if (attemptedRef.current.size === 0) {
        void refetchAll();
      }
      return;
    }

    if (visibility.schools && !layers.schools && !attemptedRef.current.has('schools')) {
      void fetchSchools();
    }
    if (visibility.healthFacilities && !layers.health && !attemptedRef.current.has('health')) {
      void fetchHealth();
    }
    if (visibility.disasterPoints && !layers.disasterPoints && !attemptedRef.current.has('disasterPoints')) {
      void fetchDisasterPoints();
    }
    if (visibility.disasterZones && !layers.disasterZones && !attemptedRef.current.has('disasterZones')) {
      void fetchDisasterZones();
    }
    if (visibility.populationChoropleth && !layers.population && !attemptedRef.current.has('population')) {
      void fetchPopulation();
    }
    if (visibility.agricultureLands && !layers.agriculture && !attemptedRef.current.has('agriculture')) {
      void fetchAgriculture();
    }
  }, [
    visibility,
    layers.schools,
    layers.health,
    layers.disasterPoints,
    layers.disasterZones,
    layers.population,
    layers.agriculture,
    fetchSchools,
    fetchHealth,
    fetchDisasterPoints,
    fetchDisasterZones,
    fetchPopulation,
    fetchAgriculture,
    refetchAll,
  ]);

  // Cleanup on unmount: abort ongoing requests and allow remount (StrictMode) to refetch aborted layers
  useEffect(() => {
    const controllers = abortControllersRef.current;
    const attempted = attemptedRef.current;
    return () => {
      controllers.forEach((ctrl, key) => {
        ctrl.abort();
        attempted.delete(key as keyof GeoJSONLayersState);
      });
      controllers.clear();
    };
  }, []);

  const isAnyLoading = Object.values(loading).some(Boolean);

  return {
    layers,
    metadata,
    loading,
    isAnyLoading,
    errors,
    refetchLayer,
    refetchAll,
  };
}
