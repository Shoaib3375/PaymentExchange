# Closeout test changes

## Decision 1: LARGE_WITHDRAWAL approval requests require bound fields

Production code: `ApprovalRequestService::submit` now rejects `LARGE_WITHDRAWAL` payloads without valid
`withdrawal_id`, `user_id`, `amount` (ApprovalBindingException, HTTP 422 with `code`).
`WithdrawRequestController::approve` gate (still behind `fintech.governance.enforce`) now requires all three
fields on the matched APPROVED request; reference-only no longer satisfies it. `withdrawal_reference` is optional
metadata (checked only if present). Gate lookup is by `payload->>'withdrawal_id'` instead of reference.

No production flow submits reference-only LARGE_WITHDRAWAL payloads (grep of app/: only the admin API store
endpoint and the gate reference LARGE_WITHDRAWAL; the feature is shadow/unused).

| Test file | Change | Reason |
|---|---|---|
| tests/Unit/Governance/MakerCheckerServiceTest.php | fixtures switched from LARGE_WITHDRAWAL to MANUAL_WALLET_ADJUSTMENT (payload `reference`) | tests exercise generic maker-checker transitions, not withdrawal binding; reference-only LARGE_WITHDRAWAL submit is now rejected |
| tests/Feature/Governance/ApprovalRequestIndexMigrationTest.php | same switch (expireStale test) | same |
| tests/Feature/Governance/ApprovalRequestApiTest.php | `submit()` fixtures (auditor, self-decision) and unused `createApprovedRequest` switched to MANUAL_WALLET_ADJUSTMENT; `test_large_withdrawal_passes_with_approved_request` payload now includes withdrawal_id, user_id, amount | same; gate now requires bound fields |
| tests/Feature/Governance/WithdrawalGovernanceGateTest.php | `test_d_reference_only_payload_still_proceeds` replaced by `test_d_reference_only_payload_no_longer_passes_when_enforced` (expects 403); added missing-field, fully-bound-without-reference, and enforce=false-with-reference-only tests | gate no longer accepts reference-only |
| tests/Feature/Governance/LargeWithdrawalApprovalSubmitTest.php | new, 11 tests | submit-side validation |

## D2 reconciliation status migration

| Test file | Change | Reason |
|---|---|---|
| tests/Feature/Fintech/Reconciliation/ReconciliationCaseStatusTransitionTest.php | new, 47 tests (every allowed edge, invalid edges 422 with allowed set, terminal protection, case-insensitive input, 422 vs 500, timestamps, legacy semantics) | transition map + endpoint |
| tests/Feature/Fintech/Reconciliation/ReconciliationStatusCheckMigrationTest.php | new, 5 tests (up allows 4 values, down refuses/succeeds, idempotent) | migration 2027_01_22_000001 |

No existing tests were modified. Sibling suites run: Fintech, Unit/Reconciliation, Investigation, Governance, Providers, Unit/Architecture (316 passed, 1 skipped).
