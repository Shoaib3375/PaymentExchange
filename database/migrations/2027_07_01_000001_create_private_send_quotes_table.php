<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AGIO Private Send: quotes. Additive, idempotent, PostgreSQL only. Touches no existing table.
 * No recipient address is stored on a quote. down() refuses to run while rows exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS private_send_quotes (
    id                    bigserial      PRIMARY KEY,
    uuid                  uuid           NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    user_id               bigint         NULL REFERENCES users (id) ON DELETE RESTRICT,
    access_token_hash     char(64)       NULL,
    provider              varchar(32)    NOT NULL,
    provider_mode         varchar(8)     NOT NULL,
    asset_code            varchar(32)    NOT NULL,
    network_code          varchar(32)    NOT NULL,
    provider_ticker       varchar(32)    NOT NULL,
    provider_network      varchar(32)    NOT NULL,
    receive_amount        numeric(38,18) NOT NULL,
    deposit_amount        numeric(38,18) NOT NULL,
    fee_amount            numeric(38,18) GENERATED ALWAYS AS (deposit_amount - receive_amount) STORED,
    fee_percent           numeric(12,6)  NOT NULL,
    fee_level             varchar(8)     NOT NULL,
    provider_rate_id      text           NOT NULL,
    provider_valid_until  timestamptz    NOT NULL,
    expires_at            timestamptz    NOT NULL,
    warning_message       varchar(255)   NULL,
    status                varchar(12)    NOT NULL DEFAULT 'active',
    consumed_at           timestamptz    NULL,
    country_code          char(2)        NULL,
    jurisdiction_ref      varchar(64)    NULL,
    ip_bucket_hash        char(64)       NULL,
    created_at            timestamptz    NOT NULL DEFAULT now(),
    updated_at            timestamptz    NOT NULL DEFAULT now(),
    CONSTRAINT chk_ps_quotes_mode CHECK (provider_mode IN ('mock','sandbox','live')),
    CONSTRAINT chk_ps_quotes_receive CHECK (receive_amount > 0),
    CONSTRAINT chk_ps_quotes_deposit CHECK (deposit_amount > 0),
    CONSTRAINT chk_ps_quotes_fee_level CHECK (fee_level IN ('ok','warning')),
    CONSTRAINT chk_ps_quotes_status CHECK (status IN ('active','consumed','expired')),
    CONSTRAINT chk_ps_quotes_owner CHECK ((user_id IS NOT NULL) <> (access_token_hash IS NOT NULL)),
    CONSTRAINT chk_ps_quotes_consumed CHECK (status <> 'consumed' OR consumed_at IS NOT NULL)
);
SQL);
        DB::unprepared("CREATE INDEX IF NOT EXISTS idx_ps_quotes_active_expiry ON private_send_quotes (status, expires_at) WHERE status = 'active';");
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_ps_quotes_user ON private_send_quotes (user_id, created_at DESC) WHERE user_id IS NOT NULL;');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['private_send_quotes']);
        if ($exists && $exists->t !== null && DB::table('private_send_quotes')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: private_send_quotes holds data. Export it first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS private_send_quotes CASCADE;');
    }
};
