# Classic Exchange (authenticated) — UX audit findings

## Scope and how it was audited

- **Component:** `frontend/components/shared/AuthenticatedExchangeWizard.tsx` (about 1,130 lines; it contains every step of the classic flow). It is rendered in two places:
  - **Home, logged in:** `frontend/app/(marketing)/AuthCheck.tsx` → `LoggedInWizard` → `<AuthenticatedExchangeWizard currencies={classicCurrencies} compact />`. This is the view in the user's screenshot (greeting card, then Live/Classic tabs, then the "System: classic" pill).
  - **App page:** `frontend/app/(app)/exchange/page.tsx`, tab `classic` → `<AuthenticatedExchangeWizard currencies={classicCurrencies} />` (not compact).
- `QuoteExchangeWizard.tsx` (Live tab and guest flow) does **not** render the classic flow. The only places where the two meet are the shared container width and tab bar in the two host files.
- **Runtime audit:** the docker stack was already running (`payment-exchange-frontend` on :3000 with `npm run dev` and a bind mount of `frontend/`, Laravel `payment-exchange-app` on :8000). Screenshots were taken with headless Chrome over CDP, using the zero-dependency script `.agents/tasks/classic-exchange-ux/shoot.mjs`.
- **Auth in the browser:** I logged in via `POST http://localhost:8000/api/v1/auth/login` with the seeded user `customer@example.com` / `password123` (DatabaseSeeder, local DB). Setting only the `auth_token` cookie is **not** enough: the backend returns 401 for cookie-only `/me` because no middleware turns the cookie into a bearer token. The script therefore also writes the token to `localStorage.auth_token`, and the axios interceptor in `lib/api/http.ts` sends it as a `Bearer` header.
- **Data:** `/api/v1/currencies` returns about 1 MB (1,367 rows, of which 8 are classic) and takes 12–45 s on this stack. The script waits for the wizard to render.
- **Screenshots (before):** in `screenshots/`, named `before-{home|exchange}-classic-{step1|pair-selected}-{desktop|mobile}[-full].png`. Desktop is 1280×900 and mobile is 390×844.

## Findings

Each finding is tagged V (verified in screenshots or DOM measurement), C (verified in code), or NV (needs verification during implementation).

| # | Issue | Evidence | Root cause |
|---|---|---|---|
| F1 | **Cards overflow the container and break the layout.** On `/exchange` at 1280 px the document is 1350 px wide (horizontal scroll), and the receive card runs off-screen. On mobile, cards are 556 px wide inside a 358 px container (home clips them; `/exchange` scrolls to 604 px). | V (DOM `scrollWidth`, cards `{w:556}`) | Hosts cap the content at `max-w-2xl` (672 px), but the wizard uses `grid md:grid-cols-[380px_1fr]` and receive rows use `grid-cols-[220px_1fr_140px]`, which needs about 556 px minimum. |
| F2 | **Inconsistent widths.** On home, the header card and tabs are 672 px while the wizard spills wider. On `/exchange`, the header and tabs are `max-w-4xl` (896 px) and the content is `max-w-2xl`. The wizard also has its own inner `max-w-6xl mx-auto`. | V | Three different max-widths for one view. |
| F3 | **Rate column shows "1…" (the user's "1").** The real value is `1 BDT → 0.00742285 EUR`, but it is truncated to its first character. | V (DOM text vs. screenshot) | The `1fr` rate column gets only about 60 px after the 220 px and 140 px fixed columns. |
| F4 | **Reserve shows "— EUR".** | V | `reserve` is null/0 for every classic currency, and the code prints the placeholder `—` followed by the code. |
| F5 | **Currency icons are dim or blank circles.** | V | Only BDT has `image_path`. The fallback renders `currency.symbol` with no text color, so dark text sits on `#1B323F`. The size is 24 px. |
| F6 | **Wizard heading and step labels are invisible on the home (dark) page.** "Authenticated Exchange" and "Quick currency conversion…" are `text-ink` (rgb 18,33,43) on an ink background. Step labels "Amount/Payment/Proof" are `text-ink/50–80`. | V (computed colors; screenshots show only the 1-2-3 circles) | Colors were written for the light `/exchange` page. Steps 2 and 3 headings (`text-ink`, "Exchange order", "Exchange proof") have the same problem. (C) |
| F7 | **Cards disappear into the page on home.** The cards are `bg-ink` with no border on a `bg-ink` hero, so the lists look like floating text with a large empty gap. | V | No surface or border in compact mode. |
| F8 | **Step indicator has no labels on mobile and is oddly spaced.** Labels are `hidden sm:inline`; circles are spread with `flex-1` lines across the full width. There is no `aria-current`, only `aria-label="Step 1 of 3"`. | V / C | Labels hidden below sm, and the indicator is not a list. |
| F9 | **No amount input, summary or Continue on first view.** The amount panel and Continue render only after a receive currency is chosen (`{fromCode && toCode && …}`). No hint explains what to do next. | V (step1 vs pair-selected screenshots) | Conditional render. |
| F10 | **Swap button is hidden until both currencies are set,** and is a 32 px icon in the receive header. | V / C | `{fromCode && toCode && <button …>}` with `w-8 h-8`. |
| F11 | **Bright white native scrollbar on lists** (`max-h-[420px] overflow-y-auto`). | User screenshot. C: `globals.css` only has `.scrollbar-hide`, so there are no dark scrollbar styles. Headless capture hides scrollbars, so it is NV in my captures. | No scrollbar styling. |
| F12 | **List cut off at the bottom.** The last row is half-visible with no fade or affordance. | V | Fixed max-height with no bottom fade. |
| F13 | **Search has no clear button.** The no-results state is plain text with no way to reset. | C | Plain `<input>`. |
| F14 | **Small touch targets.** Category chips are about 22 px tall (`text-[10px] px-2.5 py-1`), the swap button is 32 px, and network scroll buttons are 24 px. Rows are 58 px, which is fine. | V / C | |
| F15 | **Selected state is weak:** only a gold tint, border and small check. The selected send currency is not shown anywhere once you scroll. | V | No pair summary. |
| F16 | **Greeting card buttons wrap on mobile** ("My / Orders", "Dashboard / →") in AuthCheck. | V (mobile screenshot) | Fixed `px` buttons with no `whitespace-nowrap`. |
| F17 | **The same currency on both sides is already prevented**: each list filters out the other side's selection. | C | Keep this behavior. |
| F18 | **Existing lint errors in the wizard:** 4 × `react/no-unescaped-entities` (lines ~764, 787, 895, 1106) and an exhaustive-deps warning. | V (`next lint`) | Pre-existing. |
| F19 | **Sticky CTA risk on home:** the marketing hero `<section className="relative overflow-hidden bg-ink">` (`app/(marketing)/page.tsx:95`) is an ancestor, and `overflow:hidden` can stop `position: sticky` from sticking to the viewport. | C, NV | Verify in the after-screenshots. |

## Baseline checks (before any change)

- `npx tsc --noEmit` (in `frontend/`) gives 1 pre-existing error: `components/private-send/PayInInstructions.tsx: Cannot find module 'qrcode.react'`. The package is not installed in the host `node_modules`; this is unrelated.
- `npx jest` gives 27 suites passing and 4 failing (all privateSend, the same missing `qrcode.react`). 258/258 tests pass.
- There are no existing tests for `AuthenticatedExchangeWizard`, `AuthCheck` or the exchange page.

## After (implementation)

F1 fixed (no horizontal overflow at 1280/390 on / and /exchange). F2 fixed (shared max-w-5xl for Classic). F3 fixed (full rate, e.g. 0.007423 EUR). F4 fixed (Reserve on request). F5 fixed (initials badges). F6/F7 fixed (dark shell, paper text). F8 fixed (labeled ol, aria-current, mobile 'Step 1 of 3 · label'). F9 fixed (amount/summary/hint/Continue always visible). F10 fixed (44px swap always shown, disabled until pair). F11 fixed in CSS (.scrollbar-dark), not visible in headless captures. F12 fixed (bottom fade). F13 fixed (clear button, Escape, no-results reset). F14 fixed (44px targets below lg). F15 fixed (pair summary bar, stronger selected state). F16 fixed (nowrap buttons). F17 kept. F18 fixed (4 unescaped-entity errors). F19: CTA is sticky on /exchange mobile (after-exchange-classic-step1-mobile.png); on / the hero overflow-hidden is not an issue in captures. See report.md for screenshot names.

