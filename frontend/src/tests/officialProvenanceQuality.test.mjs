import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}

test('Tahap 7E: OfficialSourceCatalogPanel, DatasetProvenanceQualityPanel, and academic components have zero em dashes and wire real governance APIs', () => {
  const sourcePanel = readSrc('src/components/ml/OfficialSourceCatalogPanel.tsx');
  const provPanel = readSrc('src/components/ml/DatasetProvenanceQualityPanel.tsx');
  const evalPanel = readSrc('src/components/ml/ModelEvaluationPanel.tsx');
  const kmeansPanel = readSrc('src/components/ml/KMeansExperimentPanel.tsx');
  const monitorSection = readSrc('src/components/dashboard/AdminMlMonitoringSection.tsx');
  const mlPage = readSrc('src/pages/MlManagementPage.tsx');
  const mlService = readSrc('src/services/mlAdminService.ts');
  const monitorService = readSrc('src/services/dashboardMonitoringService.ts');

  for (const [name, src] of [
    ['OfficialSourceCatalogPanel', sourcePanel],
    ['DatasetProvenanceQualityPanel', provPanel],
    ['ModelEvaluationPanel', evalPanel],
    ['KMeansExperimentPanel', kmeansPanel],
    ['AdminMlMonitoringSection', monitorSection],
    ['MlManagementPage', mlPage],
    ['mlAdminService', mlService],
    ['dashboardMonitoringService', monitorService],
  ]) {
    assert.doesNotMatch(src, /\u2014/, `${name} must not contain em dashes`);
  }

  assert.match(mlService, /\/v1\/ml\/sources/);
  assert.match(mlService, /\/v1\/ml\/sources\/acquire/);
  assert.match(mlService, /\/provenance/);
  assert.match(sourcePanel, /allowlisted_for_auto_acquisition/);
  assert.match(sourcePanel, /REQUIRES_MANUAL_ACCESS/);
  assert.match(provPanel, /TEST_FIXTURE/);
  assert.match(provPanel, /SIMULATED/);
  assert.match(provPanel, /Penilaian Delapan Dimensi Kualitas Data Akademik/);
  assert.match(evalPanel, /Perbandingan Model vs Baseline/);
  assert.match(evalPanel, /Overfitting Check/);
  assert.match(kmeansPanel, /Diagnostik Outlier/);
  assert.match(monitorSection, /Sumber Resmi Terverifikasi/);
  assert.match(monitorSection, /publication_eligibility/);
});
