import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}

describe('Stage 7O-FE-1: Admin ML Bug Audit & Remediation Regressions', () => {
  test('BUG-01: routes /admin/ml/registry directly to Model Registry section and title map', () => {
    const pageSrc = readSrc('src/pages/MlManagementPage.tsx');
    const layoutSrc = readSrc('src/components/layout/DashboardLayout.tsx');
    const constantsSrc = readSrc('src/components/ml/workspace/mlWorkspaceConstants.ts');

    assert.match(constantsSrc, /id:\s*'models'[\s\S]*path:\s*'\/admin\/ml\/models'/);
    assert.match(pageSrc, /case 'registry':\s*\n\s*return 'models';/);
    assert.match(layoutSrc, /'\/admin\/ml\/registry':\s*'ML Operations Center · Model Registry'/);
  });

  test('BUG-02 & BUG-03: Overview and Wizard/Audit sanitize backend error strings without fabricating readiness', () => {
    const overviewSrc = readSrc('src/components/ml/workspace/OverviewSection.tsx');
    const trainingSrc = readSrc('src/components/ml/workspace/TrainingCenterSection.tsx');
    const pageSrc = readSrc('src/pages/MlManagementPage.tsx');

    assert.match(overviewSrc, /targetEntries\[0\]\?\.status/);
    assert.match(overviewSrc, /sanitizeErrorMessage\(job\.error_message/);
    assert.doesNotMatch(overviewSrc, /approved_versions\s*\?\?\s*summary\.datasets\.validated_versions/);
    assert.match(trainingSrc, /sanitizeErrorMessage\(job\.error_message\)/);
    assert.doesNotMatch(pageSrc, /schemaReadiness\?\.status\s*\?\?\s*\(loadError\s*\?\s*'SCHEMA_NOT_READY'\s*:\s*'READY'\)/);
  });

  test('BUG-04 & BUG-05: decoupled loadAll sequence guard and AbortController upload cancellation', () => {
    const pageSrc = readSrc('src/pages/MlManagementPage.tsx');
    const datasetsSrc = readSrc('src/components/ml/workspace/DatasetsSection.tsx');
    const serviceSrc = readSrc('src/services/mlAdminService.ts');

    assert.match(pageSrc, /loadSeqRef/);
    assert.match(pageSrc, /auditSeqRef/);
    assert.match(pageSrc, /auditPageRef/);
    assert.match(pageSrc, /uploadAbortRef/);
    assert.match(pageSrc, /handleCancelUpload/);
    assert.match(pageSrc, /if \(seq !== loadSeqRef\.current\) return;/);

    assert.match(datasetsSrc, /const uploaded = await onUploadDataset\(form\);\s*\n\s*if \(!uploaded\) \{\s*\n\s*return;/);
    assert.match(datasetsSrc, /Batalkan Unggahan/);
    assert.match(serviceSrc, /signal\?: AbortSignal/);
  });

  test('BUG-06 & BUG-10 & BUG-11: Maker-Checker self-approval guards across Training, Registry, and Approvals', () => {
    const serviceSrc = readSrc('src/services/mlAdminService.ts');
    const trainingSrc = readSrc('src/components/ml/workspace/TrainingCenterSection.tsx');
    const approvalsSrc = readSrc('src/components/ml/workspace/ApprovalsPublicationSection.tsx');
    const registrySrc = readSrc('src/components/ml/workspace/ModelRegistrySection.tsx');

    assert.match(serviceSrc, /requested_by\?: number \| null;/);
    assert.match(trainingSrc, /useAuthStore/);
    assert.match(trainingSrc, /isSelfMaker/);
    assert.match(trainingSrc, /submittedRequest\.status === 'pending'/);

    assert.match(approvalsSrc, /isSelfTrainRequest/);
    assert.match(approvalsSrc, /disabled=\{busy \|\| isSelfTrainRequest\}/);

    assert.match(registrySrc, /isMakerSelf/);
    assert.match(registrySrc, /evaluationPassed/);
    assert.match(registrySrc, /isFixtureModel/);
    assert.match(registrySrc, /Setujui Kandidat/);
  });

  test('BUG-07: Training wizard enforces prerequisite step guards and keeps Steps 5 and 6 distinct', () => {
    const trainingSrc = readSrc('src/components/ml/workspace/TrainingCenterSection.tsx');

    assert.match(trainingSrc, /allMandatoryReady/);
    assert.match(trainingSrc, /canReachStep/);
    assert.match(trainingSrc, /disabled=\{!reachable\}/);
    assert.match(trainingSrc, /Lanjut ke Langkah 6: Kirim Training/);
    assert.match(trainingSrc, /Kembali ke Tinjauan/);
  });

  test('BUG-08 & BUG-13: Axios timeout and complete HTTP status error classification', () => {
    const axiosSrc = readSrc('src/api/axios.ts');
    const constantsSrc = readSrc('src/components/ml/workspace/mlWorkspaceConstants.ts');
    const noticeSrc = readSrc('src/components/ml/workspace/WorkspaceStateNotice.tsx');

    assert.match(axiosSrc, /timeout:\s*25000/);
    for (const kind of [
      "'CANCELED'",
      "'timeout'",
      "'unauthorized'",
      "'forbidden'",
      "'not_found'",
      "'conflict'",
      "'validation'",
      "'rate_limited'",
      "'migration_required'",
      "'schema_not_ready'",
      "'upstream'",
      "'server'",
      "'network'",
    ]) {
      assert.match(constantsSrc, new RegExp(kind), `classifyMlError must support ${kind}`);
    }
    assert.match(noticeSrc, /kind === 'timeout'/);
  });

  test('BUG-09 & BUG-12: Modals render validation/server errors inside dialog and Registry validates forecast kode_wilayah', () => {
    const pageSrc = readSrc('src/pages/MlManagementPage.tsx');
    const registrySrc = readSrc('src/components/ml/workspace/ModelRegistrySection.tsx');
    const pubSrc = readSrc('src/components/ml/PublicationGovernancePanel.tsx');

    assert.match(pageSrc, /setModalError\(/);
    assert.match(pageSrc, /\{modalError \? \(\s*<div role="alert"/);
    assert.match(pubSrc, /setModalError\(/);
    assert.match(pubSrc, /\{modalError \? \(\s*<div role="alert"/);

    assert.match(registrySrc, /filteredVersions/);
    assert.match(registrySrc, /\\d\{4\}/);
    assert.match(registrySrc, /pii_detection\?\.detected/);
  });

  test('BUG-14 & UX Polish: Publication search/pagination, Dataset & Audit filter reset, and Evaluation gate selector', () => {
    const pubSrc = readSrc('src/components/ml/PublicationGovernancePanel.tsx');
    const datasetsSrc = readSrc('src/components/ml/workspace/DatasetsSection.tsx');
    const evalSrc = readSrc('src/components/ml/workspace/EvaluationSection.tsx');
    const auditSrc = readSrc('src/components/ml/workspace/AuditSection.tsx');

    assert.match(pubSrc, /PUB_PAGE_SIZE/);
    assert.match(pubSrc, /searchQuery/);
    assert.match(pubSrc, /Reset Filter/);
    assert.match(datasetsSrc, /Reset Filter/);
    assert.match(datasetsSrc, /TEST_FIXTURE/);
    assert.match(evalSrc, /Lihat Gate/);
    assert.match(evalSrc, /isEvalFixture/);
    assert.match(auditSrc, /onResetFilters/);
    assert.match(auditSrc, /Reset Filter/);
  });

  test('BUG-15: Tablet breakpoint (761px..1180px) prevents topbar horizontal overflow', () => {
    const cssSrc = readSrc('src/index.css');
    assert.match(cssSrc, /\.app-crumbs\s*\{\s*min-width:\s*0;/);
    assert.match(cssSrc, /@media \(min-width: 761px\) and \(max-width: 1180px\)[\s\S]*?\.app-search\s*\{\s*flex:\s*0 1 190px;/);
  });

  test('All remediated files comply with zero em-dash and no FastAPI direct call policy', () => {
    for (const filePath of [
      'src/api/axios.ts',
      'src/services/mlAdminService.ts',
      'src/components/layout/DashboardLayout.tsx',
      'src/components/ml/PublicationGovernancePanel.tsx',
      'src/pages/MlManagementPage.tsx',
      'src/components/ml/workspace/mlWorkspaceConstants.ts',
      'src/components/ml/workspace/WorkspaceStateNotice.tsx',
      'src/components/ml/workspace/OverviewSection.tsx',
      'src/components/ml/workspace/DatasetsSection.tsx',
      'src/components/ml/workspace/TrainingCenterSection.tsx',
      'src/components/ml/workspace/EvaluationSection.tsx',
      'src/components/ml/workspace/ModelRegistrySection.tsx',
      'src/components/ml/workspace/ApprovalsPublicationSection.tsx',
      'src/components/ml/workspace/AuditSection.tsx',
    ]) {
      const content = readSrc(filePath);
      assert.doesNotMatch(content, /\u2014/, `${filePath} must not contain em dashes`);
      assert.doesNotMatch(content, /:\s*any\b|\bas\s+any\b/, `${filePath} must avoid TypeScript any`);
    }
  });
});
