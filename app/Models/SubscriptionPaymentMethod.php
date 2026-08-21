<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPaymentMethod extends Model
{
    protected $fillable = [
        'method_type',
        'method_name',
        'account_number',
        'account_label',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function getFullAccountAttribute(): string
    {
        $account = $this->account_number;
        if ($this->account_label) {
            $account .= ' ' . $this->account_label;
        }
        return $account;
    }
}
