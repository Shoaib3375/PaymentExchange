<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BlockchainPayout — M11 payout verification record.
 *
 * One row per on-chain payout transaction sent by a provider to the customer.
 * An order is NOT marked COMPLETED until a BlockchainPayout with status=verified
 * exists for it.
 *
 * Status lifecycle:
 *   pending → detected → confirming → verified
 *          ↘ mismatch (address/currency wrong)
 *          ↘ amount_low (below expected beyond tolerance)
 *          ↘ failed (tx reverted)
 *
 * @property int         $id
 * @property int         $order_id
 * @property int|null    $provider_execution_id
 * @property string|null $tx_hash
 * @property string      $currency_code
 * @property string      $network_identifier
 * @property string      $payout_address
 * @property string      $expected_address
 * @property string|null $expected_memo
 * @property string|null $received_amount
 * @property string      $expected_amount
 * @property string      $amount_difference
 * @property int         $confirmations
 * @property int         $required_confirmations
 * @property bool        $address_verified
 * @property bool        $network_verified
 * @property bool        $currency_verified
 * @property bool        $amount_verified
 * @property bool        $confirmations_verified
 * @property string      $status
 * @property string|null $verification_notes
 * @property array|null  $raw_data
 */
class BlockchainPayout extends Model
{
    public const STATUS_PENDING    = 'pending';
    public const STATUS_DETECTED   = 'detected';
    public const STATUS_CONFIRMING = 'confirming';
    public const STATUS_VERIFIED   = 'verified';
    public const STATUS_MISMATCH   = 'mismatch';
    public const STATUS_AMOUNT_LOW = 'amount_low';
    public const STATUS_FAILED     = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_DETECTED,
        self::STATUS_CONFIRMING,
        self::STATUS_VERIFIED,
        self::STATUS_MISMATCH,
        self::STATUS_AMOUNT_LOW,
        self::STATUS_FAILED,
    ];

    /** Statuses that mean the payout is definitively bad — need reconciliation. */
    public const FAILED_STATUSES = [
        self::STATUS_MISMATCH,
        self::STATUS_AMOUNT_LOW,
        self::STATUS_FAILED,
    ];

    protected $fillable = [
        'order_id',
        'provider_execution_id',
        'tx_hash',
        'currency_code',
        'network_identifier',
        'payout_address',
        'expected_address',
        'expected_memo',
        'received_amount',
        'expected_amount',
        'amount_difference',
        'confirmations',
        'required_confirmations',
        'address_verified',
        'network_verified',
        'currency_verified',
        'amount_verified',
        'confirmations_verified',
        'status',
        'verification_notes',
        'raw_data',
        'block_number',
        'detected_at',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'received_amount'        => 'decimal:8',
            'expected_amount'        => 'decimal:8',
            'amount_difference'      => 'decimal:8',
            'confirmations'          => 'integer',
            'required_confirmations' => 'integer',
            'address_verified'       => 'boolean',
            'network_verified'       => 'boolean',
            'currency_verified'      => 'boolean',
            'amount_verified'        => 'boolean',
            'confirmations_verified' => 'boolean',
            'raw_data'               => 'array',
            'detected_at'            => 'datetime',
            'verified_at'            => 'datetime',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function providerExecution(): BelongsTo
    {
        return $this->belongsTo(ProviderExecution::class, 'provider_execution_id');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isPending(): bool    { return $this->status === self::STATUS_PENDING; }
    public function isDetected(): bool   { return $this->status === self::STATUS_DETECTED; }
    public function isConfirming(): bool { return $this->status === self::STATUS_CONFIRMING; }
    public function isVerified(): bool   { return $this->status === self::STATUS_VERIFIED; }
    public function isFailed(): bool     { return in_array($this->status, self::FAILED_STATUSES, true); }

    /**
     * True when the payout record is in a terminal problem state
     * and the order needs reconciliation.
     */
    public function requiresReconciliation(): bool
    {
        return in_array($this->status, self::FAILED_STATUSES, true);
    }

    // ── Verification helpers ──────────────────────────────────────────────────

    public function hasEnoughConfirmations(): bool
    {
        return $this->confirmations >= $this->required_confirmations;
    }

    /**
     * All five individual checks must pass for the payout to be considered verified.
     */
    public function allChecksPass(): bool
    {
        return $this->address_verified
            && $this->network_verified
            && $this->currency_verified
            && $this->amount_verified
            && $this->confirmations_verified;
    }

    /**
     * True when the payout address matches the order's expected destination.
     * Uses case-insensitive comparison for EVM addresses; exact for others.
     */
    public function isAddressMatch(): bool
    {
        if (empty($this->payout_address) || empty($this->expected_address)) {
            return false;
        }

        // EVM addresses are case-insensitive
        if (str_starts_with($this->expected_address, '0x')) {
            return strtolower($this->payout_address) === strtolower($this->expected_address);
        }

        return $this->payout_address === $this->expected_address;
    }

    /**
     * True when the received amount is within the configured tolerance of the expected.
     */
    public function isAmountWithinTolerance(): bool
    {
        if ($this->received_amount === null) {
            return false;
        }

        $tolerancePercent = (string) config('exchange.deposit_amount_tolerance.tolerance_percent', '0.01');
        $tolerance = bcmul(
            (string) $this->expected_amount,
            bcdiv($tolerancePercent, '100', 10),
            8,
        );

        $absDiff = str_starts_with((string) $this->amount_difference, '-')
            ? ltrim((string) $this->amount_difference, '-')
            : (string) $this->amount_difference;

        return bccomp($absDiff, $tolerance, 8) <= 0;
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopePending($query)
    {
        return $query->whereIn('status', [
            self::STATUS_PENDING,
            self::STATUS_DETECTED,
            self::STATUS_CONFIRMING,
        ]);
    }

    public function scopeUnverified($query)
    {
        return $query->whereNotIn('status', [self::STATUS_VERIFIED]);
    }
}
