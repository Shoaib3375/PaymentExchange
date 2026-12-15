# /exchange white background fix

## Root cause
The (app) layout renders on the global light body (`background: #F2F4EF`, paper). `exchange/page.tsx` and its tabs use `text-paper` / `text-paper/40` and `bg-ink2` cards, which assume a dark host, but the page had no background of its own. The page title "Exchange" and subtitle were paper-on-paper (contrast 1.00). Text on the Live, Classic and Orders tab content (empty state, order rows) had the same problem wherever it sat outside a dark card.

## Fix
`frontend/app/(app)/exchange/page.tsx`: the root wrapper now has `bg-ink text-paper min-h-[calc(100vh-4rem)]` and negative margins that cancel the layout `<main>` padding, so the dark surface runs edge to edge. No other files changed. The home page and guest flow are untouched.

## Verification
Headless Chrome, customer@example.com, 1280 and 390 widths, all three tabs. A script checked every text node under `main` for contrast below 3:1.
- Before: heading and subtitle at 1.00 on every tab and width.
- After: no text below 3:1 on any tab or width. Heading is paper on ink (about 14:1). Subtitle is paper at 40% on ink (about 3.6:1, meets AA for large text only, unchanged styling).
- `tsc --noEmit`: only the known qrcode.react error. `next lint --file`: clean.

Screenshots (`screenshots/`): `before-exchange-{live,classic,orders}-{desktop,mobile}.png` and `after-exchange-{live,classic,orders}-{desktop,mobile}.png`. Script: `shoot-exchange.mjs`.
