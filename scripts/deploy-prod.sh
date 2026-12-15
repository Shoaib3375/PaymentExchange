#!/usr/bin/env bash
# Production deploy for the single-VPS Docker Compose stack.
# Usage: scripts/deploy-prod.sh [branch]      (default branch: main)
# Run from anywhere on the server; it switches to the repo root (any directory).
#
# Mode: DEPLOY_MODE=ip in .env.production (or in the environment) uses docker-compose.prod.ip.yml
#       (HTTP only, low memory, see DEPLOY_IP_ONLY.md). Otherwise domain/TLS mode.
# Options (environment):
#   NO_GIT=1      skip git fetch/checkout/merge (also automatic when there is no .git directory)
#   SKIP_BUILD=1  skip image builds (images were built elsewhere and loaded with docker load)
set -euo pipefail
BRANCH="${1:-main}"
# shellcheck source=scripts/_prod-env.sh
source "$(dirname "${BASH_SOURCE[0]}")/_prod-env.sh"
docker compose version >/dev/null

if [ "$DEPLOY_MODE" = "ip" ]; then
    ROLLBACK_DOC="DEPLOY_IP_ONLY.md (Rollback)"
else
    ROLLBACK_DOC="DEPLOY_ALMALINUX.md section 12"
fi

if [ -d .git ] && [ "${NO_GIT:-0}" != "1" ]; then
    PREV_SHA="$(git rev-parse HEAD)"
    echo "==> Current commit: $PREV_SHA (rollback steps: $ROLLBACK_DOC)"
    echo "==> Updating code ($BRANCH)"
    git fetch origin
    git checkout "$BRANCH"
    git merge --ff-only "origin/$BRANCH"
else
    PREV_SHA="none"
    echo "==> No git update (no .git directory or NO_GIT=1), using files as uploaded"
fi

if [ "${SKIP_BUILD:-0}" != "1" ]; then
    if [ "$DEPLOY_MODE" = "ip" ]; then
        avail_mb="$(awk '/^(MemAvailable|SwapFree):/ {s += $2} END {print int(s / 1024)}' /proc/meminfo)"
        if [ "$avail_mb" -lt 2500 ]; then
            echo "WARNING: only ${avail_mb} MB of free RAM + swap. The Next.js build may be OOM-killed." >&2
            echo "         Add swap or build elsewhere, see DEPLOY_IP_ONLY.md." >&2
        fi
    fi
    # Keep the current images as :prev so a rollback works without git.
    for svc in app web frontend; do
        docker tag "paymentexchange-$svc:${APP_IMAGE_TAG:-latest}" "paymentexchange-$svc:prev" 2>/dev/null || true
    done
    # One image at a time: building in parallel can exhaust memory on a small VPS.
    for svc in app web frontend; do
        echo "==> Building $svc"
        "${COMPOSE[@]}" build --pull "$svc"
    done
else
    echo "==> SKIP_BUILD=1, using existing images"
fi

echo "==> Starting data services"
"${COMPOSE[@]}" up -d db redis rabbitmq
for svc in db redis rabbitmq; do
    status=""
    for _ in $(seq 1 60); do
        status="$(docker inspect -f '{{.State.Health.Status}}' "$("${COMPOSE[@]}" ps -q "$svc")" 2>/dev/null || true)"
        [ "$status" = "healthy" ] && break
        sleep 3
    done
    [ "$status" = "healthy" ] || { echo "$svc is not healthy" >&2; exit 1; }
done
echo "==> Pre-migration database backup"
mkdir -p backups
# Single quotes are intentional: the variables must expand inside the db container.
# shellcheck disable=SC2016
TABLES="$("${COMPOSE[@]}" exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -tAc "select count(*) from information_schema.tables where table_schema = current_schema()"')"
if [ "${TABLES:-0}" -gt 0 ]; then
    BACKUP="backups/pre-deploy-$(date +%Y%m%d-%H%M%S).sql.gz"
    # shellcheck disable=SC2016
    "${COMPOSE[@]}" exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB"' | gzip > "$BACKUP"
    chmod 600 "$BACKUP"
    echo "Saved $BACKUP"
    # Keep the 7 newest.
    # shellcheck disable=SC2012
    ls -1t backups/pre-deploy-*.sql.gz | tail -n +8 | xargs -r rm -f
else
    echo "Database is empty, skipping backup."
fi
echo "==> Running migrations"
"${COMPOSE[@]}" run --rm --no-deps app php artisan migrate --force
echo "==> Starting stack"
"${COMPOSE[@]}" up -d --remove-orphans
# nginx resolves app/frontend at start, so restart it after they were recreated.
"${COMPOSE[@]}" restart web
echo "==> Restarting queue workers"
"${COMPOSE[@]}" exec -T horizon php artisan horizon:terminate || true
echo "==> Waiting for health check"
URL="web:8080/up (inside the web container)"
for _ in $(seq 1 30); do
    if "${COMPOSE[@]}" exec -T web wget -q -O /dev/null http://127.0.0.1:8080/up 2>/dev/null; then
        echo "OK: $URL"
        if [ "$DEPLOY_MODE" = "ip" ]; then
            if curl -fsS "http://127.0.0.1:${HTTP_PORT}/up" > /dev/null; then
                echo "OK: http://127.0.0.1:${HTTP_PORT}/up (published port)"
            else
                echo "Published port check failed: http://127.0.0.1:${HTTP_PORT}/up" >&2
                "${COMPOSE[@]}" ps >&2
                exit 1
            fi
        fi
        "${COMPOSE[@]}" ps
        [ "$DEPLOY_MODE" = "ip" ] && echo "Open: ${APP_URL}"
        echo "Deployed. Previous commit for rollback: $PREV_SHA"
        exit 0
    fi
    sleep 3
done
echo "Health check failed: $URL" >&2
"${COMPOSE[@]}" ps >&2
echo "Rollback to $PREV_SHA: see $ROLLBACK_DOC" >&2
exit 1
