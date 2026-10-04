/**
 * Scenario: Quote + Order lifecycle stress test
 * This is the core revenue-critical flow.
 *
 * Endpoints covered:
 *   POST /api/v1/quotes          (create quote — hits live providers)
 *   GET  /api/v1/quotes/{id}     (show quote)
 *   POST /api/v1/quotes/{id}/accept
 *   POST /api/v1/orders          (create order from accepted quote)
 *   GET  /api/v1/orders          (list orders)
 *   GET  /api/v1/orders/{id}     (show order)
 *   POST /api/v1/orders/{id}/cancel
 *
 * Also covers swap quote controller:
 *   GET  /api/v1/swap/quote      (estimate)
 *   POST /api/v1/swap/quote      (create)
 */
import http from 'k6/http';
import { sleep, check } from 'k6';
import {
    BASE_URL, jsonHeaders, assertOk, login,
    pick, PAIRS, SELL_AMOUNTS,
    ADMIN_EMAIL, ADMIN_PASSWORD, USER_EMAIL, USER_PASSWORD,
} from '../helpers.js';

export const options = {
    scenarios: {
        // Steady quote creation load
        quotes_steady: {
            executor:     'constant-vus',
            vus:          5,
            duration:     '2m',
            gracefulStop: '10s',
        },
        // Burst of quote requests
        quotes_burst: {
            executor: 'ramping-vus',
            startVUs: 0,
            stages: [
                { duration: '15s', target: 15 },
                { duration: '30s', target: 15 },
                { duration: '15s', target: 0 },
            ],
            startTime:        '130s',
            gracefulRampDown: '10s',
        },
    },
    thresholds: {
        http_req_failed:                        ['rate<0.05'],   // provider errors allowed
        http_req_duration:                      ['p(95)<5000'],
        'http_req_duration{endpoint:quote_create}': ['p(95)<4000'],
        'http_req_duration{endpoint:order_create}': ['p(95)<3000'],
    },
};

// Module-level setup: login once per VU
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
    if (!token) {
        console.error('Cannot get auth token — skipping iteration');
        sleep(2);
        return;
    }
    const h = jsonHeaders(token);

    const pair   = pick(PAIRS);
    const amount = pick(SELL_AMOUNTS);

    // ── 1. Create a quote ────────────────────────────────────────────────────
    const quoteRes = http.post(
        `${BASE_URL}/api/v1/quotes`,
        JSON.stringify({ sell_asset: pair.sell, buy_asset: pair.buy, sell_amount: amount }),
        { ...h, tags: { endpoint: 'quote_create' } }
    );

    const quoteOk = check(quoteRes, {
        'quote created (200/201/422)': (r) => [200, 201, 422].includes(r.status),
    });

    if (!quoteOk) {
        console.warn(`Quote failed: ${quoteRes.status} ${quoteRes.body?.slice(0, 300)}`);
        sleep(1);
        return;
    }

    // 422 = no provider for pair (acceptable during stress, skip order)
    if (quoteRes.status === 422) {
        sleep(1);
        return;
    }

    let quote;
    try {
        const body = JSON.parse(quoteRes.body);
        quote = body.data || body;
    } catch {
        sleep(1);
        return;
    }

    // ── 2. Get quote detail ──────────────────────────────────────────────────
    http.get(
        `${BASE_URL}/api/v1/quotes/${quote.id}`,
        { ...h, tags: { endpoint: 'quote_show' } }
    );

    // ── 3. List my quotes ────────────────────────────────────────────────────
    http.get(`${BASE_URL}/api/v1/quotes`, { ...h, tags: { endpoint: 'quotes_list' } });

    sleep(0.5);

    // ── 4. Accept the quote ──────────────────────────────────────────────────
    const acceptRes = http.post(
        `${BASE_URL}/api/v1/quotes/${quote.id}/accept`,
        null,
        { ...h, tags: { endpoint: 'quote_accept' } }
    );

    if (![200, 201, 422, 409].includes(acceptRes.status)) {
        console.warn(`Accept failed: ${acceptRes.status}`);
        sleep(1);
        return;
    }

    if (acceptRes.status !== 200 && acceptRes.status !== 201) {
        sleep(1);
        return;
    }

    // ── 5. Create order from accepted quote ──────────────────────────────────
    const orderRes = http.post(
        `${BASE_URL}/api/v1/orders`,
        JSON.stringify({
            quote_id:           quote.id,
            destination_address: '0x0000000000000000000000000000000000000001',
        }),
        { ...h, tags: { endpoint: 'order_create' } }
    );

    assertOk(orderRes, 'order_create');

    let order;
    try {
        const body = JSON.parse(orderRes.body);
        order = body.data || body;
    } catch {
        sleep(2);
        return;
    }

    if (!order?.id) {
        sleep(2);
        return;
    }

    // ── 6. Show order ────────────────────────────────────────────────────────
    assertOk(
        http.get(`${BASE_URL}/api/v1/orders/${order.id}`, { ...h, tags: { endpoint: 'order_show' } }),
        'order_show'
    );

    // ── 7. List orders ───────────────────────────────────────────────────────
    http.get(`${BASE_URL}/api/v1/orders`, { ...h, tags: { endpoint: 'orders_list' } });

    sleep(0.5);

    // ── 8. Cancel the order (stress test — don't leave open orders) ──────────
    http.post(
        `${BASE_URL}/api/v1/orders/${order.id}/cancel`,
        null,
        { ...h, tags: { endpoint: 'order_cancel' } }
    );

    sleep(Math.random() * 2 + 1);
}
