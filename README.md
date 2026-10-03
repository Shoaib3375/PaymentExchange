# AGIO — Crypto Exchange Platform

A production-grade crypto exchange platform built with **Laravel 13** (API) and **Next.js 14** (frontend). Supports live crypto-to-crypto swaps via multiple liquidity providers, classic fiat exchanges, multi-currency wallets, KYC, subscription payments, real-time order tracking via SSE, and a full admin operations dashboard.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.4, Laravel 13, Laravel Sanctum |
| Frontend | Next.js 14, React 18, TypeScript, Tailwind CSS |
| Database | PostgreSQL 16 (1 primary + 2 read replicas) |
| Cache / Queue | Redis 7 |
| Queue Monitor | Laravel Horizon |
| State | Zustand, TanStack Query v5 |
| Real-time | Server-Sent Events (SSE) |
| Error Tracking | Sentry (Laravel + Next.js) |
| Alerting | Slack (Incoming Webhook / Bot Token) |
| Permissions | Spatie Laravel Permission |
| Audit | Spatie Laravel Activitylog |
| Containerisation | Docker + Docker Compose |
| CI/CD | GitHub Actions → Docker Compose deploy |

---

## Liquidity Providers

| Provider | Type | Status |
|---|---|---|
| ChangeNOW | Floating + Fixed rate | ✅ Active |
| Changelly | Floating rate | ✅ Active |
| SimpleSwap | Floating rate | ✅ Active |
| FixedFloat | Floating + Fixed rate | ✅ Active |

The platform uses a **best-rate router** — all 4 providers are queried in parallel via PHP Fibers and the best customer output is selected automatically. A circuit breaker per provider prevents routing to degraded providers.

---

## Project Structure

```
PaymentExchange/
├── app/
│   ├── Exchange/               # Quote engine, liquidity router, provider adapters
│   ├── Http/Controllers/Api/
│   │   ├── Admin/              # Admin REST endpoints
│   │   └── *.php               # Customer endpoints
│   ├── Jobs/                   # Background jobs (sync, reconciliation, alerts)
│   ├── Models/                 # Eloquent models
│   ├── Providers/              # Service + Horizon providers
│   └── Services/               # Business logic (orders, ledger, alerts)
├── database/
│   ├── migrations/             # 49 migrations
│   └── seeders/
├── routes/
│   ├── api.php                 # All API routes (/v1)
│   └── console.php             # Scheduled jobs
├── .docker/
│   ├── nginx/                  # Nginx config
│   ├── postgres/               # Primary init + replica entrypoint scripts
│   ├── php/                    # PHP-FPM config
│   └── supervisor/             # Supervisord config (Horizon + scheduler + nginx)
├── .github/workflows/
│   └── deploy.yml              # GitHub Actions — Docker Compose deploy
├── ansible/                    # Legacy bare-metal deploy (superseded by Docker)
├── monitoringdb.md             # Observability implementation tracker
└── frontend/                   # Next.js 14 App Router
    ├── app/
    │   ├── (admin)/            # Admin panel
    │   ├── (app)/              # Authenticated customer pages
    │   ├── (auth)/             # Login / register
    │   ├── (marketing)/        # Landing, pairs, currencies pages
    │   ├── maintenance/        # 503 maintenance page
    │   └── offline/            # PWA offline fallback
    ├── components/shared/      # QuoteExchangeWizard, PairCard, etc.
    └── lib/
        ├── api/                # Axios clients (customer + admin)
        ├── hooks/              # TanStack Query + SSE hooks
        ├── stores/             # Zustand auth store
        └── types.ts            # Shared TypeScript types
```

---

## Features

### Customer
- **Live Swap** — crypto-to-crypto via best-rate router (ChangeNOW, Changelly, SimpleSwap, FixedFloat)
- **Quote wizard** — 5-step: select pair → get quote → accept + lock rate → enter destination → send deposit
- **Real-time order tracking** — SSE stream updates order status every 2s; toast on complete/fail
- **Compare providers** — collapsible side-by-side provider quote comparison on quote step
- **Classic Exchange** — manual fiat-based exchange with payment proof upload
- **Subscription Payments** — pay for Netflix/Spotify/etc in BDT via bKash/Nagad/bank
- **Transaction History** — unified Live Swaps + Classic Exchanges tabs with status filters
- **Notifications** — All/Unread tabs, swap-specific icons, date grouping
- **Quotes page** — live expiry countdown per pending quote, re-open wizard link
- **PWA** — installable, offline support, service worker caching
- **Multi-currency wallets** — credit/debit history, freeze/unfreeze
- **KYC** — document upload with admin review workflow
- **Support tickets** — with message threading
- **Profile** — 2FA, session management, password change

### Admin
- **Operations dashboard** — real-time system health (DB/Redis/queue), provider circuit states, reconciliation incidents, stuck orders
- **Orders** — full swap lifecycle management: clear risk, refund, fail, cancel, retry payout, resume from hold, mark payout verified; Swap Timeline drawer with deposit/payout/reconciliation/recovery history; Provider Execution section with raw JSON response
- **Providers** — inline edit (exposure limits, risk rating, notes); circuit breaker reset; add accounts
- **Quotes** — provider snapshot view showing all providers queried and their prices
- **Reconciliation** — 9 scopes (wallet balance, ledger invariant, payout missing, etc.); case management (investigate/escalate/resolve); recovery actions
- **Blockchain Deposits/Payouts** — standalone monitor pages with verification flags
- **Users** — suspend/ban/activate; swap count + volume columns
- **Currencies, Networks, Exchange Pairs** — full CRUD
- **Horizon** — `/horizon` queue dashboard (admin-only, IP-whitelisted in local)
- **Activity Log** — immutable admin audit trail

### Observability
- **Sentry** — Laravel + Next.js error tracking, performance traces, financial data scrubbing
- **Slack alerts** — critical events (circuit trips, reconciliation breaks, stuck orders) via OperatorAlert service with 5-min dedup
- **Structured logging** — JSON stderr channel for Loki/CloudWatch/Papertrail
- **Request ID** — `X-Request-ID` propagated across every log line and Sentry
- **Health endpoint** — `GET /api/v1/health` checks DB latency, Redis, queue, provider states
- **Healthchecks.io** — dead-man's switch on `SyncProviderStatuses` scheduler

---

## Quick Start — Docker (recommended)

### Prerequisites
- Docker Desktop
- Git

### Steps

```bash
# 1. Clone
git clone https://github.com/YOUR_ORG/PaymentExchange.git
cd PaymentExchange

# 2. Copy env
cp .env.example .env
# Edit .env — add your API keys (CHANGENOW_API_KEY, SIMPLESWAP_API_KEY, etc.)

# 3. Start everything
docker-compose up -d --build

# 4. Wait ~60s for DB + replicas to be healthy, then check
docker-compose ps

# 5. Import data (first time)
docker-compose exec app php artisan db:seed
```

### Services

| Service | URL | Notes |
|---|---|---|
| Laravel API | http://localhost:8000 | API at `/api/v1` |
| Next.js frontend | http://localhost:3000 | |
| Laravel Horizon | http://localhost:8000/horizon | Admin access only |
| Mailpit | http://localhost:8025 | Email testing |
| PostgreSQL primary | localhost:5436 | `dbuser` / `dbpass123` |
| PostgreSQL replica 1 | localhost:5434 | Read-only |
| PostgreSQL replica 2 | localhost:5435 | Read-only |
| Redis | localhost:6379 | |

### Common Commands

```bash
# Logs
docker-compose logs -f app
docker-compose logs -f frontend

# Artisan
docker-compose exec app php artisan migrate
docker-compose exec app php artisan tinker

# Check replication
docker-compose exec db psql -U dbuser -d paymentexchange \
  -c "SELECT client_addr, state FROM pg_stat_replication;"

# Rebuild app only (after code changes)
docker-compose build --no-cache app
docker-compose up -d app

# Reset everything (wipes data)
docker-compose down -v
docker-compose up -d --build
```

---

## Local Setup (without Docker)

### Backend

```bash
# 1. Install dependencies
composer install

# 2. Environment
cp .env.example .env
php artisan key:generate

# 3. Configure .env
# DB_HOST=127.0.0.1, DB_PORT=5432, etc.
# Leave DB_READ_HOST_1 and DB_READ_HOST_2 blank (no replicas locally)

# 4. Migrate and seed
php artisan migrate --seed

# 5. Start
php artisan serve
```

### Frontend

```bash
cd frontend
npm install

# Create .env.local
echo "NEXT_PUBLIC_API_BASE_URL=http://localhost:8000/api/v1" > .env.local

npm run dev
```

---

## Environment Variables

### Key Backend Variables

| Variable | Description |
|---|---|
| `DB_HOST` | PostgreSQL primary host |
| `DB_READ_HOST_1` / `DB_READ_HOST_2` | Read replica hosts (blank = use primary) |
| `QUEUE_CONNECTION` | Must be `redis` for Horizon |
| `CHANGENOW_API_KEY` | ChangeNOW API key |
| `SIMPLESWAP_API_KEY` | SimpleSwap API key |
| `FIXEDFLOAT_API_KEY` + `FIXEDFLOAT_API_SECRET` | FixedFloat credentials |
| `CHANGELLY_PRIVATE_KEY` | Changelly RSA private key |
| `SENTRY_LARAVEL_DSN` | Sentry DSN for backend |
| `LOG_SLACK_WEBHOOK_URL` | Slack incoming webhook for critical alerts |
| `SLACK_BOT_TOKEN` | Slack bot token (alternative to webhook) |
| `HEALTHCHECKS_SYNC_PROVIDER_URL` | Healthchecks.io ping URL |

### Key Frontend Variables

| Variable | Description |
|---|---|
| `NEXT_PUBLIC_API_BASE_URL` | Backend API URL (`http://localhost:8000/api/v1`) |
| `NEXT_PUBLIC_SENTRY_DSN` | Sentry DSN for frontend |
| `SENTRY_AUTH_TOKEN` | CI only — never commit |

---

## Default Credentials

After seeding:

| Role | Email | Password |
|---|---|---|
| Admin | `admin@example.com` | `password` |
| Customer | `user@example.com` | `password` |

> Change passwords immediately after first login.

---

## Deployment (Docker on VPS)

### GitHub Actions

Push to `main` triggers automatic deployment. Required GitHub Secrets:

| Secret | Value |
|---|---|
| `SERVER_HOST` | Your VPS IP |
| `SERVER_USER` | `ubuntu` or `root` |
| `SSH_PRIVATE_KEY` | Full `.pem` private key contents |
| `GH_TOKEN` | GitHub personal access token (repo scope) |
| `PRODUCTION_ENV` | Full production `.env` file contents |

### One-time VPS Setup

```bash
# Install Docker
curl -fsSL https://get.docker.com | sh
sudo usermod -aG docker $USER
sudo apt install docker-compose-plugin -y

# Open ports
sudo ufw allow 22 && sudo ufw allow 80 && sudo ufw allow 443
sudo ufw enable
```

---

## API Overview

All endpoints prefixed `/api/v1`, rate-limited via Laravel.

| Group | Base Path | Auth |
|---|---|---|
| Auth | `/auth/*` | Public |
| Currencies / Networks | `/currencies`, `/networks` | Public |
| Exchange Pairs | `/exchange-pairs` | Public |
| Exchange Estimate | `/exchange/estimate` | Public |
| Health / Status | `/health`, `/status` | Public |
| Swap Quotes | `/quotes/*` | Bearer token |
| Swap Orders | `/orders/*` | Bearer token |
| SSE Stream | `/orders/{id}/stream` | Stream token |
| Classic Exchange | `/exchange-requests/*` | Bearer token |
| Wallets / KYC / Tickets | `/wallets`, `/kyc`, `/support-tickets` | Bearer token |
| Notifications | `/notifications/*` | Bearer token |
| Subscriptions | `/subscription-*` | Bearer token |
| Admin | `/admin/*` | Bearer token + admin role |

---

## Running Tests

```bash
# Local
php artisan test

# Inside Docker
docker-compose exec app php artisan test
```

---

## License

MIT
