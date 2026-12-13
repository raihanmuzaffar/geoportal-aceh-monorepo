import { useCallback, useMemo, useRef } from 'react';
import { GeoJSON, MapContainer, TileLayer, useMap } from 'react-leaflet';
import type { Feature, GeoJsonObject } from 'geojson';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { RefreshCw, RotateCcw, ZoomIn, ZoomOut } from 'lucide-react';
import type { RegencyStatRow } from './educationAnalyticsUtils';
import { buildSafeTooltipElement } from '../../map/utils/geoHelpers';

export interface RegencyGeoFeature {
  type: 'Feature';
  geometry: { type: string; coordinates: unknown } | null;
  properties: {
    id?: number;
    kode_kabupaten_kota?: string;
    nama_kabupaten_kota?: string;
    tipe_wilayah?: string;
    kode_provinsi?: string;
  };
}

export interface RegencyGeoCollection {
  type: 'FeatureCollection';
  features: RegencyGeoFeature[];
}

interface EducationChoroplethMapProps {
  geoJson: RegencyGeoCollection | null;
  regencyStats: RegencyStatRow[];
  selectedRegencyCode: string;
  onSelectRegency: (code: string) => void;
  isLoading: boolean;
  error: string | null;
  onRetry: () => void;
}

type ChoroplethMetric = 'rls' | 'ratio' | 'schools';

function MapZoomControls() {
  const map = useMap();
  return (
    <div
      className="leaflet-top leaflet-right"
      style={{ pointerEvents: 'auto', margin: 8, display: 'flex', gap: 4 }}
    >
      <button
        type="button"
        onClick={() => map.zoomIn()}
        className="edu-btn"
        style={{ height: 28, padding: '0 8px', fontSize: 12 }}
        aria-label="Perbesar peta"
        title="Perbesar peta"
      >
        <ZoomIn className="h-3.5 w-3.5" />
      </button>
      <button
        type="button"
        onClick={() => map.zoomOut()}
        className="edu-btn"
        style={{ height: 28, padding: '0 8px', fontSize: 12 }}
        aria-label="Perkecil peta"
        title="Perkecil peta"
      >
        <ZoomOut className="h-3.5 w-3.5" />
      </button>
      <button
        type="button"
        onClick={() => map.setView([4.35, 96.75], 7)}
        className="edu-btn"
        style={{ height: 28, padding: '0 8px', fontSize: 12 }}
        aria-label="Reset zoom peta"
        title="Reset zoom peta"
      >
        <RotateCcw className="h-3.5 w-3.5" />
      </button>
    </div>
  );
}

function getMetricColor(value: number | null, metric: ChoroplethMetric): string {
  if (value === null || !Number.isFinite(value)) return '#e2e8f0';
  if (metric === 'rls') {
    if (value >= 11.0) return '#0e2f66';
    if (value >= 10.0) return '#1f4e9c';
    if (value >= 9.0) return '#4d82cc';
    return '#9ecae1';
  }
  if (metric === 'ratio') {
    if (value >= 20) return '#0e2f66';
    if (value >= 15) return '#1f4e9c';
    if (value >= 10) return '#4d82cc';
    return '#9ecae1';
  }
  if (value >= 250) return '#0e2f66';
  if (value >= 150) return '#1f4e9c';
  if (value >= 75) return '#4d82cc';
  return '#9ecae1';
}

export default function EducationChoroplethMap({
  geoJson,
  regencyStats,
  selectedRegencyCode,
  onSelectRegency,
  isLoading,
  error,
  onRetry,
}: EducationChoroplethMapProps) {
  const geoJsonRef = useRef<L.GeoJSON | null>(null);

  const statsByCode = useMemo(() => {
    const map = new Map<string, RegencyStatRow>();
    for (const row of regencyStats) {
      map.set(row.code, row);
    }
    return map;
  }, [regencyStats]);

  const activeMetric: ChoroplethMetric = useMemo(() => {
    if (regencyStats.some((r) => r.rlsActual !== null || r.rlsPredicted !== null)) return 'rls';
    if (regencyStats.some((r) => r.ratio !== null)) return 'ratio';
    return 'schools';
  }, [regencyStats]);

  const getRowMetricValue = useCallback(
    (row: RegencyStatRow | undefined): number | null => {
      if (!row) return null;
      if (activeMetric === 'rls') return row.rlsActual ?? row.rlsPredicted;
      if (activeMetric === 'ratio') return row.ratio;
      return row.schools;
    },
    [activeMetric],
  );

  const validFeatures = useMemo(() => {
    if (!geoJson || !Array.isArray(geoJson.features)) return [];
    return geoJson.features.filter((f) => f.geometry && f.geometry.coordinates);
  }, [geoJson]);

  const styleFeature = useCallback(
    (feature?: Feature) => {
      const code = String((feature?.properties as RegencyGeoFeature['properties'])?.kode_kabupaten_kota ?? '');
      const row = statsByCode.get(code);
      const val = getRowMetricValue(row);
      const isSelected = Boolean(selectedRegencyCode) && selectedRegencyCode === code;
      const dimmed = Boolean(selectedRegencyCode) && !isSelected;

      return {
        fillColor: getMetricColor(val, activeMetric),
        weight: isSelected ? 2.5 : 1,
        opacity: 1,
        color: isSelected ? '#0e2f66' : '#ffffff',
        fillOpacity: dimmed ? 0.32 : 0.85,
      };
    },
    [statsByCode, getRowMetricValue, activeMetric, selectedRegencyCode],
  );

  const onEachFeature = useCallback(
    (feature: Feature, layer: L.Layer) => {
      const props = (feature.properties ?? {}) as RegencyGeoFeature['properties'];
      const code = String(props.kode_kabupaten_kota ?? '');
      const name = props.nama_kabupaten_kota ?? 'Kabupaten/Kota';
      const row = statsByCode.get(code);
      const val = getRowMetricValue(row);

      let metricText = 'Data belum tersedia';
      if (val !== null) {
        if (activeMetric === 'rls') {
          const suffix = row?.rlsActual !== null ? 'tahun (aktual)' : 'tahun (prediksi)';
          metricText = `RLS: ${val.toFixed(2)} ${suffix}`;
        } else if (activeMetric === 'ratio') {
          metricText = `Rasio Murid/Guru: ${val.toFixed(1)}`;
        } else {
          metricText = `Total Sekolah: ${val.toLocaleString('id-ID')} unit`;
        }
      }

      layer.bindTooltip(buildSafeTooltipElement(name, metricText), {
        sticky: true,
        className: 'leaflet-custom-tooltip',
      });

      layer.on({
        click: () => {
          if (code) {
            onSelectRegency(selectedRegencyCode === code ? '' : code);
          }
        },
        mouseover: (e) => {
          const target = e.target as L.Path;
          target.setStyle({ weight: 2.5, color: '#0e2f66', fillOpacity: 0.92 });
        },
        mouseout: (e) => {
          const target = e.target as L.Path;
          target.setStyle(styleFeature(feature));
        },
      });
    },
    [statsByCode, getRowMetricValue, activeMetric, onSelectRegency, selectedRegencyCode, styleFeature],
  );

  const legendItems = useMemo(() => {
    if (activeMetric === 'rls') {
      return [
        { color: '#9ecae1', label: '< 9,0 th' },
        { color: '#4d82cc', label: '9,0 - 9,9 th' },
        { color: '#1f4e9c', label: '10,0 - 10,9 th' },
        { color: '#0e2f66', label: '>= 11,0 th' },
        { color: '#e2e8f0', label: 'Belum tersedia' },
      ];
    }
    if (activeMetric === 'ratio') {
      return [
        { color: '#9ecae1', label: '< 10' },
        { color: '#4d82cc', label: '10 - 14,9' },
        { color: '#1f4e9c', label: '15 - 19,9' },
        { color: '#0e2f66', label: '>= 20' },
        { color: '#e2e8f0', label: 'Belum tersedia' },
      ];
    }
    return [
      { color: '#9ecae1', label: '< 75 sekolah' },
      { color: '#4d82cc', label: '75 - 149' },
      { color: '#1f4e9c', label: '150 - 249' },
      { color: '#0e2f66', label: '>= 250' },
      { color: '#e2e8f0', label: 'Belum tersedia' },
    ];
  }, [activeMetric]);

  const metricTitle =
    activeMetric === 'rls'
      ? 'Peta Choropleth Rata-rata Lama Sekolah (RLS)'
      : activeMetric === 'ratio'
        ? 'Peta Choropleth Rasio Murid per Guru'
        : 'Peta Choropleth Jumlah Satuan Pendidikan';

  const metricSubtitle =
    activeMetric === 'rls'
      ? 'Klik wilayah kabupaten/kota untuk memfilter analitik.'
      : 'Data RLS belum tersedia dari API; peta menampilkan indikator aktual dari API. Klik wilayah untuk filter.';

  return (
    <section className="edu-card edu-col-5" aria-label={metricTitle}>
      <div className="edu-card-head">
        <div>
          <h2 className="edu-card-title">{metricTitle}</h2>
          <p className="edu-card-sub">{metricSubtitle}</p>
        </div>
      </div>

      {isLoading ? (
        <div className="edu-state-box" role="status">
          Memuat peta batas 23 kabupaten/kota Aceh...
        </div>
      ) : error ? (
        <div className="edu-state-box" role="alert">
          <p className="m-0 font-semibold text-rose-700">Gagal memuat batas wilayah GeoJSON</p>
          <p className="mt-1 mb-3 text-xs text-slate-600">{error}</p>
          <button type="button" className="edu-btn" onClick={onRetry}>
            <RefreshCw className="h-3.5 w-3.5" />
            Muat ulang peta
          </button>
        </div>
      ) : validFeatures.length === 0 ? (
        <div className="edu-state-box">
          Batas poligon kabupaten/kota Aceh belum tersedia dari endpoint wilayah (`/v1/regions/geojson`).
        </div>
      ) : (
        <>
          <div className="edu-map-wrap">
            <MapContainer
              center={[4.35, 96.75]}
              zoom={7}
              minZoom={6}
              maxZoom={12}
              scrollWheelZoom={false}
              style={{ height: '100%', width: '100%' }}
              zoomControl={false}
            >
              <TileLayer
                attribution="&copy; OpenStreetMap"
                url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
              />
              <GeoJSON
                ref={geoJsonRef}
                key={`edu-map-${activeMetric}-${selectedRegencyCode}-${validFeatures.length}`}
                data={{ type: 'FeatureCollection', features: validFeatures } as unknown as GeoJsonObject}
                style={styleFeature}
                onEachFeature={onEachFeature}
              />
              <MapZoomControls />
            </MapContainer>
          </div>
          <div className="edu-legend" aria-label="Legenda warna peta">
            {legendItems.map((item) => (
              <span key={item.label} className="edu-legend-item">
                <i className="edu-legend-swatch" style={{ backgroundColor: item.color }} />
                {item.label}
              </span>
            ))}
          </div>
        </>
      )}
    </section>
  );
}
