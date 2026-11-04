<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tracks Tatum address webhook subscriptions per order+network.
 *
 * @property int         $id
 * @property int         $order_id
 * @property string      $deposit_address
 * @property string      $network_identifier
 * @property string|null $tatum_subscription_id
 * @property string      $status              pending|active|failed|cancelled
 * @property \Carbon\Carbon|null $last_polled_at
 * @property int         $failure_count
 * @property string|null $last_error
 */
class TatumWebhookSubscription extends Model
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'order_id',
        'deposit_address',
        'network_identifier',
        'tatum_subscription_id',
        'status',
        'last_polled_at',
        'failure_count',
        'last_error',
    ];

    protected $casts = [
        'last_polled_at' => 'datetime',
        'failure_count'  => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function markActive(string $subscriptionId): void
    {
        $this->update([
            'status'                => self::STATUS_ACTIVE,
            'tatum_subscription_id' => $subscriptionId,
            'failure_count'         => 0,
            'last_error'            => null,
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status'        => self::STATUS_FAILED,
            'failure_count' => $this->failure_count + 1,
            'last_error'    => $error,
        ]);
    }

    public function markCancelled(): void
    {
        $this->update(['status' => self::STATUS_CANCELLED]);
    }

    public function touchPolled(): void
    {
        $this->update(['last_polled_at' => now()]);
    }
}
