import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  applyParentRegionChange,
  buildRegionQueryParams,
  formatRegionBadge,
} from '../utils/regionFilterHelpers.ts';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appRoot = path.resolve(__dirname, '..', '..');
const readSrc = (relPath) => fs.readFileSync(path.join(appRoot, relPath), 'utf8');

test('Cascading Region Helpers: changing parent resets descendant selections and preserves leading zeros', () => {
  const initial = {
    province_code: '01',
    regency_code: '0101',
    regency_id: 10,
    district_code: '0101010',
    district_id: 20,
    village_code: '0101010001',
    village_id: 30,
  };

  const afterProvinceChange = applyParentRegionChange(initial, 'province', '11');
  assert.deepEqual(afterProvinceChange, {
    province_code: '11',
    regency_code: undefined,
    regency_id: null,
    district_code: undefined,
    district_id: null,
    village_code: undefined,
    village_id: null,
  });

  const afterRegencyChange = applyParentRegionChange(initial, 'regency', '0102', 12);
  assert.equal(afterRegencyChange.province_code, '01');
  assert.equal(afterRegencyChange.regency_code, '0102');
  assert.equal(afterRegencyChange.regency_id, 12);
  assert.equal(afterRegencyChange.district_code, undefined);
  assert.equal(afterRegencyChange.village_code, undefined);

  const afterDistrictChange = applyParentRegionChange(initial, 'district', '0101020', 22);
  assert.equal(afterDistrictChange.regency_code, '0101');
  assert.equal(afterDistrictChange.district_code, '0101020');
  assert.equal(afterDistrictChange.village_code, undefined);
});

test('Cascading Region Helpers: buildRegionQueryParams omits empty fields and preserves leading zeros', () => {
  const params = buildRegionQueryParams(
    {
      province_code: '01',
      regency_code: '0101',
      district_code: '',
      village_code: '0101010001',
    },
    {
      bbox: '95.1,5.2,95.4,5.6',
      empty_param: '   ',
    },
  );

  assert.deepEqual(params, {
    province_code: '01',
    regency_code: '0101',
    village_code: '0101010001',
    bbox: '95.1,5.2,95.4,5.6',
  });

  const badge = formatRegionBadge({
    regency: { id: 1, kode_kabupaten_kota: '1171', nama_kabupaten_kota: 'Kota Banda Aceh', tipe_wilayah: 'Kota' },
    district: { id: 2, kode_kecamatan: '1171010', nama_kecamatan: 'Baiturrahman' },
  });
  assert.equal(badge, 'Baiturrahman, Kota Banda Aceh');
});

test('CascadingRegionFilter component: provides loading, empty, error, retry, reset, and >=44px tap targets', () => {
  const compSrc = readSrc('src/components/ui/CascadingRegionFilter.tsx');
  assert.match(compSrc, /role="alert"/);
  assert.match(compSrc, /Muat ulang wilayah/);
  assert.match(compSrc, /Atur ulang wilayah/);
  assert.match(compSrc, /Data kecamatan belum tersedia/);
  assert.match(compSrc, /Data desa\/kelurahan belum tersedia/);
  assert.match(compSrc, /min-h-\[44px\]|min-h-11/);
});

test('WebGIS, HomePage, and all five sector pages integrate CascadingRegionFilter and GIS query params', () => {
  const gisSrc = readSrc('src/services/gisService.ts');
  assert.match(gisSrc, /export function buildGisQueryParams/);
  assert.match(gisSrc, /params: buildGisQueryParams\(filters\)/);

  const mapViewSrc = readSrc('src/components/map/MapView.tsx');
  assert.match(mapViewSrc, /CascadingRegionFilter/);
  assert.match(mapViewSrc, /ViewportBoundsTracker/);
  assert.match(mapViewSrc, /Filter Sesuai Area Peta \(BBox\)|Filter BBox Area Peta Aktif/);

  const homeSrc = readSrc('src/pages/public/HomePage.tsx');
  assert.match(homeSrc, /CascadingRegionFilter/);
  assert.match(homeSrc, /province_code: regionFilter\.province_code/);

  for (const page of [
    'src/pages/domain/KependudukanPage.tsx',
    'src/pages/domain/KesehatanPage.tsx',
    'src/pages/domain/PendidikanPage.tsx',
    'src/pages/domain/PertanianPage.tsx',
    'src/pages/domain/KebencanaanPage.tsx',
  ]) {
    const src = readSrc(page);
    assert.match(src, /CascadingRegionFilter/, `${page} must render CascadingRegionFilter`);
    assert.match(src, /\.getAll\(regionFilter\)/, `${page} must pass regionFilter to service.getAll`);
  }
});
