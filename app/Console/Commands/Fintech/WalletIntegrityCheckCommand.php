<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\WalletHold;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * fintech:wallet-integrity-check — FE-M04 (shadow-only)
 *
 * Read-only invariant checker for wallet holds.
 *
 * Checks for every distinct (wallet_id, asset_id) pair that has active holds:
 *
 *   INV-HOLD-1: available >= 0
 *     Violated when reserved > total, indicating a double-debit or missing
 *     ledger credit.
 *
 *   INV-HOLD-2: balance.reserved == SUM(amount − settled_amount) for active holds
 *     Recomputes reserved independently and compares to WalletBalanceReader.
 *
 *   INV-HOLD-3: audit trail completeness check
 *     If a hold's state was changed (updated_at != created_at) but no
 *     financial_audit_entries row exists for the hold, log a WARNING.
 *     This check is best-effort only: it only fires when fintech.audit.enabled
 *     is true, because audit entries are only written when the flag is on.
 *
 * This command makes NO data mutations. Exit code 1 if any violation found.
 */
class WalletIntegrityCheckCommand extends Command
{
    protected $signature = 'fintech:wallet-integrity-check';

    protected $description = 'Verify wallet hold invariants (INV-HOLD-1..3). Read-only (FE-M04).';

    private const SCALE = 18;

    public function __construct(private readonly WalletBalanceReader $balanceReader)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $totalPairs  = 0;
        $violations  = 0;
        $auditEnabled = config('fintech.audit.enabled', false);

        // Guard: when the holds feature is disabled, querying wallet_holds would
        // return zero results, which is indistinguishable from a healthy active
        // system with no violations. Emit an explicit message so operators know
        // the check was skipped, not passed. Consistent with ExpireHoldsCommand.
        if (! config('fintech.wallet.holds_enabled', false)) {
            $this->warn('fintech:wallet-integrity-check: holds are disabled (fintech.wallet.holds_enabled = false). Skipping invariant check.');
            return 0;
        }

        // Get all distinct (wallet_id, asset_id) pairs that have any holds
        $pairs = DB::table('wallet_holds')
            ->select(['wallet_id', 'asset_id'])
            ->distinct()
            ->get();

        foreach ($pairs as $pair) {
            $walletId = (int) $pair->wallet_id;
            $assetId  = (int) $pair->asset_id;
            $totalPairs++;

            // ── Balance from WalletBalanceReader ──────────────────────────────
            $balance = $this->balanceReader->getBalance($walletId, $assetId);

            // ── INV-HOLD-1: available >= 0 ────────────────────────────────────
            if (bccomp($balance['available'], '0', self::SCALE) < 0) {
                $violations++;
                $msg = sprintf(
                    'INV-HOLD-1 VIOLATED: wallet=%d asset=%d available=%s (total=%s reserved=%s)',
                    $walletId, $assetId,
                    $balance['available'], $balance['total'], $balance['reserved'],
                );
                Log::error($msg);
                $this->error($msg);
            }

            // ── INV-HOLD-2: reserved matches independent sum ───────────────────
            $independentReserved = $this->computeIndependentReserved($walletId, $assetId);

            if (bccomp($balance['reserved'], $independentReserved, self::SCALE) !== 0) {
                $violations++;
                $msg = sprintf(
                    'INV-HOLD-2 VIOLATED: wallet=%d asset=%d reader_reserved=%s independent_reserved=%s (delta=%s)',
                    $walletId, $assetId,
                    $balance['reserved'],
                    $independentReserved,
                    bcsub($balance['reserved'], $independentReserved, self::SCALE),
                );
                Log::error($msg);
                $this->error($msg);
            }

            // ── INV-HOLD-3: audit trail completeness (best-effort) ────────────
            if ($auditEnabled) {
                $auditViolations = $this->checkAuditTrail($walletId, $assetId);
                $violations += $auditViolations;
            }
        }

        $this->info(sprintf(
            'fintech:wallet-integrity-check complete. Pairs checked: %d. Violations: %d.',
            $totalPairs,
            $violations,
        ));

        return $violations > 0 ? 1 : 0;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Independently compute reserved = SUM(amount − settled_amount) for active holds.
     * This replicates WalletBalanceReader::computeReserved() using raw SQL for
     * cross-verification; the two must agree (INV-HOLD-2).
     */
    private function computeIndependentReserved(int $walletId, int $assetId): string
    {
        $holds = DB::table('wallet_holds')
            ->select(['amount', 'settled_amount'])
            ->where('wallet_id', $walletId)
            ->where('asset_id', $assetId)
            ->whereIn('state', WalletHold::ACTIVE_STATES)
            ->get();

        $reserved = '0';

        foreach ($holds as $hold) {
            $remaining = bcsub(
                bcadd((string) $hold->amount, '0', self::SCALE),
                bcadd((string) $hold->settled_amount, '0', self::SCALE),
                self::SCALE,
            );

            if (bccomp($remaining, '0', self::SCALE) < 0) {
                $remaining = '0';
            }

            $reserved = bcadd($reserved, $remaining, self::SCALE);
        }

        return $reserved;
    }

    /**
     * INV-HOLD-3: For each hold that has been mutated (updated_at != created_at),
     * verify that at least one financial_audit_entries row exists for entity_type =
     * 'wallet_hold' and entity_id = hold id.
     *
     * Returns the number of warnings raised.
     */
    private function checkAuditTrail(int $walletId, int $assetId): int
    {
        $count = 0;

        $mutatedHolds = DB::table('wallet_holds')
            ->select(['id', 'state', 'updated_at', 'created_at'])
            ->where('wallet_id', $walletId)
            ->where('asset_id', $assetId)
            ->whereColumn('updated_at', '!=', 'created_at')
            ->get();

        foreach ($mutatedHolds as $hold) {
            $auditEntry = DB::table('financial_audit_entries')
                ->where('entity_type', 'wallet_hold')
                ->where('entity_id', (string) $hold->id)
                ->exists();

            if (! $auditEntry) {
                $count++;
                $msg = sprintf(
                    'INV-HOLD-3 WARNING: hold #%d (wallet=%d asset=%d state=%s) '
                    . 'was mutated but has no audit trail entry.',
                    $hold->id, $walletId, $assetId, $hold->state,
                );
                Log::warning($msg);
                $this->warn($msg);
            }
        }

        return $count;
    }
}
