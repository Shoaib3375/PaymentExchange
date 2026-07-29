<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuestExchange extends Model
{
    protected $fillable = [
        'reference', 'give_currency_id', 'receive_currency_id', 'amount',
        'receiving_address', 'receiving_account_name', 'full_name', 'national_id_number',
        'id_document_path', 'payment_proof_path', 'email', 'wants_account',
        'temp_password_hash', 'password_reset_deadline', 'account_activated_at',
        'converted_user_id', 'status',
    ];

    protected $hidden = ['national_id_number', 'temp_password_hash'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:8',
            'wants_account' => 'boolean',
            'national_id_number' => 'encrypted',
            'password_reset_deadline' => 'datetime',
            'account_activated_at' => 'datetime',
        ];
    }

    public function giveCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'give_currency_id');
    }

    public function receiveCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'receive_currency_id');
    }

    public function exchangeRequest(): BelongsTo
    {
        return $this->belongsTo(ExchangeRequest::class);
    }

    public function convertedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'converted_user_id');
    }
}
