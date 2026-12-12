import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

describe('Tahap 7C-4 Publication Governance, Public Intelligence & WebGIS Integration', () => {
  test('Public Home, Analytics Index, Kependudukan, and Sector Pages connect to real published APIs without em dashes or static ML fakes', () => {
    const homeSrc = readSrc('src/pages/public/HomePage.tsx');
    const analyticsIdxSrc = readSrc('src/pages/public/AnalyticsIndexPage.tsx');
    const analyticsKepSrc = readSrc('src/pages/public/AnalyticsKependudukanPage.tsx');
    const domainStatusSrc = readSrc('src/pages/public/DomainStatusPage.tsx');
    const pubCardSrc = readSrc('src/components/analytics/PublishedAnalysisCard.tsx');
    const pubServiceSrc = readSrc('src/services/publicIntelligenceService.ts');

    for (const src of [homeSrc, analyticsIdxSrc, analyticsKepSrc, domainStatusSrc, pubCardSrc, pubServiceSrc]) {
      assert.doesNotMatch(src, /\u2014/);
    }

    // Public Intelligence service endpoints
    assert.match(pubServiceSrc, /\/v1\/public\/publications/);
    assert.match(pubServiceSrc, /\/v1\/public\/analytics\/overview/);
    assert.match(pubServiceSrc, /\/v1\/public\/analytics\/\$/);
    assert.match(pubServiceSrc, /\/v1\/public\/gis\/layers/);
    assert.match(pubServiceSrc, /\/geojson/);

    // Home shows Latest Published Analysis & exact honest empty state
    assert.match(homeSrc, /Latest Published Analysis/);
    assert.match(homeSrc, /Belum ada hasil analisis yang dipublikasikan\./);
    assert.match(homeSrc, /PublishedAnalysisCard/);

    // AnalyticsIndexPage supports sector, regency, and year filters + explicit separation of clustering/forecast/classification
    assert.match(analyticsIdxSrc, /publicIntelligenceService\.getAnalyticsOverview/);
    assert.match(analyticsIdxSrc, /Filter wilayah/);
    assert.match(analyticsIdxSrc, /Periode tahun/);
    assert.match(analyticsIdxSrc, /Hasil Clustering Wilayah \(K-Means\)/);
    assert.match(analyticsIdxSrc, /Proyeksi Deret Waktu \(SARIMAX\)/);
    assert.match(analyticsIdxSrc, /Klasifikasi &amp; Regresi \(Random Forest\)/);
    assert.match(analyticsIdxSrc, /Belum ada hasil analisis yang dipublikasikan\./);

    // AnalyticsKependudukanPage removes hardcoded fake metadata metrics (e.g. silhouette 0.401373, modelVersion 2.0.0-bps-2024)
    assert.doesNotMatch(analyticsKepSrc, /kependudukanMetadata/);
    assert.match(analyticsKepSrc, /publicIntelligenceService\.getSectorAnalytics/);
    assert.match(analyticsKepSrc, /Belum tersedia/);
    assert.doesNotMatch(analyticsKepSrc, /BPS Aceh|2024/);
    assert.doesNotMatch(analyticsKepSrc, /population-clusters|api\.get\(/);
    assert.match(analyticsKepSrc, /ml_analyses\.clustering/);
    assert.match(analyticsKepSrc, /Skema publikasi belum siap untuk memeriksa komposisi cluster/);
    assert.match(analyticsKepSrc, /rows\.length > 0 &&/);

    const populationServiceSrc = readSrc('src/services/kependudukanService.ts');
    assert.match(populationServiceSrc, /Tahun data kependudukan dari API tidak valid/);
    assert.match(populationServiceSrc, /Periode prediksi kependudukan wajib ditetapkan/);
    assert.doesNotMatch(populationServiceSrc, /raw\.tahun,\s*2024|input\.period\s*\?\?\s*'2024'/);

    const populationDataSrc = readSrc('src/data/kependudukan.ts');
    assert.doesNotMatch(populationDataSrc, /kependudukanCluster2024|kependudukanMetadata|BPS/);

    const clusterScatterSrc = readSrc('src/components/analytics/ClusterScatter.tsx');
    assert.doesNotMatch(clusterScatterSrc, /BPS Provinsi Aceh WebAPI|data 2024/);

    // Sector page covers filters, historical chart empty state, published ML outputs, and disclaimers
    assert.match(domainStatusSrc, /publicIntelligenceService\.getSectorAnalytics/);
    assert.match(domainStatusSrc, /Filter wilayah/);
    assert.match(domainStatusSrc, /Filter tahun/);
    assert.match(domainStatusSrc, /Belum ada rekaman historis untuk ditampilkan/);
    assert.match(domainStatusSrc, /Belum ada hasil analisis sektor/);

    // PublishedAnalysisCard enforces non-official disaster warning and zero internal approval leakage
    assert.match(pubCardSrc, /bukan peringatan resmi bencana/);
    assert.doesNotMatch(pubCardSrc, /eligibility_report|suppression_reason|artifact_path/);
  });

  test('Data catalog connects to live public Laravel dataset endpoint with Publication Gate filters', () => {
    const dataCatalogSrc = readSrc('src/pages/public/DataCatalogPage.tsx');
    const detailSrc = readSrc('src/pages/public/DatasetDetailPage.tsx');

    assert.match(dataCatalogSrc, /publicIntelligenceService\.getPublicDatasets/);
    assert.match(dataCatalogSrc, /PUBLISHED/);
    assert.match(dataCatalogSrc, /setPage/);
    assert.match(detailSrc, /publicIntelligenceService\s*\.getPublicDatasetDetail/);
    assert.doesNotMatch(dataCatalogSrc, /—/);
  });

  test('WebGIS MapView, LayerControl, MapPublishedMlLayer, and MapDisasterZones enforce PUBLISHED GIS layers, safe popups, and honest empty states', () => {
    const mapViewSrc = readSrc('src/components/map/MapView.tsx');
    const layerCtrlSrc = readSrc('src/components/map/LayerControl.tsx');
    const pubLayerSrc = readSrc('src/components/map/MapPublishedMlLayer.tsx');
    const disZoneSrc = readSrc('src/components/map/MapDisasterZones.tsx');
    const webGisSrc = readSrc('src/pages/public/WebGisPage.tsx');

    assert.match(webGisSrc, /<MapView/);
    assert.match(mapViewSrc, /publicIntelligenceService\s*\.getPublicGisLayers/);
    assert.match(mapViewSrc, /publicIntelligenceService\s*\.getPublishedLayerGeoJson/);
    assert.match(mapViewSrc, /MapPublishedMlLayer/);
    assert.match(mapViewSrc, /Belum ada layer analisis yang dipublikasikan\./);

    assert.match(layerCtrlSrc, /Layer analisis ML \(PUBLISHED\)/);
    assert.match(layerCtrlSrc, /Belum ada layer analisis yang dipublikasikan\./);
    assert.match(layerCtrlSrc, /Layer analisis ML terpublikasi/);

    // XSS-safe DOM popups & algorithm/cluster/disaster disclaimers
    assert.match(pubLayerSrc, /buildSafePopupElement/);
    assert.match(pubLayerSrc, /buildSafeTooltipElement/);
    assert.match(pubLayerSrc, /bukan peringatan resmi bencana/);
    assert.match(pubLayerSrc, /bukan tingkat risiko otomatis/);

    // No hardcoded XGBoost fallback in disaster zones
    assert.doesNotMatch(disZoneSrc, /XGBoost/);
    assert.match(disZoneSrc, /Random Forest Classifier/);
    assert.match(disZoneSrc, /bukan peringatan resmi bencana/);
  });

  test('GeoJSON contract validation helper accepts RFC 7946 Aceh features and rejects invalid/PII properties', () => {
    function isValidAcehGeoJson(collection) {
      if (!collection || collection.type !== 'FeatureCollection' || !Array.isArray(collection.features)) {
        return false;
      }
      const forbiddenKeys = new Set(['email', 'nik', 'owner_name', 'nama_petani', 'nomor_kk']);
      return collection.features.every((feat) => {
        if (!feat || feat.type !== 'Feature' || !feat.geometry || !feat.properties) return false;
        for (const k of Object.keys(feat.properties)) {
          if (forbiddenKeys.has(k.toLowerCase())) return false;
        }
        const { type, coordinates } = feat.geometry;
        if (type === 'Point') {
          return (
            Array.isArray(coordinates) &&
            coordinates.length >= 2 &&
            coordinates[0] >= 94 &&
            coordinates[0] <= 99 &&
            coordinates[1] >= 1 &&
            coordinates[1] <= 7
          );
        }
        if (type === 'Polygon') {
          const ring = coordinates?.[0];
          return (
            Array.isArray(ring) &&
            ring.length >= 4 &&
            ring[0][0] === ring[ring.length - 1][0] &&
            ring[0][1] === ring[ring.length - 1][1]
          );
        }
        return false;
      });
    }

    assert.equal(
      isValidAcehGeoJson({
        type: 'FeatureCollection',
        features: [
          {
            type: 'Feature',
            geometry: {
              type: 'Polygon',
              coordinates: [[[95.3, 5.53], [95.34, 5.53], [95.34, 5.57], [95.3, 5.53]]],
            },
            properties: { kode_wilayah: '1171', nama_wilayah: 'Kota Banda Aceh', cluster_id: 2 },
          },
        ],
      }),
      true,
    );

    assert.equal(
      isValidAcehGeoJson({
        type: 'FeatureCollection',
        features: [
          {
            type: 'Feature',
            geometry: { type: 'Point', coordinates: [5.55, 95.32] },
            properties: { kode_wilayah: '1171' },
          },
        ],
      }),
      false,
    );

    assert.equal(
      isValidAcehGeoJson({
        type: 'FeatureCollection',
        features: [
          {
            type: 'Feature',
            geometry: { type: 'Point', coordinates: [95.32, 5.55] },
            properties: { kode_wilayah: '1171', owner_name: 'Secret PII' },
          },
        ],
      }),
      false,
    );
  });
});

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}
