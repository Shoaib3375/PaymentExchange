<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Console\Concerns\ReportsCheckOutcome;
use App\Models\WalletHold;
use App\Services\Fintech\HoldStore;
use App\Services\Fintech\WalletBalanceReader;
use App\Support\Fintech\AuditActivationGate;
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
 * This command makes NO data mutations. REQUIRED operational check (Phase 2B-2, fix 4):
 * exit 0 PASSED, 1 FAILED (any violation), 3 SKIPPED (holds disabled; never 0 unless --allow-skip).
 */
class WalletIntegrityCheckCommand extends Command
{
    use ReportsCheckOutcome;

    protected $signature = 'fintech:wallet-integrity-check
                            {--allow-skip : Exit 0 instead of 3 when the check is skipped (only for callers that run it with holds off on purpose)}';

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

        // Guard: when the holds feature is disabled, querying balance_holds would
        // return zero results, which is indistinguishable from a healthy active
        // system with no violations. Report SKIPPED (exit 3), never PASSED.
        if (! config('fintech.wallet.holds_enabled', false)) {
            return $this->skipped('fintech:wallet-integrity-check: holds are disabled (fintech.wallet.holds_enabled = false); the invariant check was not executed.');
        }

        // Get all distinct (wallet_id, asset_id) pairs that have any holds
        $pairs = HoldStore::wallet()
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

        // ── Phase 2: withdrawal-specific hold checks (report only, never corrected) ──
        $violations += $this->checkWithdrawalHolds();

        // ── Phase 2B-3 (O6): AUDIT_REQUIRED gate (holds are on here: PASSED, FAILED, or DISABLED by config) ──
        $gate = AuditActivationGate::checkLine();
        if ($gate['outcome'] === 'FAILED') {
            $violations++;
            Log::error($gate['line']);
            $this->error($gate['line']);
        } else {
            $this->line($gate['line']);
        }

        $this->info(sprintf(
            'fintech:wallet-integrity-check complete. Pairs checked: %d. Violations: %d.',
            $totalPairs,
            $violations,
        ));

        return $violations > 0
            ? $this->failed("{$violations} violation(s) in {$totalPairs} wallet/asset pair(s).")
            : $this->passed("no violations in {$totalPairs} wallet/asset pair(s).");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Withdrawal-hold checks (a)-(f). (g) available < 0 is INV-HOLD-1 above. Read-only; ids only (no PII).
     *
     *  (a) approved/processing/completed withdrawal debited AND its hold still active, or debited more than once
     *  (b) hold SETTLED without a matching debit row
     *  (c) hold-backed withdrawal debited but its hold is not SETTLED (debit without consumption)
     *  (d) active hold whose withdrawal is terminal and not approved (rejected/cancelled/failed)
     *  (e) hold without a withdrawal
     *  (f) more than one hold per withdrawal
     */
    private function checkWithdrawalHolds(): int
    {
        $active = "'" . implode("','", WalletHold::ACTIVE_STATES) . "'";
        $debitExists = "EXISTS (SELECT 1 FROM wallet_transactions t WHERE t.reference_type = 'withdraw_request' AND t.type = 'withdrawal' AND t.reference_id::text = %s)";

        $queries = [
            '(a) active hold on an approved withdrawal' =>
                "SELECT h.id AS hold_id, h.reference_key AS reference_id FROM balance_holds h
                 JOIN withdraw_requests w ON w.id::text = h.reference_key
                 WHERE h.hold_kind = 'wallet' AND h.reference_type = 'withdraw_request' AND h.state IN ({$active})
                   AND w.status IN ('approved','processing','completed')",
            '(a) withdrawal debited more than once' =>
                "SELECT NULL AS hold_id, t.reference_id::text AS reference_id FROM wallet_transactions t
                 WHERE t.reference_type = 'withdraw_request' AND t.type = 'withdrawal'
                 GROUP BY t.reference_id HAVING COUNT(*) > 1",
            '(b) settled hold without a debit' =>
                "SELECT h.id AS hold_id, h.reference_key AS reference_id FROM balance_holds h
                 WHERE h.hold_kind = 'wallet' AND h.reference_type = 'withdraw_request' AND h.state = 'SETTLED'
                   AND NOT " . sprintf($debitExists, 'h.reference_key'),
            '(c) debit without hold consumption' =>
                "SELECT NULL AS hold_id, w.id::text AS reference_id FROM withdraw_requests w
                 WHERE w.funds_reserved_at IS NOT NULL AND " . sprintf($debitExists, 'w.id::text') . "
                   AND NOT EXISTS (SELECT 1 FROM balance_holds h WHERE h.hold_kind = 'wallet' AND h.reference_type = 'withdraw_request'
                                   AND h.reference_key = w.id::text AND h.state = 'SETTLED')",
            '(d) active hold on a terminal non-approved withdrawal' =>
                "SELECT h.id AS hold_id, h.reference_key AS reference_id FROM balance_holds h
                 JOIN withdraw_requests w ON w.id::text = h.reference_key
                 WHERE h.hold_kind = 'wallet' AND h.reference_type = 'withdraw_request' AND h.state IN ({$active})
                   AND w.status IN ('rejected','cancelled','failed')",
            '(e) hold without a withdrawal' =>
                "SELECT h.id AS hold_id, h.reference_key AS reference_id FROM balance_holds h
                 WHERE h.hold_kind = 'wallet' AND h.reference_type = 'withdraw_request'
                   AND NOT EXISTS (SELECT 1 FROM withdraw_requests w WHERE w.id::text = h.reference_key)",
            '(f) more than one hold for a withdrawal' =>
                "SELECT NULL AS hold_id, h.reference_key AS reference_id FROM balance_holds h
                 WHERE h.hold_kind = 'wallet' AND h.reference_type = 'withdraw_request' AND h.purpose = 'WITHDRAWAL' AND h.state IN ({$active})
                 GROUP BY h.reference_key HAVING COUNT(*) > 1",
        ];

        $violations = 0;
        foreach ($queries as $label => $sql) {
            foreach (DB::select($sql) as $row) {
                $violations++;
                $msg = sprintf(
                    'WITHDRAWAL-HOLD %s VIOLATED: withdrawal_id=%s hold_id=%s',
                    $label,
                    $row->reference_id,
                    $row->hold_id ?? '-',
                );
                Log::error($msg);
                $this->error($msg);
            }
        }

        return $violations;
    }

    /**
     * Independently compute reserved = SUM(amount − settled_amount) for active holds.
     * This replicates WalletBalanceReader::computeReserved() using raw SQL for
     * cross-verification; the two must agree (INV-HOLD-2).
     */
    private function computeIndependentReserved(int $walletId, int $assetId): string
    {
        $holds = HoldStore::wallet()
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

        $mutatedHolds = HoldStore::wallet()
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
