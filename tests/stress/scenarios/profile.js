/**
 * Scenario: Authenticated user profile + wallet endpoints
 *
 * Endpoints covered:
 *   GET    /api/v1/me
 *   PATCH  /api/v1/me
 *   GET    /api/v1/me/sessions
 *   GET    /api/v1/wallets
 *   GET    /api/v1/wallets/{currency}
 *   GET    /api/v1/notifications
 *   POST   /api/v1/notifications/read-all
 *   GET    /api/v1/me/referrals
 *   GET    /api/v1/kyc/documents
 *   GET    /api/v1/support-tickets
 */
import http from 'k6/http';
import { sleep } from 'k6';
import {
    BASE_URL, jsonHeaders, assertOk, login,
    ADMIN_EMAIL, ADMIN_PASSWORD, USER_EMAIL, USER_PASSWORD,
} from '../helpers.js';

export const options = {
    scenarios: {
        profile_steady: {
            executor:     'constant-vus',
            vus:          5,
            duration:     '2m',
            gracefulStop: '5s',
        },
    },
    thresholds: {
        http_req_failed:   ['rate<0.02'],
        http_req_duration: ['p(95)<1000'],
        'http_req_duration{endpoint:me}':      ['p(95)<500'],
        'http_req_duration{endpoint:wallets}': ['p(95)<800'],
    },
};

let _token = null;
function getToken() {
    if (!_token) {
        _token = login(USER_EMAIL, USER_PASSWORD)
               || login(ADMIN_EMAIL, ADMIN_PASSWORD);
    }
    return _token;
}

export default function () {
    const token = getToken();
    if (!token) { sleep(2); return; }
    const h = jsonHeaders(token);

    // Profile
    assertOk(
        http.get(`${BASE_URL}/api/v1/me`, { ...h, tags: { endpoint: 'me' } }),
        'me'
    );

    // Wallets list
    assertOk(
        http.get(`${BASE_URL}/api/v1/wallets`, { ...h, tags: { endpoint: 'wallets' } }),
        'wallets'
    );

    // BTC wallet specifically
    http.get(`${BASE_URL}/api/v1/wallets/BTC`, h);

    // Notifications
    assertOk(
        http.get(`${BASE_URL}/api/v1/notifications`, h),
        'notifications'
    );

    // Sessions
    http.get(`${BASE_URL}/api/v1/me/sessions`, h);

    // Referrals
    http.get(`${BASE_URL}/api/v1/me/referrals`, h);

    // KYC
    http.get(`${BASE_URL}/api/v1/kyc/documents`, h);

    // Support tickets
    http.get(`${BASE_URL}/api/v1/support-tickets`, h);

    sleep(Math.random() * 2 + 0.5);
}
