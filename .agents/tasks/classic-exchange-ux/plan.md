# Implementation Plan: Classic Exchange (authenticated) UI/UX redesign

Read `findings.md` (same folder) first. The finding IDs F1–F19 are referenced below.

## Ground rules

- **Repo:** `E:\laravel\payments\PaymentExchange`, branch `fintechEngineeringIntegration`, working directly in this checkout (no worktree). Use absolute paths.
- **Presentation only.** Do not change backend/API contracts, request payloads (`ExchangeApi.calculate`, `ExchangeApi.create` FormData fields), query keys, step transitions, validation (`canProceedStep1`, `walletComplete`, `canSubmit`), file rules, or `swapCurrencies`/`resetAll` semantics. There are no new dependencies (no Tailwind plugins either).
- **Do not edit** `frontend/components/shared/QuoteExchangeWizard.tsx`, `GuestExchangeWizard.tsx` or `CurrencyPicker.tsx`.
- **Design tokens** (`frontend/tailwind.config.ts`): `ink #12212B`, `ink2 #1B323F`, `paper #F2F4EF`, `gold #C9A227`, `goldDark`, `emerald`, `brick`, `muted`. Labels use `font-mono text-[10px]/[11px] uppercase tracking-wide text-paper/40–50`. Primary CTA is `bg-gold text-ink`.
- Leave unrelated untracked files under `.agents/tasks/*` alone.

## How to run, authenticate and capture

- The stack is already running in docker: `payment-exchange-frontend` serves `next dev` on :3000 and bind-mounts `frontend/`, so edits hot-reload; `payment-exchange-app` (Laravel) runs on :8000. **Do not restart containers.** If :3000 is down, run `docker compose up -d frontend` from the repo root.
- **Authenticated view:** the seeded local user is `customer@example.com` / `password123`. Browser auth needs the token in `localStorage.auth_token`; the cookie alone gives a 401 (see findings).
- **Screenshot script** (no dependencies, uses installed Chrome): it logs in, opens `/` and `/exchange`, clicks the tab, and captures desktop 1280 and mobile 390 views into `screenshots/`. It prints DOM metrics, including `horizontal overflow: true|false`.
  - Classic tab: `node E:\laravel\payments\PaymentExchange\.agents\tasks\classic-exchange-ux\shoot.mjs after` (about 3–4 minutes, because `/currencies` is slow).
  - Live tab: `node E:\laravel\payments\PaymentExchange\.agents\tasks\classic-exchange-ux\shoot.mjs after live`.
  - Run it with `Start-Process ... -RedirectStandardOutput` or as a background process, and poll the log. A foreground call can exceed the tool timeout.
  - Before-state images already exist: `before-*-classic-*` and `before-*-live-*`.
- **Checks** (run in `E:\laravel\payments\PaymentExchange\frontend`):
  - `npx tsc --noEmit`: the baseline has exactly 1 unrelated error (`qrcode.react` in `PayInInstructions.tsx`). Pass means no new errors.
  - `npx next lint --file components/shared/AuthenticatedExchangeWizard.tsx --file "app/(marketing)/AuthCheck.tsx" --file "app/(app)/exchange/page.tsx"`: the baseline has 4 unescaped-entity errors in the wizard. Pass means 0 errors (warnings are OK).
  - `npx jest`: the baseline is 258/258 tests passing, with 4 privateSend suites failing on missing `qrcode.react`. Pass means the same or better.

## Design decisions

1. **One container width per view.** When the Classic tab is active, the greeting card, tab bar and wizard share one wrapper at `max-w-5xl` (1024 px), on both host pages. Live-tab widths stay exactly as they are today. This fixes F1 and F2 without touching the Live flow's layout logic.
2. **The wizard owns a dark surface.** The root becomes `bg-ink border border-paper/10 rounded-2xl` with inner panels `bg-ink2/40 border border-paper/10 rounded-xl`, and all text uses `paper` shades. The component then reads the same on the dark home hero and on the light `/exchange` page (fixes F6 and F7). The `compact` prop then only removes the outer page padding.
3. **Step labels follow the real flow:** "Pair & amount", "Payment details", "Proof & submit". Step 1 really contains both the pair and the amount, so the suggested "Select pair / Amount & details / Confirm" would mislabel steps 1 and 2. The current step's label is shown on mobile as "Step 1 of 3 · Pair & amount".
4. **Desktop layout (≥ lg) puts the lists side by side** with a 44 px swap button between them: `grid lg:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]`. Below lg the lists stack with the swap button between them. Stacking was chosen over tabs or a bottom sheet because it is simpler, has no hidden state, and there are only 8 classic currencies.
5. **Receive rows use flex** instead of the fixed 220/140 grid. The left side shows the avatar, name and code (truncating). The right side is a stacked block: a rate line (`0.007423 EUR`, mono) and a reserve line (`Reserve 1,234.00` or `Reserve on request`). The column header reads "Rate per 1 {from}". This fixes F3 and F4.
6. **Rate and reserve empty states.** A missing or non-finite local rate shows "Rate on request" in muted text. A null or 0 reserve shows "Reserve on request". When no send currency is selected, nothing is shown. `show_rate` gating is not added, because that would be a behavior change.
7. **Avatar fallback** is a 32 px initials badge: `bg-ink2 border border-paper/10 text-paper/80 font-mono`. It shows the symbol if it is 1–2 characters, otherwise the first 2 characters of the code. The image path is unchanged (fixes F5).
8. **The amount + summary + CTA panel always renders on step 1.** The amount input is disabled with the placeholder "Choose a currency to receive" until both currencies are set. The panel is `sticky bottom-0` with a solid `bg-ink` and top border. On home, the hero's `overflow-hidden` may stop it sticking (F19). Accept a static panel there rather than changing the marketing layout, because the lists are height-capped so the panel stays near the fold.
9. **Pair summary bar** (in the CTA panel): from avatar and code → to avatar and code, then the rate (`calc.rate` when present, otherwise the local rate, otherwise "Rate on request"), the to-currency reserve, and **Limits** `min_buy – max_buy {from}`, shown only when both values are finite and greater than 0. This is display only. **Assumption:** the buy limits of the from currency are the relevant ones, since the request is sent with `type: 'buy'`.
10. **Hint text above Continue** (`aria-live="polite"`), in priority order: "Choose a currency to send" → "Choose a currency to receive" → "Enter an amount" → "Calculating…" → the calc error (existing copy) → empty. The enable condition stays `canProceedStep1`.
11. **No popular or recent chips.** There are only 8 classic currencies, so the lists are fully scannable. Recent chips would need new persistence. Both were left out (YAGNI).
12. **Row components move to module scope.** `SendCurrencyRow` and `ReceiveCurrencyRow` are currently defined inside the component body, so every render creates new component types and remounts the rows. Keyboard focus is lost after selecting a row. They become top-level components that receive the values they need as props.

## Steps

- [ ] 1. **Add a dark thin-scrollbar utility.** In the existing `@layer utilities` block, add `.scrollbar-dark`:
      - `scrollbar-width: thin; scrollbar-color: rgba(242,244,239,0.18) transparent;`
      - `::-webkit-scrollbar { width: 6px; height: 6px }`
      - `::-webkit-scrollbar-track { background: transparent }`
      - `::-webkit-scrollbar-thumb { background: rgba(242,244,239,0.18); border-radius: 9999px }`, and a hover state at 0.3.

      Files: `frontend/app/globals.css`

      Verify: `npx tsc --noEmit` shows only the baseline error. Reload `/` in the browser and confirm the page still renders.

- [ ] 2. **Unify container widths in both hosts** (decision 1, F1, F2, F16).
      - `AuthCheck.tsx` `LoggedInWizard`: change the wrapper class to `isWide ? 'max-w-6xl' : tab === 'classic' ? 'max-w-5xl' : 'max-w-2xl'`.
      - `AuthCheck.tsx` greeting card: add `whitespace-nowrap` to both links, `min-w-0 truncate` to the name/email block, and hide the email below `sm` (`hidden sm:block`).
      - `exchange/page.tsx`: compute one `const width = tab === 'classic' ? 'max-w-5xl' : null`. When it is set, apply it to the header, tab bar and content wrappers. Otherwise keep the current classes exactly: header and tabs `max-w-4xl`; content `max-w-7xl` when `exchange && quote`, else `max-w-2xl`.
      - Do not change `QuoteExchangeWizard` props or `onStepChange` handling.

      Files: `frontend/app/(marketing)/AuthCheck.tsx`, `frontend/app/(app)/exchange/page.tsx`

      Verify: run the lint command (no new errors in these 2 files) and `npx tsc --noEmit` (baseline only).

- [ ] 3. **Restyle the wizard shell, step indicator and avatar** (decisions 2, 3, 7, F6, F7, F8, F5).
      - Shell: replace every `<div className="max-w-6xl mx-auto">` and `max-w-4xl mx-auto` wrapper inside the wizard with `w-full`. Wrap each step's content in the dark surface from decision 2. Make `pageWrap` `''` when `compact`, else `'py-2'`; the old `min-h-screen bg-paper p-4 sm:p-6` painted a light page behind it.
      - Header row: an eyebrow "CLASSIC EXCHANGE" (`text-paper/50 font-mono text-[11px] uppercase`) plus the existing "System: classic" pill, then the title "Manual exchange, verified by our team" and the subtitle "Pay, upload proof, and an admin processes it, usually within 24 hours." The 24-hour copy comes from the existing done screen.
      - Steps 2 and 3 headings: change `text-ink*` to `text-paper*`, and remove the duplicate "Step 2 / 3" chips since the indicator already shows the step.
      - `StepProgress`: render as `<ol aria-label="Progress">` with `<li aria-current={state==='active' ? 'step' : undefined}>`. Use the new labels, with label colors `text-paper` (active), `text-paper/70` (done) and `text-paper/40` (upcoming). Keep 28 px circles, compact connectors (`flex-1 max-w-24`) and `justify-between` within the shell. Below `sm`, show only "Step N of 3 · {label}" text next to the circles.
      - `CurrencyAvatar`: use the initials badge from decision 7, default size 32, keep the image path and `onError` fallback.
      - Fix the 4 pre-existing `react/no-unescaped-entities` errors with `&apos;`. The rendered text stays the same.

      Files: `frontend/components/shared/AuthenticatedExchangeWizard.tsx`

      Verify: lint on the file gives 0 errors; `npx tsc --noEmit` shows the baseline only.

- [ ] 4. **Rebuild step 1 selection lists** (decisions 4, 5, 6, 12, F3, F4, F10–F15). Depends on 3.
      - Move `SendCurrencyRow` and `ReceiveCurrencyRow` to module scope. Pass `fromCurr` and the rate as props; keep `calculateLocalRate` as a pure module function.
      - Rows:
        - `type="button"`, `aria-pressed`, `data-side="send|receive"` (the screenshot script relies on it).
        - `aria-label`, for example "Receive Euro (EUR), rate 0.007423, reserve on request".
        - `min-h-[56px]`, `focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold focus-visible:ring-inset`.
        - Selected state: `bg-gold/15 border-gold/60` plus a filled gold check circle.
      - Add a `formatRate(n)` helper: `n >= 1 ? n.toFixed(4) : Number(n.toPrecision(4)).toString()`, plus the empty states from decision 6.
      - Grid: use decision 4's grid. The swap button goes in the middle column on lg and between the stacked cards below lg: `w-11 h-11 rounded-full bg-ink2 border border-paper/10`, `aria-label="Swap send and receive currencies"`, always rendered, `disabled` (with `disabled:opacity-40`) unless both currencies are set, and calling the existing `swapCurrencies`.
      - Each list card is a `<section aria-labelledby>` with heading "You send" or "You receive".
      - Add a small module-level `SearchBox` component: a search icon, the input (`aria-label` kept), and an `×` clear button (`aria-label="Clear search"`, 44 px hit area) shown when the input has a value. Pressing Escape clears it.
      - No-results state: "No currency matches "{q}"" plus a "Clear search" text button that resets the search and the category to `all`.
      - Lists: `scrollbar-dark max-h-72 lg:max-h-[26rem] overflow-y-auto overscroll-contain`, plus a bottom fade (`sticky bottom-0 h-6 bg-gradient-to-t from-ink pointer-events-none`) so a cut-off row reads as scrollable.
      - `CategoryPills`: `min-h-11 lg:min-h-8 px-3 text-[11px]`. `NetworkPills` scroll buttons: `w-11 h-11 lg:w-8 lg:h-8`.
      - Keep the existing filtering, including the cross-side exclusion that prevents picking the same currency on both sides (F17), and keep the `fromCode` auto-default.
      - Replace the "Loading currencies…" spinner with a skeleton of two list cards (`animate-pulse bg-ink2/60` rows).

      Files: `frontend/components/shared/AuthenticatedExchangeWizard.tsx`

      Verify: lint (0 errors) and `npx tsc --noEmit` (baseline). In the browser, check by keyboard: Tab to a send row and press Enter, and confirm focus stays on that row after selection.

- [ ] 5. **Always-visible amount, summary bar and sticky CTA** (decisions 8, 9, 10, F9, F15). Depends on 4.
      - Render the amount panel whenever `step === 1`, not only when `fromCode && toCode`.
      - Layout: two fields (`grid sm:grid-cols-2`). The amount input is `disabled={!toCurr}` and becomes 44 px tall (`py-3`). Below it goes the pair summary bar from decision 9, then the existing calc rate/fee line and error copy unchanged, then the hint line (decision 10, `aria-live="polite"`), then Continue.
      - Continue stays `disabled={!canProceedStep1}` with `onClick={() => setStep(2)}`, at `min-h-11`, and gets `aria-describedby` pointing at the hint.
      - Panel classes: `sticky bottom-0 z-10 bg-ink border-t border-paper/10 rounded-b-2xl` with `-mx`/`px` to span the shell.
      - Do not change `sanitizeAmount`, the debounce, the `calc` query, or `receiveAmount`.

      Files: `frontend/components/shared/AuthenticatedExchangeWizard.tsx`

      Verify: lint (0 errors), `npx tsc --noEmit` (baseline), `npx jest` (258 tests pass, no new failing suites).

- [ ] 6. **Visual verification and the guard for Live/guest flows.** Depends on 1–5.
      - Run `shoot.mjs after` (classic) and `shoot.mjs after live`. View the `after-*` PNGs. For classic, at 1280 and 390 on both `/` and `/exchange`, confirm:
        - `horizontal overflow: false`;
        - header card, tabs and wizard edges align at one width;
        - step labels are visible;
        - the rate shows a full number or "Rate on request", never "1…";
        - the reserve shows a value or "Reserve on request", never "— EUR";
        - initials badges are legible;
        - the CTA panel and disabled Continue with hint are visible before a receive currency is picked;
        - the lists stack on mobile.
      - Compare `after-*-live-*` against `before-*-live-*`: they must look the same.
      - Manually check (in a desktop Chrome, logged in) that the list scrollbar is thin and dark (F11; headless hides scrollbars), and note whether the CTA sticks on `/` and `/exchange` (F19).
      - Fix any regressions found, then re-run the checks from "How to run" (tsc baseline only, lint 0 errors, jest unchanged).
      - Append an "After" section to `findings.md` listing each F-number as fixed or not, with the screenshot names.

      Files: `findings.md`, plus any fixes in the files above.

      Verify: all three commands match their baselines, and the screenshots meet the criteria above.

## Out of scope

Guest flow, Live wizard internals, the `/transactions` classic list, backend changes, `show_rate` gating, popular or recent chips, and new tests. The wizard has no existing tests, and the changes are presentational.
