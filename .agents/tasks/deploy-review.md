# Production Docker Compose deployment for an AlmaLinux VPS

The change (commit 911927a) adds a standalone `docker-compose.prod.yml`, `Dockerfile.prod` (php-fpm `app` target and nginx `web` target), `frontend/Dockerfile.prod`, nginx templates under `.docker/nginx/prod/`, a production entrypoint, `.env.production.example`, `scripts/deploy-prod.sh` and `DEPLOY_ALMALINUX.md`. The dev compose file and root `Dockerfile` are untouched. The stack matches the real services: php-fpm, Horizon, `schedule:work`, Redis, Postgres, RabbitMQ (used by the outbox publisher) and Next.js. There is no websocket server in the app, so none is deployed.

Watch for: (1) the nightly backup cron in the guide can leave an empty or truncated `.sql.gz` without any failure signal (likely); (2) `config:cache` is skipped because of a Closure in `config/sentry.php` (confirmed, documented in the entrypoint); (3) the TLS nginx template, SELinux labels and the AlmaLinux steps were never executed (confirmed in the evidence log, so they are untested rather than wrong).

**Verdict**: APPROVED

## High-level view

Production is a self-contained compose file. Only `web` (nginx) publishes 80/443. Postgres, Redis, RabbitMQ and php-fpm stay on an internal network. One PHP image runs three roles (fpm, Horizon, scheduler). The entrypoint refuses an empty `APP_KEY`, never migrates and never generates a key. Migrations run once from the deploy script after a pre-migration `pg_dump`.

Secrets are not committed. `.env.production.example` holds only `CHANGE_ME` or empty values. `Dockerfile.prod.dockerignore` excludes `.env*`, so no local env is baked into the image (the evidence shows only `.env.production.example` in the image). Required variables use `${VAR:?}`, so compose fails fast.

SELinux stays enforcing. Config files for one container use `:ro,Z`, host paths shared with host certbot use `:ro,z`, and data uses named volumes. The guide tells the operator not to disable SELinux or relabel system directories.

The guide covers dnf update, swap, deploy user, Docker CE, firewalld 80/443, SELinux, TLS with certbot and a renewal timer, backups, log rotation, systemd start on boot, rollback and a security checklist. The coder ran image builds, a compose smoke test, migrations and linting of the scripts. They did not run the full deploy script, TLS or anything on AlmaLinux.

<details>
<summary>Issues (4)</summary>

1. **Backup cron masks pg_dump failure (likely)**: the pipeline `pg_dump | gzip > file && find ... -delete` has no `pipefail` in cron's `/bin/sh`, so a failed dump leaves an empty file and still prunes old backups. Wrap it in a script with `set -o pipefail` or write to a temp file and move it on success.
2. **config:cache disabled (confirmed)**: `config/sentry.php` holds a Closure for `before_send`. Convert it to a `[Class, 'method']` callable later to enable config caching. Not blocking.
3. **TLS template and certbot hook untested (confirmed)**: run `nginx -t` with a real cert and a first renewal on the VPS. Not blocking.
4. **Redis password on the command line (possible)**: `--requirepass` is visible in `docker inspect` and process listings for anyone in the `docker` group. Those users are already root-equivalent, so low risk. A mounted config or `REDISCLI_AUTH` approach would avoid it.

</details>

<details>
<summary>Details</summary>

### Image and entrypoint

`Dockerfile.prod` builds vendor with `--no-dev` and a classmap-authoritative autoloader, and uses `php:8.4-fpm` with `pdo_pgsql`, `redis`, `pcntl`, `sockets`, `bcmath` and OPcache without timestamp validation. The evidence confirms the extensions load, an empty `APP_KEY` exits with a fatal message, and the artisan commands work. Horizon and the scheduler start through the same entrypoint and run `route:cache`, `view:cache` and `event:cache` at each start. `config:cache` is deliberately skipped because of the Sentry Closure. This costs some boot time per request but is correct.

### Compose topology

Redis uses `noeviction`, which is right because queue data lives there. Horizon has `stop_grace_period: 120s` so in-flight jobs finish. The `web` healthcheck uses the internal 8080 server. nginx resolves `app` and `frontend` at start, so the deploy script restarts `web` after recreating them. Port 9000 and the internal 8080 server are never published. `/prometheus` is not routed to PHP, so it returns 404 from the exact-match location.

### Deploy script

`scripts/deploy-prod.sh` uses `set -euo pipefail`, fast-forward only merges, a health-gated wait for db/redis/rabbitmq, a pre-migration backup when tables exist (with `pipefail` so a failed dump aborts), then `migrate --force`, `up -d --remove-orphans`, `restart web` and `horizon:terminate`. A failed migration aborts before the stack is replaced. `horizon:terminate` failure is ignored by design, since Docker restarts Horizon. Shellcheck passes per the evidence.

### Backup cron gap

The cron line in section 9 of the guide runs `pg_dump | gzip > backups/nightly-DATE.sql.gz && find ... -delete`. Cron uses `/bin/sh` without `pipefail`, so a failed `pg_dump` still returns gzip's success. An empty archive is written and 14-day pruning continues, so a long outage could leave only empty backups. The pre-deploy backup in the script does not have this problem.

### Verification gaps

TLS, SELinux relabeling and the AlmaLinux commands were not exercised because the coder ran on Windows. The guide gives fallbacks (`ausearch`, narrow `chcon`). The host-port check on Windows was inconclusive because another process owns port 80, and was replaced with in-container checks that returned the expected statuses.

</details>

<details>
<summary>File map</summary>

- `docker-compose.prod.yml`: rewritten as standalone prod stack
- `Dockerfile.prod`, `Dockerfile.prod.dockerignore`: php-fpm and nginx images, secret-excluding ignore file
- `frontend/Dockerfile.prod`, `frontend/.dockerignore`: Next.js standalone image
- `.docker/nginx/prod/*`: nginx main config, HTTP and TLS templates, route snippets
- `.docker/php/prod-entrypoint.sh`, `.docker/php/opcache-prod.ini`: runtime entrypoint and opcache settings
- `.env.production.example`: placeholder env template
- `scripts/deploy-prod.sh`: deploy automation
- `DEPLOY_ALMALINUX.md`: server guide
- `.gitignore`, `.gitattributes`: `backups/` ignored, LF for shell scripts

Full diff: `git show 911927a`.

</details>
