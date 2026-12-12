import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}

const WORKSPACE_FILES = [
  'src/pages/MlManagementPage.tsx',
  'src/components/ml/workspace/mlWorkspaceConstants.ts',
  'src/components/ml/workspace/StatusBadge.tsx',
  'src/components/ml/workspace/WorkspaceStateNotice.tsx',
  'src/components/ml/workspace/OverviewSection.tsx',
  'src/components/ml/workspace/SectorsModelsSection.tsx',
  'src/components/ml/workspace/DatasetsSection.tsx',
  'src/components/ml/workspace/TrainingCenterSection.tsx',
  'src/components/ml/workspace/EvaluationSection.tsx',
  'src/components/ml/workspace/ModelRegistrySection.tsx',
  'src/components/ml/workspace/ApprovalsPublicationSection.tsx',
  'src/components/ml/workspace/AuditSection.tsx',
];

describe('Stage 7O-FE: Admin ML Operations Workspace', () => {
  test('enforces zero em dashes, strict no-any TypeScript discipline, and no direct FastAPI URLs', () => {
    for (const filePath of WORKSPACE_FILES) {
      const content = readSrc(filePath);
      assert.doesNotMatch(content, /\u2014/, `${filePath} must not contain em dashes`);
      assert.doesNotMatch(content, /http:\/\/localhost:8001|ml-service/i, `${filePath} must never call FastAPI directly`);
      assert.doesNotMatch(content, /:\s*any\b|\bas\s+any\b/, `${filePath} must avoid TypeScript any`);
    }
  });

  test('maps exactly 5 sectors and 6 canonical targets while excluding all 4 deprecated legacy targets', () => {
    const constantsSrc = readSrc('src/components/ml/workspace/mlWorkspaceConstants.ts');

    for (const sector of ['kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan']) {
      assert.match(constantsSrc, new RegExp(`slug:\\s*'${sector}'`));
    }

    for (const target of [
      'population_cluster',
      'population_forecast',
      'education_indicator_rf',
      'agriculture_region_cluster',
      'health_region_cluster',
      'disaster_risk_classification',
    ]) {
      assert.match(constantsSrc, new RegExp(`slug:\\s*'${target}'`));
    }

    for (const legacy of [
      'student_distribution_cluster',
      'agricultural_productivity',
      'health_risk_classification',
      'disaster_hotspot_clustering',
    ]) {
      assert.match(constantsSrc, new RegExp(`'${legacy}'`), `${legacy} must be in DEPRECATED_LEGACY_TARGETS`);
      const trainingSrc = readSrc('src/components/ml/workspace/TrainingCenterSection.tsx');
      assert.doesNotMatch(trainingSrc, new RegExp(legacy), `TrainingCenterSection must not reference deprecated target ${legacy}`);
    }
  });

  test('provides 8-section navigation and React Router sub-routes guarded strictly by admin_ml', () => {
    const constantsSrc = readSrc('src/components/ml/workspace/mlWorkspaceConstants.ts');
    const appSrc = readSrc('src/App.tsx');
    const layoutSrc = readSrc('src/components/layout/DashboardLayout.tsx');
    const pageSrc = readSrc('src/pages/MlManagementPage.tsx');

    for (const section of [
      'Overview',
      'Sectors & Models',
      'Datasets',
      'Training Center',
      'Evaluation',
      'Model Registry',
      'Approvals & Publication',
      'Activity & Audit',
    ]) {
      assert.match(constantsSrc, new RegExp(section));
    }

    assert.match(appSrc, /path="admin\/ml"/);
    assert.match(appSrc, /path="admin\/ml\/:section"/);
    assert.match(appSrc, /allowedRoles=\{\['admin_ml'\]\}/);
    assert.match(layoutSrc, /end=\{item\.to !== '\/admin\/ml'\}/);
    assert.match(pageSrc, /Menu Workspace/);
    assert.match(pageSrc, /aria-current=\{active \? 'page' : undefined\}/);
  });

  test('implements all required Bahasa Indonesia status labels and error/empty state handling', () => {
    const constantsSrc = readSrc('src/components/ml/workspace/mlWorkspaceConstants.ts');
    const noticeSrc = readSrc('src/components/ml/workspace/WorkspaceStateNotice.tsx');

    for (const label of [
      'Siap',
      'Struktur database perlu diperbarui',
      'Struktur data belum tersedia',
      'Anda tidak memiliki akses',
      'Dataset belum siap',
      'Training belum dapat dijalankan',
      'Evaluasi belum tersedia',
      'Belum ada model aktif',
      'Prediksi belum tersedia',
      'Belum dapat dipublikasikan',
      'Hanya untuk penggunaan internal',
      'Telah dipublikasikan',
      'Belum diperiksa',
      'Valid dengan peringatan',
      'Tidak valid',
      'Membutuhkan pemeriksaan manual',
    ]) {
      assert.match(constantsSrc, new RegExp(label));
    }

    assert.match(noticeSrc, /WorkspaceLoadingState/);
    assert.match(noticeSrc, /WorkspaceEmptyState/);
    assert.match(noticeSrc, /WorkspaceErrorState/);
    assert.match(noticeSrc, /kind === 'unauthorized'/);
    assert.match(noticeSrc, /kind === 'forbidden'/);
    assert.match(noticeSrc, /kind === 'network'/);
  });

  test('implements 9-step guided Training Center wizard without fabricating progress or auto-activating models', () => {
    const trainingSrc = readSrc('src/components/ml/workspace/TrainingCenterSection.tsx');

    assert.match(trainingSrc, /Langkah 1: Pilih Sektor & Target Kanonik/);
    assert.match(trainingSrc, /Langkah 2: Pilih Dataset yang Kompatibel/);
    assert.match(trainingSrc, /Langkah 3: Pemeriksaan Kesiapan Data Pra-Training/);
    assert.match(trainingSrc, /Langkah 4: Konfigurasi Parameter Pelatihan/);
    assert.match(trainingSrc, /Langkah 5: Tinjauan Akhir Sebelum Pengiriman/);
    assert.match(trainingSrc, /Langkah 6: Kirim Permintaan Training/);
    assert.match(trainingSrc, /Langkah 7: Pemantauan Job Pelatihan & Antrean/);
    assert.match(trainingSrc, /Langkah 8: Evaluasi Ilmiah Kandidat Model/);
    assert.match(trainingSrc, /Langkah 9: Identitas Kandidat & Kelayakan Tata Kelola/);
    assert.match(trainingSrc, /bukan model aktif otomatis/);
    assert.match(trainingSrc, /disabled=\{busy \|\| !selectedDatasetRecord \|\| !allMandatoryReady \|\| !paramCheck\.valid\}/);
  });

  test('implements Model Registry lifecycle stepper, Maker-Checker self-approval guard, and Audit sanitization', () => {
    const registrySrc = readSrc('src/components/ml/workspace/ModelRegistrySection.tsx');
    const approvalsSrc = readSrc('src/components/ml/workspace/ApprovalsPublicationSection.tsx');
    const auditSrc = readSrc('src/components/ml/workspace/AuditSection.tsx');
    const constantsSrc = readSrc('src/components/ml/workspace/mlWorkspaceConstants.ts');

    assert.match(registrySrc, /'draft', 'training', 'candidate', 'evaluated', 'approved', 'active'/);
    assert.match(registrySrc, /Aktif Digunakan/);
    assert.match(registrySrc, /isAdminMl \?/);

    assert.match(approvalsSrc, /isSelfRequest/);
    assert.match(approvalsSrc, /requested_by/);
    assert.match(approvalsSrc, /PublicationGovernancePanel/);

    assert.match(auditSrc, /sanitizeChangesForDisplay/);
    assert.match(constantsSrc, /SENSITIVE_KEY_PATTERN/);
  });

  test('includes responsive CSS tokens and breakpoints aligned with Government Enterprise palette', () => {
    const cssSrc = readSrc('src/index.css');

    assert.match(cssSrc, /\.ml-ops-workspace/);
    assert.match(cssSrc, /#12304a/i);
    assert.match(cssSrc, /#1677a8/i);
    assert.match(cssSrc, /#159a9c/i);
    assert.match(cssSrc, /#f5f8fa/i);
    assert.match(cssSrc, /min-height:\s*44px/);
    assert.match(cssSrc, /@media \(max-width: 768px\)/);
    assert.match(cssSrc, /prefers-reduced-motion: reduce/);
  });
});
