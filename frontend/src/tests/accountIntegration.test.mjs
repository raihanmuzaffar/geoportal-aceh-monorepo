/**
 * Account Area Integration Test Suite
 * Verifies the /akun route, services, and authenticated navigation wiring.
 */

import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const read = (path) => readFileSync(resolve(root, path), 'utf8');

describe('Account area wiring', () => {
  test('App registers the protected /akun route', () => {
    const app = read('App.tsx');

    assert.match(app, /import AccountPage from '\.\/pages\/AccountPage'/);
    assert.match(app, /path="akun" element=\{<AccountPage \/>\}/);
  });

  test('account service uses the Laravel account endpoints', () => {
    const service = read('services/accountService.ts');

    assert.match(service, /api\.patch\('\/v1\/account\/profile'/);
    assert.match(service, /api\.put\('\/v1\/account\/password'/);
    assert.match(service, /api\.get\('\/v1\/account\/activity'/);
  });

  test('account page exposes profile, password, and activity states', () => {
    const page = read('pages/AccountPage.tsx');

    assert.match(page, /id="account-name"/);
    assert.match(page, /id="account-email"/);
    assert.match(page, /id="account-current-password"/);
    assert.match(page, /id="account-new-password"/);
    assert.match(page, /id="account-confirm-password"/);
    assert.match(page, /role="status"/);
    assert.match(page, /role="alert"/);
    assert.match(page, /Belum ada aktivitas tercatat/);
  });

  test('authenticated navigation points users to their account page', () => {
    const layout = read('components/layout/DashboardLayout.tsx');
    const header = read('components/layout/PublicHeader.tsx');

    assert.match(layout, /to: '\/akun', label: 'Akun Saya'/);
    assert.match(layout, /'\/akun': 'Akun Saya'/);
    assert.match(header, /\? '\/akun'/);
  });
});
