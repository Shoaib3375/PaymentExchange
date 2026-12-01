# FE-M02 Report — Authoritative double-entry ledger (shadow build)

Milestone: FE-M02. Parts 1 (schema, models, immutability) and 2 (posting service, reversals,
adjustments, period close, trial balance, shadow compare, architectural guard, tests, docs).
Everything shadow-only: `fintech.ledger.enabled` defaults OFF; not called by any live flow.
Guest Exchange untouched. No commits, no staging.

## Implemented features

- **LedgerPostingService** (`app/Domain/Ledger/LedgerPostingService.php`): the only writer of v2
  ledger data. `post()` (12-step transaction), `reverse()` (full mirror), `correct()` (partial
  compensating), `adjustDifference()` (delta only). Validation, per-asset balance, idempotency
  (DB unique key + content hash), consistent lock order (original journal → period → accounts
  ascending), non-negative check, atomic persist with audit evidence and outbox event in the same
  transaction, returns posting reference.
- **AccountingPeriodService::close()**: takes period FOR UPDATE, requires no pending journals and
  per-asset balance, records trial_balance_hash, audit event, outbox event. Closed period is
  final (DB trigger).
- **TrialBalance** + `fintech:ledger-trial-balance` command: read-only per-asset totals,
  per-account balances, 10 integrity checks. No apply/fix option. REPEATABLE READ READ ONLY.
- **Shadow compare** `fintech:ledger-shadow-compare`: dry-run wallet-vs-ledger comparison.
  `--apply` refused.
- **Architectural guard** `NoDirectBalanceUpdateTest`: scanner + frozen baseline prevents new
  code from writing ledger tables or balances directly; caller allow-list empty; ledger domain
  isolated from holds/wallets/guest; commands read-only; AGIO never an actor.
- **Concurrency tests** (AT-M02-05): two concurrent debits (exactly one succeeds, no overdraw),
  lock order (opposite-order journals, no deadlock), duplicate idempotency (replay).
- **Property test** (AT-M02-06): seeded random ops keep trial balance zero per asset.
- **Chart of accounts** (Part 1): configurable types and mappings, all PROPOSED/disabled.
- **DB immutability** (Part 1): triggers on postings, journals, periods, accounts, audit events.

## Existing files modified (additive only)

- `app/Models/JournalEntry.php`, `LedgerPosting.php`, `LedgerAccount.php` — Part 1 only (fillable,
  casts, v2 scope guards, hidden columns). No Part 2 edits.
- `app/Domain/Ledger/AccountingPeriodService.php` — added `close()` and constructor dependencies.
- `config/fintech.php` — added `reference_types` to the `ledger` block.
- `phpunit.xml` — excluded `tests/Feature/Ledger/Concurrency` from the default Feature testsuite.

## New files

Code: `app/Domain/Ledger/{LedgerPostingService,LedgerFlags,ActorRules,JournalDraft,JournalLine,
CorrectionRequest,PostingResult,ContentHasher,LedgerAmounts,LedgerAssetResolver,LedgerOutboxWriter,
OutboxTableWriter,LedgerAuditWriter,LedgerBalanceReader,TrialBalance}.php`; 10 exception classes
in `app/Domain/Ledger/Exceptions/`; `app/Console/Commands/{LedgerTrialBalance,LedgerShadowCompare}.php`.
Tests: 12 test files in `tests/Feature/Ledger/` (including `Concurrency/ConcurrencyTest.php`),
`tests/Support/ledger_concurrency_worker.php`, `tests/Unit/Architecture/NoDirectBalanceUpdateTest.php`,
`tests/Unit/Architecture/baseline_balance_writers.txt`.
Docs: `docs/fintech/{DOUBLE_ENTRY_LEDGER,FINANCIAL_INVARIANTS,CHART_OF_ACCOUNTS}.md`; this report.

## Migrations

Part 1 (already applied to `paymentexchange_test`): `2026_11_22_000001_ledger_foundation_schema`,
`000002_ledger_widen_amount_scale`, `000003_ledger_immutability_triggers`,
`000004_seed_proposed_chart_of_accounts`. No new migrations in Part 2.

## API endpoints

None. The service has no HTTP surface in M02.

## RabbitMQ events

Outbox event types (written to `outbox_events` only when the service is called, never in live
paths): `ledger.journal.posted`, `ledger.journal.reversed`, `ledger.journal.adjusted`,
`ledger.period.closed`. No consumer exists; the relay (`PublishOutboxEvents`) is unchanged.

## Tests executed and results

| Run | Command | Result |
|---|---|---|
| Ledger + architecture (default) | `php artisan test --compact tests/Feature/Ledger tests/Unit/Architecture` | 105 passed (822 assertions) |
| Concurrency (by path) | `php artisan test --compact tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` | 3 passed (18 assertions) |
| Full suite (concurrency excluded) | `php artisan test --compact --log-junit /tmp/m02-final.xml` | 661 tests, 614 passed, 47 failed |
| Baseline | (Part 1 report) | 559 tests, 511 passed, 48 failed |

New tests: 102 in the default run + 3 concurrency = 105. All pass. New failures vs baseline: 0
(one baseline failure now passes; 47 < 48). JUnit XML at `/tmp/m02-final.xml`. No new
ledger/architecture failures (verified by parsing the XML).

Re-verified twice. Part 3 run and cross-part integration run (see `.agents/tasks/fintech-m00/m02-verification.md` sections 1–10 and Iteration 2):
the full suite was re-run on `paymentexchange_test` with identical numbers both times (661 tests, 614 passed,
47 failed, 5037 assertions). The integration run (Iteration 2) first exercised a full migration
down/up cycle (4 FE-M02 migrations rolled back and re-applied cleanly), then ran the full suite,
yielding 661 / 614 / 47 / 5037 again. `Compare-Object` of the 47 failed names against the 48-name
baseline showed 0 new failures and one baseline-only entry, the SMTP-environmental
`ReferralSystemTest::test_user_registration_with_referral_code_sets_referrer` (flaky, not a code
fix). The 105 ledger+architecture run and the 3 concurrency tests both passed again after the
migration cycle.

## Performance

No NFR claim. Measured on the test DB (0 rows): a single `post()` completes in < 50 ms; the trial
balance command runs in < 1 s. The non-negative check does a `SUM` per touched account under a
row lock; a running-balance projection is a recorded follow-up (R-G).

## Security

- DB triggers are the enforced control (application hooks are bypassed by query builder). A
  superuser (`dbuser`) can disable triggers; REVOKE from a non-owner app role is the runbook step
  (Q12). Superuser disabling is detected by the closed-period hash, not prevented.
- `meta` in `ledger_audit_events` is restricted to an allow-list of keys (no PII, no secrets).
- Outbox event data is PII-free (posting reference, entry kind, reference type/id, per-asset totals,
  period code, booked_at — no user names, emails or addresses).
- Amounts are decimal strings end to end (`Money`/`AssetId`, `brick/math`). No floats.
- `.env` and `.env.docker` were not opened. No secrets in code or logs.

## Known limitations

- `opening_balance` and `reclass` entry kinds are structurally supported but execution is blocked
  (`allow_manual_kinds` false; Q9/Q22/M09a).
- Pooled USDT reclass (S5) is blocked (Q22, M09a, M09b).
- Legacy cascade FKs are not altered to RESTRICT (triggers make cascades fail closed; catalog
  RESTRICT is stage 2, needs start gates 3 and 4).
- `dim_exchange_id` referent still needs owner confirmation (Q-M02-2).
- The trial balance command detects tampered closed-period hashes but cannot prevent a superuser
  from disabling triggers and editing. External hash anchoring is FE-M03.
- Backfill of historical balances into the ledger is dry-run only (`fintech:ledger-shadow-compare`);
  applying it needs owner approval (Q9), accountant review and M09a.
- v2 accounts store the placeholder `suspense` in the legacy NOT NULL `account_type` enum; the
  accountant should confirm this is acceptable.
- `ConcurrencyTest` commits data and cleans up its own journals, postings, accounts and outbox in
  `tearDown`, but its audit-event cleanup keys on `correlation_id` (which is `NULL` for the
  `fund()`/worker posts), so it leaves orphaned `ledger_audit_events` rows in the test DB. Harmless
  (no effect on results or other tests; trial balance stays clean); recommended fix is in
  `m02-verification.md` section 7.

## Per-item status (implemented / blocked / skipped)

Summary table (full detail in the roadmap FE-M02 implementation status block and the brief test
list in `m02-verification.md` section 11). Status words: **implemented**, **blocked** (needs an
owner decision or approval), **skipped** (deliberately not done this milestone).

| Item | Status | Note |
|---|---|---|
| Ledger foundation schema (types, mappings, periods, audit, v2 columns, CHECKs, triggers) | implemented | Part 1, test DB only |
| Amount scale widening to numeric(40,18) | implemented | D-M02-3; outside test DB blocked (Q-M02-1) |
| DB-level immutability (postings, journals, periods, accounts, audit) | implemented | PostgreSQL triggers; superuser bypass documented |
| Chart of accounts (configurable; PROPOSED, disabled) | implemented | Needs accountant review (Q32/G1) |
| LedgerPostingService (post, reverse, correct, adjustDifference) | implemented | Shadow-only; flag default OFF |
| Per-asset balance rule | implemented | Service + DB trigger + trial balance |
| Idempotency (DB unique key, content hash, concurrent duplicate) | implemented | ON CONFLICT DO NOTHING + replay |
| Full reversal / partial correction / difference adjustment | implemented | One reversal per original (DB partial unique index) |
| Accounting period close (hash, audit, outbox; never reopened) | implemented | Closed period final (DB trigger) |
| Trial balance command (read-only, 10 integrity checks) | implemented | No apply/fix option |
| Shadow compare command (dry-run backfill plan) | implemented | `--apply` refused; real-data run blocked |
| Architectural guard (no direct balance/ledger writes) | implemented | Frozen baseline; caller allow-list empty |
| Concurrency tests (concurrent debit, lock order, idempotency) | implemented | `@group ledger-concurrency`; excluded from default run |
| Property test (random ops keep trial balance zero per asset) | implemented | Seeded, 80 ops |
| Guest Exchange protection | implemented | Guest references rejected; no guest file modified |
| Opening balance / reclass execution | blocked | `allow_manual_kinds` false; Q9/Q22/M09a |
| Pooled USDT reclass (S5) | blocked | Q22, M09a, M09b |
| Stage 1–3 cascade FK and CHECK changes | blocked | Start gates 3 and 4 |
| Legacy FKs altered to RESTRICT | skipped | Triggers make cascades fail closed; catalog RESTRICT is stage 2 |
| Wiring into live deposit/withdraw/exchange flows | skipped | M09a gate and owner approval required |
| `authoritative` mode enabled | blocked | M09a governance (INV-GATE-1) |

## Owner / legal / accounting approvals required

- Owner approval of D-M02-3 (scale widening outside the test DB) — Q-M02-1.
- Accountant review of the PROPOSED chart of accounts and posting rules — Q32, G1.
- Accountant approval of accounting basis, period calendar (Q18), rounding residual (Q4),
  custody/settlement treatment (Q2, Q3, Q31).
- G2 independent ledger and custody review before `authoritative`.
- M09a enforced and signed off (G3, INV-GATE-1) before any live wiring or `authoritative`.
- Owner decisions Q9 (opening balance vs backfill) and Q22 (pooled USDT).
- Confirmation of the `suspense` placeholder and `dim_exchange_id` referent.
- Reversal-while-un-reversed-correction rule (Q-M02-3) needs accountant review.

## Production-activation gates

Owner context (from the approved request): production activation depends on business and
regulatory approval of the company; once approved, the system goes to functional production.
Everything built in FE-M02 stays OFF / shadow-only until every gate below is cleared in writing.

1. Owner written approval for activation.
2. Legal and compliance approval of the entity and licence class (Q17).
3. Accountant approval of the chart and posting rules (Q32/G1), accounting basis and period
   calendar (Q18), rounding residual (Q4), custody and settlement treatment (Q2, Q3, Q31).
4. G2 independent ledger and custody review.
5. FE-M09a enforced and signed off (G3, INV-GATE-1).
6. Start gates 3 and 4: staging verification, fresh backup and restore test, DB role split (Q12),
   stage 1 and 2 cascade changes.
7. Owner decisions Q9 and Q22.

The config flag `fintech.ledger.enabled` defaults OFF. `authoritative` defaults OFF and is refused
by `LedgerFlags::assertAuthoritativeAllowed()` until `fintech.governance.enforce` and
`fintech.governance.signed_off` are both true (M09a defines them).

## Next-milestone dependencies

FE-M03 (complete financial audit trail): builds on the audit events, outbox events and the
closed-period hash anchor. FE-M04 (off-ledger holds and available balance): owns the hold API and
available-versus-hold check; the posting service already never reads holds. FE-M08 (reconciliation):
may call the trial balance command from the daily reconcile job. FE-M09a (governance gate): defines
the `fintech.governance.*` keys that `LedgerFlags::assertAuthoritativeAllowed()` checks.

## Decisions needed before FE-M03

None of these block building FE-M03 (which extends the audit trail), but each must be resolved
before the ledger can become authoritative or any live flow is wired:

- **Q-M02-1:** approve widening `ledger_postings` amounts to `numeric(40,18)` (D-M02-3) outside the
  test DB, and when. Owner + DBA.
- **Q-M02-2:** confirm the referent of the `dim_exchange_id` dimension (an exchange operation
  record, not Guest Exchange). Owner.
- **Q-M02-3:** confirm the PROPOSED rule that a reversal is refused while un-reversed corrections
  exist, and the 31-day back-date window. Accountant.
- **Q32 / G1:** accountant review and approval of the PROPOSED chart of accounts and posting
  rules (all seeded `enabled = false`).
- **Q18:** accounting basis, reporting currency and period calendar (PROPOSED: daily/monthly, no
  auto-close). Accountant.
- **Q4:** rounding residual account (`ROUNDING_ADJUSTMENT`, disabled). Accountant.
- **Q2 / Q3 / Q31:** custody model and settlement arrangements reflected as data only. Finance
  owner + counsel.
- **Q9:** opening balances at cut-over vs backfill (backfill apply is dry-run only). Finance owner.
- **Q22:** pooled USDT reclass option (S5 blocked). Finance + product owner.
- **Q17:** legal entity and licence class (business/regulatory approval of the company).
- **FE-M09a (G3, INV-GATE-1):** enforced and signed off before `authoritative` or any live wiring.
- **`suspense` placeholder:** accountant confirmation that v2 accounts storing `suspense` in the
  legacy NOT NULL `account_type` enum is acceptable.
- **ConcurrencyTest audit cleanup:** minor test-only fix (delete audit events by `journal_entry_id`
  in `tearDown`); see `m02-verification.md` section 7. Does not block FE-M03.

## Guest Exchange untouched confirmation

`git status --short -- app/Services/ExchangeService.php
app/Http/Controllers/Api/Admin/ExchangeRequestController.php .agents/tasks/guest-live-exchange/`
-> 0 files modified. The posting service rejects guest-originated `order` references
(`orders.user_id IS NULL`) and any reference type containing "guest"
(`GuestFlowNotPostableException`). Guest types are absent from the allow-list. No Guest class is
imported by the ledger domain (asserted by `NoDirectBalanceUpdateTest`). Existing guest tests pass
unchanged.
