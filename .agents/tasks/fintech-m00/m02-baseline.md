# FE-M02 start gate and baseline

Date 2026-11-17. No code changed, nothing committed or staged. Task brief: `m02-task.md`.

## 1. Verdict: PARTIALLY BLOCKED (proceed with shadow-only, additive work)

Nothing blocks building the ledger foundation. Every item that is accounting or legal policy is built as configurable data with PROPOSED, disabled defaults. Activation (`fintech.ledger.authoritative`, reclass, any wiring into live flows) stays blocked.

### Roadmap section 3 start gates

| # | Gate | State |
|---|---|---|
| 1 | Owner approved FE-M00 and this milestone in writing | MET. FE-M00 approved; owner said "start fe-m02". |
| 2 | Predecessors done, review gates cleared | M01 implemented, shadow-only, reviewed APPROVED (`review-m01.json`); uncommitted. M09a not done (see 6). |
| 3 | NEEDS_VERIFICATION items resolved in staging | NOT MET (no staging, Q19). Items: swap-leg rejection, cross-currency behaviour, `ProviderAccount` writers, `reversal_of` delete rule, PG-from-empty migration set. Each is re-verified by the new tests where possible; the rest stays open. Blocks activation only. |
| 4 | Fresh DB backup and restore test | NOT MET (same as M01). Migrations run on `paymentexchange_test` only. Blocks any non-test migration. |
| 5 | Baseline recorded | MET (section 5). |
| 6 | M09a enforced and signed off (G3) before any "yes" flag leaves shadow | NOT MET. Blocks `fintech.ledger.authoritative` and the S5 reclass. Does not block shadow build. |
| 7 | Guest regression green | Guest subset passed at M01 (71). Re-run after M02 (no AT-QA-08 test exists yet). |

### Open decisions and effect

| Decision | Blocks build? | Handling |
|---|---|---|
| Q32 / G1 chart-of-accounts mapping and posting rules (accountant) | No. Blocks activation | `ledger_account_mappings` table + config, PROPOSED rows seeded `enabled=false`, marked "needs accounting review". No guessing of live posting rules. |
| Q2 / Q31 custody model, keys | No | Subtype `CUSTODY` exists as data; no design assumes custody. |
| Q3 settlement arrangements | No | Provider receivable/payable and clearing as data only. |
| Q4 rounding residual account | No | Rounding account subtype proposed, disabled. Flag stays off. |
| Q9 backfill vs opening balances | No for design; blocks apply | Dry-run/design only (proposed default: opening balances at cut-over). |
| Q12 DB role split | Partly | The test role `dbuser` is a PostgreSQL superuser, so REVOKE cannot protect it. Triggers (UPDATE/DELETE/TRUNCATE) are the enforced control; REVOKE is a runbook step. Superuser can still disable triggers: documented limitation. |
| Q17 legal entity / licence | No. Blocks activation | Recorded as production-activation gate. |
| Q18 accounting basis, reporting currency, period calendar | No | `accounting_periods` as data; daily/monthly proposed, no auto-close policy enabled. |
| Q22 pooled USDT option | Blocks reclass only | Reclass not implemented (blocked); design noted. |
| Q9/Q18 fee accounting, FX clearing | No | `FX_CLEARING` handled as data-driven account; FX posting rules PROPOSED/disabled. |
| FE-M09a minimum controls | Blocks activation | Gate recorded in docs and report. |

Production-activation gate (owner context): production activation depends on business/regulatory approval of the company; everything stays OFF/shadow until owner, legal, compliance and independent ledger/custody (G2) review and the M09a gate.

## 2. Existing inventory (exact paths)

Tables (migration `database/migrations/2026_08_31_140000_create_ledger_tables.php`):
- `ledger_accounts`: id, code unique, name, owner_type, owner_id, currency_id FK `cascadeOnDelete` (line 41), account_type enum (10 values), allow_negative, active, timestamps. No unique on (owner, currency, type), no normal side, no parent.
- `journal_entries`: id, uuid unique, reference_type, reference_id, description, status enum pending/posted/reversed, `reversal_of` FK self `nullOnDelete`, actor_type/actor_id, timestamps. No idempotency key, no booking/value time, no period.
- `ledger_postings`: journal_entry_id FK `cascadeOnDelete` (l.103), ledger_account_id FK `cascadeOnDelete` (l.106), debit/credit decimal(30,8), currency_id FK (no action), description, created_at. No CHECKs.
- `balance_holds`: ledger_account_id FK `cascadeOnDelete` (l.129), amount, status enum, etc. (FE-M04 scope, not touched).
- `outbox_events` (`2026_10_18_181524`): event_id unique, event_type, payload json, published_at, attempts, last_error.
- No `accounting_periods`, no mappings table, no audit-evidence table for ledger. Test DB: 0 rows in all four ledger tables; only trigger present: `rate_snapshots_no_change`.
- Other cascade FKs onto currencies/wallets etc. exist (audit ER list); not changed.

Models (`app/Models`): `LedgerAccount` (findOrCreateFor, computeBalance = SUM(credit)-SUM(debit), NEGATIVE_ALLOWED_TYPES), `JournalEntry` (updating hook blocks only reference_type/id/description on posted; isBalanced sums ignoring currency), `LedgerPosting` (updating/deleting throw), `BalanceHold`, `OutboxEvent`.

Services: `app/Services/LedgerService.php` (post: assertBalanced sums ACROSS assets; no idempotency, no lock, balance check without lock; reverse: sets `reversal_of` and status via update; pre-built patterns recordDeposit/OrderSellLeg/OrderBuyLeg/Withdrawal; verifyGlobalBalance per currency). `app/Services/WalletLedgerService.php` (private `emitJournalEntry` swallows errors, L209-213; modified by FE-M00.1). `OrderService.php` calls `recordOrderSellLeg` (~L250) and `recordOrderBuyLeg` (~L413) inside try/catch. `ReconciliationService::reconcileLedgerInvariant`. `OutboxEventFactory` (static envelope builders; callers write `OutboxEvent::create` in the business transaction). `PublishOutboxEvents` command (modified by H9).

Callers of `LedgerService` in app code: WalletLedgerService, OrderService, plus controllers/AppServiceProvider injection. Tests: `tests/Unit/LedgerServiceTest.php` (11 tests), `tests/Feature/OutboxEventTest.php`.

Money/asset (FE-M01, untracked, `app/Domain`): `Money` (of, ofExact, add, subtract, compareTo, isZero, toString...), `AssetId` (key, decimals), `DecimalString`, `RoundingMode/Policy/Result/Adjustment`, `Fx\*`; `Assets\AssetRegistry` (resolve, resolveByKey, fiatAssetId, derive), `AssetKey`, `ResolvedAsset`, `AssetType`. `config/fintech.php` has only `money.*` and `rate_snapshots.enabled`; no ledger or governance flags yet. `rate_snapshots` migration is the in-repo pattern for pg triggers (row-level UPDATE/DELETE, no TRUNCATE).

Console commands existing: `AssetRegistryBackfillPlan` (pattern for dry-run commands). Migrations dir latest: `2026_11_21_000002`.

## 3. Test DB
- `phpunit.xml` forces `DB_CONNECTION=pgsql`, `DB_DATABASE=paymentexchange_test` (env and server, `force=true`), blanks read replicas. `.env.testing`: pgsql, host `db` (docker network), db `paymentexchange_test`. Tests use PostgreSQL 16.15, not sqlite.
- `db` host resolves only inside Docker. Run everything via `docker exec ... payment-exchange-app` (tree is bind-mounted at `/app`). Artisan non-test commands need `-e DB_DATABASE=paymentexchange_test`; `db:show` confirmed `paymentexchange_test`.
- Test role `dbuser` is superuser. Concurrency tests on PostgreSQL need separate connections (not RefreshDatabase's single transaction): plan uses dedicated test class with explicit cleanup, and `pcntl`/second PDO connection NEEDS_VERIFICATION.

## 4. Baseline test run
- First attempt on the Windows host: 373 failed, all `SQLSTATE[08006] could not translate host name "db"`. Invalid run (environment), discarded.
- Valid run, in container: `docker exec payment-exchange-app php artisan test --compact --log-junit /tmp/m02-baseline.xml`
  **559 tests, 511 passed, 48 failed, 4230 assertions.** Identical to the FE-M01 final result.
- Failed names (`m02-baseline-failed-names.txt`, 48) are identical to `m01-baseline-failed-names.txt` (Compare-Object: no differences). Includes `ReferralSystemTest::test_user_registration_with_referral_code_sets_referrer` (SMTP, environmental). New failures: 0.
- Artifacts: `m02-baseline.xml`, `m02-baseline-run2.txt`, `m02-baseline-failed-names.txt`.
- Wrapper note: a host-run suite takes ~58 min when DB fails; in-container ~8 min expected.

## 5. Git status (before M02)
Saved to `.agents/tasks/fintech-m00/m02-git-status-before.txt`. Modified (tracked): `.env.docker` (do not touch), `PublishOutboxEvents`, Admin `ActivityLogController`, `CurrencyController`, `DepositRequestController`, `WithdrawRequestController`, `TatumWebhookController`, `VerifyProviderWebhook`, models `AssetNetwork`, `Currency`, `DepositRequest`, `Network`, `User`, `WithdrawRequest`, `ExchangeRateService`, `WalletLedgerService`. Untracked: `.agents/tasks/fintech-m00/`, `AssetRegistryBackfillPlan`, `app/Domain/`, `RateSnapshot`, `config/fintech.php`, two 2026_11_21 migrations, `docs/fintech/`, `tests/Feature/{Assets,Hotfix,Money}`, `tests/Unit/{Assets,Money}`.
No path matching Guest (GuestLiveOrderTest etc.) is modified; the `*Request*` matches are Deposit/Withdraw. agio-investigation: only `PaymentExchange.code-workspace` modified (IDE; not ours, do not touch). `ExchangeService.php` is unmodified and must stay so.

## 6. Hard-gate assessment
No hard gate blocks all meaningful work. Design and shadow implementation can proceed; activation, reclass (Q22, G1, G2, M09a), backfill apply (Q9) and any wiring of live flows stay blocked.
