# Private Send UI rework: report (iteration 1)

Branch `feature/private-send`, worktree `e:\laravel\payments\PaymentExchange\.worktrees\private-send`. Frontend only. Not pushed and not merged. The main working tree was not touched. Details of every command are in `.agents\tasks\private-send-ui\verification.md`.

## What changed

The Private Send pages are now a single compact widget in AGIO's existing dark marketing style: an ink page with the grid overlay, the guest swap card recipe, gold buttons, Space Grotesk headings and IBM Plex Sans body text. There is no marketing page.

- **Step 1, Amount:** the user types "Recipient gets" and picks an asset+network in an accessible listbox. "You need to send" fills itself from the provider's reverse quote 700 ms after typing stops, as long as the amount passes the local min/max check. Below that: the fee breakdown with an OK / High fee / Too high pill and the 5% / 15% thresholds, then a 120 s countdown bar with "Refresh quote". An expired quote is never renewed automatically. Same asset and same network only.
- **Step 2, Recipient:** recipient address, checked client-side against the network family. A memo/tag field appears when the asset needs one (required or optional). Optional refund address. Back and Next keep what the user typed.
- **Step 3, Confirm and send:** a review with the full recipient address in groups of four, labelled as the recipient. Then the fee breakdown, the countdown, a fee checkbox (warning level only) and the terms checkbox, which mentions compliance screening and review. If the quote expired or was used, the user stays on this step and gets "Refresh quote". A network error offers "Try again" with the same `quote_id`. An address or memo rejected by the server sends the user back to step 2 with the error under the field.
- **Transfer page `/private-send/{id}`:** a state pill, the state heading and a polite live status line. Two separate labelled blocks:
  - **"Deposit address (pay-in)"** with a gold "PAY-IN: SEND HERE" badge, the asset and network in large text, the exact amount, the address, the memo with copy buttons, the deadline countdown and a same-network warning.
  - **"Recipient"** with a "RECIPIENT: RECEIVES FUNDS" badge and the last 4 characters only.
  
  Below them: the timeline (`aria-current`) and state boxes for create_unknown ("do not send funds", no address), expired/abandoned, provider_review, create_failed and completed. If a status refresh fails, the last data stays on screen with a "may be out of date" banner. A missing transfer (404) and an unavailable service (503) each have their own message.
- **History `/private-send/history`:** uses the light `(app)` shell, with rows, state pills, cursor pagination ("Load more") and an empty state.
- **States:** loading skeletons; unavailable (404/disabled); paused (`create_enabled=false`); provider down (503 `PRIVATE_SEND_PROVIDER_UNAVAILABLE`, shown inside the widget); fee blocked; guests disabled (Sign-in link).
- **Bug fixed:** Private Send now has its own axios instance (`lib/privateSend/client.ts`) with no response interceptor. Before, the shared client redirected the whole page to `/maintenance` on any 503, including provider-down.
- **Copy:** rewritten in original AGIO wording. The page never names the provider, never says "Powered by" and never shows commercial terms. The copy lint was extended.
- **Accessibility:** real labels on every field; focus moves to each step heading and to the first invalid field; the countdown is announced only at 60/30/10/0 s; live regions for "You need to send", status and copy feedback; keyboard listbox; skip link; `motion-safe` animations; touch targets of 44 px or more.

## Commits (`git log --oneline d11e5ed..HEAD`)

```
af274b0 fix(private-send): split theme constants for server components and align widget with the exchange card
eb4168b feat(private-send): history page with pagination in the app theme
f42f226 feat(private-send): transfer page with separated pay-in and recipient blocks
db48214 feat(private-send): single 3-step widget with live reverse quote, countdown and focus management
f526ddf feat(private-send): add shell and theme primitives matching the exchange design
5b5c5af feat(private-send): add quote session and countdown hooks
a5a58a0 feat(private-send): rewrite copy and extend the copy lint
eca475c feat(private-send): add error kinds and amount, network and address helpers
0d683e1 fix(private-send): use a dedicated http client so 503 does not redirect to maintenance
```
47 files changed. All are allowed Private Send paths (`git diff --name-only d11e5ed` was checked).

## Test results

- Private Send jest: 17 suites, 175 tests pass. Full `npm test`: 30 suites, 298 tests pass. `copyLint` passes.
- ESLint on the Private Send dirs: clean. Repo-wide `next lint` still has the 15 pre-existing errors, none in Private Send files.
- `tsc --noEmit`: clean. `next build --no-lint`: succeeds.
- Playwright harness with the API mocked: 26 behaviour checks pass (desktop and mobile). Browser console errors come only from the mocked error statuses.

## Screenshots (`.agents\tasks\private-send-ui\shots\`, each `-desktop.png` and `-mobile.png`)

| Area | Screenshots |
|---|---|
| Step 1 | `01-step1-empty`, `02-step1-quote-ok`, `03-step1-quote-warning`, `04-step1-fee-blocked`, `04b-step1-invalid-amount`, `05-step1-expired`, `06-asset-listbox-open` |
| Step 2 | `07-step2-recipient`, `08-step2-memo-xrp` |
| Step 3 | `09-step3-confirm`, `10-step3-expired-refresh` |
| Transfer page | `11-transfer-awaiting-deposit` (deposit instructions), `12-transfer-processing`, `13-transfer-completed`, `14-transfer-failed`, `15-transfer-create-unknown` ("we could not confirm", no address), `16-transfer-provider-review`, `17-transfer-expired`, `19-transfer-not-found`, `20-transfer-stale-banner` |
| Unavailable states | `18-quote-provider-down`, `21-unavailable`, `22-provider-down`, `23-paused` |
| History | `24-history`, `25-history-empty` |
| Exchange widget (for comparison) | `30-exchange-widget` |

## Theme comparison

The Exchange widget was captured at `/exchange` with the API mocked. The landing page `/` returns 500 without a backend because it fetches currencies on the server. Fonts, colours, the gold primary button, the stepper and the dark card match. The Exchange widget uses large sans amounts, sentence-case labels, pill-shaped asset chips and rounded-2xl panels, and Private Send was changed to match (commit `af274b0`). The app has no dark/light toggle, so the public pages are dark and the history page is light, as in the rest of the app.

## Not verified or open

- **No QR code.** No QR library or component exists in the repo and `package.json` must not change. The pay-in address is shown as selectable text with copy buttons.
- **Brand wordmark (decision for the owner):** the Private Send header copies the landing nav, which shows "PaymentExchange". The `/auth` page, the app top bar and the metadata show "AGIO". Changing it is one line: `BRAND_PARTS` in `components/private-send/theme.ts`.
- Only Playwright fixtures were used, no real or Laravel-mock backend.
- No screen reader test. The live-region timing is checked in jest only.
