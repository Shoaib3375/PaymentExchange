# AGIO — Backend Architecture & Database Schema

A reference for building the Laravel backend behind the AGIO frontend (user panel, admin panel, and the no-login guest exchange flow on the landing page).

---

## 1. Tech Stack


| Layer                | Choice                                       | Why                                                                               |
| -------------------- | -------------------------------------------- | --------------------------------------------------------------------------------- |
| Framework            | Laravel 13                                   | Matches the frontend spec, mature ecosystem for fintech-adjacent apps             |
| API                  | Laravel Sanctum (SPA/token auth)             | Lightweight, good fit for a Vue/Blade frontend + mobile later                     |
| Database             | MySQL 8 / PostgreSQL 15                      | PostgreSQL preferred if you need `NUMERIC` precision for money without extensions |
| Cache / Queue broker | Redis                                        | Required for rate caching, session store, and queue driver                        |
| Queue                | Laravel Horizon (Redis queues)               | Visibility into background jobs (KYC checks, payouts, emails)                     |
| File storage         | S3-compatible (AWS S3 / DigitalOcean Spaces) | KYC documents and payment proofs must NOT live on local disk in production        |
| Search (optional)    | Laravel Scout + Meilisearch                  | Only if user/transaction search needs to scale past SQL `LIKE`                    |
| Money handling       | `brick/money` or `akaunting/laravel-money`   | Never use native floats for currency math — see §7                                |
| Realtime (optional)  | Laravel Reverb or Pusher                     | For the rate ticker and live admin badges instead of polling                      |
| Monitoring           | Laravel Telescope (dev) + Sentry (prod)      | Errors in a money-moving app need to be caught fast                               |


---



## 2. High-Level Architecture

```
┌─────────────┐      ┌──────────────────────────────┐      ┌─────────────┐
│  Frontend   │─────▶│         Laravel App            │─────▶│  MySQL/PG   │
│ (Blade/Vue) │◀─────│  (API + Web routes, Sanctum)    │◀─────│  (primary)  │
└─────────────┘      └───────────┬──────────────────┘      └─────────────┘
                                  │
                     ┌────────────┼─────────────┐
                     ▼            ▼             ▼
               ┌──────────┐ ┌──────────┐ ┌──────────────┐
               │  Redis   │ │  Queue    │ │  S3 storage  │
               │ (cache,  │ │ workers   │ │ (KYC docs,   │
               │ sessions)│ │ (Horizon) │ │ proofs)      │
               └──────────┘ └────┬─────┘ └──────────────┘
                                  │
                     ┌────────────┼─────────────┐
                     ▼            ▼             ▼
              Rate provider   Email/SMS      Payment
              (exchange       (Mailgun/     gateways
              rates API)      Twilio)       (Stripe etc.)
```

Three request "surfaces" map directly to the frontend you already have:

- **Public/guest routes** — landing page, guest exchange wizard (no auth).
- **User API** — everything behind Sanctum user auth (dashboard, wallets, exchange, KYC, etc.).
- **Admin API** — everything behind Sanctum + role/permission check (Users, Currencies, Exchange Requests, etc.).

---



## 3. Core Modules


| Module          | Responsibility                                                                                 |
| --------------- | ---------------------------------------------------------------------------------------------- |
| Auth            | Registration, login, 2FA, password reset, session management                                   |
| Wallets         | Per-user, per-currency balances; ledger of every credit/debit                                  |
| Currencies      | Rate, reserve, limits, fees — admin-managed                                                    |
| Exchange        | Buy/Sell requests, calculator, status workflow (Pending → Approved → Completed / Rejected)     |
| Guest Exchange  | No-login flow: identity capture, deposit instructions, proof upload, optional account creation |
| KYC             | Document upload, review queue, approval state per user                                         |
| Payment Methods | Bank/card/mobile/crypto methods shown to users during Buy/Sell                                 |
| Support         | Tickets + threaded messages                                                                    |
| Notifications   | Per-user notifications + admin broadcast                                                       |
| Admin           | Roles, permissions, activity logs, reports                                                     |
| Settings        | Platform-wide toggles (guest exchange on/off, maintenance mode, etc.)                          |


---



## 4. Database Schema

Money columns use `DECIMAL(24,8)` (enough precision for both fiat and crypto — e.g. BTC needs 8 decimal places). Never use `FLOAT`/`DOUBLE` for anything representing money.

### 4.1 `users`


| Column                  | Type                                    | Notes            |
| ----------------------- | --------------------------------------- | ---------------- |
| id                      | bigint PK                               |                  |
| name                    | string                                  |                  |
| username                | string, unique                          |                  |
| email                   | string, unique                          |                  |
| phone                   | string, nullable                        |                  |
| password                | string                                  | hashed           |
| country                 | string                                  |                  |
| address                 | text, nullable                          |                  |
| avatar_path             | string, nullable                        |                  |
| status                  | enum: active, suspended, banned         | default `active` |
| kyc_status              | enum: none, pending, approved, rejected | default `none`   |
| two_factor_secret       | text, nullable, encrypted               |                  |
| two_factor_enabled_at   | timestamp, nullable                     |                  |
| referred_by             | bigint FK → users.id, nullable          |                  |
| email_verified_at       | timestamp, nullable                     |                  |
| created_at / updated_at | timestamp                               |                  |




### 4.2 `user_sessions`

Tracks active sessions for the "Session Management" settings screen.


| Column         | Type                | Notes                     |
| -------------- | ------------------- | ------------------------- |
| id             | bigint PK           |                           |
| user_id        | FK → users.id       |                           |
| device         | string              | e.g. "Chrome · Dhaka, BD" |
| ip_address     | string              |                           |
| last_active_at | timestamp           |                           |
| revoked_at     | timestamp, nullable |                           |




### 4.3 `currencies`


| Column                             | Type                           | Notes                                     |
| ---------------------------------- | ------------------------------ | ----------------------------------------- |
| id                                 | bigint PK                      |                                           |
| code                               | string(10), unique             | e.g. `USD`, `BTC`                         |
| name                               | string                         |                                           |
| symbol                             | string                         |                                           |
| type                               | enum: fiat, crypto, stablecoin | drives the picker's category chips        |
| rate_to_base                       | decimal(24,8)                  | base currency conversion rate             |
| reserve                            | decimal(24,8)                  | admin-adjustable                          |
| min_reserve                        | decimal(24,8)                  | alert threshold                           |
| min_buy / max_buy                  | decimal(24,8)                  |                                           |
| min_sell / max_sell                | decimal(24,8)                  |                                           |
| daily_buy_limit / daily_sell_limit | decimal(24,8)                  |                                           |
| buy_fee_type                       | enum: percent, fixed           |                                           |
| buy_fee_value                      | decimal(10,4)                  |                                           |
| sell_fee_type                      | enum: percent, fixed           |                                           |
| sell_fee_value                     | decimal(10,4)                  |                                           |
| requires_kyc                       | boolean                        | true for BDT per your guest-exchange rule |
| status                             | enum: active, disabled         |                                           |
| flag_icon_path                     | string, nullable               |                                           |
| created_at / updated_at            | timestamp                      |                                           |




### 4.4 `fee_tiers`

Volume-based pricing shown on the landing page.


| Column           | Type                    | Notes                 |
| ---------------- | ----------------------- | --------------------- |
| id               | bigint PK               |                       |
| min_volume_usd   | decimal(24,2)           |                       |
| max_volume_usd   | decimal(24,2), nullable | null = no upper bound |
| buy_fee_percent  | decimal(6,3)            |                       |
| sell_fee_percent | decimal(6,3)            |                       |




### 4.5 `wallets`

One row per user per currency.


| Column                       | Type                 | Notes                          |
| ---------------------------- | -------------------- | ------------------------------ |
| id                           | bigint PK            |                                |
| user_id                      | FK → users.id        |                                |
| currency_id                  | FK → currencies.id   |                                |
| balance                      | decimal(24,8)        | available balance              |
| frozen_balance               | decimal(24,8)        | held pending review            |
| pending_balance              | decimal(24,8)        | in-flight deposits/withdrawals |
| status                       | enum: active, frozen | admin freeze/unfreeze          |
| unique(user_id, currency_id) |                      |                                |




### 4.6 `wallet_transactions` (ledger — append-only)

This is the audit trail. Every balance change is a row here, never an in-place UPDATE to `wallets.balance` alone — recompute or reconcile from this table.


| Column         | Type                                                                        | Notes                                                     |
| -------------- | --------------------------------------------------------------------------- | --------------------------------------------------------- |
| id             | bigint PK                                                                   |                                                           |
| wallet_id      | FK → wallets.id                                                             |                                                           |
| type           | enum: deposit, withdrawal, exchange_debit, exchange_credit, fee, adjustment |                                                           |
| amount         | decimal(24,8)                                                               | signed: positive = credit, negative = debit               |
| balance_after  | decimal(24,8)                                                               | snapshot for fast reads                                   |
| reference_type | string, nullable                                                            | polymorphic: `exchange_request`, `admin_adjustment`, etc. |
| reference_id   | bigint, nullable                                                            |                                                           |
| note           | string, nullable                                                            |                                                           |
| created_by     | FK → users.id, nullable                                                     | admin who made a manual adjustment                        |
| created_at     | timestamp                                                                   |                                                           |




### 4.7 `exchange_requests`

Covers both the in-app Buy/Sell flow and completed guest exchanges once converted.


| Column                  | Type                                         | Notes                                              |
| ----------------------- | -------------------------------------------- | -------------------------------------------------- |
| id                      | bigint PK                                    |                                                    |
| reference               | string, unique                               | e.g. `AGIO-7841-0092`                              |
| user_id                 | FK → users.id, nullable                      | null for guest-originated until account is created |
| guest_exchange_id       | FK → guest_exchanges.id, nullable            |                                                    |
| type                    | enum: buy, sell                              |                                                    |
| from_currency_id        | FK → currencies.id                           |                                                    |
| to_currency_id          | FK → currencies.id                           |                                                    |
| amount                  | decimal(24,8)                                | amount of `from_currency`                          |
| rate                    | decimal(24,8)                                | rate locked at submission time                     |
| fee                     | decimal(24,8)                                |                                                    |
| receive_amount          | decimal(24,8)                                |                                                    |
| payment_method_id       | FK → payment_methods.id, nullable            |                                                    |
| proof_path              | string, nullable                             | uploaded screenshot/PDF                            |
| status                  | enum: pending, approved, completed, rejected |                                                    |
| admin_notes             | text, nullable                               |                                                    |
| reviewed_by             | FK → users.id, nullable                      | admin                                              |
| reviewed_at             | timestamp, nullable                          |                                                    |
| completed_at            | timestamp, nullable                          |                                                    |
| created_at / updated_at | timestamp                                    |                                                    |




### 4.8 `guest_exchanges`

The no-login flow from the landing page hero wizard.


| Column                  | Type                                                             | Notes                                               |
| ----------------------- | ---------------------------------------------------------------- | --------------------------------------------------- |
| id                      | bigint PK                                                        |                                                     |
| reference               | string, unique                                                   |                                                     |
| give_currency_id        | FK → currencies.id                                               |                                                     |
| receive_currency_id     | FK → currencies.id                                               | must reject if either is BDT at the app layer       |
| amount                  | decimal(24,8)                                                    |                                                     |
| receiving_address       | string                                                           | bank account / wallet address supplied by the guest |
| receiving_account_name  | string                                                           |                                                     |
| full_name               | string                                                           |                                                     |
| national_id_number      | string, encrypted                                                | sensitive — encrypt at rest                         |
| id_document_path        | string                                                           | encrypted bucket / restricted ACL                   |
| payment_proof_path      | string, nullable                                                 |                                                     |
| email                   | string                                                           |                                                     |
| wants_account           | boolean                                                          |                                                     |
| temp_password_hash      | string, nullable                                                 | set only if `wants_account`                         |
| password_reset_deadline | timestamp, nullable                                              | now() + 12 hours when account is issued             |
| account_activated_at    | timestamp, nullable                                              | null until they set their own password in time      |
| converted_user_id       | FK → users.id, nullable                                          | set once account is created                         |
| status                  | enum: pending_payment, under_review, approved, rejected, expired |                                                     |
| created_at / updated_at | timestamp                                                        |                                                     |


**Flow note:** on submit, create a `guest_exchanges` row + a linked `exchange_requests` row (`guest_exchange_id` set, `user_id` null). If `wants_account` is true, issue the temp password and start a **scheduled job** that checks `password_reset_deadline`; if unmet, mark the resulting `users` row (created in `pending_activation` status) as expired/disabled — see §6.

### 4.9 `kyc_documents`


| Column           | Type                                                                | Notes |
| ---------------- | ------------------------------------------------------------------- | ----- |
| id               | bigint PK                                                           |       |
| user_id          | FK → users.id                                                       |       |
| type             | enum: national_id, passport, driving_license, selfie, address_proof |       |
| file_path        | string                                                              |       |
| status           | enum: pending, approved, rejected                                   |       |
| rejection_reason | string, nullable                                                    |       |
| reviewed_by      | FK → users.id, nullable                                             |       |
| reviewed_at      | timestamp, nullable                                                 |       |
| created_at       | timestamp                                                           |       |




### 4.10 `payment_methods`


| Column          | Type                                            | Notes                                                          |
| --------------- | ----------------------------------------------- | -------------------------------------------------------------- |
| id              | bigint PK                                       |                                                                |
| name            | string                                          | e.g. "First Ledger Bank"                                       |
| type            | enum: bank, card_gateway, mobile_wallet, crypto |                                                                |
| currency_id     | FK → currencies.id, nullable                    | null = supports all                                            |
| account_details | json                                            | flexible: account number, SWIFT, wallet address, QR path, etc. |
| instructions    | text                                            |                                                                |
| status          | enum: active, disabled                          |                                                                |




### 4.11 `support_tickets` / `ticket_messages`


| `support_tickets`       | Type               | Notes |
| ----------------------- | ------------------ | ----- |
| id                      | bigint PK          |       |
| user_id                 | FK → users.id      |       |
| subject                 | string             |       |
| status                  | enum: open, closed |       |
| created_at / updated_at | timestamp          |       |



| `ticket_messages` | Type                    | Notes                                                  |
| ----------------- | ----------------------- | ------------------------------------------------------ |
| id                | bigint PK               |                                                        |
| ticket_id         | FK → support_tickets.id |                                                        |
| sender_type       | enum: user, admin       |                                                        |
| sender_id         | bigint                  | polymorphic-ish; keep simple with two FKs if preferred |
| body              | text                    |                                                        |
| attachment_path   | string, nullable        |                                                        |
| created_at        | timestamp               |                                                        |




### 4.12 `notifications` (per-user) / `broadcasts` (admin-sent)


| `notifications` | Type                                                                           | Notes |
| --------------- | ------------------------------------------------------------------------------ | ----- |
| id              | bigint PK                                                                      |       |
| user_id         | FK → users.id                                                                  |       |
| type            | enum: exchange_approved, exchange_rejected, kyc_approved, kyc_rejected, system |       |
| title           | string                                                                         |       |
| body            | string                                                                         |       |
| read_at         | timestamp, nullable                                                            |       |
| created_at      | timestamp                                                                      |       |



| `broadcasts` | Type          | Notes                     |
| ------------ | ------------- | ------------------------- |
| id           | bigint PK     |                           |
| title        | string        |                           |
| message      | text          |                           |
| channels     | json          | e.g. `["in_app","email"]` |
| sent_by      | FK → users.id | admin                     |
| sent_at      | timestamp     |                           |




### 4.13 Admin / RBAC

Use **Spatie Laravel-Permission** rather than hand-rolling this (see §5).

- `roles` (name, guard)
- `permissions` (name, guard)
- `model_has_roles`, `model_has_permissions`, `role_has_permissions` — created automatically by the package

Keep `users.is_admin` (boolean) or a separate `admins` pivot only if you want a hard line between "customer" and "staff" accounts, even though Spatie can technically handle both in one `users` table.

### 4.14 `activity_logs`

Powers the Logs screen; consider **Spatie Laravel-Activitylog** instead of a hand-rolled table.


| Column                    | Type                    | Notes                       |
| ------------------------- | ----------------------- | --------------------------- |
| id                        | bigint PK               |                             |
| causer_id                 | FK → users.id, nullable | who did it                  |
| causer_type               | string                  |                             |
| subject_id / subject_type | polymorphic             | what it was done to         |
| description               | string                  | e.g. "Currency USD updated" |
| properties                | json                    | before/after diff           |
| created_at                | timestamp               |                             |




### 4.15 `settings`

Simple key-value for the platform toggles (registrations_open, guest_exchange_enabled, kyc_required_before_exchange, maintenance_mode, …).


| Column     | Type                    |
| ---------- | ----------------------- |
| key        | string, PK              |
| value      | json                    |
| updated_by | FK → users.id, nullable |
| updated_at | timestamp               |




### 4.16 `exchange_rate_history` (optional but recommended)

For the dashboard chart and any future rate-dispute resolution.


| Column      | Type               | Notes |
| ----------- | ------------------ | ----- |
| id          | bigint PK          |       |
| currency_id | FK → currencies.id |       |
| rate        | decimal(24,8)      |       |
| recorded_at | timestamp          |       |


---



## 5. Packages Worth Using (don't hand-roll these)


| Need                           | Package                                                                                                                                                  |
| ------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| API auth                       | `laravel/sanctum`                                                                                                                                        |
| Roles & permissions            | `spatie/laravel-permission`                                                                                                                              |
| Activity logging               | `spatie/laravel-activitylog`                                                                                                                             |
| 2FA                            | `pragmarx/google2fa-laravel`                                                                                                                             |
| Media/file uploads             | `spatie/laravel-medialibrary` (handles S3, conversions, cleanup)                                                                                         |
| Money math                     | `brick/money`                                                                                                                                            |
| Query filtering (admin tables) | `spatie/laravel-query-builder`                                                                                                                           |
| PDF receipts                   | `barryvdh/laravel-dompdf` or `spatie/laravel-pdf`                                                                                                        |
| Excel/CSV export               | `maatwebsite/excel`                                                                                                                                      |
| Rate limiting per user         | Laravel's built-in `throttle` middleware, tuned per route                                                                                                |
| Exchange rate feed             | A third-party FX API (e.g. exchangerate.host, Open Exchange Rates) for fiat; an exchange API (e.g. CoinGecko, Binance) for crypto — never hardcode rates |


---



## 6. Queues & Background Jobs

These should be **queued jobs**, not inline in the request/response cycle:


| Job                              | Trigger                                                     | Notes                                                                                                                    |
| -------------------------------- | ----------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| `SyncExchangeRates`              | Scheduled, every 1–5 min                                    | Pulls from FX/crypto APIs, updates `currencies.rate_to_base`, writes `exchange_rate_history`                             |
| `ProcessKycDocument`             | On KYC upload                                               | Optional: call a third-party ID-verification API before it even reaches a human reviewer                                 |
| `SendExchangeStatusNotification` | On `exchange_requests.status` change                        | Email + in-app `notifications` row                                                                                       |
| `ExpireGuestAccount`             | Scheduled, checks `guest_exchanges.password_reset_deadline` | If a guest opted into account creation and didn't set a password within 12 hours, deactivate the pending `users` row     |
| `SendBroadcast`                  | On admin broadcast submit                                   | Fan-out to all users across enabled channels (in-app/email/SMS) — chunk this, don't loop 180k users synchronously        |
| `ReconcileWalletBalances`        | Scheduled, nightly                                          | Recomputes `wallets.balance` from `wallet_transactions` and alerts on any drift — this is your financial integrity check |


---



## 7. Security & Compliance Notes

These aren't optional for something that moves money:

- **Never use floats for money.** Use `DECIMAL` columns and a money library (`brick/money`) for all arithmetic — floating-point rounding errors are a real source of balance drift.
- **Ledger, not just balance.** `wallet_transactions` is the source of truth; `wallets.balance` is a derived cache. This is what makes disputes and audits possible.
- **Encrypt sensitive KYC fields** (`national_id_number`, document files) at rest — Laravel's `encrypted` cast for DB columns, private/restricted-ACL S3 bucket for files, signed URLs with short expiry for admin viewing.
- **Idempotency on financial endpoints.** Buy/Sell submission and admin Approve/Reject actions should accept an idempotency key so a double-click or retried request can't double-credit a wallet.
- **Rate-limit and CAPTCHA the guest exchange flow** — it accepts identity documents and money references from unauthenticated users, which is naturally more abuse-prone.
- **The guest flow is a compliance decision, not just a UI one.** Accepting funds and issuing account access from self-submitted ID (rather than verified KYC) before crediting anything should be reviewed by whoever owns your regulatory/compliance posture — this was flagged when the flow was designed and still applies at the backend/legal level.
- **Audit everything an admin does** (already covered by `activity_logs` — make sure Approve/Reject/Freeze/Adjust actions all log a before/after diff, not just a message string).
- **2FA on admin accounts should be mandatory**, not optional, even if it stays optional for regular users initially.

---



## 8. API Structure Overview

```
/api/v1/
  /auth/*                      (register, login, logout, password reset)
  /me/*                        (profile, sessions, 2fa)
  /wallets                     (list, GET /wallets/{currency})
  /currencies                  (public: list active currencies for pickers)
  /exchange-requests           (POST create, GET list/mine, GET {id})
  /exchange/calculate          (POST — pure calculation, no side effects)
  /kyc/documents                (POST upload, GET status)
  /payment-methods              (public list)
  /support-tickets/*
  /notifications/*

/api/v1/guest/
  /exchange                     (POST — the landing page wizard, no auth)
  /exchange/{reference}         (GET status by reference, for a "track my exchange" page)

/api/v1/admin/                  (Sanctum + permission middleware on every route)
  /dashboard/stats
  /users/*                      (list, view, suspend, ban)
  /currencies/*                 (CRUD)
  /exchange-requests/*          (list by status, approve, reject, complete)
  /wallets/*                    (freeze, unfreeze, adjust)
  /payment-methods/*            (CRUD)
  /kyc/*                        (queue, approve, reject)
  /reports/*
  /support-tickets/*
  /broadcasts                   (POST)
  /settings                     (GET, PATCH)
  /roles, /admins                (Spatie-backed)
  /logs
```

---



## 9. Suggested Laravel Folder Structure

```
app/
  Actions/                 # single-purpose action classes (ApproveExchangeRequest, FreezeWallet, ...)
  Models/
  Http/
    Controllers/
      Api/User/
      Api/Guest/
      Api/Admin/
    Requests/               # FormRequest validation per endpoint
    Resources/              # API Resources for consistent JSON shape
  Jobs/                     # queued jobs from §6
  Notifications/            # Laravel notification classes (email/SMS/in-app)
  Policies/                 # authorization per model
  Services/
    ExchangeRateService.php
    WalletLedgerService.php  # the only place that writes wallet_transactions
    FeeCalculator.php
database/
  migrations/
  factories/
  seeders/                  # seed currencies, fee tiers, default roles/permissions
```

Key discipline: **all wallet balance changes go through one** `WalletLedgerService`, never ad-hoc `$wallet->balance += ...` scattered across controllers. That single chokepoint is what keeps the ledger honest.

---



## 10. What's Deliberately Left Open

- **Payment gateway choice** (Stripe, Paddle, a regional processor for BDT/mobile wallets) — depends on which countries you're licensed to operate in.
- **KYC verification vendor** (Onfido, Sumsub, or manual-only) — affects whether `ProcessKycDocument` calls an API or just queues for human review.
- **Exchange rate provider** — pick one with the currency pairs you actually need (BDT and BTC pairs aren't always on the same free-tier API).
- **Hosting** — this architecture works on a single VPS (Laravel Forge) or containerized (Laravel Sail → ECS/Kubernetes) without changing the schema.

---

*Once you've picked a direction on the open items above, the next step is turning §4 into actual migrations and §8 into route files + controllers — happy to generate that code when you're ready.*