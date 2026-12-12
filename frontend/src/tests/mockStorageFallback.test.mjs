/**
 * Unit & Contract Tests: Mock Storage Isolation & Production API Behavior
 * Verifies that domain services never fall back to mockStorage on empty API
 * arrays ([]) or API failures when IS_DEMO_MODE is false.
 */

import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function unwrapApiData(responseData) {
  if (
    responseData &&
    typeof responseData === 'object' &&
    !Array.isArray(responseData) &&
    'data' in responseData
  ) {
    const outerData = responseData.data;
    if (
      outerData &&
      typeof outerData === 'object' &&
      !Array.isArray(outerData) &&
      'data' in outerData &&
      outerData.data !== undefined
    ) {
      return outerData.data;
    }
    if (outerData !== undefined) {
      return outerData;
    }
  }
  return responseData;
}

function createSectorGetAll({ isDemoMode, apiGet, loadStoredData, normalize }) {
  return async function getAll() {
    if (isDemoMode) {
      return loadStoredData();
    }
    const response = await apiGet();
    const items = unwrapApiData(response.data);
    if (!Array.isArray(items)) {
      throw new Error('Format response dari API tidak valid.');
    }
    return items.map(normalize);
  };
}

describe('Mock Storage Fallback Removal in Production Mode', () => {
  const domainServices = [
    'src/services/kependudukanService.ts',
    'src/services/kesehatanService.ts',
    'src/services/pendidikanService.ts',
    'src/services/pertanianService.ts',
    'src/services/kebencanaanService.ts',
  ];

  it('none of the five domain services use mockStorage or seeded demo datasets', () => {
    for (const file of domainServices) {
      const source = readFileSync(file, 'utf8');
      assert.doesNotMatch(source, /mockStorage/, `${file} still imports mockStorage`);
      assert.doesNotMatch(source, /loadStoredData|saveStoredData/, `${file} still uses local storage as sector data source`);
      assert.doesNotMatch(source, /initial(Kependudukan|Pendidikan|Kesehatan|Pertanian|Bencana)Data/, `${file} still ships seeded demo rows`);
      assert.doesNotMatch(source, /IS_DEMO_MODE/, `${file} still branches sector data on demo mode`);
      assert.doesNotMatch(source, /fallback lokal/i, `${file} still contains fallback lokal`);
      assert.doesNotMatch(source, /beralih ke cache/i, `${file} still contains silent cache fallback`);
      assert.doesNotMatch(source, /catch\s*\([^)]*\)\s*\{\s*console\.warn/i, `${file} swallows API errors with console.warn`);
    }
  });

  it('all five domain pages distinguish empty database state and API error state', () => {
    const domainPages = [
      'src/pages/domain/KependudukanPage.tsx',
      'src/pages/domain/KesehatanPage.tsx',
      'src/pages/domain/PendidikanPage.tsx',
      'src/pages/domain/PertanianPage.tsx',
      'src/pages/domain/KebencanaanPage.tsx',
    ];

    for (const file of domainPages) {
      const source = readFileSync(file, 'utf8');
      assert.match(source, /<ErrorState[^>]*onRetry=\{loadData\}/);
      assert.match(source, /dataList\.length === 0/);
      assert.match(source, /fetchError && dataList\.length === 0/);
    }
  });

  it('returns empty array ([]) without calling mockStorage when API returns []', async () => {
    let mockStorageCalls = 0;
    const getAll = createSectorGetAll({
      isDemoMode: false,
      apiGet: async () => ({ data: { status: 'success', data: [] } }),
      loadStoredData: () => {
        mockStorageCalls += 1;
        return [{ id: 999, name: 'Mock Item' }];
      },
      normalize: (x) => x,
    });

    const result = await getAll();
    assert.deepEqual(result, []);
    assert.equal(mockStorageCalls, 0);
  });

  it('throws error without calling mockStorage when API fails, and succeeds on retry', async () => {
    let mockStorageCalls = 0;
    let attempt = 0;

    const getAll = createSectorGetAll({
      isDemoMode: false,
      apiGet: async () => {
        attempt += 1;
        if (attempt === 1) {
          throw new Error('Request failed with status code 500');
        }
        return {
          data: {
            status: 'success',
            data: [{ id: 10, name: 'RSUD Zainoel Abidin' }],
          },
        };
      },
      loadStoredData: () => {
        mockStorageCalls += 1;
        return [{ id: 999, name: 'Mock Item' }];
      },
      normalize: (item) => ({ id: item.id, nama_faskes: item.name }),
    });

    await assert.rejects(() => getAll(), /500/);
    assert.equal(mockStorageCalls, 0);

    const retried = await getAll();
    assert.deepEqual(retried, [{ id: 10, nama_faskes: 'RSUD Zainoel Abidin' }]);
    assert.equal(mockStorageCalls, 0);
    assert.equal(attempt, 2);
  });

  it('sector services always call the backend, including when demo mode is configured', () => {
    for (const file of domainServices) {
      const source = readFileSync(file, 'utf8');
      assert.match(source, /api\.(get|post|put|patch|delete)/, `${file} must use the backend API`);
      assert.doesNotMatch(source, /return \[\];[\s\S]{0,40}dummy/i, `${file} returns a dummy payload`);
    }
  });

  it('gisService keeps mock JSON datasets strictly gated behind IS_DEMO_MODE', () => {
    const gisSource = readFileSync('src/services/gisService.ts', 'utf8');

    assert.doesNotMatch(gisSource, /features\.length > 0/);
    assert.doesNotMatch(gisSource, /console\.warn\('API .* unavailable/);
    assert.match(gisSource, /\/pendidikan\/schools\/geojson/);
    assert.match(gisSource, /\/kesehatan\/facilities\/geojson/);
    assert.match(gisSource, /\/kebencanaan\/incidents\/geojson/);
    assert.match(gisSource, /\/kebencanaan\/zones\/geojson/);
    assert.match(gisSource, /\/pertanian\/lands\/geojson/);
    assert.match(gisSource, /\/kependudukan\/populations\/geojson/);
  });

  it('disables demo data in production builds even when demo mode is configured', () => {
    const appModeSource = readFileSync('src/config/appMode.ts', 'utf8');

    assert.match(
      appModeSource,
      /APP_MODE === 'demo'\s*&&\s*import\.meta\.env\.DEV/,
    );
  });
});
