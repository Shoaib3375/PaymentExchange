# Frontend check: lint, type-check, production build

Commit under test: `9937fd12f068342601f229d84cc8b0eb3faa6419` on `fintechEngineeringIntegration`. No `frontend/` files differ from HEAD, so the working tree and the commit are the same for the frontend.

## Summary

| Question | Answer |
|---|---|
| (a) Does lint pass? | **No.** `npm run lint` exits 1 with **15 errors** and 43 warnings. |
| (b) Does type-check pass? | **Yes.** `npx tsc --noEmit` exits 0 with no output. |
| (c) Does `npm run build` pass? | **No.** It exits 1. Webpack reports "Compiled successfully", then the build fails at "Linting and checking validity of types" because of the 15 lint errors. |
| (d) Is lint the only thing `--no-lint` hides? | **Yes, for build success.** `npx next build --no-lint` exits 0 from the same clean copy. It still runs the type check ("Checking validity of types"), and all 80 static pages generate. One of the hidden lint errors is a real runtime bug, though (see below). |
| (e) Recommendation | Keep `RUN npm run build` and fix the 15 errors: 14 are mechanical apostrophe escapes and 1 is a hook misuse. Nothing else enforces lint. No CI job runs `next lint`, and the Dockerfile comment "Lint runs separately (npm run lint)" is not true in this repo. |

The hidden error that matters is `react-hooks/rules-of-hooks` at `frontend/app/(admin)/admin/subscription-payment-methods/page.tsx:100`. `toggleStatus` calls `useMutation(...)` inside a click handler (`onClick={() => toggleStatus(m)}`, line 168). React does not allow hook calls outside render. Reading the code, clicking the status pill on the admin Subscription Payment Methods page should throw and never send the update. I did not run this in a browser; the conclusion comes from reading the code.

## Evidence

Raw outputs are in this folder. Each file ends with its exit code.

| File | Command | Exit |
|---|---|---|
| `00-environment.txt` | node/npm versions, port 3000 owner, gitignore checks | 0 |
| `01-lint.txt` | `npm run lint` (in `e:\laravel\payments\PaymentExchange\frontend`) | 1 |
| `02-tsc.txt` | `npx tsc --noEmit` (same dir) | 0 |
| `03-npm-ci-cleancopy.txt` | `npm ci` in the clean copy | 0 |
| `04-npm-run-build-cleancopy.txt` | `npm run build` in the clean copy | 1 |
| `05-next-build-no-lint-cleancopy.txt` | `npx next build --no-lint` in the clean copy | 0 |
| `06-git-status-after.txt` | `git status --short` after all runs | 0 |

### Environment (step 1–2)
- Node v22.19.0, npm 10.9.3. The Dockerfile uses `node:22-alpine`, so the major version matches.
- `frontend/node_modules` and `frontend/package-lock.json` both exist. Lint and tsc ran against the existing `node_modules` without installing anything.
- Port 3000 is held by `com.docker.backend`, forwarding to the container `payment-exchange-frontend`, which runs `next dev`. In `docker-compose.yml` that service bind-mounts `./frontend:/app` but puts `/app/.next` and `/app/node_modules` on anonymous container volumes. The dev server therefore does not use the host's `frontend/.next`.
- I still did not build into the workspace. The PWA plugin rewrites files in `frontend/public/` (which the dev container sees through the bind mount), and one of those files, `public/swe-worker-5c72df51bb1f6ee0.js`, is tracked. Instead I exported HEAD with `git archive HEAD frontend` to `%TEMP%\frontend-check-build\frontend`, ran `npm ci` there, and built there. This also matches a clean-checkout image build better: no `.env.local`, no stale `.next` cache.
- No `NEXT_*`, `SENTRY*`, `API_BASE*` or `NODE_ENV` variables were set in the shell. With `SENTRY_AUTH_TOKEN` unset, `next.config.mjs` skips `withSentryConfig`, which is the same path the Docker build takes.

### Config flags (step 4)
`frontend/next.config.mjs` sets `output: 'standalone'` and `images.remotePatterns`. It sets neither `eslint.ignoreDuringBuilds` nor `typescript.ignoreBuildErrors`, so both default to false: `next build` fails on lint errors and on type errors. `.eslintrc.json` is `{ "extends": "next/core-web-vitals" }`.

### Lint results (step 3): 15 errors, 43 warnings

Errors by rule:
- `react/no-unescaped-entities` (raw `'` in JSX text): 14
- `react-hooks/rules-of-hooks`: 1

Errors by file:

| File | Line(s) | Rule |
|---|---|---|
| `components/shared/AuthenticatedExchangeWizard.tsx` | 764, 787, 895, 1106 | no-unescaped-entities |
| `app/(app)/referrals/page.tsx` | 66, 143 | no-unescaped-entities |
| `app/(app)/subscription-payments/page.tsx` | 124, 191 | no-unescaped-entities |
| `app/(admin)/admin/exchanges/page.tsx` | 296 | no-unescaped-entities |
| `app/(admin)/admin/referrals/page.tsx` | 294 | no-unescaped-entities |
| `app/(admin)/admin/wallets/page.tsx` | 68 | no-unescaped-entities |
| `app/(admin)/admin/withdraw-requests/page.tsx` | 359 | no-unescaped-entities |
| `app/(app)/funding/page.tsx` | 191 | no-unescaped-entities |
| `app/(marketing)/page.tsx` | 427 | no-unescaped-entities |
| `app/(admin)/admin/subscription-payment-methods/page.tsx` | 100 | **rules-of-hooks** |

Warnings by rule (29 files): `@next/next/no-img-element` 29, `react-hooks/exhaustive-deps` 12, `jsx-a11y/role-supports-aria-props` 2. Next 14 fails the build only on errors, so warnings do not block `npm run build`.

### Build results (step 5)
- `npm run build` (`04-…txt`): the PWA service worker compiles, then "✓ Compiled successfully", then "Linting and checking validity of types ...", then "Failed to compile." with the same 15 errors. Exit 1.
- `npx next build --no-lint` (`05-…txt`): it prints "⚠ Linting is disabled.", compiles, passes "Checking validity of types", generates all 80/80 static pages, and prints the route table. Exit 0.
- Expected noise, not failures: during prerender the server pages fetch `http://app:8000/api/v1/...`, which is the fallback in `app/(marketing)/page.tsx` and the `market/*` pages when `API_BASE_URL_INTERNAL` and `NEXT_PUBLIC_API_BASE_URL` are unset. The log shows `getaddrinfo ENOTFOUND app` and "Dynamic server usage: no-store fetch". These are caught and logged (`[getPartners] failed`, `[getCurrencies] failed`), and `/` ends up dynamic (ƒ). The Docker build stage has no `app` host either, so it will log the same messages.
- Build-time env vars the code reads: `NEXT_PUBLIC_API_BASE_URL`, `NEXT_PUBLIC_APP_URL`, `API_BASE_URL_INTERNAL`, `NEXT_PUBLIC_SENTRY_DSN`, `NEXT_PUBLIC_APP_ENV`, `NEXT_PUBLIC_APP_VERSION`, plus `SENTRY_AUTH_TOKEN`/`SENTRY_ORG`/`SENTRY_PROJECT` in `next.config.mjs`. None is required for the build to succeed. Missing `NEXT_PUBLIC_*` values get inlined as `undefined` or fall back to the defaults in code. For example, `lib/api/http.ts` gets `baseURL: undefined`, and `app/layout.tsx` uses `metadataBase` `https://agio.example.com`.
- The regenerated `public/swe-worker-5c72df51bb1f6ee0.js` is byte-identical to the tracked copy (same SHA-256), so a build does not dirty that tracked file.

### Workspace state (step 6)
`git status --short` lists no paths under `frontend/`. `frontend/.next`, `node_modules`, `tsconfig.tsbuildinfo`, `next-env.d.ts` and `.env.local` are all ignored by `frontend/.gitignore`. The Dockerfile is still ` M` and untouched. At the start of this check, `git status` showed only `Dockerfile` plus untracked `.agents/` files. By the end it also listed about 29 modified PHP/docs files under `app/`, `bootstrap/`, `config/`, `routes/` and `tests/`, plus new untracked files such as `tests/Feature/Phase2b3/`. They appeared while this check ran. This check did not touch them; they look like the concurrent Phase 2B-3 workflow's work. The new `.agents/tasks/frontend-check/` folder is untracked, the same as the other `.agents/tasks/*` folders.

### Where lint is enforced (for question e)
- `.github/workflows/deploy.yml` is the only workflow. It never runs `npm run lint`. It runs `docker compose build --no-cache app` (the root `Dockerfile`), and later `docker compose exec -T frontend npm run build || true`, which ignores any frontend build failure.
- `Makefile` has a `lint` target, but it runs PHP Pint only (`docker-compose exec app ./vendor/bin/pint`).
- There is no husky, lint-staged or other pre-commit config.
- So the committed `RUN npm run build` in the Dockerfile is currently the **only** place frontend lint is enforced. With `--no-lint`, nothing enforces it.

## Conclusions and recommendations

1. **Keep `RUN npm run build`** and fix the 15 errors before building the release-candidate image. With `--no-lint`, the RC image would ship the broken toggle on the admin Subscription Payment Methods page, and frontend lint would stop being checked anywhere. The minimal fixes, none of which I applied:
   - The 14 `react/no-unescaped-entities` errors: in the JSX text at the lines listed above, replace `'` with `&apos;` (or wrap the text in `{"..."}`). This changes no behavior.
   - The `rules-of-hooks` error at `subscription-payment-methods/page.tsx:99-110`: move the mutation to component level, next to `destroy`. For example, `const toggle = useMutation({ mutationFn: (m: SubscriptionPaymentMethod) => AdminSubscriptionPaymentMethodApi.update(String(m.id), { is_active: !m.is_active }), onSuccess: … })`, then `onClick={() => toggle.mutate(m)}`. This fixes the button; it currently does not work, based on reading the code.
   - After the fixes, `npm run lint` should exit 0 (warnings are allowed), and `npm run build` should exit 0, as the `--no-lint` run already showed.
2. If an image is needed before those fixes land, `--no-lint` does produce a working build, because type-check and page generation pass. In that case, fix or remove the Dockerfile comment "Lint runs separately (npm run lint)", since nothing runs lint, and track the rules-of-hooks bug as a known RC defect.
3. The working-tree Dockerfile diff mixes two unrelated changes: adding the `sockets` PHP extension in both PHP stages, and the `--no-lint` switch. Committing them separately keeps the RC record clear, and the `sockets` change can go in on its own merits whatever you decide about lint.
4. This is a side finding about reproducibility and does not block anything. The `.dockerignore` patterns `.env.local` and `.env.*.local` match only at the context root, and the `frontend/.dockerignore` is ignored because the build context is the repo root. As a result, a local `docker build` copies `frontend/.env.local` into the node-builder stage, and its `NEXT_PUBLIC_*` values get inlined. A build from a clean CI checkout would not have them. Adding `frontend/.env*.local` (or `**/.env*.local`) to the root `.dockerignore` would make the RC image independent of whichever machine built it.

Cleanup: the clean-copy build directory `%TEMP%\frontend-check-build` (about 1,000 npm packages plus `.next`) is outside the repo and can be deleted.
