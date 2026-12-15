#!/usr/bin/env bash
# Server-side half of the GitHub Actions CD. Run by the deploy user from the app directory.
# Usage:
#   scripts/cd-remote-deploy.sh <40-char-sha> <ghcr-owner-lowercase> <ghcr-login-user>   (GHCR token on stdin)
#   scripts/cd-remote-deploy.sh --verify     check the published port, exit 1 when unhealthy
#   scripts/cd-remote-deploy.sh --logs       print the container log tail
# Never enable `set -x` here: the GHCR token passes through this script.
set -euo pipefail
# shellcheck source=scripts/_prod-env.sh
source "$(dirname "${BASH_SOURCE[0]}")/_prod-env.sh"

verify() {
    if [ "$DEPLOY_MODE" = "ip" ]; then
        curl -fsS --retry 10 --retry-delay 3 --retry-connrefused "http://127.0.0.1:${HTTP_PORT}/up" >/dev/null
    else
        "${COMPOSE[@]}" exec -T web wget -q -O /dev/null http://127.0.0.1:8080/up
    fi
}
show_logs() {
    "${COMPOSE[@]}" logs --tail=100 app web horizon frontend || true
}

case "${1:-}" in
    --verify) verify; echo "OK: health check passed"; exit 0 ;;
    --logs) show_logs; exit 0 ;;
esac

SHA="${1:-}"
OWNER="${2:-}"
LOGIN_USER="${3:-}"
[[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "Invalid sha argument." >&2; exit 1; }
[[ "$OWNER" =~ ^[a-z0-9-]+$ ]] || { echo "Invalid owner argument." >&2; exit 1; }
[[ "$LOGIN_USER" =~ ^[A-Za-z0-9-]+$ ]] || { echo "Invalid login user argument." >&2; exit 1; }
if [ -n "$(env_file_value APP_IMAGE_TAG)" ]; then
    echo "APP_IMAGE_TAG must be unset in .env.production for CD deploys." >&2
    exit 1
fi

SWITCHED=0
cleanup() {
    rc=$?
    trap - EXIT
    if [ "$rc" -ne 0 ] && [ "$SWITCHED" = "1" ]; then
        echo "==> Deploy failed (exit $rc), container logs:" >&2
        show_logs >&2
        echo "==> Rolling back" >&2
        scripts/rollback-prod.sh || true
    fi
    docker logout ghcr.io >/dev/null 2>&1 || true
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 1' HUP TERM INT

echo "==> Logging in to ghcr.io"
docker login ghcr.io -u "$LOGIN_USER" --password-stdin >/dev/null

for svc in app web frontend; do
    echo "==> Pulling $svc"
    docker pull -q "ghcr.io/$OWNER/paymentexchange-$svc:$SHA" >/dev/null
done

avail_kb="$(df --output=avail /var/lib/docker 2>/dev/null | tail -n 1 | tr -d ' ' || true)"
if [[ "$avail_kb" =~ ^[0-9]+$ ]] && [ "$avail_kb" -lt 3145728 ]; then
    echo "WARNING: less than 3 GB free in /var/lib/docker." >&2
fi

# Point of no return: switch the compose-named tags. Keep the old ones as :prev.
for svc in app web frontend; do
    new_id="$(docker image inspect -f '{{.Id}}' "ghcr.io/$OWNER/paymentexchange-$svc:$SHA")"
    old_id="$(docker image inspect -f '{{.Id}}' "paymentexchange-$svc:latest" 2>/dev/null || true)"
    if [ -n "$old_id" ] && [ "$old_id" != "$new_id" ]; then
        docker tag "paymentexchange-$svc:latest" "paymentexchange-$svc:prev"
    fi
done
SWITCHED=1
for svc in app web frontend; do
    docker tag "ghcr.io/$OWNER/paymentexchange-$svc:$SHA" "paymentexchange-$svc:latest"
done

SKIP_BUILD=1 NO_GIT=1 scripts/deploy-prod.sh
verify
echo "OK: deployed $SHA"

# Cleanup of old sha-tagged images, keep the current one and the one behind :prev.
keep_ids=""
for svc in app web frontend; do
    keep_ids="$keep_ids $(docker image inspect -f '{{.Id}}' "paymentexchange-$svc:prev" 2>/dev/null || true)"
done
while read -r ref; do
    [ -n "$ref" ] || continue
    case "$ref" in *":$SHA") continue ;; esac
    id="$(docker image inspect -f '{{.Id}}' "$ref" 2>/dev/null || true)"
    case " $keep_ids " in *" $id "*) continue ;; esac
    docker rmi "$ref" >/dev/null 2>&1 || true
done < <(docker image ls --format '{{.Repository}}:{{.Tag}}' | grep -E "^ghcr\.io/$OWNER/paymentexchange-(app|web|frontend):[0-9a-f]{40}$" || true)
docker image prune -f >/dev/null 2>&1 || true
