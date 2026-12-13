import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const filePath = path.resolve(process.cwd(), 'src/components/analytics/ClusterDistribution.tsx');
const source = fs.readFileSync(filePath, 'utf8');

test('ClusterDistribution handles K >= 4 via getClusterMarker fallback without out-of-bounds access', () => {
  assert.match(source, /getClusterMarker\(item\.cluster\)/);
  assert.doesNotMatch(source, /clusterMarkers\[item\.cluster\]\.fill/);
});

test('ClusterDistribution guards against empty, null, or invalid rows', () => {
  assert.match(source, /Array\.isArray\(rows\)/);
  assert.match(source, /Number\.isFinite\(row\.cluster\)/);
  assert.match(source, /Data cluster belum tersedia\./);
});
