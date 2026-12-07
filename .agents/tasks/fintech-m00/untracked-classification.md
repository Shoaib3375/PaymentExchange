# Untracked path classification (Phase 1B follow-up item 6)

Method: `git status --porcelain` and `git ls-files --others --exclude-standard`, then `git grep -F <filename>` and a stem grep over `docs/` and `.agents/` (tracked files only).

Reference result: no committed doc or report cites any untracked review file as evidence. The only hits are `m11-verification.md` and `phase1b-fixes.md`, which say "No review-m11.json / review-phase1b.json existed". Those are statements of absence, not evidence references. So by the rule "commit only what committed reports reference", no review file qualifies.

| path | kind | referenced by committed doc/report | safe to commit? | safe to ignore? | recommendation | reason |
|---|---|---|---|---|---|---|
| .agents/tasks/fintech-m00/review-guest-regression.json | review verdict JSON | no | yes (no secrets found by name; content not audited line by line) | yes | leave untracked | Agent work product, not cited. |
| .agents/tasks/fintech-m00/review-guest-regression.md | review narrative | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-m10.json | review verdict JSON | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-m10.md | review narrative | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-m11.json | review verdict JSON | filename only, in a sentence saying it did not exist | yes | yes | leave untracked | Not evidence-cited. |
| .agents/tasks/fintech-m00/review-m11.md | review narrative | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-phase1-closeout.json | review verdict JSON | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-phase1-closeout.md | review narrative | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-phase1-hardening.json | review verdict JSON | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-phase1-hardening.md | review narrative | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/review-phase1b.json | review verdict JSON | filename only, in a sentence saying it did not exist | yes | yes | leave untracked | Not evidence-cited. |
| .agents/tasks/fintech-m00/review-phase1b.md | review narrative | no | yes | yes | leave untracked | Same. |
| .agents/tasks/fintech-m00/severity-medium-review-checklist.md | review narrative (owner checklist) | referenced by the new Phase 1B follow-ups report | yes | no | COMMIT (with the pinning test) | Owner questions for the six medium case types. |
| .agents/tasks/fintech-m00/super-admin-review.md | review narrative (owner approval doc) | no | doc only, but contains commit commands for the unapproved change | no | leave uncommitted | Safest default; it is the owner approval packet for EnsureUserIsAdmin. |
| .agents/tasks/fintech-m00/untracked-raw.txt | other (raw command output) | no | no | yes | leave untracked | Superseded by this table. |
| .agents/tasks/fintech-m00/untracked-classification.md | other (this doc) | referenced by the report | yes | no | COMMIT | Deliverable of item 6. |
| .agents/tasks/user-dashboard-fix-plan.md | task plan | no | yes | yes | leave untracked | Frontend dashboard work, outside wallet hardening. |
| .agents/tasks/user-dashboard-fix-review.json | review verdict JSON | no | yes | yes | leave untracked | Same. |
| .agents/tasks/user-dashboard-fix-review.md | review narrative | no | yes | yes | leave untracked | Same. |
| .agents/tasks/user-dashboard-health.md | evidence output | no | yes | yes | leave untracked | Same. |
| tests/Feature/Admin/EnsureUserIsAdminTest.php | source (test) | no (cited in super-admin-review.md, untracked) | not until owner approves the middleware change | no | leave untracked | Must ship with the middleware change in a separate commit. |
| tests/Unit/Reconciliation/SeverityMediumCaseTypesCharacterizationTest.php | source (test) | referenced by the report | yes | no | COMMIT | Pins the six medium case types; independent of the middleware. |
| app/Http/Middleware/EnsureUserIsAdmin.php (modified, tracked) | source | n/a | not until owner approves | no | leave uncommitted | super_admin change under owner review. |

## Proposed .gitignore rules (NOT applied)

```
# agent scratch output
/.agents/tasks/**/review-*.json
/.agents/tasks/**/review-*.md
/.agents/tasks/**/untracked-raw.txt
/.agents/tasks/**/run-*.txt
```

Note: `.agents/tasks` already has tracked files, so these rules affect only new files. Owner decides whether review verdicts should be tracked instead.
