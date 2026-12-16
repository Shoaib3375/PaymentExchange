# Mobile menu opens the user sidebar

The hamburger on the authenticated dashboard toggled `sidebarOpen` in `app/(app)/layout.tsx`, but `UserSidebar` never received that state and never added the `open` class. `globals.css` (lines 91-92) hides `#sidebar` below 1024px with `translateX(-100%)` and only reveals it with `#sidebar.open`. The commit passes `open` and `onClose` into `UserSidebar`, adds the class, and closes the menu on nav link and logout clicks.

Watch for: the `repro.mjs` script is committed under `.agents/tasks` (possible, low impact). The fix only reaches the phone after the frontend image is rebuilt (confirmed, noted in the report).

**Verdict**: APPROVED

## High-level view

The root cause is a missing prop wiring. The state existed and drove the backdrop, but the sidebar's CSS gate (`.open`) was never applied, so only the dim backdrop appeared. The fix is two files and about 6 changed lines. Desktop is unaffected because the `.open` rule sits inside the `max-width: 1023px` media query.

Evidence is solid. The coder reproduced the failure with Playwright touch taps on iPhone 13 against both dev and a production build (the aside stayed at x=-256 while the backdrop appeared). The same script then passed on iPhone 13, Pixel 7 and a 1280px desktop. The coder also reports tsc, lint and 306 tests passing. I did not re-run them, as instructed.

<details>
<summary>Issues (2)</summary>

1. **Repro script and plan committed in `.agents/tasks`** (possible, non-blocking) — `repro.mjs` and `report.md` are in the commit, while the screenshots, `package.json` and `node_modules` are untracked. Decide whether task artifacts belong in the repo.
2. **Deploy required** (confirmed, informational) — rebuild and redeploy the frontend image. Phones with the old PWA service worker may need one reload.

</details>

<details>
<summary>Details</summary>

## Root cause evidence

I read `globals.css` and confirmed the `#sidebar` transform rules. The before screenshots exist (`before-dev-*`, `before-prod-*`), and the report's claim that the hit-test returns the button rules out z-index and touch-handler theories. The plan's guess (sidebar always visible) was corrected by reproduction, which indicates the diagnosis came from observation and not from code reading alone.

## Behavior of the fix

The `open` class is added only through the template string on the `aside`, so desktop layout is unchanged. Nav links and Log out call `onClose`, so tapping a link closes the menu. The backdrop already closed it. `repro.mjs` asserts all four paths: closed initially, open on tap, close on backdrop tap, and link navigation with close. It also asserts that the desktop sidebar is visible and the hamburger is hidden.

A small note: logout calls `onClose()` before `logout.mutate()`, which is harmless.

## Git hygiene

The reflog shows only commits, with no reset, force push or push. HEAD is one commit ahead of `origin/fintechEngineeringIntegration`'s prior state. The product diff touches only `layout.tsx` and `UserSidebar.tsx`. The report notes that the build deleted the generated `frontend/public/swe-worker-*.js`; `git status` shows it was not staged or committed.

</details>

<details>
<summary>File map</summary>

- `frontend/app/(app)/layout.tsx`: passes `open` and `onClose` to `UserSidebar`
- `frontend/components/shared/UserSidebar.tsx`: accepts the props, adds the `open` class, closes on link and logout
- `.agents/tasks/mobile-menu-fix/report.md`, `repro.mjs`: task evidence

Full diff: `git show 598eb69`.

</details>
