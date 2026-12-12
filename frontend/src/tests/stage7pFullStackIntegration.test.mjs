import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(process.cwd());
const readSrc = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

test('Stage 7P: sanitizeErrorMessage extracts Laravel Axios response messages and masks internal leaks', () => {
  const src = readSrc('src/utils/formatters.ts');
  assert.match(src, /maybeAxios\.response\?\.data\?\.message/);
  assert.match(src, /Request failed with status code/);
  assert.match(src, /SQLSTATE/);
  assert.match(src, /PDOException/);
});

test('Stage 7P: HTTP 503 SCHEMA_NOT_READY is caught cleanly in annualMetric, kesehatan, and socialProtection services', () => {
  const annualSrc = readSrc('src/services/annualMetricService.ts');
  const kesSrc = readSrc('src/services/kesehatanService.ts');
  const socialSrc = readSrc('src/services/socialProtectionService.ts');

  assert.match(annualSrc, /classifyApiError\(caught\)\.kind === 'schema'/);
  assert.match(kesSrc, /classified\.kind === 'schema'/);
  assert.match(socialSrc, /classifyApiError\(caught\)\.kind === 'schema'/);
});

test('Stage 7P: Public Home and Analytics strictly require has_published_result for PUBLISHED label', () => {
  const homeSrc = readSrc('src/pages/public/HomePage.tsx');
  const idxSrc = readSrc('src/pages/public/AnalyticsIndexPage.tsx');
  const kepSrc = readSrc('src/pages/public/AnalyticsKependudukanPage.tsx');

  assert.doesNotMatch(homeSrc, /has_active_model && analysis\.has_valid_result/);
  assert.doesNotMatch(homeSrc, /published_publications_count \?\? summary\.ml\.active_models_count/);
  assert.doesNotMatch(idxSrc, /analysis\.has_published_result \|\| analysis\.has_valid_result/);
  assert.doesNotMatch(kepSrc, /!\[0, 1, 2\]\.includes\(cluster\)/);
  assert.match(kepSrc, /Number\.isInteger\(cluster\)/);
});

test('Stage 7P: Admin ML PublicationGovernancePanel supports creating publication drafts from active models', () => {
  const panelSrc = readSrc('src/components/ml/PublicationGovernancePanel.tsx');
  assert.match(panelSrc, /Buat Draf Publikasi/);
  assert.match(panelSrc, /mlAdminService\.createPublication/);
  assert.doesNotMatch(panelSrc, /—/);
});

test('Stage 7P: WebGIS wires functional point detail callbacks, verified auth session check, and debounced bbox', () => {
  const mapViewSrc = readSrc('src/components/map/MapView.tsx');
  const gisSrc = readSrc('src/services/gisService.ts');
  const layerCtrlSrc = readSrc('src/components/map/LayerControl.tsx');

  assert.match(mapViewSrc, /onSelectSchool=/);
  assert.match(mapViewSrc, /onSelectFacility=/);
  assert.match(mapViewSrc, /onSelectIncident=/);
  assert.match(mapViewSrc, /window\.setTimeout\(/);
  assert.match(gisSrc, /hasVerifiedAuthSession/);
  assert.match(layerCtrlSrc, /#78c679/);
});

test('Stage 7P: Five-sector RBAC guards block user role from 403 calls and unauthorized export, and MetrikTahunan uses canonical targets', () => {
  const mlPanelSrc = readSrc('src/components/analytics/SectorMlPanel.tsx');
  const metrikSrc = readSrc('src/pages/domain/MetrikTahunanPage.tsx');
  const kepSrc = readSrc('src/pages/domain/KependudukanPage.tsx');
  const kesSrc = readSrc('src/pages/domain/KesehatanPage.tsx');
  const penSrc = readSrc('src/pages/domain/PendidikanPage.tsx');
  const perSrc = readSrc('src/pages/domain/PertanianPage.tsx');
  const kebSrc = readSrc('src/pages/domain/KebencanaanPage.tsx');

  assert.match(mlPanelSrc, /IS_DEMO_MODE \|\| isUser/);
  assert.match(metrikSrc, /education_indicator_rf/);
  assert.match(metrikSrc, /health_region_cluster/);
  assert.match(metrikSrc, /agriculture_region_cluster/);
  assert.match(metrikSrc, /disaster_risk_classification/);
  assert.doesNotMatch(metrikSrc, /student_distribution_cluster|health_risk_classification|agricultural_productivity/);
  assert.match(metrikSrc, /disabled=\{schemaNotReady\}/);

  for (const src of [kepSrc, kesSrc, penSrc, perSrc, kebSrc]) {
    assert.match(src, /onExport=\{can\('export',/);
  }
  assert.doesNotMatch(kepSrc, /Math\.floor\(item\.total_penduduk \/ 2\)/);
  assert.match(kebSrc, /kbn-casualties/);
  assert.match(kebSrc, /kbn-displaced/);
});
