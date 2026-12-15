# Home (:3000) Classic Exchange fix report

## Cause
Docker `next dev` on :3000 got no file events from the Windows bind mount, so it never recompiled commit f1b2192. Files inside the container were identical to the host.

## Fixes
- `frontend/next.config.mjs`: dev-only webpack `watchOptions.poll = 1000` so edits hot-reload through the bind mount.
- Ran `docker compose restart frontend` (frontend only; db/backend untouched).
- `AuthenticatedExchangeWizard.tsx`: image currency avatars (BDT) get a light `bg-paper` backing and ring, so they are visible on dark.
- `AuthCheck.tsx`: tab labels no longer wrap at 390px (smaller text, `whitespace-nowrap`); the Live/Manual badges hide below 420px. "My Orders" fits at 390px.

## Verification (screenshots taken from the :3000 container, as customer@example.com)
- New design now served: step labels, Rate per 1 BDT column, Continue bar, dark scrollbars, tabs/header aligned with the wizard. No horizontal overflow at 1280 or 390.
- Pair selection tested (BDT -> USD-VOLET): rate strip, limits and a disabled Continue with the hint "Enter an amount" render correctly. Steps 2 and 3 were not walked (not automated).
- Screenshots (`.agents/tasks/classic-exchange-ux/screenshots/`): `home-new-home-classic-step1-desktop.png`, `home-new-home-classic-step1-mobile.png` (before the fix), `home-fix-home-classic-pair-selected-desktop-full.png`, `home-fix-home-classic-pair-selected-mobile-full.png` (after). `home-stale-*` shots are connection errors, not stale UI; I never captured the old UI on :3000.
- Note: headless Chrome gets ERR_CONNECTION_REFUSED on `localhost:3000` (IPv6); screenshots use `SHOOT_BASE=http://127.0.0.1:3000`.
- `next lint`: 0 errors, 3 pre-existing warnings. `tsc --noEmit`: one pre-existing error (missing `qrcode.react` in `components/private-send/PayInInstructions.tsx`), unrelated.
