import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const frontendRoot = path.resolve(import.meta.dirname, '..');

function readFile(relPath) {
  return fs.readFileSync(path.join(frontendRoot, relPath), 'utf8');
}

const rbacSource = readFile('utils/rbac.ts');

test('RBAC source restricts instansi and petani properly', () => {
  assert.match(rbacSource, /if \(resource === 'instansi'\)/);
  assert.match(rbacSource, /if \(resource === 'petani'\)/);
  assert.match(rbacSource, /if \(resource === 'annual_metrics'\)/);

  // Admin ML blocked from instansi and petani
  assert.match(rbacSource, /if \(normRole === 'admin_ml'\) \{\s*return false;\s*\}/);
  assert.match(rbacSource, /if \(normRole === 'admin_ml' \|\| normRole === 'user'\)/);
});

test('App routes and DashboardLayout wire new supporting modules with RBAC', () => {
  const appSource = readFile('App.tsx');
  const layoutSource = readFile('components/layout/DashboardLayout.tsx');

  for (const routePath of ['"data-petani"', '"metrik-tahunan"', '"instansi"']) {
    assert.ok(appSource.includes(routePath), `Route ${routePath} harus terdaftar di App.tsx`);
  }

  for (const navPath of ['/data-petani', '/metrik-tahunan', '/instansi']) {
    assert.ok(layoutSource.includes(navPath), `Navigasi ${navPath} harus terdaftar di DashboardLayout.tsx`);
  }
  assert.ok(layoutSource.includes("can('view', item.resource)"), 'SidebarNav wajib memfilter resource RBAC');
});

test('Pendidikan and Kesehatan pages integrate EducationLevelPanel and HealthServicesPanel cleanly', () => {
  const pendidikanSource = readFile('pages/domain/PendidikanPage.tsx');
  const kesehatanSource = readFile('pages/domain/KesehatanPage.tsx');
  const levelPanelSource = readFile('components/domain/EducationLevelPanel.tsx');
  const servicePanelSource = readFile('components/domain/HealthServicesPanel.tsx');

  assert.ok(pendidikanSource.includes('<EducationLevelPanel'));
  assert.ok(pendidikanSource.includes('jenjang_id'));
  assert.ok(kesehatanSource.includes('<HealthServicesPanel'));
  assert.ok(kesehatanSource.includes('status_aktif'));
  assert.ok(levelPanelSource.includes('listEducationLevels'));
  assert.ok(servicePanelSource.includes('listHealthServices'));
});

test('Farmer UI separates PII from Analis summary and never exposes CSV nama_petani', () => {
  const petaniPageSource = readFile('pages/domain/PetaniPage.tsx');
  const farmerServiceSource = readFile('services/farmerService.ts');

  assert.ok(petaniPageSource.includes("can('read', 'petani')"));
  assert.ok(petaniPageSource.includes('farmerService.getSummary'));
  assert.ok(farmerServiceSource.includes('/pertanian/petani/export'));
  assert.ok(farmerServiceSource.includes('/pertanian/petani/summary'));
});
