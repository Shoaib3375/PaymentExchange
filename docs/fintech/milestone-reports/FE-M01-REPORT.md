# FE-M01 Milestone Report: Money and canonical asset foundation

Status: **partially implemented, additive and shadow-only. Awaiting owner review.** Nothing committed, staged, pushed or deployed. No flag enabled. No non-test database touched. FE-M02 not started.

Sources: `.agents/tasks/fintech-m00/m01-baseline.md`, `m01-impl-money.md`, `m01-impl-registry.md`, `git status`/`git diff` of the working tree, and the code files named below. Details not confirmed in code or a run are marked NEEDS_VERIFICATION.

## 1. Per-item status table

| # | Item | Status | Verification | Risks | Rollback | Approvals |
|---|---|---|---|---|---|---|
| 1 | `Money`, `AssetId`, `DecimalString` | implemented | 115 money tests pass | FLOOR vs truncation on negatives; pure-PHP math | delete `app/Domain/Money` | `BigDecimal` core vs `Brick\Money\Money` wrapper |
| 2 | `RoundingMode`, `RoundingPolicy` (default FLOOR, flag off) | implemented | Golden tests, all modes | PROPOSED values could be mistaken for approved | delete files; config unused | Q4 finance owner |
| 3 | `RoundingAdjustment` / `RoundingResult` value objects | implemented | Residual tests | Not persisted | delete files | Q4 residual recipient |
| 4 | `rounding_policies`, `rounding_adjustments` tables | skipped | n/a | Residuals are not stored | n/a | Q4, FE-M02 |
| 5 | `Rate`, `CustomerQuote`, `RateSnapshotRecorder` | implemented | `FxTest`, `RateSnapshotTest` | No caller yet | delete files | Owner, before wiring |
| 6 | `rate_snapshots` table + model | implemented (test DB only) | Migration up/down/up on test DB; immutability, CHECK, idempotency tests | Trigger blocks UPDATE/DELETE but not TRUNCATE; PostgreSQL only; timestamp ordering | `migrate:rollback --step=1` (table data lost) | Backup/restore test (start gate 4) before any other DB |
| 7 | `rate_snapshot_id` FKs on `exchange_requests`, `orders` | blocked | none | Guest-linked tables | n/a | Explicit owner authorization (Guest) |
| 8 | Wire recorder into execution | blocked | none | Changes live execution | n/a | Owner and M09a gate |
| 9 | Registry columns migration | implemented (test DB only) | Up/down/up with legacy rows, old columns unchanged; constraint tests | `NOT VALID` decimals CHECK; `Network::code` NULL until backfill | `migrate:rollback --step=1` (11 columns lost) | Start gate 4, canonical model |
| 10 | `AssetRegistry` resolver, `AssetType`, `ContractAddress`, `Keccak256`, `NetworkFamily`, `AssetKey`, `ResolvedAsset` | implemented | 48 registry tests, EIP-55 and Keccak vectors | Local Keccak implementation | delete `app/Domain/Assets` | Canonical model |
| 11 | `fintech:assets-backfill-plan` (dry-run) | implemented | Ran on test DB: 0 rows, no writes; `--apply` refused | Reports empty on test DB | delete command | S0 run on a production-like copy needs owner action |
| 12 | S2 backfill, `legacy_pooled` flagging, Bitcoin and Polygon rows | blocked | none | Wrong attribution if guessed | n/a | Q22, G1, start gate 4 |
| 13 | Pooled USDT reclass | blocked | none (FE-M02) | R16 | n/a | Q22 |
| 14 | Refactor of `FeeCalculator`, `QuoteService`, etc. to `Money` | skipped | none | Cent-level result changes; Guest shares `QuoteService` | n/a | Owner, per file |
| 15 | Strict validation and decimal-string responses on live endpoints | skipped | none | Breaks existing contracts | n/a | Owner decision |
| 16 | `bcabs()` move (L-2) | skipped | location NEEDS_VERIFICATION | none | n/a | none |
| 17 | CI float grep on touched paths | skipped | a test greps new sources only | Existing float paths remain | n/a | none |
| 18 | Reconcile `required_confirmations` with `config/exchange.php` | skipped | none | Two sources of truth | n/a | Treasury |
| 19 | Frontend decimal helper | skipped | none | none | n/a | Q7 |

## 2. Implemented features

- Immutable `Money` per canonical asset with no float input, same-asset enforcement, explicit rounding, allocation and decimal-string serialization.
- Rounding policy resolver (PROPOSED, off) and recorded rounding residuals as value objects.
- FX value objects and an insert-only `rate_snapshots` record with database CHECKs and an immutability trigger.
- Canonical asset registry schema (`asset_key`, `asset_type`, normalized contract, `is_native`, `legacy_pooled`, unique `(network, contract)`), a read-only resolver, and a dry-run S0 audit command.
- Details: `docs/fintech/MONEY_AND_PRECISION.md`, `docs/fintech/ASSET_REGISTRY.md`.

## 3. Existing files modified

`git status` shows 16 modified tracked files. FE-M01 modified these three, all additive (`$hidden` and casts, no removals; diff: 4, 3, 15 added lines):

- `app/Models/Currency.php`
- `app/Models/Network.php`
- `app/Models/AssetNetwork.php`

The other 13 modified files come from FE-M00.1 or earlier and are not FE-M01 changes: `.env.docker`, `app/Console/Commands/PublishOutboxEvents.php`, `Api/Admin/{ActivityLogController,CurrencyController,DepositRequestController,WithdrawRequestController}.php`, `Webhooks/TatumWebhookController.php`, `Middleware/VerifyProviderWebhook.php`, `Models/{DepositRequest,User,WithdrawRequest}.php`, `Services/{ExchangeRateService,WalletLedgerService}.php`. The FE-M00.1 report lists 12 modified files, and the tree shows 13 outside the three above; the difference of one is NEEDS_VERIFICATION (possibly `.env.docker`). Whether `Currency.php` also contains an FE-M00.1 change is NEEDS_VERIFICATION. `CurrencyController.php` (an FE-M00.1 change, H4) reads the `guest_exchanges` table with `exists()` and does not modify Guest code.

## 4. New files (all untracked)

- `app/Domain/Money/**` (Money, AssetId, DecimalString, RoundingMode, RoundingPolicy, RoundingAdjustment, RoundingResult, `Exceptions/*`, `Fx/{Direction,Rate,CustomerQuote,RateSnapshotRecorder}`)
- `app/Domain/Assets/**` (AssetType, NetworkFamily, ContractAddress, Keccak256, AssetKey, AssetRegistry, ResolvedAsset, `Exceptions/*`)
- `app/Models/RateSnapshot.php`
- `app/Console/Commands/AssetRegistryBackfillPlan.php`
- `config/fintech.php`
- `tests/Unit/Money/`, `tests/Feature/Money/`, `tests/Unit/Assets/`, `tests/Feature/Assets/`
- `docs/fintech/MONEY_AND_PRECISION.md`, `docs/fintech/ASSET_REGISTRY.md`, this report
- Working notes in `.agents/tasks/fintech-m00/` (not part of the product)

## 5. Migrations (applied to `paymentexchange_test` only)

| File | Change | Down |
|---|---|---|
| `2026_11_21_000001_create_rate_snapshots_table.php` | New `rate_snapshots` table, CHECKs, immutability trigger | Drops trigger, function, table |
| `2026_11_21_000002_add_asset_registry_columns.php` | 11 nullable/defaulted columns, partial unique indexes, CHECKs | Drops them |

Both sort after `2026_11_20_000001_add_guest_support_to_orders_table.php`. Neither has been run on any other database. Start gate 4 (fresh backup and restore test) is **not met**; do not run either migration elsewhere before it is.

## 6. API endpoints

None added, none changed. No route file, controller response or resource was modified by FE-M01 (`git status` shows no changes under `routes/`). The decimal-string format is documented only (`MONEY_AND_PRECISION.md` section 7).

## 7. RabbitMQ events

None added or changed by FE-M01. (`PublishOutboxEvents.php` was changed by FE-M00.1, see its report.)

## 8. Tests executed and results

Runs inside container `payment-exchange-app`; phpunit forces `paymentexchange_test`.

| Run | Tests | Passed | Failed | Notes |
|---|---|---|---|---|
| Original baseline, before FE-M00.1 | 352 | 305 | 47 | 47 pre-existing failures |
| FE-M01 start baseline (`m01-baseline`) | 396 | 348 | 48 | 47 names identical, plus 1 environmental |
| After part A (Money) | 511 | 463 | 48 | +115 new tests, all pass |
| **After part B (registry), final** | **559** | **511** | **48** | +48 new tests, all pass |

- **Pre-existing failures:** 47 before FE-M00.1. The one extra, `ReferralSystemTest::test_user_registration_with_referral_code_sets_referrer`, fails because the configured external SMTP account rejects authentication; it is environmental and is not caused by FE-M00.1 or FE-M01. Accepted baseline is 48.
- **New failures caused by FE-M01: 0.** Failed names were compared with `m01-baseline-failed-names.txt` after each part and are identical.
- **New FE-M01 tests:** 163, all passing (115 money, 48 registry). Hotfix tests (44) pass (inside the final full-suite run).
- **Guest and ledger subset** (`GuestLiveOrderTest|QuoteOrderFlowTest|LedgerServiceTest|QuoteServiceTest`): 71 passed, 0 failed, same as baseline. A test named AT-QA-08 does not exist yet (FE-QA creates it).
- Failing groups (unrelated to money or assets): `OrderServiceTest`, `ChangellyProviderTest`, `ChangeNowProviderTest`, `SwapFailureTest`, `SwapLifecycleTest`, `SwapMinimalTest`, `WebhookTest`, `ReferralSystemTest`, `BackendArchitectureJobsTest`.
- Commands to repeat: baseline section 8 in `m01-baseline.md`. Every non-phpunit artisan command must set `-e DB_DATABASE=paymentexchange_test` and be preceded by `db:show`, because the container environment otherwise points artisan at the development-named database.
- **Integration verification re-run (final):** migrations rolled back (`--step=2`) and re-applied on `paymentexchange_test`; dry-run command printed `writes: none`; full suite re-run: **559 tests, 511 passed, 48 failed, 0 skipped, 4230 assertions**, failed names identical to the 48 baseline names (0 new). This includes the 44 Hotfix tests, which pass. Details and commands: `.agents/tasks/fintech-m00/m01-verification.md`.
- Observation: `agio-investigation/PaymentExchange.code-workspace` shows a modification (`chat.agent.sandbox.enabled`), not caused by FE-M01; left as is, owner to decide.

## 9. Performance

No benchmark was run (NEEDS_VERIFICATION). Observed: 115 money tests in about 33 s, 71-test Guest subset in 152 s, full suite 460 s at baseline. No code path in production calls the new classes, so there is no runtime effect today. `brick/math` uses its pure-PHP calculator (`gmp` not loaded), which is slower for very large loops. Unconstrained `numeric` columns in `rate_snapshots`; indexes on `(subject_type, subject_id)` and `(base_asset_key, quote_asset_key, quoted_at)`.

## 10. Security

- No secrets added. SMTP credentials were redacted in the baseline run output.
- Strict decimal-string validation reduces float, exponent and over-precision injection once adopted. It is not yet applied to any endpoint.
- New columns are in `$hidden` and absent from `$fillable`, so admin writes cannot set them and responses do not expose them.
- Immutability of `rate_snapshots` is enforced by model and trigger (not `TRUNCATE`).
- The resolver never trusts raw legacy `contract_address` or payload decimals (INV-ASSET-3). No provider call, no webhook path changed.

## 11. Known limitations

- Nothing uses the new code, so no existing float or truncation defect is fixed yet (baseline section 4 lists the float sites).
- AT-M01-03 and AT-M01-04 are only partly met; AT-M01-06 payload-mismatch case and AT-M01-08 real-data report are open (see roadmap status).
- Registry rows are not backfilled; the resolver resolves nothing on real data until S2 runs.
- S0 audit has not run on production-like data. Pooled USDT totals and attribution coverage: NEEDS_VERIFICATION.
- Bitcoin and Polygon networks are absent (G1). Wrapped and bridged assets exist as data model only (Q23).
- Migrations are PostgreSQL only and applied to the test database only.

## 12. Guest Exchange untouched confirmation

Protected module. Command run from `e:\laravel\payments\PaymentExchange`:

```
git status --short -- $(git ls-files -- app routes database tests config | grep -i guest)
git diff --stat   -- <same list>
git ls-files -o --exclude-standard -- app routes database tests config | grep -i guest
git status --short -- routes app/Services/QuoteService.php app/Models/Order.php
```

(PowerShell form: the list came from `git ls-files ... | Select-String guest`.) The guest-named tracked files checked were:
`app/Http/Controllers/Api/Guest/GuestExchangeController.php`, `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Jobs/ExpireGuestAccount.php`, `app/Models/GuestExchange.php`, `app/Services/GuestLimitService.php`, `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`, `tests/Feature/GuestLiveOrderTest.php`, `tests/stress/scenarios/guest_exchange.js`.

**Result: empty output for `git status` and `git diff --stat` on all of them (no modifications), no untracked Guest-named files, and no changes under `routes/`, `QuoteService.php` or `Order.php`.** Limits of this check: it is name-based and covers only files with "guest" in the path, plus the three shared files named. Shared files FE-M01 did change (`Currency`, `Network`, `AssetNetwork` models) are additive columns only, as the roadmap permits (GX-5 unaffected: no `code` or live-synced row changed). The Guest regression subset passed (71). `.agents/tasks/guest-live-exchange/` was not touched.

## 13. Owner approvals required

1. Q4 rounding: default mode, per-asset overrides, residual recipient (finance owner).
2. Choice of `BigDecimal` core vs strict `Brick\Money\Money` wrapper.
3. Canonical asset model as implemented, and the `asset_key` format.
4. Q22 option for pooled USDT; Q23 wrapped and bridged support; G1 network and contract list (treasury and compliance).
5. Authorization to add `rate_snapshot_id` to `exchange_requests` and `orders` (Guest-linked) and to wire the recorder.
6. Decimal-string API standard and any change to existing responses.
7. Backup and restore test (start gate 4) and owner action before either migration runs on a non-test database.
8. Written approval to run S0 on a production-like copy and a separate approval for any S2 apply step.
9. Written FE-M01 sign-off (roadmap section 12); the signed block status is NEEDS_VERIFICATION.

## 14. Decisions needed before FE-M02

- Q4: the residual recipient decides the rounding ledger account.
- Q22: how the unattributed pooled USDT remainder is treated in the S5 reclass journals.
- Whether FE-M02 ledger accounts are keyed by canonical asset only or also by network (wallets and ledger accounts per network key is FE-M02, NEEDS_VERIFICATION).
- Whether FE-M01 is accepted as partial or the skipped and blocked items must close first.
- Whether `rate_snapshot_id` is added (Guest-linked tables).

## 15. Next milestone dependencies

- **FE-M09a gate:** M09a (permissions, Auditor, step-up) must be signed off and enforced before any new financial operation is enabled or any "yes" flag leaves shadow mode. It is not signed off. Every FE-M01 behaviour change therefore stays off. FE-M02 (ledger postings, reclass journals) is a financial operation and also depends on it.
- FE-M02 consumes `Money`, `AssetId`, the registry and `RoundingAdjustment`.
- FE-M06 (deposits and webhooks) consumes the resolver and owns AT-M06-10.
- Start gate 4 (backup/restore) and gate 3 (staging copy, Q19) are not met.

## 16. Rollback summary

Per item see section 1. In short: `migrate:rollback --step=1` twice, on the same database each time with `DB_DATABASE` set explicitly, then delete the new files and revert the `$hidden`/cast additions in the three models. Nothing else references the new code.
