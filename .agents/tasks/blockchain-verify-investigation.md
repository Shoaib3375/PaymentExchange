# Blockchain Deposit Verification — Investigation Report

**Date:** 2025  
**Scope:** PaymentExchange Laravel backend — Quote/Order / ChangeNOW live exchange flow  
**Question:** When a user accepts a quote and an Order is created, is the deposit detected on-chain automatically, or does it rely on manual proof / ChangeNOW webhook only?

---

## Summary Answer

**The system does NOT have a standalone blockchain scanner or direct blockchain node integration.** Deposit detection is entirely webhook-driven — it relies on ChangeNOW (or another provider) sending a `deposit.detected` / `deposit.confirmed` webhook. However, the infrastructure to process those webhooks completely is in place and well-built:

- A `blockchain_deposits` table (`BlockchainDeposit` model) records every detected on-chain tx.
- A `RecordBlockchainDeposit` job validates amount, counts confirmations, and drives the Order state machine.
- Per-network confirmation thresholds are configured in `config/exchange.php`.
- A `SyncProviderStatuses` job polls providers every minute as a **secondary** detection path.
- Payout (outgoing) on-chain verification is also provider-report-driven, with the same gap: no independent blockchain indexer.

**What is true:** "Every deposit is detected on the blockchain" — **only if ChangeNOW fires the webhook**. There is no independent chain-watching service that would catch a deposit if ChangeNOW's webhook delivery fails.

**What is missing:** A direct blockchain indexer / block scanner integration (Tatum, Alchemy, BlockCypher, Moralis, etc.) that monitors the deposit address independently of the provider. The code comments in both `RecordBlockchainDeposit` and `PayoutVerificationService` acknowledge this gap explicitly.

---

## Evidence

### 1. Order creation and deposit address provisioning

**File:** `app/Services/OrderService.php` — `createFromQuote()`  
**File:** `app/Jobs/ProvisionDepositAddress.php`

When a user accepts a quote, `OrderService::createFromQuote()` creates the Order in `awaiting_deposit` status and synchronously dispatches `ProvisionDepositAddress`. That job calls `ChangeNowProvider::createExecution()` (POST `/v2/exchange` to ChangeNOW API) which returns a unique deposit address. The address is written to `orders.deposit_address`. No blockchain scanning is started at this point.

### 2. Deposit detection path — webhook-only

**File:** `routes/api.php`  
```
POST /v1/webhooks/providers/{provider}
```
Protected by `webhook.provider` middleware (signature verification). This is the **only** external entry point for deposit notifications.

**File:** `app/Http/Controllers/Api/WebhookController.php`  
The controller persists the raw webhook payload as a `WebhookEvent` row, then asynchronously dispatches `ProcessWebhookEvent`.

**File:** `app/Jobs/ProcessWebhookEvent.php` — `handleDeposit()`  
When the event type starts with `deposit.`, the job resolves the Order by deposit address (or order UUID / execution ID) and dispatches `RecordBlockchainDeposit`.

**File:** `app/Jobs/RecordBlockchainDeposit.php`  
This job is the core of the on-chain verification logic:
1. Looks up the per-network confirmation threshold from `config/exchange.php` (`confirmation_thresholds`).
2. Upserts a `blockchain_deposits` row with `received_amount`, `expected_amount`, `confirmations`, and `status` (detected → confirming → confirmed / overpaid / underpaid).
3. Validates amount within `deposit_amount_tolerance.tolerance_percent` (default 0.01%).
4. If amount mismatches → `OrderService::markAmountMismatch()`.
5. If confirmations below threshold → `OrderService::markDepositDetected()` + re-queues itself after 30 seconds.
6. If threshold reached and amount OK → `OrderService::markDepositDetected()` + `OrderService::markDepositConfirmed()`.

The job's own docblock says:
> Called from: ProcessWebhookEvent (deposit.detected / deposit.confirmed events) — **Future blockchain scanner/listener (M11+)**

The second caller does not exist yet.

### 3. Order status lifecycle (full)

Defined in `app/Models/Order.php`:

```
awaiting_deposit
  → deposit_detected       (tx seen in mempool or provider webhook)
  → deposit_confirmed      (threshold confirmations reached + amount OK)
  → risk_review (optional) (compliance flag)
  → provider_execution_pending
  → provider_executed
  → settlement_pending
  → payout_pending         (M11: settlement txid obtained, verifying on-chain)
  → payout_verified        (M11: all 5 checks pass)
  → completed

Side exits: failed | cancelled | amount_mismatch | provider_hold | reconciliation_required | refund_pending | refunded
```

Confirmation count is tracked on `orders.deposit_confirmations` and in `blockchain_deposits.confirmations` / `blockchain_deposits.required_confirmations`.

### 4. Blockchain polling / monitoring service

**No standalone blockchain scanner exists.** The only scheduled job related to order monitoring is:

**File:** `routes/console.php`
```php
Schedule::job(new SyncProviderStatuses)->everyMinute()->withoutOverlapping(5);
```

**File:** `app/Jobs/SyncProviderStatuses.php`  
This polls `ChangeNowProvider::getExecutionStatus()` (which calls ChangeNOW's `GET /v2/exchange/by-id` API) for all orders in `MONITORABLE_STATUSES`. It is a **provider API poll**, not a blockchain scan. It does not query any blockchain node or indexer. It detects `deposit_confirmed` indirectly: ChangeNOW transitions from `waiting` to `confirming` to `finished` internally; the webhook or this job surface that.

Note: `scopeMonitorable()` on `Order` intentionally **excludes** `awaiting_deposit` — so `SyncProviderStatuses` does not poll orders waiting for the initial deposit. That means if ChangeNOW's deposit webhook fails to fire, this job will not catch the deposit.

### 5. Blockchain node / third-party indexer integrations

**Search result:** Zero matches for `tatum`, `moralis`, `alchemy`, `blockcypher`, `web3`, `ethers`, `quicknode`, `ankr`, `covalent`, `blockdaemon`, `infura`, `mempool.space`, `blockchair`, `blockchain.info`.

No blockchain indexer or RPC node integration exists anywhere in the codebase.

### 6. ChangeNOW webhook handler — what it does when deposit is confirmed

**File:** `app/Jobs/ProcessWebhookEvent.php` (lines for `deposit.*` event handling)

1. `deposit.detected` webhook arrives → `RecordBlockchainDeposit::dispatch(...)` → `markDepositDetected()` + persists `BlockchainDeposit` row with `status=detected`.
2. `deposit.confirmed` webhook arrives → same path → if confirmations ≥ threshold, drives to `markDepositConfirmed()` → which calls `ExecuteProviderOrder::dispatch($order->id)` to start the actual conversion with ChangeNOW.

The ChangeNOW webhook itself carries the `confirmations` count in the payload. `RecordBlockchainDeposit` enforces the threshold configured in the system regardless of what ChangeNOW says. This is correct security design.

### 7. BlockchainDeposit and BlockchainPayout models / migrations

**Files:**  
- `database/migrations/2026_09_29_000003_create_blockchain_deposits_table.php`  
- `database/migrations/2026_09_29_000004_create_blockchain_payouts_table.php`  
- `app/Models/BlockchainDeposit.php`  
- `app/Models/BlockchainPayout.php`

Both tables exist. `blockchain_deposits` tracks inbound deposits; `blockchain_payouts` tracks outgoing payouts. Both are keyed by `(tx_hash, network_identifier)` for idempotency.

`blockchain_deposits` schema has: `received_amount`, `expected_amount`, `amount_difference`, `confirmations`, `required_confirmations`, `status` (detected/confirming/confirmed/mismatch/overpaid/underpaid).

`blockchain_payouts` schema has all 5 independent verification check columns: `address_verified`, `network_verified`, `currency_verified`, `amount_verified`, `confirmations_verified`.

### 8. Outbox events — deposit-related?

**File:** `app/Console/Commands/PublishOutboxEvents.php`  
The `OutboxEvent` model exists and the command publishes unpublished events to AWS EventBridge. However:
- The `OutboxEvent::create()` call is never found in the codebase (no matches in any service, job, or controller).
- The `PublishOutboxEvents` command's actual EventBridge publish is commented out (`// $this->publishToEventBridge($event)`).
- No deposit detection events are wired into the outbox.

The outbox is implemented as a stub/scaffold — it is not yet publishing real events.

### 9. Payout on-chain verification gap

**File:** `app/Services/PayoutVerificationService.php` (docblock)

> "In the absence of a direct blockchain node/indexer integration, this service uses the provider's `getSettlementStatus()` response as the authoritative source for payout details (txid, address, amount, network). When a blockchain indexer is wired (M18+), replace the data-gathering section with on-chain lookups while keeping the same verification logic."

This confirms the payout verification has the same structural gap: it verifies that the provider *claims* the right address/amount/network, but does not independently verify the transaction on the actual blockchain.

### 10. Confirmation thresholds configured

`config/exchange.php` — `confirmation_thresholds`:

| Network | Required Confirmations |
|---------|------------------------|
| default | 1 |
| BTC     | 1 (conservative — production should be 3–6) |
| ETH     | 12 |
| ERC20   | 12 |
| TRC20   | 20 |
| BEP20   | 15 |
| SOL     | 1 |
| MATIC   | 128 |
| ARB/OP  | 12 |
| LTC     | 3 |
| XRP/TON | 1 |

These are enforced by `RecordBlockchainDeposit::requiredConfirmations()`. They look correct for most networks, though BTC at 1 confirmation is aggressive for production exchanges (typically 3–6).

---

## Conclusions

### What is working correctly

1. **State machine is sound.** The `awaiting_deposit → deposit_detected → deposit_confirmed` lifecycle is well-defined and enforced via `OrderService::transition()` with row-level locks.
2. **`BlockchainDeposit` record is created** per-tx with the actual on-chain amount and confirmations — separate from the order row (good design).
3. **Amount validation** with configurable tolerance is enforced independently of what the provider claims — amount mismatch → `amount_mismatch` state, not silent failure.
4. **Per-network confirmation thresholds** are enforced.
5. **`RecordBlockchainDeposit`** re-queues itself every 30s when confirmations are insufficient — so it self-polls once started.
6. **`SyncProviderStatuses`** polls provider API every minute as a secondary signal.
7. **Payout verification** (`VerifyPayout` + `PayoutVerificationService`) runs 5 independent checks before completing an order.

### What is missing / gaps

| Gap | Severity | Description |
|-----|----------|-------------|
| No independent blockchain scanner | **Critical** | If ChangeNOW fails to send a `deposit.detected` webhook (network outage, dropped delivery), the deposit is never detected. No code watches the `deposit_address` on-chain directly. |
| `RecordBlockchainDeposit` only starts when called by a webhook | **High** | The job's 30s self-re-queue only continues an existing detection. If the initial webhook never fires, the self-re-queue is never started. |
| `SyncProviderStatuses` excludes `awaiting_deposit` | **High** | By design (`MONITORABLE_STATUSES` excludes `awaiting_deposit`), the polling job does not catch missed deposit detections. |
| Payout verification uses provider as data source | **Medium** | `PayoutVerificationService` verifies the provider's claim about the tx, not the actual blockchain. A compromised or wrong provider response would pass verification. |
| BTC confirmation threshold = 1 | **Medium** | BTC 1-confirmation is risky in production for amounts that matter. Recommend 3–6. |
| `PublishOutboxEvents` is a stub | **Low** | EventBridge publish is commented out. No real external events are published on deposit detection. |
| `RecordBlockchainDeposit` self-re-queue has no upper bound | **Low** | It re-queues indefinitely every 30s if confirmations never arrive. No timeout / reconciliation after N attempts. |

---

## Recommendations

### Priority 1 — Independent blockchain monitoring (makes the claim true)

Wire a third-party blockchain indexer (e.g. Tatum, Alchemy Notify, BlockCypher webhooks, or Moralis Streams) to watch each `orders.deposit_address` as soon as it is provisioned by `ProvisionDepositAddress`. When the indexer detects a transaction, call `RecordBlockchainDeposit::dispatch(...)` directly — bypassing the provider entirely.

Concrete approach:
1. After `ProvisionDepositAddress` writes `deposit_address`, call a new `RegisterAddressMonitor::dispatch($order->id)` job.
2. `RegisterAddressMonitor` registers the address with the chosen indexer (e.g. Tatum's `POST /v3/subscription`).
3. Add a new webhook route `/v1/webhooks/blockchain/{network}` that accepts indexer callbacks and dispatches `RecordBlockchainDeposit`.

This makes the deposit detection truly on-chain and independent of ChangeNOW.

### Priority 2 — Add `awaiting_deposit` to provider polling (interim safety net)

Until Priority 1 is implemented, make `SyncProviderStatuses` also poll orders in `awaiting_deposit` (those with a `provider_execution_id` assigned). ChangeNOW's `GET /v2/exchange/by-id` returns the deposit status: when `status` changes from `waiting` to `confirming`, dispatch `RecordBlockchainDeposit`. This is a provider-dependent safety net, not true on-chain monitoring, but it closes the webhook-miss gap.

Implementation: remove `awaiting_deposit` from the exclusion logic in `Order::scopeMonitorable()` (or add a separate `awaiting_deposit` polling scope), and in `SyncProviderStatuses::applyStatus()` handle the `pending` case to trigger deposit detection.

### Priority 3 — Cap `RecordBlockchainDeposit` self-re-queue

Add a `$attempts` check — after N attempts (e.g. 60 = 30 minutes), stop re-queuing and instead call `OrderService::markReconciliationRequired()` to flag the order for manual review.

### Priority 4 — Raise BTC confirmation threshold

Change `CONFIRM_THRESHOLD_BTC` default from 1 to 3 in `config/exchange.php`. For high-value BTC orders, consider 6.

### Priority 5 — Payout verification data source

Long-term (M18+ per the existing comment in `PayoutVerificationService`): replace `fetchPayoutData()` with a direct blockchain lookup so address/amount/network are independently verified, not just provider-claimed.
