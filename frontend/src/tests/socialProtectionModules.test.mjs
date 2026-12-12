import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const frontendRoot = path.resolve(import.meta.dirname, '..');

function readFile(relPath) {
  return fs.readFileSync(path.join(frontendRoot, relPath), 'utf8');
}

test('RBAC isolates individu, keluarga, rumah, aset, and bansos strictly to admin/operator', () => {
  const rbacSource = readFile('utils/rbac.ts');

  for (const res of ['individu', 'keluarga', 'rumah', 'aset_keluarga', 'bantuan_sosial', 'statistik_sosial']) {
    assert.ok(rbacSource.includes(`'${res}'`), `Resource ${res} wajib terdaftar di rbac.ts`);
  }

  assert.match(rbacSource, /if \(normRole !== 'admin' && normRole !== 'operator'\)/);
  assert.match(rbacSource, /if \(resource === 'statistik_sosial'\)/);
});

test('App routes and DashboardLayout wire all 6 Tahap 4 pages with role protection', () => {
  const appSource = readFile('App.tsx');
  const layoutSource = readFile('components/layout/DashboardLayout.tsx');

  for (const routePath of [
    '"individu"',
    '"keluarga"',
    '"rumah"',
    '"aset-keluarga"',
    '"bantuan-sosial"',
    '"statistik-sosial"',
  ]) {
    assert.ok(appSource.includes(routePath), `Route ${routePath} harus terdaftar di App.tsx`);
  }

  for (const navPath of ['/individu', '/keluarga', '/rumah', '/aset-keluarga', '/bantuan-sosial', '/statistik-sosial']) {
    assert.ok(layoutSource.includes(navPath), `Navigasi ${navPath} harus terdaftar di DashboardLayout.tsx`);
  }
});

test('Tahap 4 UI pages withhold raw PII in default lists, persist nothing in localStorage, and avoid em dashes or mock fallback', () => {
  const pages = [
    'pages/domain/IndividuPage.tsx',
    'pages/domain/KeluargaPage.tsx',
    'pages/domain/RumahPage.tsx',
    'pages/domain/AsetKeluargaPage.tsx',
    'pages/domain/BantuanSosialPage.tsx',
    'pages/domain/StatistikSosialPage.tsx',
  ];

  for (const pagePath of pages) {
    const src = readFile(pagePath);
    assert.ok(!src.includes('localStorage'), `${pagePath} tidak boleh menyimpan data ke localStorage`);
    assert.ok(!src.includes('mockStorage'), `${pagePath} tidak boleh memakai mockStorage fallback`);
    assert.ok(!src.includes('\u2014'), `${pagePath} tidak boleh memakai em dash`);
    assert.ok(src.includes('CascadingRegionFilter'), `${pagePath} wajib memakai CascadingRegionFilter`);
    assert.ok(src.includes('ErrorState'), `${pagePath} wajib menyediakan ErrorState & retry`);
  }

  const indPage = readFile('pages/domain/IndividuPage.tsx');
  assert.ok(indPage.includes('nik_masked'), 'IndividuPage wajib menampilkan nik_masked');

  const statPage = readFile('pages/domain/StatistikSosialPage.tsx');
  assert.ok(statPage.includes('Ambang Privasi K = 5'), 'StatistikSosialPage wajib menjelaskan threshold suppression');
});
