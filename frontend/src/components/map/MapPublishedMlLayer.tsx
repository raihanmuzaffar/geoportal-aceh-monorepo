import React, { useCallback } from 'react';
import { GeoJSON, useMap } from 'react-leaflet';
import L from 'leaflet';
import type { Feature, GeoJsonObject } from 'geojson';
import type { GeoJSONFeatureCollection } from './types';
import {
  buildSafePopupElement,
  buildSafeTooltipElement,
  computeGeoJsonKey,
  formatNumberId,
} from './utils/geoHelpers';
import type { PublicGisLayerItem } from '../../services/publicIntelligenceService';

export interface PublishedMlFeatureDetail {
  category: string;
  title: string;
  rows: Array<{ label: string; value: string }>;
}

interface MapPublishedMlLayerProps {
  layerMeta: PublicGisLayerItem;
  data: GeoJSONFeatureCollection;
  onSelect?: (detail: PublishedMlFeatureDetail) => void;
}

const SECTOR_FILL_COLOR: Record<string, string> = {
  kependudukan: '#1E4A3A',
  pendidikan: '#1677A8',
  pertanian: '#159A9C',
  kesehatan: '#2A6F97',
  kebencanaan: '#8A4A20',
};

function resolveClusterColor(clusterId: unknown): string {
  if (clusterId === 0 || clusterId === '0') return '#1E4A3A';
  if (clusterId === 1 || clusterId === '1') return '#1677A8';
  if (clusterId === 2 || clusterId === '2') return '#8A4A20';
  if (clusterId === 3 || clusterId === '3') return '#159A9C';
  return '#46534B';
}

export const MapPublishedMlLayer: React.FC<MapPublishedMlLayerProps> = ({
  layerMeta,
  data,
  onSelect,
}) => {
  const map = useMap();

  const styleFeature = useCallback(
    (feature?: Feature) => {
      const props = (feature?.properties ?? {}) as Record<string, unknown>;
      const hasCluster = props.cluster_id !== undefined && props.cluster_id !== null;
      const fillColor = hasCluster
        ? resolveClusterColor(props.cluster_id)
        : SECTOR_FILL_COLOR[layerMeta.sector] ?? '#1E4A3A';

      return {
        fillColor,
        weight: 2,
        opacity: 0.95,
        color: '#18211C',
        fillOpacity: 0.58,
      };
    },
    [layerMeta.sector],
  );

  const onEachFeature = useCallback(
    (feature: Feature, layer: L.Layer) => {
      const props = (feature.properties ?? {}) as Record<string, unknown>;
      const regionName = String(
        props.nama_wilayah ||
          props.region_name ||
          props.zone_name ||
          props.name ||
          props.kode_wilayah ||
          'Wilayah Aceh',
      );
      const period = String(props.data_period || layerMeta.data_period || '-');
      const algorithm = String(props.algorithm || layerMeta.algorithm || '-');
      const source = String(props.data_source || layerMeta.data_source || layerMeta.source || '-');

      let valueDisplay = '-';
      if (props.cluster_id !== undefined && props.cluster_id !== null) {
        valueDisplay = props.cluster_label
          ? `Cluster ${props.cluster_id} (${String(props.cluster_label)})`
          : `Cluster ${props.cluster_id}`;
      } else if (props.risk_category || props.susceptibility_level || props.predicted_category) {
        valueDisplay = String(props.risk_category || props.susceptibility_level || props.predicted_category);
      } else if (Array.isArray(props.forecast)) {
        valueDisplay = `${props.forecast.length} periode proyeksi`;
      } else if (props.forecast !== undefined && props.forecast !== null) {
        const forecastNum = Number(props.forecast);
        valueDisplay = Number.isFinite(forecastNum) ? formatNumberId(forecastNum) : String(props.forecast);
      } else if (props.predicted_value !== undefined && props.predicted_value !== null) {
        valueDisplay = String(props.predicted_value);
      } else if (props.value !== undefined && props.value !== null) {
        valueDisplay = formatNumberId(Number(props.value));
      }

      layer.bindTooltip(
        buildSafeTooltipElement(regionName, `${layerMeta.sector_name ?? layerMeta.sector}: ${valueDisplay}`),
        { sticky: true, className: 'leaflet-custom-tooltip' },
      );

      const rows = [
        { label: 'Sektor', value: String(layerMeta.sector_name ?? layerMeta.sector) },
        { label: 'Periode Data', value: period },
        { label: 'Hasil / Kategori', value: valueDisplay },
        { label: 'Algoritma', value: algorithm },
        { label: 'Sumber Data', value: source },
      ];

      if (props.cluster_interpretation || props.methodology_note || layerMeta.methodology) {
        rows.push({
          label: 'Interpretasi',
          value: String(props.cluster_interpretation || props.methodology_note || layerMeta.methodology),
        });
      }

      const footerNote =
        layerMeta.sector === 'kebencanaan'
          ? 'Disclaimer: Hasil model klasifikasi merupakan analisis pendukung historis dan bukan peringatan resmi bencana.'
          : layerMeta.target?.includes('cluster')
            ? 'Catatan: Label klaster berasal dari centroid indikator dan bukan tingkat risiko otomatis.'
            : layerMeta.limitations || 'Publikasi analisis terverifikasi Geoportal Aceh.';

      layer.bindPopup(
        buildSafePopupElement({
          badgeText: `PUBLISHED ML: ${layerMeta.title}`,
          badgeBg: '#DEE8DF',
          badgeColor: '#1E4A3A',
          badgeBorder: '#8A948C',
          title: regionName,
          boxBg: '#F7F4EC',
          boxBorder: '#D9D4C7',
          rows,
          footerLine1: footerNote,
          footerLine2: 'Klik area untuk memusatkan peta',
        }),
        { maxWidth: 320 },
      );

      layer.on({
        click: (event) => {
          onSelect?.({
            category: `ML · ${layerMeta.sector_name ?? layerMeta.sector}`,
            title: regionName,
            rows,
          });
          const target = event.target as L.Polygon;
          if (target.getBounds) {
            map.fitBounds(target.getBounds(), { padding: [24, 24], maxZoom: 12 });
          }
        },
      });
    },
    [layerMeta, map, onSelect],
  );

  const pointToLayer = useCallback(
    (feature: Feature, latlng: L.LatLng) => {
      const props = (feature.properties ?? {}) as Record<string, unknown>;
      const color =
        props.cluster_id !== undefined
          ? resolveClusterColor(props.cluster_id)
          : SECTOR_FILL_COLOR[layerMeta.sector] ?? '#1E4A3A';

      return L.circleMarker(latlng, {
        radius: 7,
        fillColor: color,
        color: '#18211C',
        weight: 1.5,
        opacity: 1,
        fillOpacity: 0.8,
      });
    },
    [layerMeta.sector],
  );

  if (!data || !Array.isArray(data.features) || data.features.length === 0) {
    return null;
  }

  return (
    <GeoJSON
      key={computeGeoJsonKey(`ml-pub-${layerMeta.id}`, data.features, layerMeta.published_at ?? '')}
      data={data as unknown as GeoJsonObject}
      style={styleFeature}
      pointToLayer={pointToLayer}
      onEachFeature={onEachFeature}
    />
  );
};

export default MapPublishedMlLayer;
