# AGIO M15–M17 Gap Report
## Pre-Implementation Verification for: Transactional Outbox + RabbitMQ (M15), Internal Investigation API (M16), Missing Data Collection (M17)

**Generated:** Investigation of `e:\laravel\payments\PaymentExchange`  
**Scope:** Read-only verification against live codebase, all migrations, models, and service classes.

---

## 1. Executive Summary

### What is ready
- The `outbox_events` table and `OutboxEvent` model are fully in place (migration + model + `$fillable`).
- All core domain models (Order, OrderEvent, BlockchainDeposit, BlockchainPayout, ProviderExecution, RiskCase, ScreeningResult) are well-structured with clean migrations.
- `OrderService::createFromQuote()` and `OrderService::transition()` both run inside `DB::transaction()` — the insertion points for `OutboxEvent::create()` are clear and safe.
- `ScreeningService::openRiskCase()` already wraps in `DB::transaction()`.
- `WalletLedgerService::record()` and `LedgerService::post()` / `reverse()` both use `DB::transaction()`.
- 17 exact Order statuses confirmed in code and migrations (see Section C).
- RiskCase, BlockchainDeposit, and BlockchainPayout status enums are fully confirmed.
- Existing test suite covers `OrderService`, `LedgerService`, and the full Quote→Order flow.
- Docker Compose runs PostgreSQL, Redis, and the Laravel app — a sound foundation.

### What is missing / must be built for M15–M17
1. **No RabbitMQ package** — `vladimir-yuldashev/laravel-queue-rabbitmq` or `php-amqplib` is absent from `composer.json`.
2. **No RabbitMQ service** in `docker-compose.yml` — the full compose stack has no AMQP broker.
3. **No `config/rabbitmq.php`** — no connection configuration exists.
4. **`PublishOutboxEvents` publishes to EventBridge, not RabbitMQ** — the command body is an EventBridge stub with no actual transport and no RabbitMQ publisher confirms. The command is **not scheduled** anywhere in `routes/console.php`.
5. **Race condition in `PublishOutboxEvents`** — the command fetches unpublished events with no row-level lock (`lockForUpdate`), meaning two concurrent processes can double-publish the same event.
6. **`OutboxEvent::create()` is called nowhere** — not a single call site exists in any service or job. The outbox table exists but is never written to.
7. **No internal API route group** — `routes/api.php` has no `/internal/` prefix or service-to-service auth mechanism.
8. **7 fields are genuinely absent** from migrations — `orders.created_from_ip`, `blockchain_deposits.from_address`, `blockchain_deposits.block_number`, `blockchain_payouts.block_number`, `users.phone_verified_at`, `users.account_type`, `provider_executions.failure_reason`.
9. **No `login_attempts` table** exists anywhere in migrations or models.
10. **KYC approve/reject in Admin KycController has no DB::transaction()** — `kycDocument->update()` and `user->update()` run separately; a process crash between them leaves data inconsistent.
11. **`WithdrawRequest::create()` in `WalletWithdrawalController` has no transaction wrapper** — wallet balance check and withdrawal record creation are not atomic.

### What is risky
- The `PublishOutboxEvents` command's race condition is the highest risk item. Without `lockForUpdate`, two scheduler workers running within the same second (possible in Horizon) will double-publish events to RabbitMQ.
- The KYC controller inconsistency means a failed request mid-review could leave `kyc_documents.status = 'approved'` but `users.kyc_status` unchanged, or vice versa.
- `WithdrawRequest` creation has a TOCTOU gap: balance is checked, then `WithdrawRequest::create()` runs outside a transaction, so a concurrent withdrawal can overdraw the wallet.

---

## 2. Section A: Transaction Boundary Analysis

### A1. `OrderService::createFromQuote()` — `app/Services/OrderService.php`

**Has DB::transaction():** YES  
**Transaction scope (lines ~72–85):** Creates `Order::create()` and calls `$this->recordEvent()` (which does `OrderEvent::create()`).  
**What is OUTSIDE the transaction:**  
- `ProvisionDepositAddress` job dispatch (intentionally outside — order must persist before job runs).  

**OutboxEvent insertion point:** Line ~85, immediately after `$this->recordEvent(...)` and before `return $order` — still inside the closure. Example:

```php
// INSIDE the DB::transaction closure, after recordEvent():
OutboxEvent::create([
    'event_id'   => (string) \Illuminate\Support\Str::uuid(),
    'event_type' => 'order.created',
    'payload'    => [...],
]);
```

**Transaction-safe:** ✅ YES — already inside `DB::transaction()`.

---

### A2. `OrderService::transition()` — `app/Services/OrderService.php`

**Has DB::transaction():** YES  
**Transaction scope (~lines 100–116):** Locks order row with `lockForUpdate()`, updates `status` and `$updates` fields, calls `$this->recordEvent()`.  
**OutboxEvent insertion point:** After `$this->recordEvent(...)`, before `return $locked->fresh()` — still inside the closure.

```php
// INSIDE the DB::transaction closure, after recordEvent():
OutboxEvent::create([
    'event_id'   => (string) \Illuminate\Support\Str::uuid(),
    'event_type' => 'order.status_changed',
    'payload'    => ['order_id' => $locked->id, 'from' => $fromStatus, 'to' => $newStatus, ...],
]);
```

**Transaction-safe:** ✅ YES. All 15+ public transition methods on `OrderService` route through `transition()`, so one insertion point covers all order status changes.

---

### A3. `RecordBlockchainDeposit::handle()` — `app/Jobs/RecordBlockchainDeposit.php`

**Has DB::transaction():** YES (around `BlockchainDeposit::firstOrNew()` → `save()`)  
**Transaction scope:** Only covers the deposit upsert, NOT the `driveOrderStateMachine()` call which follows outside the transaction.  
**OutboxEvent insertion point for deposit.detected:** Inside `driveOrderStateMachine()` → after `$orderService->markDepositDetected()` returns — this call already triggers `transition()` which has its own `DB::transaction()`.  

The event write should be added **inside `OrderService::transition()`** (see A2), not in the job directly — this keeps the outbox write atomic with the order status change regardless of which caller triggers it.

**Additional consideration for deposit.confirmed:** Same — handled via `markDepositConfirmed()` → `transition()`.

**Transaction-safe:** ✅ YES (via OrderService::transition's own transaction).

---

### A4. `WithdrawRequest` creation — `app/Http/Controllers/Api/WalletWithdrawalController.php`

**Has DB::transaction():** ❌ NO — `WithdrawRequest::create()` at line ~187 runs directly in the controller without any transaction wrapper.  
**Risk:** The balance check (`bccomp($amount, $wallet->balance)`) happens before the create, with no lock. A concurrent request can pass the balance check simultaneously.  
**OutboxEvent insertion point:** Needs a `DB::transaction()` wrapper added first; then `OutboxEvent::create()` goes inside alongside `WithdrawRequest::create()`.  
**Transaction-safe:** ❌ UNSAFE — needs transaction added before outbox event can be written safely.

---

### A5. WithdrawRequest approve/reject — `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`

**Has DB::transaction():** ✅ YES — `approve()`, `reject()`, and `bulkAction()` all use `DB::transaction()`.  
**OutboxEvent insertion point:** Inside each transaction closure, after `$withdrawRequest->update([...])`.  
**Transaction-safe:** ✅ YES.

---

### A6. `ScreeningService::openRiskCase()` — `app/Services/ScreeningService.php`

**Has DB::transaction():** ✅ YES — wraps `RiskCase::create()`.  
**OutboxEvent insertion point:** Inside the closure, after `RiskCase::create(...)`.  
**Transaction-safe:** ✅ YES.

---

### A7. KYC approve/reject — `app/Http/Controllers/Api/Admin/KycController.php`

**Has DB::transaction():** ❌ NO — `approve()` and `reject()` call `$kycDocument->update()` then `$user->update()` and `UserNotification::create()` with no transaction boundary.  
**OutboxEvent insertion point:** Needs `DB::transaction()` added first; then write `OutboxEvent::create()` inside alongside `$kycDocument->update()`.  
**Transaction-safe:** ❌ UNSAFE — transaction must be added.

---

### A8. AuthController login/logout — `app/Http/Controllers/Api/AuthController.php`

**Has DB::transaction():** ❌ NO — `login()` creates a Sanctum token and calls `$this->trackSession()` (which calls `UserSession::create()`) without a transaction.  
**OutboxEvent for login.success:** Insert `OutboxEvent::create()` after `$this->trackSession()` in `login()`. No strict transaction required (session creation is best-effort), but it means login events could be missed on crash.  
**OutboxEvent for login.failure:** The failure path throws `ValidationException` before any DB write — no transaction needed. Add `OutboxEvent::create()` before the `throw`.  
**Transaction-safe:** ⚠️ BEST-EFFORT — login events are not inside a transaction, meaning crash between token creation and outbox write loses the event. This is acceptable for investigation telemetry but should be noted.

---

### A9. `WalletLedgerService::record()` — `app/Services/WalletLedgerService.php`

**Has DB::transaction():** ✅ YES — locks wallet with `lockForUpdate()`, updates balance, creates `WalletTransaction`.  
**Note:** The double-entry ledger bridge (`emitJournalEntry`) explicitly catches `\Throwable` and logs, so it does NOT roll back the wallet transaction on failure. This is by design but means ledger and wallet can diverge. Not a critical issue for M15 since `LedgerService::post()` has its own transaction.  
**OutboxEvent for wallet.credited/debited:** Insert `OutboxEvent::create()` inside the `DB::transaction` closure, after `WalletTransaction::create()`.  
**Transaction-safe:** ✅ YES.

---

## 3. Section B: Field Verification Table

Legend: **CONFIRMED** = migration + model `$fillable` both have it | **MIGRATION ONLY** = migration has it, missing from `$fillable` | **MISSING** = not in any migration

### orders table

| Field | Status | Notes |
|---|---|---|
| uuid | **CONFIRMED** | migration + `$fillable` |
| user_id | **CONFIRMED** | migration + `$fillable` |
| sell_amount | **CONFIRMED** | migration + `$fillable` |
| buy_amount | **CONFIRMED** | migration + `$fillable` |
| sell_currency_id | **CONFIRMED** | migration + `$fillable` |
| buy_currency_id | **CONFIRMED** | migration + `$fillable` |
| status | **CONFIRMED** | migration + `$fillable` |
| risk_status | **CONFIRMED** | migration + `$fillable` |
| rate | **CONFIRMED** | migration + `$fillable` |
| fee_amount | **CONFIRMED** | migration + `$fillable` |
| provider_id | **CONFIRMED** | migration + `$fillable` |
| provider_execution_id | **CONFIRMED** | migration + `$fillable` |
| idempotency_key | **CONFIRMED** | migration + `$fillable` |
| deposit_detected_at | **CONFIRMED** | migration + `$fillable` |
| deposit_confirmed_at | **CONFIRMED** | migration + `$fillable` |
| provider_executed_at | **CONFIRMED** | migration + `$fillable` |
| completed_at | **CONFIRMED** | migration + `$fillable` |

> All 17 required `orders` fields are **CONFIRMED**. The `Order` model `$fillable` is comprehensive.

---

### order_events table

| Field | Status | Notes |
|---|---|---|
| order_id | **CONFIRMED** | migration + `OrderEvent::create()` call site |
| from_status | **CONFIRMED** | migration (nullable) |
| to_status | **CONFIRMED** | migration |
| actor_type | **CONFIRMED** | migration |
| actor_id | **CONFIRMED** | migration (nullable) |
| reason | **CONFIRMED** | migration (nullable) |
| metadata | **CONFIRMED** | migration (nullable JSON) |

> All 7 required `order_events` fields are **CONFIRMED**.

---

### blockchain_deposits table

| Field | Status | Notes |
|---|---|---|
| order_id | **CONFIRMED** | migration + `$fillable` |
| tx_hash | **CONFIRMED** | migration + `$fillable` |
| network_identifier | **CONFIRMED** | migration + `$fillable` |
| currency_code | **CONFIRMED** | migration + `$fillable` |
| deposit_address | **CONFIRMED** | migration + `$fillable` |
| received_amount | **CONFIRMED** | migration + `$fillable` |
| expected_amount | **CONFIRMED** | migration + `$fillable` |
| amount_difference | **CONFIRMED** | migration + `$fillable` |
| confirmations | **CONFIRMED** | migration + `$fillable` |
| required_confirmations | **CONFIRMED** | migration + `$fillable` |
| status | **CONFIRMED** | migration + `$fillable` |
| raw_data | **CONFIRMED** | migration + `$fillable` |
| detected_at | **CONFIRMED** | migration + `$fillable` |
| confirmed_at | **CONFIRMED** | migration + `$fillable` |

> All required `blockchain_deposits` fields are **CONFIRMED**.

---

### blockchain_payouts table

| Field | Status | Notes |
|---|---|---|
| order_id | **CONFIRMED** | migration + `$fillable` |
| provider_execution_id | **CONFIRMED** | migration + `$fillable` (FK to provider_executions) |
| tx_hash | **CONFIRMED** | migration + `$fillable` |
| currency_code | **CONFIRMED** | migration + `$fillable` |
| network_identifier | **CONFIRMED** | migration + `$fillable` |
| payout_address | **CONFIRMED** | migration + `$fillable` |
| expected_address | **CONFIRMED** | migration + `$fillable` |
| expected_memo | **CONFIRMED** | migration + `$fillable` |
| received_amount | **CONFIRMED** | migration + `$fillable` |
| expected_amount | **CONFIRMED** | migration + `$fillable` |
| amount_difference | **CONFIRMED** | migration + `$fillable` |
| confirmations | **CONFIRMED** | migration + `$fillable` |
| required_confirmations | **CONFIRMED** | migration + `$fillable` |
| status | **CONFIRMED** | migration + `$fillable` |
| verification_notes | **CONFIRMED** | migration + `$fillable` |
| raw_data | **CONFIRMED** | migration + `$fillable` |
| detected_at | **CONFIRMED** | migration + `$fillable` |
| verified_at | **CONFIRMED** | migration + `$fillable` |

> All required `blockchain_payouts` fields are **CONFIRMED**.

---

### users table

| Field | Status | Notes |
|---|---|---|
| id | **CONFIRMED** | `$table->id()` |
| name | **CONFIRMED** | migration + `$fillable` |
| email | **CONFIRMED** | migration + `$fillable` |
| phone | **CONFIRMED** | migration + `$fillable` |
| country | **CONFIRMED** | migration + `$fillable` |
| status | **CONFIRMED** | migration (enum: active/suspended/banned/pending_activation) |
| kyc_status | **CONFIRMED** | migration (enum: none/pending/approved/rejected) + `$fillable` |
| email_verified_at | **CONFIRMED** | migration + `$fillable` |
| two_factor_enabled_at | **CONFIRMED** | migration + `$fillable` |
| referred_by | **CONFIRMED** | migration + `$fillable` |

> All 10 required `users` fields are **CONFIRMED**.

---

### user_sessions table

| Field | Status | Notes |
|---|---|---|
| user_id | **CONFIRMED** | migration (FK) |
| device | **CONFIRMED** | migration |
| ip_address | **CONFIRMED** | migration |
| last_active_at | **CONFIRMED** | migration |
| revoked_at | **CONFIRMED** | migration (nullable) |

> All 5 required `user_sessions` fields are **CONFIRMED**.

---

### outbox_events table

| Field | Status | Notes |
|---|---|---|
| event_id | **CONFIRMED** | migration + `$fillable` |
| event_type | **CONFIRMED** | migration + `$fillable` |
| payload | **CONFIRMED** | migration (JSON) + `$fillable` |
| published_at | **CONFIRMED** | migration + `$fillable` |
| attempts | **CONFIRMED** | migration + `$fillable` |
| last_error | **CONFIRMED** | migration + `$fillable` |

> All 6 required `outbox_events` fields are **CONFIRMED**.

---

### provider_executions table

| Field | Status | Notes |
|---|---|---|
| order_id | **CONFIRMED** | migration + `$fillable` |
| provider_id | **CONFIRMED** | migration + `$fillable` |
| provider_execution_id | **CONFIRMED** | migration + `$fillable` |
| status | **CONFIRMED** | migration (enum) |
| executed_sell_amount | **CONFIRMED** | migration + `$fillable` |
| executed_buy_amount | **CONFIRMED** | migration + `$fillable` |
| settlement_txid | **CONFIRMED** | migration + `$fillable` |
| raw_response | **CONFIRMED** | migration + `$fillable` |
| executed_at | **CONFIRMED** | migration + `$fillable` |

> All 9 required `provider_executions` fields are **CONFIRMED**.

---

### risk_cases table

| Field | Status | Notes |
|---|---|---|
| uuid | **CONFIRMED** | migration + `$fillable` |
| user_id | **CONFIRMED** | migration + `$fillable` |
| order_id | **CONFIRMED** | migration (nullable FK) + `$fillable` |
| reason | **CONFIRMED** | migration + `$fillable` |
| severity | **CONFIRMED** | migration (enum) + `$fillable` |
| status | **CONFIRMED** | migration (enum) + `$fillable` |
| reviewer_id | **CONFIRMED** | migration (nullable FK) + `$fillable` |
| notes | **CONFIRMED** | migration + `$fillable` |
| resolved_at | **CONFIRMED** | migration + `$fillable` |

> All 9 required `risk_cases` fields are **CONFIRMED**.

---

### screening_results table

| Field | Status | Notes |
|---|---|---|
| subject_type | **CONFIRMED** | migration |
| subject_id | **CONFIRMED** | migration |
| provider | **CONFIRMED** | migration |
| check_type | **CONFIRMED** | migration |
| result | **CONFIRMED** | migration (enum: clear/review/match/error) |
| risk_score | **CONFIRMED** | migration |
| raw_response | **CONFIRMED** | migration (JSON) |
| risk_case_id | **CONFIRMED** | migration (nullable FK) |
| screened_at | **CONFIRMED** | migration |

> All 9 required `screening_results` fields are **CONFIRMED**.  
> **Note:** The `ScreeningResult` model `$fillable` was not read; verify it includes all these fields before writing the publisher payload.

---

## 4. Section C: Status Enum Verification

All values taken directly from PHP code (models and migrations), not documentation.

### Order::STATUSES (17 values) — `app/Models/Order.php`

```
1.  awaiting_deposit
2.  deposit_detected
3.  deposit_confirmed
4.  risk_review
5.  provider_execution_pending
6.  provider_executed
7.  settlement_pending
8.  completed
9.  failed
10. cancelled
11. refund_pending
12. refunded
13. provider_hold          (M6)
14. amount_mismatch        (M9)
15. reconciliation_required (M10)
16. payout_pending         (M11)
17. payout_verified        (M11)
```

> Exactly 17 statuses confirmed. Matches the M15 data contract requirement.

### Order::TERMINAL_STATUSES

```
completed | failed | refunded
```

### Order::HOLD_STATUSES

```
provider_hold | amount_mismatch | reconciliation_required
```

### BlockchainDeposit statuses — `app/Models/BlockchainDeposit.php`

```
detected | confirming | confirmed | mismatch | overpaid | underpaid
```

Terminal: `confirmed | mismatch | overpaid | underpaid`

### BlockchainPayout statuses — `app/Models/BlockchainPayout.php`

```
pending | detected | confirming | verified | mismatch | amount_low | failed
```

Failed (requires reconciliation): `mismatch | amount_low | failed`

### ProviderExecution statuses — migration `2026_08_31_130000`

```
pending | executed | settlement_pending | completed | failed | cancelled
```

> The `ProviderExecution` model does not define a `STATUSES` constant — only the migration enum is authoritative.

### RiskCase statuses — `app/Models/RiskCase.php` + migration `2026_08_31_170000`

```
open | investigating | customer_contacted | escalated | cleared | rejected
```

Open (active): `open | investigating | customer_contacted | escalated`  
Resolved: `cleared | rejected`

### RiskCase severities — migration

```
low | medium | high | critical
```

### WithdrawRequest statuses — migration `2026_08_27_161630`

```
pending | approved | rejected | processing | completed
```

### DepositRequest statuses — migration `2026_08_27_161626`

```
pending | confirmed | rejected
```

---

## 5. Section D: OutboxEvent Insertion Map

| # | Event | File | Class | Method | Approx. Line | Existing Transaction? | Safe to Insert? |
|---|---|---|---|---|---|---|---|
| 1 | order.created | `app/Services/OrderService.php` | `OrderService` | `createFromQuote()` | ~85 (after `recordEvent()`, inside `DB::transaction` closure) | ✅ YES | ✅ YES |
| 2 | order.status_changed | `app/Services/OrderService.php` | `OrderService` | `transition()` | ~116 (after `recordEvent()`, inside `DB::transaction` closure) | ✅ YES | ✅ YES |
| 3 | deposit.detected | Via `OrderService::transition()` | same | same | same | ✅ YES | ✅ YES |
| 4 | deposit.confirmed | Via `OrderService::transition()` | same | same | same | ✅ YES | ✅ YES |
| 5 | withdrawal.submitted | `app/Http/Controllers/Api/WalletWithdrawalController.php` | `WalletWithdrawalController` | `submitWithdrawal()` | ~187 (after `WithdrawRequest::create()`) | ❌ NO | ⚠️ WRAP IN TX FIRST |
| 6 | withdrawal.approved | `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | `WithdrawRequestController` | `approve()` | Inside `DB::transaction`, after `$withdrawRequest->update()` | ✅ YES | ✅ YES |
| 7 | withdrawal.rejected | `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | `WithdrawRequestController` | `reject()` | Inside `DB::transaction`, after `$withdrawRequest->update()` | ✅ YES | ✅ YES |
| 8 | kyc.approved | `app/Http/Controllers/Api/Admin/KycController.php` | `KycController` | `approve()` | After `$kycDocument->update()` | ❌ NO | ⚠️ WRAP IN TX FIRST |
| 9 | kyc.rejected | `app/Http/Controllers/Api/Admin/KycController.php` | `KycController` | `reject()` | After `$kycDocument->update()` | ❌ NO | ⚠️ WRAP IN TX FIRST |
| 10 | risk_case.opened | `app/Services/ScreeningService.php` | `ScreeningService` | `openRiskCase()` | Inside `DB::transaction`, after `RiskCase::create()` | ✅ YES | ✅ YES |
| 11 | auth.login_success | `app/Http/Controllers/Api/AuthController.php` | `AuthController` | `login()` | After `$this->trackSession()` | ❌ NO | ⚠️ BEST-EFFORT only |
| 12 | auth.login_failure | `app/Http/Controllers/Api/AuthController.php` | `AuthController` | `login()` | Before `throw ValidationException` | ❌ NO | ⚠️ BEST-EFFORT only |

**Key recommendation:** Events 1–4 are the most critical for the AGIO investigation service. Add them all via `OrderService::transition()` (single insertion point covers all 15 transition types). Events 11–12 (auth) are optional for M15 — add them as best-effort writes outside any transaction.

---

## 6. Section E: Missing Migrations Checklist

| Field | Status | Evidence |
|---|---|---|
| `orders.created_from_ip` | **MISSING** | No migration references this column in `orders` or any ALTER TABLE on `orders` |
| `blockchain_deposits.from_address` | **MISSING** | Migration `2026_09_29_000003` only defines `deposit_address` (platform receives), not sender address |
| `users.phone_verified_at` | **MISSING** | `0001_01_01_000000` has only `email_verified_at`; no `phone_verified_at` exists |
| `users.account_type` | **MISSING** | No `account_type` on `users` (the `account_type` found in migrations is on `ledger_accounts`, not `users`) |
| `blockchain_deposits.block_number` | **MISSING** | Migration has tx_hash, confirmations, confirmed_at — no block_number column |
| `blockchain_payouts.block_number` | **MISSING** | Migration has tx_hash, confirmations, verified_at — no block_number column |
| `provider_executions.failure_reason` | **MISSING** | Migration only has `status` enum and `raw_response` — no structured failure_reason |
| `login_attempts` table | **MISSING** | Zero references in all migrations, models, or controllers — this table does not exist |

**All 8 items require new migrations for M17.**

---

## 7. Section F: RabbitMQ Readiness

### F1. AMQP/RabbitMQ composer package
**NOT PRESENT.**  
`composer.json` `require` section contains no AMQP library. Neither `vladimir-yuldashev/laravel-queue-rabbitmq` nor `php-amqplib/php-amqplib` appears anywhere. Installing one is a required M15 step.

**Recommendation:** Use `vladimir-yuldashev/laravel-queue-rabbitmq` for Laravel Queue integration, **plus** `php-amqplib/php-amqplib` directly for the publisher confirms pattern (the queue package does not expose confirms at the Laravel Queue API level). Both packages should be pinned to exact versions.

### F2. `config/rabbitmq.php`
**DOES NOT EXIST.** The config directory contains 20 files — none is `rabbitmq.php`. This file needs to be created as part of M15.

### F3. Docker Compose RabbitMQ service
**NOT PRESENT in `docker-compose.yml`** (or `docker-compose.prod.yml` or `docker-compose.monitoring.yml`).  
Current services: `db` (pg16), `db-replica-1`, `db-replica-2`, `redis`, `app`, `mailpit`, `frontend`.  
A `rabbitmq` service entry needs to be added to `docker-compose.yml`.

**Recommended Docker service:**
```yaml
rabbitmq:
  image: rabbitmq:3.13-management-alpine
  container_name: payment-exchange-rabbitmq
  ports:
    - "5672:5672"    # AMQP
    - "15672:15672"  # Management UI
  environment:
    RABBITMQ_DEFAULT_USER: ${RABBITMQ_USER:-guest}
    RABBITMQ_DEFAULT_PASS: ${RABBITMQ_PASS:-guest}
    RABBITMQ_DEFAULT_VHOST: ${RABBITMQ_VHOST:-/}
  volumes:
    - rabbitmq_data:/var/lib/rabbitmq
  healthcheck:
    test: ["CMD", "rabbitmq-diagnostics", "-q", "ping"]
    interval: 10s
    timeout: 10s
    retries: 10
  networks:
    - payment-exchange
```

### F4. Current queue driver
Default: `env('QUEUE_CONNECTION', 'database')` — `config/queue.php` line 15.  
In `docker-compose.yml`, the app environment sets `QUEUE_CONNECTION: redis`.  
So in Docker, the queue runs on Redis. **No RabbitMQ connection exists** in `config/queue.php`.

### F5. Existing queue connections beyond database/redis/sqs
Only `sync`, `database`, `beanstalkd`, `sqs`, `redis`, `deferred`, `background`, `failover`. No `rabbitmq` connection. All standard Laravel; none are AMQP.

---

## 8. Section G: Outbox Publisher Analysis

### G1. What `PublishOutboxEvents` currently does

**File:** `app/Console/Commands/PublishOutboxEvents.php`  
**Command signature:** `app:publish-outbox-events`  
**Description:** "Publish pending outbox events to Sentinel via EventBridge"

The command:
1. Fetches up to 50 `OutboxEvent` rows where `published_at IS NULL` and `attempts < 5`.
2. For each event, **the actual publish call is commented out** (`// $this->publishToEventBridge($event)`).
3. It immediately marks each event as `published_at = now()` and increments `attempts`, regardless of whether publishing succeeded.
4. On any exception, it increments `attempts` and logs the error.

**Critical gaps:**
- The command is a skeleton — the publish implementation is a placeholder comment.
- It marks events published before any publish actually happens (no publisher confirms).
- No RabbitMQ transport exists.

### G2. Scheduling
The command is **NOT scheduled** anywhere. `routes/console.php` schedules 11 jobs, none of which is `app:publish-outbox-events`. To be effective, it must either be scheduled (every minute, with `withoutOverlapping()`) or converted to a proper job dispatched by the scheduler.

### G3. What needs to change for RabbitMQ with publisher confirms

The command must be rewritten to:
1. Use `select ... for update skip locked` (PostgreSQL advisory lock or `DB::table('outbox_events')->lockForUpdate()`) to prevent concurrent workers from claiming the same event.
2. Connect to RabbitMQ via `php-amqplib` with `confirm_select()` to enable publisher confirms.
3. Publish the event to the configured exchange.
4. Call `wait_for_pending_acks()` and only on successful ACK mark `published_at = now()`.
5. On NACK or timeout, increment `attempts` and set `last_error` — do NOT mark `published_at`.
6. Be added to `routes/console.php` with `->everyMinute()->withoutOverlapping(1)`.

### G4. Race condition safety
**Currently UNSAFE.** The command does no row-level locking. Two concurrent executions (possible if cron fires before the previous run ends, or if Horizon runs the command as a job on multiple workers) will fetch and try to publish the same 50 events simultaneously.

**Fix:** Use `DB::table('outbox_events')->whereNull('published_at')->where('attempts', '<', 5)->limit(50)->lockForUpdate()->get()` inside a transaction, or use PostgreSQL's `SELECT ... FOR UPDATE SKIP LOCKED` to atomically claim a batch.

---

## 9. Section H: Internal API Readiness

### H1. `/api/internal/` route group
**DOES NOT EXIST.** `routes/api.php` has two top-level groups: `v1` (public + auth) and `v1/admin` (admin). No `/internal/` prefix, no service-to-service route group.

### H2. Service-to-service auth mechanism
**DOES NOT EXIST.** No API key middleware, no service token Sanctum ability, no `InternalAuth` class. The only auth in the app is Sanctum user tokens + the `admin` middleware for admin routes + HMAC signature verification for provider webhooks.

For M16, a new mechanism is needed. Recommendation: a dedicated Sanctum personal access token with `service:internal` ability, issued to the Python service and verified by a custom `auth.internal` middleware.

### H3. Existing controllers serving relevant data

| Data Domain | Controller | File Path |
|---|---|---|
| Orders | `AdminOrderController` | `app/Http/Controllers/Api/Admin/OrderController.php` |
| Wallets | `AdminWalletController` | `app/Http/Controllers/Api/Admin/WalletController.php` |
| Wallet transactions | `WalletController` | `app/Http/Controllers/Api/WalletController.php` |
| Risk cases | `AdminComplianceController` | `app/Http/Controllers/Api/Admin/ComplianceController.php` |
| Screening results | `AdminComplianceController` | same |
| Blockchain deposits | *(no dedicated controller)* | Surfaced via admin Order → `swapTimeline` endpoint |
| Blockchain payouts | *(no dedicated controller)* | Same |
| Provider executions | AdminOrderController → `execution()` | `app/Http/Controllers/Api/Admin/OrderController.php` |
| Ledger | *(no dedicated controller)* | LedgerService + WalletLedgerService not exposed via API |

The M16 internal API can reuse the data layer of these controllers but should NOT reuse the admin routes — it needs its own route group with its own auth guard.

### H4. Existing API Resources reusable for internal API

The following resources exist in `app/Http/Resources/` and are relevant to M16:

| Resource | Relevant For |
|---|---|
| `OrderResource.php` | Order summary payloads |
| `WalletResource.php` | Wallet balance |
| `WalletTransactionResource.php` | Wallet transaction history |
| `UserResource.php` | User profile |
| `KycDocumentResource.php` | KYC document info |
| `DepositRequestResource.php` | Fiat deposit context |
| `WithdrawRequestResource.php` | Withdrawal context |

These can be extended or cloned for internal API use. However, they may expose more fields than needed by the Python investigation service — consider creating lean internal-specific resources or using `->only()` to trim the output.

---

## 10. Section I: Test Coverage

### I1. Test directory structure
```
tests/
├── Feature/
│   ├── Blockchain/
│   │   └── TatumWebhookControllerTest.php
│   ├── TwoFactor/
│   │   ├── TwoFactorEnrollmentTest.php
│   │   ├── TwoFactorLoginTest.php
│   │   └── TwoFactorSecurityTest.php
│   ├── BackendArchitectureJobsTest.php
│   ├── ExampleTest.php
│   ├── ExchangeEstimateTest.php
│   ├── QuoteOrderFlowTest.php
│   ├── ReferralSystemTest.php
│   ├── SwapFailureTest.php
│   ├── SwapLifecycleTest.php
│   ├── SwapMinimalTest.php
│   └── WebhookTest.php
├── Unit/
│   ├── Blockchain/
│   │   ├── NormalizedTransactionTest.php
│   │   └── TatumBlockchainScannerTest.php
│   ├── ChangellyProviderTest.php
│   ├── ChangeNowProviderTest.php
│   ├── ExampleTest.php
│   ├── JurisdictionServiceTest.php
│   ├── LedgerServiceTest.php
│   ├── MultiProviderRouterTest.php
│   ├── OrderServiceTest.php
│   ├── ProviderAdapterFactoryTest.php
│   ├── QuoteServiceTest.php
│   └── SimpleSwapProviderTest.php
└── stress/
    └── [k6 stress tests]
```

**Total test file count:** 20 PHP test files (12 Feature, 8 Unit).

### I2. Tests for `OrderService::transition()`
**YES** — `tests/Unit/OrderServiceTest.php` covers:
- `test_deposit_detected_transition()`
- `test_deposit_confirmed_transition()`
- `test_invalid_transition_throws_exception()`
- `test_cancel_allowed_from_awaiting_deposit()`
- `test_cancel_not_allowed_after_deposit_detected()`
- `test_full_happy_path_transitions()` (7 steps end-to-end)
- `test_refund_flow()`

### I3. Tests for outbox event creation
**NO** — there are zero tests for `OutboxEvent` creation anywhere. No test verifies that events are written to the outbox when orders are created or transitioned. This is a test gap that M15 must fill.

### I4. Tests for `LedgerService` or `WalletLedgerService`
**YES for LedgerService** — `tests/Unit/LedgerServiceTest.php` has 10 tests covering:
- Balanced entry creation
- Unbalanced entry rejection
- Posting immutability
- Balance computation
- Negative balance rejection
- Reversal creation and double-reversal guard
- Hold placement and release
- Global balance invariant

**NO for WalletLedgerService** — no dedicated test file. `WalletLedgerService` is covered only implicitly through feature tests.

### I5. Overall test file count
**20 PHP test files** (excluding stress scenarios). The test suite is well above average for a Laravel project of this size, with solid coverage of the core domain.

---

## 11. Implementation Risk Assessment

### Risk 1 — Race Condition in OutboxEvent Publisher (HIGH)
**Problem:** `PublishOutboxEvents` has no `lockForUpdate()` or `SKIP LOCKED` guard. Two concurrent runs (possible with Horizon or if cron fires late) will double-publish the same events.  
**Mitigation:** Rewrite the publisher to use `DB::table('outbox_events')->lockForUpdate()` inside a transaction, or use PostgreSQL's native `SELECT FOR UPDATE SKIP LOCKED`. Add `->withoutOverlapping(1)` when scheduling.  
**Failure mode without fix:** Python consumer receives duplicate events; must have its own idempotency guard (`event_id` deduplication).

### Risk 2 — OutboxEvent Never Written (CRITICAL — blocks M15 entirely)
**Problem:** No code anywhere calls `OutboxEvent::create()`. The table and model exist, but zero insertion points are wired up. M15 cannot function until this is addressed.  
**Mitigation:** The insertion map in Section D provides exact file + method + line for all 10 event types. Work through them in dependency order: `OrderService::transition()` first (covers 15+ event types), then `ScreeningService::openRiskCase()`, then others.  
**Failure mode without fix:** RabbitMQ publisher has nothing to publish.

### Risk 3 — KYC Controller Not Transactional (MEDIUM)
**Problem:** `KycController::approve()` and `reject()` perform 2–3 separate DB writes without a transaction. A crash between writes leaves inconsistent state.  
**Mitigation:** Wrap each method body in `DB::transaction()` before adding the outbox event write.  
**Failure mode without fix:** `kycDocument.status = 'approved'` but `user.kyc_status` still `'pending'`. Investigation service sees contradictory data.

### Risk 4 — WithdrawRequest Not Transactional (MEDIUM)
**Problem:** `WalletWithdrawalController::submitWithdrawal()` checks balance then creates the `WithdrawRequest` without a transaction or row lock. Concurrent requests can result in two pending withdrawals exceeding the wallet balance.  
**Mitigation:** Wrap `WithdrawRequest::create()` in `DB::transaction()` with `Wallet::lockForUpdate()` before the balance check. This is also required before the outbox write.  
**Failure mode without fix:** Wallet overdraft + inconsistent `outbox_events` table (event written even if business record was never committed).

### Risk 5 — No RabbitMQ Package or Docker Service (HIGH — blocks M15)
**Problem:** No `php-amqplib` or `laravel-queue-rabbitmq` in `composer.json`. No `rabbitmq` service in `docker-compose.yml`. Local development cannot test the full publish→consume path.  
**Mitigation:** Add package, add Docker service, add `config/rabbitmq.php`, add `RABBITMQ_*` env vars to `.env.example` and `docker-compose.yml`. Do this as the first M15 step.  
**Failure mode without fix:** Publisher cannot connect. All M15 work is blocked.

### Risk 6 — 8 Missing Database Columns for M17 (MEDIUM)
**Problem:** The 8 fields listed in Section E are genuinely absent. The investigation data contract assumes they exist.  
**Mitigation:** Generate and run new migrations for each missing field before M17 event payloads reference them. The fields are additive (no existing columns change), so migrations are low-risk.  
**Most impactful missing fields for AGIO:** `blockchain_deposits.from_address` (critical for wallet screening), `users.account_type` (affects investigation classification), `login_attempts` table (required for login pattern analysis).

### Risk 7 — Publisher Marks Events Published Before Actual Send (HIGH)
**Problem:** The current `PublishOutboxEvents` stub sets `published_at = now()` before the actual publish call, not after confirmed delivery. If the publish fails silently, the event is lost permanently.  
**Mitigation:** Only set `published_at` after RabbitMQ publisher confirms (channel.wait_for_pending_acks()). Until confirmed, leave `published_at = null` and increment `attempts`.  
**Failure mode without fix:** Events are silently lost. The Python consumer never receives them. The audit trail is broken.

### Risk 8 — No Internal API Auth Mechanism (MEDIUM — blocks M16)
**Problem:** No `/api/internal/` routes and no service token guard. The Python investigation service has no authenticated channel to query Laravel.  
**Mitigation:** Create a new Sanctum token ability (`service:internal`), a `VerifyInternalServiceToken` middleware, and a new route group `Route::prefix('internal')->middleware('auth.internal')`. Issue a long-lived token to the Python service via an Artisan command.  
**Failure mode without fix:** M16 internal API endpoints cannot be secured. Either left wide open or completely blocked.

---

## Appendix: File Citations

| File | Purpose in This Report |
|---|---|
| `app/Services/OrderService.php` | Transaction boundary analysis, outbox insertion points |
| `app/Services/WalletLedgerService.php` | Transaction boundary analysis |
| `app/Services/LedgerService.php` | Transaction boundary analysis |
| `app/Services/ScreeningService.php` | openRiskCase transaction, insertion point |
| `app/Jobs/RecordBlockchainDeposit.php` | Deposit event analysis |
| `app/Http/Controllers/Api/AuthController.php` | Login event analysis |
| `app/Http/Controllers/Api/Admin/KycController.php` | KYC event analysis, missing transaction |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | Withdrawal event analysis |
| `app/Http/Controllers/Api/WalletWithdrawalController.php` | Missing transaction on withdrawal submission |
| `app/Console/Commands/PublishOutboxEvents.php` | Publisher analysis |
| `app/Models/Order.php` | Status enum verification, fillable fields |
| `app/Models/OutboxEvent.php` | Outbox model verification |
| `app/Models/BlockchainDeposit.php` | Status enum, fillable fields |
| `app/Models/BlockchainPayout.php` | Status enum, fillable fields |
| `app/Models/ProviderExecution.php` | Fillable fields verification |
| `app/Models/RiskCase.php` | Status enum, fillable fields |
| `app/Models/WithdrawRequest.php` | Fillable fields |
| `app/Models/DepositRequest.php` | Status enum |
| `app/Models/User.php` | Fillable fields |
| `database/migrations/0001_01_01_000000_create_users_table.php` | users + user_sessions schema |
| `database/migrations/2026_08_31_120000_create_orders_and_order_events_tables.php` | orders + order_events schema |
| `database/migrations/2026_08_31_130000_create_liquidity_providers_tables.php` | provider_executions schema |
| `database/migrations/2026_08_31_170000_create_compliance_tables.php` | risk_cases + screening_results schema |
| `database/migrations/2026_09_29_000002_add_m6_statuses_to_orders_table.php` | Adds hold statuses |
| `database/migrations/2026_09_29_000003_create_blockchain_deposits_table.php` | blockchain_deposits schema |
| `database/migrations/2026_09_29_000004_create_blockchain_payouts_table.php` | blockchain_payouts schema |
| `database/migrations/2026_09_29_000006_add_m11_payout_statuses_to_orders_table.php` | Adds payout statuses |
| `database/migrations/2026_10_18_181524_create_outbox_events_table.php` | outbox_events schema |
| `routes/api.php` | No internal route group confirmed |
| `routes/console.php` | PublishOutboxEvents not scheduled |
| `config/queue.php` | No RabbitMQ connection |
| `composer.json` | No AMQP package |
| `docker-compose.yml` | No RabbitMQ service |
| `tests/Unit/OrderServiceTest.php` | Test coverage confirmation |
| `tests/Unit/LedgerServiceTest.php` | Test coverage confirmation |
| `tests/Feature/QuoteOrderFlowTest.php` | Test coverage confirmation |
