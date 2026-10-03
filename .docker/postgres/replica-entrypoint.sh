#!/bin/bash
# Replica entrypoint — waits for primary, takes base backup, starts standby.
set -e

PGDATA=${PGDATA:-/var/lib/postgresql/data}

echo "Waiting for primary at $PRIMARY_HOST:5432..."
until pg_isready -h "$PRIMARY_HOST" -p 5432 -U replicator; do
    sleep 2
done
echo "Primary is ready."

# Only run pg_basebackup if data directory is empty (first boot)
if [ -z "$(ls -A "$PGDATA" 2>/dev/null)" ]; then
    echo "Running pg_basebackup from primary..."
    PGPASSWORD=replicpass123 pg_basebackup \
        -h "$PRIMARY_HOST" \
        -p 5432 \
        -U replicator \
        -D "$PGDATA" \
        -Xs \
        -R \
        -P \
        --wal-method=stream

    # Set correct ownership and permissions
    chown -R postgres:postgres "$PGDATA"
    chmod 700 "$PGDATA"
    echo "Base backup complete."
else
    echo "Data directory not empty — skipping pg_basebackup (already initialised)."
fi

echo "Starting replica PostgreSQL..."
exec docker-entrypoint.sh postgres
