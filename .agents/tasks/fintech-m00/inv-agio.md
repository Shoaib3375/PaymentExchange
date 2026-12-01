# FE-M00 Investigation: AGIO integration (Laravel side + agio-investigation repo)

Read-only investigation. Paths are relative to `PaymentExchange/` (**L:**) or `agio-investigation/` (**P:**). Line numbers come from the working tree on the investigation date. No secrets are reproduced.

Status labels: IMPLEMENTED, PARTIAL, MISSING, NEEDS_VERIFICATION.

## 0. Corrections to prior notes (`.agents/tasks/agio-*.md`)

The prior notes are stale in several places. Verified against source:

| Prior claim | Actual |
|---|---|
| `OutboxEvent::create()` is called nowhere | Called from 8 sites: `OrderService.php:126,184`, `ScreeningService.php:146`, `Admin/KycController.php:99,134`, `Admin/WithdrawRequestController.php:138,263`, `AuthController.php:89,117,164`, `WalletWithdrawalController.php:202` |
| No RabbitMQ package / service / config | `php-amqplib` publisher at `L:app/Services/OutboxPublisherService.php`, `L:config/rabbitmq.php`, RabbitMQ service in `L:docker-compose.yml:101-115` |
| `PublishOutboxEvents` is an EventBridge stub and unscheduled | Real RabbitMQ publisher with confirms; scheduled every minute at `L:routes/console.php:84-87` |
| No `/internal/` routes | Present at `L:routes/api.php:491-516` (20 GET routes) |
| No `login_attempts` table | `App\Models\LoginAttempt` is used at `InternalInvestigationController.php:70` (table migration NEEDS_VERIFICATION) |

Still true: the `PublishOutboxEvents` locking is ineffective (section 2.3).

## 1. Naming note

No component named "AGIO Sentinel" exists in either repo (`git grep -i sentinel` finds nothing outside unrelated vendor/frontend assets). The AGIO pieces are:

- Laravel: outbox, RabbitMQ publisher, internal investigation API.
- Python `agio-investigation`: the investigation service. It describes itself as "AGIO Intelligent Transaction Investigation service" (`P:pyproject.toml`).

`L:database/migrations/2026_07_29_101300_create_agio_core_tables.php` is named "agio" but creates generic exchange tables (`currencies`, `fee_tiers`, ...). It is not AGIO-investigation related.

## 2. Laravel side

### 2.1 Components

| Component | File | Status |
|---|---|---|
| Event envelope factory (14 event types) | `L:app/Services/OutboxEventFactory.php:25-302` | IMPLEMENTED |
| `outbox_events` table | `L:database/migrations/2026_10_18_181524_create_outbox_events_table.php:14-25` (id, event_id unique, event_type, json payload, published_at, attempts, last_error) | IMPLEMENTED |
| Model | `L:app/Models/OutboxEvent.php` | IMPLEMENTED |
| Publisher command | `L:app/Console/Commands/PublishOutboxEvents.php`, scheduled `L:routes/console.php:84` | PARTIAL (see 2.3) |
| AMQP publisher, topology, confirms | `L:app/Services/OutboxPublisherService.php:70,90-149,190+` (`confirm_select`, exchanges `agio.events`, `agio.dlx`, `agio.retry`, queues `agio.investigation`, `agio.dead_letters`, `agio.retry.60s`) | IMPLEMENTED |
| Internal read API | `L:app/Http/Controllers/Api/Internal/InternalInvestigationController.php` | PARTIAL (see 2.4) |
| Service auth | `L:app/Http/Middleware/VerifyInternalServiceToken.php`, alias `auth.internal` at `L:bootstrap/app.php:38`, token issuer `L:app/Console/Commands/IssueInternalServiceToken.php` | PARTIAL (see 2.5) |
| Laravel tests for outbox | `L:tests/Feature/OutboxEventTest.php` | IMPLEMENTED (coverage depth NEEDS_VERIFICATION) |
| Laravel tests for internal API / token middleware | none found (`git grep` over `tests/`) | MISSING |

### 2.2 Outbox write-side (events emitted)

Emitted event types: `order.created`, `order.status_changed`, `deposit.*` and `payout.verified` factory methods exist (`OutboxEventFactory.php:74-150`) but have no call sites in the `OutboxEvent::create` list above. The Python side confirms this: `P:app/schemas/events.py:44-62` says they are never emitted. Wired types: order.created, order.status_changed, risk_case.opened, user.login.succeeded/failed, withdrawal.submitted/approved/rejected, kyc.approved/rejected.

Not emitted at all (all MISSING):
- ledger journal posted / reversed
- wallet balance change, fund reservation / release
- blockchain deposit recorded, payout broadcast
- webhook received / rejected
- provider execution status change
- reconciliation case opened
- manual adjustments, config or permission changes
- treasury movements

Impact: AGIO only sees the order, withdrawal, KYC, risk and login streams as events. Everything else is reachable only by on-demand pull when an order/withdrawal event triggers an investigation.

Atomicity: the `create` calls are inside the business `DB::transaction` in at least `OrderService` (`OrderService.php:126` is inside the transaction closure). Whether every other site shares the business transaction: NEEDS_VERIFICATION for `AuthController` (lines 89, 117, 164), `WalletWithdrawalController:202`, and `KycController` (prior note says KYC update was not transactional).

Duplicate IDs: the outbox row `event_id` (`OrderService.php:127`) is a fresh `Str::uuid()`, separate from `payload.event_id` generated in `OutboxEventFactory.php:289`. The consumer dedups on the payload `event_id` (`P:app/database/repositories/event_inbox_repository.py`, NEEDS_VERIFICATION of the exact key), so the row key and the message key never match. This hurts audit correlation, not delivery.

### 2.3 Outbox publisher defects (verified)

`PublishOutboxEvents.php:24-31`: `lockForUpdate()` runs inside a `DB::transaction` that returns immediately. The row locks are released at commit, before publishing at line 55. Two concurrent runs can publish the same rows. Mitigation: `withoutOverlapping(1)` in `routes/console.php:86`. That is a cache lock with a 1 minute expiry, so it only protects while a single scheduler runs and the run finishes in under a minute. Duplicates are tolerated downstream (consumer dedup), but at-least-once plus no row claim is a correctness gap.

Other issues:
- Batch all-or-nothing: `publishBatch` + one `wait_for_pending_acks(30.0)` (`OutboxPublisherService.php:121-149`). A NACK or timeout marks all 100 as failed even if some were delivered, and `attempts` is incremented for each (lines 68-77).
- `attempts` is incremented on success too (line 62), so it is not a failure counter.
- Events with `attempts >= 5` are dropped from selection silently (line 26). There is no dead-letter, alert or operator surface for them. `last_error` holds the message but nothing reads it.
- Ordering: `orderBy('created_at')` only. There is no per-entity ordering key beyond routing keys. NEEDS_VERIFICATION of consumer ordering assumptions.
- Messages are not marked persistent or mandatory in the code I read; NEEDS_VERIFICATION in `buildMessage` (`OutboxPublisherService.php`, not read in full).
- Publisher cron is every minute, so the minimum event latency is about 60 s.

### 2.4 Internal investigation API (data contract)

Routes `L:routes/api.php:493-516`, prefix `internal/investigation/v1` (full path `/api/internal/investigation/v1`), middleware `throttle:api`, `auth.internal`. All GET (read only, IMPLEMENTED):

users/{id}/{profile,activity,risk-summary,orders,wallets,ledger,compliance}; orders/{uuid}/{,timeline,blockchain,provider,ledger,reconciliation}; ledger/journal/{uuid}; deposits/{id}; withdrawals/{id}; blockchain/deposits/{id}; risk-cases/{uuid}; providers/{identifier}[/executions].

Observations (controller line refs):
- Responses return raw Eloquent models in many places (`userWallets` :231-235, `userLedger` :242-246, `depositDetail` :266-269, `withdrawalDetail` :274-277, `blockchainDepositDetail` :282-285, `riskCaseDetail` :296-300, `orderBlockchain` :144-155). Which fields leak depends on each model's `$hidden`. NEEDS_VERIFICATION that no addresses, deposit-address metadata, `raw_data`, provider payloads or secrets are exposed. The Python prompt builder redacts `raw_data` (`P:app/intelligence/llm/prompt_builder.py:152`), which implies Laravel does send it.
- Evidence persisted in the Python DB is the full snapshot, so any over-exposure is stored there too.
- `userActivity` returns `activity_log.properties` (:64-68), which may carry old/new values and PII. NEEDS_VERIFICATION.
- Journal postings are exposed via `JournalEntry::with('postings')` (:188-192, :255-257), so the Python side can recompute balance. Reservation data, wallet movements (`WalletLedgerService` records), `webhook_events`, `reconciliation` runs (only per-order cases at :330-337), and system/config audit logs have no endpoints (MISSING).
- No endpoint offers: global duplicate tx_hash lookup, journal imbalance scan, wallet-vs-ledger projection comparison, treasury balances, maker-checker/approval records, admin adjustment records, config-change history. The Python rules therefore cannot see them (section 3.3).
- Pagination: lists with `->get()` are unbounded (`orderLedger`, `orderBlockchain`, `userWallets`, `userLedger`). `userOrders` and `providerExecutions` paginate at 20.
- 404 handling for invalid UUID is explicit (:39-45). Integer id routes use `findOrFail`.
- No API versioning policy or JSON schema file on the Laravel side. The contract is documented in `L:.agents/tasks/agio-investigation-data-contract.md` and mirrored in `P:docs/AGIO_INVESTIGATION_DATA_CONTRACT.md` (identical size 30659 bytes). Contract tests: none on the Laravel side.

### 2.5 Authentication between systems

- Mechanism: Sanctum personal access token with ability `service:internal`, checked in `VerifyInternalServiceToken.php:13-25`. Token is issued by `investigation:issue-token` for a placeholder user `service-investigation@internal.agio` (`IssueInternalServiceToken.php:17-28`) with random 64-char password.
- Gaps:
  - Token created with no expiry (`createToken($name, ['service:internal'])`, :28). Rotation or expiry NEEDS_VERIFICATION in `config/sanctum.php`.
  - Middleware calls `auth()->setUser($token->tokenable)`, so the service acts as a real `users` row. Check that `users` queries or admin listings (user counts, exports) exclude it. NEEDS_VERIFICATION.
  - Does not update `last_used_at` or check `expires_at` manually (relies on `findToken`; Sanctum's `findToken` does not check expiry by itself). NEEDS_VERIFICATION.
  - Command prints the plain token to stdout (:30). It is a CLI operator action, so acceptable, but flag for secrets handling.
  - No IP allow-list or mTLS. Network isolation is the Docker network only.
  - Access to the internal API is not written to an audit log. NEEDS_VERIFICATION (`RequestMetrics` skips internal endpoints per `app/Http/Middleware/RequestMetrics.php:40`).
- Python side is the only caller. It sends `Authorization: Bearer <LARAVEL_SERVICE_TOKEN>` and `X-Service: agio-investigation` (`P:app/integrations/laravel/client.py:134-138`).

### 2.6 Infrastructure (Laravel)

- RabbitMQ 3.13 container with healthcheck, vhost `agio`, `L:docker-compose.yml:101-115`; app env at :199-208.
- Default broker credentials in `L:.env.example:215-216` and in compose defaults (`agio` / `agio_secret`). Dev defaults; production override required. They are weak fallbacks that would apply silently if env is unset. Flag as a risk.
- Queue worker / scheduler container presence for the outbox command: NEEDS_VERIFICATION (the compose file was read only around the app service).

## 3. Python repo `agio-investigation`

### 3.1 Architecture (verified)

- FastAPI + SQLAlchemy async + Alembic + aio-pika + httpx + structlog (`P:pyproject.toml`). Python >= 3.12.
- Own PostgreSQL database `agio_investigation` (compose service on host port 5437). No connection to Laravel's DB; only the HTTP internal API is used. `P:.env.example` says "Never connect to Laravel's paymentexchange DB".
- Flow: RabbitMQ consumer (`P:app/messaging/consumer.py`) → `handlers.py` validates envelope, writes `event_inbox` (idempotent insert via `insert_if_not_exists`), ACKs after commit, then runs `InvestigationOrchestrator` as an `asyncio.create_task` (`handlers.py:127-132`) → evidence collection via Laravel API → `RuleEngine` → report → optional LLM report → status `completed` or `review_required`.
- Admin API `P:app/api/v1/investigations.py`: GET list/detail/evidence/timeline/findings/report; POST feedback and request-review. All behind `AdminAuth`.
- DB tables (migrations `P:migrations/versions/0001-0003`): event_inbox, investigations, evidence_records, investigation_findings, investigation_reports, investigation_feedback. `evidence_records` store the snapshot JSON plus a SHA-256 of canonical JSON (`P:app/investigation/evidence_collector.py:86-89`).

### 3.2 Read-only status

- Laravel access is read-only: `LaravelClient` and `EvidenceClient` make only GET calls (all POSTs in `app/` are the OpenAI call and the service's own admin endpoints; Laravel side exposes only GET routes). IMPLEMENTED.
- No write-back to Laravel: no endpoint, no queue publish. `request-review` (`investigations.py:370`) only updates the local status. "Feedback" (:312) is local. IMPLEMENTED. Consequence: findings never become a Laravel-side case. A human must look at the Python admin API. No integration with Laravel admin UI or `reconciliation_cases` (MISSING).
- Evidence integrity: SHA-256 hash is stored, but no code re-verifies it, and no signature or chain exists. Evidence rows are not guarded as append-only at the DB level (no trigger/permission seen). NEEDS_VERIFICATION in the migrations.
- Retention worker hard-deletes `event_inbox` rows (>30 days, processed only) and whole completed investigations (>90 days) with cascades (`P:app/workers/retention.py:99-156`). This destroys evidence snapshots after 90 days. It conflicts with the "preserve original financial evidence" principle unless Laravel keeps the originals indefinitely. Needs a decision on retention policy (flag for the roadmap, not changed here).

### 3.3 Deterministic rule inventory vs required detections

Rules live in `P:app/investigation/rules/*.py`; the engine is `engine.py:42-164`. Evidence types consumed: order, timeline, blockchain, provider, ledger, reconciliation, account, risk, compliance, wallet. The engine only runs five analyzers (order, blockchain, provider, ledger, account); `risk`, `compliance`, `wallet` and `reconciliation` snapshots are loaded into the context but no analyzer rule I found reads `wallet` or `reconciliation` except via `ORDER_RECONCILIATION_REQUIRED` which reads order status (NEEDS_VERIFICATION per rule file).

Rule codes found (file:line):
- order_analyzer: ORDER_EVIDENCE_MISSING :52, ORDER_AWAITING_DEPOSIT_TIMEOUT :77, ORDER_DEPOSIT_UNCONFIRMED_TIMEOUT :99, ORDER_AMOUNT_MISMATCH :118, ORDER_RECONCILIATION_REQUIRED :136, ORDER_STUCK_INTERMEDIATE_STATUS :160, ORDER_COMPLETED_MISSING_DEPOSIT_EVIDENCE :182, ORDER_COMPLETED_MISSING_PAYOUT_EVIDENCE :197, ORDER_FAILED_NO_TIMELINE :215. Thresholds hard-coded at :25-29 (2h, 4h, 1h, 6h).
- blockchain_analyzer: BLOCKCHAIN_DEPOSIT_UNDERPAID / OVERPAID :59/:69, BLOCKCHAIN_CONFIRMATION_DELAY :99 (2h, :34), BLOCKCHAIN_DUPLICATE_TX_HASH :126, BLOCKCHAIN_PAYOUT_ADDRESS_MISMATCH :148, BLOCKCHAIN_NO_CONFIRMED_DEPOSIT :170.
- provider_analyzer: PROVIDER_EXECUTION_PENDING_TIMEOUT :53 (1h), PROVIDER_EXECUTION_AMOUNT_MISMATCH :76, PROVIDER_REPEATED_EXECUTION_FAILURES :95, PROVIDER_EXECUTION_FAILED :113, PROVIDER_COMPLETED_ORDER_NO_EXECUTION :133.
- ledger_analyzer: LEDGER_EVIDENCE_MISSING :38, LEDGER_MISSING_JOURNAL :55, LEDGER_JOURNAL_REVERSED :77, LEDGER_JOURNAL_PENDING :95, LEDGER_POSTING_IMBALANCE :118 (CRITICAL; tolerance 1e-8 at :24, Decimal math).
- account_analyzer: ACCOUNT_MULTIPLE_OPEN_RISK_CASES (threshold 2), ACCOUNT_KYC_NOT_APPROVED, ACCOUNT_STATUS_RESTRICTED, ACCOUNT_STUB_SCREENING_RESULT, ACCOUNT_HAS_FLAGGED_ORDERS.

Coverage against the required detection list:

| Required detection | Status | Basis |
|---|---|---|
| Unbalanced journals | PARTIAL | LD-004 per journal tied to one order. Tolerance 1e-8 is non-zero, and it is not a global scan. Per-order evidence only. |
| Duplicate postings | MISSING | no rule |
| Duplicate provider transactions | MISSING | only PROVIDER_REPEATED_EXECUTION_FAILURES (failures, not duplicates) |
| Duplicate blockchain txs | PARTIAL | BC-003 only compares deposits within the same order's evidence, not globally |
| Duplicate webhooks | MISSING | no webhook evidence endpoint or rule |
| Missing ledger entries | PARTIAL | LD-001/LD-002 for completed orders only. Withdrawals, deposits, fees, refunds not covered. |
| Projection drift (wallet balance vs ledger) | MISSING | `wallet` evidence is loaded (`engine.py:90`) but no analyzer uses it. No ledger-vs-wallet balance endpoint. |
| Negative balances | MISSING | no rule |
| Orphan reservations | MISSING | no reservation concept in evidence |
| Stalled workflows | PARTIAL | ORD-001/002/005, PR-001, BC-002. Time based. Event-triggered, so a stalled order that emits no further events is never examined (no sweeper/scheduler found in `main.py`; NEEDS_VERIFICATION). |
| Unverified provider status | PARTIAL | PR-005, ORD-006; not a status-vs-provider-API verification |
| Amount mismatch | IMPLEMENTED | BC-001, ORD-003, PR-002 |
| Asset/network mismatch | MISSING | `network_identifier` is only quoted in a description; no comparison against order network/asset |
| Delayed settlements | PARTIAL | `settlement_pending` is in the stuck-status set (`order_analyzer.py:32-39`) |
| Unauthorized adjustments | MISSING | no data source |
| Maker-checker violations | MISSING | withdrawal approval event has `approved_by` (`OutboxEventFactory.php:169-183`) but no rule compares requester and approver |
| Config changes | MISSING | no event or endpoint |
| Unexplained treasury movements | MISSING | no treasury data |

Engine behavior defects:
- `engine.py:110-115`: analyzer exceptions are logged and swallowed. A broken rule yields "no findings", which looks like a clean result. Orchestrator also swallows engine failure ("Non-fatal: proceed to report with empty findings", `orchestrator.py:129-131`). That is fail-open for a detection control.
- `engine.py:126-155`: dedup by `finding_code` alone per investigation. A second imbalance in a different journal, or a second duplicate tx, produces the same code and is dropped. Real findings are lost within the same run.
- No false-positive suppression or resolution workflow, and no rule coverage metrics.
- Thresholds are constants, not config.

### 3.4 Triggering model

- `P:app/investigation/investigation_service.py:27-65`: event types map to investigation types; only order statuses in `_TRIGGERING_STATUSES` trigger order investigations. Login and KYC events map to `account_risk`. Whether login events actually create investigations: NEEDS_VERIFICATION (rest of `get_or_create_for_event`).
- `order.status_changed` triggers only on listed statuses. A `completed` order is not in `_TRIGGERING_STATUSES`, so rules like LD-001 (completed order without journals) fire only if some later trigger runs on that order. NEEDS_VERIFICATION of `get_or_create_for_event` for `completed`.
- No periodic or batch scan. Reconciliation-style detection across the whole ledger is not available.
- Handler failure semantics: DB failure returns without ACK/NACK (`handlers.py:99-108`); the message stays unacked until channel close (aio-pika), so redelivery depends on connection drop. NEEDS_VERIFICATION. Orchestrator runs as a fire-and-forget task after ACK (:127-132). If the process dies after ACK and before completion, the investigation stays in `collecting/analyzing`, and no recovery sweep exists in `main.py`. Inbox status `processing` is not re-driven. NEEDS_VERIFICATION.

### 3.5 LLM and RAG

- LLM provider `disabled` by default (`P:app/core/config.py:55`; `.env.example`). `openai` optional (`P:app/intelligence/llm/openai_provider.py`, httpx, no SDK).
- Non-authoritative design is IMPLEMENTED:
  - Findings are produced only by `RuleEngine` with `source = deterministic_rule` (`engine.py:150`, `base.py:41-42`).
  - The LLM pass runs after the engine (`orchestrator.py:133-150`) and writes only a new versioned `InvestigationReport` (`explainer.py:130-165`). It never writes findings, never calls Laravel, has no tool use. System prompt forbids approval, record changes and AML verdicts (`prompt_builder.py:34-68`). Mandatory limitation text appended (`explainer.py:145-148`). Model name and prompt version are stored.
  - Evidence passes through sanitizer: keys matching secret-like patterns redacted, `raw_data` redacted, IPv4 last octet masked (`prompt_builder.py:28-32,145-170`).
- Gaps:
  - `_validate_facts` (`explainer.py:177-201`) drops invalid evidence IDs but keeps the statement. A fact whose references are all invalid is kept with an empty `evidence_ids` list, so the stored "observed fact" is ungrounded. Needs a decision (drop vs mark unverified).
  - No numeric/address cross-check of LLM text against evidence (docstring claims "never becomes the source of amounts" but this is enforced only by prompt).
  - The stored report with `model_name` set is the latest `report_version`. Whether the admin API returns the newest (LLM) version by default, hiding the deterministic report: NEEDS_VERIFICATION (`investigations.py:278-300`).
  - Sanitizer pattern list omits a plain `key` substring, `address`, `email`, names; user PII and wallet/blockchain addresses are sent to the external LLM. The docstring (`:12-14`) lists "key" but the regex (`:28-32`) matches only `api_key`. NEEDS_VERIFICATION of data-sharing approval. Prompt-injection defense is prompt-only.
- RAG: MISSING by design. `P:README.md:48-56` marks PY-M08 as future/optional. No pgvector, embedding or retrieval code under `app/`. `EMBEDDING_PROVIDER=disabled` in `.env.example`. The task description's "with RAG" does not match the code.

### 3.6 Python-side auth and security

- Admin API: single static bearer key `ADMIN_API_KEY` (`P:app/api/dependencies.py:37-63`). Comparison uses `!=` (not constant-time), no per-user identity, no RBAC, no audit of who viewed evidence. Docstring itself says "Replace with JWT / RBAC before production". Fails closed with 503 when unset (good).
- Feedback records have no authenticated user identity (the key is shared). That blocks maker-checker/segregation-of-duties on investigation review. NEEDS_VERIFICATION of `FeedbackOut` fields.
- `.env` exists in the working directory and is gitignored (`.gitignore`; `git ls-files` does not list `.env`). It contains keys for the service token, LLM key and admin key. Values not read or reproduced here.
- Docker: compose has hardcoded DB password and broker credentials in `P:docker-compose.yml` (`POSTGRES_PASSWORD: local_password`, `RABBITMQ_URL` with default `agio` user) overriding env_file. Dev-only; production override needed. Ports 5437 (DB) and 8001 (API) published to the host.
- Dockerfile: multi-stage, python 3.12.9-slim, non-root uid 1001, healthcheck on `/api/v1/health`, single uvicorn worker (`P:Dockerfile`). Alembic migrations are copied but not run in CMD; how migrations are applied in deployment: NEEDS_VERIFICATION.
- Join to Laravel's network `paymentexchange_payment-exchange` (external, `P:docker-compose.yml`).
- `/api/v1/metrics`, `/health`, `/ready` have no auth (`health.py:19-93`). `/ready` calls an external URL via httpx (`health.py:64`; target NEEDS_VERIFICATION).

### 3.7 Tests (Python)

- 236 `test_*` functions (grep count): test_api 37, test_consumer 6, test_health 2, test_investigation 30, test_laravel_client 18, test_laravel_schemas 19, test_llm 48, test_production 19, test_rule_engine 57.
- Markers `requires_db` (needs 127.0.0.1:5437) and `requires_laravel` (needs live Laravel with token), `P:pyproject.toml`.
- I could not run them: the default `python` (3.13) here has no pytest installed. Pass/fail state is NEEDS_VERIFICATION. A `.pytest_cache/v/cache/lastfailed` of 2 bytes (`{}`) suggests the last local run had no failures. Treat as a hint only.
- Rule engine tests exist for all five analyzers (57 tests in `test_rule_engine.py`); no tests for duplicate-code dedup loss or for fail-open analyzer exceptions (NEEDS_VERIFICATION by grep).
- There is no CI config in the repo (no `.github`, no pipeline file seen in the file listing). MISSING.

### 3.8 Git state

- Python repo has 5 commits (PY-M00 to PY-M09). `git status` clean at time of review.
- PaymentExchange repo has other uncommitted changes? Not checked; no modification made by this investigation other than this findings file.

## 4. Feature classification (AGIO scope only)

| Feature (FE objective 19 and related) | Class |
|---|---|
| Event outbox to broker for AGIO | PARTIALLY_IMPLEMENTED (works, defects in 2.3, coverage limited in 2.2) |
| Internal read API for evidence | PARTIALLY_IMPLEMENTED |
| Service-to-service auth | PARTIALLY_IMPLEMENTED / NEEDS_REFACTORING (no expiry, user-row identity) |
| Evidence preservation with hash | PARTIALLY_IMPLEMENTED (hash stored, not verified, retention deletes it) |
| Deterministic financial detection rules | PARTIALLY_IMPLEMENTED (order-centric; most invariants MISSING) |
| Scheduled global reconciliation / invariant scans | MISSING |
| LLM as non-authoritative explainer | IMPLEMENTED with gaps (3.5) |
| RAG | MISSING (declared future) |
| Write-back of findings to Laravel cases | MISSING |
| Maker-checker / unauthorized adjustment / config-change detection | MISSING |
| Human-review identity and audit in AGIO | MISSING |
| Python tests | IMPLEMENTED (not run) |
| Python CI | MISSING |
| Docker for Python service | IMPLEMENTED (dev-grade) |

## 5. Risks, ranked

1. Detection is fail-open: swallowed analyzer errors (3.3) and finding-code dedup drop real findings.
2. Rules cover per-order evidence only; the critical invariants the handbook requires (duplicates, drift, negative balance, orphan reservations, treasury) have no data feed and no rule.
3. Outbox publisher lock is ineffective, attempts semantic is wrong, and events past 5 attempts stall silently.
4. Retention deletes evidence after 90 days; contradicts "no lost data" unless Laravel is the permanent store.
5. Single shared admin key, no reviewer identity, so no segregation of duties in the AGIO review loop.
6. Service token has no expiry and uses a normal user row.
7. Raw model responses on the internal API plus external LLM mean financial/PII data may leave the platform. Needs an explicit data-sharing decision.
8. Weak default broker/DB credentials in compose files.

## 6. Recommendations for the roadmap (design only, nothing changed)

- Fix the outbox claim (select with `FOR UPDATE SKIP LOCKED` and publish in the same transaction, or claim-token column), per-message confirm tracking, separate `attempts` from `published`, alert on `attempts >= max`. Use one event id for row and payload.
- Add outbox events and internal endpoints for: ledger journals, wallet movements and reservations, webhook events, reconciliation runs, adjustments, config changes, approvals, treasury.
- Make analyzers fail-closed (mark investigation `analysis_failed`), and dedup by (code, subject id).
- Add scheduled invariant scans on the Laravel side (the ledger source of truth) and have AGIO consume the results as evidence, rather than re-deriving from per-order snapshots.
- Replace the admin key with per-user auth and record the reviewer identity. Add service-token expiry/rotation, and a dedicated non-user principal.
- Define retention (append-only evidence store, archive rather than delete).
- Keep the LLM disabled by default; drop or flag ungrounded facts; extend the sanitizer to addresses and PII before enabling OpenAI.
- Add Laravel feature tests for the internal API and token middleware, a contract test shared by both repos, and Python CI.

## 7. NEEDS_VERIFICATION list (consolidated)

1. Transaction scope of each `OutboxEvent::create` site except `OrderService`.
2. `buildMessage` delivery mode (persistent) and `mandatory` flag.
3. Models' `$hidden` and what the internal endpoints expose.
4. `login_attempts` migration present and in sync.
5. Sanctum expiry config and the service user's exclusion from user listings.
6. Existence of a queue/scheduler container running `schedule:work`.
7. Consumer ack/nack behavior on DB failure and recovery of stuck `collecting`/`analyzing` investigations after crash.
8. Rest of `get_or_create_for_event`: which events create investigations (`completed` order, login events).
9. Admin API default report version (LLM vs deterministic).
10. Whether evidence tables are protected from update/delete beyond application code.
11. Python test results (pytest not installed in the default interpreter).
12. Alembic migration execution in deployment.
13. `/ready` target URL.
14. Whether `reconciliation`/`wallet` snapshots are used by any rule other than those listed.
