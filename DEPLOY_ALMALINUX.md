# Deploying PaymentExchange on an AlmaLinux VPS (Docker Compose)

No domain, server IP only? Use DEPLOY_IP_ONLY.md instead (HTTP on one port, low memory, coexists with CyberPanel).

Target: one AlmaLinux 8 or 9 VPS running everything in containers: Nginx, Next.js, PHP-FPM, Horizon (queue worker), scheduler, PostgreSQL 16, Redis, RabbitMQ.

Files used: `docker-compose.prod.yml`, `Dockerfile.prod`, `frontend/Dockerfile.prod`, `.docker/nginx/prod/*`, `.env.production` (from `.env.production.example`), `scripts/deploy-prod.sh`.

Dev is unaffected: dev uses `docker compose up` with `docker-compose.yml`. Production always uses `-f docker-compose.prod.yml --env-file .env.production`.

## 1. Sizing

- Minimum 2 vCPU, 4 GB RAM, 40 GB disk. The Next.js build uses about 2 GB, so add swap (section 2) on 4 GB machines.
- Public IP, and a domain with an A record for TLS (can be added after the first deploy).

## 2. Update the system, swap, deploy user

Run as root (or with sudo):

```bash
dnf -y update
dnf -y install git curl tar firewalld
reboot   # if the kernel was updated

# 2 GB swap (skip if the server already has swap: swapon --show)
fallocate -l 2G /swapfile
chmod 600 /swapfile
mkswap /swapfile
swapon /swapfile
echo '/swapfile none swap sw 0 0' >> /etc/fstab

# Non-root deploy user
useradd -m -s /bin/bash deploy
mkdir -p /home/deploy/.ssh
cp ~/.ssh/authorized_keys /home/deploy/.ssh/authorized_keys   # or paste your public key
chown -R deploy:deploy /home/deploy/.ssh
chmod 700 /home/deploy/.ssh && chmod 600 /home/deploy/.ssh/authorized_keys
```

Open a second terminal and confirm `ssh deploy@SERVER_IP` works before changing SSH settings. Then optionally set `PermitRootLogin no` and `PasswordAuthentication no` in `/etc/ssh/sshd_config` and run `systemctl reload sshd`.

## 3. Install Docker CE

The `docker-ce` repository for RHEL/CentOS works on AlmaLinux. Podman and its runtime conflict with Docker CE, so remove them first.

```bash
dnf -y remove podman buildah runc 2>/dev/null || true
dnf -y install dnf-plugins-core
dnf config-manager --add-repo https://download.docker.com/linux/rhel/docker-ce.repo
dnf -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
systemctl enable --now docker
usermod -aG docker deploy
docker compose version
```

The `docker` group gives the `deploy` user root-equivalent power on this host. Keep its SSH keys protected.

## 4. Firewall (firewalld)

```bash
systemctl enable --now firewalld
firewall-cmd --permanent --add-service=ssh
firewall-cmd --permanent --add-service=http
firewall-cmd --permanent --add-service=https
firewall-cmd --reload
firewall-cmd --list-all
```

Do not open 5432 (Postgres), 6379 (Redis), 5672/15672 (RabbitMQ) or 9000 (PHP-FPM). The compose file does not publish them. Docker edits iptables/nftables itself and bypasses firewalld for published ports, which is why only `web` publishes ports.

## 5. SELinux

Leave SELinux in Enforcing mode (`getenforce` should print `Enforcing`). Do not disable it.

- Named volumes (`db_data`, `redis_data`, `rabbitmq_data`, `app_storage`) need no label.
- `docker-compose.prod.yml` mounts repo config files into the `web` container with `:ro,Z` (private label, one container only).
- `/etc/letsencrypt` and `/var/www/certbot` are mounted with `:ro,z` (shared label), because the host certbot also uses them.
- Never relabel `/`, `/home` or `/etc` as a whole.

If something fails with "permission denied" although file modes look right:

```bash
sudo ausearch -m avc -ts recent
ls -Z /etc/letsencrypt /var/www/certbot
```

Fix by labeling only the affected directory, for example `sudo chcon -R -t container_file_t /var/www/certbot`.

## 6. Get the code and configure

```bash
sudo mkdir -p /opt/paymentexchange /var/www/certbot /etc/letsencrypt
sudo chown deploy:deploy /opt/paymentexchange
su - deploy
git clone git@YOUR_GIT_HOST:YOUR_ORG/PaymentExchange.git /opt/paymentexchange   # needs a read-only deploy key
cd /opt/paymentexchange
cp .env.production.example .env.production
chmod 600 .env.production
```

Edit `.env.production` and replace every `CHANGE_ME`. Generate secrets on the server:

```bash
openssl rand -base64 32                  # DB_PASSWORD, REDIS_PASSWORD, RABBITMQ_PASS
echo "base64:$(openssl rand -base64 32)" # APP_KEY
```

`DB_PASSWORD`, `REDIS_PASSWORD` and `RABBITMQ_PASS` are used in a shell-like file. If a generated value contains `/`, `+` or `=` that is fine. Avoid `$`, quotes and spaces.

Important settings:

| Variable | First deploy (server IP) | After TLS |
|---|---|---|
| `NGINX_TEMPLATE` | `default-http` | `default-tls` |
| `APP_URL`, `FRONTEND_URL`, `NEXT_PUBLIC_APP_URL` | `http://SERVER_IP` | `https://your.domain` |
| `SANCTUM_STATEFUL_DOMAINS` | `SERVER_IP` | `your.domain` |
| `DOMAIN` | any | `your.domain` |

`NEXT_PUBLIC_APP_URL` is baked into the frontend build. After changing it, redeploy so the frontend image is rebuilt.

Keep `AGIO_PRIVATE_SEND_*` at the defaults in the example (feature off, mock mode) until `docs/fintech/PRIVATE_SEND.md` is satisfied.

## 7. First deploy

```bash
cd /opt/paymentexchange
chmod +x scripts/deploy-prod.sh
scripts/deploy-prod.sh main
```

The script: fast-forwards git to `origin/main`, builds images, starts Postgres/Redis/RabbitMQ, takes a `pg_dump` into `backups/` (when the database has tables), runs `php artisan migrate --force`, starts the stack, restarts nginx, signals Horizon to restart and waits for `/up`.

Check:

```bash
docker compose -f docker-compose.prod.yml --env-file .env.production ps
curl -i http://SERVER_IP/up
curl -i http://SERVER_IP/api/v1/health
docker compose -f docker-compose.prod.yml --env-file .env.production logs --tail 50 horizon scheduler
```

Seeders and the first admin user: check `database/seeders/DatabaseSeeder.php` and decide which seeders production needs. Do not use default-password admin seeding from `DEPLOYMENT.md`. Create the admin with a strong, unique password and run only what is required:

```bash
docker compose -f docker-compose.prod.yml --env-file .env.production exec app php artisan db:seed --class=NameOfSeeder --force
```

## 8. Domain and TLS (Let's Encrypt with certbot)

1. Create a DNS A record `your.domain` to the server IP and wait until it resolves.
2. The first deploy already serves `/.well-known/acme-challenge/` from `/var/www/certbot` over port 80.
3. Install certbot and request the certificate:

```bash
sudo dnf -y install epel-release
sudo dnf -y install certbot
sudo certbot certonly --webroot -w /var/www/certbot -d your.domain --agree-tos -m you@example.com
```

4. Edit `.env.production`: `NGINX_TEMPLATE=default-tls`, `DOMAIN=your.domain`, and switch the URLs to `https://your.domain`.
5. `scripts/deploy-prod.sh main` again (rebuilds the frontend with the HTTPS URL and restarts nginx).
6. Renewal: the `certbot` package installs a systemd timer on most builds. Check with `systemctl list-timers | grep certbot`. If missing, enable it:

```bash
sudo tee /etc/systemd/system/certbot-renew.service >/dev/null <<'EOF'
[Unit]
Description=Renew Let's Encrypt certificates
[Service]
Type=oneshot
ExecStart=/usr/bin/certbot renew --quiet --deploy-hook "/usr/bin/docker compose -f /opt/paymentexchange/docker-compose.prod.yml --env-file /opt/paymentexchange/.env.production exec -T web nginx -s reload"
EOF
sudo tee /etc/systemd/system/certbot-renew.timer >/dev/null <<'EOF'
[Unit]
Description=Twice daily certbot renew
[Timer]
OnCalendar=*-*-* 03,15:17:00
RandomizedDelaySec=1800
Persistent=true
[Install]
WantedBy=timers.target
EOF
sudo systemctl daemon-reload
sudo systemctl enable --now certbot-renew.timer
```

If the site is behind Cloudflare, use Cloudflare's origin certificate or Full (strict) mode instead and set `TRUST_COUNTRY_HEADER=true` only then.

## 9. Backups

Nightly Postgres dump, kept 14 days, through `scripts/backup-prod.sh`. The script writes to a temp file, checks it (`gzip -t`, minimum size), moves it to `backups/nightly-YYYY-MM-DD.sql.gz` only on success, and prunes old files only after that. A failed dump exits non-zero, leaves no partial file and keeps the older backups. Create `/etc/cron.d/paymentexchange-backup` as root:
```bash
sudo touch /var/log/paymentexchange-backup.log
sudo chown deploy /var/log/paymentexchange-backup.log
sudo tee /etc/cron.d/paymentexchange-backup >/dev/null <<'EOF'
15 2 * * * deploy /opt/paymentexchange/scripts/backup-prod.sh >> /var/log/paymentexchange-backup.log 2>&1
EOF
```
Run it once by hand (`/opt/paymentexchange/scripts/backup-prod.sh`) and check the log line. Failed runs print `backup FAILED: ...` to the log, so grep it or alert on it. `BACKUP_KEEP_DAYS=14` is the default retention. For logrotate, add a `/etc/logrotate.d/paymentexchange-backup` entry for the log file (weekly, rotate 4, compress, missingok).
Also:

- Copy `backups/` to storage outside the server (object storage, another host) with `rsync` or `rclone`. Backups on the same disk do not survive disk loss.
- Redis data is persisted with AOF in the `redis_data` volume. Queue jobs are in Redis.
- Store a copy of `.env.production` off the server (password manager). Losing `APP_KEY` makes encrypted data unreadable.
- Restore test (do it once on a scratch machine):

```bash
gunzip -c backups/nightly-YYYY-MM-DD.sql.gz | docker compose -f docker-compose.prod.yml --env-file .env.production exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
```

## 10. Log rotation

Container logs use the `json-file` driver with `max-size 10m` and `max-file 5` per service (set in `docker-compose.prod.yml`), so Docker rotates them. Laravel logs to stderr (`LOG_STACK=stderr`). Host logs are rotated by `logrotate` and `journald`. View logs with `docker compose ... logs -f --tail 100 app`.

## 11. Start on boot and restart policy

All services use `restart: unless-stopped` and Docker is enabled with systemd, so the stack comes back after a reboot. To make that explicit and ordered, add a systemd unit:

```bash
sudo tee /etc/systemd/system/paymentexchange.service >/dev/null <<'EOF'
[Unit]
Description=PaymentExchange stack
Requires=docker.service
After=docker.service network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
User=deploy
WorkingDirectory=/opt/paymentexchange
ExecStart=/usr/bin/docker compose -f docker-compose.prod.yml --env-file .env.production up -d
ExecStop=/usr/bin/docker compose -f docker-compose.prod.yml --env-file .env.production stop

[Install]
WantedBy=multi-user.target
EOF
sudo systemctl daemon-reload
sudo systemctl enable paymentexchange.service
```

The scheduler runs inside the `scheduler` container (`php artisan schedule:work`), so no host cron entry is needed for Laravel.

## 12. Operations and rollback

```bash
cd /opt/paymentexchange
C="docker compose -f docker-compose.prod.yml --env-file .env.production"
$C ps
$C logs -f --tail 100 app
$C exec app php artisan about
$C exec horizon php artisan horizon:status
$C restart web
```

Deploy a new version: `scripts/deploy-prod.sh main`.

Rollback: the deploy script prints the previous commit when it starts. Return to it without touching the branch:

```bash
git checkout <previous-sha>
$C build app web frontend
$C up -d --remove-orphans && $C restart web
$C exec horizon php artisan horizon:terminate
```

Database migrations are not reversed automatically. If the bad release ran a migration, restore the `backups/pre-deploy-*.sql.gz` taken before it (see the restore command in section 9), or write and run a corrective migration. Test that restore before you need it.

## 13. Pre-launch security checklist

- [ ] `APP_DEBUG=false` and `APP_ENV=production` in `.env.production`.
- [ ] `APP_KEY` set (the app container refuses to start when empty). Keep a copy off the server.
- [ ] `.env.production` mode 600, owned by `deploy`, never committed. `git status` shows it as untracked/ignored.
- [ ] All `CHANGE_ME` replaced. DB, Redis and RabbitMQ passwords are unique and random.
- [ ] Credentials found in git are rotated (see "Credentials in the repository" below).
- [ ] `PROVIDER_SANDBOX_ENABLED=false`. `GUEST_UNKNOWN_COUNTRY_POLICY=deny`. `TATUM_WEBHOOK_SECRET` set.
- [ ] Only ports 22, 80, 443 are open: `firewall-cmd --list-all`, and from outside `nmap SERVER_IP` shows nothing else.
- [ ] SELinux Enforcing: `getenforce`. No AVC denials: `ausearch -m avc -ts recent`.
- [ ] TLS works, HTTP redirects to HTTPS, `curl -I https://your.domain` shows `Strict-Transport-Security`.
- [ ] Trusted proxies: browser requests reach PHP-FPM directly from nginx, so the client IP is correct for `/api` calls. Server-side calls from Next.js arrive from the frontend container IP. If you put Cloudflare or another proxy in front, `bootstrap/app.php` needs `trustProxies` configured (a code change, not done here).
- [ ] Storage permissions: `docker compose ... exec app ls -ld storage storage/logs` shows `www-data`. The `app_storage` volume is mounted read-only in nginx.
- [ ] `/horizon` is only reachable by admins (`is_admin` gate). Optionally restrict it by IP in `.docker/nginx/prod/backend-routes.inc`.
- [ ] `/prometheus` is blocked at nginx (returns 404 publicly).
- [ ] Backups run and one restore has been tested.
- [ ] SSH: key login only, root login disabled, `fail2ban` or similar installed (`dnf install fail2ban`).
- [ ] Automatic security updates: `dnf install dnf-automatic` and enable `dnf-automatic-install.timer`.
- [ ] Health monitoring: set `HEALTHCHECKS_*` URLs and `SENTRY_LARAVEL_DSN` if used.

## Credentials in the repository

The repository history contains values that should be treated as leaked and rotated: a Tatum API key and a Grafana admin password in `.env.example`, a database password and server IP in `DEPLOYMENT.md`, and `.env.docker` is tracked. Rotate them at the provider, then remove them from the files. `DEPLOYMENT.md` and `ansible/` describe an older Ubuntu bare-metal install and are not used by this guide.

`.github/workflows/deploy.yml` deploys the dev `docker-compose.yml` on every push to `main`. Do not point it at this server as is. Disable it or change it to call `scripts/deploy-prod.sh`.
