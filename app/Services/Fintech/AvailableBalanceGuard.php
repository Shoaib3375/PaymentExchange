<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Exceptions\Fintech\InsufficientAvailableBalanceException;
use App\Models\Wallet;
use App\Models\WalletHold;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Phase 2B-2 (O2): the single spending check for wallet debits.
 *
 * Called from WalletLedgerService::record() for every negative amount, on the wallet row that
 * record() has locked FOR UPDATE, after its existing negative-total and frozen checks. Every writer
 * of wallet-kind holds locks the wallet row first, so the reserved sum read here cannot change until
 * the debit commits; two debits on one wallet serialize on the same row lock.
 *
 *   total     = the locked wallets.balance (operational source, O5; never the ledger)
 *   reserved  = active wallet-kind balance_holds of (wallet, wallet.currency_id)
 *   available = total - reserved            (BCMath, scale 18)
 *   refuse when debit > available          -> InsufficientAvailableBalanceException
 *
 * Active only while fintech.wallet.holds_enabled is true. With holds off there are no reserved
 * funds, so the guard returns before any query and behavior is unchanged.
 *
 * Exemption: a debit that consumes its OWN active hold (hold-backed withdrawal approval, O4 repair
 * branch A) is compared against total by the caller and settled in the same transaction. The hold is
 * verified here under the wallet lock; a mismatch throws LogicException and never falls through.
 */
final class AvailableBalanceGuard
{
    private const SCALE = 18;

    public function __construct(private readonly WalletBalanceReader $reader) {}

    public function enabled(): bool
    {
        return (bool) config('fintech.wallet.holds_enabled', false);
    }

    /**
     * Null when the debit is allowed; otherwise the figures of the refusal (decimal strings).
     *
     * @param  Wallet  $locked  wallet row locked FOR UPDATE by the caller's transaction
     * @param  string  $debit  positive debit amount
     * @return array{total:string, reserved:string, available:string, requested:string}|null
     */
    public function shortfall(Wallet $locked, string $debit): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $debit = ltrim($debit, '-');
        $total = bcadd((string) $locked->balance, '0', self::SCALE);
        $reserved = $this->reader->reserved((int) $locked->id, (int) $locked->currency_id);
        $available = bcsub($total, $reserved, self::SCALE);

        if (bccomp($debit, $available, self::SCALE) <= 0) {
            return null;
        }

        return ['total' => $total, 'reserved' => $reserved, 'available' => $available, 'requested' => bcadd($debit, '0', self::SCALE)];
    }

    /**
     * Throws when the debit would spend reserved funds.
     *
     * @param  int|null  $consumingHoldId  the hold this debit consumes (exemption, verified here)
     * @param  string  $context  wallet transaction type, for the log line
     *
     * @throws InsufficientAvailableBalanceException
     * @throws LogicException the consumed hold is not an active wallet hold of this wallet for this amount
     */
    public function assertCanDebit(Wallet $locked, string $debit, ?int $consumingHoldId, string $context): void
    {
        if (! $this->enabled()) {
            return;
        }

        if ($consumingHoldId !== null) {
            $this->assertConsumesOwnHold($locked, ltrim($debit, '-'), $consumingHoldId);

            return;
        }

        $refusal = $this->shortfall($locked, $debit);
        if ($refusal === null) {
            return;
        }

        $this->logRefusal($locked, $refusal, $context);

        throw new InsufficientAvailableBalanceException(
            $refusal['total'],
            $refusal['reserved'],
            $refusal['available'],
            $refusal['requested'],
        );
    }

    /**
     * Phase 2B-3 (C2): the one structured refusal log line, shared by assertCanDebit() and the D4
     * legacy-approval pre-check. Logging only: callers keep their own return/throw behavior.
     *
     * @param  array{total:string, reserved:string, available:string, requested:string}  $refusal  result of shortfall()
     */
    public function logRefusal(Wallet $locked, array $refusal, string $context): void
    {
        Log::warning('fintech.available_balance_guard.refused', [
            'wallet_id' => (int) $locked->id,
            'currency_id' => (int) $locked->currency_id,
            'context' => $context,
            'total' => $refusal['total'],
            'reserved' => $refusal['reserved'],
            'available' => $refusal['available'],
            'requested' => $refusal['requested'],
        ]);
    }

    private function assertConsumesOwnHold(Wallet $locked, string $debit, int $holdId): void
    {
        $hold = WalletHold::query()->whereKey($holdId)->first();

        $ok = $hold !== null
            && in_array($hold->state, WalletHold::ACTIVE_STATES, true)
            && (int) $hold->wallet_id === (int) $locked->id
            && (int) $hold->asset_id === (int) $locked->currency_id
            && bccomp(bcsub((string) $hold->amount, (string) $hold->settled_amount, self::SCALE), $debit, self::SCALE) === 0;

        if (! $ok) {
            throw new LogicException("Debit of {$debit} on wallet #{$locked->id} does not consume active wallet hold #{$holdId} exactly; refused.");
        }
    }
}
