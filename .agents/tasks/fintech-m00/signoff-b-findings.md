# Sign-off B, step 1: findings (guest manual review operator workflow)

Starting HEAD: `bccde1abf6d4f80d6a800468c77d683cfa738686` (see `signoff-b-base-sha.txt`). Branch `fintechEngineeringIntegration`, nothing pushed.
Phase 2 is NOT approved and not started. Flag `GUEST_MANUAL_REVIEW_ENABLED` stays false; no `.env` file touched.

## 1. Existing manual-review implementation

| Piece | What exists |
|---|---|
| `OrderManualReviewService` | `flag()` (first reason wins, idempotent, flag-gated), `isInReview()` (flag on, `user_id` null, `manual_review_reason` set, status `awaiting_deposit`), `onGuestCancelled()` (opens a medium `refund_required` case when a provider execution id exists), `recordLateDeposit()` (opens a high `refund_required` case for a deposit to a cancelled/failed guest order). Reasons: `NO_DEPOSIT_ADDRESS`, `PROVIDER_VERIFICATION_REQUIRED`, `PROVIDER_UNAVAILABLE`. |
| Order columns | `orders.manual_review_reason varchar(64)`, `orders.manual_review_at` (migration `2027_02_01_000001`). No status added. |
| `order_events` | One row per flag, reason `Manual review: <CODE>`, actor `system`, no PII. |
| `OrderResource` | With flag on and guest order: `manual_review`, `manual_review_reason`, `manual_review_message_key`; `deposit_instructions` withheld while in review. Admin responses carry `manual_review_reason` / `manual_review_at`. |
| Frontend | `GuestManualReviewNotice` replaces the deposit block (reference, "do not send funds", cancel kept). |
| Cancel | `OrderService::cancel` via the guest cancel route; a second cancel is idempotent (200). Cancel does not call the provider. |
| Reconciliation | `ReconciliationCase` type `refund_required` (existing, opened via `openOrCreate`, one open per order). `GuestOrderReconciliationService` opens `guest_manual_review_stale` after `fintech.guest.reconciliation.manual_review_sla_minutes` (60, env `GUEST_RECONCILIATION_MANUAL_REVIEW_MINUTES`). |
| Report | `fintech:guest-manual-review-report [--all]`, read-only. |
| Gaps this workflow addresses | No operator case, no roles, no escalation, no refund recommendation/approval/record, no operator audit trail, no way to clear review state. |

Review-signoff-a finding (`review-signoff-a.md` / `.json`): review state never clears. A flag-on order whose deposit address is provisioned later keeps `manual_review_reason` and stays hidden behind the "pending verification" notice. **Handled by `resolve_release` in step 2.** Step 1 adds the storage: nullable `orders.manual_review_resolved_at` (migration `2027_04_01_000003`). Step 2 must make `OrderManualReviewService::isInReview()` treat a non-null `manual_review_resolved_at` as "not in review". `app/Models/Order.php` is not edited (the column is read through the attribute bag).

## 2. Roles, permissions, governance primitives

- Existing seeder roles: `super_admin`, `finance_admin`, `treasury_operator`, `compliance_officer`, `reconciliation_operator`, `withdrawal_approver`, `auditor`, `support_operator`, `service_account`.
- `operations_reviewer` and `finance_approver` did NOT exist. Both are added now. `compliance_officer` is reused.
- Naming: kebab-case verbs (`view-ledger`, `approve-withdrawal`, `resolve-monitoring-case`), guard `web`, seeded with `firstOrCreate`, role grants via `syncPermissions`. `super_admin` gets every permission through the `__all__` sentinel at seed time, so a new permission reaches `super_admin` only after the seeder runs. Break-glass use by `super_admin` must be audited (step 2 writes `guest_review_audit_entries` with the actor role).
- `EnsureUserIsAdmin` (uncommitted, owner-held) checks `is_admin` or role names; it is unrelated to these permissions and is not touched.
- Maker-checker: `ApprovalRequestService` (`submit`/`approve`/`reject`), table `approval_requests` with enum `operation_type`, `maker_id`/`checker_id`, DB check `maker_id <> checker_id`, unique pending index per (operation_type, maker_id), optional step-up through `StepUpAuthService`, callbacks, financial audit writer, outbox.

### Reuse vs new table: decision

**Dedicated additive tables; the approval_requests table is not reused.** Reasons:
1. `operation_type` is a DB enum, so a new type needs an enum migration on a shared governance table, and `submit()` has type-specific binding logic.
2. The guest workflow has four distinct actors per case (recommender, compliance decider, refund approver, recorder). `approval_requests` models exactly one maker and one checker.
3. The unique pending index per (type, maker) would block an operator from recommending refunds for two orders at once.
4. `ApprovalRequestService` writes to `financial_audit_entries` and the outbox. Guest records must stay out of those (guard tests), and guest files must not reference `ApprovalRequest*`.
5. `maker_id`/`checker_id` have FKs to `users` with cascade delete, which is wrong for an audit trail.

Primitives that ARE reused in design: the DB-level maker<>checker CHECK pattern (extended to three SoD constraints), the append-only trigger pattern and hash-chain design of `monitoring_audit_entries`, `ReconciliationCase::openOrCreate` for the existing `refund_required` cases (step 2 links them), and optional `StepUpAuthService` for the approve/record routes (step 2 decision).
`MonitoringAuditWriter` was NOT reused: it is coupled to `MonitoringConfig` ruleset hash and its table has monitoring-specific columns. A small `GuestReviewAuditWriter` with the same chain algorithm was added instead. The FE-M03 writer is not used for guest records (its guest guard is intact).

## 3. Added in this step

Config (`config/fintech.php`, additive, under `fintech.guest.manual_review`): flag unchanged (`enabled`, default false), `sla.initial_review_minutes` 60, `sla.resolution_minutes` 1440, `sod.strict` true, `readiness.min_per_role` (operations_reviewer 2, finance_approver 2, compliance_officer 1). SLA/SoD env names: `GUEST_MANUAL_REVIEW_INITIAL_REVIEW_MINUTES`, `GUEST_MANUAL_REVIEW_RESOLUTION_MINUTES`, `GUEST_MANUAL_REVIEW_SOD_STRICT`.

Seeder matrix (new permissions only; existing grants unchanged):

| Role | Guest-review permissions |
|---|---|
| operations_reviewer (new) | view, review, recommend-guest-refund, escalate, cancel-guest-manual-review-order, resolve |
| compliance_officer (existing) | view-guest-manual-review, decide-guest-compliance-hold (cannot approve or record refunds) |
| finance_approver (new) | view, approve-guest-refund, record-guest-refund (cannot triage or decide compliance holds) |
| auditor | view-guest-manual-review only |
| super_admin | all, via sentinel |
| all other roles | none |

Migrations (PostgreSQL, idempotent, `down()` refuses while data exists):
- `2027_04_01_000001_create_guest_review_case_tables`: `guest_review_cases` (13-state CHECK, order uuid unique, actor id + role per stage, `initial_review_due_at`, `resolution_due_at`, refund recommendation fields with destination HASH + last-4, approval and record fields incl. external tx ref and executed amount; CHECKs: recommender<>approver, approver<>recorder, compliance decider<>refund approver, field completeness for refund and compliance states), `guest_review_transitions` (append-only via triggers), `guest_review_sla_markers` (unique per case + type `initial_review`/`resolution`, so `sla_breach` is emitted once).
- `2027_04_01_000002_create_guest_review_audit_entries_table`: append-only (UPDATE/DELETE/TRUNCATE triggers), per-month stream hash chain, no PII columns.
- `2027_04_01_000003_add_manual_review_resolved_at_to_orders_table`: nullable `orders.manual_review_resolved_at` + partial index.
Models/writer (new files, `app/Domain/GuestReview`): `GuestReviewCase`, `GuestReviewTransition`, `GuestReviewSlaMarker`, `GuestReviewAuditEntry`, `GuestReviewAuditWriter`.

Rollback demonstrated on the dev DB (`migrate:rollback --step=3`, then `migrate`; empty tables). `migrate --pretend` output: `signoff-b-migrate-pretend.txt`.

Notes for step 2: DB SoD constraints are always on; `sod.strict` is for extra app-level checks (e.g. reviewer must not also be the compliance decider or recorder on the same case). Refund is a recorded manual case: no payout, wallet, hold or ledger code is used.

## 4. Test group inventory (PHPUnit 12 ignores docblock `@group`)

All 25 test files that used docblock `@group` were converted to `#[Group('...')]` (class and method level; tests only; commit `dcbfaa9`). Counts from `--group=X --list-tests` after the conversion (`signoff-b-group-counts.txt`):

| Group | Tests | Group | Tests |
|---|---|---|---|
| bulk-approval | 13 (+3 in concurrency dir) | AT-M01-01 | 17 |
| m06 | 87 | AT-M01-02 | 61 |
| webhooks | 30 | AT-M01-03 | 28 |
| audit-m03 | 24 | AT-M01-04 | 12 |
| concurrency | 2 | AT-M01-05 | 15 |
| lock_serialization | 1 | AT-M01-06 | 2 |
| regression | 6 | AT-M01-07 | 22 |
| guest-exchange-regression | 90 | AT-M01-08 | 2 |
| guest-reconciliation | 44 | AT-M01-09 | 3 |
| monitoring | 57 | INV-ASSET-1 / 2 / 3 | 6 / 2 / 6 |
| ledger-concurrency | 0 by default (see below) | | |

`ledger-concurrency` selects 0 under the default suite because `phpunit.xml` excludes `tests/Feature/Ledger/Concurrency` (committed-data tests). That is intentional and phpunit.xml was not edited. By path, `phpunit tests/Feature/Ledger/Concurrency --group=ledger-concurrency` lists 9 tests, and `... BulkWithdrawalApprovalConcurrencyTest.php --group=bulk-approval` lists 3. No other group selects zero.
Executed this run after the conversion: bulk-approval 13 passed (122 assertions); m06 87 tests OK (1 skipped, 6 notices); audit-m03 24 OK; webhooks 30 OK (6 notices); concurrency 2 OK; lock_serialization 1 OK.
Previously-silent groups now run: m06, webhooks, audit-m03, concurrency, lock_serialization, regression, bulk-approval, ledger-concurrency.

## 5. Verification executed in this step

- New: `tests/Feature/GuestReview` (GuestReviewRolesSeederTest, GuestReviewSchemaTest): 13 passed, 71 assertions.
- `PermissionSeederTest`: 9 passed. `guest-exchange-regression` group: 90 tests OK (1 skipped, 48 notices). `guest-reconciliation`: 44 OK. Guard tests (GuestNoRegistrationNoKycTest, GuestWalletHardeningIsolationTest, GuestFilesDoNotReferenceGovernanceTest): 12 OK (1 skipped). Guard tests unchanged.
- Pint run on new files only; `--test` clean afterwards.

## 6. Unresolved / for later steps

- Step 2 must wire `isInReview()` to the resolved marker and implement the transitions, services, controllers and SLA breach emission.
- Whether approve/record routes require step-up auth (`StepUpAuthService`) is not decided here.
- Staffing: readiness minimums are config only; the flag stays off until the owner confirms staffing, procedures and tests.
- Legal and compliance: no legal conclusions are encoded. Compliance decision values (`clear`, `hold`, `report_escalate`) are workflow labels, and external reporting is performed outside this system by qualified staff.
- Reviewer free-text must not contain personal data (only codes are stored by design).
