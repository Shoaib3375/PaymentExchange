<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * UnmatchedDeposit — a deposit that could not be matched to an order or that
 * failed the asset/network gate.
 *
 * Reason values:
 *   missing_amount   — payload had no amount field
 *   asset_mismatch   — deposited asset does not match order's sell currency
 *   network_mismatch — network of deposit does not match order's sell network
 *   late_deposit     — order is in a terminal state
 *   no_matching_order — no order was found for the deposit address
 *
 * Financial rule: no wallet credits or debits are made from this table.
 * A human with 'provider.execution.resolve' permission decides what to do.
 *
 * @property int         $id
 * @property string      $uuid
 * @property int|null    $order_id
 * @property string      $deposit_address
 * @property string|null $tx_hash
 * @property string|null $network_identifier
 * @property string|null $received_amount
 * @property string|null $declared_amount
 * @property string      $reason
 * @property array|null  $raw_payload
 */
class UnmatchedDeposit extends Model
{
    protected $fillable = [
        'uuid',
        'order_id',
        'deposit_address',
        'tx_hash',
        'network_identifier',
        'received_amount',
        'declared_amount',
        'reason',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'raw_payload' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (UnmatchedDeposit $deposit) {
            if (empty($deposit->uuid)) {
                $deposit->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
