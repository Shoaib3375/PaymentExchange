# Wallet balance fields (Phase 2B-2, O5 and fix 5)

Status: implemented with every reservation flag OFF. Production activation is not approved.

## Field meanings

Every wallet API returns three standardized fields. They are JSON strings with exactly 8 decimals (the `wallets.balance` storage scale, for every currency), never JSON numbers.

| Field | Meaning |
|---|---|
| `total_balance` | Operational `wallets.balance`. The ledger is not used (O5: the operational balance stays the source until `fintech.ledger.authoritative` is approved). |
| `reserved_balance` | Remaining amount of active wallet holds (`balance_holds`, `hold_kind = 'wallet'`, states PENDING/RESERVED/PARTIALLY_SETTLED). Always `0.00000000` while `fintech.wallet.holds_enabled` is false. |
| `available_balance` | `total_balance - reserved_balance`. This is what a new debit or withdrawal may spend. |

Existing keys keep their meaning and type: `balance` (total), `frozen_balance`, `pending_balance` (decimal strings, unchanged).

Display rounding to `currencies.decimal_places` is a client concern. The API never truncates stored precision.

## Endpoints

| Endpoint | Before Phase 2B-2 | After |
|---|---|---|
| `GET /api/v1/wallets`, `GET /api/v1/wallets/{currency}` | `balance`, `frozen_balance`, `pending_balance`; `available_balance` and `reserved_balance` only while holds were on (total read from the ledger when `fintech.ledger.enabled`) | same existing keys, plus `total_balance`, `reserved_balance`, `available_balance` always (operational total) |
| `GET /api/v1/admin/wallets`, `GET /api/v1/admin/wallets/{wallet}`, `GET /api/v1/admin/users/{user}/wallets`, freeze/unfreeze/adjust responses | same as above | same as above |
| `GET /api/v1/withdrawal/currencies` | `available_balance` = raw `wallets.balance` (TOTAL), `"0.00000000"` without a wallet | `available_balance` = total - reserved; added `total_balance`, `reserved_balance`, `legacy_total_balance` (deprecated) |

Not wallet balance APIs (unchanged): the finance dashboard per-asset aggregates (already total minus active holds), the internal investigation `users/{id}/wallets` contract (owned by agio-investigation), admin global search badges, ledger account browse (`available_balance` there is a ledger-account field).

## Fix 5: compatibility strategy (option ii, in place)

`available_balance` on `GET /api/v1/withdrawal/currencies` is corrected in place so that it means total minus reserved on every endpoint.

- With holds off (today, and in every environment until owner activation) reserved is zero, so `available_balance` is byte-identical to the old value (same string, same scale).
- `legacy_total_balance` carries the old meaning (raw total). It is deprecated on arrival and exists only for clients that relied on the old value being the total.
- Activation implication: once `fintech.wallet.holds_enabled` is turned on, `available_balance` shrinks by the reserved amount for wallets with pending hold-backed withdrawals. Clients that need the gross figure must read `total_balance`.
- The user withdrawal page (`frontend/app/(app)/withdrawal/page.tsx`) reads `available_balance` for "has balance", the input `max` and "Use max". Under this option it shows the spendable amount, which is the correct value, so no frontend change was made.

Option (i), a versioned field or route, was rejected: the unversioned response would keep `available_balance` meaning total, so one field name would keep two meanings for every client that does not opt in, and the code would need two response paths.

## Deprecation timeline (proposed, owner decision OD-B2-12)

| Date | Event |
|---|---|
| Phase 2B-2 | `legacy_total_balance` added, marked `deprecated: true` in `docs/fintech/openapi/wallet-balances-v1.yaml` |
| Production holds activation (separately approved) | `available_balance` starts to differ from `total_balance` where funds are reserved |
| Not before 90 days after production holds activation | `legacy_total_balance` may be removed, as a separate owner-approved change |
