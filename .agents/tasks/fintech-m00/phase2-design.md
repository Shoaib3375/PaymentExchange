# Phase 2 design: HoldService in the registered-user withdrawal flow

Base commit: `d70e4e77e48be4b79dfb36530249f8d8ef922c9f` (branch fintechEngineeringIntegration).
Authority: `phase2-brief.md` plus `phase2-owner-decisions.md`. Where they differ, the owner decisions win.
Status: DESIGN ONLY. Nothing is implemented. All flags stay OFF. Guest Exchange is not touched.

Every statement about existing behavior below was read from code in this repository at the base commit.

---

## 1. Table decision (owner: "reuse balance_holds, do not create another reservation table")

**Decision: reuse `wallet_holds` through the existing `HoldService`. Create no new reservation table. Do not touch `balance_holds`.**
Owner to confirm or overrule. If the owner meant moving reservations onto `balance_holds`, that is a separate redesign.

Evidence:

| Aspect | `balance_holds` | `wallet_holds` |
|---|---|---|
| Migration | `2026_08_31_140000_create_ledger_tables.php` | `2026_12_01_000001_create_wallet_holds_table.php`, `..._000002_fix_wallet_holds_unique_constraint.php` |
| Key | `ledger_account_id` (FK ledger_accounts). No `wallet_id`, `user_id` or `asset_id` column | `wallet_id`, `user_id`, `asset_id` (FKs, RESTRICT) |
| Amount | `decimal(30,8)`, no settled amount | `numeric(40,18)` plus `settled_amount`, CHECK `settled_amount <= amount` |
| States | enum `active, released, consumed` | `PENDING, RESERVED, PARTIALLY_SETTLED, SETTLED, RELEASED, EXPIRED, DISPUTED` (CHECK `wh_state_values`) |
| Idempotency | none | UNIQUE `(wallet_id, asset_id, reference_type, reference_id, purpose)` |
| Expiry | none | `expires_at` plus partial index `wh_expiry_candidates` |
| Writers | `LedgerService::hold` (`app/Services/LedgerService.php:161`), `BalanceHold` model | `HoldService` only (FE-M04). Direct creation is forbidden by architecture tests |
| Readers | `LedgerAccount::holds()` | `WalletBalanceReader` (reserved = SUM(amount - settled_amount) over active states), `FinanceDashboardController`, `WalletIntegrityCheckCommand`, `DetectOrphanHoldsCommand`, `ExpireHoldsCommand` |
| Guards | `LedgerGatesTest::test_posting_does_not_change_balance_holds` asserts ledger postings leave `balance_holds` unchanged; `NoDirectBalanceUpdateTest` bans references to it from ledger domain code | `HoldService` already refuses `reference_type = guest_exchange` |

Why `wallet_holds` can serve withdrawals (no STOP condition hit):
- `wallet_holds.purpose` CHECK already allows `WITHDRAWAL`; `DetectOrphanHoldsCommand::$referenceMap` already has a `withdraw_request` entry; `WalletHold::PURPOSE_WITHDRAWAL` exists.
- Lock order `wallets` then `wallet_holds` is already implemented in `HoldService` (reserve/fullSettle/release/expire).
- `wallets` is the unit that withdrawals debit (`WalletLedgerService::record` locks the `wallets` row), so wallet-keyed holds match the debit target. `balance_holds` is keyed to ledger accounts, which `wallets.balance` does not read.
- No schema change to `wallet_holds` is needed. The only new columns/constraints are on `withdraw_requests` (marker) and `approval_requests` (operation type), see section 9.

---

## 2. Invariants and the off-ledger encumbrance rule

Holds are NOT ledger postings. `reserve()` inserts a `wallet_holds` row only. `fullSettle()` and `release()` change hold state only; in the current code `fullSettle()` does NOT post a journal entry (the FE-M04 docblock says it does; the code does not; the debit is done by `WalletLedgerService::debit`). Therefore the withdrawal flow must perform the debit AND the settle, in one transaction.

- `total` = `wallets.balance` (when `fintech.ledger.enabled` is false) or the ledger-postings sum (when true, per `WalletBalanceReader::computeTotal`).
- `reserved` = SUM(`amount - settled_amount`) over holds in `PENDING, RESERVED, PARTIALLY_SETTLED`.
- `available` = `total - reserved`. Computed, never stored, never reduced twice.

| ID | Invariant |
|---|---|
| INV-HOLD-1 | `available >= 0` for every wallet at all times. Checked at submit under the wallet lock, and by `fintech:wallet-integrity-check`. |
| INV-HOLD-2 | `reserved` equals the independent SUM over active holds (reader and command agree). |
| INV-HOLD-3 | Every hold state transition has an audit trail entry (best effort when `fintech.audit.enabled`). |
| INV-WH-1 (new, withdrawal) | A hold-backed withdrawal's funds are encumbered exactly once: from submit until approve (settle) or reject/expiry (release). Debit at approval and settle happen atomically, so `available` is unchanged by approval and `total` and `reserved` fall by the same amount. |
| INV-WH-2 (new) | Never debit a hold-backed withdrawal without consuming exactly its hold. Never settle a hold without a matching debit. |
| INV-WH-3 (new) | At most one hold per withdrawal (DB unique constraint plus a duplicate check in the integrity command). |
| INV-GUEST-1 (existing) | Guest flows never create holds. Unchanged. |

### Worked example (legacy ledger off; amounts are strings, BCMath scale 8)

| Step | Action | total | reserved | available | Withdrawal state | Hold state |
|---|---|---|---|---|---|---|
| 0 | Wallet funded | 100 | 0 | 100 | none | none |
| 1 | Submit W1 = 60 (flag on) | 100 | 60 | 40 | pending (`funds_reserved_at` set) | RESERVED 60 |
| 2 | Submit W2 = 60 | 100 | 60 | 40 | no row created | none. 422 "Insufficient balance" (60 > available 40) |
| 3a | Approve W1 | 40 | 0 | 40 | approved | SETTLED 60 (same transaction as debit of 60) |
| 3b (alt) | Reject W1 instead | 100 | 0 | 100 | rejected | RELEASED, reason set; no debit and no refund |
| 4 | Repeat approve W1 | 40 | 0 | 40 | approved | SETTLED. 200 `already_approved`, zero new rows anywhere |
| 5 | Reject W1 after approval (existing behavior) | 100 | 0 | 100 | rejected | stays SETTLED; refund credit 60 as today |

Total/reserved/available are asserted after every step in tests, along with INV-HOLD-1..3.

---

## 3. What is debited at approval (established from code)

`WithdrawRequestController::approveLocked` debits exactly `(string) $withdrawRequest->amount` (the gross amount the user typed). `fee_amount` and `net_amount` are stored columns (`net = amount - fee`, computed in `WalletWithdrawalController::submitWithdrawal`) and are NOT debited separately; the fee is retained inside the debited amount and `net_amount` is what is paid out off-platform. The submit-time balance check compares `amount` (not amount + fee) to `wallet->balance`.

**Therefore the hold reserves `amount` (gross), equal to the later debit. Fee is never added.** A test asserts reserve = amount for a withdrawal with a non-zero fee, and that settle consumes exactly that.

Precision rule: the amount reserved is read from the persisted row (`WithdrawRequest` decimal(24,8) value as string after create/refresh), not from the raw request value (`$request->amount` may arrive as a float from JSON). Hold amount and debit amount are compared with `bccomp(..., 8)`.

---

## 4. Lock order

Consistent with Phase 1b (`withdraw_requests` row, then `wallets` row, then holds):

| Flow | Order |
|---|---|
| Submit | one transaction: `wallets` FOR UPDATE (already done today) -> read reserved/available -> INSERT withdraw_requests (+ outbox) -> `HoldService::reserve` (re-locks the same wallet row: no-op in the same transaction; inserts hold; its own savepoint) -> set `funds_reserved_at` |
| Approve (single/bulk, `approveLocked`) | `withdraw_requests` FOR UPDATE -> checks -> `wallets` FOR UPDATE -> hold SELECT FOR UPDATE (new) -> debit (`WalletLedgerService::record` re-locks wallet, same tx) -> `HoldService::fullSettle` (wallet then hold: already held) |
| Reject | `withdraw_requests` FOR UPDATE -> `wallets` FOR UPDATE -> hold FOR UPDATE -> `HoldService::release` |
| Expire (`fintech:expire-holds`) | wallet -> hold, only on PENDING/RESERVED with `expires_at <= now` |
| Manual release | approval_requests row -> `withdraw_requests` (if present) FOR UPDATE -> wallet -> hold |

No path takes `wallets` before `withdraw_requests` for the same withdrawal, so no cycle. Submit never locks an existing `withdraw_requests` row (it inserts a new one), so it cannot invert with approve/reject. `HoldService` methods open `DB::transaction`; inside the caller's transaction Laravel turns that into a savepoint, so a failing hold call rolls back to the savepoint and the exception propagates to the caller's transaction, which rolls back entirely.

Hold reference: `reference_type = 'withdraw_request'`, `reference_id = (string) withdraw_requests.id`, `purpose = WITHDRAWAL`, `asset_id = currency_id`. The UNIQUE constraint `wh_unique_ref_purpose` makes reserve idempotent per withdrawal. Note: `reserve()` returns an existing non-terminal hold but would hit the UNIQUE constraint if a terminal hold for the same reference exists; this cannot happen because each withdrawal id is reserved once, at creation.

---

## 5. Hold lookup and decision table (approve/reject)

A new `WithdrawalHoldCoordinator` (`App\Services\Fintech`) is the only code the controllers call. It locks and classifies the withdrawal's hold. Classification, evaluated AFTER the existing lock/pending/gate/ownership/amount checks and AFTER the wallet lock:

| Hold row for this withdrawal | `funds_reserved_at` | Class | Approve | Reject |
|---|---|---|---|---|
| none | NULL | LEGACY | today's behavior (debit, no hold) | today's behavior |
| none | set | MISSING | fail `HOLD_MISSING`, no write | fail `HOLD_MISSING`, no write (needs investigation; documented) |
| active (PENDING/RESERVED/PARTIALLY_SETTLED) and `holds_enabled` off | any | DISABLED | 409 `HOLD_SERVICE_DISABLED`, no write | 409 `HOLD_SERVICE_DISABLED`, no write |
| active, `expires_at` null or future | any | ACTIVE | verify amount, debit + `fullSettle` | `release`, status -> rejected |
| active, `expires_at` in the past (job not yet run) | any | EXPIRED_PENDING | fail `HOLD_EXPIRED`, no write | `release` (clears the encumbrance), status -> rejected |
| EXPIRED | any | EXPIRED | fail `HOLD_EXPIRED`, no write, request stays pending | reject normally; nothing to release; no refund |
| SETTLED on a PENDING withdrawal | any | DEFECT | fail `HOLD_STATE_INVALID`, no write | fail `HOLD_STATE_INVALID`, no write |
| RELEASED on a PENDING withdrawal | any | DEFECT | fail `HOLD_NOT_ACTIVE`, no write | reject normally; no release |
| withdrawal already approved/processing | any | n/a | `already_approved` or existing rules | existing refund of the earlier debit; the SETTLED hold is left alone |

Notes:
- The approve sufficiency check for hold-backed withdrawals compares the amount against TOTAL (`wallets.balance`), not available, because the hold's own reservation is already inside `reserved`. Legacy path unchanged.
- After `fullSettle`, the coordinator asserts the returned hold is SETTLED and `settled_amount == amount == debited amount`, else throws, rolling the whole transaction back.
- `holds_enabled` off with an active hold is never treated as legacy. This implements D7: no silent debit/refund.
- `fintech.wallet.withdrawal_holds.enabled` gates ONLY creation at submit. Existing hold-backed withdrawals keep being settled/released correctly when only that flag is turned off (only `holds_enabled` is required for settle/release). This is what makes the rollback in section 11 safe.
- Repeat approve: the `status === 'approved'` early return in `approveLocked` happens before anything is written. Result stays 200 `already_approved`. No debit, no settle, no outbox, no audit row, no activity log row. Tests count rows in `wallet_transactions`, `outbox_events`, `financial_audit_entries`, `activity_log`, `wallet_holds` and `wallet_holds` state before and after. (`WithdrawRequestAuditObserver` writes only on a status change and `update()` is not called on a repeat.)

---

## 6. Failure matrix (all inside one DB transaction unless stated)

| Scenario | Outcome |
|---|---|
| Submit: available < amount | 422 `Insufficient balance` (existing ValidationException shape, field `amount`); no withdrawal row, no hold, no outbox |
| Submit: `reserve` throws (InsufficientFunds from the reader, DB error, holds disabled mid-request) | whole transaction rolls back: no withdrawal row, no outbox event, no hold. `InsufficientFundsException` is mapped to the same 422 shape; other errors propagate as today's 500 |
| Submit: hold created, withdrawal insert fails (or marker update fails) | transaction rolls back: no hold |
| Process killed after reserve before commit | PG aborts the open transaction: no withdrawal, no hold (crash test) |
| Approve: debit fails (frozen wallet, insufficient total) | exception/rollback: hold untouched, request pending |
| Approve: debit succeeded, `fullSettle` fails | savepoint/transaction rolled back: debit undone, request pending, hold RESERVED |
| Process killed after debit before settle | PG aborts: no debit row, no balance change, hold RESERVED, request pending (crash test) |
| Approve: hold amount != withdrawal amount | `HOLD_AMOUNT_MISMATCH`, no write |
| Reject: release fails | whole reject rolls back: still pending with active hold |
| Process killed after release before status commit | PG aborts: hold RESERVED, request pending |
| Outbox/audit rows (`hold.*` via `LedgerOutboxWriter`/`FinancialAuditWriter`; `withdrawal.*` via `OutboxEvent::create`) | written in the caller's transaction, so they appear iff the state change commits. They are different event types and entities (`wallet_hold` vs `withdraw_request`), so there is no duplication; tests assert counts |
| Bulk item fails | per-item transaction (existing); one item's failure never rolls back or blocks another; no lock shared across items |

Bulk detail: `bulkAction` already opens one `DB::transaction` per item in ascending id order and catches `\Throwable` per item (`ITEM_ERROR`). The hold work happens inside the same per-item transaction. Reject goes through the same core as single reject (`applyReject`, refactored to return an item result so single and bulk share validation and hold release). New item codes: `HOLD_SERVICE_DISABLED`, `HOLD_EXPIRED`, `HOLD_AMOUNT_MISMATCH`, `HOLD_MISSING`, `HOLD_STATE_INVALID`, `HOLD_NOT_ACTIVE`. The per-item contract (`results`, `counts`, `partial_failure`, status codes) is unchanged.

Single approve/reject HTTP mapping for the new codes: `HOLD_SERVICE_DISABLED` -> 409 with body `{success:false, code, message}`. `HOLD_EXPIRED`, `HOLD_AMOUNT_MISMATCH`, `HOLD_MISSING`, `HOLD_STATE_INVALID`, `HOLD_NOT_ACTIVE` -> 409 with the same body shape. Existing codes keep today's status and body.

---

## 7. Compatibility matrix

`H` = `holds_enabled`, `W` = `withdrawal_holds.enabled`. Rows are the withdrawal's history; columns the operation.

| State | Submit | Approve | Reject | Bulk approve | Bulk reject | Cancel |
|---|---|---|---|---|---|---|
| H off, W any, legacy withdrawal | legacy (W ignored without H) | legacy | legacy | legacy | legacy | no path exists |
| H on, W off, legacy withdrawal | legacy | legacy | legacy | legacy | legacy | no path |
| H on, W on, new submit | reserve + marker | n/a | n/a | n/a | n/a | no path |
| H on (W any), hold-backed, ACTIVE | n/a | debit + settle | release | per item same as single | per item same as single | no path |
| H off, hold-backed, hold ACTIVE | n/a | 409 `HOLD_SERVICE_DISABLED` | 409 `HOLD_SERVICE_DISABLED` | per-item failure code | per-item failure code | no path |
| H any, hold-backed, hold EXPIRED | n/a | `HOLD_EXPIRED` | reject, no release | per-item `HOLD_EXPIRED` | per-item reject | no path |
| any, hold-backed, already approved | n/a | `already_approved` | refund as today | `already_approved` | refund as today | no path |
| any, legacy pending created before activation (D2/owner 3) | n/a | legacy, no hold, never backfilled | legacy | legacy | legacy | no path |

Flag OFF (`W` false, which is the default): `submitWithdrawal`, `approveLocked`, `applyReject`, `bulkAction`, response shapes and wallet resources produce identical output and DB writes to the base commit. The coordinator short-circuits before any hold query when `holds_enabled` AND `withdrawal_holds.enabled` are both false AND no hold row exists for the withdrawal. The only extra read on a legacy approve/reject while `H` is off is a single indexed SELECT on `withdraw_requests.funds_reserved_at` (already loaded with the row) so a legacy path performs no wallet_holds query when the marker is NULL and `H` is off. Characterization tests assert query-level equivalence of writes (rows and responses), not SQL text.

---

## 8. WithdrawRequest path inventory (all code paths found)

Searched: `git grep WithdrawRequest|withdraw_requests|withdraw` across `app/`, `routes/`, `database/`, `config/`, jobs, console commands, observers, listeners.

| # | Path | File | What it does | Money effect | Phase 2 handling |
|---|---|---|---|---|---|
| 1 | Create: `POST /wallet/withdrawal/withdraw` | `WalletWithdrawalController::submitWithdrawal` | inserts `pending` row + `withdrawal.submitted` outbox; checks `amount <= wallet->balance` under wallet lock | none | Reserve hold + set marker inside the same transaction when both flags on; available-based check |
| 2 | Approve single `POST admin/withdraw-requests/{id}/approve` | `WithdrawRequestController::approve` -> `approveLocked` | pending -> approved, debits `amount`, outbox `withdrawal.approved` | wallet debit | settle + debit atomically for hold-backed |
| 3 | Approve bulk `POST .../bulk-action` action=approve | `bulkAction` -> `approveLocked` (per item tx) | same as 2 | wallet debit | same core as 2 |
| 4 | Reject single `POST .../{id}/reject` | `reject` -> `applyReject` | any non-(completed/rejected) -> rejected; if approved/processing refunds `amount` via credit; outbox `withdrawal.rejected` | credit if debited earlier | release active hold; no refund for pending hold-backed; keep refund for approved/processing |
| 5 | Reject bulk action=reject | `bulkAction` -> `applyReject` (per item tx) | same as 4; completed -> `NOT_REJECTABLE`; rejected -> `ALREADY_REJECTED` | same | same core as 4 |
| 6 | Mark processing `POST .../{id}/mark-processing` | `markProcessing` | approved -> processing; no money | none | Not hold-related (hold already SETTLED). Test: no hold change, no double debit |
| 7 | Complete `POST .../{id}/complete` | `complete` | approved/processing -> completed; no money | none | Same as 6. Hold already SETTLED |
| 8 | User cancel | none | no route, no controller method, no status `cancelled` (status enum is `pending, approved, rejected, processing, completed`) | n/a | None to wire. Documented. `DetectOrphanHoldsCommand` lists `cancelled`/`failed` as terminal for future use; unreachable today |
| 9 | Fail path | none | no `failed` status exists | n/a | none; documented |
| 10 | Expiry / auto-cancel of withdrawals | none (no job or command touches `withdraw_requests`) | n/a | n/a | Withdrawals never auto-expire. Only the HOLD may expire (`fintech:expire-holds`, scheduled every 15 min in `routes/console.php`) when a TTL is configured; then approve is blocked with `HOLD_EXPIRED` and an operator rejects |
| 11 | Read paths | `index`, `show`, `statistics`, `getWithdrawalHistory`, `getWithdrawalDetails`, `InternalInvestigationController::withdrawalDetail`, `WithdrawRequestResource` | read only | none | Additive only if any field exposed (decision: no new field on these in this phase except the `funds_reserved_at` attribute appearing in serialized models; reviewed as additive) |
| 12 | Governance binding | `ApprovalRequestService::assertWithdrawalBinding` (`LARGE_WITHDRAWAL`) | requires `withdrawal_id`, `user_id`, `amount` equal to the pending withdrawal | none | unchanged; the amount binding already equals what is reserved |
| 13 | Audit | `WithdrawRequestAuditObserver` (status change only), Spatie activity log on model | audit | none | unchanged; no duplicates on repeat |
| 14 | Currency delete guard | `CurrencyController` lists `withdraw_requests.currency_id` | blocks deleting a currency with references | none | unchanged |
| 15 | Other debits that can reduce a wallet below `reserved` (not WithdrawRequest paths) | `ExchangeService` (`debit` at lines 71 and 174), `Admin\WalletController::adjust` (`WalletLedgerService::adjust`, can be negative) | change `wallets.balance` without looking at holds | wallet debit | NOT modified (exchange is out of scope; adjust is outside the approved scope). Consequence: `available` could go negative, which the integrity command detects (INV-HOLD-1, defect (g)). The approve of an affected withdrawal fails safe (`INSUFFICIENT_FUNDS`, hold untouched, request stays pending). Listed as a residual risk and an owner decision (should admin adjust/exchange respect `available`?) |
| 16 | Guest flows | Guest Exchange, `guest/orders` | never create `WithdrawRequest` (user_id required) or holds | none | untouched; `HoldService` already throws `GuestExchangeHoldException` for `guest_exchange`; guard tests unchanged |

Result: the registered-user lifecycle is create -> {approve | reject}, then (approved only) mark-processing -> complete, plus reject of approved/processing. No path reaches a terminal failure/cancel state without going through reject (path 4/5), so no other transition can strand a hold. Paths 6 and 7 need no hold work because the hold is already SETTLED by then.

---

## 9. Schema changes (additive, idempotent, safe down()) and config

New migrations (all `IF NOT EXISTS`/`IF EXISTS` style and pgsql-guarded like the existing ones):

1. `add_funds_reserved_at_to_withdraw_requests`: `ALTER TABLE withdraw_requests ADD COLUMN IF NOT EXISTS funds_reserved_at timestamptz NULL` plus a partial index `WHERE funds_reserved_at IS NOT NULL AND status = 'pending'`. NULL = old workflow (legacy population). Set in the same transaction that creates the hold. `down()` REFUSES (throws) while any `withdraw_requests.funds_reserved_at IS NOT NULL AND status = 'pending'` exists or any ACTIVE `wallet_holds` with `reference_type = 'withdraw_request'` exists; otherwise drops the index/column. (Dropping the marker after hold-backed rows are terminal loses only the historical flag; the refusal message states this.)
2. `extend_approval_requests_operation_type_manual_hold_release`: replace the CHECK `approval_requests_operation_type_check` (verified present) to add `MANUAL_HOLD_RELEASE` (drop + re-add; Laravel enum on PG is varchar + CHECK). `down()` REFUSES while any `approval_requests` row has `operation_type = 'MANUAL_HOLD_RELEASE'`; otherwise restores the original list.
3. No new reservation table. No change to `wallet_holds` or `balance_holds`. No data migration, no backfill.

Config (`config/fintech.php`, inside the existing `wallet` block):

```
'wallet' => [
    'holds_enabled' => env('FINTECH_WALLET_HOLDS_ENABLED', false),            // existing
    'withdrawal_holds' => [
        'enabled'       => env('FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED', false),   // new, default false
        'ttl_minutes'   => env('FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES'),      // null = no automatic expiry
        'expiry_warn_minutes' => (int) env('FINTECH_WALLET_WITHDRAWAL_HOLDS_EXPIRY_WARN_MINUTES', 60),
        'manual_release_min_reason_length' => 10,
    ],
],
```

`ttl_minutes` is cast to int or null; `expires_at = now()->addMinutes(ttl)` when set. The permission `release-wallet-hold` is added to the seeder (idempotent `firstOrCreate`) and granted to `finance_admin` and `super_admin` only. No `.env`, fixture or config default enables anything.

---

## 10. New components

### 10.1 WithdrawalHoldCoordinator (`App\Services\Fintech`)
Only caller of `HoldService` for withdrawals. Methods (all require an open transaction owned by the caller and assert `DB::transactionLevel() > 0`):
- `isEnabledForSubmit(): bool` = `holds_enabled && withdrawal_holds.enabled`.
- `availableForWithdrawal(Wallet $locked): string` = `wallets.balance - reserved` (BCMath, scale 18 then compared at 8). When `fintech.ledger.enabled` is true the reader's ledger-based total is also computed and the SMALLER available is used, so a ledger/wallet divergence can only make submit stricter.
- `reserveFor(WithdrawRequest $wr, Wallet $wallet, ?int $actorId)`: calls `HoldService::reserve(walletId, userId, currencyId, amount, WITHDRAWAL, 'withdraw_request', (string) $wr->id, expiresAt, actorId, metadata: ['withdrawal_reference' => $wr->reference])`, then sets `funds_reserved_at`. Metadata contains no PII (reference code only).
- `classifyForApprove / classifyForReject`: implements the table in section 5 with `lockForUpdate` on the hold row.
- `settleOnApprove(hold, debitedAmount, actorId)` and `releaseOnReject(hold, reason, actorId)`.
`HoldService` itself is unchanged (no rewrite); the coordinator adds no direct `WalletHold::create`.

### 10.2 Controllers
`WalletWithdrawalController::submitWithdrawal`: when `isEnabledForSubmit()`, inside the existing `DB::transaction` after the wallet lock, replace `amount > balance` with `amount > available`, keep the same ValidationException; after `WithdrawRequest::create` and outbox, call `reserveFor`; add additive response field `hold_reserved: true`. Flag off: byte-identical code path.
`WithdrawRequestController`: `approveLocked` gets one added step between "amount revalidation" and the sufficiency check/debit, delegated to the coordinator; `applyReject` becomes the single rejection core returning an item result (single and bulk). Gate, ownership policy, self-approval, large-withdrawal gate, pending recheck and idempotency order is untouched; hold logic runs after them and never relaxes them. Governance `enforce` on or off does not change the hold path.

### 10.3 Balance display (additive)
`WalletResource` and the user/admin wallet endpoints add `available_balance` and `reserved_balance` (decimal strings) only when `fintech.wallet.holds_enabled` is on. Note `WalletWithdrawalController::getCurrencies` already emits a field named `available_balance` (= `wallet->balance`) today; to avoid changing it, the new reader-based values there are NOT added; the new fields go on `WalletResource` and `WalletController` only, and a code comment explains the legacy name. Flag off: identical JSON.

### 10.4 Commands (all read-only, report only, never correct)
- Extend `fintech:detect-orphan-holds`: for `withdraw_request` references, `terminal` becomes `rejected` (+ existing names) AND adds (a) approved/processing/completed withdrawal with a hold still ACTIVE, (e) hold without withdrawal (already: `reference_row_missing`), (f) duplicate holds per withdrawal.
- Extend `fintech:wallet-integrity-check` with withdrawal-specific checks, exit 1 on any violation:
  (a) approved/processing/completed withdrawal debited (a `wallet_transactions` row with `reference_type='withdraw_request'`, type `withdrawal`) AND its hold still active, or settled more than once (settled_amount > amount is DB-blocked; count of SETTLED holds per withdrawal > 1 is impossible by UNIQUE, so check duplicate debit rows for one withdrawal instead);
  (b) hold SETTLED without a matching debit row;
  (c) hold-backed withdrawal debited with its hold not SETTLED (debit without consumption);
  (d) active hold whose withdrawal is rejected (terminal, not approved);
  (e) hold without withdrawal;
  (f) more than one hold per withdrawal (cross-wallet/asset duplicates the UNIQUE cannot see);
  (g) `available < 0` (existing INV-HOLD-1).
  It also now runs only when `holds_enabled` is on (existing guard); new checks follow that guard.
- New `fintech:withdrawal-holds-status`: counts and ids only, no PII: pending/approved/etc. counts split into hold-backed (`funds_reserved_at IS NOT NULL`) vs legacy (NULL) populations, active withdrawal holds, expired holds on pending withdrawals, orphans.
- New `fintech:withdrawal-holds-rollback-check`: exit 1 while any active withdrawal hold exists; lists withdrawal ids with permitted resolutions: approve, reject, or maker-checker manual release (only when the hold is stranded).
- New `fintech:withdrawal-holds-expiry-monitor` (not added to the schedule; `fintech:expire-holds` is already scheduled every 15 min, so the monitor is documented as schedulable alongside it): finds holds approaching expiry (`expiry_warn_minutes`) and expired holds on still-pending withdrawals; emits one structured critical log per hold (cache-key de-duplicated) and one outbox event `withdrawal_hold.expiry_alert` (registered in `config/outbox_schemas.php`); no financial action.
- `ExpireHoldsCommand` unchanged. With ttl null, `expires_at` is NULL so nothing expires (the `expired()` scope requires `expires_at <= now`). With a TTL it marks the hold EXPIRED; approve of the pending withdrawal then returns `HOLD_EXPIRED`.

### 10.5 Manual hold release (maker-checker) - owner decision 4
Design goals: authorized finance personnel only, maker != checker at service and DB level, reason required, withdrawal reference required, audit, idempotent, never a database edit.

- Operation type `MANUAL_HOLD_RELEASE` on `approval_requests` (migration 2). Permission `release-wallet-hold` (seeder, idempotent) for `finance_admin` and `super_admin`. `Admin\ApprovalRequestController` generic `store/approve` are changed to refuse this type (422 "use the dedicated endpoint") so it cannot be approved without executing; this is the only touch of the existing approval controller.
- Dedicated service `App\Services\Fintech\ManualHoldReleaseService` and thin controller with routes (all auth + `can:release-wallet-hold`):
  - `POST admin/wallet-holds/release-requests` (maker): payload `hold_id`, `withdrawal_id`, `withdrawal_reference`, `reason`. Validation at submit: reason length >= `manual_release_min_reason_length`; hold exists with `reference_type = withdraw_request` and `purpose = WITHDRAWAL`; `reference_id == withdrawal_id` and, if the withdrawal exists, its `reference` equals `withdrawal_reference` (wrong reference -> 422 `reference_mismatch`); eligibility (below). Creates the approval request via `ApprovalRequestService::submit(MANUAL_HOLD_RELEASE, ...)` with `requires_step_up` true (step-up enforced only when `fintech.governance.step_up.enabled`, existing behavior).
  - `POST admin/wallet-holds/release-requests/{id}/approve` (checker): inside ONE `DB::transaction`: lock the approval row; `ApprovalRequestService::approve` (refuses checker == maker; DB CHECK `chk_maker_checker_differ` backs it); re-check eligibility under locks (withdrawal row -> wallet -> hold); `HoldService::release(holdId, reason, checkerId, correlationId)`; write an extra `financial_audit_entries` row `wallet_hold.manual_release` carrying maker, checker, reason and the withdrawal reference; any exception rolls back the approval too (request stays PENDING).
  - `POST .../{id}/reject` (checker): plain rejection via the existing service, no hold change.
- Eligibility (re-evaluated at submit and again at execution): hold is ACTIVE AND (withdrawal row is missing OR withdrawal status is `rejected`). A hold on a still-`pending` withdrawal is refused with code `reject_withdrawal_instead` (the request is rejected through the normal reject so it is never left pending without funds). Holds on approved/processing/completed withdrawals are refused with `requires_finance_investigation` (this is defect (a) in the integrity command; see open decision O4).
- Idempotency: executing against a hold already RELEASED/EXPIRED/SETTLED is a no-op: no second `hold.released` outbox/audit event, the approval request is already APPROVED so a repeat approve returns 422 "not pending" (existing `assertPending`). Second maker submit while one is PENDING is refused by the existing partial unique index `idx_approval_pending_maker_type` (one pending request per maker and type; documented limitation).
- Tests: maker == checker refusal (service and DB), missing/short reason, wrong reference, ineligible (pending withdrawal; approved withdrawal), double execution, unauthorized role (403), unauthenticated (401), atomic rollback when release fails, audit row content, no raw SQL release path.

---

## 11. Activation, mixed mode, rollback (documented in the runbook; nothing is activated)

Mixed mode (owner decision 3, D2): withdrawals pending at activation have `funds_reserved_at = NULL` and finish through the old workflow (debit at approval, no hold). No automatic backfill, ever. A future backfill needs separate finance approval, reconciliation and a reviewed migration plan (documented, not built). `fintech:withdrawal-holds-status` reports the two populations separately.

Activation (ordered, each needing separate written owner approval; Phase 2 build does none of it): preconditions (all Phase 2 tests green, integrity check clean, reconciliation green, drain or accept mixed mode, staffing for maker-checker release) -> deploy code with flags OFF -> run migrations -> verify status command shows only legacy -> set `FINTECH_WALLET_HOLDS_ENABLED=true` -> verify integrity -> set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=true` for a canary -> monitor -> abort criteria. `FINTECH_GOVERNANCE_ENFORCE` is a separate flag and is not part of this sequence.

Rollback:
1. Set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=false` first. New submissions become legacy. Existing hold-backed withdrawals still settle/release correctly because `holds_enabled` remains on. This step is always safe.
2. Drain: run `fintech:withdrawal-holds-rollback-check` (read-only). It exits 1 while any active withdrawal hold exists and lists ids. Each one must be approved, rejected, or (only if stranded) released by maker-checker.
3. Only when the check exits 0, set `FINTECH_WALLET_HOLDS_ENABLED=false`.
4. If `holds_enabled` is turned off while holds are active (violating step 2): approve and reject for those withdrawals return 409 `HOLD_SERVICE_DISABLED` with no write, so reserved funds are never silently stranded or double-handled; the fix is to turn `holds_enabled` back on and finish the drain. The runbook states the drain must complete before flag-off.
5. Schema rollback is separate and refuses destructive `down()` while active holds or hold-backed pending withdrawals exist.

---

## 12. Fault injection for crash and rollback tests

No fault hook in production code. The test worker (`tests/Support/withdrawal_governance_worker.php`, extended; it already boots the app in a child process via `proc_open`) registers a `DB::listen` callback driven by environment variables `WH_FAULT_POINT` and `WH_FAULT_MODE`:

| `WH_FAULT_POINT` | Trigger (matched on the executed SQL) | Models |
|---|---|---|
| `after_withdrawal_insert` | `insert into "withdraw_requests"` | before reserve |
| `after_reserve` | `insert into "wallet_holds"` | after reserve, before commit |
| `after_debit` | `insert into "wallet_transactions"` with reference `withdraw_request` | after debit, before settle |
| `after_settle` | `update "wallet_holds"` setting state SETTLED | after settle, before commit |
| `after_release` | `update "wallet_holds"` setting state RELEASED | after release, before status commit |

`WH_FAULT_MODE=kill`: the listener calls `posix_kill(getmypid(), SIGKILL)` (fallback `exit(137)` if the posix extension is missing; this still drops the connection without commit). The open PG transaction is aborted by the server. `WH_FAULT_MODE=throw`: the listener throws a `RuntimeException`, testing application-level rollback. After the worker exits, the parent test connects fresh and asserts atomicity: either both effects or neither (no stranded hold, no orphan withdrawal, no debit without settle, wallet balance and reserved unchanged), that `pg_stat_activity` has no leftover `idle in transaction` backend for the test database, and runs `fintech:wallet-integrity-check` and `fintech:detect-orphan-holds` programmatically for a final orphan check. Rows committed by concurrency tests are removed in `tearDown`.

The worker also gets submit actions (`submit`, `bulk_reject`) so real parallel submits, submit-vs-approve/reject races, two-approver races and approve-vs-reject races are exercised through the HTTP kernel. New concurrency tests live in `tests/Feature/Ledger/Concurrency/` (already excluded from the default suite; `phpunit.xml` is not modified). A pure assertion (not a sleep) decides each race outcome: exactly one winner, one debit, one settle, consistent final state.

---

## 13. Test plan (group `withdrawal-holds`; verify with `--list-tests`)

1. Flag-OFF characterization: submit/approve/reject/bulk responses and DB effects, wallet resource JSON identical, no `wallet_holds` rows; existing Governance/withdrawal/hotfix/bulk suites unchanged.
2. Flag ON: submit reserves exact amount; available drops; overlapping submits cannot exceed balance (second gets the existing 422 shape); approve settles+debits atomically with numbers asserted after every step; reject releases; fee case (reserve = amount, not amount - fee, not amount + fee); multi-currency wallet isolation; repeat approve/reject idempotent with row-count assertions (`wallet_transactions`, `outbox_events`, `financial_audit_entries`, `activity_log`, `wallet_holds`).
3. Codes: `HOLD_AMOUNT_MISMATCH`, `HOLD_SERVICE_DISABLED` (approve and reject, no write), `HOLD_EXPIRED` (TTL), `HOLD_MISSING`, `HOLD_STATE_INVALID`, `HOLD_NOT_ACTIVE`; reserve failure leaves no withdrawal row; debit failure rolls back the settle.
4. Governance combos (enforce on/off x gate, ownership, self-approval, large-withdrawal gate) still pass with hold-backed and legacy withdrawals; bulk mixed hold-backed + legacy per-item results and partial failures; bulk reject releases exactly once and isolates failures.
5. Crash/rollback tests via section 12 (after_withdrawal_insert, after_reserve, after_debit, after_settle, after_release, both modes).
6. Reconciliation: inject each defect (a)-(g) and assert the commands detect it, exit 1, and change no data (before/after row hashes).
7. Manual release suite (section 10.5), expiry-monitor (dedupe, outbox event registered, no financial action), rollback-check command (exit codes), status command (two populations, PII-free).
8. Real parallel-process concurrency: N parallel submits where only some fit; submit racing approve/reject on one wallet; two approvers racing on one hold-backed withdrawal; reject racing approve; assert no negative available, no orphans, tearDown cleanup, final orphan check.
9. Guest isolation: guest flows create no holds; `GuestWalletHardeningIsolationTest`, `GuestFilesDoNotReferenceGovernanceTest`, `GuestNoRegistrationNoKycTest`, ledger `GuestRegressionTest`, groups `guest-exchange-regression`, `guest-reconciliation`, `guest-manual-review-ops` run UNCHANGED.
10. Static scan: no float math (`floatval`, `(float)`, `round(`, `number_format` on money) in changed files; no `WalletHold::create` outside `HoldService`; no reference to `balance_holds` in new code.
11. Migration tests: pretend SQL, migrate, rollback refusal with an active hold, rollback when clean, re-apply.
An existing test is changed only where semantics intentionally change; each such change is listed in the report. None is expected.

---

## 14. Assumed defaults (owner to confirm)

D1 flags as in section 9 (both default false). D2/owner-3 mixed mode with marker, no backfill. D3 governance independent. D4/owner-2 repeat approve no-op. D5 superseded: manual release IS in scope via maker-checker; no TTL by default (`ttl_minutes` null). D6 bulk reject expanded behavior kept. D7 `HOLD_SERVICE_DISABLED` 409.
Additional design assumptions made here: reserve = gross `amount`; hold-backed settle needs only `holds_enabled`; `expires_at` in the past blocks approve before the job runs; manual release eligible only for ACTIVE holds on missing or rejected withdrawals; one pending release request per maker (existing unique index); generic approval endpoints refuse `MANUAL_HOLD_RELEASE`; expiry monitor not scheduled; `finance_admin` and `super_admin` hold `release-wallet-hold`.

## 15. Open decisions and residual risks recorded at design time

- O1 Table decision (section 1): `wallet_holds` vs the owner's wording `balance_holds`.
- O2 Admin wallet adjust and `ExchangeService` debits ignore holds, so `available` can go negative (section 8 row 15). Not changed in Phase 2.
- O3 Re-reservation of an expired hold on a pending withdrawal is not built; operator must reject.
- O4 Resolution of defect (a) (approved withdrawal debited but hold still active, a double reduction) has no tooling beyond detection; manual release is refused by the owner's eligibility rule.
- O5 `fintech.ledger.enabled` true makes `WalletBalanceReader` read the ledger-postings total while the debit path swallows ledger posting failures (`WalletLedgerService::emitJournalEntry`). The coordinator uses the smaller of the two available figures at submit. Ledger authoritative mode is NOT enabled or touched.
- O6 `FinancialAuditWriter` rows are gated by `fintech.audit.enabled`; INV-HOLD-3 and the manual-release audit row are only produced when that flag is on, as for all existing FE-M04 audit. Owner to confirm audit should be enabled before activation.
- O7 `wallet_holds` outbox/audit writers are no-ops (debug log) in the testing environment when the writers are not injected; tests assert via the real container bindings. To be verified during implementation (`AppServiceProvider` bindings).
- O8 The migration for `funds_reserved_at` takes a brief `ACCESS EXCLUSIVE` lock on `withdraw_requests` (ADD COLUMN NULL without default is metadata-only on PG 11+).
