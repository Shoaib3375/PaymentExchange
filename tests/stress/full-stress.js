/**
 * PaymentExchange — Full API Stress Test
 * =======================================
 * Runs all scenario groups in parallel:
 *   - Public endpoints (high concurrency, cached reads)
 *   - Auth flow (register / login / logout)
 *   - Quote + Order lifecycle (core revenue path, hits live providers)
 *   - User profile + wallets
 *   - Admin panel reads
 *   - Guest exchange
 *
 * Run with:
 *   docker run --rm -i --add-host host.docker.internal:host-gateway \
 *     -v ${PWD}/tests/stress:/scripts grafana/k6:latest \
 *     run /scripts/full-stress.js \
 *     -e BASE_URL=http://host.docker.internal:8000 \
 *     -e ADMIN_EMAIL=admin@example.com \
 *     -e ADMIN_PASSWORD=password \
 *     -e USER_EMAIL=test@example.com \
 *     -e USER_PASSWORD=password \
 *     --out influxdb=http://host.docker.internal:8086/k6
 *
 * Output: console summary + optional InfluxDB → Grafana k6 dashboard.
 */
import { sleep } from 'k6';
import http from 'k6/http';
import { check, group } from 'k6';
import {
    BASE_URL, jsonHeaders, assertOk, login, pick,
    PAIRS, SELL_AMOUNTS,
    ADMIN_EMAIL, ADMIN_PASSWORD, USER_EMAIL, USER_PASSWORD,
} from './helpers.js';

// ── Global thresholds ────────────────────────────────────────────────────────
export const options = {
    scenarios: {

        // ── 1. Public endpoints — heavy read traffic ──────────────────────
        public_endpoints: {
            executor:         'ramping-vus',
            startVUs:         0,
            stages: [
                { duration: '30s', target: 20 },
                { duration: '1m',  target: 30 },
                { duration: '30s', target: 10 },
                { duration: '20s', target: 0  },
            ],
            gracefulRampDown: '5s',
            exec:             'publicScenario',
        },

        // ── 2. Auth flow ──────────────────────────────────────────────────
        auth_flow: {
            executor:     'ramping-vus',
            startVUs:     0,
            stages: [
                { duration: '20s', target: 5  },
                { duration: '1m',  target: 8  },
                { duration: '20s', target: 0  },
            ],
            gracefulRampDown: '5s',
            exec:             'authScenario',
        },

        // ── 3. Quote + Order lifecycle — the core path ────────────────────
        quote_order_flow: {
            executor:     'ramping-vus',
            startVUs:     0,
            stages: [
                { duration: '30s', target: 3  },
                { duration: '1m',  target: 5  },
                { duration: '30s', target: 0  },
            ],
            gracefulRampDown: '10s',
            exec:             'quoteOrderScenario',
        },

        // ── 4. Profile & wallet reads ──────────────────────────────────────
        profile_wallets: {
            executor:     'constant-vus',
            vus:          5,
            duration:     '2m',
            gracefulStop: '5s',
            exec:         'profileScenario',
        },

        // ── 5. Admin dashboard reads ───────────────────────────────────────
        admin_reads: {
            executor:     'constant-vus',
            vus:          2,
            duration:     '2m',
            gracefulStop: '5s',
            exec:         'adminScenario',
        },

        // ── 6. Guest exchange ──────────────────────────────────────────────
        guest_exchange: {
            executor:     'constant-vus',
            vus:          4,
            duration:     '2m',
            gracefulStop: '5s',
            exec:         'guestScenario',
        },
    },

    thresholds: {
        // Overall
        http_req_failed:   ['rate<0.05'],
        http_req_duration: ['p(95)<10000', 'p(99)<20000'],

        // Per-endpoint SLOs (local Docker — adjust tighter for production)
        'http_req_duration{endpoint:health}':         ['p(95)<5000'],
        'http_req_duration{endpoint:estimate}':       ['p(95)<8000'],
        'http_req_duration{endpoint:quote_create}':   ['p(95)<8000'],
        'http_req_duration{endpoint:order_create}':   ['p(95)<6000'],
        'http_req_duration{endpoint:login}':          ['p(95)<3000'],
        'http_req_duration{endpoint:me}':             ['p(95)<3000'],
        'http_req_duration{endpoint:wallets}':        ['p(95)<3000'],
        'http_req_duration{endpoint:admin_dashboard}':['p(95)<5000'],
    },
};

// ── Token cache keyed by VU ───────────────────────────────────────────────────
const tokenCache = {};
function cachedToken(email, password) {
    const key = `${__VU}_${email}`;
    if (!tokenCache[key]) tokenCache[key] = login(email, password);
    return tokenCache[key];
}

// ═════════════════════════════════════════════════════════════════════════════
// 1. PUBLIC
// ═════════════════════════════════════════════════════════════════════════════
export function publicScenario() {
    const h    = jsonHeaders();
    const pair = pick(PAIRS);

    assertOk(http.get(`${BASE_URL}/api/v1/health`, { ...h, tags: { endpoint: 'health' } }), 'health');
    http.get(`${BASE_URL}/api/v1/status`, h);
    assertOk(http.get(`${BASE_URL}/api/v1/currencies`, h), 'currencies');
    http.get(`${BASE_URL}/api/v1/exchange-pairs`, h);
    http.get(`${BASE_URL}/api/v1/exchange-pairs/popular`, h);
    http.get(`${BASE_URL}/api/v1/networks`, h);
    http.get(`${BASE_URL}/api/v1/public-settings`, h);
    http.get(`${BASE_URL}/api/v1/fee-tiers`, h);

    // Estimate — hits provider APIs, higher latency expected
    http.get(
        `${BASE_URL}/api/v1/exchange/estimate?sell_asset=${pair.sell}&buy_asset=${pair.buy}&sell_amount=${pick(SELL_AMOUNTS)}`,
        { ...h, tags: { endpoint: 'estimate' } }
    );

    sleep(Math.random() + 0.5);
}

// ═════════════════════════════════════════════════════════════════════════════
// 2. AUTH
// ═════════════════════════════════════════════════════════════════════════════
export function authScenario() {
    const h     = jsonHeaders();
    const email = `stress_${__VU}_${Date.now()}@test.invalid`;
    const pass  = 'StressTest123!';

    // Register
    const reg = http.post(`${BASE_URL}/api/v1/auth/register`,
        JSON.stringify({ name: 'Stress User', email, password: pass, password_confirmation: pass }),
        { ...h, tags: { endpoint: 'register' } }
    );
    check(reg, { 'register 201': (r) => r.status === 201 || r.status === 200 });

    sleep(0.3);

    // Login
    const loginRes = http.post(`${BASE_URL}/api/v1/auth/login`,
        JSON.stringify({ email, password: pass }),
        { ...h, tags: { endpoint: 'login' } }
    );
    const tok = loginRes.status === 200
        ? (JSON.parse(loginRes.body)?.data?.token || JSON.parse(loginRes.body)?.token)
        : null;

    sleep(0.2);

    // Logout
    if (tok) {
        http.post(`${BASE_URL}/api/v1/auth/logout`, null, { ...jsonHeaders(tok), tags: { endpoint: 'logout' } });
    }

    sleep(Math.random() + 0.5);
}

// ═════════════════════════════════════════════════════════════════════════════
// 3. QUOTE + ORDER
// ═════════════════════════════════════════════════════════════════════════════
export function quoteOrderScenario() {
    const token = cachedToken(USER_EMAIL, USER_PASSWORD) || cachedToken(ADMIN_EMAIL, ADMIN_PASSWORD);
    if (!token) { sleep(2); return; }
    const h    = jsonHeaders(token);
    const pair = pick(PAIRS);

    const quoteRes = http.post(
        `${BASE_URL}/api/v1/quotes`,
        JSON.stringify({ sell_asset: pair.sell, buy_asset: pair.buy, sell_amount: pick(SELL_AMOUNTS) }),
        { ...h, tags: { endpoint: 'quote_create' } }
    );

    if (![200, 201].includes(quoteRes.status)) { sleep(2); return; }

    let quote;
    try { quote = JSON.parse(quoteRes.body)?.data || JSON.parse(quoteRes.body); } catch { sleep(2); return; }
    if (!quote?.id) { sleep(2); return; }

    http.get(`${BASE_URL}/api/v1/quotes/${quote.id}`, { ...h, tags: { endpoint: 'quote_show' } });
    http.get(`${BASE_URL}/api/v1/quotes`, { ...h, tags: { endpoint: 'quotes_list' } });

    sleep(0.5);

    const acceptRes = http.post(`${BASE_URL}/api/v1/quotes/${quote.id}/accept`, null, h);
    if (![200, 201].includes(acceptRes.status)) { sleep(1); return; }

    const orderRes = http.post(
        `${BASE_URL}/api/v1/orders`,
        JSON.stringify({ quote_id: quote.id, destination_address: '0x0000000000000000000000000000000000000001' }),
        { ...h, tags: { endpoint: 'order_create' } }
    );

    let order;
    try { order = JSON.parse(orderRes.body)?.data || JSON.parse(orderRes.body); } catch {}

    if (order?.id) {
        http.get(`${BASE_URL}/api/v1/orders/${order.id}`, { ...h, tags: { endpoint: 'order_show' } });
        http.get(`${BASE_URL}/api/v1/orders`, h);
        sleep(0.5);
        http.post(`${BASE_URL}/api/v1/orders/${order.id}/cancel`, null, h);
    }

    sleep(Math.random() * 2 + 1);
}

// ═════════════════════════════════════════════════════════════════════════════
// 4. PROFILE + WALLETS
// ═════════════════════════════════════════════════════════════════════════════
export function profileScenario() {
    const token = cachedToken(USER_EMAIL, USER_PASSWORD) || cachedToken(ADMIN_EMAIL, ADMIN_PASSWORD);
    if (!token) { sleep(2); return; }
    const h = jsonHeaders(token);

    assertOk(http.get(`${BASE_URL}/api/v1/me`, { ...h, tags: { endpoint: 'me' } }), 'me');
    assertOk(http.get(`${BASE_URL}/api/v1/wallets`, { ...h, tags: { endpoint: 'wallets' } }), 'wallets');
    http.get(`${BASE_URL}/api/v1/notifications`, h);
    http.get(`${BASE_URL}/api/v1/me/sessions`, h);
    http.get(`${BASE_URL}/api/v1/me/referrals`, h);
    http.get(`${BASE_URL}/api/v1/support-tickets`, h);

    sleep(Math.random() * 2 + 0.5);
}

// ═════════════════════════════════════════════════════════════════════════════
// 5. ADMIN
// ═════════════════════════════════════════════════════════════════════════════
export function adminScenario() {
    const token = cachedToken(ADMIN_EMAIL, ADMIN_PASSWORD);
    if (!token) { sleep(2); return; }
    const h = jsonHeaders(token);

    assertOk(http.get(`${BASE_URL}/api/v1/admin/dashboard/stats`, { ...h, tags: { endpoint: 'admin_dashboard' } }), 'admin_dashboard');
    http.get(`${BASE_URL}/api/v1/admin/orders?per_page=15`, h);
    http.get(`${BASE_URL}/api/v1/admin/quotes?per_page=15`, h);
    http.get(`${BASE_URL}/api/v1/admin/users?per_page=15`, h);
    http.get(`${BASE_URL}/api/v1/admin/liquidity-providers`, h);
    http.get(`${BASE_URL}/api/v1/admin/reconciliation/cases/summary`, h);
    http.get(`${BASE_URL}/api/v1/admin/reports/summary`, h);

    sleep(Math.random() * 3 + 1);
}

// ═════════════════════════════════════════════════════════════════════════════
// 6. GUEST EXCHANGE
// LEGACY: this scenario targets the deprecated POST guest/exchange flow
// (docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md). Canonical guest API:
// POST /api/v1/quotes + POST /api/v1/guest/orders. Rewrite before the legacy route is removed.
// ═════════════════════════════════════════════════════════════════════════════
export function guestScenario() {
    const h    = jsonHeaders();
    const pair = pick(PAIRS);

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

    check(res, { 'guest exchange 200/422': (r) => [200, 201, 422].includes(r.status) });

    if ([200, 201].includes(res.status)) {
        let ref;
        try { ref = JSON.parse(res.body)?.data?.reference || JSON.parse(res.body)?.reference; } catch {}
        if (ref) {
            sleep(0.5);
            http.get(`${BASE_URL}/api/v1/guest/exchange/${ref}`, { ...h, tags: { endpoint: 'guest_show' } });
        }
    }

    sleep(Math.random() * 2 + 1);
}
