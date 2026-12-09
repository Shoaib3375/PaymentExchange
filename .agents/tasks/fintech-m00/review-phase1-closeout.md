
# Phase 1 close-out: bound LARGE_WITHDRAWAL approvals, extended reconciliation statuses, USD-normalized severity

The diff (base `6f701b0` through HEAD plus worktree) makes `withdrawal_id`, `user_id` and `amount` mandatory and validated for LARGE_WITHDRAWAL approval requests, and makes the enforce-time gate require the same fields. It adds an additive migration for four reconciliation statuses with one shared transition map, and it normalizes severity thresholds to USD with a fail-safe bump. It also documents and tests Spatie permission-event auto-discovery. Guest, provider, route, frontend and hold/reservation files are untouched, and the report's numbers match the recorded evidence files.

Watch for: the `STATUS_TRANSITIONS` map has no self-edges, so a PATCH to a case's current status now returns 422 where it used to succeed (confirmed, documented in report risk 10a). The submit-time pending check is not repeated at gate time and has no lock (confirmed, documented in risk 11, harmless while `fintech.governance.enforce` is false). `config/fintech.php` still has `severity.default = 'medium'`; "default high" is implemented only as run-type floors for WALLET_BALANCE and LEDGER_INTEGRITY (confirmed, unchanged from base, and the report states this reading).

**Verdict**: APPROVED

## High-level view

Large-withdrawal approvals are now bound to a real, pending withdrawal at submit time. The service checks ownership, positive integer ids and a BCMath amount comparison, and the controller maps failures to 422 with a code. The gate in `WithdrawRequestController::approve()` looks up by `payload->>'withdrawal_id'`, requires all three fields and rejects reference-only payloads. It is still behind `fintech.governance.enforce`, whose default is unchanged.

The status migration only widens the CHECK constraint, and `down()` refuses to run while any row uses a new value. The model holds the one transition map and the controller reads it. Terminal states have no outgoing edges, input is lowercased before validation, and invalid edges return 422 instead of a database 500.

Severity classification now picks per-asset thresholds first, then USD conversion through a narrow resolver (USD identity, or a stablecoin inside a peg band with a fresh `updated_at`), and otherwise fails safe. The fail-safe bumps the base severity one level, capped at `high`, and records `unnormalized_amount` in the evidence. All amount math is BCMath on strings.

Permission-event discovery is documented in config, the listener docblock and MAKER_CHECKER.md, and the report's tests are present. The report's test numbers match the evidence files, and no Phase 2 work is present.

<details>
<summary>Issues (5)</summary>

1. **No self-edge in transitions** (confirmed) — PATCH to the current status now returns 422, a behavior change from the old endpoint. Confirm no client relies on idempotent PATCH, or add self-edges.
2. **Gate does not re-check pending or lock** (confirmed) — a withdrawal can change state between submit and approval. Add a re-check and lock before turning on `fintech.governance.enforce`.
3. **Evidence shape change** (confirmed) — case `evidence` becomes `{match_evidence, severity_normalization}` when an amount was evaluated and stays flat otherwise. Check external API consumers, since none were found in `frontend/src` or `resources`.
4. **Full suite predates pint formatting** (confirmed) — only the Reconciliation and Governance suites (160 tests) were re-run after formatting five new files. Run the full suite once more before merge.
5. **`severity.default` still `medium`** (confirmed) — "default high" applies only through the run-type floors. Confirm this reading with the owner.

</details>

<details>
<summary>Details</summary>

### Submit-time binding and the enforce-time gate

`assertWithdrawalBinding` runs only for `LARGE_WITHDRAWAL`, so other operation types are unaffected. The amount regex allows at most 8 decimals, matching the `bccomp` scale. `user_id` is compared as `(string)(int)`, so a numeric string cannot bypass the ownership check. `withdrawal_reference` is checked only when present. The gate's `whereRaw("payload->>'withdrawal_id' = ?")` is PostgreSQL-specific, which matches the rest of this change (the migration is pgsql-only too). The gate repeats the field presence check, so older reference-only APPROVED rows no longer pass when enforcement is on (the report states this and the test `test_d_reference_only_payload_no_longer_passes_when_enforced` covers it). The gate does not re-check `pending` and the submit check takes no lock, so the state can change between submit and approval (confirmed). This is low impact while the flag is off and should be fixed before enabling it.

Existing tests were changed from LARGE_WITHDRAWAL to MANUAL_WALLET_ADJUSTMENT fixtures. This is disclosed in `closeout-test-changes.md` and is consistent with the new submit rule, with no weakening of assertions.

### Status migration and the single transition map

The migration drops and recreates the CHECK inside one transaction using NOT VALID then VALIDATE. Existing rows already satisfy the wider list, so the migration is additive and re-runnable. `down()` counts rows in the four new statuses and throws before touching anything. Rollback, re-apply and refusal evidence is in `closeout-d2-migration-evidence.md` and `closeout-final-rollback-rerun.txt`. The refusal path is covered by test, not re-run live (stated in the report).

`ReconciliationController` dropped its private status list and uses `ReconciliationCase::ADMIN_TARGET_STATUSES` and `canTransitionTo`. `resolved`, `auto_resolved` and `rejected` map to empty arrays. The removed `RESOLVED to OPEN` special case is now covered by the map. The uppercase constants in the `Fintech\ReconciliationCase` subclass are removed in favor of the inherited lowercase ones. This removes public symbols that could never be stored, which is a minor API change noted in the diff comment. The absence of self-edges is a behavior change (confirmed, issue 1). `ReconciliationCase::escalate()` was narrowed to the three legacy open statuses so it cannot move an M08-status case back to `action_required`.

### Severity normalization

Precedence in `severityForAmount` is: `asset_thresholds` (with the legacy `amount_thresholds.assets` alias), then the USD path, then the fail-safe. If no USD thresholds are configured, amounts do not affect severity. The USD path multiplies with `bcmul` at scale 16 and compares with `bccomp`. The resolver accepts only USD identity or a stablecoin inside the 0.90 to 1.10 band with a fresh `updated_at`, so a rate stored in an unknown direction (BTC) is rejected rather than guessed. The fail-safe bump is capped at `high` and logs without amounts. Zero or malformed amounts skip normalization and are not bumped. No floats appear in the diff. `severity_normalization` is stored next to the original match evidence. The evidence column stays double-encoded as before (report risk 4). Because `updated_at` doubles as the rate-staleness signal, any unrelated edit to a currency row refreshes the rate's apparent age (likely, the report mentions the lack of a staleness column).

### Protection, scope and report accuracy

`git diff --name-only` against the base lists no guest, provider, route, frontend, hold or reservation file. The only `Guest` match is the evidence text file `closeout-final-guest-tests.txt`. `closeout-final-pathcheck.txt` agrees and counts 31 files before the evidence files were added. `docs/fintech/milestone-reports/COMMIT-354b8da-INVESTIGATION.md` exists and the report records no decision. Report figures match the evidence: 1157 passed, 1 skipped, 0 failed (9723 assertions, 1027.29 s); 52 guest/hold tests passed (250 assertions); 160 post-pint tests passed (633 assertions). The report states plainly that the full suite predates pint and that PHPStan is not configured. No invented results were found.

Not tested: the live refusal path of `down()` in this step, a case with a status PATCHed to itself in a client flow, and external consumers of the changed `evidence` shape. I ran no tests, per the instructions.

</details>

<details>
<summary>File map</summary>

The full diff is `git diff 6f701b01099fd6dbf10d11aebfebcaa6bf1fc580`.

- `app/Services/ApprovalRequestService.php`, `app/Exceptions/ApprovalBindingException.php`: submit-time binding validation.
- `app/Http/Controllers/Admin/ApprovalRequestController.php`: 422 mapping.
- `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`: stricter gate.
- `app/Models/ReconciliationCase.php`, `app/Models/Fintech/ReconciliationCase.php`: statuses and transition map.
- `app/Http/Controllers/Admin/ReconciliationController.php`: shared map, lowercase input, 422.
- `database/migrations/2027_01_22_000001_extend_reconciliation_cases_status_check.php`: widened CHECK.
- `app/Services/Reconciliation/SeverityClassifier.php`, `AssetUsdRateResolver.php`, `app/Services/ReconciliationService.php`, `config/fintech.php`: severity normalization.
- `config/permission.php`, `app/Listeners/PermissionChangeListener.php`, `docs/fintech/MAKER_CHECKER.md`: permission-event docs.
- `docs/fintech/milestone-reports/*`: close-out report and 354b8da investigation.
- `tests/**`: new and updated tests.
- `.agents/tasks/fintech-m00/closeout-*`: evidence.

</details>
