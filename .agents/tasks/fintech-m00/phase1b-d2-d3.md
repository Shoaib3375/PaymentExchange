# Phase 1b, Owner Decisions 2 and 3

## D2: idempotent same-status PATCH (self-edges)
- `ReconciliationCase::STATUS_TRANSITIONS`: every status (incl. open, action_required, resolved, auto_resolved, rejected) now has a self-edge. All other edges out of terminal states stay forbidden (422, `allowed` is now `[<terminal>]`).
- `ReconciliationController::updateCaseStatus`: validation `in:` list is now every key of STATUS_TRANSITIONS (so `open`, `action_required`, `auto_resolved` are valid for a same-status no-op; a transition INTO them from another status is a 422 transition error instead of a validation error). A PATCH to the current status returns 200 `{unchanged:true,status:<stored status>}` before any write: no update, no model events, notes ignored, no audit/outbox rows, no updated_at/resolved_at/escalated_at change.
- Changed tests (ReconciliationCaseStatusTransitionTest):
  - test_transition_map_matches_the_specification: expected sets now include the self-edge; terminal maps are `[self]`.
  - invalidEdges: removed `escalated->escalated`, `investigating->investigating` (now valid no-ops); added `open->action_required`, `investigating->auto_resolved`.
  - test_terminal_cases_cannot_be_reopened: skips the same-status target; `allowed` is `[terminal]`.
  - test_unknown_status_is_422_not_500: `OPEN` no longer a validation error (valid same-status value); replaced with `investigating_x`.
  - allowedEdges provider now also generates self-edge cases (status unchanged, 200).
  - New: test_same_status_patch_is_idempotent_noop (each of 9 statuses, run twice, row identical incl. timestamps, outbox_events and financial_audit_entries counts unchanged), test_same_status_patch_fires_no_model_events, test_real_transition_is_not_reported_as_unchanged.
- Result: 67 passed (247 assertions). A first run had 7 failures from `create_activity_log` migration errors (shared test DB contention); the rerun was clean.
- Pint --test on the existing (not new) test file reports class_attributes_separation; not touched.

## D3: severity default = high
- Key path decision: the real key is `fintech.reconciliation.severity.default`. `fintech.governance.reconciliation.severity.default` is referenced nowhere (grep of app, config, tests, docs). No parallel nesting added; default changed to `env('FINTECH_RECONCILIATION_SEVERITY_DEFAULT', 'high')`, with a config comment recording this. A test asserts the governance path is null.
- Classifier: hard-coded floor `WALLET_BALANCE`/`LEDGER_INTEGRITY` = high (clamp; config can raise, never lower). Fallback for missing/invalid default is now `high` (was medium).
- by_case_type entries (six types still `medium`, DELAYED_SETTLEMENT `low`) are NOT changed: the default applies only to unspecified types. OWNER DECISION NEEDED if "high globally" should also raise those explicit entries.
- Unnormalized fail-safe: bump capped at high is kept. Still meaningful (stops auto-critical, and explicit medium/low types are still bumped). Documented in config.
- asset_thresholds exists (`fintech.reconciliation.severity.asset_thresholds`, code-only, decimal strings); config comments now carry BTC/ETH/EURC examples.
- Changed tests (SeverityClassifierTest): helper default medium->high; test_default_stays_medium_when_no_rule_applies replaced by test_default_is_high_for_unspecified_case_types (missing/invalid default now high); test_invalid_config_and_amounts_fall_back_safely expectations medium->high. New: hard floor clamp, fail-safe cap, asset-threshold override. New file SeverityConfigDefaultsTest (4 tests).
- Results: tests/Unit/Reconciliation + tests/Feature/Fintech/Reconciliation: 114 passed (442 assertions); SeverityConfigDefaultsTest 4 passed (7 assertions). Pint --test on the new file passes.
