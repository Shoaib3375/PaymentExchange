# FE-M00 Investigation: Blockchain, Providers, Webhooks, Outbox, RabbitMQ, Redis

Scope: read-only. Repo `e:/laravel/payments/PaymentExchange`. No secrets printed; `.env*` values redacted.
Paths are relative to the repo root. Line numbers are from the files as read on this run.

Status vocabulary: IMPLEMENTED, PARTIALLY_IMPLEMENTED, MISSING, NEEDS_REFACTORING, NEEDS_VERIFICATION, NOT_APPLICABLE.

## 0. Corrections to prior note `.agents/tasks/blockchain-verify-investigation.md`

That note is stale. Verified against source:

- It says no Tatum or indexer integration exists. False now. `app/Services/Blockchain/TatumBlockchainScanner.php`, `BlockchainScannerManager.php`, `app/Http/Controllers/Webhooks/TatumWebhookController.php`, `app/Jobs/Blockchain/ScanPendingBlockchainDeposits.php`, `ReconcileBlockchainDeposits.php` and `tatum_webhook_subscriptions` exist, and are scheduled in `routes/console.php:64-81`.
- It says outbox `OutboxEvent::create()` is never called and the publisher is a stub. False now. `OutboxEvent::create` is called in `OrderService.php` (create and `transition()`), `WalletWithdrawalController`, `Admin/WithdrawRequestController`, `Admin/KycController`, `ScreeningService`, and `AuthController`. `PublishOutboxEvents` publishes to RabbitMQ through `OutboxPublisherService` (php-amqplib, publisher confirms). EventBridge is no longer used.
- Still true: payout verification uses the provider's own `getSettlementStatus()` response as its data source (`PayoutVerificationService.php` docblock, `VerifyPayout::fetchPayoutData` lines ~240-265). There is no on-chain payout lookup.
- Still true: the `RecordBlockchainDeposit` self-requeue has no upper bound (see F-06).

## 1. Architecture map (what exists)

Deposit detection paths:
1. Provider webhook: `POST /v1/webhooks/providers/{provider}` -> middleware `VerifyProviderWebhook` -> `Api/WebhookController::receive` -> `webhook_events` row -> `ProcessWebhookEvent` job -> `RecordBlockchainDeposit` job.
2. Tatum webhook: `POST /v1/webhooks/tatum/{network}` (throttle `tatum-webhook`, 300/min/IP, `AppServiceProvider.php:159`) -> `TatumWebhookController::receive` -> `RecordBlockchainDeposit` directly. No raw persistence.
3. Tatum polling: `ScanPendingBlockchainDeposits` (every 2 min), `ReconcileBlockchainDeposits` (every 10 min, includes a reorg guard).
4. Provider polling: `SyncProviderStatuses` (every minute). Monitors only `Order::monitorable()` statuses, which exclude `awaiting_deposit` (per prior note; `Order` model not re-read, NEEDS_VERIFICATION).

Payout path: provider status (webhook `settlement.*` or `SyncProviderStatuses` or `ExecuteProviderOrder`) -> `markSettlementPending` -> `VerifyPayout` -> `PayoutVerificationService` -> `blockchain_payouts` -> `complete()`.

Event path: `OrderService` and others write `outbox_events` in the business transaction -> `app:publish-outbox-events` (every minute) -> RabbitMQ exchange `agio.events` -> queue `agio.investigation` -> Python service `agio-investigation` (consumer side not reviewed here, see section 6).

Queues: `QUEUE_CONNECTION=redis` in `.env.docker:42`, `database` in `.env.example:48`. Horizon supervisors in `config/horizon.php`. Redis container runs `--maxmemory 256mb --maxmemory-policy allkeys-lru --appendonly yes` (`docker-compose.yml:75-95`).

## 2. Ranked unsafe patterns

### CRITICAL

**F-01. Deposit is accepted without checking asset or network against the order.**
- `RecordBlockchainDeposit.php:75-110` compares only `received_amount` with `orders.sell_amount`. `currencyCode` and `networkIdentifier` are stored (line 95) but never compared with `order->sellCurrency` / `order->sellNetwork`.
- `TatumWebhookController.php:87-90` finds the order by `deposit_address` alone. The route `{network}` and `tx->network` are not matched against the order's sell network. EVM addresses are identical across ETH, BSC and Polygon, so a deposit on the wrong chain or of the wrong token with the same numeric amount can drive the order to `deposit_confirmed` and then `ExecuteProviderOrder`.
- `TatumBlockchainScanner.php:468-478`: `isValidTokenContract` accepts any token whose symbol is not on the whitelist, and any network not in the registry. A worthless token with the right amount passes.
- `ProcessWebhookEvent::handleDeposit` (lines ~150-215) takes `currency`/`network` from the payload, falling back to the order, and is also unchecked.
- Impact: money can be "credited" for an asset that has no value. Violates "Do not identify different network representations of USDT as the same deposit asset".

**F-02. Deposit amount and confirmations are taken from the webhook or provider payload and never verified on-chain.**
- `RecordBlockchainDeposit` constructor args (`receivedAmount`, `confirmations`) come straight from `ProcessWebhookEvent` (`$payload['amount']`, `$payload['confirmations']`, lines ~170-190) or from the Tatum payload. A provider-signed or Tatum-signed claim is treated as chain truth.
- When `amount` is absent, `ProcessWebhookEvent` substitutes `$order->sell_amount` (`// Normalize received amount — if provider didn't include it, use expected`). That invents data: a webhook with no amount confirms a full-amount deposit.
- When no txid is present, `handleDeposit` calls `markDepositDetected(... 'WEBHOOK_NO_TXID' ...)`. Only detection, not confirmation, but still unevidenced.
- Provider webhook `deposit.confirmed` can reach `deposit_confirmed` with only a payload `confirmations` number.
- Required fix direction: re-fetch the transaction from an independent source (Tatum history or RPC) inside `RecordBlockchainDeposit` before any state change.

**F-03. Payout verification is circular.**
- `VerifyPayout.php:~240-265` builds `payoutData` from the same provider's `getSettlementStatus()` raw response. `PayoutVerificationService::verify` then checks that data against the order. The five checks (address, network, currency, amount, confirmations) compare the provider's claim to our order. They do not touch the chain.
- `confirmations` defaults to `1` when the provider does not return the field: `VerifyPayout.php:260` (`(int) ($raw['confirmations'] ?? 1)`). With BTC threshold 1 (`config/exchange.php`, per prior note, NEEDS_VERIFICATION of current value), a response with no confirmations field passes the confirmations check.
- Amount compare uses `decimal(30,8)` and `bcsub(...,8)` (`PayoutVerificationService::upsertPayoutRecord`). Tokens with 18 decimals lose precision (see F-09).
- Order is completed (`OrderService::complete`) on this basis. No independent evidence.

**F-04. Tatum webhook signature scheme does not match Tatum's documented scheme.**
- `TatumWebhookController.php:167` computes `hash_hmac('sha512', $rawBody, $secret)` (hex) and compares to the lower-cased header. Tatum's doc ([Authenticating Notification Webhooks](https://docs.tatum.io/docs/authenticating-notification-webhooks)) says `x-payload-hash` is the HMAC-SHA512 digest as a Base64 string, computed over the compact JSON of the body. Content was rephrased for compliance with licensing restrictions.
- Consequence: with a secret set (production), genuine Tatum deliveries are likely rejected with 401. Tests (`tests/Feature/Blockchain/TatumWebhookControllerTest.php:136`) sign with hex, so they validate the code against itself, not against Tatum. Deposits then rely on the polling path only. Status: NEEDS_VERIFICATION against a live/testnet Tatum delivery, but the code and docs disagree.
- When the secret is empty and the app is not production, validation is skipped and returns `true` (line 154). Only `app()->isProduction()` guards this; a staging environment with `APP_ENV=staging` accepts unsigned webhooks.
- The controller has no timestamp or replay protection and persists no raw body or event row.

**F-05. Redis eviction policy on a Redis that also holds the queue.**
- `docker-compose.yml:~82-86`: `--maxmemory-policy allkeys-lru`. `.env.docker:42` sets `QUEUE_CONNECTION=redis`, so queued jobs (`RecordBlockchainDeposit`, `VerifyPayout`, `ProcessWebhookEvent`, `ExecuteProviderOrder`) live in the same keyspace. Under memory pressure Redis may evict queue lists and reserved-job sorted sets. Evicted jobs are silently lost.
- Several flows depend on self-requeue chains with no durable fallback table: `RecordBlockchainDeposit` (line 173), `VerifyPayout` (lines 161, 223), `ExecuteProviderOrder` (lines 106, 145). A lost job stops the chain. Reconcile jobs only partly cover this (deposit side; the payout side is covered only by `RunSwapReconciliation`, not reviewed here, NEEDS_VERIFICATION).
- The same Redis holds API idempotency responses and locks (`IdempotencyKey.php`, `ExchangeService.php:61-96`), so eviction also drops idempotency state (F-11).

### HIGH

**F-06. Self-requeue loops use stale input and have no cap.**
- `RecordBlockchainDeposit.php:173-181` re-dispatches itself with the same `$this->confirmations` every 30 s while below the threshold. It never re-reads the chain, so the confirmation count cannot change. The loop runs forever until a different job (webhook or reconcile) records a higher count. Each duplicate webhook or reconcile dispatch starts another independent loop, so loops multiply.
- `VerifyPayout.php:161` (`handlePendingConfirmations`) and `:223` (`handleMissing`) call `static::dispatch()->delay(30)`. A new dispatch resets `attempts()`, so the `$tries = 20` cap (line 46) never fires on that path. `releaseOrFail` (line 276) is the only capped path.
- `ExecuteProviderOrder.php:106,145` re-dispatch without a cap or a terminal check on elapsed time.
- No unique-job lock (`ShouldBeUnique`) on any of these.

**F-07. Order provisioning is not crash-safe and can create duplicate provider transactions.**
- `ProvisionDepositAddress.php:90-135`: `createExecution` (external, non-idempotent POST `/v2/exchange` with no idempotency key, `ChangeNowProvider::createExecution`) then `order->update(provider_execution_id)` (line 102), then `getDepositInstructions` (external GET, line 111), then `order->update(deposit_address)` (line 121), then `ProviderExecution::firstOrCreate` (line 127).
- If `getDepositInstructions` throws (timeout, 5xx), the job retries (`$tries = 3`). `deposit_address` is still empty, so the guard at the top does not stop it, and `createExecution` is called again. Result: orphaned provider transactions, each with its own deposit address.
- If the process dies between line 102 and line 127, the order has a `provider_execution_id` but no `provider_executions` row. `SyncProviderStatuses::syncOrder` then logs "has no ProviderExecution — skipping" and `ExecuteProviderOrder` returns, so the order is never monitored.
- `OrderService::createFromQuote` (lines ~140-150) calls `dispatch_sync(ProvisionDepositAddress)` and, on any transient error, dispatches it again to the queue. Two code paths can race.
- Source: `OrderService.php` read at offset 90-220.

**F-08. Provider webhook middleware bugs and gaps.** `app/Http/Middleware/VerifyProviderWebhook.php`
- Line 111: `ltrim($candidate, 'sha256=')` treats the second argument as a character list. It strips any leading `s h a 2 5 6 =` characters, including leading hex characters `a`, `2`, `5`, `6`. A valid hex signature starting with one of those is corrupted and rejected. Roughly a quarter of valid signatures fail on the first character alone. The `preg_replace` on line 113 is the correct form but runs after the damage. Tests pass because `sha256=` is the stripped prefix and the sample digest used happens not to start with those characters (NEEDS_VERIFICATION by running `WebhookTest` with varied bodies).
- Timestamp: only checked from `X-Timestamp` / `X-Webhook-Timestamp`, and the signature does not cover the timestamp (HMAC is over the body only, line ~100). An attacker who captures one signed body can replay it with a fresh header. Replay is stopped only by the unique `(provider_id, provider_event_id)` key.
- Missing timestamp header: accepted in `local` and `testing`, rejected elsewhere (line 140). If the provider sends no timestamp, every production webhook is rejected. NEEDS_VERIFICATION per provider (ChangeNOW, Changelly, SimpleSwap, FixedFloat actual header names and signature algorithms are not implemented per provider; one generic scheme is assumed).
- `config/providers.php:157` defines `replay_window_seconds`. No code reads it.
- Sandbox bypass (lines 48-58): `PROVIDER_SANDBOX_ENABLED=true` with no secret skips signature and timestamp checks. Safe only if that flag is never set in production.
- Secrets come from config/env (`resolveWebhookSecret`, line ~152). No rotation support (single secret per provider).
- Only `X-Signature`, `X-Webhook-Signature`, `X-Signature-256` are tried. `providers.php` has `webhook_secret` only for `provider_a` and `changenow`. `changelly`, `simpleswap`, `fixedfloat` have no webhook secret key. With the empty-secret path `verifySignature` returns false, so those providers cannot deliver webhooks (NEEDS_VERIFICATION: whether they use webhooks at all or only polling).

**F-09. Precision loss in deposit and payout amounts.**
- `blockchain_deposits` / `blockchain_payouts` amounts are `decimal(30,8)` (migrations `2026_09_29_000003`, `...000004`), model casts `decimal:8`, and all bcmath calls use scale 8 (`RecordBlockchainDeposit.php:75,232`, `PayoutVerificationService`). ETH, BSC USDT, Polygon and any 18-decimal token have 10 more decimals than stored. The remainder is discarded silently. Tolerance logic is at scale 8.
- `TatumBlockchainScanner::normalizeAmountStr` (line ~527) converts scientific notation with `number_format((float) $amount, 8, ...)`, a PHP float, which is prohibited for money.
- `TatumBlockchainScanner.php:213` defaults decimals to 18 (9 for Solana) when `tokenMetadata.decimals` is missing, including for native BTC (8) and TRON (6) in the new webhook format. Config has `native_decimals` and per-token decimals (`config/tatum.php`), but this code path does not use them. Result for a raw-unit value: BTC amount off by 10 orders of magnitude. NEEDS_VERIFICATION whether Tatum's new-format `value` for BTC is raw units or decimal; either way the decimals come from the payload instead of trusted metadata.
- `BlockchainDeposit.php:~158` defines a global `bcabs()` function inside the model file. Works only if the model file is loaded before the function is called.

**F-10. Outbox relay can publish duplicates, never dead-letters, and loses status information.**
`app/Console/Commands/PublishOutboxEvents.php`
- Lines 24-33: `lockForUpdate()` runs inside a `DB::transaction` that returns immediately, so the row lock is released before publishing. Two overlapping runs can pick the same rows. The scheduler uses `withoutOverlapping(1)` (`routes/console.php:84-87`), a 1-minute mutex that expires, and `runInBackground()`. A run longer than a minute (30 s batch ACK wait plus connect) allows overlap. Duplicates are expected, but no consumer dedupe exists on the producer-side contract (see section 5).
- Lines 55-66: `attempts` is incremented on success as well as failure, so it does not mean "failed attempts". `published_at` is set only after broker ACK (good), but a crash between ACK and the DB update re-publishes.
- Query `where('attempts', '<', 5)` (line 27): after 5 failures the row is never selected again, never flagged, never alerted. There is no `failed` status, no DLQ at the DB level, no replay command, no metric. Silent loss from the relay.
- One failed batch increments `attempts` for all 100 rows, including rows that were not the cause (batch is all-or-nothing, one `last_error` shared).
- Ordering: `orderBy('created_at')` with no tiebreaker on `id`; ordering per aggregate is not guaranteed and not enforced.
- `OutboxEvent.php` fillable list has no aggregate id, schema version, correlation id, status or next-attempt time. Those fields exist only inside the JSON `payload` (`OutboxEventFactory::envelope`, lines ~200-215: `event_id`, `event_type`, `event_version`, `correlation_id`, `causation_id`, `entity.type`, `entity.id`). They are not queryable and not indexed. Migration `2026_10_18_181524` has: `event_id` (unique), `event_type`, `payload`, `published_at`, `attempts`, `last_error`, timestamps, index `(published_at, created_at)`.

**F-11. Idempotency state for money-affecting API calls is in Redis cache.**
- `app/Http/Middleware/IdempotencyKey.php` stores responses and in-flight locks with `Cache::put/add` (default TTL 24 h). `ExchangeService.php:61-96` stores idempotency to `exchange.id` in `Cache`. With `allkeys-lru` or a `CACHE_STORE` flush (`.env.example` uses `database`; `.env.docker` uses `redis`), a retry after eviction repeats the effect.
- `orders.idempotency_key` has a DB unique index (migration `2026_08_31_120000`), which is the real guard for order creation. The middleware key is hashed per user and is not the same value, so the DB guard only helps when the client sends `idempotency_key` in the body. NEEDS_VERIFICATION for withdrawal and wallet endpoints (not in scope for this file; flagged for the wallet investigator).
- Lock TTL 30 s while a request can run longer than 30 s (provider calls have a 10 s timeout, plus `dispatch_sync(ProvisionDepositAddress)`), so the lock can expire mid-request.

### MEDIUM

**F-12. Webhook ingestion for generic providers.** `app/Http/Controllers/Api/WebhookController.php`
- Raw body is persisted (`raw_body`, `payload`, `signature`) before processing, returns 200 immediately, dedupes with `(provider_id, provider_event_id)` unique key. IMPLEMENTED and sound as a base.
- Line ~53-57: if the payload has no `event_id`/`id`/`webhook_id`, the dedupe key is `sha256(rawBody)`. Identical retried bodies dedupe correctly. Two distinct events with identical bodies collapse to one. Low risk.
- `ProcessWebhookEvent::dispatch()` (line ~85) runs after the insert and outside any transaction. A crash between insert and dispatch leaves a `received` row that nothing re-dispatches. There is no sweeper that picks up stale `received` / `processing` / `failed` events. Only the admin route `POST admin/webhook-events/{id}/retry` (`Admin/WebhookEventController.php:67-81`) does. NEEDS_VERIFICATION whether `RunSwapReconciliation` or `DetectStuckSwaps` do this (not read).
- Webhook headers other than the signature are not stored. Provider IP is not stored.
- `webhook_events.provider_id` FK is `cascadeOnDelete()` (migration `2026_08_31_150000`): deleting a provider deletes its raw evidence. Violates "No cascade deletion for financial records" for evidence.
- No ordering control. `execution.failed` arriving after `execution.completed` is applied by arrival order. `canTransitionTo` guards illegal moves but not stale events (no provider event timestamp comparison).
- `ProcessWebhookEvent::failed()` handler is absent. After `$tries = 3` the row stays `failed` with `last_error` and no alert (`ProcessWebhookEvent.php:38-40,66-80`).
- Admin retry has no separate permission, reason, or maker-checker (route is under the `admin` group, `routes/api.php:319-321`; role granularity NEEDS_VERIFICATION).
- `handleDeposit` calls `markProcessed` right after dispatching `RecordBlockchainDeposit` (line ~215). If the queue push succeeds but the job later fails permanently, the webhook is marked processed. Evidence of failure lives only in `failed_jobs`.

**F-13. Tatum webhook controller lacks durable ingestion.** `TatumWebhookController.php`
- No `webhook_events` row, no raw body storage, no dedupe table. Idempotency relies on `blockchain_deposits (tx_hash, network_identifier)` unique plus the `firstOrNew` upsert. Two concurrent jobs for the same tx both see no row, both `save()`; one hits the unique constraint and the job retries (3 tries, 15 s backoff), acceptable but noisy. `firstOrNew` + `save()` has no `lockForUpdate`.
- Returns 200 for unsupported network, empty payload and unknown order (lines 62-90). If the order is not yet in `awaiting_deposit`/`deposit_detected` when the event arrives (for example the deposit lands after expiry, or the order is `amount_mismatch`), the evidence is dropped with only a log line. Funds received for a cancelled or expired order leave no database record.
- Only statuses `awaiting_deposit` and `deposit_detected` match (line 87-89). A second deposit to the same address after `deposit_confirmed`, or a top-up for an `amount_mismatch` order, is ignored.
- Response codes: 401 on bad signature is correct; everything else is 200.
- Log lines include addresses and amounts but no secrets.

**F-14. Reorg handling is partial.** `ReconcileBlockchainDeposits.php:195-260`
- Reorg guard looks back 2 hours and checks 20 deposits at most (`limit(20)`). After 2 hours, or past the first 20, nothing is rechecked.
- A tx that is not found at all is logged `critical` and counted, but the deposit status and order are not changed and no `ReconciliationCase` is opened (lines 212-220).
- Once the order has moved past `deposit_confirmed` (for example `provider_execution_pending`), the guard does nothing because the query filters `Order::TERMINAL_STATUSES` only on exclusion, but state rollback only occurs from `deposit_confirmed` (line ~240). The provider conversion may already have been triggered. No hold or reconciliation case is created.
- Confirmation thresholds are low for some networks (prior note: BTC 1, SOL 1), so a reorg after confirmation is plausible. NEEDS_VERIFICATION of current `config/exchange.php` values.

**F-15. Provider adapters: resilience.**
- Timeouts: IMPLEMENTED. `Http::...->timeout(timeout_ms/1000)` in ChangeNOW (`ChangeNowProvider.php` get/post helpers), Changelly (`rpc`, line ~455), SimpleSwap (lines ~445-473), FixedFloat (line ~547). `(int) (10000 / 1000)` yields 10 s. No separate connect timeout.
- Retries with backoff and jitter: MISSING. No `->retry(` anywhere under `app/` (grep). Retry exists only at queue-job level (fixed `$backoff`, no jitter): `ProvisionDepositAddress` (3 x 10 s), `ProcessWebhookEvent` (3 x 30 s), `ExecuteProviderOrder` (5 x 30 s), `RecordBlockchainDeposit` (3 x 15 s). No `$backoff` arrays, no jitter. Thundering-herd risk at recovery.
- `QuoteEngine.php:49,339` timeout of 8 s is enforced by polling Fibers with `usleep(1000)`, but PHP Fibers do not make `Http` calls concurrent; the doc comment itself admits (`QuoteEngine.php:~279`) that real async IO needs `Http::pool`. The 8 s check can only fire between fiber steps, so one slow call can still block the request for up to the HTTP timeout (10 s). NEEDS_VERIFICATION by test.
- Circuit breaker: PARTIALLY_IMPLEMENTED. State is stored in the DB on `liquidity_providers` (`circuit_open`, `circuit_open_until`, `consecutive_failures`, `degraded`). `LiquidityProvider.php:153-245` (`isRoutable`, `recordFailure`, `recordSuccess`), `scopeRoutable` at line 250. Problems:
  - `recordFailure()` reads `$this->consecutive_failures + 1` and writes it. Concurrent workers lose increments (no atomic `increment`, no lock).
  - Half-open is not real. After `circuit_open_until` passes, `isRoutable()` and `scopeRoutable()` reset the counter to 0 and fully reopen traffic. A single trial request is not used. A still-failing provider needs 5 new failures to trip again.
  - `scopeRoutable` runs an `UPDATE` as a side effect on every read of the scope (line ~253), so a read query path writes.
  - `recordFailure()` is called for `ProviderFatalException` in `SyncProviderStatuses.php:128-131` (invalid transaction ID etc.), which counts a business error as a health failure. `QuoteEngine` documents the opposite rule (`QuoteEngine.php:~643`).
  - `ExecuteProviderOrder.php:87` calls `recordFailure()` on any `\Throwable`, including local bugs.
  - Failure counts are per provider, not per endpoint, so a failing currency-sync call can open the circuit for order execution.
  - `isMonitorable()` correctly ignores the circuit for in-flight orders (`LiquidityProvider.php:~143`). Good.
- Non-idempotent writes: `createExecution` POSTs have no idempotency key or client reference (see F-07). Changelly/FixedFloat/SimpleSwap `createExecution` bodies were not individually reviewed here (NEEDS_VERIFICATION per adapter).
- Unknown provider statuses: `LiquidityRouter::normalizeProviderStatus` (lines 302-322) correctly maps unknown to `reconciliation_required`. But `ChangeNowProvider::mapStatus` (used by `getExecutionStatus` and `ExecuteProviderOrder`) maps unknown to `'pending'` (`?? 'pending'`), which silently waits forever. Two code paths, two behaviours.
- `SyncProviderStatuses.php:~160-170`: when `raw status` is null it calls `$adapter->getExecutionStatus()` a second time (second external call, and the second response overrides the first). Minor.
- `SyncProviderStatuses` is a single job that loops all monitorable orders sequentially, `$timeout = 120`, `$tries = 1`, and Redis queue `retry_after` default 90 s (`config/queue.php`, `REDIS_QUEUE_RETRY_AFTER`). Timeout 120 > retry_after 90: with the Redis driver the job can be handed to a second worker while the first still runs. `withoutOverlapping(5)` at schedule level reduces but does not remove this (`routes/console.php:~49`). Horizon queue timeouts are 60-120 s (`config/horizon.php`), NEEDS_VERIFICATION of the effective `retry_after` in the deployed env.
- Provider status polling: every order is polled every minute with no per-provider rate limit, no `last_polled_at`, no backoff for old orders. Scale risk.

**F-16. Evidence storage and redaction.**
- Stored: `provider_executions.raw_response` (JSON; `LiquidityRouter.php:230`, `ProvisionDepositAddress.php:~135`, `SyncProviderStatuses::applyStatus`), `provider_quotes.raw_response` (`QuoteEngine.php:619`), `webhook_events.raw_body/payload/signature`, `blockchain_deposits.raw_data`, `blockchain_payouts.raw_data`. Request bodies sent to providers are not stored. HTTP status, latency, request id and response headers are not stored.
- `SyncProviderStatuses::applyStatus` overwrites `provider_executions.raw_response` each time the status changes (`$execution->update([... 'raw_response' => $rawResponse])`). Earlier evidence is lost; there is no append-only response history.
- Redaction: no central redaction. `config/logging.php` has no redacting processor (only `PsrLogMessageProcessor`). `config/sentry.php:~83` scrubs some request-body keys for Sentry only. `ProviderException` carries the response body (`new ProviderException($message, IDENT, $data)`), and `TatumBlockchainScanner.php:412` logs `$response->body()` on subscription failure. Request headers (API keys) are not logged in code read, which is good. Webhook secrets are not logged. NEEDS_VERIFICATION whether `Log::error(... $e->getMessage())` could embed key material from Guzzle exceptions (Guzzle messages include the URL; SimpleSwap adds `api_key` as a query parameter per `config/providers.php` comment, so the key can appear in connection-error URLs and then in logs and Sentry).
- Raw evidence stored as JSON in PostgreSQL; `raw_body` is `text`, not hashed. No hash or signature of stored evidence for tamper detection.
- `payload` and `raw_body` both stored for webhooks: duplicated and may contain PII (emails, addresses).
- PII in outbox: `OutboxEventFactory::userLoginFailed` puts the attempted email and IP in the payload (lines ~177-190). It is sent to RabbitMQ and the investigation service. NEEDS_VERIFICATION against the data-minimisation requirements.

**F-17. Mock or sandbox code in the production path.**
- `app/Exchange/Providers/SandboxProvider.php` is registered in `ProviderAdapterFactory::ADAPTERS` (line 30). It returns `executed`/`completed` always and a fixed settlement result. It is gated by `providers.sandbox.enabled` (`assertEnabled`) and `liquidity_providers.status`. `LiquidityRouter.php:365-368` has a "legacy / sandbox fallback: first routable provider". If a `sandbox` row exists as `approved`/`production` and the flag is on, orders complete without any chain activity. NEEDS_VERIFICATION: seed data (`database/seeders/LiquidityProviderSeeder.php`) and production env flags.
- `app/Services/MarketService.php` contains hard-coded "curated baseline" market data (comments at lines ~28 and ~94). Display only, not in the financial path. Flagged for the pricing investigator.
- `scripts/fix-providers.php` exists in the repo root `scripts/` (not read). NEEDS_VERIFICATION.
- `tests/Concerns/StubsLiveProviders.php` is test-only. Fine.

### LOW

**F-18. RabbitMQ topology and consumers.** `app/Services/OutboxPublisherService.php`, `config/rabbitmq.php`
- Declared on every connect (idempotent): exchanges `agio.events` (topic, durable), `agio.dlx` (direct, durable), `agio.retry` (topic, durable); queues `agio.investigation` (DLX set, no `x-dead-letter-routing-key`, no max length, no delivery limit), `agio.dead_letters` (bound `#` to DLX), `agio.retry.60s` (TTL, dead-letters to `agio.events`).
- Publisher confirms are used (`confirm_select`, `wait_for_pending_acks`, lines 107 and 144). `mandatory` flag not set and there is no return handler, so an unroutable message is ACKed and dropped if no queue is bound. Currently `#` binding exists on `agio.investigation`, but if that queue is deleted the events vanish silently.
- Quorum queues are not used. Queues are classic durable. With one broker node (`docker-compose.yml:100-120`, single `rabbitmq:3.13-management-alpine`) there is no HA.
- Retry topology: `agio.retry` exchange and `agio.retry.60s` queue are declared but nothing in `app/` publishes to them. Retry/dead-letter handling is owned by the consumer (Python service). Whether it uses them is NEEDS_VERIFICATION (consumer not reviewed here; `agio-investigation/app/database/repositories/event_inbox_repository.py` suggests an inbox table for consumer-side dedupe).
- Messages carry `message_id = event_id` (line ~284). Good for consumer dedupe.
- Routing key = `event_type` (`order.status_changed` etc.), consistent with the topic exchange.
- Default credentials in config: `config/rabbitmq.php:7` default password literal and `docker-compose.yml:106` `${RABBITMQ_PASS:-agio_secret}`. Default vhost/user `agio`. Management port 15672 and AMQP 5672 are published on the host (`docker-compose.yml:109-110`) with no bind to localhost. Compose prod file not reviewed for overrides (NEEDS_VERIFICATION `docker-compose.prod.yml`).
- No supervisor program or Horizon job consumes RabbitMQ in this repo; `.docker/supervisor/supervisord.conf` runs php-fpm, nginx, horizon and `schedule:run` only. Note `schedule:run` is started with `autorestart=true startsecs=0` as a long-running program, but `schedule:run` exits after one pass; this relies on supervisor restarting it in a loop (about once a second, with restart back-off). Scheduler timing accuracy NEEDS_VERIFICATION (a `schedule:work` would be the usual choice). If the scheduler is late or starved, `PublishOutboxEvents`, `ReconcileBlockchainDeposits` and `SyncProviderStatuses` all slip.
- No metrics for outbox lag (unpublished count, oldest age), failed rows or queue depth of `agio.*`. `AppMetricsCollector.php` exposes provider circuit gauges and Horizon queue sizes, but nothing for the outbox (grep of `OutboxEvent` in `app/Metrics` found none; NEEDS_VERIFICATION).
- Outbox events are produced inside the DB transaction in `OrderService::transition` (correct pattern). In `AuthController.php:91-170` the outbox writes sit inside `try { ... } catch (\Throwable)`, apparently best-effort and not necessarily in a transaction with the business operation. Acceptable for login telemetry, but not for money events. Not verified line by line.
- Deposit and payout domain events exist in `OutboxEventFactory` (`depositDetected`, `depositConfirmed`, `depositMismatch`, `payoutVerified`; lines ~64-135) but have no callers (grep: no `OutboxEventFactory::deposit*` / `payout*` outside the factory). Deposit/payout facts reach the bus only indirectly through `order.status_changed`. No events for `provider.execution.*`, `webhook.received`, `reconciliation.*`, `blockchain_deposit.*`.

**F-19. Redis usage classification.**
- Source of truth for money in Redis: none found as a primary store. Money state is in PostgreSQL (`orders`, `blockchain_*`, `provider_executions`).
- Redis as queue (docker env): holds in-flight financial steps (F-05).
- Redis/cache as idempotency store: `IdempotencyKey.php`, `ExchangeService.php` (F-11).
- Redis/cache as locks: `IdempotencyKey` in-flight lock (`Cache::add`), `OperatorAlert` dedupe (`Cache::add`), `Schedule::withoutOverlapping` mutex (cache store). No `Cache::lock` or `Redis::` locks around wallet or order mutation; those use DB row locks (`OrderService::transition`, `lockForUpdate`). Good.
- Redis for metrics: `RequestMetrics.php:64` list `metrics:http:latency_samples`, Horizon queue-depth reads in `AppMetricsCollector.php`. Loss is harmless.
- Redis for 2FA challenges (`TwoFactorChallengeService`), rates and market cache (`ExchangeRateService`, `MarketService`). Cache only. But `ExchangeRateService` caches fiat and crypto rates for 60-300 s in Redis, and if quote snapshots depend on those, see the pricing investigator.
- `.env.example:48-50` uses `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`; `.env.docker` uses Redis. Behaviour (eviction, lock atomicity, `retry_after`) differs by environment, so tests on the `database` driver do not cover production Redis semantics.
- Redis has `appendonly yes`, which helps across restarts. Port 6379 is published on the host in compose (`docker-compose.yml:89`). Redis password is set in env files (value redacted here); auth enforcement in the container command is not shown (the `redis-server` command line has no `--requirepass`), NEEDS_VERIFICATION.

## 3. Feature inventory for this scope

| Feature | Status | Notes |
|---|---|---|
| Blockchain deposit record (`blockchain_deposits`) | PARTIALLY_IMPLEMENTED | Unique `(tx_hash, network_identifier)`. Cascade on order delete. 8-decimal storage. No asset check (F-01, F-09). |
| Blockchain payout record (`blockchain_payouts`) | PARTIALLY_IMPLEMENTED | Five check columns. Provider-sourced data only (F-03). `tx_hash` nullable inside a unique key. |
| `RecordBlockchainDeposit` | NEEDS_REFACTORING | F-01, F-02, F-06. |
| `ProcessWebhookEvent` | PARTIALLY_IMPLEMENTED | Idempotent status gate, no authoritative re-verification (F-02, F-12). |
| `SyncProviderStatuses` | PARTIALLY_IMPLEMENTED | Good reconciliation fallbacks. Single sequential job, misuses fatal errors as failures (F-15). |
| `VerifyPayout` | NEEDS_REFACTORING | F-03, F-06. |
| Independent on-chain deposit evidence | PARTIALLY_IMPLEMENTED | Tatum exists, but not used to verify (F-02, F-04). |
| Independent on-chain payout evidence | MISSING | |
| Webhook raw capture (providers) | IMPLEMENTED | `webhook_events.raw_body`. Cascade FK (F-12). |
| Webhook raw capture (Tatum) | MISSING | F-13. |
| Webhook signature verification | PARTIALLY_IMPLEMENTED | F-04, F-08. |
| Webhook timestamp/replay | PARTIALLY_IMPLEMENTED | Header not signed, replay window config unused (F-08). |
| Webhook dedupe | IMPLEMENTED (providers) / PARTIALLY_IMPLEMENTED (Tatum) | |
| Fast ack + async processing | IMPLEMENTED | |
| Stale `received` event sweeper | NEEDS_VERIFICATION | |
| Provider HTTP timeouts | IMPLEMENTED (code) | Consistency pass: the gap analysis (6.2) classifies this PARTIALLY_IMPLEMENTED because no test asserts a timeout and there is no connect timeout. |
| Retry with backoff + jitter | MISSING | F-15. |
| Circuit breaker | PARTIALLY_IMPLEMENTED | F-15. |
| Idempotent provider writes | MISSING | F-07. |
| Provider request/response evidence | PARTIALLY_IMPLEMENTED | Responses stored, overwritten, requests not stored (F-16). |
| Log/evidence redaction | MISSING | F-16. |
| Transactional outbox (write side) | IMPLEMENTED | In `OrderService::transition`. |
| Outbox relay | PARTIALLY_IMPLEMENTED | F-10. |
| Outbox DLQ, replay, status, monitoring | MISSING | F-10, F-18. |
| Outbox schema (aggregate id, version, correlation id as columns) | PARTIALLY_IMPLEMENTED | Only inside JSON. |
| RabbitMQ publisher confirms | IMPLEMENTED | |
| RabbitMQ DLX/retry topology | PARTIALLY_IMPLEMENTED | Declared, producer never uses retry; consumer unverified. |
| Consumer dedupe | NEEDS_VERIFICATION | Python inbox repo exists. |
| Redis usage separation | NEEDS_REFACTORING | F-05, F-11, F-19. |

## 4. Gap analysis (summary per gap)

| Gap | Current | Missing | Files | Tables | DB change | Risk | Recommended | Tests |
|---|---|---|---|---|---|---|---|---|
| G1 Asset/network match on deposit | Amount only | Asset id, network, contract check | `RecordBlockchainDeposit`, `TatumWebhookController`, `TatumBlockchainScanner` | `blockchain_deposits`, `orders` | add `asset_id`/`contract_address` columns; make the check a hard gate | Wrong-asset credit | Resolve expected asset from asset registry (FE-M01) and reject mismatches into `reconciliation_required` | Wrong token, wrong chain same address, unknown token symbol |
| G2 Independent verification | Trust payload | Re-fetch tx before state change | same plus new verifier | `blockchain_deposits` | evidence table | Forged or stale confirmations | Verify via second source (RPC or Tatum GET) in the job | Mock-free contract tests with recorded fixtures |
| G3 Payout evidence | Provider claim | On-chain lookup | `VerifyPayout`, `PayoutVerificationService` | `blockchain_payouts` | add source column | False completion | Chain lookup, keep provider data as secondary | Mismatch scenarios |
| G4 Tatum signature | Hex over raw | Base64 over compact JSON | `TatumWebhookController` | none | none | Webhooks rejected | Implement Tatum scheme, test against a recorded real delivery | Vector from Tatum docs |
| G5 Webhook durability for Tatum | Direct dispatch | Raw row + dedupe | new controller path | `webhook_events` (reuse with a Tatum provider row) | provider FK or new nullable source column | Lost evidence | Reuse `webhook_events`, do not create a duplicate table | Replay, duplicate, unknown order |
| G6 Retry/backoff/jitter | Job-level fixed backoff | HTTP retry with jitter, array backoff | adapters, jobs | none | none | Thundering herd | Central HTTP client wrapper | Fake HTTP 5xx/429 sequences |
| G7 Provisioning idempotency | Create then query | Persist intent before call; client reference | `ProvisionDepositAddress`, `OrderService` | `provider_executions` | `intent` state, unique `(order_id)` | Duplicate provider txs | Write `ProviderExecution` pending row first, reuse on retry | Crash-after-create test |
| G8 Outbox relay | Lock released early | Claim with status, DLQ, replay | `PublishOutboxEvents`, `OutboxEvent` | `outbox_events` | add `status`, `aggregate_type/id`, `schema_version`, `correlation_id`, `next_attempt_at`, `failed_at`; `failed` state instead of silent stop | Duplicate/lost events | Claim rows with `FOR UPDATE SKIP LOCKED` and hold until publish, or status claim | Concurrent relay test |
| G9 Redis separation | Single Redis, LRU | Separate queue Redis with `noeviction` | `docker-compose*.yml`, `config/*` | none | none | Lost jobs | Queue on `noeviction`, cache on LRU, or queue on DB | Config test |
| G10 Redaction | None | Central processor | `config/logging.php` | none | none | Secret leakage | Monolog processor + Guzzle URL scrub | Log tests |
| G11 Self-requeue | Unbounded | Cap, re-read source | three jobs | `blockchain_deposits` | `last_checked_at`, `check_count` | Runaway jobs | Move to scheduler sweep reading DB state | Loop-count tests |
| G12 Precision | scale 8 | Asset decimals | models, migrations, scanner | `blockchain_*` | widen scale or store minor units | Residual loss | Money value object from FE-M01 | 18-decimal vectors |

## 5. Outbox / consumer detail table

| Required field | Present? | Where |
|---|---|---|
| event id | yes | `outbox_events.event_id` unique; `payload.event_id` |
| event type | yes | column and payload |
| aggregate id | JSON only | `payload.entity.id` (uuid or reference) |
| aggregate type | JSON only | `payload.entity.type` |
| schema version | JSON only | `payload.event_version = '1.0'` |
| correlation id | JSON only, random per event | `payload.correlation_id = Str::uuid()` per envelope, so it does not correlate anything across events (`OutboxEventFactory.php` `envelope()`) |
| causation id | always null | `payload.causation_id` |
| retry count | partial | `attempts` (counts successes too) |
| status | no | derived from `published_at` |
| last error | yes | `last_error` |
| next attempt time | no | |
| DLQ | no (DB) / declared (RabbitMQ) | |
| replay | no | |
| monitoring | no | |
| ordering per aggregate | no | |

Consumer dedupe: the broker side sets `message_id`. The consumer code lives in `e:/laravel/payments/agio-investigation` and was only listed, not read in this pass. NEEDS_VERIFICATION.

## 6. Items not verified in this pass

- `config/exchange.php` current confirmation thresholds and tolerance values.
- `Order` model status constants, `scopeMonitorable`, `canTransitionTo` matrix.
- `RunSwapReconciliation`, `DetectStuckSwaps` coverage of stuck webhooks and payouts.
- Changelly, SimpleSwap, FixedFloat `createExecution` and webhook signature details.
- `docker-compose.prod.yml`, nginx rules for webhook paths, IP allow-listing, request size limits.
- The Python consumer, its dedupe, and its DLQ handling.
- Live behaviour of the Tatum webhook signature (F-04) and Tatum value units for native assets (F-09).
- Role/permission granularity of admin webhook retry and recovery actions.

## 7. External sources

- Tatum webhook HMAC: https://docs.tatum.io/docs/authenticating-notification-webhooks and https://docs.tatum.io/docs/notifications-tatum-ips-waf-and-hmac
