#!/usr/bin/env bash
# Nightly Postgres backup for the production stack (cron-safe).
# Writes backups/nightly-YYYY-MM-DD.sql.gz. The dump goes to a temp file first and is moved
# into place only after it was checked, and old backups are pruned only after that.
# Usage: scripts/backup-prod.sh        BACKUP_KEEP_DAYS=14 (default)
set -euo pipefail
# shellcheck source=scripts/_prod-env.sh
source "$(dirname "${BASH_SOURCE[0]}")/_prod-env.sh"
BACKUP_KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
mkdir -p backups
FINAL="backups/nightly-$(date +%F).sql.gz"
TMP="$(mktemp backups/.nightly-XXXXXX.tmp)"
trap 'rm -f "$TMP"' EXIT
fail() { echo "$(date '+%F %T') backup FAILED: $*" >&2; exit 1; }

# pipefail makes a failed pg_dump fail the whole pipeline. -T: no TTY under cron.
# Single quotes are intentional: the variables must expand inside the db container.
# shellcheck disable=SC2016
"${COMPOSE[@]}" exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB"' | gzip > "$TMP" \
    || fail "pg_dump or gzip returned an error"
gzip -t "$TMP" || fail "dump is not a valid gzip file"
[ "$(wc -c < "$TMP")" -gt 100 ] || fail "dump is suspiciously small"
chmod 600 "$TMP"
mv "$TMP" "$FINAL"
find backups -name 'nightly-*.sql.gz' -mtime +"$BACKUP_KEEP_DAYS" -delete
echo "$(date '+%F %T') backup OK: $FINAL ($(wc -c < "$FINAL") bytes)"
