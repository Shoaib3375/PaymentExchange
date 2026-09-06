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
 * @property int         $user_id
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
    ];

    /** Terminal statuses — no further transitions allowed. */
    public const TERMINAL_STATUSES = [
        'completed',
        'failed',
        'refunded',
    ];

    /** The allowed forward transitions (from → [allowed to]). */
    public const TRANSITIONS = [
        'awaiting_deposit'           => ['deposit_detected', 'cancelled', 'failed'],
        'deposit_detected'           => ['deposit_confirmed', 'risk_review', 'failed'],
        'deposit_confirmed'          => ['risk_review', 'provider_execution_pending', 'failed'],
        'risk_review'                => ['provider_execution_pending', 'refund_pending', 'failed'],
        'provider_execution_pending' => ['provider_executed', 'failed'],
        'provider_executed'          => ['settlement_pending', 'failed'],
        'settlement_pending'         => ['completed', 'failed'],
        'completed'                  => [],
        'failed'                     => ['refund_pending'],
        'cancelled'                  => ['refund_pending'],
        'refund_pending'             => ['refunded', 'failed'],
        'refunded'                   => [],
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
        'status',
        'reconciliation_status',
        'deposit_detected_at',
        'deposit_confirmed_at',
        'provider_executed_at',
        'completed_at',
    ];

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

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('created_at');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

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

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeActive($query)
    {
        return $query->whereNotIn('status', self::TERMINAL_STATUSES);
    }

    // ── Route model binding ───────────────────────────────────────────────────

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
