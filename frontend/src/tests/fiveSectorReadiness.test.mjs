import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}

const SECTORS = [
  ['KependudukanPage', 'kependudukan'],
  ['PendidikanPage', 'pendidikan'],
  ['PertanianPage', 'pertanian'],
  ['KesehatanPage', 'kesehatan'],
  ['KebencanaanPage', 'kebencanaan'],
];

test('Tahap 7F: kesiapan data dan model tampil pada lima halaman layanan dari API readiness aktual', () => {
  const panel = readSrc('src/components/analytics/SectorReadinessPanel.tsx');

  assert.doesNotMatch(panel, /\u2014/, 'SectorReadinessPanel must not contain em dashes');
  assert.match(panel, /mlAdminService/);
  assert.match(panel, /\.readiness\(\)/, 'panel must call the readiness API through mlAdminService');
  assert.match(panel, /isUser/, 'panel must guard non-privileged roles');
  assert.match(panel, /Memuat status/, 'panel must expose a loading state');
  assert.match(panel, /Belum ada target ML/, 'panel must expose an empty state');
  assert.match(panel, /Gagal memuat/, 'panel must expose an error state');
  assert.match(panel, /training_readiness/);
  assert.match(panel, /inference_readiness/);
  assert.match(panel, /active_model/);

  for (const [page, sector] of SECTORS) {
    const src = readSrc(`src/pages/domain/${page}.tsx`);
    assert.match(
      src,
      /import SectorReadinessPanel from '\.\.\/\.\.\/components\/analytics\/SectorReadinessPanel';/,
      `${page} must import SectorReadinessPanel`,
    );
    assert.match(
      src,
      new RegExp(`<SectorReadinessPanel sector="${sector}"`),
      `${page} must render SectorReadinessPanel for ${sector}`,
    );
  }
});
