# Asset Registry (FE-M01)

Status: schema and read-only resolver implemented on the test database. **No data was backfilled, no balance changed, no non-test database migrated.** Sources: `.agents/tasks/fintech-m00/m01-baseline.md`, `m01-impl-registry.md`, roadmap FE-M01, and the code under `app/Domain/Assets/` and migration `2026_11_21_000002_add_asset_registry_columns.php`. Unconfirmed details are marked NEEDS_VERIFICATION.

## 1. Identity model

One canonical asset = one `currencies` row = one `asset_key`. No new `assets` table (D-08).

| Concept | Table / column | Role |
|---|---|---|
| Canonical asset | `currencies.asset_key` | Identity. Unique where not null. |
| Asset type | `currencies.asset_type` | `fiat, native, token, stablecoin, wrapped, bridged`. |
| Underlying | `currencies.underlying_currency_id` | Self-FK (RESTRICT) for wrapped and bridged. Must not equal the row itself. |
| Legacy bucket | `currencies.legacy_pooled` | Boolean, default false. Set nowhere yet. |
| Network | `networks.code`, `networks.family` | Canonical code and family (`bitcoin, evm, tron, solana`). Legacy `identifier` (TRC20...) stays as alias. |
| Deployment | `asset_networks` | Trusted metadata: contract, decimals, limits, status. |
| Display | `currencies.symbol`, `code` | Display and provider mapping only. Never identity. |

`asset_key` format: `fiat:<ISO>`, `<NETWORK_CODE>:native`, `<NETWORK_CODE>:<normalized contract>`.

## 2. Schema (migration `2026_11_21_000002`, all new columns nullable or defaulted)

| Table | New columns | Constraints |
|---|---|---|
| `networks` | `code`, `family` | partial unique `code`; CHECK family in bitcoin/evm/tron/solana |
| `currencies` | `asset_key`, `asset_type`, `underlying_currency_id`, `legacy_pooled` (default false) | partial unique `asset_key`; CHECK asset_type (6 values); CHECK underlying <> self; self-FK RESTRICT |
| `asset_networks` | `contract_address_normalized`, `is_native` (default false), `status` (default `active`), `required_confirmations`, `metadata` jsonb | **unique `(network_id, contract_address_normalized)`** where not null; one native per network; CHECK native has no contract; CHECK status; CHECK decimals 0..36 (`NOT VALID`, existing rows are not scanned) |

No existing column, index or FK was altered. No rows seeded. Existing `asset_networks` columns (`contract_address`, `decimals`, limits, enable flags) are unchanged. PostgreSQL only (partial indexes). The `down()` drops indexes, constraints, FK and the 11 new columns (data in them is lost).

## 3. Asset types

| Type | Meaning | Rules in `AssetType` |
|---|---|---|
| `fiat` | ISO currency, for example `fiat:BDT` | No contract, no native flag. |
| `native` | Gas asset of a network, no contract | `is_native`, one per network. |
| `token` | Contract token | Has normalized contract. |
| `stablecoin` | Contract token pegged to fiat | Has normalized contract. |
| `wrapped` | Same-network token that represents another asset 1:1 | `underlying_currency_id` required. Never fungible with its underlying. |
| `bridged` | Token minted on another network by a bridge | `underlying_currency_id` required. Never fungible with its underlying. |

Wrapped and bridged are **data model only**. Whether the platform supports them is owner decision Q23. No rows exist and no flag enables them. Exact consistency rules per type: see `app/Domain/Assets/AssetType.php` (NEEDS_VERIFICATION for the per-type contract requirement of `fiat`/`native` beyond what the migration CHECKs enforce).

## 4. Invariants

| ID | Statement | Enforced by | Tests |
|---|---|---|---|
| INV-ASSET-1 | One asset has one identity. `asset_key` is unique, `(network, normalized contract)` is unique, one native asset per network. | Partial unique indexes and CHECKs in the migration | `AssetRegistryTest` (AT-M01-05) |
| INV-ASSET-2 | Assets with different `asset_key` are never netted, pooled or mixed. | `Money`/`AssetId` mismatch exception; resolver refuses `legacy_pooled` rows | AT-M01-09 |
| INV-ASSET-3 | Decimals and contract come only from registry metadata (`asset_networks`). Display hints and provider payloads never override them. | Resolver reads `asset_networks.decimals` and normalized contract only; raw legacy `contract_address` is not trusted | AT-M01-06 |

Exception: the legacy pooled bucket is the only named exception to INV-ASSET-2 (roadmap), and is not yet marked on any row.

## 5. Unique (network, contract)

`CREATE UNIQUE INDEX` on `asset_networks (network_id, contract_address_normalized) WHERE contract_address_normalized IS NOT NULL`. The index exists but binds only rows whose normalized column is filled. Rows get filled by a future, owner-approved backfill, so a collision fails loudly at that time. Normalization per family (`ContractAddress`):

| Family | Rule |
|---|---|
| EVM | lower-case hex with `0x`; mixed-case input must pass the EIP-55 checksum (small pure-PHP `Keccak256` used for validation only) |
| Tron | base58check, case kept |
| Solana | base58, 32 bytes, case kept |
| Bitcoin | native only, no contract |

Unknown network identifiers are an error, never guessed (fixed fallback map: TRC20, ERC20, BEP20, SOL and others in `NetworkFamily`).

## 6. Resolver behaviour (`AssetRegistry::resolve(network, contract|null)`)

- Network is found by `code`, then by legacy `identifier`. A null contract resolves the native asset.
- Only backfilled rows resolve (`contract_address_normalized` set, or `is_native`). Unbackfilled rows do not.
- Rows of a `legacy_pooled` currency never resolve.
- A stored `asset_key` that differs from the derived key, or an inconsistent type, throws a registry error.
- `ResolvedAsset::money()` and `moneyFromMinorUnits()` build `Money` with registry decimals and reject over-precision.

## 7. Pooled USDT

Observed facts (baseline, read-only): the classic `USDT` currency row can have several `asset_networks` rows, so balances in `wallets` and ledger accounts keyed by that `currency_id` are **not attributable to a network by the schema**. Live-synced rows such as `USDT-TRC20` and `USDT-ERC20` (`source = live`) exist in the development-named DB. How many wallets and what totals are pooled on real data: NEEDS_VERIFICATION (S0 audit needs a production-like copy; the test DB has zero rows).

Resolution model (roadmap, staged and non-destructive):
- The classic `USDT` row becomes `legacy_pooled = true`, not a canonical asset. Each per-network row is a distinct canonical asset with its own `asset_key`.
- A pooled balance is never silently assigned. Attribution evidence order: (1) `deposit_requests.wallet_address_id -> wallet_addresses.network_id`; (2) `blockchain_deposits.network_identifier`; (3) `wallet_transactions` reference types; (4) `withdraw_requests` network as a negative signal. The rest is the unattributed remainder.
- Unattributed remainder, owner decision **Q22**: (a) assign to an owner-chosen default network; (b) keep in the legacy bucket, non-tradable, withdrawable only to a network with proven treasury cover; (c) refuse withdrawals until the user elects a network. Proposed interim: (b) with an owner-set sunset date.

## 8. Documented backfill plan (NOT EXECUTED)

| Stage | Content | State |
|---|---|---|
| S0 | Read-only audit. `php artisan fintech:assets-backfill-plan --json` lists proposed network code and family, normalized contract, `asset_key`, collisions, normalization failures, display-decimals mismatches and pooled candidates. | Command implemented. Run only on `paymentexchange_test` (0 rows). **Not run on real data.** |
| S1 | Expand: the migration above. | Implemented on test DB only. |
| S2 | Backfill `networks.code/family`, `asset_networks.contract_address_normalized/is_native`, `currencies.asset_key/asset_type`; set `legacy_pooled`. Idempotent, derived values only. Ambiguous rows go to a manual list. | **Not written, not run.** Needs Q22, G1, backup/restore test. |
| S3 | Resolve collisions, enforce, block new deposits into `legacy_pooled`. | Not started. |
| S4 | Shadow attribution report to `reconciliation_items`. | Not started. |
| S5 | Approved reclass journals in batches. | FE-M02 scope. Not started. |

The command is dry-run only: it has no apply mode and refuses `--apply`. Because the command must be run with an explicit database, every non-phpunit artisan command in this milestone uses `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan <cmd>`, after `db:show` confirms the target (the container environment otherwise wins over `.env.testing` and points at the development-named database).

Skipped and blocked: seeding Bitcoin and Polygon `networks` rows (G1), setting `legacy_pooled` or `asset_key` on real rows, admin UI or API exposure of the new fields (new columns are in `$hidden` and not in `$fillable`, so existing responses and writes are unchanged).

## 9. Existing files touched

`app/Models/Currency.php`, `Network.php`, `AssetNetwork.php`: `$hidden` and casts for the new columns only (git diff: 4, 3 and 15 added lines; no removals). Whether `Currency.php` also carries an earlier FE-M00.1 change: NEEDS_VERIFICATION. Guest Exchange files are not touched (path check in `FE-M01-REPORT.md`).

## 10. Risks, rollback, approvals

Risks: constraints bind only filled rows; `decimals` CHECK is `NOT VALID` (a legacy row above 36 decimals would fail on its next update; S0 should confirm none); `Network::code` is NULL until backfill; Keccak256 is a small local implementation validated against published vectors (a vetted library would be a new dependency); migration timestamp ordering; PostgreSQL only.

Rollback: `migrate:rollback --step=1` on the same database (verified on the test DB), then revert the `$hidden`/cast additions in the three models and delete `app/Domain/Assets`, the command and the two test folders.

Approvals required: the canonical model as implemented; Q22; Q23; G1 (network list, treasury and compliance); approval of an apply/backfill step; backup/restore test (start gate 4) before any non-test database migration; any change touching Guest Exchange or live-synced `currencies` rows (GX-5).
