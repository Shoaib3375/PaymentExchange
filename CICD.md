# CI/CD with GitHub Actions (GHCR images, deploy to the AlmaLinux VPS)

Repository: `Shoaib3375/PaymentExchange`, default branch `main`. Server app directory: `/opt/paymentexchange`.
Related: `DEPLOY_IP_ONLY.md` (IP-only stack), `DEPLOY_ALMALINUX.md` (domain stack).

## 1. Overview

```mermaid
flowchart LR
    A[push to main] --> B[CI workflow<br/>scripts, compose, docker builds]
    B -- success --> C[CD: build job<br/>build 3 images, push to ghcr.io<br/>tags: SHA and latest]
    C --> D{production environment<br/>approval, if configured}
    D --> E[CD: deploy job]
    E -- ssh, GitHub runner --> F[VPS]
    E -- local, self-hosted runner --> F
    F --> G[git archive files synced<br/>docker pull by SHA, retag to paymentexchange-*:latest<br/>old images kept as :prev]
    G --> H[SKIP_BUILD=1 scripts/deploy-prod.sh<br/>backup, migrate, up, health]
    H -- unhealthy --> I[scripts/rollback-prod.sh<br/>swap back to :prev]
```

Files: `.github/workflows/ci.yml`, `.github/workflows/cd.yml`, `scripts/cd-remote-deploy.sh` (server side), `scripts/rollback-prod.sh`.
Images are built on GitHub, so the 3.6 GB VPS never runs a build.

## 2. WARNING: disable the old `deploy.yml` first

`.github/workflows/deploy.yml` ("Deploy to Server (Docker)") is not a CI. It deploys the **dev** stack (`docker-compose.yml`) on every push to `main`: `git reset --hard`, `docker compose build --no-cache`, `docker compose up -d --remove-orphans`. The dev project name is also `paymentexchange`, so on `/opt/paymentexchange` it would remove the production containers. It also uses `StrictHostKeyChecking=no`.

Before merging this work into `main`: GitHub, Actions tab, "Deploy to Server (Docker)", "..." menu, **Disable workflow**. It was not changed or deleted here.

There was no real CI before. The new `ci.yml` only validates shell scripts, the compose files and that the three Docker images build. It does not run phpunit or jest (`phpunit.xml` needs PostgreSQL, and the suites were not verified). Add a test job later and the CD gate will pick it up, because CD waits for the whole `CI` workflow.

## 3. Secrets and variables

Settings, Secrets and variables, Actions. Secrets can be repository secrets or, better, secrets of the `production` environment.

| Secret | Example / source |
|---|---|
| `SSH_HOST` | `123.253.37.153` (public IP) or a Tailscale name. Not `10.10.10.186` (private) |
| `SSH_PORT` | `22`, or the forwarded port |
| `SSH_USER` | `deploy` |
| `SSH_PRIVATE_KEY` | full content of `pe_deploy` (private key, section 5). The old `deploy.yml` secret of the same name must be replaced |
| `SSH_KNOWN_HOSTS` | output of `ssh-keyscan -p PORT -t ed25519 HOST`, for example `[123.253.37.153]:22 ssh-ed25519 AAAA...` |

| Variable | Notes |
|---|---|
| `NEXT_PUBLIC_APP_URL` | **required**, for example `http://10.10.10.186:8088`. Baked into the frontend image. Must equal the URL users open and `APP_URL` in the server `.env.production` |
| `NEXT_PUBLIC_SENTRY_DSN` | optional |
| `NEXT_PUBLIC_APP_ENV` | optional, default `production` |
| `BACKEND_URL` | optional, default `http://web:8080` |
| `APP_DIR` | optional, default `/opt/paymentexchange` |
| `DEPLOY_TRANSPORT` | optional, `ssh` (default) or `local` |
| `DEPLOY_RUNNER` | optional JSON label list, default `["ubuntu-latest"]` |

With a self-hosted runner on the server (`DEPLOY_TRANSPORT=local`) the five `SSH_*` secrets are not needed.

`GITHUB_TOKEN` is provided by GitHub. Make sure Settings, Actions, General, Workflow permissions allow the workflow to request `packages: write` (the workflow sets it per job).

## 4. Connectivity: 10.10.10.186 vs 123.253.37.153

`10.10.10.186` is a private address. GitHub-hosted runners cannot reach it. `123.253.37.153` is the public address (CyberPanel panel is on port 8090). Whether SSH on the public address reaches this VPS depends on a NAT or port-forward you control. Options:

**(a) SSH to the public IP with a port-forward.** Forward a public port (not 22, for example 2222) to `10.10.10.186:22`. Set `SSH_HOST=123.253.37.153`, `SSH_PORT=2222`. Needs a forward you control, key-only login and fail2ban. Open the port in firewalld (section 5). Hosted runners have changing IPs, so the port cannot be restricted by source IP.

**(b) Self-hosted runner on the server (recommended).** The runner makes outbound connections only, so no inbound port and no SSH key stored in GitHub. Works behind NAT. Cost: about 150-300 MB RAM idle for `Runner.Listener`, plus a spike while a job runs, on a 3.6 GB box that already runs CyberPanel and the stack. Builds happen on GitHub, so no build load lands on the VPS. Add swap as in `DEPLOY_IP_ONLY.md`.

Install (as root, then as the runner user):

```bash
useradd -m -s /bin/bash ghrunner
usermod -aG docker ghrunner          # docker group is root-equivalent, see the security checklist
chown -R ghrunner:ghrunner /opt/paymentexchange
su - ghrunner
mkdir actions-runner && cd actions-runner
# Settings, Actions, Runners, New self-hosted runner (Linux, x64): copy the download and
# extract commands shown there (version and checksum change). Then:
./config.sh --url https://github.com/Shoaib3375/PaymentExchange --token <one-time-token> --labels paymentexchange --unattended
exit
cd /home/ghrunner/actions-runner
./svc.sh install ghrunner            # systemd service, runs as ghrunner, not root
./svc.sh start
systemctl status 'actions.runner.*'
```

If the service does not start because of SELinux: `restorecon -Rv /home/ghrunner/actions-runner`.
Then set variables `DEPLOY_TRANSPORT=local` and `DEPLOY_RUNNER=["self-hosted","linux","x64","paymentexchange"]`. The deploy job uses `runs-on: ${{ fromJSON(vars.DEPLOY_RUNNER || '["ubuntu-latest"]') }}`, so no file edit is needed. The build job always uses `ubuntu-latest`.

A self-hosted runner executes workflow code. Use it only with a private repository, and never attach it to `pull_request` workflows. Here only the deploy job uses it, and that job runs after CI on `main` or by manual dispatch.

**(c) Tailscale or Cloudflare Tunnel.** Tailscale: install it on the VPS, create an auth key and an ACL that only allows the CI tag to reach port 22, add the `tailscale/github-action` step before "Prepare transport" in `cd.yml`, and set `SSH_HOST` to the tailnet name. This needs a small edit to `cd.yml`. Cloudflare Tunnel: run `cloudflared` on the VPS, publish SSH through Cloudflare Access with a service token, and use `cloudflared access ssh` as ProxyCommand. Also needs workflow edits.

**Recommendation:** (b). If you must stay with hosted runners, use (a) or (c).

## 5. Server one-time setup (AlmaLinux)

Run as root on the VPS (skip the `deploy` user parts if you use the self-hosted runner, use `ghrunner` instead).

```bash
useradd -m -s /bin/bash deploy
usermod -aG docker deploy              # root-equivalent access to the host through docker
chown -R deploy:deploy /opt/paymentexchange
chmod 600 /opt/paymentexchange/.env.production
```

On your PC (PowerShell or Git Bash), create a key used only for CI:

```bash
ssh-keygen -t ed25519 -f pe_deploy -C github-actions-deploy -N ""
```

Install the public key on the server (`/home/deploy/.ssh/authorized_keys`). `restrict` blocks forwarding and tty. Add `from="IP"` only if CI has a fixed address (for example a Tailscale address). The deploy needs no tty.

```bash
install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
echo 'restrict ssh-ed25519 AAAA...pe_deploy.pub-content... github-actions-deploy' >> /home/deploy/.ssh/authorized_keys
chown deploy:deploy /home/deploy/.ssh/authorized_keys && chmod 600 /home/deploy/.ssh/authorized_keys
```

Known hosts value: `ssh-keyscan -p 22 -t ed25519 123.253.37.153`. Compare the fingerprint with the one you accepted (`SHA256:M/T2YcNbLQT3WHM35VFEynrg6elAwsIzv1Nl5CMTlwU` for the host key seen at 10.10.10.186) before saving it as `SSH_KNOWN_HOSTS`.

Firewall for the SSH port (option a): `firewall-cmd --permanent --add-port=2222/tcp && firewall-cmd --reload`. If published container ports stop working after a reload: `systemctl restart docker`.

**Root login.** CI must never use the root password and never log in as root. Move root to key-only: first confirm key login works in a second session, then in `/etc/ssh/sshd_config` set `PasswordAuthentication no` and `PermitRootLogin prohibit-password` (later `no`, once `deploy` and a sudo-capable admin user work), then `systemctl reload sshd`. Check `/etc/ssh/sshd_config.d/*.conf` for overrides.

`/opt/paymentexchange/.env.production` must exist before the first deploy (create it from `.env.production.ip.example`, see `DEPLOY_IP_ONLY.md`) and must not set `APP_IMAGE_TAG`.

## 6. How a deploy works

1. CD builds `app`, `web`, `frontend` from the CI-verified commit and pushes `ghcr.io/shoaib3375/paymentexchange-<svc>:<sha>` and `:latest`.
2. The deploy job (after approval, if configured) pipes `git archive` of an allowlist (compose files, nginx/php/rabbitmq config, scripts, example env files, docs) into `tar -x` in `/opt/paymentexchange`. It only adds or overwrites files and never deletes. `.env.production`, `backups/` and Docker volumes are not in the allowlist, so they are never touched.
3. `scripts/cd-remote-deploy.sh` logs in to ghcr.io with the short-lived `GITHUB_TOKEN` read from stdin (never in arguments), pulls the three images by SHA, tags the current `paymentexchange-<svc>:latest` as `:prev`, retags the new images as `paymentexchange-<svc>:latest`, and runs `SKIP_BUILD=1 NO_GIT=1 scripts/deploy-prod.sh` (pre-deploy DB dump, migrations, start, health check). It logs out at exit.
4. Health: `curl http://127.0.0.1:${HTTP_PORT}/up` in IP mode (the workflow runs it again as a separate step).
5. On any failure after the retag, the script prints the container log tail and runs `scripts/rollback-prod.sh`. The job still ends red.

Why `git archive` and not `git pull` on the server: no GitHub credentials on the server, no git needed there, the files match the built SHA, and no `reset --hard` can destroy server files. Trade-off: `/opt/paymentexchange` is not a full source tree, so a manual `scripts/deploy-prod.sh` without `SKIP_BUILD=1` needs the source uploaded first (`DEPLOY_IP_ONLY.md` section 8).

`:prev` holds only one previous version. Deploying the same SHA twice does not overwrite `:prev`.

## 7. Approval gate (production environment)

The deploy job uses `environment: production`. GitHub creates it on first run. To require approval: Settings, Environments, `production`, enable Required reviewers, add yourself, optionally limit deployment branches to `main`. The build job runs first, the deploy waits for approval. Without reviewers it deploys automatically.

## 8. Manual deploy

Actions, CD, Run workflow, optional `ref` (default `main`). Manual runs skip the CI gate. `workflow_run` triggers only work once `cd.yml` is on the default branch, so test with a manual run after merging.

## 9. Logs

- Run logs: Actions tab, the CD run.
- Server: `cd /opt/paymentexchange && docker compose -f docker-compose.prod.yml -f docker-compose.prod.ip.yml --env-file .env.production logs -f --tail=100 app web horizon frontend` (drop the ip file in domain mode), or `scripts/cd-remote-deploy.sh --logs`.

## 10. Manual rollback

```bash
cd /opt/paymentexchange && scripts/rollback-prod.sh
```

It swaps back to the `:prev` images (exit 2 if there are none) and restarts the stack. It goes back one version only. **Migrations are not reverted.** If a migration damaged data, restore from the newest `backups/pre-deploy-*.sql.gz` (see `DEPLOY_IP_ONLY.md`). Ship backward-compatible migrations.

## 11. Security checklist

- [ ] Old `deploy.yml` disabled, and its secrets removed (`SERVER_HOST`, `SERVER_USER`, `PRODUCTION_ENV`, `GH_TOKEN`, old `SSH_PRIVATE_KEY`).
- [ ] Dedicated CI key (`pe_deploy`), used nowhere else, rotated when people or machines change. Private key never printed.
- [ ] `SSH_KNOWN_HOSTS` set, strict host key checking on (never `StrictHostKeyChecking=no`).
- [ ] CI never uses the root password or root login. Root is SSH-key-only.
- [ ] `deploy`/`ghrunner` is in the docker group (root-equivalent). Keep the key restricted (`restrict`, `from=` when possible).
- [ ] GHCR packages are private and linked to the repository. If the first pull is denied, open the package settings and give the repository access.
- [ ] Branch protection on `main` requiring the `CI` jobs (`shell-scripts`, `compose-config`, `docker-build`).
- [ ] `production` environment with required reviewers.
- [ ] Self-hosted runner only on a private repo, running as a non-root user.
- [ ] `.env.production` mode 600, never committed.

## 12. Troubleshooting

| Symptom | Fix |
|---|---|
| `Host key verification failed` | `SSH_KNOWN_HOSTS` wrong or host/port changed. Regenerate with `ssh-keyscan` and verify the fingerprint |
| `Secret SSH_... is not set` | Create it (section 3). Environment secrets need the job to use the `production` environment (it does) |
| `denied` or `unauthorized` on pull | Package not linked to the repository or private without access. Grant the repo access in package settings |
| `.env.production is missing` | Create it on the server (section 5) |
| Published port closed after `firewall-cmd --reload` | `systemctl restart docker` |
| No space left | `docker image prune -af` (keeps running images), check `df -h` |
| `NEXT_PUBLIC_APP_URL is not set` | Create the repository variable (section 3) |

## 13. Open questions

- Is `Shoaib3375/PaymentExchange` and default branch `main` correct?
- Is the VPS reachable from the internet, and on which public SSH port? (Decides option a, b or c.)
- Do you want the manual approval gate?
- Should CI also run phpunit (needs a PostgreSQL service) and jest?
- Is `http://10.10.10.186:8088` the URL users will use? It is baked into the frontend image.
