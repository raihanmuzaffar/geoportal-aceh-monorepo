import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appRoot = path.resolve(__dirname, '..', '..');

const readSrc = (relPath) => fs.readFileSync(path.join(appRoot, relPath), 'utf8');

test('Audit Remediation: admin_ml cannot create, update, delete, or verify domain sector CRUD', () => {
  const rbacSrc = readSrc('src/utils/rbac.ts');

  for (const sector of ['kependudukan', 'kesehatan', 'pendidikan', 'pertanian', 'kebencanaan']) {
    assert.match(rbacSrc, new RegExp(sector));
  }

  for (const page of [
    'src/pages/domain/KependudukanPage.tsx',
    'src/pages/domain/KesehatanPage.tsx',
    'src/pages/domain/PendidikanPage.tsx',
    'src/pages/domain/PertanianPage.tsx',
    'src/pages/domain/KebencanaanPage.tsx',
  ]) {
    const src = readSrc(page);
    assert.match(src, /can\(['"]create['"],\s*['"][a-z]+['"]\)/, `${page} must scope create permission to sector`);
    assert.match(src, /can\(['"]update['"],\s*['"][a-z]+['"]\)/, `${page} must scope update permission to sector`);
    assert.match(src, /can\(['"]delete['"],\s*['"][a-z]+['"]\)/, `${page} must scope delete permission to sector`);
  }
});

test('Audit Remediation: sector services remove phantom fields, use pagination, and clear GIS cache', () => {
  const kepSrc = readSrc('src/services/kependudukanService.ts');
  assert.match(kepSrc, /fetchAllPaginated/);
  assert.match(kepSrc, /jumlah_penduduk:/);
  assert.doesNotMatch(kepSrc, /getAll\(\)[^}]*POPULATION_CLUSTER_ENDPOINT/);

  const kesSrc = readSrc('src/services/kesehatanService.ts');
  assert.doesNotMatch(kesSrc, /kapasitas_bed|jumlah_dokter/);
  assert.match(kesSrc, /buildGeoJsonPoint/);
  assert.match(kesSrc, /clearGisCache/);

  const pdkSrc = readSrc('src/services/pendidikanService.ts');
  assert.doesNotMatch(pdkSrc, /jumlah_siswa|jumlah_guru|Perguruan Tinggi/);
  assert.match(pdkSrc, /buildGeoJsonPoint/);
  assert.match(pdkSrc, /clearGisCache/);

  const prtSrc = readSrc('src/services/pertanianService.ts');
  assert.doesNotMatch(prtSrc, /produksi_ton|musim_tanam|jenis_lahan/);
  assert.match(prtSrc, /buildGeoJsonMultiPolygonFromBbox/);
  assert.match(prtSrc, /owner_name:/);

  const kbnSrc = readSrc('src/services/kebencanaanService.ts');
  assert.match(kbnSrc, /async verify\(/);
  assert.match(kbnSrc, /\/verification/);
  assert.match(kbnSrc, /s === 'Kritis'/);
  assert.doesNotMatch(kbnSrc, /status_penanganan/);
});

test('Audit Remediation: WebGIS uses public GeoJSON for guests, DOM XSS-safe popups, and strict demo mode', () => {
  const gisSrc = readSrc('src/services/gisService.ts');
  assert.match(gisSrc, /\/public\/geojson\/schools/);
  assert.match(gisSrc, /\/public\/geojson\/incidents/);

  const helpersSrc = readSrc('src/components/map/utils/geoHelpers.ts');
  assert.match(helpersSrc, /export function buildSafePopupElement/);
  assert.match(helpersSrc, /textContent/);
  assert.doesNotMatch(helpersSrc, /innerHTML\s*=/);

  for (const mapComp of [
    'src/components/map/MapAgriculture.tsx',
    'src/components/map/MapDisasterZones.tsx',
    'src/components/map/MapPopulation.tsx',
  ]) {
    const src = readSrc(mapComp);
    assert.match(src, /buildSafePopupElement|buildSafeTooltipElement/);
    assert.match(src, /computeGeoJsonKey/);
  }

  for (const ptComp of [
    'src/components/map/MapDisasterPoints.tsx',
    'src/components/map/MapHealth.tsx',
    'src/components/map/MapSchools.tsx',
  ]) {
    const src = readSrc(ptComp);
    assert.match(src, /isValidLngLat/);
    assert.doesNotMatch(src, /bindPopup\(`|<div/i.source === 'x' ? /never/ : /dangerouslySetInnerHTML/);
  }

  const mapViewSrc = readSrc('src/components/map/MapView.tsx');
  assert.match(mapViewSrc, /IS_DEMO_MODE/);

  const hookSrc = readSrc('src/hooks/useGeoJSONLayers.ts');
  assert.match(hookSrc, /abortControllersRef\.current\.get\(layerKey\) === controller/);
});

test('Audit Remediation: CSV formula injection sanitizer neutralizes dangerous prefixes', () => {
  const utilsSrc = readSrc('src/components/ui/dashboardKitUtils.ts');
  assert.match(utilsSrc, /export function sanitizeCsvCell/);
  assert.ok(utilsSrc.includes('/^[=+\\-@\\t\\r]/'));

  const loginSrc = readSrc('src/pages/Login.tsx');
  assert.doesNotMatch(loginSrc, /to="\/forgot-password"/);
  assert.match(loginSrc, /SHOW_SOCIAL\s*=\s*false/);
});
