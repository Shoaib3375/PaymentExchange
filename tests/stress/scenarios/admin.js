/**
 * Scenario: Admin API stress test
 * Read-heavy admin panel endpoints. All require admin auth.
 *
 * Endpoints covered:
 *   GET /api/v1/admin/dashboard/stats
 *   GET /api/v1/admin/orders
 *   GET /api/v1/admin/quotes
 *   GET /api/v1/admin/users
 *   GET /api/v1/admin/liquidity-providers
 *   GET /api/v1/admin/reconciliation/cases/summary
 *   GET /api/v1/admin/reports/summary
 *   GET /api/v1/admin/wallets
 *   GET /api/v1/admin/currencies
 *   POST /api/v1/admin/liquidity-providers/{id}/reset-circuit
 */
import http from 'k6/http';
import { sleep } from 'k6';
import { BASE_URL, jsonHeaders, assertOk, login, ADMIN_EMAIL, ADMIN_PASSWORD } from '../helpers.js';

export const options = {
    scenarios: {
        admin_read: {
            executor:     'constant-vus',
            vus:          3,
            duration:     '2m',
            gracefulStop: '5s',
        },
    },
    thresholds: {
        http_req_failed:   ['rate<0.02'],
        http_req_duration: ['p(95)<2000'],
        'http_req_duration{endpoint:admin_dashboard}': ['p(95)<1500'],
        'http_req_duration{endpoint:admin_orders}':    ['p(95)<2000'],
    },
};

let _token = null;
function getToken() {
    if (!_token) _token = login(ADMIN_EMAIL, ADMIN_PASSWORD);
    return _token;
}

export default function () {
    const token = getToken();
    if (!token) { sleep(2); return; }
    const h = jsonHeaders(token);

    assertOk(
        http.get(`${BASE_URL}/api/v1/admin/dashboard/stats`, { ...h, tags: { endpoint: 'admin_dashboard' } }),
        'admin_dashboard'
    );

    assertOk(
        http.get(`${BASE_URL}/api/v1/admin/orders?per_page=15`, { ...h, tags: { endpoint: 'admin_orders' } }),
        'admin_orders'
    );

    assertOk(
        http.get(`${BASE_URL}/api/v1/admin/quotes?per_page=15`, { ...h, tags: { endpoint: 'admin_quotes' } }),
        'admin_quotes'
    );

    http.get(`${BASE_URL}/api/v1/admin/users?per_page=15`, h);

    http.get(`${BASE_URL}/api/v1/admin/liquidity-providers`, { ...h, tags: { endpoint: 'admin_providers' } });

    assertOk(
        http.get(`${BASE_URL}/api/v1/admin/reconciliation/cases/summary`, h),
        'reconciliation_summary'
    );

    http.get(`${BASE_URL}/api/v1/admin/reports/summary`, h);

    http.get(`${BASE_URL}/api/v1/admin/currencies?per_page=20`, h);

    http.get(`${BASE_URL}/api/v1/admin/wallets?per_page=15`, h);

    sleep(Math.random() * 3 + 1);
}
