#!/bin/sh
# Phase 2B-3 drill: restore ONLY the test database paymentexchange_test from the pre-drill dump taken before
# the drills (/tmp/phase2b3-test-predrill.dump inside payment-exchange-db-primary). Never touches any other DB.
# Usage: docker exec -i payment-exchange-db-primary sh -s < restore-test-db.sh
set -e
DB=paymentexchange_test
DUMP=/tmp/phase2b3-test-predrill.dump
test -f "$DUMP"
echo "dump sha256: $(sha256sum "$DUMP" | cut -d' ' -f1)"
echo "sessions on $DB before: $(psql -U dbuser -d postgres -Atc "select count(*) from pg_stat_activity where datname = '$DB'")"
psql -U dbuser -d postgres -Atc "select pg_terminate_backend(pid) from pg_stat_activity where datname = '$DB' and pid <> pg_backend_pid()" > /dev/null
dropdb -U dbuser "$DB"
createdb -U dbuser -O dbuser "$DB"
pg_restore -U dbuser -d "$DB" "$DUMP"
echo "restored $DB from $DUMP"
psql -U dbuser -d "$DB" -Atc "select 'migrations=' || count(*) from migrations"
psql -U dbuser -d "$DB" -Atc "select 'users=' || count(*) from users"
psql -U dbuser -d "$DB" -Atc "select 'balance_holds=' || count(*) from balance_holds"
