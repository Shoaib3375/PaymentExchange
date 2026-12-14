# Phase 2B-2 design: available-balance guard (O2), balance fields (O5, fix 5), ledger comparison (O5), command outcomes (fix 4), 2B-1 follow-ups

Branch `fintechEngineeringIntegration`, base `25889aa2c3b56a7bc455cea88572bc1189395770` (`phase2b2-base-sha.txt`). Brief: `phase2b2-brief.md` (verbatim task text; it wins over this document wherever they differ).

Constraints that hold for every item below:
- Every reservation, governance and ledger-authoritative flag stays OFF. Nothing is enabled in `.env*`, `config/*` defaults or fixtures. Tests set flags explicitly with `config([...])`.
- `FINTECH_GOVERNANCE_ENFORCE` stays false. `fintech.ledger.authoritative` already exists (`config/fintech.php`, `ledger.authoritative`, default false) and stays false. No new flag is added in this phase.
- Guest Exchange is not touched: no file under guest controllers, guest/orders, the legacy guest exchange, guest commands, provider integrations, quote or pricing code changes. Exchange purchases get no holds.
- Money is BCMath strings only. No float casts, `round`, `number_format` in new or changed money code.

Step 1 findings (git status at start): branch clean except 5 untracked files that predate this workflow and were left untouched: `.agents/tasks/fintech-m00/phase2b1-runs/migration-demo-state.json`, `review-phase2.json`, `review-phase2.md`, `review-phase2b1.json`, `review-phase2b1.md`. Docker was running (`payment-exchange-app`, PHP 8.4.26, Laravel 13.30.1, PHPUnit 12.5.34).

---

## 1. O2 spending guard

### 1.1 Debit-path inventory (registered users and admins)

Every wallet balance change in `app/` goes through `WalletLedgerService::record()` (`app/Services/WalletLedgerService.php:42`). It locks the wallet row (`:46`, `lockForUpdate`), refuses a negative TOTAL (`:51-52`, "Insufficient wallet balance."), refuses a debit on a frozen wallet (`:55-56`), updates `wallets.balance` and mirrors a legacy journal entry (`:79`). A grep for `->debit(`, `->adjust(`, `->record(`, `increment(`/`decrement(`, `UPDATE wallets`, `DB::table('wallets')->update`, `'balance' =>` found no other writer of `wallets.balance` in `app/`.

| # | Path | Debit call (file:line) | Caller / endpoint | Who | Lock order today | Guarded? |
|---|---|---|---|---|---|---|
| D1 | Admin manual adjustment (negative amount) | `WalletLedgerService::adjust` `app/Services/WalletLedgerService.php:112` -> `record` | `Admin\WalletController::adjust` `app/Http/Controllers/Api/Admin/WalletController.php:62`, call `:82`, catch `:83` (422 `{message}`); route `POST admin/wallets/{wallet}/adjust` (`routes/api.php:427`) | admin | wallets (record `:46`) | YES (refuse if debit > available) |
| D2 | Registered-user exchange, SELL leg (source currency debited at creation) | `WalletLedgerService::debit` `app/Services/ExchangeService.php:71` inside `DB::transaction` `:68` | `Api\ExchangeRequestController::store` `app/Http/Controllers/Api/ExchangeRequestController.php:70`, catch `:71` (422 `{message}`); route `POST exchange-requests` (auth group, `routes/api.php:207`) | registered user (`createForUser(User $user)`, never guest) | wallets (record `:46`); the exchange_requests row is created AFTER the debit, nothing else locked | YES |
| D3 | Registered-user exchange, BUY completion (source currency debited at completion) | `WalletLedgerService::debit` `app/Services/ExchangeService.php:174`, inside `if ($request->user_id)` `:161` and `DB::transaction` `:160` | `Admin\ExchangeRequestController::complete` `app/Http/Controllers/Api/Admin/ExchangeRequestController.php:75`, call `:78`, catch `:79` (422 `{message}`) | admin action on a registered user's request (`user_id` not null); guest rows (`user_id` null) skip the whole wallet block | wallets(to) credit `:163` -> wallets(from) debit `:174`; the exchange_requests row is NOT locked (pre-existing, see 1.6) | YES |
| D4 | Withdrawal approval, LEGACY population (no hold) | `WalletLedgerService::debit` `app/Http/Controllers/Api/Admin/WithdrawRequestController.php:245` | `approve()` `:120` and `bulkAction()` `:493`, both through `approveLocked()` `:175` | admin | withdraw_requests (`lockAndRefresh`) -> wallets (`:212`) -> (holds only if a hold row exists, `classify` `:232`) -> record re-locks the wallet (no-op) | YES, with holds on (see OD-B2-1) |
| D5 | Withdrawal approval, HOLD-BACKED population | same call `:245`, then `settleOnApprove` `:257` | same | admin | withdraw_requests -> wallets -> balance_holds (`classify`, FOR UPDATE) -> record (wallet re-lock) -> HoldService `fullSettle` (wallet then hold) | EXEMPT (a) |
| D6 | O4 hold repair, branch A | `WalletLedgerService::debit` `app/Services/Fintech/RepairWithdrawalHold.php:283`, then `fullSettle` `:293` | `repairA()` `:275`, reached from the maker-checker HOLD_REPAIR execution (`DB::transaction` `:229`) | finance admin (checker) | approval_requests (`:176`) -> withdraw_requests (`:416`) -> wallets (`:438`) -> balance_holds (`:439`) -> record (wallet re-lock) | EXEMPT (b) |

Fee debits: none exist as separate wallet movements. The exchange fee is part of `ExchangeRequest.fee` / `receive_amount` computed by `FeeCalculator` (`ExchangeService.php:57`); the withdrawal fee is inside the gross `amount` (`WalletWithdrawalController.php` submit). So D2 and D3 are the only registered-user exchange debit points. Orders, quotes, `LiquidityRouter`, `ExecuteProviderOrder`, `VerifyPayout`, `OrderService` and every provider integration never touch `wallets` (grep for `Wallet`, `wallet_id`, `WalletLedger`, `->balance` in `app/Services/OrderService.php`, `app/Exchange/**`, `app/Jobs/**`, quote/order controllers: no match except a docblock in `ReconcileWalletBalances`).

Credits (never guarded, exempt (c)): exchange reject refund `ExchangeService.php:131`, exchange completion credit `:163`, withdrawal reject refund `WithdrawRequestController.php:456`, deposits `DepositRequestController.php:128,233` (deposit behavior must not change), referral rewards `ReferralService.php:105,168`, positive admin adjustments.

Not debits: withdrawal SUBMIT (`WalletWithdrawalController.php:185-222`) does not move `wallets.balance`; with holds on it already compares against available (`availableForWithdrawal`, `:192`) and reserves via `reserveFor` (`:219`). Unchanged.

### 1.2 The single shared check

New `App\Services\Fintech\AvailableBalanceGuard` (final, no state), called from exactly one place: `WalletLedgerService::record()` for every NEGATIVE amount, after the existing two checks (negative total, frozen), so today's error precedence and messages are unchanged and the guard only adds refusals in cases that succeed today.

- Active only when `config('fintech.wallet.holds_enabled')` is true. With holds off it returns before any query: no extra SQL, same messages, same rows, byte-for-byte identical (characterization tests per path).
- Inputs: the LOCKED wallet row from `record()` and the absolute debit amount.
- `total` = the locked `wallets.balance` (operational source, O5). It does NOT use `WalletBalanceReader::getBalance()['total']`, which switches to the ledger when `fintech.ledger.enabled` is true.
- `reserved` = SUM(`amount - settled_amount`) of active (PENDING, RESERVED, PARTIALLY_SETTLED) wallet-kind `balance_holds` rows for (wallet_id, asset_id = wallet.currency_id). A new public method `WalletBalanceReader::reserved(int $walletId, int $assetId): string` exposes the existing private `computeReserved()` (no new query shape; `getBalance()` keeps its behavior).
- `available = bcsub(total, reserved, 18)`; refuse when `bccomp(debit, available, 18) > 0`.
- Refusal: `App\Exceptions\Fintech\InsufficientAvailableBalanceException extends InvalidArgumentException` with `public const CODE = 'INSUFFICIENT_AVAILABLE_BALANCE'`, a fixed message ("Insufficient available balance: part of the balance is reserved by pending operations."), and read-only properties total/reserved/available/requested (decimal strings, no PII). Extending `InvalidArgumentException` means every existing `catch (InvalidArgumentException)` (D1 `:83`, D2 `:71`, D3 `:79`) still answers 422 with its existing shape and rolls the transaction back. One structured log line `fintech.available_balance_guard.refused` (wallet_id, currency_id, context, amounts; no user data).
- Two read methods for callers that use result codes instead of exceptions: `shortfall(Wallet $locked, string $debit): ?array` (null when allowed) and `assertCanDebit(...)` (throws). `record()` uses `assertCanDebit`; D4 pre-checks with `shortfall` so it can return its normal per-item result.

Why reading holds after the wallet lock is race-free: every writer of wallet-kind hold rows locks the wallet row first (`HoldService.php:112` reserve, `:230`, `:327`, `:385`, `:439`; `ManualHoldReleaseService.php:101-105`; `RepairWithdrawalHold.php:438-439`; expiry goes through HoldService). While `record()` holds the wallet lock no hold for that wallet can be created, settled or released, and a committed one is visible under READ COMMITTED. Two debits on one wallet serialize on the same row lock, so the second sees the first's new balance. Two debits racing against reserved funds can therefore never both pass.

### 1.3 Exemptions (by design)

- (a) Hold-backed withdrawal settlement (D5). The debit consumes its own reservation, so it is compared against TOTAL (the existing check at `WithdrawRequestController.php:240`) and settled in the same transaction (`:257`), exactly as Phase 2 does. Mechanism: a new `WalletLedgerService::debitConsumingHold(Wallet, string $amount, int $holdId, string $type, ?string $refType, ?int $refId, ?string $note, ?int $createdBy)`. Inside `record()` the guard verifies, under the wallet lock, that hold `$holdId` is wallet-kind, active, belongs to this wallet and currency, and that its remaining amount equals the debit; only then is the available check skipped. A mismatch refuses with a `LogicException` (rolls back; never silently falls through). `approveLocked` calls `debitConsumingHold` when `$holdCtx['hold'] !== null` and `debit` otherwise. The exemption cannot be obtained by passing an arbitrary id.
- (b) O4 repair branch A (D6). Same rule and same method: `repairA` switches from `debit` to `debitConsumingHold($wallet, $amount, $hold->id, ...)`. Its existing exact-amount verification after `fullSettle` stays.
- (c) Reversals, refunds and every other credit: positive amounts never reach the guard.
- (d) Guest Exchange: never touches wallets. Proof: `GuestExchangeController` and guest/orders do not reference `WalletLedgerService`, `Wallet` writes or `ExchangeService` (grep), `ExchangeService::complete` and `reject` skip the wallet block when `user_id` is null (`:161`, `:129`), the existing guards `WithdrawalHoldGuardsTest::test_guest_code_never_references_holds_or_the_withdrawal_coordinator`, `GuestWalletHardeningIsolationTest`, `GuestGovernanceIsolationTest` and `HoldService` refusing guest references stay unchanged, plus the new isolation test (5b).

### 1.4 Per-path behavior with holds ON (holds OFF: identical to today)

| Path | Refusal response (holds on, debit > available) | State after refusal |
|---|---|---|
| D1 admin adjust | 422 `{message, code: INSUFFICIENT_AVAILABLE_BALANCE}`. The `code` key is additive; `Admin\WalletController` (admin wallet code, not exchange code) gets one extra `catch (InsufficientAvailableBalanceException)` before the generic catch | no wallet tx, no journal, no activity log (as today's 422) |
| D2 exchange sell create | 422 `{message}`: the existing shape from the unchanged catch at `ExchangeRequestController.php:71`; the message is the fixed guard text | transaction rolled back; no exchange_requests row, no idempotency cache entry. Same end state as today's "Insufficient wallet balance." path (the proof file is stored before the service call today too) |
| D3 exchange buy complete | 422 `{message}` from the unchanged catch at `Admin\ExchangeRequestController.php:79` | whole transaction rolled back, including the to-wallet credit; request stays `approved`, no referral reward, no notification. Same end state as today's insufficient path |
| D4 legacy withdrawal approve | single approve: 422 with the existing validation shape (`message`, `errors.amount`) plus an additive `code: INSUFFICIENT_AVAILABLE_BALANCE`; bulk: per-item `status=failed, code=INSUFFICIENT_AVAILABLE_BALANCE` | nothing written (pre-check returns a `failed` item before the debit, like `INSUFFICIENT_FUNDS` today) |
| D5, D6 | exempt | unchanged |

No change to `ExchangeService`, the exchange controllers, pricing, quotes, providers or any order/exchange state machine. The only registered-user exchange "touch" is the shared guard inside `WalletLedgerService::record()`, which the exchange code already calls. The guard condition for D2 and D3 is reached only for registered users: D2 is `createForUser(User)`, D3 is inside `if ($request->user_id)`. No guest-shared code path needs changing, so the STOP condition in the brief does not apply.

### 1.5 Admin adjust policy

A negative adjustment that would spend reserved funds is refused. No override, force flag or alternative endpoint is added in this phase (OD-B2-2). A future audited path would be a maker-checker approval type (like MANUAL_HOLD_RELEASE) that first releases the specific hold through HoldService; that is an owner decision.

### 1.6 Lock order per path (unchanged by this design)

- D1: wallets -> (read) balance_holds.
- D2: wallets -> (read) balance_holds. exchange_requests is inserted afterwards.
- D3: wallets(to) -> wallets(from) -> (read) balance_holds. Pre-existing: the exchange_requests row is not locked and two different wallets are locked in to/from order. Not changed here (exchange state machine is out of scope); recorded as a remaining risk.
- D4: withdraw_requests -> wallets -> balance_holds (only when a hold exists) -> wallets (re-lock, no-op) -> (read) balance_holds.
- D5: withdraw_requests -> wallets -> balance_holds (FOR UPDATE) -> wallets (re-lock) -> (read) own hold -> HoldService fullSettle.
- D6: approval_requests -> withdraw_requests -> wallets -> balance_holds -> wallets (re-lock) -> (read) own hold -> fullSettle.

No path locks balance_holds before wallets, so the guard adds no new lock edge.

### 1.7 Tests for item 1 (group `phase2b2`)

Per path D1-D4: refused when spending reserved funds (exact response shape and code), allowed within available, holds-off characterization (same status, body, rows, wallet balance, wallet tx count, journal count as today, plus no `balance_holds` query issued). D5/D6: unchanged with other holds present. D2/D3: order/request state after refusal equals the state today's insufficient-funds path produces. `debitConsumingHold` refuses a wrong, foreign, terminal or amount-mismatched hold. Real parallel processes (`tests/Feature/Ledger/Concurrency/`, existing harness style): two debits racing on reserved funds (exactly one passes, available never negative), admin adjust racing withdrawal submit, exchange sell debit racing a hold-backed withdrawal settle.

---

## 2. O5 balance standardization and fix 5

### 2.1 Wallet balance APIs found

| Endpoint | Code | Today |
|---|---|---|
| `GET wallets`, `GET wallets/{currency}` (user) | `Api\WalletController::index/show` -> `WalletResource` | `balance`, `frozen_balance`, `pending_balance` (decimal:8 strings); `available_balance` and `reserved_balance` only while holds are on, computed from `WalletBalanceReader::getBalance()` (ledger total when `fintech.ledger.enabled`) |
| `GET admin/wallets`, `admin/wallets/{wallet}`, `admin/users/{user}/wallets`, freeze/unfreeze/adjust responses | `Admin\WalletController` -> `WalletResource` | same as above |
| `GET withdrawal/currencies` | `WalletWithdrawalController::getCurrencies` `app/Http/Controllers/Api/WalletWithdrawalController.php:24`, field `:55` | `available_balance` = raw `wallets.balance` (TOTAL), `'0.00000000'` without a wallet |
| Finance dashboard summary | `Admin\FinanceDashboardController::summary` | per-ASSET aggregates (`customer_liabilities_by_asset`, `available_funds_by_asset` = SUM(balance) - SUM(active holds), `reserved_funds_by_asset`), scale 8 strings. Not a per-wallet API; already total-minus-reserved semantics. Unchanged |
| Internal investigation `userWallets` | `Api\Internal\InternalInvestigationController.php:228` | raw Wallet model for the AGIO service. Data contract owned by agio-investigation (OD-2). Unchanged |
| Admin global search | `Api\Admin\DashboardController.php:102-118` | display badge `number_format(balance, 2)`; a search hint, not a balance API. Unchanged (pre-existing float formatting, out of scope) |
| Ledger browse | `Admin\LedgerBrowseController.php:197-198` | ledger ACCOUNT balance/held/available, not wallets. Unchanged |

### 2.2 One presenter

- `WalletBalanceReader::operationalView(int $walletId, int $assetId, ?string $walletBalance = null): array{total_balance, reserved_balance, available_balance}` (new method; `getBalance()` unchanged): total = `wallets.balance` (operational, never the ledger), reserved = active wallet-kind holds when `holds_enabled` is true, `'0'` (no query) when false, available = total - reserved. All three formatted with `bcadd(x, '0', 8)`.
- A batch variant `operationalViews(Collection $wallets)` issues one `GROUP BY wallet_id` reserved query for a list (used by index endpoints and withdrawal-currencies; no N+1). With holds off it issues no query.
- `App\Http\Resources\Concerns\PresentsWalletBalances` (trait) maps the view into the three keys. Used by `WalletResource` (always adds the three keys; keeps `balance`, `frozen_balance`, `pending_balance` with today's values and types; keeps its holds-on `available_balance`/`reserved_balance`, now equal to the standardized values) and by `getCurrencies`.

Scale decision (OD-B2-3): fixed scale 8 for every currency, not `currencies.decimal_places`. Reason: `wallets.balance` is `numeric(24,8)` for every currency and `decimal_places` in the dev DB ranges 0..18 (1259 crypto at 8, 185 at 18, 7 fiat at 2, 4 at 0, others). Formatting to `decimal_places` would truncate stored precision for currencies below 8 (so `total != reserved + available` could appear) and pad 18-decimal currencies, changing today's byte-identical `available_balance` (`"100.00000000"`). Scale 8 equals the storage scale, keeps every existing value byte-identical and is the same for all three keys. Client display rounding by `decimal_places` stays a client concern.

### 2.3 Fix 5 option evaluation

| | (i) versioned field / route | (ii) correct in place + `legacy_total_balance` |
|---|---|---|
| `available_balance` always means total - reserved everywhere | No. The unversioned response keeps `available_balance` = total, so the same name keeps two meanings for every client that does not opt in | Yes, on every endpoint |
| Numbers with holds off | identical | identical (reserved = 0, so total == available, byte-identical string) |
| Numbers with holds on | old clients keep seeing total and can submit a withdrawal that the hold check then refuses (422 "Insufficient balance") | old clients see a smaller, correct number; the withdrawal page's "Use max" and `max` attribute become correct |
| Cost | new version negotiation path (query/header/route), two code paths, docs for both | one field corrected, one field added |
| Breakage risk | none now, but the wrong meaning lives on until a sunset | none while holds are off; once holds are on, a client that used `available_balance` as "total" would see less (the intended meaning) |

Choice: option (ii). Response of `GET withdrawal/currencies` per currency: existing keys unchanged except `available_balance` (now total - reserved, scale 8; byte-identical with holds off), plus `legacy_total_balance` (raw total, today's old `available_balance` value, deprecated on arrival), `total_balance`, `reserved_balance` (standardized). Activation implication, documented: once `fintech.wallet.holds_enabled` is turned on, `available_balance` shrinks by the reserved amount for wallets with pending hold-backed withdrawals; clients that need the gross figure must read `total_balance`. Timeline in `docs/fintech/API_BALANCE_FIELDS.md`: `legacy_total_balance` deprecated immediately, kept at least until 90 days after holds are enabled in production, removal is a separate owner-approved change (proposed, not decided).

Frontend: `frontend/app/(app)/withdrawal/page.tsx:10-12,89,113,219,228` and `frontend/lib/api/index.ts:111`, `frontend/lib/hooks/index.ts:337-343` read only `available_balance` for "has balance", the `max` attribute and "Use max". Under option (ii) they display the correct spendable amount, so no frontend change is needed (brief: update only if it would display wrong values). No frontend file changes, so Jest and tsc are not required. The admin ledger page's `available_balance` is a ledger-account field (unrelated).

Docs: there is no OpenAPI for wallet endpoints (only `docs/fintech/openapi/admin-*`, `investigation-v1.yaml`), so create `docs/fintech/openapi/wallet-balances-v1.yaml` (user wallets index/show, admin wallets index/show/user wallets, withdrawal currencies; `legacy_total_balance` marked `deprecated: true`; all balances `type: string`, pattern `^-?\d+\.\d{8}$`) and `docs/fintech/API_BALANCE_FIELDS.md` (field meanings, before/after table, deprecation timeline, activation implication). Update the stale comment in `WalletResource` about the "legacy available_balance".

### 2.4 Tests for item 2

Every endpoint in 2.1 that changes: the three keys present and JSON strings with exactly 8 decimals; existing keys unchanged (value and type) against a pre-change characterization; holds off: `available_balance == total_balance == balance`, reserved `0.00000000`, withdrawal-currencies `available_balance` byte-identical to today's value and to `legacy_total_balance`; holds on with a hold: available = total - reserved; no-wallet currency: `'0.00000000'` everywhere; ledger enabled does not change total (operational source).

---

## 3. O5 continuous ledger comparison

### 3.1 Service and command

- `App\Services\Fintech\WalletLedgerComparator` (read-only) and `fintech:wallet-ledger-compare {--wallet=} {--json} {--allow-skip}` (`app/Console/Commands/Fintech/WalletLedgerCompareCommand.php`). Operational `wallets.balance` stays the source; nothing is corrected, posted or overwritten.
- Reads run in one `REPEATABLE READ READ ONLY` transaction (same technique as `fintech:ledger-trial-balance`) so the wallet and ledger figures come from one snapshot; case writes happen afterwards in their own short transactions.
- Ledger disabled (`fintech.ledger.enabled` false): every wallet is `NOT_COMPARABLE` (reason `ledger_disabled`); never PASS.
- Mapping per wallet (user_id, currency_id): user-owned ledger accounts of customer kind, i.e. legacy `account_type = 'customer_asset'` (the account `WalletLedgerService` mirrors every wallet movement into, `LedgerService::customerAssetAccount`) or v2 `account_type_code = 'USER_LIABILITY'`. Exactly one -> compare via `LedgerBalanceReader::balance()` (credit - debit for both, normal side C). None -> `NOT_COMPARABLE` (`no_ledger_account`). More than one -> `NOT_COMPARABLE` (`ambiguous_ledger_mapping`), listed, no case (the tool does not guess which engine is right). Asset resolution failure in `LedgerBalanceReader` -> `NOT_COMPARABLE` (`asset_unresolved`).
- Comparison at scale 18 with BCMath after normalizing both sides; result `MATCH` or `DRIFT` with `difference = operational - ledger` (decimal string).
- Exit: 0 PASSED only when at least one wallet was compared and every compared wallet is MATCH; 1 FAILED on any DRIFT; 3 SKIPPED when nothing was comparable (first line `SKIPPED: <reason>`, JSON `outcome: "skipped"`); 2 USAGE for an invalid `--wallet`. `--allow-skip` turns 3 into 0 (fix 4).
- JSON: `{outcome, database, compared, matched, drift, not_comparable, results: [{wallet_id, currency, status, operational, ledger, difference, ledger_account_id, reason, case_id}]}`. Ids, currency codes and amounts only, never names, emails, addresses.

### 3.2 Drift cases (idempotent, never auto-correct)

- Reuse case type `wallet_ledger_drift` (already in the `reconciliation_cases_case_type_check` CHECK and in `fintech.reconciliation.severity.by_case_type` as critical). No migration is needed.
- One OPEN case per wallet: `internal_ref = 'wallet:<id>'`, `source_a = 'wallet'`, `source_b = 'ledger'`, `asset_code`, `amount_a` (operational), `amount_b` (ledger), `difference_amount`, severity from the existing `SeverityClassifier`, `evidence` {wallet_id, currency_id, ledger_account_id, engine, compared_at, command}. Idempotency without a schema change: inside the write transaction take `pg_advisory_xact_lock(hashtext('wallet_ledger_drift:wallet:<id>'))`, then create only if no case with that `case_type` + `internal_ref` is in an open status (open, investigating, action_required, awaiting_provider, awaiting_approval, escalated). A re-run reports the existing case id and writes nothing. A changed difference on a re-run does not modify the case (evidence stays as opened; the run output shows the current figures).
- Monitoring hook: one structured log line per run (`fintech.wallet_ledger_compare`, counts) and per drift (`fintech.wallet_ledger_drift`, ids and amounts), plus one outbox event `wallet.ledger_drift_detected` (v1.0) written in the same transaction as a NEW case only, registered in `config/outbox_schemas.php` with required fields (case_id, wallet_id, currency, operational, ledger, difference).
- Not added to `routes/console.php`. Recommended cadence (owner/ops decision, OD-B2-5): hourly, and after the daily `fintech:reconcile WALLET_BALANCE` (01:00), once the ledger is enabled.

### 3.3 Documentation

`docs/fintech/LEDGER_AUTHORITY.md`: target source of truth = ledger; current = operational `wallets.balance`; the comparison, mapping, statuses and exit codes; why `WalletBalanceReader::getBalance()` still sums every user-owned account (latent double count if both engines hold accounts for one wallet, recorded as risk, not changed); preconditions for `fintech.ledger.authoritative` (key exists, stays false): owner written approval, governance enforced and signed off (M09a), a sustained clean comparison (zero DRIFT, zero ambiguous mappings over an owner-agreed window), opening balances posted and reviewed, independent ledger review, finance sign-off.

### 3.4 Tests for item 3

MATCH (legacy account mirrors the wallet); DRIFT injected by a direct posting or wallet update in the fixture; NOT_COMPARABLE for ledger off, no account, ambiguous mapping; exit codes 0/1/3/2 and `--allow-skip`; `--wallet` filter; one case on two runs (and under two parallel runs); no change to wallets, postings or journal entries (fingerprint); no PII in text or JSON output; outbox event only for a new case.

---

## 4. Fix 4: SKIPPED versus PASSED

### 4.1 Convention

Trait `App\Console\Concerns\ReportsCheckOutcome`:
- `EXIT_PASSED = 0`, `EXIT_FAILED = 1`, `EXIT_SKIPPED = 3`. Existing extra codes stay (for example 2 USAGE in the preflight).
- `skipped(string $reason): int` prints `SKIPPED: <reason>` as the FIRST output line (before anything else) and returns 3, or 0 when `--allow-skip` was passed (it then also prints `SKIPPED (allowed by --allow-skip): exit 0`).
- `passed(string $summary)` / `failed(string $summary)` append a final `OUTCOME: PASSED|FAILED - <summary>` line; existing output lines (tested strings such as `Found N suspect holds`, `Pairs checked`) stay.
- Commands with `--json` put `outcome: "passed"|"failed"|"skipped"` (and `skip_reason`) in the JSON.
- Each adopting command adds `{--allow-skip : Exit 0 instead of 3 when the check is skipped (for callers that intentionally run it with the feature off)}`.

### 4.2 Inventory (grep of every `fintech:*` signature for flag reads and early returns)

| Command | Skips on | Old exit (skip / findings) | New exit (skip / findings) | Change |
|---|---|---|---|---|
| `fintech:wallet-integrity-check` | `holds_enabled` false | 0 / 1 | 3 / 1 | REQUIRED; skip -> 3 |
| `fintech:detect-orphan-holds` | `holds_enabled` false | 0 / 0 (suspects only printed) | 3 / 1 | REQUIRED; skip -> 3; suspects > 0 -> FAILED 1 (OD-B2-6) |
| `fintech:withdrawal-holds-rollback-check` | no flag; skips only if the wallet-hold columns of `balance_holds` are missing (today: SQL error) | n/a / 1 | 3 / 1 | REQUIRED; outcome lines; message (a) fix in 5d |
| `fintech:migration-rollback-preflight` | no flag; nothing evaluated when the planned list is empty or contains no registered Phase 2 migration (today exit 0 "SAFE") | 0 / 1 | 3 / 1 (usage 2 kept) | REQUIRED; "nothing evaluated" -> 3 |
| `fintech:wallet-ledger-compare` (new) | ledger disabled or nothing comparable | - | 3 / 1 (usage 2) | REQUIRED |
| `fintech:expire-holds` | `holds_enabled` false ("Nothing to do") | 0 | 3 | action command; scheduled every 15 min, so the schedule entry in `routes/console.php` gains `--allow-skip` to keep the scheduler's exit 0 while holds are off (OD-B2-9) |
| `fintech:reconcile` | `reconciliation.enabled` false | 2 (same code as a run failure) | 3 | skip now distinct from failure (exit stays non-zero; daily schedule unchanged) |
| `fintech:withdrawal-holds-repair` | `repair_enabled` false with `--execute` | 6 SKIPPED | 6 | unchanged: 3 already means NOTHING_TO_DO there and both codes are documented and tested (OD-11 kept, OD-B2-8) |
| `fintech:withdrawal-holds-status`, `withdrawal-holds-expiry-monitor` | no flag gate (they report flags or run regardless) | 0 | 0 | none |
| `fintech:reconciliation-status` | shows DB rows in shadow mode; never skips; documented "always exits 0", scheduled | 0 | 0 | none |
| `fintech:monitoring-report` | not on a flag (only when monitoring tables are missing) | 0 | 0 | none (schema, not flag; follow-up) |
| `fintech:monitoring-self-check`, `compliance-integrations-status`, `permission-history-check`, `access-review` | report flag values, never skip | 0/1 | unchanged | none |
| `fintech:ledger-shadow-compare`, `ledger-trial-balance`, `audit-verify`, `outbox-status`, `detect-stuck-outbox`, `replay-outbox`, `custody-untagged-accounts`, `assets-backfill-plan`, `workflow-status`, `recover-workflows`, `expire-approval-requests` | no flag gate | unchanged | unchanged | none |
| `fintech:investigation-issue-token`, `investigation-revoke-tokens` | no flag gate (the investigation API gate is HTTP 503, not a command) | unchanged | unchanged | none |
| `fintech:holds-migrate-storage` | not a flag skip (schema missing -> `SKIPPED:` exit 1; refuses when holds are on) | 1 | 1 | none (data-migration tool; follow-up) |
| `fintech:guest-reconcile` (2 disabled), `guest-reconciliation-report` (0 disabled), `guest-manual-review-sla --emit-breaches` (0 disabled) | `reconciliation.enabled` / `guest.manual_review.enabled` | as today | as today | NOT changed: guest-order code under Guest Exchange protection; `GuestReconciliationGuardsTest:54-55` asserts these exits and must stay unchanged (OD-B2-7) |
| `fintech:guest-manual-review-readiness`, `guest-legacy-exchange-readiness`, other `guest-*` | no flag skip (readiness returns FAILURE when not ready) | unchanged | unchanged | none |

REQUIRED operational checks (never exit 0 when skipped unless `--allow-skip`): `wallet-integrity-check`, `detect-orphan-holds`, `withdrawal-holds-rollback-check`, `migration-rollback-preflight`, `wallet-ledger-compare`.

### 4.3 Existing tests and docs that change

- `tests/Feature/WithdrawalHolds/WithdrawalHoldCommandsTest.php:174` asserts exit 0 for `detect-orphan-holds` with at least 4 suspects; becomes 1 (intended, OD-B2-6).
- No existing test asserts exit 0 on a skipped required check (checked: `WalletIntegrityCheckCommandTest`, `OrphanDetectionCommandTest`, `WithdrawalHoldLifecycleTest`, `HoldExpiryCommandTest`, the concurrency harness all run with holds on). `PhaseTwoRollbackGuardTest::test_preflight_usage_and_non_phase_two_migrations_are_reported_honestly` and `StagingRollbackDrillTest` are re-checked in step 3; any assertion that changes is listed in the report.
- Runbooks/docs updated: `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` (sections 1, 4, 5, 8: exit codes, `--allow-skip`, required list), `WALLET_RESERVATION.md` 8.1-8.3 ("detect-orphan-holds returns exit code 0 always" becomes false), `RECONCILIATION.md` (`fintech:reconcile` exit 3 when disabled), new `docs/fintech/COMMAND_OUTCOMES.md` (convention, table above, `--allow-skip`).

---

## 5. Phase 2B-1 review follow-ups

- (a) Scanner (`tests/Unit/Architecture/HoldSingleWriterTest.php`): add write patterns for `WalletHold::(where|whereKey|whereIn|query|lockForUpdate|find|findOrFail)(...)...->(update|delete|increment|decrement|forceDelete|upsert|insert|save)`, relation writes `->(holds|walletHolds|balanceHolds)()->(create|createMany|update|delete|insert|upsert|forceCreate)`, `DB::table('balance_holds')` chains split across lines (statement-level match that tolerates closures/arrays), and builders assigned from `HoldStore::wallet()` / `WalletHold::query()` to a variable that is later written (`$q = HoldStore::wallet(); ... $q->update(`). One self-test write sample per new pattern and read samples that must not match (the current read shapes in `FinanceDashboardController`, `ManualHoldReleaseService`, `DetectOrphanHoldsCommand`). The allow-list stays explicit (same 5 entries); the full `app/` scan must stay clean, and any new hit is a real offender to report, not to allow-list silently.
- (b) New `tests/Feature/Phase2b2/GuestHoldIsolationTest.php` (group `phase2b2`, existing guard tests untouched): with `holds_enabled`, `withdrawal_holds.enabled` and `repair_enabled` all on, drive the guest flows (guest/orders create and status, legacy guest exchange create/show/proof while `legacy_exchange.enabled` default true, guest reconciliation where enabled in the test) and assert zero wallet-kind `balance_holds` rows and zero `wallet_holds` rows whose reference is a guest reference (guest order uuid/id, guest exchange reference/id, `reference_type` in guest types), and that HoldService refuses guest reference types.
- (c) Notices: the step 4 2B-1 full-suite log only has the count (129), not the details. Rerun with `--display-phpunit-notices` (first on directories touched by Phase 2/2B: `tests/Feature/WithdrawalHolds`, `tests/Feature/Phase2b1`, `tests/Feature/Phase2b2`, `tests/Unit/Architecture`, `tests/Feature/Fintech`, `tests/Unit/Fintech`; then the final full run also uses the flag). Classify by message and source file, check `git log` for whether the file belongs to Phase 2/2B (commits since `93a4aa4`), fix only those (typically metadata such as doc-comment annotations next to attributes, or tests without assertions) without behavior change, list the rest as pre-existing with evidence (file, message, introducing commit).
- (d) Messages: `WithdrawalHoldsRollbackCheckCommand::resolution()` default branch and `ManualHoldReleaseService.php:171` message (plus the class docblock at `:23`) point at the repair procedure: "approved withdrawal with an active hold: use the hold repair procedure (fintech:withdrawal-holds-repair dry-run, then a HOLD_REPAIR maker-checker approval; runbook section 8)". The error CODE `requires_finance_investigation` stays (stable API value asserted by `ManualHoldReleaseTest:173,209`); only the message text changes (OD-B2-10).
- OD-12 unchanged: no migration semantics change. `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 4 states that `fintech:migration-rollback-preflight` is mandatory before any rollback and that a rollback must be single-step (`--step=1`, repeated with a preflight before each step) whenever the preflight reports `PARTIAL ROLLBACK RISK`.

---

## 6. Step plan

- Step 2 (guard-and-balances): `AvailableBalanceGuard`, `InsufficientAvailableBalanceException`, `WalletBalanceReader::reserved/operationalView/operationalViews`, `WalletLedgerService::record` hook + `debitConsumingHold`, D4/D5 wiring in `WithdrawRequestController::approveLocked` and `approve()` response mapping, D6 in `RepairWithdrawalHold::repairA`, `Admin\WalletController::adjust` additive `code`, `PresentsWalletBalances`, `WalletResource`, `getCurrencies` (option ii), OpenAPI + `API_BALANCE_FIELDS.md`, tests for items 1-2 (including parallel-process concurrency).
- Step 3 (compare-commands-followups): comparator + command + outbox schema + `LEDGER_AUTHORITY.md`; `ReportsCheckOutcome` and the command changes in 4.2 (+ schedule `--allow-skip` for expire-holds); follow-ups 5a-5d; runbook/doc updates; tests.
- Step 4 (verify-report): suites listed in the brief, strictly sequential, raw outputs in `phase2b2-runs/`, report `docs/fintech/milestone-reports/PHASE2B2-AVAILABLE-BALANCE-REPORT.md`.

Production files expected to change (anything else found in the step 4 diff review must be justified or reverted): `app/Services/WalletLedgerService.php`, `app/Services/Fintech/{AvailableBalanceGuard (new), WalletBalanceReader, WalletLedgerComparator (new), RepairWithdrawalHold, ManualHoldReleaseService}.php`, `app/Exceptions/Fintech/InsufficientAvailableBalanceException.php` (new), `app/Http/Controllers/Api/Admin/{WalletController, WithdrawRequestController}.php`, `app/Http/Controllers/Api/WalletWithdrawalController.php` (getCurrencies only), `app/Http/Resources/WalletResource.php`, `app/Http/Resources/Concerns/PresentsWalletBalances.php` (new), `app/Console/Concerns/ReportsCheckOutcome.php` (new), `app/Console/Commands/Fintech/{WalletIntegrityCheck, DetectOrphanHolds, WithdrawalHoldsRollbackCheck, MigrationRollbackPreflight, ExpireHolds, Reconcile, WalletLedgerCompare (new)}Command.php`, `config/outbox_schemas.php`, `routes/console.php` (one `--allow-skip`). Explicitly NOT changed: `ExchangeService.php`, both `ExchangeRequestController`s, every guest file, providers, quotes, pricing, orders, deposits, `config/fintech.php`, `.env*`, `phpunit.xml`, `docker-compose.yml`, migrations (none planned).

---

## 7. Owner decisions and follow-ups

| ID | Decision | Default taken in this phase |
|---|---|---|
| OD-B2-1 | With holds on, LEGACY (non-hold) withdrawal approvals are guarded against available, so an old-population approval can be refused when other holds reserve the funds. Alternative: exempt legacy approvals (they would then spend reserved funds) | guarded (O2: prevent spending reserved funds) |
| OD-B2-2 | Admin override to spend reserved funds | none; refusal only. Future: audited maker-checker path that releases the hold first |
| OD-B2-3 | Balance string scale | 8 (storage scale) for all currencies, not `decimal_places` |
| OD-B2-4 | Fix 5 strategy | option (ii): `available_balance` corrected in place, `legacy_total_balance` added and deprecated; activation shrinks `available_balance` by reserved |
| OD-B2-5 | Ledger compare cadence | not scheduled; recommended hourly and after the 01:00 reconcile once the ledger is enabled |
| OD-B2-6 | `detect-orphan-holds` exits 1 when suspects are found | applied (FAILED), one existing test assertion updated |
| OD-B2-7 | Guest reconciliation/SLA commands keep their skip exit codes | unchanged (Guest Exchange protection, guard test) |
| OD-B2-8 | `withdrawal-holds-repair` keeps SKIPPED = 6 | kept (3 = NOTHING_TO_DO there) |
| OD-B2-9 | Scheduled `fintech:expire-holds` runs with `--allow-skip` | applied, scheduler exit unchanged |
| OD-B2-10 | Manual release keeps code `requires_finance_investigation`, new message | applied |
| OD-B2-11 | Exchange endpoints return the refusal in their existing `{message}` shape without a `code` key (adding one would touch exchange controllers) | applied; `code` only on admin adjust and withdrawal approve |
| OD-B2-12 | Client migration for balance fields (`legacy_total_balance` removal date) | proposed: not before 90 days after production holds activation |
| OD-12 | Partial multi-step rollback | unchanged; runbook mandates preflight and `--step=1` on PARTIAL ROLLBACK RISK |

Remaining risks to carry into the report: D3 does not lock the exchange request row (pre-existing double-complete race, exchange state machine out of scope); `WalletBalanceReader::getBalance()` sums every user-owned ledger account when the ledger is on; the investigation wallet contract and the finance dashboard keep their own shapes; Pint and the project scanners are the only static checks (PHPStan is not configured).
