<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExchangeRequest extends Model
{
    protected $fillable = [
        'reference', 'user_id', 'guest_exchange_id', 'type',
        'from_currency_id', 'to_currency_id', 'amount', 'rate', 'fee', 'receive_amount',
        'proof_path', 'receiving_wallet_data', 'status', 'admin_notes', 'transaction_ref', 'transaction_reference', 'remarks',
        'reviewed_by', 'reviewed_at', 'completed_at', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:8',
            'rate' => 'decimal:8',
            'fee' => 'decimal:8',
            'receive_amount' => 'decimal:8',
            'receiving_wallet_data' => 'array',
            'reviewed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function guestExchange(): BelongsTo
    {
        return $this->belongsTo(GuestExchange::class);
    }

    public function fromCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'from_currency_id');
    }

    public function toCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'to_currency_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
