<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class DepositRequest extends Model
{
    use LogsActivity;

    protected $fillable = [
        'reference',
        'user_id',
        'currency_id',
        'wallet_address_id',
        'amount',
        'transaction_hash',
        'proof_document',
        'note',
        'status',
        'admin_notes',
        'confirmed_by',
        'confirmed_at'
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:8',
            'confirmed_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Allow-list (H8): no proof document, note or admin free text.
        return LogOptions::defaults()
            ->logOnly(['reference', 'user_id', 'currency_id', 'wallet_address_id', 'amount', 'transaction_hash', 'status', 'confirmed_by', 'confirmed_at'])
            ->logOnlyDirty();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function walletAddress(): BelongsTo
    {
        return $this->belongsTo(WalletAddress::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public static function generateReference(): string
    {
        return 'DEP-' . strtoupper(uniqid());
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeConfirmed($query)
    {
        return $query->where('status', 'confirmed');
    }
}
