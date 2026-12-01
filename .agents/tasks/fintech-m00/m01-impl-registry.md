# FE-M01 Part B: Asset registry

Scope: additive migration, read-only registry service, dry-run backfill command, tests. No commit, no staging. Guest Exchange untouched. No balance row, wallet, ledger or exchange execution code changed. No provider call.

## 1. Files

New:
- `database/migrations/2026_11_21_000002_add_asset_registry_columns.php` (up and down)
- `app/Domain/Assets/`: `AssetType` (fiat, native, token, stablecoin, wrapped, bridged; consistency rules), `NetworkFamily` (+ explicit identifier fallback map), `ContractAddress` (per-family normalisation), `Keccak256` (EIP-55 only), `AssetKey`, `AssetRegistry` (resolver), `ResolvedAsset` (maps to part A `AssetId`/`Money`), `Exceptions/{AssetRegistryException,InvalidContractAddressException}`
- `app/Console/Commands/AssetRegistryBackfillPlan.php` (`fintech:assets-backfill-plan`, dry-run only)
- `tests/Unit/Assets/ContractAddressTest.php` (23 tests), `tests/Feature/Assets/AssetRegistryTest.php` (25 tests)

Modified (existing models, serialisation and fillable unchanged): `app/Models/{Currency,Network,AssetNetwork}.php`. Each gets `$hidden` for the new columns, plus casts for them. New columns are not in `$fillable`, so existing admin writes cannot set them. Part A files are reused, not edited.

## 2. Schema (all nullable or defaulted)

| Table | New columns | Constraints |
|---|---|---|
| `networks` | `code`, `family` | partial unique `code`; CHECK family in bitcoin/evm/tron/solana |
| `currencies` | `asset_key`, `asset_type`, `underlying_currency_id`, `legacy_pooled` (default false) | partial unique `asset_key`; CHECK asset_type (6 values); CHECK underlying <> self; self-FK RESTRICT |
| `asset_networks` | `contract_address_normalized`, `is_native` (default false), `status` (default `active`), `required_confirmations`, `metadata` jsonb | **unique (network_id, contract_address_normalized)** where not null; unique one native per network; CHECK native has no contract; CHECK status; CHECK decimals 0..36 (`NOT VALID`, so existing rows are never scanned or rejected) |

Existing columns already cover decimals, min/max deposit and withdrawal, enable flags. Decimals source of truth stays `asset_networks.decimals` (D-15). No existing column, index or FK was altered. No seeded rows.

## 3. Behaviour

- `AssetRegistry::resolve(network, contract|null)`: network by code, then legacy identifier. Contract normalised per family: EVM lower-case with EIP-55 check on mixed case; Tron base58check, case kept; Solana base58 32 bytes, case kept; Bitcoin native only. Null contract resolves the native asset. Invalid contracts throw.
- Only backfilled rows resolve (`contract_address_normalized` or `is_native`). The raw legacy `contract_address` is never trusted (INV-ASSET-3). Rows of a `legacy_pooled` currency never resolve (INV-ASSET-2).
- USDT on two networks gives two keys, two `AssetId`s, and `Money` of one cannot be combined with the other.
- `ResolvedAsset::money()` and `moneyFromMinorUnits()` build the part A `Money` with registry decimals; over-precision is rejected.
- Mismatched `currencies.asset_key` vs the derived key, or an inconsistent type, throws a registry error.
- Network `code`/`family` fall back to a fixed identifier map (TRC20, ERC20, BEP20, SOL, ...); unknown identifiers are an error, never guessed.

## 4. Pooled USDT and backfill plan (nothing executed)

No balance or `wallets` row was migrated or rewritten. `legacy_pooled` is set nowhere. Roadmap stages: S1 (this migration) is expand only. S2 to S5 need owner approval (Q22, G1) and are not run. Plan for later:
1. S0: run `fintech:assets-backfill-plan --json` on a production-like copy. It lists proposed network code/family, normalised contract, `asset_key`, collisions, normalisation failures, display-decimals mismatches and pooled candidates (currencies with more than one `asset_networks` row, with wallet row count and total, read only). Attach the report to the review (AT-M01-08).
2. S2: after approval and a backup/restore test, write a separate apply change that fills `networks.code/family`, `asset_networks.contract_address_normalized/is_native`, `currencies.asset_key/asset_type`, and sets `legacy_pooled` on the classic USDT row. Ambiguous rows go to a manual list. Idempotent by construction (derived values only).
3. S3: collisions resolved, then enforce (indexes already exist; they cannot conflict until columns are filled). Block new deposits into `legacy_pooled`.
4. S4/S5: shadow attribution report, then reclass journals in FE-M02 under the Q22 option the owner picks (proposed (b)).

The command has no apply mode; `--apply` is refused. It printed `Database: paymentexchange_test`, 0 rows, no writes on the test DB.

## 5. Commands and results (test DB `paymentexchange_test` only)

- `db:show` with `DB_DATABASE=paymentexchange_test` confirmed target; `migrate --pretend`, `migrate`, `migrate:rollback --step=1`, `migrate` all ran on that DB only. The dev-named DB was not touched.
- `php artisan test tests/Unit/Assets tests/Feature/Assets`: **48 passed**, 158 assertions.
- Guest and ledger subset (GuestLiveOrderTest, QuoteOrderFlowTest, LedgerServiceTest, QuoteServiceTest): **71 passed**, same as baseline.
- Full suite (`m01b-after.xml`): **559 tests, 511 passed, 48 failed.** Baseline after part A: 511 tests, 463 passed, 48 failed. 511 + 48 new = 559; 463 + 48 = 511. The 48 failures are the same names as `m01-baseline-failed-names.txt` (compared by name): **0 new failures**, 48 pre-existing (provider unit tests, Swap, Webhook, Referral SMTP, OrderService, and similar; unrelated to assets).
- Existing-data safety test runs the migration `down()`, inserts legacy rows, `up()`, `down()`, `up()` inside the test transaction (PostgreSQL DDL is transactional) and asserts old columns are identical at each step and new ones get safe defaults.

## 6. Traceability

| ID | Covered by |
|---|---|
| INV-ASSET-1 / AT-M01-05 | unique `(network, contract)`, unique `asset_key`, one native per network, type/status/family/decimals CHECKs, native-without-contract, wrapped/bridged underlying link, asset_key format, unchanged serialisation, migration safety |
| INV-ASSET-2 / AT-M01-09 | USDT on two networks distinct; Money mismatch; `legacy_pooled` never resolves; wallets unchanged |
| INV-ASSET-3 / AT-M01-06 | decimals from `asset_networks`, display hint ignored, over-precision rejected, unbackfilled rows not resolvable, inconsistent key/type reported |
| AT-M01-07 | EVM checksum vectors, lower/upper accept, bad checksum reject, Tron/Solana case kept, Bitcoin none, Keccak vectors |
| AT-M01-08 | dry-run command reports, collisions, failures, no writes |
| AT-M01-10 | Guest subset green (71); no Guest file or row touched |
| Not covered | AT-M06-10 ("payload decimals ignored and case raised" is webhook-side, M06); case-raising on mismatch (no payload path in M01); `networks` rows for Bitcoin/Polygon not seeded (G1) |

## 7. Risks

- Unique and CHECK constraints bind only rows that set the new columns; a future backfill with collisions will fail loudly, which is intended.
- `asset_networks.decimals` CHECK is `NOT VALID`: an existing row with decimals above 36 would fail on its next UPDATE. Not expected; S0 should confirm.
- Hidden attributes: any code that relied on `toArray()` including new columns does not exist (columns are new). Code using `$model->code` on `Network` now gets NULL until backfill.
- Keccak256 is a small pure-PHP implementation used only for checksum validation; it matches published vectors and real addresses. A vetted library would be a new dependency (not added).
- Wrapped/bridged are data model only (Q23). Whether `wallets`/ledger accounts need per-network keys is FE-M02.
- Migration timestamp `2026_11_21_000002` must sort after any later migration merged first.
- PostgreSQL only (partial indexes).

## 8. Rollback

`php artisan migrate:rollback --step=1` (with `DB_DATABASE` set to the same DB; verified on the test DB) drops the indexes, constraints, FK and the 11 new columns; data in those columns is lost, nothing else depends on them. Code rollback: delete `app/Domain/Assets`, the command, the two test folders, the migration, and revert the `$hidden`/casts additions in the three models.

## 9. Approvals and skipped items

- Owner: canonical model as implemented; Q22 option for pooled USDT; Q23 wrapped/bridged support; G1 network list (Bitcoin, Polygon rows) and contract registry (treasury and compliance); approval to write an apply/backfill step; backup/restore test before running the migration on any non-test DB (start gate 4).
- REQUIRES EXPLICIT OWNER AUTHORIZATION (skipped): any change to Guest Exchange code, tables or live-synced `currencies` rows (GX-5, renaming `code`); setting `legacy_pooled` or `asset_key` on real rows; admin UI/API exposure of the new fields (would change existing responses).
- Not started: FE-M02.
