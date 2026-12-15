# Mobile menu fix report

## Root cause
`frontend/app/globals.css` hides `#sidebar` below 1024px (`transform: translateX(-100%)`) and shows it only when it also has the `open` class (`#sidebar.open { transform: translateX(0) }`). `UserSidebar` never received the `sidebarOpen` state from `app/(app)/layout.tsx` and never added `open`. The hamburger toggled state, which only rendered the dim backdrop. The sidebar stayed off-screen, so "nothing happens".
(The plan guessed the sidebar was always visible; reproduction showed it is always hidden via the globals.css rule.) Not a hydration, z-index, service-worker or touch-handler problem: `elementFromPoint` returns the button, no console/page errors.

## Reproduction (before)
`repro.mjs` (Playwright 1.56, iPhone 13, `tap()`), dev `:3000` and local prod build `next build` + `next start -p 3100`:
aside stayed at x=-256 after the tap, backdrop appeared. `open after tap` FAILED on both. Screenshots: `before-dev-iphone13-*.png`, `before-prod-iphone13-*.png`.

## Fix
- `frontend/components/shared/UserSidebar.tsx`: new props `open`, `onClose`; adds `open` class to `<aside id="sidebar">`; nav links and Log out call `onClose`.
- `frontend/app/(app)/layout.tsx`: passes `open={sidebarOpen} onClose={() => setSidebarOpen(false)}`.
Desktop (>=1024px) CSS is untouched.

## Verification (prod build, `BASE=http://localhost:3100 node repro.mjs after prod`)
ALL PASS: iPhone 13 and Pixel 7: closed initially, opens on tap (aside x=0, backdrop present), closes on backdrop tap, `/wallets` link tap navigates and closes. Desktop 1280x800: sidebar visible at x=0, hamburger hidden. Service worker registered (1), console/page errors: none. Screenshots: `after-prod-*.png`.
- `npx tsc --noEmit`: clean. `npm run lint`: no errors (existing warnings only). `npm test`: 31 suites, 306 tests pass.

## Notes
- Local `node_modules` lacked `qrcode.react` (declared in package.json); installed with `--no-save` so the build could run. Unrelated to the bug.
- The build deleted tracked `frontend/public/swe-worker-*.js` (generated); it was not staged. Check `git status` before committing elsewhere.
- Deploy: the ngrok site serves a production build, so the fix reaches the phone only after the frontend image is rebuilt and redeployed. Phones with the old PWA service worker may need a reload or clear-site-data once.
- Live site was not logged into.
