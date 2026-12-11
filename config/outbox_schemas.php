<?php

/**
 * FE-M07 §8 — Outbox event schema registry.
 *
 * Maps event_type => schema metadata consumed by EventSchemaRegistry.
 *
 * Fields per entry:
 *   current_version:     The authoritative version for newly emitted events.
 *   compatible_versions: Versions that consumers MUST accept (backward-compat window).
 *   description:         Human-readable note on what the event represents.
 *
 * Governed by FINTECH_IMPLEMENTATION_ROADMAP.md §6 (schema versioning).
 * Adding a version here is the ONLY way to make a consumer accept it.
 * Removing a version from compatible_versions is a BREAKING CHANGE — coordinate
 * with all consumers before doing so.
 */

return [

    // ── Order events ──────────────────────────────────────────────────────
    'order.created' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A new exchange order was created.',
    ],

    'order.status_changed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An order transitioned to a new lifecycle status.',
    ],

    // ── Shadow risk monitoring (detect-only; emitted for non-guest subjects only) ──
    'monitoring.case.opened' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A shadow monitoring case was opened for a non-guest subject. Review signal only; nothing acts on it.',
    ],
    'monitoring.case.escalated' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A reviewer escalated a shadow monitoring case for a non-guest subject. Recorded only.',
    ],

    // ── Withdrawal events ─────────────────────────────────────────────────
    'withdrawal.submitted' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A withdrawal was submitted by the user.',
    ],

    'withdrawal.approved' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An admin approved a pending withdrawal.',
    ],

    'withdrawal.rejected' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An admin rejected a pending withdrawal.',
    ],

    'withdrawal_hold.expiry_alert' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A withdrawal hold is near expiry, or expired on a still-pending withdrawal (alert only; no financial action).',
    ],

    // Phase 2B-2 (O5): monitoring hook of fintech:wallet-ledger-compare. Emitted once per NEW
    // wallet_ledger_drift case (not on re-runs). Alert only; nothing is corrected.
    'wallet.ledger_drift_detected' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'The operational wallet balance differs from the ledger balance of its customer account; a wallet_ledger_drift reconciliation case was opened (alert only, no correction).',
        'required_fields'     => ['case_id', 'wallet_id', 'currency', 'operational', 'ledger', 'difference'],
    ],

    // ── KYC events ────────────────────────────────────────────────────────
    'kyc.approved' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A user KYC submission was approved.',
    ],

    'kyc.rejected' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A user KYC submission was rejected.',
    ],

    // ── Risk events ───────────────────────────────────────────────────────
    'risk_case.opened' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A risk/screening case was opened for a subject.',
    ],

    // ── User / auth events ────────────────────────────────────────────────
    'user.login.succeeded' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A user successfully authenticated.',
    ],

    'user.login.failed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A user authentication attempt failed.',
    ],

    // ── Deposit events (factory exists; no callers yet) ───────────────────
    'deposit.detected' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An inbound blockchain deposit was detected.',
    ],

    'deposit.confirmed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An inbound deposit reached the required confirmation depth.',
    ],

    'deposit.mismatch' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A detected deposit amount did not match the expected order amount.',
    ],

    // ── Payout events (factory exists; no callers yet) ────────────────────
    'payout.verified' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A provider payout was verified as settled.',
    ],

    // ── Ledger events (shadow-only behind flag) ───────────────────────────
    'ledger.journal.posted' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A ledger journal entry was posted.',
    ],

    'ledger.journal.reversed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A ledger journal entry was reversed.',
    ],

    'ledger.journal.adjusted' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A ledger journal entry was adjusted.',
    ],

    'ledger.period.closed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An accounting period was closed.',
    ],

    // ── Workflow events ───────────────────────────────────────────────────
    'workflow.dead_lettered' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A workflow step was moved to dead-letter after exhausting retries.',
    ],

    // ── System / infrastructure events ────────────────────────────────────
    'system.dead_letter_detected' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An outbox event reached DEAD status (poison message marker).',
    ],

    // ── FE-M07 future events (registered now; emitter wiring in later steps) ─
    'wallet.hold_placed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A hold was placed on a wallet balance.',
    ],

    'wallet.hold_released' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A previously placed wallet hold was released.',
    ],

    'wallet.hold_consumed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A wallet hold was consumed (converted to a debit).',
    ],

    'wallet.balance_changed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A wallet balance changed as a result of a transaction.',
    ],

    'provider.execution.status_changed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A provider execution (swap/payout) changed status.',
    ],

    'webhook.received' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An inbound webhook was received and validated.',
    ],

    'webhook.rejected' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'An inbound webhook was rejected (signature/IP/replay check failed).',
    ],

    'reconciliation.case_opened' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A reconciliation discrepancy case was opened.',
    ],

    'adjustment.requested' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A manual balance adjustment was requested.',
    ],

    'adjustment.approved' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A manual balance adjustment was approved.',
    ],

    // ── FE-M11.3: events already written to the outbox but previously unregistered ─
    'reconciliation.run.completed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A reconciliation run finished (counts only).',
    ],
    'reconciliation.case.critical' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A critical-severity reconciliation case was opened.',
    ],
    'config.changed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A system configuration value was changed.',
    ],

    'permission.changed' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A user or role permission was changed.',
    ],

];
