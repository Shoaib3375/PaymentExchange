<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A single row in the jurisdiction eligibility matrix.
 *
 * Rules (09_risk_compliance.md):
 *   - Never hard-code jurisdiction rules in application logic.
 *   - The most specific matching rule wins (country > '*').
 *
 * @property int    $id
 * @property string $country_code
 * @property string $customer_type
 * @property string $product
 * @property string $asset_code
 * @property bool   $allowed
 * @property int    $kyc_level_required
 * @property string|null $daily_limit
 * @property string|null $monthly_limit
 * @property string|null $per_transaction_limit
 * @property bool   $manual_review_required
 * @property string|null $reason
 * @property bool   $active
 */
class JurisdictionRule extends Model
{
    protected $fillable = [
        'country_code',
        'customer_type',
        'product',
        'asset_code',
        'allowed',
        'kyc_level_required',
        'daily_limit',
        'monthly_limit',
        'per_transaction_limit',
        'manual_review_required',
        'reason',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'allowed'                => 'boolean',
            'kyc_level_required'     => 'integer',
            'daily_limit'            => 'decimal:2',
            'monthly_limit'          => 'decimal:2',
            'per_transaction_limit'  => 'decimal:2',
            'manual_review_required' => 'boolean',
            'active'                 => 'boolean',
        ];
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
