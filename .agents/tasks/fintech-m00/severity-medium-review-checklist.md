# Six explicit medium reconciliation case types: owner review checklist

Source: `config/fintech.php` -> `fintech.reconciliation.severity.by_case_type`. No config values were changed. All six stay `medium` pending individual owner review.

Global default is `high`. Thresholds (USD-equivalent, normalized): high at 1,000, critical at 10,000. Amount escalation takes the maximum of the case-type rule and the amount level. If an amount cannot be normalized to USD (no asset threshold and no trusted rate), severity is bumped one level, capped at high (medium -> high). Wallet balance and ledger integrity runs are hard-floored at high.

Pinned by: `tests/Unit/Reconciliation/SeverityMediumCaseTypesCharacterizationTest.php`.

Example results below use USD-equivalent amounts: 500 -> medium, 1,000 -> high, 10,000 -> critical, unnormalizable asset -> high. They are identical for all six types, because the rule is the same `medium`.

| Case type | Rule | Produced today by |
|---|---|---|
| MISSING_INTERNAL | medium | `ReconciliationService::run()` when a match result is unmatched |
| AMOUNT_MISMATCH | medium | `ReconciliationService::run()` when a match result needs review |
| MISSING_EXTERNAL | medium | Nothing in app code. Allowed by the DB CHECK constraint and model constant only |
| STATUS_MISMATCH | medium | Nothing in app code (swap reconciliation uses the separate `provider_status_mismatch` type) |
| UNMATCHED_DEPOSIT | medium | Nothing in app code as a reconciliation case (unmatched deposits go to the `unmatched_deposits` table) |
| FEE_DISCREPANCY | medium | Nothing in app code |

Note: only MISSING_INTERNAL and AMOUNT_MISMATCH are created by the current reconciliation run; I found no other creator in `app/`, `database/` or `routes/`. The other four are reserved types, so their severity matters when they are first implemented.

## Per type

### 1. MISSING_INTERNAL
- Meaning: external record (provider, chain, bank) has no internal counterpart.
- Examples: 500 USD -> medium; 1,000 -> high; 10,000 -> critical; unnormalized asset -> high.
- Risk staying medium: a small missing internal record could hide an unrecorded inflow or a guest-order deposit not booked. 24h SLA.
- Risk raising to high: more alerts, since every unmatched item would be high-priority.
- Question: should any missing internal record (regardless of amount) be high, given it can mean unbooked funds?

### 2. AMOUNT_MISMATCH
- Meaning: matched pair with differing amounts.
- Examples: same as above.
- Risk staying medium: small differences are often rounding or fees; amount escalation already covers large values.
- Risk raising: noise from tolerance-level differences.
- Question: is amount-based escalation alone sufficient, or should mismatches on wallet/ledger-linked runs always be high (they already are via the run floor)?

### 3. MISSING_EXTERNAL
- Meaning: internal record with no external confirmation.
- Risk staying medium: a payout or deposit recorded internally but never confirmed externally may mean funds were never moved or were lost. 24h SLA.
- Risk raising: noise when providers lag.
- Question: should unconfirmed payouts be high, with only deposits at medium?

### 4. STATUS_MISMATCH
- Meaning: both sides exist but disagree on status.
- Risk staying medium: usually timing; stale mismatches can mask a failed payout.
- Risk raising: noise from normal timing differences.
- Question: should it escalate by age (like DELAYED_SETTLEMENT) rather than by fixed severity?

### 5. UNMATCHED_DEPOSIT
- Meaning: a deposit on chain with no matching order.
- Risk staying medium: customer funds could be held without an order; compliance exposure (unattributed funds). Relevant to guest orders, which have no user_id.
- Risk raising: more high cases for harmless wrong-address transfers.
- Question: should unattributed deposits be high, with compliance notification?

### 6. FEE_DISCREPANCY
- Meaning: recorded fee differs from the expected or external fee.
- Risk staying medium: systematic fee error is low per item but accumulates in revenue.
- Risk raising: noise.
- Question: should repeated discrepancies (count over a window) escalate instead of a fixed level?

## Decision needed from the owner

For each of the six: keep medium, raise to high, or add a rule (age, count, or asset-based). Until then, the characterization test fails if a value changes.
