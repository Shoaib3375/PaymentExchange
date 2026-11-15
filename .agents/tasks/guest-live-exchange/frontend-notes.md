# Frontend notes: guest live exchange

Branch `exProfileReview`. Frontend source: `frontend/` (docker service `frontend`, bind mount + `npm run dev`, so HMR applies changes; no rebuild needed. Verified http://localhost:3000 serves the new UI).

## Files changed

Modified: `frontend/components/shared/QuoteExchangeWizard.tsx`, `frontend/app/(marketing)/GuestExchangeWizard.tsx`, `frontend/app/(marketing)/AuthCheck.tsx`, `frontend/app/(app)/exchange/page.tsx`, `frontend/lib/api/index.ts`, `frontend/lib/types.ts`, `frontend/lib/utils.ts`.
New: `frontend/components/shared/QuoteWizardParts.tsx`, `frontend/lib/address.ts`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`, `frontend/__tests__/QuoteWizardParts.test.tsx`, `frontend/__tests__/addressAndAsset.test.ts`.

## Verification (run in `frontend/`)

- `node node_modules/typescript/bin/tsc --noEmit`: exit 0, no errors.
- `npx next lint`: not runnable. The project has no ESLint config, so it opens an interactive setup prompt. I did not add a config. Lint result: not available.
- `npx jest`: 9 suites, 72 tests; 67 pass, 5 fail. All 5 failures are `CurrencyPicker.test.tsx` (already failing, not chased). New tests (`QuoteWizardParts`, `addressAndAsset`) and `nativeCoin` pass.
- Visual check with Playwright (viewport-only shots, 900px tall) at 1280 / 768 / 390: `screenshots/after*.png`, `after2-*.png`. No order was created (Create order not clicked).

## Guest flow (no login, no KYC)

`QuoteExchangeWizard` has a new `guest` prop (set by `GuestExchangeWizard`; logged-in flow untouched).
- Continue with `<Provider>`: re-quotes with `provider` if it differs, then goes to Confirm without calling `/quotes/{id}/accept`.
- Confirm: `POST /guest/orders` with quote_id, destination, memo, refund, email. The response `guest_token` is saved in `sessionStorage['guest-live-order']` (map keyed by order id plus the latest id) and stripped from component state.
- Polling: `useGuestOrder` hits `GET /guest/orders/{id}` with `X-Guest-Token`, every 5 s while `awaiting_deposit`, 10 s otherwise, stops on terminal states. No SSE for guests. Cancel uses `POST /guest/orders/{id}/cancel`. A reload resumes a non-terminal order from sessionStorage; a 404 clears it.
- Caps: provider rows with `amount_usd > guest_limit_usd` are disabled and show "Amounts above $X need verification". Continue is disabled when the selected provider is over cap, with a sign-in hint. If every provider is over cap an alert banner is shown. The best affordable provider is pre-selected. Server `GUEST_LIMIT_EXCEEDED` shows the API message in an alert on Confirm.
- Error mapping on create: QUOTE_EXPIRED, QUOTE_ALREADY_ACCEPTED, ORDER_EXISTS, 404 and RATE_CHANGED fetch a fresh quote and return to the provider step with a notice. GUEST_LIMIT_UNVERIFIABLE, GUEST_NOT_AVAILABLE, GUEST_DISABLED, 429 and validation errors show a message on Confirm.
- Guest quotes expire in 30 to 120 s, so a local countdown runs from `seconds_until_expiry`. At 0 the Continue and Create buttons are replaced by a "get a new quote" action.

## Design items

1. Provider rows: new `ProviderRow` (flex, `min-width:0`, name truncates with title tooltip, tabular numbers, right-aligned amount column that shrinks with ellipsis, precision limited to 6 decimals with the full value in `title`). Rate line shortened to "1 BTC ≈ x" with full text in title.
2. Layout: `useElementWidth` (ResizeObserver on the wizard root). Summary and providers sit side by side only when the container is 720px or wider; otherwise one column with providers first. Summary card amounts are now stacked rows (asset left, truncating amount right) so nothing collides with the arrow. Stepper labels collapse below 480px container width except the active step.
3. Assets: `assetDisplay(code, currencies)` gives ticker and badge. Native ETH-ERC20 shows ETH + "Ethereum" (from `network_label`); USDT-ERC20 shows USDT + "ERC20"; ETH-ARB shows ETH + "ARB". Applied to the coin buttons, rate rows, quote summary, provider rows, confirm, deposit, min-amount text and the in-wizard picker (`NetBadge`). Search still matches full codes.
4. Review: removed a bogus "≈ $0.00" line under the send amount; added `:focus-visible` gold rings (inline `outline:none` was removing focus states), labels tied to inputs, `role=alert/status/timer`, aria-labels on copy buttons with clipboard failure toast, disabled-button text contrast, wrapping header and badges on deposit. Banner changed to "Live quotes from multiple providers · No account or KYC needed"; tab badge "ChangeNOW" changed to "Live" on the guest page, the logged-in tab bar and `/exchange`. Hero chip now "Live quotes · multiple providers" and the "KYC compliant" badge is now "No account needed" (decision O4).
5. Confirm: `GuestConfirmFields` has recipient address with network-aware validation (`lib/address.ts`: EVM, BTC, Tron, Solana, XRP, generic), memo, optional refund address (validated against the sell network), optional email, a "No account or KYC needed" note, order summary with provider and timer. Deposit: "Send exactly X ticker (network) to this address", copy buttons for amount, address and memo, network badge, wrong-network warning, order reference copy box and session note for guests. QR skipped (decision O5).

## Known limits

- The server (USD cap, address checks by provider) stays authoritative; client address validation is a sanity check only.
- Tracking is per browser session (O7). Closing the tab loses the token.
- Create order was not exercised end to end against real providers (would create a real provider order).
