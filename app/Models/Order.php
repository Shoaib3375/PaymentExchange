<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * An Order is the canonical record of a customer's conversion request.
 *
 * It is always created from an accepted Quote (Step 2).
 * Amounts are locked from the quote at creation and must never be silently
 * changed (rule 13 of 18_agent_instructions.md).
 *
 * Status lifecycle (05_domain_model.md):
 *   awaiting_deposit → deposit_detected → deposit_confirmed
 *   → risk_review (optional) → provider_execution_pending → provider_executed
 *   → settlement_pending → completed
 *   → failed | cancelled | refund_pending | refunded
 *
 * @property int         $id
 * @property string      $uuid
 * @property int|null    $user_id               NULL for guest orders
 * @property string|null $guest_token_hash      sha256 of the guest token (guest orders only)
 * @property string|null $guest_email
 * @property string|null $refund_address
 * @property string|null $created_from_country
 * @property int         $quote_id
 * @property int         $sell_currency_id
 * @property int|null    $sell_network_id
 * @property int         $buy_currency_id
 * @property int|null    $buy_network_id
 * @property string      $sell_amount
 * @property string      $buy_amount
 * @property string      $fee_amount
 * @property string      $rate
 * @property string|null $destination_address
 * @property string|null $destination_memo
 * @property string|null $deposit_address
 * @property string|null $deposit_txid
 * @property int         $deposit_confirmations
 * @property string|null $settlement_txid
 * @property int|null    $provider_id
 * @property string|null $provider_execution_id
 * @property string      $risk_status
 * @property string|null $idempotency_key
 * @property string      $status
 * @property string      $reconciliation_status
 */
class Order extends Model
{
    /** All valid status values. Must stay in sync with the migration enum. */
    public const STATUSES = [
        'awaiting_deposit',
        'deposit_detected',
        'deposit_confirmed',
        'risk_review',
        'provider_execution_pending',
        'provider_executed',
        'settlement_pending',
        'completed',
        'failed',
        'cancelled',
        'refund_pending',
        'refunded',
        // M6–M10 operational states (non-terminal — do not mean funds are lost)
        'provider_hold',             // M6: provider flagged tx for AML/KYC review
        'amount_mismatch',           // M9: customer sent wrong amount
        'reconciliation_required',   // M10: provider API unavailable or unknown status
        // M11 payout verification states (transient — should resolve quickly)
        'payout_pending',            // M11: payout txid obtained; on-chain check in progress
        'payout_verified',           // M11: all 5 checks passed; completing imminently
    ];

    /** Terminal statuses — no further transitions allowed. */
    public const TERMINAL_STATUSES = [
        'completed',
        'failed',
        'refunded',
    ];

    /**
     * Statuses that are operational holds — not terminal, not progressing.
     * These require human or automated intervention before resuming.
     */
    public const HOLD_STATUSES = [
        'provider_hold',
        'amount_mismatch',
        'reconciliation_required',
    ];

    /**
     * Statuses the M10 SyncProviderStatuses job should actively poll.
     * Excludes terminal statuses, hold statuses, and initial awaiting_deposit
     * (deposit has not arrived yet, no provider execution to poll).
     */
    public const MONITORABLE_STATUSES = [
        'deposit_confirmed',
        'provider_execution_pending',
        'provider_executed',
        'settlement_pending',
        'payout_pending',            // M11: actively verifying payout
        // Also poll these holds in case provider has resolved them
        'provider_hold',
        'reconciliation_required',
    ];

    /** The allowed forward transitions (from → [allowed to]). */
    public const TRANSITIONS = [
        'awaiting_deposit'           => ['deposit_detected', 'amount_mismatch', 'cancelled', 'failed'],
        'deposit_detected'           => ['deposit_confirmed', 'amount_mismatch', 'risk_review', 'failed'],
        'deposit_confirmed'          => ['risk_review', 'provider_execution_pending', 'failed'],
        'risk_review'                => ['provider_execution_pending', 'refund_pending', 'failed'],
        'provider_execution_pending' => ['provider_executed', 'provider_hold', 'reconciliation_required', 'failed'],
        'provider_executed'          => ['settlement_pending', 'failed'],
        'settlement_pending'         => ['payout_pending', 'reconciliation_required', 'failed'],
        'payout_pending'             => ['payout_verified', 'reconciliation_required', 'failed'],
        'payout_verified'            => ['completed', 'failed'],
        'completed'                  => [],
        'failed'                     => ['refund_pending'],
        'cancelled'                  => ['refund_pending'],
        'refund_pending'             => ['refunded', 'failed'],
        'refunded'                   => [],
        // M6–M10 hold states — each can resume or go to refund/fail
        'provider_hold'              => ['provider_execution_pending', 'refund_pending', 'failed'],
        'amount_mismatch'            => ['awaiting_deposit', 'refund_pending', 'failed'],
        'reconciliation_required'    => ['provider_execution_pending', 'settlement_pending', 'payout_pending', 'refund_pending', 'failed'],
    ];

    protected $fillable = [
        'uuid',
        'user_id',
        'quote_id',
        'sell_currency_id',
        'sell_network_id',
        'buy_currency_id',
        'buy_network_id',
        'sell_amount',
        'buy_amount',
        'fee_amount',
        'rate',
        'destination_address',
        'destination_memo',
        'deposit_address',
        'deposit_txid',
        'deposit_confirmations',
        'settlement_txid',
        'provider_id',
        'provider_execution_id',
        'risk_status',
        'idempotency_key',
        'created_from_ip',
        'guest_token_hash',
        'guest_email',
        'refund_address',
        'created_from_country',
        'status',
        'reconciliation_status',
        'deposit_detected_at',
        'deposit_confirmed_at',
        'provider_executed_at',
        'completed_at',
        'manual_review_reason',
        'manual_review_at',
    ];

    /** Never serialise the guest token hash. */
    protected $hidden = ['guest_token_hash'];

    protected function casts(): array
    {
        return [
            'sell_amount'           => 'decimal:8',
            'buy_amount'            => 'decimal:8',
            'fee_amount'            => 'decimal:8',
            'rate'                  => 'decimal:8',
            'deposit_confirmations' => 'integer',
            'deposit_detected_at'   => 'datetime',
            'deposit_confirmed_at'  => 'datetime',
            'provider_executed_at'  => 'datetime',
            'completed_at'          => 'datetime',
            'manual_review_at'      => 'datetime',
        ];
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->uuid)) {
                $order->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function sellCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'sell_currency_id');
    }

    public function buyCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'buy_currency_id');
    }

    public function sellNetwork(): BelongsTo
    {
        return $this->belongsTo(Network::class, 'sell_network_id');
    }

    public function buyNetwork(): BelongsTo
    {
        return $this->belongsTo(Network::class, 'buy_network_id');
    }

    public function blockchainDeposits(): HasMany
    {
        return $this->hasMany(BlockchainDeposit::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('created_at');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isGuest(): bool
    {
        return $this->user_id === null;
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function canTransitionTo(string $newStatus): bool
    {
        return in_array($newStatus, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isAwaitingDeposit(): bool   { return $this->status === 'awaiting_deposit'; }
    public function isCompleted(): bool          { return $this->status === 'completed'; }
    public function isFailed(): bool             { return $this->status === 'failed'; }
    public function isCancelled(): bool          { return $this->status === 'cancelled'; }
    public function isRefunded(): bool           { return $this->status === 'refunded'; }
    public function isInRiskReview(): bool       { return $this->status === 'risk_review'; }

    // M6–M10 hold state helpers
    public function isProviderHold(): bool            { return $this->status === 'provider_hold'; }
    public function isAmountMismatch(): bool           { return $this->status === 'amount_mismatch'; }
    public function isReconciliationRequired(): bool   { return $this->status === 'reconciliation_required'; }
    public function isOnHold(): bool                   { return in_array($this->status, self::HOLD_STATUSES, true); }
    public function isPayoutPending(): bool            { return $this->status === 'payout_pending'; }
    public function isPayoutVerified(): bool           { return $this->status === 'payout_verified'; }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeActive($query)
    {
        return $query->whereNotIn('status', self::TERMINAL_STATUSES);
    }

    /**
     * Scope: orders that the M10 SyncProviderStatuses job should poll.
     *
     * Includes all non-terminal orders that have a provider execution ID
     * and are in a status where the provider might have new information.
     * Excludes awaiting_deposit (no execution yet) and terminal orders.
     */
    public function scopeMonitorable($query)
    {
        return $query->whereIn('status', self::MONITORABLE_STATUSES)
            ->whereNotNull('provider_execution_id');
    }

    // ── Route model binding ───────────────────────────────────────────────────

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
