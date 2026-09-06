# Exchange Platform --- Agentic Development Documentation

## Purpose

This documentation package defines a production-oriented digital-asset
exchange/broker platform using external liquidity providers. The
existing exchange software is assumed to already exist; these documents
describe the business model, domain rules, integrations, controls, and
engineering requirements needed to extend it safely.

## Core model

The platform: - presents the customer-facing exchange under its own
brand; - obtains executable quotes from approved liquidity/settlement
providers; - applies a transparent platform fee and/or markup; - accepts
and settles supported assets according to the selected provider model; -
maintains a double-entry internal ledger; - reconciles internal balances
against providers and blockchain/payment records; - applies KYC/AML,
sanctions, transaction-risk, country and limit controls where legally
required.

## Critical boundary

This documentation is an engineering/business blueprint, not legal
advice. The operator must establish the legal entity,
licensing/registration, permitted jurisdictions, banking/payment
relationships, custody model, tax treatment, consumer disclosures, and
AML/KYC obligations before production launch.

The system must never be designed around avoiding KYC, sanctions
screening, licensing, banking restrictions, or provider terms.

## Initial product scope

Phase 1: - USDT \<-\> USDC - selected networks only - external
liquidity - quote-based conversion - customer wallet/address flow
determined by the contracted provider - small transaction limits -
manual review for exceptions

Phase 2: - additional stablecoins/assets - multiple liquidity
providers - automated routing - B2B/API access

Phase 3: - legally permitted fiat rails - institutional accounts -
higher limits - advanced routing and treasury management

## Documentation map

-   01_business_model.md --- business model and economics
-   02_product_requirements.md --- product requirements
-   03_exchange_flows.md --- end-to-end exchange flows
-   04_system_architecture.md --- technical architecture
-   05_domain_model.md --- bounded contexts and entities
-   06_ledger.md --- accounting/ledger design
-   07_quote_engine.md --- quote lifecycle and pricing
-   08_liquidity_provider.md --- provider integration and counterparty
    controls
-   09_risk_compliance.md --- KYC/AML/risk requirements
-   10_security.md --- security architecture
-   11_api_contracts.md --- API contracts
-   12_database.md --- database model
-   13_admin_operations.md --- operations/admin workflows
-   14_reconciliation.md --- reconciliation and treasury
-   15_testing_acceptance.md --- testing and acceptance criteria
-   16_deployment.md --- production deployment
-   17_roadmap.md --- implementation roadmap
-   18_agent_instructions.md --- rules for coding agents
-   19_agent_workflow.md --- recommended agentic development workflow
-   20_config_matrix.md --- configuration and environment variables
