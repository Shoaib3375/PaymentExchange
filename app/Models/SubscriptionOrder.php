<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionOrder extends Model
{
    protected $fillable = [
        'reference', 'user_id', 'service_name', 'service_provider',
        'service_category', 'plan_label', 'amount_usd', 'amount_bdt',
        'account_email', 'payment_method', 'proof_path',
        'status', 'admin_notes', 'reviewed_by', 'reviewed_at',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
