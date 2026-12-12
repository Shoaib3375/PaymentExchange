# Phase 2 independent security review request

**Gate status: NOT PASSED.** This document asks for an independent security review. It was written by the implementing side, so it is not a review and it is not a sign-off. Engineering cannot provide the independent sign-off the owner requires (owner fix 2: "Obtain independent security sign-off"). Production activation of reservations and of `FINTECH_GOVERNANCE_ENFORCE` stays NOT approved until the reviewer signs below and the owner separately approves in writing.

## 1. Scope

| Item | Value |
|---|---|
| Repository / branch | PaymentExchange, `fintechEngineeringIntegration` (local; nothing pushed by this work) |
| Whole of Phase 2 | `d70e4e77e48be4b79dfb36530249f8d8ef922c9f..HEAD` |
| Phase 2B-3 (this request's focus) | `8ada5532a9ce43baf7f4d448b9d043bb0d8c13ec..HEAD` (`.agents/tasks/fintech-m00/phase2b3-base-sha.txt`) |
| Flags at review time | every reservation flag OFF, `fintech.governance.enforce=false`, `fintech.ledger.authoritative=false`, `fintech.audit.enabled=false` in every `.env` and config default. Tests set flags only through `config()`. |
| Out of scope | Guest Exchange (guest/orders, legacy guest exchange, provider integrations, quotes, pricing), deposits, the order state machine, frontend, infrastructure, secrets handling, database role privileges. None of these were changed. |

Threat model: reuse `docs/fintech/PHASE2-SECURITY-REVIEW.md` sections 1 to 10 (trust boundaries, authorization, replay and idempotency, races and crashes, privilege escalation, data exposure, integrity, DoS, fail-safe behavior, residual risks). Phase 2B-3 adds two concerns: (a) audit as a money control (an unaudited financial operation must not happen while audit is on), and (b) governance controls that only apply under `fintech.governance.enforce=true`.

## 2. Phase 2B-3 production files to review

| File | Purpose |
|---|---|
| `app/Domain/Audit/FinancialAuditWriter.php` | fail-closed: wraps any write failure into `AuditUnavailableException`; non-pgsql refuses while audit is on |
| `app/Domain/Audit/AuditContext.php` | correlation id / request id for audit rows (64-char column limit) |
| `app/Exceptions/Fintech/AuditUnavailableException.php`, `AuditRequiredException.php` | stable codes `AUDIT_UNAVAILABLE`, `AUDIT_REQUIRED` (HTTP 503, `bootstrap/app.php`) |
| `app/Support/Fintech/AuditActivationGate.php` | AUDIT_REQUIRED gate (`fintech.audit.required_for_activation`, default true) |
| `app/Services/WalletLedgerService.php` | `wallet.credited` / `wallet.debited` per balance movement; freeze/unfreeze locked and audited |
| `app/Http/Controllers/Api/Admin/WalletController.php` | adjust in one transaction with `wallet.adjusted`; self-adjust refused under enforce |
| `app/Domain/Audit/Observers/WithdrawRequestAuditObserver.php` | `withdrawal.submitted` |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | bulk stops on AUDIT_UNAVAILABLE/AUDIT_REQUIRED; self-reject that moves money refused under enforce; bulk permission + cap under enforce; shared large-withdrawal rules |
| `app/Services/ApprovalRequestService.php` | every decision in one transaction with a row lock; emergency override needs PENDING under enforce |
| `app/Http/Controllers/Admin/ApprovalRequestController.php` | emergency override 422 under enforce |
| `app/Services/Fintech/HoldService.php`, `WithdrawalHoldCoordinator.php`, `ManualHoldReleaseService.php`, `RepairWithdrawalHold.php` | gate calls; self-release / self-repair refused under enforce; repair branch A runs `bindWallet` and the large-withdrawal gate under enforce |
| `app/Support/Fintech/LargeWithdrawalApproval.php` | one implementation of the LARGE_WITHDRAWAL binding rules (moved from the controller) |
| `app/Http/Middleware/RequirePermissionWhenGoverned.php` (alias `governed.can`) and `routes/api.php` | per-action permission on 7 admin money routes, a pass-through while enforce is false |
| `app/Domain/Audit/Listeners/RoleChangeAuditListener.php`, `app/Providers/AuditServiceProvider.php` | `permission.granted` / `permission.revoked` |
| `app/Http/Controllers/Api/Admin/RoleController.php`, `app/Http/Controllers/Admin/UserGovernanceController.php` | role/permission change and its audit in one transaction |
| `app/Http/Controllers/Admin/ReconciliationController.php` | case status change locked and audited |
| `app/Console/Commands/Fintech/ExpireHoldsCommand.php` | stops and exits 1 on an audit failure |
| `app/Console/Commands/Fintech/WithdrawalHoldsRollbackCheckCommand.php`, `MigrationRollbackPreflightCommand.php`, `WalletIntegrityCheckCommand.php`, `WithdrawalHoldsStatusCommand.php` | AUDIT_REQUIRED gate line |
| `config/fintech.php` | `audit.required_for_activation` (true), `governance.bulk_max_items` (100) |

Test-side change to review deliberately: `tests/TestCase.php` and three `tests/Support/*_worker.php` set `fintech.audit.required_for_activation=false` so older suites keep their characterization (design note D-A6). Every Phase 2B-3 test that exercises the gate sets it back to true.

## 3. What the reviewer must verify (checklist per control)

Mark each line PASS / FAIL / NOT VERIFIED with a note.

### 3.1 Fail-closed audit (O6)

- [ ] With `fintech.audit.enabled=true`, every row of the coverage matrix (`FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md` section 11) writes its audit row inside the same transaction as the financial effect.
- [ ] No `try/catch` on a money path converts an audit failure into success (search for `catch (\Throwable` and `catch (Exception` on money paths; the bulk loop and `fintech:expire-holds` now stop).
- [ ] An injected database failure on `financial_audit_entries` leaves `wallets.balance`, `wallet_transactions`, `balance_holds`, ledger rows, `outbox_events`, `approval_requests`, role tables and reconciliation cases unchanged (tests `AuditCoverageTest::test_*_fails_closed*`).
- [ ] HTTP callers get 503 `AUDIT_UNAVAILABLE`; no 422 handler swallows it (it is a `RuntimeException`, not a `DomainException` or `InvalidArgumentException`).
- [ ] Audit payloads hold ids, states and decimal-string amounts only; no name, email, address or free-text note (the adjust note is not copied).
- [ ] Non-financial swallowed writes listed in the matrix are really non-financial.

### 3.2 AUDIT_REQUIRED gate

- [ ] With any of `fintech.wallet.withdrawal_holds.enabled`, `fintech.wallet.holds_enabled`, `fintech.governance.enforce` on and audit off, hold and governance paths refuse with 503 `AUDIT_REQUIRED` before any write.
- [ ] With all three off (today) the gate changes nothing.
- [ ] The readiness commands report the gate as FAILED (exit 1) / PASSED / NOT_APPLICABLE / DISABLED as documented.
- [ ] The test-default `required_for_activation=false` in `tests/TestCase.php` is acceptable (or require a change).

### 3.3 Governance (only under `fintech.governance.enforce=true`)

- [ ] Enforce false: `governed.can` is a pure pass-through; the characterization tests (`GovernanceGapsTest::test_enforce_off_*`) show identical behavior, including an `is_admin` user with zero permissions.
- [ ] Enforce true: approve / mark-processing / complete need `approve-withdrawal`; reject needs `reject-withdrawal`; adjust needs `adjust-wallet-balance`; freeze / unfreeze need `freeze-wallet`; bulk needs the permission of its `action`. 403 `PERMISSION_REQUIRED`.
- [ ] Reusing `approve-withdrawal` for mark-processing and complete is acceptable (owner decision D-B2; no new permission, no seeder grant change).
- [ ] Ownership: `WithdrawalApprovalPolicy::bindWallet` on single approve, bulk approve (shared core) and repair branch A.
- [ ] Self-action: approve, reject that moves money (refund, or release of a pending hold), manual release (maker and checker), repair (maker and checker), adjust. A legacy pending self-reject (no money moves) is allowed: check this choice (D-B5).
- [ ] Pending-status re-check under the row lock for approve, reject, mark-processing, complete, bulk, manual release and repair (stale-instance tests).
- [ ] Large withdrawal gate (bccomp, scale 8) on single, bulk and repair branch A. Known limitation: the threshold is "USD" but is compared to the amount in the withdrawal's own currency.
- [ ] Bulk cap `fintech.governance.bulk_max_items` (100), 422 `BULK_LIMIT_EXCEEDED` before any item; dedupe and per-item independence unchanged.
- [ ] Enforcement never reads or sets the reservation flags.

### 3.4 Not changed (confirm)

- [ ] No file under guest/orders, legacy guest exchange, provider integrations, quotes, pricing, deposits or the order state machine changed in the diff (`git diff --name-only 8ada5532..HEAD`).
- [ ] No `.env*`, `docker-compose*.yml`, `phpunit.xml` or `Dockerfile` change is committed; no flag is enabled by any default.

## 4. Evidence locations

| Evidence | Location |
|---|---|
| Audit coverage matrix (before) | `.agents/tasks/fintech-m00/phase2b3-audit-coverage-matrix.md` |
| Coverage matrix (after), fail-closed rule, gate | `docs/fintech/FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md` section 11 |
| Route gating inventory (before) | `.agents/tasks/fintech-m00/phase2b3-route-gating-inventory.md` |
| Route list after the change | `.agents/tasks/fintech-m00/phase2b3-runs/step2-route-list-admin-money.txt` |
| Test runs (each file starts with `php -v` and the container image id) | `.agents/tasks/fintech-m00/phase2b3-runs/step2-*.txt` |
| Tests | `tests/Feature/Phase2b3/AuditCoverageTest.php`, `AuditRequiredGateTest.php` (group `phase2b3-audit`), `GovernanceGapsTest.php` (group `phase2b3-governance`) |
| Earlier internal review | `docs/fintech/PHASE2-SECURITY-REVIEW.md` |

Image note: the local container was built from a working-tree `Dockerfile` with an uncommitted owner change (sockets extension, `next build --no-lint`). Evidence from this image is development evidence; release-candidate evidence must be regenerated from one committed image on staging/CI.

## 5. Questions for the reviewer

1. Is stopping a bulk batch at the first `AUDIT_UNAVAILABLE` (rather than continuing per item) the right behavior?
2. Should a self-reject of a legacy pending withdrawal (no money moves) also be refused?
3. Should `emergency-override` on a non-PENDING request be refused also while enforce is false? (Today it is refused only under enforce, to keep current behavior.)
4. `withdrawal.processing` audit rows store `transaction_hash` in `related_transaction_id varchar(64)`. A longer hash (for example a 66-character `0x`-prefixed hash) makes the audit insert fail, so with audit on, mark-processing returns 503 and nothing changes. This is pre-existing and was not altered (truncation would lose data). Recommend a column change or a hashed reference.

## 6. Sign-off

| Field | Value |
|---|---|
| Reviewer name and organisation | |
| Independence statement (not part of the implementing team) | |
| Commit reviewed (sha) | |
| Checklist result (section 3) | |
| Findings and required changes | |
| Decision (APPROVED / APPROVED WITH CONDITIONS / REJECTED) | |
| Signature and date | |

Until this block is completed by an independent reviewer the gate is **NOT PASSED**.
