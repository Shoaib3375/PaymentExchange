<?php
/**
 * FE-M11.3 — Event contract for the agio-investigation consumer (shadow-only, additive).
 *
 * This file is DESCRIPTIVE configuration. Nothing in the application reads it at runtime
 * yet: OutboxPublisherService, PublishOutboxEvents and config/rabbitmq.php are unchanged.
 * The dedicated queue below is NOT declared by any code path in this repository; it is a
 * contract for the broker operator / consumer to create when the owner enables it.
 *
 * Contract document: docs/fintech/investigation/EVENT_CONTRACTS.md
 *
 * Per event type:
 *   emitted:   true  = an outbox writer exists today; false = registered in
 *              config/outbox_schemas.php but no emitter yet (nothing will arrive).
 *   envelope:  'factory' = built by OutboxEventFactory (event_id, event_type, event_version,
 *              occurred_at, producer, correlation_id, causation_id, entity{type,id}, data).
 *              'legacy_raw' = the outbox row payload is a bare data array without the
 *              envelope fields. It is NOT consumable by an envelope-validating consumer
 *              until the writer is normalised (documented gap, not fixed here).
 *   guest_filter: consumer must drop the message when this data key is null (guest orders).
 *
 * Guest Exchange events are excluded: consumers drop order.* messages with a null
 * data.user_id, and no guest-specific event type is bound.
 */
return [
    'enabled' => (bool) env('FINTECH_INVESTIGATION_EVENTS_ENABLED', false),

    'schema_version' => '1.0',
    'delivery'       => 'at-least-once',
    'dedupe_key'     => 'event_id',

    // Dedicated consumer queue. The existing 'agio.investigation' queue (bound to '#') is untouched.
    'queue'       => env('FINTECH_INVESTIGATION_EVENTS_QUEUE', 'agio.investigation.events.v1'),
    'exchange'    => 'agio.events',
    'dead_letter_exchange' => 'agio.dlx',
    'queue_arguments' => [
        'x-dead-letter-exchange' => 'agio.dlx',
    ],

    'event_types' => [
        'order.created' => [
            'emitted' => true, 'envelope' => 'factory', 'entity_type' => 'order', 'guest_filter' => 'user_id',
        ],
        'order.status_changed' => [
            'emitted' => true, 'envelope' => 'factory', 'entity_type' => 'order', 'guest_filter' => 'user_id',
        ],
        'withdrawal.submitted' => [
            'emitted' => true, 'envelope' => 'factory', 'entity_type' => 'withdraw_request', 'guest_filter' => null,
        ],
        'withdrawal.approved' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'withdraw_request', 'guest_filter' => null,
        ],
        'withdrawal.rejected' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'withdraw_request', 'guest_filter' => null,
        ],
        'risk_case.opened' => [
            'emitted' => true, 'envelope' => 'factory', 'entity_type' => 'risk_case', 'guest_filter' => null,
        ],
        'reconciliation.run.completed' => [
            'emitted' => true, 'envelope' => 'legacy_raw', 'entity_type' => 'reconciliation_run', 'guest_filter' => null,
        ],
        'reconciliation.case.critical' => [
            'emitted' => true, 'envelope' => 'legacy_raw', 'entity_type' => 'reconciliation_case', 'guest_filter' => null,
        ],
        'reconciliation.case_opened' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'reconciliation_case', 'guest_filter' => null,
        ],
        'workflow.dead_lettered' => [
            'emitted' => true, 'envelope' => 'legacy_raw', 'entity_type' => 'workflow', 'guest_filter' => null,
        ],
        'system.dead_letter_detected' => [
            'emitted' => true, 'envelope' => 'legacy_raw', 'entity_type' => 'outbox_event', 'guest_filter' => null,
        ],
        'ledger.journal.posted' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'journal_entry', 'guest_filter' => null,
        ],
        'ledger.journal.reversed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'journal_entry', 'guest_filter' => null,
        ],
        'ledger.journal.adjusted' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'journal_entry', 'guest_filter' => null,
        ],
        'ledger.period.closed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'accounting_period', 'guest_filter' => null,
        ],
        'wallet.hold_placed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'wallet_hold', 'guest_filter' => null,
        ],
        'wallet.hold_released' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'wallet_hold', 'guest_filter' => null,
        ],
        'wallet.hold_consumed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'wallet_hold', 'guest_filter' => null,
        ],
        'wallet.balance_changed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'wallet', 'guest_filter' => null,
        ],
        'provider.execution.status_changed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'provider_execution', 'guest_filter' => 'user_id',
        ],
        'webhook.received' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'webhook_event', 'guest_filter' => null,
        ],
        'webhook.rejected' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'webhook_event', 'guest_filter' => null,
        ],
        'adjustment.requested' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'adjustment', 'guest_filter' => null,
        ],
        'adjustment.approved' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'adjustment', 'guest_filter' => null,
        ],
        'config.changed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'config', 'guest_filter' => null,
        ],
        'permission.changed' => [
            'emitted' => false, 'envelope' => 'factory', 'entity_type' => 'permission', 'guest_filter' => null,
        ],
    ],

    // Deliberately not published to the investigation queue (personal data, no rule needs them).
    'excluded_event_types' => [
        'user.login.succeeded', 'user.login.failed', 'kyc.approved', 'kyc.rejected',
        'deposit.detected', 'deposit.confirmed', 'deposit.mismatch', 'payout.verified',
    ],
];
