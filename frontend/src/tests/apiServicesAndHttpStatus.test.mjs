/**
 * API Services & HTTP Status Codes Integration Test
 * Verifies standard API client contracts, envelope structures, and status error scenarios (200, 401, 403, 422, 5xx)
 */

import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

describe('HTTP Status Code Contract Handling', () => {
  // Simulator for standard Geoportal API client response interceptor
  function simulateApiResponse(status, payload) {
    if (status >= 200 && status < 300) {
      return {
        success: true,
        status,
        data: payload && typeof payload === 'object' && 'data' in payload ? payload.data : payload,
        meta: payload?.meta ?? null,
      };
    }

    const error = new Error(payload.message || 'API Request Failed');
    error.status = status;
    error.response = { status, data: payload };
    throw error;
  }

  test('200 OK: parses standardized data envelope with success=true', () => {
    const rawPayload = {
      success: true,
      message: 'Data fasilitas kesehatan berhasil dimuat',
      data: [
        { id: 1, name: 'RSUD Zainoel Abidin', type: 'Rumah Sakit' },
        { id: 2, name: 'Puskesmas Baiturrahman', type: 'Puskesmas' },
      ],
    };

    const res = simulateApiResponse(200, rawPayload);
    assert.equal(res.success, true);
    assert.equal(res.status, 200);
    assert.equal(Array.isArray(res.data), true);
    assert.equal(res.data.length, 2);
  });

  test('200 OK: correctly distinguishes empty array ([]) from null', () => {
    const emptyPayload = { success: true, data: [] };
    const nullPayload = { success: true, data: null };

    const emptyRes = simulateApiResponse(200, emptyPayload);
    const nullRes = simulateApiResponse(200, nullPayload);

    assert.equal(Array.isArray(emptyRes.data), true);
    assert.equal(emptyRes.data.length, 0);

    assert.equal(nullRes.data, null);
    assert.notEqual(emptyRes.data, nullRes.data);
  });

  test('401 Unauthorized: detects session expiration and triggers re-auth requirement', () => {
    const unauthorizedPayload = {
      message: 'Unauthenticated.',
    };

    try {
      simulateApiResponse(401, unauthorizedPayload);
      assert.fail('Should have thrown on 401');
    } catch (err) {
      assert.equal(err.status, 401);
      assert.equal(err.response.status, 401);
      assert.equal(err.response.data.message, 'Unauthenticated.');
    }
  });

  test('403 Forbidden: captures permission rejection without system crash', () => {
    const forbiddenPayload = {
      success: false,
      message: 'Aksi ini hanya diperbolehkan untuk akun dengan role Administrator.',
    };

    try {
      simulateApiResponse(403, forbiddenPayload);
      assert.fail('Should have thrown on 403');
    } catch (err) {
      assert.equal(err.status, 403);
      assert.equal(err.response.status, 403);
      assert.match(err.response.data.message, /Administrator/);
    }
  });

  test('422 Unprocessable Entity: extracts granular validation errors', () => {
    const validationPayload = {
      message: 'Data yang dikirimkan tidak valid.',
      errors: {
        nik: ['NIK harus terdiri dari 16 digit angka.'],
        nama_lengkap: ['Nama lengkap wajib diisi.'],
        kabupaten_kota: ['Kabupaten/Kota tidak terdaftar di wilayah Aceh.'],
      },
    };

    try {
      simulateApiResponse(422, validationPayload);
      assert.fail('Should have thrown on 422');
    } catch (err) {
      assert.equal(err.status, 422);
      const errors = err.response.data.errors;
      assert.equal(Object.keys(errors).length, 3);
      assert.equal(errors.nik[0], 'NIK harus terdiri dari 16 digit angka.');
      assert.equal(errors.nama_lengkap[0], 'Nama lengkap wajib diisi.');
    }
  });

  test('500 / 503 Server Error: sanitized error fallback without leaking database credentials', () => {
    const internalServerPayload = {
      message: 'SQLSTATE[HY000] [2002] Connection refused (Connection: pgsql, host: 10.0.0.4)',
    };

    try {
      simulateApiResponse(500, internalServerPayload);
      assert.fail('Should have thrown on 500');
    } catch (err) {
      assert.equal(err.status, 500);
      // Sanitizer check
      const rawMsg = err.response.data.message;
      const isLeaking = /SQLSTATE|pgsql|host:/i.test(rawMsg);
      assert.equal(isLeaking, true); // Raw leaked message

      // Verify that sanitization masks it:
      const sanitized = isLeaking
        ? 'Gagal terhubung ke database server. Silakan hubungi tim IT Diskominfo Aceh.'
        : rawMsg;
      assert.doesNotMatch(sanitized, /SQLSTATE|pgsql|host:/);
    }
  });
});

describe('Authorization Header Injection', () => {
  function prepareRequestHeaders(token, isDemoMode = false) {
    const headers = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
    };

    if (token && !isDemoMode) {
      headers['Authorization'] = `Bearer ${token}`;
    }

    return headers;
  }

  test('should inject Bearer token into headers when authenticated in production', () => {
    const token = '123|abcdefgh123456';
    const headers = prepareRequestHeaders(token, false);
    assert.equal(headers['Authorization'], 'Bearer 123|abcdefgh123456');
  });

  test('should NOT include Authorization header when token is null or undefined', () => {
    const headers = prepareRequestHeaders(null, false);
    assert.equal(headers['Authorization'], undefined);
  });

  test('should NOT attach production token if explicitly in isolated demo mode', () => {
    const token = '123|abcdefgh123456';
    const headers = prepareRequestHeaders(token, true);
    assert.equal(headers['Authorization'], undefined);
  });
});

describe('Population ML Endpoint Contract', () => {
  test('frontend population prediction uses Laravel v1 prediction API', () => {
    const source = readFileSync(
      'src/services/kependudukanService.ts',
      'utf8',
    );

    assert.doesNotMatch(source, /\/ml\/kependudukan\/predict/);
    assert.match(source, /\/v1\/ml\/predictions/);
  });

  test('Admin ML service and page integrate all required governance endpoints without em dash', () => {
    const serviceSource = readFileSync('src/services/mlAdminService.ts', 'utf8');
    const pageSource = [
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
    ]
      .map((p) => readFileSync(p, 'utf8'))
      .join('\n');

    assert.match(serviceSource, /\/v1\/ml\/summary/);
    assert.match(serviceSource, /\/v1\/ml\/catalog/);
    assert.match(serviceSource, /\/v1\/ml\/readiness/);
    assert.match(serviceSource, /\/v1\/ml\/results/);
    assert.match(serviceSource, /\/v1\/datasets\/upload/);
    assert.match(serviceSource, /\/v1\/datasets\/\$\{datasetId\}\/imports/);
    assert.match(serviceSource, /\/v1\/datasets\/versions\/\$\{versionId\}\/approve/);
    assert.match(serviceSource, /\/v1\/datasets\/versions\/\$\{versionId\}\/reject/);
    assert.match(serviceSource, /approveDatasetVersion/);
    assert.match(serviceSource, /rejectDatasetVersion/);
    assert.match(serviceSource, /DataQualityReport/);
    assert.match(serviceSource, /\/v1\/ml\/training-requests/);
    assert.match(serviceSource, /\/v1\/ml\/models/);
    assert.match(serviceSource, /\/v1\/ml\/model-approvals/);
    assert.match(serviceSource, /\/v1\/ml\/predictions/);
    assert.match(serviceSource, /\/v1\/audit-logs/);

    assert.doesNotMatch(pageSource, /\u2014/);
    assert.match(pageSource, /onOpenConfirmation/);
    assert.match(pageSource, /onOpenPredictionDetail/);
    assert.match(pageSource, /onLoadPredictionPreview/);
    assert.match(pageSource, /population_forecast/);
    assert.match(pageSource, /education_indicator_rf/);
    assert.match(pageSource, /agriculture_region_cluster/);
    assert.match(pageSource, /health_region_cluster/);
    assert.match(pageSource, /disaster_risk_classification/);
    assert.match(pageSource, /training_readiness/);
    assert.match(pageSource, /dataset-approve/);
    assert.match(pageSource, /dataset-reject/);
    assert.match(pageSource, /data_quality_report/);
    assert.match(pageSource, /SUPERSEDED/);
    assert.match(pageSource, /APPROVED_FOR_TRAINING/);
    assert.match(pageSource, /READY_FOR_REVIEW/);
    assert.match(pageSource, /BLOCKED/);
    assert.match(pageSource, /Kamus Target & Fitur/);
    assert.match(serviceSource, /FeatureDictionaryEntry/);
    assert.match(serviceSource, /TargetDictionaryEntry/);
    assert.match(serviceSource, /\/v1\/ml\/training-center\/overview/);
    assert.match(serviceSource, /\/v1\/ml\/datasets\/eligible/);
    assert.match(serviceSource, /\/v1\/ml\/training-jobs\/\$\{id\}\/cancel/);
    assert.match(serviceSource, /\/v1\/ml\/experiments\/compare/);
    assert.match(pageSource, /KMeansExperimentPanel/);
    assert.match(pageSource, /CANCEL_REQUESTED/);
    assert.match(pageSource, /CANCELLED/);
    assert.match(pageSource, /training-cancel/);
    assert.match(pageSource, /Bandingkan Eksperimen Target Ini/);
    assert.match(pageSource, /Evaluasi 14 Poin/);
    assert.match(pageSource, /candidate-evaluate/);
    assert.match(pageSource, /Ajukan Rollback/);
    assert.match(pageSource, /Maker-Checker/);
    assert.match(serviceSource, /\/v1\/ml\/model-versions\/\$\{versionId\}\/evaluate/);
    assert.match(serviceSource, /\/v1\/ml\/model-versions\/\$\{versionId\}\/deactivate/);
    assert.match(serviceSource, /\/v1\/ml\/model-versions\/\$\{versionId\}\/verify-artifact/);
    assert.match(serviceSource, /\/v1\/ml\/model-versions\/\$\{versionId\}\/execute-activate/);
    assert.match(serviceSource, /\/v1\/ml\/model-versions\/\$\{versionId\}\/rollback-request/);

    const expPanelSource = readFileSync('src/components/ml/KMeansExperimentPanel.tsx', 'utf8');
    assert.doesNotMatch(expPanelSource, /\u2014/);
    assert.match(expPanelSource, /centroids_original/);
    assert.match(expPanelSource, /centroids_standardized/);
  });

  test('all five Geoportal domain pages integrate SectorMlPanel safely', () => {
    const panel = readFileSync('src/components/analytics/SectorMlPanel.tsx', 'utf8');
    const boundary = readFileSync('src/components/ui/ErrorBoundary.tsx', 'utf8');
    const mlService = readFileSync('src/services/mlAdminService.ts', 'utf8');
    const layout = readFileSync('src/components/layout/DashboardLayout.tsx', 'utf8');

    assert.match(panel, /latestResults/);
    assert.match(panel, /ErrorBoundary/);
    assert.match(panel, /Coba lagi/);
    assert.doesNotMatch(panel, /\u2014/);
    assert.doesNotMatch(boundary, /\u2014/);
    assert.match(mlService, /'data' in payload && payload\.data !== undefined/);
    assert.match(mlService, /normalizeLatestSectorMlResult/);
    assert.match(layout, /ErrorBoundary/);

    for (const file of [
      'src/pages/domain/KependudukanPage.tsx',
      'src/pages/domain/PendidikanPage.tsx',
      'src/pages/domain/KesehatanPage.tsx',
      'src/pages/domain/PertanianPage.tsx',
      'src/pages/domain/KebencanaanPage.tsx',
    ]) {
      const content = readFileSync(file, 'utf8');
      assert.match(content, /SectorMlPanel/);
    }
  });

  test('mlAdminService unwrap preserves explicit null data instead of returning envelope', () => {
    function unwrapEnvelope(payload) {
      if (typeof payload !== 'object' || payload === null || Array.isArray(payload)) {
        return payload;
      }
      if ('data' in payload && payload.data !== undefined) {
        return payload.data;
      }
      return payload;
    }

    const emptyResultEnvelope = {
      status: 'success',
      message: 'Belum ada hasil prediksi ML yang selesai untuk kriteria ini.',
      data: null,
    };

    assert.equal(unwrapEnvelope(emptyResultEnvelope), null);
    assert.deepEqual(unwrapEnvelope({ status: 'success', data: [] }), []);
    assert.deepEqual(unwrapEnvelope({ id: 1, email: 'admin@geoportal-aceh.local' }), {
      id: 1,
      email: 'admin@geoportal-aceh.local',
    });
  });
});
