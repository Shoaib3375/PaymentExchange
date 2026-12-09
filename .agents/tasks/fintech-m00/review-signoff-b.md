# Review: Sign-off B guest manual review operator workflow

Operator case workflow for guest orders held in manual review: roles, separation of duties, SLA reporting, hash-chained audit, refund recording, readiness gate, all behind `GUEST_MANUAL_REVIEW_ENABLED` (default false). Judged from the recorded evidence and targeted code reads; no suites re-run.

**Watch for:** `OrderManualReviewService` (guest-related, flag-gated) was edited, which is the only touch near the guest path (possible, non-blocking). The boot guard only logs when the flag is on with open readiness items (confirmed, by design, listed in the report risks). Flag-off disable hides the pending-verification notice (documented in the activation checklist).

**Verdict**: APPROVED

## High-level view

The flag is false in `config/fintech.php` and appears in no `.env*`, docker or phpunit file. Nothing else sets it.

The workflow moves cases between human-driven states. Separation of duties is checked against per-case actor history in the service, backed by DB CHECK constraints for three pairs. SLA breach only writes one outbox event and a log line. The domain code has no wallet, ledger, hold, payout or HoldService references.

Evidence in the report matches the raw run files: counts for ops group (59/1020), GuestReview dir (72/1091), concurrency (4/45, 13/128), guest regression (96+1 skipped/809), reconciliation (44/180), guest suites (102+5/744), guards (15+1/136), governance (91/481), bulk (13/122), and full suite (1539 passed, 6 skipped, 13594 assertions, 1873 s). The readiness output is NOT READY with exit 1, and NEEDS_OWNER items are left unfilled.

<details>
<summary>Issues (2)</summary>

1. **Guest-adjacent service edit (possible)**: `OrderManualReviewService` changed (`isInReview` resolved marker, case hooks, `ensureRefundReviewCase`, restructured `onGuestCancelled`). With the flag off the early return keeps behavior unchanged and guest guard tests pass; the owner should confirm this file counts as manual-review code, not guest-exchange logic.
2. **Boot guard is log-only (confirmed, accepted)**: owner decision on blocking is already listed in the report; no change required.

</details>

<details>
<summary>Details</summary>

## Checks against the brief

Flag default and activation: `config/fintech.php:349` defaults false; no `.env*`, docker-compose or phpunit.xml reference. Pass.

Separation of duties: service lines 527 to 552 throw stable `GUEST_REVIEW_SOD_*` codes from the case actor history. A refused attempt writes a `sod.violation_attempt` audit row after the rollback, so state does not change. The migration has CHECKs for recommender vs approver, approver vs recorder, compliance decider vs refund approver. The report is clear that the escalator rule and strict cross-group rule are app-level only.

No automatic actions: `GuestReviewSlaService` only creates an outbox event and logs. No cancel, refund or escalate path is called from it.

No money movement: grep of `app/Domain/GuestReview` finds only role and state names (`compliance_hold`) and a note-screening message, with no wallet, ledger, payout or HoldService use. Refund is recorded as external evidence.

Audit: append-only BEFORE UPDATE/DELETE/TRUNCATE triggers on transitions and audit entries, `prev_hash`/`entry_hash` chain, `fintech:guest-review-audit-verify` command present, and readiness reports the chain as PASS with 0 entries.

Refund recording: `bccomp(..., 8)` equality at lines 363 and 373, and the linked reconciliation case is closed through `canTransitionTo(STATUS_RESOLVED)` (line 693). `resolve_release` throws `NO_DEPOSIT_ADDRESS` when no valid address exists (line 456).

Guest output: the changed guest path only adds the `manual_review_resolved_at` condition. The presenter with escalation and compliance fields is admin-only. No guest-facing text change was found.

Commits and protected files: changed files in the range exclude `EnsureUserIsAdmin.php`, `Order.php`, `phpunit.xml`, `docker-compose.yml`. Those remain modified in the working tree (unstaged) as expected. Test changes outside GuestReview are `#[Group]` attribute conversions only; no non-group line changed in the existing guard tests. No provider, quote or limit file changed.

PII: refund destination is stored as HMAC plus last four, notes are pattern-screened, and the audit writes `tx_ref_sha256`. Pattern screening cannot be complete and the report says so.

SLA: 60/1440 labelled PROPOSED in config comments, readiness and the report. Phase 2: no references.

Bulk-approval group housekeeping: both bulk tests now carry `#[Group('bulk-approval')]`.

## Evidence notes

Migration evidence files (status-before, rollback, pretend, apply, status-after, README) exist. The report discloses that the runner was interrupted once and the guest-review dir and full suite were re-run. The guest-regression run file shows 1 skipped, matching the report.

</details>

<details>
<summary>File map</summary>

New `app/Domain/GuestReview/*`, 4 commands, 2 admin controllers, one middleware, 4 migrations, seeder, config, routes, docs and OpenAPI, 72 GuestReview tests, and `#[Group]` conversions across 25 existing test files. Diff: `git diff bccde1a..HEAD`.

</details>
