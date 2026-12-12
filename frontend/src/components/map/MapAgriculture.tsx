import React, { useCallback } from 'react';
import { GeoJSON, useMap } from 'react-leaflet';
import L from 'leaflet';
import type { Feature, GeoJsonObject } from 'geojson';
import type { AgricultureFeature, AgricultureProperties, GeoJSONFeatureCollection } from './types';
import {
  buildSafePopupElement,
  buildSafeTooltipElement,
  computeGeoJsonKey,
  formatNumberId,
  getAgricultureCommodityColor,
} from './utils/geoHelpers';

interface MapAgricultureProps {
  data?: GeoJSONFeatureCollection<AgricultureFeature>;
  selectedCommodity?: string;
  onSelectLand?: (feature: AgricultureFeature) => void;
}

export const MapAgriculture: React.FC<MapAgricultureProps> = ({
  data,
  selectedCommodity,
  onSelectLand,
}) => {
  const map = useMap();

  const styleFeature = useCallback(
    (feature?: Feature) => {
      const props = feature?.properties as AgricultureProperties | undefined;
      const commodity = props?.commodity;
      return {
        fillColor: commodity ? getAgricultureCommodityColor(commodity) : '#64748b',
        weight: 2,
        opacity: 0.9,
        color: '#ffffff',
        dashArray: '2',
        fillOpacity: 0.5,
      };
    },
    []
  );

  const onEachFeature = useCallback(
    (feature: Feature, layer: L.Layer) => {
      const props = feature.properties as AgricultureProperties;
      if (!props) return;

      const landName = props.land_name || `Lahan ${props.commodity || 'Pertanian'}`;
      const areaHa = props.area_ha;
      const rows = [
        { label: 'Komoditas:', value: String(props.commodity || '-'), valueColor: '#047857' },
        { label: 'Luas Area:', value: `${formatNumberId(areaHa)} Hektar` },
      ];
      if (props.land_use_type) {
        rows.push({ label: 'Tipe Lahan:', value: String(props.land_use_type) });
      }
      if (props.estimated_yield_ton) {
        rows.push({ label: 'Estimasi Hasil:', value: `${formatNumberId(props.estimated_yield_ton)} Ton` });
      }
      if (props.suitability_class) {
        rows.push({ label: 'Kesesuaian Lahan:', value: String(props.suitability_class), valueColor: '#15803d' });
      }

      layer.bindTooltip(
        buildSafeTooltipElement(
          landName,
          `Komoditas: ${props.commodity || '-'} (${formatNumberId(areaHa)} Ha)`,
        ),
        { sticky: true },
      );

      const locationText = [props.district, props.regency].filter(Boolean).join(', ');
      layer.bindPopup(
        buildSafePopupElement({
          badgeText: 'Sektor Pertanian & Perkebunan',
          badgeBg: '#dcfce7',
          badgeColor: '#047857',
          title: landName,
          boxBg: '#f0fdf4',
          boxBorder: '#bbf7d0',
          rows,
          footerLine1: locationText ? `Lokasi: ${locationText}` : undefined,
          footerLine2: 'Klik untuk fokus ke area pertanian',
        }),
        { maxWidth: 290 },
      );

      layer.on({
        mouseover: (e) => {
          const target = e.target as L.Path;
          target.setStyle({
            weight: 3,
            color: '#064e3b',
            fillOpacity: 0.8,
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
          if (onSelectLand) {
            onSelectLand(feature as unknown as AgricultureFeature);
          }
        },
      });
    },
    [map, onSelectLand, styleFeature]
  );

  if (!data || !data.features || data.features.length === 0) {
    return null;
  }

  // Filter komoditas jika dispesifikasikan
  const filteredFeatures = data.features.filter(
    (f) =>
      !selectedCommodity ||
      selectedCommodity === 'ALL' ||
      f.properties.commodity === selectedCommodity
  );

  const filteredData = {
    ...data,
    features: filteredFeatures,
  };

  return (
    <GeoJSON
      key={computeGeoJsonKey('agri-layer', filteredFeatures, selectedCommodity)}
      data={filteredData as unknown as GeoJsonObject}
      style={styleFeature}
      onEachFeature={onEachFeature}
    />
  );
};

export default MapAgriculture;
