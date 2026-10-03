#!/bin/bash
# Runs once on primary container first boot to configure streaming replication.
set -e

# Use md5 password hashing — compatible with all PostgreSQL client versions
# and avoids scram-sha-256 mismatch issues when connecting from Laravel/PHP
cat >> "$PGDATA/postgresql.conf" <<-EOF

# Use md5 for password hashing (scram-sha-256 causes PHP PDO issues in some configs)
password_encryption = md5
EOF

# Create replication user
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-EOSQL
    CREATE USER replicator WITH REPLICATION ENCRYPTED PASSWORD 'replicpass123';
EOSQL

# Allow replication connections from Docker network (scram-sha-256 for replication is fine)
# Allow all app connections with md5
cat >> "$PGDATA/pg_hba.conf" <<-EOF

# App connections — md5 (compatible with PHP PDO)
host    all             all             0.0.0.0/0               md5
# Streaming replication — scram-sha-256
host    replication     replicator      0.0.0.0/0               scram-sha-256
EOF

# Remove the default catch-all scram-sha-256 line that conflicts
sed -i 's/^host all all all scram-sha-256/# removed: replaced by md5 line above/' "$PGDATA/pg_hba.conf"

# Configure WAL for streaming replication
cat >> "$PGDATA/postgresql.conf" <<-EOF

# Streaming replication
wal_level = replica
max_wal_senders = 10
wal_keep_size = 256MB
hot_standby = on
EOF

echo "Primary replication setup complete."
