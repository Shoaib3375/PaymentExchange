# Phase 2B-3 Part D.2: monitoring provisioning inventory (state at base `8ada553`)

Read in step 1. Nothing was changed, started or stopped.

## Files in the repo

| Path | What it is |
|---|---|
| `docker-compose.monitoring.yml` | Separate compose file (not `docker-compose.yml`). Services: `prometheus` (prom/prometheus:v2.51.2, :9090), `loki` (grafana/loki:3.0.0, :3100), `promtail` (grafana/promtail:3.0.0), `grafana` (grafana/grafana:10.4.2, container `payment-exchange-grafana`, host port 3001), postgres and redis exporters. Started with `docker compose -f docker-compose.yml -f docker-compose.monitoring.yml up -d` (header comment). |
| `.docker/monitoring/grafana/provisioning/` | Mounted whole, read-only, at `/etc/grafana/provisioning` (`docker-compose.monitoring.yml` grafana volumes). Today contains `dashboards/dashboards.yml` and `datasources/datasources.yml`. There is no `alerting/` subfolder yet; a new one placed here is picked up by Grafana without any compose change. |
| `.docker/monitoring/grafana/provisioning/dashboards/dashboards.yml` | File provider `PaymentExchange`, folder uid `paymentexchange`, path `/var/lib/grafana/dashboards`, `updateIntervalSeconds: 30`, `allowUiUpdates: true`. |
| `.docker/monitoring/grafana/dashboards/` | Mounted read-only at `/var/lib/grafana/dashboards`. Contains one dashboard, `paymentexchange.json` (uid `paymentexchange-full`, title "PaymentExchange — Full Stack", schemaVersion 38, 83 panels: 68 Prometheus, 3 Loki). A new JSON file here is loaded by the existing provider without any compose change. |
| `.docker/monitoring/grafana/provisioning/datasources/datasources.yml` | Datasources `Prometheus` (uid `prometheus`, `http://prometheus:9090`) and `Loki` (uid `loki`, `http://loki:3100`). |
| `.docker/monitoring/prometheus/prometheus.yml` | Scrapes `laravel` (`app:8000/prometheus`, label `service=exchange-api`), three postgres exporters, redis exporter, itself. Declares `rule_files: /etc/prometheus/rules/*.yml`, but compose mounts only `prometheus.yml`, so no rules directory exists in the container, and there is no Alertmanager. Prometheus rule files would need a new compose volume (owner action) and still could not notify anyone. |
| `.docker/monitoring/loki/loki-config.yml` | Ruler section present (`rules_directory: /loki/rules`, `alertmanager_url: http://localhost:9093`), but the rules dir lives in the `loki_data` volume and no Alertmanager runs. |
| `.docker/monitoring/promtail/promtail-config.yml` | Job `laravel-app`: Docker service discovery on container `payment-exchange-app`, keeps only JSON lines, labels `service=exchange-api`, `job=laravel`, `level`, `environment`, `db_role`; structured metadata `request_id`, `user_id`, `db_host`, `order_id`, `provider`, `release`, `duration_ms`; **the log line body is the Monolog `message` only** (`output: source: message`). Other `context` keys are dropped. |
| `app/Metrics/AppMetricsCollector.php` | The only Prometheus collector (spatie/laravel-prometheus, registered `AppServiceProvider::boot`). Gauges: orders, quotes, providers, users, queues, DB reads by host, HTTP request/error totals. **No wallet, hold, audit, governance or ledger metric is exported.** |
| `config/logging.php` | Runtime default channel `stack` with `stderr,slack` (read from the running container). `stderr` uses `Monolog\Formatter\JsonFormatter`, which is what promtail parses. |

## Runtime state at inventory time

- `docker ps -a` shows no grafana, prometheus, loki, promtail or exporter container. `http://localhost:3001/api/health` refused the connection. The monitoring stack is not running, so nothing can be verified live in this workflow unless the owner starts it.
- Grafana admin credentials in the repo are the documented non-secret defaults `admin`/`admin` (`GF_SECURITY_ADMIN_USER/PASSWORD` with `${...:-admin}` fallbacks). An `.env` override may exist; it was not read.

## Signals that exist today (usable by Loki queries over the message body)

| Signal | Emitted by | Level |
|---|---|---|
| `fintech.available_balance_guard.refused` | `AvailableBalanceGuard::assertCanDebit` `app/Services/Fintech/AvailableBalanceGuard.php:95` (not from the D4 pre-check; Part C.2 adds it) | warning |
| `fintech.wallet_ledger_drift` | `WalletLedgerComparator.php:306` | warning |
| `fintech.wallet_ledger_compare` | `WalletLedgerCompareCommand.php:137` (summary incl. exit) | info |
| `fintech:withdrawal-holds-expiry-monitor: approaching_expiry` / `...: expired_on_pending_withdrawal` | `WithdrawalHoldsExpiryMonitorCommand.php:75` | critical |
| `fintech:detect-orphan-holds: suspect orphan hold detected.` / `...: duplicate holds for one withdrawal.` / `...: UNKNOWN_REFERENCE_TYPE.` | `DetectOrphanHoldsCommand.php:84,129,156` | warning |
| integrity violations (sprintf messages) | `WalletIntegrityCheckCommand.php:84-105,187-193,260-265` | error / warning |
| `fintech:expire-holds: expired hold.` / `...: failed to expire hold.` | `ExpireHoldsCommand.php:81,91` | info / error |
| `WalletBalanceReader: available balance is negative ...` | `WalletBalanceReader.php:76` | warning |

Signals that do NOT exist yet and must be added in steps 2-3 before a panel or alert can use them: `AUDIT_UNAVAILABLE`, `AUDIT_REQUIRED`, `HOLD_SERVICE_DISABLED` (today only an HTTP 409 body, no log line), a per-run check outcome line for `wallet-integrity-check` / `withdrawal-holds-rollback-check` / `migration-rollback-preflight`, and `hold.reserved/settled/released` (today outbox events and audit rows only, no log line).

## Important limitation: which processes reach Loki

Promtail reads the Docker log stream of `payment-exchange-app`. Only output of the container's main process tree (web server, scheduler, queue workers started by the entrypoint) appears there. A command run by hand with `docker exec payment-exchange-app php artisan ...` writes to the exec session's stderr, not to the container log, so its log lines never reach Loki. Check-outcome alerts therefore fire only for runs made by the in-container scheduler. Today the schedule (`routes/console.php:84-148`) runs `fintech:expire-holds --allow-skip`, `fintech:reconcile WALLET_BALANCE` and `fintech:reconciliation-status`, but not `wallet-integrity-check`, `detect-orphan-holds`, `withdrawal-holds-rollback-check`, `wallet-ledger-compare` or the expiry monitor. Scheduling them is a behavior change and an owner decision. The alert documentation must say this.

## Format choice for alert rules

Grafana-managed alerting provisioning (`.docker/monitoring/grafana/provisioning/alerting/*.yml`, Grafana 10.4 file format, `apiVersion: 1`, `groups:`) is the only format that loads without a compose edit and is evaluated by a running component. Prometheus rule files would need a new volume mount and an Alertmanager, both owner actions. No contact point is configured, so provisioned alerts show in the Grafana UI only until the owner adds one (owner action).
