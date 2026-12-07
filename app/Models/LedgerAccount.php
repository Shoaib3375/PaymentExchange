<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A single account in the chart of accounts.
 *
 * Balance is derived from ledger_postings — never stored directly.
 * This ensures the balance is always consistent with the immutable posting history.
 *
 * @property int    $id
 * @property string $code           Unique human-readable code
 * @property string $name
 * @property string $owner_type     'user' | 'platform' | 'provider'
 * @property int|null $owner_id
 * @property int    $currency_id
 * @property string $account_type
 * @property bool   $allow_negative
 * @property bool   $active
 */
class LedgerAccount extends Model
{
    /** Account types that are allowed to carry a negative balance. */
    public const NEGATIVE_ALLOWED_TYPES = [
        'customer_liability',
        'provider_payable',
        'refund_liability',
        'platform_treasury',  // can be debited (incoming funds) before any credits
        'fee_revenue',        // accumulates credits over time
        'provider_expense',   // accumulates debits over time
        'network_expense',    // accumulates debits over time
        'provider_receivable',// funds sent out before settlement returns
    ];

    protected $fillable = [
        'code',
        'name',
        'owner_type',
        'owner_id',
        'currency_id',
        'account_type',
        'allow_negative',
        'active',
        // FE-M02 chart-of-accounts columns
        'account_type_code', 'account_class', 'normal_side', 'parent_id', 'purpose', 'engine',
        'dim_provider_id', 'dim_treasury_id', 'dim_exchange_id',
    ];

    /** FE-M02 columns are internal: hidden so existing JSON shapes stay unchanged. */
    protected $hidden = [
        'account_type_code', 'account_class', 'normal_side', 'parent_id', 'purpose', 'engine',
        'dim_provider_id', 'dim_treasury_id', 'dim_exchange_id', 'asset_network_id',
    ];

    protected static function booted(): void
    {
        static::deleting(function (LedgerAccount $account) {
            if ($account->postings()->exists()) {
                throw new \LogicException('A ledger account with postings cannot be deleted.');
            }
        });
    }

    public function isV2(): bool
    {
        return ($this->getAttribute('engine') ?? 'legacy') === 'v2';
    }

    /** Optional custody network tag (Phase 1b D6c). Not mass-assignable: tagged by audited runbook only. */
    public function assetNetwork(): BelongsTo
    {
        return $this->belongsTo(AssetNetwork::class);
    }

    public function accountType(): BelongsTo
    {
        return $this->belongsTo(LedgerAccountType::class, 'account_type_code', 'code');
    }

    protected function casts(): array
    {
        return [
            'allow_negative' => 'boolean',
            'active'         => 'boolean',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function postings(): HasMany
    {
        return $this->hasMany(LedgerPosting::class);
    }

    public function holds(): HasMany
    {
        return $this->hasMany(BalanceHold::class);
    }

    // ── Balance computation ───────────────────────────────────────────────────

    /**
     * Compute the current balance from immutable postings.
     * balance = SUM(credit) - SUM(debit)
     *
     * Returns a bcmath string at 8dp.
     */
    public function computeBalance(): string
    {
        $totals = $this->postings()
            ->selectRaw('SUM(credit) as total_credit, SUM(debit) as total_debit')
            ->first();

        $credit = (string) ($totals->total_credit ?? '0');
        $debit  = (string) ($totals->total_debit  ?? '0');

        return bcsub($credit, $debit, 8);
    }

    /**
     * Total active holds on this account.
     */
    public function computeHeldAmount(): string
    {
        $total = $this->holds()
            ->where('status', 'active')
            ->sum('amount');

        return (string) ($total ?? '0');
    }

    /**
     * Available balance = balance - holds.
     */
    public function computeAvailableBalance(): string
    {
        return bcsub($this->computeBalance(), $this->computeHeldAmount(), 8);
    }

    // ── Static factory helpers ────────────────────────────────────────────────

    /**
     * Find or create a ledger account for a given owner + currency + type.
     */
    public static function findOrCreateFor(
        string $ownerType,
        ?int $ownerId,
        int $currencyId,
        string $accountType,
    ): self {
        $code = self::buildCode($ownerType, $ownerId, $currencyId, $accountType);

        return static::firstOrCreate(
            ['code' => $code],
            [
                'name'           => ucwords(str_replace('_', ' ', $accountType))
                                    . ' — ' . $ownerType . ($ownerId ? ":{$ownerId}" : ''),
                'owner_type'     => $ownerType,
                'owner_id'       => $ownerId,
                'currency_id'    => $currencyId,
                'account_type'   => $accountType,
                'allow_negative' => in_array($accountType, self::NEGATIVE_ALLOWED_TYPES, true),
                'active'         => true,
            ]
        );
    }

    private static function buildCode(
        string $ownerType,
        ?int $ownerId,
        int $currencyId,
        string $accountType,
    ): string {
        $owner = strtoupper($ownerType) . ($ownerId ? "-{$ownerId}" : '');
        $type  = strtoupper(str_replace('_', '-', $accountType));
        return "{$owner}-CCY{$currencyId}-{$type}";
    }
}
