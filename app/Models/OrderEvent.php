<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable append-only record of every Order status transition.
 *
 * Rules:
 *   - Never update or delete an OrderEvent.
 *   - Every financial state change must produce an event (18_agent_instructions.md).
 *   - metadata stores structured context (txid, provider response, risk notes).
 *
 * @property int         $id
 * @property int         $order_id
 * @property string|null $from_status
 * @property string      $to_status
 * @property string      $actor_type    'user' | 'admin' | 'system' | 'provider'
 * @property int|null    $actor_id
 * @property string|null $reason
 * @property array|null  $metadata
 * @property \Carbon\Carbon $created_at
 */
class OrderEvent extends Model
{
    // No updated_at — append-only
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'from_status',
        'to_status',
        'actor_type',
        'actor_id',
        'reason',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata'   => 'array',
            'created_at' => 'datetime',
        ];
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        // Enforce append-only: block all updates and deletes
        static::updating(function () {
            throw new \LogicException('OrderEvent records are immutable and cannot be updated.');
        });

        static::deleting(function () {
            throw new \LogicException('OrderEvent records are immutable and cannot be deleted.');
        });

        static::creating(function (OrderEvent $event) {
            if (empty($event->created_at)) {
                $event->created_at = now();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
