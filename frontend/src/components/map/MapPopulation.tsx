import React, { useCallback } from 'react';
import { GeoJSON, useMap } from 'react-leaflet';
import L from 'leaflet';
import type { Feature, GeoJsonObject } from 'geojson';
import type { PopulationDistrictFeature, PopulationDistrictProperties, GeoJSONFeatureCollection } from './types';
import {
  buildSafePopupElement,
  buildSafeTooltipElement,
  computeGeoJsonKey,
  formatNumberId,
  getPopulationDensityColor,
} from './utils/geoHelpers';

interface MapPopulationProps {
  data?: GeoJSONFeatureCollection<PopulationDistrictFeature>;
  selectedRegency?: string;
  onSelectDistrict?: (feature: PopulationDistrictFeature) => void;
}

export const MapPopulation: React.FC<MapPopulationProps> = ({
  data,
  selectedRegency,
  onSelectDistrict,
}) => {
  const map = useMap();

  // Style untuk setiap feature poligon
  const styleFeature = useCallback(
    (feature?: Feature) => {
      const props = feature?.properties as PopulationDistrictProperties | undefined;
      const density = props?.density_per_km2 || 0;
      const isSelected =
        selectedRegency && props?.regency_name === selectedRegency;

      return {
        fillColor: getPopulationDensityColor(density),
        weight: isSelected ? 3 : 1.5,
        opacity: 1,
        color: isSelected ? '#1e293b' : '#ffffff',
        dashArray: isSelected ? '' : '3',
        fillOpacity: isSelected ? 0.85 : 0.65,
      };
    },
    [selectedRegency]
  );

  // Event handler untuk interaksi per wilayah
  const onEachFeature = useCallback(
    (feature: Feature, layer: L.Layer) => {
      const props = feature.properties as PopulationDistrictProperties;
      if (!props) return;

      const regionTitle = props.district_name || props.regency_name || 'Wilayah Aceh';

      // Tooltip aman dengan textContent (bebas XSS)
      layer.bindTooltip(
        buildSafeTooltipElement(
          regionTitle,
          `Kepadatan: ${formatNumberId(props.density_per_km2)} jiwa/km²`,
        ),
        { sticky: true, className: 'leaflet-custom-tooltip' },
      );

      const rows = [
        { label: 'Total Penduduk:', value: `${formatNumberId(props.total_population)} jiwa` },
        { label: 'Luas Wilayah:', value: `${formatNumberId(props.area_km2)} km²` },
        {
          label: 'Kepadatan:',
          value: `${formatNumberId(props.density_per_km2)} jiwa/km²`,
          valueColor: '#dc2626',
        },
      ];
      if (props.growth_rate_pct !== undefined) {
        rows.push({
          label: 'Laju Pertumbuhan:',
          value: `+${props.growth_rate_pct}% / thn`,
          valueColor: '#059669',
        });
      }

      layer.bindPopup(
        buildSafePopupElement({
          badgeText: 'Demografi & Kependudukan',
          badgeBg: '#e0e7ff',
          badgeColor: '#4338ca',
          title: regionTitle,
          boxBg: '#f8fafc',
          boxBorder: '#e2e8f0',
          rows,
          footerLine2: 'Klik wilayah untuk perbesar (Fit Bounds)',
        }),
        { maxWidth: 280 },
      );

      // Interaksi mouseover, mouseout, dan click
      layer.on({
        mouseover: (e) => {
          const target = e.target as L.Path;
          target.setStyle({
            weight: 3,
            color: '#0f172a',
            dashArray: '',
            fillOpacity: 0.85,
          });
          if (!L.Browser.ie && !L.Browser.opera && !L.Browser.edge) {
            target.bringToFront();
          }
        },
        mouseout: (e) => {
          const target = e.target as L.Path;
          target.setStyle(styleFeature(feature));
        },
        click: (e) => {
          const target = e.target as L.Polygon;
          if (target.getBounds) {
            map.fitBounds(target.getBounds(), { padding: [20, 20], maxZoom: 12 });
          }
          if (onSelectDistrict) {
            onSelectDistrict(feature as unknown as PopulationDistrictFeature);
          }
        },
      });
    },
    [map, onSelectDistrict, styleFeature]
  );

  if (!data || !data.features || data.features.length === 0) {
    return null;
  }

  return (
    <GeoJSON
      key={computeGeoJsonKey('choropleth-layer', data.features, selectedRegency)}
      data={data as unknown as GeoJsonObject}
      style={styleFeature}
      onEachFeature={onEachFeature}
    />
  );
};

export default MapPopulation;
