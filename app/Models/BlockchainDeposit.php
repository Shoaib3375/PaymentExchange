<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Represents a single on-chain transaction detected at a provider deposit address.
 *
 * This is the M9 deposit monitoring record — separate from `orders.deposit_txid`
 * (which is a convenience denormalization on the order row).
 *
 * The status lifecycle:
 *   detected → confirming → confirmed
 *                         → underpaid     (amount < expected beyond tolerance)
 *                         → overpaid      (amount > expected beyond tolerance)
 *                         → mismatch      (generic amount mismatch)
 *
 * Design rules (M9 spec):
 *   - received_amount is the ACTUAL on-chain amount — never assumed equal to expected.
 *   - confirmed status requires confirmations >= required_confirmations.
 *   - amount_difference is pre-computed for fast querying.
 *   - Never float — all amounts are decimal strings.
 *
 * @property int         $id
 * @property int         $order_id
 * @property string      $tx_hash
 * @property string      $network_identifier
 * @property string      $currency_code
 * @property string      $deposit_address
 * @property string      $received_amount
 * @property string      $expected_amount
 * @property string      $amount_difference
 * @property int         $confirmations
 * @property int         $required_confirmations
 * @property string      $status
 * @property array|null  $raw_data
 * @property \Carbon\Carbon $detected_at
 * @property \Carbon\Carbon|null $confirmed_at
 */
class BlockchainDeposit extends Model
{
    public const STATUSES = [
        'detected',
        'confirming',
        'confirmed',
        'mismatch',
        'overpaid',
        'underpaid',
    ];

    public const TERMINAL_STATUSES = [
        'confirmed',
        'mismatch',
        'overpaid',
        'underpaid',
    ];

    protected $fillable = [
        'order_id',
        'tx_hash',
        'network_identifier',
        'currency_code',
        'deposit_address',
        'from_address',
        'block_number',
        'received_amount',
        'expected_amount',
        'amount_difference',
        'confirmations',
        'required_confirmations',
        'status',
        'raw_data',
        'detected_at',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'received_amount'        => 'decimal:8',
            'expected_amount'        => 'decimal:8',
            'amount_difference'      => 'decimal:8',
            'confirmations'          => 'integer',
            'required_confirmations' => 'integer',
            'raw_data'               => 'array',
            'detected_at'            => 'datetime',
            'confirmed_at'           => 'datetime',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isDetected(): bool    { return $this->status === 'detected'; }
    public function isConfirming(): bool  { return $this->status === 'confirming'; }
    public function isConfirmed(): bool   { return $this->status === 'confirmed'; }
    public function isMismatch(): bool    { return in_array($this->status, ['mismatch', 'overpaid', 'underpaid'], true); }
    public function isTerminal(): bool    { return in_array($this->status, self::TERMINAL_STATUSES, true); }

    /**
     * True when confirmations have reached the required threshold.
     */
    public function hasEnoughConfirmations(): bool
    {
        return $this->confirmations >= $this->required_confirmations;
    }

    /**
     * True when the received amount matches the expected amount within the
     * configured tolerance.
     */
    public function isAmountWithinTolerance(): bool
    {
        $tolerancePercent = (string) config('exchange.deposit_amount_tolerance.tolerance_percent', '0.01');
        $tolerance        = bcmul(
            (string) $this->expected_amount,
            bcdiv($tolerancePercent, '100', 10),
            8,
        );

        $diff = bcabs((string) $this->amount_difference);

        return bccomp($diff, $tolerance, 8) <= 0;
    }

    /**
     * True when the received amount is greater than expected (beyond tolerance).
     */
    public function isOverpaid(): bool
    {
        if ($this->isAmountWithinTolerance()) {
            return false;
        }
        return bccomp((string) $this->received_amount, (string) $this->expected_amount, 8) > 0;
    }

    /**
     * True when the received amount is less than expected (beyond tolerance).
     */
    public function isUnderpaid(): bool
    {
        if ($this->isAmountWithinTolerance()) {
            return false;
        }
        return bccomp((string) $this->received_amount, (string) $this->expected_amount, 8) < 0;
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopePending($query)
    {
        return $query->whereIn('status', ['detected', 'confirming']);
    }

    public function scopeNeedsConfirmations($query)
    {
        return $query->whereIn('status', ['detected', 'confirming'])
            ->whereColumn('confirmations', '<', 'required_confirmations');
    }
}

/**
 * Pure-PHP bcmath absolute value helper (bcmath has no bcabs).
 */
if (! function_exists('bcabs')) {
    function bcabs(string $value): string
    {
        return str_starts_with($value, '-') ? ltrim($value, '-') : $value;
    }
}
