# Observability & Monitoring Implementation Tracker

> PaymentExchange — Laravel 13 + Next.js 14  
> Last updated: October 2026  
> PHP syntax: ✅ 12/12 clean · TypeScript: ✅ 0 errors

---

## Progress Summary

| Phase | Description | Status |
|---|---|---|
| P1 | Next.js crash protection (error boundaries) | ✅ Done |
| P2 | Sentry — Laravel + Next.js | ✅ Done |
| P3 | Request ID middleware | ✅ Done |
| P4 | JSON structured logging | ✅ Done |
| P5 | OperatorAlert + Slack + circuit breaker alert | ✅ Done |
| P6 | Deep health endpoint (`/api/v1/health`) | ✅ Done |
| P7 | DetectStuckSwaps job + healthchecks.io ping | ✅ Done |
| P8 | Laravel Horizon | ✅ Done |
| P9 | Admin `/operations` page | ✅ Done |
| DB | PostgreSQL read replicas | ✅ Done |
| P10 | Grafana + Prometheus + Loki + per-replica tracking | ✅ Done |

---

## Phase 1 — Next.js Crash Protection ✅

**Files:**
- `frontend/app/error.tsx` — segment-level error boundary. "Something went wrong" UI with Try again + Go to dashboard. Captures to Sentry via dynamic import (no hard dep — works without Sentry).
- `frontend/app/global-error.tsx` — root-level boundary. Fires when the root layout crashes. Includes `<html>/<body>`. Gold "Reload application" button.

**What it does:**
- Stops white-screen crashes for all app routes
- Shows `error.digest` reference code for support tickets
- Auto-forwards to Sentry once P2 DSN is configured

---

## Phase 2 — Sentry ✅

**Packages installed:**
- Backend: `sentry/sentry-laravel` (^4.28)
- Frontend: `@sentry/nextjs` (pinned version)

**Files created/modified:**
- `config/sentry.php` — published + customised:
  - SSE stream, `/health`, `/status` excluded from performance tracing (long-lived connections skew data)
  - `before_send` hook scrubs `password`, `api_key`, `private_key`, `seed`, `token`, `destination_address`, `deposit_address`, `authorization` from request bodies
  - `send_default_pii = false`
- `frontend/sentry.client.config.ts` — browser Sentry: 10% traces, Replay (1% sessions / 100% on error), all inputs/text masked for GDPR, `beforeSend` scrubs financial keys
- `frontend/sentry.server.config.ts` — server-side Sentry
- `frontend/sentry.edge.config.ts` — edge runtime Sentry
- `frontend/next.config.mjs` — wrapped with `withSentryConfig` (source maps hidden, logger disabled)

**Environment variables needed (set in production `.env`):**
```env
# Backend
SENTRY_LARAVEL_DSN=https://...@sentry.io/...
SENTRY_ENVIRONMENT=production
SENTRY_TRACES_SAMPLE_RATE=0.10
SENTRY_PROFILES_SAMPLE_RATE=0.05
SENTRY_RELEASE=                    # set by CI/CD

# Frontend
NEXT_PUBLIC_SENTRY_DSN=https://...@sentry.io/...
NEXT_PUBLIC_APP_ENV=production
NEXT_PUBLIC_APP_VERSION=           # set by CI/CD
```

> ⚠️ `SENTRY_AUTH_TOKEN` (source map upload) must stay in **CI secrets only** — never in `.env` or `.env.example`.

**Security rules enforced:**
- Never send: wallet addresses, API keys, private keys, seeds, bearer tokens, raw provider payloads
- Use internal IDs (`order_id`, `user_id`) for Sentry context — never dump full objects

---

## Phase 3 — Request ID Middleware ✅

**File:** `app/Http/Middleware/RequestId.php`

**Registered in:** `bootstrap/app.php` — prepended to `api` middleware group

**What it does:**
- Accepts `X-Request-ID` from client if it is a valid UUID v4 (prevents log injection via crafted headers)
- Generates `req_{ulid}` if no valid header supplied
- Injects into `Log::withContext(['request_id' => ...])` — appears on every log line for this request
- Tags Sentry scope with `request_id` when SDK is installed
- Returns `X-Request-ID` in the response header so the frontend can correlate

**Correlation IDs in use:**
```
request_id     req_01ABC...     every HTTP request
order_id       UUID             swap order
provider_txid  CHG-982173       provider transaction
```

---

## Phase 4 — JSON Structured Logging ✅

**Files modified:**
- `config/logging.php` — `stderr` channel replaced with `JsonFormatter`:
  ```php
  'formatter' => \Monolog\Formatter\JsonFormatter::class,
  ```
- `app/Http/Middleware/LogContext.php` — new middleware, appended to `api` group

**LogContext injects on every request:**
```json
{
  "service":     "exchange-api",
  "environment": "production",
  "release":     "2026.10.03.1",
  "user_id":     42,
  "request_id":  "req_01ABC..."
}
```

**Production log destination:**
```env
LOG_STACK=stderr,slack
LOG_LEVEL=info
```

Pipe `stderr` to your log aggregator (Loki, CloudWatch, Papertrail, etc.) — the JSON format makes every field queryable.

**Example log line:**
```json
{
  "timestamp": "2026-10-03T12:34:56Z",
  "level": "critical",
  "message": "provider.circuit_opened",
  "context": {
    "provider": "changelly",
    "failure_count": 5,
    "request_id": "req_01ABC",
    "service": "exchange-api",
    "environment": "production"
  }
}
```

---

## Phase 5 — OperatorAlert + Slack + Circuit Breaker ✅

**Files created/modified:**

### `app/Services/OperatorAlert.php` (new)
Singleton service — single interface for all operator alerts:
- `critical(string $event, array $context)` — Log::critical + Slack + Sentry
- `warning(string $event, array $context)` — Log::warning + Slack
- `info(string $event, array $context)` — Log only (never Slack)
- `resolved(string $event, array $context)` — clears dedup lock + sends ✅ Slack message

**Deduplication:** uses `Cache::put('operator_alert_dedup:{fingerprint}', ...)` to suppress repeated alerts for the same event within `ALERT_DEDUP_TTL_SECONDS` (default 300s). Prevents Slack floods during sustained provider outages.

**Slack message format:** Block Kit with event name, context fields, environment footer.

### `app/Models/LiquidityProvider.php` (modified)
`recordFailure()` now fires on circuit trip:
```php
// Full threshold: open the circuit
if ($newCount >= $threshold) {
    // ... DB update ...
    Log::critical('provider.circuit_opened', [...]);
    app(OperatorAlert::class)->critical('provider.circuit_opened', [
        'provider'     => $this->identifier,
        'failure_count'=> $newCount,
        'fingerprint'  => "circuit_opened:{$this->identifier}",
    ]);
}
```

`recordSuccess()` fires recovery alert when recovering from a full circuit-open:
```php
app(OperatorAlert::class)->resolved('provider.circuit_recovered', [
    'provider'    => $this->identifier,
    'fingerprint' => "circuit_opened:{$this->identifier}",
]);
```

**Registered in:** `AppServiceProvider::register()` as singleton.

**Environment variables:**
```env
LOG_SLACK_WEBHOOK_URL=https://hooks.slack.com/services/...
ALERT_DEDUP_TTL_SECONDS=300
```

---

## Phase 6 — Deep Health Endpoint ✅

**File:** `app/Http/Controllers/Api/HealthController.php`

**Route:** `GET /api/v1/health` — outside maintenance middleware, no auth required

**Returns HTTP 200** when all critical checks pass, **HTTP 503** when database or Redis fail.

**Response:**
```json
{
  "status": "ok",
  "service": "exchange-api",
  "environment": "production",
  "release": "2026.10.03.1",
  "timestamp": "2026-10-03T12:34:56Z",
  "checks": {
    "database":  { "status": "ok",      "latency_ms": 3   },
    "redis":     { "status": "ok",      "latency_ms": 1   },
    "queue":     { "status": "ok",      "failed": 0, "backlog": 4 },
    "providers": {
      "changenow":  { "status": "ok"                              },
      "changelly":  { "status": "degraded", "failures": 2         },
      "simpleswap": { "status": "circuit_open", "open_until": "..." },
      "fixedfloat": { "status": "ok"                              }
    }
  }
}
```

**Checks:**
- `database` — `SELECT 1` with latency measurement
- `redis` — `Cache::store('redis')->put('_healthcheck', ...)` with latency
- `queue` — counts `failed_jobs` table rows (>50 = degraded)
- `providers` — reads circuit-breaker state from DB (no live provider API calls on health check)

**Liveness vs Readiness:**
```
GET /up              → liveness  (Laravel bootstrapped?)
GET /api/v1/health   → readiness (can process exchanges?)
GET /api/v1/status   → minimal   (bypass maintenance, JSON ping)
```

---

## Phase 7 — DetectStuckSwaps + Healthchecks.io ✅

**Files created/modified:**

### `app/Jobs/DetectStuckSwaps.php` (new)
- Checks 9 order statuses against configurable minute thresholds
- Fires `OperatorAlert::critical('swap.stuck', [...])` per stuck order
- Each order+status pair uses a dedup fingerprint (`swap_stuck:{uuid}:{status}`) — only alerts once per TTL window
- Scheduled every 5 minutes with `withoutOverlapping(2)`

**Thresholds (all configurable via `.env`):**

| Status | Default threshold |
|---|---|
| `awaiting_deposit` | 180 min (3h) |
| `deposit_detected` | 60 min |
| `deposit_confirmed` | 60 min |
| `provider_execution_pending` | 45 min |
| `provider_executed` | 45 min |
| `settlement_pending` | 60 min |
| `payout_pending` | 30 min |
| `reconciliation_required` | 120 min (2h) |
| `provider_hold` | 120 min (2h) |

### `routes/console.php` (modified)
`SyncProviderStatuses` now pings healthchecks.io dead-man's switch on success:
```php
Schedule::job(new SyncProviderStatuses)->everyMinute()->withoutOverlapping(5)->then(function () {
    $url = env('HEALTHCHECKS_SYNC_PROVIDER_URL');
    if ($url) rescue(fn() => Http::timeout(5)->get($url), report: false);
});
```

If the scheduler stops running (worker down, cron misconfigured), healthchecks.io will alert you after the configured grace period.

**Environment variables:**
```env
HEALTHCHECKS_SYNC_PROVIDER_URL=https://hc-ping.com/your-uuid-here

SWAP_ALERT_AWAITING_DEPOSIT_MINUTES=180
SWAP_ALERT_CONFIRMING_MINUTES=60
SWAP_ALERT_EXECUTING_MINUTES=45
SWAP_ALERT_PAYOUT_PENDING_MINUTES=30
SWAP_ALERT_SETTLEMENT_PENDING_MINUTES=60
SWAP_ALERT_RECONCILIATION_MINUTES=120
```

---


## Phase 8 — Laravel Horizon ✅

**Installed inside Docker** — `ext-pcntl` and `ext-posix` are Linux-only, so Horizon runs inside the Docker container (Alpine Linux), not on the Windows host.

**Files created/modified:**
- `Dockerfile` — `pcntl` + `posix` added to `docker-php-ext-install` in both builder and production stages
- `app/Providers/HorizonServiceProvider.php` — admin gate: only `is_admin` users can view `/horizon`
- `bootstrap/app.php` — `HorizonServiceProvider::class` registered
- `config/horizon.php` — 4 queue supervisors with priorities
- `.docker/supervisor/supervisord.conf` — `laravel-queue` replaced with `laravel-horizon` (`stopwaitsecs=3600`, `stopasgroup=true`)
- `scripts/docker-entrypoint.sh` — `php artisan horizon:publish` added after migrations

**Verified running inside container:**
- `php artisan horizon` master process running
- `php artisan horizon:supervisor` managing worker pool
- `php artisan horizon:work` x4 workers (default / critical / high / low queues)

**Dashboard:** `http://localhost:8000/horizon` — admin users only.

| Supervisor | Queue | Workers | Purpose |
|---|---|---|---|
| supervisor-critical | `critical` | 3 | Order state transitions, payouts |
| supervisor-high | `high` | 2 | Provider API calls, reconciliation alerts |
| supervisor-default | `default` | 2 | General jobs |
| supervisor-low | `low` | 1 | Sync jobs, email, notifications |

---

## Phase 9 — Admin Operations Page ✅

**File:** `frontend/app/(admin)/admin/operations/page.tsx`

**Nav link:** Added as second item in "Operations" section of admin sidebar (`/admin/operations`, heartbeat icon)

**Four panels — auto-refreshes every 30 seconds:**

| Panel | Data source | Shows |
|---|---|---|
| Infrastructure | `GET /api/v1/health` | DB latency, Redis latency, queue failed/backlog |
| Liquidity Providers | `GET /api/v1/health` | Circuit state, failure count, open-until per provider |
| Reconciliation | `GET /admin/reconciliation/cases/summary` | Open cases, critical/high severity, payout issues |
| Stuck Orders | `GET /admin/orders?status=provider_hold,...` | Last 5 stuck orders with status badge, direct link to Manage |

**Overall status banner:** green "All systems operational" / red "Degraded" pill at top right, live dot animation.

**Environment footer:** shows `service`, `environment`, `release`, `last checked` timestamp.

---

## Phase 10 — Grafana + Prometheus + Loki ✅

**Services added** (`docker-compose.monitoring.yml` — run alongside the main stack):

| Container | Image | Port | Purpose |
|---|---|---|---|
| `payment-exchange-prometheus` | `prom/prometheus:v2.51.2` | 9090 | Metrics store |
| `payment-exchange-loki` | `grafana/loki:3.0.0` | 3100 | Log aggregation |
| `payment-exchange-promtail` | `grafana/promtail:3.0.0` | — | Log shipper (Docker socket) |
| `payment-exchange-grafana` | `grafana/grafana:10.4.2` | **3001** | Dashboards |
| `payment-exchange-pg-exporter-primary` | `prometheuscommunity/postgres-exporter:v0.15.0` | 9187 | PostgreSQL primary metrics |
| `payment-exchange-pg-exporter-replica-1` | `prometheuscommunity/postgres-exporter:v0.15.0` | 9187 | Replica-1 metrics |
| `payment-exchange-pg-exporter-replica-2` | `prometheuscommunity/postgres-exporter:v0.15.0` | 9187 | Replica-2 metrics |
| `payment-exchange-redis-exporter` | `oliver006/redis_exporter:v1.61.0` | 9121 | Redis metrics |

**Bring up:**
```bash
docker compose -f docker-compose.yml -f docker-compose.monitoring.yml up -d
```

**Grafana:** http://localhost:3001 — default `admin / admin` (change on first login)

**Config files:**
```
.docker/monitoring/
  prometheus/prometheus.yml          # scrape targets: app, postgres ×3, redis
  loki/loki-config.yml               # 31-day retention, tsdb v13 schema
  promtail/promtail-config.yml       # docker_sd_configs, JSON pipeline
  grafana/
    provisioning/
      datasources/datasources.yml    # Prometheus + Loki auto-provisioned
      dashboards/dashboards.yml      # folder provisioning
    dashboards/paymentexchange.json  # pre-built dashboard
```

---

### What Promtail parses from Laravel JSON logs

Every log line emitted by Monolog's `JsonFormatter` is parsed into fields:

| Field | Type | Used as |
|---|---|---|
| `level` | stream label | filter by severity in Grafana |
| `environment` | stream label | filter by env |
| `db_role` | stream label | **primary vs replica panel** |
| `db_host` | structured metadata | per-host replica breakdown |
| `request_id` | structured metadata | click-to-trace in Loki |
| `order_id` | structured metadata | jump to all logs for an order |
| `user_id` | structured metadata | user-scoped queries |
| `provider` | structured metadata | provider-scoped queries |
| `duration_ms` | structured metadata | latency queries |

---

### DbReplicaLogger Middleware ✅

**File:** `app/Http/Middleware/DbReplicaLogger.php`

**Registered in:** `bootstrap/app.php` — appended to `api` group after `LogContext`

**Execution order per API request:**
1. `RequestId` — generate `req_{ulid}`, inject into Log context
2. `LogContext` — inject `service` / `env` / `release` / `user_id`
3. **`DbReplicaLogger`** — attach `DB::listen()` listener

**What it does:**
- Attaches a `DB::listen()` listener for the lifetime of the request
- Resolves the actual PostgreSQL host via `$connection->getConfig('host')` — this reflects Laravel's read/write split after it happens
- Classifies each query as `primary` or `replica` by matching against `DB_READ_HOST_1` / `DB_READ_HOST_2` env vars
- Immediately injects `db_host` + `db_role` into `Log::withContext()` so every log line emitted after the first DB call carries those fields
- Emits one `db.request_summary` log line at the end of the request

**`db.request_summary` fields:**
```json
{
  "message": "db.request_summary",
  "context": {
    "db_host":            "db-replica-1",
    "db_role":            "replica",
    "db_reads":           12,
    "db_writes":          0,
    "db_primary_queries": 0,
    "db_replica_queries": 12,
    "db_replica_hosts":   ["db-replica-1"],
    "db_total_time_ms":   4.71,
    "http_method":        "GET",
    "http_path":          "api/v1/orders",
    "http_status":        200
  }
}
```

---

### Grafana Dashboard — "PaymentExchange — Full Stack"

Dashboard UID: `paymentexchange-full` · auto-provisioned, no import needed

**6 sections:**

| Row | Panels | Data source |
|---|---|---|
| 🌐 HTTP Traffic | Request rate, error rate (5xx), p95 latency stat cards; rate-by-status + latency percentile time series | Prometheus |
| 🗄️ DB Replica Routing | "Reads → Replica" count, "Reads → Primary (sticky)" count; pie chart primary vs replicas; donut replica-1 vs replica-2; reads-per-host time series; avg DB time per host | **Loki** |
| 🐘 PostgreSQL Per Node | Active connections, TPS, replication lag (bytes), cache hit ratio, deadlocks/conflicts — all labelled by `db_host` + `db_role` | Prometheus |
| ⚡ Redis | Connected clients stat; commands/s; memory used vs max | Prometheus |
| 📋 Queues & Jobs | Failed jobs stat; queue throughput by queue name | Prometheus |
| 📜 Logs | Live replica read log stream; error log stream | Loki |

**Template variable:** `$db_host` — multi-select, filters all PostgreSQL panels to specific nodes.

**Derived fields in Loki datasource:**
- `request_id` → click to filter all logs for that request
- `order_id` → click to filter all logs for that order

---

### Answering "which request read from which replica?"

In Grafana → Explore (Loki datasource):

```logql
# All requests that hit replica-1
{service="exchange-api"} | json | message="db.request_summary" | db_host="db-replica-1"

# All requests that went to primary for reads (sticky after a write)
{service="exchange-api"} | json | message="db.request_summary" | db_role="primary" | db_reads > 0

# For a specific order — see which DB hosts were used
{service="exchange-api"} | json | order_id="<uuid>"

# Replica read balance over time
sum by(db_host) (
  rate({service="exchange-api"} | json | message="db.request_summary" | db_role="replica" [$__rate_interval])
)
```

**Environment variables needed:**
```env
# Optional — Grafana admin credentials (defaults: admin / admin)
GRAFANA_ADMIN_USER=admin
GRAFANA_ADMIN_PASSWORD=changeme
```

---

## Database — PostgreSQL Read Replicas ✅

**Files changed:**
- `config/database.php` — `pgsql` connection: `read`/`write`/`sticky` arrays
- `.env.example` — `DB_READ_HOST_1`, `DB_READ_HOST_2`, `DB_SSLMODE`

**How routing works:**

| Query type | Goes to |
|---|---|
| `SELECT` | Random replica (`DB_READ_HOST_1` or `DB_READ_HOST_2`) |
| `INSERT` / `UPDATE` / `DELETE` | Primary (`DB_HOST`) always |
| `DB::transaction { }` | Primary always |
| After any write in same request (`sticky: true`) | Primary for remainder of request |

**PostgreSQL server setup:**
```sql
-- On primary
CREATE USER replicator WITH REPLICATION ENCRYPTED PASSWORD 'strong-password';
-- pg_hba.conf: host replication replicator REPLICA_IP/32 scram-sha-256
```
```bash
# On each replica
pg_basebackup -h PRIMARY_IP -U replicator -D /var/lib/postgresql/15/main -P -Xs -R
```

**Verify replication:**
```sql
-- On primary — should show 2 rows with state = streaming
SELECT client_addr, state, sent_lsn, replay_lsn FROM pg_stat_replication;
```

**Production `.env`:**
```env
DB_HOST=10.0.1.10          # primary  — all writes
DB_READ_HOST_1=10.0.1.11   # replica 1
DB_READ_HOST_2=10.0.1.12   # replica 2
DB_SSLMODE=require          # require in production, not prefer
```

---

## Security Notes

| Item | Status |
|---|---|
| Real API keys removed from `.env.example` | ✅ Done |
| Real passwords removed from `.env.example` | ✅ Done |
| `SENTRY_AUTH_TOKEN` stays in CI secrets only | ✅ Documented |
| `CHANGENOW_API_KEY` was exposed in git | ⚠️ Rotate key |
| `SIMPLESWAP_API_KEY` was exposed in git | ⚠️ Rotate key |
| `FIXEDFLOAT_API_KEY` + `FIXEDFLOAT_API_SECRET` were exposed | ⚠️ Rotate both |
| `DB_PASSWORD` was exposed | ⚠️ Rotate |
| `REDIS_PASSWORD` was exposed | ⚠️ Rotate |

---

## Environment Variables — Complete Reference

All new `.env` variables added by this implementation:

```env
# ── Sentry ────────────────────────────────────────────────────────────────────
APP_VERSION=
SENTRY_LARAVEL_DSN=
SENTRY_ENVIRONMENT=production
SENTRY_TRACES_SAMPLE_RATE=0.10
SENTRY_PROFILES_SAMPLE_RATE=0.05
SENTRY_RELEASE=
NEXT_PUBLIC_SENTRY_DSN=
NEXT_PUBLIC_APP_ENV=production
NEXT_PUBLIC_APP_VERSION=

<!-- 
SENTRY_AUTH_TOKEN=your_auth_token_from_sentry_settings
SENTRY_ORG=your-org-slug
SENTRY_PROJECT=agio-frontend 
-->


# ── Slack alerting ────────────────────────────────────────────────────────────
LOG_SLACK_WEBHOOK_URL=
ALERT_DEDUP_TTL_SECONDS=300

# ── Dead-man's switch ─────────────────────────────────────────────────────────
HEALTHCHECKS_SYNC_PROVIDER_URL=

# ── Structured logging ────────────────────────────────────────────────────────
LOG_STACK=stderr,slack   # production
# LOG_STACK=single       # development

# ── Stuck swap thresholds (minutes) ──────────────────────────────────────────
SWAP_ALERT_AWAITING_DEPOSIT_MINUTES=180
SWAP_ALERT_CONFIRMING_MINUTES=60
SWAP_ALERT_EXECUTING_MINUTES=45
SWAP_ALERT_PAYOUT_PENDING_MINUTES=30
SWAP_ALERT_SETTLEMENT_PENDING_MINUTES=60
SWAP_ALERT_RECONCILIATION_MINUTES=120

# ── PostgreSQL read replicas ──────────────────────────────────────────────────
DB_READ_HOST_1=
DB_READ_HOST_2=
DB_SSLMODE=require
```

---

## Production "Definition of Done"

Observability is complete when you can answer all of these in under 5 minutes:

- [x] Why did order `SWP-123` fail? — Sentry error + structured logs with `order_id`
- [x] Which provider was involved and what did they return? — `provider_txid` in logs + Sentry context
- [x] Did the customer deposit reach the provider on-chain? — blockchain deposit records + swap timeline
- [x] What request/job caused the problem? — `request_id` on every log line
- [x] Which deployment introduced the error? — Sentry release tracking
- [x] Is the problem one order or systemic? — `/admin/operations` stuck orders panel
- [x] Is a provider currently degraded or circuit-open? — `/admin/operations` providers panel + Slack alert
- [x] Does an operator need to manually intervene? — reconciliation panel + `DetectStuckSwaps` alerts
- [x] Are queue workers running? — healthchecks.io dead-man's switch + `/api/v1/health` queue check
- [x] Is the DB primary reachable and replication healthy? — `/api/v1/health` + `pg_stat_replication`
