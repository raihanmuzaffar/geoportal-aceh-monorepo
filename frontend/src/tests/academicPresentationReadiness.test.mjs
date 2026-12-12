import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}

function readAdminMlWorkspace() {
  const files = [
    'src/pages/MlManagementPage.tsx',
    'src/components/ml/workspace/mlWorkspaceConstants.ts',
    'src/components/ml/workspace/OverviewSection.tsx',
    'src/components/ml/workspace/SectorsModelsSection.tsx',
    'src/components/ml/workspace/DatasetsSection.tsx',
    'src/components/ml/workspace/TrainingCenterSection.tsx',
    'src/components/ml/workspace/EvaluationSection.tsx',
    'src/components/ml/workspace/ModelRegistrySection.tsx',
    'src/components/ml/workspace/ApprovalsPublicationSection.tsx',
    'src/components/ml/workspace/AuditSection.tsx',
  ];
  return files.map((f) => readSrc(f)).join('\n');
}

test('Tahap 7C-5: MlManagementPage integrates Publication Governance workspace for admin_ml', () => {
  const mlPage = readSrc('src/pages/MlManagementPage.tsx');
  const mlWorkspace = readAdminMlWorkspace();
  const pubPanel = readSrc('src/components/ml/PublicationGovernancePanel.tsx');
  const mlService = readSrc('src/services/mlAdminService.ts');

  assert.match(mlPage, /'publikasi'/);
  assert.match(mlWorkspace, /Publication Governance/);
  assert.match(mlWorkspace, /<PublicationGovernancePanel/);
  assert.doesNotMatch(mlWorkspace, /\u2014/);

  assert.doesNotMatch(pubPanel, /\u2014/);
  assert.match(pubPanel, /APPROVED_PENDING_PUBLICATION/);
  assert.match(pubPanel, /INTERNAL_ONLY/);
  assert.match(pubPanel, /PUBLISHED/);
  assert.match(pubPanel, /SUPPRESSED/);
  assert.match(pubPanel, /16-Point/);

  assert.match(mlService, /createPublication/);
  assert.match(mlService, /markPublicationInternalOnly/);
  assert.match(mlService, /rejectPublication/);
});

test('Tahap 7C-5: ServiceCatalogPage connects to live backend status without static claims or em dashes', () => {
  const svcData = readSrc('src/data/publicServices.ts');
  const svcPage = readSrc('src/pages/public/ServiceCatalogPage.tsx');

  assert.doesNotMatch(svcData, /23 kabupaten\/kota/);
  assert.doesNotMatch(svcData, /Model analisis belum dilatih/);
  assert.doesNotMatch(svcData, /layer resmi belum tersedia/);

  assert.match(svcPage, /publicSummaryService\s*\.getHomeSummary/);
  assert.match(svcPage, /<MapView/);
  assert.doesNotMatch(svcPage, /HomeBasemap/);
  assert.doesNotMatch(svcPage, /\u2014/);
});

test('Tahap 7C-5: Login contrast and domain pages comply with WCAG AA and DESIGN.md', () => {
  const loginSrc = readSrc('src/pages/Login.tsx');
  const metrikSrc = readSrc('src/pages/domain/MetrikTahunanPage.tsx');
  const pendidikanSrc = readSrc('src/pages/domain/PendidikanPage.tsx');

  assert.doesNotMatch(loginSrc, /#6A7A70/);
  assert.doesNotMatch(loginSrc, /backdrop-blur-sm/);
  assert.match(loginSrc, /#46534B/);

  assert.doesNotMatch(metrikSrc, /\u2014/);
  assert.doesNotMatch(pendidikanSrc, /\u2014/);
});
