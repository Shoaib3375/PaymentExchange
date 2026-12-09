# Risk-based transaction monitoring architecture (shadow, detect-only)

Status: DESIGN (Part A). Nothing in this document is implemented yet. Branch `fintechEngineeringIntegration`, base HEAD `e2a5da3340b900f71ab9c5b552d1c2958fe8b78b`.
Evidence for every "current state" claim: `.agents/tasks/fintech-m00/monitoring-inventory.md` (file:line references).
Owner instruction: `COMPLIANCE AND SECURITY` item of the Guest Exchange and Phase 1B decisions. Binding: `GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md`.

**No legal conclusion is made here.** This document does not claim that any part of the platform complies with, or is certified under, any AML, sanctions, KYC, Travel Rule or data-protection law. Every threshold, country list, retention period and policy value below is EMPTY or a marked PLACEHOLDER. Each one is listed in section 16 as "needs legal review". No real sanctions list is used and no regulatory threshold is invented.

Cross-reference: `COMPLIANCE_INTEGRATIONS.md` lists the configurable integration seams (`fintech.compliance.*`) and the fail-closed `ScreeningGate`. That gate is the only piece that can pause a transaction. It reuses this document's sanctions driver binding, and it is off by default with an empty required-products list. Monitoring itself stays detect-only.

## 1. Purpose, scope and non-goals

Purpose: observe guest and registered-user transactions, record risk signals, and give human reviewers a queue with evidence and an audit trail.

Hard design rules:

1. **Shadow / detect-only.** Monitoring never blocks, delays, rejects, holds, cancels or adds a step to any guest or user transaction. It writes its own records only.
2. No new KYC, registration, document, approval or step-up requirement. No governance gate on guest flows. No HoldService, no fund reservation (Phase 2 is not approved).
3. Everything is behind `fintech.monitoring.enabled` (env `FINTECH_MONITORING_ENABLED`), default **false**.
4. No guest file is edited. Hooks are observers or queued jobs in non-guest-named classes (section 4). A signal that needs a guest, provider or middleware edit is stopped and listed in section 15 as REQUIRES EXPLICIT OWNER APPROVAL.
5. No outbound call. The sanctions interface has a null default driver. Monitoring never calls a provider, moves money, freezes an account, cancels an order or changes a balance.
6. Privacy by construction: opaque ids, decimal-string amounts, asset and network codes, provider ids, rule ids, evidence references and address hashes only (section 14).
7. AGIO is non-authoritative and read-only (section 12). The `agio-investigation` repository is not modified.

### What this deliberately does NOT do

- It does not block, delay, hold or reject a transaction, and it adds no guest-visible state, message, field or step.
- It does not introduce universal KYC, mandatory registration or document upload.
- It does not claim AML, sanctions or any other regulatory compliance.
- It does not choose a screening vendor or a sanctions list, and it contains no real list.
- It has no enforcement mode (section 13). Enforcement mode: NOT IMPLEMENTED, needs owner's explicit written approval and legal/compliance sign-off.
- It does not call `GuestLimitService`, `OrderManualReviewService`, `CheckJurisdiction` or any provider adapter, and does not change their behavior. (It reads the data they leave behind.)
- It does not file or decide anything externally. Filing, tipping-off rules and authority contact belong to the designated officer and counsel, outside the system.
- It does not change quotes, pricing, limits, supported pairs, provider integrations or order creation rules.

## 2. Current state summary (from the inventory)

| Area | Today |
|---|---|
| Sanctions | `ScreeningService` is a stub that always returns `clear` and accepts only a `User` (`app/Services/ScreeningService.php:71,100,162-167`). No guest or address screening. |
| AML / velocity / fraud | No code found. Raw IP and country stored on orders (`OrderService.php:112,117`). Rate limits only (`AppServiceProvider.php:162-185`). |
| Provider limits | `no_kyc_limit_usd` enforced per order at guest creation (`GuestLimitService.php:33-47`, `GuestOrderController.php:87-103`). No cumulative view. |
| Jurisdiction | Middleware plus `jurisdiction_rules`; guest country trusted only when `TRUST_COUNTRY_HEADER=true` (default false), unknown country = allow (`CheckJurisdiction.php:67-111`). `liquidity_providers.restricted_countries` is display only (`MarketService.php:775`). Seeded rules are placeholders (`JurisdictionSeeder.php:10-19`). |
| Escalation | `risk_cases` requires a user (`2026_08_31_170000...php:75`). `reconciliation_cases` is order-keyed discrepancy tracking (`ReconciliationCase.php:345`). |
| Audit | FE-M03 `financial_audit_entries`, flag-gated, observers skip guests, readable by the investigation API (`FinancialAuditWriter.php:53`, `AuditEventController.php:30-32`). |

## 3. Architecture

### 3.1 Data flow

```mermaid
flowchart LR
  subgraph SRC["Event sources (existing rows, no guest file edited)"]
    O["orders row created / updated"]
    OE["order_events"]
    BD["blockchain_deposits / blockchain_payouts"]
    UD["unmatched_deposits"]
    WH["webhook_events / provider_responses"]
    RC["reconciliation_cases created"]
  end
  O --> OBS["Observers in App\\Domain\\Monitoring (afterCommit, flag check, try/catch)"]
  OE --> OBS
  BD --> OBS
  UD --> OBS
  WH --> OBS
  RC --> OBS
  OBS -->|"dispatch, never throws"| Q["Queued job: EvaluateMonitoringSubject (queue: monitoring)"]
  Q --> EV["Monitoring evaluator (rules, ruleset version + hash)"]
  EV --> SAN["SanctionsScreeningProvider interface (null driver, no outbound call)"]
  EV --> RE["monitoring_risk_events (append-only)"]
  RE --> CASE["monitoring_cases (human queue, SLA, assignee)"]
  CASE --> HR["Human review: admin API, decision + reason"]
  EV --> AUD["monitoring_audit_entries (hash-chained, append-only)"]
  RE --> AUD
  CASE --> AUD
  HR --> AUD
  HR -.->|"outside the system"| EXT["External filing by designated officer"]
```

Nothing flows back into the order, deposit, payout, wallet, quote or provider path.

### 3.2 Components (proposed namespace `App\Domain\Monitoring`, no guest-named class)

| Component | Role |
|---|---|
| `MonitoringConfig` | Reads `fintech.monitoring.*`; forces `mode=shadow` (any other value is ignored and logged). |
| `SubjectHasher` | HMAC-SHA256 hashing of addresses and IP buckets (section 14). |
| `Observers\*` | Thin: check flag, build a reference (ids only), dispatch the job after commit, swallow all `Throwable`. |
| `EvaluateMonitoringSubject` job | Loads rows by id, builds an `EvaluationContext` (opaque refs, decimal strings), runs the rules. |
| `Rules\*` (one class per rule id) | Pure functions of the context plus read-only queries over existing tables. Return zero or more `RuleHit`. |
| `Contracts\SanctionsScreeningProvider` + `NullSanctionsScreeningProvider` | Provider-agnostic interface, default null driver. |
| `RiskEventRecorder` | Idempotent insert into `monitoring_risk_events` (dedupe key). |
| `CaseEscalator` | Opens or updates `monitoring_cases` per section 9 policy. |
| `MonitoringAuditWriter` | Sole writer of `monitoring_audit_entries` (section 10). |
| Admin controller (later step) | List, show, assign, status, decision. Read-mostly. Existing admin middleware. |

### 3.3 Proposed tables (design only, created in a later step, PostgreSQL)

- `monitoring_risk_events`: `id`, `uuid`, `event_ref` (dedupe key, unique), `rule_id`, `rule_version`, `ruleset_hash`, `severity` (low|medium|high|critical), `subject_type` (order|address_hash|ip_bucket|provider|user), `subject_ref`, `order_uuid` (nullable), `provider_id` (nullable), `asset_code`, `network_code`, `amount_usd` (decimal string, nullable), `evidence` (jsonb, references and counts only), `evaluation_id`, `occurred_at`, `recorded_at`. No FK cascade, no deletes by application code.
- `monitoring_cases`: section 9.
- `monitoring_audit_entries`: section 10.

All money fields are decimal strings (no floats). No column holds a name, email, id number, document, raw IP, raw address or free-text user input.

## 4. Where monitoring hooks in without editing guest files

Existing creation points (inventory section 9): `OrderService::createFromQuote` creates the `orders` row and the `order.created` outbox row in one transaction (`OrderService.php:97-137`); `OrderService::transition` writes `order_events` and `order.status_changed` (`:159-196`); deposits and payouts are written by `RecordBlockchainDeposit`, `ProcessWebhookEvent` and `TatumWebhookController`.

Hook method: Eloquent model observers registered by a new `MonitoringServiceProvider` on `Order`, `OrderEvent`, `BlockchainDeposit`, `BlockchainPayout`, `UnmatchedDeposit`, `ReconciliationCase`. These are shared models, not guest files. Registration does not edit any guest file or any existing provider. (Adding a line to `bootstrap/providers.php` is a shared-file edit, listed for the implementation step.)

Safety rules for every observer:

1. `ShouldHandleEventsAfterCommit`, so a failure in monitoring cannot abort the order transaction. This matters on PostgreSQL, where one failed statement inside a transaction aborts the whole transaction.
2. First line checks `config('fintech.monitoring.enabled')`. Off means return.
3. The only work is `dispatch(new EvaluateMonitoringSubject($ref))->onQueue('monitoring')` inside `try { } catch (\Throwable) { log + counter }`.
4. The job never throws into the order path, has `tries = 3`, and a failed evaluation is itself recorded as a low-severity `MON-900 evaluation_failed` event and an audit entry.
5. The job uses read queries and its own writes only.

Architecture guard compliance: `GuestFilesDoNotReferenceGovernanceTest` scans only the guest files listed at `GuestFilesDoNotReferenceGovernanceTest.php:29-33` and forbids those files from naming governance, hold, ledger or `Kyc*` classes. Guest files will not reference any monitoring class either. Monitoring classes may read `orders`, which is allowed. New guard tests (section 14.4) assert the reverse: no monitoring file references `HoldService`, `WalletHold`, `ApprovalRequest*`, `Kyc*`, a provider adapter, `OrderManualReviewService`, `GuestLimitService`, or an outbound HTTP client.

Signals available from existing rows without any guest edit: order amounts, sell and buy asset and network, destination and refund address, `created_from_ip`, `created_from_country`, provider id, status history, deposit sender (`blockchain_deposits.from_address`, nullable, provider coverage NEEDS_VERIFICATION), payouts, unmatched deposits, reconciliation cases.

Signals NOT available without an edit (stopped, section 15): attempts that never create an order (`GUEST_LIMIT_EXCEEDED`, `GUEST_LIMIT_UNVERIFIABLE`, `JURISDICTION_BLOCKED`, throttled requests); device fingerprint or user agent; quote request volume per IP (the `quotes` table may not store an IP: NEEDS_VERIFICATION).

## 5. Common vocabulary

- Severity: `low | medium | high | critical` (same as reconciliation, `ReconciliationCase.php:67-70`).
- Rule id format: `<AREA>-<NNN>`; each rule has `rule_version` (semver) and the ruleset has a `ruleset_hash` (sha256 over the effective rule config). Both are written to every event and audit entry.
- Rules with a `null` threshold are **inert**: they evaluate nothing and record nothing (not even a clean pass). This is how placeholders stay safe. Structural rules that need no threshold (for example MON-900) run when the flag is on.
- Evidence reference format: `{kind, ref, note_code}`, for example `{kind:"order", ref:"<order uuid>"}`, `{kind:"deposit", ref:"<blockchain_deposits id>"}`, `{kind:"reconciliation_case", ref:"<uuid>"}`, `{kind:"investigation_ref", ref:"<opaque>"}`. No payloads, no addresses in clear.

## 6. The seven areas

### 6.1 (a) Sanctions screening

| Field | Content |
|---|---|
| Current state | Stub only: `ScreeningService` records `internal_stub` / `clear` and takes a `User` (`ScreeningService.php:71-100,162-167`). No address or counterparty screening; no guest screening. Jurisdiction seed lists CU, IR, KP, SY, RU as "example entries" (`JurisdictionSeeder.php:40-55`). No real list in code. |
| Target design | A provider-agnostic interface `SanctionsScreeningProvider::screen(ScreeningSubject): ScreeningOutcome`. `ScreeningSubject` = `{type: address|counterparty_address|country, value (transient, clear), asset_code, network_code}`. `ScreeningOutcome` = `{status: clear|review|match|error|not_screened, list_version?, provider_ref?}`. Default driver `null` returns `not_screened` with no network call. Only the outcome, the subject hash, the driver name and the list version are persisted. No vendor chosen. |
| Data / signals | Destination address, refund address, deposit sender address (`blockchain_deposits.from_address`), declared country (`created_from_country`). Address screening placeholders: `SAN-001` destination, `SAN-002` refund, `SAN-003` deposit counterparty (sender). Country-level placeholder `SAN-004` (country against a policy list that is empty). |
| Hook | Order observer `created`; `BlockchainDeposit` observer `created`. Job calls the interface. No guest file edited. |
| Rule ids | `SAN-001..004` (hit on `review` or `match`), `SAN-900` screening unavailable (`error`, informational). With the null driver every outcome is `not_screened` and no event is recorded; a single startup audit entry states "sanctions driver: null". |
| Severity | `match` = critical, `review` = high, `error` = low (`SAN-900`), `not_screened` = none. |
| Evidence | order uuid, subject hash, driver name, list version, provider_ref. |
| Escalation | critical and high open a case at escalation level L2 (compliance officer queue) per section 9. Nothing is blocked. |
| Audit | Every evaluation that ran a screening writes an audit entry with the driver name and outcome status (not the address). |
| This workflow | Interface, null driver, DTOs, persistence of outcomes, rules wired to the interface, tests with a fake driver inside the test suite only. |
| Future | A real vendor driver, list source management, rescreening on list updates, retry policy. |
| Dependencies | Q27 (vendor and lists), legal counsel (gate G4), data-processing agreement with any vendor. |
| Risks | False sense of coverage: with the null driver there is NO screening. Docs and admin UI must say "not screened". A vendor outage policy is undecided. Vendor sees clear addresses (privacy). |
| Tests | null driver makes no HTTP call (`Http::preventStrayRequests()`); fake driver `match` creates an event and a case but changes no order status; no address in clear in any monitoring table; driver exception is swallowed and recorded as `SAN-900`; orders complete unchanged when the screening throws. |
| **Legal / compliance decision** | Which lists, which vendor, which entities are screened (address, counterparty, country, person), and **fail-open versus fail-closed**. Fail-closed means blocking and is an OWNER decision that this workflow does not implement. Default in this workflow: shadow, equivalent to fail-open, nothing is blocked. |

### 6.2 (b) AML monitoring, where legally required

| Field | Content |
|---|---|
| Current state | None. No velocity, structuring or cumulative logic. The only volume control is a per-order cap (`GuestLimitService.php:33-47`). |
| Target design | Deterministic rules over windows. Subject keys: `destination_address_hash`, `refund_address_hash`, `sender_address_hash`, `ip_bucket_hash`, `provider_id`, and `user_id` (opaque) for registered users. Windows (placeholders): 1 h, 24 h, 7 d, 30 d. Volumes use USD-equivalent decimal strings from `AssetUsdRateResolver`; when no trustworthy rate exists the order is marked `unvalued` and amount-based rules skip it (count-based rules still run). Thresholds are PLACEHOLDERS. |
| Data / signals | Orders (amount, assets, addresses, ip bucket, country, provider, timestamps), deposits and payouts, order status history. |
| Hook | Order observer `created` and status-change; `BlockchainDeposit` and `BlockchainPayout` observers. |
| Rule ids | `AML-001` order count over window per subject (velocity). `AML-002` cumulative USD volume over window per subject. `AML-003` structuring-like: N orders in window each within a PLACEHOLDER percentage below a reference limit. `AML-004` rapid in-out: deposit confirmed and payout verified in under a PLACEHOLDER number of minutes where the same subject repeats it (note: a single instant exchange is the product, so this rule only fires on repetition). `AML-005` address round trip: an order's destination address equals another order's deposit sender address. `AML-006` high-risk network or asset pattern, driven by an EMPTY config list. |
| Severity | Config map per rule, default placeholders: `AML-001/002` medium, `AML-003/005` high, `AML-004/006` medium. All inert while thresholds are null. |
| Evidence | order uuids (capped list), count, window, cumulative decimal string, rate source and timestamp from the resolver. |
| Escalation | Event at medium, case at high or above (policy in section 9). Compliance officer decides; no automatic action. |
| Audit | Evaluation entry with inputs by reference (order uuids, window, rule version) and each hit. |
| This workflow | Rule classes AML-001..006 with null thresholds, window query helpers with indexes, tests with test-only thresholds set via `config([...])`. |
| Future | Typology tuning, peer-group baselines, Travel Rule data capture (Q28), registered-user withdrawal rules (first large withdrawal), score aggregation, cross-case correlation. |
| Dependencies | Q17 (licensing), Q28, compliance officer owning typologies, `AssetUsdRateResolver` rate freshness. |
| Risks | Precision of address-hash linkage is weak (fresh address per order defeats it). IP buckets over-merge users behind NAT or VPN. Threshold guesses would create noise or false assurance, hence placeholders. Query cost on large `orders`; needs indexes on `destination_address`, `created_from_ip` or their hashes (index design in implementation step). |
| Tests | Each rule fires at the test threshold and not below it; null threshold means no event; amount rules skip `unvalued` orders; idempotent re-evaluation creates no duplicate event; guest and registered users both evaluated; no change to orders, wallets or ledger. |
| **Legal / compliance decision** | Whether monitoring is legally required for the operating model and jurisdictions, the typologies and thresholds, look-back windows, and whether registered-user and guest flows are treated differently. "Where legally required" is a counsel determination; this workflow assumes nothing. |

### 6.3 (c) Fraud detection

| Field | Content |
|---|---|
| Current state | None beyond throttles keyed on raw IP. `orders.risk_status` is always `pending` from what was read (`OrderService.php:119`). |
| Target design | Behavioral rules on the same signal set. Chargeback-like patterns are not applicable to crypto and are not implemented. Mismatch detection reuses the existing reconciliation cases instead of duplicating them. |
| Data / signals | `ip_bucket_hash`, `created_from_country`, destination and refund address hashes, order outcomes (failed, cancelled, manual-review flagged), provider, asset and network ids. Device identifiers are NOT captured today (stopped, section 15). |
| Hook | Order observer (created, status change). `ReconciliationCase` observer for mismatch signals. |
| Rule ids | `FRD-001` many orders from one ip bucket in a window. `FRD-002` repeated failed or cancelled orders per ip bucket or destination hash. `FRD-003` one destination address reused across many orders from many ip buckets. `FRD-004` asset or network mismatch: consumes existing `ASSET_MISMATCH` and `payout_network_mismatch` reconciliation cases and records a linked event (no new detection logic). `FRD-005` cancel shortly after address provisioning, repeated (address probing). `FRD-006` guest order with provider verification or manual-review flag repeated for one subject. |
| Severity | Placeholders: `FRD-001/002/005` low to medium, `FRD-003` medium, `FRD-004` high (mirrors reconciliation severity), `FRD-006` medium. |
| Evidence | counts, window, order uuids, reconciliation case uuids. |
| Escalation | Medium events aggregate by subject; a case opens when the count of medium events for a subject passes a PLACEHOLDER, or on high. |
| Audit | As in 6.2. |
| This workflow | FRD rules with null thresholds, `FRD-004` linking, tests. |
| Future | Device and behavior signals (needs owner approval), IP reputation data (third party, privacy review), ML scoring (out of scope). |
| Dependencies | Section 14 hashing; reliable `created_from_ip` (proxy and CDN trust configuration, see 6.6). |
| Risks | False positives hit legitimate privacy-minded guests; because nothing is blocked the cost is reviewer time, not lost customers. IPv6 and NAT make buckets coarse. |
| Tests | As 6.2, plus: a flagged guest order still proceeds through its full status path with no extra state or API field. |
| **Legal / compliance decision** | Acceptable use of IP-derived data, which fraud typologies the compliance function wants, and who reviews. |

### 6.4 (d) Provider-specific limits

| Field | Content |
|---|---|
| Current state | `liquidity_providers.no_kyc_limit_usd` feeds the guest per-order cap (`GuestLimitService.php:40`). Seeded values are examples (`LiquidityProviderSeeder.php:91,141`). `restricted_countries` per provider is display only (`MarketService.php:775`). Provider-required verification after order creation is represented by the existing manual-review flag (flag-off by default) and `provider_hold` status. |
| Target design | Rules FLAG; they do not enforce. When a transaction approaches or exceeds the provider's own no-KYC limit, or the same subject splits volume across orders to one provider, the case carries `recommendation = provider_verification_review`. That value is a label for the human reviewer pointing at the existing explicit manual-review and provider-verification path. Monitoring does not call `OrderManualReviewService`, does not set `manual_review_*`, and does not change the guest UI. |
| Data / signals | Order USD value (via `AssetUsdRateResolver`, not `GuestLimitService`, because that service may call `QuoteEngine`), provider `no_kyc_limit_usd`, provider `restricted_countries` (alpha-3 in seeds, mapped to alpha-2 through a data table, EMPTY placeholder), order history per subject. |
| Hook | Order observer (created); `OrderEvent` observer for `provider_hold` and manual-review events. |
| Rule ids | `PRV-001` single order at or above a PLACEHOLDER percentage of the provider's `no_kyc_limit_usd`. `PRV-002` cumulative USD to one provider for one subject in a window exceeds the provider's `no_kyc_limit_usd` (split orders). `PRV-003` order amount above the provider limit despite the creation guard (configuration drift, data issue or a path that bypassed the guard). `PRV-004` provider hold or verification-required status observed. `PRV-005` order country intersects the provider's `restricted_countries` (needs the alpha-3 mapping; inert until populated). |
| Severity | Placeholders: `PRV-001` low, `PRV-002` high, `PRV-003` high, `PRV-004` medium, `PRV-005` high. |
| Evidence | provider id, `no_kyc_limit_usd` as a decimal string at evaluation time, order USD value and rate source, order uuids. |
| Escalation | `PRV-002/003/005` open a case labelled `provider_verification_review`. Human decides and, if needed, uses existing admin order tools outside monitoring. |
| Audit | The provider limit value used is written into the audit entry, so later changes to the column do not rewrite history. |
| This workflow | PRV rules, recommendation label on events and cases, tests. |
| Future | Provider capability config (per provider verification triggers beyond the single column), provider-emitted `verification_required` (a provider integration change, needs owner approval), per-transaction handling UX. |
| Dependencies | Provider contracts (what each provider actually requires), owner decision on the percentage. |
| Risks | Seeded limits may not match real provider terms (NEEDS_VERIFICATION). The cap in `GuestLimitService` means `PRV-003` should almost never fire, so it doubles as a drift alarm. |
| Tests | `PRV-001` at and below the percentage; `PRV-002` across several orders; `PRV-003` with a directly inserted order; recommendation label present; no call to `OrderManualReviewService` (static test); order status and API payload unchanged. |
| **Legal / compliance decision** | Which provider terms are authoritative, the proximity percentage, and whether provider verification is ever presented to the guest (an owner decision under rule 6 of the product requirement). |

### 6.5 (e) Suspicious transaction escalation

| Field | Content |
|---|---|
| Current state | `risk_cases` (user-bound, `user_id` NOT NULL) with admin list, show, update (`routes/api.php:371-373`). `reconciliation_cases` (order-keyed, discrepancy-oriented, with owner, SLA, evidence, escalated statuses). Neither fits guest risk signals. |
| Target design | Risk events (section 3.3) roll up into `monitoring_cases`. **Case table choice: new `monitoring_cases` table. Justification in section 9.** Escalation levels L0 to L3, SLA fields, assignee, human decision with a mandatory reason. Maker-checker for money-moving status changes is out of scope (monitoring moves no money). |
| Data / signals | Risk events, subject keys, severity, recommendation label. |
| Hook | `RiskEventRecorder` calls `CaseEscalator`. No guest file involved. |
| Rule ids | `ESC-001` case opened by severity. `ESC-002` case opened by repeated medium events for one subject. `ESC-003` SLA breach (scheduled check, flag only, no action on the transaction). |
| Severity | Case severity = highest linked event severity. |
| Evidence | linked event uuids, order uuids, optional `investigation_ref` strings attached by humans. |
| Escalation path | L0 recorded (event only) -> L1 analyst queue (case open) -> L2 compliance officer (critical, high sanctions or round-trip) -> L3 owner and counsel notification (manual, outside the system). Transitions need a reason; same-status requests are idempotent no-ops (same convention as `ReconciliationCase::STATUS_TRANSITIONS`). |
| Audit | Every case action (open, assign, status change, decision, escalation) is an audit entry with actor id, previous and new state, reason. |
| This workflow | Table, escalator, admin read and write endpoints (assign, status, decision), SLA fields populated from PLACEHOLDER hours, tests. |
| Future | Four-eyes closure for sensitive decisions, external filing records, notifications, case merge, legal-hold flag. |
| Dependencies | Staffing and a named compliance officer, SLA policy, G4. |
| Risks | An unstaffed queue gives no assurance. Reviewer access to hashed subjects is of limited value without an approved de-hash procedure (none exists; hashes cannot be reversed, only matched). |
| Tests | Case opens at the configured severity and not below; one open case per dedupe key; transitions follow the map; decision requires a reason; self-edge is a no-op with no audit duplicate; closing a case never touches the order. |
| **Legal / compliance decision** | Escalation levels, who may close what, SLA values, filing duties and timelines, tipping-off constraints (the guest must never be told; no guest-visible field exists). |

### 6.6 (f) Jurisdiction restrictions

| Field | Content |
|---|---|
| Current state | `CheckJurisdiction` + `JurisdictionService` + `jurisdiction_rules` (inventory section 3). Guest country is known only when `exchange.trust_country_header` is true; the default is false, so `created_from_country` is normally null and guests are not country-checked. Unknown country = allow. Registered users: default-deny with no rule. Seeded rules are placeholders. Per-provider `restricted_countries` is display only. |
| Target design | A monitoring policy model that FLAGS, separate from the enforcing table: `fintech.monitoring.jurisdiction.policy[<ISO2>][<product>] = {action: allow|deny|review, source_ref, effective_from}`. **All empty.** "deny" in monitoring means "flag for review", never block. Legal review is required before any entry is populated. The existing `jurisdiction_rules` table and middleware are untouched. |
| Data / signals | `orders.created_from_country`; for registered users `users.country`; provider `restricted_countries` (alpha-3 mapping data, empty); `jurisdiction_rules` read-only to detect enforcement gaps. |
| Hook | Order observer (created). |
| Rule ids | `JUR-001` country matches a `deny` or `review` entry of the monitoring policy. `JUR-002` country unknown on a guest order (data-quality signal; expected to be common while the header is untrusted). `JUR-003` enforcement gap: the order's country is denied by `jurisdiction_rules` but the order exists (possible when the rule was added after, or the path skipped the check). `JUR-004` country and provider `restricted_countries` intersection (same as `PRV-005`; single implementation, see PRV-005). |
| Severity | Placeholders: `JUR-001` high for `deny`, medium for `review`; `JUR-002` low (aggregated, not one event per order: a daily counter event); `JUR-003` high. |
| Evidence | country code (not personal on its own, but combined it is pseudonymous; see section 14), policy entry source_ref, rule row id and `updated_at`. |
| Escalation | `JUR-001/003` open a case at L2. `JUR-002` never opens a case alone. |
| Audit | Policy hash is part of the `ruleset_hash`, so any policy edit is visible in the audit chain. |
| This workflow | Config model with empty defaults, `JUR-001..003`, tests using test-only policy values. No country is ever put in shipped config. |
| Future | Admin editing UI with change history, jurisdiction-by-product policy per asset, geo-IP source integration. |
| Dependencies | Counsel's per-jurisdiction opinion, ops decision on CDN header trust. |
| Risks | **Geo and IP reliability.** Country from a CDN header is forgeable unless the origin is locked to the CDN; VPNs and proxies defeat geolocation; mobile carrier IPs map to the wrong country; IPv6 databases are less accurate. A country signal can support review but is not proof of residence. Turning on `TRUST_COUNTRY_HEADER` makes `CheckJurisdiction` start rejecting guests from denied countries: that is a Guest Exchange behavior change and needs the owner's explicit written approval, so this workflow does not touch it. |
| Tests | Empty policy produces no events; populated test policy produces `JUR-001`; `JUR-003` against a test rule row; guest order from a denied test country is still created and completes (monitoring cannot block); guest middleware behavior unchanged (existing `GuestLiveOrderTest` country cases). |
| **Legal / compliance decision** | Allow, deny or review per country, per product and per asset; how the platform must treat provider restrictions; whether to trust the header and how to secure the origin. |

### 6.7 (g) Audit trails

| Field | Content |
|---|---|
| Current state | FE-M03 `financial_audit_entries` (hash chain per stream, triggers block UPDATE, DELETE, TRUNCATE) written only by `FinancialAuditWriter`, gated by `fintech.audit.enabled`. Observers skip guests; a guard test asserts no row uses a guest order id as entity (`GuestReconciliationGuardsTest.php:97-107`). The investigation API exposes this table with guest exclusion by name and reference (`AuditEventController.php:30-32`). |
| Target design | Append-only, hash-chained `monitoring_audit_entries`. See section 10 for the decision. Covers every evaluation (rule version, ruleset hash, input references, outcome), every risk event, every case action and every human decision. |
| Data / signals | n/a (this is the sink). |
| Hook | `MonitoringAuditWriter`, called by the evaluator, recorder, escalator and admin controller. |
| Rule ids | `AUD-001` chain verification (command `fintech:monitoring-audit-verify`, read-only). |
| Severity | A broken chain is critical operational alert (log and operator alert), not a transaction action. |
| Evidence | entry hash, sequence, stream id. |
| Escalation | Chain break goes to engineering and compliance officer. |
| Audit | Self. |
| This workflow | Table with triggers, writer, verify command, tests. |
| Future | External signed checkpoints (same open item as FE-M03 Q11), WORM export, per-record legal hold. |
| Dependencies | Q10 (retention), Q11 (checkpoints). |
| Risks | A DBA can bypass triggers (same limitation as FE-M03). Volume if every clean evaluation is written (owner can switch off clean-pass entries; default writes them because the owner asked for every evaluation). |
| Tests | Chain continuity under concurrent writes; UPDATE, DELETE and TRUNCATE rejected by triggers; tamper detection by verify command; no raw address, IP, name or email appears in any entry (denylist scan); no `financial_audit_entries` row is written by monitoring; guard tests unchanged. |
| **Legal / compliance decision** | Retention and erasure treatment of pseudonymous records, who may read the trail, whether an auditor export format is required. |

## 7. Rule catalogue (all rules, versions start at `0.1.0-placeholder`)

| Id | Area | Inert until | Default severity (placeholder) |
|---|---|---|---|
| SAN-001..003 | address screening | driver other than null | match critical, review high |
| SAN-004 | country screening | policy non-empty | high |
| SAN-900 | screening error | always on (flag) | low |
| AML-001..006 | AML | thresholds set | medium to high |
| FRD-001..006 | fraud | thresholds set | low to high |
| PRV-001..005 | provider limits | percentage set / provider limit present | low to high |
| JUR-001..003 | jurisdiction | policy non-empty | low to high |
| ESC-001..003 | escalation | always on (flag) | follows linked events |
| AUD-001 | chain verify | command | critical (operational) |
| MON-900 | evaluation failed | always on (flag) | low |

Severity values are PLACEHOLDERS and appear in section 16.

## 8. Severity mapping and use

| Severity | Meaning in monitoring | Default handling |
|---|---|---|
| low | informational signal | event only, aggregated |
| medium | worth review in aggregate | event; case after repeated hits (placeholder) |
| high | review soon | case, level L1, SLA placeholder |
| critical | review immediately | case, level L2, SLA placeholder |

Severity never maps to a transaction action. The amount-based severity uplift used by reconciliation (`SeverityClassifier`, USD thresholds 1000 and 10000) is NOT reused for monitoring thresholds, because those numbers are reconciliation thresholds, not risk or regulatory thresholds. `SeverityClassifier` is untouched.

## 9. Case table choice: `monitoring_cases` (new) versus reuse of `reconciliation_cases`

Inspected: `risk_cases` (user-bound), `reconciliation_cases` (order-keyed, 18+ case types in a CHECK constraint), `ReconciliationCase::openOrCreate` (keyed by `order_id`, `:345`), admin reconciliation dashboard and investigation endpoint (`ReconciliationCaseController`).

| Criterion | Reuse `reconciliation_cases` | New `monitoring_cases` |
|---|---|---|
| Subject model | Order-centric. Monitoring subjects include address hash, ip bucket and provider, with no single order. | Subject type and ref are first-class. |
| Schema change | Rewrite `reconciliation_cases_case_type_check` for every new type (done three times already, PostgreSQL-only, rollback must refuse when rows exist, `2027_02_02_000001...php:22,69`). `order_id` is nullable but `internal_ref` semantics differ. | New table, independent migration and rollback. |
| Semantics | "Our books disagree with the provider or chain." Mixing "suspected risk" in would blur reports, SLA numbers and the dead-man checks. | Clear separation. |
| Exposure | Guest cases are already visible in admin dashboards (counts) and, for non-guest rows, in the investigation API. Risk cases are more sensitive (tipping-off concern). | Not exposed to the investigation API or reconciliation dashboards by default. |
| Access control | Same permission set as reconciliation operators. | Own permission, can be limited to compliance staff. |
| Reuse value | Status vocabulary, SLA fields, evidence JSON, self-edge transitions are good patterns. | Copy the patterns, not the table. |
| Cost | Lower table count. | One more table and controller. |

**Decision (recommended, engineering):** new `monitoring_cases` table, copying the reconciliation status vocabulary and SLA field names, with a partial unique index so only one open case exists per dedupe key. `reconciliation_cases` stays the home for books-versus-provider discrepancies. Where a reconciliation case is itself a risk signal (for example payout to a wrong network), monitoring records a linked event with the case uuid as evidence and does not copy or modify the case. `risk_cases` is left as is for registered-user KYC and screening reviews; unifying the three queues is a future decision.

Case fields: `uuid`, `case_ref`, `dedupe_key`, `status` (open, investigating, awaiting_info, escalated, closed_false_positive, closed_confirmed, closed_no_action), `severity`, `escalation_level` (0..3), `subject_type`, `subject_ref`, `order_uuid` (nullable), `provider_id` (nullable), `rule_ids` (json), `recommendation` (nullable label, for example `provider_verification_review`), `opened_at`, `sla_due_at`, `escalated_at`, `assignee_id`, `decision` (nullable), `decision_reason` (required when decision set), `decided_by`, `decided_at`, `evidence` (json refs).
Open policy: an event at or above `fintech.monitoring.cases.open_at_severity` (PLACEHOLDER default `high`) opens or joins the open case for its dedupe key. Lower severities join an existing open case only. SLA hours: `fintech.monitoring.cases.sla_hours.<severity>` PLACEHOLDER (null = no SLA set; breach rule inert).

Escalation levels: L0 event only; L1 analyst queue; L2 compliance officer; L3 owner and counsel (manual; the system records that it was escalated and by whom). No automatic L3 action exists.

## 10. Audit stream decision

Options:

| Option | Description | Assessment |
|---|---|---|
| A | New stream `monitoring:YYYY-MM` inside `financial_audit_entries`, entity type `monitoring_case`, entity id = case uuid. | Does not need a new table and gets the existing triggers and hash chain. But: the writer returns 0 unless `fintech.audit.enabled` is true (`FinancialAuditWriter.php:53`), so monitoring audit would silently vanish when the financial audit flag is off, which is the default. Entries are readable through the investigation API (`AuditEventController`), so case notes and subject hashes about guests would sit in a table exposed to AGIO unless more exclusion rules are added. The guest guard test concerns guest order ids as entity ids (`GuestReconciliationGuardsTest.php:104`); a stream keyed by case uuid would not trip it, but the exposure issue remains and the guard intent (keep guest-linked records out of FE-M03 and the investigation API) is better served by separation. |
| B | Dedicated `monitoring_audit_entries` with the same hash-chain and BEFORE UPDATE / DELETE / TRUNCATE trigger pattern. | Independent of `fintech.audit.enabled`, not read by any investigation endpoint, access limited to compliance, retention set separately. Cost: one more table, writer and verify command copied from FE-M03. |

**Decision (recommended, engineering): option B.** Columns mirror `financial_audit_entries` (`stream_id`, `sequence`, `prev_hash`, `entry_hash`, `actor_id`, `actor_type`, `action`, `entity_type`, `entity_id`, `before_state`, `after_state`, `reason`, `request_id`, `correlation_id`) plus `ruleset_version` and `ruleset_hash`. It deliberately omits `source_ip`. Stream id `monitoring:YYYY-MM`. Own writer with the same advisory-lock per stream. Gated by `fintech.monitoring.enabled`, not by `fintech.audit.enabled`.

**Guest-guard implication for the owner:** no existing guard is relaxed or edited. `financial_audit_entries` stays free of guest-linked rows, `GuestReconciliationGuardsTest` and `GuestFilesDoNotReferenceGovernanceTest` pass unchanged, and the investigation API continues to exclude guests because it never reads the new table. New tests (section 14.4) assert the same properties for the new table. Choosing option A instead would require the owner to accept guest-linked monitoring entries in a table the investigation API reads, and to accept a new action and entity vocabulary there. That is not recommended and is not planned.

Audit entry actions: `evaluation.completed`, `risk_event.recorded`, `case.opened`, `case.joined`, `case.assigned`, `case.status_changed`, `case.escalated`, `case.decision_recorded`, `screening.outcome_recorded`, `ruleset.activated` (hash change detected), `monitoring.enabled_state_seen` (flag state at start of a run). Entries carry rule id and version, ruleset hash, input references by uuid or opaque id, outcome, actor (opaque id) and reason. No row is ever updated or deleted by application code.

## 11. Dependencies across the design

- Reuse: `AssetUsdRateResolver` (read-only USD valuation; its freshness and peg-band checks apply; NEEDS_VERIFICATION that it makes no outbound call), `OutboxEvent` factory pattern (optional `monitoring.risk_event.recorded` type, section 12), `ReconciliationCase` read access for `FRD-004`, `LiquidityProvider` read access.
- New config: `fintech.monitoring` (enabled false, mode shadow, queue, hash key and key version, rules thresholds all null, sanctions driver `null`, jurisdiction policy empty, cases open severity and SLA placeholders, retention all null, audit clean-pass switch).
- Gates and open questions: Q10 (retention), Q17 (licensing), Q27 (screening vendor and lists), Q28 (Travel Rule), G3 (security and privacy), G4 (counsel).

## 12. AGIO read-only evidence loop

Boundary (from `AGIO_SENTINEL_VERIFICATION.md` and `AGIO_RULE_HANDOFF.md`): AGIO proposes findings for humans. It never decides, files, blocks, freezes, approves or writes to money state. Sentinel is PARTIALLY_IMPLEMENTED as code only, has no publisher from PaymentExchange, an incompatible event format and an unauthenticated admin API, so it is NOT assumed to exist and nothing here depends on it.

```mermaid
flowchart LR
  PE["PaymentExchange (authoritative)"] -->|"existing FE-M11 read-only API, GET only, service:investigation:read"| AG["AGIO investigation (non-authoritative)"]
  PE -->|"existing outbox events over RabbitMQ"| AG
  AG -->|"findings text + investigation_ref (human-readable)"| REV["Human reviewer"]
  REV -->|"attaches investigation_ref string as evidence"| MC["monitoring_cases.evidence"]
  MC --> AUD["monitoring_audit_entries"]
  MC -. "not exposed" .-> AG
```

Rules for the loop:

1. AGIO continues to read only what the existing FE-M11 contracts expose (`docs/fintech/investigation/`, `openapi/investigation-v1.yaml`). Guest records stay excluded (`GuestExclusion`).
2. Monitoring tables are NOT exposed to AGIO in this workflow. Exposing `monitoring_cases` would be a new FE-M11 endpoint family with a v1 schema, a guest-exclusion decision and an owner decision (D-13). Not implemented.
3. A human may paste an AGIO `investigation_ref` (opaque string) into a case as evidence. The reference is stored; no AGIO content is fetched automatically.
4. No write path from AGIO to Laravel is created by this work. The previously proposed narrow finding-ingest endpoint (`FINTECH_ARCHITECTURE.md` section 17.2) is not part of this work.
5. The `agio-investigation` repository is not modified. If AGIO later wants monitoring evidence, it is a separate, contract-first milestone.
6. Optional later: an outbox event `monitoring.risk_event.recorded` for non-guest, non-PII payloads only. Needs a registry entry in `config/outbox_schemas.php` and a decision on guest events (default: none emitted).

## 13. Enforcement mode future option

Enforcement mode: NOT IMPLEMENTED, needs owner's explicit written approval and legal/compliance sign-off.

What a future enforcement mode would have to specify before any code is written (list only, no design commitment):

- Which rules, in which jurisdictions, may act, and which action (reject at creation, require provider verification for that transaction, hold, cancel). Each could block, delay or add a step to a guest exchange, so each needs the owner's explicit written approval per the product requirement.
- Fail-open or fail-closed behavior per rule when a screening provider is unavailable.
- How a guest learns of a verification requirement without tipping off and without fabricated deposit instructions (reuse of the existing pending-verification and order-reference messaging).
- Appeal and false-positive handling, refund handling (provider-led; the platform does not refund automatically today), and staffing and SLA.
- Maker-checker for any money-moving or order-state-changing enforcement action.
- Tests proving the default guest path is unchanged when enforcement is off, and a per-rule kill switch.

`fintech.monitoring.mode` accepts only `shadow`. Any other value is ignored and logged. There is no code path that acts on a risk event.

## 14. Data protection

### 14.1 What records contain

Allowed: order uuid, opaque ids (the investigation `OpaqueId` convention keyed by `fintech.investigation.opaque_id_key`), decimal-string amounts, asset and network codes, provider ids, rule ids and versions, evidence references, severity, timestamps, address hashes, ip-bucket hashes, ISO country code.
Forbidden: names, emails (including `orders.guest_email`), ID numbers, documents, raw IP addresses, raw wallet addresses, `guest_token_hash`, free text from users, request or response bodies, secrets.

### 14.2 Hashing

- Address hash: `HMAC-SHA256(key, lowercase-normalized address || 0x00 || network_code)`. The key is derived with HKDF from the application key and a context label `agio.monitoring.address.v1`, optionally overridden by `FINTECH_MONITORING_HASH_KEY`. Records store `hash_key_version`. Rotating the key breaks cross-period linkage; a rotation plan is a legal and engineering decision. Normalization is per network (EVM addresses lowercased; others case-sensitive); the per-network rule table is part of the implementation step.
- IP bucket: IPv4 truncated to /24, IPv6 to /48, then `HMAC-SHA256(key2, bucket)` with context `agio.monitoring.ipbucket.v1`. The raw IP is never copied into monitoring tables. Only the country code from `orders.created_from_country` is stored.
- **Privacy decision (for legal review):** hashed addresses and bucketed IPs are still pseudonymous personal data in many regimes. Hashing prevents casual disclosure and lookup, not matching by someone who holds the key and a candidate address. Reviewers cannot recover an address from a hash; if the compliance function needs the clear address it uses the order record under existing access controls. Whether pseudonymous storage is acceptable, and for how long, is D-11.
- `orders.created_from_ip` already stores raw IP (existing behavior, `OrderService.php:112`). Monitoring does not change it. Whether that column's retention is acceptable is an existing open privacy item that this document records but does not resolve.

### 14.3 Retention (PROPOSED, needs legal review, no purge job in this workflow)

| Record | Proposed starting point | Note |
|---|---|---|
| `monitoring_audit_entries` | align with FE-M03 default 2555 days (`config/fintech.php:61-70`) | PROPOSED, legal |
| `monitoring_cases` | same as audit | PROPOSED, legal; legal-hold flag future |
| `monitoring_risk_events` | 365 days, longer if linked to a case | PROPOSED, legal |
| hashes and ip buckets | same as the record carrying them | erasure versus retention rule is D-10 |

Config keys exist with `null` values; a null value means "never purge" until legal sets a value, and no purge job ships in this workflow. Erasure requests must not delete audit rows (same rule as FE-M03).

### 14.4 Tests that protect privacy and guests

- Schema test: no column name in the monitoring tables matches a denylist (`email`, `name`, `ip`, `address` without `_hash`, `document`, `token`).
- Content test: after running evaluations on fixtures containing an email, a raw IP and a wallet address, a scan of every monitoring table finds none of them.
- Static test: no monitoring file references `HoldService`, `WalletHold`, `ApprovalRequest*`, `StepUp*`, `Kyc*`, `OrderManualReviewService`, `GuestLimitService`, `ProviderAdapter*`, `Http::` or Guzzle clients.
- Static test: no guest-protected file references any `App\Domain\Monitoring` class.
- Behavior test: with `fintech.monitoring.enabled=true` and aggressive test thresholds, guest order creation, deposit, completion, cancel and manual-review flows return the same status codes, bodies, statuses and events as with it off (compare against `GuestLiveOrderTest` paths).
- Behavior test: a throwing observer or rule does not change the order outcome.
- Existing guard tests run unchanged: `GuestWalletHardeningIsolationTest`, `GuestFilesDoNotReferenceGovernanceTest`, `GuestNoRegistrationNoKycTest`, `GuestGovernanceIsolationTest`, `GuestLedgerBoundaryWithFlagsTest`, `GuestReconciliationGuardsTest`, `Ledger/GuestRegressionTest`, investigation guest exclusion tests.

## 15. Signals that REQUIRE EXPLICIT OWNER APPROVAL (stopped, not implemented)

| Signal | Why it is stopped |
|---|---|
| Rejected or blocked guest attempts (`GUEST_LIMIT_EXCEEDED`, `GUEST_LIMIT_UNVERIFIABLE`, `JURISDICTION_BLOCKED`, throttled requests) | No row exists; recording needs an edit in `GuestOrderController`, `CheckJurisdiction` or throttle middleware (guest or protected files). Near-limit retry patterns would be valuable structuring evidence. |
| Device fingerprint, user agent, session identifiers | Not captured; capturing needs a guest controller or frontend change and adds a privacy surface. |
| Quote-request volume per IP | `quotes` route and `QuoteController` are shared with guests; the table may hold no IP (NEEDS_VERIFICATION). A hook would be a middleware or controller edit. |
| Reading `X-Guest-Token`-authenticated read traffic (polling patterns) | Needs a middleware or controller hook. |
| Enabling `TRUST_COUNTRY_HEADER` so guest country becomes reliable | Changes `CheckJurisdiction` outcomes for guests (starts rejecting denied countries). Guest behavior change. |
| Using `liquidity_providers.restricted_countries` to reject or warn | Currently display only; enforcing it would block guests. |
| Calling `OrderManualReviewService` or setting manual-review flags from a monitoring recommendation | Changes guest order state and UI; protected. |
| Any monitoring-driven guest-visible message or field | Adds a step or information; protected. |

## 16. Decisions register (OWNER and LEGAL)

Recommendation column is engineering's; every item remains the decider's choice. "Blocks" lists what cannot proceed without the decision.

| Id | Decision | Decider | Options | Recommendation | Blocks |
|---|---|---|---|---|---|
| D-01 | Turn shadow monitoring on, where and when | Owner | off / dev only / staging / production | dev and staging first; production after D-10 and D-11 | Any real signal collection |
| D-02 | Sanctions list source and vendor | Legal + owner | none (null driver) / vendor A / in-house list | stay null until counsel answers Q27 | SAN rules producing results |
| D-03 | Fail-open versus fail-closed on screening error | Owner + legal | fail-open (shadow) / fail-closed (enforcement) | shadow only; fail-closed needs D-14 | Any blocking behavior |
| D-04 | Jurisdiction policy values (allow, deny, review per country, product, asset) | Legal | empty / populated | keep empty until legal opinion | JUR-001, PRV-005 |
| D-05 | AML applicability, typologies, windows and thresholds | Compliance officer + counsel | none / values | no values shipped | AML rules |
| D-06 | Fraud thresholds and acceptable IP-derived signals | Compliance officer + privacy | none / values | no values shipped | FRD rules |
| D-07 | Provider-limit proximity percentage and which provider terms are authoritative | Owner + provider contracts | percentage / disabled | disabled until provider terms are confirmed | PRV-001 |
| D-08 | Case table: `monitoring_cases` versus reuse of `reconciliation_cases` | Owner | new table / reuse | new `monitoring_cases` (section 9) | Migration step |
| D-09 | Audit stream: dedicated `monitoring_audit_entries` versus FE-M03 stream | Owner | dedicated / FE-M03 stream | dedicated (section 10); no guard relaxed | Migration step |
| D-10 | Retention and erasure treatment | Legal | periods per record class | per section 14.3 after review | Production enablement, purge job |
| D-11 | Pseudonymous storage of address hashes and ip buckets | Legal + privacy | accept / drop ip bucket / drop address hash | accept hashes with documented key handling, subject to review | Production enablement of AML and FRD rules |
| D-12 | Trusting the CDN country header for guests | Owner (guest behavior) | keep false / enable with origin lock | keep false; owner decides separately; not part of monitoring | Reliable JUR signals |
| D-13 | Expose monitoring cases to AGIO (new FE-M11 endpoint family) | Owner | not exposed / non-guest only / all | not exposed | AGIO monitoring evidence |
| D-14 | Enforcement mode | Owner + legal | never / specific rules later | not implemented | Any blocking or step-up |
| D-15 | Signals in section 15 | Owner | approve each individually / decline | decline until D-04..D-07 are decided | Rejected-attempt and device signals |
| D-16 | Staffing, operating hours, SLA values, L2 and L3 contacts | Owner + compliance officer | values | unset (SLA null) | ESC-003, queue usefulness |
| D-17 | Travel Rule applicability (Q28) | Legal | applies / not | out of scope here | Any originator and beneficiary data capture |
| D-18 | Unify risk queues (`risk_cases`, `reconciliation_cases`, `monitoring_cases`) | Owner | keep separate / unify later | keep separate now | none |
| D-19 | Write audit entries for clean evaluations | Owner | every evaluation / hits only | every evaluation (owner wording), with a config switch | Audit volume planning |

### Consolidated "needs legal review" list

All values below are EMPTY or PLACEHOLDER and need legal or compliance review before use: sanctions list source and vendor; every screening policy value; fail-open versus fail-closed; every country entry in `fintech.monitoring.jurisdiction.policy`; alpha-3 to alpha-2 country mapping for provider restrictions; AML windows, counts, USD thresholds and structuring percentages; fraud counts and windows; provider-limit proximity percentage; rule default severities; case-opening severity; SLA hours; escalation levels and who holds them; retention periods for events, cases, audit and hashes; pseudonymous hash and ip-bucket storage; hash key rotation; the high-risk network and asset list; the statement shown to reviewers about "not screened" while the null driver is active.

## 17. Implemented in this workflow versus future

Part A (this step): inventory and this document only. No code, no migrations, no config.
Planned later in this workflow (each behind the flag, each with tests, none touching guest files): config block, three migrations with tested rollback, `SubjectHasher`, interface and null driver, observers and job, rules with null thresholds, recorder, escalator, audit writer and verify command, admin read and write endpoints, guard tests (section 14.4), documentation updates.
Future (separately approved): real screening vendor, populated policies and thresholds, AGIO exposure, enforcement mode, rejected-attempt and device signals, Travel Rule data, notifications, external filing records, retention jobs.

## 18. Risks (overall)

1. A shadow system gives no protection. Until thresholds are set, the driver is non-null and staff review the queue, the platform has the same exposure as today. Reports must say so.
2. Monitoring reads the `orders` table on every order event. The job is queued and indexed, but load needs measuring before production (NEEDS_VERIFICATION, no baseline).
3. Hash key loss or rotation breaks linkage; key custody must be defined.
4. Pseudonymous data may still be personal data (D-11).
5. A flagged-but-not-acted-on high-severity event creates a documented knowledge gap. Whether that is acceptable without enforcement is a legal question (D-14).
6. The guest cap currently fails closed on valuation errors, so `PRV-003` is mostly a drift alarm and `unvalued` orders may be common for non-pegged assets.
7. Observers on shared models are a regression surface. Mitigated by afterCommit, flag check, try/catch and behavior-equivalence tests, but they must run in the full suite before enabling anywhere.

## 19. Test plan summary (written in later steps)

Unit: hasher (normalization, determinism, key version), each rule at and around its test threshold, null-threshold inertness, null sanctions driver (no HTTP), severity and escalation policy, case dedupe, transition map, audit chain.
Feature: observers dispatch after commit and swallow failures; end-to-end guest and registered order fixtures produce events and cases; admin endpoints require admin access; decision requires a reason.
Architecture and guard tests: section 14.4.
Regression: existing guest guard suites unchanged and green; flag-on versus flag-off equivalence for guest creation, deposit, cancel and manual-review.
