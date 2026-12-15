# CD verification

Run from `e:/laravel/payments/PaymentExchange` (Windows, Docker Desktop).

| Check | Command | Result |
|---|---|---|
| Workflow lint (ci.yml, cd.yml, deploy.yml; actionlint bundles shellcheck for `run:` blocks) | `docker run --rm -v <repo>:/repo -w /repo rhysd/actionlint:latest` | exit 0, no findings |
| Shellcheck | `docker run --rm -v <repo>:/mnt -w /mnt koalaman/shellcheck-alpine shellcheck -x scripts/_prod-env.sh scripts/deploy-prod.sh scripts/backup-prod.sh scripts/rollback-prod.sh scripts/cd-remote-deploy.sh` | exit 0 |
| Syntax | `bash -n scripts/*.sh` in `bash:5` container | no failures |
| Compose domain | copy `.env.production.example` to `.env.production`, `docker compose -f docker-compose.prod.yml --env-file .env.production config -q` | exit 0 (without `.env.production` it fails on `env_file`, so ci.yml copies the example first) |
| Compose ip | same with `.env.production.ip.example` and `-f docker-compose.prod.ip.yml` | exit 0 |
| Manual review | no `StrictHostKeyChecking=no`; every `secrets.*` in cd.yml is under `env:` or `with:`, none in `run:`; only the build job has `packages: write` | pass |
| deploy.yml untouched | `git status` | not listed as changed |

Not run: the server-side scripts were not executed (no docker stack or `.env.production` locally, no SSH to any server by task rule); the retag/rollback logic is reviewed only. The temporary `.env.production` was removed after the compose checks.
