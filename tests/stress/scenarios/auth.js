/**
 * Scenario: Auth endpoints stress test
 *
 * Endpoints covered:
 *   POST /api/v1/auth/register
 *   POST /api/v1/auth/login
 *   POST /api/v1/auth/logout
 *   POST /api/v1/auth/forgot-password
 *
 * Uses unique emails per VU to avoid unique-constraint collisions on register.
 */
import http from 'k6/http';
import { sleep } from 'k6';
import { BASE_URL, jsonHeaders, assertOk } from '../helpers.js';

export const options = {
    scenarios: {
        auth_load: {
            executor:     'ramping-vus',
            startVUs:     0,
            stages: [
                { duration: '20s', target: 10 },
                { duration: '40s', target: 10 },
                { duration: '10s', target: 0 },
            ],
            gracefulRampDown: '5s',
        },
    },
    thresholds: {
        http_req_failed:   ['rate<0.02'],
        http_req_duration: ['p(95)<1500'],
        'http_req_duration{endpoint:login}':    ['p(95)<1000'],
        'http_req_duration{endpoint:register}': ['p(95)<2000'],
    },
};

// Unique email per VU iteration to avoid collisions on register
function uniqueEmail() {
    return `stress_${__VU}_${Date.now()}@test.invalid`;
}

export default function () {
    const h = jsonHeaders();
    const email    = uniqueEmail();
    const password = 'StressTest123!';

    // Register a new user
    const regRes = http.post(
        `${BASE_URL}/api/v1/auth/register`,
        JSON.stringify({
            name:                  'Stress Tester',
            email,
            password,
            password_confirmation: password,
        }),
        { ...h, tags: { endpoint: 'register' } }
    );
    assertOk(regRes, 'register');

    sleep(0.3);

    // Login with the new account
    const loginRes = http.post(
        `${BASE_URL}/api/v1/auth/login`,
        JSON.stringify({ email, password }),
        { ...h, tags: { endpoint: 'login' } }
    );
    assertOk(loginRes, 'login');

    let token = null;
    if (loginRes.status === 200) {
        const body = JSON.parse(loginRes.body);
        token = body.data?.token || body.token;
    }

    sleep(0.2);

    // Forgot password (just fires the email job — no real validation here)
    http.post(
        `${BASE_URL}/api/v1/auth/forgot-password`,
        JSON.stringify({ email }),
        { ...h, tags: { endpoint: 'forgot-password' } }
    );

    sleep(0.3);

    // Logout
    if (token) {
        http.post(
            `${BASE_URL}/api/v1/auth/logout`,
            null,
            { ...jsonHeaders(token), tags: { endpoint: 'logout' } }
        );
    }

    sleep(Math.random() * 1 + 0.5);
}
