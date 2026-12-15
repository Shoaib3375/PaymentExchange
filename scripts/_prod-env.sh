# shellcheck shell=bash
# Sourced by scripts/deploy-prod.sh and scripts/backup-prod.sh. Not run directly.
# Sets ROOT, DEPLOY_MODE (ip|domain), HTTP_PORT, APP_URL and the COMPOSE array.
# DEPLOY_MODE comes from the environment first, then from .env.production, default "domain".
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1
[ -f .env.production ] || { echo "Missing .env.production (copy .env.production.example or .env.production.ip.example)." >&2; exit 1; }

# Read one KEY=value line without sourcing the file (values may contain $ or spaces).
env_file_value() {
    grep -E "^$1=" .env.production | tail -n 1 | cut -d= -f2- | sed -e 's/^["'\'']//' -e 's/["'\'']$//' || true
}

DEPLOY_MODE="${DEPLOY_MODE:-$(env_file_value DEPLOY_MODE)}"
DEPLOY_MODE="${DEPLOY_MODE:-domain}"
HTTP_PORT="$(env_file_value HTTP_PORT)"
HTTP_PORT="${HTTP_PORT:-8088}"
# shellcheck disable=SC2034  # used by deploy-prod.sh
APP_URL="$(env_file_value APP_URL)"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-$(env_file_value COMPOSE_PROJECT_NAME)}"
COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-paymentexchange}"
export HTTP_PORT

COMPOSE=(docker compose -f docker-compose.prod.yml)
case "$DEPLOY_MODE" in
    ip) COMPOSE+=(-f docker-compose.prod.ip.yml) ;;
    domain) ;;
    *) echo "Unknown DEPLOY_MODE '$DEPLOY_MODE' (use ip or domain)." >&2; exit 1 ;;
esac
COMPOSE+=(--env-file .env.production)
