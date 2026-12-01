<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Represents a blockchain network (TRC-20, ERC-20, SOL, etc.).
 *
 * @property int    $id
 * @property string $name
 * @property string $identifier          Short code used in API / config (e.g. "TRC20")
 * @property string|null $chain_id       EVM chain id where applicable
 * @property int    $required_confirmations
 * @property bool   $deposit_enabled
 * @property bool   $withdrawal_enabled
 * @property bool   $active
 */
class Network extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'identifier',
        'chain_id',
        'required_confirmations',
        'deposit_enabled',
        'withdrawal_enabled',
        'active',
    ];

    /** FE-M01 registry columns are internal: hidden to keep the serialised shape unchanged. */
    protected $hidden = ['code', 'family'];

    protected function casts(): array
    {
        return [
            'required_confirmations' => 'integer',
            'deposit_enabled'        => 'boolean',
            'withdrawal_enabled'     => 'boolean',
            'active'                 => 'boolean',
        ];
    }

    // ── Relationships ────────────────────────────────────────────────────────

    public function currencies(): BelongsToMany
    {
        return $this->belongsToMany(Currency::class, 'asset_networks')
            ->withPivot([
                'contract_address',
                'decimals',
                'min_deposit',
                'max_deposit',
                'min_withdrawal',
                'max_withdrawal',
                'withdrawal_fee',
                'deposit_enabled',
                'withdrawal_enabled',
            ])
            ->withTimestamps();
    }

    public function assetNetworks(): HasMany
    {
        return $this->hasMany(AssetNetwork::class);
    }

    public function walletAddresses(): HasMany
    {
        return $this->hasMany(WalletAddress::class);
    }

    // ── Scopes ───────────────────────────────────────────────────────────────

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }

    public function scopeDepositEnabled($query)
    {
        return $query->where('active', true)->where('deposit_enabled', true);
    }

    public function scopeWithdrawalEnabled($query)
    {
        return $query->where('active', true)->where('withdrawal_enabled', true);
    }
}
