/**
 * Scenario: Public / unauthenticated endpoints
 * These should handle very high load — no DB writes, mostly cached.
 *
 * Endpoints covered:
 *   GET /api/v1/health
 *   GET /api/v1/status
 *   GET /api/v1/public-settings
 *   GET /api/v1/currencies
 *   GET /api/v1/networks
 *   GET /api/v1/exchange-pairs
 *   GET /api/v1/exchange-pairs/popular
 *   GET /api/v1/exchange/estimate
 *   GET /api/v1/exchange/min-amount
 *   GET /api/v1/fee-tiers
 */
import http from 'k6/http';
import { sleep } from 'k6';
import { BASE_URL, jsonHeaders, assertOk, pick, PAIRS, SELL_AMOUNTS } from '../helpers.js';

export const options = {
    scenarios: {
        public_steady: {
            executor:           'constant-vus',
            vus:                20,
            duration:           '1m',
            gracefulStop:       '5s',
        },
        public_spike: {
            executor:           'ramping-vus',
            startVUs:           0,
            stages: [
                { duration: '20s', target: 50 },
                { duration: '20s', target: 50 },
                { duration: '10s', target: 0 },
            ],
            startTime:          '65s',
            gracefulRampDown:   '5s',
        },
    },
    thresholds: {
        http_req_failed:          ['rate<0.01'],           // <1% errors
        http_req_duration:        ['p(95)<10000'],         // overall p95 (local Docker is slow)
        'http_req_duration{endpoint:health}':   ['p(95)<5000'],
        'http_req_duration{endpoint:estimate}': ['p(95)<8000'],
    },
};

export default function () {
    const h = jsonHeaders();
    const pair = pick(PAIRS);

    // Health check
    assertOk(
        http.get(`${BASE_URL}/api/v1/health`, { ...h, tags: { endpoint: 'health' } }),
        'health'
    );

    // Status ping
    http.get(`${BASE_URL}/api/v1/status`, h);

    // Public settings
    assertOk(
        http.get(`${BASE_URL}/api/v1/public-settings`, h),
        'public-settings'
    );

    // Currencies list
    assertOk(
        http.get(`${BASE_URL}/api/v1/currencies`, h),
        'currencies'
    );

    // Networks list
    http.get(`${BASE_URL}/api/v1/networks`, h);

    // Exchange pairs
    assertOk(
        http.get(`${BASE_URL}/api/v1/exchange-pairs`, h),
        'exchange-pairs'
    );

    // Popular pairs
    http.get(`${BASE_URL}/api/v1/exchange-pairs/popular`, h);

    // Fee tiers
    http.get(`${BASE_URL}/api/v1/fee-tiers`, h);

    // Live estimate (hits providers — allow higher latency)
    const amount = pick(SELL_AMOUNTS);
    assertOk(
        http.get(
            `${BASE_URL}/api/v1/exchange/estimate?sell_asset=${pair.sell}&buy_asset=${pair.buy}&sell_amount=${amount}`,
            { ...h, tags: { endpoint: 'estimate' } }
        ),
        'estimate'
    );

    // Min amount
    http.get(
        `${BASE_URL}/api/v1/exchange/min-amount?sell_asset=${pair.sell}&buy_asset=${pair.buy}`,
        h
    );

    sleep(Math.random() * 2 + 0.5);
}
