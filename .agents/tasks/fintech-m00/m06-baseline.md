# FE-M06 Baseline Snapshot

Recorded before any FE-M06 implementation work begins.

**Date:** baseline capture run  
**Branch:** `fintechEngineeringIntegration`  
**Docker status at capture time:** Docker Desktop was not running. Test suite could not be executed via `docker exec`. Counts below are carried forward from the M05 post-implementation baseline (the last verified run).

---

## BASELINE TEST RESULTS

Docker was not running when this baseline was captured. The last confirmed test run is from the M05 post-implementation record in `.agents/tasks/fintech-m00/m05-baseline.md` and the FE-M05 report (`docs/fintech/milestone-reports/FE-M05-REPORT.md`).

| Metric | Value | Source |
|---|---|---|
| Total tests | **726** (pre-M05 count; +16 FE-M05 tests added = **742** post-M05) | m05-baseline.md + FE-M05-REPORT.md |
| Passed | 657 pre-M05 baseline; FE-M05 added 16 all-passing | m05-baseline.md |
| Failed (pre-existing) | 69 pre-M05; same 47 at end of M05 group-C implementation note | m05-baseline.md, m001-impl-c.md |
| Skipped | Not recorded separately; none noted | — |

**Notes on pre-existing failures (carry-forward from M05):**
- 47 failures are pre-existing and confirmed unchanged by M05 group-C note ("396 tests, 349 pass, 47 fail, same 47 as baseline, 0 new").
- Root causes: (a) `NoDirectBalanceUpdateTest` architecture guard (1 test — `WalletBalanceReader.php` not in baseline allowlist); (b) `DB::table('users')->insertGetId()` calls missing `username NOT NULL` column in test setUp methods (remaining failures).
- None of these failures were introduced by M04 or M05 work.

**Action required before first FE-M06 test run:** Start Docker Desktop and re-run `docker exec payment-exchange-app php artisan test --stop-on-failure` to get a live count. Record the result in this file or a companion note before writing any M06 code.

---

## EXISTING WEBHOOK CODE INVENTORY

| File | Purpose |
|---|---|
| `app/Http/Controllers/Webhooks/TatumWebhookController.php` | Receives Tatum address-transaction webhooks (`POST /api/v1/webhooks/tatum/{network}`); verifies HMAC-SHA512 signature, normalises the payload via `BlockchainScannerManager`, finds the matching order by deposit address, deduplicates by `(tx_hash, network)`, and dispatches `RecordBlockchainDeposit`. Does NOT persist deliveries to `webhook_events`. |
| `app/Http/Middleware/VerifyProviderWebhook.php` | Pre-controller middleware for provider (liquidity provider) webhooks; resolves the provider from the route, stores raw body and provider on the request attributes, verifies HMAC-SHA256 signature, and checks the replay-protection timestamp window. |
| `app/Jobs/ProcessWebhookEvent.php` | Processes a persisted `WebhookEvent` row idempotently; routes by event-type prefix (`execution.*`, `deposit.*`, `settlement.*`, `transaction.hold`) to the appropriate `OrderService` transition or `RecordBlockchainDeposit` dispatch. |

---

## EXISTING PROVIDER CODE INVENTORY

### `app/Exchange/` directory

| File | Purpose |
|---|---|
| `app/Exchange/LiquidityRouter.php` | Multi-provider quote fetching, order execution, status polling, settlement polling, circuit-breaker management, and provider-status normalisation. Central routing brain for all provider interactions. |
| `app/Exchange/ProviderAdapterFactory.php` | Maps provider identifier strings to adapter class instances; central registry for all provider adapters. |
| `app/Exchange/QuoteEngine.php` | Concurrent multi-provider quote fetching and best-quote selection logic. |
| `app/Exchange/Providers/ChangellyProvider.php` | Changelly exchange adapter implementing `LiquidityProviderInterface`; quote, execution, status polling, status map. |
| `app/Exchange/Providers/ChangeNowProvider.php` | ChangeNOW exchange adapter; quote, execution, status polling, status map; maps unknown statuses to `pending` (known gap, A26). |
| `app/Exchange/Providers/FixedFloatProvider.php` | FixedFloat exchange adapter; quote, execution, status polling, status map including `EMERGENCY -> provider_hold`. |
| `app/Exchange/Providers/SimpleSwapProvider.php` | SimpleSwap exchange adapter; quote, execution, status polling, status map. |
| `app/Exchange/Providers/SandboxProvider.php` | Development-only sandbox adapter; must be hard-gated in production (M06 requirement). |

### Blockchain scanner

| File | Purpose |
|---|---|
| `app/Services/Blockchain/BlockchainScannerManager.php` | Dispatches to network-specific scanners; normalises webhook payloads into `NormalizedTransaction` objects. |
| `app/Services/Blockchain/TatumBlockchainScanner.php` | Tatum API client and webhook normaliser for BTC, ETH, TRON, BSC, POLYGON, SOLANA; note: parses on-chain amounts via float at line 527 (gap A11/M06 target). |

### Key job files

| File | Purpose |
|---|---|
| `app/Jobs/RecordBlockchainDeposit.php` | Upserts `blockchain_deposits`, validates received amount vs expected (by amount only — not asset or network, gap A11), enforces per-network confirmation thresholds, drives Order state machine to `deposit_detected` / `deposit_confirmed`. |
| `app/Jobs/ExecuteProviderOrder.php` | Calls `LiquidityRouter::executeOrder` to send the order to a provider. |
| `app/Jobs/VerifyPayout.php` | Polls provider settlement status; uses provider's own status response rather than independent chain verification (gap A12). |
| `app/Jobs/SyncProviderStatuses.php` | Bulk-polls provider execution statuses for in-flight orders via `LiquidityRouter`. |

### Outbox service files

| File | Purpose |
|---|---|
| `app/Services/OutboxPublisherService.php` | RabbitMQ publisher; wraps php-amqplib; declares topology (exchanges, queues); publishes single envelopes or batches with publisher confirms (wait for ACK). |
| `app/Services/OutboxEventFactory.php` | Builds broker-independent event envelope arrays for all financial event types (order, deposit, payout, withdrawal, KYC, risk, user). |

---

## H3 SIGNATURE FIX STATUS

**Status: ALREADY APPLIED — YES**

The `ltrim` bug (finding H-7 / hotfix H3) has been fixed. The current code in `app/Http/Middleware/VerifyProviderWebhook.php` uses `str_starts_with` and `substr` for the `sha256=` prefix removal:

```php
// Strip "sha256=" prefix if present
if (str_starts_with($candidate, 'sha256=')) {
    $candidate = substr($candidate, strlen('sha256='));
}
```

This is the correct literal-prefix removal described in H3. The original `ltrim($candidate, 'sha256=')` character-set stripping is gone. The H3 fix is in the uncommitted group-B implementation (`m001-impl-b.md`), confirmed by direct file read.

The H3 group-B status note in the roadmap confirms: "H3 fixed (literal `sha256=` prefix only)." Tests: `tests/Feature/Hotfix/HotfixGroupBTest.php` (19 pass).

---

## WEBHOOK_EVENTS TABLE STATUS

**Status: ALREADY EXISTS — YES**

Path: `database/migrations/2026_08_31_150000_create_webhook_events_table.php`

The migration creates the `webhook_events` table with:
- `id`, `uuid` (unique)
- `provider_id` FK → `liquidity_providers`
- `provider_event_id` with unique `(provider_id, provider_event_id)` for idempotency
- `event_type`, `payload` (JSON), `raw_body` (text), `signature` (nullable)
- `order_id` FK → `orders` (nullable)
- Status enum: `received | processing | processed | ignored | failed`
- `attempt_count`, `last_error`, `processed_at`, timestamps
- Indexes on `(status, created_at)` and `event_type`

**Gap:** Tatum webhook deliveries are NOT persisted to `webhook_events` (confirmed in `TatumWebhookController.php` — no `WebhookEvent::create()` call). This is a known FE-M06 target (AT-M06-06: "every Tatum delivery persisted to `webhook_events`").

**No `provider_api_logs` table migration exists.** The roadmap instead plans a `provider_responses` table as an append-only evidence store (FE-M06 required change), which does not yet exist.

---

## START-GATE CHECK

FE-M06 start gates per roadmap section 3 and the FE-M06 milestone entry:

| Gate | Requirement | Status |
|---|---|---|
| G-1 | Owner approved FE-M00 and this milestone in writing | ⚠ NEEDS WRITTEN OWNER APPROVAL (per roadmap section 12 approval block) |
| G-2 | Predecessor milestones done and human-review gates cleared | ⚠ PARTIAL — FE-M05 is APPROVED (review-m05.md verdict: APPROVED). FE-M01 (money/registry) dependency is listed; check whether M01 is done. |
| G-3 | `NEEDS_VERIFICATION` items resolved in staging | ⚠ NOT DONE — several M06 NEEDS_VERIFICATION items (Tatum signature scheme, per-provider webhook headers, confirmation thresholds) unresolved. |
| G-4 | Fresh DB backup and restore test | ⚠ NOT DONE — M06 adds migrations; backup required before running them. |
| G-5 | Baseline test suite recorded (AT-QA-05) | ⚠ PARTIAL — Docker was down at capture time; this file records the last-known counts as the working baseline. |
| G-6 | M09a enforced and signed off (G3, INV-GATE-1) for any "yes" flag | ⚠ CONDITIONAL — `fintech.webhooks.verify_onchain` is marked "yes, when it changes crediting". M09a must be enforced before that flag goes live. Shadow-only M06 work (no crediting change) can proceed without G3. |
| G-7 | Guest Exchange regression green (AT-QA-08) | ⚠ CANNOT VERIFY — Docker down; last known result was 19/19 passing per FE-M05 report. |

**Direct M06 dependencies (roadmap section 2):**
- **M01** (Money and canonical asset registry) — required for asset/network gate in `RecordBlockchainDeposit` and Tatum controller (AT-M06-01, AT-M06-02, AT-M06-10)
- **M05** (Idempotency, durable workflows) — required for the `ReconcileProviderExecution` job and intent-row pattern (AT-PROV-03 to 06)

**Open decisions that affect M06 scope:**

| Decision | Detail |
|---|---|
| Q8 | Independent chain data source: Tatum REST first (proposed), owner must confirm |
| Q33 | Per-provider `findExecutionByClientReference` capability matrix; unsupported adapters go to human resolution |

**Hard blockers — none that stop ALL M06 work.** The two open decisions (Q8, Q33) block specific sub-tasks (independent verification, reconcile job per adapter) but not all M06 work. The INV-GATE-1 gate only applies to `fintech.webhooks.verify_onchain` when it changes crediting; shadow-mode M06 work is not blocked. Written owner approval (G-1) is required before any code ships.

**Risk R15** (provider cannot be queried by our reference) is acknowledged in the roadmap as requiring a human-resolution path; it does not block implementation, only scopes the adapter capability matrix.

---

## OPEN DECISIONS

| ID | Decision | Blocks in M06 | Owner |
|---|---|---|---|
| Q8 | Independent chain data source for deposit and payout verification (Tatum REST recommended) | AT-M06-08 payout verification from independent source | Engineering lead, finance |
| Q33 | Per-provider capability to look up execution by client reference; policy when unsupported | AT-PROV-03/04/05/06 — `ReconcileProviderExecution` job, adapter capability flags | Engineering lead |
| Q16 | (Implied by M06 scope) Which providers send webhooks vs polling-only | Affects whether `VerifyProviderWebhook` middleware needs new routes | Engineering lead |
| — | Tatum signature scheme: SHA-512 hex vs Base64 (A14, NEEDS_VERIFICATION) | AT-M06-04/05 — correct Tatum signature verification | Engineering lead |
| — | Per-provider webhook signature and timestamp headers for Changelly, SimpleSwap, FixedFloat, ChangeNOW (NEEDS_VERIFICATION) | AT-M06-04/05 | Engineering lead |
| — | Whether `confirmations ?? 1` default in `VerifyPayout.php` has been removed (needs code check) | AT-M06-07 | — |

**Two carry-over advisory issues from FE-M05 review (not blockers for M06 start):**
- R-01: `IdempotencyService::complete()` dead-code ternary — fix before activating `fintech.idempotency.enabled=true`
- R-02: `WorkflowEngine::start()` PENDING/RUNNING crash window — collapse into one transaction before activating `fintech.workflows.enabled=true`

**Key gaps M06 must close (from gap rows 6.x):**

| Gap row | Description | AT IDs |
|---|---|---|
| 6.1 | Deposit validated by amount only, not asset or network | AT-M06-01, AT-M06-02 |
| 6.2 | Missing-amount payload defaults to expected amount | AT-M06-03 |
| 6.3 | Tatum webhook deliveries not persisted to `webhook_events` | AT-M06-06 |
| 6.4 | Tatum signature scheme unverified; possible SHA-512 vs Base64 mismatch | AT-M06-04/05 |
| 6.5 | Missing confirmations treated as 1 (`confirmations ?? 1`) | AT-M06-07 |
| 6.6 | Payout verified only from provider's own status (not independent chain) | AT-M06-08 |
| 6.7 | HTTP fault handling: no central wrapper, breaker counters not atomic | AT-M06-09 |
| 6.8 | Raw on-chain integer units not stored; decimals taken from payload (float) | AT-M06-10 |
| 6.9 | Unknown execution outcome: no reconcile-before-retry (INV-PROV-1) | AT-PROV-03 to 06 |
| 6.10 | Unknown provider status maps to `pending` (ChangeNOW) instead of `reconciliation_required` | AT-PROV-08, AT-M06-13 |
| 6.11 | Sandbox provider not hard-gated in production | AT-M06-13 |
| 6.12 | `provider_responses` append-only evidence table does not exist | AT-M06-09 |
| 6.13 | `unmatched_deposits` table does not exist | AT-M06-03 |
| 6.14 | Logs contain API key in URL (SimpleSwap) | AT-M06-09 |
| 6.17 | INV-PROV-1: no `ReconcileProviderExecution` job or `client_reference` lookup | AT-PROV-01 to 06 |
