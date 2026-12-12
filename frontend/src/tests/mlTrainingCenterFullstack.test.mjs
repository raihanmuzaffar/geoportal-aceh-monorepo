import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

function readSrc(relPath) {
  return readFileSync(new URL(`../${relPath.replace(/^src\//, '')}`, import.meta.url), 'utf8');
}

test('Tahap 7D: mlAdminService exposes dataset templates, XLSX upload, immutable version upload, profile, preprocess, and job retry APIs', () => {
  const svc = readSrc('src/services/mlAdminService.ts');

  assert.doesNotMatch(svc, /\u2014/);
  assert.match(svc, /datasetTemplates\(/);
  assert.match(svc, /downloadTemplateBlob\(/);
  assert.match(svc, /uploadDatasetVersion\(/);
  assert.match(svc, /datasetProfile\(/);
  assert.match(svc, /preprocessDataset\(/);
  assert.match(svc, /retryTrainingJob\(/);
  assert.match(svc, /\/v1\/datasets\/templates/);
  assert.match(svc, /\/versions\/upload/);
  assert.match(svc, /\/preprocess/);
  assert.match(svc, /\/retry/);
});

test('Tahap 7D: DatasetTemplateGuidePanel, DatasetProfilePanel, and ModelEvaluationPanel follow DESIGN.md without em dashes or fake data', () => {
  const templatePanel = readSrc('src/components/ml/DatasetTemplateGuidePanel.tsx');
  const profilePanel = readSrc('src/components/ml/DatasetProfilePanel.tsx');
  const evalPanel = readSrc('src/components/ml/ModelEvaluationPanel.tsx');
  const mlPage = [
    readSrc('src/pages/MlManagementPage.tsx'),
    readSrc('src/components/ml/workspace/DatasetsSection.tsx'),
    readSrc('src/components/ml/workspace/TrainingCenterSection.tsx'),
    readSrc('src/components/ml/workspace/EvaluationSection.tsx'),
  ].join('\n');

  for (const [name, src] of [
    ['DatasetTemplateGuidePanel', templatePanel],
    ['DatasetProfilePanel', profilePanel],
    ['ModelEvaluationPanel', evalPanel],
    ['MlManagementWorkspace', mlPage],
  ]) {
    assert.doesNotMatch(src, /\u2014/, `${name} must not contain em dashes`);
  }

  assert.match(templatePanel, /Unduh Template CSV/);
  assert.match(templatePanel, /Unduh Template XLSX/);
  assert.match(templatePanel, /format_example_notice/);

  assert.match(profilePanel, /pii_detected/);
  assert.match(profilePanel, /leakage_columns/);
  assert.match(profilePanel, /numeric_stats/);

  assert.match(evalPanel, /KMeansExperimentPanel/);
  assert.match(evalPanel, /population_forecast/);
  assert.match(evalPanel, /confusion_matrix/);
  assert.match(evalPanel, /feature_importance/);
  assert.match(evalPanel, /roc_auc_ovr/);

  assert.match(mlPage, /\.xlsx/);
  assert.match(mlPage, /Tambah Versi Baru/);
  assert.match(mlPage, /Preprocess/);
  assert.match(mlPage, /Jalankan Ulang/);
  assert.match(mlPage, /<DatasetTemplateGuidePanel/);
  assert.match(mlPage, /<DatasetProfilePanel/);
  assert.match(mlPage, /<ModelEvaluationPanel/);
});
