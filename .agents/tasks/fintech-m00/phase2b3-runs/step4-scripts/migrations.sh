#!/bin/sh
# Phase 2B-3 step 4: migration checks on the database selected by DB_DATABASE. Read-only:
# migrate:status and migrate --pretend (prints SQL for pending migrations; executes nothing).
# Phase 2B-3 adds no migration; the Phase 2 rollback/re-apply drill is in drill-rollback-staging-equivalent.txt.
cd /app || exit 1
echo "DB_DATABASE=${DB_DATABASE}"
echo '$ php artisan migrate:status (Phase 2 rows and pending only)'
php artisan migrate:status 2>&1 | grep -E '2026_12_01_00000[12]|2027_06_0|Pending' ; echo "EXIT=$?"
echo '$ php artisan migrate:status --pending'
php artisan migrate:status --pending 2>&1; echo "EXIT=$?"
echo '$ php artisan migrate --pretend --force'
php artisan migrate --pretend --force 2>&1; echo "EXIT=$?"
