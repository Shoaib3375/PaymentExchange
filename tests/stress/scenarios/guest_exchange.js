/**
 * Scenario: Guest exchange flow (unauthenticated)
 * Tests the no-login exchange path.
 *
 * LEGACY: targets the deprecated POST guest/exchange flow (see
 * docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md). The canonical guest API is
 * POST /api/v1/quotes + POST /api/v1/guest/orders. This script is kept as legacy
 * characterization until the legacy routes are removed (it needs a rewrite against
 * guest/orders for any further load testing).
 *
 * Endpoints covered:
 *   POST /api/v1/guest/exchange
 *   GET  /api/v1/guest/exchange/{reference}
 *   POST /api/v1/guest/exchange/{reference}/proof
 */
import http from 'k6/http';
import { sleep, check } from 'k6';
import { BASE_URL, jsonHeaders, pick, PAIRS, SELL_AMOUNTS } from '../helpers.js';

export const options = {
    scenarios: {
        guest_steady: {
            executor:     'constant-vus',
            vus:          8,
            duration:     '2m',
            gracefulStop: '5s',
        },
    },
    thresholds: {
        http_req_failed:   ['rate<0.05'],
        http_req_duration: ['p(95)<5000'],
    },
};

export default function () {
    const h    = jsonHeaders();
    const pair = pick(PAIRS);

    // Create guest exchange
    const res = http.post(
        `${BASE_URL}/api/v1/guest/exchange`,
        JSON.stringify({
            sell_asset:          pair.sell,
            buy_asset:           pair.buy,
            sell_amount:         pick(SELL_AMOUNTS),
            destination_address: '0x0000000000000000000000000000000000000001',
            email:               `guest_${__VU}_${Date.now()}@test.invalid`,
        }),
        { ...h, tags: { endpoint: 'guest_create' } }
    );

    check(res, {
        'guest exchange 200/201/422': (r) => [200, 201, 422].includes(r.status),
    });

    if (res.status !== 200 && res.status !== 201) {
        sleep(1);
        return;
    }

    let ref;
    try {
        const body = JSON.parse(res.body);
        ref = body.data?.reference || body.reference;
    } catch {
        sleep(1);
        return;
    }

    if (!ref) { sleep(1); return; }

    sleep(0.5);

    // Poll guest exchange status
    http.get(
        `${BASE_URL}/api/v1/guest/exchange/${ref}`,
        { ...h, tags: { endpoint: 'guest_show' } }
    );

    sleep(Math.random() * 2 + 1);
}
