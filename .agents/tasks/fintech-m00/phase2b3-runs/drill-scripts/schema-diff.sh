#!/bin/sh
# Phase 2B-3 drill: READ-ONLY schema comparison of paymentexchange_test now vs the pre-drill dump.
# Writes only to /tmp inside payment-exchange-db-primary.
pg_restore -s -f /tmp/p2b3-schema-before.sql /tmp/phase2b3-test-predrill.dump
pg_dump -U dbuser -s -f /tmp/p2b3-schema-after.sql paymentexchange_test
# Drop the dump header lines that carry tool versions/timestamps only.
grep -v -e '^-- Dumped' -e '^-- Started' -e '^-- Completed' /tmp/p2b3-schema-before.sql > /tmp/p2b3-b.sql
grep -v -e '^-- Dumped' -e '^-- Started' -e '^-- Completed' /tmp/p2b3-schema-after.sql > /tmp/p2b3-a.sql
echo "before: $(wc -l < /tmp/p2b3-b.sql) lines, after: $(wc -l < /tmp/p2b3-a.sql) lines"
if diff -u /tmp/p2b3-b.sql /tmp/p2b3-a.sql > /tmp/p2b3-schema.diff; then
  echo "SCHEMA IDENTICAL to the pre-drill dump (pg_dump -s, full database)"
else
  echo "SCHEMA DIFFERS from the pre-drill dump; unified diff follows:"
  cat /tmp/p2b3-schema.diff
fi
