# Regression report: currencies and currency images missing

## Root cause
Environment drift, not a code regression. The `payment-exchange-frontend` container was created 47h before commit 3c75232. Commit 3c75232 added `BACKEND_URL: http://app:8000` to `docker-compose.yml`, but the running container was never recreated, so it had no `BACKEND_URL`. The Next rewrite then fell back to its default `http://localhost:8000`. Inside the container, `localhost` is the container itself, so every proxied call failed.

Evidence (before fix): `curl http://localhost:8000/api/v1/currencies` returned 200 (1,047,905 bytes). `http://localhost:3000/api/v1/currencies` returned 500. Frontend logs showed `Failed to proxy http://localhost:8000/api/v1/currencies ... ECONNREFUSED 127.0.0.1:8000`. Both the currency list and `/storage/...` images go through that rewrite, so both broke.

The DB, seeder, image helpers, and `/currencies` page code were not at fault. Currencies exist and the backend serves them.

## Fix
Ran `docker compose up -d --no-deps frontend` to recreate the frontend container with the committed compose env. No source files changed, so there is no code commit. This report is the only commit.

## Verification (after fix, real execution)
- `BACKEND_URL` inside the container: `http://app:8000`.
- `http://localhost:3000/api/v1/currencies`: 200, 1,047,905 bytes (matches the backend directly).
- `http://localhost:3000/currencies`: 200.
- `http://localhost:3000/api/v1/currencies/1099/image`: 200 `image/svg+xml`.
- `http://localhost:3000/storage/currencies/ss_0g_bsc.svg`: 200 `image/svg+xml`.
- Not run: tsc, lint, and tests, because no frontend code changed. No browser screenshot was taken. The `/currencies` page renders client-side, so I checked the proxied endpoints it depends on instead of the rendered DOM.
- No background processes started. The Docker containers were already running.

## What the user must do
- Docker setup: run `docker compose up -d frontend` once after pulling the compose change. A plain restart is not enough, because env changes need the container recreated. Then hard-refresh the browser. The PWA service worker may have cached failed responses, but it is disabled in dev.
- Non-Docker `npm run dev` on the host: set `BACKEND_URL=http://localhost:8000` in `frontend/.env.local` (it already is) and restart `npm run dev`. If you run the frontend in Docker, the compose value `http://app:8000` takes precedence over `.env.local`.
- Production: set `BACKEND_URL` at `next build` time. The rewrite is baked in at build.

## Noted, not changed
`frontend/.env.local` has `API_BASE_URL_INTERNAL=http://app:8000/api/v1`. That only resolves inside Docker, which is fine for the Docker setup.
