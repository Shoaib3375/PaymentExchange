# Hold Storage Migration: `wallet_holds` to `balance_holds` (Phase 2B-1)

Status: development only. All reservation flags are OFF. Production activation is NOT approved. Guest Exchange is out of scope: no guest holds exist and no guest file was changed.

Owner decision O1: wallet holds use the existing `balance_holds` table through `HoldService`; no other reservation table. `HoldService` is the only application-level writer of hold lifecycle state.

Evidence: `milestone-reports/PHASE2B1-HOLD-STORAGE-REPORT.md`, raw outputs in `.agents/tasks/fintech-m00/phase2b1-runs/`, design in `.agents/tasks/fintech-m00/phase2b1-design.md`.

## 1. Schema change

Migration `2027_06_02_000001_extend_balance_holds_for_wallet_holds` (PostgreSQL only).

Additive: a discriminator `hold_kind varchar(20) NOT NULL DEFAULT 'ledger_account'` plus new nullable or defaulted columns. Existing legacy rows and every row written by the legacy `LedgerService::placeHold()` get `hold_kind = 'ledger_account'` without code changes.

Two relaxations of legacy columns, both lossless:
- `ledger_account_id` becomes NULLable. CHECK `bh_legacy_requires_account` still requires it for legacy rows. Wallet rows must have it NULL. Linking wallet holds to a ledger account was rejected: `ledger_accounts` has no wallet FK, a wallet may have no account while the ledger flag is off, and the FK is `ON DELETE CASCADE`.
- `amount` widens from numeric(30,8) to numeric(40,18). Legacy values keep their value; the `BalanceHold` cast stays `decimal:8`.

### 1.1 Column mapping

| `wallet_holds` | `balance_holds` | Note |
|---|---|---|
| id | `source_wallet_hold_id` (unique when set) | the new row takes an id from the `balance_holds` sequence |
| wallet_id | `wallet_id` FK wallets RESTRICT | new |
| user_id | `user_id` FK users RESTRICT | new |
| asset_id | `asset_id` FK currencies RESTRICT | new |
| purpose | `purpose` varchar(30) | new, CHECK 5 values |
| reference_type | `reference_type` | existing column reused |
| reference_id (varchar) | `reference_key` varchar(100) | new; legacy `reference_id` is bigint and stays NULL for wallet rows. `WalletHold::$reference_id` maps to `reference_key`. |
| amount numeric(40,18) | `amount` (widened) | |
| settled_amount | `settled_amount` numeric(40,18) default 0 | new |
| state | `state` varchar(20) | new, CHECK 7 states; NULL for legacy rows |
| expires_at, settled_at | same | new |
| released_at | `released_at` | existing column reused |
| released_reason | `released_reason` | new |
| actor_id | `actor_id` FK users SET NULL | new |
| metadata | `metadata` jsonb | new |
| (none) | `attempt` smallint default 1 | new (O3) |
| (none) | `reason` | legacy NOT NULL; the trigger fills `wallet_hold:<PURPOSE>` |
| (none) | `status` | legacy CHECK column; the trigger sets it from `state` (SETTLED to consumed, RELEASED/EXPIRED to released, otherwise active) |
| created_at, updated_at | same | |

### 1.2 Constraints, indexes, triggers

- CHECKs: `bh_kind_values`, `bh_legacy_requires_account`, `bh_wallet_required`, `bh_wallet_state_values`, `bh_wallet_purpose_values`, `bh_wallet_amount_positive` (`amount > 0`, same as `wallet_holds`), `bh_wallet_settled_bounds`, `bh_wallet_settled_coherent` (SETTLED means fully settled), `bh_wallet_attempt_positive`.
- Unique partial indexes: `bh_wallet_unique_attempt` (wallet, asset, reference_type, reference_key, purpose, attempt), `bh_wallet_one_active_per_ref` (same key without attempt, only for PENDING/RESERVED/PARTIALLY_SETTLED/DISPUTED), `bh_source_wallet_hold`.
- Lookup indexes: `bh_wallet_asset_state`, `bh_wallet_reference`, `bh_wallet_expiry`.
- Row trigger `balance_holds_wallet_guard_row` (function `balance_holds_wallet_guard`): wallet rows are never deleted; `hold_kind` never changes; terminal wallet rows (SETTLED, RELEASED, EXPIRED) never change; identity columns never change; legacy `status`/`reason` are filled for wallet rows.
- Statement trigger `balance_holds_no_truncate`.
- A database superuser can still disable triggers; the same limitation applies to the ledger triggers.

## 2. Code mapping

- `App\Models\WalletHold`: `$table = 'balance_holds'`, global scope `hold_kind = 'wallet'`, `creating` sets kind and attempt, `scopeReference()`.
- `App\Models\BalanceHold` (legacy): global scope `hold_kind = 'ledger_account'`.
- `App\Services\Fintech\HoldStore`: read-only query builder over wallet rows for commands and readers.
- `HoldService`: the only writer. Lock order unchanged: withdrawal (caller), wallet, hold.
- Readers repointed: `WalletBalanceReader`, `WithdrawalHoldCoordinator`, `WalletIntegrityCheckCommand`, `DetectOrphanHoldsCommand`, `WithdrawalHolds{Status,RollbackCheck,ExpiryMonitor}Command`, `FinanceDashboardController`, the investigation `WalletHoldController` (response field `reference_id` kept by alias), `WalletBalanceSource`.
- `tests/Unit/Architecture/HoldSingleWriterTest` enforces the single writer.

## 3. Data migration

Command `php artisan fintech:holds-migrate-storage` (explicit, not an automatic migration).

- Default is a dry-run: prints source rows, rows already copied, rows to copy, and per-state count, `SUM(amount)` and `SUM(settled_amount)`. Writes nothing.
- `--execute` copies rows whose id is not yet in `source_wallet_hold_id`, in one transaction with `wallet_holds` locked. It refuses while `fintech.wallet.holds_enabled` is true. After the copy it compares per-state counts and sums of source and destination and exits 1 on any difference.
- Idempotent: a second run copies 0 rows.
- Copied rows keep state, amounts, timestamps and metadata, get `attempt = 1` and `hold_kind = 'wallet'`.
- Audit and outbox payloads written before the move carry the old `wallet_holds` id; the mapping is `balance_holds.source_wallet_hold_id`. Those payloads are not rewritten.
- `--seal` (after a verified execute) installs a trigger that makes `wallet_holds` read-only. Not run in any environment so far.
- Run only against local Docker databases until production activation is approved.

Verification query:

```sql
SELECT 'wallet_holds' src, state, count(*), sum(amount), sum(settled_amount) FROM wallet_holds GROUP BY state
UNION ALL
SELECT 'balance_holds', state, count(*), sum(amount), sum(settled_amount)
FROM balance_holds WHERE hold_kind = 'wallet' AND source_wallet_hold_id IS NOT NULL GROUP BY state
ORDER BY 2, 1;
```

## 4. Deprecation of `wallet_holds`

`wallet_holds` stays in the schema, DEPRECATED. No application code writes it (the architecture test forbids it). It is never deleted from. Some older guard tests still count its rows (owner decision OD-3); they now guard a frozen table. The investigation data contract in `agio-investigation` still names `wallet_holds` (owner decision OD-2; `agio-investigation` was not changed). Dropping the table is a later, separately approved change.

## 5. Rollback

- Run `php artisan fintech:migration-rollback-preflight --steps=N` first. It must exit 0. The history condition below is checked only by this migration's `down()`, so with drained history rows a `--step=5` rollback would first roll back the two newer 2B-1 migrations; preflight warns `PARTIAL ROLLBACK RISK` in that case (OD-12).
- `down()` of this migration (and of every Phase 2 migration) first calls `PhaseTwoRollbackGuard::assertSafe()`. It refuses with active wallet holds, `MANUAL_HOLD_RELEASE`/`HOLD_REPAIR` approval rows, hold-backed pending withdrawals, `hold_repair_ambiguous` cases, or wallet rows that are not exact copies of `wallet_holds` rows. It also refuses when a legacy amount no longer fits numeric(30,8).
- When allowed, `down()` deletes only the wallet rows (exact copies, whose source still exists in `wallet_holds`), drops the triggers, indexes, constraints and columns, and restores `ledger_account_id NOT NULL` and numeric(30,8).
- Consequence (OD-9): once holds are created directly in `balance_holds`, this migration cannot be rolled back without an approved archive step. Rolling back the code with the flags OFF is always possible; rolling back the schema is not.
- The drill on the test DB is `tests/Feature/Phase2b1/StagingRollbackDrillTest.php`.
