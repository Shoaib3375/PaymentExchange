/**
 * Shared helpers for PaymentExchange k6 stress tests.
 */
import http from 'k6/http';
import { check, fail } from 'k6';

export const BASE_URL = __ENV.BASE_URL || 'http://host.docker.internal:8000';
export const ADMIN_EMAIL    = __ENV.ADMIN_EMAIL    || 'admin@example.com';
export const ADMIN_PASSWORD = __ENV.ADMIN_PASSWORD || 'password';
export const USER_EMAIL     = __ENV.USER_EMAIL     || 'test@example.com';
export const USER_PASSWORD  = __ENV.USER_PASSWORD  || 'password';

// ── Default request params ──────────────────────────────────────────────────
export function jsonHeaders(token = null) {
    const headers = {
        'Content-Type': 'application/json',
        'Accept':       'application/json',
    };
    if (token) headers['Authorization'] = `Bearer ${token}`;
    return { headers };
}

// ── Login and return bearer token ──────────────────────────────────────────
export function login(email, password) {
    const res = http.post(
        `${BASE_URL}/api/v1/auth/login`,
        JSON.stringify({ email, password }),
        jsonHeaders()
    );
    if (res.status !== 200) {
        console.error(`Login failed for ${email}: ${res.status} ${res.body}`);
        return null;
    }
    const body = JSON.parse(res.body);
    return body.data?.token || body.token || null;
}

// ── Assertion helper — logs failures without crashing the VU ──────────────
export function assertOk(res, tag) {
    const ok = check(res, {
        [`${tag} status 2xx`]: (r) => r.status >= 200 && r.status < 300,
        [`${tag} has body`]:   (r) => r.body && r.body.length > 0,
    });
    if (!ok) {
        console.warn(`[${tag}] ${res.status}: ${res.body?.slice(0, 200)}`);
    }
    return ok;
}

// ── Pick a random element ──────────────────────────────────────────────────
export function pick(arr) {
    return arr[Math.floor(Math.random() * arr.length)];
}

// ── Common currency pairs for quoting ─────────────────────────────────────
export const PAIRS = [
    { sell: 'BTC', buy: 'ETH' },
    { sell: 'ETH', buy: 'BTC' },
    { sell: 'BTC', buy: 'USDT' },
    { sell: 'ETH', buy: 'USDT' },
];

export const SELL_AMOUNTS = ['0.001', '0.005', '0.01', '0.05', '0.1'];
