# GitHub Actions CD to GHCR with SSH or self-hosted deploy and image rollback

The commit adds `ci.yml` (script lint, compose config check, three Docker builds), `cd.yml` (build and push three images to GHCR, then deploy to the VPS), two server scripts (`cd-remote-deploy.sh`, `rollback-prod.sh`) and `CICD.md`. Images are built on GitHub and pulled by commit SHA on the VPS. The server retags them to the names the compose files expect and runs the existing `deploy-prod.sh` with `SKIP_BUILD=1`. A failed deploy or health check swaps back to the `:prev` images.

Watch for: the old `deploy.yml` is still active and will run on the same push to `main` (confirmed, documented in CICD.md section 2 but not enforced); the server-side scripts were only linted, never executed (confirmed, stated in the evidence); actions are pinned to major tags, not commit SHAs (confirmed).

**Verdict**: APPROVED

## High-level view

CD runs only after the `CI` workflow succeeds for a push to `main`, or by manual dispatch with a ref input. Concurrency is serialized with no cancellation. The workflow default is `contents: read`. Only the build job gets `packages: write`, and the deploy job gets `packages: read` and `environment: production`, so a required-reviewer rule gates the deploy but not the image push.

The deploy transport is either SSH from a hosted runner or a local shell on a self-hosted runner, chosen by repository variables. SSH uses a dedicated key, a pinned `known_hosts` secret and `StrictHostKeyChecking=yes`. The GHCR token reaches the server through stdin to `docker login --password-stdin`.

File sync uses `git archive` of an explicit allowlist piped into `tar -x`. It only adds or overwrites files, and `.env.production` and `backups/` are not in the list. Rollback is a retag of `:prev` to `:latest` plus a compose restart. Migrations are not reverted, and CICD.md says so and points to the pre-deploy dump.

## Issues (non-blocking)

<details>
<summary>Issues (5)</summary>

1. **Old `deploy.yml` still live (confirmed)**: it runs the dev stack with `reset --hard` and `up --remove-orphans` on every push to `main`, using the same project name. Disable it in GitHub before merging, as CICD.md section 2 says. The task required leaving it untouched.
2. **Actions pinned to major tags (confirmed)**: `actions/checkout@v4`, `docker/*@v3/v5/v6` can move. Consider pinning to commit SHAs for the job that holds `packages: write`.
3. **Server scripts not executed (confirmed)**: `cd-remote-deploy.sh` and `rollback-prod.sh` are covered by shellcheck and `bash -n` only. Run the first deploy with a manual dispatch and watch it.
4. **Manual dispatch can deploy any ref (confirmed)**: `inputs.ref` skips the CI gate. Restrict deployment branches on the `production` environment, as CICD.md section 7 suggests.
5. **Rollback leaves `:failed` tags and keeps one version only (likely)**: `rollback-prod.sh` tags the bad image `:failed`, and nothing prunes it. Minor disk use, and `docker image prune` does not remove tagged images.

</details>

<details>
<summary>Details</summary>

### Gate, triggers and permissions

`build` runs when the event is a dispatch, or when the `workflow_run` conclusion is success, the originating event is `push`, and the head branch is `main`. Checkout uses `workflow_run.head_sha || inputs.ref`, so the deployed commit is the one CI tested. `inputs.ref` only reaches `with:`, never a `run:` script, so there is no injection path. The concurrency group `cd-production` has `cancel-in-progress: false`.

Every `secrets.*` is under `env:` or `with:`. The deploy job validates `APP_DIR`, `SSH_PORT` and `SSH_USER` against strict patterns before building the ssh wrapper with `printf %q`. The key and known_hosts files are written with umask 077 and removed in an `always()` step.

### Image names, tags and build args

CD pushes `ghcr.io/<owner>/paymentexchange-{app,web,frontend}:<sha>` and `:latest`. On the server the script retags to `paymentexchange-<svc>:latest`, which matches `image: paymentexchange-<svc>:${APP_IMAGE_TAG:-latest}` in `docker-compose.prod.yml`. The script refuses to run if `.env.production` sets `APP_IMAGE_TAG`, which would otherwise make compose look for a different tag. Frontend build args (`BACKEND_URL`, `NEXT_PUBLIC_APP_URL`, `NEXT_PUBLIC_SENTRY_DSN`, `NEXT_PUBLIC_APP_ENV`, `NEXT_PUBLIC_APP_VERSION`) match the `ARG` list in `frontend/Dockerfile.prod` and the compose `build.args`. `NEXT_PUBLIC_APP_URL` is required and the build fails early if the variable is missing. Targets `app` and `web` match the compose `target:` values. `NODE_BUILD_MEMORY_MB` is left at the Dockerfile default of 2048, which is fine on a GitHub runner.

### Rollback and health check against deploy-prod.sh

`cd-remote-deploy.sh` records `:prev` only when the old image ID differs from the new one, so redeploying the same SHA does not overwrite `:prev`. After the retag it sets `SWITCHED=1`. Any later failure, including a failed `deploy-prod.sh` health check, runs `rollback-prod.sh` from the EXIT trap, then logs out of ghcr.io. `rollback-prod.sh` exits 2 when `:prev` is missing, which is the case on the first deploy, and the job stays red with nothing to restore. The workflow's own rollback step runs only when the separate verify step fails (`steps.verify.conclusion == 'failure'`), so the script and workflow do not roll back twice. `verify` uses the published port in IP mode, which is the same check `deploy-prod.sh` performs. `deploy-prod.sh` was not modified.

A failure during `migrate` rolls images back but leaves any applied migrations in place. This is documented in CICD.md section 10 along with the restore path from `backups/pre-deploy-*.sql.gz`.

### Preservation of .env.production and backups

The sync allowlist is compose files, `.docker` config, scripts, example env files and docs. `git archive` fails on a missing path, and all allowlisted paths are tracked at HEAD. Nothing in the pipeline deletes server files except the image cleanup, which only removes `ghcr.io/<owner>/paymentexchange-*:<40-hex>` tags that are not the current SHA or behind `:prev`. `rollback-prod.sh` only reads `backups/`.

### Existing workflows and committed secrets

`git diff HEAD~1` shows `deploy.yml`, `deploy-prod.sh` and `backup-prod.sh` unchanged. A search of the commit for private-key headers, `ghp_` tokens, AWS keys and literal passwords found only `secrets.GITHUB_TOKEN`. `.env.production` is not tracked. The public IP and host key fingerprint in CICD.md are not secrets.

### CICD.md coverage

It covers the private `10.10.10.186` vs public IP issue and the three connectivity options (port forward, self-hosted runner, Tailscale or Cloudflare). It has runner install steps (non-root user, systemd service, SELinux note), the secrets and variables list, a security checklist that includes disabling `deploy.yml`, root key-only SSH, `restrict` in `authorized_keys`, and a note that the docker group is root-equivalent. The hosted-runner option cannot restrict the SSH port by source IP, and the doc says so.

### Test coverage

The evidence shows actionlint, shellcheck, `bash -n` and compose config for both modes passing. Not tested: the retag and rollback logic, the SSH wrapper, the GHCR pull with `GITHUB_TOKEN`, and the `workflow_run` trigger (it only fires once `cd.yml` is on the default branch). No phpunit or jest runs in CI, which CICD.md states.

</details>

<details>
<summary>File map</summary>

- `.github/workflows/cd.yml`: build and push three images, deploy job with SSH or local transport, health check and rollback steps
- `.github/workflows/ci.yml`: new CI (shellcheck, compose config, Docker builds)
- `scripts/cd-remote-deploy.sh`: server-side pull, retag, deploy, verify, cleanup
- `scripts/rollback-prod.sh`: swap to `:prev` images
- `CICD.md`: setup and operations guide
- `.agents/tasks/cd-plan.md`, `cd-verification.md`: task records

Full diff: `git -C e:/laravel/payments/PaymentExchange show c0449c1`

</details>
