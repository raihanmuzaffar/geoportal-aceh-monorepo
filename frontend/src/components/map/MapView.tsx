import React, { useEffect, useMemo, useRef, useState } from 'react';
import { MapContainer, TileLayer, useMap, useMapEvents } from 'react-leaflet';
import L from 'leaflet';
import type { GeoJsonObject } from 'geojson';
import 'leaflet/dist/leaflet.css';
import { AlertCircle, Crosshair, Loader2, RotateCcw, Scan, Search, SlidersHorizontal, X } from 'lucide-react';

import type {
  BasemapType,
  LayerVisibilityState,
  GeoJSONFeatureCollection,
  SchoolPointFeature,
  HealthPointFeature,
  DisasterPointFeature,
  DisasterZoneFeature,
  PopulationDistrictFeature,
  AgricultureFeature,
} from './types';
import { BASEMAPS } from './types';
import { ACEH_CENTER, DEFAULT_ZOOM } from './utils/geoHelpers';
import './utils/customIcons';

import BasemapSwitcher from './BasemapSwitcher';
import LayerControl from './LayerControl';
import MapSchools from './MapSchools';
import MapHealth from './MapHealth';
import MapDisasterPoints from './MapDisasterPoints';
import MapPopulation from './MapPopulation';
import MapAgriculture from './MapAgriculture';
import MapDisasterZones from './MapDisasterZones';
import MapPublishedMlLayer from './MapPublishedMlLayer';
import { useGeoJSONLayers } from '../../hooks/useGeoJSONLayers';
import { IS_DEMO_MODE } from '../../config/appMode';
import CascadingRegionFilter from '../ui/CascadingRegionFilter';
import type { RegionFilterSelection } from '../../services/regionService';
import type { GisLayerFilters } from '../../services/gisService';
import {
  publicIntelligenceService,
  type PublicGisLayerItem,
} from '../../services/publicIntelligenceService';
import { sanitizeErrorMessage } from '../../utils/formatters';

import mockSchools from './mock/schoolsData.json';
import mockHealth from './mock/healthData.json';
import mockDisaster from './mock/disasterData.json';
import mockDistricts from './mock/acehDistricts.json';
import mockAgriculture from './mock/agricultureData.json';

const EMPTY_COLLECTION = {
  type: 'FeatureCollection' as const,
  features: [],
};

interface FocusTarget {
  feature: unknown;
  request: number;
}

interface SearchEntry {
  id: string;
  label: string;
  detail: string;
  category: string;
  feature: unknown;
}

function MapController({
  center,
  zoom,
  triggerReset,
  focusTarget,
}: {
  center: [number, number];
  zoom: number;
  triggerReset: number;
  focusTarget: FocusTarget | null;
}) {
  const map = useMap();

  useEffect(() => {
    if (triggerReset > 0) {
      map.closePopup();
      map.flyTo(center, zoom, { animate: true, duration: 1.2 });
    }
  }, [triggerReset, map, center, zoom]);

  useEffect(() => {
    if (!focusTarget) return;

    const layer = L.geoJSON(focusTarget.feature as GeoJsonObject);
    const bounds = layer.getBounds();

    if (bounds.isValid()) {
      map.fitBounds(bounds, { padding: [32, 32], maxZoom: 14 });
    }
  }, [focusTarget, map]);

  useEffect(() => {
    const handleResize = () => {
      map.invalidateSize();
    };

    const container = map.getContainer();
    const observer = new ResizeObserver(handleResize);
    observer.observe(container);
    if (container.parentElement) observer.observe(container.parentElement);

    window.addEventListener('resize', handleResize);
    const timer = setTimeout(handleResize, 200);

    return () => {
      observer.disconnect();
      window.removeEventListener('resize', handleResize);
      clearTimeout(timer);
    };
  }, [map]);

  return null;
}

function ViewportBoundsTracker({
  onBoundsChange,
}: {
  onBoundsChange: (bbox: string) => void;
}) {
  const timerRef = useRef<number | null>(null);
  const map = useMapEvents({
    moveend: () => {
      if (timerRef.current !== null) {
        window.clearTimeout(timerRef.current);
      }
      timerRef.current = window.setTimeout(() => {
        onBoundsChange(map.getBounds().toBBoxString());
      }, 300);
    },
  });

  useEffect(() => {
    onBoundsChange(map.getBounds().toBBoxString());
    return () => {
      if (timerRef.current !== null) {
        window.clearTimeout(timerRef.current);
      }
    };
  }, [map, onBoundsChange]);

  return null;
}

function propsOf(feature: { properties: unknown }): Record<string, unknown> {
  return (feature.properties ?? {}) as Record<string, unknown>;
}

function textOf(value: unknown, fallback = '-'): string {
  return value === null || value === undefined || value === '' ? fallback : String(value);
}

export interface MapViewProps {
  className?: string;
  height?: string;
  schoolsData?: GeoJSONFeatureCollection<SchoolPointFeature>;
  healthData?: GeoJSONFeatureCollection<HealthPointFeature>;
  disasterData?: GeoJSONFeatureCollection<DisasterPointFeature | DisasterZoneFeature>;
  populationData?: GeoJSONFeatureCollection<PopulationDistrictFeature>;
  agricultureData?: GeoJSONFeatureCollection<AgricultureFeature>;
}

export const MapView: React.FC<MapViewProps> = ({
  className = '',
  height = '560px',
  schoolsData,
  healthData,
  disasterData,
  populationData,
  agricultureData,
}) => {
  const [activeBasemap, setActiveBasemap] = useState<BasemapType>('osm');
  const [resetCounter, setResetCounter] = useState(0);
  const [searchQuery, setSearchQuery] = useState('');
  const [searchNotice, setSearchNotice] = useState('');
  const [focusTarget, setFocusTarget] = useState<FocusTarget | null>(null);
  const [dismissedError, setDismissedError] = useState(false);
  const [showRegionPanel, setShowRegionPanel] = useState(false);
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [useViewportBbox, setUseViewportBbox] = useState(false);
  const [viewportBbox, setViewportBbox] = useState<string | undefined>(undefined);
  const [publishedMlLayers, setPublishedMlLayers] = useState<PublicGisLayerItem[]>([]);
  const [activePublishedLayerIds, setActivePublishedLayerIds] = useState<string[]>([]);
  const [mlTargetFilter, setMlTargetFilter] = useState('');
  const [mlPeriodFilter, setMlPeriodFilter] = useState('');
  const [publishedGeoByLayerId, setPublishedGeoByLayerId] = useState<Record<string, GeoJSONFeatureCollection>>({});
  const [publishedLayerNotice, setPublishedLayerNotice] = useState<string | null>(null);
  const [selectedFeatureDetail, setSelectedFeatureDetail] = useState<{
    category: string;
    title: string;
    rows: Array<{ label: string; value: string }>;
  } | null>(null);

  useEffect(() => {
    if (!selectedFeatureDetail) return;
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setSelectedFeatureDetail(null);
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [selectedFeatureDetail]);

  const [layerVisibility, setLayerVisibility] = useState<LayerVisibilityState>({
    schools: true,
    healthFacilities: true,
    disasterPoints: true,
    populationChoropleth: true,
    agricultureLands: true,
    disasterZones: true,
    showMlPredictionsOnly: false,
  });

  const activeGisFilters = useMemo<GisLayerFilters | undefined>(() => {
    const next: GisLayerFilters = {};
    if (regionFilter.province_code) next.province_code = regionFilter.province_code;
    if (regionFilter.regency_code) next.regency_code = regionFilter.regency_code;
    if (regionFilter.district_code) next.district_code = regionFilter.district_code;
    if (regionFilter.village_code) next.village_code = regionFilter.village_code;
    if (useViewportBbox && viewportBbox) next.bbox = viewportBbox;
    return Object.keys(next).length > 0 ? next : undefined;
  }, [regionFilter, useViewportBbox, viewportBbox]);

  const { layers, metadata, isAnyLoading, errors, refetchAll } = useGeoJSONLayers(
    layerVisibility,
    activeGisFilters,
  );

  useEffect(() => {
    if (IS_DEMO_MODE) return;
    const controller = new AbortController();
    publicIntelligenceService
      .getPublicGisLayers(controller.signal)
      .then((catalog) => {
        if (controller.signal.aborted) return;
        const mlOnly = catalog.filter((item) => item.layer_type === 'published_ml_analysis');
        setPublishedMlLayers(mlOnly);
        if (mlOnly.length > 0) {
          setActivePublishedLayerIds((prev) => (prev.length > 0 ? prev : [mlOnly[0].id]));
        }
      })
      .catch((caught: unknown) => {
        if (!controller.signal.aborted) {
          setPublishedMlLayers([]);
          setPublishedLayerNotice(
            sanitizeErrorMessage(caught, 'Gagal memeriksa katalog layer analisis ML terpublikasi.'),
          );
        }
      });
    return () => controller.abort();
  }, []);

  useEffect(() => {
    if (IS_DEMO_MODE || activePublishedLayerIds.length === 0) return;
    const controller = new AbortController();
    const missing = activePublishedLayerIds.filter((id) => !publishedGeoByLayerId[id]);
    if (missing.length === 0) return;

    Promise.all(
      missing.map(async (layerId) => {
        const geo = await publicIntelligenceService.getPublishedLayerGeoJson(layerId, controller.signal);
        return [layerId, geo] as const;
      }),
    )
      .then((entries) => {
        if (controller.signal.aborted) return;
        setPublishedLayerNotice(null);
        setPublishedGeoByLayerId((prev) => {
          const next = { ...prev };
          for (const [id, data] of entries) {
            next[id] = data;
          }
          return next;
        });
      })
      .catch((caught: unknown) => {
        if (!controller.signal.aborted) {
          setPublishedLayerNotice(sanitizeErrorMessage(caught, 'Sebagian layer analisis ML terpublikasi gagal dimuat.'));
        }
      });

    return () => controller.abort();
  }, [activePublishedLayerIds, publishedGeoByLayerId]);

  const mlTargetOptions = useMemo(
    () =>
      Array.from(new Set(publishedMlLayers.map((layer) => layer.target).filter((target): target is string => Boolean(target))))
        .sort((a, b) => a.localeCompare(b)),
    [publishedMlLayers],
  );

  const mlPeriodOptions = useMemo(
    () =>
      Array.from(
        new Set(
          publishedMlLayers
            .map((layer) => layer.data_period)
            .filter((period): period is string => Boolean(period)),
        ),
      ).sort((a, b) => b.localeCompare(a)),
    [publishedMlLayers],
  );

  const filteredPublishedMlLayers = useMemo(
    () =>
      publishedMlLayers.filter(
        (layer) =>
          (!mlTargetFilter || layer.target === mlTargetFilter) &&
          (!mlPeriodFilter || layer.data_period === mlPeriodFilter),
      ),
    [publishedMlLayers, mlTargetFilter, mlPeriodFilter],
  );

  const togglePublishedLayer = (layerId: string) => {
    setActivePublishedLayerIds((prev) =>
      prev.includes(layerId) ? prev.filter((id) => id !== layerId) : [...prev, layerId],
    );
  };

  const rawError = !dismissedError
    ? Object.values(errors).find((err) => Boolean(err)) || null
    : null;
  const activeError = rawError ? sanitizeErrorMessage(rawError) : null;

  const activeSchools = useMemo(
    () =>
      (schoolsData ||
        layers.schools ||
        (IS_DEMO_MODE ? mockSchools : EMPTY_COLLECTION)) as unknown as GeoJSONFeatureCollection<SchoolPointFeature>,
    [schoolsData, layers.schools]
  );
  const activeHealth = useMemo(
    () =>
      (healthData ||
        layers.health ||
        (IS_DEMO_MODE ? mockHealth : EMPTY_COLLECTION)) as unknown as GeoJSONFeatureCollection<HealthPointFeature>,
    [healthData, layers.health]
  );
  const activeDisaster = useMemo(
    () =>
      (disasterData ||
        (layers.disasterPoints && layers.disasterZones
          ? {
              type: 'FeatureCollection',
              features: [...layers.disasterPoints.features, ...layers.disasterZones.features],
            }
          : layers.disasterPoints ||
            layers.disasterZones ||
            (IS_DEMO_MODE ? mockDisaster : EMPTY_COLLECTION))) as unknown as GeoJSONFeatureCollection<DisasterPointFeature | DisasterZoneFeature>,
    [disasterData, layers.disasterPoints, layers.disasterZones]
  );
  const activePopulation = useMemo(
    () =>
      (populationData ||
        layers.population ||
        (IS_DEMO_MODE ? mockDistricts : EMPTY_COLLECTION)) as unknown as GeoJSONFeatureCollection<PopulationDistrictFeature>,
    [populationData, layers.population]
  );
  const activeAgriculture = useMemo(
    () =>
      (agricultureData ||
        layers.agriculture ||
        (IS_DEMO_MODE ? mockAgriculture : EMPTY_COLLECTION)) as unknown as GeoJSONFeatureCollection<AgricultureFeature>,
    [agricultureData, layers.agriculture]
  );

  const searchIndex = useMemo(() => {
    const entries: SearchEntry[] = [];

    const addFeatures = <T extends { properties: unknown; id?: string | number }>(
      features: T[] | undefined,
      category: string,
      getName: (properties: Record<string, unknown>) => unknown,
      getDetail: (properties: Record<string, unknown>) => unknown
    ) => {
      features?.forEach((feature, index) => {
        const properties = propsOf(feature);
        const label = textOf(getName(properties), 'Objek tanpa nama');
        entries.push({
          id: `${category}-${textOf(feature.id, String(index))}`,
          label,
          detail: textOf(getDetail(properties), '-'),
          category,
          feature,
        });
      });
    };

    if (layerVisibility.schools) {
      addFeatures(activeSchools.features, 'Pendidikan', (p) => p.name, (p) => `${textOf(p.district, '-')}, ${textOf(p.regency, '-')}`);
    }

    if (layerVisibility.healthFacilities) {
      addFeatures(activeHealth.features, 'Kesehatan', (p) => p.name, (p) => `${textOf(p.district, '-')}, ${textOf(p.regency, '-')}`);
    }

    if (layerVisibility.disasterPoints) {
      addFeatures(
        activeDisaster.features.filter((feature) => feature.geometry.type === 'Point'),
        'Kejadian bencana',
        (p) => p.location_name,
        (p) => `${textOf(p.disaster_type, '-')} · ${textOf(p.regency, '-')}`
      );
    }

    if (layerVisibility.disasterZones) {
      addFeatures(
        activeDisaster.features.filter((feature) => {
          const isPolygon = feature.geometry.type === 'Polygon' || feature.geometry.type === 'MultiPolygon';
          if (!isPolygon) return false;
          if (!layerVisibility.showMlPredictionsOnly) return true;
          return Boolean(propsOf(feature).is_ml_prediction);
        }),
        'Zona bencana',
        (p) => p.zone_name,
        (p) => `${textOf(p.susceptibility_level, '-')} · ${textOf(p.regency, '-')}`
      );
    }

    if (layerVisibility.populationChoropleth) {
      addFeatures(
        activePopulation.features,
        'Kependudukan',
        (p) => p.district_name || p.regency_name,
        (p) => `${textOf(p.regency_name, '-')} · ${textOf(p.density_per_km2, '-')} jiwa/km²`
      );
    }

    if (layerVisibility.agricultureLands) {
      addFeatures(
        activeAgriculture.features,
        'Pertanian',
        (p) => p.land_name,
        (p) => `${textOf(p.commodity, '-')} · ${textOf(p.regency, '-')}`
      );
    }

    return entries;
  }, [
    activeSchools,
    activeHealth,
    activeDisaster,
    activePopulation,
    activeAgriculture,
    layerVisibility,
  ]);

  const matches = useMemo(() => {
    const query = searchQuery.trim().toLocaleLowerCase('id-ID');
    if (!query) return [];

    return searchIndex
      .filter((entry) => `${entry.label} ${entry.detail} ${entry.category}`.toLocaleLowerCase('id-ID').includes(query))
      .slice(0, 12);
  }, [searchIndex, searchQuery]);

  const activeLayerCount = Object.entries(layerVisibility).filter(
    ([key, value]) => key !== 'showMlPredictionsOnly' && value
  ).length;

  const currentBasemap = BASEMAPS[activeBasemap];

  const toggleLayer = (key: keyof LayerVisibilityState) => {
    setLayerVisibility((previous) => ({
      ...previous,
      [key]: !previous[key],
    }));
  };

  const handleSearch = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const query = searchQuery.trim();
    const normalized = query.toLocaleLowerCase('id-ID');

    if (!query) {
      setSearchNotice('Ketik nama wilayah, sekolah, faskes, atau kejadian.');
      return;
    }

    const exact = searchIndex.find((entry) => entry.label.toLocaleLowerCase('id-ID') === normalized);
    const match = exact ?? matches[0];

    if (!match) {
      setSearchNotice(`Objek “${query}” tidak ditemukan pada lapisan yang aktif.`);
      return;
    }

    setSearchQuery(match.label);
    setSearchNotice(`${match.category}: ${match.label}. Peta difokuskan ke objek.`);
    setFocusTarget((previous) => ({ feature: match.feature, request: (previous?.request ?? 0) + 1 }));
  };

  return (
    <div
      className={`geo-map geo-scope relative flex w-full flex-col overflow-hidden rounded-geo border border-geoline bg-white ${className}`}
      style={{ height }}
    >
      <div className="shrink-0 border-b border-geoline bg-white p-3">
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <form onSubmit={handleSearch} role="search" className="flex w-full items-center gap-2 sm:max-w-xl">
            <div className="relative min-w-0 flex-1">
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-geoink-muted" aria-hidden="true" />
              <input
                type="search"
                value={searchQuery}
                onChange={(event) => {
                  setSearchQuery(event.target.value);
                  setSearchNotice('');
                }}
                list="map-search-options"
                aria-label="Cari objek pada peta"
                placeholder="Cari wilayah, sekolah, faskes, atau kejadian"
                className="h-11 w-full rounded-geo border border-geoline-strong bg-white pl-9 pr-11 text-sm text-navy placeholder:text-geoink-muted focus:border-azure focus:outline-none focus:ring-2 focus:ring-geofocus focus:ring-offset-1"
              />
              {searchQuery ? (
                <button
                  type="button"
                  onClick={() => {
                    setSearchQuery('');
                    setSearchNotice('');
                  }}
                  aria-label="Hapus pencarian"
                  className="absolute right-1 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-geo text-geoink-muted hover:bg-shell"
                >
                  <X className="h-4 w-4" aria-hidden="true" />
                </button>
              ) : null}
              <datalist id="map-search-options">
                {matches.map((match) => (
                  <option key={match.id} value={match.label}>
                    {match.detail}
                  </option>
                ))}
              </datalist>
            </div>
            <button
              type="submit"
              className="h-11 shrink-0 rounded-geo bg-azure px-4 text-sm font-semibold text-white hover:bg-azure-deep"
            >
              Cari
            </button>
          </form>

          <div className="flex shrink-0 items-center gap-2 overflow-x-auto pb-1 sm:pb-0">
            <button
              type="button"
              onClick={() => setShowRegionPanel((prev) => !prev)}
              aria-expanded={showRegionPanel}
              className={`flex h-11 shrink-0 items-center gap-2 rounded-geo border px-3 text-xs font-medium shadow-sm sm:text-sm ${
                activeGisFilters
                  ? 'border-azure bg-azure/10 text-azure'
                  : 'border-geoline bg-white text-navy hover:bg-shell'
              }`}
            >
              <SlidersHorizontal className="h-4 w-4" aria-hidden="true" />
              <span>Filter Wilayah</span>
            </button>
            <BasemapSwitcher activeBasemap={activeBasemap} onChangeBasemap={setActiveBasemap} />
            <LayerControl
              visibility={layerVisibility}
              onToggleLayer={toggleLayer}
              isLoading={isAnyLoading}
              metadata={metadata}
              publishedMlLayers={filteredPublishedMlLayers}
              activePublishedLayerIds={activePublishedLayerIds}
              onTogglePublishedLayer={togglePublishedLayer}
              mlTargetFilter={mlTargetFilter}
              mlPeriodFilter={mlPeriodFilter}
              mlTargetOptions={mlTargetOptions}
              mlPeriodOptions={mlPeriodOptions}
              onMlTargetFilterChange={setMlTargetFilter}
              onMlPeriodFilterChange={setMlPeriodFilter}
            />
            <button
              type="button"
              onClick={() => setResetCounter((previous) => previous + 1)}
              title="Kembalikan tampilan ke pusat Aceh"
              className="flex h-11 shrink-0 items-center gap-2 rounded-geo border border-geoline bg-white px-3 text-xs font-medium text-navy shadow-sm hover:bg-shell sm:text-sm"
            >
              <RotateCcw className="h-4 w-4 text-geoink-muted" aria-hidden="true" />
              <span className="hidden lg:inline">Pusat Aceh</span>
            </button>
          </div>
        </div>

        {showRegionPanel ? (
          <div className="mt-3 border-t border-geoline pt-3">
            <CascadingRegionFilter
              value={regionFilter}
              onChange={setRegionFilter}
              variant="compact"
            />
            <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
              <button
                type="button"
                aria-pressed={useViewportBbox}
                onClick={() => setUseViewportBbox((prev) => !prev)}
                className={`inline-flex min-h-[44px] items-center gap-2 rounded-geo border px-3 text-xs font-medium ${
                  useViewportBbox
                    ? 'border-azure bg-azure text-white'
                    : 'border-geoline-strong bg-white text-navy hover:bg-shell'
                }`}
              >
                <Scan className="h-4 w-4" aria-hidden="true" />
                {useViewportBbox
                  ? 'Filter BBox Area Peta Aktif'
                  : 'Filter Sesuai Area Peta (BBox)'}
              </button>
              {activeGisFilters ? (
                <span className="text-xs text-geoink-muted">
                  Filter spasial aktif dikirim ke endpoint GeoJSON PostGIS.
                </span>
              ) : null}
            </div>
          </div>
        ) : null}

        {searchNotice ? (
          <p role="status" className="mt-2 border-t border-geoline pt-2 text-xs text-geoink-muted">
            {searchNotice}
          </p>
        ) : null}
      </div>

      <div className="relative min-h-0 flex-1">
        {isAnyLoading ? (
          <div
            className="absolute inset-0 z-[1050] flex items-center justify-center"
            style={{ backgroundColor: 'rgba(13, 36, 56, 0.38)' }}
            aria-live="polite"
          >
            <div className="flex items-center gap-3 rounded-geo border border-geoline bg-white px-4 py-3 shadow-geo">
              <Loader2 className="h-5 w-5 animate-spin text-azure" aria-hidden="true" />
              <span className="text-sm font-medium text-navy">Memuat lapisan spasial</span>
            </div>
          </div>
        ) : null}

        {publishedLayerNotice ? (
          <div
            role="status"
            className="pointer-events-none absolute right-4 top-4 z-[1000] max-w-sm rounded-geo border border-geoline-strong bg-white/95 px-3 py-2 text-xs text-geoink shadow-geo"
          >
            {publishedLayerNotice}
          </div>
        ) : null}

        {activeError ? (
          <div
            role="alert"
            className="absolute bottom-4 left-4 right-4 z-[1000] flex items-center justify-between gap-3 rounded-geo border border-geodanger bg-geodanger-soft px-4 py-3 text-sm text-geodanger shadow-geo"
          >
            <div className="flex items-start gap-2">
              <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
              <span>{activeError}</span>
            </div>
            <div className="flex shrink-0 items-center gap-2">
              <button
                type="button"
                onClick={() => {
                  setDismissedError(false);
                  void refetchAll();
                }}
                className="rounded-geo border border-geodanger bg-white px-3 py-1.5 text-xs font-semibold text-geodanger hover:bg-geodanger-soft"
              >
                Coba lagi
              </button>
              <button
                type="button"
                onClick={() => setDismissedError(true)}
                aria-label="Tutup notifikasi kesalahan layer"
                className="flex h-11 w-11 shrink-0 items-center justify-center rounded-geo hover:bg-white"
              >
                <X className="h-4 w-4" aria-hidden="true" />
              </button>
            </div>
          </div>
        ) : !isAnyLoading && activeLayerCount > 0 && searchIndex.length === 0 && publishedMlLayers.length === 0 ? (
          <div
            role="status"
            className="pointer-events-none absolute bottom-4 left-4 z-[1000] max-w-md rounded-geo border border-geoline-strong bg-white/95 px-4 py-2.5 text-xs text-geoink-muted shadow-geo"
          >
            Belum ada layer analisis yang dipublikasikan. Peta dasar tetap dapat dijelajahi.
          </div>
        ) : null}

        <MapContainer
          center={ACEH_CENTER}
          zoom={DEFAULT_ZOOM}
          style={{ height: '100%', width: '100%' }}
          scrollWheelZoom={true}
        >
          <MapController
            center={ACEH_CENTER}
            zoom={DEFAULT_ZOOM}
            triggerReset={resetCounter}
            focusTarget={focusTarget}
          />
          <ViewportBoundsTracker onBoundsChange={setViewportBbox} />

          <TileLayer
            key={activeBasemap}
            url={currentBasemap.url}
            attribution={currentBasemap.attribution}
            maxZoom={currentBasemap.maxZoom || 19}
          />

          {layerVisibility.populationChoropleth ? <MapPopulation data={activePopulation} /> : null}
          {layerVisibility.agricultureLands ? <MapAgriculture data={activeAgriculture} /> : null}
          {layerVisibility.disasterZones ? (
            <MapDisasterZones
              data={activeDisaster}
              showMlOnly={layerVisibility.showMlPredictionsOnly}
            />
          ) : null}
          {layerVisibility.schools ? (
            <MapSchools
              data={activeSchools}
              onSelectSchool={(feature) => {
                const p = propsOf(feature);
                setSelectedFeatureDetail({
                  category: 'Pendidikan',
                  title: textOf(p.name, 'Satuan Pendidikan'),
                  rows: [
                    { label: 'Jenjang', value: textOf(p.level) },
                    { label: 'Status', value: textOf(p.status) },
                    { label: 'Wilayah', value: textOf(p.regency ?? p.district) },
                    { label: 'Alamat', value: textOf(p.address) },
                    { label: 'Jumlah siswa', value: textOf(p.students_count) },
                  ],
                });
              }}
            />
          ) : null}
          {layerVisibility.healthFacilities ? (
            <MapHealth
              data={activeHealth}
              onSelectFacility={(feature) => {
                const p = propsOf(feature);
                setSelectedFeatureDetail({
                  category: 'Kesehatan',
                  title: textOf(p.name, 'Fasilitas Kesehatan'),
                  rows: [
                    { label: 'Jenis', value: textOf(p.type) },
                    { label: 'Wilayah', value: textOf(p.regency ?? p.district) },
                    { label: 'Alamat', value: textOf(p.address) },
                    { label: 'Kapasitas tempat tidur', value: textOf(p.capacity) },
                  ],
                });
              }}
            />
          ) : null}
          {layerVisibility.disasterPoints ? (
            <MapDisasterPoints
              data={activeDisaster}
              onSelectIncident={(feature) => {
                const p = propsOf(feature);
                setSelectedFeatureDetail({
                  category: 'Kejadian Bencana',
                  title: textOf(p.title ?? p.disaster_type, 'Kejadian Bencana'),
                  rows: [
                    { label: 'Jenis bencana', value: textOf(p.disaster_type) },
                    { label: 'Tingkat dampak', value: textOf(p.impact_level) },
                    { label: 'Wilayah', value: textOf(p.regency ?? p.district) },
                    { label: 'Status verifikasi', value: textOf(p.verification_status) },
                    { label: 'Korban jiwa', value: textOf(p.casualties, '0') },
                    { label: 'Pengungsi', value: textOf(p.displaced_people, '0') },
                  ],
                });
              }}
            />
          ) : null}
          {filteredPublishedMlLayers
            .filter((layerMeta) => activePublishedLayerIds.includes(layerMeta.id) && publishedGeoByLayerId[layerMeta.id])
            .map((layerMeta) => (
              <MapPublishedMlLayer
                key={layerMeta.id}
                layerMeta={layerMeta}
                data={publishedGeoByLayerId[layerMeta.id]}
                onSelect={setSelectedFeatureDetail}
              />
            ))}
        </MapContainer>

        {selectedFeatureDetail ? (
          <aside
            role="dialog"
            aria-label={`Detail fitur ${selectedFeatureDetail.title}`}
            className="absolute bottom-4 right-4 z-[1100] w-80 max-w-[calc(100%-2rem)] rounded-geo border border-geoline-strong bg-white p-4 shadow-geo"
          >
            <div className="flex items-start justify-between gap-3">
              <div>
                <p className="text-[11px] font-semibold uppercase tracking-wide text-forest">
                  {selectedFeatureDetail.category}
                </p>
                <h3 className="mt-0.5 text-sm font-semibold text-geoink">
                  {selectedFeatureDetail.title}
                </h3>
              </div>
              <button
                type="button"
                onClick={() => setSelectedFeatureDetail(null)}
                aria-label="Tutup panel detail fitur"
                className="flex h-11 w-11 shrink-0 items-center justify-center rounded-geo text-geoink-muted hover:bg-geopaper"
              >
                <X className="h-4 w-4" aria-hidden="true" />
              </button>
            </div>
            <dl className="mt-3 divide-y divide-geoline border-t border-geoline text-xs">
              {selectedFeatureDetail.rows.map((row) => (
                <div key={row.label} className="flex items-center justify-between gap-3 py-1.5">
                  <dt className="text-geoink-muted">{row.label}</dt>
                  <dd className="text-right font-medium text-geoink">{row.value}</dd>
                </div>
              ))}
            </dl>
          </aside>
        ) : null}
      </div>

      <div className="flex shrink-0 items-center justify-between gap-3 border-t border-geoline bg-white px-3 py-2 text-xs text-geoink-muted">
        <span className="flex items-center gap-1.5">
          <Crosshair className="h-3.5 w-3.5 text-azure" aria-hidden="true" />
          {activeLayerCount} lapisan aktif · {searchIndex.length} objek terindeks
        </span>
        <span className="hidden sm:inline">{currentBasemap.name}</span>
      </div>
    </div>
  );
};

export default MapView;
