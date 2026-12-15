# Deploy PaymentExchange by server IP only (no domain) on AlmaLinux 10 + CyberPanel

Target: AlmaLinux 10 VPS `10.10.10.186` (3.6 GB RAM, 21 GB disk) that already runs CyberPanel. The app is served over plain HTTP at `http://10.10.10.186:8088` from the new directory `/opt/paymentexchange`.

All commands run as `root` on the server unless a step says "on your Windows PC". A separate deploy user is not used here. For a domain with TLS use `DEPLOY_ALMALINUX.md` instead.

## 1. What this does and does not touch

- CyberPanel, OpenLiteSpeed (ports 80, 443, 8090, 7080), CyberPanel's MySQL and its sites are not modified. The stack never publishes 80, 443, 5432, 6379 or 5672.
- The only published port is `8088/tcp` (the `web` nginx container). Postgres, Redis and RabbitMQ are reachable only inside the Docker network.
- The stack does not mount `/etc/letsencrypt` or `/var/www/certbot` (that is what `docker-compose.prod.ip.yml` removes compared with the domain mode).
- Changes outside `/opt/paymentexchange`: Docker CE and its own firewall rules (iptables/nftables chains, a `docker` firewalld zone), one firewalld port, and optionally a 2 GB swapfile.
- Warning: Docker adds firewall chains. `firewall-cmd --reload` (and a CSF restart) removes them, which breaks the published port until `systemctl restart docker`. See section 5.

Files used: `docker-compose.prod.yml` + `docker-compose.prod.ip.yml`, `.env.production` (from `.env.production.ip.example`), `scripts/deploy-prod.sh`, `scripts/backup-prod.sh`. The deploy script reads `DEPLOY_MODE=ip` from `.env.production`, so it picks the override file by itself.

## 2. Pre-flight checks

```bash
cat /etc/os-release | head -3
free -m
swapon --show
df -h /
nproc
# 8088 must be free. If it is used, pick another port and use it everywhere below (HTTP_PORT, APP_URL, ...).
ss -tlnp | grep -E ':(80|443|8088|8090|7080|3306|5432|6379|5672)\b'
getenforce
systemctl is-active firewalld
docker --version 2>/dev/null || echo "docker not installed"
docker ps 2>/dev/null          # if Docker already exists (CyberPanel Docker manager), skip the install in section 4
csf -v 2>/dev/null || echo "csf not installed"
ip -4 route
ip -4 addr | grep inet
```

Expected: 80/443/8090 (and probably 7080, 3306) owned by `lsws`/`mysqld`, nothing on 8088. Docker uses `172.17.0.0/16` and new compose networks from `172.18.0.0/16` up. If `ip -4 addr` shows one of those ranges on your VPS network, tell me before continuing, because it breaks routing.

## 3. Swap (2 GB)

The Next.js build needs about 1.5 GB of heap, and the server has about 2.4 GB free next to CyberPanel. Skip this step if `swapon --show` already lists swap.

```bash
fallocate -l 2G /swapfile || dd if=/dev/zero of=/swapfile bs=1M count=2048 status=progress
chmod 600 /swapfile
mkswap /swapfile
swapon /swapfile
echo '/swapfile none swap sw 0 0' >> /etc/fstab
echo 'vm.swappiness=10' > /etc/sysctl.d/99-swappiness.conf
sysctl -p /etc/sysctl.d/99-swappiness.conf
[ "$(getenforce)" = "Enforcing" ] && restorecon -v /swapfile
swapon --show
```

## 4. Install Docker CE on AlmaLinux 10

Skip if `docker --version` and `docker compose version` already work (Compose must be 2.24 or newer for the override file). Commands follow the official page [Install Docker Engine on AlmaLinux](https://docs.docker.com/engine/install/almalinux/) (repo URL taken from Docker's RHEL-family instructions; both `linux/centos` and `linux/rhel` repo files exist and have an `el10` repository).

```bash
dnf -y install dnf-plugins-core
dnf config-manager --add-repo https://download.docker.com/linux/rhel/docker-ce.repo
dnf -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

- When dnf asks to accept the GPG key, the fingerprint must be `060A 61C5 1B55 8A7F 742B 77AA C52F EB6B 621E 9F35`.
- If your dnf is version 5 (`dnf --version`) and `--add-repo` is rejected, use `dnf config-manager addrepo --from-repofile=https://download.docker.com/linux/rhel/docker-ce.repo`.
- If dnf reports a conflict with `podman`, `buildah` or `runc`, stop and read the message. Check what depends on them first (`dnf repoquery --installed --whatrequires podman`) and remove only what nothing needs. Do not remove packages CyberPanel uses.

```bash
systemctl enable --now docker
docker version
docker compose version
docker run --rm hello-world
```

## 5. Firewall: open only the one port

Open the port in the runtime and the permanent configuration. Do not run `firewall-cmd --reload`.

```bash
firewall-cmd --permanent --add-port=8088/tcp
firewall-cmd --add-port=8088/tcp
firewall-cmd --list-ports
```

Things to know:

- **Reload breaks Docker.** On AlmaLinux 10 firewalld uses nftables. Docker's chains live beside it. A `firewall-cmd --reload` or `systemctl restart firewalld` deletes Docker's rules, and published ports stop working until `systemctl restart docker` (this restarts the app containers only, not CyberPanel). CyberPanel's firewall page applies changes through firewalld, so adding rules there can trigger a reload. Prefer the two commands above, and after any reload run `systemctl restart docker`. Docker documents this firewalld behaviour in [Docker and firewalld](https://docs.docker.com/engine/network/packet-filtering-firewalls/#docker-and-firewalld).
- **Published container ports bypass the normal host filtering.** Docker publishes through its own NAT/FORWARD rules, so port 8088 can be reachable even without the firewalld rule, and firewalld rules for services do not filter it the way they filter host services. To limit it to your own address, add a `DOCKER-USER` rule or a rich rule, for example (optional, replace `ADMIN_IP`; `DOCKER-USER` applies after DNAT, so match the original destination port with conntrack):
  ```bash
  iptables -I DOCKER-USER -p tcp -m conntrack --ctorigdstport 8088 ! -s ADMIN_IP -j DROP
  ```
  This rule is not persistent. Verify it from another address before relying on it.
- **VPS provider firewall.** The provider's external firewall or security group (if any) must also allow inbound `TCP 8088`. If `curl` works on the server but not from your PC, this is the usual reason.
- **CSF.** If `csf -v` printed a version, CyberPanel installed ConfigServer Firewall. CSF flushes iptables on restart and can break Docker networking. Add `8088` to `TCP_IN` in `/etc/csf/csf.conf`, run `csf -r`, then `systemctl restart docker`. Newer CSF versions have a Docker option (`grep -n '^DOCKER' /etc/csf/csf.conf`). Check the CSF documentation for your version before changing it. I did not verify the exact setting for your CSF version.

## 6. SELinux

```bash
getenforce
```

- `Disabled` or `Permissive`: nothing to do (the `:Z` mount suffixes are ignored when SELinux is off).
- `Enforcing`: leave it enforcing. The stack labels only its own files under `/opt/paymentexchange/.docker` (`:ro,Z`). Named volumes need no label, and IP mode mounts nothing from `/etc` or `/var/www`.
- If something is denied: `ausearch -m avc -ts recent` (needs `audit`) shows what. Do not run `setenforce 0` and do not relabel system directories.

## 7. Create the directory

```bash
mkdir -p /opt/paymentexchange
cd /opt/paymentexchange
```

## 8. Get the code onto the server

### Option A: git clone

```bash
cd /opt/paymentexchange
git clone <REPO_URL> .
git checkout main
```

Replace `<REPO_URL>` with your repository URL. A private repository needs a deploy key or token (`git clone https://<TOKEN>@host/user/repo.git` leaves the token in `.git/config`, so prefer an SSH deploy key). If git is missing: `dnf -y install git`.

### Option B: from your Windows PC (no git on the server)

On your Windows PC (PowerShell). Committed files only, so no `node_modules`, `vendor`, `.env` or other ignored files. Commit your work first, uncommitted changes are not included:

```powershell
git -C e:/laravel/payments/PaymentExchange archive --format=tar.gz --output $env:TEMP\pe.tar.gz HEAD
scp $env:TEMP\pe.tar.gz root@10.10.10.186:/tmp/
```

Variant that includes uncommitted work (Windows 10+ ships `tar`):

```powershell
cd e:\laravel\payments\PaymentExchange
tar --exclude=node_modules --exclude=vendor --exclude=.git --exclude=.next --exclude=.agents --exclude=backups --exclude=storage/logs --exclude=.env --exclude=.env.local --exclude=.env.production --exclude=.env.docker.local --exclude=.env.backup -czf $env:TEMP\pe.tar.gz .
scp $env:TEMP\pe.tar.gz root@10.10.10.186:/tmp/
```

On the server:

```bash
tar -xzf /tmp/pe.tar.gz -C /opt/paymentexchange
cd /opt/paymentexchange
# Needed for the second (working tree) variant: Windows line endings break shell scripts.
find scripts .docker .env.production*.example -type f -exec sed -i 's/\r$//' {} +
chmod +x scripts/*.sh
rm /tmp/pe.tar.gz
```

An `rsync` from WSL or Git Bash works as well, with the same excludes: `rsync -az --exclude node_modules --exclude vendor --exclude .git --exclude '.env' ./ root@10.10.10.186:/opt/paymentexchange/`.

Without a `.git` directory, `scripts/deploy-prod.sh` skips the git update automatically and uses the files as uploaded.

## 9. Create `.env.production`

```bash
cd /opt/paymentexchange
cp .env.production.ip.example .env.production
chmod 600 .env.production
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env.production
sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 24)|" .env.production
sed -i "s|^REDIS_PASSWORD=.*|REDIS_PASSWORD=$(openssl rand -hex 24)|" .env.production
sed -i "s|^RABBITMQ_PASS=.*|RABBITMQ_PASS=$(openssl rand -hex 24)|" .env.production
grep -n CHANGE_ME .env.production
```

- Hex passwords have no `+ / =` characters, which can break URLs and the `.env` parser. The APP_KEY must be `base64:` plus 32 random bytes in base64.
- `grep CHANGE_ME` should show only `MAIL_HOST`. Set it with a real SMTP host and fill `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, or set `MAIL_MAILER=log` for a pure test (mail is then dropped). Edit with `nano .env.production`.
- Tatum, provider keys and webhook secrets are empty by default. Add them later in `.env.production`, then run `dc up -d` (see section 12 for `dc`).
- If your IP or port differs from `10.10.10.186:8088`, change `HTTP_PORT`, `APP_URL`, `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS` (host and port, no scheme) and `NEXT_PUBLIC_APP_URL` together. The frontend image bakes in `NEXT_PUBLIC_APP_URL`, so changing it needs a rebuild.
- `SESSION_SECURE_COOKIE=false` is required over plain HTTP. The login cookie (`auth_token`) follows this setting. With the Secure flag the browser would drop it and login would silently fail. Set it to `true` only after you serve the site over HTTPS.
- The app has no trusted-proxy setting to change: nginx in this stack is the only edge. If you later put another proxy in front, configure Laravel's `trustProxies`.
- Do not paste secrets into chat or tickets. Keep `.env.production` at mode 600. Copy `APP_KEY` and `DB_PASSWORD` to a password manager: losing `APP_KEY` makes encrypted data unreadable.

## 10. Deploy

The first run builds three images one at a time and takes about 10 to 25 minutes on this VPS. Run it inside `tmux` or with `nohup` so an SSH drop does not kill it:

```bash
cd /opt/paymentexchange
chmod +x scripts/*.sh
nohup scripts/deploy-prod.sh > deploy.log 2>&1 &
tail -f deploy.log          # Ctrl+C stops tail only
```

What the script does: reads `DEPLOY_MODE=ip` (adds the override file), warns if free RAM plus swap is under 2500 MB, tags existing images as `:prev`, builds `app`, `web`, `frontend` sequentially, starts Postgres/Redis/RabbitMQ and waits until healthy, takes a pre-migration dump if the database has tables, runs migrations, starts the stack, restarts `web` and Horizon, and checks `/up` inside the container and on `http://127.0.0.1:8088/up`.

Seeders and the first admin user: see `DEPLOY_ALMALINUX.md` section 7 (check `database/seeders/DatabaseSeeder.php` first and create the admin with a strong unique password). Use the `dc` helper from section 12, for example `dc exec app php artisan db:seed --class=NameOfSeeder --force`.

## 11. If building on the server is too heavy

Use a stronger machine for the builds. The server then needs only to load images.

**B. Build on your PC and copy the images** (Docker Desktop on Windows). Put the real URL in a build env file, for example a copy of `.env.production` with the real `NEXT_PUBLIC_APP_URL`:

```powershell
cd e:\laravel\payments\PaymentExchange
$env:DOCKER_DEFAULT_PLATFORM = "linux/amd64"
docker compose -f docker-compose.prod.yml -f docker-compose.prod.ip.yml --env-file .env.production build
docker save paymentexchange-app:latest paymentexchange-web:latest paymentexchange-frontend:latest -o $env:TEMP\pe-images.tar
scp $env:TEMP\pe-images.tar root@10.10.10.186:/tmp/
```

On the server (after sections 7 to 9), skip the build:

```bash
docker load -i /tmp/pe-images.tar && rm /tmp/pe-images.tar
cd /opt/paymentexchange
SKIP_BUILD=1 scripts/deploy-prod.sh
```

The images must be `linux/amd64`. The `docker compose build` needs a `.env.production` on the PC so Compose can resolve the required variables. Use placeholder secrets there (not the server's real ones). Only `NEXT_PUBLIC_*` values and `BACKEND_URL` are passed into the images as build arguments, and the server's own `.env.production` supplies the real values at run time.

**C. Registry.** Push the three images to a private registry (GHCR, Docker Hub private repo), `docker pull` them on the server, and run `SKIP_BUILD=1 scripts/deploy-prod.sh`. Retag them to the names `paymentexchange-app`, `paymentexchange-web` and `paymentexchange-frontend` (tag `latest`, or set `APP_IMAGE_TAG`).

## 12. Verify

Define a helper once per SSH session (it works on any Compose version):

```bash
cd /opt/paymentexchange
dc() { docker compose -f docker-compose.prod.yml -f docker-compose.prod.ip.yml --env-file .env.production "$@"; }
```

```bash
dc ps                                           # all running, db/redis/rabbitmq/app/web healthy
curl -i http://127.0.0.1:8088/up               # 200
curl -i http://127.0.0.1:8088/                 # 200 from Next.js
curl -s http://127.0.0.1:8088/api/v1/currencies | head -c 300
curl -i http://10.10.10.186:8088/up            # same, through the public address
dc exec horizon php artisan horizon:status     # "Horizon is running."
dc exec app php artisan about --only=environment
dc port web 80                                 # 0.0.0.0:8088
ss -tlnp | grep -E ':(8088|5432|6379|5672)\b'  # only 8088 (docker-proxy)
free -m
docker stats --no-stream
```

From your Windows PC: `curl.exe -i http://10.10.10.186:8088/up`, then open `http://10.10.10.186:8088` in a browser and log in (the cookie is non-Secure in this mode).

CyberPanel sanity check (should be unchanged):

```bash
systemctl is-active lsws
curl -kI https://127.0.0.1:8090 | head -1
ss -tlnp | grep -E ':(80|443|8090)\b'
```

Memory: the container limits add up to about 2.9 GB, more than the 2.4 GB that CyberPanel leaves free, on purpose. A local smoke test of this stack with an empty database measured about 0.95 GB in total (Horizon 460 MB, scheduler 180 MB, RabbitMQ 140 MB, Postgres 60 MB, app 50 MB, frontend 40 MB, Redis 9 MB, nginx 5 MB). Real load will be higher, so check `docker stats` on the server. Watch `free -m` and `docker stats` for a day, and check `docker inspect -f '{{.Name}} {{.State.OOMKilled}}' $(docker ps -q)` for OOM kills. Limits and settings are in `docker-compose.prod.ip.yml`, `.docker/php/www-ip.conf` (6 php-fpm children) and `.docker/rabbitmq/low-memory.conf`. Horizon worker counts come from `HORIZON_*_PROCESSES` in `.env.production`.

## 13. Logs

```bash
dc logs -f --tail 100 web app horizon scheduler frontend
dc logs --tail 200 db redis rabbitmq
```

Laravel logs to stderr, so `dc logs` shows them. Each container keeps 5 files of 10 MB (json-file rotation).

## 14. Backups

```bash
touch /var/log/paymentexchange-backup.log
printf '%s\n' '15 2 * * * root /opt/paymentexchange/scripts/backup-prod.sh >> /var/log/paymentexchange-backup.log 2>&1' > /etc/cron.d/paymentexchange-backup
/opt/paymentexchange/scripts/backup-prod.sh    # run once now
ls -l /opt/paymentexchange/backups
```

`scripts/backup-prod.sh` dumps to a temp file, validates it, moves it to `backups/nightly-YYYY-MM-DD.sql.gz` only on success, then deletes backups older than 14 days (`BACKUP_KEEP_DAYS`). On failure it exits non-zero, prints `backup FAILED: ...` to the log, and keeps the older files. Cron needs the user column (`root`) and a trailing newline, which `printf` provides.

Restore (into the running `db` container; for a real restore stop the app first with `dc stop app horizon scheduler`):

```bash
gunzip -c backups/nightly-YYYY-MM-DD.sql.gz | dc exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
```

Copy `backups/` off the server regularly. Backups on the same disk do not survive disk loss.

## 15. Start on boot

Docker is enabled in systemd and every service has `restart: unless-stopped`, so the stack comes back after a reboot. CyberPanel restarts on its own. Test with a reboot when convenient: `reboot`, then run the checks in section 12. After a reboot, if port 8088 does not answer but `dc ps` is healthy, run `systemctl restart docker` (firewalld started after Docker and removed its rules).

## 16. Update

```bash
cd /opt/paymentexchange
scripts/deploy-prod.sh main                     # git checkout: fetch, fast-forward, build, migrate, restart
```

Without git: upload a new archive (section 8, Option B), extract it over `/opt/paymentexchange` (keeps `.env.production` and `backups/`), then run `scripts/deploy-prod.sh`. Changing the IP or port needs a frontend rebuild, which the deploy script does.

## 17. Rollback

- Git checkout: `git checkout <PREV_SHA>` (printed by the deploy script) and run `NO_GIT=1 scripts/deploy-prod.sh`.
- Without git, or for a quick revert: each deploy tags the previous images as `:prev` before building. Re-tag them and restart:
  ```bash
  for s in app web frontend; do docker tag paymentexchange-$s:prev paymentexchange-$s:latest; done
  dc up -d --no-build --force-recreate
  dc restart web
  ```
  A second deploy overwrites `:prev`.
- Database: migrations are not reverted automatically. Restore the dump `backups/pre-deploy-*.sql.gz` taken before the deploy (restore command in section 14).

## 18. Complete removal (CyberPanel stays untouched)

Take a last backup first, because `down -v` deletes the database, Redis, RabbitMQ and uploaded-file volumes.

```bash
cd /opt/paymentexchange
scripts/backup-prod.sh && cp -a backups /root/paymentexchange-backups
dc() { docker compose -f docker-compose.prod.yml -f docker-compose.prod.ip.yml --env-file .env.production "$@"; }
dc down -v --remove-orphans
docker images | grep paymentexchange
docker image rm paymentexchange-app paymentexchange-web paymentexchange-frontend
docker image rm paymentexchange-app:prev paymentexchange-web:prev paymentexchange-frontend:prev
docker builder prune -f            # build cache only
cd / && rm -rf /opt/paymentexchange
rm -f /etc/cron.d/paymentexchange-backup /var/log/paymentexchange-backup.log
firewall-cmd --permanent --remove-port=8088/tcp
firewall-cmd --remove-port=8088/tcp
ss -tlnp | grep -E ':(80|443|8090)\b'     # still owned by lsws
```

Optional, only if nothing else on the server uses Docker (check `docker ps -a` first, CyberPanel's Docker manager would use it): `systemctl disable --now docker && dnf -y remove docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin`. Swap file: `swapoff /swapfile && rm /swapfile` and delete its line in `/etc/fstab`.

## 19. Troubleshooting

| Symptom | Check |
|---|---|
| `deploy-prod.sh` says port is allocated | Something uses 8088: `ss -tlnp \| grep 8088`. Change `HTTP_PORT` and the URLs in `.env.production`, rebuild the frontend. |
| Connection refused from your PC, works on the server | Provider firewall, missing firewalld rule (section 5), or Docker rules wiped by a reload: `systemctl restart docker`. |
| 502 after a rebuild | nginx caches upstream addresses: `dc restart web`. |
| Login loops back to the login page | `SESSION_SECURE_COOKIE` is not `false`, or the app image was built before the cookie change. Rebuild `app`. |
| Redirects go to `http://10.10.10.186/` (no port) | An old `web` image or nginx config is running. `dc up -d --force-recreate web`. |
| Build killed ("Killed", exit 137) | `dmesg \| grep -i 'out of memory'`. Add swap (section 3), lower `NODE_BUILD_MEMORY_MB`, or build elsewhere (section 11). |
| Postgres, Redis or RabbitMQ restarting | `docker inspect -f '{{.Name}} {{.State.OOMKilled}}' $(docker ps -aq)`. Raise that service's `mem_limit` in `docker-compose.prod.ip.yml` if the server has room. |
| `!override` or unknown YAML tag error | Docker Compose older than 2.24. Update `docker-compose-plugin`. |
| Guests (not logged in) cannot create orders | `GUEST_UNKNOWN_COUNTRY_POLICY=deny` and no Cloudflare country header. Log in, or set `allow` for a test box. |

## 20. Security notes

- HTTP only: passwords and the auth cookie travel unencrypted. Use this on a trusted network or for testing, and move to a domain with TLS (`DEPLOY_ALMALINUX.md`) for real users.
- The Horizon dashboard at `/horizon` is routed to the app and gated: outside the `local` environment only a logged-in user with `is_admin` can open it (`app/Providers/HorizonServiceProvider.php`).
- No database, Redis or RabbitMQ port is published.
- The root password was typed in a chat. Change it (`passwd`), and move to SSH keys (`ssh-copy-id`, then set `PermitRootLogin prohibit-password`).
- `frontend/app/robots.ts` hardcodes `https://agio.example.com/sitemap.xml`. It does not affect function in IP mode.
