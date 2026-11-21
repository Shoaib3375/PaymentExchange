# FE-M00 revision 2: change plan for the four documents (owner review 2026-11-16)

Companion file: `rev2-evidence.md` (verified code facts, section references E1 to E13). The four document editors work in parallel from these two files. Where this plan and an editor's judgement conflict, this plan wins on IDs, names, counts and decisions; `rev2-evidence.md` wins on facts. If a fact in `rev2-evidence.md` looks wrong when you re-read the cited file, fix the document, mark it NEEDS_VERIFICATION and tell the coordinator.

STRICT RULES for every editor (copied from the task):
1. Edit ONLY the markdown file you own under `e:\laravel\payments\PaymentExchange\docs\fintech\`. No application code, migration, config, test, infrastructure or data. No `git commit`. Do not start FE-M01 or any implementation milestone.
2. Never invent implementation evidence. Cite a file path for every verified fact. Mark anything not read in source as NEEDS_VERIFICATION. Never print secret values.
3. PROTECTED MODULE: GUEST EXCHANGE (section 1.4). Do not propose changes to it. Any change touching it is flagged `REQUIRES EXPLICIT OWNER AUTHORIZATION` and none is proposed by default.
4. Mermaid must be valid (see section 12 checklist).
5. Keep every existing label stable: FE-M00.1, H1 to H6, M09a, M09b, Q15, FE-M01 to FE-M11, finding IDs C-1..L-6, gap row IDs, S-1..S-5, G1..G3, R1..R12, Appendix A/B. New items only use the IDs in section 2.

---

## 0. Agreed counts (every document must show exactly these)

| Item | Count | Detail |
|---|---|---|
| Audit findings (section 9 of the Audit) | **57** | CRITICAL 7 (C-1..C-7, unchanged), HIGH 19 (H-1..H-19), MEDIUM 25 (M-1..M-25), LOW 6 (L-1..L-6). 8 are new in revision 2: H-17, H-18, H-19, M-21, M-22, M-23, M-24, M-25 (before: 49) |
| Gap inventory rows (Gap Analysis section 1) | **158** | before: 124. 34 new rows (section 4). One status change: 9.15 NEEDS_VERIFICATION -> PARTIALLY_IMPLEMENTED |
| Status counts (158) | IMPLEMENTED **6**, PARTIALLY_IMPLEMENTED **57**, MISSING **70**, NEEDS_REFACTORING **15**, NEEDS_VERIFICATION **9**, NOT_APPLICABLE **1** | 6+57+70+15+9+1 = 158. Before: 6/43/54/14/6/1 = 124 |
| Gap rows per section | M01 13, M02 7, M03 3, M04 5, M05 11, M06 17, M07 8, M08 4, M09 15, M10 5, M11 24, M12 6, M13 7, M14 8, Testing 12, Observability 5, NFR (section N) 8 | sum 158 |
| FE-M00.1 hotfix items | **9** | H1..H9 (H1-H6 unchanged; H7 request-row concurrency, H8 activity-log PII, H9 outbox relay are new) |
| Implementation milestones | **14** numbered | FE-M01..FE-M14 (M12 Treasury and custody, M13 BDT/MFS settlement, M14 Fraud, AML and compliance are new). M09 keeps its split into M09a and M09b (sub-milestones, not extra numbers). Plus FE-M00 (this document set), FE-M00.1 (hotfixes) and the cross-cutting track FE-QA (which now owns the NFR targets) |
| Human review gates | **4** | G1 financial policy, G2 independent ledger and custody review, G3 security and privacy review, G4 legal and regulatory counsel (new). Today's G3 text "Security, compliance and legal review" is split: G3 = security and privacy; G4 = legal/regulatory/compliance programme |
| Invariants | **12** | INV-GATE-1, INV-PROV-1, INV-AGIO-1, INV-GUEST-1, INV-REC-1, INV-HOLD-1, INV-HOLD-2, INV-HOLD-3, INV-ASSET-1, INV-ASSET-2, INV-ASSET-3, INV-LEDGER-1 (section 3) |
| Decisions register | **47** | 16 DECIDED (D-01..D-16) and 31 OPEN (Q1-Q5, Q7-Q14, Q16-Q33). Q6 and Q15 are closed (section 9) |
| NFR targets | **8** | NFR-01..NFR-08 (section 8) |
| Acceptance test IDs | **see section 10 (final count line)** | `AT-<scope>-<nn>` |
| Mermaid diagrams to add | see section 11 | |

Counts that must NOT change: IMPLEMENTED stays 6 (1.7, 5.6, 6.11, 6.12, 11.20, T.5). Existing inventory row IDs do not move.

---

## 1. Global rules added by this revision

### 1.1 Required revision log in each document

Each of the four documents gets a section `## Revision log (revision 2, owner review 2026-11-16)` placed immediately after the status/companion lines, before section 0/1. Table columns: `Correction | Source | Sections changed | Summary`. Source text for every row is exactly `owner review 2026-11-16`. Rows are the 12 corrections plus the extra consistency fixes. Each document lists only the sections of THAT document; the Roadmap carries the master log (all four documents) as `Master revision log`.

Master log rows (Roadmap) use these IDs: `RL-01`..`RL-12` for corrections 1 to 12 and `RL-13`..`RL-20` for the extra consistency fixes (section 12.3).

### 1.2 Per-item field template (corrections apply to "every requirement")

Every requirement or milestone item added or touched must state these eight fields, in this order, using these exact labels:

1. **Current implementation status** (status word from the 6-value set plus evidence path; NEEDS_VERIFICATION where unread)
2. **Target behaviour**
3. **Existing components to reuse**
4. **Required changes**
5. **Dependencies**
6. **Risks**
7. **Tests and acceptance criteria** (AT IDs from section 10)
8. **Human approval requirements** (gate G1..G4, named roles, owner written approval)

Gap Analysis entries today use Current/Missing/Files/Tables/DB changes/Depends on/Risks/Solution/Tests. Do not rewrite 124 old entries. Instead: (a) add the 34 new entries using the eight-field template, and (b) add to EVERY entry (old and new) one extra line at the end: `- Milestone and acceptance: <milestone>; <AT ids or "AT-<scope>-*">; approval: <G-gate or role>. See Roadmap traceability (section 3 of the Roadmap).` The values come from section 4.3 of this plan (row-prefix rule plus exceptions). The Roadmap milestone sections (FE-M01..FE-M14) are rewritten to the eight-field layout (see section 5.1).

### 1.3 Traceability reference

The Roadmap owns the traceability table (finding ID -> milestone -> acceptance test IDs), section 3 of the Roadmap ("Traceability"). The Gap Analysis section 0 gets a pointer paragraph to it. Draft table: section 10 of this plan. No orphans: all 57 findings and all 12 invariants appear.

### 1.4 Protected modules section (all four documents)

Add `## Protected modules` (Audit section 0.1; Gap section 0.2; Architecture section 1.1; Roadmap section 1.5). Text (adapt wording, keep substance):

> **Guest Exchange is an existing, implemented feature and is PROTECTED.** Its limitations are intentionally set by provider capabilities. No proposal in these documents modifies, refactors, replaces or extends it. Every fintech change must preserve its behaviour. Any change that touches it requires explicit authorization from the project owner and is flagged `REQUIRES EXPLICIT OWNER AUTHORIZATION`. None is proposed by default.

Then the file map from `rev2-evidence.md` E9 (both parts: legacy manual guest exchange and guest live orders), the list of SHARED files (`OrderService`, `ProvisionDepositAddress`, `LiquidityRouter`, provider adapters, `QuoteService`, `ExchangeService` approve/reject/complete, `exchange_requests`, `FeeCalculator`, `CheckJurisdiction`, outbox, `orders`), the preserved behaviours, and the regression suite `tests/Feature/GuestLiveOrderTest.php` (19 tests per `.agents/tasks/guest-live-exchange/report.md`, not re-run in this revision).

**Every milestone (FE-M00.1 H7, FE-M01..FE-M14, FE-QA) gets a mandatory line `Protected module constraint (Guest Exchange): ...`** stating (a) which shared files it touches, (b) the preservation requirement, (c) the guest regression acceptance test it carries (AT IDs section 10), (d) `REQUIRES EXPLICIT OWNER AUTHORIZATION` for anything beyond a behaviour-preserving change to a shared file. Suggested default text is in section 5.3.

---

## 2. Canonical ID scheme

| Kind | Format | Notes |
|---|---|---|
| Audit finding | `C-n`, `H-n`, `M-n`, `L-n` | Existing C-1..C-7, H-1..H-16, M-1..M-20, L-1..L-6 unchanged. New: H-17, H-18, H-19, M-21..M-25 (section 3.1) |
| Gap row | `<section>.<n>`; new sections `12.n` (M12), `13.n` (M13), `14.n` (M14), `N.n` (NFR) | New rows listed in section 4 |
| Hotfix | `H1`..`H9` | No dash. Finding IDs use a dash (`H-1`). Always write hotfix as `H7` and finding as `H-7`; add the sentence "Hotfix IDs have no dash" once in the Roadmap section 4 intro to avoid confusion |
| Milestone | `FE-M00`, `FE-M00.1`, `FE-M01`..`FE-M14`, `FE-M09a`, `FE-M09b`, `FE-QA` | Short form `M09a` allowed after first use |
| Acceptance test | `AT-<scope>-<nn>` with scope in `H1..H9`, `M01..M08`, `M09a`, `M09b`, `M10`, `M11`, `M12`, `M13`, `M14`, `PROV`, `QA`, `NFR`, `GATE` | Registry: section 10 |
| Invariant | `INV-<AREA>-<n>` | Section 3 |
| Non-functional target | `NFR-01`..`NFR-08` | Section 8 |
| Decision (decided) | `D-01`..`D-16` | Section 9 |
| Open question | `Q1`..`Q33` (Q6, Q15 closed) | Q1-Q20 keep today's numbers; Q21-Q33 are new |
| Revision-log row | `RL-01`..`RL-20` | Section 12.3 |
| Proposed new table | name in `code` style with the marker `(new)` | Only names in section 12.2 are allowed |
| Risk | `R1`..`R12` unchanged; new `R13`..`R20` (section 12.4) | |
| Review gate | `G1`..`G4` | |
| Exception to the Guest rule | `GX-n` | Each documented use of `REQUIRES EXPLICIT OWNER AUTHORIZATION` gets a number: GX-1..GX-5 (section 1.5 below) |

### 1.5 Register of items that REQUIRE EXPLICIT OWNER AUTHORIZATION (Guest Exchange)

Every document that mentions one of these uses the ID and the exact phrase. None is proposed by default; they are listed so the owner sees the boundary.

| ID | Item | Why it touches Guest Exchange | Default |
|---|---|---|---|
| GX-1 | H7/M04 request-row locking in `ExchangeService::approve/reject/complete` and `Admin/ExchangeRequestController` | The same methods approve `exchange_requests` created by `GuestExchangeController` (`guest_exchange_id`) | NOT proposed. H7 covers deposit and withdraw controllers only |
| GX-2 | Any change to `ProvisionDepositAddress`, `OrderService::createFromQuote`, `LiquidityRouter::executeOrder`, or provider adapter `createExecution` for INV-PROV-1 that alters observable behaviour for guest orders | Guest live orders (`GuestOrderController` -> `OrderService::createFromQuote(null, ...)`) use this path | Behaviour-preserving only (same provider, same deposit address result, same limits). A behaviour-visible change needs authorization |
| GX-3 | M12/M13 changes to `exchange_requests`, `payment_methods`, `FeeCalculator` | Legacy guest exchange uses them | NOT proposed. M13 uses new tables and a new service |
| GX-4 | M14 changes to `CheckJurisdiction`, `GuestLimitService` caps, guest KYC document handling (`Admin/KycController::guestDocuments`) | Guest limits come from provider capabilities | NOT proposed |
| GX-5 | M01 asset registry changes that alter `currencies` rows used by guest quotes (renaming codes, deactivating live-synced rows) | Guest quotes use live-synced currencies | Additive columns only; no row renamed or deactivated without authorization |

---

## 3. Invariants (12) and enforcement

Each invariant gets: statement, enforcement mechanism (code, DB, permission, process), detector (verifier/AGIO), acceptance test, owner. Put the full table in the Architecture (new section 14 "Invariants", see 5.4), list them in the Audit (new section 9.1) and the Roadmap (section 3 traceability), and reference them from the Gap Analysis.

| ID | Statement | Enforcement | Acceptance tests |
|---|---|---|---|
| INV-GATE-1 | No new financial operation is enabled until M09a (permission enforcement, Auditor role, step-up) is enforced and signed off (G3). "New financial operation" = any flag or code path that newly moves, reserves, posts, approves, adjusts or pays out money, or newly credits a customer balance: `fintech.ledger.authoritative`, `fintech.reservations.enabled`, `fintech.webhooks.verify_onchain` when it changes crediting, pooled-balance reclass, treasury transfers, MFS collection or payout, approval-driven adjustments, reconciliation adjustments. Shadow-mode computation with no effect on balances is not a financial operation. FE-M00.1 fixes of existing behaviour (H1-H9) are not new operations | Config gate: `fintech.php` boot validation refuses `true` for any financial-operation flag while `fintech.governance.enforce` is false; CI check; roadmap start gate item | AT-GATE-01, AT-GATE-02, AT-M09a-12 |
| INV-PROV-1 | An unknown or ambiguous provider execution (timeout, connection reset, 5xx after the request was sent, lost or unparseable response, unknown status) is marked `unknown` and reconciled with the ORIGINAL provider by our client reference before ANY retry of the create call and before ANY routing to another provider. If the original provider cannot be queried or cannot answer, no automatic retry or failover happens: a `ReconciliationCase` is opened and a human with permission `provider.execution.resolve` decides | Persist an execution intent row with `client_reference` before the call; adapters expose `findExecutionByClientReference`; router/job refuse create-retry and refuse alternate provider while state is `unknown`; DB unique on `(provider_id, client_reference)` | AT-PROV-01..AT-PROV-08 |
| INV-AGIO-1 | AGIO may detect, investigate and propose cases. It must never directly modify financial balances, post journals, approve transactions or change any financial record | (1) no Laravel DB credentials and no DB role for AGIO; (2) the only Laravel interface is the GET-only internal API plus ONE narrow finding-ingest endpoint that can only insert a `reconciliation_cases` row (type `agio_finding`) with evidence hashes; (3) its service identity is a dedicated non-user principal holding only `internal.read` and `findings.create`, no approval, adjustment or admin permission; (4) route test: every route reachable by the AGIO credential is GET, except the ingest endpoint; (5) CI contract test in both repos; (6) the Python code base has no Laravel write client | AT-M11-07, AT-M09a-11, AT-M11-09 |
| INV-GUEST-1 | Guest Exchange (legacy manual guest flow and guest live orders) is unchanged by any milestone: same routes, same limits, same provider behaviour | Protected-module rule; no edits to the files in `rev2-evidence.md` E9 part A/B; guest regression suite in every milestone's acceptance | AT-H7-05, AT-M01-10, AT-M02-14, AT-M04-14, AT-PROV-07, AT-M06-14, AT-M12-08, AT-M13-10, AT-M14-09, AT-QA-08 |
| INV-REC-1 | Reconciliation never auto-corrects. A discrepancy becomes a case; money moves only through an approved, ledger-posted adjustment | Static test that reconciliation code never writes `wallets.balance` or posts a journal without `approval_id`; permissions split | AT-M08-06 |
| INV-HOLD-1 | A balance hold (reservation) is an OFF-LEDGER encumbrance. Reserving posts no journal entry. The journal entry is posted once, at settlement | `HoldService` is the only writer of `balance_holds`; reserve never calls `LedgerService::post`; test counts postings before and after reserve | AT-M04-02 |
| INV-HOLD-2 | Available balance = ledger balance L minus the sum of remaining amounts of active holds H. A settlement posts the journal and consumes the hold in ONE database transaction, so available is never reduced twice. A settlement without a hold must itself satisfy amount <= available | `HoldService::settle` single transaction; verifier recomputes `Avail`; fault-injection test that posts a debit without consuming is rejected by the verifier and by a constraint | AT-M04-03, AT-M04-08, AT-M04-10 |
| INV-HOLD-3 | For every hold: `0 <= consumed_amount + released_amount <= amount`; terminal when equal; expiry releases the remainder; release after full consumption is rejected | CHECK constraint, service guard, unique `(reference_type, reference_id, purpose)` | AT-M04-05, AT-M04-06 |
| INV-ASSET-1 | One canonical asset = one `asset_key` = unique `(network code, normalized contract address or native sentinel)`. No two `currencies` rows may share an `asset_key` | Unique index on `currencies.asset_key`; unique `(network_id, normalized contract)` on `asset_networks`; normalisation per network family | AT-M01-05 |
| INV-ASSET-2 | Assets with different `asset_key` are never fungible: no netting, no pooled balance, no implicit conversion. A wrapped or bridged asset is a distinct asset linked to its underlying asset, never merged | Ledger accounts and wallets are keyed by canonical asset; reclass of legacy pooled balances only through approved journals | AT-M01-09, AT-M02-12 |
| INV-ASSET-3 | Decimals and contract address come only from verified registry metadata (approved by maker-checker), never from a webhook or provider payload | `asset_networks.decimals` source of truth; payload decimals ignored or compared and mismatches raise a case | AT-M01-06, AT-M06-10 |
| INV-LEDGER-1 | A posted journal entry is immutable; errors are corrected by a reversing entry; no cascade delete reaches posted financial rows | DB trigger, RESTRICT FKs, REVOKE (M02) | AT-M02-03, AT-M02-10 |

---

## 3.1 New audit findings (section 9 of the Audit)

Add under the right severity heading, same table format (ID, Pattern, Citation, Evidence). Evidence status and file paths are in `rev2-evidence.md`.

| ID | Severity | Pattern (short text) | Primary citation | Evidence |
|---|---|---|---|---|
| H-17 | HIGH | **Unknown provider outcome is retried, not reconciled.** `createExecution` is called before any local intent row exists and without a client reference; a timeout after the provider created the transaction rolls back or leaves no local record, and a retry re-posts. Legacy orders without a selected provider can be re-routed to another provider on retry. No reconcile-with-original step exists. Extends H-8 | `app/Jobs/ProvisionDepositAddress.php:37,78,90,127`, `app/Services/OrderService.php:137-146`, `app/Exchange/LiquidityRouter.php:188-250,366`, `app/Exchange/Providers/ChangeNowProvider.php:215-266,482-490` | code V; reproduction NEEDS_VERIFICATION. Quoted orders with a selected provider cannot fail over (V `ProvisionDepositAddress.php:68-75`, `LiquidityRouter.php:361`). `executeOrder` has no production caller found |
| H-18 | HIGH | **No canonical asset identity; balances pool across networks.** `wallets` unique `(user_id, currency_id)`; no network on wallet, wallet transaction or ledger account; `asset_networks.contract_address` has no uniqueness or format check; classic `USDT` row coexists with live-synced `USDT-<NET>` rows. Pre-existing gap 1.3, promoted to a finding | `database/migrations/2026_07_29_101300_create_agio_core_tables.php:68-79`, `2026_08_31_100000_create_networks_and_asset_networks_tables.php`, `2026_08_31_140000_create_ledger_tables.php:31-62` | schema V; data NEEDS_VERIFICATION |
| H-19 | HIGH | **Sanctions, KYC-document and wallet-address screening are an internal stub that always returns `clear`.** No real screening happens although risk cases and an admin trigger exist | `app/Services/ScreeningService.php:54,81,110,162-167`, `app/Jobs/ProcessKycDocument.php:17-18` | V |
| M-21 | MEDIUM | **Hold accounting is undefined and has a double-reduction hazard.** `placeHold` posts nothing (off-ledger); `consume()` and `release()` only flip status and have no amount tracking; available = balance minus active holds. Settling by posting a debit while the hold stays active reduces available twice | `app/Services/LedgerService.php:149-195`, `app/Models/LedgerAccount.php:98-112`, `app/Models/BalanceHold.php:57-66` | V (not live: only tests call it, `tests/Unit/LedgerServiceTest.php:171,175,191`) |
| M-22 | MEDIUM | **AGIO service credential is a normal Sanctum token on a `users` row; abilities are not enforced on ordinary `auth:sanctum` routes; no expiry check.** No test proves the AGIO credential cannot reach write routes. Ties to H-14 | `app/Console/Commands/IssueInternalServiceToken.php:17-28`, `app/Http/Middleware/VerifyInternalServiceToken.php`, `routes/api.php:173,493-495` | code V; effect NEEDS_VERIFICATION |
| M-23 | MEDIUM | **No measurable non-functional targets, no backup/restore/DR configuration in the repository, no latency histogram.** | `app/Metrics/AppMetricsCollector.php` (gauges only), `.github/workflows/deploy.yml` (no backup step, I) | V (absence); production setup NEEDS_VERIFICATION |
| M-24 | MEDIUM | **BDT/MFS settlement is manual only.** bKash and Nagad exist as static merchant numbers plus proof upload and admin approval. No adapter, no transaction-reference uniqueness, no idempotency, no reversal or settlement matching, no outage handling. Rocket is not referenced | `database/seeders/DatabaseSeeder.php:56-70`, `database/migrations/2026_08_17_231932_create_subscription_payment_methods_table.php`, `app/Http/Controllers/Api/ExchangeRequestController.php:66`, `app/Models/ExchangeRequest.php:13` | V |
| M-25 | MEDIUM | **Treasury and custody are not modelled.** No registry of hot/warm/cold wallets, bank or MFS balances, funds in transit or statement reconciliation; `provider_accounts.current_balance` writers not found. Key custody is unknown | `app/Services/LedgerService.php:217-269` (account helpers only), `database/migrations/2026_08_27_161622_create_wallet_addresses_table.php` (deposit addresses only) | V (absence); custody facts NEEDS_VERIFICATION |

Also edit existing findings (evidence text only, IDs unchanged):
- H-1: add the full location table of `rev2-evidence.md` E1 and the Guest boundary (GX-1).
- H-10: replace the row text with the seven relay defects in E3.
- H-12: add `two_factor_secret` in `User::$fillable`, the two other models that log all fillable attributes, and the unfiltered `properties` output (E2).
- H-8: add "extended by H-17".
- H-14: add "see M-22".
- C-6: add the step-up facts (E8): `POST auth/2fa/challenge` exists, returns `verified_at`, stores no freshness marker, no middleware consumes it.
- M-17: unchanged. M-19: unchanged.
- Section 8 summary table: no change to the 19 objective rows except row 6 text ("MISSING; holds exist off-ledger and unused, see M-21"), row 15/16 reference M09a.
- Section 11 NEEDS_VERIFICATION register: append items 18 to 27: (18) stored `activity_log` rows content (query in plan section 5.2 H8); (19) concurrency outcome of H-1; (20) timeout-then-failover reproduction (H-17); (21) other adapters' client-reference support; (22) pooled USDT data and attribution coverage; (23) whether admin accounts are required to enrol 2FA; (24) whether the AGIO token reaches ordinary user routes; (25) key custody and wallet inventory; (26) backup/PITR facts of the hosting platform; (27) MFS provider choice and API terms. Renumber nothing that exists.
- Section 12 spot-verification log: add the new verified claims from `rev2-evidence.md` (E1, E2, E3, E4, E6, E7, E8, E10, E13) with file:line.

---

## 4. Gap Analysis changes

### 4.1 New and changed inventory rows (158 total)

Use these exact IDs, feature names, statuses and first-line evidence (cite paths from `rev2-evidence.md`). Place each in the section table it belongs to. Counts per section are in section 0.

| ID | Feature | Status | Evidence (short) |
|---|---|---|---|
| 1.12 | Canonical asset identity (`asset_key`, native sentinel, wrapped/bridged link, decimals source of truth) | PARTIALLY_IMPLEMENTED | `asset_networks` has `contract_address`, `decimals`, unique `(currency_id, network_id)`; no `asset_key`, no unique contract, no asset_type beyond 3 values (E5) |
| 1.13 | Pooled multi-network balance resolution (balances keyed by canonical asset; non-destructive reclass) | MISSING | `wallets` unique `(user_id, currency_id)`, no network column (E5) |
| 4.5 | Hold accounting model and available-balance invariant (off-ledger encumbrance, partial consumption, atomic settle) | PARTIALLY_IMPLEMENTED | `LedgerService::placeHold`, `LedgerAccount::computeAvailableBalance`, `BalanceHold` exist; unused in production; no partial amount (E6) |
| 6.17 | Provider execution safety: reconcile unknown/ambiguous execution with original provider before retry or failover | NEEDS_REFACTORING | no client reference, intent persisted after call, retry re-posts (E4) |
| 11.24 | AGIO non-authoritative enforcement (no write path to financial state) | PARTIALLY_IMPLEMENTED | GET-only internal API and Python GET-only client verified; credential model and tests missing (E10) |
| 12.1 | Customer liabilities by asset with sub-ledger-to-GL control | PARTIALLY_IMPLEMENTED | `customer_liability` account type, `wallets` projection; no control check (E5) |
| 12.2 | Treasury wallet inventory hot/warm/cold and custody policy | MISSING | only `wallet_addresses` (deposit addresses) (E13 evidence in M-25) |
| 12.3 | Provider (prefunded) balances | NEEDS_VERIFICATION | `provider_accounts` writers not found (I) |
| 12.4 | Bank and MFS settlement account balances | MISSING | no model |
| 12.5 | Funds in transit and settlement receivable/payable | PARTIALLY_IMPLEMENTED | account types `provider_receivable`, `provider_payable` exist (V migration); swap legs swallowed (I) |
| 12.6 | Suspense and unmatched-funds handling | PARTIALLY_IMPLEMENTED | `suspense` account type and helper `LedgerService::suspenseAccount` (V); late deposits dropped (M-11) |
| 13.1 | MFS provider adapters (bKash, Nagad, Rocket or aggregator) | MISSING | none (E7) |
| 13.2 | Transaction references for MFS payments | PARTIALLY_IMPLEMENTED | `exchange_requests.transaction_reference` nullable string, no unique; `transaction_ref` fillable with no migration found (E7) |
| 13.3 | MFS idempotency | MISSING | none |
| 13.4 | MFS status state machine | PARTIALLY_IMPLEMENTED | manual `pending/approved/completed/rejected` on `exchange_requests`, `pending/processing/completed/rejected` on subscription orders |
| 13.5 | MFS reversals and refunds | MISSING | none |
| 13.6 | MFS settlement matching against statements | MISSING | none |
| 13.7 | MFS outage recovery and manual fallback | MISSING | manual proof flow is the only path today, not an automated recovery |
| 14.1 | KYC onboarding and document review | PARTIALLY_IMPLEMENTED | `KycController`, `Admin/KycController`, `ProcessKycDocument` (E8); no tests found |
| 14.2 | Sanctions and address screening (real provider) | MISSING | `internal_stub` always `clear` (E8) |
| 14.3 | Transaction monitoring rules (velocity, structuring) | MISSING | none found |
| 14.4 | Travel Rule data capture and exchange | MISSING | none found; applicability is a legal decision |
| 14.5 | Risk limits (per user, tier, asset, velocity) | PARTIALLY_IMPLEMENTED | `JurisdictionService::assertTransactionLimit`, currency daily limits columns; enforcement scope NEEDS_VERIFICATION |
| 14.6 | Suspicious-activity escalation and case workflow | PARTIALLY_IMPLEMENTED | `RiskCase`, `Admin/ComplianceController`; no SAR/STR workflow, no tests |
| 14.7 | Compliance evidence retention | MISSING | no policy or job; AGIO deletes at 90 days |
| 14.8 | Jurisdiction and geo controls | PARTIALLY_IMPLEMENTED | `JurisdictionService`, `CheckJurisdiction`, `JurisdictionServiceTest` |
| N.1 | Transaction throughput target | NEEDS_VERIFICATION | `tests/stress/scenarios/*.js` exist; results not recorded |
| N.2 | API latency target (p50/p95/p99) | NEEDS_VERIFICATION | gauges only, no histogram (E11) |
| N.3 | Queue and outbox lag target | PARTIALLY_IMPLEMENTED | Horizon `waits` thresholds configured; no alert, no outbox lag metric |
| N.4 | Availability target | NEEDS_VERIFICATION | no SLO, no uptime measurement |
| N.5 | Recovery time objective (RTO) | MISSING | none |
| N.6 | Recovery point objective (RPO) | MISSING | none |
| N.7 | Backup and restoration testing | MISSING | no backup config found (E11) |
| N.8 | Disaster recovery drills | MISSING | none |

Changed row: **9.15 Step-up auth for money actions**: NEEDS_VERIFICATION -> PARTIALLY_IMPLEMENTED. Evidence: `POST auth/2fa/challenge` (`app/Http/Controllers/Api/TwoFactorController.php:275-310`) verifies TOTP with replay protection and returns `verified_at`, but stores no server-side freshness and no admin route or middleware requires it; tests exist for enrolment/login (`tests/Feature/TwoFactor/*`). Row 9.3 and 9.10 keep their status; add "M09a" to their Solution text.

Also update the existing section 3 text: "The IMPLEMENTED items are ..." unchanged; add the new totals table (section 0). Update the "Decisions needed from the owner before the affected entries can proceed" list in section 4 to point at the Decisions register (Roadmap section 9) and remove items now decided (1.3 wallet split: D-08; 4.2 reservation hold model: D-07 for the model, timing/timeouts stay in Q5/G1).

### 4.2 Existing entry text changes (gap analysis)

- 0.1: add claims 20 to 27 (re-verified in this revision): request-row checks E1; activity-log E2; outbox E3; LiquidityRouter E4; holds E6; MFS E7; screening stub E8; AGIO access E10. Keep claim 16 (brick/money). Fix any "gap analysis 0.16" reference in other docs to "gap analysis 0.1 #16".
- 1.2/1.3 entries: replace Solution with the canonical model (section 6.1 of this plan). Remove "Do not add an `assets` table; `asset_networks` is the per-network asset" (contradicts D-08): new text: "`currencies` row = canonical asset (one per `asset_key`); `asset_networks` = trusted metadata of that asset".
- 4.1/4.2 entries: remove any text that reuses `frozen_balance` (D-01). State formula (section 6.2).
- 4.3 entry: split into "H7 hotfix (deposit/withdraw controllers)" and "M04 full (all, with GX-1 for ExchangeService)".
- 2.x entries: add "reservations are not posted" to 2.2/2.4 text.
- 3.3 entry: add H8 (allow-list now), M03 (full), Q13 (scrub).
- 6.7 and 5.11 entries: add INV-PROV-1 pointer to 6.17.
- 7.3 entry: add H9.
- 9.3/9.10/9.15: add M09a minimum controls (section 7.1).
- 8.3 entry: add pointer to M12 (12.x) and M13 (13.6) for external statements.
- 11.19 entry: replace with the narrow ingest design and INV-AGIO-1.
- Section 4 "Dependency order": item 1 now lists H1..H9 mapping: 4.4 -> H1; 1.9 -> H2; 6.9 -> H3 and H5; 2.3 currency delete -> H4; O.5 -> H6; 4.3 -> H7; 3.3 -> H8; 7.3 -> H9. Item 2 starts with "M09a (mandatory gate, INV-GATE-1)". Add items for M12-M14 and NFR.

### 4.3 Milestone and acceptance line per gap row

Rule by row prefix: 1.x -> FE-M01 (AT-M01-*); 2.x -> FE-M02; 3.x -> FE-M03; 4.x -> FE-M04; 5.x -> FE-M05; 6.x -> FE-M06; 7.x -> FE-M07; 8.x -> FE-M08; 9.1, 9.2, 9.13, 9.14 -> FE-M09b; 9.3, 9.4-9.12, 9.15 -> FE-M09a (roles beyond the minimal set seeded in M09a are completed in M09b); 10.x -> FE-M10; 11.x -> FE-M11; 12.x -> FE-M12; 13.x -> FE-M13; 14.x -> FE-M14; T.x, O.x -> FE-QA; N.x -> FE-QA (NFR-01..08, AT-NFR-*).

Exceptions (hotfix first, then milestone):

| Gap row | Hotfix (FE-M00.1) | Then milestone | Acceptance tests |
|---|---|---|---|
| 4.4 normalize bug part | H1 | FE-M01 | AT-H1-01, AT-H1-02, AT-M01-01 |
| 1.9 random drift | H2 | FE-M01 | AT-H2-01, AT-H2-02, AT-M01-04 |
| 6.9 ltrim and unsigned bypass | H3, H5 | FE-M06 | AT-H3-01, AT-H5-01, AT-M06-04, AT-M06-05 |
| 2.3 currency delete guard | H4 | FE-M02 | AT-H4-01, AT-H4-02, AT-M02-10 |
| O.5 secrets | H6 | FE-QA | AT-H6-01, AT-H6-02, AT-QA-02 |
| 4.3 request-row locks | H7 (deposit and withdraw controllers) | FE-M04 (all, GX-1 for exchange) | AT-H7-01..05, AT-M04-11 |
| 3.3 activity log PII | H8 | FE-M03 | AT-H8-01..04, AT-M03-03 |
| 7.3 outbox relay | H9 | FE-M07 | AT-H9-01..04, AT-M07-01..06 |
| 5.11, 6.7 | - | FE-M05 then FE-M06 | AT-PROV-01..08 |
| 6.17 | - | FE-M05 (intent, unknown state) and FE-M06 (reconcile before retry/failover) | AT-PROV-01..08, AT-M06-11..13 |
| 9.15 | - | FE-M09a | AT-M09a-05..08 |
| 11.24 | - | FE-M09a (identity) and FE-M11 (ingest, tests) | AT-M09a-11, AT-M11-07, AT-M11-09 |
| 1.13 | - | FE-M01 (audit and registry) and FE-M02 (reclass journals) | AT-M01-09, AT-M02-12 |


---

## 5. Per-document change plan

### 5.0 Correction x document matrix (what each editor must do)

| # | Correction | Audit | Gap Analysis | Architecture | Roadmap |
|---|---|---|---|---|---|
| 1 | Reconcile Gap and Roadmap; traceability | Section 9 finding IDs complete (57); add pointer to Roadmap traceability | Section 0 pointer; milestone-and-acceptance line on every entry (4.3); counts section 3 (section 0 of this plan) | Module map (section 5) lists milestone per component | NEW section 11 Traceability (section 10 of this plan); Appendix B rewritten; every milestone has AT IDs |
| 2 | FE-M00.1 covers H7, H8, H9 | H-1, H-10, H-12 evidence rewritten (3.1) | 4.3 exception table; rows 4.3, 3.3, 7.3 text | 10.2 stage 1 lists H1-H9 | Section 4 rewritten with H1-H9 (5.2 of this plan); risk R13 |
| 3 | M09a mandatory | C-6 text; new 9.1 summary; section 7.11 | Rows 9.3/9.10/9.15 and new line in section 4 | 4.7 rewritten with minimum controls; 10.2 stage order; new section 14 INV-GATE-1 | Section 2 order table, section 3 start gate item 6, section 8 diagram, FE-M09a spec (7.1), flags |
| 4 | Provider execution safety invariant | H-17, section 7.19 assessment | Row 6.17 and entry; 5.11, 6.7 pointers | 4.4, 4.12, new 6.8 flow + Mermaid, section 14 INV-PROV-1 | FE-M05/FE-M06 scope, AT-PROV-01..08, fault-injection test |
| 5 | Canonical asset identity and pooled USDT | H-18, section 7.2 | Rows 1.12, 1.13; entries 1.2, 1.3 rewritten | 4.1.1 rewritten (6.1), 10.3 item 5/8 | FE-M01 and FE-M02 scope, Q22/Q23, AT-M01-05..09, AT-M02-12 |
| 6 | Holds accounting | M-21, section 7.3/7.4 | Row 4.5; 4.1/4.2 text | 4.3 rewritten (6.2), 4.2 `reserved_funds` removed, worked example, diagrams | FE-M04 rewritten, FE-M02 ledger text aligned, AT-M04-02..10 |
| 7 | Treasury and custody | M-25, section 7.15 | Rows 12.1-12.6 + entries | NEW section 15 (6.5) | NEW FE-M12 |
| 8 | BDT/MFS scope | M-24, section 7.16 | Rows 13.1-13.7 + entries | NEW section 16 (6.6) | NEW FE-M13 |
| 9 | Fraud/AML/compliance | H-19, section 7.17 | Rows 14.1-14.8 + entries | NEW section 17 (6.7) | NEW FE-M14, gate G4 |
| 10 | NFR targets | M-23, section 7.18 | Rows N.1-N.8 + entries | NEW section 18 (section 8 of this plan) | FE-QA NFR subsection, AT-NFR-01..08, Q29 |
| 11 | Resolve contradictions | Section 11 register trimmed; spot log | Section 4 "decisions needed" replaced | 4.2, 4.3, 4.4, 10.1, 12, 13 fixed (list in rev2-evidence E12) | Section 9 split into decided/open register; FE-M01, FE-M04 text fixed; Appendix |
| 12 | AGIO non-authoritative | M-22, section 7.12 | Row 11.24, 11.19 entry | 6.6, 7, section 14 INV-AGIO-1 + enforcement diagram | FE-M11, FE-M09a identity, AT-M11-07, AT-M11-09 |

### 5.1 Roadmap structure (keep existing section numbers; add new ones)

Keep sections 1 to 10 and Appendices A and B in place. Edits:

- Title block: status "PLAN ONLY. REVISION 2. DRAFT FOR OWNER REVIEW AND WRITTEN APPROVAL." Keep the STOP GATE box (add: "FE-M00.1 also needs written approval per item H1..H9").
- Right after the STOP GATE: `## Master revision log (revision 2, owner review 2026-11-16)` with RL-01..RL-20 (12.3), then the Revision log for the Roadmap sections.
- Section 1.1 facts table: keep A1..A23. Fix A18 (activity log) to VERIFIED code / NEEDS_VERIFICATION rows. Add A24..A33: A24 request-row checks (E1); A25 outbox seven defects (E3); A26 provider retry path (E4); A27 holds off-ledger (E6); A28 asset schema (E5); A29 MFS manual only (E7); A30 screening stub (E8); A31 2FA challenge without freshness (E8); A32 AGIO GET-only (E10); A33 no backup/NFR config (E11). Update A7 to "VERIFIED".
- Section 1.2: add "Spot verification added in revision 2" row list from `rev2-evidence.md`.
- Section 1.3 rule 9 (new): "No new financial operation before M09a (INV-GATE-1)". Rule 10 (new): "Guest Exchange is protected (INV-GUEST-1)". Rule 11 (new): "Unknown provider outcome is reconciled with the original provider first (INV-PROV-1)". Rule 12 (new): "AGIO is non-authoritative (INV-AGIO-1)".
- Section 1.4 flags: add `fintech.provider.reconcile_first`, `fintech.treasury.enabled`, `fintech.mfs.enabled`, `fintech.compliance.enforce`. Add: all flags that enable a financial operation are listed in a table with the column "Needs M09a enforced (INV-GATE-1)" = yes. Shadow mode column. `fintech.governance.enforce` has no gate dependency.
- NEW 1.5 Protected modules (1.4 of this plan).
- Section 2 "Roadmap at a glance": replace the table with the new order (below). Remove the sentence "may be pulled forward ... if the user wants".

| Order | Milestone | Theme | Depends on | Production-money effect |
|---|---|---|---|---|
| 0 | FE-M00 | Audit and plan (this document set, revision 2) | none | none |
| 0.5 | FE-M00.1 | Hotfixes H1-H9 | owner written approval per item | yes, small and isolated; not a "new financial operation" |
| 1 | **FE-M09a (mandatory gate)** | Permission enforcement, Auditor role, step-up | FE-M00.1 H8 | none (access control only) |
| 1 | FE-M01 | Money, canonical asset registry, rate snapshots, rounding | FE-M00 approval; may run in parallel with M09a in shadow only | low (shadow first) |
| 2 | FE-M03 | Audit trail | M01 (M02 for ledger links) | low |
| 3 | FE-M02 | Authoritative double-entry ledger (+ pooled-balance reclass) | M01, **M09a** | high |
| 4 | FE-M04 | Wallet reservations | M01, M02, **M09a** | high |
| 5 | FE-M05 | Idempotency, durable workflows, provider execution intent | M02, M04 | high |
| 6 | FE-M06 | Provider and webhook hardening, INV-PROV-1 | M01, M05 | high |
| 7 | FE-M07 | Outbox and messaging | M03 | medium |
| 8 | FE-M08 | Reconciliation | M02, M04, M06, M07 | medium |
| 9 | FE-M09b | Maker-checker engine, break-glass, service tokens | M09a, M03, M02, M05 | high |
| 10 | FE-M12 | Treasury and custody accounting | M02, M04, M08, M09b, Q2, Q31, Q32 | high |
| 11 | FE-M13 | BDT/MFS settlement | M05, M06, M08, M09b, M12, Q24, Q25 | high |
| 12 | FE-M14 | Fraud, AML and compliance | M03, M09b, G4, Q26-Q28 | medium |
| 13 | FE-M10 | Finance dashboards (Next.js) | M02, M03, M08, M09 | low |
| 14 | FE-M11 | AGIO financial investigation integration | M07, M08, M09a, (M02, M04 data) | low (read-only; ingest opens cases only) |
| cross | FE-QA | Testing, observability and NFR targets | none | none |

Ordering notes (rewrite the existing bullets): M09a is not optional. M03 may run in parallel with M02. Two milestones never share a production deploy window. "Parallel with M01" means shadow/design only: nothing that moves money is switched on.

- Section 3 start gate: add item 6 "M09a is enforced and signed off (G3) before any milestone whose flag appears in the INV-GATE-1 list moves out of shadow" and item 7 "Guest Exchange regression (AT-QA-08) is green on the target branch". Definition of Done: add item 8 "Guest Exchange regression suite unchanged and green (AT ids in the milestone)".
- Section 4: rewrite per 5.2.
- Section 5: rewrite every milestone to the eight-field layout (1.2 of this plan) and add the sections FE-M09a (7.1), FE-M12, FE-M13, FE-M14. Existing milestone prose (goal, scope, migrations, risks, test plan, acceptance) maps onto the eight fields; do not drop content. Required content changes inside milestones:
  - FE-M01: remove "or by a thin BCMath wrapper (decision Q7)"; Q7 covers only the frontend library. Replace the asset registry bullets with the canonical model (6.1). Remove the wallet-split "Decision needed (Q6)" paragraph; replace with D-08 and Q22/Q23. Add AT IDs. Guest line.
  - FE-M02: fix "Dependencies" statement; remove "hold entries must be ledger-backed" (X17); say "settlement postings are ledger-backed; holds are not posted (INV-HOLD-1)". Add pooled-balance reclass (6.1 stage S3-S4). Add chart-of-accounts proposal pointer to Architecture section 15. Add AT IDs.
  - FE-M03: add "H8 already applied the allow-list" and the existing-row scrub (Q13). `financial_audit_entries` naming.
  - FE-M04: rewrite scope per 6.2: delete the sentence "Reuse `wallets.frozen_balance` as a cached projection ... or drop it from use and compute (Q15)". State: reserved is computed from active holds (D-01); `frozen_balance` is not written or read. Add partial consumption columns. Remove the migration item "`wallets.frozen_balance` cache". H7 is the hotfix subset; FE-M04 contains the full set (ExchangeService part marked GX-1).
  - FE-M05: INV-PROV-1 part 1 (intent row, `client_reference`, `unknown` state, no `workflow_steps` table). Remove "Workflow progress table" bullet ambiguity (state decided: not added).
  - FE-M06: INV-PROV-1 part 2 (reconcile-before-retry, router refuses failover while `unknown`, adapter lookup capability matrix Q33). Table name `unmatched_deposits`.
  - FE-M07: H9 already fixed the minimal relay; M07 completes (status columns, replay, ordering).
  - FE-M08: add external statement scopes for M12/M13.
  - FE-M09: split into M09a and M09b headings; M09a is the gate.
  - FE-M10: Auditor read-only UI; permission-aware nav from M09a.
  - FE-M11: INV-AGIO-1 enforcement, narrow ingest endpoint, AT-M11-07/-09.
  - FE-QA: add NFR subsection (section 8), regression harness, Guest regression AT-QA-08.
- Section 6 gates: G3 renamed "Security and privacy review"; NEW G4 "Legal and regulatory counsel" (required before M12 custody activation where licensing applies, M13, M14, and any Travel Rule/AML decision). Add rows for M09a (G3), M12 (G1, G2, G4), M13 (G1, G2, G3, G4), M14 (G3, G4). Production activation rule unchanged plus G4.
- Section 7 risk register: add R13..R20 (12.4).
- Section 8 dependency summary: replace ASCII diagram with a valid Mermaid flowchart (11 of this plan, diagram R-1).
- Section 9: replace with `## 9. Decisions register` = 9.1 Decided (D-01..D-16) and 9.2 Open questions (Q1..Q33 minus Q6, Q15) using the full table in section 9 of this plan. Keep old Q numbers.
- Section 10 next steps: update: "User reviews documents, signs the sign-off block, answers or defers open questions, approves H1..H9 individually, then FE-M09a".
- NEW section 11 Traceability (section 10 of this plan). NEW section 12 Sign-off: the owner sign-off block (12.5) and the final STOP statement (the last lines of the file).
- Appendix A: add objectives 20 to 25 (table in 12.6). Appendix B: rewrite as the Defect -> Milestone -> Acceptance table covering all 57 findings (= Traceability); keep it as a pointer to section 11 to avoid duplication (single source of truth is section 11). Update the old rows: activity log -> H8 + M03, outbox -> H9 + M07, races -> H7 + M04.

### 5.2 FE-M00.1 (Roadmap section 4): items H1 to H9

Intro text: purpose; "not part of FE-M00 and not started"; "each item needs separate written owner approval"; "Hotfix IDs have no dash, finding IDs do"; "none of these is a new financial operation (INV-GATE-1) because each corrects existing behaviour"; "none adds a table or changes a financial architecture"; "none touches Guest Exchange files (INV-GUEST-1)". Each item uses the eight-field layout (compact table form allowed, with the eight labels as columns or as bullet list).

| ID | Finding | Fix (minimal, non-financial-architecture) | Files | Behaviour change a user would notice | Tests |
|---|---|---|---|---|---|
| H1 | C-1 | Replace `normalize()` so trailing zeros are stripped only after a decimal point | `app/Services/WalletLedgerService.php:216-219` | Sell exchange debits use the full amount. Existing under-debited requests: Q14 | AT-H1-01, AT-H1-02 |
| H2 | C-2 | Remove random drift. No source rate: keep previous rate, mark currency stale, raise alert (default pending Q21) | `app/Services/ExchangeRateService.php:78-84` | Rates stop wandering for currencies without a source | AT-H2-01, AT-H2-02 |
| H3 | H-7 | Replace `ltrim` with prefix removal | `app/Http/Middleware/VerifyProviderWebhook.php:111` | Valid signatures starting with characters in `sha256=` are accepted | AT-H3-01 |
| H4 | H-4 | Block currency delete when referenced (409) | `app/Http/Controllers/Api/Admin/CurrencyController.php:69-76` | Admin gets 409 instead of cascade | AT-H4-01, AT-H4-02 |
| H5 | H-6, H-7 | Reject unsigned Tatum and provider webhooks unless `APP_ENV` is exactly `local` or `testing` | `app/Http/Controllers/Webhooks/TatumWebhookController.php:149-156`, `VerifyProviderWebhook.php:48-58` | Staging without a secret stops accepting unsigned calls | AT-H5-01 |
| H6 | H-11 | Owner rotates every committed secret and purges history; secrets removed from `docs/security_issues.md`. Operational action by the owner; the agent does not perform it | `.env.docker`, `docker-compose.yml`, `docs/security_issues.md` | Redeploy with new secrets; history rewrite affects clones | AT-H6-01, AT-H6-02 |
| **H7** | H-1 | **Request-row concurrency.** In each state-changing method, open the transaction first, re-read the request row with `lockForUpdate()`, re-check the status on the locked row (compare-and-set), then act. Bulk actions: lock and re-check each item; a failing item uses a nested transaction (savepoint) so it cannot abort the outer PostgreSQL transaction, and its error is reported as today. Same messages and HTTP codes. No new table, no balance logic change | `app/Http/Controllers/Api/Admin/DepositRequestController.php` (`confirm`:96-102, `reject`:150, `bulkAction`:194), `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` (`approve`:99-105, `markProcessing`:164, `complete`:197, `reject`:229-235, `bulkAction`:305-308). **Excluded: `ExchangeService` and `Admin/ExchangeRequestController` = GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION** (they also approve guest-linked `exchange_requests`; E1) | Second of two concurrent identical actions now fails with the same validation message instead of double-applying. In bulk, one bad item no longer aborts the rest | AT-H7-01..AT-H7-05 |
| **H8** | H-12 | **Activity-log PII.** Replace `logFillable()` with an explicit allow-list (`logOnly([...])`) on `User` (exclude `password`, `two_factor_secret`, `remember_token`, `phone`, `address`, `email` replaced by a hashed or masked marker), `WithdrawRequest` (exclude `withdrawal_address`, `withdrawal_details`, `note`), `DepositRequest` (exclude `transaction_hash` is allowed; exclude free text). `ActivityLogController` masks keys `password`, `two_factor_secret`, `remember_token` and any value matching an address pattern in `properties` at read time. No row is edited or deleted: existing-row scrub stays under Q13 | `app/Models/User.php:78-80`, `app/Models/WithdrawRequest.php:45-49`, `app/Models/DepositRequest.php:37-41`, `app/Http/Controllers/Api/Admin/ActivityLogController.php` | New log rows no longer contain credentials or addresses; admins see masked values in old rows | AT-H8-01..AT-H8-04 |
| **H9** | H-10 | **Outbox relay.** One transaction selects with `FOR UPDATE SKIP LOCKED` and holds the lock until after publish and mark; increment `attempts` only on failure; handle ACK/NACK per row (on a batch failure retry rows individually, so one NACK no longer fails 100); rows at the attempt cap are not skipped silently: raise `OperatorAlert` once per row and keep `last_error`. No schema change, no new event types, no status column (those stay in M07) | `app/Console/Commands/PublishOutboxEvents.php:25-32,55-76`, `routes/console.php:84-87`, `app/Services/OutboxPublisherService.php:121-124` | Fewer duplicate events; stuck rows now alert. First run after deploy may alert for existing rows with `attempts >= 5` (pre-count query below) | AT-H9-01..AT-H9-04 |

Eight-field details for H7, H8, H9 (the roadmap editor expands the same eight labels):
- **H7 current status**: NEEDS_REFACTORING (E1; races not executed: NEEDS_VERIFICATION). **Target**: exactly-once state transition per request under concurrency. **Reuse**: `WalletLedgerService` (unchanged), existing `DB::transaction`, Eloquent `lockForUpdate`. **Required changes**: as above. **Dependencies**: none. **Risks**: deadlock if lock order differs (lock request row first, wallet row second, everywhere); changed bulk semantics (partial success was already possible); GX-1 not touched so legacy guest approvals stay as is until authorized. **Tests/acceptance**: AT-H7-01 (stale-instance double approve: two model instances loaded before either call; second call must fail; exactly one debit and one `wallet_transactions` row), AT-H7-02 (double confirm: one credit), AT-H7-03 (approve then reject with stale instance: no double refund), AT-H7-04 (bulk with one failing item: others applied, outer transaction not aborted; PostgreSQL), AT-H7-05 (guest regression: `GuestLiveOrderTest` green and a smoke test that the guest manual exchange approve path via `ExchangeService` is byte-for-byte unchanged: file hash of `ExchangeService.php` and `Admin/ExchangeRequestController.php` unchanged). A real parallel-connection race test is AT-M04-11 (needs the FE-QA harness). **Approval**: owner written approval; reviewer who did not write the code (G2-lite); G1 not required.
- **H8 current status**: NEEDS_REFACTORING (code V, rows NV). **Target**: no credentials or addresses in `activity_log`. **Reuse**: Spatie `LogOptions`, existing controller. **Changes**: above. **Dependencies**: none. **Risks**: loss of audit detail on user changes (mitigated by allow-list that keeps `status`, `kyc_status`, `account_type` changes); old rows remain until Q13. **Tests**: AT-H8-01 (create and update `User` including password and 2FA secret: `activity_log.properties` contains none of the excluded keys), AT-H8-02 (withdraw/deposit create and update: no address/details/note), AT-H8-03 (read endpoint masks excluded keys in pre-existing rows seeded by the test), AT-H8-04 (owner-run read-only count recorded in the milestone note). Read-only query for the owner, NOT run by the agent: `SELECT count(*) AS total, count(*) FILTER (WHERE properties::text ~* '(password|two_factor_secret|remember_token)') AS credential_rows FROM activity_log WHERE subject_type = 'App\Models\User';` (column types NEEDS_VERIFICATION). **Approval**: owner; G3 (security and privacy) for the allow-list contents; Q13 for any row scrub.
- **H9 current status**: NEEDS_REFACTORING (E3, V). **Target**: no concurrent double publish, accurate attempt counts, no silent dead rows. **Reuse**: `PublishOutboxEvents`, `OutboxPublisherService`, `OperatorAlert`. **Changes**: above. **Dependencies**: none. **Risks**: per-row publish lowers throughput (batch size 100 per minute today); duplicate publication remains possible after a crash between ACK and mark, so consumers must dedupe (Python inbox does, NEEDS_VERIFICATION). **Tests**: AT-H9-01 (two relays on the same rows never publish one row twice, PostgreSQL, two connections), AT-H9-02 (success does not increment `attempts`; failure does), AT-H9-03 (row at cap raises one alert and stays queryable; not selected until the owner resets), AT-H9-04 (mixed ACK/NACK: ACKed rows marked published, NACKed rows counted). Pre-count query for the owner: `SELECT count(*) FROM outbox_events WHERE published_at IS NULL AND attempts >= 5;`. **Approval**: owner; G3 reviewer for alert content (no PII).

Closing text for section 4: "Approval of H1..H9 is per item. H6 is performed by the owner. H7 and H8 do not include the GX-1 exchange path or the existing-row scrub."

### 5.3 Default text for the mandatory per-milestone line

`Protected module constraint (Guest Exchange): this milestone does not modify, refactor, replace or extend Guest Exchange (INV-GUEST-1). Shared files it touches: <list or "none">. Changes to shared files are behaviour-preserving for guest flows. Regression: <AT ids>. Anything beyond that REQUIRES EXPLICIT OWNER AUTHORIZATION (<GX id or "none proposed">).`

Per-milestone fill-ins:

| Milestone | Shared files touched | Regression AT | GX |
|---|---|---|---|
| FE-M00.1 | H7: none of the guest files; shares `WalletLedgerService` only (H1) | AT-H7-05 | GX-1 (excluded) |
| FE-M01 | `currencies`, `asset_networks` additive columns; `FeeCalculator` untouched | AT-M01-10 | GX-5 |
| FE-M02 | ledger tables, `WalletLedgerService`, `OrderService` ledger legs (guest orders have `user_id NULL` and no ledger legs: keep) | AT-M02-14 | none proposed |
| FE-M03 | `activity_log`, audit writer | AT-QA-08 | none |
| FE-M04 | `balance_holds`, request controllers; ExchangeService part = GX-1 | AT-M04-14 | GX-1 |
| FE-M05 | `ProvisionDepositAddress`, `OrderService::createFromQuote`, `provider_executions` | AT-PROV-07 | GX-2 |
| FE-M06 | adapters, `LiquidityRouter`, webhooks | AT-M06-14 | GX-2 |
| FE-M07 | outbox | AT-QA-08 | none |
| FE-M08 | reconciliation services | AT-QA-08 | none |
| FE-M09a/b | `/admin/*` routes, permissions | AT-M09a-14 | none (admin guest-document review is only re-permissioned, GX-4 if behaviour changes) |
| FE-M10 | frontend admin pages | AT-QA-08 | none |
| FE-M11 | internal API, Python repo | AT-QA-08 | none |
| FE-M12 | ledger, treasury tables | AT-M12-08 | none |
| FE-M13 | new tables and services only | AT-M13-10 | GX-3 |
| FE-M14 | `ScreeningService`, `ComplianceController`; guest caps untouched | AT-M14-09 | GX-4 |
| FE-QA | harness, CI | AT-QA-08 | none |

### 5.4 Architecture document structure

Existing sections 1 to 13 keep their numbers. Edits per section (use `rev2-evidence.md` E12 list X1..X21 as the contradiction list):

- Top: Revision log; section 1.1 Protected modules (new subsection); section 1.2 "Invariants at a glance" (12 rows, pointer to 14).
- 2.3 defects list: add D14 (H-17 provider ambiguity), D15 (H-18 pooled assets), D16 (H-19 screening stub), D17 (M-21 hold hazard).
- 4.1.1: rewrite (6.1). Contract normalisation per network family (D-16): remove `lower(contract_address)` as universal.
- 4.2: remove `reserved_funds`; add `fx_clearing`, `rounding_adjustment`, `funds_in_transit`, `bank_mfs_clearing` pointers to section 15; state reservations post nothing.
- 4.3: rewrite (6.2). Delete the `frozen_balance` repurposing row and the `CHECK (frozen_balance ...)` guard text.
- 4.4: remove `workflow_steps`; add provider execution intent (6.3). Keep `next_check_at` polling.
- 4.7: governance with M09a minimum (7.1) as a hard gate; delete "Break-glass: Design only" ambiguity (stays design, in M09b).
- 4.12: add INV-PROV-1 state machine and diagram.
- 5 module map: add rows for treasury registry, MFS adapter, compliance, hold service.
- 6.1: fix wording per 6.2 and remove `workflow_steps`; 6.2: `unmatched_deposits`; 6.6: narrow ingest; add 6.8 Provider unknown-outcome flow (Mermaid) and 6.9 Hold lifecycle (Mermaid).
- 7: AGIO table gains an "Authority enforcement" row and the enforcement diagram.
- 9 table: Libraries row consistent with D-10 (Money wraps `brick/money`; frontend library remains Q7); add rows "New treasury registry table? Yes, `treasury_accounts` (new), because nothing equivalent exists".
- 10.1 rule 7: table list = section 12.2 of this plan. 10.2: reorder stages: 0 safety net; 1 hotfixes H1-H9; **2 governance minimum (M09a) hard gate**; 3 money type and registry; 4 ledger shadow; 5 DB enforcement; 6 reservation and workflow; 7 outbox and AGIO; 8 treasury, MFS, compliance; 9 monitoring and NFR. Remove the "Super Admin mapping" sentence (X11).
- 10.3: item 5 Asset identity expand (6.1); new item 8 pooled USDT reclass (6.1 S0-S5).
- 12: spot-verification: `app/Policies` VERIFIED absent.
- 13: replace with "Decisions": pointer to Roadmap section 9 and the list of OPEN questions that affect the architecture (Q2, Q3, Q4, Q5, Q7, Q9, Q10, Q12, Q21..Q33).
- NEW 14 Invariants and enforcement (section 3 table, plus enforcement owner and detector).
- NEW 15 Treasury and custody architecture (6.5).
- NEW 16 BDT/MFS settlement architecture (6.6).
- NEW 17 Fraud, AML and compliance architecture (6.7).
- NEW 18 Non-functional targets, resilience and recovery (section 8).

### 5.5 Audit document additions

- Top: Revision log. New 0.1 Protected modules. Section 7.2 add pooled-balance detail (E5). 7.3/7.4: holds model (E6). 7.11: step-up facts. 7.12: AGIO access facts and INV-AGIO-1 gap (E10). 7.13: backup/NFR facts (E11).
- New 7.15 Treasury and custody (current state, E5/E13 and M-25 facts, NEEDS_VERIFICATION list). New 7.16 BDT/MFS (E7). New 7.17 Fraud, AML, compliance (E8). New 7.18 Non-functional baseline (E11). New 7.19 Provider execution safety assessment (E4) with Mermaid sequence "current timeout then retry/failover path" (R-2 in section 11).
- Section 8: append rows 20 to 25 to the objective table: 20 Provider execution safety (MISSING/NEEDS_REFACTORING: row 6.17), 21 Treasury and custody (PARTIALLY_IMPLEMENTED, 12.x), 22 BDT/MFS settlement (MISSING: manual only), 23 Fraud, AML and compliance (PARTIALLY_IMPLEMENTED; screening stub), 24 Non-functional targets (MISSING), 25 AGIO non-authoritative enforcement (PARTIALLY_IMPLEMENTED). Add the sentence "Rows 20-25 were added by owner review 2026-11-16".
- Section 9 per 3.1. New 9.1 "Invariants and the findings they cover" (table INV -> findings).
- Section 11, 12 per 3.1.

### 5.6 Gap Analysis document additions

Per sections 4.1 to 4.3. New section 1 tables: `### M12 Treasury and custody`, `### M13 BDT/MFS settlement`, `### M14 Fraud, AML and compliance`, `### Non-functional targets (NFR)` inserted before `### Testing`. New entries in section 2 after M11 for M12, M13, M14 and in a new `### NFR` entry block after Observability. S-n shared blocks: add S-6 "Hold service" (6.2), S-7 "Provider execution intent" (6.3), S-8 "Treasury account registry" (6.5). Section 3 gets the 158 table and a "Changes since revision 1" table (+34 rows, 9.15 change).

### 5.7 Contradictions to resolve (correction 11) and the open-list rule

All 21 items X1..X21 in `rev2-evidence.md` E12 are fixed in the document named there. Also scan the whole text of all four documents (and the old section 9 question list) for sentences containing: "or drop", "or compute", "decision needed", "Q6", "Q15", "frozen_balance", "reserved_funds", "workflow_steps", "deposit_exceptions", "financial_audit_log", "lower(contract_address)", "may be pulled forward", "Super Admin mapping", "thin BCMath wrapper". Each hit is either removed (decided), reworded to point at a decided D-xx, or kept with an open Q-xx that appears in the register. "Open" items remaining in the text must each have: owner, options, recommendation, milestone blocked (register columns).


---

## 6. Design content the editors must reproduce (corrections 4 to 9)

### 6.1 Canonical asset identity and pooled USDT (correction 5)

**Entities and how they relate (reuse existing tables; no new `assets` table, D-08):**

| Concept | Table / column | Role | Change |
|---|---|---|---|
| Canonical asset | `currencies` row | One row = one asset. Its identity is `asset_key` | add `asset_key` (unique, nullable until backfill), `asset_type` (extend values to `fiat, native, token, stablecoin, wrapped, bridged`; existing `fiat/crypto/stablecoin` kept and mapped), `underlying_currency_id` (nullable self-FK, for wrapped/bridged), `legacy_pooled` (bool) |
| Network | `networks` | The chain | add canonical `code` (`BTC, ETH, TRON, BSC, POLYGON, SOLANA`), `family` (`bitcoin, evm, tron, solana`), keep `identifier` (`TRC20`...) as alias; add Bitcoin and Polygon rows (owner approval, G1) |
| Deployment of an asset on a network | `asset_networks` | Trusted metadata: contract, decimals, limits | add `contract_address_normalized`, `is_native` (bool); unique `(network_id, contract_address_normalized)` where not null; unique `(network_id)` where `is_native`; `decimals` is the single source of truth |
| Display symbol | `currencies.symbol` and `code` | Display and provider mapping only. NEVER an identity key | none |
| Balance | `wallets`, `ledger_accounts`, `wallet_transactions` | Keyed by `currency_id` = canonical asset | none structurally; after reclass they hold only canonical assets |

**`asset_key` format:** `fiat:<ISO code>` (for example `fiat:BDT`), `<NETWORK_CODE>:native` (for example `ETH:native`), `<NETWORK_CODE>:<normalized contract>` (for example `TRON:<base58 contract>`). This is the (network, normalized contract) uniqueness requirement, with the native sentinel `native` and `contract_address NULL`.

**Normalisation (D-16):** EVM family: lower-case hex with `0x`; if the input is mixed case it must pass EIP-55 checksum validation, otherwise reject. Tron and Solana: base58 is case-sensitive, store as given after base58 and length validation; never lower-case. Bitcoin: native only. Validation happens at the admin write path and in the backfill report; a failing row is listed, not changed.

**Native, wrapped, bridged:** native = the network's gas asset, no contract. Wrapped = token on the same network that represents another asset 1:1 by contract (WETH on Ethereum), `underlying_currency_id` points to the native asset. Bridged = token minted on another network by a bridge (for example a bridged USDC variant), `underlying_currency_id` points to the origin-chain asset, `asset_type = bridged`. All three are distinct canonical assets with their own `asset_key`; they are never fungible with their underlying (INV-ASSET-2). Whether the platform supports wrapped or bridged assets at all is Q23.

**Decimals source of truth:** `asset_networks.decimals`. `currencies.decimal_places` becomes a display hint, checked equal on write (mismatch is a validation error). Webhook or provider decimals never override it (INV-ASSET-3). Raw on-chain integer units are stored with the deposit (M06) so precision is never lost.

**Mapping from existing data:**

| Existing | Becomes |
|---|---|
| `currencies` live-synced rows `USDT-TRC20`, `USDT-ERC20` (`source = live`) | canonical assets. `asset_key` derived from the network suffix plus the contract from `asset_networks` or the provider; rows with no resolvable contract go to a manual mapping list |
| `currencies` classic `USDT` row with several `asset_networks` rows | `legacy_pooled = true`; not a canonical asset. It is the "legacy pooled bucket" (below). New deposits into it are blocked after S3 |
| `asset_networks(currency_id, network_id, contract_address, decimals)` | trusted deployment metadata; each classic `(currency, network)` pair that has real funds gets a canonical per-network currency row (reusing the live-synced row when one exists) |
| `networks.identifier` (`TRC20`), scanner canonical (`TRON`), `blockchain_deposits.network_identifier` (free string) | canonical `networks.code`; a mapping function used by every writer; free strings validated against it |
| `currencies.type` (`fiat/crypto/stablecoin`) | `asset_type`: `fiat`->`fiat`, `stablecoin`->`stablecoin`, `crypto` with `asset_networks.contract_address` -> `token`, without -> `native` |

**Pooled USDT resolution (correction 5, "resolve pooled USDT balances"):**

- **Rule:** after migration every balance is keyed by a canonical asset id. A pooled balance is never silently assigned.
- **Attribution evidence order:** (1) `deposit_requests.wallet_address_id -> wallet_addresses.network_id`; (2) `blockchain_deposits.network_identifier` for the user's order-linked deposits; (3) `wallet_transactions` reference types; (4) `withdraw_requests.withdrawal_details` network, as a negative signal only. What remains unattributed is the **unattributed remainder**.
- **Journals:** reclass is one approved journal per user and asset: debit the legacy pooled customer account, credit the canonical per-network customer account, same amount, reference type `asset_reclass`. Never an update of a balance or a posted row. Needs M02 (authoritative ledger), M09a and M09b (maker-checker) and G1/G2.
- **Unattributed remainder (owner decision Q22):** option (a) assign to a default network chosen by the owner and notify users; option (b) keep the remainder in the legacy pooled bucket (non-tradable, withdrawable only to a network the owner has proven treasury cover for), reconciled in aggregate against the sum of the network treasury accounts, and let the user elect a network at next withdrawal; option (c) refuse withdrawals until the user elects. Recommendation: (b) as an interim, with an owner-set sunset date. The legacy pooled bucket is the only named exception to INV-ASSET-2 and is monitored by the verifier (aggregate treasury >= aggregate liability).
- **Staged, non-destructive migration:** S0 read-only audit queries (duplicate contracts, `code` collisions after 30-char truncation, number of pooled wallets and total per asset, attribution coverage); S1 expand (nullable columns, no constraints); S2 backfill `asset_key` and normalized contract, list ambiguous rows; S3 add unique indexes (`NOT VALID` first, validate after the audit is clean) and block new deposits into `legacy_pooled`; S4 shadow attribution report written to `reconciliation_items`; S5 approved reclass journals in batches; contract step (removing the legacy bucket) only by later owner decision. No row is dropped or renamed at any stage.
- **Guest Exchange:** additive columns only. Guest quotes keep using the same currency rows and codes. Renaming codes or deactivating live-synced rows is GX-5 (REQUIRES EXPLICIT OWNER AUTHORIZATION), not proposed.

Diagram R-7 (ER) in section 11.

### 6.2 Balance holds: off-ledger encumbrances (correction 6, D-01, D-02, D-07)

**Decision:** a hold is an OFF-LEDGER ENCUMBRANCE. Reserving posts nothing. Evidence for this reading: `LedgerService::placeHold` docblock "Does not affect the posting history" (`app/Services/LedgerService.php:153`), `computeAvailableBalance = computeBalance - computeHeldAmount` (`app/Models/LedgerAccount.php:98-112`). The ledger posts once, at settlement.

**Definitions** (per customer account and canonical asset):
- `L` = balance from postings (the ledger customer account). Until `fintech.ledger.authoritative` is on, `L` is read from `wallets.balance` and the verifier compares both.
- For hold `i`: `amount_i`, `consumed_i`, `released_i`, with `remaining_i = amount_i - consumed_i - released_i`.
- `H = sum(remaining_i)` over holds with status `active` or `partially_consumed`.
- `Available = L - H`. `Reserved = H` (computed, never stored; `wallets.frozen_balance` is neither read nor written, D-01, closes Q15).

**Operations** (all in one DB transaction; lock order: request row, wallet row, hold rows):
- Reserve `a`: require `a <= Available`; insert hold. Effect: `H += a`, `Available -= a`. No journal.
- Settle `s <= remaining_i` (partial or full): post ONE journal entry for `s` AND `consumed_i += s` in the same transaction. Effect: `L -= s`, `H -= s`, so `Available` is unchanged by settlement (it was reduced once, at reserve).
- Release `r <= remaining_i` (reject, cancel, expiry): `released_i += r`. Effect: `H -= r`, `Available += r`. No journal.
- Terminal when `consumed_i + released_i = amount_i`: `consumed`, `released` or `expired`. Any later settle or release is rejected.
- A settlement that has no hold (for example an admin-approved adjustment) is allowed only if `s <= Available` and posts directly.

**Invariants:** INV-HOLD-1 (no journal at reserve), INV-HOLD-2 (`Available = L - H`; settle posts and consumes atomically, so never reduced twice), INV-HOLD-3 (`0 <= consumed + released <= amount`).

**Worked example** (asset USDT, `L = 1000`):

| Step | Action | L | H | Available | Journal |
|---|---|---|---|---|---|
| 0 | start | 1000 | 0 | 1000 | none |
| 1 | reserve 300 for a withdrawal | 1000 | 300 | 700 | none |
| 2 | partial settle 120 (payout sent) | 880 | 180 | 700 | one entry, 120 |
| 3 | release remaining 180 (request closed) | 880 | 0 | 880 | none |

Check: total reduction of Available over the lifecycle equals the settled amount (1000 - 880 = 120). The wrong sequence (post 120 but leave the hold at 300) gives `Available = 880 - 300 = 580`, a double reduction of 120; INV-HOLD-2 plus the atomic `HoldService::settle` makes it impossible, and the verifier flags it as a break.

**Existing components reused:** `balance_holds`, `LedgerService::placeHold/releaseHold/consumeHold` (extended, not replaced), `LedgerAccount::computeHeldAmount/computeAvailableBalance`, `WalletLedgerService`. **Schema additions (expand only):** `balance_holds.consumed_amount`, `released_amount` (`decimal(30,8)` default 0), `purpose`, `expires_at`, status values add `partially_consumed` and `expired`, unique `(reference_type, reference_id, purpose)`, CHECKs for INV-HOLD-3. **API:** `WalletResource` returns strings `total`, `reserved`, `available`.

Text alignment required in the documents (X1, X2, X3, X17): remove every "cached projection of holds", "frozen_balance", "reserved_funds" and "hold entries must be ledger-backed" phrase. FE-M02 says "settlement postings are ledger-backed; reservations are not posted".

Diagram R-5 (state machine) in section 11.

### 6.3 Provider execution safety (correction 4, INV-PROV-1)

**Assessment to state in the Audit (7.19) with evidence from `rev2-evidence.md` E4:** (1) quoted orders cannot fail over: `resolveProviderForOrder` returns null for a non-routable selected provider and `ProvisionDepositAddress` returns for manual review; (2) the unsafe path is retry after an ambiguous create: no local intent row and no client reference exist before `createExecution`, so a timeout after the provider created the transaction is followed by a second create; (3) orders without a quote selection fall back to the first routable provider (`ProvisionDepositAddress.php:78`, `LiquidityRouter.php:366`), so a retry after the first provider's breaker opens can reach a different provider while the first may hold a live execution; (4) `LiquidityRouter::executeOrder` wraps the call in a DB transaction and has no production caller found; (5) `ExecuteProviderOrder` ignores unknown statuses and `ChangeNowProvider` maps unknown statuses to `pending`. Reproduction was not executed (NEEDS_VERIFICATION).

**Target design (reuse `provider_executions`; no new table, no `workflow_steps`, X8):**
1. Before any create call, in its own committed transaction, insert a `provider_executions` row with `intent_state = intent`, a generated `client_reference` (UUID), `provider_id`, `order_id`. Unique `(provider_id, client_reference)` and unique `(order_id, provider_id, attempt)`.
2. Call `createExecution`, passing `client_reference` to the provider wherever its API accepts an external or client id. Whether each provider supports that: Q33, NEEDS_VERIFICATION per adapter.
3. Outcomes: definitive success (valid id returned) -> `submitted`; definitive rejection (4xx other than 429, `ProviderFatalException`) -> `failed_definite`; ANY other outcome (timeout, connection reset, 5xx, 429 after send, unparseable body, missing id, exception after the HTTP call) -> `unknown`.
4. `unknown` blocks both a second create on that provider and any routing to another provider. A job `ReconcileProviderExecution` queries the ORIGINAL provider by `client_reference` (new optional adapter method `findExecutionByClientReference`) with bounded backoff: found -> adopt provider id and continue; provider authoritatively reports "not found" after the provider's documented visibility delay -> `failed_safe`; cannot answer -> `ReconciliationCase` for a human with permission `provider.execution.resolve`.
5. Only from `failed_safe` may a retry happen, first on the SAME provider with the same `client_reference`. Failover to a different provider requires `failed_safe` or `cancelled_at_original` AND, for an order that already has a customer deposit, an explicit human decision (existing rule in `LiquidityRouter` docblock, "explicit recovery flow required").
6. Where an adapter cannot look up by client reference (capability flag false), the weaker lookup (destination address, amount, time window) produces a candidate only; a human confirms. No automatic retry.
7. Status polling: unknown provider statuses go to `reconciliation_required` in every adapter (fix `ChangeNowProvider` default, `ExecuteProviderOrder` default branch opens a case).

**Guest Exchange interplay (read-only):** guest live orders pass through the same job. Normal responses behave identically. The only difference is the ambiguous-outcome path (retry or failover versus reconcile). Under flag `fintech.provider.reconcile_first` the default scope excludes orders with `user_id IS NULL` until the owner authorizes it (GX-2, REQUIRES EXPLICIT OWNER AUTHORIZATION). AT-PROV-07 proves guest creation, deposit address display and limits are unchanged.

**Split across milestones:** FE-M05 adds the intent row, `client_reference`, `unknown` state and sweeper-driven (not self-requeue) retry limits. FE-M06 adds adapter lookup, the reconcile job, router refusal and the case workflow.

**Tests (AT-PROV-01..08):** see section 10, including the mandatory fault-injection "timeout then failover double-execution" test (AT-PROV-04): fake provider A accepts the create but its response is delayed past the client timeout; assert that exactly one execution exists at provider A, no create call reaches provider B, the order state is `unknown` then adopts A's execution after reconcile.

Diagrams R-2, R-3, R-4 in section 11.

### 6.4 AGIO enforcement (correction 12, INV-AGIO-1)

Statement: AGIO may detect, investigate and propose cases. It never modifies balances, posts journals or approves transactions. Enforcement stack (all five required): (1) no Laravel DB credential or role for AGIO (Python holds only its own database URL; `P:app/core/config.py:27`); (2) API: GET-only internal group plus one ingest endpoint that can only insert a `reconciliation_cases` row of type `agio_finding` and attach evidence hashes; Laravel recomputes the hashes; (3) identity: dedicated non-`users` principal (or a `users` row with no role and no permission except `internal.read`, `findings.create`), expiring token, token ability enforced by middleware (today it is not on ordinary routes, M-22); the credential holds no `approval.*`, `adjustment.*`, `ledger.*`, `wallet.*` permission; (4) broker: the AGIO RabbitMQ user is consume-only on `agio.investigation` (publisher permissions for money exchanges absent; NEEDS_VERIFICATION of today's broker permissions); (5) tests: route-introspection test that every route reachable with the AGIO credential is GET or the ingest route, a negative test per write route family returns 403, and the Python repo contains no Laravel write client (static grep test). Acceptance: AT-M09a-11, AT-M11-07, AT-M11-09. Diagram R-10.

### 6.5 Treasury and custody architecture (correction 7; Architecture section 15, Roadmap FE-M12)

**Scope of the section.** Seven balance classes, each with owner, ledger mapping, source of truth, reconciliation and approval:

| Class | Meaning | Sub-ledger / source of truth | Ledger account (PROPOSAL, needs accountant review, G1) | Reconciled against | Owner role | Approval |
|---|---|---|---|---|---|---|
| Customer liabilities | what the platform owes customers, per canonical asset | `wallets` + `wallet_transactions` (projection), later ledger | `customer_liability` (existing) per user and asset; control account per asset | sum of wallets; proof-of-reserves (below) | Finance Admin | G1 |
| Provider balances | prefunded or receivable balances at liquidity providers | `provider_accounts` (writers NEEDS_VERIFICATION) | `provider_receivable` / `provider_payable` (existing) | provider balance API or statement | Treasury Operator | G1, G2 |
| Treasury wallets hot/warm/cold | platform-controlled on-chain funds | `treasury_accounts` (new registry: kind, network, address, custodian, signer policy) | `platform_treasury` per treasury account and asset | chain balance query (independent source), custodian statement | Treasury Operator, approver Finance Admin | G2, G4 where licensing applies |
| Bank and MFS balances | fiat settlement accounts (BDT etc.) | `treasury_accounts` kind `bank` / `mfs` + `external_statements` | `bank_mfs_clearing` (new account type) per account | bank or MFS statement lines | Finance Admin | G1, G2 |
| Funds in transit | value sent but not yet confirmed at the destination (sweeps, payouts, MFS in flight) | in-transit rows tied to a journal and a reference | `funds_in_transit` (new account type) | confirmation within SLA; aged items open cases | Treasury Operator | G1 |
| Settlement receivables and payables | amounts owed by or to providers and MFS operators | provider and MFS settlement records | `provider_receivable`, `provider_payable`, new `settlement_receivable` if accountant requires | settlement statements | Finance Admin | G1, G2 |
| Suspense | unmatched or unexplained funds | `suspense` account (exists); `unmatched_deposits` evidence | `suspense` (existing) per asset | cases; maximum age SLA | Reconciliation Operator, closure by Finance | G1 |

**Rules.** (R1) Customer liability per asset is always covered by treasury plus provider-held assets plus recorded in-transit, as a MONITORED proof-of-reserves check (alert and case on shortfall, never an auto-correction). (R2) Every treasury movement is a journal entry linked to a reference, an on-chain hash or statement line, and an approval; hot-to-cold and cold-to-hot sweeps need maker-checker (M09b). (R3) Sub-ledger to general-ledger control: wallets total per asset equals the customer liability control account, checked daily. (R4) External statement reconciliation is the M08 `external_statements` and `external_statement_lines` tables (immutable, source file hash) with per-asset tolerances; breaks become cases. (R5) Key custody (who holds keys, signing policy, custodian) is NOT known from the code (NEEDS_VERIFICATION, Q31); the design does not assume it. (R6) The documents never assert the custodial status of the business; Q2 and Q17 (legal) own that. (R7) No new service; new table `treasury_accounts` only because nothing equivalent exists (the existing `wallet_addresses` holds customer deposit addresses, V).

**Proposed chart-of-accounts mapping per event (needs human accounting review, G1):** customer deposit confirmed: Dr treasury or `funds_in_transit`, Cr `customer_liability`. Swap leg: as in M02 posting design with `fx_clearing`. Withdrawal settled at broadcast: Dr `customer_liability`, Cr `platform_treasury`. `funds_in_transit` is used for movements between the platform's own accounts (hot to cold sweeps, MFS float transfers): Dr `funds_in_transit`, Cr source account at send; Dr destination account, Cr `funds_in_transit` at confirmation. Provider prefund: Dr `provider_receivable`, Cr treasury. MFS collection: Dr `bank_mfs_clearing`, Cr `customer_liability`. MFS settlement received at bank: Dr bank, Cr `bank_mfs_clearing`. Unmatched deposit: Dr treasury, Cr `suspense`. Fees: `fee_revenue`, `network_expense`. These are proposals; no posting design is final until G1.

**Existing components reused:** `ledger_accounts`, `journal_entries`, `ledger_postings` (account helpers at `app/Services/LedgerService.php:217-269`), `LedgerAccount::findOrCreateFor`, `ReconciliationService`, `reconciliation_*`, `recovery_actions`, `provider_accounts`, `wallet_addresses`, `OperatorAlert`, `TatumBlockchainScanner` (independent chain read, with the fixes of M06).

Diagram R-8 in section 11.

### 6.6 BDT/MFS settlement scope (correction 8; Architecture section 16, Roadmap FE-M13)

**Verified current state (`rev2-evidence.md` E7):** no MFS API integration. bKash and Nagad exist as static merchant numbers, proof upload and manual admin approval; Rocket is not referenced. Which providers will be integrated, directly or through an aggregator, is Q24; until answered every adapter name below is a placeholder (NEEDS_VERIFICATION).

**Scope items (each carries the eight fields in the documents):**
1. **Provider adapters.** `MfsProviderInterface` (collect, payout, status by our reference, refund, statement fetch) with one adapter per provider or aggregator, modelled on `app/Contracts/LiquidityProviderInterface.php` and `ProviderAdapterFactory`. HTTP timeouts and breaker follow M06. Credentials in environment only. New code under `app/Domain/Settlement/Mfs/`, no change to `Exchange/Providers/*`.
2. **Transaction references.** Our `client_reference` (UUID) per attempt; the provider's transaction id stored as `provider_trx_id`; unique `(provider, provider_trx_id)` and unique `(provider, client_reference)`; a user-supplied TrxID is evidence to match, never credit (reuses the D-08/Q16 rule that crediting needs a verified amount).
3. **Idempotency.** Create and refund calls carry `client_reference`; webhook events dedupe through the existing `webhook_events (provider_id, provider_event_id)`; the HTTP layer uses the M05 `idempotency_keys`; ambiguous outcomes follow INV-PROV-1 (status `unknown`, query the original provider first).
4. **Status state machine.** `initiated -> pending_provider -> confirmed -> settled`; side paths `failed`, `expired`, `unknown`, `reversal_requested -> reversed`. Allowed transitions only through a service with row lock and an append-only `mfs_events` row; terminal states immutable (same pattern as `OrderService::transition`). Diagram R-9.
5. **Reversals.** Provider refund call plus a reversing ledger entry through `LedgerService::reverse()`; approval by maker-checker above a threshold (M09b); refund evidence stored; a reversal never edits history.
6. **Settlement matching.** Provider settlement file or API lines are imported into `external_statements` and matched to `mfs_transactions` by `provider_trx_id` and amount; bank credit lines are matched to settlement batches; unmatched items go to `suspense` and cases; tolerance and fee rules per provider (Q25).
7. **Outage recovery.** Per-provider breaker; pending items are polled by a scheduler sweep (not self-requeue); the existing manual proof-upload flow remains available as fallback and is NOT removed or changed; backlog replay by idempotent re-query; incident runbook; status page note.
8. **Reuse.** `payment_methods`, `exchange_requests` (read-only link; GX-3 forbids changing it), `webhook_events`, `VerifyProviderWebhook`, `ProcessWebhookEvent`, `reconciliation_*`, `recovery_actions`, `OperatorAlert`.

New tables (justified, nothing equivalent exists): `mfs_transactions`, `mfs_events`. Guest Exchange: the legacy guest flow uses `payment_methods` and `exchange_requests`; M13 adds nothing to them (GX-3).

### 6.7 Fraud, AML and compliance scope (correction 9; Architecture section 17, Roadmap FE-M14)

**Boundary.** This scope is separate from M09 (access control) and M11 (AGIO). AGIO proposes `agio_finding` cases; a compliance officer triages them; AGIO never decides, never files, never blocks. No legal conclusion is asserted anywhere in these documents. Every item marked LEGAL is a legal or business decision that needs counsel (G4) and, where relevant, the licensing answer of Q17.

| Item | Current status (evidence) | Target behaviour | Legal/business decision | Reuse | Milestone gate |
|---|---|---|---|---|---|
| KYC | PARTIALLY_IMPLEMENTED: `KycController`, `Admin/KycController` (`approve`/`reject`, `kyc_status`), `ProcessKycDocument`; no tests found | document review workflow with audit, maker-checker for overrides, tiers drive limits | LEGAL: which documents, tiers, retention (Q10, Q26) | `KycDocument`, `JurisdictionService::assertKycLevel` | M14, G4 |
| Sanctions and address screening | MISSING in effect: `ScreeningService` stub returns `clear` (`app/Services/ScreeningService.php:162-167`) | real screening adapter; FAIL CLOSED: in production a stub or an unavailable provider results in `review_required`, never `clear`; results immutable | LEGAL: lists, vendor, jurisdictions (Q27) | `ScreeningResult`, `RiskCase`, `openRiskCase` | M14, G3, G4 |
| Transaction monitoring | MISSING | deterministic rules (velocity, structuring-like patterns, high-risk counterparties, first-large-withdrawal) producing `RiskCase`; thresholds are data owned by the compliance officer; shadow first | LEGAL/BUSINESS: thresholds and typologies | `RiskCase`, outbox events, M08 cases | M14, G4 |
| Travel Rule | MISSING; no code | capture and store originator/beneficiary data fields where applicable; transport protocol decided later | LEGAL: applicability, thresholds, jurisdictions (Q28). No design of the protocol until counsel answers | `withdraw_requests.withdrawal_details` (json) as capture point (NEEDS_VERIFICATION) | M14, G4 |
| Risk limits | PARTIALLY_IMPLEMENTED: `JurisdictionService::assertTransactionLimit`, currency daily limit columns; enforcement scope NEEDS_VERIFICATION | per user tier, asset, jurisdiction, velocity limits with hold-for-review above limit; changes under maker-checker | BUSINESS: limit values | `JurisdictionRule`, `currencies` limits | M14, G1 |
| Suspicious-activity escalation | PARTIALLY_IMPLEMENTED: `RiskCase` list/review/resolve (`Admin/ComplianceController`) | escalation levels, four-eyes closure, case notes immutable, external filing is performed by the designated officer outside the system; the system records the decision and evidence | LEGAL: filing duty, authority, timelines, tipping-off rules | `RiskCase`, `reconciliation_cases` pattern | M14, G4 |
| Evidence retention | MISSING (no policy; AGIO deletes at 90 days) | retention schedule per record class, legal hold flag, WORM-capable storage, erasure-versus-retention rule | LEGAL: periods per jurisdiction (Q10) | `financial_audit_entries`, AGIO evidence store | M14, M03, M11, G4 |

Guest Exchange: `CheckJurisdiction`, `GuestLimitService` caps and guest KYC document handling are not modified (GX-4). Compliance rules apply to registered users; any extension to guests REQUIRES EXPLICIT OWNER AUTHORIZATION.

Diagram R-12 in section 11.

---

## 7. M09a: mandatory minimum governance gate (correction 3)

### 7.1 FE-M09a specification (reproduce in the Roadmap, Architecture 4.7 and Gap 9.x)

**Hard gate (INV-GATE-1, D-04):** no new financial operation (definition in section 3) is enabled until M09a is enforced and G3 signed off. Enforced by: (1) roadmap start-gate item; (2) `config/fintech.php` boot check that refuses any financial-operation flag set to `true` while `fintech.governance.enforce` is false (AT-GATE-01); (3) CI test that lists the flags and asserts the dependency (AT-GATE-02). M09a itself may be built in parallel with M01 in shadow only.

**Minimum permission model.** Reuse `spatie/laravel-permission` (installed, 9 coarse permissions seeded, none enforced; `app/Policies` absent, V). Permission names `<domain>.<action>`. Minimum set (the roadmap lists them; the full catalogue completes in M09b): `wallet.view`, `wallet.adjust.request`, `wallet.freeze`, `deposit.view`, `deposit.confirm`, `withdrawal.view`, `withdrawal.approve`, `withdrawal.process`, `withdrawal.complete`, `withdrawal.reject`, `exchange.approve`, `order.recovery.execute`, `order.force_complete`, `reconciliation.view`, `reconciliation.resolve`, `provider.configure`, `provider.execution.resolve`, `asset.configure`, `currency.configure`, `webhook.retry`, `role.manage`, `user.admin.create`, `kyc.review`, `compliance.view`, `audit.read`, `ledger.view`, `report.view`, `internal.read`, `findings.create`.
Roles seeded (additive, none removed): Super Admin (no standing use; break-glass in M09b), Finance Admin, Treasury Operator, Compliance Officer, Reconciliation Operator, Withdrawal Approver, Auditor (read-only), Support Operator, Service Account (AGIO: `internal.read`, `findings.create` only). Existing admins are mapped to roles by an owner-approved mapping, never automatically to Super Admin (resolves X11).
Enforcement: every `/admin/*` route is classified in a generated table (`route -> permission`); `can:` middleware on each; unclassified routes DENY by default; the authorization matrix test fails when a new route is unclassified (AT-M09a-02). The flat `admin` gate stays as the outer layer.

**Read-only Auditor role.** Holds only `*.view`, `audit.read`, `ledger.view`, `report.view`, `compliance.view`. A middleware denies every non-safe HTTP method for a user whose only admin role is Auditor (defence in depth on top of permissions). PII fields are masked unless the owner approves otherwise (G3). No access to Horizon, secrets, webhook retry or file downloads of KYC documents unless granted. Auditor access itself is logged (AT-M09a-04).

**Step-up authentication (reuse existing 2FA, verified in E8).** Reuse `TwoFactorController::challenge` (`POST auth/2fa/challenge`, replay-protected TOTP) and `app/Services/Security/TwoFactor/*`. Add a server-side freshness marker (bound to the Sanctum token id, TTL 5 minutes, proposed, Q5) written when the challenge succeeds, and a `step-up` route middleware that returns 403 `STEP_UP_REQUIRED` when absent or stale. Applied to: wallet adjust, withdrawal approve/process/complete/reject and bulk, deposit confirm and bulk, exchange approve/complete, force-complete and recovery actions, reconciliation resolve, role and permission changes, admin creation, provider/asset/currency/network configuration, webhook retry. Admin accounts must have 2FA enabled to reach these routes (enrolment enforced; whether it is today: NEEDS_VERIFICATION). The `.agents/tasks/2fa-task` state is stale: `task.json` says `pending` while `features/FEAT-001..004.json` say `completed` and the code and three test files exist; their pass status is NEEDS_VERIFICATION. The two parallel TwoFactor service classes (`app/Services/TwoFactorService.php`, `app/Services/Security/TwoFactor/TwoFactorService.php`) and the `ProfileController` 2FA routes must be reconciled before reuse (NEEDS_VERIFICATION which is live).

**Also in M09a (minimum):** log role and permission changes to `activity_log` (full audit in M03); service-token expiry and ability enforcement for the AGIO identity (INV-AGIO-1, M-22); shadow mode (log would-deny, no denial) for two weeks before `fintech.governance.enforce` turns on; emergency recovery: an owner-held, environment-gated super-admin procedure documented in the runbook (not a code backdoor).

**Not in M09a (stays M09b):** maker-checker engine, thresholds and limits, segregation-of-duties rules, break-glass grants, quarterly access review report, full permission catalogue.

**Eight fields** (the documents expand): current status PARTIALLY_IMPLEMENTED for 9.15 and 9.12, MISSING for 9.3, 9.10; target above; reuse Spatie, `EnsureUserIsAdmin`, TwoFactor services; changes above; dependencies H8 (so audit rows are clean) and owner role mapping; risks admin lockout, UX friction on bulk actions, TOTP clock drift, Auditor needing data it cannot see; tests AT-M09a-01..14; approval G3 plus owner written sign-off of the role-to-person mapping (G1 for thresholds only in M09b).

**Guest Exchange:** admin routes for guest documents (`kyc/guest-documents`) are only re-permissioned with the same visible behaviour for authorized roles; any change in behaviour is GX-4.

Diagram R-11 in section 11.


---

## 8. Non-functional targets (correction 10): all values are PROPOSED and need owner approval (Q29)

Baseline for every target: NEEDS_VERIFICATION (nothing is measured today: only gauges exist in `app/Metrics/AppMetricsCollector.php`, no latency histogram, no SLO, no backup configuration found; `rev2-evidence.md` E11). Gap rows N.1..N.8 map one to one to NFR-01..NFR-08. Owner milestone: FE-QA. The targets are acceptance gates for production activation of M02, M04, M05, M07 (not for shadow runs).

| ID | Target | Proposed value | Measurement method | Acceptance test | Current state |
|---|---|---|---|---|---|
| NFR-01 | Transaction throughput | Sustained 10 order creations/s and 100 ledger journal postings/s for 30 min; peak 50 order creations/s for 5 min; zero lost or duplicated financial rows; error rate under 0.1% | k6 scripts (extend `tests/stress/scenarios/*.js`) against a staging copy with production-like data; correctness check after the run: trial balance zero, holds consistent, no duplicate references | AT-NFR-01 | NEEDS_VERIFICATION (scripts exist, results never recorded) |
| NFR-02 | API latency (server side, excluding provider calls) | Reads: p50 <= 150 ms, p95 <= 400 ms, p99 <= 1 s. Money writes: p50 <= 300 ms, p95 <= 800 ms, p99 <= 2 s. Quote endpoint (provider bound): p95 <= 3 s with the existing 8 s provider cap | Prometheus histogram `http_request_duration_seconds` by route class (new, FE-QA), 28-day window; load test confirms | AT-NFR-02 | NEEDS_VERIFICATION (no histogram) |
| NFR-03 | Queue and outbox lag | Horizon queue wait p95: `critical` <= 10 s, `high` <= 30 s, `default` <= 60 s. Oldest unpublished outbox row: warn at 120 s, page at 300 s. Reconciliation run starts within 5 min of schedule | Horizon metrics plus new gauges (oldest unpublished age, failed count); alert rules file (new); dead-man switch on each scheduled financial job | AT-NFR-03 | PARTIALLY_IMPLEMENTED (`config/horizon.php` waits configured, values NEEDS_VERIFICATION; no outbox lag metric) |
| NFR-04 | Availability | Customer API 99.9% monthly (about 43 min downtime); admin API 99.5%; planned maintenance announced 48 h ahead is excluded | External synthetic probe every 60 s on `/health` plus an authenticated read; monthly report; error budget policy | AT-NFR-04 | NEEDS_VERIFICATION (no SLO; only 2 jobs ping healthchecks.io) |
| NFR-05 | Recovery time objective (RTO) | Full service restored within 4 h of a declared disaster; database failover within 30 min where a promotable replica exists (compose shows two streaming replicas: topology NEEDS_VERIFICATION) | Timed restore and failover exercises (NFR-07, NFR-08); the measured time is recorded in `docs/fintech/reviews/` | AT-NFR-05 | MISSING |
| NFR-06 | Recovery point objective (RPO) | PostgreSQL: <= 5 min of committed data (continuous WAL archiving with point-in-time recovery). Redis and RabbitMQ: no financial fact depends on them; losses are rebuilt from PostgreSQL (outbox, workflow rows) | Archive lag metric; restore to a chosen timestamp and compare against the source (row counts, last journal id, trial balance) | AT-NFR-06 | MISSING (no backup or WAL archive configuration found) |
| NFR-07 | Backup restoration testing | Daily full backup plus continuous WAL; automated restore to an isolated instance weekly with integrity checks (row counts, trial balance zero, checksum of ledger postings); a timed full restore monthly checked against RTO; every migration preceded by a verified backup | Scheduled restore job and report; failure pages the on-call; backup age gauge | AT-NFR-07 | MISSING |
| NFR-08 | Disaster-recovery drills | Tabletop twice a year; full failover exercise once a year; game days for provider outage, broker loss, Redis flush and database restore, each with a written result and fixes tracked | Drill reports in `docs/fintech/reviews/`; open actions reviewed at G2 | AT-NFR-08 | MISSING |

Proposal notes: the throughput and latency values are starting points chosen to be tighter than the abuse limits in `app/Providers/AppServiceProvider.php` (user 600 req/min, admin 1000 req/min) so they are testable; the owner should replace them with business volumes. Hosting capabilities (managed PostgreSQL, PITR, multi-zone) decide whether RPO and RTO are reachable: Q30. Diagram R-13 (backup, restore and DR flow) in section 11.

---

## 9. Decisions register (correction 11)

Scan result: every previously "decided but still written as open" item is closed below. Only items with a real owner decision stay open. In each document, DECIDED items are stated as facts with the D-ID; OPEN items appear only as the Q-ID with the register columns.

### 9.1 DECIDED (16)

| ID | Decision | Source | Replaces / closes | Where applied |
|---|---|---|---|---|
| D-01 | Reserved funds are computed from active holds. `wallets.frozen_balance` is not used (neither read nor written) | Owner Q15 selection | Q15; removes the "cached projection or compute" alternative from FE-M04 and Architecture 4.3 | Roadmap FE-M04; Architecture 4.3, 6.1; Gap 4.1, 4.2 |
| D-02 | Holds are off-ledger encumbrances: no journal at reserve; one journal at settlement; `Available = L - H` | Owner correction 6; code evidence E6 | open ledger-vs-hold wording (X2, X3, X17) | Roadmap FE-M02, FE-M04; Architecture 4.2, 4.3 |
| D-03 | AGIO is non-authoritative (INV-AGIO-1) | Owner correction 12 | none | all four documents |
| D-04 | M09a is mandatory before any new financial operation (INV-GATE-1) | Owner correction 3 | "may be pulled forward" wording (X9, X10) | Roadmap 2, 3, 8; Architecture 10.2 |
| D-05 | Unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover (INV-PROV-1) | Owner correction 4 | none | all four documents |
| D-06 | Guest Exchange is protected (INV-GUEST-1); changes REQUIRE EXPLICIT OWNER AUTHORIZATION | Owner instruction | none | all four documents |
| D-07 | Reservations reuse `balance_holds`; no second reservation table | Owner "reuse" rule | none | FE-M04 |
| D-08 | Canonical asset = one `currencies` row per `asset_key`; `asset_networks` is its trusted metadata; wallets keep one row per user per canonical asset; network-specific tokens are distinct assets | Owner correction 5 | Q6 (wallet identity) | FE-M01, FE-M02; Architecture 4.1.1 |
| D-09 | Reuse `ledger_accounts`, `journal_entries`, `ledger_postings`, `outbox_events`, `brick/money`, `WalletLedgerService`, existing webhook and provider code. No parallel tables or services | Owner rule | none | all |
| D-10 | The PHP `Money` type wraps `brick/money` (already in `composer.json:14`, no new PHP dependency). The frontend decimal library choice stays open as Q7 | `composer.json:14` verified | the "or BCMath wrapper" alternative in FE-M01 and Q7 | FE-M01; Architecture 9 |
| D-11 | Table and state naming: `financial_audit_entries` (`prev_hash`, `entry_hash`); `unmatched_deposits`; provider execution intent lives on `provider_executions`. Not used: `financial_audit_log`, `deposit_exceptions`, `workflow_steps` | Consistency fix X6, X7, X8 | duplicate names | all |
| D-12 | No new microservice, database or message broker | Architecture 9 | none | Architecture |
| D-13 | Reconciliation never auto-corrects (INV-REC-1) | Master rule 12 | none | FE-M08 |
| D-14 | FE-M00.1 contains H1 to H9; each needs separate owner approval; the `ExchangeService` part of the race fix is excluded (GX-1) | Owner correction 2 | none | Roadmap 4 |
| D-15 | `asset_networks.decimals` is the decimals source of truth; payload decimals are never trusted (INV-ASSET-3) | Owner correction 5 | duplicated decimals (gap 1.2) | FE-M01, FE-M06 |
| D-16 | Contract-address normalisation is per network family (EVM lower-case with checksum validation; Tron and Solana case-sensitive base58); native assets use `contract_address NULL`, `is_native`, and key suffix `native` | Owner correction 5 | the Architecture text `lower(contract_address)` for all networks | FE-M01; Architecture 4.1.1 |

### 9.2 OPEN (31). Columns: owner (who decides), options, recommendation, milestone blocked

| ID | Question | Owner | Options | Recommendation | Blocks |
|---|---|---|---|---|---|
| Q1 | What is "AGIO Sentinel"? Nothing by that name exists in either repo | Project owner | (a) the Python investigation service; (b) a planned component; (c) separate product | (a) until answered | FE-M11 |
| Q2 | Custody model: custodial wallets, non-custodial routing, or both; who controls keys; hot/warm/cold split | Project owner, counsel | custodial / non-custodial / both | treat both as in scope; customer balances are liabilities | FE-M02 design, M04, M08, M12 |
| Q3 | Settlement arrangements: banks, processors, providers, cycles, currencies, statement formats, prefunding | Finance owner | files / APIs / manual | build framework with chain and provider data first | FE-M02, M08, M12 |
| Q4 | Rounding policy per operation and asset; who receives residual | Finance owner | truncate (today) / half-up / half-even; residual to company, customer, rounding account | keep truncation by default, residual to rounding account | FE-M01 |
| Q5 | Maker-checker thresholds, approver counts, daily limits, role-to-person mapping, step-up TTL (proposed 5 min) | Finance owner, security lead | single approver below threshold / always dual | dual for adjustments, force-complete, config and role changes; withdrawals above an owner-set limit | FE-M09a (mapping, TTL), FE-M09b |
| Q7 | Frontend decimal library | Engineering lead | `decimal.js` / `big.js` | `decimal.js`, after maintenance check | FE-M10 |
| Q8 | Independent chain data source | Engineering lead, finance | Tatum REST / own nodes / other indexer | Tatum REST first | FE-M06 |
| Q9 | Backfill history into ledger or opening balances at cut-over | Finance owner | backfill / opening balances | opening balances at cut-over | FE-M02 |
| Q10 | Retention and erasure law: jurisdictions, retention years per record class, PII to AGIO, Sentry, LLM | Counsel | per jurisdiction | tokenise PII on erasure, keep financial facts, no PII to the LLM | FE-M03, M07, M11, M14 |
| Q11 | Tamper-evidence anchor | Security lead | external timestamping / object lock / DB-only chain | hash chain plus daily digest to write-once storage | FE-M03 |
| Q12 | Infrastructure: separate DB roles, queue Redis `noeviction`, RabbitMQ HA, Alertmanager, TLS, production compose, live deploy path | Engineering lead | see roadmap | DB role split, `noeviction` queue, Alertmanager | FE-M02, M05, M07, QA |
| Q13 | May existing `activity_log` rows with credentials or PII be scrubbed (edits audit data) | Owner, counsel | scrub / mask at read only / keep | mask at read now (H8), scrub with backup and log after approval | FE-M03 |
| Q14 | Remediation of customers under-debited by `normalize()` (H1) | Finance owner | audit then adjustments / write off | read-only audit, then approved adjustments | FE-M00.1 H1 |
| Q16 | Credit deposits only from the verified on-chain or provider amount | Product owner | always verified / allow declared | always verified | FE-M04, M06 |
| Q17 | Legal entity, jurisdictions, licence class | Counsel | n/a | none; legal answer required | FE-M02, M09, M12, M13, M14, G4 |
| Q18 | Accounting basis, reporting currency, fiscal calendar, report consumers | Finance owner | standard and currency | daily and monthly periods, USD reporting view | FE-M02, M10 |
| Q19 | Environments; anonymised production-like staging | Engineering lead | create / reuse | create staging with anonymised copy | all shadow runs |
| Q20 | Static analysis level, E2E tool, blocking CI gate | Engineering lead | see roadmap | Larastan level 6, Playwright, blocking gate | FE-QA |
| Q21 | Rate staleness: when no source rate exists, keep last rate with a stale flag and alert (H2 default) or show "rate unavailable" and block quotes | Product owner | keep stale / block | keep stale with alert; block after a maximum age the owner sets | FE-M00.1 H2 |
| Q22 | Pooled USDT unattributed remainder: assign to default network, keep in legacy bucket, or require user election | Finance owner, product owner | (a) default network; (b) legacy bucket with aggregate reserve check; (c) election before withdrawal | (b) interim with sunset date | FE-M02 reclass |
| Q23 | Support wrapped and bridged assets, and which | Product owner, counsel | none / wrapped only / both | none until a specific asset is requested; model supports it | FE-M01 (data model only) |
| Q24 | MFS providers: direct bKash, Nagad, Rocket or an aggregator; API contract and sandbox access | Product owner | direct per provider / aggregator | decide after provider terms; no adapter work before | FE-M13 |
| Q25 | MFS settlement cycle, fees, reversal and chargeback liability, daily limits | Finance owner | per provider contract | from contract | FE-M13 |
| Q26 | KYC vendor, tiers, documents required | Compliance officer, counsel | keep manual / vendor | decide with counsel | FE-M14 |
| Q27 | Sanctions and address-screening vendor and lists | Compliance officer, counsel | vendor options | decide with counsel; fail-closed meanwhile | FE-M14 |
| Q28 | Travel Rule applicability, thresholds, protocol | Counsel | applies / does not apply / partial | counsel answer required before any design | FE-M14 |
| Q29 | Approve NFR-01..NFR-08 values (section 8) | Project owner | accept / replace values | accept as starting targets after baseline measurement | FE-QA, activation of M02, M04, M05, M07 |
| Q30 | Hosting facilities: managed PostgreSQL, PITR, replica promotion, regions | Engineering lead | list | needed to confirm RPO and RTO | FE-QA, FE-M12 |
| Q31 | Key custody and treasury policy: who holds keys, signer quorum, hot/warm/cold limits, third-party custodian | Project owner, counsel | self-custody / custodian / mixed | decide before M12; the design assumes nothing | FE-M12 |
| Q32 | Chart-of-accounts approval by a qualified accountant (section 6.5 mappings) | Finance owner | accept / amend | accountant review at G1 | FE-M02, M12, M13 |
| Q33 | Per-provider capability to look up an execution by our client reference; policy when unsupported | Engineering lead | per adapter | test with each provider sandbox; unsupported means human resolution only | FE-M06 |

Counts: DECIDED 16 + OPEN 31 = 47. Questions removed from the open list: Q6 (-> D-08), Q15 (-> D-01).

Unresolved question list that appears inside document text (Roadmap section 9 table, Architecture section 13, Gap section 4 "decisions needed", FE-M01 text "Decision needed (Q6)", FE-M04 text "(Q15)") is replaced by pointers to this register. Architecture section 13 items 1 to 9 map as: 1 -> Q21, 2 -> D-02 (model) and Q5 (timeouts), 3 -> Q5, 4 -> M05 plan (optional first, mandatory after window; owner confirms in sign-off), 5 -> H4 (decided by approval of H4), 6 -> Q12, 7 -> D-10 and Q7, 8 -> Q10, 9 -> D-03 and the narrow ingest design.


---

## 10. Acceptance-test registry and traceability

### 10.1 Acceptance test registry (192 IDs). Every ID below must appear, with this wording or a more precise one, in the Roadmap milestone it belongs to. AT = acceptance test; "unit" and "feature" mean the existing PHPUnit suites, "pg" means a real PostgreSQL run with separate connections (FE-QA harness).

**FE-M00.1 hotfixes (23)**

| ID | Test |
|---|---|
| AT-H1-01 | Unit: `normalize()` for `'100'`, `'1000'`, `'0'`, `'100.50'`, `'100.00000000'`, `'1e3'` (rejected upstream) returns the same numeric value |
| AT-H1-02 | Feature: a sell debit of `100` reduces the wallet by `100`, and a reject refunds exactly `100` (net zero) |
| AT-H2-01 | Job test: no rate source leaves `rate_to_base` unchanged and sets the stale flag |
| AT-H2-02 | An alert is raised for a stale currency, once per window |
| AT-H3-01 | Table test over many hex digests including leading `s,h,a,2,5,6,=`: valid signatures accepted, altered ones rejected |
| AT-H4-01 | Deleting a currency referenced by a wallet, ledger account, request or order returns 409 and deletes nothing |
| AT-H4-02 | Deleting an unreferenced currency still works |
| AT-H5-01 | Unsigned Tatum and provider webhooks are rejected unless `APP_ENV` is exactly `local` or `testing` (one case per environment) |
| AT-H6-01 | CI secret scan finds no tracked secret file or literal credential |
| AT-H6-02 | Owner attestation of rotation and history purge is filed in `docs/fintech/reviews/` |
| AT-H7-01 | Two stale instances of one pending withdrawal: second approve fails; exactly one debit and one `wallet_transactions` row |
| AT-H7-02 | Double deposit confirm: exactly one credit |
| AT-H7-03 | Approve then reject with a stale instance: no double refund |
| AT-H7-04 | Bulk action with one failing item on PostgreSQL: other items applied, outer transaction not aborted, error reported as before |
| AT-H7-05 | Guest regression: `GuestLiveOrderTest` green; `ExchangeService.php` and `Admin/ExchangeRequestController.php` and all guest files are byte-identical to the base commit (hash check) |
| AT-H8-01 | Creating and updating `User` (including password, 2FA secret) writes none of the excluded keys to `activity_log.properties` |
| AT-H8-02 | Withdraw and deposit request create/update write no address, details or note |
| AT-H8-03 | `GET admin/activity-logs` masks credential keys and address values in pre-existing rows |
| AT-H8-04 | Owner-run read-only count of credential-bearing rows is recorded (agent does not run it) |
| AT-H9-01 | Two relay processes on the same rows never publish a row twice (pg, two connections) |
| AT-H9-02 | A successful publish does not increment `attempts`; a failure does |
| AT-H9-03 | A row at the retry cap raises exactly one alert and stays queryable |
| AT-H9-04 | Mixed ACK/NACK: ACKed rows marked published, NACKed rows counted as failed |

**FE-M01 (10)**

| ID | Test |
|---|---|
| AT-M01-01 | Money unit and property tests: `a+b-b=a`, split conservation, mismatched-asset rejection, no float (also moves `bcabs()` out of the model file, L-2) |
| AT-M01-02 | Every rounding mode at boundary values; residual recorded |
| AT-M01-03 | Strict decimal validator rejects exponent, over-precision, loose comparison on every money endpoint |
| AT-M01-04 | Rate snapshot is mandatory per executed exchange after the flag is on, and immutable (update and delete fail) |
| AT-M01-05 | `asset_key` unique; `(network_id, normalized contract)` unique; one native asset per network |
| AT-M01-06 | Decimals come from `asset_networks.decimals`; a payload with different decimals is ignored and raises a case |
| AT-M01-07 | Contract normalisation per family (EVM checksum validation, Tron/Solana case preserved) |
| AT-M01-08 | S0 audit queries return zero conflicts, or the list is attached to the review |
| AT-M01-09 | Assets with different `asset_key` are never netted, pooled or mixed (USDT on two networks rejected as one balance) |
| AT-M01-10 | Guest regression (`GuestLiveOrderTest`, guest quote returns the same providers and limits); `currencies` guest-used rows unchanged |

**FE-M02 (14)**

| ID | Test |
|---|---|
| AT-M02-01 | Entries balance per asset; multi-currency conversion through `fx_clearing` |
| AT-M02-02 | Idempotent repost returns the original entry |
| AT-M02-03 | Eloquent, query-builder, raw SQL update, delete and truncate on postings all fail (pg) |
| AT-M02-04 | Forced posting error rolls the business transaction back |
| AT-M02-05 | Parallel debits on one account never overdraw (pg) |
| AT-M02-06 | Property test: random posting sequences keep the trial balance zero per asset |
| AT-M02-07 | Posting into a closed period is rejected |
| AT-M02-08 | Reversal rules: reason required, reversal of a reversal refused |
| AT-M02-09 | Fixture replay of every money flow posts the designed entries (reservations post nothing) |
| AT-M02-10 | No `CASCADE` FK from or to posted financial tables; currency delete blocked |
| AT-M02-11 | Shadow: wallet projection equals ledger for sampled accounts, differences become cases |
| AT-M02-12 | Pooled-balance reclass: one approved journal per user moves legacy pooled to a canonical asset; totals conserved; no balance updated directly |
| AT-M02-13 | Fee, rounding and suspense postings follow the approved chart of accounts |
| AT-M02-14 | Guest regression: guest orders still create without ledger legs (`user_id NULL`) |

**FE-M03 (6)**

| ID | Test |
|---|---|
| AT-M03-01 | One feature test per audited action asserts actor, before/after, request and correlation id |
| AT-M03-02 | Hash-chain verification passes on clean data and fails after a direct DB tamper |
| AT-M03-03 | No credential or excluded PII key in any new `activity_log` row for any model; scrub script (after Q13) leaves none |
| AT-M03-04 | Log redaction processor hides secrets and API keys in URLs |
| AT-M03-05 | Route-coverage test: every admin money route writes a financial audit entry |
| AT-M03-06 | Withdrawal reject no longer overwrites `approved_by`; `rejected_by` recorded |

**FE-M04 (14)**

| ID | Test |
|---|---|
| AT-M04-01 | Wallet API returns `total`, `reserved`, `available` as strings; `reserved` equals the sum of remaining active holds |
| AT-M04-02 | Reserve inserts a hold and posts no journal entry (posting count unchanged) |
| AT-M04-03 | Partial settle posts one entry and consumes the hold in one transaction; available unchanged by settlement |
| AT-M04-04 | Release returns the remainder to available; no journal |
| AT-M04-05 | CHECK constraints keep `0 <= consumed + released <= amount` |
| AT-M04-06 | Terminal hold rejects later settle or release |
| AT-M04-07 | Expiry job releases stale holds and alerts |
| AT-M04-08 | Fault injection: a debit posted while the hold stays active is detected by the verifier as a double-reduction break |
| AT-M04-09 | Stress: N parallel submits against one balance, only those that fit succeed; available never negative |
| AT-M04-10 | Worked example reproduces: L 1000, reserve 300 (available 700), settle 120 (L 880, H 180, available 700), release 180 (available 880) |
| AT-M04-11 | Parallel-connection race tests for deposit confirm, withdrawal approve and reject (pg) |
| AT-M04-12 | Deposit credit uses the verified amount (Q16 answer) and a duplicate tx hash per network is rejected |
| AT-M04-13 | Cut-over backfill creates holds for pending withdrawals, failures become cases; `wallets.frozen_balance` is never written |
| AT-M04-14 | Guest regression; the `ExchangeService` change is excluded unless GX-1 is authorized |

**FE-M05 (6)**

| ID | Test |
|---|---|
| AT-M05-01 | Same idempotency key and body returns the stored response with one effect |
| AT-M05-02 | Same key with a different body returns 422 |
| AT-M05-03 | Concurrent same-key calls produce one effect |
| AT-M05-04 | Redis flush mid-test does not change correctness |
| AT-M05-05 | Kill-worker at each provisioning step ends in a recoverable visible state |
| AT-M05-06 | Job chains terminate; no unbounded self-requeue; terminal timeout opens a case |

**FE-M06 (14)**

| ID | Test |
|---|---|
| AT-M06-01 | Wrong token with the same amount is rejected |
| AT-M06-02 | Wrong chain with the same EVM address is rejected |
| AT-M06-03 | Missing amount is not defaulted; a late deposit to a cancelled order is stored in `unmatched_deposits` |
| AT-M06-04 | Forged and mutated-body webhooks rejected |
| AT-M06-05 | Replay outside the window and duplicate delivery handled |
| AT-M06-06 | Every Tatum delivery persisted to `webhook_events`; stale `received` rows swept |
| AT-M06-07 | Missing confirmations means unverified, not 1 |
| AT-M06-08 | Payout verified from an independent source, not only the provider's own status |
| AT-M06-09 | HTTP fault tests (timeout, 429, 5xx, malformed JSON), evidence kept per response, breaker half-open and atomic counters |
| AT-M06-10 | On-chain raw units stored with decimals from the registry; 18-decimal fixture exact |
| AT-M06-11 | Reconcile job adopts an execution found at the original provider by `client_reference` |
| AT-M06-12 | Router and job refuse retry and failover while the execution is `unknown` |
| AT-M06-13 | Unknown status maps to `reconciliation_required` in every adapter; sandbox adapter refuses in production |
| AT-M06-14 | Guest regression: guest order creation, deposit address and limits unchanged on the normal path |

**FE-M07 (6)**

| ID | Test |
|---|---|
| AT-M07-01 | Two concurrent relays never publish the same row |
| AT-M07-02 | Crash between ACK and DB update gives a duplicate the consumer dedupes |
| AT-M07-03 | NACK mid-batch handled per row |
| AT-M07-04 | Failed rows appear in metrics and alerts and can be replayed |
| AT-M07-05 | Per-aggregate ordering preserved |
| AT-M07-06 | Row `event_id` equals payload `event_id`; contract tests pass in both repos; PII minimised |

**FE-M08 (8)**

| ID | Test |
|---|---|
| AT-M08-01 | A seeded discrepancy in each scope is detected exactly once |
| AT-M08-02 | Reruns are idempotent; no double-open of one break |
| AT-M08-03 | Tolerance edge cases per asset |
| AT-M08-04 | Resolving a case never changes a balance |
| AT-M08-05 | A missed or unfinished run fires the dead-man alert |
| AT-M08-06 | Static test: no reconciliation code writes `wallets.balance` or posts a journal without an approval id (INV-REC-1) |
| AT-M08-07 | Statement import rejects a modified file by hash |
| AT-M08-08 | Wallet-versus-ledger scope detects a seeded drift |

**FE-M09a (14)**

| ID | Test |
|---|---|
| AT-M09a-01 | Permissions and roles seeded additively; no default seeded admin credential is usable when `APP_ENV=production` (L-5) |
| AT-M09a-02 | Authorization matrix generated from the route list: every `/admin/*` route has a permission; unclassified routes fail the test and are denied |
| AT-M09a-03 | A non-admin receives 403 on every `/admin/*` route |
| AT-M09a-04 | Auditor: every non-GET admin request returns 403; reads succeed; PII masked; Auditor access is logged |
| AT-M09a-05 | A money route without a fresh challenge returns 403 `STEP_UP_REQUIRED` |
| AT-M09a-06 | A challenge older than the TTL is rejected |
| AT-M09a-07 | A fresh challenge allows the action once per TTL; a replayed TOTP step is refused |
| AT-M09a-08 | An admin without 2FA enrolment is refused on step-up routes |
| AT-M09a-09 | Role and permission grants and revokes are logged |
| AT-M09a-10 | Shadow mode logs would-deny decisions without denying |
| AT-M09a-11 | The AGIO identity holds only `internal.read` and `findings.create`; every other permission and every write route returns 403; token expiry enforced |
| AT-M09a-12 | INV-GATE-1: with `fintech.governance.enforce` false, enabling any financial-operation flag fails (same assertion as AT-GATE-01, run in the M09a suite) |
| AT-M09a-13 | Owner-mapped admins keep the access the mapping grants (no lockout) |
| AT-M09a-14 | Guest regression: admin guest-document review behaves the same for authorized roles |

**FE-M09b (8)**

| ID | Test |
|---|---|
| AT-M09b-01 | Maker cannot approve their own request; force-complete requires evidence and a second approver |
| AT-M09b-02 | Payload tamper between request and approval is denied (hash) |
| AT-M09b-03 | Expired approval is denied |
| AT-M09b-04 | Concurrent double approve executes once |
| AT-M09b-05 | Break-glass grant expires automatically and alerts |
| AT-M09b-06 | Threshold and limit boundary values |
| AT-M09b-07 | Service token expiry and rotation |
| AT-M09b-08 | Segregation: the approver of a withdrawal cannot also complete it above the threshold |

**FE-M10 (6)**

| ID | Test |
|---|---|
| AT-M10-01 | `formatMoney` for 8 and 18 decimals never uses `Number` |
| AT-M10-02 | Lint rule bans `parseFloat/Number/toFixed` on money fields |
| AT-M10-03 | Approval flow component test |
| AT-M10-04 | Actions hidden without permission; Auditor UI is read-only |
| AT-M10-05 | E2E: withdrawal request, reservation shown, second admin approves, rejection path |
| AT-M10-06 | Every dashboard number shows an "as of" time and links to its source |

**FE-M11 (10)**

| ID | Test |
|---|---|
| AT-M11-01 | One positive and one negative test per rule |
| AT-M11-02 | An analyzer exception yields an incomplete investigation, never clean |
| AT-M11-03 | Two distinct imbalances are both kept |
| AT-M11-04 | Global scan against a seeded Laravel fixture |
| AT-M11-05 | Contract tests of internal API shapes in both repos |
| AT-M11-06 | Internal API authorization: expired token, wrong scope, wrong identity |
| AT-M11-07 | Route introspection: every route reachable with the AGIO credential is GET or the ingest route; Python repo has no Laravel write client (static test) |
| AT-M11-08 | Evidence hashes verified by Laravel on ingest and on read |
| AT-M11-09 | The ingest endpoint can only insert an `agio_finding` case: attempts to change balances, post journals, approve or edit other records return 403 or 422 |
| AT-M11-10 | End to end in staging: seeded discrepancy, event, finding, case, operator resolves |

**FE-M12 (8)**

| ID | Test |
|---|---|
| AT-M12-01 | `treasury_accounts` constraints (kind, network, one ledger account each) |
| AT-M12-02 | Proof-of-reserves check detects a seeded shortfall and opens a case; it corrects nothing |
| AT-M12-03 | Treasury sweep posts through maker-checker with a linked journal |
| AT-M12-04 | Funds in transit older than the SLA open a case |
| AT-M12-05 | Wallet totals per asset equal the customer liability control account |
| AT-M12-06 | Chain and bank statement imports match ledger movements; breaks become cases |
| AT-M12-07 | Suspense items age and alert |
| AT-M12-08 | Guest regression: no change to guest orders (non-custodial, no ledger legs) |

**FE-M13 (10)**

| ID | Test |
|---|---|
| AT-M13-01 | Adapter contract tests with recorded provider fixtures |
| AT-M13-02 | Unique `(provider, provider_trx_id)` and `(provider, client_reference)` |
| AT-M13-03 | Repeated create with one `client_reference` yields one provider transaction |
| AT-M13-04 | Webhook signature and dedupe via existing pipeline |
| AT-M13-05 | Illegal state transitions rejected; terminal states immutable |
| AT-M13-06 | Ambiguous outcome is reconciled with the original provider before any retry |
| AT-M13-07 | Reversal posts a reversing entry, needs approval, stores refund evidence |
| AT-M13-08 | Settlement matching: matched, unmatched to suspense, amount mismatch to case |
| AT-M13-09 | Outage opens the breaker, pending items resume after recovery, manual proof-upload flow unchanged |
| AT-M13-10 | Guest regression: legacy guest exchange and `payment_methods` flow unchanged (GX-3) |

**FE-M14 (9)**

| ID | Test |
|---|---|
| AT-M14-01 | The stub screening provider cannot return `clear` in production; unavailable provider gives `review_required` |
| AT-M14-02 | Screening adapter fixtures: match, no match, error |
| AT-M14-03 | Monitoring rules: one positive and one negative case each, thresholds from data |
| AT-M14-04 | Limit breach holds the action for review and opens a case |
| AT-M14-05 | Case escalation needs a second reviewer to close; notes immutable |
| AT-M14-06 | Legal-hold flag blocks erasure; retention schedule job honors it |
| AT-M14-07 | Travel Rule data capture present only when the owner-set applicability flag is on |
| AT-M14-08 | An `agio_finding` case enters the compliance queue and AGIO cannot close it |
| AT-M14-09 | Guest regression: `CheckJurisdiction`, guest caps and guest KYC document flow unchanged (GX-4) |

**INV-PROV-1 (8)**

| ID | Test |
|---|---|
| AT-PROV-01 | The intent row with `client_reference` is committed before the provider call |
| AT-PROV-02 | Timeout after send: state `unknown`; no second create on that provider |
| AT-PROV-03 | Reconcile finds the execution by `client_reference` and adopts it |
| AT-PROV-04 | **Fault injection, timeout then failover:** provider A accepts the create but replies after the client timeout; assert one execution at A, zero create calls to provider B, state `unknown` then adopted after reconcile; also repeat with A's breaker open |
| AT-PROV-05 | Provider authoritatively reports not found: `failed_safe`, retry on the same provider with the same reference |
| AT-PROV-06 | Adapter without lookup capability: case opened, no automatic retry |
| AT-PROV-07 | Guest regression: with the flag off for `user_id IS NULL`, guest behaviour is identical (GX-2) |
| AT-PROV-08 | Unknown provider status never maps to `failed`, `pending` or `completed` |

**Gate, QA, NFR (18)**

| ID | Test |
|---|---|
| AT-GATE-01 | Boot check: any financial-operation flag `true` while `fintech.governance.enforce` is false aborts startup |
| AT-GATE-02 | CI test lists all financial-operation flags and asserts each declares the M09a dependency |
| AT-QA-01 | CI runs PHPUnit (pg), frontend tests and lint, Python tests, static analysis; deploy is blocked on failure |
| AT-QA-02 | Secret scan, repo-hygiene scan (tracked env files, key material in fixtures, TLS/HSTS in production config) |
| AT-QA-03 | Real-commit pg harness runs concurrency, trigger and immutability suites |
| AT-QA-04 | Full migration set runs on empty PostgreSQL and on a restored dump with audit queries |
| AT-QA-05 | Baseline suite result recorded at the FE-M01 start gate |
| AT-QA-06 | Provider and Tatum fixtures are recorded real payloads, not self-signed mocks |
| AT-QA-07 | Alert rules fire in a test; every scheduled financial job has a dead-man switch |
| AT-QA-08 | Guest Exchange regression: `GuestLiveOrderTest` (19 tests per its own report), guest quote and manual guest exchange smoke tests, and a hash check that every file listed in `rev2-evidence.md` E9 is unchanged unless GX authorization is recorded |
| AT-NFR-01 | Load test meets NFR-01 with a clean correctness check afterwards |
| AT-NFR-02 | Latency histograms meet NFR-02 over 28 days and in the load test |
| AT-NFR-03 | Queue and outbox lag within NFR-03; alerts proven |
| AT-NFR-04 | Synthetic probe reports meet NFR-04 monthly |
| AT-NFR-05 | Measured restore and failover time within NFR-05 |
| AT-NFR-06 | Point-in-time restore loses at most the NFR-06 window |
| AT-NFR-07 | Weekly automated restore and monthly timed restore pass integrity checks |
| AT-NFR-08 | Drill reports exist and actions are closed |

**Count line to print in the Roadmap: 23 + 143 + 8 + 18 = 192 acceptance tests** (hotfixes 23; milestones M01..M14 143 = M01 10, M02 14, M03 6, M04 14, M05 6, M06 14, M07 6, M08 8, M09a 14, M09b 8, M10 6, M11 10, M12 8, M13 10, M14 9; INV-PROV-1 8; gate, QA, NFR 18).

### 10.2 Traceability table (Roadmap section 11). Every finding appears once. "Hotfix" column empty means none.

| Finding | Hotfix | Milestone | Acceptance tests |
|---|---|---|---|
| C-1 | H1 | FE-M01 | AT-H1-01, AT-H1-02, AT-M01-01 |
| C-2 | H2 | FE-M01 | AT-H2-01, AT-H2-02, AT-M01-04 |
| C-3 | | FE-M06 | AT-M06-01, AT-M06-02 |
| C-4 | | FE-M06 | AT-M06-03 |
| C-5 | | FE-M06 | AT-M06-07, AT-M06-08 |
| C-6 | | FE-M09a, FE-M09b | AT-M09a-02..08, AT-M09b-01 |
| C-7 | | FE-M02 | AT-M02-04, AT-M02-11 |
| H-1 | H7 | FE-M04 | AT-H7-01..05, AT-M04-11 |
| H-2 | | FE-M04 | AT-M04-09 |
| H-3 | | FE-M05 | AT-M05-01..03, AT-M02-02 |
| H-4 | H4 | FE-M02 | AT-H4-01, AT-H4-02, AT-M02-10 |
| H-5 | | FE-M02 | AT-M02-03 |
| H-6 | H5 | FE-M06 | AT-H5-01, AT-M06-04, AT-M06-06 |
| H-7 | H3, H5 | FE-M06 | AT-H3-01, AT-H5-01, AT-M06-04, AT-M06-05 |
| H-8 | | FE-M05 | AT-M05-05, AT-PROV-01 |
| H-9 | | FE-M05 | AT-M05-04 (Q12 decision) |
| H-10 | H9 | FE-M07 | AT-H9-01..04, AT-M07-01..04 |
| H-11 | H6 | FE-QA | AT-H6-01, AT-H6-02, AT-QA-02 |
| H-12 | H8 | FE-M03 | AT-H8-01..04, AT-M03-03 |
| H-13 | | FE-M09a, FE-M09b | AT-M09a-05, AT-M09b-01 |
| H-14 | | FE-M09a, FE-M09b | AT-M09a-11, AT-M09b-07 |
| H-15 | | FE-M04, FE-M06 | AT-M04-12, AT-M06-07 |
| H-16 | | FE-M11 | AT-M11-02, AT-M11-03 |
| H-17 | | FE-M05, FE-M06 | AT-PROV-01..08, AT-M06-11, AT-M06-12 |
| H-18 | | FE-M01, FE-M02 | AT-M01-05..09, AT-M02-12 |
| H-19 | | FE-M14 | AT-M14-01, AT-M14-02 |
| M-1 | | FE-M01 | AT-M01-03 |
| M-2 | | FE-M01 | AT-M01-03 |
| M-3 | | FE-M01 | AT-M01-03, AT-M01-06 |
| M-4 | | FE-M01 | AT-M01-01, AT-M10-02 |
| M-5 | | FE-M01 | AT-M01-04 |
| M-6 | | FE-M06 | AT-M06-09 |
| M-7 | | FE-M06 | AT-M06-09 |
| M-8 | | FE-M06 | AT-M06-09 |
| M-9 | | FE-M02 | AT-M02-05 |
| M-10 | | FE-M04, FE-M03 | AT-M04-04, AT-M03-06 |
| M-11 | | FE-M06 | AT-M06-03 |
| M-12 | | FE-M06 | AT-M06-06 |
| M-13 | | FE-M03 | AT-M03-01, AT-M03-05 |
| M-14 | | FE-QA | AT-QA-01 |
| M-15 | | FE-QA | AT-QA-07, AT-NFR-03 |
| M-16 | | FE-QA | AT-QA-07, AT-NFR-03 |
| M-17 | | FE-M06 | AT-M06-13 |
| M-18 | | FE-M06 | AT-M06-09 |
| M-19 | | FE-M07 | AT-M07-06 |
| M-20 | | FE-M11 | AT-M11-06, AT-M11-08 |
| M-21 | | FE-M04 | AT-M04-08, AT-M04-10 |
| M-22 | | FE-M09a, FE-M11 | AT-M09a-11, AT-M11-07 |
| M-23 | | FE-QA | AT-NFR-01..08 |
| M-24 | | FE-M13 | AT-M13-01..09 |
| M-25 | | FE-M12 | AT-M12-01..07 |
| L-1 | | FE-M10 | AT-M10-01, AT-M10-02 |
| L-2 | | FE-M01 | AT-M01-01 |
| L-3 | | FE-QA | AT-QA-02 |
| L-4 | | FE-QA | AT-QA-02 |
| L-5 | | FE-M09a | AT-M09a-01 |
| L-6 | | FE-QA | AT-QA-02 |

57 rows (C 7, H 19, M 25, L 6). Invariant rows follow the table in section 3 (12 rows). No orphans: every acceptance test ID used above exists in 10.1; every milestone exists in section 2; the Gap Analysis rows point to the same milestone through the 4.3 rule.

Also add to Roadmap section 11 a second table "Critical and no-regret gap items": the 4.3 exception table (13 rows) plus the unchanged prefix rule, as proof that every no-regret item from Gap section 4 item 1 has a milestone and a test: 4.4 -> H1; 1.9 -> H2; 4.3 -> H7; 6.9 -> H3, H5; 2.3 -> H4; 3.3 -> H8; 7.3 -> H9; O.5 -> H6.

---

## 11. Mermaid diagrams (copy as written; all were checked for the syntax rules in 12.1)

**R-1 Roadmap dependency (Roadmap section 8)**

```mermaid
flowchart TD
  A["FE-M00 revision 2"] --> B["Owner written approval"]
  B --> C["FE-M00.1 hotfixes H1 to H9, per item"]
  B --> D["FE-M09a mandatory gate"]
  B --> E["FE-M01 money and assets"]
  C --> D
  D --> G{"INV-GATE-1 signed off G3"}
  E --> F["FE-M03 audit trail"]
  E --> H["FE-M02 ledger"]
  G --> H
  H --> I["FE-M04 reservations"]
  G --> I
  I --> J["FE-M05 idempotency and execution intent"]
  J --> K["FE-M06 provider hardening and INV-PROV-1"]
  F --> L["FE-M07 outbox"]
  K --> M["FE-M08 reconciliation"]
  L --> M
  D --> N["FE-M09b maker-checker"]
  J --> N
  M --> O["FE-M12 treasury and custody"]
  N --> O
  O --> P["FE-M13 BDT and MFS settlement"]
  N --> Q["FE-M14 fraud, AML, compliance"]
  M --> R["FE-M10 dashboards"]
  N --> R
  L --> S["FE-M11 AGIO integration"]
  M --> S
  D --> S
  T["FE-QA cross-cutting, NFR targets"] -.-> A
```

**R-2 Current provider timeout path (Audit 7.19)**

```mermaid
sequenceDiagram
  participant O as OrderService
  participant J as ProvisionDepositAddress
  participant A as Provider A
  participant B as Provider B
  O->>J: dispatch_sync
  J->>A: createExecution, no client reference
  A-->>A: transaction created
  A--xJ: response lost, client timeout
  J-->>O: exception
  O->>J: re-dispatch to queue
  J->>A: createExecution again
  Note over J,B: orders without a selected provider may pick the first routable provider, so B can be chosen if the breaker of A opens
  J->>B: createExecution
```

**R-3 Target flow under INV-PROV-1 (Architecture 6.8)**

```mermaid
sequenceDiagram
  participant J as Provision job
  participant DB as PostgreSQL
  participant A as Original provider
  participant R as Reconcile job
  participant H as Human with provider.execution.resolve
  J->>DB: insert intent with client_reference, commit
  J->>A: createExecution with client_reference
  A--xJ: timeout or 5xx after send
  J->>DB: mark unknown
  Note over J: no second create, no other provider
  R->>A: find by client_reference
  alt found
    A-->>R: execution
    R->>DB: adopt and mark submitted
  else authoritative not found
    A-->>R: not found
    R->>DB: mark failed_safe
    R->>A: retry once with same client_reference
  else cannot answer or no lookup capability
    R->>DB: open reconciliation case
    H->>DB: decide retry, adopt or cancel
  end
```

**R-4 Execution intent states (Architecture 4.12)**

```mermaid
stateDiagram-v2
  [*] --> intent
  intent --> submitted: valid id returned
  intent --> failed_definite: 4xx rejection
  intent --> unknown: timeout, 5xx, lost or unparseable response
  unknown --> submitted: found at original provider
  unknown --> failed_safe: provider reports not found
  unknown --> case_open: cannot be queried
  case_open --> submitted: human adopts
  case_open --> failed_safe: human confirms absent or cancelled
  failed_safe --> intent: retry same provider same reference
  submitted --> [*]
  failed_definite --> [*]
```

**R-5 Hold lifecycle (Architecture 6.9)**

```mermaid
stateDiagram-v2
  [*] --> active: reserve, no journal
  active --> partially_consumed: settle part, one journal plus consumed amount
  partially_consumed --> partially_consumed: settle more
  partially_consumed --> consumed: remainder settled
  active --> consumed: settled in full
  active --> released: release, no journal
  partially_consumed --> released: release remainder
  active --> expired: expiry job releases
  consumed --> [*]
  released --> [*]
  expired --> [*]
```

**R-7 Asset identity model (Architecture 4.1.1)**

```mermaid
erDiagram
  NETWORKS ||--o{ ASSET_NETWORKS : hosts
  CURRENCIES ||--o{ ASSET_NETWORKS : deployed_as
  CURRENCIES ||--o| CURRENCIES : underlying
  CURRENCIES ||--o{ WALLETS : balance_of
  CURRENCIES ||--o{ LEDGER_ACCOUNTS : accounts_for
  NETWORKS {
    bigint id
    string code
    string family
    string identifier
  }
  ASSET_NETWORKS {
    bigint id
    bigint currency_id
    bigint network_id
    string contract_address_normalized
    boolean is_native
    int decimals
  }
  CURRENCIES {
    bigint id
    string asset_key
    string asset_type
    bigint underlying_currency_id
    boolean legacy_pooled
    string symbol
  }
  WALLETS {
    bigint user_id
    bigint currency_id
    decimal balance
  }
  LEDGER_ACCOUNTS {
    string code
    bigint currency_id
    string account_type
  }
```

**R-8 Treasury and custody flows (Architecture 15)**

```mermaid
flowchart LR
  CU["Customer liabilities per asset"] --- PR{"Proof of reserves check"}
  HW["Hot wallets"] --> PR
  WW["Warm wallets"] --> PR
  CW["Cold wallets"] --> PR
  PB["Provider prefunded balances"] --> PR
  BK["Bank and MFS balances"] --> PR
  IT["Funds in transit"] --> PR
  PR -->|"shortfall"| CS["Reconciliation case, no auto-correction"]
  HW -->|"sweep, maker-checker"| IT
  IT --> CW
  CH["Chain balance query"] -.-> HW
  CH -.-> CW
  ST["Bank and MFS statements"] -.-> BK
  PA["Provider balance API"] -.-> PB
  SU["Suspense"] --> CS
```

**R-9 MFS transaction states (Architecture 16)**

```mermaid
stateDiagram-v2
  [*] --> initiated
  initiated --> pending_provider: request sent with client_reference
  pending_provider --> confirmed: provider confirms
  pending_provider --> failed: definite rejection
  pending_provider --> expired: timeout window passed
  pending_provider --> unknown: ambiguous outcome
  unknown --> confirmed: found at original provider
  unknown --> failed: provider reports not found
  confirmed --> settled: settlement matched
  confirmed --> reversal_requested: refund approved
  settled --> reversal_requested: refund approved
  reversal_requested --> reversed: provider refund confirmed
  settled --> [*]
  reversed --> [*]
  failed --> [*]
  expired --> [*]
```

**R-10 AGIO authority boundary (Architecture 7)**

```mermaid
flowchart LR
  subgraph PE["PaymentExchange Laravel"]
    OB["Outbox events"]
    API["Internal GET API"]
    ING["Finding ingest, inserts agio_finding case only"]
    CASE["reconciliation_cases"]
    FIN["Wallets, ledger, orders, approvals"]
  end
  subgraph AG["AGIO Python service"]
    CON["Consumer"]
    RUL["Rule engine"]
    DBA["Own investigation database"]
  end
  OB --> CON
  CON --> RUL
  RUL --> API
  RUL --> DBA
  RUL --> ING
  ING --> CASE
  CASE --> HU["Human reviewer"]
  HU --> FIN
  ING -. "no path" .-> FIN
```

**R-11 M09a gate (Roadmap 2)**

```mermaid
flowchart TD
  S["Start of any milestone with a financial-operation flag"] --> Q{"fintech.governance.enforce true and M09a signed off by G3?"}
  Q -->|"no"| SH["Shadow mode only, no effect on balances"]
  Q -->|"yes"| EN["Flag may be enabled"]
  SH --> BC["Boot check refuses true, AT-GATE-01"]
```

**R-12 Compliance and AGIO boundary (Architecture 17)**

```mermaid
flowchart LR
  EV["User and transaction events"] --> TM["Monitoring rules, thresholds owned by compliance"]
  KY["KYC review"] --> RC["RiskCase queue"]
  SC["Screening adapter, fail closed"] --> RC
  TM --> RC
  AF["AGIO finding case"] --> RC
  RC --> CO["Compliance officer decision, four-eyes closure"]
  CO --> EXT["External filing by designated officer, outside the system"]
  CO --> ER["Evidence retention and legal hold"]
```

**R-13 Backup, restore and DR (Architecture 18)**

```mermaid
flowchart LR
  PG["PostgreSQL primary"] -->|"continuous WAL archive"| WAL["Archive storage"]
  PG -->|"daily full backup"| BAK["Backup storage"]
  WAL --> RS["Weekly automated restore to isolated instance"]
  BAK --> RS
  RS --> CK["Checks: row counts, trial balance zero, ledger checksum"]
  CK -->|"fail"| AL["Page on-call"]
  CK --> RP["Report in docs/fintech/reviews"]
  RP --> DR["Annual failover drill compared with RTO and RPO"]
```

---

## 12. Housekeeping

### 12.1 Mermaid validity checklist (apply to every diagram in the four documents)
Quote any node label containing parentheses, commas, slashes or colons; no raw `end` as a node id; `stateDiagram-v2` labels use one colon per transition; `sequenceDiagram` uses `participant X as Name`; `alt/else/end` blocks closed; `erDiagram` attribute lines are `type name`; no trailing text after the closing fence; one diagram per fence. Each diagram added has a one-line caption above it.

### 12.2 Allowed new tables (anything else needs justification in the document)
`rate_snapshots`, `rounding_policies`, `rounding_adjustments`, `idempotency_keys`, `accounting_periods`, `ledger_account_mappings`, `financial_audit_entries`, `approval_requests`, `approval_decisions`, `approval_limits`, `break_glass_grants`, `external_statements`, `external_statement_lines`, `provider_responses`, `unmatched_deposits`, `invariant_check_runs`, `treasury_accounts`, `mfs_transactions`, `mfs_events`. Extended existing tables: `currencies`, `networks`, `asset_networks`, `balance_holds`, `provider_executions`, `outbox_events`, `reconciliation_items`, `reconciliation_cases` (adds type `agio_finding`), `journal_entries`, `ledger_accounts`, `webhook_events`, `blockchain_deposits`, `blockchain_payouts`. Not used: `assets`, `financial_audit_log`, `financial_findings`, `deposit_exceptions`, `workflow_steps`.

### 12.3 Revision log rows (master log in the Roadmap; each document lists its own sections). Source for all rows: `owner review 2026-11-16`.

| Row | Correction | Summary | Documents |
|---|---|---|---|
| RL-01 | 1 | Gap and Roadmap reconciled; traceability finding to milestone to AT; no orphans; counts aligned (57, 158) | Roadmap 11, Appendix B; Gap 0, 2, 3; Audit 9 |
| RL-02 | 2 | FE-M00.1 extended to H1..H9 (request-row races, activity-log PII, outbox relay) | Roadmap 4; Audit 9; Gap 4.3; Architecture 10.2 |
| RL-03 | 3 | M09a mandatory hard gate with minimum permission model, Auditor, step-up | Roadmap 2, 3, 5, 6, 8; Architecture 4.7, 10.2, 14; Audit 7.11; Gap 9.x |
| RL-04 | 4 | INV-PROV-1 added with assessment, design, fault-injection tests | Audit 7.19, H-17; Gap 6.17; Architecture 4.4, 4.12, 6.8; Roadmap M05, M06 |
| RL-05 | 5 | Canonical asset identity and pooled USDT resolution | Audit 7.2, H-18; Gap 1.2, 1.3, 1.12, 1.13; Architecture 4.1.1, 10.3; Roadmap M01, M02 |
| RL-06 | 6 | Holds are off-ledger encumbrances; formula, worked example, invariants | Audit M-21; Gap 4.5; Architecture 4.2, 4.3, 6.9; Roadmap M02, M04 |
| RL-07 | 7 | Treasury and custody architecture and FE-M12 | Audit 7.15, M-25; Gap 12.x; Architecture 15; Roadmap M12 |
| RL-08 | 8 | BDT/MFS scope and FE-M13 | Audit 7.16, M-24; Gap 13.x; Architecture 16; Roadmap M13 |
| RL-09 | 9 | Fraud, AML and compliance scope and FE-M14, gate G4 | Audit 7.17, H-19; Gap 14.x; Architecture 17; Roadmap M14, 6 |
| RL-10 | 10 | NFR targets NFR-01..08 | Audit 7.18, M-23; Gap N.x; Architecture 18; Roadmap FE-QA |
| RL-11 | 11 | Decisions register (16 decided, 31 open); contradictions X1..X21 removed | all four |
| RL-12 | 12 | AGIO non-authoritative invariant with enforcement and tests | Audit 7.12, M-22; Gap 11.19, 11.24; Architecture 6.6, 7, 14; Roadmap M11, M09a |
| RL-13 | extra | Table naming unified (`financial_audit_entries`, `unmatched_deposits`; `workflow_steps` and `deposit_exceptions` dropped) | Architecture 4.4, 6.2, 10.1; Roadmap M03, M05, M06 |
| RL-14 | extra | `app/Policies` absence VERIFIED; "gap analysis 0.16" reference corrected | Architecture 12, 9; Roadmap A7 |
| RL-15 | extra | Appendix B and Appendix A updated (hotfix and milestone mapping, objectives 20 to 25) | Roadmap |
| RL-16 | extra | Gap no-regret list mapped to H1..H9 | Gap 4 |
| RL-17 | extra | `brick/money` wording unified; Q7 limited to the frontend library | Roadmap M01, Q7; Gap S-1; Architecture 9 |
| RL-18 | extra | Stage order and Super Admin mapping sentence corrected | Architecture 10.2 |
| RL-19 | extra | Rate staleness decision moved to Q21 with default | Architecture 13; Roadmap H2 |
| RL-20 | extra | Summary tables and counts refreshed (57 findings, 158 gap rows, 9 hotfixes, 14 milestones, 4 gates, 12 invariants, 192 acceptance tests, 47 decisions) | all four |

### 12.4 New risks (Roadmap section 7)

| ID | Risk | Likelihood | Impact | Mitigation | Owner milestone |
|---|---|---|---|---|---|
| R13 | Hotfix H7 changes lock order and deadlocks | Low | Medium | Fixed lock order request row then wallet row; pg concurrency tests | FE-M00.1 |
| R14 | M09a step-up friction slows bulk admin work | Medium | Medium | TTL and bulk-friendly challenge; shadow period | FE-M09a |
| R15 | Provider cannot be queried by our reference, so ambiguity needs humans | Medium | High | Q33 capability matrix, case workflow, monitoring | FE-M06 |
| R16 | Pooled USDT cannot be attributed to networks | High | High | Q22 options, legacy bucket with aggregate reserve check | FE-M02 |
| R17 | Treasury or custody facts differ from assumptions (keys, wallets) | Medium | High | Q31, no design assumes custody; G2 review | FE-M12 |
| R18 | MFS provider terms or APIs not available | Medium | Medium | Q24, manual flow stays | FE-M13 |
| R19 | Legal answers (licensing, Travel Rule, SAR) change scope | Medium | High | G4, Q17, Q28; no legal conclusions in documents | FE-M14 |
| R20 | NFR targets unreachable on current hosting | Medium | Medium | Q30 baseline first; owner revises targets | FE-QA |

### 12.5 Owner sign-off block (Roadmap section 12) and final STOP

Table with these rows, each having columns `Decision (Approved / Approved with changes / Rejected)`, `Name`, `Role`, `Date`, `Signature or written reference`: documents FE-M00 (all four); FE-M00.1 items H1, H2, H3, H4, H5, H6, H7, H8, H9 (one row each); FE-M09a; FE-M01; each later milestone (M02..M14) as a single row each ("not requested yet"); gates G1, G2, G3, G4 reviewer names; answers to open questions Q1..Q33 (reference to the register); NFR values (Q29). The document ends with exactly this paragraph:

> **STOP.** All work stops after FE-M00 revision 2. Present these four documents to the project owner for review and WRITTEN approval. No implementation, migration, configuration change, test change or infrastructure change for FE-M00.1 or any milestone starts until the owner has signed the block above. Guest Exchange remains unchanged.

### 12.6 Roadmap Appendix A additions (objectives 20 to 25)

| # | Objective | Milestone |
|---|---|---|
| 20 | Provider execution safety (INV-PROV-1) | M05, M06 |
| 21 | Treasury and custody accounting | M12 |
| 22 | BDT/MFS settlement | M13 |
| 23 | Fraud, AML and compliance | M14 |
| 24 | Measurable non-functional targets | FE-QA |
| 25 | AGIO non-authoritative enforcement | M09a, M11 |

### 12.7 Cross-document consistency checklist for the final reviewer
1. Counts: 57 findings (7/19/25/6), 158 gap rows (6/57/70/15/9/1), 9 hotfixes, 14 milestones plus M09a/M09b, 4 gates, 12 invariants, 192 acceptance tests, 16 decided and 31 open, 8 NFRs.
2. No remaining text containing the phrases listed in plan section 5.7.
3. Every document has a Revision log and a Protected modules section; every milestone has the Guest line.
4. Every requirement or milestone item has the eight fields in the order of 1.2.
5. All cited paths exist (rerun `pathscan.ps1`); new paths in `rev2-evidence.md` were read in this revision.
6. Mermaid blocks parse (12.1).
7. No secret values appear; no legal conclusions asserted.
8. The Roadmap ends with the STOP paragraph.
