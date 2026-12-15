# IP-only deployment: verification

Dev machine: Windows, Docker Desktop (Compose v5.3.1), PHP 8.x. No SSH, no server access, nothing deployed.

## Run and passed
- `docker compose -f docker-compose.prod.yml -f docker-compose.prod.ip.yml --env-file <scratch env> config`: exit 0. `web` publishes only `HTTP_PORT -> 80`, no 443, no `/etc/letsencrypt` or `/var/www/certbot` mount, no other service has ports, `app` keeps `app_storage` and gets `www-ip.conf`, rabbitmq gets `low-memory.conf`, mem limits as designed (horizon raised to 640m after measurement).
- Domain mode: `docker compose -f docker-compose.prod.yml --env-file <scratch env> config` still publishes 80 and 443.
- `bash -n` (bash:5 container) and `shellcheck -x` (koalaman/shellcheck:stable) on `scripts/_prod-env.sh`, `deploy-prod.sh`, `backup-prod.sh`: clean after fixing SC2164 and SC2034.
- `php -l config/horizon.php`: OK. Horizon `processes` is `maxProcesses` for `balance=auto`.
- Tests in the dev container: `php artisan test --filter=AuthCookieSecureTest` 2 passed (cookie not Secure with `session.secure=false` in production; Secure when unset). `tests/Feature/TwoFactor/TwoFactorLoginTest.php` 7 passed.
- Smoke test of IP mode, project `pxsmoke`, port 18088, via `NO_GIT=1 scripts/deploy-prod.sh` in Git Bash: sequential builds of app, web and frontend succeeded, migrations ran, stack started. Second run with `SKIP_BUILD=1` printed `OK` for the in-container and published-port health checks, took a pre-deploy dump.
  - `curl /up` 200, `/` 200 from Next.js, `/api/v1/currencies` 200 JSON, `/dashboard` redirected to `http://localhost:18088/auth` (port kept, so the `$http_host` change works).
  - `horizon:status`: running. `nginx -t`: ok. php-fpm `max_children=6`. RabbitMQ watermark 0.2684 GB.
  - Only `web` has a published port (`0.0.0.0:18088->80`).
  - `docker stats` (empty DB): web 5 MB, horizon 464 MB of 512 (raised limit to 640m), scheduler 176 MB, rabbitmq 141 MB, db 62 MB, app 52 MB, frontend 40 MB, redis 9 MB. About 0.95 GB total.
  - `scripts/backup-prod.sh`: success creates a valid gzip (`gzip -t` ok). With `db` stopped it exits 1, prints `backup FAILED`, and leaves no `nightly-*` or temp file.
- Teardown: `down -v`, scratch `.env.production` and `backups/` removed, smoke images removed.

## Not run
- AlmaLinux 10 dnf install, firewalld, SELinux, CSF, CyberPanel coexistence, real 3.6 GB memory behavior, build time on the VPS. Docker install steps were checked against docs.docker.com (AlmaLinux page, GPG fingerprint) and that `download.docker.com/linux/rhel` and `linux/centos` have `docker-ce.repo` and an `el10` repo. The `DOCKER-USER` rule and the CSF `DOCKER` option are not verified (the guide says so).
- Login via curl (no seeded user); covered by `AuthCookieSecureTest`.
- Windows quirk found: native curl with `-o /dev/null` fails under Git Bash, so the script uses `> /dev/null`.
- Build-time warnings from the Next build (`getCurrencies`/`getPartners` fetch to `app` failed while building) occur because the backend is not reachable during `next build`. Pre-existing, the image still builds and runs.
