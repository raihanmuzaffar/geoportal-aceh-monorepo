import React, { useCallback } from 'react';
import { GeoJSON, useMap } from 'react-leaflet';
import L from 'leaflet';
import type { Feature, GeoJsonObject } from 'geojson';
import type { DisasterPointFeature, DisasterZoneFeature, DisasterZoneProperties, GeoJSONFeatureCollection } from './types';
import {
  buildSafePopupElement,
  buildSafeTooltipElement,
  computeGeoJsonKey,
  formatNumberId,
  getDisasterSusceptibilityColor,
} from './utils/geoHelpers';

interface MapDisasterZonesProps {
  data?: GeoJSONFeatureCollection<DisasterZoneFeature> | GeoJSONFeatureCollection<DisasterPointFeature | DisasterZoneFeature>;
  showMlOnly?: boolean;
  onSelectZone?: (feature: DisasterZoneFeature) => void;
}

export const MapDisasterZones: React.FC<MapDisasterZonesProps> = ({
  data,
  showMlOnly = false,
  onSelectZone,
}) => {
  const map = useMap();

  const styleFeature = useCallback((feature?: Feature) => {
    const props = feature?.properties as DisasterZoneProperties | undefined;
    const level = props?.susceptibility_level || 'Sedang';
    const isMl = props?.is_ml_prediction || false;

    return {
      fillColor: getDisasterSusceptibilityColor(level),
      weight: isMl ? 2.5 : 1.5,
      opacity: 0.9,
      color: isMl ? '#7e22ce' : '#dc2626', // Ungu jika ML, Merah jika historis
      dashArray: isMl ? '4, 4' : '', // Garis putus-putus untuk estimasi prediktif ML
      fillOpacity: isMl ? 0.55 : 0.45,
    };
  }, []);

  const onEachFeature = useCallback(
    (feature: Feature, layer: L.Layer) => {
      const props = feature.properties as DisasterZoneProperties;
      if (!props) return;
      const isMl = props.is_ml_prediction;
      const modelVer = props.ml_metadata?.model_version || 'terpublikasi';
      const modelAlg = props.ml_metadata?.algorithm || props.ml_metadata?.model_name || 'Random Forest Classifier';

      layer.bindTooltip(
        buildSafeTooltipElement(
          props.zone_name || 'Zona Kerawanan',
          `Tingkat: ${props.susceptibility_level || '-'}${isMl ? ' (Model ML)' : ''}`,
        ),
        { sticky: true },
      );

      const subtitle = isMl
        ? `Estimasi Risiko Historis ML (${
            props.ml_metadata?.confidence_score
              ? `Akurasi: ${(props.ml_metadata.confidence_score * 100).toFixed(1)}%`
              : 'Analisis pendukung'
          })`
        : undefined;

      const rows = [
        { label: 'Bahaya Bencana:', value: String(props.disaster_type || '-'), valueColor: '#9f1239' },
        {
          label: 'Tingkat Kerawanan:',
          value: String(props.susceptibility_level || '-'),
          valueColor: getDisasterSusceptibilityColor(props.susceptibility_level),
        },
      ];
      if (props.area_ha) {
        rows.push({
          label: 'Luas Zona Rawan:',
          value: `${formatNumberId(props.area_ha)} Ha`,
          valueColor: '#334155',
        });
      }

      const loc = [props.district, props.regency].filter(Boolean).join(', ');
      const footerMain = isMl
        ? `${loc ? `Lokasi: ${loc} | ` : ''}Disclaimer: Analisis pendukung historis, bukan peringatan resmi bencana.`
        : loc
          ? `Lokasi: ${loc}`
          : undefined;

      layer.bindPopup(
        buildSafePopupElement({
          badgeText: isMl ? `Model ML: ${modelVer} (${modelAlg})` : 'Data Historis Lapangan',
          badgeBg: isMl ? '#f3e8ff' : '#fee2e2',
          badgeColor: isMl ? '#6b21a8' : '#991b1b',
          badgeBorder: isMl ? '#d8b4fe' : undefined,
          subtitle,
          title: props.zone_name || 'Zona Kerawanan',
          boxBg: '#fff1f2',
          boxBorder: '#fecdd3',
          rows,
          footerLine1: footerMain,
          footerLine2: 'Klik poligon untuk perbesar (Fit Bounds)',
        }),
        { maxWidth: 300 },
      );

      layer.on({
        mouseover: (e) => {
          const target = e.target as L.Path;
          target.setStyle({
            weight: 3.5,
            fillOpacity: 0.75,
          });
        },
        mouseout: (e) => {
          const target = e.target as L.Path;
          target.setStyle(styleFeature(feature));
        },
        click: (e) => {
          const target = e.target as L.Polygon;
          if (target.getBounds) {
            map.fitBounds(target.getBounds(), { padding: [20, 20], maxZoom: 13 });
          }
          if (onSelectZone) {
            onSelectZone(feature as unknown as DisasterZoneFeature);
          }
        },
      });
    },
    [map, onSelectZone, styleFeature]
  );

  if (!data || !data.features || data.features.length === 0) {
    return null;
  }

  // Filter hanya poligon dan sesuaikan dengan opsi showMlOnly
  const polygonFeatures = (data.features as Array<DisasterPointFeature | DisasterZoneFeature>).filter(
    (f): f is DisasterZoneFeature => {
      const isPolygon = f.geometry.type === 'Polygon' || f.geometry.type === 'MultiPolygon';
      if (!isPolygon) return false;
      const isMl = 'is_ml_prediction' in f.properties && Boolean(f.properties.is_ml_prediction);
      if (showMlOnly) return isMl;
      return true;
    }
  );

  const filteredData = {
    ...data,
    features: polygonFeatures,
  };

  return (
    <GeoJSON
      key={computeGeoJsonKey('disaster-zones-layer', polygonFeatures, showMlOnly ? 'ml-only' : 'all')}
      data={filteredData as unknown as GeoJsonObject}
      style={styleFeature}
      onEachFeature={onEachFeature}
    />
  );
};

export default MapDisasterZones;
