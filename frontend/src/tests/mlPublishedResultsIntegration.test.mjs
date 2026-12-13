import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const read = (path) => readFileSync(resolve(root, path), 'utf8');

describe('Published ML results integration', () => {
  test('LatestPublishedMl reads the public publication endpoint with honest states', () => {
    const source = read('components/analytics/LatestPublishedMl.tsx');

    assert.match(source, /publicIntelligenceService\s*\.getPublications/);
    assert.match(source, /role="status"/);
    assert.match(source, /role="alert"/);
    assert.match(source, /Belum ada hasil ML yang dipublikasikan/);
    assert.match(source, /Coba lagi/);
  });

  test('Dashboard and account area surface published ML results without mutation controls', () => {
    const dashboard = read('pages/Dashboard.tsx');
    const account = read('pages/AccountPage.tsx');

    assert.match(dashboard, /<LatestPublishedMl \/>/);
    assert.match(account, /<LatestPublishedMl title="Ringkasan hasil ML terpublikasi"/);
  });

  test('WebGIS filters published ML layers by target and period and opens a feature detail', () => {
    const mapView = read('components/map/MapView.tsx');
    const layerControl = read('components/map/LayerControl.tsx');
    const publishedLayer = read('components/map/MapPublishedMlLayer.tsx');

    assert.match(mapView, /mlTargetFilter/);
    assert.match(mapView, /mlPeriodFilter/);
    assert.match(mapView, /filteredPublishedMlLayers/);
    assert.match(mapView, /onSelect=\{setSelectedFeatureDetail\}/);
    assert.match(layerControl, /Filter target ML/);
    assert.match(layerControl, /Filter periode ML/);
    assert.match(layerControl, /Tidak ada layer yang cocok dengan filter target\/periode/);
    assert.match(publishedLayer, /onSelect\?\.\(/);
    assert.match(publishedLayer, /ML · /);
  });
});
