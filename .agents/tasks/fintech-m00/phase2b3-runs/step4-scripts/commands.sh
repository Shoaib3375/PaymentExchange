#!/bin/sh
# Phase 2B-3 step 4: read-only reconciliation / readiness command outcomes on the database selected by
# DB_DATABASE (dev: paymentexchange, test: paymentexchange_test). All flags OFF (no override).
# Prints each command, its output and its exit code. Nothing here corrects data.
cd /app || exit 1
echo "DB_DATABASE=${DB_DATABASE}"
php -r 'require "vendor/autoload.php"; $a = require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); foreach (["fintech.wallet.holds_enabled","fintech.wallet.withdrawal_holds.enabled","fintech.governance.enforce","fintech.audit.enabled","fintech.audit.required_for_activation","fintech.ledger.authoritative"] as $k) { echo $k, "=", var_export(config($k), true), PHP_EOL; } echo "database.connections.pgsql.database=", config("database.connections.pgsql.database"), PHP_EOL;'
run() {
  echo "\$ php artisan $*"
  php artisan "$@" 2>&1
  echo "EXIT=$?"
}
run fintech:wallet-integrity-check
run fintech:detect-orphan-holds
run fintech:withdrawal-holds-status
run fintech:withdrawal-holds-rollback-check
run fintech:withdrawal-holds-expiry-monitor
run fintech:migration-rollback-preflight --steps=5
run fintech:wallet-ledger-compare
run fintech:ledger-trial-balance
run fintech:reconciliation-status
