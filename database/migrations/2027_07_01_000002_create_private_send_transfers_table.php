<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AGIO Private Send: transfers. Additive, idempotent, PostgreSQL only.
 * Recipient, refund and pay-in addresses and on-chain hashes are stored encrypted (_enc, written through the
 * PrivateSendEncrypted cast). Lookup uses keyed hashes plus last4. No money is held: nothing here posts to a ledger.
 * One transfer per quote (UNIQUE quote_id) is the idempotency guard. down() refuses to run while rows exist.
 */
return new class extends Migration
{
    private const STATES = [
        'create_requested', 'create_unknown', 'create_failed', 'awaiting_deposit', 'expired',
        'deposit_detected', 'processing', 'provider_review', 'payout_pending', 'completed',
        'failed', 'refund_pending', 'refunded', 'abandoned',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $states = "'".implode("','", self::STATES)."'";
        $needsProviderId = "'awaiting_deposit','expired','deposit_detected','processing','provider_review','payout_pending','completed','failed','refund_pending','refunded','abandoned'";
        $pollable = "'awaiting_deposit','expired','deposit_detected','processing','provider_review','payout_pending','failed','refund_pending'";

        DB::unprepared(<<<SQL
CREATE TABLE IF NOT EXISTS private_send_transfers (
    id                        bigserial      PRIMARY KEY,
    uuid                      uuid           NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    quote_id                  bigint         NOT NULL UNIQUE REFERENCES private_send_quotes (id) ON DELETE RESTRICT,
    user_id                   bigint         NULL REFERENCES users (id) ON DELETE RESTRICT,
    access_token_hash         char(64)       NULL,
    provider                  varchar(32)    NOT NULL,
    provider_mode             varchar(8)     NOT NULL,
    provider_transfer_id      varchar(64)    NULL,
    client_reference          uuid           NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    asset_code                varchar(32)    NOT NULL,
    network_code              varchar(32)    NOT NULL,
    provider_ticker           varchar(32)    NOT NULL,
    provider_network          varchar(32)    NOT NULL,
    receive_amount            numeric(38,18) NOT NULL,
    deposit_amount            numeric(38,18) NOT NULL,
    provider_deposit_amount   numeric(38,18) NULL,
    provider_receive_amount   numeric(38,18) NULL,
    fee_percent               numeric(12,6)  NOT NULL,
    recipient_address_enc     text           NOT NULL,
    recipient_extra_id_enc    text           NULL,
    recipient_hash            char(64)       NOT NULL,
    recipient_last4           varchar(4)     NOT NULL,
    refund_address_enc        text           NULL,
    refund_extra_id_enc       text           NULL,
    refund_hash               char(64)       NULL,
    payin_address_enc         text           NULL,
    payin_extra_id_enc        text           NULL,
    payin_address_hash        char(64)       NULL,
    payin_txid_enc            text           NULL,
    payout_txid_enc           text           NULL,
    refund_txid_enc           text           NULL,
    amount_received_observed  numeric(38,18) NULL,
    amount_paid_out_observed  numeric(38,18) NULL,
    state                     varchar(24)    NOT NULL,
    state_changed_at          timestamptz    NOT NULL DEFAULT now(),
    provider_status_raw       varchar(32)    NULL,
    create_attempted_at       timestamptz    NULL,
    create_completed_at       timestamptz    NULL,
    deposit_deadline_at       timestamptz    NULL,
    jurisdiction_country      char(2)        NULL,
    compliance_decision       varchar(24)    NOT NULL,
    compliance_driver         varchar(32)    NOT NULL,
    compliance_ref            varchar(64)    NULL,
    compliance_checked_at     timestamptz    NOT NULL,
    request_fingerprint       char(64)       NOT NULL,
    ip_bucket_hash            char(64)       NULL,
    next_sync_at              timestamptz    NULL,
    sync_locked_until         timestamptz    NULL,
    sync_error_count          integer        NOT NULL DEFAULT 0,
    last_synced_at            timestamptz    NULL,
    last_sync_error_kind      varchar(32)    NULL,
    needs_review              boolean        NOT NULL DEFAULT false,
    completed_at              timestamptz    NULL,
    created_at                timestamptz    NOT NULL DEFAULT now(),
    updated_at                timestamptz    NOT NULL DEFAULT now(),
    CONSTRAINT chk_ps_transfers_state CHECK (state IN ({$states})),
    CONSTRAINT chk_ps_transfers_mode CHECK (provider_mode IN ('mock','sandbox','live')),
    CONSTRAINT chk_ps_transfers_owner CHECK ((user_id IS NOT NULL) <> (access_token_hash IS NOT NULL)),
    CONSTRAINT chk_ps_transfers_receive CHECK (receive_amount > 0),
    CONSTRAINT chk_ps_transfers_deposit CHECK (deposit_amount > 0),
    CONSTRAINT chk_ps_transfers_provider_fields CHECK (
        state NOT IN ({$needsProviderId})
        OR (provider_transfer_id IS NOT NULL AND payin_address_enc IS NOT NULL)
    )
);
SQL);
        DB::unprepared('CREATE UNIQUE INDEX IF NOT EXISTS uq_ps_transfers_provider_id ON private_send_transfers (provider, provider_mode, provider_transfer_id) WHERE provider_transfer_id IS NOT NULL;');
        DB::unprepared('CREATE UNIQUE INDEX IF NOT EXISTS uq_ps_transfers_payin_hash ON private_send_transfers (payin_address_hash) WHERE payin_address_hash IS NOT NULL;');
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_ps_transfers_user ON private_send_transfers (user_id, created_at DESC) WHERE user_id IS NOT NULL;');
        DB::unprepared("CREATE INDEX IF NOT EXISTS idx_ps_transfers_next_sync ON private_send_transfers (next_sync_at) WHERE state IN ({$pollable});");
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_ps_transfers_state_age ON private_send_transfers (state, state_changed_at);');
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_ps_transfers_review ON private_send_transfers (needs_review) WHERE needs_review;');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['private_send_transfers']);
        if ($exists && $exists->t !== null && DB::table('private_send_transfers')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: private_send_transfers holds transfer records. Export them first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS private_send_transfers CASCADE;');
    }
};
