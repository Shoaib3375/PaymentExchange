# AGIO — Currency Exchange Platform

A full-stack currency exchange platform built with **Laravel 13** (API) and **Next.js 14** (frontend). Supports fiat and crypto exchanges, multi-currency wallets, KYC verification, guest exchanges, admin management, and real-time rate calculation.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.3, Laravel 13, Laravel Sanctum |
| Frontend | Next.js 14, React 18, TypeScript |
| Database | PostgreSQL |
| Cache / Queue | Database (Redis-ready) |
| Styling | Tailwind CSS |
| State | Zustand, TanStack Query v5 |
| Permissions | Spatie Laravel Permission |
| Audit | Spatie Laravel Activitylog |
| Money | brick/money |

---

## Project Structure

```
PaymentExchange/
├── app/                        # Laravel backend
│   ├── Http/Controllers/Api/   # REST API controllers
│   │   └── Admin/              # Admin-only endpoints
│   ├── Models/                 # Eloquent models
│   ├── Services/               # Business logic
│   └── Jobs/                   # Background jobs
├── database/
│   ├── migrations/
│   └── seeders/
├── routes/
│   └── api.php                 # All API routes (v1)
└── frontend/                   # Next.js app
    ├── app/
    │   ├── (admin)/            # Admin panel pages
    │   ├── (app)/              # Authenticated user pages
    │   ├── (auth)/             # Login / register
    │   └── (marketing)/        # Landing page
    ├── components/shared/      # Reusable UI components
    └── lib/
        ├── api/                # Axios API clients
        ├── hooks/              # TanStack Query hooks
        ├── stores/             # Zustand auth store
        └── types.ts            # Shared TypeScript types
```

---

## Features

**User**
- Register / login (email or phone) with Bearer token auth
- Multi-currency wallets with transaction history
- Buy / sell exchange requests with payment proof upload
- Real-time rate and fee calculation
- KYC document submission
- Support ticket system with messaging
- In-app notifications
- Profile management, password change, session management, 2FA

**Guest**
- 5-step exchange wizard without an account
- Document verification in place of login
- Optional account creation on submission

**Admin**
- Dashboard with live stats (users, exchanges, KYC, tickets, volume)
- Exchange request management — approve / reject / complete with file preview
- User management — suspend / ban / activate
- Currency management — rates, reserves, fees, limits, images
- Wallet management — freeze / unfreeze / manual adjustment
- Payment method management
- KYC review — approve / reject with reason
- Support ticket replies and close
- Broadcast announcements
- System settings
- Role and admin management
- Activity log

---

## Prerequisites

- PHP 8.3+
- Composer
- PostgreSQL
- Node.js 18+
- npm

---

## Backend Setup

```bash
# 1. Install PHP dependencies
composer install

# 2. Copy and configure environment
cp .env.example .env
php artisan key:generate

# 3. Configure your database in .env
# DB_CONNECTION=pgsql
# DB_HOST=127.0.0.1
# DB_PORT=5432
# DB_DATABASE=paymentexchange
# DB_USERNAME=your_user
# DB_PASSWORD=your_password

# 4. Run migrations and seed
php artisan migrate --seed

# 5. Start the server
php artisan serve
```

The API will be available at `http://localhost:8000/api/v1`.

---

## Frontend Setup

```bash
cd frontend

# 1. Install dependencies
npm install

# 2. Configure environment
cp .env.local.example .env.local
# Set NEXT_PUBLIC_API_BASE_URL=http://localhost:8000/api/v1

# 3. Start the dev server
npm run dev
```

The frontend will be available at `http://localhost:3000`.

---

## Environment Variables

### Backend (`.env`)

| Key | Description |
|---|---|
| `APP_URL` | Backend base URL |
| `DB_*` | PostgreSQL connection |
| `QUEUE_CONNECTION` | `database` (default) or `redis` |
| `CACHE_STORE` | `database` (default) or `redis` |
| `MAIL_*` | Mail driver config |

### Frontend (`frontend/.env.local`)

| Key | Description |
|---|---|
| `NEXT_PUBLIC_API_BASE_URL` | Backend API URL e.g. `http://localhost:8000/api/v1` |
| `NEXT_PUBLIC_APP_URL` | Frontend URL e.g. `http://localhost:3000` |
| `NEXT_PUBLIC_BACKEND_URL` | Backend base URL for file/image serving |
| `API_BASE_URL_INTERNAL` | Server-side fetch URL for ISR (landing page) |

---

## Running the Queue Worker

Background jobs handle exchange rate syncing, KYC processing, and notifications.

```bash
php artisan queue:listen --tries=1
```

---

## Default Admin Account

After seeding:

| Field | Value |
|---|---|
| Email | `admin@example.com` |
| Password | `password` |

> Change the password immediately after first login.

---

## API Overview

All endpoints are prefixed with `/api/v1` and rate-limited.

| Group | Base Path | Auth |
|---|---|---|
| Auth | `/auth/*` | Public |
| Currencies / Payment Methods | `/currencies`, `/payment-methods` | Public |
| Exchange Calculator | `/exchange/calculate` | Public |
| Guest Exchange | `/guest/exchange/*` | Public |
| User | `/me`, `/wallets`, `/exchange-requests`, `/kyc`, `/support-tickets`, `/notifications` | Bearer token |
| Admin | `/admin/*` | Bearer token + admin role |

---

## Running Tests

```bash
php artisan test
```

---

## License

MIT
