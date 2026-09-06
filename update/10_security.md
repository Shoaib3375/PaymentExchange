# Security Requirements

## Authentication

-   password hashing using modern password hashing;
-   MFA for customers where appropriate;
-   mandatory MFA for administrators;
-   session revocation;
-   device/session tracking;
-   brute-force protection.

## Authorization

RBAC roles: - customer; - support; - compliance; - finance; -
operations; - administrator; - super-admin.

Use least privilege.

## Wallet security

If the platform ever controls private keys: - use institutional
custody/HSM/MPC where appropriate; - never store raw private keys in
application databases; - separate hot/warm/cold controls; - withdrawal
approval; - address allowlisting; - transaction limits.

Prefer provider/qualified custody models if the legal and business model
supports them.

## API security

-   TLS;
-   signed provider requests;
-   webhook signature verification;
-   timestamp/replay protection;
-   idempotency;
-   rate limiting;
-   request size limits;
-   API key rotation.

## Admin security

-   MFA;
-   RBAC;
-   IP allowlisting where practical;
-   audit logging;
-   re-authentication for sensitive actions;
-   dual approval for high-risk financial operations.

## Webhook security

For every provider webhook: 1. verify signature; 2. verify timestamp; 3.
verify event ID uniqueness; 4. persist raw event; 5. process
idempotently; 6. return acknowledgement; 7. reconcile later.

## Data security

-   encryption in transit;
-   encryption at rest;
-   secrets manager;
-   database access controls;
-   backup encryption;
-   PII minimization.

## Monitoring

Alert on: - unusual withdrawals; - repeated failed login; - privilege
changes; - provider API anomalies; - reconciliation breaks; - ledger
invariant failure; - suspicious admin activity; - large transaction; -
abnormal quote changes.

## Incident response

Severity: - P0 critical financial/security incident; - P1 major; - P2
moderate; - P3 minor.

Every incident gets: - owner; - timeline; - containment; - recovery; -
root cause; - corrective action.
