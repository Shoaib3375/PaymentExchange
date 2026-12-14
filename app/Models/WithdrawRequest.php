<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class WithdrawRequest extends Model
{
    use LogsActivity;

    protected $fillable = [
        'reference',
        'user_id',
        'currency_id',
        'amount',
        'fee_amount',
        'net_amount',
        'withdrawal_address',
        'withdrawal_details',
        'note',
        'status',
        'admin_notes',
        'transaction_hash',
        'approved_by',
        'approved_at',
        'processed_by',
        'processed_at',
        'rejected_by',
        'rejected_at',
        'funds_reserved_at',
    ];

    protected function casts(): array
    {
        return [
            'funds_reserved_at' => 'datetime',
            'amount' => 'decimal:8',
            'fee_amount' => 'decimal:8',
            'net_amount' => 'decimal:8',
            'withdrawal_details' => 'array',
            'approved_at' => 'datetime',
            'processed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Allow-list (H8): no address, details, note or admin free text.
        return LogOptions::defaults()
            ->logOnly(['reference', 'user_id', 'currency_id', 'amount', 'fee_amount', 'net_amount', 'status', 'transaction_hash', 'approved_by', 'approved_at', 'processed_by', 'processed_at'])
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

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public static function generateReference(): string
    {
        return 'WTH-' . strtoupper(uniqid());
    }

    public function calculateFee(): string
    {
        $currency = $this->currency;
        
        if ($currency->sell_fixed_charge > 0) {
            $fixedFee = $currency->sell_fixed_charge;
        } else {
            $fixedFee = '0';
        }

        if ($currency->sell_percent_charge > 0) {
            $percentFee = bcmul($this->amount, bcdiv($currency->sell_percent_charge, '100', 8), 8);
        } else {
            $percentFee = '0';
        }

        return bcadd($fixedFee, $percentFee, 8);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }
}
