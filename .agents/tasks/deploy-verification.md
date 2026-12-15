# Deploy verification log

Machine: Windows, Docker 29.6.2 (Docker Desktop), no bash in WSL (Git Bash used for syntax checks). Nothing was deployed. A temporary `.env.production` with fake values was created for the checks and deleted afterwards.

| # | Command | Result |
|---|---|---|
| 1 | `Test-Path .agents/tasks/deploy-review.json` | False, so implemented from scratch |
| 2 | `docker compose -f docker-compose.prod.yml --env-file .env.production.example config -q` | Fails: `.env.production` not found (the `env_file:` entry needs it). Expected; use a copy with fake values |
| 3 | Same with a fake-value `.env.production` (from the example, `CHANGE_ME` replaced, fake `APP_KEY`) | exit 0. Services: db redis app frontend rabbitmq horizon scheduler web |
| 4 | `docker compose -f docker-compose.yml config -q` (dev) | exit 0 (dev unchanged) |
| 5 | `docker compose -f docker-compose.prod.yml ... build app web frontend` (first try) | Failed: `invalid file request public/storage` (symlink). Fixed by adding `public/storage` to `Dockerfile.prod.dockerignore` |
| 6 | Same build (second try) | Failed: `vendor/laravel/horizon/public` does not exist (Horizon assets are inlined). Removed that copy step and the nginx `/vendor/horizon/` location |
| 7 | Same build (third try) | exit 0. Images: app 1.19 GB, web 74 MB, frontend 307 MB. The frontend image build ran `next build --no-lint` successfully |
| 8 | `docker run --rm --entrypoint sh paymentexchange-app ls -a /app \| grep ^\.env` | Only `.env.production.example`, no real `.env` |
| 9 | `php -m` in app image | bcmath, intl, pcntl, pdo_pgsql, redis, sockets, Zend OPcache present |
| 10 | `docker run --rm -e APP_KEY= paymentexchange-app php -v` | exit 1, "FATAL: APP_KEY is empty" |
| 11 | `docker run ... php artisan --version` (with fake key) | Failed: `Laravel\Pail\PailServiceProvider not found`. Cause: local `bootstrap/cache/packages.php` copied into the image. Fixed by ignoring `bootstrap/cache/*.php` |
| 12 | Same again | Failed: `config:cache` cannot serialize a Closure (`config/sentry.php` `before_send`). Entrypoint now skips `config:cache` (route, view and event caches still built) |
| 13 | Same again | exit 0, `Laravel Framework 13.30.1`; blade and event caches built |
| 14 | `docker run --rm paymentexchange-frontend ls /app/.next/static` | chunks, css, media, build id dir (static assets present) |
| 15 | `docker compose -p pe-smoke ... up -d` (isolated project, fake secrets) | web restart loop: `fastcgi_busy_buffers_size must be less than fastcgi_buffers minus one buffer`. Fixed (`fastcgi_buffer_size 32k`) |
| 16 | After fix: `exec web nginx -t`, then requests from inside the web container | `/` 200 (Next.js), `/up` 200, `/api/v1/health` 200 (database and redis ok), `/prometheus` 404, `/horizon` 403 (not admin), `/api/admin-file` 400 (reaches Next.js route) |
| 17 | Host `curl http://127.0.0.1/...` | 404 for all paths. Another process on this Windows host answers port 80 (dev machine only); not caused by the stack. Health was checked inside the container instead |
| 18 | `docker compose -p pe-smoke run --rm --no-deps app php artisan migrate --force` | exit 0, all migrations DONE |
| 19 | `psql ... count(*) from information_schema.tables where table_schema = current_schema()` in db container (query used by the deploy script) | 101 |
| 20 | `docker logs` horizon / scheduler | Horizon running and jobs executed; scheduler ran `app:publish-outbox-events` and other jobs |
| 21 | `docker compose -p pe-smoke down -v`, removed the fake `.env.production` | Smoke project removed |
| 22 | `bash -n scripts/deploy-prod.sh` and `.docker/php/prod-entrypoint.sh` (Git Bash) | exit 0 |
| 23 | `docker run koalaman/shellcheck:stable scripts/deploy-prod.sh` | exit 0, no findings |
| 24 | `npm run build` in `frontend` on the host | Not run. The same build (`next build --no-lint`) ran inside the Docker build (step 7) |

Not verified: the full `scripts/deploy-prod.sh` run (needs git remote and a server), TLS template (`nginx -t` with real certs), SELinux labels (Windows host), AlmaLinux package steps in `DEPLOY_ALMALINUX.md`.
