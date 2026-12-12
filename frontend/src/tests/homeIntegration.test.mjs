import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appRoot = path.resolve(__dirname, '..', '..');

const readSrc = (relPath) => fs.readFileSync(path.join(appRoot, relPath), 'utf8');

test('Home Integration: HomePage fetches live /api/public/home-summary and embeds MapView WebGIS', () => {
  const homeSrc = readSrc('src/pages/public/HomePage.tsx');
  const serviceSrc = readSrc('src/services/publicSummaryService.ts');

  assert.match(serviceSrc, /\/public\/home-summary/);
  assert.match(homeSrc, /publicSummaryService\.getHomeSummary/);
  assert.match(homeSrc, /AbortController/);
  assert.match(homeSrc, /<MapView/);
  assert.match(homeSrc, /Coba lagi|Muat ulang/);

  // Must not import HomeBasemap or display fake hardcoded ML metrics / silhouette claims
  assert.doesNotMatch(homeSrc, /HomeBasemap/);
  assert.doesNotMatch(homeSrc, /0\.3366/);
  assert.doesNotMatch(homeSrc, /23 kabupaten\/kota/);
  assert.doesNotMatch(homeSrc, /Dataset kependudukan 2024 mencakup/);
});

test('Home Integration: publicDomains and AnalyticsIndexPage contain zero hardcoded ML metrics', () => {
  const domainsSrc = readSrc('src/data/publicDomains.ts');
  assert.doesNotMatch(domainsSrc, /0\.3366/);
  assert.doesNotMatch(domainsSrc, /Hasil clustering tersimpan/);
  assert.doesNotMatch(domainsSrc, /K-Means, 3 cluster/);

  const analyticsIdxSrc = readSrc('src/pages/public/AnalyticsIndexPage.tsx');
  assert.match(analyticsIdxSrc, /publicSummaryService\.getHomeSummary/);
  assert.doesNotMatch(analyticsIdxSrc, /kependudukanCluster2024/);
});
