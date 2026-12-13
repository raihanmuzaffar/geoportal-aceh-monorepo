import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}

test('Education Dashboard Redesign: Admin and Admin ML share EducationAnalyticsDashboard with proper area context', () => {
  const pendidikanPage = readSrc('src/pages/domain/PendidikanPage.tsx');
  const sectorsSection = readSrc('src/components/ml/workspace/SectorsModelsSection.tsx');
  const sharedDash = readSrc('src/components/analytics/education/EducationAnalyticsDashboard.tsx');

  assert.match(pendidikanPage, /EducationAnalyticsDashboard/);
  assert.match(pendidikanPage, /area="admin"/);
  assert.match(pendidikanPage, /<EducationLevelPanel/);
  assert.match(pendidikanPage, /<SectorReadinessPanel sector="pendidikan"/);
  assert.match(pendidikanPage, /<SectorMlPanel sector="pendidikan"/);
  assert.doesNotMatch(pendidikanPage, /\u2014/);

  assert.match(sectorsSection, /EducationAnalyticsDashboard/);
  assert.match(sectorsSection, /sectorMeta\.slug === 'pendidikan'/);
  assert.match(sectorsSection, /area="admin_ml"/);
  assert.match(sectorsSection, /Mulai Training Sektor Ini/);
  assert.match(sectorsSection, /Kelola Dataset/);

  assert.match(sharedDash, /Dashboard Analitik dan Prediksi Pendidikan/);
  assert.match(sharedDash, /Reset Filter/);
  assert.match(sharedDash, /Total Sekolah/);
  assert.match(sharedDash, /Total Guru/);
  assert.match(sharedDash, /Total Murid/);
  assert.match(sharedDash, /Rata-rata RLS/);
});

test('Education Dashboard Redesign: Map, charts, and ML assessment handle regression, classification, and unavailable states honestly', () => {
  const mapSrc = readSrc('src/components/analytics/education/EducationChoroplethMap.tsx');
  const chartsSrc = readSrc('src/components/analytics/education/EducationCharts.tsx');
  const utilsSrc = readSrc('src/components/analytics/education/educationAnalyticsUtils.ts');
  const regionSvc = readSrc('src/services/regionService.ts');

  assert.match(regionSvc, /\/v1\/regions\/geojson/);
  assert.match(mapSrc, /leaflet\/dist\/leaflet\.css/);
  assert.match(mapSrc, /MapContainer/);
  assert.match(mapSrc, /GeoJSON/);
  assert.match(mapSrc, /onSelectRegency/);
  assert.match(mapSrc, /Gagal memuat batas wilayah GeoJSON/);

  const sharedDash = readSrc('src/components/analytics/education/EducationAnalyticsDashboard.tsx');
  assert.match(sharedDash, /per_page:\s*100/);
  assert.doesNotMatch(sharedDash, /per_page:\s*500/);

  assert.match(chartsSrc, /<title>/);

  assert.match(chartsSrc, /Per kabupaten\/kota/);
  assert.match(chartsSrc, /Per jenjang/);
  assert.match(chartsSrc, /Rasio Murid per Guru/);
  assert.match(chartsSrc, /Feature Importance/);
  assert.match(chartsSrc, /assessment\.kind === 'classification'/);
  assert.match(chartsSrc, /Model belum tersedia/);

  assert.match(utilsSrc, /export function assessEducationMlResult/);
  assert.match(utilsSrc, /export function normalizeFeatureImportance/);
  assert.match(utilsSrc, /export function buildEducationDashboardSummary/);
  assert.match(utilsSrc, /totalTeachers > 0/);
  assert.doesNotMatch(utilsSrc, /const D=\[/);
});

test('Education Dashboard Redesign: RBAC and route separation remain intact', () => {
  const appSrc = readSrc('src/App.tsx');
  const sharedDash = readSrc('src/components/analytics/education/EducationAnalyticsDashboard.tsx');
  const pendidikanPage = readSrc('src/pages/domain/PendidikanPage.tsx');

  assert.match(appSrc, /path="admin\/ml"[\s\S]*allowedRoles=\{\['admin_ml'\]\}/);
  assert.match(appSrc, /path="pendidikan"[\s\S]*<PendidikanPage \/>/);

  // Admin biasa Pendidikan dashboard must never call admin_ml-only endpoints or trigger training/activation
  assert.doesNotMatch(sharedDash, /\/v1\/ml\/models/);
  assert.doesNotMatch(sharedDash, /\/v1\/ml\/training/);
  assert.doesNotMatch(sharedDash, /\/v1\/ml\/publications/);
  assert.doesNotMatch(pendidikanPage, /\/v1\/ml\/models/);
  assert.match(pendidikanPage, /can\('create', 'pendidikan'\)/);
  assert.match(pendidikanPage, /can\('update', 'pendidikan'\)/);
  assert.match(pendidikanPage, /can\('delete', 'pendidikan'\)/);
});
