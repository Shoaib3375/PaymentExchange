<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Junction between a Currency (asset) and a Network.
 *
 * Stores per-network configuration: contract address, decimal precision,
 * deposit/withdrawal limits and fee.
 *
 * Rule: never assume an asset is available on every network.
 * Only rows in this table define valid asset+network combinations.
 *
 * @property int    $id
 * @property int    $currency_id
 * @property int    $network_id
 * @property string|null $contract_address
 * @property int    $decimals
 * @property string $min_deposit
 * @property string|null $max_deposit
 * @property string $min_withdrawal
 * @property string|null $max_withdrawal
 * @property string $withdrawal_fee
 * @property bool   $deposit_enabled
 * @property bool   $withdrawal_enabled
 */
class AssetNetwork extends Model
{
    protected $fillable = [
        'currency_id',
        'network_id',
        'contract_address',
        'decimals',
        'min_deposit',
        'max_deposit',
        'min_withdrawal',
        'max_withdrawal',
        'withdrawal_fee',
        'deposit_enabled',
        'withdrawal_enabled',
    ];

    /**
     * FE-M01 registry columns are internal: hidden so serialising this model
     * (toArray/JSON) keeps its pre-registry shape. They are not mass-assignable.
     */
    protected $hidden = [
        'contract_address_normalized',
        'is_native',
        'status',
        'required_confirmations',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_native'              => 'boolean',
            'required_confirmations' => 'integer',
            'metadata'               => 'array',
            'decimals'           => 'integer',
            'min_deposit'        => 'decimal:8',
            'max_deposit'        => 'decimal:8',
            'min_withdrawal'     => 'decimal:8',
            'max_withdrawal'     => 'decimal:8',
            'withdrawal_fee'     => 'decimal:8',
            'deposit_enabled'    => 'boolean',
            'withdrawal_enabled' => 'boolean',
        ];
    }

    // ── Relationships ────────────────────────────────────────────────────────

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    // ── Scopes ───────────────────────────────────────────────────────────────

    public function scopeDepositEnabled($query)
    {
        return $query->where('deposit_enabled', true);
    }

    public function scopeWithdrawalEnabled($query)
    {
        return $query->where('withdrawal_enabled', true);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Find the AssetNetwork for a given asset symbol + network identifier.
     * Returns null when the combination is not configured/supported.
     */
    public static function findSupported(string $currencyCode, string $networkIdentifier): ?self
    {
        return static::query()
            ->whereHas('currency', fn ($q) => $q->where('code', $currencyCode)->where('status', 'active'))
            ->whereHas('network', fn ($q) => $q->where('identifier', $networkIdentifier)->where('active', true))
            ->first();
    }

    /**
     * Returns true when this asset+network combination accepts deposits.
     */
    public function acceptsDeposits(): bool
    {
        return $this->deposit_enabled
            && $this->network->deposit_enabled
            && $this->network->active;
    }

    /**
     * Returns true when this asset+network combination allows withdrawals.
     */
    public function acceptsWithdrawals(): bool
    {
        return $this->withdrawal_enabled
            && $this->network->withdrawal_enabled
            && $this->network->active;
    }
}
