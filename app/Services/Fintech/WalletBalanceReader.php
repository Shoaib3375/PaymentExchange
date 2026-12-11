<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Models\WalletHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * WalletBalanceReader — FE-M04 (shadow-only)
 *
 * Computes a wallet's total, reserved, and available balances using
 * BCMath strings at scale 18. No float arithmetic is used.
 *
 * Balance formula (D-01, D-07):
 *   total     = SUM(credit) − SUM(debit)  over ledger_postings for this wallet+asset
 *   reserved  = SUM(amount − settled_amount) for active wallet-kind balance_holds
 *   available = total − reserved
 *
 * When fintech.ledger.enabled is false the total is read from wallets.balance
 * (the legacy source of truth). Active holds are always read from balance_holds (hold_kind = 'wallet').
 *
 * SHADOW-ONLY: this class is only instantiated / called from paths that check
 * config('fintech.wallet.holds_enabled', false) before calling here.
 */
final class WalletBalanceReader
{
    // Precision for all BCMath operations.
    private const SCALE = 18;

    /**
     * Compute the balance for a specific wallet + asset combination.
     *
     * @param  int   $walletId
     * @param  int|string  $assetId      Currency / asset id (FK to currencies table).
     * @param  bool  $lockForUpdate      When true, acquires a SELECT FOR UPDATE on the
     *                                   wallets row before computing totals so the caller
     *                                   can safely proceed inside a DB transaction.
     *
     * @return array{total: string, reserved: string, available: string, negative: bool}
     *
     *   total     — ledger balance (credit − debit) or wallets.balance when ledger is off
     *   reserved  — sum of remaining hold amounts for active holds
     *   available — total − reserved (may be negative on data integrity violations)
     *   negative  — true when available < 0; never auto-corrected; triggers a WARNING log
     */
    public function getBalance(int $walletId, int|string $assetId, bool $lockForUpdate = false): array
    {
        $assetId = (int) $assetId;

        // ── 1. Lock the wallet row (optional, must be inside a DB transaction) ──
        if ($lockForUpdate) {
            DB::table('wallets')
                ->where('id', $walletId)
                ->lockForUpdate()
                ->first();
        }

        // ── 2. Total balance ──────────────────────────────────────────────────
        $total = $this->computeTotal($walletId, $assetId);

        // ── 3. Reserved balance ───────────────────────────────────────────────
        $reserved = $this->computeReserved($walletId, $assetId);

        // ── 4. Available balance ──────────────────────────────────────────────
        $available = bcsub($total, $reserved, self::SCALE);

        // ── 5. Negative-balance check ─────────────────────────────────────────
        $negative = bccomp($available, '0', self::SCALE) < 0;

        if ($negative) {
            Log::warning('WalletBalanceReader: available balance is negative — data integrity check required.', [
                'wallet_id' => $walletId,
                'asset_id'  => $assetId,
                'total'     => $total,
                'reserved'  => $reserved,
                'available' => $available,
            ]);
        }

        return [
            'total'     => $total,
            'reserved'  => $reserved,
            'available' => $available,
            'negative'  => $negative,
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Compute the total (gross) balance from ledger_postings when the ledger
     * is enabled, or from wallets.balance as the legacy fallback.
     */
    private function computeTotal(int $walletId, int $assetId): string
    {
        if (config('fintech.ledger.enabled', false)) {
            // Sum credit − debit from ledger_postings for the ledger account
            // that belongs to this wallet's user and currency.
            // We join through ledger_accounts → wallets → user_id + currency_id.
            $row = DB::selectOne(
                <<<'SQL'
                SELECT
                    COALESCE(SUM(lp.credit), 0) - COALESCE(SUM(lp.debit), 0) AS net
                FROM ledger_postings lp
                INNER JOIN ledger_accounts la ON la.id = lp.ledger_account_id
                INNER JOIN wallets w ON w.user_id = la.owner_id
                    AND la.owner_type = 'user'
                    AND w.currency_id = la.currency_id
                WHERE w.id = ?
                  AND lp.currency_id = ?
                SQL,
                [$walletId, $assetId]
            );

            $net = $row ? (string) $row->net : '0';

            // Normalise: DB may return '100.00000000' — keep as string
            return bcadd($net, '0', self::SCALE);
        }

        // Legacy path: read from wallets.balance (source of truth when ledger is off).
        $wallet = DB::table('wallets')->select('balance')->where('id', $walletId)->first();
        $balance = $wallet ? (string) $wallet->balance : '0';

        return bcadd($balance, '0', self::SCALE);
    }

    /**
     * Compute the reserved amount: SUM(amount − settled_amount) for all active
     * wallet-kind balance_holds for this wallet+asset combination.
     *
     * Active states: PENDING, RESERVED, PARTIALLY_SETTLED.
     * No float arithmetic — uses a PHP loop with bcadd/bcsub.
     */
    private function computeReserved(int $walletId, int $assetId): string
    {
        $holds = HoldStore::wallet()
            ->select(['amount', 'settled_amount'])
            ->where('wallet_id', $walletId)
            ->where('asset_id', $assetId)
            ->whereIn('state', WalletHold::ACTIVE_STATES)
            ->get();

        $reserved = '0';

        foreach ($holds as $hold) {
            $amount         = bcadd((string) $hold->amount, '0', self::SCALE);
            $settledAmount  = bcadd((string) $hold->settled_amount, '0', self::SCALE);
            $remaining      = bcsub($amount, $settledAmount, self::SCALE);

            // Guard: remaining should never be negative (CHECK constraint in schema)
            if (bccomp($remaining, '0', self::SCALE) < 0) {
                $remaining = '0';
            }

            $reserved = bcadd($reserved, $remaining, self::SCALE);
        }

        return $reserved;
    }
}
