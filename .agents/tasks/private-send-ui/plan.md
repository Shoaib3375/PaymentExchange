# Private Send UI rework: design and implementation plan

Frontend only. Branch `feature/private-send`, worktree `e:\laravel\payments\PaymentExchange\.worktrees\private-send`.
**Diff base (previous branch HEAD): `d11e5ed860695c62c5f491f6d0e43576a61a233c`** (`docs(private-send): add runbook, contract notes and env example (step 15)`). Review with `git diff d11e5ed..HEAD -- frontend`.

All paths below are relative to `W = e:\laravel\payments\PaymentExchange\.worktrees\private-send` unless absolute. Frontend root `F = W\frontend`. Run every command with `cwd = F` (or `W` for git). Never touch `e:\laravel\payments\PaymentExchange` outside `.worktrees`.

Baseline observed (read-only): `npx jest __tests__/privateSend` in `F` gives 8 suites, 95 tests, all pass. Worktree has one untracked file `W\phpunit.private-send.xml`. Never commit it; always `git add` explicit paths, never `git add -A`.

---

## 0. What exists today (findings that drive the design)

Existing Private Send frontend (all new on this branch, editable):

| File | Today |
|---|---|
| `app/(marketing)/private-send/layout.tsx` | noindex metadata, `bg-[#0B1319]` wrapper |
| `app/(marketing)/private-send/page.tsx`, `[id]/page.tsx` | title + one card; `[id]` page polls via `usePsTransfer` |
| `app/(app)/private-send/layout.tsx`, `history/page.tsx` | noindex pass-through; plain list, no pagination |
| `components/private-send/PrivateSendWizard.tsx` | 3 steps `quote -> fee -> recipient`, explicit "Get quote" button, native `<select>`, hard-coded hex colours |
| `FeeBreakdown.tsx`, `RecipientStep.tsx`, `PayInInstructions.tsx`, `TransferStatusView.tsx`, `TransferTimeline.tsx`, `PrivacyNotice.tsx` | all dark hex styling, no focus management, no live regions |
| `lib/privateSend/{api,copy,errors,format,hooks,tokenStore,types}.ts` | contract-correct; types and tokenStore stay as they are |
| `__tests__/privateSend/*` | 8 suites. `copyLint.test.ts` scans `lib/privateSend`, `components/private-send`, `app/(marketing)/private-send`, `app/(app)/private-send`; it also forbids the strings `guestOrderStore|GuestExchangeWizard|UserSidebar|LandingNav` anywhere in those sources, comments included |

Design system of the swap widget (read-only study):
- Tailwind tokens (`tailwind.config.ts`): `ink #12212B`, `ink2 #1B323F`, `paper #F2F4EF`, `paper2 #E4E8DF`, `emerald #1F7A5C`, `brick #B14634`, `gold #C9A227`, `goldDark`, `muted #5B6B70`. Fonts via CSS vars set in `app/layout.tsx`: `font-display` (Space Grotesk), `font-body` (IBM Plex Sans), `font-mono` (IBM Plex Mono). Global helper classes in `app/globals.css`: `.stamp`, `.font-tab`, `.skeleton` (light shimmer), and a global gold `:focus-visible` outline for `a, button, input, [tabindex]` (not `select`, not `[role=option]`).
- Guest swap card (`app/(marketing)/GuestExchangeWizard.tsx`): on a `bg-ink` hero (with a 4%-opacity 40px grid overlay) sits `bg-[#13222C]/90 backdrop-blur-md border border-gold/20 rounded-2xl p-6 shadow-2xl`. Header pill: `px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold tracking-wider uppercase bg-gold/15 text-gold border border-gold/30`. Network chips: `text-[10px] font-mono text-[#8FA3AD] bg-white/5 border border-white/10 px-2 py-0.5 rounded-full`. Status strip: `bg-[#0B1319]/80 border border-gold/10 rounded-xl`.
- The inner `QuoteExchangeWizard` uses `--sd-*` CSS variables that are only injected while that component is mounted (`:root{...}` style tag), so Private Send must not rely on them. Equivalent literals: field `#0F1D2A`/`#0B1319`, line `#27415A`, text `#F2F6FA`, muted `#A7B8C8`, faint `#7F93A6`/`#8FA3AD`, gold `#E8B830` (widget) vs token `gold #C9A227`, ok `#4CC38A`, err `#FF7B72`. Decision: use Tailwind tokens (`gold`, `emerald`, `brick`, `ink`, `ink2`) plus the same arbitrary hex values `GuestExchangeWizard.tsx` already uses (`#13222C`, `#0B1319`, `#8FA3AD`, `#F3F6F4`). No new hex values except `#0F1D2A` for inputs (matches the swap field).
- Dark/light: the app has **no theme toggle and no `dark:` classes**. Marketing surfaces are dark (ink hero + dark card); authenticated `(app)` pages are light (`bg-white border border-paper2 rounded-2xl`, `text-ink`, `text-muted`, h1 `text-xl font-semibold text-ink`). So: public Private Send pages = dark card on ink (same recipe as the guest widget); history page = light (inherits the `(app)` shell: `UserTopbar` + `UserSidebar`, untouched).
- `LandingNav.tsx` pulls marketing links, auth store and `useProfile`; `LandingFooter.tsx` is five link columns. Neither fits "single compact widget, no marketing page", and `copyLint` forbids referencing `LandingNav`. Decision: do **not** import them. Build a small `PrivateSendShell` header that copies the LandingNav look (`bg-ink/95 border-b border-ink2`, gold 32px logo tile with the same SVG path, `font-display font-bold` wordmark) and nothing else. Wordmark text must match `LandingNav` exactly (it renders "Payment" + gold "Exchange"). Keep it in one constant `BRAND_PARTS` in `ui.tsx` so it is a one-line change.

Backend contract (fixed; read from `routes/private_send.php`, `Resources/PrivateSend/*`, proposal section 5):
- `GET /private-send/assets` -> `{data: PsAsset[], meta: {mode, create_enabled, guests_enabled, fee_warn_percent, fee_block_percent, quote_ttl_seconds, notice}}`. Seeded assets: BTC/BTC, ETH/ETH, USDT/ETH, USDT/TRX, USDC/SOL, SOL/SOL, TON/TON (memo optional), XLM/XLM (optional), XRP/XRP (optional); XMR disabled.
- `POST /private-send/quote {asset, network, receive_amount}` -> `PsQuote` (+ `access_token` once for guests). `expires_in_seconds` default 120 (`provider_validity_seconds`). 422 `PRIVATE_SEND_FEE_TOO_HIGH` carries `fee`.
- `POST /private-send/transfers` (+ `X-Guest-Token`) -> 201/200 `awaiting_deposit` with `payin`, or 202 `create_unknown` without `payin`.
- `GET /private-send/transfers/{uuid}` and `GET /private-send/transfers` (auth only, `cursorPaginate(20)`, response `{data, next_cursor}`; Laravel reads the `cursor` query parameter).
- Pay-in is present only in states `awaiting_deposit, deposit_detected, processing, provider_review, payout_pending`. Recipient is `{last4}` only.

### Findings that change the existing code (must fix in this rework)

1. **Shared axios `http` redirects on 503 and 401.** `lib/api/http.ts` response interceptor does `window.location.href = '/maintenance'` for *any* 503, and `/auth` for 401 outside marketing paths. Private Send's `PRIVATE_SEND_DISABLED`, `PRIVATE_SEND_UNAVAILABLE` and `PRIVATE_SEND_PROVIDER_UNAVAILABLE` are all HTTP 503, so today a provider outage would bounce the visitor to `/maintenance` instead of showing "provider down". `http.ts` cannot be edited. Decision: give Private Send its own axios instance (`lib/privateSend/client.ts`, `axios.create` with the same `baseURL` and `withCredentials`, no response interceptor), importing only `getToken` from `@/lib/api/http` (read-only) to keep the Bearer fallback. The 429 case is already handled by `messageFor`.
2. `listTransfers` ignores `next_cursor`. Add `cursor` support and a "Load more" button.
3. `PrivateSendWizard.test.tsx` mocks `@/lib/privateSend/api`; `api.test.ts` mocks `@/lib/api/http`. Both mocks change (see section 7).
4. No QR library is installed (`node_modules` has no `qrcode`/`qr*`, no component under `components`, `app`, `lib` renders a QR, `package.json` has no such dependency) and `package.json` cannot change. Decision: **render the pay-in without a QR** and reserve a layout slot comment-free; say this in the final report. Hand-rolling a QR encoder is rejected (correctness risk, YAGNI).
5. Copy lint is too narrow for the owner's rules. Extend it (section 6).

---

## 1. Decisions (one line of reasoning each)

| # | Decision | Why |
|---|---|---|
| D1 | One `PrivateSendWizard` widget with a 3-step stepper: **1 Amount, 2 Recipient, 3 Confirm**. Fee summary is inline on step 1 (and repeated on step 3), not its own step. | Matches ChangeNOW's functional core and the owner's three steps; removes the old standalone fee step. |
| D2 | Quote is fetched **automatically** (700 ms debounce via existing `useDebouncedValue` from `@/lib/hooks/useDebouncedValue`) once the amount passes local validation. "You need to send" is a read-only output. Stale responses are dropped with a request-sequence ref. | ChangeNOW computes live. Each quote creates a DB row, so debounce plus local min/max validation limits calls (throttle `private-send-quote` exists server-side). |
| D3 | On expiry the quote is **not** silently re-fetched. UI shows "Quote expired" and a "Refresh quote" button (also available before expiry). After a refresh on step 3 the new deposit amount is announced via `aria-live` and the confirm button needs a fresh click. | Unattended re-quoting would burn quotes and could change the amount the user is about to confirm. Countdown comes from `expires_at`, not a hard-coded 120. |
| D4 | Asset selector is a custom accessible listbox (`AssetSelect`): button `aria-haspopup="listbox"`, `role="listbox"` with `aria-activedescendant`, ArrowUp/Down/Home/End/Enter/Escape/type-ahead, closes on outside click, returns focus to the button. Avatar is a letter circle with a deterministic hue (same idea as `CurrencyAvatar` in `QuoteExchangeWizard.tsx`, which is not exported). | Matches the swap widget's chip look; the API provides no icons and `getCurrencyImage` needs a `Currency` id we do not have. |
| D5 | Step state lives in one parent (`PrivateSendWizard`), recipient values are lifted so Back/Next never loses input. Create errors that mean "quote unusable" keep the user on step 3 with a "Refresh quote" action instead of jumping to step 1. | Old code reset to step 1 and lost context. |
| D6 | Client address check uses `validateAddress` from `@/lib/address` (read-only) with code `network === asset ? asset : `${asset}-${network}``, e.g. `USDT-TRX` -> tron, `USDC-SOL` -> solana, `BTC` -> btc, `XRP` -> xrp, `TON`/`XLM` -> generic (length >= 10, no spaces). It blocks Continue on mismatch; server remains authoritative (`PRIVATE_SEND_RECIPIENT_INVALID` shown inline on the field). | Same helper and blocking behaviour the guest swap already ships (`guestFieldErrors`). |
| D7 | Create retry is safe: a network error with no response shows "We could not confirm the request. Check again" with a retry button that re-posts the same `quote_id` (server replays identical fingerprints, proposal 5.5). No automatic retry. | Avoids double-create fear while keeping recovery. |
| D8 | Guest token: keep `saveToken(quote.id, access_token)` on every quote that returns one, and `saveToken(transfer.id, token)` after create (as today). Refreshing a quote saves the new token under the new quote id. | Uses the existing `tokenStore`, as the brief requires. |
| D9 | Transfer page polls with the existing `usePsTransfer` cadence. On refetch failure with stale data, keep rendering the last data and show a "Status may be out of date, retrying" banner (provider-down/network case). Initial-load failures map to: 404 -> not found/other browser, 503 -> temporarily unavailable, other -> generic. | react-query keeps `data` on error; users must keep seeing the pay-in address. |
| D10 | Shell is static (server component) and does not call `/me`. History link is a text link under the widget ("Signed in? View your transfers") to `/private-send/history`. No nav-file edits. | No auth store dependency for guests; satisfies "no nav link" constraint for the shared nav files. |
| D11 | Rename nothing. Keep `PrivateSendWizard`, `RecipientStep`, `FeeBreakdown`, `PayInInstructions`, `TransferStatusView`, `TransferTimeline`, `PrivacyNotice` filenames; rewrite their contents. Add new files only where a new responsibility appears. | Keeps `git diff d11e5ed` readable and tests discoverable. |

---

## 2. Component and file layout

Shared building blocks to **import read-only** (exact paths):

```ts
import { validateAddress } from '@/lib/address'                       // address sanity check (D6)
import { useDebouncedValue } from '@/lib/hooks/useDebouncedValue'    // D2
import { getToken as getAuthToken } from '@/lib/api/http'            // Bearer fallback, inside client.ts only
import { Skeleton } from '@/components/shared/Skeleton'              // history page only (light shimmer; on dark card use animate-pulse bg-white/10 blocks)
import Link from 'next/link'; import { useRouter, useParams } from 'next/navigation'
// global classes from app/globals.css (no import needed): .stamp, .font-tab, global gold :focus-visible ring
// Toaster/sonner is mounted in app/layout.tsx; do not use toasts for copy feedback (use inline aria-live).
```
Do **not** import: `QuoteExchangeWizard`, `CurrencyPicker`, `CurrencyChip`, `GuestExchangeWizard`, `LandingNav`, `LandingFooter`, `UserSidebar`, `guestOrderStore`, `useGuestOrder`, `lib/hooks/index.ts`.

### New and changed files (complete list; all inside allowed paths)

`lib/privateSend/` (under `F`):
- **NEW `client.ts`**: `export const psHttp = axios.create({ baseURL: process.env.NEXT_PUBLIC_API_BASE_URL, withCredentials: true, headers: { Accept: 'application/json', 'Content-Type': 'application/json' } })` plus a request interceptor adding `Authorization: Bearer` when `getAuthToken()` returns a value. No response interceptors.
- **EDIT `api.ts`**: use `psHttp` instead of `http`; `listTransfers(cursor?: string | null)` sends `{ params: { cursor } }` only when set; `apiError`/`apiStatus` unchanged.
- **EDIT `copy.ts`**: new original AGIO copy (section 5). Keep every export that tests import (`PRIVACY_NOTICE`, `STATE_LABELS`, `STATE_MESSAGES`, `CREATE_UNKNOWN_*`, `PROVIDER_REVIEW_BODY`, `SEND_EXACT`, `FEE_*`, `TERMS_LABEL`, `UNAVAILABLE`, `GUESTS_DISABLED`, `PAGE_TITLE`); delete `PAGE_INTRO` and `REGION_ADVISORY` only if unused after the rewrite.
- **EDIT `errors.ts`**: add `errorKind(e): 'unavailable' | 'provider_down' | 'rate_limited' | 'quote_stale' | 'recipient_invalid' | 'memo_required' | 'guests_disabled' | 'blocked_region' | 'network' | 'generic'` (maps stable codes + `status` + "no response"), keep `messageFor` and `isUnavailable`. Add `isNetworkError(e)` (axios error with no `response`). Add messages for `network`.
- **EDIT `format.ts`**: add `validateReceiveAmount(amount, asset): string | null` (moves `AMOUNT_RE` + min/max logic out of the wizard; uses `compareDecimal`), `networkLabel(network)` (map `TRX -> Tron`, `ETH -> Ethereum`, `SOL -> Solana`, `BTC -> Bitcoin`, `TON -> TON`, `XLM -> Stellar`, `XRP -> XRP Ledger`, fallback to the code), `assetAddressCode(asset, network)` (D6), `groupAddress(addr)` (4-char groups for the confirm view, display only), `announceAt(left)` (true at 60, 30, 10, 0 seconds).
- **EDIT `hooks.ts`**: add `useCountdown(expiresAt, now?)` (1 s tick, returns seconds left, cleans up); change `usePsTransfers` to `useInfiniteQuery` (`getNextPageParam: p => p.next_cursor ?? undefined`); keep `usePsAssets`, `usePsQuote`, `usePsCreateTransfer`, `usePsTransfer`, `psKeys`.
- **NEW `useQuoteSession.ts`**: hook owning `{ asset pick, amount, debounced amount, quote, status: 'idle'|'invalid'|'loading'|'ready'|'expired'|'blocked'|'error', error, blockedFee }`, `refresh()`, and the stale-response guard. Saves guest tokens. Pure of JSX so it is unit testable with `renderHook` (React 18 + `@testing-library/react` 16 include `renderHook`).
- `types.ts`, `tokenStore.ts`: unchanged.

`components/private-send/` (under `F`):
- **NEW `ui.tsx`**: class-string constants and tiny primitives used everywhere so the theme is in one place: `CARD` (guest-card recipe above), `FIELD` (`bg-[#0F1D2A] border border-white/10 rounded-xl px-4 py-3 text-[#F3F6F4] font-body focus-visible` handled by global ring), `LABEL`, `BTN_PRIMARY` (`bg-gold text-ink font-semibold rounded-lg px-4 py-3 hover:opacity-90 disabled:opacity-40`), `BTN_GHOST`, `PILL`, `NET_CHIP`; components `Notice({tone:'info'|'warn'|'error'|'ok', role?, children})`, `CopyButton({value, label})` (clipboard, inline "Copied" in an `aria-live="polite"` span, 2 s), `SrOnly`, `BRAND_PARTS`.
- **NEW `PrivateSendShell.tsx`** (server component): `min-h-screen bg-ink` with the grid overlay div from `app/(marketing)/page.tsx` hero, slim header (logo tile + wordmark linking to `/`, right link "Back to exchange" -> `/`), `<main id="main">` centered `max-w-[460px]`, a skip link `<a href="#main" className="sr-only focus:not-sr-only">`.
- **NEW `Stepper.tsx`**: `<ol aria-label="Progress">` three items (Amount, Recipient, Confirm), `aria-current="step"` on the active one, completed ones show a check; text "Step 1 of 3" visible on mobile.
- **NEW `AssetSelect.tsx`** (D4). Props `{ id, assets: PsAsset[], value: number, onChange(i), disabled }`. Shows ticker + network chip + display name; listbox options show `display_name`, `asset`, and network chip.
- **NEW `QuoteTimer.tsx`**: props `{ expiresAt, onRefresh, refreshing }`. Visible `m:ss` plus a progress bar (`role="progressbar"` not needed, decorative `aria-hidden`); a visually-hidden `role="status" aria-live="polite"` region that updates only when `announceAt(left)` is true ("Quote expires in 30 seconds", "Quote expired. Refresh to continue."). "Refresh quote" button always available; when expired the button is the primary action.
- **REWRITE `FeeBreakdown.tsx`**: non-interactive summary (dl): "Recipient gets", "You send", "Fee (amount, percent)", "Network"; level pill `ok` (emerald) / `warn` (gold, with `FEE_WARNING`) / `block` (brick, `FEE_BLOCKED`); shows the thresholds from `fee.warn_threshold_percent`/`block_threshold_percent`. No buttons, no timer. Keep `data-testid` values `ps-receive`, `ps-deposit`, `ps-fee`, `ps-fee-blocked`.
- **NEW `AmountStep.tsx`** (step 1): field A "Recipient gets" (amount input `inputMode="decimal"`, `aria-describedby` for min/max hint and errors, + `AssetSelect` on the right of the same bordered box); field B "You need to send" (`<output aria-live="polite">` read-only box, same asset ticker chip, skeleton pulse while `loading`, "Enter an amount" when idle); `FeeBreakdown` when a quote exists; `QuoteTimer`; blocked fee message (`ps-blocked-fee`); errors via `Notice role="alert"`; primary button "Continue" (disabled unless status `ready` and fee level != block).
- **REWRITE `RecipientStep.tsx`** (step 2): controlled via props `{ asset, network, memo, values, onChange, onBack, onNext }`. Top summary chip "Recipient gets 100 USDT on Tron (TRX)". Field "Recipient address" with label `Recipient {asset} address ({network})` (keep this label shape so tests still match), inline validation on blur and on Next (D6) using `aria-invalid` + `role="alert"` error; memo field when `memo !== 'none'` (`required` vs `optional` text); `<details>` "Refund address (optional)" with refund address and refund memo; helper text "Only a {asset} address on {network} works here." Buttons Back / Continue.
- **NEW `ConfirmStep.tsx`** (step 3): review list: Recipient gets, **Recipient address** (full, grouped, labelled "Recipient address (where {asset} on {network} will be delivered)"), memo, refund address, You send, fee, `QuoteTimer`. Checkboxes: fee acknowledgement (only when `fee.level === 'warning'`, label `FEE_ACK_LABEL`) and terms (`TERMS_LABEL`). Primary "Confirm and send" (disabled until boxes ticked and quote fresh; expired -> button replaced by "Refresh quote"). Create error `Notice role="alert"` with `data-testid="ps-recipient-error"`; for `quote_stale` errors the notice offers "Refresh quote" in place; for `isNetworkError` offers "Try again" (D7).
- **REWRITE `PrivateSendWizard.tsx`**: composes shell content: card header (pill "Private send", H1 "Send privately" `font-display`), `Stepper`, active step, `HowItWorks`, `PrivacyNotice`, history link. Handles assets states: loading skeleton, `isUnavailable` -> `data-testid="ps-unavailable"`, `!meta.create_enabled` -> `data-testid="ps-paused"`, provider down (`errorKind === 'provider_down'`) -> `data-testid="ps-provider-down"` with retry button, `meta.guests_enabled === false` and quote returns `guests_disabled` -> sign-in link to `/auth`. Focus management in section 4.
- **NEW `HowItWorks.tsx`**: `<ol>` of three short items under the widget (original copy, section 5). No FAQ, no marketing sections.
- **REWRITE `PayInInstructions.tsx`**: panel with heading "Deposit address" and a labelled badge "PAY-IN" (see section 3).
- **NEW `StatePill.tsx`**: tone per state (`completed` emerald, `awaiting_deposit`/`processing`/`deposit_detected`/`payout_pending`/`create_requested` gold, `provider_review` gold, `create_unknown`/`create_failed`/`failed`/`expired`/`abandoned` brick, `refund_pending`/`refunded` ink2/white) using `.stamp`-like styling; text from `STATE_LABELS`.
- **REWRITE `TransferStatusView.tsx`**: see section 3. Keeps `data-testid` values `ps-transfer`, `ps-state-label`, `ps-message`, `ps-create-unknown`, `ps-payin-address`, `ps-payin-amount`, `ps-payin-network`, `ps-payin-memo`, `ps-privacy-notice`.
- **RESTYLE `TransferTimeline.tsx`**: same `data-state`/`data-status` attributes and `aria-label="Transfer progress"`; add `aria-current="step"` on the current item and a visually-hidden "done"/"current"/"upcoming" suffix; connector line; colours `emerald`/`gold`/`white/20`.
- **RESTYLE `PrivacyNotice.tsx`**: same `PRIVACY_NOTICE` text and `data-testid="ps-privacy-notice"`, smaller muted style with info icon.
- **NEW `TransferScreen.tsx`**: `({ id })` -> `usePsTransfer(id, getToken(id))`; loading skeleton (`role="status"`), not-found / unavailable / error states with link "Start a new transfer" (`/private-send`), stale-data banner (D9), renders `TransferStatusView`. Moves the logic out of the page so it can be tested without `useParams`.
- **NEW `HistoryList.tsx`**: light-theme list (`bg-white border border-paper2 rounded-2xl`, `font-mono` amounts, `StatePill` light variant prop `tone="light"`), "Load more" button using `fetchNextPage`, empty state with link to `/private-send`, `Skeleton` while loading, error `role="alert"`.

`app/` (under `F`):
- **EDIT `(marketing)/private-send/layout.tsx`**: keep `metadata` (noindex) and wrap children in `PrivateSendShell`.
- **EDIT `(marketing)/private-send/page.tsx`**: `<PrivateSendWizard />` only (no extra H1, the widget owns it).
- **EDIT `(marketing)/private-send/[id]/page.tsx`**: `useParams` then `<TransferScreen id={id} />`.
- **EDIT `(app)/private-send/layout.tsx`**: unchanged behaviour (noindex + pass-through); touch only if a comment must be fixed. Prefer no change.
- **EDIT `(app)/private-send/history/page.tsx`**: H1 `text-xl font-semibold text-ink`, `<HistoryList />`, `PrivacyNotice` light variant, "New private send" link button.

`__tests__/privateSend/` (under `F`): see section 7.

---

## 3. Screens

**Step 1 Amount** (all inside the dark card)
```
[pill PRIVATE SEND]                         [Tron][ERC20]... (small chips of enabled networks, optional)
Send privately                (h1, font-display)
(1 Amount) - (2 Recipient) - (3 Confirm)
Recipient gets
[ 100.00            | (T) USDT  Tron v ]
min 5 - max 100,000 USDT
You need to send
[ 101.01 (read-only, aria-live)  | USDT ]
Fee 1.01 USDT (1.01%) [ok]   Network Tron (TRX)
Quote valid 1:42   [Refresh quote]
[ Continue ]
1 Choose asset and amount  2 Enter recipient address  3 Confirm and send        (HowItWorks strip)
Private routing reduces on-chain linkability. It does not guarantee anonymity.
Signed in? View your transfers
```
**Step 2 Recipient**: chip "Recipient gets 100 USDT on Tron (TRX)", address field, optional memo, refund disclosure, Back / Continue.
**Step 3 Confirm**: review rows, countdown, checkboxes, "Confirm and send".
**Transfer page** (`/private-send/{id}`), top to bottom:
1. Header: `StatePill` + H1 (`STATE_LABELS[state]`) + `role="status" aria-live="polite"` line with `state label` and message (announces state changes). Muted line: "Transfer {id first 8}".
2. **Two clearly separated blocks, never merged:**
   - `Deposit address (pay-in)` block (gold border, badge `PAY-IN: SEND HERE`): asset + network shown prominently as a large chip `USDT on Tron (TRX)`; **exact amount** with copy button; **address** (monospace, break-all) with copy button; memo/tag with copy when `extra_id` set; "Send before" deadline with live `useCountdown`; warning `SEND_EXACT` plus "Send only USDT on Tron. Other assets or networks can be lost." No QR (finding 4). Rendered only when `transfer.payin` exists (server decides; `create_unknown` can never show it).
   - `Recipient` block (neutral border, badge `RECIPIENT`): "Recipient gets 100 USDT on Tron (TRX)", "to address ending ...LSaa" (last4 only).
3. Status tracker (`TransferTimeline`).
4. State-specific boxes: `create_unknown` brick "Do not send funds" box with reference id (existing test ids); `expired`/`abandoned` "Do not send funds to this address"; `provider_review` explanation + "contact support"; `create_failed` with link to start a new transfer; `completed`/`refunded` with "Make another transfer" link; pending (`create_requested`) "Do not send funds yet" with spinner-free text.
5. Stale-data banner (D9) and `PrivacyNotice`.

---

## 4. Focus management and accessibility

- Every step container has a heading `<h2 ref tabIndex={-1}>` ("Step 2 of 3: Recipient"). `PrivateSendWizard` keeps `headingRef` and in a `useEffect` on `step` change (skip first render) calls `headingRef.current?.focus()`. Back also focuses the previous step heading.
- On a failed Continue (validation), focus moves to the first invalid field via `ref.focus()`; error text is in an element referenced by `aria-describedby` and has `role="alert"`.
- Create failure: focus the error `Notice` (`tabIndex={-1}`); after "Refresh quote" success focus returns to the "Confirm and send" button and the new amount is announced in the `<output>`/live region.
- Live regions: quote timer announces at 60/30/10/0 s only (never every second); "You need to send" `<output aria-live="polite">`; transfer status line `role="status"`; copy buttons announce "Copied" in an `aria-live="polite"` span; unavailable/paused/provider-down boxes use `role="alert"` on first render.
- Labels: every input has a real `<label htmlFor>`; checkboxes wrap their text in `<label>`; `AssetSelect` button has `aria-label` "Asset and network, currently {ticker} on {network}" and `aria-labelledby` to the visible label; listbox options expose `aria-selected`.
- Keyboard: all controls reachable in DOM order; Enter submits step forms (each step is a `<form noValidate onSubmit>`); Esc closes the listbox; no focus traps; focus ring comes from the global `:focus-visible` rule, so for `[role=option]`/`select` add `focus-visible:ring-2 ring-gold` classes.
- `prefers-reduced-motion`: use `motion-safe:animate-pulse` and `motion-safe:transition-*` on every animation.
- Contrast: body text `#F3F6F4` on `#13222C`; muted text never darker than `#8FA3AD`; do not use `text-muted` (`#5B6B70`) on dark.
- Touch targets >= 44px high for buttons and the asset button; amount font 20-24px on mobile (no iOS zoom because inputs are >= 16px).

---

## 5. Copy rules and original AGIO copy

Rules (brief + `copyLint`): never claim anonymity, untraceability, "no one can look up", "wallet not exposed", guaranteed privacy or compliance-free. Say "private routing", "reduces direct on-chain linkage", "subject to compliance screening and review". No ChangeNOW name, logo, images, text or the 0.4% revenue share anywhere in UI strings. No "Powered by". Do not reuse the phrase "No account or KYC needed" from the swap widget.

Proposed strings (put all in `copy.ts`; JSX must not contain free text beyond labels):
- `PAGE_TITLE = 'Send privately'`
- `PAGE_SUBTITLE = 'Choose how much the recipient gets. We show what you need to send before you confirm.'`
- `PRIVACY_NOTICE` unchanged: `Private routing reduces on-chain linkability. It does not guarantee anonymity.` (the only sentence allowed to contain the stem; the backend sends the same text.)
- `COMPLIANCE_NOTE = 'Transfers are subject to compliance screening and review.'`
- `HOW_IT_WORKS = [ ['Choose asset and amount', 'Pick the asset and enter what the recipient should get.'], ['Enter recipient address', 'Paste the address on the same network.'], ['Confirm and send', 'Send the shown amount to the deposit address we give you.'] ]`
- `LABEL_RECIPIENT_GETS = 'Recipient gets'`, `LABEL_YOU_SEND = 'You need to send'`, `LABEL_PAYIN = 'Deposit address (pay-in)'`, `LABEL_RECIPIENT = 'Recipient'`, `SAME_ASSET_NOTE = 'The recipient receives the same asset on the same network.'`
- `TERMS_LABEL = 'I understand this transfer cannot be reversed once the payout is made, and that it is subject to compliance screening and review.'` (tests match `/cannot be reversed/i`; keep that phrase).
- `SEND_EXACT` keep; `FEE_*` keep; `QUOTE_EXPIRED_NOTE = 'This quote has expired. Refresh it to see the current amount.'`; `PROVIDER_DOWN = 'The routing provider is not responding. Try again in a few minutes.'`; `STALE_STATUS = 'Status may be out of date. We keep trying to refresh it.'`; `NOT_FOUND_TRANSFER` (existing text, reworded without "browser where you created it" only if needed).
- Existing `STATE_LABELS`/`STATE_MESSAGES` stay (they already pass the lint); add `create_requested` message "Do not send funds yet" (already present).

---

## 6. Copy lint update (`__tests__/privateSend/copyLint.test.ts`)

Keep all existing assertions. Extend `FORBIDDEN` with: `no\s+one\s+can\s+(look|see|trace|track)`, `(wallet|address)[^.]{0,40}(not|never)[^.]{0,20}(exposed|visible|revealed)`, `guarante\w*\s+(privacy|private|anonym)`, `compliance[\s-]*free`, `(no|without|skip)\s+(kyc|aml|compliance)`, `changenow`, `0\.4\s*%`, `revenue\s*share`, `powered\s+by`. Add the new bad-example strings to the "lint itself would catch a violation" test. Add a rule test: `COMPLIANCE_NOTE` contains `subject to compliance screening and review`. The sentence `It does not guarantee anonymity.` stays whitelisted exactly as today. Note: do not write the words `LandingNav`, `UserSidebar`, `GuestExchangeWizard`, `guestOrderStore` in any file in the scanned dirs, including comments (the last lint test reads raw text); also keep `changenow` out of comments and test ids because the new pattern scans comment-stripped text only, but the raw-text nav test must still pass.
Run the lint test **first** after editing copy (it is the fast gate).

---

## 7. Test updates

Commands (cwd `F`): `npx jest __tests__/privateSend` (all) and `npx jest __tests__/privateSend/<file>` (single). Jest config: `jest.config.ts`, project `default`, jsdom, `ts-jest` with `jsx: react-jsx`, `@/` alias, `testMatch **/__tests__/**/*.test.(ts|tsx)`. Helper files that are not named `*.test.*` are not collected.

| Test file | Action |
|---|---|
| `api.test.ts` | EDIT: mock `@/lib/privateSend/client` (`{ psHttp: { get, post } }`) instead of `@/lib/api/http`; add: `listTransfers('abc')` calls `get('/private-send/transfers', { params: { cursor: 'abc' } })` and without cursor calls `get('/private-send/transfers')`; add an assertion that `client.ts` source contains no `/maintenance` and no `interceptors.response` (guards finding 1) by reading the file like `copyLint` does. |
| `client.test.ts` | NEW: with `axios` real, assert `psHttp.defaults.baseURL`/`withCredentials`, and that a 503 rejection does not change `window.location` (use axios `adapter` stub that rejects with `{response:{status:503}}`). |
| `errors.test.ts` | NEW: `errorKind` for each stable code, status 503 without code -> `provider_down`? (decision: `PRIVATE_SEND_PROVIDER_UNAVAILABLE` -> `provider_down`; bare 503 -> `unavailable`), no-response -> `network`, 429 -> `rate_limited`. |
| `format.test.ts` | EDIT: add cases for `validateReceiveAmount` (min, max, 9 decimals, empty, leading zeros), `networkLabel`, `assetAddressCode` (BTC, ETH, USDT/TRX -> `USDT-TRX`), `groupAddress`, `announceAt`. |
| `FeeBreakdown.test.tsx` | REWRITE for the non-interactive summary: values as sent, ok/warning/block pill and copy, provider warning `role="note"`. Remove continue/expiry cases (moved). |
| `QuoteTimer.test.tsx` | NEW with jest fake timers: shows `1:30`, announces only at thresholds, shows expired state and calls `onRefresh`. |
| `AssetSelect.test.tsx` | NEW: opens with click/Enter/ArrowDown, ArrowDown/Up/Home/End move `aria-activedescendant`, Enter selects, Esc closes and restores focus, outside click closes. |
| `useQuoteSession.test.tsx` | NEW (`renderHook`, fake timers, mocked `PrivateSendApi`): no call for invalid amount; one call after 700 ms debounce; stale response ignored when amount changes mid-flight; expiry flips status to `expired` without a new call; `refresh()` calls once and saves the new token; `PRIVATE_SEND_FEE_TOO_HIGH` -> `blocked` with fee. |
| `RecipientStep.test.tsx` | REWRITE for controlled props: no memo for `memo="none"`; required memo blocks Next; optional memo; address mismatch shows error for `USDT/TRX`; trimming; refund fields; Back/Next callbacks; focus moves to the first invalid field. |
| `ConfirmStep.test.tsx` | NEW: shows full recipient address labelled as recipient and the deposit amount; button disabled until terms (and fee ack for `warning`); `block` level has no enabled button; expired shows "Refresh quote" instead; `quote_stale` error shows inline refresh; network error shows "Try again" and re-posts same `quote_id`. |
| `PrivateSendWizard.test.tsx` | REWRITE (mock `PrivateSendApi` as today): flow Amount -> Recipient -> Confirm -> create -> `router.push('/private-send/transfer-1')` with guest token header; auto-quote after typing (use `jest.useFakeTimers` + `advanceTimersByTime(700)`); focus lands on each step heading; unavailable (404), paused, provider-down (503 `PRIVATE_SEND_PROVIDER_UNAVAILABLE` -> `ps-provider-down`, **no navigation to /maintenance**), blocked fee shows `ps-blocked-fee`, guests-disabled shows Sign-in link `/auth`, expired quote on create keeps recipient values and offers refresh, `create_unknown` 202 still navigates to the transfer page. Keep `getToken('quote-1')`/`getToken('transfer-1')` assertions. |
| `PayInInstructions.test.tsx` | NEW: labelled `PAY-IN`, shows asset + network chip, exact amount and address with copy buttons, memo with copy, deadline, and never a QR (`container.querySelector('canvas, svg[data-qr]')` is null); copy button writes to `navigator.clipboard` (mock) and announces "Copied". |
| `TransferStatusView.test.tsx` | EDIT: keep all existing cases (they use the stable test ids); add: Recipient block shows only last4 and is a separate region from "Deposit address (pay-in)" (two distinct `aria-label` regions); status line `role="status"`. |
| `TransferScreen.test.tsx` | NEW: loading, 404 message, 503 message, stale banner after a failed refetch while data is kept (mock `usePsTransfer` or `PrivateSendApi.getTransfer` resolving then rejecting), polling stops on terminal state is already covered by `format.test.ts`. |
| `HistoryList.test.tsx` | NEW: empty state, rows with last4 and state label, "Load more" calls the next page with the cursor. |
| `copyLint.test.ts` | EDIT per section 6. |
| `tokenStore.test.ts` | unchanged. |
| `fixtures.ts` | NEW (not collected as a test): shared `ASSETS`, `QUOTE`, `transfer(state)` builders used by the new tests. |

Gate before each commit: `npx jest __tests__/privateSend` plus `npx tsc --noEmit -p tsconfig.json` and `npx next lint --dir components/private-send --dir lib/privateSend --dir "app/(marketing)/private-send" --dir "app/(app)/private-send"`. Run `npx tsc --noEmit` once **before** changing anything to learn whether the baseline is clean (not measured in this investigation); only fix errors in Private Send files. Final gate: full `npx jest` once (to prove no other suite regressed) and `npx next build` if time allows (needs `NEXT_PUBLIC_API_BASE_URL` set; build must not require the backend because all Private Send pages are client components).

---

## 8. Ordered implementation steps and commits

Each step leaves the tree green (jest + tsc). Conventional commits, scope `private-send`, no push, no merge, no `--no-verify`, explicit `git add <paths>`. Run all git commands with cwd `W`.

1. **Baseline**: `npx jest __tests__/privateSend` (95 pass) and `npx tsc --noEmit`; record results.
2. **Private client + API cursor** (`client.ts`, `api.ts`, `api.test.ts`, `client.test.ts`). Commit `fix(private-send): use a dedicated http client so 503 does not redirect to maintenance`.
3. **Errors/format helpers** (`errors.ts`, `format.ts`, tests). Commit `feat(private-send): add error kinds and amount, network and address helpers`.
4. **Copy + lint** (`copy.ts`, `copyLint.test.ts`; add new exports first, remove dead exports last in step 14). Commit `feat(private-send): rewrite copy and extend the copy lint`.
5. **Theme primitives** (`ui.tsx`, `PrivateSendShell.tsx`, `Stepper.tsx`, `HowItWorks.tsx`, restyle `PrivacyNotice.tsx`; marketing `layout.tsx`). Commit `feat(private-send): add shell and theme primitives matching the exchange design`. Smoke: layout still renders the old wizard inside the new shell (old components still compile).
6. **Hooks** (`hooks.ts` `useCountdown`, infinite transfers; `useQuoteSession.ts`; `useQuoteSession.test.tsx`). Commit `feat(private-send): add quote session and countdown hooks`.
7. **Step 1 parts** (`AssetSelect.tsx`, `QuoteTimer.tsx`, rewritten `FeeBreakdown.tsx`, `AmountStep.tsx` + their tests). Commit `feat(private-send): amount step with live reverse quote and countdown`. The old wizard still imports the old interactive `FeeBreakdown`, so keep the tree compiling: in this step add the new summary as a separate export `FeeSummary` in `FeeBreakdown.tsx` and leave the old `FeeBreakdown` export and its old test cases untouched. Step 9 deletes the old export and its tests.
8. **Step 2 and 3** (`RecipientStep.tsx`, `ConfirmStep.tsx` + tests). Same compatibility rule as step 7: add the new controlled recipient form as a separate export `RecipientForm` in `RecipientStep.tsx` plus the new `ConfirmStep`, leave the old `RecipientStep` export and test untouched, and delete the old export in step 9. Tests for `FeeSummary` and `RecipientForm` live in new files or new `describe` blocks until step 9 merges them.
9. **Wizard swap** (`PrivateSendWizard.tsx` rewrite, `app/(marketing)/private-send/page.tsx`, wizard test rewrite, remove the old interactive `FeeBreakdown`/`RecipientStep` exports and their old tests; make `FeeSummary` the `FeeBreakdown` export and `RecipientForm` the `RecipientStep` export). Commit `feat(private-send): single 3-step widget with focus management and quote refresh`.
10. **Transfer page** (`PayInInstructions.tsx`, `StatePill.tsx`, `TransferStatusView.tsx`, `TransferTimeline.tsx`, `TransferScreen.tsx`, `[id]/page.tsx`, tests). Commit `feat(private-send): transfer page with separated pay-in and recipient blocks`.
11. **History** (`HistoryList.tsx`, `history/page.tsx`, `HistoryList.test.tsx`). Commit `feat(private-send): history page with pagination in the app theme`.
12. **Visual QA** (section 9). Fix issues found as `fix(private-send): ...` commits; screenshots are not committed.
13. **Cleanup**: remove unused exports from `copy.ts`, unused imports; final full `npx jest`, `npx tsc --noEmit`, `npx next lint` for the four dirs. Commit `chore(private-send): remove unused copy and exports`.
14. **Report**: list commits (`git log --oneline d11e5ed..HEAD`), `git diff --stat d11e5ed..HEAD`, and confirm with `git diff --name-only d11e5ed..HEAD` that every changed path is inside the allowed list in section 10.

---

## 9. Mocked dev server and screenshots

Facts: `playwright` is **not** a dependency of `frontend` and is not in `node_modules`; no global Playwright package. Browsers exist on this machine: `C:\Users\SHOAIB\AppData\Local\ms-playwright\chromium-1194` (matches Playwright 1.56.x), plus `C:\Program Files\Google\Chrome\Application\chrome.exe` and Edge. `npm view playwright-core@1.56.1` resolves, so installing outside the repo works. Ports 3000 and 8000 are occupied by the other workflow's processes; **do not use or stop them**. Ports 3417 and 3418 were free when checked; re-check with `netstat -ano | findstr :3417` before use.

Backend mocking approach: **Playwright route interception** (no backend, no code in the repo). Point the frontend at its own origin so there is no CORS or preflight to mock: `NEXT_PUBLIC_API_BASE_URL=http://localhost:3417/api/v1`; every `page.route('**/api/v1/**')` handler fulfils the call, so Next never sees them. All Private Send pages are client components with no server-side fetches, so SSR needs no backend. The `(app)` layout calls `GET /api/v1/me`: fulfil with `200 {"user":{"id":1,"name":"Test User","email":"t@example.com"}}` for the history page and `401` for guest pages (the shared interceptor skips redirect for `/me` URLs).

Steps (all outside the repo):
1. Start dev server (background, cwd `F`):
   `$env:NEXT_PUBLIC_API_BASE_URL='http://localhost:3417/api/v1'; npx next dev -p 3417`
   Wait for "Ready". `.next` is gitignored. Stop it by PID at the end (`Stop-Process -Id <pid>`), never by name, never ports 3000/8000.
2. Install tooling once in a scratch folder:
   `New-Item -ItemType Directory -Force "$env:TEMP\ps-ui-shots"; cd "$env:TEMP\ps-ui-shots"; npm init -y; npm i playwright-core@1.56.1`
   (If the registry is unreachable: fallback is a tiny Node `http` mock on 3418 with CORS headers and `NEXT_PUBLIC_API_BASE_URL=http://localhost:3418/api/v1`, plus `chrome.exe --headless=new --screenshot` for static states only; report that interactive states were not captured.)
3. Script `shots.mjs` in that folder: `chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true })`, contexts for desktop `1280x900` and mobile `390x844` (`deviceScaleFactor: 2`). Use `page.clock.install({ time: ... })` and `page.clock.fastForward(...)` for countdown and expiry states.
4. Route fixtures (inline in the script):
   - `GET .../private-send/assets` -> 200 with the 9 seeded assets (include `memo: 'optional'` for XRP/TON/XLM, `meta.create_enabled: true`, `guests_enabled: true`, `quote_ttl_seconds: 120`, fee thresholds `5`/`15`).
   - `POST .../private-send/quote` -> 201 quote (`expires_in_seconds: 120`, `access_token: 'guest-token-1'`) with variants by receive amount: `100` ok fee (1.01%), `50` warning (10.01%), `5` -> 422 `PRIVATE_SEND_FEE_TOO_HIGH` with fee block, `7` -> 503 `PRIVATE_SEND_PROVIDER_UNAVAILABLE`.
   - `POST .../private-send/transfers` -> 201 `awaiting_deposit` with `payin`; address `...` variants: `TQuoteExpired...` -> 410 `PRIVATE_SEND_QUOTE_EXPIRED`; `TUnknown...` -> 202 `create_unknown` without payin.
   - `GET .../private-send/transfers/{uuid}` -> per-state fixtures for all 14 states keyed by a query-less path id (`/private-send/transfers/00000000-0000-4000-8000-0000000000NN`); one id returns 404, one returns 503 after first success (stale banner), `provider_review` and `create_unknown` included.
   - `GET .../private-send/transfers` -> list of 3 rows with `next_cursor: 'c2'`; with `?cursor=c2` -> 1 row and `next_cursor: null`.
   - `GET .../private-send/assets` variants: 404 (feature off), 503 `PRIVATE_SEND_DISABLED`, `create_enabled: false`, 503 provider down.
5. Screenshots to capture (desktop + mobile each), saved to `e:\laravel\payments\PaymentExchange\.agents\tasks\private-send-ui\shots\<name>-<desktop|mobile>.png`:
   `01-step1-empty`, `02-step1-quote-ok`, `03-step1-quote-warning`, `04-step1-fee-blocked`, `05-step1-expired`, `06-asset-listbox-open`, `07-step2-recipient`, `08-step2-memo-xrp`, `09-step3-confirm`, `10-step3-expired-refresh`, `11-transfer-awaiting-deposit`, `12-transfer-create-unknown`, `13-transfer-expired`, `14-transfer-provider-review`, `15-transfer-completed`, `16-transfer-stale-banner`, `17-unavailable`, `18-provider-down`, `19-history`, `20-history-empty`.
6. Verify with the script (assert, not just capture): after quote 503 `window.location.pathname` is still `/private-send`; Tab order check on step 2; `document.activeElement` is the step heading after Continue; no console errors; tab through `AssetSelect` using the keyboard only. Compare screenshot 02 visually against the landing guest swap card on `/` is **not** possible without backend data (landing server-fetches currencies), so compare against the CSS recipe in section 0 instead.
7. ChangeNOW page was reachable by fetch (functional text only): widget shows "Recipient gets" and "You need to send" fields with an asset chip, then a 3-step "how it works" (select asset, enter recipient address, confirm and send), then marketing blocks and an FAQ. Only the widget and the 3 steps are reproduced; all text, claims, and the revenue-share figure are ignored.

---

## 10. Every file that will be created or changed (all under `F = W\frontend`)

Created:
- `lib/privateSend/client.ts`
- `lib/privateSend/useQuoteSession.ts`
- `components/private-send/ui.tsx`
- `components/private-send/PrivateSendShell.tsx`
- `components/private-send/Stepper.tsx`
- `components/private-send/AssetSelect.tsx`
- `components/private-send/QuoteTimer.tsx`
- `components/private-send/AmountStep.tsx`
- `components/private-send/ConfirmStep.tsx`
- `components/private-send/HowItWorks.tsx`
- `components/private-send/StatePill.tsx`
- `components/private-send/TransferScreen.tsx`
- `components/private-send/HistoryList.tsx`
- `__tests__/privateSend/fixtures.ts`, `client.test.ts`, `errors.test.ts`, `QuoteTimer.test.tsx`, `AssetSelect.test.tsx`, `useQuoteSession.test.tsx`, `ConfirmStep.test.tsx`, `PayInInstructions.test.tsx`, `TransferScreen.test.tsx`, `HistoryList.test.tsx`

Changed:
- `lib/privateSend/api.ts`, `copy.ts`, `errors.ts`, `format.ts`, `hooks.ts`
- `components/private-send/PrivateSendWizard.tsx`, `FeeBreakdown.tsx`, `RecipientStep.tsx`, `PayInInstructions.tsx`, `TransferStatusView.tsx`, `TransferTimeline.tsx`, `PrivacyNotice.tsx`
- `app/(marketing)/private-send/layout.tsx`, `page.tsx`, `[id]/page.tsx`
- `app/(app)/private-send/history/page.tsx` (and `layout.tsx` only if a comment needs fixing)
- `__tests__/privateSend/api.test.ts`, `format.test.ts`, `FeeBreakdown.test.tsx`, `RecipientStep.test.tsx`, `PrivateSendWizard.test.tsx`, `TransferStatusView.test.tsx`, `copyLint.test.ts`

Unchanged on purpose: `lib/privateSend/types.ts`, `tokenStore.ts`, `__tests__/privateSend/tokenStore.test.ts`.

Never touched: every pre-branch frontend file, `GuestExchangeWizard.tsx`, `LandingNav.tsx`, `UserSidebar.tsx`, `config/cors.php`, `package.json`, `package-lock.json`, backend, migrations, `phpunit.private-send.xml`, anything in the main working tree.

---

## 11. Risks and assumptions

- **Brand wordmark**: `LandingNav` shows "PaymentExchange" while `app/layout.tsx` metadata says "AGIO". The shell copies `LandingNav` for visual consistency; one constant (`BRAND_PARTS`) to change if the owner wants "AGIO".
- **Auto-quote rate**: quote throttle limits are server-side (`private-send-quote`); the debounce and the "no auto-refresh on expiry" rule keep calls low. If a 429 comes back, show `messageFor` text and keep the last good quote until it expires.
- **Client address check false negatives**: the families in `lib/address.ts` are strict for BTC/EVM/Tron/Solana/XRP. If an owner-reported valid address is rejected, relax that family in `assetAddressCode` mapping (map to `generic`) rather than editing `lib/address.ts`.
- **Native `/maintenance` redirect** from the shared client still affects *other* app pages; only Private Send is isolated by `psHttp`. The history page lives under the `(app)` layout, which uses the shared `useProfile`; that is outside our control.
- **No QR** (no library, no dependency change allowed). Pay-in is shown as selectable text with copy buttons.
- **Playwright is tooling only**, installed in `%TEMP%`; nothing about it is added to the repo.
- Tests that assume exact old labels (`Asset and network`, `Amount the recipient receives`, button `Get quote`/`Create transfer`) are rewritten; new labels: `Recipient gets` (input label), `Asset and network` (select button label kept), `Recipient {asset} address ({network})`, buttons `Continue`, `Refresh quote`, `Confirm and send`, `Try again`.
