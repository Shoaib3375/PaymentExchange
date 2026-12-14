# Private Send: country names and alpha-3 for user jurisdiction, plus deposit-address QR

Branch `feature/private-send-country-qr` adds `CountryCodeNormalizer` (alpha-2, alpha-3, English names and aliases mapped to alpha-2) behind `PrivateSendJurisdictionPolicy::forUser`, and a `qrcode.react` QR of the provider pay-in address in `PayInInstructions`. Both parts meet the stated requirements. All required test runs pass.

Watch for: only LOW items (comma-form ISO names such as 'Korea, Republic of' are denied).

**Verdict**: APPROVED

## High-level view

The normalizer is a static 249-row table (alpha-2 => alpha-3 + labels). `PrivateSendJurisdictionPolicy::normalizeCountry` now delegates to it and only `forUser` calls it. `forGuest` and the shared `JurisdictionService`, `CheckJurisdiction`, users table and Guest Exchange are untouched. Anything not matched, including XX, T1, unassigned codes, control characters, invalid UTF-8 and over-length input, returns null, so the policy denies (fail-closed).

The QR encodes `payin.address` trimmed, with no memo, amount or URI. It is hidden when the address is empty or whitespace. Memo/extraId stays as text with a warning. The copy buttons remain. No anonymity wording was added.

The diff touches exactly 11 files, all Private Send backend/frontend/tests plus `frontend/package.json` and `package-lock.json` (lock adds only `qrcode.react` 4.2.0, 10 lines). No composer change.

## Test runs (scratch DB `agio_ps_country_qr_scratch` via untracked `phpunit.private-send.xml`; `paymentexchange` DB not used)

- `--group private-send`: OK, 345 tests, 3617 assertions.
- `tests/Unit/Architecture/PrivateSendIsolationTest.php`: OK, 3 tests, 93 assertions.
- `--group guest-exchange-regression`: OK, 97 tests, 810 assertions, 1 skipped (matches the coder's baseline). PHPUnit notices only, no failures.
- GuestLiveOrderTest (19), Ledger/GuestRegressionTest (4), Phase2b2/GuestHoldIsolationTest (4), GuestGovernanceIsolationTest (4), GuestWalletHardeningIsolationTest (4): all OK.
- Frontend `npm test`: 31 suites, 306 tests pass.
- I ran plain phpunit with the scratch xml, not `php artisan test`, as the plan requires (artisan reads `.env.testing`).

## Findings

### LOW-1: Comma form of some official names does not match (confirmed)
Labels such as `Taiwan (Province of China)`, `Korea (Republic of)` and `Tanzania, United Republic of` are stored in their ISO form. Inputs like `Taiwan, Province of China` or `Korea, Republic of` (the common ISO-list ordering) are not in the table and return null, so the user is denied. Common short forms (Taiwan, South Korea, Tanzania, Iran, Russia, Vietnam, Syria, Bolivia, Venezuela, Moldova) are present. Fail-closed, so not a safety issue; add the comma forms if users report them.

### LOW-2: Bare "Korea", "Virgin Islands", "Guinea" ambiguity is handled by denial (confirmed)
`Korea` and `Virgin Islands` are intentionally unmapped (the unit test asserts Virgin Islands is rejected). `Congo` maps to CG and `Georgia` to GE. This is a product choice; noted so support knows to expect denial for `Korea`.

### LOW-3: `UK` alias is a deliberate non-ISO mapping (confirmed)
`CODE_ALIASES['UK' => 'GB']` is documented and tested. `England`, `Scotland`, `Wales` and `Northern Ireland` also map to GB, which is correct for jurisdiction purposes.

## Table spot-check

I read all 249 rows. Alpha-2/alpha-3 pairs and names checked against ISO 3166-1, including BQ/BES, CW/CUW, SX/SXM, SS/SSD, AX/ALA, TL/TLS, MK/MKD, SZ/SWZ, CD/COD vs CG/COG, KP/PRK vs KR/KOR, NE/NER vs NG/NGA, GN/GIN vs GW/GNB vs GQ/GNQ, MF/MAF, UM/UMI, VA/VAT, PS/PSE, TF/ATF, YT/MYT. No wrong mapping found. Aliases (Burma, Ivory Coast, Holland, Macau, Swaziland, East Timor, Cape Verde, Czech Republic, Vatican, UAE) map to the right codes. `collisions()` exists and the round-trip tests assert 249 unique names and all alpha-3 codes; the alpha-3 map in the test is an independent copy. Accents and curly apostrophe are stored as proper UTF-8 in the file (the mojibake seen in console output is a Windows code page artifact). Kosovo (XK) is absent, so it is denied.

## QR check

Encoded value: the trimmed `payin.address` only. Jest tests (`PayInQrValue.test.tsx`) mock `QRCodeSVG`, assert `data-value` equals the pay-in address, that it contains no memo, amount or `:`, and that the transfer view contains no recipient address anywhere in its HTML. `PayInInstructions.test.tsx` covers `role=img`, `aria-label` with asset and network, the caption `Scan to get the deposit address`, hidden QR for empty and whitespace addresses, and the memo warning only when a memo exists. The coder's Playwright decode check (qr decodes to pay-in, not recipient) is logged in verification.md; I did not repeat it.

<details>
<summary>Issues (3)</summary>

1. **Comma-form ISO names** (LOW, confirmed) — add `Taiwan, Province of China`, `Korea, Republic of`, `Korea, Democratic People's Republic of` style aliases if users hit denials.
2. **Bare "Korea" denied** (LOW, confirmed) — intended; document for support.
3. **UK to GB alias** (LOW, confirmed) — intended and tested; no action.

</details>

<details>
<summary>File map</summary>

Full diff: `git diff origin/main..HEAD` in the worktree.

- `app/Domain/PrivateSend/CountryCodeNormalizer.php`: new isolated normalizer and country table
- `app/Domain/PrivateSend/PrivateSendJurisdictionPolicy.php`: user country normalization delegates to it
- `tests/Unit/PrivateSend/CountryCodeNormalizerTest.php`, `tests/Feature/PrivateSend/CountryNameJurisdictionTest.php`, `JurisdictionPolicyTest.php`: tests
- `frontend/components/private-send/PayInInstructions.tsx`, `frontend/lib/privateSend/copy.ts`: QR, caption, memo warning
- `frontend/__tests__/privateSend/PayInInstructions.test.tsx`, `PayInQrValue.test.tsx`: jest tests
- `frontend/package.json`, `frontend/package-lock.json`: qrcode.react ^4.2.0

</details>

