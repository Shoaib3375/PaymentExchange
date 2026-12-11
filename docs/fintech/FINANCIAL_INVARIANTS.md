# Financial Invariants (FE-M02)

The invariants enforced by the double-entry ledger. Each lists how it is enforced (service, DB
trigger, command) and the test that asserts it. Everything is shadow-only until the activation
gates pass.

## INV-LEDGER-1: posted journals are immutable
- **Rule.** A posted (or reversed) v2 journal and all its postings can never be updated or
  deleted. No `pending` v2 journal is ever committed (it exists only inside the posting
  transaction).
- **Enforcement.** DB triggers (Part 1 migration C): `ledger_postings` UPDATE/DELETE/TRUNCATE
  always raise; `journal_entries` UPDATE restricted to `pending→posted` and `posted→reversed`
  with all fields validated; DELETE/TRUNCATE raise. Application hooks (`LedgerWriteScope`) give
  early friendly errors but are not the control (query builder bypasses them).
- **Tests.** `LedgerSchemaTest` (trigger rejections), `PostingAtomicityTest` (rollback leaves
  nothing), `NoDirectBalanceUpdateTest`.

## INV-LEDGER-2: only LedgerPostingService writes v2 ledger data
- **Rule.** No controller, webhook, job, provider adapter or other new code may write
  `journal_entries`, `ledger_postings`, `ledger_accounts`, `accounting_periods` or
  `ledger_audit_events`, or mutate any `*balance` column, directly.
- **Enforcement.** Architectural test scans `app/**/*.php` (comments stripped) for write patterns;
  frozen baseline of legacy writers; `LedgerPostingService` caller allow-list is empty in M02.
- **Tests.** `NoDirectBalanceUpdateTest`.

## INV-ASSET-2: debits equal credits per asset, never across assets
- **Rule.** For every journal and every `currency_id` (canonical asset) present:
  `SUM(debit) = SUM(credit) > 0`. No comparison across assets. A multi-asset journal must be an
  `fx_conversion` with an `FX_CLEARING` account in each asset group.
- **Enforcement.** Service validation (step 8), DB trigger (pending→posted checks per-asset
  balance), trial balance integrity check.
- **Tests.** `PostingBalanceTest`, `TrialBalancePropertyTest`, `TrialBalanceCommandTest`.

## INV-IDEMPOTENCY: duplicate postings replay, never double-post
- **Rule.** The same idempotency key with the same content returns the original posting reference
  and creates no new rows or events. The same key with different content raises a conflict.
  Enforced by the DB unique index on `idempotency_key`; concurrent duplicates resolve to a replay.
- **Enforcement.** DB unique index, `INSERT … ON CONFLICT DO NOTHING`, content hash comparison.
- **Tests.** `PostingIdempotencyTest`, `ConcurrencyTest`.

## INV-BALANCE: non-negative accounts never go below zero
- **Rule.** An account with `allow_negative = false` cannot be driven below zero by a posting.
  The check reads the committed balance under the account lock, so concurrent debits cannot
  overdraw.
- **Enforcement.** Service step 9 (under lock). DB CHECK on account types.
- **Tests.** `PostingBalanceTest`, `ConcurrencyTest` (two concurrent debits, exactly one succeeds).

## INV-HOLD-1/2: holds are off-ledger; available balance is never reduced twice
- **Rule.** Reservations are off-ledger encumbrances. The posting service has no hold API, never
  reads or writes `balance_holds`, and never posts a reservation. Posting reduces the ledger
  balance exactly once; the available-versus-hold check belongs to FE-M04.
- **Enforcement.** `LedgerPostingService` has no hold method; architectural test asserts the ledger
  domain references no holds, wallets or guest classes.
- **Tests.** `LedgerGatesTest`, `NoDirectBalanceUpdateTest`.

## INV-HOLD-1..3 and INV-WH-1..3: withdrawal holds (Phase 2, flag OFF)
- **Rule.** `available = total - reserved` is never negative (INV-HOLD-1) and `reserved` equals the independent sum over active holds (INV-HOLD-2). For a hold-backed withdrawal, funds are encumbered exactly once, from submit until approve or reject (INV-WH-1). The debit and the settle happen in one transaction, so a withdrawal is never debited without consuming its hold and never settled without a debit (INV-WH-2). At most one hold exists per withdrawal (INV-WH-3).
- **Enforcement.** `WithdrawalHoldCoordinator` (single transaction, lock order withdrawal, wallet, hold), `wh_unique_ref_purpose`, and the report-only checks (a)-(g) in `fintech:wallet-integrity-check` and `fintech:detect-orphan-holds`.
- **Tests.** Group `withdrawal-holds`, `tests/Feature/Ledger/Concurrency/WithdrawalHolds*Test.php`.
- **Phase 2B-1 note.** Storage moved to `balance_holds` (`hold_kind = 'wallet'`). INV-WH-3 is now "at most one ACTIVE attempt per withdrawal", enforced by the partial unique index `bh_wallet_one_active_per_ref`; `wh_unique_ref_purpose` guards only the deprecated `wallet_holds` table.

## INV-HOLD-STORE-1: one hold store, one writer (Phase 2B-1, flag OFF)
- **Rule.** Wallet holds are stored only in `balance_holds` with `hold_kind = 'wallet'`. No other reservation table is written (`wallet_holds` is deprecated and frozen). `HoldService` is the only application-level writer of wallet hold lifecycle state. Legacy `ledger_account` rows and wallet rows never see each other (`WalletHold` and `BalanceHold` global scopes; wallet rows have `ledger_account_id IS NULL`).
- **Enforcement.** `tests/Unit/Architecture/HoldSingleWriterTest` (scanner with self-test; allow-list `HoldService`, `HoldsMigrateStorageCommand`, legacy `LedgerService`/`BalanceHold`). CHECK constraints on wallet rows. The DB cannot prove which application code wrote a row; the architecture test is the control.
- **Tests.** `HoldSingleWriterTest`, `Phase2b1/HoldStorageMappingTest`, `Phase2b1/HoldDataMigrationTest`, `LedgerGatesTest::test_posting_does_not_change_balance_holds`.

## INV-HOLD-TERM-1: terminal holds never change; retries are new attempts (O3)
- **Rule.** SETTLED, RELEASED and EXPIRED wallet holds are immutable and never reactivated. Identity columns of a wallet hold never change and wallet rows are never deleted. A new reservation for the same reference is a new row with `attempt = previous + 1`, created only after available funds are recomputed under the wallet lock, with its own audit entry and outbox event.
- **Enforcement.** Trigger `balance_holds_wallet_guard` (UPDATE/DELETE) and the TRUNCATE guard; `HoldService` state checks; unique index `bh_wallet_unique_attempt` (includes `attempt`) and `bh_wallet_one_active_per_ref`.
- **Tests.** `Phase2b1/HoldTerminalAndRetryTest`, `Ledger/Concurrency/Phase2b1ConcurrencyTest` (retry vs expiry, concurrent retries), `Phase2b1CrashTest`.

## INV-REPAIR-1: repair never double-debits and never releases paid funds (O4)
- **Rule.** Repairing an approved withdrawal with an active hold either debits once and settles (no debit existed), settles as reconciled with NO debit and an unchanged wallet balance (exactly one matching debit existed), or opens one reconciliation case with no financial change (anything else). A repair runs only after a maker-checker `HOLD_REPAIR` approval (maker ≠ checker) and is idempotent.
- **Enforcement.** `RepairWithdrawalHold` (locks approval, withdrawal, wallet, hold; before/after balance and transaction-count assertion for branch B), confirm token over the evidence, `chk_maker_checker_differ`, partial unique index `rec_cases_hold_repair_open_unique`, switch `fintech.wallet.withdrawal_holds.repair_enabled` (default false).
- **Tests.** `Phase2b1/RepairWithdrawalHoldTest`, `Phase2b1ConcurrencyTest` (parallel repairs), `Phase2b1CrashTest`.

## INV-ROLLBACK-1: a Phase 2 rollback refuses before it changes anything
- **Rule.** No Phase 2 or 2B-1 migration rolls back while active wallet holds, `MANUAL_HOLD_RELEASE`/`HOLD_REPAIR` approval rows, hold-backed pending withdrawals or `hold_repair_ambiguous` cases exist. Every such `down()` checks these common conditions first, so for them a multi-step rollback cannot partially apply. Migration-specific conditions (storage history in `balance_holds`, remaining `wallet_holds` rows) are checked only by their own migration; newer SAFE migrations can still roll back first. Preflight reports that case as `PARTIAL ROLLBACK RISK` (owner decision OD-12).
- **Enforcement.** `PhaseTwoRollbackGuard::assertSafe()` as the first statement of every Phase 2 `down()`; read-only `fintech:migration-rollback-preflight` (exit 1 on any UNSAFE).
- **Tests.** `Phase2b1/PhaseTwoRollbackGuardTest`, `Phase2b1/StagingRollbackDrillTest`.

## INV-GATE-1: the ledger is OFF by default; authoritative mode needs M09a
- **Rule.** `fintech.ledger.enabled` defaults false (shadow capability). `authoritative` defaults
  false and is refused by `LedgerFlags::assertAuthoritativeAllowed()` until
  `fintech.governance.enforce` and `fintech.governance.signed_off` are both true (M09a defines them).
  No live flow calls the service.
- **Enforcement.** `LedgerFlags`; config defaults; architectural test (caller allow-list empty).
- **Tests.** `LedgerGatesTest`, `NoDirectBalanceUpdateTest`.

## INV-AGIO-1: AGIO is non-authoritative
- **Rule.** AGIO and AI actors may never post, reverse, adjust, close periods or approve. They
  may detect, investigate and propose, but never modify financial balances or post journals.
  Any actor type containing "agio" is rejected.
- **Enforcement.** `ActorRules::assert()` in the service and period close; architectural test
  asserts the actor type list contains no AGIO.
- **Tests.** `ReversalTest`, `LedgerGatesTest`, `NoDirectBalanceUpdateTest`.

## INV-GUEST-1: Guest Exchange is protected
- **Rule.** No guest flow is posted to the ledger. Guest order references (`orders.user_id IS
  NULL`) and any reference type containing "guest" are rejected. Guest Exchange code is not
  edited, imported or extended.
- **Enforcement.** Service reference validation (step 3); guest types absent from the allow-list;
  architectural test asserts the ledger domain references no guest classes.
- **Tests.** `GuestRegressionTest`, `PostingBalanceTest`.

## INV-PERIOD: closed periods are final
- **Rule.** A closed accounting period is never reopened, edited or deleted. Corrections post in
  the open period with `adjustment_of_id` linking back. The trial balance hash at close is
  immutable.
- **Enforcement.** DB trigger (accounting_periods_guard_update rejects `closed→*`); service
  always uses the current booking time; trial balance detects hash mismatch.
- **Tests.** `PeriodTest`, `TrialBalanceCommandTest`.

## INV-LOCK-ORDER: consistent lock order prevents deadlocks
- **Rule.** Every posting path takes locks in the same global order: original journal, then the
  open period (FOR SHARE), then accounts ascending by id. Period close takes the period FOR
  UPDATE first.
- **Enforcement.** `LedgerPostingService::commit()` steps 5.
- **Tests.** `ConcurrencyTest` (opposite-order journals complete without deadlock).
