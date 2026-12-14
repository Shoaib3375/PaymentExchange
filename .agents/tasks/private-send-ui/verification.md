# Private Send UI rework: verification (iteration 1)

Worktree `W = e:\laravel\payments\PaymentExchange\.worktrees\private-send`, frontend `F = W\frontend`, branch `feature/private-send`, base `d11e5ed`. No `review.json` existed, so this was implemented from scratch following `plan.md`.

## Commands and results (cwd `F` unless noted)

| Command | Result |
|---|---|
| `node node_modules/typescript/bin/tsc --noEmit` (baseline, before changes) | exit 0, no output |
| `node node_modules/jest/bin/jest.js __tests__/privateSend` | **17 suites, 175 tests, all pass** (baseline was 8 suites / 95 tests) |
| `npm test` (full jest, both projects) | **30 suites, 298 tests, all pass**, exit 0 |
| `copyLint.test.ts` (part of the above) | pass. Extended with: no-one-can-look/see/trace, wallet/address not exposed, guaranteed privacy, compliance-free, no KYC/AML, provider name, `0.4%`, revenue share, "powered by"; plus a check that `COMPLIANCE_NOTE` says "subject to compliance screening and review" |
| `node node_modules/next/dist/bin/next lint --dir components/private-send --dir lib/privateSend --dir "app/(marketing)/private-send" --dir "app/(app)/private-send" --dir __tests__/privateSend` | `No ESLint warnings or errors` |
| `node node_modules/eslint/bin/eslint.js lib/privateSend components/private-send "app/(marketing)/private-send" "app/(app)/private-send" __tests__/privateSend --ext .ts,.tsx` | exit 0 |
| `node node_modules/next/dist/bin/next lint` (repo-wide) | exit 1, **15 errors, 43 warnings**, all in pre-existing untouched files (admin pages, market, shared wizards...). No Private Send file listed. Error count unchanged at 15. |
| `node node_modules/typescript/bin/tsc --noEmit` (after) | exit 0 |
| `NEXT_PUBLIC_API_BASE_URL=http://localhost:3417/api/v1 node node_modules/next/dist/bin/next build --no-lint` | **exit 0**, "Compiled successfully". Routes: `/private-send` 8.99 kB (static), `/private-send/[id]` 4.11 kB (dynamic), `/private-send/history` 1.84 kB (static). The `[getCurrencies] failed: Dynamic server usage` lines come from the pre-existing landing page `/` and are not errors. |
| `git -C W diff --name-only d11e5ed` | 47 paths, all under `frontend/__tests__/privateSend/`, `frontend/app/(marketing)/private-send/`, `frontend/app/(app)/private-send/`, `frontend/components/private-send/`, `frontend/lib/privateSend/`. No other path. `phpunit.private-send.xml` stays untracked and uncommitted. |

## Dev server and screenshots

- Dev server: `NEXT_PUBLIC_API_BASE_URL=http://localhost:3417/api/v1 node node_modules/next/dist/bin/next dev -p 3417` in `F` (port 3417 checked free first; ports 3000/8000 untouched). Started as PID 18996, **stopped by PID** at the end (`Stop-Process -Id 18996`); `netstat` shows nothing on 3417 afterwards.
- Backend mock: Playwright route interception of `**/api/v1/**` (no backend, no repo code). Tooling `playwright-core@1.56.1` installed in `%TEMP%\ps-ui-shots`, driving the installed Chrome headless. Harness scripts are kept outside the repo: `.agents\tasks\private-send-ui\shots.mjs` and `exchange-shots.mjs`.
- Viewports: desktop 1280x900, mobile 390x844 @2x. Output: `.agents\tasks\private-send-ui\shots\` (54 PNGs, listed in the report).
- Assertions in the harness (`shots\checks.txt`): **26 checks, 0 fail**, desktop and mobile each: keyboard-only asset selection, focus returns to the asset button, pathname stays `/private-send` after a quote and after a 503 provider-down on both `/quote` and `/assets` (no `/maintenance` redirect), focus on the step-2 and step-3 headings, focus on the first invalid field, tab order on step 3, create navigates to `/private-send/{id}`, guest token saved in `sessionStorage` (`private-send-handles`), expired quote disables Confirm, `create_unknown` renders no pay-in address.
- Browser console (`shots\console-errors.txt`): 16 entries, all "Failed to load resource" for the mocked 404/422/503 responses (intended error fixtures). No page errors in Private Send pages.

## Theme comparison with the Exchange widget

`exchange-shots.mjs` opens `/exchange` (client-rendered `QuoteExchangeWizard`) with `/me` and `/currencies` mocked plus a harness-only `auth_token` cookie for the middleware, and saves `30-exchange-widget-*.png` and computed styles (`30-exchange-css-*.json`, `30-privatesend-css-*.json`). The landing page `/` could not be used: it fetches currencies on the server and returns 500 without a backend.

Matching (from computed styles and screenshots): body font IBM Plex Sans, headings Space Grotesk, same ink background, gold `#C9A227` primary button with ink text, gold numbered stepper circles, dark card with 12 to 16 px radius. The app has no dark/light toggle and no `dark:` classes: public pages are dark like the guest swap card, and the history page uses the light `(app)` shell.

Differences fixed in commit `af274b0`: amounts changed from mono to large semibold sans with tabular figures (as in the Exchange "You send" field), labels changed from mono uppercase to sentence-case sans, asset chips made pill-shaped (`rounded-full`), field panels changed to `rounded-2xl`, fee values changed to semibold sans, the duplicate "Step n of 3" line under the stepper removed, and pay-in/recipient badges set to nowrap on mobile.

Difference kept on purpose: the Exchange widget uses `--sd-*` CSS variables (including a Manrope font on some buttons) that exist only while that component is mounted. Private Send uses the Tailwind tokens and the guest card recipe instead (plan section 0).

## Not verified

- No real backend or Laravel mock mode was used. All API behaviour comes from Playwright fixtures that follow the contract in `plan.md` section 0.
- No QR code is shown. No QR library or component exists and `package.json` must not change. The pay-in address is selectable text with copy buttons.
- The countdown speech at 60/30/10/0 s is checked in jest (`QuoteTimer.test.tsx`), not with a real screen reader.
