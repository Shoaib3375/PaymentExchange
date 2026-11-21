# FE-M00 verification note (iteration 1, cross-document consistency pass)

`review.json` did not exist, so this was iteration 1. Only files under `docs/fintech/` and `.agents/tasks/fintech-m00/` were edited. No application code, migration, config or test was changed. Nothing was committed. No secret values were printed or copied.

## Tools used

- `pathscan.ps1` (output in `pathscan.txt`): lists every file in both repos, skipping `vendor`, `node_modules`, `.git` and `.next` (7,184 files). It then checks every backticked file reference in the four docs (bare names and partial paths are matched as suffixes), and every `P:` reference in the docs and the `inv-*.md` notes against `agio-investigation/`. In total 911 references were checked.
- `gapcheck.ps1` (output in `gapcheck.txt`): counts statuses in the section 1 tables of the gap analysis, compares each table status with its section 2 entry, checks that each entry has all nine fields, and lists rows with no entry.

## Results

### File paths
- Every cited path resolves except these, and each is intentional:
  - `app/Support/Money.php`: cited as absent.
  - `ci.yml`, `config/fintech.php`: proposed new files.
  - `decimal.js`, `big.js`: library names.
  - `P:` table names (`investigations`, `evidence_records` and others): Python DB tables, not files.
  - `P:migrations/versions/0001-0003`: a range. All three files exist.
- Fixed: the audit H-16 cited `P:app/investigation/engine.py`. The real path is `P:app/investigation/rules/engine.py`, with dedup at lines 125-155 and `except Exception` at line 110 (re-checked).
- Fixed: the gap 8.4 entry I rewrote first cited `app/Jobs/ReconcileBlockchainDeposits.php`. The real path is `app/Jobs/Blockchain/ReconcileBlockchainDeposits.php`.
- Gap: the first scan skipped `P:`-prefixed references. The scan was extended, and the engine path above was found that way.

### Diagrams and the unsafe-pattern list
- The audit has the six required Mermaid diagrams:
  - architecture (section 1)
  - module dependency (section 2)
  - database ER (section 3)
  - transaction flows (section 4: three sequence diagrams and one flowchart)
  - provider integration (section 5)
  - event flow (section 6)
- The architecture doc has eight more diagrams.
- The audit section 9 lists unsafe patterns ranked by severity: CRITICAL C-1 to C-7, HIGH H-1 to H-16, MEDIUM M-1 to M-20, LOW L-1 to L-6. It ends with a checklist of the patterns the brief asked about.

### Coverage
- The gap analysis has inventory rows and entries for M01 to M11, Testing (T.1 to T.12) and Observability (O.1 to O.5).
- The roadmap has FE-M01 to FE-M11 and FE-QA (testing and observability), plus Appendix A, which maps all 19 master objectives to milestones.

### Gap entry fields
- All entries have Current, Missing, Files, Tables, DB changes, Depends, Risks, Solution and Tests. The feature name is the entry heading.
- Fixed: T.6 was only a pointer ("See 8.4"). It now has all fields.
- Fixed: 8.4 said "Solution: add" and "Tables: all of 8.1". It now names the scope methods, files, tables, risks and assertions.
- Fixed: labels normalised in 9.4-9.12 ("Tests per role" became "Tests:") and in 11.2-11.17 ("Missing and data source" became "Missing:").
- Rows 9.5-9.12 and 11.3-11.17 are covered by the shared range entries. Their table statuses are the per-row values, as section 3 states.

### Classifications
- Recounted from the section 1 tables, the counts match section 3 (124 items).
- Re-checked the IMPLEMENTED items against the doc's own rule that IMPLEMENTED needs code and a test:
  - 1.7 quote expiry: kept. Tests verified: `QuoteServiceTest:245,305`, `QuoteOrderFlowTest:109`, `GuestLiveOrderTest:135`. Citations added.
  - 5.6 and T.5 (swap flow): kept. Test files exist.
  - 6.11 webhook dedupe: kept. `WebhookTest::test_duplicate_webhook_returns_200_without_creating_second_record`.
  - 6.12 fast ack: kept. Dispatch at `WebhookController.php:90` and 200 at `:95` verified. The ack and persistence tests exist, but no test asserts the dispatch, and the entry now says so.
  - 11.20 LLM non-authoritative: kept. `P:tests/test_llm.py` has disabled-provider and redaction tests (`:333,339,452-481`).
  - **6.2 HTTP timeouts: downgraded to PARTIALLY_IMPLEMENTED.** The timeouts are in the code (adapter lines now cited), but no test asserts a timeout and there is no connect timeout.
  - **O.1 Metrics and dashboards: downgraded to PARTIALLY_IMPLEMENTED.** No test references the collector or `/metrics`, and there are no financial-invariant metrics.
  - Section 3 now shows IMPLEMENTED 6 and PARTIALLY_IMPLEMENTED 43. Correction lines were added to `inv-providers.md` and `inv-platform.md`, so the notes and the gap analysis no longer disagree without explanation.
- Audit section 8 rates whole objectives, and some features inside them carry a different status in the gap analysis. A paragraph was added that names those features (1.1, 1.3, 2.3, 5.1, 6.9, 7.3, 6.2, O.1).

### Factual corrections across documents
- `brick/money`: the gap analysis (0.1 #16) says `brick/money ^0.14.0` is declared and unused, and that is correct (`composer.json:14`, `brick/math` in `composer.lock`). Three places disagreed:
  - Audit 7.1 said "composer.json not inspected". Fixed.
  - Architecture section 9 said the same and called `brick/math` a new dependency. Fixed.
  - Roadmap FE-M01 and Q7 proposed adding `brick/math` as a new dependency. Fixed: wrapping the existing `brick/money` adds no PHP dependency, and only the frontend decimal library is new.
- Money type names: the gap analysis S-1 said `AssetRef`, the roadmap FE-M01 says `AssetId`. Aligned to `AssetId`.
- AGIO failure status: the architecture doc said `rule_error` / `review_required`, while the gap 11.18 entry and `inv-agio.md` say `analysis_failed`. Aligned to `analysis_failed`. `review_required` remains an existing status, used for its current meaning.
- Reconciliation tests: the audit 7.10 and gap 8.4 said there were no tests. In fact `tests/Feature/BackendArchitectureJobsTest.php:154-160` is a smoke test that runs `ReconcileWalletBalances` and asserts `true`. The text is corrected and the status stays MISSING.
- "AGIO Sentinel": re-searched both repos. The only matches are UI `sentinelRef` scroll code (`frontend/components/shared/CurrencyPicker.tsx:70` and others). It stays NEEDS_VERIFICATION with the owner.

### Spot-checked line citations
- `WalletLedgerService.php`: `debit` at 98, `catch (\Throwable` at 209, `normalize` at 216-218. These match the audit C-1 and the gap 0.1.
- `ExchangeRateService.php`: `mt_rand` at 81 and `getOriginal` at 92. These fall inside the ranges in audit C-2/M-5 and gap 0.1 #2.

## Not done or still open
- No test suite was run (audit only). T.12 stays NEEDS_VERIFICATION.
- The scan checks that cited files exist. It does not check that every cited line number matches. Only the lines listed above were re-read.
- The master instruction text this step received was truncated after FE-M01 section 4.4. M01 to M11 coverage was checked against the milestone list in the docs and the 19 objectives in section 1.1.
- No finding needed a product decision, because every change was to documentation.
