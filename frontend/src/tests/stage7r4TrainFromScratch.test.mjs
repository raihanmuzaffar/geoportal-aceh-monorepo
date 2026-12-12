import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { classifyApiError } from '../services/serviceHelpers.ts';

test('Stage 7R.4 T9: classifyApiError handles 409 conflict and 429 rate limits cleanly', () => {
  const conflict = classifyApiError({
    response: { status: 409, data: { code: 'IDEMPOTENCY_KEY_CONFLICT', message: 'Konflik Idempotency-Key.' } },
  });
  assert.equal(conflict.kind, 'conflict');
  assert.match(conflict.message, /Konflik Idempotency-Key/);

  const limited = classifyApiError({
    response: { status: 429, data: { message: 'Antrean penuh.' } },
  });
  assert.equal(limited.kind, 'rate_limited');
  assert.match(limited.message, /Antrean penuh/);
});

test('Stage 7R.4 T5/T9: mlAdminService supports Idempotency-Key headers on upload, training submit, and retry', () => {
  const svc = readFileSync('src/services/mlAdminService.ts', 'utf8');
  assert.match(svc, /idempotencyKey\?: string/);
  assert.match(svc, /'Idempotency-Key': idempotencyKey/);
  assert.match(svc, /'Idempotency-Key': options\.idempotency_key/);
  assert.match(svc, /recoverStaleJobs/);
});

test('Stage 7R.4 T2/T5/T9: Admin ML workspace wires idempotency key, stale recovery, unmount polling guard, and zero-model empty states', () => {
  const mlPage = readFileSync('src/pages/MlManagementPage.tsx', 'utf8');
  const trainingSec = readFileSync('src/components/ml/workspace/TrainingCenterSection.tsx', 'utf8');
  const registrySec = readFileSync('src/components/ml/workspace/ModelRegistrySection.tsx', 'utf8');

  assert.match(mlPage, /mountedRef\.current = false/);
  assert.match(mlPage, /pollSeqRef\.current/);
  assert.match(mlPage, /onRecoverStaleJobs=/);
  assert.match(trainingSec, /submitIdempotencyKey/);
  assert.match(trainingSec, /idempotency_key: submitIdempotencyKey/);
  assert.match(trainingSec, /Pulihkan Job Macet/);
  assert.match(registrySec, /MODEL_NOT_AVAILABLE/);
  assert.match(registrySec, /WorkspaceEmptyState/);

  for (const [label, src] of [
    ['MlManagementPage.tsx', mlPage],
    ['TrainingCenterSection.tsx', trainingSec],
    ['ModelRegistrySection.tsx', registrySec],
    ['mlAdminService.ts', readFileSync('src/services/mlAdminService.ts', 'utf8')],
    ['serviceHelpers.ts', readFileSync('src/services/serviceHelpers.ts', 'utf8')],
  ]) {
    assert.equal(src.includes('\u2014'), false, `${label} must not contain em dash characters per DESIGN.md`);
  }
});
