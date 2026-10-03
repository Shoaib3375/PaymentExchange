<?php

namespace App\Services;

use App\Models\BlockchainPayout;
use App\Models\Order;
use App\Models\ProviderExecution;
use Illuminate\Support\Facades\Log;

/**
 * PayoutVerificationService — M11 payout on-chain verification.
 *
 * Given an order that has entered settlement_pending with a settlement_txid,
 * this service:
 *   1. Creates or updates a BlockchainPayout record.
 *   2. Runs all 5 verification checks independently.
 *   3. Returns a PayoutVerificationResult describing the outcome.
 *
 * The VerifyPayout job uses this service to decide whether to complete the
 * order or flag it for reconciliation.
 *
 * Design rules (M11 spec):
 *   - Do NOT mark an order COMPLETED solely because the provider says "finished".
 *   - Verify: correct network, correct destination, correct asset, expected
 *     amount (within tolerance), valid confirmation count.
 *   - If payout TX is missing/unverifiable → reconciliation_required.
 *   - If address or currency mismatch → reconciliation_required (critical).
 *   - Amount tolerance: config('exchange.deposit_amount_tolerance.tolerance_percent').
 *   - Confirmation threshold: config('exchange.confirmation_thresholds.*').
 *   - All monetary comparisons use bcmath — no floats.
 *   - Idempotent: safe to call multiple times for the same tx_hash.
 *
 * Note on "blockchain verification":
 *   In the absence of a direct blockchain node/indexer integration, this
 *   service uses the provider's getSettlementStatus() response as the
 *   authoritative source for payout details (txid, address, amount, network).
 *   When a blockchain indexer is wired (M18+), replace the data-gathering
 *   section with on-chain lookups while keeping the same verification logic.
 */
class PayoutVerificationService
{
    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Run all payout verification checks for an order.
     *
     * @param  Order   $order         The order in settlement_pending / payout_pending.
     * @param  array   $payoutData    Data about the payout (from provider or indexer).
     *   Expected keys:
     *     'tx_hash'            string|null — the on-chain transaction hash
     *     'payout_address'     string|null — the address that received the funds
     *     'currency_code'      string|null — the asset code (e.g. 'USDT')
     *     'network_identifier' string|null — the network (e.g. 'TRC20')
     *     'received_amount'    string|null — the amount sent on-chain
     *     'confirmations'      int         — current on-chain confirmations
     *     'raw'                array       — raw provider response for audit
     *
     * @return PayoutVerificationResult
     */
    public function verify(Order $order, array $payoutData): PayoutVerificationResult
    {
        $txHash     = $payoutData['tx_hash']            ?? null;
        $address    = $payoutData['payout_address']     ?? null;
        $currency   = $payoutData['currency_code']      ?? null;
        $network    = $payoutData['network_identifier'] ?? null;
        $amount     = $payoutData['received_amount']    ?? null;
        $confs      = (int) ($payoutData['confirmations'] ?? 0);
        $raw        = $payoutData['raw']                ?? [];

        // ── Guard: must have a txid ───────────────────────────────────────────
        if (empty($txHash)) {
            Log::warning("PayoutVerificationService: order #{$order->id} — no tx_hash available.");
            return PayoutVerificationResult::missing(
                'No payout transaction hash available from provider.',
            );
        }

        $execution = ProviderExecution::where('order_id', $order->id)->first();

        // ── Upsert the BlockchainPayout record ────────────────────────────────
        $payout = $this->upsertPayoutRecord(
            $order,
            $execution,
            $txHash,
            $address,
            $currency,
            $network,
            $amount,
            $confs,
            $raw,
        );

        // ── Run the 5 verification checks ─────────────────────────────────────
        $checks = $this->runChecks($order, $payout);

        // ── Persist check results onto the payout record ──────────────────────
        $newStatus = $this->resolvePayoutStatus($payout, $checks, $confs);
        $notes     = $this->buildNotes($checks);

        $payout->update(array_merge($checks, [
            'status'             => $newStatus,
            'verification_notes' => $notes ?: null,
            'verified_at'        => ($newStatus === BlockchainPayout::STATUS_VERIFIED) ? now() : $payout->verified_at,
        ]));

        Log::info(sprintf(
            'PayoutVerificationService: order #%d tx=%s status=%s notes=%s',
            $order->id,
            $txHash,
            $newStatus,
            $notes ?: 'ok',
        ));

        return match ($newStatus) {
            BlockchainPayout::STATUS_VERIFIED   => PayoutVerificationResult::verified($payout),
            BlockchainPayout::STATUS_CONFIRMING,
            BlockchainPayout::STATUS_DETECTED   => PayoutVerificationResult::pendingConfirmations($payout, $confs, $payout->required_confirmations),
            default                              => PayoutVerificationResult::failed($payout, $notes),
        };
    }

    // ── Verification checks ───────────────────────────────────────────────────

    /**
     * Run each of the 5 checks and return a map of the boolean results.
     * Each check is independent — a failure in one does not skip the others.
     *
     * @return array{
     *   address_verified: bool,
     *   network_verified: bool,
     *   currency_verified: bool,
     *   amount_verified: bool,
     *   confirmations_verified: bool,
     * }
     */
    private function runChecks(Order $order, BlockchainPayout $payout): array
    {
        $order->loadMissing(['buyCurrency', 'buyNetwork']);

        return [
            'address_verified'       => $this->checkAddress($payout),
            'network_verified'       => $this->checkNetwork($order, $payout),
            'currency_verified'      => $this->checkCurrency($order, $payout),
            'amount_verified'        => $this->checkAmount($payout),
            'confirmations_verified' => $payout->hasEnoughConfirmations(),
        ];
    }

    /**
     * Check 1: payout_address must match order.destination_address.
     * EVM addresses compared case-insensitively.
     */
    private function checkAddress(BlockchainPayout $payout): bool
    {
        return $payout->isAddressMatch();
    }

    /**
     * Check 2: payout network must match the order's buy_network.
     */
    private function checkNetwork(Order $order, BlockchainPayout $payout): bool
    {
        if (empty($payout->network_identifier)) {
            return false; // no network info from provider
        }

        $expectedNetwork = $order->buyNetwork?->identifier ?? '';

        if (empty($expectedNetwork)) {
            // Order has no explicit network requirement — can't verify, treat as ok
            return true;
        }

        return strtoupper($payout->network_identifier) === strtoupper($expectedNetwork);
    }

    /**
     * Check 3: payout currency must match the order's buy_currency.
     */
    private function checkCurrency(Order $order, BlockchainPayout $payout): bool
    {
        if (empty($payout->currency_code)) {
            return false;
        }

        $expectedCurrency = $order->buyCurrency?->code ?? '';

        if (empty($expectedCurrency)) {
            return true; // can't verify
        }

        // Strip network suffix for comparison: 'USDT-TRC20' → 'USDT'
        $payoutBase   = strtoupper(explode('-', $payout->currency_code, 2)[0]);
        $expectedBase = strtoupper(explode('-', $expectedCurrency, 2)[0]);

        return $payoutBase === $expectedBase;
    }

    /**
     * Check 4: received_amount must be within tolerance of expected_amount.
     * Uses config('exchange.deposit_amount_tolerance.tolerance_percent').
     */
    private function checkAmount(BlockchainPayout $payout): bool
    {
        if ($payout->received_amount === null) {
            return false; // amount not yet known
        }

        return $payout->isAmountWithinTolerance();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Create or update the BlockchainPayout record for this tx_hash + network.
     * Idempotent — called multiple times as confirmations arrive.
     */
    private function upsertPayoutRecord(
        Order $order,
        ?ProviderExecution $execution,
        string $txHash,
        ?string $address,
        ?string $currency,
        ?string $network,
        ?string $amount,
        int $confirmations,
        array $raw,
    ): BlockchainPayout {
        $networkIdentifier = strtoupper($network ?? $order->buyNetwork?->identifier ?? '');
        $requiredConfs     = $this->requiredConfirmations($networkIdentifier);

        $expectedAmount = (string) $order->buy_amount;
        $receivedAmount = $amount ?? null;

        $difference = ($receivedAmount !== null)
            ? bcsub($receivedAmount, $expectedAmount, 8)
            : '0.00000000';

        // Upsert by (tx_hash, network_identifier)
        $payout = BlockchainPayout::firstOrNew([
            'tx_hash'            => $txHash,
            'network_identifier' => $networkIdentifier ?: 'unknown',
        ]);

        // Only update mutable fields — never overwrite a 'verified' record with stale data
        if (! $payout->isVerified()) {
            $payout->fill([
                'order_id'               => $order->id,
                'provider_execution_id'  => $execution?->id,
                'currency_code'          => strtoupper($currency ?? $order->buyCurrency?->code ?? ''),
                'payout_address'         => $address ?? '',
                'expected_address'       => $order->destination_address ?? '',
                'expected_memo'          => $order->destination_memo,
                'received_amount'        => $receivedAmount,
                'expected_amount'        => $expectedAmount,
                'amount_difference'      => $difference,
                'confirmations'          => $confirmations,
                'required_confirmations' => $requiredConfs,
                'raw_data'               => $raw,
                'detected_at'            => $payout->detected_at ?? now(),
            ]);
        } else {
            // Already verified — only update confirmation count
            $payout->confirmations = $confirmations;
        }

        $payout->save();

        return $payout;
    }

    /**
     * Determine the final BlockchainPayout status from check results.
     */
    private function resolvePayoutStatus(
        BlockchainPayout $payout,
        array $checks,
        int $confirmations,
    ): string {
        // Address/currency mismatch is immediately critical
        if (! $checks['address_verified']) {
            return BlockchainPayout::STATUS_MISMATCH;
        }
        if (! $checks['currency_verified'] || ! $checks['network_verified']) {
            return BlockchainPayout::STATUS_MISMATCH;
        }

        // Amount below threshold
        if (! $checks['amount_verified']) {
            // Only flag amount_low if we have a received_amount — if null, stay pending
            if ($payout->received_amount !== null) {
                return BlockchainPayout::STATUS_AMOUNT_LOW;
            }
        }

        // Waiting for confirmations
        if (! $checks['confirmations_verified']) {
            return $confirmations > 0
                ? BlockchainPayout::STATUS_CONFIRMING
                : BlockchainPayout::STATUS_DETECTED;
        }

        // All checks pass
        if ($checks['address_verified'] &&
            $checks['network_verified'] &&
            $checks['currency_verified'] &&
            $checks['amount_verified'] &&
            $checks['confirmations_verified']
        ) {
            return BlockchainPayout::STATUS_VERIFIED;
        }

        return BlockchainPayout::STATUS_DETECTED;
    }

    /**
     * Build a human-readable notes string from failed checks.
     */
    private function buildNotes(array $checks): string
    {
        $failures = [];
        if (! $checks['address_verified'])       $failures[] = 'address mismatch';
        if (! $checks['network_verified'])        $failures[] = 'network mismatch';
        if (! $checks['currency_verified'])       $failures[] = 'currency mismatch';
        if (! $checks['amount_verified'])         $failures[] = 'amount outside tolerance';
        if (! $checks['confirmations_verified'])  $failures[] = 'insufficient confirmations';

        return empty($failures) ? '' : 'Failed checks: ' . implode(', ', $failures);
    }

    private function requiredConfirmations(string $networkIdentifier): int
    {
        $thresholds = config('exchange.confirmation_thresholds', []);
        return (int) ($thresholds[strtoupper($networkIdentifier)] ?? $thresholds['default'] ?? 1);
    }
}

// ── Value object ──────────────────────────────────────────────────────────────

/**
 * PayoutVerificationResult — immutable result of a payout verification run.
 */
readonly class PayoutVerificationResult
{
    public const OUTCOME_VERIFIED              = 'verified';
    public const OUTCOME_PENDING_CONFIRMATIONS = 'pending_confirmations';
    public const OUTCOME_FAILED                = 'failed';
    public const OUTCOME_MISSING               = 'missing';

    private function __construct(
        public string             $outcome,
        public ?BlockchainPayout  $payout,
        public ?string            $reason,
        public int                $confirmations,
        public int                $requiredConfirmations,
    ) {}

    public static function verified(BlockchainPayout $payout): self
    {
        return new self(self::OUTCOME_VERIFIED, $payout, null, $payout->confirmations, $payout->required_confirmations);
    }

    public static function pendingConfirmations(BlockchainPayout $payout, int $current, int $required): self
    {
        return new self(
            self::OUTCOME_PENDING_CONFIRMATIONS, $payout,
            "Waiting for confirmations: {$current}/{$required}",
            $current, $required,
        );
    }

    public static function failed(BlockchainPayout $payout, string $reason): self
    {
        return new self(self::OUTCOME_FAILED, $payout, $reason, $payout->confirmations, $payout->required_confirmations);
    }

    public static function missing(string $reason): self
    {
        return new self(self::OUTCOME_MISSING, null, $reason, 0, 1);
    }

    public function isVerified(): bool              { return $this->outcome === self::OUTCOME_VERIFIED; }
    public function isPendingConfirmations(): bool  { return $this->outcome === self::OUTCOME_PENDING_CONFIRMATIONS; }
    public function isFailed(): bool                { return $this->outcome === self::OUTCOME_FAILED; }
    public function isMissing(): bool               { return $this->outcome === self::OUTCOME_MISSING; }
    public function needsReconciliation(): bool     { return $this->isFailed() || $this->isMissing(); }
}
