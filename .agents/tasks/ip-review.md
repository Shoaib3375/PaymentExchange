# IP-only HTTP deployment mode for a low-memory CyberPanel VPS

Adds a second deployment mode that serves the stack over plain HTTP on `HTTP_PORT` (default 8088) from `/opt/paymentexchange`, with no domain, no TLS and no host ports other than that one. It is a Compose override file (`docker-compose.prod.ip.yml`) selected by `DEPLOY_MODE=ip` in `.env.production`. The override drops the 443 publish and the `/etc/letsencrypt` and `/var/www/certbot` mounts, sets per-service memory limits, and tunes Postgres, Redis, RabbitMQ, php-fpm, Horizon and Node. Three small code changes make HTTP work: the `auth_token` cookie's Secure flag now follows `SESSION_SECURE_COOKIE`, nginx forwards `$http_host` so redirects keep `:8088`, and Horizon worker counts are env-driven. A new `DEPLOY_IP_ONLY.md` and `scripts/backup-prod.sh` complete it.

Watch for: the real AlmaLinux 10 steps (dnf install, firewalld, CSF, SELinux, the `DOCKER-USER` rule) were not executed and the guide says so (possible, low risk). Memory ceilings sum to about 2.9 GB against about 2.4 GB free, which is deliberate and documented.

**Verdict**: APPROVED

## High-level view

The base `docker-compose.prod.yml` is untouched. IP mode is a separate override that replaces `web` ports and volumes with `!override`, so domain mode still publishes 80/443 and cannot be affected except through the shared edits below. Only `web` publishes a host port, and CyberPanel's certificate directories are never mounted or relabeled.

Three shared edits touch domain mode: the cookie flag (`config('session.secure') ?? app()->isProduction()`, which is null-safe and identical to the old behavior when the variable is unset), nginx `Host $http_host` (equal to `$host` on 80/443), and Horizon `env()` overrides whose defaults equal the old constants. The shared scripts now go through `scripts/_prod-env.sh`, which defaults to domain mode.

Memory is handled through limits plus tuning, and the guide states plainly that ceilings exceed free RAM and that real usage must be checked with `docker stats`. The measured empty-database total is about 0.95 GB, and Horizon's limit was raised to 640m after measurement.

`DEPLOY_IP_ONLY.md` has the full ordered path from pre-flight to removal. `backup-prod.sh` uses `set -euo pipefail`, a temp file, validation, move and then pruning, and both guides call it.

<details>
<summary>Issues (3)</summary>

1. **AlmaLinux 10 host steps unexecuted (possible)** — dnf/Docker repo, firewalld, CSF and `DOCKER-USER` commands could not be run from the dev machine. Run the guide once on the VPS and watch the first deploy's `dmesg` and `docker stats`. This is not blocking because the guide marks these as unverified.
2. **Compose version dependency (likely)** — `!override` needs Compose >= 2.24. The guide states it, and the Docker CE repo installs a current plugin. If the CyberPanel Docker manager already installed an older Docker, the deploy fails fast with a YAML tag error (a troubleshooting row covers it).
3. **Guide wording nits (confirmed, non-blocking)** — section 11 starts at "B." with no "A.", and section 2 says "tell me before continuing", which addresses an assistant instead of the reader. Reword when convenient.

</details>

<details>
<summary>Details</summary>

## Override file isolates IP mode from domain mode

`docker-compose.prod.ip.yml` replaces `web.ports` with `${HTTP_PORT:-8088}:80` and rebuilds `web.volumes` without the Let's Encrypt and certbot mounts, always using the HTTP nginx template. No other service gains a port. The previous deploy review's TLS path is therefore unreachable in IP mode. The evidence file records `docker compose config` for both modes: IP shows only `HTTP_PORT -> 80`, domain still shows 80 and 443. Mode selection is read from `.env.production` without sourcing it, so cron and sudo shells behave the same, and an unknown value exits with an error.

## Plain-HTTP login path

Before this change `secure: app()->isProduction()` made the cookie Secure under `APP_ENV=production`, so a browser would drop it over HTTP and `frontend/middleware.ts` would bounce every login. Both `AuthController::tokenResponse` and `TwoFactorController::buildTokenResponse` now read `session.secure` first. `.env.production.ip.example` sets `SESSION_SECURE_COOKIE=false`. `SANCTUM_STATEFUL_DOMAINS=10.10.10.186:8088` includes the port, and `FRONTEND_URL`, `APP_URL` and `NEXT_PUBLIC_APP_URL` are all `http://10.10.10.186:8088`. The build-time URL is passed to the frontend image as an existing build argument. `AuthCookieSecureTest` covers both directions. The smoke test showed `/dashboard` redirecting to `http://localhost:18088/auth`, which confirms the `$http_host` fix. A real login was not exercised, so cookie acceptance in a browser is covered only by the unit-level test.

Security posture: HTTP means the cookie and passwords travel in clear text. The guide's section 20 says so, and says to switch to TLS for real users. Secrets are `CHANGE_ME` or empty placeholders in the template, generated on the server with `openssl`, and the file is chmod 600. `.env.production` is not tracked. The guide's note about the root password having been typed in chat is a good call-out. Port 8088 being reachable regardless of firewalld, because of Docker's NAT rules, is explained with an optional `DOCKER-USER` rule.

## Memory sizing for 3.6 GB

Limits are web 64m, db 512m, redis 192m, rabbitmq 384m, app 512m, horizon 640m, scheduler 256m, frontend 384m. php-fpm is capped at 6 children, Horizon uses 2/1/1/1 workers, RabbitMQ is capped at a 256 MiB watermark with a single scheduler, and Redis keeps `noeviction` so queue data is never dropped. The build runs one image at a time with a 1536 MB heap, behind a 2 GB swapfile and a free-memory warning in the deploy script. This is sensible given the 0.95 GB measured idle footprint. The remaining risk is production load, which only the VPS can show.

## Script behavior and backups

`deploy-prod.sh` now works without git (`NO_GIT=1` or no `.git`), supports `SKIP_BUILD=1` for images loaded with `docker load`, tags the previous images as `:prev` for a rollback without git, and checks the published port from the host. `backup-prod.sh` fails closed: a failed dump, a corrupt gzip or an undersized file leaves no partial backup and no pruning. The evidence shows the failure path (db stopped, exit 1, no leftover file). Both shell scripts passed `bash -n` and `shellcheck`.

## Removal and rollback

Section 18 takes a last backup, runs `down -v`, removes the images and build cache, deletes the directory, cron entry and firewall port, and re-checks that lsws still owns 80/443/8090. Docker and swap removal are optional with a warning about CyberPanel's Docker manager. Rollback covers git checkout, `:prev` images and the pre-deploy database dump.

</details>

<details>
<summary>File map</summary>

Full diff: `git diff 911927a..HEAD` (commit ca8e897).

- `docker-compose.prod.ip.yml`: new IP-mode override (ports, mounts, memory, tuning)
- `.docker/php/www-ip.conf`, `.docker/rabbitmq/low-memory.conf`: low-memory pool and broker settings
- `.docker/nginx/prod/*-routes.inc`: `Host $http_host`
- `.env.production.ip.example`, `.env.production.example`: new IP template and documented optional variables
- `scripts/_prod-env.sh`, `deploy-prod.sh`, `backup-prod.sh`: mode selection, git-less sequential deploy, safe backup
- `app/Http/Controllers/Api/AuthController.php`, `TwoFactorController.php`, `tests/Feature/Auth/AuthCookieSecureTest.php`: configurable cookie Secure flag and test
- `config/horizon.php`, `frontend/Dockerfile.prod`: env-driven workers and build heap
- `DEPLOY_IP_ONLY.md`, `DEPLOY_ALMALINUX.md`: new guide, pointer and backup-script cron

</details>
