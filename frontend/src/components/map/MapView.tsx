import React, { useEffect, useMemo, useState } from 'react';
import { MapContainer, TileLayer, useMap } from 'react-leaflet';
import L from 'leaflet';
import type { GeoJsonObject } from 'geojson';
import 'leaflet/dist/leaflet.css';
import { AlertCircle, Crosshair, Loader2, RotateCcw, Search, X } from 'lucide-react';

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
import { useGeoJSONLayers } from '../../hooks/useGeoJSONLayers';

import mockSchools from './mock/schoolsData.json';
import mockHealth from './mock/healthData.json';
import mockDisaster from './mock/disasterData.json';
import mockDistricts from './mock/acehDistricts.json';
import mockAgriculture from './mock/agricultureData.json';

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

  const [layerVisibility, setLayerVisibility] = useState<LayerVisibilityState>({
    schools: true,
    healthFacilities: true,
    disasterPoints: true,
    populationChoropleth: true,
    agricultureLands: true,
    disasterZones: true,
    showMlPredictionsOnly: false,
  });

  const { layers, metadata, isAnyLoading, errors } = useGeoJSONLayers(layerVisibility);

  const activeError = !dismissedError
    ? Object.values(errors).find((err) => Boolean(err)) || null
    : null;

  const activeSchools = useMemo(
    () => (schoolsData || layers.schools || mockSchools) as unknown as GeoJSONFeatureCollection<SchoolPointFeature>,
    [schoolsData, layers.schools]
  );
  const activeHealth = useMemo(
    () => (healthData || layers.health || mockHealth) as unknown as GeoJSONFeatureCollection<HealthPointFeature>,
    [healthData, layers.health]
  );
  const activeDisaster = useMemo(
    () => (disasterData ||
      (layers.disasterPoints && layers.disasterZones
        ? {
            type: 'FeatureCollection',
            features: [...layers.disasterPoints.features, ...layers.disasterZones.features],
          }
        : layers.disasterPoints || layers.disasterZones || mockDisaster)) as unknown as GeoJSONFeatureCollection<DisasterPointFeature | DisasterZoneFeature>,
    [disasterData, layers.disasterPoints, layers.disasterZones]
  );
  const activePopulation = useMemo(
    () => (populationData || layers.population || mockDistricts) as unknown as GeoJSONFeatureCollection<PopulationDistrictFeature>,
    [populationData, layers.population]
  );
  const activeAgriculture = useMemo(
    () => (agricultureData || layers.agriculture || mockAgriculture) as unknown as GeoJSONFeatureCollection<AgricultureFeature>,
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
            <BasemapSwitcher activeBasemap={activeBasemap} onChangeBasemap={setActiveBasemap} />
            <LayerControl
              visibility={layerVisibility}
              onToggleLayer={toggleLayer}
              isLoading={isAnyLoading}
              metadata={metadata}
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

        {activeError ? (
          <div className="absolute bottom-4 left-4 right-4 z-[1000] flex items-start justify-between gap-3 rounded-geo border border-geodanger bg-geodanger-soft px-4 py-3 text-sm text-geodanger shadow-geo">
            <div className="flex items-start gap-2">
              <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
              <span>{activeError}</span>
            </div>
            <button
              type="button"
              onClick={() => setDismissedError(true)}
              aria-label="Tutup notifikasi kesalahan layer"
              className="flex h-11 w-11 shrink-0 items-center justify-center rounded-geo hover:bg-white"
            >
              <X className="h-4 w-4" aria-hidden="true" />
            </button>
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
          {layerVisibility.schools ? <MapSchools data={activeSchools} /> : null}
          {layerVisibility.healthFacilities ? <MapHealth data={activeHealth} /> : null}
          {layerVisibility.disasterPoints ? <MapDisasterPoints data={activeDisaster} /> : null}
        </MapContainer>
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
