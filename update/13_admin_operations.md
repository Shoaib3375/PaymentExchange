# Admin and Operations

## Dashboard

Show: - total volume; - pending orders; - settlement queue; - provider
health; - liquidity balances; - reconciliation breaks; - compliance
cases; - failed transactions; - alerts.

## Provider controls

Admin can: - activate/deactivate provider; - configure limits; - view
health; - rotate credentials through secret management; - inspect
quotes/executions; - suspend routing.

Sensitive actions require approval.

## Asset/network controls

Admin can: - enable/disable asset; - enable/disable network; - configure
contract address; - configure confirmation requirement; - configure
deposit/withdrawal status.

Changing a contract address should require strong approval.

## Fee controls

Admin can configure: - fixed fee; - percentage fee; - customer tier; -
asset; - transaction type; - minimum fee; - maximum fee.

Every fee change is audited.

## Manual transaction

Manual completion/refund must require: - reason; - evidence; -
operator; - approval where required; - immutable audit event.

## Emergency mode

Global controls: - disable new orders; - disable deposits; - disable
withdrawals; - disable provider; - disable specific asset/network.

Emergency mode should be reversible only by authorized personnel.

## Daily operations

1.  Check provider health.
2.  Check treasury balances.
3.  Run reconciliation.
4.  Review exceptions.
5.  Review compliance queue.
6.  Review failed settlements.
7.  Check backups/monitoring.
