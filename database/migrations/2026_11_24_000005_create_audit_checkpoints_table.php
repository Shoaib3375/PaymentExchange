<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M03 Step 7: audit_checkpoints table.
 *
 * DESIGN ONLY — not wired to any service. Signing key management and
 * verification are production-activation decisions (Q11 — open with security
 * lead and owner).
 *
 * Purpose (m03-design.md §B.4):
 *   Hash chaining within the DB cannot prevent a privileged DBA from rewriting
 *   history. External signed checkpoints provide the missing tamper evidence.
 *   A periodic signing job reads the latest entry_hash from each active stream,
 *   signs it with an independent private key, and writes the signed digest to
 *   this table AND to a write-once external store (Q11 options: S3 Object Lock,
 *   Glacier, external timestamping authority, or Merkle-tree notarisation).
 *
 * No live code writes to this table until Q11 is resolved and production
 * activation is authorised by the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS audit_checkpoints (
    id          bigserial    PRIMARY KEY,
    stream_id   varchar(64)  NOT NULL,
    -- The sequence of the financial_audit_entries row being checkpointed.
    sequence    bigint       NOT NULL,
    -- The entry_hash being signed.
    entry_hash  char(64)     NOT NULL,
    -- Key identifier (rotation-safe; allows the verifier to look up the public key).
    -- PROPOSED: populated once signing key management is decided (Q11).
    signed_by   varchar(128) NULL,
    -- Base64 of the signature over (stream_id, sequence, entry_hash, created_at).
    -- PROPOSED: null until production activation.
    signature   text         NULL,
    created_at  timestamptz  NOT NULL DEFAULT now(),

    CONSTRAINT uq_checkpoint_stream_seq UNIQUE (stream_id, sequence)
);
SQL);

        DB::unprepared(<<<'SQL'
CREATE INDEX IF NOT EXISTS idx_checkpoint_stream
    ON audit_checkpoints (stream_id, sequence ASC);
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TABLE IF EXISTS audit_checkpoints CASCADE;');
    }
};
