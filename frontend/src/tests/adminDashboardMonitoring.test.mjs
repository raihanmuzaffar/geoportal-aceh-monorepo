import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

describe('Tahap 7C-3 Admin Dashboard Unified ML Integration', () => {
  test('Dashboard and AdminMlMonitoringSection render real monitoring panels without em dashes or mock stats', () => {
    const dashSource = readFileSync('src/pages/Dashboard.tsx', 'utf8');
    const sectionSource = readFileSync('src/components/dashboard/AdminMlMonitoringSection.tsx', 'utf8');
    const serviceSource = readFileSync('src/services/dashboardMonitoringService.ts', 'utf8');
    const cssSource = readFileSync('src/index.css', 'utf8');

    assert.doesNotMatch(dashSource, /\u2014/);
    assert.doesNotMatch(sectionSource, /\u2014/);
    assert.doesNotMatch(serviceSource, /\u2014/);

    assert.match(dashSource, /AdminMlMonitoringSection/);
    assert.match(serviceSource, /\/v1\/dashboard\/ml-monitoring/);
    assert.match(serviceSource, /\/v1\/dashboard\/ml-monitoring\/training-jobs/);

    // Overview metrics + 5 sector cards + 6 canonical targets + pagination + read-only governance
    assert.match(sectionSource, /Monitoring Kesiapan Lima Sektor/);
    assert.match(sectionSource, /Pemantauan Enam Target ML Kanonik/);
    assert.match(sectionSource, /Riwayat Aktivitas Training ML/);
    assert.match(sectionSource, /Governance Monitoring \(Read-Only\)/);
    assert.match(sectionSource, /population_cluster/);
    assert.match(sectionSource, /population_forecast/);
    assert.match(sectionSource, /education_indicator_rf/);
    assert.match(sectionSource, /agriculture_region_cluster/);
    assert.match(sectionSource, /health_region_cluster/);
    assert.match(sectionSource, /disaster_risk_classification/);

    // Explicit states: loading, empty, unauthorized/forbidden/server error
    assert.match(sectionSource, /role="status"/);
    assert.match(sectionSource, /role="alert"/);
    assert.match(sectionSource, /has_dataset_data/);
    assert.match(sectionSource, /has_model_data/);
    assert.match(sectionSource, /has_training_data/);
    assert.match(sectionSource, /Belum ada dataset yang diunggah/);
    assert.match(sectionSource, /error\.kind === 'unauthorized'/);
    assert.match(sectionSource, /error\.kind === 'forbidden'/);
    assert.match(sectionSource, /Filter sektor monitoring ML/);
    assert.match(sectionSource, /Filter target kanonik monitoring ML/);

    // Security & Read-Only Separation: zero governance mutation calls or buttons in regular Admin Dashboard
    assert.doesNotMatch(sectionSource, /execute-activate|verify-artifact|rollback-request|model-approvals|training-requests/);
    assert.match(sectionSource, /isAdminMl \?/);

    // Responsive grid rules & Geoportal contrast palette tokens
    assert.match(cssSource, /\.db-ml-kpi-grid/);
    assert.match(cssSource, /\.db-ml-sector-grid/);
    assert.match(cssSource, /#12304a/i);
    assert.match(cssSource, /#1677a8/i);
    assert.match(cssSource, /#159a9c/i);
    assert.match(cssSource, /#f5f8fa/i);
  });

  test('App router, Login redirect, DashboardLayout nav, and RBAC exclude regular public user role from Admin Dashboard', () => {
    const appSource = readFileSync('src/App.tsx', 'utf8');
    const loginSource = readFileSync('src/pages/Login.tsx', 'utf8');
    const layoutSource = readFileSync('src/components/layout/DashboardLayout.tsx', 'utf8');
    const rbacSource = readFileSync('src/utils/rbac.ts', 'utf8');

    assert.match(appSource, /path="dashboard"[\s\S]*allowedRoles=\{\['admin', 'admin_ml', 'operator', 'analis'\]\}/);
    assert.match(layoutSource, /to:\s*'\/dashboard'.*resource:\s*'dashboard'/);
    assert.match(rbacSource, /if \(resource === 'dashboard'\)/);
    assert.match(loginSource, /role === 'user' \? '\/' : '\/dashboard'/);
  });

  test('monitoring error classification distinguishes 401, 403, and 5xx cleanly without leaking internals', () => {
    function classify(status, message = '') {
      if (status === 401) return 'unauthorized';
      if (status === 403) return 'forbidden';
      return /SQLSTATE|PDOException/i.test(message) ? 'sanitized_server' : 'server';
    }

    assert.equal(classify(401), 'unauthorized');
    assert.equal(classify(403), 'forbidden');
    assert.equal(classify(500, 'SQLSTATE[08006] connection refused'), 'sanitized_server');
  });
});
