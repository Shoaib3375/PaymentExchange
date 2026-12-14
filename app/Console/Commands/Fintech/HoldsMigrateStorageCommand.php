<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * fintech:holds-migrate-storage (Phase 2B-1, O1). Copies deprecated wallet_holds rows into balance_holds
 * (hold_kind = 'wallet'). Dry-run by default; idempotent (rows already copied are matched by
 * source_wallet_hold_id and skipped); never deletes from wallet_holds; ids/amounts/states only (no PII).
 *
 * This command is an explicit, allow-listed writer of balance_holds (see HoldSingleWriterTest): it only
 * inserts historical rows verbatim and never transitions state.
 *
 * Exit codes: 0 = verified (or dry-run), 1 = refused or verification mismatch.
 */
class HoldsMigrateStorageCommand extends Command
{
    protected $signature = 'fintech:holds-migrate-storage
        {--execute : Write the copy (default is a dry-run that writes nothing)}
        {--seal : After a verified execute, make wallet_holds read-only with a trigger}';

    protected $description = 'Copy deprecated wallet_holds rows into balance_holds (dry-run by default, idempotent).';

    public function handle(): int
    {
        if (! Schema::hasTable('wallet_holds') || ! Schema::hasColumn('balance_holds', 'source_wallet_hold_id')) {
            $this->error('SKIPPED: wallet_holds or the balance_holds extension is missing; nothing was checked.');

            return 1;
        }

        $execute = (bool) $this->option('execute');

        if ($execute && config('fintech.wallet.holds_enabled', false)) {
            $this->error('REFUSED: fintech.wallet.holds_enabled is true. The copy needs a quiet table (no hold writers).');

            return 1;
        }

        $pending = (int) DB::scalar('SELECT COUNT(*) FROM wallet_holds w WHERE NOT EXISTS (SELECT 1 FROM balance_holds b WHERE b.source_wallet_hold_id = w.id)');
        $already = (int) DB::scalar('SELECT COUNT(*) FROM balance_holds WHERE source_wallet_hold_id IS NOT NULL');
        $this->line('mode='.($execute ? 'EXECUTE' : 'DRY-RUN').' source_rows='.DB::table('wallet_holds')->count()." to_copy={$pending} already_migrated={$already}");

        if ($execute) {
            DB::transaction(function () {
                DB::statement('LOCK TABLE wallet_holds IN SHARE ROW EXCLUSIVE MODE');
                DB::statement("INSERT INTO balance_holds
                    (hold_kind, wallet_id, user_id, asset_id, amount, settled_amount, purpose, reference_type, reference_key,
                     state, expires_at, settled_at, released_at, released_reason, actor_id, metadata, attempt,
                     reason, source_wallet_hold_id, created_at, updated_at)
                    SELECT 'wallet', w.wallet_id, w.user_id, w.asset_id, w.amount, w.settled_amount, w.purpose, w.reference_type,
                           w.reference_id, w.state, w.expires_at, w.settled_at, w.released_at, w.released_reason, w.actor_id,
                           w.metadata, 1, 'wallet_hold:' || w.purpose, w.id, w.created_at, w.updated_at
                    FROM wallet_holds w
                    WHERE NOT EXISTS (SELECT 1 FROM balance_holds b WHERE b.source_wallet_hold_id = w.id)
                    ORDER BY w.id");
            });
        }

        $source = $this->summary('wallet_holds');
        $dest = $this->summary('balance_holds');
        $rows = [];
        $mismatch = false;
        foreach (array_unique(array_merge(array_keys($source), array_keys($dest))) as $state) {
            $s = $source[$state] ?? ['n' => 0, 'amount' => '0', 'settled' => '0'];
            $d = $dest[$state] ?? ['n' => 0, 'amount' => '0', 'settled' => '0'];
            $ok = $s === $d;
            $mismatch = $mismatch || ! $ok;
            $rows[] = [$state, $s['n'], $s['amount'], $s['settled'], $d['n'], $d['amount'], $d['settled'], $ok ? 'EQUAL' : 'DIFF'];
        }
        $this->table(['state', 'src_n', 'src_amount', 'src_settled', 'dst_n', 'dst_amount', 'dst_settled', 'result'], $rows);

        if (! $execute) {
            $this->line('Dry-run: nothing written. Re-run with --execute to copy.');

            return 0;
        }

        if ($mismatch) {
            $this->error('VERIFICATION FAILED: per-state counts or sums differ.');

            return 1;
        }

        if ($this->option('seal')) {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION wallet_holds_deprecated_readonly() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'wallet_holds is deprecated and read-only; wallet holds live in balance_holds (hold_kind = wallet)' USING ERRCODE = '23000';
END;
$$ LANGUAGE plpgsql
SQL);
            DB::statement('DROP TRIGGER IF EXISTS wallet_holds_deprecated_readonly ON wallet_holds');
            DB::statement('CREATE TRIGGER wallet_holds_deprecated_readonly BEFORE INSERT OR UPDATE OR DELETE ON wallet_holds
                FOR EACH ROW EXECUTE FUNCTION wallet_holds_deprecated_readonly()');
            $this->line('wallet_holds sealed read-only.');
        }

        $this->info('Verified: per-state counts and sums are equal.');

        return 0;
    }

    /**
     * @return array<string, array{n:int, amount:string, settled:string}>
     */
    private function summary(string $table): array
    {
        $q = DB::table($table)
            ->select('state', DB::raw('COUNT(*) AS n'), DB::raw('SUM(amount)::text AS amount'), DB::raw('SUM(settled_amount)::text AS settled'));
        if ($table === 'balance_holds') {
            $q->where('hold_kind', 'wallet')->whereNotNull('source_wallet_hold_id');
        }
        $out = [];
        foreach ($q->groupBy('state')->orderBy('state')->get() as $r) {
            $out[$r->state] = [
                'n' => (int) $r->n,
                'amount' => bcadd((string) $r->amount, '0', 18),
                'settled' => bcadd((string) $r->settled, '0', 18),
            ];
        }

        return $out;
    }
}
