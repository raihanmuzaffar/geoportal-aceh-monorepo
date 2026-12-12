import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { classifyApiError } from '../services/serviceHelpers.ts';
import { sanitizeErrorMessage, extractLaravelValidationErrors } from '../utils/formatters.ts';

test('Stage 7R.9: classifyApiError handles all 12 mandatory HTTP status codes safely', () => {
  const cases = [
    [400, { message: 'Parameter filter wilayah tidak valid.' }, 'bad_request', /Parameter filter wilayah/],
    [401, { message: 'Unauthenticated.' }, 'unauthorized', /Sesi tidak valid/],
    [403, { code: 'FORBIDDEN', message: 'Forbidden' }, 'forbidden', /AKSES DITOLAK/],
    [404, { message: 'Dataset tidak ditemukan.' }, 'not_found', /Dataset tidak ditemukan/],
    [409, { message: 'Konflik Idempotency-Key.' }, 'conflict', /Konflik Idempotency-Key/],
    [410, { code: 'LEGACY_TARGET_DEPRECATED', message: 'Target legacy student_distribution_cluster telah deprecated.' }, 'gone', /deprecated|dihentikan/],
    [413, { message: '<html><head><title>413 Request Entity Too Large</title></head></html>' }, 'payload_too_large', /batas maksimum unggahan/],
    [422, { message: 'Data validasi gagal.', errors: { email: ['Email tidak valid.'] } }, 'validation', /Data validasi gagal/],
    [429, { message: 'Terlalu banyak permintaan.' }, 'rate_limited', /Terlalu banyak permintaan/],
    [500, { message: 'SQLSTATE[HY000] Connection refused host=10.0.0.4 DB_PASSWORD=secret' }, 'server', /kendala internal/],
    [502, { message: '<html><body>502 Bad Gateway</body></html>' }, 'server', /HTTP 502/],
    [503, { message: 'Service temporarily unavailable' }, 'server', /HTTP 503/],
  ];

  for (const [status, data, expectedKind, expectedPattern] of cases) {
    const result = classifyApiError({ response: { status, data } });
    assert.equal(result.kind, expectedKind, `unexpected kind for HTTP ${status}`);
    assert.equal(result.status, status, `missing status field for HTTP ${status}`);
    assert.match(result.message, expectedPattern, `unexpected message for HTTP ${status}: ${result.message}`);
    assert.doesNotMatch(result.message, /SQLSTATE|<html|DB_PASSWORD|Stack trace/i);
  }

  // Schema-not-ready 503 remains distinguishable from generic 503
  const schema503 = classifyApiError({
    response: {
      status: 503,
      data: {
        status: 'MIGRATION_REQUIRED',
        code: 'SCHEMA_NOT_READY',
        message: 'Migrasi diperlukan.',
        missing_resources: ['ml_publications'],
      },
    },
  });
  assert.equal(schema503.kind, 'schema');
  assert.deepEqual(schema503.missingResources, ['ml_publications']);
});

test('Stage 7R.9: sanitizeErrorMessage masks SQL, Python tracebacks, HTML gateway pages, and secrets across 400-503', () => {
  for (const status of [400, 401, 403, 404, 409, 410, 413, 422, 429, 500, 502, 503]) {
    const genericAxiosErr = {
      message: `Request failed with status code ${status}`,
      response: { status, data: {} },
    };
    const msg = sanitizeErrorMessage(genericAxiosErr);
    assert.doesNotMatch(msg, /Request failed with status code/);
    assert.ok(msg.length > 10, `empty sanitized message for status ${status}`);
  }

  const pyTrace = {
    response: {
      status: 500,
      data: { detail: 'Traceback (most recent call last): File "/app/main.py", line 42, ML_SERVICE_API_KEY=abc' },
    },
  };
  const maskedPy = sanitizeErrorMessage(pyTrace);
  assert.doesNotMatch(maskedPy, /Traceback|\/app\/main\.py|ML_SERVICE_API_KEY/);

  const html502 = {
    response: {
      status: 502,
      data: { message: '<!DOCTYPE html><html><body>502 Bad Gateway nginx</body></html>' },
    },
  };
  const masked502 = sanitizeErrorMessage(html502);
  assert.match(masked502, /HTTP 502/);
  assert.doesNotMatch(masked502, /<!DOCTYPE|<html/i);

  const v422 = extractLaravelValidationErrors({
    response: { status: 422, data: { errors: { kode_wilayah: ['Kode wilayah wajib 4 digit BPS Aceh.'] } } },
  });
  assert.deepEqual(v422.kode_wilayah, ['Kode wilayah wajib 4 digit BPS Aceh.']);
});

test('Stage 7R.9: appMode defaults to production and disables mock/demo fallback outside explicit DEV demo', () => {
  const appModeSrc = readFileSync('src/config/appMode.ts', 'utf8');
  assert.match(appModeSrc, /configuredMode === 'demo' \? 'demo' : 'production'/);
  assert.match(appModeSrc, /IS_DEMO_MODE = APP_MODE === 'demo' && import\.meta\.env\.DEV/);

  const helpersSrc = readFileSync('src/services/serviceHelpers.ts', 'utf8');
  assert.equal(helpersSrc.includes('\u2014'), false, 'serviceHelpers.ts must not contain em dash');
});
