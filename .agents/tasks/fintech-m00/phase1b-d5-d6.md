# Phase 1b, Owner Decisions 5 and 6
Phase 2 untouched. No Guest Exchange, ExchangeRequestController or provider integration files changed. No frontend change (no Jest run needed). Migrations were only run against the local Docker test DB.

## D5: stablecoin rate freshness
**Finding.** `AssetUsdRateResolver` used `currencies.updated_at`, which moves on any edit (name, limits, status), so an old rate could look fresh. No equivalent column existed. `exchange_rate_history` (`recorded_at`) exists but is only written by `WalletLedgerService::snapshotRate`, so it is a backfill source, not a live signal.
**Change.**
- Migration `2027_01_23_000001_add_rate_updated_at_to_currencies`: nullable `rate_updated_at` timestamp. Backfill only from `max(exchange_rate_history.recorded_at)` per currency, only where still NULL. No history means NULL. `updated_at` is never copied. Idempotent. `down()` drops only the column.
- `Currency::booted()` saving hook sets it only when `conversion_rate` or `rate_to_base` is dirty (create or update). An explicit value wins. Column is hidden from serialization. Casts to datetime.
- `ExchangeRateService` rate write uses `$currency->update(...)`, so model events fire. No edit needed there.
- `AssetUsdRateResolver` uses `rate_updated_at`; NULL = stale (`rate_stale`, fail-safe).
- Existing `ReconciliationSeverityTest::test_stale_rate_fails_safe` now ages `rate_updated_at`.
**Caveat (documented in the model).** Raw `DB::table('currencies')->update`, `Model::query()->update` and `upsert` bypass hooks and do not move the column. Sync jobs (`Sync*Currencies`) that use `updateOrCreate` fire events.
**Behavior note.** After deploy, stablecoins with no rate history have NULL and are treated as stale (reconciliation severity falls back to the fail-safe bump until the rate is next saved through the model). Owner action if wanted: save the rate once via the admin UI/model.
**Tests.** New `CurrencyRateFreshnessTest` (9): set on create and on rate change (both fields); unrelated edit moves `updated_at` but not `rate_updated_at`; same-value save does not move it; resolver trusts fresh; ignores fresh `updated_at` with old rate; NULL is stale; `max_age_hours` respected; migration backfill from history only, idempotent, no overwrite; down drops only the column and is repeatable.

## D6a: permission-history silent failures
**Finding.** `permission_changes` stops with no error when `PERMISSION_EVENTS_ENABLED=false` or auto-discovery is off/duplicated (a duplicate registration records every change twice).
**Change.**
- `App\Services\Governance\PermissionHistoryHealth` (flag + exactly-one-registration per Spatie event + optional rolled-back self-test + deduplicated warning).
- `php artisan fintech:permission-history-check [--self-test]`, exit 1 on any problem. Self-test grants one ungranted permission to an existing user inside a transaction that is always rolled back; skipped if no user/permission.
- `AuditServiceProvider` `booted()` callback calls `warnIfBroken()`. It acts only when `fintech.governance.enforce` is true, then writes `Log::critical('permission_history.broken', {problems: codes})`. Deduplicated with `Cache::add` (24 h per distinct problem set per cache store, so not per request; logs anyway if the cache is down). Errors are swallowed so a request is never broken. No PII in context.
- Documented in `docs/fintech/MAKER_CHECKER.md` section 10.
**Tests.** `PermissionHistoryHealthTest` (8): wired passes; flag off fails; missing listener fails; duplicate listener fails; self-test passes and rolls back; self-test fails with flag off; boot warning critical and once; no warning when enforce off or healthy. Existing `PermissionChangeListenerTest` (7) still pass.
**Limit.** "Once per deploy" is approximated by a 24 h cache window. A cache flush re-logs once.

## D6b: reconciliation evidence compatibility
**Findings (base 6f701b0 vs now).**
- Original shape at base: `json_encode($result->evidence)`, a JSON **list of source refs** (e.g. `["ledger_posting:1","tx:abc"]`; `RECONCILIATION.md` says "source refs from both sides"). Double-encoded because the column is json with an `array` cast, so the cast returns a JSON string.
- Close-out changed new rows with an amount to `{match_evidence, severity_normalization}`, a breaking shape change.
- Consumers: only `Admin\ReconciliationController::formatCase(detailed)` (`GET .../reconciliation-engine/cases/{id}`) returned `evidence`. The list endpoint, `Api\Admin\Reconciliation*` controllers, the frontend (`reconciliation-ops/page.tsx` shows `expected_state`/`actual_state`, not evidence) and Jest fixtures do not read it. The Investigation API never exposes evidence (`evidence` is a forbidden key; schemas are closed), so its OpenAPI/JSON schemas are unchanged and its contract tests still pass.
**Change.**
- Storage (`ReconciliationService`): original list entries stay at the top level; `severity_normalization` is one additional top-level key (`array_merge`). When nothing was normalized the evidence is exactly the original list.
- Read: `App\Support\Reconciliation\CaseEvidence::normalize()` (single accessor) handles double-encoded and single-encoded lists, list plus key, the transient nested shape, null and garbage. No stored data rewritten, no data migration.
- Admin case detail API: `evidence` returns the original list shape for every row form; `severity_normalization` is an additive sibling field (object or null). List endpoint unchanged.
- `docs/fintech/RECONCILIATION.md` documents the additive field.
**Decision for owner.** Your text asked for `severity_normalization` as a top-level key of the stored evidence. That is how it is stored. In the API response I put it beside `evidence`, not inside it, because stored evidence is a list and a list with an extra string key becomes a JSON object, which would break clients that iterate it as an array. If you want it inside `evidence` in the response too, say so.
**Also not done on purpose.** I did not add `severity_normalization` to the Investigation API: that contract is closed and bans evidence, so exposing it is a contract/security decision (new field in `reconciliation-case.v1` schema + OpenAPI). Say if you want it.
**Tests.** `CaseEvidenceCompatibilityTest`: 16 cases (8 stored shapes through the normalizer and through the admin API), list endpoint shape unchanged, read does not modify stored data. `ReconciliationSeverityTest` assertion updated (no nesting, entries at top level). Investigation suite 81 passed.

## D6c: custody network for multi-network assets
**Findings.** `ledger_accounts` has no network column. It has `purpose`, FE-M02 `dim_*` columns (provider/treasury/exchange, not network) and no `metadata`. Existing derivation (purpose match, single-network fallback) already returns one row per account and never merges. Unique index `la_v2_unique_account` is `(owner_type, owner_id, currency_id, account_type_code, purpose)`. The `ledger_accounts_guard_update` trigger freezes identity columns only (currency, owner, type, class, side, engine, account_type), so a new nullable column can be set later on accounts with postings.
**Change.**
- Migration `2027_01_23_000002_add_asset_network_id_to_ledger_accounts`: nullable FK to `asset_networks`, RESTRICT. No backfill. Idempotent. `down()` drops FK and column only.
- `LedgerAccount`: hidden attribute, `assetNetwork()` relation, not mass-assignable.
- `FinanceDashboardController::custodyNetwork`: tag first. A tag that belongs to another asset or is missing returns null (no fallback guess). Then the existing purpose and single-network fallbacks. Response shape unchanged.
- `php artisan fintech:custody-untagged-accounts [--json] [--include-inactive]`: read-only list of custody accounts of assets with 2+ networks that are `untagged` or `invalid_tag`, with balance and valid `asset_network_id` options.
- `docs/fintech/CUSTODY_NETWORK_TAGGING.md`: four-eyes tagging runbook (SQL in one transaction, writes `ledger_audit_events` row `custody_network_tag`), rollback, scope notes.
**Not done (needs your decision).** Re-tagging an already tagged account, enforcing one account per network, creating per-network accounts, or moving balances between accounts: these change attribution or ledger structure. No live ledger posting or existing data was changed.
**Tests.** `CustodyNetworkTagTest` (10): USDT on two networks gives two rows (tags beat unusable purpose); tag beats conflicting purpose; untagged stays null and three accounts give three rows; fallbacks still work; foreign-asset tag is null; command lists only untagged/invalid and changes nothing (accounts, postings, audit events compared before/after); empty-state message; runbook SQL passes the ledger triggers and is audited; FK RESTRICT blocks deleting a tagged asset network; migration up/down/idempotent without touching other data. `FinanceCustodyNetworkTest` (5) and `FinanceSummaryTest` (7) unchanged and green.

## Commits (this step)
1. `d8fba39` feat: dedicated currencies.rate_updated_at for stablecoin rate freshness
2. `f5b3027` feat: permission history check command and boot-time critical warning
3. `c7ede7a` docs: permission history check; style
4. `3ac1e5a` fix: backward compatible reconciliation evidence shape and tolerant case detail API
5. custody tag commit: feat: nullable asset_network_id tag for custody accounts with untagged listing command

## Files changed
- D5: `app/Models/Currency.php`, `app/Services/Reconciliation/AssetUsdRateResolver.php`, `database/migrations/2027_01_23_000001_add_rate_updated_at_to_currencies.php`, `tests/Feature/Fintech/Reconciliation/CurrencyRateFreshnessTest.php`, `tests/.../ReconciliationSeverityTest.php`
- D6a: `app/Services/Governance/PermissionHistoryHealth.php`, `app/Console/Commands/Fintech/PermissionHistoryCheckCommand.php`, `app/Providers/AuditServiceProvider.php`, `tests/Feature/Governance/PermissionHistoryHealthTest.php`, `docs/fintech/MAKER_CHECKER.md`
- D6b: `app/Support/Reconciliation/CaseEvidence.php`, `app/Services/ReconciliationService.php`, `app/Http/Controllers/Admin/ReconciliationController.php`, `tests/Feature/Fintech/Reconciliation/CaseEvidenceCompatibilityTest.php`, `ReconciliationSeverityTest.php`, `docs/fintech/RECONCILIATION.md`
- D6c: `app/Models/LedgerAccount.php`, `app/Http/Controllers/Admin/FinanceDashboardController.php`, `app/Console/Commands/Fintech/CustodyUntaggedAccountsCommand.php`, `database/migrations/2027_01_23_000002_add_asset_network_id_to_ledger_accounts.php`, `tests/Feature/Admin/CustodyNetworkTagTest.php`, `docs/fintech/CUSTODY_NETWORK_TAGGING.md`

## Tests executed (sequential, in payment-exchange-app, local test DB)
| Run | Result |
|---|---|
| tests/Feature/Fintech/Reconciliation (after D5) | 111 passed (398 assertions) |
| PermissionHistoryHealthTest + PermissionChangeListenerTest | 15 passed (41 assertions) |
| tests/Feature/Fintech/Reconciliation (after D6b) | 129 passed (516 assertions) |
| tests/Feature/Investigation (contract + endpoints) | 81 passed (2665 assertions) |
| CustodyNetworkTagTest + FinanceCustodyNetworkTest + FinanceSummaryTest | 22 passed (92 assertions) |
| tests/Unit/Architecture + CustodyNetworkTagTest | 23 passed (117 assertions) |
| tests/Feature/Governance | 70 passed (328 assertions) |
| tests/Feature/Admin | 42 passed (166 assertions) |
| tests/Unit | 448 passed (2744 assertions) |
| tests/Feature/Fintech + tests/Feature/Ledger (excl. group concurrency) | 266 passed (1585 assertions) |
| Pint on new files | clean (pint applied where it flagged style) |
Frontend Jest: not run, no frontend file touched. Concurrency group not re-run (no change to approval/ledger posting code).

## Remaining risks / decisions
1. NULL `rate_updated_at` for stablecoins without history is stale until a rate save goes through the model (D5).
2. Raw SQL rate updates bypass the hook (D5, documented).
3. `evidence` placement in the API response (D6b) and exposure in Investigation API: see decisions above.
4. Stored evidence for new rows is still double-encoded (reads are tolerant; not rewritten per instruction).
5. Custody accounts stay `network: null` until the owner tags them (D6c). Re-tagging and per-network account structure are undecided.
6. Boot warning dedup is cache-based (24 h window), not strictly per deploy (D6a).
