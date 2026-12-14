<?php

/**
 * Fintech engineering configuration (FE-M01).
 *
 * Every value here is PROPOSED and pending owner approval (roadmap Q4). Nothing in
 * the existing exchange, quote, wallet or guest code reads this file.
 */
return [
    'money' => [
        // PROPOSED (Q4): per-operation/asset rounding overrides are ignored while false.
        'rounding_policies' => (bool) env('FINTECH_ROUNDING_POLICIES', false),

        // PROPOSED (Q4): FLOOR equals today's truncation for positive values.
        'default_rounding_mode' => env('FINTECH_DEFAULT_ROUNDING_MODE', 'FLOOR'),

        // Keys "operation" or "operation|asset_key" => HALF_UP|HALF_EVEN|FLOOR|CEILING.
        // Empty until the owner answers Q4.
        'rounding_overrides' => [],
    ],

    // Rate snapshot writer. Off: no code path calls the recorder. Execution wiring is a
    // separate, owner-approved step (AT-M01-04 "after the flag is on").
    'rate_snapshots' => [
        'enabled' => (bool) env('FINTECH_RATE_SNAPSHOTS', false),
    ],

    // Governance gate (FE-M09a). Both flags default OFF and must be explicitly enabled by the
    // M09a build. LedgerFlags::assertAuthoritativeAllowed() reads these keys; having explicit
    // defaults here ensures a reliable false even when env vars are absent.
    'governance' => [
        'enforce'    => (bool) env('FINTECH_GOVERNANCE_ENFORCE', false),
        'signed_off' => (bool) env('FINTECH_GOVERNANCE_SIGNED_OFF', false),

        // Step-up authentication (FE-M09a). All defaults are false/off.
        'step_up' => [
            'enabled'          => (bool) env('FINTECH_GOVERNANCE_STEP_UP_ENABLED', false),
            'window_seconds'   => (int)  env('FINTECH_GOVERNANCE_STEP_UP_WINDOW', 900),
            'required_actions' => [
                'approve-withdrawal',
                'adjust-wallet-balance',
                'emergency-override',
            ],
        ],

        // Phase 2B-3: maximum number of withdrawal_ids in one admin bulk-action request. Enforced ONLY
        // while enforce is true (422 BULK_LIMIT_EXCEEDED before any item runs). With enforce false the
        // bulk endpoint keeps accepting any size, exactly as before.
        'bulk_max_items' => (int) env('FINTECH_GOVERNANCE_BULK_MAX_ITEMS', 100),

        // Large withdrawal threshold in USD for step-up / maker-checker decisions.
        'large_withdrawal_threshold' => (int) env('FINTECH_GOVERNANCE_LARGE_WITHDRAWAL_THRESHOLD', 10000),

        // Maker-checker thresholds (FE-M09b preparation — values are thresholds in USD).
        'maker_checker' => [
            'large_withdrawal_threshold' => (int) env('FINTECH_MC_WITHDRAWAL_THRESHOLD', 10000),
            'manual_adjustment_threshold' => (int) env('FINTECH_MC_ADJUSTMENT_THRESHOLD', 1000),
            'ledger_correction_threshold' => (int) env('FINTECH_MC_CORRECTION_THRESHOLD', 500),
        ],
    ],

    // Financial audit trail (FE-M03). Shadow build. No live flow reads this until
    // config('fintech.audit.enabled') is true. Retention values are PROPOSED and
    // require legal/owner review (Q10) before production activation. Ordinary
    // profile deletion requests MUST NOT delete financial_audit_entries rows.
    'audit' => [
        'enabled'          => (bool) env('FINTECH_AUDIT_ENABLED', false),

        // Phase 2B-3 (O6) AUDIT_REQUIRED gate. TRUE (default): while any activation flag is on
        // (fintech.wallet.withdrawal_holds.enabled, fintech.wallet.holds_enabled, fintech.governance.enforce)
        // and audit.enabled is false, the hold and governance paths refuse with AUDIT_REQUIRED (HTTP 503,
        // no write) and log one critical line per process. With every activation flag off (today) it has
        // no effect. See docs/fintech/FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md section 11.
        'required_for_activation' => (bool) env('FINTECH_AUDIT_REQUIRED_FOR_ACTIVATION', true),

        // PROPOSED default: 2555 days (7 years). Legal/owner decision required before
        // changing. Ordinary profile deletion requests MUST NOT delete
        // financial_audit_entries rows; only audit_pii_details rows are redacted.
        'retention_days'     => (int) env('FINTECH_AUDIT_RETENTION_DAYS', 2555),

        // PROPOSED default: 365 days for PII detail rows. Legal review required (Q10).
        'pii_retention_days' => (int) env('FINTECH_AUDIT_PII_RETENTION_DAYS', 365),
    ],

    // Idempotency framework (FE-M05). Shadow-only. No route uses the
    // 'fintech.idempotency' middleware alias while enabled is false.
    // ttl_days and transient_backoff_seconds are PROPOSED defaults and open
    // decisions (Q12); they require owner review before production activation.
    'idempotency' => [
        'enabled'                    => (bool) env('FINTECH_IDEMPOTENCY_ENABLED', false),
        'ttl_days'                   => (int) env('FINTECH_IDEMPOTENCY_TTL_DAYS', 7),         // PROPOSED — open decision Q12
        'transient_backoff_seconds'  => (int) env('FINTECH_IDEMPOTENCY_TRANSIENT_BACKOFF_SECONDS', 60), // PROPOSED
    ],

    // Durable workflow engine (FE-M05). Shadow-only. No route or scheduler uses
    // workflow types while enabled is false.
    // recovery_staleness_minutes and max_retries_default are PROPOSED defaults
    // (open decision Q33); they require owner review before production activation.
    'workflows' => [
        'enabled'                      => (bool) env('FINTECH_WORKFLOWS_ENABLED', false),
        'recovery_staleness_minutes'   => (int)  env('FINTECH_WORKFLOWS_RECOVERY_STALENESS_MINUTES', 10), // PROPOSED — open decision Q33
        'max_retries_default'          => (int)  env('FINTECH_WORKFLOWS_MAX_RETRIES_DEFAULT', 3),          // PROPOSED — open decision Q33
    ],

    // Webhook pipeline hardening (FE-M06 Section B).
    'webhooks' => [
        // Replay protection: reject webhooks with a timestamp older than
        // replay_window_seconds. Default true; set to false in local/testing
        // when no timestamp header is present on synthetic requests.
        'replay_protection_enabled' => (bool) env('FINTECH_WEBHOOK_REPLAY_PROTECTION', true),

        // Window in seconds within which a webhook timestamp is considered valid.
        // Industry standard is 300 (5 minutes). Mirrors providers.webhook.timestamp_tolerance_seconds.
        'replay_window_seconds' => (int) env('FINTECH_WEBHOOK_REPLAY_WINDOW_SECONDS', 300),

        // Independent on-chain verification gate (Q8 resolution). Shadow: fetch and log
        // but do not block when false. Must stay false until Q8 is resolved and M09a
        // governance is active.
        'verify_onchain' => (bool) env('FINTECH_WEBHOOK_VERIFY_ONCHAIN', false),
    ],

    // Wallet holds (FE-M04). Shadow-only. No live flow reads this block while
    // holds_enabled is false. Enable only after M09a governance gate is passed and
    // the project owner provides written approval.
    'wallet' => [
        // INV-GATE-1: holds change available balance; blocked until governance enforced.
        // HoldService refuses to place or modify holds while this is false.
        'holds_enabled' => env('FINTECH_WALLET_HOLDS_ENABLED', false),

        // Phase 2: reserve funds (wallet_holds via HoldService) when a registered user submits a
        // withdrawal. OFF by default. Requires holds_enabled as well. Governs creation of NEW
        // holds only; existing hold-backed withdrawals keep settling/releasing while holds_enabled
        // stays on (drain before turning holds_enabled off, see the activation runbook).
        'withdrawal_holds' => [
            'enabled' => env('FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED', false),
            // null = holds never expire automatically. Otherwise minutes until expires_at.
            'ttl_minutes' => env('FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES') !== null
                ? (int) env('FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES')
                : null,
            // Expiry monitor: warn this many minutes before a hold on a pending withdrawal expires.
            'expiry_warn_minutes' => (int) env('FINTECH_WALLET_WITHDRAWAL_HOLDS_EXPIRY_WARN_MINUTES', 60),
            // Manual release (maker-checker): minimum reason length.
            'manual_release_min_reason_length' => 10,
            // Phase 2B-1 (O4): controlled repair of an approved withdrawal that still has an active hold
            // (fintech:withdrawal-holds-repair and the HOLD_REPAIR approval path). Default OFF; nothing sets it.
            'repair_enabled' => (bool) env('FINTECH_WALLET_WITHDRAWAL_HOLDS_REPAIR_ENABLED', false),
            // Phase 2B-3 (canary allow-list): comma-separated wallet ids. Read only while both hold flags
            // are on. EMPTY (default) = no restriction (every wallet reserves, the pre-2B-3 flag-on
            // behavior); NON-EMPTY = only the listed wallets reserve at submit, every other wallet takes
            // the legacy (non-hold) path. Settle/release follow funds_reserved_at and ignore this list.
            // See docs/fintech/PHASE2-CANARY-PROPOSAL.md (empty-means-all is an open owner decision).
            'canary_wallet_ids' => array_values(array_filter(array_map(
                'intval',
                explode(',', (string) env('FINTECH_WALLET_WITHDRAWAL_HOLDS_CANARY_WALLET_IDS', ''))
            ), fn (int $id) => $id > 0)),
        ],
    ],

    // Financial reconciliation engine (FE-M08). Shadow-only. No reconciliation
    // source or matcher runs while enabled is false.
    'reconciliation' => [
        'enabled' => env('FINTECH_RECONCILIATION_ENABLED', false),

        // Dead-man switch: how many hours before we alert if no full run has completed.
        'dead_man_threshold_hours' => (int) env('FINTECH_RECONCILIATION_DEAD_MAN_HOURS', 25),

        // SLA hours by severity level (used when no reconciliation_rules row overrides them)
        'default_sla_hours' => [
            'critical' => 4,
            'high'     => 12,
            'medium'   => 24,
            'low'      => 72,
        ],

        // Matching tolerances (applied when no reconciliation_rules row overrides them)
        // amount_tolerance_pct: max allowed % discrepancy before flagging (0 = exact match required)
        // time_window_minutes: for fuzzy time matching (0 = disabled; exact timestamp required)
        'amount_tolerance_pct'  => env('FINTECH_RECONCILIATION_AMOUNT_TOLERANCE_PCT', '0.0000'),
        'time_window_minutes'   => (int) env('FINTECH_RECONCILIATION_TIME_WINDOW_MINUTES', 0),
        // Severity classification for cases created by ReconciliationService::run().
        // Values are lowercase (schema CHECK constraint). Result = the highest of the
        // case-type rule, the run-type floor and the amount-threshold escalation.
        // Amount thresholds are decimal STRINGS compared with BCMath (no floats); the
        // compared value is the absolute difference of the discrepancy.
        //
        // Amount normalization (raw units of different assets are never compared with
        // the default thresholds). In order:
        //   1. asset_thresholds.<ASSET_CODE> = ['high' => '..', 'critical' => '..'] is
        //      compared with the raw amount in that asset's own units.
        //      (amount_thresholds.assets.<ASSET_CODE> is a legacy alias, same meaning.)
        //   2. Else amount_thresholds.default is a USD value. The amount is converted with
        //      a trustworthy USD rate: asset USD (identity), or a stablecoin whose
        //      currencies.conversion_rate (fallback rate_to_base) is inside usd_rate.peg_band_*
        //      and whose currencies.updated_at is newer than usd_rate.max_age_hours.
        //   3. Else FAIL SAFE: the amount is not compared. The case-type/run-type severity
        //      is bumped one level (low->medium, medium->high, capped at high; with default=high the
        //      cap still matters: it keeps this path from auto-escalating to critical), the case
        //      evidence records reason 'unnormalized_amount', and a warning is logged.
        // Other assets (BTC, ETH, fiat other than USD) need an asset_thresholds entry to
        // be escalated by amount; their stored base rate has no verified USD direction.
        // Each case stores evidence.severity_normalization (method, rate, rate source,
        // rate timestamp, normalized amount) when an amount was evaluated.
        'severity' => [
            // Severity for any case type without a by_case_type rule. Owner decision (Phase 1b):
            // 'high'. Env-overridable; an invalid value falls back to 'high' in the classifier.
            // KEY PATH: this is the only home of the setting. fintech.governance.reconciliation.severity.default
            // does not exist and nothing reads it; do not add a parallel path.
            'default'      => env('FINTECH_RECONCILIATION_SEVERITY_DEFAULT', 'high'),
            'by_case_type' => [
                'MISSING_INTERNAL'   => 'medium',
                'MISSING_EXTERNAL'   => 'medium',
                'AMOUNT_MISMATCH'    => 'medium',
                'STATUS_MISMATCH'    => 'medium',
                'UNMATCHED_DEPOSIT'  => 'medium',
                'FEE_DISCREPANCY'    => 'medium',
                'ASSET_MISMATCH'     => 'high',
                'DUPLICATE_DETECTED' => 'high',
                'DELAYED_SETTLEMENT' => 'low',
                'wallet_ledger_drift' => 'critical',
                'trial_balance_break' => 'critical',
                'duplicate_posting'   => 'high',
                // Guest-order reconciliation (Part C). Raised only: customer funds out of sync with the
                // order state. Every other guest case type uses 'default' (high). OWNER DECISION to review.
                'guest_completed_without_payout' => 'critical',
                'guest_payout_without_order'     => 'critical',
            ],
            // Floor applied to every case of a run of this type. WALLET_BALANCE and LEDGER_INTEGRITY
            // are additionally hard-floored at 'high' in SeverityClassifier: config may raise these
            // (e.g. 'critical') but a lower value is clamped up to 'high'.
            'by_run_type' => [
                'WALLET_BALANCE'   => 'high',
                'LEDGER_INTEGRITY' => 'high',
            ],
            // USD values (see normalization above).
            'amount_thresholds' => [
                'default' => ['high' => '1000', 'critical' => '10000'],
                'assets'  => [],
            ],
            // Per-asset overrides in the asset's own units, as decimal STRINGS (no floats). Take
            // precedence over USD normalization for that asset. Examples:
            //   'BTC'  => ['high' => '0.5',    'critical' => '2'],
            //   'ETH'  => ['high' => '10',     'critical' => '50'],
            //   'EURC' => ['high' => '900',    'critical' => '9000'],  // currency-specific, no rate needed
            // Any of 'medium' / 'high' / 'critical' may be given. Code-only; no env variable.
            'asset_thresholds' => [],
            'usd_rate' => [
                'max_age_hours' => (int) env('FINTECH_RECONCILIATION_USD_RATE_MAX_AGE_HOURS', 720),
                'peg_band_min'  => '0.90',
                'peg_band_max'  => '1.10',
            ],
            // DELAYED_SETTLEMENT: low until this age, medium afterwards.
            'delayed_settlement' => ['medium_after_minutes' => 60],
        ],
    ],

    // Risk monitoring foundation (shadow / detect-only). docs/fintech/RISK_MONITORING_ARCHITECTURE.md.
    // It observes and records. It never blocks, delays, rejects, holds, cancels or adds a step to a
    // guest or user transaction, and never calls a provider or touches money. Disabled by default.
    // No legal conclusion is made here. Every threshold is null (rule inert) or marked PLACEHOLDER:
    // "needs legal/compliance review". No sanctions list, country list or regulatory value ships.
    'monitoring' => [
        'enabled' => (bool) env('FINTECH_MONITORING_ENABLED', false),
        // Only 'shadow' is implemented. Any other value is treated as shadow and a warning is logged.
        'mode' => env('FINTECH_MONITORING_MODE', 'shadow'),
        'queue' => env('FINTECH_MONITORING_QUEUE', 'monitoring'),
        // Write evaluations that did not trigger (volume warning). Triggered and 'unnormalized' results are always written.
        'persist_clean' => (bool) env('FINTECH_MONITORING_PERSIST_CLEAN', false),
        // Idempotency bucket: one evaluation per (subject, rule, version, bucket). PLACEHOLDER.
        'window_seconds' => 3600,
        // Optional override of the HMAC key used for address and ip-bucket hashes. Default: derived from APP_KEY.
        'hash_key' => env('FINTECH_MONITORING_HASH_KEY'),
        // Rule toggles default to on-when-enabled. A null threshold makes a rule inert (evaluates nothing).
        // Severities and every threshold below are PLACEHOLDER: needs legal/compliance review.
        'rules' => [
            'MON-PLIM-001'   => ['enabled' => true, 'severity' => 'medium', 'threshold_pct' => null],
            'MON-VEL-001'    => ['enabled' => true, 'severity' => 'medium', 'max_orders' => null, 'window_minutes' => null],
            'MON-ADDR-001'   => ['enabled' => true, 'severity' => 'medium', 'max_orders' => null],
            'MON-CANCEL-001' => ['enabled' => true, 'severity' => 'medium', 'max_cancelled' => null, 'window_minutes' => null],
            'MON-STALL-001'  => ['enabled' => true, 'severity' => 'medium', 'sla_minutes' => null],
            'MON-JUR-001'    => ['enabled' => true, 'severity' => 'high'],
            'MON-SCR-001'    => ['enabled' => true, 'severity' => 'high', 'error_severity' => 'low'],
        ],
        // Jurisdiction policy. EMPTY by default: needs legal/compliance review. Shape: ['<ISO2>' => 'allow'|'review'|'deny'].
        // 'deny' means "flag for review" in monitoring. It never blocks anything.
        'jurisdiction' => ['policy' => []],
        // Sanctions screening. 'null' = not screened, no network call. No vendor is chosen; no list ships.
        'sanctions' => ['provider' => 'null'],
        'cases' => [
            // A triggered result at or above this severity opens (or joins) a case. PLACEHOLDER.
            'open_at_severity' => 'high',
            // Case SLA hours by severity. null = no SLA set. PLACEHOLDER.
            'sla_hours' => ['low' => null, 'medium' => null, 'high' => null, 'critical' => null],
        ],
        // null = never purge; no purge job ships. PLACEHOLDER: needs legal/compliance review.
        'retention_days' => ['evaluations' => null, 'cases' => null, 'audit' => null],
    ],
    // Configurable compliance integrations (registry). docs/fintech/COMPLIANCE_INTEGRATIONS.md.
    // Wiring points only. No vendor is chosen, no list, threshold, jurisdiction rule or retention period
    // ships, nothing here makes an outbound call and nothing here is a legal conclusion or a claim of
    // compliance. Every value is null / empty / disabled until qualified compliance/legal approval:
    // provider selection, applicable sanctions lists, thresholds, jurisdiction rules, retention periods.
    'compliance' => [
        // Fail-closed pause gate (ScreeningGate). FALSE (default) = nothing changes anywhere.
        // Even when TRUE it only acts for products listed in sanctions.required_products (EMPTY by default).
        'fail_closed' => [
            'enabled' => (bool) env('FINTECH_COMPLIANCE_FAIL_CLOSED_ENABLED', false),
            // A driver answer slower than this counts as "unavailable" (pause). null = no elapsed-time check.
            'timeout_seconds' => null,
        ],
        // Sanctions screening. The driver binding is the existing monitoring seam; it is not duplicated.
        'sanctions' => [
            'provider_key_source' => 'fintech.monitoring.sanctions.provider',
            'driver_binding' => \App\Domain\Monitoring\Screening\SanctionsScreeningInterface::class,
            // Applicable sanctions list source. null = none chosen. Needs qualified compliance/legal approval.
            'list_source' => null,
            // Product keys for which screening is treated as legally required (decided by counsel, not by
            // engineering). EMPTY = no product is gated. Known keys: 'guest_order' (the only wired one).
            'required_products' => [],
        ],
        // AML monitoring reuses the MON-* rules; thresholds stay null (inert) until approved.
        'aml' => ['rules_source' => 'fintech.monitoring.rules'],
        // Fraud detection: vendor adapter seam, null driver, no outbound call.
        'fraud' => [
            'provider' => 'null',
            'rule_toggles' => [],
        ],
        // Jurisdiction restrictions: the policy reader is the existing monitoring JurisdictionPolicy
        // (fintech.monitoring.jurisdiction.policy, EMPTY). Per-country, per-product allow/deny/review stays empty.
        'jurisdiction' => [
            'policy_source' => 'fintech.monitoring.jurisdiction.policy',
            'per_product_policy' => [],
            'geo_provider' => 'null',
        ],
        // Suspicious-activity escalation routes into existing human workflows. External reporting is a
        // human procedure defined by counsel; no code files any report.
        'escalation' => [
            'routes' => ['guest_order' => 'guest_manual_review', 'monitoring' => 'monitoring_cases'],
            'external_reporting' => 'HUMAN_PROCEDURE_DEFINED_BY_COUNSEL',
        ],
        // IP / geolocation privacy. Defaults are the privacy-protective choice and are an OWNER DECISION to confirm.
        'privacy' => [
            'store_raw_ip' => false,
            // null = derive the keyed hash from APP_KEY (HKDF, same scheme as monitoring SubjectHasher).
            'ip_hash_key' => env('FINTECH_COMPLIANCE_IP_HASH_KEY'),
            'geo_precision' => 'country',
            'ip_retention_days' => null,
        ],
        // Retention. null = no period decided (needs qualified legal approval). No purge job ships.
        'retention' => [
            'days' => [
                'screening_results' => null,
                'fraud_signals' => null,
                'ip_data' => null,
                'compliance_cases' => null,
                'audit' => null,
            ],
            'legal_hold' => ['enabled' => false, 'refs' => []],
        ],
        // Readiness only (fintech:compliance-integrations-status): which integrations must leave the null
        // driver before the owner considers the compliance posture ready. It is not a statement of what
        // any law requires.
        'readiness_required' => [
            'sanctions_screening' => true,
            'aml_monitoring' => true,
            'fraud_detection' => true,
            'jurisdiction_restrictions' => true,
            'geolocation' => true,
            'suspicious_activity_escalation' => true,
            'ip_geolocation_privacy' => true,
            'retention' => true,
        ],
    ],

    // Double-entry ledger (FE-M02). Everything here is PROPOSED and pending owner,
    // accountant (G1/Q32) and independent review (G2). No live flow reads this block.
    // Production activation additionally needs business/regulatory approval of the company
    // and the FE-M09a governance gate.
    'ledger' => [
        // Shadow capability. The posting service (Part 2) refuses to post while false.
        'enabled' => (bool) env('FINTECH_LEDGER_ENABLED', false),

        // INV-GATE-1. Must stay false until governance is enforced and signed off (M09a).
        'authoritative' => (bool) env('FINTECH_LEDGER_AUTHORITATIVE', false),

        // Max decimal places accepted for a v2 posting. ledger_postings stores 18 after the
        // widening migration; keep 8 until that migration is approved outside the test DB.
        'amount_scale' => (int) env('FINTECH_LEDGER_AMOUNT_SCALE', 8),

        'require_approver' => (bool) env('FINTECH_LEDGER_REQUIRE_APPROVER', true),
        'allow_manual_kinds' => (bool) env('FINTECH_LEDGER_ALLOW_MANUAL_KINDS', false),
        'auto_create_periods' => false,
        'max_backdate_days' => 31,
        'max_lines' => 100,
        // PROPOSED source transaction reference types: type => table (null = manual type, no
        // table to check). Guest Exchange types are deliberately absent. Needs owner review.
        'reference_types' => [
            'deposit_request'    => 'deposit_requests',
            'withdraw_request'   => 'withdraw_requests',
            'order'              => 'orders',
            'provider_execution' => 'provider_executions',
            'opening_balance'    => null,
            'asset_reclass'      => null,
            'adjustment'         => null,
            'fx_conversion'      => null,
            'ledger_period'      => null,
        ],

        // PROPOSED chart of accounts. Synced into ledger_account_types and
        // ledger_account_mappings as enabled=false, status=PROPOSED. A human enables rows
        // after accounting review; nothing here enables anything.
        'chart_of_accounts' => [
            // code => [class, normal side, allowed owner types, allow_negative default]
            'types' => [
                'CASH'                => ['ASSET', 'D', ['platform'], false],
                'BANK'                => ['ASSET', 'D', ['platform', 'treasury'], false],
                'CUSTODY'             => ['ASSET', 'D', ['platform', 'treasury'], false],
                'USER_LIABILITY'      => ['LIABILITY', 'C', ['user'], false],
                'PROVIDER_RECEIVABLE' => ['ASSET', 'D', ['provider'], true],
                'PROVIDER_PAYABLE'    => ['LIABILITY', 'C', ['provider'], true],
                'CLEARING'            => ['ASSET', 'D', ['platform'], true],
                'SUSPENSE'            => ['LIABILITY', 'C', ['platform'], true],
                'FEE_REVENUE'         => ['REVENUE', 'C', ['platform'], false],
                'NETWORK_FEE_EXPENSE' => ['EXPENSE', 'D', ['platform'], false],
                'FX_GAIN'             => ['REVENUE', 'C', ['platform'], false],
                'FX_LOSS'             => ['EXPENSE', 'D', ['platform'], false],
                'OPERATIONAL_EXPENSE' => ['EXPENSE', 'D', ['platform'], false],
                'FX_CLEARING'         => ['ASSET', 'D', ['platform'], true],
                'ROUNDING_ADJUSTMENT' => ['EXPENSE', 'D', ['platform'], false],
                'FUNDS_IN_TRANSIT'    => ['ASSET', 'D', ['platform', 'provider'], false],
                'OPENING_BALANCE_EQUITY' => ['EQUITY', 'C', ['platform'], false],
            ],

            // [event_type, leg_role, side, account_type_code, owner_scope]
            'mappings' => [
                ['deposit_confirmed',     'customer', 'C', 'USER_LIABILITY',      'user'],
                ['deposit_confirmed',     'treasury', 'D', 'CUSTODY',             'platform'],
                ['withdrawal_completed',  'customer', 'D', 'USER_LIABILITY',      'user'],
                ['withdrawal_completed',  'treasury', 'C', 'CUSTODY',             'platform'],
                ['fee_charged',           'customer', 'D', 'USER_LIABILITY',      'user'],
                ['fee_charged',           'fee',      'C', 'FEE_REVENUE',         'platform'],
                ['network_fee_paid',      'expense',  'D', 'NETWORK_FEE_EXPENSE', 'platform'],
                ['network_fee_paid',      'treasury', 'C', 'CUSTODY',             'platform'],
            ],
        ],
    ],

    // Guest Exchange (protected feature). Only the LEGACY create endpoint (POST guest/exchange, which
    // requires an ID number and document) is deprecated. guest/orders is the canonical guest API and is
    // never affected by these settings. See docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md.
    'guest' => [
        'legacy_exchange' => [
            // Retirement switch. TRUE (default) = legacy create works exactly as before.
            // FALSE = POST guest/exchange answers 410 Gone before validation. Owner-approved step only,
            // after the sunset window. Status/read routes for existing references are never affected.
            'enabled'   => (bool) env('GUEST_LEGACY_EXCHANGE_ENABLED', true),
            // Sunset header value (any date string Carbon can parse). Default is the owner's PROPOSED
            // date (8 March 2027); it only makes the Sunset header appear. Set the env var to an empty
            // string to remove the header.
            'sunset_at' => env('GUEST_LEGACY_EXCHANGE_SUNSET_AT', '2027-03-08T00:00:00Z'),
            // OPTIONAL automatic retirement. FALSE (default) = nothing changes. TRUE = once now >= sunset_at
            // the legacy create answers 410 exactly like the switch-off path. Flipping this or `enabled` is
            // the "stop new document collection" step: an owner decision after the readiness gate
            // (php artisan fintech:guest-legacy-exchange-readiness) passes.
            'retire_after_sunset' => (bool) env('GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET', false),
            // Readiness gate inputs (no legal or traffic value is invented here).
            'readiness' => [
                'window_days' => (int) env('GUEST_LEGACY_EXCHANGE_READINESS_WINDOW_DAYS', 30),
                // Path of a production log export the command may read. Empty = production usage cannot be
                // verified from local data (NEEDS_OWNER).
                'production_log_path' => env('GUEST_LEGACY_EXCHANGE_PRODUCTION_LOG_PATH', ''),
                // Owner attestation references (free text, e.g. a ticket id). Empty = NEEDS_OWNER.
                'consumer_notification_ref' => env('GUEST_LEGACY_EXCHANGE_CONSUMER_NOTIFICATION_REF', ''),
                'wants_account_decision_ref' => env('GUEST_LEGACY_EXCHANGE_WANTS_ACCOUNT_DECISION_REF', ''),
            ],
        ],
        // Legacy identity-document data governance (tooling only). Every legal value is null/empty until
        // qualified counsel approves it. See docs/fintech/GUEST_IDENTITY_DOCUMENTS_GOVERNANCE.md.
        'identity_documents' => [
            // Master switch for mutating tools (encrypt/purge --execute). Default false.
            'tools_enabled' => (bool) env('GUEST_IDENTITY_DOCUMENTS_TOOLS_ENABLED', false),
            // Retention in days. null = undecided (purge refuses). Value needs qualified legal approval.
            'retention_days' => env('GUEST_IDENTITY_DOCUMENTS_RETENTION_DAYS') !== null && env('GUEST_IDENTITY_DOCUMENTS_RETENTION_DAYS') !== ''
                ? (int) env('GUEST_IDENTITY_DOCUMENTS_RETENTION_DAYS') : null,
            // Per-jurisdiction retention placeholders (ISO country => days). Empty until counsel decides.
            'retention_by_jurisdiction' => [],
            // Legal holds: exact storage paths or guest_exchanges ids that must never be deleted.
            'legal_holds' => ['paths' => [], 'guest_exchange_ids' => []],
            // Identifier of the key used for per-file encryption. The key itself is managed by the owner.
            'encryption_key_id' => env('GUEST_IDENTITY_DOCUMENTS_ENCRYPTION_KEY_ID'),
            // Dedicated key material (base64:...), supplied by the owner/security team. Never generated or
            // printed by this codebase. null = the encrypt tool refuses to execute.
            'encryption_key' => env('GUEST_IDENTITY_DOCUMENTS_ENCRYPTION_KEY'),
            // FALSE (default) = current access control unchanged. TRUE = serving these documents requires the
            // view-guest-identity-documents permission (compliance_officer / super_admin only). Owner decision.
            'restrict_access' => (bool) env('GUEST_IDENTITY_DOCUMENTS_RESTRICT_ACCESS', false),
            'access_permission' => 'view-guest-identity-documents',
            'disk' => 'local',
            'directories' => ['guest-kyc', 'guest-proofs'],
            'report_dir' => 'reports',
        ],
        // Pending-verification / manual-review state for guest orders that cannot get a deposit address.
        // FALSE (default) = behaviour is byte-for-byte unchanged. TRUE = such orders are flagged with a reason
        // code, the API says "do not send funds" and never shows deposit instructions, late deposits on
        // cancelled guest orders open a refund_required reconciliation case (no automatic payout).
        // Owner-controlled switch; see docs/fintech/GUEST_MANUAL_REVIEW_AND_RECONCILIATION.md.
        'manual_review' => [
            'enabled' => (bool) env('GUEST_MANUAL_REVIEW_ENABLED', false),
            // Operator case workflow (sign-off B). Targets are PROPOSED initial values: OWNER DECISION to confirm.
            'sla' => [
                'initial_review_minutes' => (int) env('GUEST_MANUAL_REVIEW_INITIAL_REVIEW_MINUTES', 60),
                'resolution_minutes' => (int) env('GUEST_MANUAL_REVIEW_RESOLUTION_MINUTES', 1440),
            ],
            // Separation of duties. TRUE (default) = one person may not hold two roles on the same case.
            'sod' => [
                'strict' => (bool) env('GUEST_MANUAL_REVIEW_SOD_STRICT', true),
            ],
            // Minimum staffed people per role before the owner should enable the flag (readiness check only).
            'readiness' => [
                'min_per_role' => [
                    'operations_reviewer' => 2,
                    'finance_approver' => 2,
                    'compliance_officer' => 1,
                ],
                // Owner attestations. Empty = NEEDS_OWNER. Nothing here is invented by engineering: put a
                // document or ticket reference (not a yes/no) once the owner has the real approval.
                'tests_attestation' => env('GUEST_MANUAL_REVIEW_TESTS_ATTESTATION', ''),
                'notification_channel' => env('GUEST_MANUAL_REVIEW_NOTIFY_CHANNEL', ''),
                'refund_policy_ref' => env('GUEST_MANUAL_REVIEW_REFUND_POLICY_REF', ''),
                'legal_review_ref' => env('GUEST_MANUAL_REVIEW_LEGAL_REVIEW_REF', ''),
            ],
            // Fraction of an SLA window after which a case is reported as "at risk" (report only, no action).
            'sla_at_risk_ratio' => 0.8,
        ],
        // Guest-order reconciliation (Part C). Detection only, never auto-corrects. It runs only when
        // fintech.reconciliation.enabled is true (there is no second flag). Guest orders are read by order
        // uuid, user_id stays NULL. SLA values below are PROPOSED defaults: OWNER DECISION to confirm.
        'reconciliation' => [
            // Only orders created within this many days are examined by one run.
            'lookback_days' => (int) env('GUEST_RECONCILIATION_LOOKBACK_DAYS', 30),
            // Confirmed deposit but order still awaiting_deposit / deposit_detected after this long.
            'deposit_not_progressed_minutes' => (int) env('GUEST_RECONCILIATION_DEPOSIT_MINUTES', 30),
            // Completed order without any payout, or payout still not verified, after this long.
            'payout_grace_minutes' => (int) env('GUEST_RECONCILIATION_PAYOUT_MINUTES', 30),
            // In-flight order (anything past awaiting_deposit, not terminal) with no update for this long.
            'stalled_order_minutes' => (int) env('GUEST_RECONCILIATION_STALLED_MINUTES', 180),
            // Manual-review order (Part B fields) still unresolved after this long.
            'manual_review_sla_minutes' => (int) env('GUEST_RECONCILIATION_MANUAL_REVIEW_MINUTES', 60),
        ],
    ],
    // AGIO financial investigation integration (FE-M11). Shadow-only: while enabled is false
    // every route under /api/internal/investigation/v1/ that FE-M11 added answers 503.
    // Read-only by construction (GET routes only, no DB credential for the Python service).
    // Production activation requires business/regulatory approval (owner decision).
    'investigation' => [
        'enabled'          => (bool) env('FINTECH_INVESTIGATION_ENABLED', false),
        'ability'          => 'service:investigation:read',
        'service_email'    => env('FINTECH_INVESTIGATION_SERVICE_EMAIL', 'service-investigation-read@internal.agio'),
        // Token lifetime in days when the issue command is run without --expires-days.
        'token_ttl_days'   => (int) env('FINTECH_INVESTIGATION_TOKEN_TTL_DAYS', 30),
        'max_token_ttl_days' => 365,
        'rate_limit_per_minute' => (int) env('FINTECH_INVESTIGATION_RATE_LIMIT', 300),
        'default_page_size' => 50,
        'max_page_size'    => 200,
        // Key material for opaque identifiers. Falls back to the application key. Rotating it
        // changes every opaque id (documented in docs/fintech/investigation/README.md).
        'opaque_id_key'    => env('FINTECH_INVESTIGATION_ID_KEY'),
    ],
];
