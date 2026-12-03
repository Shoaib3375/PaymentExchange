# AGIO Sentinel verification (FE-M11.4)

Method: read-only inspection. Nothing was built, run, deployed or modified in `agio-investigation` or `agio-sentinel`. No AWS call was made and no Sentinel test was executed, so every runtime claim below is NEEDS_VERIFICATION unless a file proves it.

This document does not claim AML or compliance certification for any component.

## 1. Headline finding

The FE-M00 audit (`.agents/tasks/fintech-m00/inv-agio.md`, `FINTECH_GAP_ANALYSIS.md` row 19, roadmap A20) concluded that no Sentinel exists. That search covered only `PaymentExchange` and `agio-investigation`.

A third directory exists next to them, outside both workspace folders: `e:\laravel\payments\agio-sentinel`. It is a TypeScript / Serverless Framework / AWS Lambda project named `agio-sentinel`. It is not a git repository (`git status` fails there), so it has no history, no remote and no review trail.

Sentinel is therefore PARTIALLY_IMPLEMENTED as code, with no verified deployment, and it is not connected to PaymentExchange as built. The earlier "does not exist" statement is superseded for the code and infrastructure definition. It stays accurate for the integration.

Other candidates found by search and rejected: `laravel/sentinel` in `composer.lock` (a Laravel Framework package, unrelated), `sentinelRef` in the frontend (React scroll refs), `AssetKey` "native sentinel" (a value marker), and a role-permission test named "...sentinel".

## 2. Component classification

| # | Component | Status | Evidence |
|---|---|---|---|
| 1 | Backend code, TypeScript | PARTIALLY_IMPLEMENTED | `agio-sentinel/src/domain/*.ts`, `src/functions/*.ts`, `src/infrastructure/dynamodb/*.ts`, `package.json` (TypeScript 5, Node 22 target) |
| 2 | Lambda handlers | PARTIALLY_IMPLEMENTED | `src/functions/risk-worker.ts` (SQS batch handler), `src/functions/admin-api.ts` (API Gateway handler). `src/index.ts` is the scaffold stub (`console.log`). No `alert-worker.ts` exists |
| 3 | Event consumer | PARTIALLY_IMPLEMENTED | `risk-worker.ts` consumes SQS, parses a CloudEvents-shaped body (`src/shared/schemas.ts` `CloudEventSchema`), dedupes on event id in DynamoDB (`event-state.ts`), reports batch item failures. It has no schema-version gate and no per-event-type routing |
| 4 | Event schemas | PARTIALLY_IMPLEMENTED | `src/shared/schemas.ts`: `CloudEventSchema`, `ExchangeOrderCreatedV1Schema`, `WithdrawalRequestedV1Schema`. The two V1 schemas are defined but never used by the worker (it only parses the CloudEvent wrapper). None matches the PaymentExchange envelope (see section 4) |
| 5 | Risk rules engine | PARTIALLY_IMPLEMENTED | `src/domain/risk-engine.ts` runs two rules: `repeated-failures` (20 points, 3 or more failures) and `high-activity` (25 points, more than 10 events). `RepeatedWithdrawalsRule` is a stub returning null and is not registered. Score cap 100, levels low/medium/high, rule version `1.0.0` |
| 6 | Rule inputs | MISSING | `risk-worker.ts` passes a hard-coded context (`recentFailures: 0`, `recentActivityCount: 1`, `totalAmount24h: 0`) with a `TODO: Fetch user history`. With real traffic both rules can never fire |
| 7 | Rules for the 14 deterministic categories | MISSING | None of the 14 categories in `AGIO_RULE_HANDOFF.md` exists in Sentinel. Existing rules are user-velocity heuristics only |
| 8 | Unit tests | PARTIALLY_IMPLEMENTED | `tests/unit/risk-engine.test.ts` has 3 tests for the engine. Worker, schemas, DynamoDB and admin API have no tests. `package.json` has no `test` script (only `build`). Not executed in this step |
| 9 | Persistence | IMPLEMENTED (definition) | `serverless.yml` defines four DynamoDB tables (assessments, cases, event-state with TTL, audit). Writers in `src/infrastructure/dynamodb/` |
| 10 | Queueing | IMPLEMENTED (definition) | `serverless.yml`: `RiskQueue` (visibility 60 s, redrive after 5 receives) and `RiskDeadLetterQueue` (14 days retention) |
| 11 | Event routing | PARTIALLY_IMPLEMENTED | `serverless.yml` `SentinelEventBusRule` matches `source` prefix `paymentexchange.` and targets the queue. It sits on the AWS default event bus. No custom bus, no `detail-type` filter |
| 12 | IAM | PARTIALLY_IMPLEMENTED | Role grants `PutItem/GetItem/UpdateItem/Query` on the four tables. `admin-api.ts` calls `Scan`, which is not granted, so `GET /cases` fails with access denied when deployed as written |
| 13 | Admin API | PARTIALLY_IMPLEMENTED | Routes `/health`, `/cases`, `/cases/{caseId}`, `/cases/{caseId}/review` in `serverless.yml`. No `authorizer` is configured on any route and `admin-api.ts` checks no identity. Review decisions are not validated and the actor is not recorded in the audit item. A review always sets status `closed` |
| 14 | Case creation | PARTIALLY_IMPLEMENTED | `cases.ts` creates a case when `recommendedAction == 'review'`. It uses `Math.random()` ids, creates a new case per event with no case-per-subject dedupe, and the assessment id uses `Math.random()` too |
| 15 | Alerts | MISSING | `tasks.md` Milestone 05 item 3 marks `alert-worker.ts` done. No such file, function or SNS/notification resource exists |
| 16 | Observability | MISSING | `tasks.md` M06 marks Powertools logging and CloudWatch alarms done. Neither dependency nor alarm resource exists (`package.json`, `serverless.yml`). Only `console.log` |
| 17 | Backups / retention | PARTIALLY_IMPLEMENTED | TTL exists on the event-state table only. No point-in-time recovery, no backup config for other tables |
| 18 | AWS infrastructure as code | IMPLEMENTED (definition) | `serverless.yml` (Serverless Framework, `nodejs22.x`, `arm64`, region `ap-southeast-1`). No SAM, CDK or Terraform files found in any of the three directories |
| 19 | AWS deployment | NEEDS_VERIFICATION | `tasks.md` says "Deploy to dev stage" is done. No `.serverless/` output, no stack outputs, no CloudFormation template, no CI file. No proof either way. `.env` in `agio-sentinel` holds AWS credential variable names and a local DynamoDB endpoint (values not read or recorded here) |
| 20 | PaymentExchange to Sentinel publisher | MISSING | `composer.json` has no AWS SDK or EventBridge client. `grep` for `EventBridge`, `PutEvents`, `specversion`, `cloudevent` in `app`, `config`, `routes`, `tests` finds nothing. `PublishOutboxEvents` publishes to RabbitMQ only (`OutboxPublisherService`). `agio-sentinel/tasks.md` M04 "Verify Sentinel receives real events from PaymentExchange" is marked done without evidence in either repo. It cites a path `E:\laravel\payments\paymentexchange` |
| 21 | Event format compatibility | MISSING | Sentinel expects CloudEvents (`specversion`, `id`, `source`, `type`, `subject`, `time`, `datacontenttype`) and rule source prefix `paymentexchange.`. PaymentExchange emits `event_id`, `event_type`, `event_version`, `entity`, `data`. No adapter exists |
| 22 | Independence from financial execution | IMPLEMENTED (by construction) | Sentinel code has no calls to PaymentExchange, no wallet/ledger/withdrawal code, and IAM grants only its own tables. `recommendedAction` has `block` as a type but `recommendAction()` never returns it ("in v1, even high is just review") |
| 23 | Human decision path | PARTIALLY_IMPLEMENTED | Review endpoint exists but is unauthenticated (item 13). It does not feed back into Laravel, which matches the locked boundary that human approval stays outside Sentinel |
| 24 | Python investigation integration | MISSING | No reference to Sentinel in `agio-investigation` (search for "sentinel" returns nothing). Sentinel `userRef`/`orderId` are not linked to `investigation_ref` or a Laravel opaque id |
| 25 | Version control and release | MISSING | `agio-sentinel` is not a git repository, has `.DS_Store` and `.idea` files, `dist/` is absent, `node_modules` present |
| 26 | Compliance claims | NOT CLAIMED | `agio-sentinel/tasks.md` "Final security review and documentation" is marked done with no document. No AML claims found in code. This verification makes none |

Legend: IMPLEMENTED means the artifact exists and does what the file says. It does not mean tested in production. IMPLEMENTED (definition) means infrastructure is declared, not proven deployed.

## 3. Python investigation service (read-only summary)

Detailed per-rule findings are in `AGIO_RULE_HANDOFF.md`.

| Capability | Status | Evidence |
|---|---|---|
| Deterministic rule engine | IMPLEMENTED | `agio-investigation/app/investigation/rules/` (5 analyzers: order, blockchain, provider, ledger, account; `engine.py`). README says 26 rules, a count of finding codes in source gives about 28. Not re-run |
| Ledger analyzer | PARTIALLY_IMPLEMENTED | `ledger_analyzer.py`: missing journal, reversed, pending, debit/credit imbalance (Decimal, tolerance 1e-8). Order-scoped, completed orders only, reads `postings` not `entries`, no per-currency balance |
| Event consumer | IMPLEMENTED | `app/messaging/consumer.py`, `handlers.py`, inbox dedupe. Allow list excludes reconciliation, workflow and system events |
| Laravel client | PARTIALLY_IMPLEMENTED | `app/integrations/laravel/*.py`. Calls the pre-existing GET endpoints (`/orders`, `/users`, `/providers`, `/ledger`, `/risk-cases`). No client for the 12 new FE-M11.1 families. Uses a bearer token and the older `service:internal` ability |
| LLM explanation | IMPLEMENTED, off by default | `app/intelligence/llm/*`, `llm_provider="disabled"` default, structured output, prompt says no financial or AML verdicts |
| Prompt redaction | PARTIALLY_IMPLEMENTED | `prompt_builder.py` `_sanitise_snapshot`: redacts keys matching `password|token|secret|api_key|private|seed|mnemonic|otp|two_factor|recovery|credential|webhook|tatum|bearer|authorization`, replaces `raw_data`, masks IPv4 last octet. The module docstring also promises `key`, `2fa`; the regex does not match a bare `key` or `2fa`. No redaction of emails, names, wallet or destination addresses, IPv6, or free-text values. Not exercised in this step |
| RAG | MISSING | README marks PY-M08 "future optional". No embedding, vector store or retrieval code found |
| Write access to Laravel | NONE FOUND | Client uses `GET` only |
| Own database | IMPLEMENTED | Separate Postgres (SQLAlchemy/Alembic), `investigation_*`, `event_inbox`, evidence records with content hash |

## 4. Event envelope mismatch (three formats)

| Field | PaymentExchange wire (RabbitMQ) | agio-investigation validator | agio-sentinel validator |
|---|---|---|---|
| Id | `event_id` | `event_id` | `id` |
| Type | `event_type` | `event_type` (allow list) | `type` |
| Version | `event_version` | `event_version == "1.0"` | `specversion` (any string) |
| Time | `occurred_at` | `occurred_at` | `time` |
| Subject | `entity.type/id` | `entity.type/id` | `subject` (required) |
| Source | `producer` | `producer` | `source` (rule needs prefix `paymentexchange.`) |
| Body | `data` | `data` | `data` |

Python and Laravel agree. Sentinel agrees with neither. Any Sentinel integration needs an adapter owned by the owner (EventBridge publisher in Laravel or an RabbitMQ-to-EventBridge bridge). That is a new transport and a decision, and FE-M11.3 does not add it.

## 5. Risks if Sentinel were connected as it stands

1. Admin API without authorizer: anyone who can reach the endpoint can list cases and close them.
2. Hard-coded rule context: assessments would show low risk for everything, which can look like a clean result.
3. Unmatched `Scan` permission: case listing fails after deploy.
4. `userRef` from `event.data.userRef` is absent in the PaymentExchange payloads (they carry `user_id`), so `userRef` becomes `unknown`.
5. Case-per-event creation with random ids floods reviewers and breaks dedupe by subject.
6. Event-state dedupe writes `processing` before work and a crash leaves it as a duplicate on redelivery, so a failed message is skipped rather than retried.

7. An EventBridge rule delivers its standard wrapper (`detail-type`, `source`, `detail`) to SQS. The rule has no input transformer, and `risk-worker.ts` parses the body itself as a CloudEvent (its own comment says the event "is in `detail`"). The parse would reject real EventBridge deliveries and send them to the dead-letter queue after 5 tries.

These are findings only. Nothing was fixed.

## 6. What the owner must confirm

1. Is `e:\laravel\payments\agio-sentinel` the Sentinel you meant? Where is its real repository and remote? Should it be put under git?
2. Is any stack deployed (AWS account, stage `dev`, region `ap-southeast-1`)? Provide the CloudFormation stack name and outputs, or confirm none exists. Was the `.env` in `agio-sentinel` created with real AWS keys? If so, rotate them and keep the file out of backups and chats.
3. Did "Verify Sentinel receives real events from PaymentExchange" ever happen? By which publisher? The repository has no code for it.
4. Transport decision: Sentinel via EventBridge/SQS (current Sentinel design) or via RabbitMQ (current Laravel design). Who builds the bridge?
5. Which event types should Sentinel see, and should guest orders be excluded? FE-M11.3 excludes them for the investigation queue only.
6. Authentication for the Sentinel admin API and who may close cases. Should a Sentinel review decision ever reach Laravel? The locked decision says human approval stays outside Sentinel and Python.
7. Does Sentinel stay at 2 velocity rules, or should the deterministic rules in `AGIO_RULE_HANDOFF.md` move into Sentinel, into Python, or be split? The handoff proposes a split but implements nothing.
8. The `tasks.md` items marked done without matching code (alert worker, Powertools, alarms, backups, security review): correct the checklist or provide the missing artifacts.
9. Real-data readiness: confirm that AML/compliance wording stays out of all customer and regulator-facing material until an authorized compliance process exists.
