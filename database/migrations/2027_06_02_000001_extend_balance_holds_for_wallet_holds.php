<?php

// Phase 2B-1 (O1): wallet/withdrawal holds are stored in the existing balance_holds table.
// Additive: new nullable columns, a hold_kind discriminator (legacy rows default to
// 'ledger_account'), CHECKs scoped to hold_kind = 'wallet', partial unique/indexes, and DB triggers.
// Two deliberate relaxations of legacy columns (documented in docs/fintech/HOLD_STORAGE_MIGRATION.md):
//   - ledger_account_id becomes NULLable (legacy rows keep a CHECK that requires it)
//   - amount widens numeric(30,8) -> numeric(40,18) (lossless)
// down() refuses unless every wallet-kind row is a drained, byte-equal copy of a wallet_holds row.

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ACTIVE = "'PENDING','RESERVED','PARTIALLY_SETTLED','DISPUTED'";

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE balance_holds ALTER COLUMN ledger_account_id DROP NOT NULL');
        DB::statement('ALTER TABLE balance_holds ALTER COLUMN amount TYPE numeric(40,18)');

        DB::statement("ALTER TABLE balance_holds
            ADD COLUMN IF NOT EXISTS hold_kind varchar(20) NOT NULL DEFAULT 'ledger_account',
            ADD COLUMN IF NOT EXISTS wallet_id bigint NULL,
            ADD COLUMN IF NOT EXISTS user_id bigint NULL,
            ADD COLUMN IF NOT EXISTS asset_id bigint NULL,
            ADD COLUMN IF NOT EXISTS purpose varchar(30) NULL,
            ADD COLUMN IF NOT EXISTS reference_key varchar(100) NULL,
            ADD COLUMN IF NOT EXISTS settled_amount numeric(40,18) NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS state varchar(20) NULL,
            ADD COLUMN IF NOT EXISTS expires_at timestamp NULL,
            ADD COLUMN IF NOT EXISTS settled_at timestamp NULL,
            ADD COLUMN IF NOT EXISTS released_reason varchar(255) NULL,
            ADD COLUMN IF NOT EXISTS actor_id bigint NULL,
            ADD COLUMN IF NOT EXISTS metadata jsonb NULL,
            ADD COLUMN IF NOT EXISTS attempt smallint NOT NULL DEFAULT 1,
            ADD COLUMN IF NOT EXISTS source_wallet_hold_id bigint NULL");

        DB::statement('ALTER TABLE balance_holds ADD CONSTRAINT bh_wallet_fk FOREIGN KEY (wallet_id) REFERENCES wallets(id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE balance_holds ADD CONSTRAINT bh_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE balance_holds ADD CONSTRAINT bh_asset_fk FOREIGN KEY (asset_id) REFERENCES currencies(id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE balance_holds ADD CONSTRAINT bh_actor_fk FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL');

        $checks = [
            'bh_kind_values' => "hold_kind IN ('ledger_account','wallet')",
            'bh_legacy_requires_account' => "hold_kind <> 'ledger_account' OR ledger_account_id IS NOT NULL",
            'bh_wallet_required' => "hold_kind <> 'wallet' OR (wallet_id IS NOT NULL AND user_id IS NOT NULL AND asset_id IS NOT NULL
                AND purpose IS NOT NULL AND reference_type IS NOT NULL AND reference_key IS NOT NULL AND state IS NOT NULL
                AND ledger_account_id IS NULL)",
            'bh_wallet_state_values' => "hold_kind <> 'wallet' OR state IN ('PENDING','RESERVED','PARTIALLY_SETTLED','SETTLED','RELEASED','EXPIRED','DISPUTED')",
            'bh_wallet_purpose_values' => "hold_kind <> 'wallet' OR purpose IN ('WITHDRAWAL','EXCHANGE','FEE','TRANSFER','MANUAL')",
            'bh_wallet_amount_positive' => "hold_kind <> 'wallet' OR amount > 0",
            'bh_wallet_settled_bounds' => "hold_kind <> 'wallet' OR (settled_amount >= 0 AND settled_amount <= amount)",
            'bh_wallet_settled_coherent' => "hold_kind <> 'wallet' OR state <> 'SETTLED' OR settled_amount = amount",
            'bh_wallet_attempt_positive' => 'attempt >= 1',
        ];
        foreach ($checks as $name => $expr) {
            DB::statement("ALTER TABLE balance_holds ADD CONSTRAINT {$name} CHECK ({$expr}) NOT VALID");
            DB::statement("ALTER TABLE balance_holds VALIDATE CONSTRAINT {$name}");
        }

        $active = self::ACTIVE;
        DB::statement("CREATE UNIQUE INDEX bh_wallet_unique_attempt ON balance_holds
            (wallet_id, asset_id, reference_type, reference_key, purpose, attempt) WHERE hold_kind = 'wallet'");
        DB::statement("CREATE UNIQUE INDEX bh_wallet_one_active_per_ref ON balance_holds
            (wallet_id, asset_id, reference_type, reference_key, purpose)
            WHERE hold_kind = 'wallet' AND state IN ({$active})");
        DB::statement("CREATE INDEX bh_wallet_asset_state ON balance_holds (wallet_id, asset_id, state) WHERE hold_kind = 'wallet'");
        DB::statement("CREATE INDEX bh_wallet_reference ON balance_holds (reference_type, reference_key) WHERE hold_kind = 'wallet'");
        DB::statement("CREATE INDEX bh_wallet_expiry ON balance_holds (expires_at, state)
            WHERE hold_kind = 'wallet' AND state IN ('PENDING','RESERVED','PARTIALLY_SETTLED')");
        DB::statement('CREATE UNIQUE INDEX bh_source_wallet_hold ON balance_holds (source_wallet_hold_id) WHERE source_wallet_hold_id IS NOT NULL');

        // Row trigger: sync the legacy status column from state, fill reason, and enforce terminal/identity immutability.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION balance_holds_wallet_guard() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.hold_kind = 'wallet' THEN
            RAISE EXCEPTION 'balance_holds: wallet-kind holds are never deleted (hold %)', OLD.id USING ERRCODE = '23000';
        END IF;
        RETURN OLD;
    END IF;

    IF TG_OP = 'UPDATE' THEN
        IF OLD.hold_kind IS DISTINCT FROM NEW.hold_kind THEN
            RAISE EXCEPTION 'balance_holds: hold_kind is immutable (hold %)', OLD.id USING ERRCODE = '23000';
        END IF;
        IF OLD.hold_kind = 'wallet' THEN
            IF OLD.state IN ('SETTLED','RELEASED','EXPIRED') THEN
                RAISE EXCEPTION 'balance_holds: hold % is in terminal state % and cannot change', OLD.id, OLD.state USING ERRCODE = '23000';
            END IF;
            IF (OLD.wallet_id, OLD.user_id, OLD.asset_id, OLD.amount, OLD.purpose, OLD.reference_type, OLD.reference_key, OLD.attempt)
               IS DISTINCT FROM
               (NEW.wallet_id, NEW.user_id, NEW.asset_id, NEW.amount, NEW.purpose, NEW.reference_type, NEW.reference_key, NEW.attempt) THEN
                RAISE EXCEPTION 'balance_holds: identity columns of hold % are immutable', OLD.id USING ERRCODE = '23000';
            END IF;
        END IF;
    END IF;

    IF NEW.hold_kind = 'wallet' THEN
        IF NEW.reason IS NULL THEN
            NEW.reason := 'wallet_hold:' || COALESCE(NEW.purpose, '');
        END IF;
        NEW.status := CASE NEW.state
            WHEN 'SETTLED' THEN 'consumed'
            WHEN 'RELEASED' THEN 'released'
            WHEN 'EXPIRED' THEN 'released'
            ELSE 'active' END;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql
SQL);
        DB::statement('CREATE TRIGGER balance_holds_wallet_guard_row BEFORE INSERT OR UPDATE OR DELETE ON balance_holds
            FOR EACH ROW EXECUTE FUNCTION balance_holds_wallet_guard()');

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION balance_holds_no_truncate() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'balance_holds: TRUNCATE is not allowed' USING ERRCODE = '23000';
END;
$$ LANGUAGE plpgsql
SQL);
        DB::statement('CREATE TRIGGER balance_holds_no_truncate BEFORE TRUNCATE ON balance_holds
            FOR EACH STATEMENT EXECUTE FUNCTION balance_holds_no_truncate()');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasColumn('balance_holds', 'hold_kind')) {
            return;
        }

        // Phase 2B-1 step 3: shared guard first. It evaluates every Phase 2 refusal condition (this
        // migration's own checks below stay as defence in depth).
        PhaseTwoRollbackGuard::assertSafe(basename(__FILE__, '.php'));

        $active = self::ACTIVE;
        $activeRows = (int) DB::table('balance_holds')->where('hold_kind', 'wallet')
            ->whereRaw("state IN ({$active})")->count();
        if ($activeRows > 0) {
            throw new RuntimeException("Refusing to roll back balance_holds extension: {$activeRows} active wallet holds exist. Drain them first.");
        }

        $unsafe = 0;
        if (Schema::hasTable('wallet_holds')) {
            $unsafe = (int) DB::scalar("SELECT COUNT(*) FROM balance_holds b
                WHERE b.hold_kind = 'wallet' AND NOT EXISTS (
                    SELECT 1 FROM wallet_holds w WHERE w.id = b.source_wallet_hold_id
                      AND w.wallet_id = b.wallet_id AND w.user_id = b.user_id AND w.asset_id = b.asset_id
                      AND w.amount = b.amount AND w.settled_amount = b.settled_amount AND w.purpose = b.purpose
                      AND w.reference_type = b.reference_type AND w.reference_id = b.reference_key AND w.state = b.state)");
        } else {
            $unsafe = (int) DB::table('balance_holds')->where('hold_kind', 'wallet')->count();
        }
        if ($unsafe > 0) {
            throw new RuntimeException("Refusing to roll back balance_holds extension: {$unsafe} wallet-kind rows are not exact copies of wallet_holds rows (history would be lost).");
        }

        $misfit = (int) DB::scalar("SELECT COUNT(*) FROM balance_holds WHERE hold_kind = 'ledger_account'
            AND (amount <> round(amount, 8) OR abs(amount) >= 1e22)");
        if ($misfit > 0) {
            throw new RuntimeException('Refusing to roll back: legacy balance_holds amounts do not fit numeric(30,8).');
        }

        DB::statement('DROP TRIGGER IF EXISTS balance_holds_no_truncate ON balance_holds');
        DB::statement('DROP TRIGGER IF EXISTS balance_holds_wallet_guard_row ON balance_holds');
        DB::statement("DELETE FROM balance_holds WHERE hold_kind = 'wallet'");
        DB::statement('DROP FUNCTION IF EXISTS balance_holds_no_truncate()');
        DB::statement('DROP FUNCTION IF EXISTS balance_holds_wallet_guard()');

        foreach (['bh_wallet_unique_attempt', 'bh_wallet_one_active_per_ref', 'bh_wallet_asset_state',
            'bh_wallet_reference', 'bh_wallet_expiry', 'bh_source_wallet_hold'] as $idx) {
            DB::statement("DROP INDEX IF EXISTS {$idx}");
        }
        foreach (['bh_kind_values', 'bh_legacy_requires_account', 'bh_wallet_required', 'bh_wallet_state_values',
            'bh_wallet_purpose_values', 'bh_wallet_amount_positive', 'bh_wallet_settled_bounds',
            'bh_wallet_settled_coherent', 'bh_wallet_attempt_positive', 'bh_wallet_fk', 'bh_user_fk',
            'bh_asset_fk', 'bh_actor_fk'] as $c) {
            DB::statement("ALTER TABLE balance_holds DROP CONSTRAINT IF EXISTS {$c}");
        }
        DB::statement('ALTER TABLE balance_holds
            DROP COLUMN IF EXISTS hold_kind, DROP COLUMN IF EXISTS wallet_id, DROP COLUMN IF EXISTS user_id,
            DROP COLUMN IF EXISTS asset_id, DROP COLUMN IF EXISTS purpose, DROP COLUMN IF EXISTS reference_key,
            DROP COLUMN IF EXISTS settled_amount, DROP COLUMN IF EXISTS state, DROP COLUMN IF EXISTS expires_at,
            DROP COLUMN IF EXISTS settled_at, DROP COLUMN IF EXISTS released_reason, DROP COLUMN IF EXISTS actor_id,
            DROP COLUMN IF EXISTS metadata, DROP COLUMN IF EXISTS attempt, DROP COLUMN IF EXISTS source_wallet_hold_id');
        DB::statement('ALTER TABLE balance_holds ALTER COLUMN amount TYPE numeric(30,8)');
        DB::statement('ALTER TABLE balance_holds ALTER COLUMN ledger_account_id SET NOT NULL');
    }
};
