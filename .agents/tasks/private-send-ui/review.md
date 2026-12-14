# Private Send frontend rework: review

**Verdict**: APPROVED

The rework replaces the old multi-card Private Send pages with a single compact dark widget (Amount, Recipient, Confirm) that reuses the app's Tailwind tokens, fonts and the guest swap card recipe. All owner-required checks were run in this pass and pass. No HIGH or MEDIUM findings remain. Three LOW polish items are listed below.

Watch for: (1) the standalone header shows the "PaymentExchange" wordmark (copied from LandingNav) while the in-app shell shows "AGIO" (confirmed, LOW); (2) no QR on the deposit page by design, because no QR library exists (confirmed, accepted by the brief); (3) I did not start my own dev server. Live behaviour rests on the coder's Playwright harness output (checks.txt: 26 checks, 0 fail), and I inspected the rendered screenshots (confirmed).

## High-level view

The widget is one component with a three-step stepper. Step 1 takes "Recipient gets" and shows "You need to send" read-only from the provider quote, with a fee breakdown, a countdown and a Refresh button. Step 2 collects the recipient address (and memo or refund address when needed). Step 3 is the review with the terms checkbox. A small 3-item "How it works" strip sits under the card and nothing else marketing-like exists.

The theme matches the existing system. Dark ink background, a `#13222C` card with a gold accent, gold primary button with ink text, and Space Grotesk / IBM Plex fonts. The history page is light inside the real `(app)` shell with the AGIO sidebar, as in other authenticated pages. The Exchange widget screenshot is rendered inside that same shell, so the two share the same dark-card-on-ink language.

The transfer page separates the PAY-IN block (gold border, "PAY-IN: SEND HERE", asset on network chip, exact amount and address with copy buttons, deadline countdown) from the RECIPIENT block (neutral border, last 4 characters only). `create_unknown` shows a red "Do not send funds" box with a reference and no pay-in address. Expired, failed, provider-review, not-found, stale-data and provider-down states each have a screenshot.

A dedicated axios client keeps 503 provider-down responses from redirecting to `/maintenance`. Guest tokens use the existing tokenStore.

## Checks run in this pass (worktree `frontend`)

- `git diff --name-only d11e5ed`: 47 paths. A filter for anything outside the allowed Private Send paths returned nothing. `phpunit.private-send.xml` is untracked and uncommitted. No package.json, lockfile, backend, cors, sidebar or nav edits.
- `npm test`: 30 suites, 298 tests, all pass. This includes the Private Send suites and copyLint.
- ESLint on the changed paths: exit 0, no errors or warnings.
- Repo-wide `next lint`: 15 errors, the same as the pre-existing baseline, so the count did not rise.
- `next build --no-lint`: exit 0, "Compiled successfully". The `getCurrencies` Dynamic-server messages come from the untouched landing page `/`.
- Evidence files exist: plan, verification.md, report, 54 PNGs (desktop and mobile of every requested state), checks.txt, console-errors.txt and the Exchange widget screenshots with computed-style JSON.

## Visual inspection

I opened the following screenshots: quote loaded (desktop), expired quote (desktop), fee warning (mobile), confirm step (mobile), awaiting deposit (desktop), create_unknown (mobile), history (desktop), and the Exchange widget (desktop). Labels are legible, the asset and network are shown beside every amount and address, and the warning and expired states are distinct (HIGH FEE pill with message, struck-out amount with a primary "Refresh quote" and a disabled Continue). No overflow was visible on mobile. The copy contains no anonymity or guaranteed-privacy claims, no ChangeNOW text and no commercial terms. The only privacy sentence is the whitelisted "does not guarantee anonymity" notice.

## Findings

All findings are LOW and non-blocking.

1. Wordmark mismatch (confirmed). The standalone shell header reads "PaymentExchange" (copied from LandingNav, per the plan) while the authenticated shell reads "AGIO". The owner called the system AGIO. It is a one-line constant (`BRAND_PARTS` in `ui.tsx`), so confirm with the owner which brand to show.
2. Duplicate warnings on the deposit page (confirmed). "Send exactly this amount, on this network only..." and "Send only USDT on Tron. Other assets or networks can be lost." sit one above the other and say nearly the same thing. Merge them.
3. Heavy monospace for small text (confirmed). Muted notes, the stepper labels, the min/max hint and the privacy notice use mono uppercase or mono body text, while the Exchange widget uses sans. This is cosmetic. The step title "Step 1 of 3: Amount" also repeats the stepper above it, which is useful as the focus target but redundant visually.

## Not verified

I did not start the dev server myself, and no screen reader test was done. Live behaviour is taken from the coder's harness (mocked API) plus my screenshot inspection. There is no real backend integration.

<details>
<summary>Issues (3)</summary>

1. **Wordmark mismatch** — the standalone header says "PaymentExchange" and the app says "AGIO". Confirm the brand with the owner and change `BRAND_PARTS` if needed.
2. **Duplicate deposit warnings** — merge the two "send exactly / only this network" warnings into one.
3. **Mono-heavy small text** — consider sans for hints and stepper labels to match the Exchange widget more closely.

</details>
