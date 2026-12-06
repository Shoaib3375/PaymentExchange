# Custody network tagging (Phase 1b D6c)

`custody_assets_by_asset` in `GET /api/v1/admin/finance/summary` returns one row per custody
(`platform_treasury`) ledger account: `{asset_code, network, total}`. Balances are never split,
merged or re-attributed.

## How `network` is resolved (first match wins)

1. `ledger_accounts.asset_network_id` tag (nullable FK to `asset_networks`, RESTRICT). If the tag
   belongs to another asset, or its network is missing, the result is `null`. It does not fall back.
2. Account `purpose` naming one of the asset's registered networks (`TRC20`, `custody_erc20`, ...).
3. The asset is registered on exactly one network.
4. Otherwise `null`.

The tag is never set by code. No migration backfills it. Untagged accounts of multi-network
assets (for example USDT on TRC20 and ERC20) keep `network: null` until the owner tags them.

## Find accounts that need a tag (read-only)

```bash
php artisan fintech:custody-untagged-accounts          # table
php artisan fintech:custody-untagged-accounts --json
php artisan fintech:custody-untagged-accounts --include-inactive
```

It lists custody accounts of assets registered on two or more networks that are `untagged`, or have an
`invalid_tag` (tag belongs to another asset), with the balance and the valid `asset_network_id`
options. It writes nothing.

## Manual tagging procedure (audited, four-eyes)

Tagging only sets a label on the account. It does not move money and writes no ledger postings. The
column is not one of the identity columns frozen by `ledger_accounts_guard_update`, so it works on accounts that already
have postings. Decide the network from evidence outside this system (custody wallet address, provider
statement, treasury records), never from the balance size.

1. Operator raises a ticket naming the account id, the target `asset_network_id`, and the evidence.
   A second person (approver) signs it off.
2. Back up (or confirm a recent backup of) `ledger_accounts`.
3. Run in one transaction on the primary, with real operator and approver user ids:

```sql
BEGIN;

-- Must return exactly one row, otherwise stop: right account type, untagged, same asset.
SELECT la.id, la.code, la.currency_id, an.id AS asset_network_id, an.currency_id AS an_currency
FROM ledger_accounts la JOIN asset_networks an ON an.currency_id = la.currency_id
WHERE la.id = :account_id AND an.id = :asset_network_id
  AND la.account_type = 'platform_treasury' AND la.asset_network_id IS NULL;

UPDATE ledger_accounts
SET asset_network_id = :asset_network_id, updated_at = now()
WHERE id = :account_id AND account_type = 'platform_treasury' AND asset_network_id IS NULL
  AND currency_id = (SELECT currency_id FROM asset_networks WHERE id = :asset_network_id);
-- Must report UPDATE 1.

INSERT INTO ledger_audit_events (event, actor_type, actor_id, approver_type, approver_id, reason, meta, created_at)
VALUES ('custody_network_tag', 'user', :operator_user_id, 'user', :approver_user_id,
        'TICKET-123: <short reason, no personal data>',
        json_build_object('ledger_account_id', :account_id, 'asset_network_id', :asset_network_id, 'previous', NULL),
        now());

COMMIT;
```

4. Re-run `fintech:custody-untagged-accounts` and open the finance summary to confirm the new row.

Re-tagging an already tagged account (changing the network) is not covered by this procedure. It changes how a
balance is attributed and needs a separate decision.

## Rollback

`php artisan migrate:rollback --path=database/migrations/2027_01_23_000002_add_asset_network_id_to_ledger_accounts.php`
drops the FK and the column only. The tags are lost; `ledger_audit_events` rows (append-only) keep the history, so tags can be
re-applied from them. Postings, balances and other columns are not touched.

## Scope notes

- The unique index on v2 ledger accounts is unchanged: two custody accounts for one asset still need
  different `purpose` (or owner) values. The tag does not relax this.
- If the owner wants one account per asset network enforced, or a new account per network created, that
  changes ledger structure and needs a separate decision.
