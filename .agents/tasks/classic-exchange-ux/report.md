# Classic Exchange (authenticated) UI/UX redesign: report

## Changed files

| File | What changed |
|---|---|
| `frontend/components/shared/AuthenticatedExchangeWizard.tsx` | Full presentational redesign of the classic flow (details below). No changes to API calls, payloads, query keys, validation (`canProceedStep1`, `walletComplete`, `canSubmit`), step transitions, `swapCurrencies` or `resetAll`. |
| `frontend/app/(marketing)/AuthCheck.tsx` | Logged-in wrapper is `max-w-5xl` when the Classic tab is active (Live widths unchanged). Greeting card: name/email truncate, email hidden below `sm`, buttons `whitespace-nowrap` (no more "My / Orders" wrap). |
| `frontend/app/(app)/exchange/page.tsx` | Classic tab: header, tab bar and content share one `max-w-5xl` width. Other tabs keep their exact previous classes (`max-w-4xl` header/tabs, `max-w-7xl`/`max-w-2xl` content). |
| `frontend/app/globals.css` | New `.scrollbar-dark` utility (thin, transparent track, `paper/18%` thumb, hover 30%). |

`QuoteExchangeWizard.tsx`, `GuestExchangeWizard.tsx` and `CurrencyPicker.tsx` were not touched, so Live and guest flows are unaffected.

## Wizard changes

- **Shell:** one dark surface (`bg-ink border-paper/10 rounded-2xl`) in both hosts. All text uses `paper` shades, so the heading and step labels are legible on the dark home hero too (they were `text-ink` on ink before). The light `min-h-screen bg-paper` wrapper and the inner `max-w-6xl` were removed, so the wizard fills the shared container.
- **Header:** mono eyebrow "CLASSIC EXCHANGE" + "System: classic" pill, title "Manual exchange, verified by our team", subtitle about the 24 h admin review.
- **Step indicator:** `<ol aria-label="Progress">` with `aria-current="step"`, labels "Pair & amount / Payment details / Proof & submit" (these match what each step actually contains). Below `sm` it shows "Step 1 of 3 · Pair & amount". Duplicate "Step 2 / 3" chips removed.
- **Layout:** at `lg` and up the lists are side by side with a 44 px swap button between them; below `lg` they stack with the swap button between. Fixed 220/140 px grid columns are gone, so there is no horizontal overflow.
- **Swap button:** always rendered, disabled until both currencies are chosen, `aria-label`, focus ring.
- **Rows:** moved to module scope, so focus is no longer lost on re-render. `type="button"`, `aria-pressed`, descriptive `aria-label`, `data-side`, min height 56 px, `focus-visible` gold ring, stronger selected state with a gold check badge. Receive rows show the rate (`0.007423 EUR`, 4 significant digits) and "Reserve 1,234.00" or "Reserve on request". Missing rates read "Rate on request". The column header reads "Rate per 1 {from}". On narrow screens the rate and reserve stack under the name.
- **Avatars:** 32 px initials badge (symbol if 1–2 characters, else the first 2 characters of the code) with legible `paper/80` text. The image path and `onError` fallback are unchanged.
- **Search:** icon, 44 px input, × clear button (44 px), Escape clears. No-results state shows "No currency matches "q"" plus a "Clear search" button that resets the search, category and network.
- **Lists:** `scrollbar-dark`, `max-h-72` on mobile and `26rem` on desktop, `overscroll-contain`, bottom fade so a cut-off row reads as scrollable.
- **Touch targets:** category and network pills, and network scroll buttons, are 44 px below `lg` and 32 px at `lg`+.
- **Amount, summary and CTA:** always visible on step 1. The amount input is disabled until a pair is chosen. The pair summary bar shows from → to avatars and codes, the rate (`calc.rate`, otherwise the local rate, otherwise "Rate on request"), the receive reserve, and **Limits** `min_buy – max_buy {from}` when both are > 0. The hint line and Continue are **sticky at the viewport bottom**. The hint (`aria-live="polite"`, linked via `aria-describedby`) reads "Choose a currency to send / to receive / Enter an amount / Calculating… / calc error". Continue stays `disabled={!canProceedStep1}`.
- **Same currency on both sides:** still prevented by the existing cross-side filter.
- **Loading:** two-card skeleton instead of the spinner.
- **Lint:** the 4 pre-existing `react/no-unescaped-entities` errors are fixed with `&apos;` (same rendered text).
- **Not done (by plan decision):** popular/recent chips. There are only 8 classic currencies, and recent chips would need new persistence.

## Commands and results (in `frontend/`)

| Command | Result |
|---|---|
| `npx tsc --noEmit` | 1 error, pre-existing and unrelated (`qrcode.react` missing in `PayInInstructions.tsx`). Same as baseline. |
| `npm run lint` | Exits non-zero because of pre-existing errors in files outside this change. Error count went **15 → 11** (the 4 wizard errors are fixed). |
| `npx next lint --file` (wizard, AuthCheck, exchange page) | **0 errors**. 3 warnings, all pre-existing (2 × `no-img-element`, 1 exhaustive-deps on the `fromCode` auto-default effect). |
| `npx jest` | 258/258 tests pass. 4 suites fail on the same missing `qrcode.react` as baseline. |
| `node shoot.mjs after` / `node shoot.mjs after live` | Classic wizard rendered at all 4 page/width combos with `horizontal overflow: false` (before: `true` on `/exchange` desktop and mobile). Live tab rendered on all 4. |

**Screenshot environment note:** the docker `next dev` on :3000 did not pick up the edits, because the Windows bind mount does not deliver file events and no polling is configured. Following the plan, I did not restart the container. Instead I ran the same source with a host `next dev -p 3001` (a temporary copy with a junctioned `node_modules`, backend still :8000). I added `SHOOT_BASE` env support to `shoot.mjs`. The temporary copy has been removed. **The :3000 container will show the new UI only after its dev server recompiles** (restart the container or touch the files with polling enabled).

## Screenshots (`.agents/tasks/classic-exchange-ux/screenshots/`)

| View | Before | After |
|---|---|---|
| Home, classic, desktop 1280 | `before-home-classic-step1-desktop.png` | `after-home-classic-step1-desktop.png` |
| Home, classic, pair selected, desktop | `before-home-classic-pair-selected-desktop-full.png` | `after-home-classic-pair-selected-desktop-full.png` |
| Home, classic, mobile 390 | `before-home-classic-step1-mobile.png` | `after-home-classic-step1-mobile.png`, `after-home-classic-pair-selected-mobile-full.png` |
| /exchange, classic, desktop | `before-exchange-classic-step1-desktop.png` | `after-exchange-classic-step1-desktop.png`, `after-exchange-classic-pair-selected-desktop-full.png` |
| /exchange, classic, mobile | `before-exchange-classic-step1-mobile.png` | `after-exchange-classic-step1-mobile.png`, `after-exchange-classic-pair-selected-mobile-full.png` |
| Live tab (regression check) | `before-{home,exchange}-live-step1-{desktop,mobile}.png` | `after-{home,exchange}-live-step1-{desktop,mobile}.png` (visually identical) |
| Guest home | (none) | `after-guest-home-desktop.png` (guest hero and wizard render unchanged) |

Note: `*-full.png` captures render `position: sticky` elements at the 900/844 px viewport bottom, so the sticky Continue bar appears over the list in those images. That is the expected sticky behavior at scroll top.

## Not verified

- Dark scrollbar appearance (headless Chrome hides scrollbars). This is CSS only and needs a manual check in desktop Chrome.
- Steps 2, 3 and done were restyled (text colors, shell) but not captured in screenshots, because the script stops at step 1 and moving past step 1 needs a live calc and a proof upload.
