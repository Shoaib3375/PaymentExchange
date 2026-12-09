# Configurable compliance integrations and the fail-closed screening gate

Status: ENGINEERING SCAFFOLD. Owner decision item 6 (readiness sign-off): "Do not invent legal policies or claim compliance. Prepare configurable integrations ... Where legally required screening is unavailable, pause the affected transaction. Do not fail open."

**No legal conclusion is made here.** This document does not say that the platform complies with any sanctions, AML, fraud, data-protection or other law, and it does not say which law applies to which product. No vendor is chosen, no sanctions list ships, and no threshold, jurisdiction rule or retention period is set. Every such value is `null`, empty or disabled and is listed in section 9 as needing **qualified compliance/legal approval**.

Config: `config/fintech.php` → `fintech.compliance.*`. Status command: `php artisan fintech:compliance-integrations-status`.

## 1. What already existed (not duplicated)

| Area | Existing piece | Where |
|---|---|---|
| Sanctions seam | `SanctionsScreeningInterface`, `NullSanctionsScreening` (status `not_screened`), `ScreeningResult`, `ScreeningSubject` | `app/Domain/Monitoring/Screening/` |
| Sanctions driver key | `fintech.monitoring.sanctions.provider` = `'null'`; any other value logs a warning and still binds the null driver | `app/Providers/MonitoringServiceProvider.php` |
| AML / risk rules | MON-PLIM-001, MON-VEL-001, MON-ADDR-001, MON-CANCEL-001, MON-STALL-001, MON-JUR-001, MON-SCR-001 (shadow, detect-only; thresholds `null`) | `fintech.monitoring.rules`, `app/Domain/Monitoring/Rules/` |
| Jurisdiction policy reader | `JurisdictionPolicy` reading `fintech.monitoring.jurisdiction.policy` (EMPTY) | `app/Domain/Monitoring/JurisdictionPolicy.php` |
| Monitoring cases | `monitoring_cases` table, `MonitoringCaseService` | `app/Domain/Monitoring/` |
| Guest manual review | `OrderManualReviewService` (pending-verification state), `GuestManualReviewWorkflowService` (operator cases, compliance escalation, resolve) | `app/Services/`, `app/Domain/GuestReview/` |
| Registered-user screening | `ScreeningService` with an internal stub that **always returns `clear`** (`stubScreeningResult`, `app/Services/ScreeningService.php:159-165`). Used by `ProcessKycDocument` and the admin `screen-user/{user}` route. | `app/Services/ScreeningService.php` |

The registered-user stub is a known gap: a `clear` from it is not a screening result. It is not changed here (no instruction to change registered-user behaviour). It is listed in section 9.

## 2. Registry surface

`ComplianceIntegrationRegistry` (read-only) reports each integration below. The command prints them and exits 1 while any integration marked in `fintech.compliance.readiness_required` is on the null driver. The exit code is informational. Nothing reads it, and nothing is enforced by it.

| Integration | Config | Driver / source | Default |
|---|---|---|---|
| Sanctions screening | `compliance.sanctions` (`list_source`, `required_products`) | existing `SanctionsScreeningInterface` binding (`monitoring.sanctions.provider`) | null driver, `list_source = null`, `required_products = []` |
| AML monitoring | `compliance.aml.rules_source` → `monitoring.rules` | existing MON-* rules | thresholds `null` (rules inert) |
| Fraud detection | `compliance.fraud` (`provider`, `rule_toggles`) | new `FraudSignalProviderInterface` + `NullFraudSignalProvider` | `'null'`, toggles empty |
| Jurisdiction restrictions | `compliance.jurisdiction` (`policy_source`, `per_product_policy`) | existing `JurisdictionPolicy` | policy EMPTY, per-product EMPTY |
| Geolocation source | `compliance.jurisdiction.geo_provider` | new `GeoLocationProviderInterface` + `NullGeoLocationProvider` | `'null'` |
| Suspicious-activity escalation | `compliance.escalation` | guest manual-review compliance escalation and `monitoring_cases` | routes only; external reporting = `HUMAN_PROCEDURE_DEFINED_BY_COUNSEL` |
| IP / geolocation privacy | `compliance.privacy` | config | `store_raw_ip=false`, `ip_hash_key=null` (APP_KEY derivation), `geo_precision='country'`, `ip_retention_days=null` |
| Retention and legal hold | `compliance.retention` | config | every period `null`; `legal_hold.enabled=false`, `refs=[]` |

New drivers bind in `ComplianceServiceProvider`. Only null drivers exist. An unsupported configured value logs `compliance.driver_unsupported_using_null` and still binds the null driver, so a typo can never look like "screened". No null driver makes an outbound call.

## 3. IP / geolocation privacy (owner decision to confirm)

Engineering default, chosen to collect the least data. It is not a legal position:

- Raw IP addresses are not stored by any compliance integration (`store_raw_ip=false`).
- Where an IP must be referenced, use the keyed hash scheme already used by monitoring (`SubjectHasher`, HKDF from `APP_KEY` or a dedicated key). Hashes are pseudonymous, not anonymous.
- Geolocation precision is country-level only.
- Retention is `null` (not decided). No purge job ships.

The owner and counsel decide whether this is acceptable, whether a raw IP must be kept for any legal reason, and for how long.

## 4. Fail-closed screening gate

`App\Domain\Compliance\ScreeningGate::evaluate(ScreeningSubject, string $product): ScreeningDecision`

| Condition | Decision |
|---|---|
| `fintech.compliance.fail_closed.enabled = false` (default) | `PROCEED`, driver not called |
| product not in `fintech.compliance.sanctions.required_products` (empty by default) | `PROCEED`, driver not called |
| required, driver answered `clear` and driver is not the null driver | `PROCEED` |
| required, null driver or `not_screened` | `PAUSE_SCREENING_UNAVAILABLE` |
| required, driver threw any exception | `PAUSE_SCREENING_UNAVAILABLE` |
| required, answer slower than `fail_closed.timeout_seconds` (null = not checked) | `PAUSE_SCREENING_UNAVAILABLE` |
| required, `error`, empty or any unknown status | `PAUSE_SCREENING_UNAVAILABLE` |
| required, `hit` | `PAUSE_SCREENING_HIT` |

No path leads from "could not screen" to `PROCEED`. Logs carry the order uuid, product, driver and an exception class name only. Exception messages are not logged because a vendor client may put request data in them.

Which products need screening is a legal question. Engineering ships `required_products` empty, so the defaults change nothing.

## 5. Guest orders: wiring (WIRED, single additive call)

The gate is wired in exactly one place: `app/Jobs/ProvisionDepositAddress.php`, before a provider is selected. That job is the existing hook that already calls `OrderManualReviewService`. The addition is one `if (OrderScreeningPause::holds($order)) return;`. No guest controller, quote, pricing, limit, pair, provider adapter or order-creation rule was edited.

`OrderScreeningPause::holds()` returns `false` immediately (only config is read; no database, no driver call) unless the gate is enabled, `guest_order` is in the required list and the order is a guest order (`user_id` null).

When the gate pauses a guest order:

- The order stays `awaiting_deposit`. No provider execution is created, no deposit address is provisioned, and no deposit instructions are shown.
- The order is flagged through the existing `OrderManualReviewService::flag()` with a new internal reason code, `SCREENING_UNAVAILABLE` or `SCREENING_HIT`. These codes were added beside the existing ones; `REASONS` (the three existing codes) is unchanged.
- The guest sees the existing neutral pending-verification output: `manual_review_reason = PROVIDER_VERIFICATION_REQUIRED`, `manual_review_message_key = guest_order.manual_review.provider_verification_required`, with the same keys as today. The order event reason that a guest can read is also the neutral code. Only admins and the internal operator case (`guest_review_cases.reason_code`, audit entries) see the real code. Nothing tips off the guest.
- The existing operator case opens (pending_review). Compliance escalation uses the existing `escalate` and `compliance_decision` actions.
- There is no automatic cancel, refund or payout, and no reconciliation case is opened.
- It is idempotent. A paused order is not re-screened on retry, and no duplicate event or case is written.
- If `fintech.guest.manual_review.enabled` is false while the gate is active, the order is still held (fail closed), but it is not visibly flagged. An error is logged and the status command warns. Do not enable the gate without manual review.

### Reversal by a human

A pause is released only through the existing operator `resolve` action (`resolved_release`). It sets `orders.manual_review_resolved_at`, and `OrderScreeningPause::holds()` then returns false. Re-provisioning the address after a release is an operator step, as for any other manual-review order (see the SOP addendum). Nothing here releases a pause automatically.

## 6. Registered-user withdrawals and other money-moving flows (DESIGN ONLY, not wired)

Nothing is wired for registered users. The table lists proposed wiring points. Each one REQUIRES EXPLICIT OWNER APPROVAL and qualified legal input on whether screening is required for that product.

| Product key (proposed) | Proposed point | PAUSE semantics |
|---|---|---|
| `withdrawal` | before the withdrawal is approved / sent for execution (withdrawal approval service) | withdrawal stays `pending`; no debit, no hold change, no provider call; routed to a compliance case |
| `user_order` | the same `ProvisionDepositAddress` hook, registered-user branch | order stays `awaiting_deposit`; no deposit address |
| `deposit_credit` | before crediting a confirmed deposit | deposit recorded, credit deferred; compliance case |

PHASE 2 (holds, reservation, settlement, release) is NOT APPROVED, and none of these points touches it.

## 7. Suspicious-activity escalation

- Guest orders: the manual-review compliance escalation (`escalate`, `compliance_decision`) in `GuestManualReviewWorkflowService`.
- Monitoring: `monitoring_cases` (shadow).
- External reporting to any authority is a human procedure defined by counsel. No code files, drafts or sends any report.

## 8. Tests

Groups `compliance-integrations` (`tests/Feature/Compliance/ComplianceIntegrationsStatusTest.php`) and `screening-gate` (`ScreeningGateTest.php`, `ScreeningGateGuestPauseTest.php`).

## 9. Pending qualified compliance/legal approval

- Provider selection: sanctions screening, fraud signals, geolocation.
- Applicable sanctions lists (`sanctions.list_source`).
- Which products legally require screening (`sanctions.required_products`) and whether to enable `fail_closed`.
- Thresholds: MON-* rule thresholds, fraud thresholds, screening match thresholds, `fail_closed.timeout_seconds`.
- Jurisdiction rules (`monitoring.jurisdiction.policy`, `compliance.jurisdiction.per_product_policy`).
- Retention periods (`compliance.retention.days`, `privacy.ip_retention_days`) and legal-hold procedure.
- IP / geolocation privacy defaults (section 3).
- External suspicious-activity reporting procedure.
- The registered-user `ScreeningService` stub that returns `clear` (section 1).
- Registered-user wiring points (section 6).
