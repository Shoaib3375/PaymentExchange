# Sign-off C: legacy sunset readiness, identity-document tooling, compliance integrations and fail-closed gate

Adds an optional retire-after-sunset switch on the legacy guest endpoint, a default `Sunset` header date, dry-run-by-default identity-document tools with an audit table, a null-driver compliance registry, and a screening gate that pauses guest orders before deposit-address provisioning. Every new flag defaults to off, every compliance value is null or empty, and the legacy endpoint keeps working. Scope was checked from the diff `f6846ac..HEAD` (three commits) plus the sign-off C report and the Phase 2 readiness package. Test suites were not re-run. The recorded evidence is consistent: report, `fix-signoff-c-iter.md` and `signoff-c-runs/full.txt` all show 1603 passed, 6 skipped, 0 failed, 13932 assertions.

Watch for: (1) `OrderScreeningPause` returns "not held" for an order that already carries a non-screening manual-review reason, so such an order skips screening once the gate is enabled (likely, non-blocking while the gate is off). (2) The purge/encrypt confirm token covers plan counts only, not the file set (possible, non-blocking while tools are disabled). (3) The `Sunset` header now appears on the legacy endpoint by default (confirmed, disclosed, owner decision).

**Verdict**: APPROVED

## High-level view

The legacy endpoint is unchanged in behavior. The middleware gains a `retire_after_sunset` switch (default false) that only applies when a parsable sunset date has passed, and the sunset date defaults to the owner-proposed 2027-03-08, which adds a header only. `GuestExchangeController` is not in the diff.

Identity-document tools are read-only or dry-run by default. Mutating runs need `--execute`, a `--confirm` token from the dry run, and `tools_enabled=true`. Outputs carry counts and keyed hashes only. The admin access gate is off by default and every access writes a swallowed audit event.

The compliance registry ships null drivers and empty or null values. No vendor, list, threshold, jurisdiction rule or retention period is chosen. The fail-closed gate is off, its required-product list is empty, and it is wired only into `ProvisionDepositAddress` (guest orders, before provisioning). A null driver, exception, timeout, unknown status or `not_screened` all pause. Screening reason codes are mapped to the neutral provider-verification code for guests.

The four protected modified files are still uncommitted and none appears in the commits. The readiness package has the consolidated decisions list (section 9), the sign-off table (section 8) and a Phase 2 outline marked not approved. No Phase 2 code exists in the diff.

<details>
<summary>Issues (4)</summary>

1. **Screening skipped for pre-flagged orders** (likely, non-blocking) — in `OrderScreeningPause::holds`, any order with a non-null, non-screening `manual_review_reason` returns false and proceeds. Before the gate is enabled in production, either screen those orders or hold them until a human resolves the existing review state.
2. **Confirm token binds counts, not files** (possible, non-blocking) — `LegacyIdentityDocumentToolGate::token` hashes plan counts, so a different file set with equal counts accepts the same token. Include a digest of the sorted hashed paths before tools are enabled.
3. **Purge retention clock uses file mtime** (possible, non-blocking) — retention is measured from file modification time, not order or legal-event date, and referenced files are deleted without touching their DB rows. Counsel must confirm the clock and row handling before retention is set.
4. **`.enc-tmp` file inside scanned directories** (possible, non-blocking) — the encrypt command writes `<path>.enc-tmp` inside the directories that `files()` scans, so a crashed run could leave a temp file counted as a document. Confirm cleanup on interrupted runs.

</details>

<details>
<summary>Details</summary>

### Fail-closed gate and the pre-flagged order gap

`ScreeningGate` is strict. When required, only a definitive `clear` from a non-null driver proceeds. Exceptions, the null driver, `not_screened`, timeouts and unknown statuses all return a pause, and `OrderScreeningPause` also returns true on any thrown error. If the pause cannot be recorded (manual review disabled), the order is still not provisioned. That matches the "never fail open" instruction for the screening path, and the gate is gated by `fail_closed.enabled=false` and an empty `required_products`.

The gap is in the early branch of `holds()`:

```php
$reason = $order->manual_review_reason;
if ($reason !== null) {
    return in_array($reason, SCREENING_REASONS, true) && manual_review_resolved_at === null;
}
```

An order that already holds `NO_DEPOSIT_ADDRESS` or `PROVIDER_UNAVAILABLE` from an earlier provisioning attempt returns false, so a retry provisions without screening. This needs the gate to be enabled after such an order exists, or a retry sequence where review was flagged before screening ran. It is inert today and not a blocker, but it should be closed before the gate is turned on (confidence: likely, from reading the code, not traced through a test).

Guest-facing neutrality holds. `OrderResource` maps screening codes through `outwardReason` for non-admins, status-history `reason` uses the mapped code, and the raw code lives only in event metadata, which the resource does not serialize.

### Legacy endpoint switch and Sunset default

`retiredBySunset()` returns false unless the flag is on and the date parses, so an unset or bad date never retires the endpoint. The one behavior change visible to existing callers is the `Sunset` header, now on by default. The config comment labels the date as the owner's proposed date and the report discloses the change and the adjusted deprecation test. `wants_account` is untouched in the diff and has a dedicated test.

### Identity-document tools

Inventory reads only metadata and prints keyed 12-character hashes. Purge refuses with a null retention and honors configured legal holds. Encrypt uses a copy, verify, replace sequence and refuses without a key. The token limitation and the mtime-based retention clock are listed above. The access gate on `FileServeController` and `KycController` is off by default. When it is on, unauthenticated users are denied, and a failed audit write never blocks the request.

### Evidence and protected files

`git status` shows `EnsureUserIsAdmin.php`, `Order.php`, `phpunit.xml` and `docker-compose.yml` still modified and uncommitted, and none appears in `git diff --name-only f6846ac HEAD`. The committed non-code files are sign-off C evidence under `.agents/tasks/fintech-m00/` and the docs. The readiness package states Phase 2 is not approved, and its section 9 and section 8 match the report. A search of added lines found no HoldService, reservation, settlement or release code.

### Test coverage

New groups: guest-legacy-sunset 16, guest-documents-governance 14, compliance-integrations 7, screening-gate 27, matching the +64 delta in the full run. Guest regression is 96 passed with 1 skipped, and the guard tests were not modified. Not tested: the pre-flagged-order path above (no test found for an order with a non-screening review reason under an enabled gate), and the real rollback refusal on a non-empty `guest_document_events` table, which the report states was not exercised on the dev DB.

</details>

<details>
<summary>File map</summary>

Full diff: `git diff f6846ac9535cbf4439833efe64ec6432cc524059 HEAD`.

- `app/Http/Middleware/DeprecateLegacyGuestExchange.php`: optional retire-after-sunset switch
- `config/fintech.php`: new compliance, retirement and identity-document keys, all off or null
- `app/Domain/Compliance/*`, `app/Providers/ComplianceServiceProvider.php`, `bootstrap/providers.php`: registry, null drivers, gate, pause
- `app/Jobs/ProvisionDepositAddress.php`: early return through the pause (inert by default)
- `app/Services/OrderManualReviewService.php`, `app/Http/Resources/OrderResource.php`: internal screening codes mapped to neutral guest code
- `app/Services/IdentityDocuments/*`, `app/Console/Commands/Fintech/*`: document store, crypto, events, tool gate, five commands
- `app/Http/Controllers/Api/Admin/FileServeController.php`, `KycController.php`: optional access gate and audit event
- `database/migrations/2027_05_01_000001_create_guest_document_events_table.php`: append-only audit table
- `tests/Feature/*`: 64 new tests plus an 8-line adjustment to the deprecation test
- `docs/fintech/*`, `docs/fintech/milestone-reports/*`: governance, integrations, report, readiness package
- `.agents/tasks/fintech-m00/*`: recorded run output

</details>
