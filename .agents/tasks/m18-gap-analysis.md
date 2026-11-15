# M18 Gap Analysis — Blockchain Deposit Detection & Reconciliation

**Generated:** Investigation of files built in the previous session  
**Workspace:** `e:\laravel\payments\PaymentExchange`  
**Analyst:** Workflow audit step

---

## Executive Summary

The M18 skeleton is substantially built — the core abstractions, webhook pipeline, scheduling, and Docker environment are all in place. However, **six networks were specified and only four are production-ready in the scanner**; the two new networks (POLYGON and SOLANA) have only stub CHAIN_MAP entries with no token contracts, no network-specific normalization logic, and no Solana-specific handling at all.

The `NormalizedTransaction` DTO is the single largest structural gap: it is missing **seven of the fifteen required fields** from the spec. This propagates through every component that uses the DTO — the scanner, jobs, and controller all pass the truncated data to `RecordBlockchainDeposit`, which persists it without the missing fields. The reorg detection is log-only (no auto-action). There are zero dedicated M18 tests. No M18 documentation exists.

---

## Task-by-Task Findings

### M18.1 — Audit existing deposit architecture
**Status: DONE (prior session)**  
Evidence in `.agents/tasks/blockchain-verify-investigation.md` — pre-M18 audit confirmed deposit detection was entirely ChangeNOW-webhook-driven with no blockchain scanner.

---

### M18.2 — BlockchainScannerInterface and NormalizedTransaction DTO
**Status: PARTIAL — interface complete, DTO missing 7 of 15 spec fields**

**What is implemented:**  
`app/Contracts/Blockchain/BlockchainScannerInterface.php` — all four contract methods present: `subscribeAddress`, `unsubscribeAddress`, `getIncomingTransactions`, `normalizeWebhookPayload`, plus `name()`.

`app/Contracts/Blockchain/NormalizedTransaction.php` — readonly final class with a `deduplicationKey()` method. Deduplication uses `txHash + networkIdentifier + transferIndex` which matches the spec's `network + txHash + transferIndex`.

**What is missing / wrong in NormalizedTransaction:**

| Spec field | Implemented? | Notes |
|---|---|---|
| `network` | ❌ | Called `networkIdentifier` — acceptable alias, but not the spec canonical name |
| `txHash` | ✅ | Present |
| `transferIndex` | ✅ | Present |
| `fromAddress` | ✅ | Present |
| `toAddress` | ✅ | Present |
| `amount` | ✅ | Present |
| `assetSymbol` | ❌ | Called `currencyCode` — functional equivalent but not spec-named |
| `tokenContractOrMint` | ❌ | Called `contractAddress` — **missing Solana mint address semantics** |
| `tokenDecimals` | ❌ | **Completely absent** — not a field on the DTO |
| `blockNumberOrSlot` | ❌ | Called `blockHeight` (int) — Solana uses slot numbers, not block heights. `blockHeight` typed as `int` cannot represent a Solana slot (u64). |
| `blockHash` | ❌ | **Completely absent** — not a field on the DTO |
| `confirmations` | ✅ | Present |
| `timestamp` | ❌ | **Completely absent** — not a field on the DTO |
| `transactionType` | ❌ | **Completely absent** — not a field on the DTO |
| `isSuccessful` | ❌ | **Completely absent** — not a field on the DTO |

**Summary:** 7 of 15 spec fields are absent (`blockHash`, `timestamp`, `transactionType`, `isSuccessful`, `tokenDecimals`), or renamed in a way that loses semantics (`tokenContractOrMint` → `contractAddress` loses Solana mint identity, `blockNumberOrSlot` → `blockHeight` loses Solana slot). The DTO cannot be used for Solana SPL mint validation or for audit-trail timestamps without additions.

---

### M18.3 — Tatum API client and configuration
**Status: PARTIAL — client built for 4 networks, config present**

**What is implemented:**  
`app/Services/Blockchain/TatumBlockchainScanner.php` — HTTP client using Laravel's `Http` facade with `x-api-key` header, configurable timeout. Handles both new-format (`data`-wrapped) and legacy flat Tatum payloads. Uses correct v4 endpoints: `POST /v4/subscription`, `GET /v4/data/transactions`, `DELETE /v4/subscription/{id}`.

`config/tatum.php` — `api_key`, `webhook_secret`, `timeout_seconds`, `testnet` fields, all `.env`-driven. API key is set in `.env` (`t-6aeb05ae9b...`).

**What is missing / wrong:**

1. **No testnet URL branching** — `TatumBlockchainScanner::BASE_URL` is hardcoded to `'https://api.tatum.io'`. The `config('tatum.testnet')` flag exists but is never read by the scanner. Testnet and mainnet use the same base URL for Tatum v4, but testnet requires sending the correct test API key (already done) — however, the flag should be used to gate behavior (e.g., different confirmation thresholds, chain codes like `BTC_TEST`).

2. **No Tatum IP allowlist / whitelist middleware** — Tatum publishes a fixed set of webhook source IPs. The controller uses HMAC but does not IP-filter. `TATUM_WEBHOOK_SECRET` is empty in `.env`, so HMAC validation is currently disabled in the dev environment.

3. **Rate limiting** — `usleep(400_000)` in `ScanPendingBlockchainDeposits` is a hand-rolled sleep; no token-bucket or Redis-backed rate limiter guards the Tatum client itself.

---

### M18.4 — Six-network and token registry
**Status: PARTIAL — 4 networks complete, POLYGON and SOLANA missing token contracts**

**What is implemented:**  
`TatumBlockchainScanner::CHAIN_MAP`:
```php
'BTC'   => 'BTC',
'ETH'   => 'ETH',
'TRC20' => 'TRON', 'TRX' => 'TRON',
'BSC'   => 'BSC',  'BEP20' => 'BSC',
'MATIC' => 'MATIC',          // ← stub
'SOL'   => 'SOL',             // ← stub
```

`TOKEN_CONTRACTS`:
- ETH: USDT `0xdAC17F...`, USDC `0xA0b869...` ✅
- TRON: USDT `TR7NHq...`, USDC `TEkxiT...` ✅
- BSC: USDT `0x55d398...`, USDC `0x8AC76a...`, BUSD `0xe9e7CE...` ✅

**What is missing:**

| Network | Status | Missing |
|---|---|---|
| POLYGON | ❌ no token contracts | Must add: USDT `0xc2132D0D...`, USDC `0x3c499c54...`; chain key should be `POLYGON` not `MATIC` (Tatum v4 uses `'MATIC'` for the chain but the asset is now POL after migration — needs verification) |
| SOLANA | ❌ no token contracts | Must add SPL mint addresses: USDT `Es9vMF...`, USDC `EPjFWd...`; token validation via `isKnownTokenContract` works on contract string comparison and will silently accept any SPL mint because `CHAIN_MAP['SOL']` → `'SOL'` is not in `TOKEN_CONTRACTS` |

Additionally: `normalizeNetworkIdentifier()` in `TatumWebhookController` maps `'matic' → 'MATIC'` but the spec canonical identifier is `'POLYGON'`. This inconsistency means `resolveChain('POLYGON')` returns `null` (no `CHAIN_MAP['POLYGON']` key) — only `'MATIC'` maps. The routes/console references and any order with `network_identifier = 'POLYGON'` would silently fail.

---

### M18.5 — Tatum address subscription management
**Status: DONE**

`TatumBlockchainScanner::subscribeAddress()` creates both `INCOMING_NATIVE_TX` and `INCOMING_FUNGIBLE_TX` subscriptions — correct v4 subscription types (not the legacy `ADDRESS_TRANSACTION`). Returns fungible ID as canonical.

`BlockchainScannerManager::subscribeOrderAddress()` — idempotent (checks existing active subscription), upserts `TatumWebhookSubscription`, calls `markActive`/`markFailed`.

`cancelOrderSubscription()` — finds active subscriptions, calls `unsubscribeAddress`, marks cancelled.

**Minor gap:** `subscribeAddress()` returns the fungible subscription ID but silently discards the native subscription ID. If the fungible call fails but native succeeds, the stored ID is the native one but the model comment says "fungible is canonical." The native subscription is untracked in `tatum_webhook_subscriptions` and cannot be cancelled independently.

---

### M18.6 — Historical transaction polling
**Status: DONE**

`TatumBlockchainScanner::getIncomingTransactions()` — calls `GET /v4/data/transactions?chain=X&address=Y&transactionDirection=incoming`, normalizes each result, filters by `toAddress`, handles Tatum's two response formats.

`BlockchainScannerManager::pollTransactionHistory()` — wraps the scanner call, touches `last_polled_at`.

**Gap:** `normalizeHistoryItem()` uses a loop index as `transferIndex` (`$index++`). For multi-transfer transactions (a single EVM tx with multiple token transfer events), this index is position-in-the-page, not a stable per-tx transfer index. If Tatum returns the same transaction on two different poll calls with different surrounding items, the transferIndex will differ, breaking deduplication. The spec requires a stable instruction/event index, not a page-position index.

---

### M18.7 — Tatum webhook controller and HMAC authentication
**Status: PARTIAL — controller built, HMAC algorithm is wrong**

**What is implemented:**  
`app/Http/Controllers/Webhooks/TatumWebhookController.php` — route handler at `POST /api/v1/webhooks/tatum/{network}`, normalizes payload, finds order by deposit address, dispatches `RecordBlockchainDeposit`, updates `last_polled_at`. Returns 200 always (correct — Tatum retries on non-200).

**What is wrong:**

1. **Wrong HMAC algorithm.** The controller comment says "HMAC-SHA256" but the code computes:
   ```php
   $expected = hash_hmac('sha512', $rawBody, $secret);
   ```
   Tatum v4 uses HMAC-SHA512 (the header is `x-payload-hash`). The algorithm is actually correct in the code (`sha512`) but the docblock says `sha256` and the method description says "HMAC-SHA256 header." The constant `X-Tatum-Signature` in the header fallback chain is the old v3 header name. The primary header should be `x-payload-hash` for v4 (which it is — it's listed first). This is functional but confusingly documented.

2. **`TATUM_WEBHOOK_SECRET` is empty in `.env`** — signature validation is currently skipped with a `Log::warning`. In the dev/testnet environment this is acceptable, but it must be set before any production use.

3. **`SUPPORTED_NETWORKS` in the controller does not include `polygon`** — only `['btc', 'eth', 'trc20', 'trx', 'bsc', 'bep20', 'matic', 'sol']`. The route uses `{network}` = `matic`, not `polygon`, so this is internally consistent but conflicts with spec canonical `POLYGON`.

4. **`RecordBlockchainDeposit` dispatch loses 7 fields** — because `NormalizedTransaction` is missing `blockHash`, `timestamp`, `transactionType`, `isSuccessful`, `tokenDecimals`, the controller cannot pass those fields through even if it wanted to.

---

### M18.8 — Webhook subscription migration and model
**Status: DONE**

`database/migrations/2026_11_01_000001_create_tatum_webhook_subscriptions_table.php` — creates `tatum_webhook_subscriptions` with all required columns, appropriate indexes, unique constraint on `(order_id, network_identifier)`.

`app/Models/TatumWebhookSubscription.php` — status constants, `markActive`/`markFailed`/`markCancelled`/`touchPolled`, `isActive()`, `order()` BelongsTo.

No gaps found here.

---

### M18.9 — ScanPendingBlockchainDeposits job
**Status: DONE**

`app/Jobs/Blockchain/ScanPendingBlockchainDeposits.php` — scheduled every 2 minutes (confirmed in `routes/console.php`). Handles three cases: no subscription → subscribe + bootstrap poll; failed subscription → retry; active subscription → bootstrap poll if stale (5-min window). Batch size 50, per-order try/catch, 400ms sleep between API calls.

**Minor gaps:**
- The `STATUS_FAILED` retry branch increments the failure counter implicitly via `subscribeOrderAddress` → `markFailed`, but the condition `$existing->failure_count < 10` reads the stale `$existing` fetched earlier; if `subscribeOrderAddress` internally calls `firstOrCreate` it returns the same stale record. This is a minor data-freshness issue, not a critical bug.
- The `dispatchFoundTransactions()` loop dispatches `RecordBlockchainDeposit` with the truncated `NormalizedTransaction` fields (M18.2 gap propagation).

---

### M18.10 — ReconcileBlockchainDeposits job
**Status: DONE**

`app/Jobs/Blockchain/ReconcileBlockchainDeposits.php` — scheduled every 10 minutes. Three scopes: stuck `awaiting_deposit` orders (>10 min, no deposit record), stuck `deposit_detected` orders (>15 min), reorg guard (confirmed deposits in last 2 hours). 500ms sleep, MIN_REPOLL_MINUTES=8 to avoid overlap with ScanPendingBlockchainDeposits.

**Gap:** See M18.11 — the reorg guard is log-only.

---

### M18.11 — Blockchain reorganization and finality detection
**Status: PARTIAL — detection present, remediation absent**

**What is implemented:**  
`ReconcileBlockchainDeposits::checkReorgs()` — queries `blockchain_deposits` with `status = confirmed` in the last 2 hours for non-terminal orders, re-polls transaction history, compares `tx->confirmations` against `deposit->required_confirmations`. If confirmations dropped below threshold, emits `Log::critical(... "REORG DETECTED ...")`.

**What is missing:**
1. **No automatic status regression.** When a reorg is detected, the deposit status is not changed (still `confirmed`) and the order is not rolled back. The log says "Manual review required" — but there is no admin notification, no alert, no auto-downgrade to `confirming`. This is explicitly acknowledged in the comment "we don't auto-reverse — too risky — but we alert" — but there is no actual alert beyond a log line (no Slack/email/event).

2. **No `blockHash` tracking.** Proper reorg detection requires storing the `blockHash` at confirmation time and comparing it against a later re-poll. Confirmation-count comparison alone will miss reorganizations where a different block at the same height now has more confirmations. The `blockHash` field is absent from `NormalizedTransaction` (M18.2 gap) and from `BlockchainDeposit`.

3. **No network-specific finality rules.** BTC has probabilistic finality (6 confs ≈ final). ETH post-Merge has deterministic finality (2 epochs = 64 blocks). Solana has commitment levels (`finalized` slot). TRON has solidification. The `required_confirmations` thresholds in `config/exchange.php` are set (BTC=1, ETH=12, TRC20=20, MATIC=128, SOL=1) but there is no code that distinguishes the different finality models or queries Tatum for finalized-slot confirmation (Solana-specific).

---

### M18.12 — Queue and scheduler integration
**Status: DONE**

`routes/console.php`:
```php
Schedule::job(new ScanPendingBlockchainDeposits)->everyTwoMinutes()->withoutOverlapping(3);
Schedule::job(new ReconcileBlockchainDeposits)->everyTenMinutes()->withoutOverlapping(9);
```
Frequencies match the spec exactly. `withoutOverlapping` guards configured. Healthchecks.io dead-man's switch stub present (`HEALTHCHECKS_SCAN_DEPOSITS_URL`).

Queue connection is Redis (confirmed in `.env` and `docker-compose.yml`). Both jobs implement `ShouldQueue`. No gaps.

---

### M18.13 — Docker, environment and ngrok configuration
**Status: DONE**

`docker-compose.yml` — `app` service includes all required Tatum env vars:
```yaml
TATUM_API_KEY: ${TATUM_API_KEY}
TATUM_WEBHOOK_SECRET: ${TATUM_WEBHOOK_SECRET:-}
TATUM_TIMEOUT_SECONDS: ${TATUM_TIMEOUT_SECONDS:-10}
TATUM_TESTNET: ${TATUM_TESTNET:-true}
```

`.env` — testnet API key is set (`t-6aeb05ae9b55e7642a7a6c84-de5acf355a88401c89a23805`), `TATUM_TESTNET=true`.

`APP_URL` in `.env` and `docker-compose.yml` is set to the ngrok tunnel (`https://digitinervate-meltable-bernarda.ngrok-free.dev`), which means `BlockchainScannerManager::webhookUrl()` will construct correct externally-routable webhook URLs for Tatum to call back.

**Minor gaps:**
- `TATUM_WEBHOOK_SECRET` is empty — Tatum webhooks arrive unsigned in the current setup. Acceptable for testnet development, not production.
- `HEALTHCHECKS_SCAN_DEPOSITS_URL` is empty — dead-man's switch not configured.
- No `docker-compose.yml` service for a dedicated queue worker (`php artisan queue:work`). The `app` service runs the HTTP server; without a separate worker service, queued jobs may not be processed unless a worker is started manually inside the container. (Other jobs like `RecordBlockchainDeposit` also depend on this.)

---

### M18.14 — Unit and feature testing
**Status: MISSING**

A search across `tests/` for `TatumWebhook`, `TatumBlockchain`, `BlockchainScanner`, and `NormalizedTransaction` found **zero matches**.

The only M18-adjacent test coverage is in existing files:
- `tests/Feature/SwapFailureTest.php` — tests `RecordBlockchainDeposit` idempotency and duplicate detection (M9-era), not the M18 Tatum scanner.
- `tests/Feature/SwapLifecycleTest.php` — tests order flow through deposit states, not Tatum-specific.

**Completely absent:**
- Unit tests for `TatumBlockchainScanner` (new-format payload normalization, legacy-format normalization, Solana, POLYGON, unknown token contract rejection)
- Unit tests for `NormalizedTransaction` deduplication key
- Feature tests for `TatumWebhookController` (HMAC validation, network routing, duplicate idempotency)
- Unit tests for `ScanPendingBlockchainDeposits` and `ReconcileBlockchainDeposits`
- Tests for reorg detection logic

---

### M18.15 — Six-network testnet verification
**Status: MISSING**

No testnet verification has been performed. The Tatum testnet key is configured but:
- POLYGON (MATIC testnet) chain support is a stub with no token contracts.
- SOLANA devnet SPL handling is absent.
- No test addresses, no test transaction hashes, no recorded verification results.

---

### M18.16 — Documentation and security audit
**Status: MISSING**

No M18-specific documentation exists in `docs/`. The `docs/` folder contains Docker guides, frontend specs, and admin UI notes — nothing describing the blockchain deposit system architecture, the six-network integration, or the Tatum webhook contract.

No security audit has been performed. Known security issues to address before production:
1. `TATUM_WEBHOOK_SECRET` must be set — currently empty.
2. HMAC validation docblock says SHA-256 but code uses SHA-512 — confusing, should align docs to code.
3. No Tatum IP allowlist middleware — any host can reach the webhook endpoint if HMAC secret is empty.

---

## Consolidated Gap Table

| Task | Status | Severity | Summary |
|---|---|---|---|
| M18.1 | ✅ DONE | — | Prior audit complete |
| M18.2 | ⚠️ PARTIAL | **HIGH** | NormalizedTransaction missing 7 fields: blockHash, timestamp, transactionType, isSuccessful, tokenDecimals, blockNumberOrSlot semantics wrong for Solana |
| M18.3 | ⚠️ PARTIAL | LOW | Client functional; testnet flag unused; HMAC secret empty |
| M18.4 | ⚠️ PARTIAL | **HIGH** | POLYGON: no token contracts, wrong canonical network ID; SOLANA: no SPL mints, no validation |
| M18.5 | ✅ DONE | — | Subscription management complete; minor: native sub ID untracked |
| M18.6 | ⚠️ PARTIAL | MEDIUM | transferIndex uses page-position, not stable per-tx event index |
| M18.7 | ⚠️ PARTIAL | MEDIUM | HMAC docblock incorrect; webhook secret empty; `POLYGON` network not wired |
| M18.8 | ✅ DONE | — | Migration and model complete |
| M18.9 | ✅ DONE | — | Job functional; inherits M18.2 truncation |
| M18.10 | ✅ DONE | — | Job functional; inherits M18.2 truncation |
| M18.11 | ⚠️ PARTIAL | **HIGH** | Reorg detected but not acted on; no blockHash tracking; no Solana finality/commitment logic |
| M18.12 | ✅ DONE | — | Scheduler correct; no queue worker service in docker-compose |
| M18.13 | ✅ DONE | — | Docker/env wired; webhook secret empty |
| M18.14 | ❌ MISSING | **HIGH** | Zero M18-specific tests |
| M18.15 | ❌ MISSING | HIGH | No testnet verification performed |
| M18.16 | ❌ MISSING | MEDIUM | No M18 docs; no security audit |

---

## Prioritized Fix Recommendations

### Priority 1 — Structural (must fix before any real transaction flows)

**1a. Extend NormalizedTransaction DTO** (`app/Contracts/Blockchain/NormalizedTransaction.php`)
Add missing fields: `blockHash`, `timestamp`, `transactionType`, `isSuccessful`, `tokenDecimals`. Rename or alias `blockHeight` → `blockNumberOrSlot` (keep `int` but document it holds a Solana slot for SOL). Update all constructor call sites in `TatumBlockchainScanner` (both normalizers + `normalizeHistoryItem`).

**1b. Add POLYGON and SOLANA to TOKEN_CONTRACTS** (`TatumBlockchainScanner.php`)
```php
'POLYGON' => [   // Tatum chain code needs verification: 'MATIC' or 'POLYGON'
    'USDT' => '0xc2132D0D08c93fdFa562008D7c0a3FF7150A2111',  // PoS USDT
    'USDC' => '0x3c499c542cEF5E3811e1192ce70d8cC03d5c3359',  // native USDC PoS
],
'SOL' => [
    'USDT' => 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB',
    'USDC' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
],
```
Fix `normalizeNetworkIdentifier()` in `TatumWebhookController` and `CHAIN_MAP` to use `'POLYGON'` as the canonical key (or add it as an alias alongside `'MATIC'`).

**1c. Solana-specific normalization** (`TatumBlockchainScanner.php`)
Add a Solana branch in `normalizeNewFormatPayload` / `normalizeHistoryItem` that:
- Uses `slot` (not `blockNumber`) as `blockNumberOrSlot`
- Validates SPL token via mint address (not EVM contract)
- Extracts instruction/transfer-event index as `transferIndex` (not page-position `$index++`)
- Records commitment level in `transactionType` or via `isSuccessful` check

### Priority 2 — Correctness (should fix before testnet verification)

**2a. Fix `transferIndex` stability in `normalizeHistoryItem`**
Use the item's own log/event index from the Tatum response instead of the PHP loop counter. For EVM chains: `$item['logIndex'] ?? $item['transferIndex'] ?? $index`. For Solana: `$item['instructionIndex'] ?? $item['innerInstructionIndex'] ?? $index`.

**2b. Fix HMAC docblock** — align the comment in `verifySignature()` to say SHA-512 (not SHA-256). Confirm `x-payload-hash` is the correct Tatum v4 header (it is in the current code — just clean up the misleading comment).

**2c. Set TATUM_WEBHOOK_SECRET** — generate a secret in the Tatum dashboard and add it to `.env` and `.env.docker`. Until this is set, any host can send fake webhooks (the controller only warns, does not reject, in non-production).

**2d. Reorg remediation** — in `checkReorgs()`, when `confirmations < required_confirmations`, update `BlockchainDeposit.status` from `confirmed` back to `confirming` and fire an operator alert via `OperatorAlert` (already a singleton in `AppServiceProvider`).

### Priority 3 — Testing and documentation (required for DoD)

**3a. Write unit tests for `TatumBlockchainScanner`** — new-format and legacy payload normalization, token contract validation, Solana mint validation, unknown contract rejection, `rawToDecimal` edge cases.

**3b. Write feature tests for `TatumWebhookController`** — valid HMAC → 200 + job dispatched; invalid HMAC → 401; unsupported network → 200 (no job); no matching order → 200 (no job); duplicate tx already confirmed → 200 (no job).

**3c. Write feature tests for `ScanPendingBlockchainDeposits`** — subscription creation on first run; bootstrap poll when stale; subscription retry on failure; no double-poll when recent.

**3d. Write `docs/m18-blockchain-scanner.md`** — architecture overview, six-network support table, Tatum webhook flow, environment variable reference, testnet setup guide.

**3e. Testnet end-to-end verification** — send test deposits on all six testnets, confirm webhook receipt → job dispatch → BlockchainDeposit record creation → order state transition.

---

## Evidence Index

| File | Relevance |
|---|---|
| `app/Contracts/Blockchain/NormalizedTransaction.php` | DTO — missing 7 spec fields |
| `app/Contracts/Blockchain/BlockchainScannerInterface.php` | Interface — complete |
| `app/Services/Blockchain/TatumBlockchainScanner.php` | Scanner — CHAIN_MAP stub for POLYGON/SOLANA; no SOL-specific logic |
| `app/Services/Blockchain/BlockchainScannerManager.php` | Manager — functional; no POLYGON canonical mapping |
| `app/Http/Controllers/Webhooks/TatumWebhookController.php` | Controller — HMAC docblock wrong; POLYGON not wired |
| `app/Jobs/Blockchain/ScanPendingBlockchainDeposits.php` | Job — functional; inherits DTO gap |
| `app/Jobs/Blockchain/ReconcileBlockchainDeposits.php` | Job — reorg: log-only, no remediation |
| `app/Models/TatumWebhookSubscription.php` | Model — complete |
| `database/migrations/2026_11_01_000001_create_tatum_webhook_subscriptions_table.php` | Migration — complete |
| `config/tatum.php` | Config — present; testnet flag unused by scanner |
| `config/exchange.php` | Confirmation thresholds — has SOL=1, MATIC=128; missing POLYGON key |
| `routes/console.php` | Scheduler — correct frequencies |
| `routes/api.php` | Webhook route registered |
| `app/Providers/AppServiceProvider.php` | DI bindings — correct |
| `docker-compose.yml` | TATUM_* vars present; no queue worker service |
| `.env` | API key set; webhook secret empty |
| `tests/` | Zero M18-specific tests |
| `docs/` | No M18 documentation |
