# Deployment

## Environments

-   local
-   development
-   staging
-   production

Never use production credentials in non-production.

## Infrastructure

Minimum production components: - application servers; - managed
relational database; - Redis/cache/queue if required; - secure secrets
manager; - monitoring; - centralized logs; - backup; - alerting.

## Deployment rules

-   immutable releases;
-   database migrations reviewed;
-   health checks;
-   rollback plan;
-   zero-downtime deployment where possible.

## Backups

-   automated database backup;
-   encrypted;
-   tested restoration;
-   off-site/independent backup;
-   documented RPO/RTO.

## Observability

Metrics: - quote latency; - provider latency; - order completion; -
settlement success; - webhook failures; - queue depth; - reconciliation
breaks; - API error rates.

Logs must not contain: - private keys; - API secrets; - full KYC
documents; - unnecessary sensitive PII.

## Disaster recovery

Document: - provider outage; - database failure; - application
failure; - blockchain RPC failure; - credential compromise; - data
corruption; - security incident.

## Production checklist

-   DNS/TLS;
-   secrets;
-   backups;
-   monitoring;
-   alerts;
-   rate limits;
-   provider production credentials;
-   KYC/compliance configuration;
-   jurisdiction rules;
-   emergency controls;
-   support contacts.
