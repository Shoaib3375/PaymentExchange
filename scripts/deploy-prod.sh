#!/usr/bin/env bash
# Production deploy for the single-VPS Docker Compose stack.
# Usage: scripts/deploy-prod.sh [branch]      (default branch: main)
# Run from anywhere on the server; it switches to the repo root.
set -euo pipefail

BRANCH="${1:-main}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

COMPOSE=(docker compose -f docker-compose.prod.yml --env-file .env.production)

[ -f .env.production ] || { echo "Missing .env.production (copy .env.production.example)." >&2; exit 1; }
docker compose version >/dev/null

PREV_SHA="$(git rev-parse HEAD)"
echo "==> Current commit: $PREV_SHA (rollback steps: DEPLOY_ALMALINUX.md section 12)"

echo "==> Updating code ($BRANCH)"
git fetch origin
git checkout "$BRANCH"
git merge --ff-only "origin/$BRANCH"

echo "==> Building images"
"${COMPOSE[@]}" build --pull app web frontend

echo "==> Starting data services"
"${COMPOSE[@]}" up -d db redis rabbitmq
for svc in db redis rabbitmq; do
    for _ in $(seq 1 60); do
        status="$(docker inspect -f '{{.State.Health.Status}}' "$("${COMPOSE[@]}" ps -q "$svc")" 2>/dev/null || true)"
        [ "$status" = "healthy" ] && break
        sleep 3
    done
    [ "$status" = "healthy" ] || { echo "$svc is not healthy" >&2; exit 1; }
done

echo "==> Pre-migration database backup"
mkdir -p backups
TABLES="$("${COMPOSE[@]}" exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -tAc "select count(*) from information_schema.tables where table_schema = current_schema()"')"
if [ "${TABLES:-0}" -gt 0 ]; then
    BACKUP="backups/pre-deploy-$(date +%Y%m%d-%H%M%S).sql.gz"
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
        "${COMPOSE[@]}" ps
        echo "Deployed. Previous commit for rollback: $PREV_SHA"
        exit 0
    fi
    sleep 3
done

echo "Health check failed: $URL" >&2
"${COMPOSE[@]}" ps >&2
echo "Rollback to $PREV_SHA: see DEPLOY_ALMALINUX.md section 12" >&2
exit 1
