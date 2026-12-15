#!/usr/bin/env bash
# Roll the production stack back to the previous images (the :prev tags).
# Usage: scripts/rollback-prod.sh
# Only swaps images. Database migrations are NOT reverted. Never touches .env.production or backups/.
# Exit codes: 0 rolled back and healthy, 1 rolled back but unhealthy, 2 nothing to roll back.
set -euo pipefail
# shellcheck source=scripts/_prod-env.sh
source "$(dirname "${BASH_SOURCE[0]}")/_prod-env.sh"
TAG="${APP_IMAGE_TAG:-latest}"
for svc in app web frontend; do
    if ! docker image inspect "paymentexchange-$svc:prev" >/dev/null 2>&1; then
        echo "no :prev images, nothing to roll back (missing paymentexchange-$svc:prev)" >&2
        exit 2
    fi
done
echo "==> Rolling back to the :prev images"
for svc in app web frontend; do
    docker tag "paymentexchange-$svc:$TAG" "paymentexchange-$svc:failed" 2>/dev/null || true
    docker tag "paymentexchange-$svc:prev" "paymentexchange-$svc:$TAG"
done
"${COMPOSE[@]}" up -d --no-build --remove-orphans
"${COMPOSE[@]}" restart web
"${COMPOSE[@]}" exec -T horizon php artisan horizon:terminate || true
echo "==> Waiting for health check"
healthy=0
for _ in $(seq 1 30); do
    if "${COMPOSE[@]}" exec -T web wget -q -O /dev/null http://127.0.0.1:8080/up 2>/dev/null; then
        if [ "$DEPLOY_MODE" = "ip" ]; then
            if curl -fsS "http://127.0.0.1:${HTTP_PORT}/up" >/dev/null 2>&1; then
                healthy=1
                break
            fi
        else
            healthy=1
            break
        fi
    fi
    sleep 3
done
# shellcheck disable=SC2012
LATEST_BACKUP="$(ls -1t backups/pre-deploy-*.sql.gz 2>/dev/null | head -n 1 || true)"
echo "NOTICE: database migrations were NOT reverted. Newest pre-deploy backup: ${LATEST_BACKUP:-none}"
if [ "$healthy" != "1" ]; then
    echo "Rolled back images but the stack is not healthy." >&2
    "${COMPOSE[@]}" ps >&2
    exit 1
fi
"${COMPOSE[@]}" ps
echo "Rolled back."
