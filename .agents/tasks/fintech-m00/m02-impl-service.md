# FE-M02 Part 2 implementation record (posting service, reversals, periods, trial balance)

Scope: Part 2 of `m02-design.md`, on top of Part 1 (`m02-impl-schema.md`). Everything additive,
shadow-only (config flag default OFF), not called by any live flow. Guest Exchange untouched.
No commits, no staging. No `.env*` file opened.

## Target database check
`phpunit.xml` forces `DB_CONNECTION=pgsql`, `DB_DATABASE=paymentexchange_test`. Migrations were
already applied in Part 1. `php artisan db:show` confirms PostgreSQL 16.

## New files (code)

`app/Domain/Ledger/`:
- `LedgerPostingService.php` — the only writer of v2 ledger data. `post()`, `reverse()`,
  `correct()`, `adjustDifference()`. 12-step transaction: gate, static validation, reference
  validation, idempotency pre-check, locks (original journal -> period FOR SHARE -> accounts
  ascending by id), idempotency re-check under lock, account/asset validation, per-asset
  balance, non-negative check, insert pending (ON CONFLICT on idempotency key), insert lines,
  pending->posted (DB trigger re-validates), audit evidence, outbox event, returns posting ref.
- `LedgerFlags.php` — `enabled`/`authoritative`/`amountScale`. `assertAuthoritativeAllowed()`
  throws until M09a governance keys exist.
- `ActorRules.php` — actor validation; AGIO/AI rejected (INV-AGIO-1). Constants: system, user,
  admin, provider.
- `JournalDraft.php`, `JournalLine.php`, `CorrectionRequest.php`, `PostingResult.php` — immutable DTOs.
- `ContentHasher.php` — canonical content hash (excludes actor, description, trace ids so a retry
  from another worker is a replay).
- `LedgerAmounts.php` — decimal-string helpers; `fromStored()` rehydrates numeric(40,18) as Money.
- `LedgerAssetResolver.php` — canonical AssetId per currency (fiat from decimal_places, on-chain
  from the asset registry).
- `LedgerOutboxWriter.php` (interface) + `OutboxTableWriter.php` — writes `outbox_events` in the
  same transaction (same envelope keys as `OutboxEventFactory`).
- `LedgerAuditWriter.php` — append-only audit evidence; `meta` keys restricted to an allow-list.
- `LedgerBalanceReader.php` — read-only balance from postings, signed by normal side.
- `TrialBalance.php` — read-only per-asset totals, per-account balances, 10 integrity checks,
  period hash, period-problems check.

`app/Domain/Ledger/Exceptions/` (new in Part 2): `LedgerDisabledException`, `InvalidJournalException`,
`UnbalancedJournalException`, `IdempotencyConflictException`, `InsufficientBalanceException`,
`NoOpenPeriodException`, `NonAuthoritativeActorException`, `GuestFlowNotPostableException`,
`InvalidReferenceException`, `ReversalException`.

Commands:
- `app/Console/Commands/LedgerTrialBalance.php` — `fintech:ledger-trial-balance`. Read-only
  (REPEATABLE READ READ ONLY transaction when it owns the transaction). Per-asset totals,
  per-account balances, integrity checks, exit codes. No apply/fix option.
- `app/Console/Commands/LedgerShadowCompare.php` — `fintech:ledger-shadow-compare`. Dry-run
  comparison of wallet balances and v2 customer liability accounts. Refuses `--apply`.

## Modified files (additive only)
- `app/Domain/Ledger/AccountingPeriodService.php` — added `close()`: takes period FOR UPDATE,
  requires no pending journals, per-asset balance, records trial_balance_hash, audit event and
  outbox event. Periods never reopened (DB trigger enforces).
- `config/fintech.php` — added `reference_types` to the `ledger` block (PROPOSED list; guest
  types absent).
- `phpunit.xml` — excluded `tests/Feature/Ledger/Concurrency` from the default Feature testsuite
  (concurrency tests commit data and cannot use DatabaseTransactions).
- `app/Models/JournalEntry.php`, `LedgerPosting.php`, `LedgerAccount.php` — unchanged from Part 1
  (no Part 2 edits needed; the v2 scope guards already cover the service's writes).

## Tests (new in Part 2)
- `tests/Feature/Ledger/LedgerTestCase.php` — shared fixtures (approved types, fiat currencies,
  open period, invariant assertions).
- `tests/Feature/Ledger/PostingBalanceTest.php` — AT-M02-01: balanced journal, unbalanced
  rejection, per-asset balance, FX clearing, account/asset validation, non-negative, reference
  validation, guest refusal, no-open-period, value-date window.
- `tests/Feature/Ledger/PostingIdempotencyTest.php` — AT-M02-02: replay, content conflict, DB
  unique key, key format, replay skips overdraft check.
- `tests/Feature/Ledger/PostingAtomicityTest.php` — AT-M02-04: audit + outbox in same tx,
  outbox failure rolls back everything, outer business tx rolls back posting.
- `tests/Feature/Ledger/ReversalTest.php` — AT-M02-08: full reversal, replay, reason/actor/
  approver rules, AGIO rejection, double-reversal refusal (service + DB unique index), overdraft
  refusal, partial correction, difference adjustment (delta only, zero rejected), reversal blocked
  by un-reversed correction, manual kinds disabled.
- `tests/Feature/Ledger/PeriodTest.php` — AT-M02-07: close records hash/audit/outbox, close rules,
  pending journal blocks close, closed period never reopened/changed/deleted, DB rejects posted
  transition into closed period, correction in open period links back, overlap rejected.
- `tests/Feature/Ledger/LedgerGatesTest.php` — INV-GATE-1, AT-M02-09: flags default OFF, every
  operation refuses while disabled, authoritative refused until governance exists, no hold API,
  posting never touches balance_holds.
- `tests/Feature/Ledger/TrialBalanceCommandTest.php` — per-asset totals, asset/period filters,
  read-only (no writes, no apply/fix option), detects unbalanced/pending/negative/tampered-
  hash/reversal-pair defects (seeded with session_replication_role = replica), text output.
- `tests/Feature/Ledger/ShadowCompareCommandTest.php` — AT-M02-11: dry-run, difference +
  proposed opening balance, matching wallet not reported, pooled legacy listed separately,
  `--apply` refused.
- `tests/Feature/Ledger/TrialBalancePropertyTest.php` — AT-M02-06: seeded random sequence of
  deposits/withdrawals/reversals/adjustments keeps every asset balanced after every step.
- `tests/Feature/Ledger/GuestRegressionTest.php` — AT-M02-14 / INV-GUEST-1: guest reference
  rejected by type and by guest guard, guest types not in allow-list, no v2 rows after guest
  attempt, guest files not modified.
- `tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` — AT-M02-05: two concurrent debits of
  one account (exactly one succeeds, no overdraft), lock order prevents deadlock when journals
  touch accounts in opposite order, duplicate idempotency key replays one post. `@group
  ledger-concurrency`; opts out of DatabaseTransactions and cleans up its own committed rows.
- `tests/Support/ledger_concurrency_worker.php` — proc_open worker that boots the app, sets the
  test config and posts through LedgerPostingService.
- `tests/Unit/Architecture/NoDirectBalanceUpdateTest.php` — INV-LEDGER-2: scanner guards against
  direct ledger/balance writes outside the frozen baseline; baseline generated by the scan
  (`ARCH_BASELINE_WRITE=1`); posting-service caller allow-list empty; ledger domain isolated
  from holds/wallet-models/guest-exchange; commands are read-only; AGIO never an actor.
- `tests/Unit/Architecture/baseline_balance_writers.txt` — frozen baseline (one entry:
  `app/Services/WalletLedgerService.php | balance_write`).

## Commands run and results

1. **Ledger + architecture tests (default run, concurrency excluded):**
   `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan test --compact tests/Feature/Ledger tests/Unit/Architecture`
   -> 105 passed (822 assertions). Concurrency tests excluded (run separately).

2. **Concurrency tests (by path, committed data):**
   `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan test --compact tests/Feature/Ledger/Concurrency/ConcurrencyTest.php`
   -> 3 passed (18 assertions). Method: `proc_open` of PHP workers (pcntl loaded but not needed).
   Clean-up verified: `ledger_account_types` restored to `enabled=0` after the run.

3. **Trial balance command (smoke run):**
   `php artisan fintech:ledger-trial-balance --scope=v2` -> 0 totals, all integrity checks 0,
   "Status: OK. Nothing was changed or corrected." Exit 0.
   `php artisan fintech:ledger-trial-balance --scope=all --fail-on-imbalance` -> "Status: OK"
   Exit 0.

4. **Shadow compare command (smoke run):**
   `php artisan fintech:ledger-shadow-compare` -> "Wallets checked: 0 … Dry run. Nothing was
   posted, no balance was changed, no case was opened." Exit 0.

5. **Full project suite (concurrency excluded via testsuite directory exclude):**
   `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan test --compact --log-junit /tmp/m02-final.xml`
   -> 661 tests, 614 passed, 47 failed (5037 assertions). Baseline was 559 tests, 511 passed,
   48 failed. New tests: 102 (all passing). New failures: 0 (one baseline failure now passes).
   JUnit: `/tmp/m02-final.xml`. New ledger/architecture failures: 0 (verified by parsing XML).

6. **Architecture baseline generation:**
   `docker exec -e ARCH_BASELINE_WRITE=1 -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan test --compact tests/Unit/Architecture`
   -> baseline written (one entry: WalletLedgerService | balance_write). Guard test then passes
   without the env var (6 passed, 28 assertions).

7. **Guest Exchange untouched (host git):**
   `git status --short -- app/Services/ExchangeService.php app/Http/Controllers/Api/Admin/ExchangeRequestController.php .agents/tasks/guest-live-exchange/`
   -> 0 files modified.

## Test DB state
Left migrated (Part 1 migrations applied). `ledger_account_types` restored to PROPOSED/disabled
by the concurrency test tearDown. No v2 journals remain from the test runs (concurrency test
cleans up its own rows; DatabaseTransactions rolls back the rest).

## Production-activation gates (unchanged from Part 1 + design section 15)
Owner written approval; legal/compliance approval (Q17); accountant approval of chart and
posting rules (Q32/G1); G2 independent review; FE-M09a gate (INV-GATE-1); start gates 3 and 4
(staging verification, backup/restore, DB role split); owner decisions Q9 and Q22. The config
flag `fintech.ledger.enabled` defaults OFF; `authoritative` defaults OFF and is refused by
`LedgerFlags::assertAuthoritativeAllowed()` until M09a governance keys exist.

## Approvals needed before FE-M03
Same as Part 1: accountant review of the PROPOSED chart (Q32/G1), `suspense` placeholder
confirmation, `dim_exchange_id` referent (Q-M02-2), D-M02-3 scale widening outside the test DB
(Q-M02-1), reversal-while-correction-exists rule (Q-M02-3). Nothing here enables live use.
