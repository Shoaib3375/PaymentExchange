<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Provider-side execution record.
 *
 * One row per provider execution attempt. The unique constraint on
 * provider_execution_id prevents the same execution being processed twice
 * (idempotency rule 11 from 18_agent_instructions.md).
 *
 * @property int         $id
 * @property int         $order_id
 * @property int         $provider_id
 * @property string      $provider_execution_id
 * @property string      $status
 * @property string|null $executed_sell_amount
 * @property string|null $executed_buy_amount
 * @property string|null $settlement_txid
 * @property array|null  $raw_response
 * @property \Carbon\Carbon|null $executed_at
 */
class ProviderExecution extends Model
{
    protected $fillable = [
        'order_id',
        'provider_id',
        'provider_execution_id',
        'status',
        'intent_state',
        'client_reference',
        'attempt',
        'executed_sell_amount',
        'executed_buy_amount',
        'settlement_txid',
        'raw_response',
        'executed_at',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'executed_sell_amount' => 'decimal:8',
            'executed_buy_amount'  => 'decimal:8',
            'raw_response'         => 'array',
            'executed_at'          => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(LiquidityProvider::class, 'provider_id');
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }
}
