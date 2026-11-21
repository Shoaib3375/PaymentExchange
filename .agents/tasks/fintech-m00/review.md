# FE-M00 existing-system audit documents (four docs in docs/fintech)

The change adds four markdown documents (audit, gap analysis, architecture, roadmap) and task notes. It adds no application code. The documents describe the current Laravel and AGIO codebase, classify 124 features, and propose milestones FE-M01 to FE-M11 behind human-review gates. Cited files and lines checked out, and the sampled classifications match the code and tests.

Watch for: the "AGIO Sentinel" capability is still NEEDS_VERIFICATION (confirmed, tracked as an open question). `agio-investigation` has an uncommitted edit to `PaymentExchange.code-workspace` that is not from this work (confirmed, non-blocking).

**Verdict**: APPROVED

## High-level view

The audit is evidence-based. It cites code, migrations and tests, separates verified facts from inference, and reports existing defects such as the `normalize()` under-debit and the `mt_rand` rate drift. It states that `ledger_accounts`, `journal_entries`, `ledger_postings`, `outbox_events` and `brick/money` already exist, and proposes extending them.

The gap analysis gives every entry the required fields. The sampled IMPLEMENTED items (1.7, 5.6, 6.11, 6.12, 11.20, T.5) each have code and a test. Two items (6.2, O.1) were already downgraded because no test backs them.

The roadmap carries a STOP GATE after FE-M00, per-milestone start gates, human-review sign-off, and a section of open questions. Nothing beyond docs and task notes was written in `PaymentExchange`.

<details>
<summary>Issues (3)</summary>

1. **Unrelated edit in agio-investigation** (confirmed) — `PaymentExchange.code-workspace` has an uncommitted `chat.agent.sandbox.enabled` setting. It is an IDE setting, not from FE-M00. Do not stage it with this work.
2. **Line citations only range-checked** (confirmed) — the author's scan and the reviewer's scan verify that files exist and line numbers are within file length. Content was verified only for a sample, so a line citation can still be off. Re-verify before FE-M01 relies on any specific line.
3. **AGIO Sentinel unresolved** (confirmed) — only UI `sentinelRef` matches exist. The docs keep it NEEDS_VERIFICATION with an owner question. A human needs to answer it before FE-M11.

</details>

<details>
<summary>Details</summary>

## Citation accuracy

All 129 unique `path:line` references in the four docs resolve to existing files and fall inside the file length, in both repos. Twelve randomly chosen references pointed at the content the docs describe. Examples are `LiquidityRouter::normalizeProviderStatus`, `ExchangeRateService` line 61 float cast, `QuoteEngine::PROVIDER_TIMEOUT_S`, `OutboxPublisherService` line 107 `wait_for_pending_acks`, `ledger_analyzer.py` line 118 `LEDGER_POSTING_IMBALANCE`, and `prompt_builder.py` line 28 sensitive-field patterns. Targeted checks also matched the audit's claims: `WalletLedgerService` is at `app/Services/WalletLedgerService.php` with `debit` at 98, `catch (\Throwable` at 209 and `normalize` at 216. `ExchangeRateService` has `mt_rand` at 81 and `getOriginal` at 92. `WebhookController` dispatches at 90 and returns at 94-95. `brick/money` is at `composer.json:14`. The AGIO `rules/engine.py` path exists.

## Classification checks

Eight classifications were inspected.

- 1.7 quote expiry: `ExpireQuotes` is scheduled every minute (`routes/console.php:33`) and `QuoteServiceTest::test_accept_quote_rejects_expired_quote` exists.
- 6.11 webhook dedupe: `WebhookTest::test_duplicate_webhook_returns_200_without_creating_second_record` exists and asserts `duplicate`.
- 6.12 fast ack: code verified. The doc says no test asserts the dispatch, and that is honest.
- 5.6 and T.5 swap flow: `OrderServiceTest`, `SwapLifecycleTest` and `QuoteOrderFlowTest` exist.
- 11.20 LLM non-authoritative: `DisabledProvider` and redaction tests exist in `tests/test_llm.py`.
- 2.3 ledger immutability, NEEDS_REFACTORING: `LedgerPosting` has `updating` and `deleting` hooks, and the ledger migration has `cascadeOnDelete` at lines 41, 103, 106 and 129. That matches the doc's claim of no database-level protection and cascades.
- Reconciliation, MISSING: only the smoke test `test_reconcile_wallet_balances_runs_without_error` exists, as the docs state.

The IMPLEMENTED count is 6 of 124, which is a conservative use of the label.

## Duplication and invented features

The docs propose extending existing tables such as `ledger_accounts`, `outbox_events` and `brick/money`, and they name the existing ones. Proposed new items are marked as new (`config/fintech.php`, `app/Support/Money.php` cited as absent). No invented capability was found.

## Scope and secrets

`git status` in `PaymentExchange` shows only `docs/fintech/` and `.agents/tasks/fintech-m00/` as untracked. In `agio-investigation` the only change is the workspace-file setting noted above. A pattern scan for keys, private-key headers, bearer tokens and assigned secrets found no matches in the docs. The audit has 9 Mermaid diagrams (six required kinds) and the architecture doc has 8. The roadmap states "All work STOPS after FE-M00", defines start gates and sign-off records, and has an open-questions section.

</details>

<details>
<summary>File map</summary>

- `docs/fintech/FINTECH_ENGINEERING_AUDIT.md`: current architecture, diagrams, unsafe-pattern list.
- `docs/fintech/FINTECH_GAP_ANALYSIS.md`: inventory and per-gap entries.
- `docs/fintech/FINTECH_ARCHITECTURE.md`: target architecture and diagrams.
- `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md`: milestones, gates, open questions.
- `.agents/tasks/fintech-m00/`: author notes, verification note, this review and `review-check.ps1`.

</details>

</details>
